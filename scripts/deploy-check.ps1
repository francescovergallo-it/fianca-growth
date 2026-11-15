param(
    [string]$BaseUrl = "http://127.0.0.1:8001",
    [switch]$PostDeploy,
    [switch]$Production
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

function Test-EnvTrue {
    param([string]$Value)
    if ([string]::IsNullOrWhiteSpace($Value)) { return $false }
    return @("true", "1", "on", "yes") -contains $Value.ToLower()
}

if ($Production) {
    Write-Host "==> Controlli di sicurezza per la produzione"

    if ($envMap["APP_ENV"] -ne "production") {
        throw "APP_ENV deve essere 'production' (trovato: '$($envMap["APP_ENV"])')"
    }

    if (Test-EnvTrue $envMap["APP_DEBUG"]) {
        throw "APP_DEBUG deve essere false in produzione"
    }

    # Nessuna verifica TLS disattivata.
    $sslDisabled = $envMap.Keys | Where-Object {
        $_ -like "*_SSL_VERIFY" -and -not (Test-EnvTrue $envMap[$_])
    }
    if ($sslDisabled) {
        throw "Variabili con verifica TLS disattivata da rimuovere dal .env: $($sslDisabled -join ', ')"
    }

    # Registrazione pubblica chiusa.
    if (Test-EnvTrue $envMap["FIANCA_REGISTRATION_ENABLED"]) {
        throw "FIANCA_REGISTRATION_ENABLED deve essere false in produzione"
    }

    # Password admin non lasciata nel file dopo il primo deploy.
    foreach ($key in @("FIANCA_ADMIN_PASSWORD", "PAN4A_ADMIN_PASSWORD")) {
        if (-not [string]::IsNullOrWhiteSpace($envMap[$key])) {
            throw "La password admin ($key) non deve restare nel .env dopo il primo deploy."
        }
    }

    # Cookie di sessione protetti.
    foreach ($key in @("SESSION_SECURE_COOKIE", "SESSION_ENCRYPT")) {
        if (-not (Test-EnvTrue $envMap[$key])) {
            throw "$key deve essere true in produzione"
        }
    }

    Write-Host "    controlli di sicurezza superati" -ForegroundColor Green
}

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
