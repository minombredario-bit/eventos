<#
Quick verification script for a freshly prepared local environment.
#>

[CmdletBinding()]
param([switch]$ConfigOnly)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

$scriptDir = Split-Path -Path $PSCommandPath -Parent
$projectRoot = Split-Path -Path $scriptDir -Parent
$composeFile = Join-Path $projectRoot 'docker-compose.dev.yml'
$composeProject = 'fest-app'

function Invoke-External {
    param(
        [Parameter(Mandatory = $true)][string]$FilePath,
        [Parameter(Mandatory = $true)][string[]]$Arguments,
        [string]$WorkingDirectory = $projectRoot
    )

    Push-Location $WorkingDirectory
    try {
        Write-Host ("Running: {0} {1}" -f $FilePath, ($Arguments -join ' '))
        & $FilePath @Arguments
        if ($LASTEXITCODE -ne 0) {
            throw "El comando falló con código ${LASTEXITCODE}: ${FilePath} $($Arguments -join ' ')"
        }
    }
    finally {
        Pop-Location
    }
}

function Invoke-Compose {
    param([Parameter(Mandatory = $true)][string[]]$ComposeArguments)

    Invoke-External -FilePath 'docker' -Arguments (@('compose', '--profile', 'tools', '-p', $composeProject, '-f', $composeFile) + $ComposeArguments) -WorkingDirectory $projectRoot
}

if (-not (Test-Path $composeFile)) {
    throw "No existe docker-compose.dev.yml en la raíz esperada: $composeFile"
}


Write-Host '[dev-verify] Configuracion y servicios'
Invoke-Compose @('config', '--quiet')
foreach ($file in @(
    'backend/config/jwt/private.pem', 'backend/config/jwt/public.pem',
    'secrets/dev/vault/dev/dev.decrypt.private.php', 'secrets/dev/vault/dev/dev.list.php',
    'secrets/dev/mysql_database', 'secrets/dev/mysql_user', 'secrets/dev/mysql_password',
    'secrets/dev/mysql_root', 'secrets/dev/sftp_password'
)) {
    $path = Join-Path $projectRoot $file
    if (-not (Test-Path -LiteralPath $path -PathType Leaf) -or (Get-Item -LiteralPath $path).Length -eq 0) {
        throw "Falta el archivo privado de DEV o esta vacio: $file"
    }
}
if ($ConfigOnly) { return }
Invoke-Compose @('ps', '--services', '--status', 'running')

Write-Host '[dev-verify] JWT, vault y conexion MySQL'
Invoke-Compose @('exec', '-T', '--user', 'www-data', 'php', 'sh', '-ec',
    'test -s config/jwt/private.pem && test -r config/jwt/private.pem && test -s config/jwt/public.pem && test -r config/secrets/dev/dev.decrypt.private.php && php bin/console doctrine:query:sql SELECT\ 1 >/dev/null 2>&1')
