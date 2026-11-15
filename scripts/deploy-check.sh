#!/usr/bin/env bash
set -euo pipefail

BASE_URL="http://127.0.0.1:8001"
POST_DEPLOY=false

for arg in "$@"; do
  case "$arg" in
    --post-deploy) POST_DEPLOY=true ;;
    --base-url=*) BASE_URL="${arg#*=}" ;;
    *)
      echo "Argomento non riconosciuto: $arg"
      echo "Uso: ./scripts/deploy-check.sh [--post-deploy] [--base-url=http://127.0.0.1:8001]"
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
