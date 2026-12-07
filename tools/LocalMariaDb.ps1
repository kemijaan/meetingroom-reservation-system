function Get-ReservationLocalRoot([string]$ProjectRoot) {
    $path = Join-Path $ProjectRoot '.local'
    New-Item -Path $path -ItemType Directory -Force | Out-Null
    $item = Get-Item -LiteralPath $path -Force
    if ($item.FullName -ne $path -or ($item.Attributes -band [IO.FileAttributes]::ReparsePoint)) {
        throw 'The local database workspace must be a real directory inside the project.'
    }
    return $item.FullName
}

function Remove-ReservationFixtureDirectory([string]$Parent, [string]$Name) {
    if ($Name -notmatch '^[a-z0-9_-]+$') { throw 'Unexpected fixture directory name.' }
    $path = Join-Path $Parent $Name
    if (!(Test-Path -LiteralPath $path -PathType Container)) { return }
    $parentItem = Get-Item -LiteralPath $Parent -Force
    $item = Get-Item -LiteralPath $path -Force
    if ($item.FullName -ne $path -or $item.Parent.FullName -ne $parentItem.FullName -or
        ($item.Attributes -band [IO.FileAttributes]::ReparsePoint) -or
        ($parentItem.Attributes -band [IO.FileAttributes]::ReparsePoint)) {
        throw 'The fixture directory could not be verified for cleanup.'
    }
    Remove-Item -LiteralPath $item.FullName -Recurse -Force -ErrorAction Stop
}

function Get-ReservationLoopbackPort {
    $listener = [Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback, 0)
    try {
        $listener.Start()
        return $listener.LocalEndpoint.Port
    } finally {
        $listener.Stop()
    }
}

function Set-ReservationClientConfig([string]$Path, [int]$Port, [string]$Password) {
    if ($Password -notmatch '^[a-f0-9]{32,64}$') { throw 'Invalid generated database credential.' }
    @('[client]', 'protocol=tcp', 'host=127.0.0.1', "port=$Port", 'user=root', "password=$Password") |
        Set-Content -LiteralPath $Path -Encoding ascii
}

function Initialize-ReservationMariaDb([string]$MariaDbBin, [string]$DataDirectory, [string]$Password) {
    & (Join-Path $MariaDbBin 'mysql_install_db.exe') "--datadir=$DataDirectory" "--password=$Password" --silent
    if ($LASTEXITCODE -ne 0) { throw 'Failed to initialize the isolated MariaDB data directory.' }
}

