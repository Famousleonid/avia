[CmdletBinding(SupportsShouldProcess = $true)]
param([string] $EnvFile = 'C:\avia\RO\.env.sync_quantum')

$ErrorActionPreference = 'Stop'
$name = 'sync_quantum_kit_issues'
$description = 'AVIA Quantum KIT issue snapshot every 15 minutes.'
$runner = Join-Path $PSScriptRoot 'run_kit_issue_sync.ps1'
$EnvFile = (Resolve-Path -LiteralPath $EnvFile).ProviderPath
if ($runner.Contains('"') -or $EnvFile.Contains('"')) { throw 'Paths must not contain quotation marks.' }
if (!(Test-Path -LiteralPath $runner -PathType Leaf)) { throw 'KIT issue runner is missing.' }
if (!(Test-Path -LiteralPath (Join-Path $PSScriptRoot 'kit_issue_export.php') -PathType Leaf)) { throw 'KIT issue exporter is missing.' }

if (!$PSCmdlet.ShouldProcess($name, 'Run first upload and register the separate 15-minute KIT issue task')) { return }
$identity = [Security.Principal.WindowsIdentity]::GetCurrent()
$principal = New-Object Security.Principal.WindowsPrincipal -ArgumentList $identity
if (!$principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    throw 'Run this installer in PowerShell as Administrator.'
}
$existing = Get-ScheduledTask -TaskPath '\' | Where-Object TaskName -eq $name
if ($existing -and ($existing.Description -ne $description -or $existing.State -eq 'Running')) {
    throw 'An incompatible or active KIT issue task already exists.'
}
$powershell = Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe'
$arguments = '-NoProfile -NonInteractive -WindowStyle Hidden -ExecutionPolicy Bypass -File "{0}" -EnvFile "{1}"' -f $runner, $EnvFile
& $powershell -NoProfile -NonInteractive -ExecutionPolicy Bypass -File $runner -EnvFile $EnvFile
if ($LASTEXITCODE -ne 0) { throw 'First upload failed. Deploy the AVIA receiver before installing this task.' }

$action = New-ScheduledTaskAction -Execute $powershell -Argument $arguments -WorkingDirectory $PSScriptRoot
$trigger = New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(15) -RepetitionInterval (New-TimeSpan -Minutes 15)
$settings = New-ScheduledTaskSettingsSet -StartWhenAvailable -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Minutes 5)
$taskPrincipal = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Limited
Register-ScheduledTask -TaskPath '\' -TaskName $name -Action $action -Trigger $trigger -Settings $settings `
    -Principal $taskPrincipal -Description $description -Force | Out-Null
Write-Output "Installed $name. Next run: $((Get-ScheduledTaskInfo -TaskPath '\' -TaskName $name).NextRunTime)."
