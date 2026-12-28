<#
  Runs the current Angular sources in Docker without changing the existing
  Compose services or installing Linux dependencies on the host.
#>
[CmdletBinding()]
param()

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

$projectRoot = Split-Path -Path $PSScriptRoot -Parent
$frontendRoot = Join-Path $projectRoot 'frontend'
$dockerfile = Join-Path $projectRoot 'docker\frontend\Dockerfile.watch'
$image = 'festapp-frontend-watch:local'
$container = 'festapp-frontend-watch'

if (-not (Get-Command docker -ErrorAction SilentlyContinue)) {
    throw 'Docker no está disponible. Inicia Docker Desktop antes de ejecutar esta configuración.'
}

$existing = & docker ps -aq --filter "name=^/${container}$"
if ($LASTEXITCODE -ne 0) {
    throw 'No se puede consultar Docker. Comprueba que Docker Desktop está iniciado.'
}
if ($existing) {
    throw "Ya existe el contenedor ${container}. Detén la ejecución anterior antes de volver a iniciarla."
}

$listener = Get-NetTCPConnection -LocalPort 4250 -State Listen -ErrorAction SilentlyContinue
if ($listener) {
    throw 'El puerto 4250 ya está ocupado. Detén el proceso que lo utiliza antes de iniciar el frontend.'
}

Write-Host '[FestApp] Preparando Node y las dependencias del frontend en una imagen Docker...'
$caFile = [System.IO.Path]::GetTempFileName()
try {
    $certificates = @(Get-ChildItem Cert:\LocalMachine\Root, Cert:\CurrentUser\Root)
    if ($certificates.Count -eq 0) {
        throw 'No se encontraron certificados raíz de confianza en Windows.'
    }
    $pem = foreach ($certificate in $certificates) {
        "-----BEGIN CERTIFICATE-----`n$([Convert]::ToBase64String($certificate.RawData, 'InsertLineBreaks'))`n-----END CERTIFICATE-----"
    }
    [System.IO.File]::WriteAllText($caFile, ($pem -join "`n"))
    & docker build --tag $image --secret "id=windows_ca,src=$caFile" --file $dockerfile $projectRoot
    if ($LASTEXITCODE -ne 0) {
        throw "No se pudo construir la imagen del frontend (código $LASTEXITCODE)."
    }
}
finally {
    Remove-Item -LiteralPath $caFile -Force
}

Write-Host '[FestApp] Frontend: http://localhost:4250'
Write-Host '[FestApp] La API se conecta a http://localhost:8080; debe estar iniciada y actualizada.'
Write-Host '[FestApp] Detén esta ejecución en PhpStorm para parar el frontend.'

& docker run --rm --init --name $container `
    --publish '127.0.0.1:4250:4250' `
    --add-host 'host.docker.internal:host-gateway' `
    --mount "type=bind,source=$frontendRoot,target=/app,readonly" `
    --mount 'type=volume,destination=/app/node_modules' `
    --tmpfs '/app/.angular' `
    $image npm run ng -- serve --host 0.0.0.0 --port 4250 --poll 1000 --proxy-config proxy.docker.conf.json
if ($LASTEXITCODE -ne 0) {
    throw "El frontend se ha detenido con el código $LASTEXITCODE."
}
