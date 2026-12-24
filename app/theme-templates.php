<?php
declare(strict_types=1);

namespace HybridCms\TemplateEngine;

require_once __DIR__ . '/theme-zeitspuren.php';

/**
 * Closed template catalogue. Designs remain the saved configuration key; a template
 * is a renderer contract, not another setting, content database, filename, or plugin.
 * Existing themes continue to use their existing native rendering and expert values.
 */
function family(string $design): string
{
    return $design === 'zeitspuren' ? 'zeitspuren' : 'native';
}

function description(string $design): string
{
    return family($design) === 'zeitspuren'
        ? 'Zeitspuren · Entdeckungsmagazin mit eigenen Startseiten-, Navigations-, Lese-, Chronik- und Archivtemplates'
        : 'Native CMS-Templates · volle Kompatibilität, bestehender Seitenaufbau und Expert-Einstellungen bleiben erhalten';
}

function activate(string $designClass): void
{
    // Do not activate if the approved stylesheet was missing. starterTheme only emits
    // the design token after resolving the local fixed catalogue asset.
    $tokens = preg_split('/\s+/', trim($designClass)) ?: [];
    $GLOBALS['cmsZeitspurenTemplate'] = in_array('design-zeitspuren', $tokens, true);
}

function header(string $name, string $links, bool $sticky): bool
{
    if (!\HybridCms\Zeitspuren\active()) { return false; }
    \HybridCms\Zeitspuren\header($name, $links, $sticky);
    return true;
}

function begin(bool $home, ?array $content, string $script): void
{
    if (\HybridCms\Zeitspuren\active()) {
        \HybridCms\Zeitspuren\openView(\HybridCms\Zeitspuren\viewKind($home, $content, $script), $content);
    }
}

function end(): void
{
    if (\HybridCms\Zeitspuren\active()) { \HybridCms\Zeitspuren\closeView(); }
}

/** Defaults offered to the expert editor, never overwrite stored settings. */
function expertDefaults(string $design, array $defaults): array
{
    if (family($design) !== 'zeitspuren') { return $defaults; }
    return array_replace($defaults, [
        'background'=>'#f5f0e5', 'surface'=>'#fffdf6', 'text'=>'#263137',
        'muted'=>'#515d60', 'heading'=>'#263137', 'link'=>'#8b442b', 'border'=>'#c4b8aa',
        'header_background'=>'#fffdf6', 'header_text'=>'#263137',
        'footer_background'=>'#283236', 'footer_text'=>'#fff8ea',
        'button_background'=>'#8b442b', 'button_text'=>'#ffffff',
        'font'=>'humanist', 'page_width'=>1340, 'font_size'=>17,
        'line_height'=>175, 'card_radius'=>14, 'heading_alignment'=>'left',
        'footer_mode'=>'static',
    ]);
}
