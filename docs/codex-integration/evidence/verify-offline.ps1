param(
    [string]$CodexExecutable = 'codex',
    [string]$OutputPath = (Join-Path $PSScriptRoot 'offline-verification.json')
)

# Read-only runtime inspection: no login, no model invocation, no network setup.
# Generated scratch files stay below the repository tmp directory; no deletion.
$ErrorActionPreference = 'Stop'
$repoRoot = (Resolve-Path (Join-Path $PSScriptRoot '../../..')).Path
$runFolder = Join-Path $repoRoot ('tmp/codex-contract-check-' + [guid]::NewGuid().ToString('N'))
$normalFolder = Join-Path $runFolder 'default'
$experimentalFolder = Join-Path $runFolder 'experimental'
$runtimeVersion = (& $CodexExecutable --version | Out-String).Trim()
if ($LASTEXITCODE -ne 0) { throw 'codex --version failed' }
$runtimeHelp = (& $CodexExecutable app-server --help | Out-String)
if ($LASTEXITCODE -ne 0) { throw 'app-server --help failed' }
& $CodexExecutable app-server generate-json-schema --out $normalFolder
if ($LASTEXITCODE -ne 0) { throw 'Default schema generation failed' }
& $CodexExecutable app-server generate-json-schema --experimental --out $experimentalFolder
if ($LASTEXITCODE -ne 0) { throw 'Experimental schema generation failed' }

$summaries = @()
foreach ($schemaName in @('ThreadStartParams', 'ThreadResumeParams', 'ThreadReadParams', 'TurnStartParams', 'TurnSteerParams', 'TurnInterruptParams', 'ThreadTokenUsageUpdatedNotification')) {
    $normalPath = Join-Path $normalFolder "v2/$schemaName.json"
    $experimentalPath = Join-Path $experimentalFolder "v2/$schemaName.json"
    $normalSchema = Get-Content -LiteralPath $normalPath -Raw | ConvertFrom-Json
    $experimentalSchema = Get-Content -LiteralPath $experimentalPath -Raw | ConvertFrom-Json
    $normalProperties = @($normalSchema.properties.PSObject.Properties.Name)
    $summaries += [ordered]@{
        schema = $schemaName
        sha256 = (Get-FileHash -LiteralPath $normalPath -Algorithm SHA256).Hash.ToLowerInvariant()
        required = @($normalSchema.required)
        properties = $normalProperties
        experimental_additional_properties = @($experimentalSchema.properties.PSObject.Properties.Name | Where-Object { $_ -notin $normalProperties })
    }
}
$client = Get-Content -LiteralPath (Join-Path $normalFolder 'ClientRequest.json') -Raw | ConvertFrom-Json
$allMethods = @($client.oneOf | ForEach-Object { $_.properties.method.enum })
$server = Get-Content -LiteralPath (Join-Path $normalFolder 'ServerRequest.json') -Raw | ConvertFrom-Json
$usage = Get-Content -LiteralPath (Join-Path $normalFolder 'v2/ThreadTokenUsageUpdatedNotification.json') -Raw | ConvertFrom-Json
$sourceFiles = @(
    'src/Ai/Application/Services/GenerationRunService.php',
    'src/Presentation/EventStream/Streamer.php',
    'src/Billing/Domain/Services/CreditReservationService.php',
    'src/Billing/Domain/Services/CreditReservationAdmissionService.php',
    'src/Billing/Domain/Services/CreditReservationSettlementService.php',
    'src/Billing/Domain/Services/CreditReservationRuntime.php',
    'src/Cron/Infrastructure/Listeners/ReleaseExpiredCreditReservations.php',
    'src/Ai/Application/Services/AiContextAccessService.php',
    'src/Ai/Infrastructure/Services/Tools/ToolCollection.php',
    'src/Watch/Infrastructure/Temporal/TemporalWatchWorkflowLauncher.php',
    'src/Shared/Infrastructure/Audit/SecurityAuditTrail.php',
    'src/Ai/Infrastructure/Services/CostCalculator.php'
)
$sourceHashes = @($sourceFiles | ForEach-Object {
    [ordered]@{ path = $_; sha256 = (Get-FileHash -LiteralPath (Join-Path $repoRoot $_) -Algorithm SHA256).Hash.ToLowerInvariant() }
})
$report = [ordered]@{
    schema_version = '1.0'
    observed_at_utc = [DateTime]::UtcNow.ToString('o')
    method = 'Offline version/help/schema generation and source hashing only'
    model_calls = 0
    authentication_tested = $false
    production_support_proven = $false
    runtime_version = $runtimeVersion
    app_server_help_marks_experimental = $runtimeHelp.Contains('[experimental]')
    repo_commit = (& git -C $repoRoot rev-parse HEAD | Out-String).Trim()
    schemas = $summaries
    relevant_methods_present_in_default_schema = @($allMethods | Where-Object { $_ -match '^(thread/(start|resume|read|fork|shellCommand)|turn/(start|steer|interrupt)|plugin/(list|read|install|uninstall)|model/list|account/(login/start|usage/read))$' })
    server_request_methods = @($server.oneOf | ForEach-Object { $_.properties.method.enum })
    token_usage_breakdown_fields = @($usage.definitions.TokenUsageBreakdown.properties.PSObject.Properties.Name)
    source_hashes = $sourceHashes
    limitations = @('Schema presence is not production support', 'Generated default schema includes methods restricted by documentation', 'No live API, OAuth, Linux sandbox, billing or crash test performed', 'Missing direct turn properties do not prove absence of all alternative configuration')
}
$report | ConvertTo-Json -Depth 12 | Set-Content -LiteralPath $OutputPath -Encoding utf8
Write-Output "Offline evidence written to $OutputPath"
