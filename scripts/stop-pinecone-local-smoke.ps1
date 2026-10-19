#requires -Version 5.1

[CmdletBinding()]
param()

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

$projectRoot = Split-Path -Parent $PSScriptRoot
$statePath = Join-Path $projectRoot 'var\pinecone-smoke\httpd-processes.json'
$referenceKeyPath = Join-Path $projectRoot 'var\pinecone-smoke\reference-key.dpapi'

if (-not (Test-Path -LiteralPath $statePath -PathType Leaf)) {
    Write-Host 'Aucune instance Pinecone isolee n est enregistree.' -ForegroundColor Green
    return
}

$state = [IO.File]::ReadAllText($statePath) | ConvertFrom-Json
$executable = (Resolve-Path -LiteralPath ([string] $state.executable) -ErrorAction Stop).Path
$startedAt = [DateTime]::Parse(
    [string] $state.started_at_utc,
    [Globalization.CultureInfo]::InvariantCulture,
    [Globalization.DateTimeStyles]::RoundtripKind
).ToLocalTime()
$processesToStop = @()
$workerToStop = $null

foreach ($processId in @($state.process_ids)) {
    $candidate = Get-Process -Id ([int] $processId) -ErrorAction SilentlyContinue
    if ($null -eq $candidate) {
        continue
    }

    if (
        $candidate.ProcessName -ne 'httpd' -or
        $candidate.Path -ne $executable -or
        $candidate.StartTime -lt $startedAt.AddSeconds(-2)
    ) {
        throw 'Un PID enregistre appartient maintenant a un autre processus. Aucun processus n a ete arrete.'
    }

    $processesToStop += $candidate
}

if ($state.PSObject.Properties.Name -contains 'rag_worker' -and $null -ne $state.rag_worker) {
    $workerState = $state.rag_worker
    $workerStartedAt = [DateTime]::Parse(
        [string] $workerState.started_at_utc,
        [Globalization.CultureInfo]::InvariantCulture,
        [Globalization.DateTimeStyles]::RoundtripKind
    ).ToLocalTime()
    $workerExecutable = (Resolve-Path -LiteralPath ([string] $workerState.executable) -ErrorAction Stop).Path
    $workerCandidate = Get-Process -Id ([int] $workerState.process_id) -ErrorAction SilentlyContinue
    if ($null -ne $workerCandidate) {
        if (
            $workerCandidate.ProcessName -notmatch '^php' -or
            $workerCandidate.Path -ne $workerExecutable -or
            $workerCandidate.StartTime -lt $workerStartedAt.AddSeconds(-2)
        ) {
            throw 'Le PID du worker enregistre appartient maintenant a un autre processus. Aucun processus n a ete arrete.'
        }

        $workerToStop = $workerCandidate
    }
}

if ($null -ne $workerToStop) {
    Stop-Process -Id $workerToStop.Id -Force
    if (-not $workerToStop.WaitForExit(15000)) {
        throw 'Le worker Pinecone isole ne s est pas arrete dans le delai attendu.'
    }
}

if ($processesToStop.Count -gt 0) {
    Stop-Process -Id @($processesToStop | Select-Object -ExpandProperty Id) -Force
}

foreach ($process in $processesToStop) {
    if (-not $process.WaitForExit(15000)) {
        throw 'Un processus de l instance Pinecone isolee ne s est pas arrete dans le delai attendu.'
    }
}

Remove-Item -LiteralPath $statePath -Force
Write-Host 'Le backend Pinecone isole est arrete. La cle API n est plus chargee.' -ForegroundColor Green
if (Test-Path -LiteralPath $referenceKeyPath -PathType Leaf) {
    Write-Host 'La cle de pseudonymisation reste chiffree par DPAPI pour les prochains demarrages.' -ForegroundColor Green
}
