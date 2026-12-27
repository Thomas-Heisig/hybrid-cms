param(
    [ValidateRange(1024, 65535)]
    [int] $Port = 8080,
    [string] $PhpPath = $env:CMS_PHP_PATH
)

$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
$php = $PhpPath
if (-not $php) {
    $php = (Get-Command php -CommandType Application -ErrorAction SilentlyContinue | Select-Object -First 1).Source
}
if (-not $php) { $php = Join-Path $env:LOCALAPPDATA 'Programs\PHP\8.3\php.exe' }
if (-not (Test-Path -LiteralPath $php -PathType Leaf)) {
    throw 'PHP 8.3 nicht gefunden. Bitte PHP zum PATH hinzufügen oder -PhpPath angeben.'
}
if (Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue) {
    throw "Port $Port ist bereits belegt."
}

& $php (Join-Path $root 'core\bin\initialize-split-databases.php') $root
if ($LASTEXITCODE -ne 0) {
    throw 'Die Split-Datenbanken konnten nicht initialisiert werden.'
}
$env:CMS_INSTANCE_ROOT = $root
& $php (Join-Path $root 'core\bin\initialize-site.php')
if ($LASTEXITCODE -ne 0) {
    throw 'Die Website-Instanz konnte nicht initialisiert werden.'
}

Write-Output "Website lokal: http://127.0.0.1:$Port/"
Write-Output 'Beenden mit Ctrl+C.'
& $php -S "127.0.0.1:$Port" -t (Join-Path $root 'public')
exit $LASTEXITCODE
