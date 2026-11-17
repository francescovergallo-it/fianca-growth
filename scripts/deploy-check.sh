#!/usr/bin/env bash
set -euo pipefail

BASE_URL="http://127.0.0.1:8001"
POST_DEPLOY=false
PRODUCTION=false

for arg in "$@"; do
  case "$arg" in
    --post-deploy) POST_DEPLOY=true ;;
    --production) PRODUCTION=true ;;
    --base-url=*) BASE_URL="${arg#*=}" ;;
    *)
      echo "Argomento non riconosciuto: $arg"
      echo "Uso: ./scripts/deploy-check.sh [--post-deploy] [--production] [--base-url=http://127.0.0.1:8001]"
      exit 1
      ;;
  esac
done

assert_command() {
  local cmd="$1"
  if ! command -v "$cmd" >/dev/null 2>&1; then
    echo "Comando richiesto non trovato: $cmd"
    exit 1
  fi
}

assert_env_key() {
  local key="$1"
  if [ -z "${!key:-}" ]; then
    echo "Variabile ambiente mancante: $key"
    exit 1
  fi
}

echo "==> PAN4A deploy-check avviato"
cd "$(dirname "$0")/.."

assert_command php
assert_command composer

echo "==> Verifica .env e chiavi critiche"
if [ ! -f ".env" ]; then
  echo "File .env non trovato"
  exit 1
fi

set -a
# shellcheck source=/dev/null
source .env
set +a

assert_env_key APP_KEY
assert_env_key GOOGLE_WORKSPACE_CLIENT_ID
assert_env_key GOOGLE_WORKSPACE_CLIENT_SECRET
assert_env_key GOOGLE_WORKSPACE_REDIRECT_URI

if [ "$PRODUCTION" = true ]; then
  echo "==> Controlli di sicurezza per la produzione"

  [ "${APP_ENV:-}" = "production" ] || { echo "APP_ENV deve essere 'production' (trovato: '${APP_ENV:-vuoto}')"; exit 1; }

  case "$(printf '%s' "${APP_DEBUG:-}" | tr '[:upper:]' '[:lower:]')" in
    true|1|on|yes) echo "APP_DEBUG deve essere false in produzione"; exit 1 ;;
  esac

  # Nessuna verifica TLS disattivata.
  if grep -Eiq '^[A-Z0-9_]*_SSL_VERIFY[[:space:]]*=[[:space:]]*"?(false|0|off|no)"?[[:space:]]*$' .env; then
    echo "Nel .env esiste una variabile *_SSL_VERIFY disattivata: va rimossa."
    grep -Ein '^[A-Z0-9_]*_SSL_VERIFY' .env
    exit 1
  fi

  # Registrazione pubblica chiusa.
  case "$(printf '%s' "${FIANCA_REGISTRATION_ENABLED:-false}" | tr '[:upper:]' '[:lower:]')" in
    true|1|on|yes) echo "FIANCA_REGISTRATION_ENABLED deve essere false in produzione"; exit 1 ;;
  esac

  # Password admin non lasciata nel file dopo il primo deploy.
  if [ -n "${FIANCA_ADMIN_PASSWORD:-}" ] || [ -n "${PAN4A_ADMIN_PASSWORD:-}" ]; then
    echo "La password admin non deve restare nel .env dopo il primo deploy."
    exit 1
  fi

  # Cookie di sessione protetti.
  case "$(printf '%s' "${SESSION_SECURE_COOKIE:-}" | tr '[:upper:]' '[:lower:]')" in
    true|1|on|yes) ;;
    *) echo "SESSION_SECURE_COOKIE deve essere true in produzione"; exit 1 ;;
  esac

  case "$(printf '%s' "${SESSION_ENCRYPT:-}" | tr '[:upper:]' '[:lower:]')" in
    true|1|on|yes) ;;
    *) echo "SESSION_ENCRYPT deve essere true in produzione"; exit 1 ;;
  esac

  # Cookie SameSite. 'strict' romperebbe il ritorno dall'OAuth Google.
  case "$(printf '%s' "${SESSION_SAME_SITE:-lax}" | tr '[:upper:]' '[:lower:]')" in
    lax|none) ;;
    strict) echo "SESSION_SAME_SITE=strict rompe il ritorno dall'OAuth Google: usa 'lax'"; exit 1 ;;
    *) echo "SESSION_SAME_SITE non valido: '${SESSION_SAME_SITE:-vuoto}'"; exit 1 ;;
  esac

  # Il livello di log: a 'debug' i log contengono i parametri delle query,
  # cioe' dati dei clienti, e crescono fino a riempire il disco.
  case "$(printf '%s' "${LOG_LEVEL:-}" | tr '[:upper:]' '[:lower:]')" in
    debug|info) echo "LOG_LEVEL='${LOG_LEVEL}' in produzione registra dati dei clienti: usa 'warning'"; exit 1 ;;
  esac

  # APP_URL in https: da li' si deduce il forzamento dello schema negli URL
  # generati, e senza i link nelle email escono in http.
  case "${APP_URL:-}" in
    https://*) ;;
    *) echo "APP_URL deve cominciare con https:// (trovato: '${APP_URL:-vuoto}')"; exit 1 ;;
  esac

  # Proxy fidati: '*' significa fidarsi di chiunque dichiari un
  # X-Forwarded-For, cioe' permettere a chiunque di falsificare il proprio IP.
  if [ "${SECURITY_TRUSTED_PROXIES:-}" = "*" ]; then
    echo "SECURITY_TRUSTED_PROXIES='*' permette di falsificare l'IP del client: indica l'IP del proxy."
    exit 1
  fi

  # Il database di produzione non e' SQLite.
  case "${DB_CONNECTION:-}" in
    mysql|mariadb|pgsql) ;;
    *) echo "DB_CONNECTION='${DB_CONNECTION:-vuoto}' non e' adatto alla produzione"; exit 1 ;;
  esac

  # Un worker deve esistere, altrimenti i job AI e Drive restano in tabella
  # e non succede niente — senza nessun errore visibile.
  case "${QUEUE_CONNECTION:-}" in
    database|redis|sqs) ;;
    sync) echo "QUEUE_CONNECTION=sync esegue i job nella richiesta web: AI e Drive andrebbero in timeout"; exit 1 ;;
    *) echo "QUEUE_CONNECTION='${QUEUE_CONNECTION:-vuoto}' non previsto"; exit 1 ;;
  esac

  echo "    controlli di sicurezza superati"
fi

echo "==> Verifica pagine di errore"
for codice in 403 404 419 429 500 503; do
  [ -f "resources/views/errors/${codice}.blade.php" ]     || { echo "Pagina di errore mancante: ${codice}"; exit 1; }
done

echo "==> Verifica connessione DB"
php artisan migrate:status >/dev/null

echo "==> Verifica route critiche"
routes_output="$(php artisan route:list)"
echo "$routes_output" | grep -q "google-workspace.connect" || { echo "Route google-workspace.connect non trovata"; exit 1; }
echo "$routes_output" | grep -q "google-workspace.callback" || { echo "Route google-workspace.callback non trovata"; exit 1; }
echo "$routes_output" | grep -q "login" || { echo "Route login non trovata"; exit 1; }

if [ "$POST_DEPLOY" = true ]; then
  echo "==> Verifica HTTP post-deploy su ${BASE_URL}"
  status="$(curl -s -o /dev/null -w '%{http_code}' "${BASE_URL}/login")"
  if [ "$status" != "200" ]; then
    echo "Health check HTTP non valido: status $status"
    exit 1
  fi
fi

echo "==> Deploy-check completato"
