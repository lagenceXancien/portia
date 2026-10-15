#requires -Version 5.1

[CmdletBinding()]
param(
    [string] $TaskName = 'Avatawork Cron',
    [string] $PhpExecutable = '',
    [string] $ProjectRoot = ''
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

if ($ProjectRoot -eq '') {
    $ProjectRoot = Split-Path -Parent $PSScriptRoot
}
$ProjectRoot = (Resolve-Path -LiteralPath $ProjectRoot -ErrorAction Stop).Path
$cron = Join-Path $ProjectRoot 'cron.php'
if (-not (Test-Path -LiteralPath $cron -PathType Leaf)) {
    throw "cron.php est introuvable dans $ProjectRoot."
}

if ($PhpExecutable -eq '') {
    $PhpExecutable = (Get-Command php -ErrorAction Stop).Source
}
$PhpExecutable = (Resolve-Path -LiteralPath $PhpExecutable -ErrorAction Stop).Path

$action = New-ScheduledTaskAction `
    -Execute 'powershell.exe' `
    -Argument ('-NoProfile -NonInteractive -WindowStyle Hidden -Command "& ''{0}'' ''{1}''"' -f $PhpExecutable, $cron) `
    -WorkingDirectory $ProjectRoot
$trigger = New-ScheduledTaskTrigger `
    -Once `
    -At (Get-Date).AddMinutes(1) `
    -RepetitionInterval (New-TimeSpan -Minutes 1)
$settings = New-ScheduledTaskSettingsSet `
    -AllowStartIfOnBatteries `
    -DontStopIfGoingOnBatteries `
    -StartWhenAvailable `
    -MultipleInstances IgnoreNew `
    -ExecutionTimeLimit (New-TimeSpan -Minutes 10)
$principal = New-ScheduledTaskPrincipal `
    -UserId ([System.Security.Principal.WindowsIdentity]::GetCurrent().Name) `
    -LogonType Interactive `
    -RunLevel Limited

# Bind to the current Windows identity explicitly; bare names are ambiguous on Entra-joined PCs.
$principal = New-ScheduledTaskPrincipal `
    -UserId ([Security.Principal.WindowsIdentity]::GetCurrent().User.Value) `
    -LogonType Interactive `
    -RunLevel Limited

Register-ScheduledTask `
    -TaskName $TaskName `
    -Action $action `
    -Trigger $trigger `
    -Settings $settings `
    -Principal $principal `
    -Description 'Planificateur central Avatawork : synchronisation, imports et maintenance.' `
    -Force | Out-Null

Start-ScheduledTask -TaskName $TaskName
Write-Host "Tâche '$TaskName' installée et démarrée."
Get-ScheduledTaskInfo -TaskName $TaskName |
    Select-Object LastRunTime, LastTaskResult, NextRunTime
