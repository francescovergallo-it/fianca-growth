param(
    [switch]$SkipNpm,
    [switch]$NoMaintenance
)

$ErrorActionPreference = "Stop"

Write-Host "==> PAN4A deploy avviato" -ForegroundColor Cyan
Set-Location -Path (Join-Path $PSScriptRoot "..")

if (-not $NoMaintenance) {
    Write-Host "==> Modalita' manutenzione ON"
    php artisan down
}

Write-Host "==> Pulizia cache Laravel"
php artisan optimize:clear

Write-Host "==> Install dipendenze PHP (production)"
composer install --no-dev --prefer-dist --optimize-autoloader

if (-not $SkipNpm) {
    Write-Host "==> Build frontend"
    npm ci
    npm run build
} else {
    Write-Host "==> Skip build frontend (-SkipNpm)"
}

Write-Host "==> Migrazioni DB"
php artisan migrate --force

Write-Host "==> Cache runtime Laravel"
php artisan config:cache
php artisan route:cache
php artisan view:cache

Write-Host "==> Riavvio queue workers (se presenti)"
php artisan queue:restart

if (-not $NoMaintenance) {
    Write-Host "==> Modalita' manutenzione OFF"
    php artisan up
}

Write-Host "==> Deploy completato" -ForegroundColor Green
