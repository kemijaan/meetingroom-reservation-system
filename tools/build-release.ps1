$ErrorActionPreference = 'Stop'
$project = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
. (Join-Path $PSScriptRoot 'LocalMariaDb.ps1')
$localRoot = Get-ReservationLocalRoot $project
$release = Join-Path $localRoot ('release-' + [guid]::NewGuid().ToString('N'))

# Serve only public/. Copy application code and upgrade tooling from known release directories.
$directories = @('app', 'app/Http', 'app/Repositories', 'app/Services', 'views', 'views/admin', 'views/reservations')
$files = @('public/index.php', 'public/assets/app.css', 'public/assets/app.js', 'public/assets/calendar.js',
    'public/assets/reservation-form.js',
    'bin/create-first-admin.php', 'bin/migrate.php', 'database/schema.sql', 'deployment/php.ini.example',
    'database/grants/reservation-inspector.sql.example')
foreach ($directory in $directories) {
    $source = Get-Item -LiteralPath (Join-Path $project $directory)
    if ($source.Attributes -band [IO.FileAttributes]::ReparsePoint) { throw "Unexpected release directory link: $directory" }
    foreach ($file in Get-ChildItem -LiteralPath $source.FullName -File -Filter '*.php') {
        if ($file.Name -match '^[A-Za-z][A-Za-z0-9_-]*\.php$') { $files += "$directory/$($file.Name)" }
    }
}
foreach ($file in Get-ChildItem -LiteralPath (Join-Path $project 'database/migrations') -File -Filter '*.sql') {
    if ($file.Name -match '^\d{3}_[a-z_]+\.sql$') { $files += "database/migrations/$($file.Name)" }
}
foreach ($relative in $files) {
    $source = Get-Item -LiteralPath (Join-Path $project $relative)
    $ancestor = $source
    while ($ancestor.FullName -ne $project) {
        if ($ancestor.Attributes -band [IO.FileAttributes]::ReparsePoint) { throw "Unexpected release path link: $relative" }
        $ancestor = if ($ancestor -is [IO.FileInfo]) { $ancestor.Directory } else { $ancestor.Parent }
    }
    $target = Join-Path $release $relative
    New-Item -Path (Split-Path -Parent $target) -ItemType Directory -Force | Out-Null
    Copy-Item -LiteralPath $source.FullName -Destination $target
}
Write-Output $release
