param(
    [string]$PhpExecutable = 'C:/xampp/php/php.exe',
    [string]$MariaDbBin = 'C:/xampp/mysql/bin'
)

$ErrorActionPreference = 'Stop'
$projectRoot = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
. (Join-Path $projectRoot 'tools/LocalMariaDb.ps1')
$localRoot = Get-ReservationLocalRoot $projectRoot
$testRoot = Join-Path $localRoot ('test-' + [guid]::NewGuid().ToString('N'))
$dataDirectory = Join-Path $testRoot 'data'
$fixtureDirectory = Join-Path $testRoot 'uploads'
$clientConfig = Join-Path $testRoot 'client.ini'
$serverLog = Join-Path $testRoot 'server.log'
$server = $null
$problems = @()

try {
    New-Item -Path $fixtureDirectory -ItemType Directory -Force | Out-Null
    Copy-Item -LiteralPath (Join-Path $PSScriptRoot 'fixtures/1700000000_fictional-agenda.pdf') -Destination $fixtureDirectory
    & (Join-Path $PSScriptRoot 'lifecycle.ps1') -WorkingDirectory $testRoot

    $port = Get-ReservationLoopbackPort
    $password = [guid]::NewGuid().ToString('N') + [guid]::NewGuid().ToString('N')
    Initialize-ReservationMariaDb $MariaDbBin $dataDirectory $password
    Set-ReservationClientConfig $clientConfig $port $password
    $server = Start-ReservationMariaDb $MariaDbBin $dataDirectory $port $serverLog
    Wait-ReservationMariaDb $server $MariaDbBin $clientConfig $dataDirectory $port (Join-Path $testRoot 'startup')

    $env:RESERVATION_TEST_DATA_DIR = $dataDirectory
    $env:APP_ENV = 'test'
    $env:APP_TIMEZONE = 'Asia/Kuching'
    $env:APP_STORAGE_PATH = Join-Path $testRoot 'storage'
    $env:LEGACY_UPLOAD_PATH = $fixtureDirectory
    $env:UPLOAD_MAX_BYTES = '5242880'
    $env:SESSION_IDLE_SECONDS = '1800'
    $env:SESSION_ABSOLUTE_SECONDS = '28800'
    $env:SESSION_SECURE_COOKIE = 'true'
    $env:LOGIN_WINDOW_SECONDS = '900'
    $env:LOGIN_ACCOUNT_ATTEMPTS = '5'
    $env:LOGIN_IP_ATTEMPTS = '30'
    $env:PASSWORD_RESET_SECONDS = '900'
    $env:DB_HOST = '127.0.0.1'
    $env:DB_PORT = [string]$port
    $env:DB_SOCKET = ''
    $env:DB_USER = 'root'
    $env:DB_NAME = 'mysql'
    $env:DB_PASSWORD = $password
    $env:RESERVATION_TEST_RELEASE_ROOT = & (Join-Path $projectRoot 'tools/build-release.ps1')

    $pathFixture = Join-Path $testRoot 'private-paths'
    $junction = Join-Path $pathFixture 'logs'
    New-Item -Path (Join-Path $pathFixture 'other') -ItemType Directory -Force | Out-Null
    New-Item -Path $junction -ItemType Junction -Target (Join-Path $pathFixture 'other') | Out-Null

    try {
        & $PhpExecutable (Join-Path $PSScriptRoot 'run.php')
        if ($LASTEXITCODE -ne 0) { throw "PHP tests failed with exit code $LASTEXITCODE." }
    } finally {
        [IO.Directory]::Delete($junction, $false)
    }
} catch {
    $problems += $_.Exception.Message
} finally {
    if ($null -ne $server) {
        try {
            Stop-ReservationMariaDb $server $MariaDbBin $clientConfig $serverLog -Disposable
        } catch {
            $problems += $_.Exception.Message
        }
    }
    if (Test-Path -LiteralPath $clientConfig -PathType Leaf) {
        Remove-Item -LiteralPath $clientConfig -Force
    }
}

if ($problems.Count -gt 0) {
    throw (($problems -join "`n") + "`nTest diagnostics retained in $testRoot")
}
foreach ($transient in @('data', 'uploads', 'storage', 'private-paths')) {
    Remove-ReservationFixtureDirectory $testRoot $transient
}
Write-Host "Test suite and MariaDB shutdown passed. Logs retained in $testRoot"
