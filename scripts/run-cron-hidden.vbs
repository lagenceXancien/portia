Option Explicit

Dim shell, root, php, cron, command

root = CreateObject("Scripting.FileSystemObject").GetParentFolderName(WScript.ScriptFullName)
root = CreateObject("Scripting.FileSystemObject").GetParentFolderName(root)
php = "C:\xampp\php\php.exe"
cron = root & "\cron.php"
command = """" & php & """ """" & cron & """"

Set shell = CreateObject("WScript.Shell")
shell.Run command, 0, True
