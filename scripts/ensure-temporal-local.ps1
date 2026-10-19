#requires -Version 5.1
[CmdletBinding()]
param()
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
$runtime = Join-Path $root 'var/temporal'
$statusPath = Join-Path $runtime 'supervisor-status.json'
$mutex = New-Object Threading.Mutex($false, 'Local\AvataworkTemporalSupervisor')
$acquired = $mutex.WaitOne(0)
if (-not $acquired) { $mutex.Dispose(); exit 0 }
try {
    & (Join-Path $PSScriptRoot 'start-sharepoint-temporal-local.ps1') | Out-Null
    $rr = Join-Path $root '.rr/rr.exe'
    $cli = Join-Path $root 'var/temporal/cli/temporal.exe'
    if (-not (Get-NetTCPConnection -LocalPort 6002 -State Listen -ErrorAction SilentlyContinue)) {
        Start-Process -FilePath $rr -ArgumentList @('serve', '-c', 'config/temporal/rr.yaml', '-w', ('"' + $root + '"')) -WorkingDirectory $root -WindowStyle Hidden -RedirectStandardOutput (Join-Path $runtime 'watch-worker.out') -RedirectStandardError (Join-Path $runtime 'watch-worker.err') | Out-Null
    }
    $deadline = (Get-Date).AddSeconds(20)
    do {
        $watchReady = [bool](Get-NetTCPConnection -LocalPort 6002 -State Listen -ErrorAction SilentlyContinue)
        if (-not $watchReady) { Start-Sleep -Milliseconds 250 }
    } while (-not $watchReady -and (Get-Date) -lt $deadline)
    # Watch has its own queue; its health must not block mission dispatch.
    # Le worker des demandes d'agent : sans lui, une demande reste « en file »
    # indéfiniment, et rien ne le dit à la personne.
    if (-not (Get-NetTCPConnection -LocalPort 6004 -State Listen -ErrorAction SilentlyContinue)) {
        Start-Process -FilePath $rr -ArgumentList @('serve', '-c', 'config/temporal/missions-rr.yaml', '-w', ('"' + $root + '"')) -WorkingDirectory $root -WindowStyle Hidden -RedirectStandardOutput (Join-Path $runtime 'missions-worker.out') -RedirectStandardError (Join-Path $runtime 'missions-worker.err') | Out-Null
    }
    $deadline = (Get-Date).AddSeconds(20)
    do {
        $missionsReady = [bool](Get-NetTCPConnection -LocalPort 6004 -State Listen -ErrorAction SilentlyContinue)
        if (-not $missionsReady) { Start-Sleep -Milliseconds 250 }
    } while (-not $missionsReady -and (Get-Date) -lt $deadline)
    if (-not $missionsReady) { throw 'MISSIONS_WORKER_UNAVAILABLE' }
    # Un worker RoadRunner garde en mémoire le PHP chargé à son démarrage : une
    # correction faite ensuite ne s'applique pas aux demandes, alors que les tests
    # passent. Au prochain passage après une modification du code, les deux
    # workers sont rechargés.
    $stampPath = Join-Path $runtime 'workers-code-stamp.txt'
    $latest = (Get-ChildItem -Recurse -File -Include *.php, *.yaml -Path (Join-Path $root 'src'), (Join-Path $root 'config') -ErrorAction SilentlyContinue | Measure-Object LastWriteTimeUtc -Maximum).Maximum
    $stamp = if ($latest) { $latest.Ticks.ToString() } else { '' }
    $previous = if (Test-Path -LiteralPath $stampPath) { (Get-Content -LiteralPath $stampPath -Raw).Trim() } else { '' }
    if ($stamp -ne '' -and $stamp -ne $previous) {
        if ($previous -ne '') {
            foreach ($config in @('config/temporal/missions-rr.yaml', 'config/temporal/rr.yaml')) {
                $reload = Start-Process -FilePath $rr -ArgumentList @('reset', '-c', $config, '-w', ('"' + $root + '"')) -WorkingDirectory $root -WindowStyle Hidden -Wait -PassThru -RedirectStandardOutput (Join-Path $runtime 'workers-reload.out') -RedirectStandardError (Join-Path $runtime 'workers-reload.err')
                if ($reload.ExitCode -ne 0) { throw "WORKER_RELOAD_FAILED: $config" }
            }
        }
        Set-Content -LiteralPath $stampPath -Value $stamp -Encoding ASCII
    }
    $description = & $cli task-queue describe --address 127.0.0.1:7233 --task-queue avatawork-missions-v1 2>&1
    if ($LASTEXITCODE -ne 0 -or ($description -join "`n") -notmatch 'roadrunner:') { throw 'WORKER_POLLERS_UNAVAILABLE: avatawork-missions-v1' }
    $dispatch = & php (Join-Path $root 'bin/console') app:missions:dispatch 2>&1
    $dispatched = $LASTEXITCODE
    $dispatch | Out-File -FilePath (Join-Path $runtime 'missions-dispatch.log') -Append -Encoding utf8
    # Sous Windows, PHP plante parfois en quittant (extension grpc, 0xC0000005) après
    # avoir fait son travail : le dispatch l'a dit, ce n'est pas un échec (23/09).
    $done = ($dispatch -join "`n") -match 'Mission workflows started|No mission workflows due'
    if ($dispatched -ne 0 -and -not ($dispatched -eq -1073741819 -and $done)) { throw "MISSIONS_DISPATCH_FAILED: $dispatched" }
    $queues = @('avatawork-sharepoint-v1', 'avatawork-watch-v1', 'avatawork-missions-v1')
    $warnings = @()
    foreach ($queue in $queues) {
        $description = & $cli task-queue describe --address 127.0.0.1:7233 --task-queue $queue 2>&1
        if ($LASTEXITCODE -ne 0 -or ($description -join "`n") -notmatch 'roadrunner:') { $warnings += "WORKER_POLLERS_UNAVAILABLE: $queue" }
    }
    # Le dispatch publie les demandes dues. La tâche planifiée repasse chaque
    # minute ; une demande envoyée entre deux passages attend au plus ce délai.
    $health = if ($warnings.Count -eq 0) { 'healthy' } else { 'degraded' }
    @{checked_at=[DateTime]::UtcNow.ToString('o'); status=$health; missions_dispatch='healthy'; warnings=$warnings; queues=$queues} | ConvertTo-Json | Set-Content -LiteralPath $statusPath -Encoding UTF8
} catch {
    @{checked_at=[DateTime]::UtcNow.ToString('o'); status='unhealthy'; reason=$_.Exception.Message} | ConvertTo-Json | Set-Content -LiteralPath $statusPath -Encoding UTF8
    throw
} finally {
    $mutex.ReleaseMutex()
    $mutex.Dispose()
}
