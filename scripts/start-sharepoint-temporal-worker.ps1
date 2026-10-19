param(
    [string]$Config = "config/temporal/sharepoint-rr.yaml"
)

$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
Set-Location $root

$rr = Get-Command rr -ErrorAction SilentlyContinue
if ($null -eq $rr -and (Test-Path (Join-Path $root '.rr/rr.exe'))) {
    $rr = Get-Item (Join-Path $root '.rr/rr.exe')
}
if ($null -eq $rr) {
    throw "RoadRunner (rr) est requis pour démarrer le worker SharePoint. Installez-le ou ajoutez-le au PATH."
}

$rrPath = if ($rr -is [System.Management.Automation.CommandInfo]) { $rr.Source } else { $rr.FullName }
& $rrPath serve -c $Config -w $root
