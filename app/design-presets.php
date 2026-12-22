<?php
declare(strict_types=1);

namespace HybridCms\Design;

/** All public themes are local and from this fixed catalogue. */
function presets(): array
{
    return [
        'standard' => ['label' => 'Standard · Ruhige Redaktion', 'class' => '', 'stylesheet' => null],
        'klartext' => ['label' => 'Klartext · Analysen und Zahlen', 'class' => 'design-klartext', 'stylesheet' => 'design-klartext.css'],
        'werkbuch' => ['label' => 'Werkbuch · Portfolio und Wissen', 'class' => 'design-werkbuch', 'stylesheet' => 'design-werkbuch.css'],
        'pixelgarten' => ['label' => 'Pixelgarten · Spielerisch und pastell', 'class' => 'design-pixelgarten', 'stylesheet' => 'design-pixelgarten.css'],
        'analogspur' => ['label' => 'Analogspur · Ruhig und körnig', 'class' => 'design-analogspur', 'stylesheet' => 'design-analogspur.css'],
        'rahmenmagazin' => ['label' => 'Rahmenmagazin · Redaktionell und gerahmt', 'class' => 'design-rahmenmagazin', 'stylesheet' => 'design-rahmenmagazin.css'],
    ];
}

final class DesignPresetException extends \RuntimeException
{
}

/** @return array{label:string,class:string,stylesheet:?string} */
function selected(?string $preview = null): array
{
    $catalogue = presets();
    $key = function_exists('hybridCmsSiteDesignChoice')
        ? validKey(\hybridCmsSiteDesignChoice($preview), $catalogue) ?? 'standard'
        : validKey($preview, $catalogue) ?? environmentKey($catalogue) ?? installedKey($catalogue) ?? 'standard';
    return $catalogue[$key];
}

function validKey(mixed $value, array $catalogue): ?string
{
    return is_string($value) && array_key_exists($value, $catalogue) ? $value : null;
}

function environmentKey(array $catalogue): ?string
{
    return validKey(getenv('CMS_DESIGN_PRESET'), $catalogue);
}

function installedKey(array $catalogue): ?string
{
    try {
        return readInstalledKey($catalogue);
    } catch (\Throwable $problem) {
        error_log('CMS design preset ignored: ' . get_class($problem));
        return null;
    }
}

/** Strict read for configuration writes: never replace an unreadable or newer-formatted file. */
function readInstalledKey(array $catalogue): ?string
{
    try {
        $path = \starterPrivateFile('design-preset.json');
        if (!file_exists($path)) {
            return null;
        }
        $settings = \starterReadJson($path, 512);
    } catch (\Throwable $problem) {
        throw new DesignPresetException('Die gespeicherte Designwahl kann nicht sicher gelesen werden.', 0, $problem);
    }
    $key = validKey($settings['preset'] ?? null, $catalogue);
    if (($settings['schema'] ?? null) !== 1 || count($settings) !== 2 || $key === null) {
        throw new DesignPresetException('Die gespeicherte Designwahl hat ein unbekanntes Format.');
    }
    return $key;
}

function hasStylesheet(array $preset): bool
{
    $stylesheet = $preset['stylesheet'];
    return $stylesheet === null || \starterRegularLocalFile(
        dirname(__DIR__) . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'assets'
        . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $stylesheet),
    );
}

function saveChoice(mixed $target, mixed $expected): void
{
    $catalogue = presets();
    $key = validKey($target, $catalogue);
    if ($key === null || !hasStylesheet($catalogue[$key])) {
        throw new DesignPresetException('Bitte eine verfügbare Gestaltungsvorlage auswählen.');
    }
    if (!is_string($expected) || ($expected !== '' && validKey($expected, $catalogue) === null)) {
        throw new DesignPresetException('Bitte die aktuelle Seite neu laden.');
    }
    if (environmentKey($catalogue) !== null) {
        throw new DesignPresetException('Die Servervorgabe ist aktiv. Im Browser wird nichts gespeichert.');
    }
    \starterLocked('design-preset.lock', LOCK_EX, static function () use ($catalogue, $key, $expected): void {
        if (environmentKey($catalogue) !== null) {
            throw new DesignPresetException('Die Servervorgabe ist aktiv. Im Browser wird nichts gespeichert.');
        }
        $current = readInstalledKey($catalogue);
        if (($current ?? '') !== $expected) {
            throw new DesignPresetException('Die Auswahl wurde inzwischen geändert. Bitte neu laden.');
        }
        if (($current ?? 'standard') !== $key) {
            \starterAtomicJson(\starterPrivateFile('design-preset.json'), ['schema' => 1, 'preset' => $key]);
        }
    });
}
