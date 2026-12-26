<?php
declare(strict_types=1);

namespace HybridCms\Design;

require_once __DIR__ . '/design-expert.php';
require_once __DIR__ . '/theme-templates.php';

/** Only checked-in, neutral profiles can provide stylesheets. */
function presets(): array
{
    $labels = [
        'standard' => 'Standard · Ruhige Redaktion',
        'fantasy' => 'Fantasie · Geschichten und Kultur',
        'business' => 'Geschäftlich · Leistungen im Überblick',
        'expert' => 'Expert · Individuell gestalten',
        'modern' => 'Modern · Durchgängig mit Seitennavigation',
        '2027-ng' => '2027 NG · Typografie und Magazin',
        'klartext' => 'Klartext · Analysen und Zahlen',
        'werkbuch' => 'Werkbuch · Portfolio und Wissen',
        'pixelgarten' => 'Pixelgarten · Spielerisch und pastell',
        'analogspur' => 'Analogspur · Ruhig und körnig',
        'rahmenmagazin' => 'Rahmenmagazin · Redaktionell und gerahmt',
        'zeitspuren' => 'Zeitspuren · Entdeckungsmagazin und Museum',
        'heimatatlas' => 'Heimatatlas · Historisches Magazin',
    ];
    $result = [];
    foreach ($labels as $key => $label) {
        $result[$key] = ['label' => $label, 'class' => 'design-' . $key, 'stylesheet' => 'design-' . $key . '.css'];
    }
    return $result;
}

final class DesignPresetException extends \RuntimeException
{
}

function configuredKey(?string $preview = null): ?string
{
    $catalogue = presets();
    if (function_exists('hybridCmsSiteDesignChoice')) {
        return validKey(\hybridCmsSiteDesignChoice($preview), $catalogue);
    }
    return validKey($preview, $catalogue) ?? environmentKey($catalogue) ?? installedKey($catalogue);
}

/** @return array{key:string,label:string,class:string,stylesheet:?string} */
function selected(?string $preview = null): array
{
    $catalogue = presets();
    $key = configuredKey($preview);
    if ($key === null || !hasStylesheet($catalogue[$key])) {
        return ['key' => 'standard', 'label' => $catalogue['standard']['label'], 'class' => '', 'stylesheet' => null];
    }
    return ['key' => $key] + $catalogue[$key];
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

function readInstalledKey(array $catalogue): ?string
{
    return readInstalledState($catalogue)['preset'];
}

/** Strict, bounded read: unknown files remain untouched by the editor. */
function readInstalledState(array $catalogue): array
{
    try {
        $path = \starterPrivateFile('design-preset.json');
        if (!file_exists($path)) {
            return ['preset' => null, 'expert' => []];
        }
        $settings = \starterReadJson($path, 65536);
    } catch (\Throwable $problem) {
        throw new DesignPresetException('Die gespeicherte Designwahl kann nicht sicher gelesen werden.', 0, $problem);
    }
    $key = validKey($settings['preset'] ?? null, $catalogue);
    if ($key !== null && ($settings['schema'] ?? null) === 1 && count($settings) === 2) {
        return ['preset' => $key, 'expert' => []];
    }
    $expert = $settings['expert'] ?? null;
    if ($key === null || ($settings['schema'] ?? null) !== 2 || count($settings) !== 3 || !is_array($expert)
        || array_diff(array_keys($expert), array_keys($catalogue)) !== []) {
        throw new DesignPresetException('Die gespeicherte Designwahl hat ein unbekanntes Format.');
    }
    try {
        foreach ($expert as $name => $values) {
            $expert[$name] = \HybridCms\DesignExpert\normalize($values);
        }
    } catch (\InvalidArgumentException $problem) {
        throw new DesignPresetException('Gespeicherte Expert-Einstellungen sind ungültig.', 0, $problem);
    }
    return ['preset' => $key, 'expert' => $expert];
}

function revision(array $state): string
{
    return hash('sha256', json_encode($state, JSON_THROW_ON_ERROR));
}

function activeExpert(?string $preview = null): ?array
{
    // A site adapter keeps ownership of its existing private settings; never open a second editor.
    if (function_exists('hybridCmsSiteDesignEditor')) {
        return null;
    }
    try {
        $catalogue = presets();
        $key = configuredKey($preview);
        if ($key === null || !hasStylesheet($catalogue[$key])) { return null; }
        $state = readInstalledState($catalogue);
        $expert = $state['expert'][$key] ?? null;
        return ($expert['enabled'] ?? false) ? $expert : null;
    } catch (DesignPresetException $problem) {
        error_log('CMS design expert settings ignored: ' . get_class($problem));
        return null;
    }
}

function hasStylesheet(array $preset): bool
{
    $stylesheet = $preset['stylesheet'];
    return $stylesheet === null || \starterRegularLocalFile(
        dirname(__DIR__) . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'assets'
        . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $stylesheet),
    );
}

