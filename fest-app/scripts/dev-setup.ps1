# Restore private DEV files first. Database provisioning is separate.
[CmdletBinding()]
param(
    [switch]$SkipFrontendInstall,
    [switch]$SkipFrontendBuild
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

$script:ScriptDir = Split-Path -Path $PSCommandPath -Parent
$script:ProjectRoot = Split-Path -Path $script:ScriptDir -Parent
$script:FrontendRoot = Join-Path $script:ProjectRoot 'frontend'
$script:BackendRoot = Join-Path $script:ProjectRoot 'backend'
$script:ComposeFile = Join-Path $script:ProjectRoot 'docker-compose.dev.yml'
$script:ComposeProject = 'fest-app'

function Assert-CommandExists {
    param([Parameter(Mandatory = $true)][string]$CommandName)

    if (-not (Get-Command $CommandName -ErrorAction SilentlyContinue)) {
        throw "No se encuentra '$CommandName' en PATH. Instálalo antes de continuar."
    }
}

function Invoke-External {
    param(
        [Parameter(Mandatory = $true)][string]$FilePath,
        [Parameter(Mandatory = $true)][string[]]$Arguments,
        [string]$WorkingDirectory = $script:ProjectRoot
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

    Invoke-External -FilePath 'docker' -Arguments (@('compose', '--profile', 'tools', '-p', $script:ComposeProject, '-f', $script:ComposeFile) + $ComposeArguments) -WorkingDirectory $script:ProjectRoot
}


try {
    Assert-CommandExists 'docker'
    if (-not $SkipFrontendInstall -or -not $SkipFrontendBuild) {
        Assert-CommandExists 'npm'
    }

    if (-not (Test-Path $script:BackendRoot)) {
        throw "No existe el directorio backend esperado: $script:BackendRoot"
    }

    if (-not (Test-Path $script:ComposeFile)) {
        throw "No existe docker-compose.dev.yml en la raíz esperada: $script:ComposeFile"
    }

    if (-not (Test-Path $script:FrontendRoot)) {
        throw "No existe el directorio frontend esperado: $script:FrontendRoot"
    }

    & (Join-Path $script:ScriptDir 'dev-verify.ps1') -ConfigOnly
    Write-Host "[dev-setup] Levantando contenedores"
    Invoke-Compose @('up', '-d')

    & (Join-Path $script:ScriptDir 'dev-verify.ps1')
    if (-not $SkipFrontendInstall) {
        Write-Host '[dev-setup] Instalando dependencias del frontend'
        Invoke-External -FilePath 'npm' -Arguments @('ci') -WorkingDirectory $script:FrontendRoot
    }

    if (-not $SkipFrontendBuild) {
        Write-Host '[dev-setup] Ejecutando build del frontend como smoke test'
        Invoke-External -FilePath 'npm' -Arguments @('run', 'build') -WorkingDirectory $script:FrontendRoot
    }

    Write-Host ''
    Write-Host '[dev-setup] Proyecto preparado.'
    Write-Host '  Backend:  http://localhost:8080'
    Write-Host '  Frontend: http://localhost:4250 (arráncalo con .\scripts\dev-start.ps1 o npm start)'
    exit 0
}
catch {
    Write-Error "[dev-setup] $_"
    exit 1
}
