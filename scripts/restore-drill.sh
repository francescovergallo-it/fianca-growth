#!/usr/bin/env bash
#
# Prova di ripristino: verifica che il backup si possa davvero rimettere in
# piedi, e misura quanto ci vuole.
#
# Perché uno script e non una procedura a mano
# --------------------------------------------
# La checklist di go-live chiedeva una prova «una volta». Una prova fatta una
# volta a mano scade al primo cambio di schema, e nessuno se ne accorge: il
# backup continua a girare e sembra tutto a posto. Qui la prova è
# rieseguibile, e va rieseguita dopo ogni migrazione che tocchi lo schema.
#
# Cosa verifica, e perché proprio queste cose
# -------------------------------------------
# 1. **le credenziali Google NON sono nell'archivio.** È il controllo più
#    importante e il meno ovvio: un archivio con i dati dei clienti e la
#    chiave per leggere il loro Drive è un singolo file che compromette tutto.
#    Lo si verifica sull'archivio vero, non fidandosi della riga `--exclude`;
# 2. **i vecchi backup non sono nell'archivio.** Senza l'esclusione ogni
#    backup contiene i precedenti e raddoppia ogni giorno, finché il disco
#    finisce — di solito la notte prima che serva il backup;
# 3. **il dump si ripristina su un database vuoto** e lo schema che ne esce è
#    allineato alle migrazioni (`migrate --pretend` non deve avere niente da
#    fare). Un dump che si ripristina senza errori ma con uno schema vecchio
#    è il caso peggiore: l'applicazione parte e cade al primo inserimento;
# 4. **i file dei documenti ci sono tutti.** Il database contiene i
#    *percorsi*, non i documenti: un ripristino del solo database dà una
#    piattaforma dove ogni download risponde «file non trovato». È lo scenario
#    peggiore perché sembra funzionare;
# 5. **il tempo.** Senza misura l'RTO è ignoto, e un RTO ignoto non è un RTO.
#
# Cosa NON verifica, e va fatto a mano
# ------------------------------------
# L'**APP_KEY**. Se la chiave del ripristino non è identica a quella di
# produzione, i segreti in `app_settings` e il token Google non si decifrano:
# il ripristino risulta riuscito e è incompleto, e lo si scopre mesi dopo.
# Questo script non può verificarlo perché non conosce la chiave di
# produzione; `php artisan fianca:check-secrets` (se presente) o un semplice
# accesso al pannello delle impostazioni lo dicono subito.
#
# Uso:
#   ./scripts/restore-drill.sh                      # usa l'ultimo backup
#   ./scripts/restore-drill.sh --backup-stamp 20261126-020000
#   ./scripts/restore-drill.sh --storage-only       # salta la parte database
#
# La radice dello storage ripristinato viene passata a `fianca:verify-restore`
# come ARGOMENTO e non come variabile d'ambiente: con la configurazione in
# cache - cioe' in produzione, dove questo script serve - `env()` restituisce
# null, e il comando avrebbe dichiarato mancanti tutti i documenti. Un allarme
# falso durante un ripristino manda a cercare un guasto che non c'e' mentre il
# sistema e' giu'.
#
# Il database di prova si chiama <DB_DATABASE>_restore_drill e viene
# RICREATO a ogni corsa: non e' il database di produzione e non lo tocca.

set -euo pipefail

cd "$(dirname "$0")/.."

BACKUP_DIR="${BACKUP_DIR:-storage/backups}"
STAMP=""
STORAGE_ONLY=false

while [ $# -gt 0 ]; do
  case "$1" in
    --backup-stamp) STAMP="${2:?--backup-stamp richiede un valore}"; shift 2 ;;
    --storage-only) STORAGE_ONLY=true; shift ;;
    *)
      echo "Argomento non riconosciuto: $1"
      echo "Uso: ./scripts/restore-drill.sh [--backup-stamp AAAAMMGG-HHMMSS] [--storage-only]"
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

