Option Explicit
Dim args, uri, re, shell, fs, path, ps
Set args = WScript.Arguments
If args.Count <> 1 Then WScript.Quit 1
uri = args(0)
Set re = New RegExp
re.Pattern = "^shopee-aff-worker://connect/[0-9a-f]{64}/?$"
If Not re.Test(uri) Then WScript.Quit 1
Set fs = CreateObject("Scripting.FileSystemObject")
Set shell = CreateObject("WScript.Shell")
path = fs.BuildPath(fs.GetParentFolderName(WScript.ScriptFullName), "start-windows.ps1")
ps = shell.ExpandEnvironmentStrings("%ProgramFiles%") & "\PowerShell\7\pwsh.exe"
If Not fs.FileExists(ps) Then ps = shell.ExpandEnvironmentStrings("%SystemRoot%") & "\System32\WindowsPowerShell\v1.0\powershell.exe"
shell.Run """" & ps & """ -NoProfile -WindowStyle Hidden -File """ & path & """ -Ticket " & Mid(uri, Len("shopee-aff-worker://connect/") + 1, 64), 0, False
