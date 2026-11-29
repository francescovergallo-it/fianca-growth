#!/usr/bin/env bash
#
# Backup di FIANCA Growth: database + storage privato.
#
# Pensato per girare da cron una volta al giorno. Scrive in una cartella
# locale e, se configurata, sincronizza una copia offsite.
#
# Perché un dump del database e NON una copia del file su disco
# -------------------------------------------------------------
# Copiare un file di database mentre il server scrive produce un file
# incoerente: sembra un backup, si ripristina senza errori, e dentro ha una
# transazione a metà. `mysqldump --single-transaction` legge uno snapshot
# coerente senza bloccare le scritture.
#
# Perché lo storage privato va insieme
# ------------------------------------
# Il database contiene i percorsi dei documenti, non i documenti. Ripristinare
# solo il database dà una piattaforma in cui ogni download restituisce
# "file non trovato": è lo scenario peggiore, perché sembra funzionare.
#
# RPO e RTO
# ---------
# Con un backup giornaliero l'RPO è 24 ore: nel caso peggiore si perde una
# giornata di lavoro. L'RTO dipende dal ripristino, misurato nella prova
# documentata in docs/GO_LIVE.md — senza quella prova l'RTO è ignoto, e un
# RTO ignoto non è un RTO.
#
# Uso:
#   ./scripts/backup.sh                 # backup completo
#   ./scripts/backup.sh --db-only       # solo database
#   BACKUP_DIR=/mnt/backup ./scripts/backup.sh

set -euo pipefail

cd "$(dirname "$0")/.."

BACKUP_DIR="${BACKUP_DIR:-storage/backups}"
RETENTION_DAYS="${BACKUP_RETENTION_DAYS:-30}"
OFFSITE_TARGET="${BACKUP_OFFSITE_TARGET:-}"
DB_ONLY=false

for arg in "$@"; do
  case "$arg" in
    --db-only) DB_ONLY=true ;;
    *)
      echo "Argomento non riconosciuto: $arg"
      echo "Uso: ./scripts/backup.sh [--db-only]"
      exit 1
      ;;
  esac
done

if [ ! -f ".env" ]; then
  echo "File .env non trovato."
  exit 1
fi

set -a
# shellcheck source=/dev/null
source .env
set +a

# -----------------------------------------------------------------------------
# Cifratura
# -----------------------------------------------------------------------------
# Con BACKUP_AGE_RECIPIENT impostato (una chiave PUBBLICA age, `age1...`) ogni
# file esce cifrato mentre si scrive: il dump in chiaro non tocca mai il disco.
# La pubblica cifra e non apre niente, quindi sta tranquilla nel .env; la
# privata sta FUORI dalla macchina. Se il server viene compromesso, l'intruso
# trova gli archivi e non li apre — nemmeno le copie fuori sede.
#
# In produzione senza chiave lo script si FERMA: un backup in chiaro su uno
# storage remoto e' peggio di nessun backup, perche' da' la sensazione di
# essere protetti.
#
# Solo quando si cifra, nell'archivio entra anche il .env: senza la stessa
# APP_KEY i segreti in app_settings e il token Google non si decifrano, e il
# ripristino risulta riuscito mentre e' incompleto.
AGE_RECIPIENT="${BACKUP_AGE_RECIPIENT:-}"
SUFFIX=""

if [ -n "$AGE_RECIPIENT" ]; then
  command -v age >/dev/null 2>&1 || { echo "age non trovato, e BACKUP_AGE_RECIPIENT e' impostato."; exit 1; }
  case "$AGE_RECIPIENT" in
    age1*) ;;
    *) echo "BACKUP_AGE_RECIPIENT non e' una chiave pubblica age (deve cominciare con age1)."; exit 1 ;;
  esac
  SUFFIX=".age"
elif [ "${APP_ENV:-}" = "production" ]; then
  echo "BACKUP_AGE_RECIPIENT non impostato in produzione: mi fermo."
  echo "Un backup in chiaro dei dati dei clienti non si fa."
  exit 1
fi

# Filtro finale di ogni file: cifra se c'e' la chiave, altrimenti passa.
cifra() {
  if [ -n "$AGE_RECIPIENT" ]; then
    age --encrypt --recipient "$AGE_RECIPIENT"
  else
    cat
  fi
}

# Niente archivi leggibili da altri utenti della macchina.
umask 077

STAMP="$(date +%Y%m%d-%H%M%S)"
mkdir -p "$BACKUP_DIR"

echo "==> Backup FIANCA Growth — $STAMP"
[ -n "$AGE_RECIPIENT" ] && echo "    cifratura age: attiva"

# -----------------------------------------------------------------------------
# Database
# -----------------------------------------------------------------------------
DB_FILE="$BACKUP_DIR/db-$STAMP.sql.gz$SUFFIX"