/** Disabling values keeps them available for later use. */
function applyExpertChoice(array $state, string $key, string $mode, array $input): array
{
    if ($mode === 'custom') {
        try {
            $state['expert'][$key] = \HybridCms\DesignExpert\fromInput($input + ['enabled' => '1'], $state['expert'][$key] ?? null)
                + ['advanced' => true];
        } catch (\InvalidArgumentException $problem) {
            throw new DesignPresetException($problem->getMessage(), 0, $problem);
        }
    } elseif ($mode === 'builtin' && isset($state['expert'][$key])) {
        $state['expert'][$key]['enabled'] = false;
    }
    $state['preset'] = $key;
    return $state;
}

function saveChoice(mixed $target, mixed $expected, mixed $expectedRevision = null, mixed $mode = 'keep', array $input = []): void
{
    $catalogue = presets();
    $key = validKey($target, $catalogue);
    if ($key === null || !hasStylesheet($catalogue[$key])) {
        throw new DesignPresetException('Bitte eine verfügbare Gestaltungsvorlage auswählen.');
    }
    if (!is_string($expected) || ($expected !== '' && validKey($expected, $catalogue) === null)
        || !in_array($mode, ['keep', 'custom', 'builtin'], true)) {
        throw new DesignPresetException('Bitte die aktuelle Seite neu laden.');
    }
    if (function_exists('hybridCmsSiteDesignEditor')) {
        throw new DesignPresetException('Die aktive Installation steuert diese Auswahl. Hier wird nichts gespeichert.');
    }
    if (environmentKey($catalogue) !== null) {
        throw new DesignPresetException('Die Servervorgabe ist aktiv. Im Browser wird nichts gespeichert.');
    }
    \starterLocked('design-preset.lock', LOCK_EX, static function () use ($catalogue, $key, $expected, $expectedRevision, $mode, $input): void {
        if (environmentKey($catalogue) !== null) {
            throw new DesignPresetException('Die Servervorgabe ist aktiv. Im Browser wird nichts gespeichert.');
        }
        $current = readInstalledState($catalogue);
        if (($current['preset'] ?? '') !== $expected
            || ($expectedRevision === null
                ? ($mode !== 'keep' || $current['expert'] !== [])
                : (!is_string($expectedRevision) || !hash_equals(revision($current), $expectedRevision)))) {
            throw new DesignPresetException('Die Auswahl wurde inzwischen geändert. Bitte neu laden.');
        }
        $next = applyExpertChoice($current, $key, $mode, $input);
        if ($next !== $current) {
            $settings = ['schema' => $next['expert'] === [] ? 1 : 2, 'preset' => $key];
            if ($next['expert'] !== []) {
                $settings['expert'] = $next['expert'];
            }
            \starterAtomicJson(\starterPrivateFile('design-preset.json'), $settings);
        }
    });
}
