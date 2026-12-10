param(
    [string] $EnvFile = 'C:\avia\RO\.env.sync_quantum',
    [switch] $CheckOnly
)

$ErrorActionPreference = 'Stop'
$log = Join-Path $PSScriptRoot 'kit_issue_sync.log'
try {
    $settings = @{}
    foreach ($line in Get-Content -LiteralPath $EnvFile) {
        if ($line -match '^\s*([A-Z_]+)\s*=\s*(.*)$') {
            $settings[$Matches[1]] = $Matches[2].Trim().Trim('"', "'")
        }
    }
    foreach ($key in @('ORACLE_USER', 'ORACLE_PASS', 'ORACLE_DSN', 'TNS_ADMIN', 'AVIA_SYNC_API_TOKEN')) {
        if ($settings.ContainsKey($key)) { [Environment]::SetEnvironmentVariable($key, $settings[$key], 'Process') }
    }
    $php = $settings['PHP_PATH']
    if (!$php) { $php = Join-Path (Split-Path -Parent $EnvFile) 'PHP_8.1\php.exe' }
    $client = $settings['ORACLE_CLIENT_DIR']
    if (!$client) { $client = $settings['ORACLE_HOME'] }
    if ($client) { $env:PATH = "$client;$env:PATH" }
    if (!$env:TNS_ADMIN -and $client -and (Test-Path -LiteralPath (Join-Path $client 'tnsnames.ora'))) {
        $env:TNS_ADMIN = $client
    }
    $mode = if ($CheckOnly) { '--check' } else { '--send' }
    $output = & $php (Join-Path $PSScriptRoot 'kit_issue_export.php') $mode
    if ($LASTEXITCODE -ne 0) { throw "KIT issue export failed (exit $LASTEXITCODE)." }
    if (!$CheckOnly) { Add-Content -LiteralPath $log -Value "[$(Get-Date -Format s)] $output" }
    Write-Output $output
} catch {
    if (!$CheckOnly) { Add-Content -LiteralPath $log -Value "[$(Get-Date -Format s)] ERROR: $($_.Exception.Message)" }
    Write-Error $_.Exception.Message -ErrorAction Continue
    exit 1
}
