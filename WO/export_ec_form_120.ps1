param(
    [Parameter(Mandatory)]
    [string]$Destination,

    [string]$ArchiveApi = 'https://aviatechnik.ca/api/archive'
)

$ErrorActionPreference = 'Stop'
if (!(Test-Path -LiteralPath $Destination -PathType Container)) {
    throw 'The Form #120 archive directory is unavailable.'
}

$token = [Environment]::GetEnvironmentVariable('ARCHIVE_SYNC_TOKEN')
if ([string]::IsNullOrWhiteSpace($token)) {
    throw 'The bridge archive token is not configured for this process.'
}

$endpoint = [uri]($ArchiveApi.TrimEnd('/') + '/ec-register/form-120')
if ($endpoint.Scheme -ne 'https') {
    throw 'The archive endpoint must use HTTPS.'
}

$date = [TimeZoneInfo]::ConvertTimeBySystemTimeZoneId([DateTimeOffset]::UtcNow, 'Eastern Standard Time')
$target = Join-Path $Destination ('Form # 120 - ' + $date.ToString('yyyy-MM-dd') + '.xls')
if (Test-Path -LiteralPath $target -PathType Leaf) {
    Write-Output "Form #120 is already archived for $($date.ToString('yyyy-MM-dd'))."
    return
}

$pendingPath = Join-Path $Destination ('.ec-form120-' + [Guid]::NewGuid().ToString('N') + '.tmp')
try {
    Invoke-WebRequest -Uri $endpoint -Headers @{ Authorization = "Bearer $token" } -MaximumRedirection 0 `
        -UseBasicParsing -TimeoutSec 90 -OutFile $pendingPath
    $stream = [IO.File]::OpenRead($pendingPath)
    try {
        $header = [byte[]]::new(8)
        if ($stream.Read($header, 0, 8) -ne 8 -or [BitConverter]::ToString($header) -ne 'D0-CF-11-E0-A1-B1-1A-E1') {
            throw 'The archive endpoint did not return a binary XLS file.'
        }
    } finally {
        $stream.Dispose()
    }
    try {
        [IO.File]::Move($pendingPath, $target)
    } catch [IO.IOException] {
        if (!(Test-Path -LiteralPath $target -PathType Leaf)) { throw }
    }
    Write-Output "Archived $([IO.Path]::GetFileName($target))."
} finally {
    if (Test-Path -LiteralPath $pendingPath) {
        Remove-Item -LiteralPath $pendingPath -ErrorAction SilentlyContinue
    }
}
