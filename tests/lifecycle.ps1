param([Parameter(Mandatory = $true)][string]$WorkingDirectory)

. (Join-Path $PSScriptRoot '../tools/LocalMariaDb.ps1')
$lifecyclePath = Join-Path $WorkingDirectory 'lifecycle'
New-Item -Path $lifecyclePath -ItemType Directory | Out-Null

function Invoke-ReservationMariaShutdown($MariaDbBin, $ClientConfig, $LogBase, $TimeoutSeconds) {
    switch ($fixtureBehavior) {
        'client-failure' { throw 'Fixture shutdown client exited with code 3.' }
        'timeout' { return }
        default { New-Item -Path $fixtureSignal -ItemType File | Out-Null }
    }
}

foreach ($scenario in @('clean', 'early-exit', 'client-failure', 'timeout', 'crash-marker', 'nonzero-exit')) {
    $fixtureBehavior = $scenario
    $fixtureSignal = Join-Path $lifecyclePath ($scenario + '.signal')
    $log = Join-Path $lifecyclePath ($scenario + '.log')
    $exitCode = if ($scenario -in @('early-exit', 'nonzero-exit')) { 7 } else { 0 }
    $escapedSignal = $fixtureSignal.Replace("'", "''")
    $body = if ($scenario -eq 'early-exit') { 'exit 7' } else {
        "while (!(Test-Path -LiteralPath '$escapedSignal')) { Start-Sleep -Milliseconds 25 }`nexit $exitCode"
    }
    $encoded = [Convert]::ToBase64String([Text.Encoding]::Unicode.GetBytes($body))
    $worker = Start-Process -FilePath 'powershell.exe' -ArgumentList @('-NoProfile', '-EncodedCommand', $encoded) -WindowStyle Hidden -PassThru
    try {
        if ($scenario -eq 'early-exit' -and !$worker.WaitForExit(8000)) { throw 'Fixture did not exit.' }
        $line = if ($scenario -eq 'crash-marker') { 'Shutdown complete followed by exception 0x80000003' } else { 'Shutdown complete' }
        Set-Content -LiteralPath $log -Value $line -Encoding ascii
        $errorMessage = ''
        try {
            $timeout = if ($scenario -in @('client-failure', 'timeout')) { 1 } else { 8 }
            Stop-ReservationMariaDb $worker '' '' $log -TimeoutSeconds $timeout -Disposable
        } catch {
            $errorMessage = $_.Exception.Message
        }
        $expected = switch ($scenario) {
            'early-exit' { 'exited before shutdown' }
            'client-failure' { 'exit(ed)? with code 3' }
            'timeout' { 'Forced cleanup was required' }
            'crash-marker' { 'contains a crash' }
            'nonzero-exit' { 'mysqld exit code 7' }
            default { '' }
        }
        if (($expected -eq '' -and $errorMessage -ne '') -or ($expected -ne '' -and $errorMessage -notmatch $expected)) {
            throw "Unexpected lifecycle result for $scenario. $errorMessage"
        }
        if (!$worker.HasExited -or !(Test-Path -LiteralPath $log -PathType Leaf)) { throw "Fixture cleanup failed for $scenario." }
        Write-Host "PASS MariaDB lifecycle check $scenario"
    } finally {
        if (!$worker.HasExited) { Stop-Process -InputObject $worker -ErrorAction SilentlyContinue }
    }
}
