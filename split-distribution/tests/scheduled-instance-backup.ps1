$ErrorActionPreference = 'Stop'
$fixture = Join-Path ([IO.Path]::GetTempPath()) ('hybrid-cms-scheduled-test-' + [Guid]::NewGuid().ToString('N'))
$source = Join-Path $fixture 'instance'
$backups = Join-Path $fixture 'backups'
$hook = Join-Path $fixture 'maintenance.ps1'
$events = Join-Path $fixture 'events.txt'
$runner = Join-Path (Split-Path -Parent $PSScriptRoot) 'tools\scheduled-instance-backup.ps1'
$php = (Get-Command php -CommandType Application -ErrorAction SilentlyContinue | Select-Object -First 1).Source
if (-not $php) {
    $php = Join-Path $env:LOCALAPPDATA 'Programs\PHP\8.3\php.exe'
}
if (-not (Test-Path -LiteralPath $php -PathType Leaf)) { throw 'PHP für Sicherungstest nicht gefunden.' }
$shell = (Get-Process -Id $PID).Path

function Assert-Test([bool] $condition, [string] $message) {
    if (-not $condition) { throw $message }
}

try {
    foreach ($directory in @('public', 'core', 'content-data', 'private\config', 'private\state')) {
        $null = New-Item -ItemType Directory -Force -Path (Join-Path $source $directory)
    }
    $null = New-Item -ItemType Directory -Path $backups
    Set-Content -LiteralPath (Join-Path $source 'release-manifest.json') -Value '{}' -NoNewline
    Set-Content -LiteralPath (Join-Path $source 'private\state\content.sqlite') -Value 'fixture' -NoNewline
    @'
param([string] $Action, [string] $InstanceRoot)
$fixture = Split-Path -Parent $InstanceRoot
Add-Content -LiteralPath (Join-Path $fixture 'events.txt') -Value $Action
if (Test-Path -LiteralPath (Join-Path $fixture ("fail-" + $Action))) { exit 7 }
exit 0
'@ | Set-Content -LiteralPath $hook
    $args = @('-NoProfile', '-NonInteractive', '-File', $runner, '-InstanceRoot', $source,
        '-BackupParent', $backups, '-PhpPath', $php, '-MaintenanceHook', $hook)

    $output = & $shell @args 2>&1
    Assert-Test ($LASTEXITCODE -ne 0 -and -not (Test-Path -LiteralPath $events)) 'Ohne Zielbestätigung wurde der Hook gestartet.'
    $output = & $shell -NoProfile -NonInteractive -File $runner -InstanceRoot $source `
        -BackupParent (Join-Path $source 'private') -PhpPath $php -MaintenanceHook $hook `
        -ConfirmPrivateEncryptedStorage 2>&1
    Assert-Test ($LASTEXITCODE -ne 0 -and -not (Test-Path -LiteralPath $events)) `
        'Ein verschachteltes Sicherungsziel startete den Wartungs-Hook.'
    $output = & $shell @args -ConfirmPrivateEncryptedStorage 2>&1
    Assert-Test ($LASTEXITCODE -eq 0) "Erster Sicherungslauf fehlgeschlagen: $output"
    $output = & $shell @args -ConfirmPrivateEncryptedStorage 2>&1
    Assert-Test ($LASTEXITCODE -eq 0) "Zweiter Sicherungslauf fehlgeschlagen: $output"
    $copies = @(Get-ChildItem -LiteralPath $backups -Directory)
    Assert-Test ($copies.Count -eq 2) 'Sicherungen erhielten keine getrennten Ziele.'
    foreach ($copy in $copies) {
        Assert-Test ((Get-Content -LiteralPath (Join-Path $copy.FullName 'private\state\content.sqlite') -Raw) -eq 'fixture' -and
            -not (Test-Path -LiteralPath ($copy.FullName + '.incomplete'))) 'Sicherung ist unvollständig.'
    }
    Assert-Test ((Get-Content -LiteralPath $events -Raw).Trim() -eq
        "quiesce`nverify-offline`nresume`nquiesce`nverify-offline`nresume".Replace("`n", [Environment]::NewLine)) `
        'Wartungsaktionen wurden nicht in der vorgesehenen Reihenfolge ausgeführt.'

    Set-Content -LiteralPath (Join-Path $fixture 'fail-verify-offline') -Value ''
    $output = & $shell @args -ConfirmPrivateEncryptedStorage 2>&1
    Assert-Test ($LASTEXITCODE -ne 0 -and @(Get-ChildItem -LiteralPath $backups -Directory).Count -eq 2 -and
        (Get-Content -LiteralPath $events | Select-Object -Last 1) -eq 'resume') `
        'Bei fehlgeschlagener Offline-Prüfung wurde gesichert oder nicht wieder aufgenommen.'
    Remove-Item -LiteralPath (Join-Path $fixture 'fail-verify-offline')

    Set-Content -LiteralPath (Join-Path $fixture 'fail-quiesce') -Value ''
    $before = @(Get-Content -LiteralPath $events).Count
    $output = & $shell @args -ConfirmPrivateEncryptedStorage 2>&1
    $newEvents = @(Get-Content -LiteralPath $events | Select-Object -Skip $before)
    Assert-Test ($LASTEXITCODE -ne 0 -and $newEvents.Count -eq 2 -and
        $newEvents[0] -eq 'quiesce' -and $newEvents[1] -eq 'resume') `
        'Bei fehlgeschlagenem Anhalten wurde nicht sicher abgebrochen und wieder aufgenommen.'
    Remove-Item -LiteralPath (Join-Path $fixture 'fail-quiesce')

    Remove-Item -LiteralPath (Join-Path $source 'release-manifest.json')
    $output = & $shell @args -ConfirmPrivateEncryptedStorage 2>&1
    Assert-Test ($LASTEXITCODE -ne 0 -and (Get-Content -LiteralPath $events | Select-Object -Last 1) -eq 'resume') `
        'Bei fehlgeschlagener Sicherung wurde der Wartungszustand nicht wieder aufgenommen.'
    Set-Content -LiteralPath (Join-Path $source 'release-manifest.json') -Value '{}' -NoNewline

    Set-Content -LiteralPath (Join-Path $fixture 'fail-resume') -Value ''
    $output = & $shell @args -ConfirmPrivateEncryptedStorage 2>&1
    Assert-Test ($LASTEXITCODE -ne 0 -and ($output | Out-String) -match 'Wartungszustand prüfen' -and
        @(Get-ChildItem -LiteralPath $backups -Directory).Count -eq 3) `
        'Eine fehlgeschlagene Wiederaufnahme blieb unbemerkt.'
    Remove-Item -LiteralPath (Join-Path $fixture 'fail-resume')

    $sha = [Security.Cryptography.SHA256]::Create()
    try {
        $key = [BitConverter]::ToString($sha.ComputeHash([Text.Encoding]::UTF8.GetBytes(
            (Resolve-Path -LiteralPath $source).ProviderPath.TrimEnd('\').ToUpperInvariant()))).Replace('-', '')
    } finally { $sha.Dispose() }
    $mutex = [Threading.Mutex]::new($false, "Global\HybridCmsBackup-$key")
    try {
        Assert-Test $mutex.WaitOne(0) 'Testsperre konnte nicht erworben werden.'
        $before = @(Get-Content -LiteralPath $events).Count
        $output = & $shell @args -ConfirmPrivateEncryptedStorage 2>&1
        Assert-Test ($LASTEXITCODE -ne 0 -and @(Get-Content -LiteralPath $events).Count -eq $before) `
            'Ein überlappender Lauf startete den Wartungs-Hook.'
    } finally {
        $mutex.ReleaseMutex()
        $mutex.Dispose()
    }
    Write-Output 'Tests der automatisierten Sicherung bestanden.'
} finally {
    if (Test-Path -LiteralPath $fixture) { Remove-Item -LiteralPath $fixture -Recurse -Force }
}

# Several assertions deliberately run commands which fail. Propagate success after all passed.
exit 0
