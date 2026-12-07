param(
    [string]$PhpExecutable = 'C:/xampp/php/php.exe',
    [string]$MariaDbBin = 'C:/xampp/mysql/bin',
    [ValidateRange(1024, 65535)][int]$Port = 8080,
    [switch]$SmokeTest,
    [switch]$BrowserTest
)

$ErrorActionPreference = 'Stop'
$project = (Resolve-Path -LiteralPath $PSScriptRoot).Path
. (Join-Path $project 'tools/LocalMariaDb.ps1')
$localRoot = Get-ReservationLocalRoot $project
if ($SmokeTest -and $BrowserTest) { throw 'Choose either the launcher smoke test or the browser workflow.' }
$disposable = $SmokeTest -or $BrowserTest
if ($BrowserTest -and !(Test-Path -LiteralPath (Join-Path $project 'tests/browser/node_modules/playwright-core'))) {
    throw 'Install the browser test tools first with npm ci --prefix tests/browser.'
}
if ($disposable -and !$PSBoundParameters.ContainsKey('Port')) { $Port = Get-ReservationLoopbackPort }
$name = if ($BrowserTest) { 'browser-review-' + [guid]::NewGuid().ToString('N') }
    elseif ($SmokeTest) { 'launcher-test-' + [guid]::NewGuid().ToString('N') } else { 'development' }
$workspace = Join-Path $localRoot $name
New-Item -Path $workspace -ItemType Directory -Force | Out-Null
if ((Get-Item -LiteralPath $workspace -Force).Attributes -band [IO.FileAttributes]::ReparsePoint) {
    throw 'The development workspace must be a real directory.'
}
$lease = [IO.File]::Open((Join-Path $workspace 'run.lock'), 'OpenOrCreate', 'ReadWrite', 'None')
$data = Join-Path $workspace 'data'
$credentialsPath = Join-Path $workspace 'credentials.json'
$clientConfig = Join-Path $workspace 'client.ini'
$stamp = [guid]::NewGuid().ToString('N')
$serverLog = Join-Path $workspace "database-$stamp.log"
$setupLog = Join-Path $workspace "setup-$stamp"
$server = $null
$phpServer = $null
$problems = @()

