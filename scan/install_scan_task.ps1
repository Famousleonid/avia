param([PSCredential] $Credential)

$ErrorActionPreference = 'Stop'
$scanName = 'AVIA ScanFolder Import'
$scanPreflight = "$scanName Preflight"
$scanInstallDir = Join-Path $env:ProgramFiles 'AVIA\scan'
$scanRunner = Join-Path $scanInstallDir 'run_scan.ps1'
$scanInstallState = Join-Path $scanInstallDir 'state'
$scanStatusFile = Join-Path $PSScriptRoot 'install-result.json'
$scanPowerShell = Join-Path $env:WINDIR 'System32\WindowsPowerShell\v1.0\powershell.exe'
$scanCommand = '-NoProfile -NonInteractive -WindowStyle Hidden -ExecutionPolicy Bypass -File "{0}"' -f $scanRunner
$scanTaskPrincipal = if ($Credential) {
    @{ User = $Credential.UserName; Password = $Credential.GetNetworkCredential().Password }
} else {
    @{ User = 'SYSTEM'; RunLevel = 'Highest' }
}
$scanSettings = New-ScheduledTaskSettingsSet -StartWhenAvailable -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Minutes 9)

if (Get-ScheduledTask -TaskName $scanName -ErrorAction SilentlyContinue) {
    throw "$scanName is already registered. Check the existing task before installing it again."
}

# A SYSTEM task needs a protected code and runtime path. C:\avia is writable by
# ordinary users on this bridge, so it is used only as the transfer directory.
New-Item -ItemType Directory -Path $scanInstallDir,$scanInstallState -Force | Out-Null
$scanAdmin = [Security.Principal.SecurityIdentifier]::new('S-1-5-32-544')
$scanSystem = [Security.Principal.SecurityIdentifier]::new('S-1-5-18')
$scanAccount = if ($Credential) { [Security.Principal.NTAccount]::new($Credential.UserName) }
$scanAcl = [Security.AccessControl.DirectorySecurity]::new()
$scanAcl.SetAccessRuleProtection($true, $false)
foreach ($scanIdentity in @($scanAdmin, $scanSystem, $scanAccount) | Where-Object { $_ }) {
    $scanRights = if ($scanIdentity -eq $scanAccount) { 'ReadAndExecute' } else { 'FullControl' }
    $scanAcl.AddAccessRule([Security.AccessControl.FileSystemAccessRule]::new($scanIdentity, $scanRights, 'ContainerInherit,ObjectInherit', 'None', 'Allow'))
}
Set-Acl -LiteralPath $scanInstallDir -AclObject $scanAcl
if ($scanAccount) {
    $scanStateAcl = Get-Acl -LiteralPath $scanInstallState
    $scanStateAcl.AddAccessRule([Security.AccessControl.FileSystemAccessRule]::new($scanAccount, 'Modify', 'ContainerInherit,ObjectInherit', 'None', 'Allow'))
    Set-Acl -LiteralPath $scanInstallState -AclObject $scanStateAcl
}
foreach ($scanRequired in @('import_scans.php','ScanFolderImporter.php','ScanBatchPdf.php','ZxingQrReader.php','PhpQrReader.php','run_scan.ps1','.env','tools','php-qr')) {
    Copy-Item -LiteralPath (Join-Path $PSScriptRoot $scanRequired) -Destination $scanInstallDir -Recurse -Force
}
$scanStagedBaseline = Join-Path $PSScriptRoot 'state\imports.sqlite'
$scanLiveJournal = Join-Path $scanInstallState 'imports.sqlite'
if ((Test-Path -LiteralPath $scanStagedBaseline -PathType Leaf) -and !(Test-Path -LiteralPath $scanLiveJournal)) {
    Copy-Item -LiteralPath $scanStagedBaseline -Destination $scanLiveJournal
}
$scanPhpSource = 'C:\avia\PHP_8.1'
$scanPhpTarget = Join-Path $scanInstallDir 'tools\php'
$scanPhpTargetExt = Join-Path $scanPhpTarget 'ext'
New-Item -ItemType Directory -Path $scanPhpTarget,$scanPhpTargetExt -Force | Out-Null
Copy-Item -LiteralPath (Join-Path $scanPhpSource 'php.exe') -Destination $scanPhpTarget -Force
Get-ChildItem -LiteralPath $scanPhpSource -Filter '*.dll' -File | Copy-Item -Destination $scanPhpTarget -Force
foreach ($scanExtension in @('curl','pdo_sqlite','mbstring','gd')) {
    Copy-Item -LiteralPath (Join-Path $scanPhpSource "ext\php_$scanExtension.dll") -Destination $scanPhpTargetExt -Force
}

