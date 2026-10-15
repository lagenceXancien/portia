Option Explicit

Dim shell, root, script, command

root = CreateObject("Scripting.FileSystemObject").GetParentFolderName(WScript.ScriptFullName)
root = CreateObject("Scripting.FileSystemObject").GetParentFolderName(root)
script = root & "\scripts\ensure-temporal-local.ps1"
command = "powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File """ & script & """"

Set shell = CreateObject("WScript.Shell")
shell.Run command, 0, True