try {
    $isNew = !(Test-Path -LiteralPath $credentialsPath -PathType Leaf)
    if ($isNew) {
        if (Test-Path -LiteralPath $data) { throw 'The local data directory already exists without its credentials file.' }
        $credentials = @{
            root = [guid]::NewGuid().ToString('N') + [guid]::NewGuid().ToString('N')
            app = [guid]::NewGuid().ToString('N') + [guid]::NewGuid().ToString('N')
        }
        $credentials | ConvertTo-Json | Set-Content -LiteralPath $credentialsPath -Encoding ascii
        Initialize-ReservationMariaDb $MariaDbBin $data $credentials.root
    } else {
        $credentials = Get-Content -LiteralPath $credentialsPath -Raw | ConvertFrom-Json
        if ($credentials.root -notmatch '^[a-f0-9]{64}$' -or $credentials.app -notmatch '^[a-f0-9]{64}$' -or
            !(Test-Path -LiteralPath (Join-Path $data 'mysql') -PathType Container)) {
            throw 'The local development database is incomplete. Keep the files and review the development logs.'
        }
    }

    $databasePort = Get-ReservationLoopbackPort
    if ($databasePort -eq $Port) { $databasePort = Get-ReservationLoopbackPort }
    Set-ReservationClientConfig $clientConfig $databasePort $credentials.root
    $server = Start-ReservationMariaDb $MariaDbBin $data $databasePort $serverLog
    Wait-ReservationMariaDb $server $MariaDbBin $clientConfig $data $databasePort (Join-Path $workspace "startup-$stamp")
    $mysql = Join-Path $MariaDbBin 'mysql.exe'
    $schemaCount = Invoke-ReservationClient $mysql $clientConfig @('-N', '-B', "--execute=SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'reservation_dev'") $setupLog
    if ([int]$schemaCount.Trim() -eq 0) {
        Invoke-ReservationClient $mysql $clientConfig @('--execute=CREATE DATABASE IF NOT EXISTS reservation_dev CHARACTER SET utf8mb4') $setupLog | Out-Null
        Invoke-ReservationClient $mysql $clientConfig @('--database=reservation_dev') $setupLog 20 (Join-Path $project 'database/schema.sql') | Out-Null
        $setupSql = "INSERT INTO rooms (name, capacity) VALUES ('Bilik Contoh A', 10), ('Bilik Contoh B', 20)"
        Invoke-ReservationClient $mysql $clientConfig @('--database=reservation_dev', "--execute=$setupSql") $setupLog | Out-Null
    }
    $schema = Invoke-ReservationClient $mysql $clientConfig @('--database=reservation_dev', '-N', '-B',
        "--execute=SELECT COUNT(*) FROM schema_migrations WHERE version = '006_reservation_management' AND applied_at IS NOT NULL") $setupLog
    if ($schema.Trim() -ne '1') { throw 'The dedicated development schema requires migration before starting the web server.' }
    $setupAccount = "CREATE USER IF NOT EXISTS 'reservation_local'@'localhost' IDENTIFIED BY '$($credentials.app)'; " +
        "GRANT SELECT, INSERT, UPDATE, DELETE ON reservation_dev.* TO 'reservation_local'@'localhost'"
    Invoke-ReservationClient $mysql $clientConfig @("--execute=$setupAccount") $setupLog | Out-Null

    $env:APP_ENV = 'development'
    $env:APP_TIMEZONE = 'Asia/Kuching'
    $env:APP_STORAGE_PATH = Join-Path $workspace 'storage'
    $env:LEGACY_UPLOAD_PATH = Join-Path $workspace 'legacy-uploads'
    $env:SESSION_SECURE_COOKIE = 'false'
    $env:UPLOAD_MAX_BYTES = '5242880'
    $env:DB_HOST = '127.0.0.1'
    $env:DB_PORT = [string]$databasePort
    $env:DB_SOCKET = ''
    $env:DB_NAME = 'reservation_dev'
    $env:DB_USER = 'reservation_local'
    $env:DB_PASSWORD = $credentials.app

    $accounts = Invoke-ReservationClient $mysql $clientConfig @('--database=reservation_dev', '-N', '-B', '--execute=SELECT COUNT(*) FROM admin_accounts') $setupLog
    if ($accounts.Trim() -eq '0') {
        $initialPassword = [guid]::NewGuid().ToString('N')
        $initialPassword | & $PhpExecutable (Join-Path $project 'bin/create-first-admin.php') 'admin@example.test' 'Pentadbir Tempatan'
        if ($LASTEXITCODE -ne 0) { throw 'Could not create the local development administrator.' }
        if (!$disposable) { Write-Host "Local administrator admin@example.test initial password $initialPassword" }
    }

    $publicPath = Join-Path $project 'public'
    $uploadTemp = Join-Path $workspace 'storage/upload-temp'
    New-Item -Path $uploadTemp -ItemType Directory -Force | Out-Null
    $phpArguments = @('-d', 'display_errors=0', '-d', 'display_startup_errors=0', '-d', "upload_tmp_dir=`"$uploadTemp`"",
        '-d', 'upload_max_filesize=5M', '-d', 'post_max_size=6M',
        '-d', 'max_file_uploads=1', '-d', 'session.upload_progress.enabled=0', '-S', "127.0.0.1:$Port", '-t', "`"$publicPath`"")
    $phpServer = Start-Process -FilePath $PhpExecutable -ArgumentList $phpArguments -WindowStyle Hidden -PassThru `
        -RedirectStandardOutput (Join-Path $workspace "php-$stamp.out.log") -RedirectStandardError (Join-Path $workspace "php-$stamp.err.log")
    $url = "http://127.0.0.1:$Port/"
    $ready = $false
    for ($attempt = 0; $attempt -lt 12 -and !$phpServer.HasExited; $attempt++) {
        try {
            $response = Invoke-WebRequest -Uri $url -UseBasicParsing -TimeoutSec 2
            $ready = $response.StatusCode -eq 200 -and $response.Content.Contains('Mohon tempahan bilik')
            if ($ready) { break }
        } catch {
            Start-Sleep -Milliseconds 250
        }
    }
    if (!$ready -or $phpServer.HasExited -or $server.HasExited) { throw "Development startup failed. See logs in $workspace." }

    if ($BrowserTest) {
        $env:RESERVATION_BROWSER_URL = $url
        $env:RESERVATION_BROWSER_PASSWORD = $initialPassword
        $env:RESERVATION_BROWSER_OUTPUT = Join-Path $workspace 'screenshots'
        try {
            & node (Join-Path $project 'tests/browser/verify.mjs')
            if ($LASTEXITCODE -ne 0) { throw 'The browser workflow failed.' }
        } finally {
            Remove-Item Env:RESERVATION_BROWSER_URL, Env:RESERVATION_BROWSER_PASSWORD, Env:RESERVATION_BROWSER_OUTPUT
        }
    } elseif ($SmokeTest) {
        $login = Invoke-WebRequest -Uri "${url}?page=login" -UseBasicParsing -SessionVariable browser -TimeoutSec 5
        if ($login.Content -notmatch 'name="csrf_token" value="([a-f0-9]{64})"') { throw 'Missing login token in launcher test.' }
        $signedIn = Invoke-WebRequest -Uri "${url}?page=login" -Method Post -UseBasicParsing -WebSession $browser -TimeoutSec 5 `
            -Body @{ csrf_token = $Matches[1]; email = 'admin@example.test'; password = $initialPassword; destination = 'overview' }
        if (!$signedIn.Content.Contains('Permohonan menunggu')) { throw 'Launcher administrator sign-in failed.' }
    } else {
        Write-Host "Development server ready at $url. Press Ctrl+C to stop."
        while (!$phpServer.HasExited -and !$server.HasExited) { Start-Sleep -Milliseconds 300 }
        throw 'A development server process exited unexpectedly.'
    }
} catch {
    $problems += $_.Exception.Message
} finally {
    if ($null -ne $phpServer -and !$phpServer.HasExited) {
        Stop-Process -InputObject $phpServer -ErrorAction SilentlyContinue
        $phpServer.WaitForExit(5000) | Out-Null
    }
    if ($null -ne $server) {
        try {
            Stop-ReservationMariaDb $server $MariaDbBin $clientConfig $serverLog -Disposable:$disposable
        } catch {
            $problems += $_.Exception.Message
        }
    }
    if (($null -eq $server -or $server.HasExited) -and (Test-Path -LiteralPath $clientConfig -PathType Leaf)) {
        Remove-Item -LiteralPath $clientConfig -Force
    }
    $lease.Dispose()
}
if ($problems.Count -gt 0) { throw (($problems -join "`n") + "`nLogs: $workspace") }
if ($disposable) {
    foreach ($transient in @('data', 'storage')) { Remove-ReservationFixtureDirectory $workspace $transient }
    Remove-Item -LiteralPath $credentialsPath -Force
    if ($BrowserTest) { Write-Host "Browser workflow and database shutdown passed. Screenshots: $workspace\screenshots" }
    else { Write-Host "Local launcher smoke test and database shutdown passed. Logs: $workspace" }
}