$scanPrepareAction = New-ScheduledTaskAction -Execute $scanPowerShell -Argument "$scanCommand -Prepare" -WorkingDirectory $scanInstallDir
Register-ScheduledTask -TaskName $scanPreflight -Action $scanPrepareAction -Settings $scanSettings @scanTaskPrincipal | Out-Null
try {
    $scanBefore = (Get-ScheduledTaskInfo -TaskName $scanPreflight).LastRunTime
    Start-ScheduledTask -TaskName $scanPreflight
    $scanDeadline = (Get-Date).AddSeconds(70)
    do {
        Start-Sleep -Seconds 1
        $scanInfo = Get-ScheduledTaskInfo -TaskName $scanPreflight
        $scanStatus = (Get-ScheduledTask -TaskName $scanPreflight).State
    } while (($scanInfo.LastRunTime -le $scanBefore -or $scanStatus -in @('Running', 'Queued')) -and (Get-Date) -lt $scanDeadline)
    if ($scanInfo.LastRunTime -le $scanBefore -or $scanStatus -in @('Running', 'Queued') -or $scanInfo.LastTaskResult -ne 0) {
        Get-Content -LiteralPath (Join-Path $scanInstallState 'scan.log') -Tail 1 -ErrorAction SilentlyContinue
        throw "Preflight did not succeed under the scheduled account (result $($scanInfo.LastTaskResult))."
    }
} finally {
    if ((Get-ScheduledTask -TaskName $scanPreflight -ErrorAction SilentlyContinue).State -in @('Running', 'Queued')) {
        Stop-ScheduledTask -TaskName $scanPreflight -ErrorAction SilentlyContinue
    }
    Unregister-ScheduledTask -TaskName $scanPreflight -Confirm:$false
}

$scanAction = New-ScheduledTaskAction -Execute $scanPowerShell -Argument $scanCommand -WorkingDirectory $scanInstallDir
$scanTrigger = New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(1) -RepetitionInterval (New-TimeSpan -Minutes 10)
Register-ScheduledTask -TaskName $scanName -Action $scanAction -Trigger $scanTrigger -Settings $scanSettings @scanTaskPrincipal | Out-Null
Start-ScheduledTask -TaskName $scanName
$scanDeadline = (Get-Date).AddSeconds(45)
do {
    Start-Sleep -Seconds 1
    $scanInfo = Get-ScheduledTaskInfo -TaskName $scanName
    $scanStatus = (Get-ScheduledTask -TaskName $scanName).State
} while (($scanInfo.LastRunTime.Year -lt 2000 -or $scanStatus -in @('Running', 'Queued')) -and (Get-Date) -lt $scanDeadline)
$scanOutcome = [ordered]@{
    task = $scanName; interval = $scanTrigger.Repetition.Interval; account = $scanTaskPrincipal.User
    state = [string]$scanStatus; exit_code = $scanInfo.LastTaskResult; last_run = $scanInfo.LastRunTime.ToString('s')
    next_run = $scanInfo.NextRunTime.ToString('s')
    log = Get-Content -LiteralPath (Join-Path $scanInstallState 'scan.log') -Tail 2
}
$scanOutcome | ConvertTo-Json | Set-Content -LiteralPath $scanStatusFile -Encoding UTF8
Get-Content -LiteralPath $scanStatusFile
if ($scanStatus -ne 'Ready' -or $scanInfo.LastTaskResult -ne 0) { throw 'The first scheduled run was not confirmed.' }
