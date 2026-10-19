#requires -Version 5.1
[CmdletBinding()]
param()
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
$runtime = Join-Path $root 'var/temporal/sharepoint'
$temporal = Join-Path $root 'var/temporal/cli/temporal.exe'
$rr = Join-Path $root '.rr/rr.exe'
foreach ($binary in @($temporal, $rr)) {
    if (-not (Test-Path -LiteralPath $binary -PathType Leaf)) { throw "Binaire absent : $binary" }
}
[IO.Directory]::CreateDirectory($runtime) | Out-Null
function Test-LocalPort([int]$Port) {
    return [bool](Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue)
}
if (-not (Test-LocalPort 7233)) {
    Start-Process -FilePath $temporal -ArgumentList @('server', 'start-dev', '--ip', '127.0.0.1', '--db-filename', ('"' + (Join-Path $runtime 'temporal.db') + '"')) -WorkingDirectory $root -WindowStyle Hidden -RedirectStandardOutput (Join-Path $runtime 'server.out') -RedirectStandardError (Join-Path $runtime 'server.err') | Out-Null
}
$deadline = (Get-Date).AddSeconds(20)
while (-not (Test-LocalPort 7233) -and (Get-Date) -lt $deadline) { Start-Sleep -Milliseconds 250 }
& $temporal operator cluster health --address 127.0.0.1:7233
if ($LASTEXITCODE -ne 0) { throw 'Temporal local ne répond pas.' }
if (-not (Test-LocalPort 6003)) {
    Start-Process -FilePath $rr -ArgumentList @('serve', '-c', 'config/temporal/sharepoint-rr.yaml', '-w', ('"' + $root + '"')) -WorkingDirectory $root -WindowStyle Hidden -RedirectStandardOutput (Join-Path $runtime 'worker.out') -RedirectStandardError (Join-Path $runtime 'worker.err') | Out-Null
}
$deadline = (Get-Date).AddSeconds(20)
while (-not (Test-LocalPort 6003) -and (Get-Date) -lt $deadline) { Start-Sleep -Milliseconds 250 }
if (-not (Test-LocalPort 6003)) { throw 'Le worker SharePoint ne démarre pas. Consultez var/temporal/sharepoint/worker.err.' }
& $temporal task-queue describe --address 127.0.0.1:7233 --task-queue avatawork-sharepoint-v1
if ($LASTEXITCODE -ne 0) { throw 'Impossible de vérifier la file SharePoint.' }