# L'ultimo archivio dello storage, se non ne e' stato indicato uno.
if [ -z "$STAMP" ]; then
  LATEST="$(ls -1t "$BACKUP_DIR"/storage-*.tar.gz 2>/dev/null | head -1 || true)"

  if [ -z "$LATEST" ]; then
    echo "Nessun archivio dello storage in $BACKUP_DIR."
    echo "Esegui prima ./scripts/backup.sh"
    exit 1
  fi

  STAMP="$(basename "$LATEST" | sed 's/^storage-//; s/\.tar\.gz$//')"
fi

STORAGE_ARCHIVE="$BACKUP_DIR/storage-$STAMP.tar.gz"
WORK_DIR="$(mktemp -d)"
trap 'rm -rf "$WORK_DIR"' EXIT

START_TIME="$(date +%s)"
FAILURES=0

fallito() {
  echo "    FALLITO: $1"
  FAILURES=$((FAILURES + 1))
}

echo "==> Prova di ripristino — backup $STAMP"
echo

# -----------------------------------------------------------------------------
# 1. Cosa NON deve stare nell'archivio
# -----------------------------------------------------------------------------
echo "--> Contenuto dell'archivio dello storage"

if [ ! -f "$STORAGE_ARCHIVE" ]; then
  echo "Archivio non trovato: $STORAGE_ARCHIVE"
  exit 1
fi

# Solo l'elenco dei percorsi: il contenuto dei file di credenziali non si
# stampa nemmeno per verificarne l'assenza.
tar -tzf "$STORAGE_ARCHIVE" > "$WORK_DIR/listing.txt"

TOTALE="$(wc -l < "$WORK_DIR/listing.txt" | tr -d ' ')"
echo "    $TOTALE percorsi nell'archivio"

if grep -q 'storage/app/private/google/' "$WORK_DIR/listing.txt"; then
  fallito "l'archivio contiene le credenziali Google: dati dei clienti e chiave per leggere il loro Drive nello stesso file."
else
  echo "    ok: nessuna credenziale Google nell'archivio"
fi

if grep -q 'storage/backups/' "$WORK_DIR/listing.txt"; then
  fallito "l'archivio contiene i backup precedenti: raddoppia ogni giorno finche' il disco finisce."
else
  echo "    ok: nessun backup precedente nell'archivio"
fi

# -----------------------------------------------------------------------------
# 2. Lo storage si scompatta
# -----------------------------------------------------------------------------
echo
echo "--> Ripristino dello storage"

mkdir -p "$WORK_DIR/restore"
tar -xzf "$STORAGE_ARCHIVE" -C "$WORK_DIR/restore"

RIPRISTINATI="$(find "$WORK_DIR/restore" -type f | wc -l | tr -d ' ')"
echo "    $RIPRISTINATI file ripristinati in $WORK_DIR/restore"

if [ "$RIPRISTINATI" -eq 0 ]; then
  fallito "archivio vuoto: un backup che non contiene niente si ripristina senza errori."
fi