case "${DB_CONNECTION:-}" in
  mysql|mariadb)
    command -v mysqldump >/dev/null 2>&1 || { echo "mysqldump non trovato."; exit 1; }

    # --single-transaction: snapshot coerente senza bloccare le scritture.
    # --routines --triggers: altrimenti si ripristina uno schema incompleto
    # e lo si scopre al primo inserimento.
    MYSQL_PWD="${DB_PASSWORD:-}" mysqldump \
      --host="${DB_HOST:-127.0.0.1}" \
      --port="${DB_PORT:-3306}" \
      --user="${DB_USERNAME:-}" \
      --single-transaction \
      --routines \
      --triggers \
      --default-character-set=utf8mb4 \
      "${DB_DATABASE:?DB_DATABASE non impostato}" \
      | gzip -9 | cifra > "$DB_FILE"
    ;;

  sqlite)
    SQLITE_PATH="${DB_DATABASE:-database/database.sqlite}"
    [ -f "$SQLITE_PATH" ] || { echo "File SQLite non trovato: $SQLITE_PATH"; exit 1; }

    command -v sqlite3 >/dev/null 2>&1 || { echo "sqlite3 non trovato."; exit 1; }

    # `.backup` e non `cp`: copia coerente anche a scritture in corso.
    sqlite3 "$SQLITE_PATH" ".backup '$BACKUP_DIR/db-$STAMP.sqlite'"
    DB_FILE="$BACKUP_DIR/db-$STAMP.sqlite.gz$SUFFIX"
    gzip -9 -c "$BACKUP_DIR/db-$STAMP.sqlite" | cifra > "$DB_FILE"
    rm -f "$BACKUP_DIR/db-$STAMP.sqlite"
    ;;

  *)
    echo "DB_CONNECTION non gestito: '${DB_CONNECTION:-vuoto}'"
    exit 1
    ;;
esac

echo "    database: $DB_FILE ($(du -h "$DB_FILE" | cut -f1))"

# -----------------------------------------------------------------------------
# Storage privato: documenti dei clienti, fatture, allegati
# -----------------------------------------------------------------------------
if [ "$DB_ONLY" = false ]; then
  STORAGE_FILE="$BACKUP_DIR/storage-$STAMP.tar.gz$SUFFIX"

  # Il .env entra solo se l'archivio e' cifrato (vedi sopra, APP_KEY).
  EXTRA=()
  [ -n "$AGE_RECIPIENT" ] && EXTRA+=(.env)

  # Si esclude la cartella dei backup (altrimenti ogni backup contiene i
  # precedenti e raddoppia ogni giorno) e le credenziali Google, che non
  # vanno in un archivio insieme ai dati.
  { tar -czf - \
    --exclude='storage/app/private/google' \
    --exclude='storage/backups' \
    storage/app/private "${EXTRA[@]}" 2>/dev/null || true; } | cifra > "$STORAGE_FILE"

  echo "    storage:  $STORAGE_FILE ($(du -h "$STORAGE_FILE" | cut -f1))"
  echo
  echo "    ATTENZIONE: le credenziali del service account Google sono ESCLUSE"
  echo "    di proposito. Vanno conservate a parte, in un gestore di segreti:"
  echo "    un archivio che contiene dati dei clienti E la chiave per leggerli"
  echo "    dal Drive e' un singolo file che compromette tutto."
fi

# -----------------------------------------------------------------------------
# Copia offsite
# -----------------------------------------------------------------------------
if [ -n "$OFFSITE_TARGET" ]; then
  echo "==> Copia offsite verso $OFFSITE_TARGET"

  if command -v rclone >/dev/null 2>&1; then
    rclone copy "$BACKUP_DIR" "$OFFSITE_TARGET" --include "*-$STAMP.*"
  elif command -v rsync >/dev/null 2>&1; then
    rsync -a --include="*-$STAMP.*" --exclude="*" "$BACKUP_DIR/" "$OFFSITE_TARGET/"
  else
    echo "Ne' rclone ne' rsync disponibili: copia offsite SALTATA."
    echo "Un backup che sta solo sulla stessa macchina non e' un backup:"
    echo "il guasto che distrugge il disco distrugge anche le copie."
    exit 1
  fi
else
  echo
  echo "BACKUP_OFFSITE_TARGET non impostato: nessuna copia fuori dalla macchina."
  echo "Un backup che sta solo sulla stessa macchina non protegge dal guasto"
  echo "del disco ne' da un ransomware."
fi

# -----------------------------------------------------------------------------
# Rotazione
# -----------------------------------------------------------------------------
echo "==> Rotazione: si tengono $RETENTION_DAYS giorni"
find "$BACKUP_DIR" -maxdepth 1 -type f -name 'db-*' -mtime "+$RETENTION_DAYS" -delete
find "$BACKUP_DIR" -maxdepth 1 -type f -name 'storage-*' -mtime "+$RETENTION_DAYS" -delete

echo "==> Backup completato"
