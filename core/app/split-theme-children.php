<?php
declare(strict_types=1);

require_once __DIR__ . '/split-content-layout.php';

/**
 * Site-owned child templates select the existing parent's complete renderer.
 * Profiles are data, not PHP, HTML, new template paths or executable extensions.
 */
const SPLIT_THEME_CHILD_LIMIT = 32;
const SPLIT_THEME_CHILD_BYTES = 65536;
const SPLIT_THEME_CHILD_PARENT = 'parent';

function splitThemeChildReferenceValid(string $value): bool
{
    return $value === SPLIT_THEME_CHILD_PARENT
        || preg_match('/\A[a-z][a-z0-9-]{0,62}@[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}\z/D', $value) === 1;
}

/** Validate independently of the filesystem, using only existing parent's supported fields. */
function splitThemeValidateChildren(array $data, string $siteId, array $parents): array
{
    if (count($data) !== 3 || ($data['schema_version'] ?? null) !== 1 || ($data['site_id'] ?? null) !== $siteId
        || !is_array($data['profiles'] ?? null) || !array_is_list($data['profiles'])
        || count($data['profiles']) > SPLIT_THEME_CHILD_LIMIT) {
        throw new InvalidArgumentException('Ungültiger Kindvorlagen-Katalog.');
    }
    $result = [];
    foreach ($data['profiles'] as $profile) {
        if (!is_array($profile) || count($profile) !== 6
            || !is_string($profile['id'] ?? null) || !is_string($profile['version'] ?? null)
            || !is_string($profile['name'] ?? null) || trim($profile['name']) === ''
            || strlen($profile['name']) > 120 || !mb_check_encoding($profile['name'], 'UTF-8')
            || preg_match('/[\x00-\x1f\x7f]/', $profile['name']) === 1
            || !is_string($profile['extends'] ?? null) || !isset($parents[$profile['extends']])
            || !is_array($profile['defaults'] ?? null) || !is_array($profile['layouts'] ?? null)) {
            throw new InvalidArgumentException('Ungültige Kindvorlage oder unbekannte Basisvorlage.');
        }
        $reference = $profile['id'] . '@' . $profile['version'];
        $parent = $profile['extends'];
        if (!splitThemeChildReferenceValid($reference) || $profile['id'] === SPLIT_THEME_CHILD_PARENT
            || isset($result[$reference]) || array_key_exists('child_template', $profile['defaults'])
            || !splitThemeSettingsValid($profile['defaults'], $parents[$parent]['config_schema'])) {
            throw new InvalidArgumentException('Ungültige, doppelte oder nicht kompatible Kindvorlage.');
        }
        foreach ($profile['layouts'] as $role => $layout) {
            if (!is_string($role) || !isset(splitContentTypeLabels()[$role])
                || !is_string($layout) || !isset(SPLIT_CONTENT_LAYOUT_TYPES[$layout])) {
                throw new InvalidArgumentException('Nicht unterstützte Kindvorlagen-Seitendarstellung.');
            }
        }
        $result[$reference] = $profile;
    }
    ksort($result);
    return $result;
}

/** Missing, damaged or withdrawn optional profiles must not take existing sites offline. */
function splitThemeReadChildren(array $parents): array
{
    $path = splitSiteConfigFile('theme-child-templates.json');
    if (!file_exists($path) && !is_link($path)) {
        return ['profiles' => [], 'invalid' => false, 'revision' => hash('sha256', 'missing')];
    }
    try {
        if (is_link($path) || !is_file($path) || !is_readable($path)) {
            throw new InvalidArgumentException('Unsicherer Kindvorlagen-Katalog.');
        }
        $bytes = file_get_contents($path, false, null, 0, SPLIT_THEME_CHILD_BYTES + 1);
        if ($bytes === false || strlen($bytes) > SPLIT_THEME_CHILD_BYTES) {
            throw new InvalidArgumentException('Kindvorlagen-Katalog ist zu groß oder nicht lesbar.');
        }
        $data = json_decode($bytes, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new InvalidArgumentException('Ungültiger Kindvorlagen-Katalog.');
        }
        return ['profiles' => splitThemeValidateChildren($data, splitSiteConfig()['site_id'], $parents),
            'invalid' => false, 'revision' => hash('sha256', "file\0" . $bytes)];
    } catch (InvalidArgumentException | JsonException $error) {
        error_log('Kindvorlagen-Katalog ungültig: die Basisvorlagen bleiben verfügbar.');
        return ['profiles' => [], 'invalid' => true, 'revision' => ''];
    }
}