function Start-ReservationMariaDb([string]$MariaDbBin, [string]$DataDirectory, [int]$Port, [string]$ServerLog) {
    $directory = Get-Item -LiteralPath $DataDirectory -Force
    if (($directory.Attributes -band [IO.FileAttributes]::ReparsePoint) -or !$directory.PSIsContainer) {
        throw 'The database data directory must be a real local directory.'
    }
    $arguments = @('--no-defaults', "--datadir=`"$DataDirectory`"", '--bind-address=127.0.0.1',
        "--port=$Port", '--console', '--innodb-buffer-pool-size=128M',
        '--innodb-flush-method=normal', '--skip-innodb-use-native-aio')
    $process = Start-Process -FilePath (Join-Path $MariaDbBin 'mysqld.exe') -ArgumentList $arguments -WindowStyle Hidden `
        -PassThru -RedirectStandardError $ServerLog -RedirectStandardOutput "$ServerLog.stdout.log"
    $null = $process.Handle
    return $process
}

function Invoke-ReservationClient([string]$Executable, [string]$ClientConfig, [string[]]$Arguments,
    [string]$LogBase, [int]$TimeoutSeconds = 10, [string]$InputFile = '') {
    $argsForProcess = @("--defaults-file=$ClientConfig", '--connect-timeout=2') + $Arguments
    $quoted = ($argsForProcess | ForEach-Object { '"' + $_.Replace('"', '\"') + '"' }) -join ' '
    $start = [Diagnostics.ProcessStartInfo]::new($Executable, $quoted)
    $start.UseShellExecute = $false
    $start.CreateNoWindow = $true
    $start.RedirectStandardOutput = $true
    $start.RedirectStandardError = $true
    $start.RedirectStandardInput = $InputFile -ne ''
    $client = [Diagnostics.Process]::Start($start)
    $timer = [Diagnostics.Stopwatch]::StartNew()
    $output = $client.StandardOutput.ReadToEndAsync()
    $errors = $client.StandardError.ReadToEndAsync()
    try {
        if ($start.RedirectStandardInput) {
            $inputStream = [IO.File]::OpenRead($InputFile)
            try {
                $piping = $inputStream.CopyToAsync($client.StandardInput.BaseStream)
                if (!$piping.Wait($TimeoutSeconds * 1000)) { throw 'MariaDB client timed out reading its input.' }
            } finally {
                $inputStream.Dispose()
                $client.StandardInput.Close()
            }
        }
        $remaining = [Math]::Max(0, ($TimeoutSeconds * 1000) - $timer.ElapsedMilliseconds)
        if (!$client.WaitForExit([int]$remaining)) { throw "MariaDB client timed out. See $LogBase.err.log." }
        if ($client.ExitCode -ne 0) { throw "MariaDB client exited with code $($client.ExitCode). See $LogBase.err.log." }
        return $output.GetAwaiter().GetResult()
    } finally {
        if (!$client.HasExited) {
            Stop-Process -InputObject $client -ErrorAction SilentlyContinue
            $client.WaitForExit(5000) | Out-Null
        }
        if ($output.Status -eq 'RanToCompletion') {
            [IO.File]::WriteAllText("$LogBase.out.log", $output.GetAwaiter().GetResult())
        }
        if ($errors.Status -eq 'RanToCompletion') {
            [IO.File]::WriteAllText("$LogBase.err.log", $errors.GetAwaiter().GetResult())
        }
        $client.Dispose()
    }
}

function Wait-ReservationMariaDb([Diagnostics.Process]$Server, [string]$MariaDbBin, [string]$ClientConfig,
    [string]$DataDirectory, [int]$Port, [string]$LogBase) {
    $bound = $false
    for ($attempt = 0; $attempt -lt 60 -and !$Server.HasExited; $attempt++) {
        $socket = [Net.Sockets.TcpClient]::new()
        try {
            $socket.Connect('127.0.0.1', $Port)
            $bound = $true
            break
        } catch [Net.Sockets.SocketException] {
            Start-Sleep -Milliseconds 250
        } finally {
            $socket.Dispose()
        }
    }
    if (!$bound -or $Server.HasExited) { throw 'The isolated MariaDB process did not start.' }
    $output = Invoke-ReservationClient (Join-Path $MariaDbBin 'mysql.exe') $ClientConfig `
        @('--batch', '--skip-column-names', '--raw', '--execute=SELECT @@datadir') $LogBase
    $actual = (Get-Item -LiteralPath $output.Trim()).FullName.TrimEnd('\', '/')
    $expected = (Get-Item -LiteralPath $DataDirectory).FullName.TrimEnd('\', '/')
    if ($Server.HasExited -or $actual -ne $expected) {
        throw 'The MariaDB server did not identify the expected isolated data directory.'
    }
}

function Invoke-ReservationMariaShutdown([string]$MariaDbBin, [string]$ClientConfig, [string]$LogBase, [int]$TimeoutSeconds) {
    Invoke-ReservationClient (Join-Path $MariaDbBin 'mysqladmin.exe') $ClientConfig @('shutdown') $LogBase $TimeoutSeconds | Out-Null
}

function Stop-ReservationMariaDb([Diagnostics.Process]$Server, [string]$MariaDbBin, [string]$ClientConfig,
    [string]$ServerLog, [int]$TimeoutSeconds = 60, [switch]$Disposable) {
    $problems = @()
    $timer = [Diagnostics.Stopwatch]::StartNew()
    if ($Server.HasExited) {
        $problems += 'mysqld exited before shutdown was requested.'
    } else {
        try {
            Invoke-ReservationMariaShutdown $MariaDbBin $ClientConfig "$ServerLog.shutdown" $TimeoutSeconds
        } catch {
            $problems += $_.Exception.Message
        }
        $remaining = [Math]::Max(0, ($TimeoutSeconds * 1000) - $timer.ElapsedMilliseconds)
        if (!$Server.WaitForExit([int]$remaining)) {
            $problems += "mysqld did not stop within $TimeoutSeconds seconds."
            if ($Disposable -and !$Server.HasExited) {
                try {
                    Stop-Process -InputObject $Server -ErrorAction Stop
                    $Server.WaitForExit(5000) | Out-Null
                    $problems += 'Forced cleanup was required for the disposable mysqld process.'
                } catch {
                    $problems += 'The disposable mysqld process could not be stopped.'
                }
            }
        }
    }
    if ($Server.HasExited -and $null -eq $Server.ExitCode) {
        $problems += 'The mysqld exit code could not be read.'
    } elseif ($Server.HasExited -and $Server.ExitCode -ne 0) {
        $problems += ('mysqld exit code {0} (0x{0:X8}).' -f $Server.ExitCode)
    }
    if (!(Test-Path -LiteralPath $ServerLog -PathType Leaf)) {
        $problems += 'The MariaDB server log is missing.'
    } else {
        $serverLogs = @($ServerLog)
        if (Test-Path -LiteralPath "$ServerLog.stdout.log" -PathType Leaf) { $serverLogs += "$ServerLog.stdout.log" }
        if (!(Select-String -LiteralPath $serverLogs -Pattern 'Shutdown complete' -List)) {
            $problems += 'The server log has no clean shutdown confirmation.'
        }
        if (Select-String -LiteralPath $serverLogs -Pattern '0x80000003|assertion failure|got exception|got signal|marked as crashed|retry attempts for writing partial data failed' -List) {
            $problems += 'The server log contains a crash, assertion, or storage error.'
        }
    }
    if ($problems.Count -gt 0) {
        throw (($problems -join ' ') + " Diagnostics: $ServerLog")
    }
}
