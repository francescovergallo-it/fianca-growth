#!/usr/bin/env bash
set -euo pipefail

SKIP_NPM=false
NO_MAINTENANCE=false

for arg in "$@"; do
  case "$arg" in
    --skip-npm) SKIP_NPM=true ;;
    --no-maintenance) NO_MAINTENANCE=true ;;
    *)
      echo "Argomento non riconosciuto: $arg"
      echo "Uso: ./scripts/deploy.sh [--skip-npm] [--no-maintenance]"
      exit 1
      ;;
  esac
done

echo "==> PAN4A deploy avviato"
cd "$(dirname "$0")/.."

if [ "$NO_MAINTENANCE" = false ]; then
  echo "==> Modalita' manutenzione ON"
  php artisan down
fi

echo "==> Pulizia cache Laravel"
php artisan optimize:clear

echo "==> Install dipendenze PHP (production)"
composer install --no-dev --prefer-dist --optimize-autoloader

if [ "$SKIP_NPM" = false ]; then
  echo "==> Build frontend"
  npm ci
  npm run build
else
  echo "==> Skip build frontend (--skip-npm)"
fi

echo "==> Migrazioni DB"
php artisan migrate --force

echo "==> Cache runtime Laravel"
php artisan config:cache
php artisan route:cache
php artisan view:cache

echo "==> Riavvio queue workers (se presenti)"
php artisan queue:restart

if [ "$NO_MAINTENANCE" = false ]; then
  echo "==> Modalita' manutenzione OFF"
  php artisan up
fi

echo "==> Deploy completato"
