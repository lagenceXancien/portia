# Clicks a button of the Portia window through Windows UI Automation, as a
# person would (used by dev/e2e.mjs). Prints "ok" or exits 1.
#   powershell -File dev/click.ps1 -ProcessId 1234 -Name "Autoriser"
param([int]$ProcessId, [string]$Name, [int]$TimeoutMs = 8000)
Add-Type -AssemblyName UIAutomationClient, UIAutomationTypes
$A = [System.Windows.Automation.AutomationElement]
$T = [System.Windows.Automation.TreeScope]
$deadline = (Get-Date).AddMilliseconds($TimeoutMs)
while ((Get-Date) -lt $deadline) {
  $pidCond = New-Object System.Windows.Automation.PropertyCondition($A::ProcessIdProperty, $ProcessId)
  # The process also owns a hidden single-instance window: take the one titled
  # Portia (debug builds: « Portia (dev) »). Only this process id is ever touched.
  $win = $A::RootElement.FindAll($T::Children, $pidCond) | Where-Object { $_.Current.Name -like 'Portia*' } | Select-Object -First 1
  if ($win) {
    $cond = New-Object System.Windows.Automation.AndCondition(
      (New-Object System.Windows.Automation.PropertyCondition($A::NameProperty, $Name)),
      (New-Object System.Windows.Automation.PropertyCondition($A::ControlTypeProperty, [System.Windows.Automation.ControlType]::Button)))
    $btn = $win.FindFirst($T::Descendants, $cond)
    if ($btn -and $btn.Current.IsEnabled) {
      $btn.GetCurrentPattern([System.Windows.Automation.InvokePattern]::Pattern).Invoke()
      "ok"; exit 0
    }
  }
  Start-Sleep -Milliseconds 250
}
"not found: $Name"; exit 1
