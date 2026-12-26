param(
    [Parameter(Mandatory = $true)]
    [string] $InstanceRoot,
    [Parameter(Mandatory = $true)]
    [string] $BackupParent,
    [Parameter(Mandatory = $true)]
    [string] $PhpPath,
    [Parameter(Mandatory = $true)]
    [string] $MaintenanceHook,
    [switch] $ConfirmPrivateEncryptedStorage
)

$ErrorActionPreference = 'Stop'
$mutex = $null
$locked = $false
$quiesceStarted = $false
$failure = $null
$resumeFailure = $null
try {
    if (-not $ConfirmPrivateEncryptedStorage) {
        throw 'Das externe, private und verschlüsselte Sicherungsziel muss ausdrücklich bestätigt werden.'
    }
    $root = (Resolve-Path -LiteralPath $InstanceRoot).ProviderPath
    $parent = (Resolve-Path -LiteralPath $BackupParent).ProviderPath
    $php = (Resolve-Path -LiteralPath $PhpPath).ProviderPath
    $hook = (Resolve-Path -LiteralPath $MaintenanceHook).ProviderPath
    $backupScript = Join-Path (Split-Path -Parent $PSScriptRoot) 'core\bin\create-instance-backup.php'
    if (-not (Test-Path -LiteralPath $root -PathType Container) -or
        -not (Test-Path -LiteralPath $parent -PathType Container) -or
        -not (Test-Path -LiteralPath $php -PathType Leaf) -or
        -not (Test-Path -LiteralPath $hook -PathType Leaf) -or
        -not (Test-Path -LiteralPath $backupScript -PathType Leaf)) {
        throw 'Instanz, Sicherungsziel, PHP, Wartungs-Hook oder Sicherungswerkzeug ist nicht verfügbar.'
    }
    $rootPrefix = $root.TrimEnd('\') + '\'
    $parentPrefix = $parent.TrimEnd('\') + '\'
    if ($parentPrefix.StartsWith($rootPrefix, [StringComparison]::OrdinalIgnoreCase)) {
        throw 'Das Sicherungsziel darf nicht innerhalb der Instanz liegen.'
    }

    $sha = [System.Security.Cryptography.SHA256]::Create()
    try {
        $bytes = [System.Text.Encoding]::UTF8.GetBytes($root.TrimEnd('\').ToUpperInvariant())
        $key = [BitConverter]::ToString($sha.ComputeHash($bytes)).Replace('-', '')
    } finally {
        $sha.Dispose()
    }
    $mutex = [System.Threading.Mutex]::new($false, "Global\HybridCmsBackup-$key")
    try {
        $locked = $mutex.WaitOne(0)
    } catch [System.Threading.AbandonedMutexException] {
        $locked = $true
        throw 'Ein vorheriger Sicherungslauf wurde unerwartet beendet. Wartungszustand und Sicherung prüfen.'
    }
    if (-not $locked) {
        throw 'Für diese Instanz läuft bereits eine automatische Sicherung.'
    }
    $shell = (Get-Process -Id $PID).Path
    $target = Join-Path $parent ('hybrid-cms-' + [DateTime]::UtcNow.ToString('yyyyMMddTHHmmssZ') + '-' +
        [Guid]::NewGuid().ToString('N'))

    $quiesceStarted = $true
    & $shell -NoProfile -NonInteractive -File $hook -Action 'quiesce' -InstanceRoot $root
    if ($LASTEXITCODE -ne 0) { throw "Der Wartungs-Hook konnte Schreibprozesse nicht anhalten (Exit $LASTEXITCODE)." }
    & $shell -NoProfile -NonInteractive -File $hook -Action 'verify-offline' -InstanceRoot $root
    if ($LASTEXITCODE -ne 0) { throw "Der Wartungs-Hook bestätigte den Offline-Zustand nicht (Exit $LASTEXITCODE)." }
    & $php $backupScript $root $target --confirm-stopped --confirm-encrypted-storage --confirm-private-target
    if ($LASTEXITCODE -ne 0) { throw "Die Sicherungserstellung ist fehlgeschlagen (Exit $LASTEXITCODE)." }
    Write-Output "Sicherung erstellt und verglichen: $target"
} catch {
    $failure = $_
} finally {
    if ($quiesceStarted) {
        try {
            & $shell -NoProfile -NonInteractive -File $hook -Action 'resume' -InstanceRoot $root
            if ($LASTEXITCODE -ne 0) { throw "Wiederaufnahme fehlgeschlagen (Exit $LASTEXITCODE)." }
        } catch {
            $resumeFailure = $_
        }
    }
    if ($locked) { $mutex.ReleaseMutex() }
    if ($null -ne $mutex) { $mutex.Dispose() }
}
if ($null -ne $failure) { [Console]::Error.WriteLine("Automatische Sicherung fehlgeschlagen: $failure") }
if ($null -ne $resumeFailure) { [Console]::Error.WriteLine("Wartungszustand prüfen: $resumeFailure") }
if ($null -ne $failure -or $null -ne $resumeFailure) { exit 1 }
