param([switch] $Prepare)

$ErrorActionPreference = 'Stop'
$scanDir = $PSScriptRoot
$stateDir = Join-Path $scanDir 'state'
$scanLog = Join-Path $stateDir 'scan.log'
$scanShare = '\\F519\backup4\ScanFolder'
$scanEndpoint = 'https://aviatechnik.ca/api/scan-imports'

try {
    New-Item -ItemType Directory -Path $stateDir -Force | Out-Null
    $scanSettings = Get-Content -LiteralPath (Join-Path $scanDir '.env')
    $scanTokenLines = @($scanSettings | Where-Object { $_ -cmatch '^SCAN_IMPORT_TOKEN\s*=' })
    $scanTokenMatch = [regex]::Match([string]$scanTokenLines[0], '^SCAN_IMPORT_TOKEN\s*=\s*([A-Za-z0-9_-]{32,})\s*$')
    if ($scanTokenLines.Count -ne 1 -or !$scanTokenMatch.Success) {
        throw 'Set SCAN_IMPORT_TOKEN in the private scan\.env file.'
    }
    $env:SCAN_IMPORT_TOKEN = $scanTokenMatch.Groups[1].Value

    $scanPhpLine = $scanSettings | Where-Object { $_ -cmatch '^SCAN_FOLDER_PHP\s*=' } | Select-Object -First 1
    $scanPhp = if ($scanPhpLine) { $scanPhpLine.Split('=', 2)[1].Trim().Trim('"', "'") }
    if (!$scanPhp) {
        $scanPhp = Join-Path $scanDir 'tools\php\php.exe'
        if (!(Test-Path -LiteralPath $scanPhp -PathType Leaf)) {
            $scanPhp = 'C:\avia\PHP_8.1\php.exe'
        }
        if (!(Test-Path -LiteralPath $scanPhp -PathType Leaf)) {
            $scanPhp = (Get-Command php.exe -ErrorAction Stop).Source
        }
    }
    $scanPoppler = Join-Path $scanDir 'tools\poppler\Library\bin'
    $scanPdftoppm = Join-Path $scanPoppler 'pdftoppm.exe'
    $scanCA = Join-Path $scanDir 'tools\cacert.pem'
    $scanQrLoader = Join-Path $scanDir 'php-qr\vendor\autoload.php'
    $scanPdfTools = @('pdftoppm.exe', 'pdfinfo.exe', 'pdfseparate.exe', 'pdfunite.exe') |
        ForEach-Object { Join-Path $scanPoppler $_ }
    foreach ($scanExecutable in @($scanPhp, $scanQrLoader, $scanCA) + $scanPdfTools) {
        if (!(Test-Path -LiteralPath $scanExecutable -PathType Leaf)) {
            throw "Missing ScanFolder runtime file: $scanExecutable"
        }
    }
    $scanPhpExt = Join-Path (Split-Path -Parent $scanPhp) 'ext'
    $scanPhpOptions = @(
        '-n', '-d', "extension_dir=$scanPhpExt", '-d', 'extension=curl', '-d', 'extension=pdo_sqlite',
        '-d', 'extension=mbstring', '-d', 'extension=gd', '-d', 'memory_limit=256M', '-d', "curl.cainfo=$scanCA"
    )

    $scanArgs = @(
        (Join-Path $scanDir 'import_scans.php'),
        "--folder=$scanShare", "--state-directory=$stateDir",
        "--pdf-renderer=$scanPdftoppm", "--url=$scanEndpoint"
    )
    if ($Prepare) {
        $scanPdfProcess = Start-Process -FilePath $scanPdftoppm -ArgumentList '-v' -WindowStyle Hidden -PassThru -Wait
        if ($scanPdfProcess.ExitCode -ne 0) { throw 'The isolated Poppler executable could not start.' }
        $scanExisting = Get-ChildItem -LiteralPath $scanShare -File -Filter '=*.pdf' | Select-Object -First 1
        if ($scanExisting) {
            $scanFileStream = $scanExisting.OpenRead()
            try { [void]$scanFileStream.ReadByte() } finally { $scanFileStream.Dispose() }
        }
        $scanArgs += @('--verify-api', '--baseline-only')
    } else {
        try {
            $scanNextRun = (Get-ScheduledTaskInfo -TaskName 'AVIA ScanFolder Import').NextRunTime
            if ($scanNextRun -le (Get-Date)) { throw 'No future run is scheduled.' }
            $scanNextEpoch = ([DateTimeOffset]$scanNextRun).ToUnixTimeSeconds()
            $scanArgs += "--next-run-at=$scanNextEpoch"
        } catch {
            Add-Content -LiteralPath $scanLog -Value "[$(Get-Date -Format s)] Could not read the next ScanFolder run."
        }
    }
    $scanOutput = & $scanPhp @scanPhpOptions @scanArgs
    $scanExit = $LASTEXITCODE
    $scanResult = ($scanOutput -join '') | ConvertFrom-Json
    if ($scanExit -ne 0 -or !$scanResult -or ($Prepare -and !$scanResult.baseline_initialized)) {
        throw 'The ScanFolder PHP worker failed. Check the journal and runtime paths.'
    }
    if ((Test-Path -LiteralPath $scanLog) -and (Get-Item -LiteralPath $scanLog).Length -gt 2MB) {
        Move-Item -LiteralPath $scanLog -Destination "$scanLog.previous" -Force
    }
    Add-Content -LiteralPath $scanLog -Value "[$(Get-Date -Format s)] $($scanOutput -join '')"
    $scanOutput
    exit 0
} catch {
    if (Test-Path -LiteralPath $stateDir) {
        Add-Content -LiteralPath $scanLog -Value "[$(Get-Date -Format s)] ERROR: $($_.Exception.Message)"
    }
    Write-Error $_.Exception.Message -ErrorAction Continue
    exit 1
} finally {
    Remove-Item Env:SCAN_IMPORT_TOKEN -ErrorAction SilentlyContinue
}
