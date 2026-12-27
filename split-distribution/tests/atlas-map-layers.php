<?php
declare(strict_types=1);

$fixture = tempnam(sys_get_temp_dir(), 'cms-map-test');
if ($fixture === false) {
    throw new RuntimeException('Cannot create map test fixture.');
}

function splitSiteConfigFile(string $filename): string
{
    global $fixture;
    return $fixture;
}
function h(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

require_once dirname(__DIR__) . '/core/app/split-atlas-places.php';

function mapExpect(bool $value, string $message): void
{
    if (!$value) {
        throw new RuntimeException($message);
    }
}

function mapPage(string $slug, string $source, mixed $coordinates = [53.05, 8.55]): array
{
    $fields = [['field_key' => 'map_source', 'value' => $source], ['field_key' => 'adresse', 'value' => 'Öffentlicher Weg']];
    if (is_array($coordinates)) {
        $fields[] = ['field_key' => 'latitude', 'value' => $coordinates[0]];
        $fields[] = ['field_key' => 'longitude', 'value' => $coordinates[1]];
    }
    return ['slug' => $slug, 'title' => 'Test ' . $slug, 'role_key' => 'post', 'public_fields' => $fields];
}

try {
    $source = ['title' => 'Amtliche Testquelle CC BY 4.0', 'url' => 'https://example.org/source'];
    $config = [
        'schema_version' => 1,
        'bounds' => [8.4, 53.0, 8.7, 53.2],
        'image' => 'atlas-map-test.png',
        'image_source' => $source,
        'boundary_source' => $source,
        'regions' => [[
            'name' => 'Test-Gemarkung', 'label' => [8.55, 53.09],
            'polygons' => [[[[8.45, 53.03], [8.65, 53.03], [8.65, 53.1], [8.45, 53.03]]]],
        ]],
    ];
    mapExpect(splitAtlasMapConfigValid($config), 'Valid local map fixture rejected.');
    $bad = $config;
    $bad['image'] = '../private.png';
    mapExpect(!splitAtlasMapConfigValid($bad), 'Path traversal accepted.');
    $bad = $config;
    $bad['image_source']['url'] = 'javascript:alert(1)';
    mapExpect(!splitAtlasMapConfigValid($bad), 'Unsafe attribution URL accepted.');
    $bad = $config;
    $bad['regions'][0]['polygons'][0][0][1] = [9, 53.03];
    mapExpect(!splitAtlasMapConfigValid($bad), 'Boundary outside configured extent accepted.');
    $verified = mapPage('verified', 'Amtlicher Testquellenpunkt, keine Vermessung');
    $tentative = mapPage('tentative', 'Lage noch nicht unabhängig vermessen.', [53.06, 8.57]);
    $unknown = mapPage('unknown', '', [53.07, 8.58]);
    $invalid = mapPage('invalid', '', [123, 8.58]);
    mapExpect(!splitAtlasCoordinateIsTentative($verified) && splitAtlasCoordinateIsTentative($tentative)
        && splitAtlasCoordinateIsTentative($unknown), 'Source-aware coordinate classification failed.');
    mapExpect(splitAtlasPlaceCoordinates($invalid) === null, 'Invalid latitude accepted.');
    file_put_contents($fixture, json_encode($config, JSON_THROW_ON_ERROR));
    ob_start();
    splitRenderAtlasPlacesMap([$verified, $tentative, $unknown, $invalid], '&amp;sprache=de');
    $html = ob_get_clean();
    mapExpect(substr_count($html, '<svg ') === 1 && !str_contains($html, 'atlas-tentative-map'),
        'Verification lanes must share exactly one SVG coordinate frame.');
    mapExpect(str_contains($html, 'data-map-layer="verified"') && str_contains($html, 'data-map-layer="tentative"')
        && str_contains($html, 'data-atlas-layer="tentative" checked'), 'Toggleable verification lanes missing.');
    mapExpect(str_contains($html, 'data-map-layer="regions"') && str_contains($html, 'Test-Gemarkung')
        && str_contains($html, 'assets/atlas-map-test.png') && str_contains($html, 'data-atlas-layer="base" checked'),
        'Local official map layer, boundary and control not rendered.');
    mapExpect(str_contains($html, 'data-atlas-layer="streets"') && str_contains($html, 'Öffentlicher Weg'),
        'Optional public address labels not rendered.');
    mapExpect(!str_contains($html, 'seite=invalid') && !str_contains($html, 'src="https://'),
        'Invalid point or automatic remote request rendered.');
    mapExpect(str_contains($html, '3 von 4 Einträgen mit veröffentlichten Koordinaten: 1 mit Quellenangabe, 2 ungeprüft'),
        'Visible source/uncertain counts incorrect.');
    unlink($fixture);
    ob_start();
    splitRenderAtlasPlacesMap([$tentative]);
    $fallback = ob_get_clean();
    mapExpect(substr_count($fallback, '<svg ') === 1 && !str_contains($fallback, 'data-map-layer="base"')
        && str_contains($fallback, 'seite=tentative'), 'Tentative-only fallback must still have a map.');
    echo "Atlas Kartenebenen: OK\n";
} finally {
    if (is_file($fixture)) {
        unlink($fixture);
    }
}