function splitThemeChildForSettings(array $theme, array $stored): ?array
{
    $reference = $stored['child_template'] ?? SPLIT_THEME_CHILD_PARENT;
    return $theme['child_templates'][$reference] ?? null;
}

/** Parent default < installed child profile < explicit site override. */
function splitThemeLayeredOverrides(array $theme, array $stored): array
{
    $child = splitThemeChildForSettings($theme, $stored);
    return array_replace($child['defaults'] ?? [], $stored);
}

/** Apply only to the visible presentation. Do not write layouts into a content revision. */
function splitThemeChildLayout(?string $themeId, string $role, ?array $explicit): ?array
{
    if ($explicit !== null || $themeId === null) {
        return $explicit;
    }
    $theme = splitThemeCatalog()[$themeId] ?? null;
    if ($theme === null || $theme['child_templates'] === []) {
        return null;
    }
    $child = splitThemeChildForSettings($theme, splitThemePresentationStored($themeId, $theme));
    $type = $child['layouts'][$role] ?? null;
    if ($type === null) {
        return null;
    }
    $bibliography = $type === 'bibliografie';
    return ['type' => $type, 'intro' => '', 'search' => $bibliography,
        'letters' => $bibliography, 'abbreviations' => $bibliography];
}

/** Create a new, immutable version from the parent's current effective overrides.
 * The saved profile does not select itself or alter the base/child settings.
 */
function splitSaveThemeChildTemplate(
    string $parent, string $id, string $name, string $version, array $layouts,
    string $expectedCatalog, string $expectedSettings, string $actor, ?array $draftOverrides = null
): void {
    $siteId = splitSiteConfig()['site_id'];
    $cms = splitCmsDatabase();
    splitAssertAdminActor($cms, $siteId, $actor);
    $reference = $id . '@' . $version;
    if (!splitThemeChildReferenceValid($reference)) {
        throw new InvalidArgumentException('Ungültige Kennung oder Version der Kindvorlage.');
    }
    $layouts = array_filter($layouts, static fn($value): bool => $value !== '');
    splitAtomicSiteConfigUpdate(splitSiteConfigFile('theme-child-templates.json'), 'theme-child-templates',
        static function () use ($parent, $id, $name, $version, $layouts, $reference, $expectedCatalog,
            $expectedSettings, $siteId, $cms, $actor, $draftOverrides): string {
            $catalog = splitThemeCatalog();
            $theme = $catalog[$parent] ?? null;
            if ($theme === null || $theme['child_templates_invalid']
                || !hash_equals($theme['child_templates_revision'], $expectedCatalog)) {
                throw new InvalidArgumentException('Kindvorlagen-Katalog wurde geändert oder ist ungültig. Bitte neu laden.');
            }
            $allSettings = splitThemeSettings();
            if (!hash_equals(splitThemeSettingsRevision($allSettings), $expectedSettings)) {
                throw new InvalidArgumentException('Theme-Einstellungen wurden geändert. Bitte neu laden.');
            }
            $profiles = [];
            foreach ($catalog as $entry) {
                $profiles += $entry['child_templates'];
            }
            if (isset($profiles[$reference])) {
                throw new InvalidArgumentException('Diese Kindvorlagen-Version existiert bereits. Bitte eine neue Version wählen.');
            }
            $defaults = $draftOverrides ?? splitThemeLayeredOverrides($theme, $allSettings[$parent] ?? []);
            unset($defaults['child_template']);
            $profiles[$reference] = ['id' => $id, 'name' => trim($name), 'version' => $version, 'extends' => $parent,
                'defaults' => $defaults, 'layouts' => $layouts];
            $data = ['schema_version' => 1, 'site_id' => $siteId, 'profiles' => array_values($profiles)];
            splitThemeValidateChildren($data, $siteId, $catalog);
            $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
            if (strlen($json) > SPLIT_THEME_CHILD_BYTES) {
                throw new InvalidArgumentException('Der Kindvorlagen-Katalog ist zu groß.');
            }
            splitRecordAudit($cms, $siteId, $actor, 'theme.child_template_create_requested', 'theme', $parent,
                ['reference' => $reference], gmdate('Y-m-d\TH:i:s\Z'));
            return $json;
        }, static function () use ($cms, $siteId, $actor, $parent, $reference): void {
            splitRecordAudit($cms, $siteId, $actor, 'theme.child_template_created', 'theme', $parent,
                ['reference' => $reference], gmdate('Y-m-d\TH:i:s\Z'));
        });
}
