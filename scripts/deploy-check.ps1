param(
    [string]$BaseUrl = "http://127.0.0.1:8001",
    [switch]$PostDeploy
)

$ErrorActionPreference = "Stop"

function Assert-Command {
    param([string]$Name)
    if (-not (Get-Command $Name -ErrorAction SilentlyContinue)) {
        throw "Comando richiesto non trovato: $Name"
    }
}

function Assert-EnvKey {
    param(
        [hashtable]$EnvMap,
        [string]$Name
    )
    $value = $EnvMap[$Name]
    if ([string]::IsNullOrWhiteSpace($value)) {
        throw "Chiave .env mancante o vuota: $Name"
    }
}

Write-Host "==> PAN4A deploy-check avviato" -ForegroundColor Cyan
Set-Location -Path (Join-Path $PSScriptRoot "..")

Assert-Command "php"
Assert-Command "composer"

Write-Host "==> Verifica .env e chiavi critiche"
if (-not (Test-Path ".env")) {
    throw "File .env non trovato"
}

$envMap = @{}
Get-Content ".env" | ForEach-Object {
    $line = $_.Trim()
    if ($line -eq "" -or $line.StartsWith("#")) {
        return
    }

    $idx = $line.IndexOf("=")
    if ($idx -lt 1) {
        return
    }

    $key = $line.Substring(0, $idx).Trim()
    $value = $line.Substring($idx + 1).Trim().Trim('"')
    $envMap[$key] = $value
}

Assert-EnvKey -EnvMap $envMap -Name "APP_KEY"
Assert-EnvKey -EnvMap $envMap -Name "GOOGLE_WORKSPACE_CLIENT_ID"
Assert-EnvKey -EnvMap $envMap -Name "GOOGLE_WORKSPACE_CLIENT_SECRET"
Assert-EnvKey -EnvMap $envMap -Name "GOOGLE_WORKSPACE_REDIRECT_URI"

Write-Host "==> Verifica connessione DB"
php artisan migrate:status | Out-Null

Write-Host "==> Verifica route critiche"
$routesOutput = php artisan route:list
if (($routesOutput -join "`n") -notmatch "google-workspace\.connect") {
    throw "Route google-workspace.connect non trovata"
}
if (($routesOutput -join "`n") -notmatch "google-workspace\.callback") {
    throw "Route google-workspace.callback non trovata"
}
if (($routesOutput -join "`n") -notmatch "login") {
    throw "Route login non trovata"
}

if ($PostDeploy) {
    Write-Host "==> Verifica HTTP post-deploy su $BaseUrl"
    try {
        $response = Invoke-WebRequest -Uri "$BaseUrl/login" -UseBasicParsing -TimeoutSec 20
    } catch {
        throw "Health check HTTP fallito su $BaseUrl/login: $($_.Exception.Message)"
    }

    if ($response.StatusCode -ne 200) {
        throw "Health check HTTP non valido: status $($response.StatusCode)"
    }
}

Write-Host "==> Deploy-check completato" -ForegroundColor Green
