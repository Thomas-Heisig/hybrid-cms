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

/** @return array{label:string,class:string,stylesheet:?string} */
function selected(): array
{
    $catalogue = presets();
    $key = validKey(getenv('CMS_DESIGN_PRESET'), $catalogue) ?? installedKey($catalogue) ?? 'standard';
    return $catalogue[$key];
}

function validKey(mixed $value, array $catalogue): ?string
{
    return is_string($value) && array_key_exists($value, $catalogue) ? $value : null;
}

function installedKey(array $catalogue): ?string
{
    try {
        $path = \starterPrivateFile('design-preset.json');
        if (!is_file($path)) {
            return null;
        }
        $settings = \starterReadJson($path, 512);
        if (($settings['schema'] ?? null) !== 1 || count($settings) !== 2) {
            return null;
        }
        return validKey($settings['preset'] ?? null, $catalogue);
    } catch (\Throwable $problem) {
        error_log('CMS design preset ignored: ' . get_class($problem));
        return null;
    }
}