# -----------------------------------------------------------------------------
# 3. Il database
# -----------------------------------------------------------------------------
if [ "$STORAGE_ONLY" = false ]; then
  echo
  echo "--> Ripristino del database"

  case "${DB_CONNECTION:-}" in
    mysql|mariadb)
      DUMP="$BACKUP_DIR/db-$STAMP.sql.gz"

      if [ ! -f "$DUMP" ]; then
        echo "Dump non trovato: $DUMP"
        exit 1
      fi

      if ! command -v mysql >/dev/null 2>&1; then
        echo "    SALTATO: il client 'mysql' non e' installato su questa macchina."
        echo "    La prova del database va eseguita dove gira il backup."
        FAILURES=$((FAILURES + 1))
      else
        DRILL_DB="${DB_DATABASE}_restore_drill"

        echo "    database di prova: $DRILL_DB (ricreato da zero)"

        MYSQL_PWD="${DB_PASSWORD:-}" mysql \
          --host="${DB_HOST:-127.0.0.1}" --port="${DB_PORT:-3306}" \
          --user="${DB_USERNAME:-}" \
          -e "DROP DATABASE IF EXISTS \`$DRILL_DB\`; CREATE DATABASE \`$DRILL_DB\` CHARACTER SET utf8mb4;"

        gunzip -c "$DUMP" | MYSQL_PWD="${DB_PASSWORD:-}" mysql \
          --host="${DB_HOST:-127.0.0.1}" --port="${DB_PORT:-3306}" \
          --user="${DB_USERNAME:-}" "$DRILL_DB"

        echo "    dump ripristinato"

        # --pretend non applica niente: dice solo se resterebbe da applicare.
        # Qualunque migrazione in attesa significa che il dump viene da uno
        # schema diverso da quello del codice.
        PENDING="$(DB_DATABASE="$DRILL_DB" php artisan migrate --pretend --force 2>&1 || true)"

        if echo "$PENDING" | grep -qi 'Nothing to migrate\|niente da migrare'; then
          echo "    ok: schema allineato alle migrazioni"
        else
          fallito "ci sono migrazioni in attesa sul database ripristinato: il dump viene da uno schema diverso dal codice."
          echo "$PENDING" | head -5
        fi

        # I percorsi dei documenti devono puntare a file che esistono nello
        # storage ripristinato. E' la verifica che distingue un ripristino
        # completo da uno che sembra completo.
        DB_DATABASE="$DRILL_DB" php artisan fianca:verify-restore \
          --root="$WORK_DIR/restore" \
          || fallito "documenti mancanti nello storage ripristinato."
      fi
      ;;

    sqlite)
      DUMP="$BACKUP_DIR/db-$STAMP.sqlite.gz"

      if [ ! -f "$DUMP" ]; then
        echo "Dump non trovato: $DUMP"
        exit 1
      fi

      gunzip -c "$DUMP" > "$WORK_DIR/restored.sqlite"
      echo "    dump ripristinato in $WORK_DIR/restored.sqlite"

      PENDING="$(DB_CONNECTION=sqlite DB_DATABASE="$WORK_DIR/restored.sqlite" \
        php artisan migrate --pretend --force 2>&1 || true)"

      if echo "$PENDING" | grep -qi 'Nothing to migrate\|niente da migrare'; then
        echo "    ok: schema allineato alle migrazioni"
      else
        fallito "ci sono migrazioni in attesa sul database ripristinato."
        echo "$PENDING" | head -5
      fi

      DB_CONNECTION=sqlite DB_DATABASE="$WORK_DIR/restored.sqlite" \
        php artisan fianca:verify-restore --root="$WORK_DIR/restore" \
        || fallito "documenti mancanti nello storage ripristinato."
      ;;

    *)
      echo "DB_CONNECTION non gestito: '${DB_CONNECTION:-vuoto}'"
      exit 1
      ;;
  esac
fi

# -----------------------------------------------------------------------------
# Il tempo, che e' il punto
# -----------------------------------------------------------------------------
ELAPSED=$(( $(date +%s) - START_TIME ))

echo
echo "==> Prova conclusa in ${ELAPSED}s"

if [ "$FAILURES" -gt 0 ]; then
  echo "    $FAILURES verifiche FALLITE: il backup non e' ripristinabile come e'."
  echo "    Non e' un dettaglio da sistemare dopo: un backup non verificato"
  echo "    vale quanto nessun backup, con in piu' la convinzione di averlo."
  exit 1
fi

echo "    tutte le verifiche superate."
echo
echo "    Resta da controllare a mano l'APP_KEY: se non e' identica a quella"
echo "    di produzione, i segreti in app_settings e il token Google non si"
echo "    decifrano e il ripristino e' incompleto senza nessun errore."
echo "    Scrivi il tempo misurato in docs/GO_LIVE.md, voce 7."
