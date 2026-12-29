<?php
declare(strict_types=1);

require_once __DIR__ . '/split-site-config.php';

/** Internal locale identifiers use the established content language contract. */
function splitLocaleNormalize(mixed $value): ?string
{
    if (!is_string($value) || preg_match('/\A([a-z]{2})(?:[-_]([a-z]{2}))?\z/iD', $value, $match) !== 1) return null;
    return strtolower($match[1]) . (!empty($match[2]) ? '-' . strtoupper($match[2]) : '');
}
function splitLocaleDictionaryLanguages(): array { return ['de', 'en']; }

/** Never select a PHP resource path using an untrusted request or setting. */
function splitLocaleDictionary(string $language): array
{
    static $dictionaries = [];
    $base = substr(splitLocaleNormalize($language) ?? 'de', 0, 2);
    if (!in_array($base, splitLocaleDictionaryLanguages(), true)) $base = 'de';
    return $dictionaries[$base] ??= match ($base) {
        'en' => require __DIR__ . '/locales/en.php',
        default => require __DIR__ . '/locales/de.php',
    };
}
function splitLocaleUiLanguage(string $requested): string
{
    $locale = splitLocaleNormalize($requested) ?? 'de';
    return in_array(substr($locale, 0, 2), splitLocaleDictionaryLanguages(), true) ? $locale : 'de';
}
/** Request-local state only; no cookie, storage or global process locale mutation. */
function splitLocaleRequest(?string $uiLanguage = null, ?string $contentFilter = null, bool $explicitFilter = false, ?string $documentLanguage = null): array
{
    static $context = null;
    if ($uiLanguage !== null) {
        $ui = splitLocaleUiLanguage($uiLanguage);
        $context = ['ui' => $ui, 'document' => splitLocaleNormalize($documentLanguage) ?? $ui, 'filter' => $contentFilter, 'explicit' => $explicitFilter, 'initialized' => true];
    }
    return $context ?? ['ui' => 'de', 'document' => 'de', 'filter' => null, 'explicit' => false, 'initialized' => false];
}
function splitLocaleText(string $key, array $parameters = [], ?string $locale = null): string
{
    $locale ??= splitLocaleRequest()['ui'];
    $text = splitLocaleDictionary($locale)[$key] ?? splitLocaleDictionary('de')[$key] ?? $key;
    $replace = [];
    foreach ($parameters as $name => $value) {
        if (is_string($name) && preg_match('/\A[a-z][a-z0-9_]*\z/D', $name) === 1 && (is_string($value) || is_int($value))) {
            $replace['{' . $name . '}'] = (string) $value;
        }
    }
    return strtr($text, $replace);
}
/** HTML-escaped dictionary text, not an HTML template or an executable translation. */
function splitL(string $key, array $parameters = []): string { return h(splitLocaleText($key, $parameters)); }

function splitLocaleLabel(string $locale): string
{
    $normalized = splitLocaleNormalize($locale);
    if ($normalized === null) return '';
    $name = ['de'=>'Deutsch','en'=>'English','fr'=>'Français','es'=>'Español','it'=>'Italiano','nl'=>'Nederlands',
        'pl'=>'Polski','uk'=>'Українська','ar'=>'العربية','tr'=>'Türkçe','pt'=>'Português','sv'=>'Svenska',
        'da'=>'Dansk','fi'=>'Suomi','cs'=>'Čeština','ja'=>'日本語','zh'=>'中文','ko'=>'한국어'][substr($normalized, 0, 2)] ?? $normalized;
    return $name === $normalized ? $normalized : $name . ' (' . $normalized . ')';
}
function splitLocalizationDefaults(array $site): array
{
    return ['schema_version'=>1, 'site_id'=>$site['site_id'], 'enabled_locales'=>[], 'default_locale'=>$site['language'],
        'content_mode'=>'inherit', 'ui_mode'=>'inherit'];
}
function splitLocaleEnabled(string $locale, array $enabled): bool
{
    return $enabled === [] || in_array($locale, $enabled, true) || in_array(substr($locale, 0, 2), $enabled, true);
}
function splitLocalizationValidate(array $values, array $site): array
{
    $defaults = splitLocalizationDefaults($site);
    if (array_diff_key($values, $defaults) !== [] || array_diff_key($defaults, $values) !== []
        || $values['schema_version'] !== 1 || $values['site_id'] !== $site['site_id']
        || !is_array($values['enabled_locales']) || !array_is_list($values['enabled_locales']) || count($values['enabled_locales']) > 32
        || !in_array($values['content_mode'], ['inherit','browser','default','all'], true)
        || !in_array($values['ui_mode'], ['inherit','site','content','de','en'], true)) {
        throw new InvalidArgumentException('Ungültige oder fremde Lokalisierungskonfiguration.');
    }
    $locales = [];
    foreach ($values['enabled_locales'] as $entry) {
        $locale = splitLocaleNormalize($entry);
        if ($locale === null || in_array($locale, $locales, true)) throw new InvalidArgumentException('Sprachcodes müssen gültig und eindeutig sein.');
        $locales[] = $locale;
    }
    $default = splitLocaleNormalize($values['default_locale']);
    if ($default === null || !splitLocaleEnabled($default, $locales)) throw new InvalidArgumentException('Die Vorgabesprache muss für die Auswahl aktiviert sein.');
    return array_replace($defaults, ['enabled_locales'=>$locales,'default_locale'=>$default,'content_mode'=>$values['content_mode'],'ui_mode'=>$values['ui_mode']]);
}
/** Strict read for the admin. Invalid local settings must not be silently overwritten. */
function splitLocalizationSettings(array $site): array
{
    $path = splitSiteConfigFile('localization.json');
    if (is_link($path)) throw new SplitRuntimeException('Lokalisierungskonfiguration darf keine Verknüpfung sein.');
    if (!file_exists($path)) return splitLocalizationDefaults($site);
    $raw = is_file($path) && is_readable($path) ? file_get_contents($path, false, null, 0, 4097) : false;
    if (!is_string($raw) || strlen($raw) > 4096) throw new SplitRuntimeException('Lokalisierungskonfiguration ist nicht lesbar oder zu groß.');
    $data = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
    if (!is_array($data)) throw new InvalidArgumentException('Ungültige Lokalisierungskonfiguration.');
    return splitLocalizationValidate($data, $site);
}
/** Public routes remain reachable if an operator's optional locale file is invalid. */
function splitLocalizationPolicy(array $site): array
{
    static $policies = [];
    if (isset($policies[$site['site_id']])) return $policies[$site['site_id']];
    try { return $policies[$site['site_id']] = splitLocalizationSettings($site); }
    catch (Throwable $error) {
        error_log('Hybrid CMS: optional localization settings invalid; using site defaults.');
        return $policies[$site['site_id']] = splitLocalizationDefaults($site);
    }
}
function splitLocalizationRevision(array $settings): string
{
    return hash('sha256', json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}
function splitLocalizationSave(array $values, string $revision, string $actor): void
{
    $site = splitSiteConfig();
    $values = splitLocalizationValidate($values, $site);
    $cms = splitCmsDatabase(); splitAssertAdminActor($cms, $site['site_id'], $actor);
    if (preg_match('/\A[a-f0-9]{64}\z/D', $revision) !== 1) throw new InvalidArgumentException('Ungültiger Bearbeitungsstand.');
    splitAtomicSiteConfigUpdate(splitSiteConfigFile('localization.json'), 'localization', static function () use ($site,$values,$revision,$actor,$cms): ?string {
        $previous = splitLocalizationSettings($site);
        if (!hash_equals(splitLocalizationRevision($previous), $revision)) throw new InvalidArgumentException('Sprachkonfiguration wurde geändert. Bitte neu laden.');
        if ($previous === $values) return null;
        splitRecordAudit($cms,$site['site_id'],$actor,'site.localization_change_requested','site',$site['site_id'],['before'=>$previous,'after'=>$values],gmdate('Y-m-d\TH:i:s\Z'));
        return json_encode($values, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR) . "\n";
    }, static function () use ($site,$actor,$cms,$values): void {
        splitRecordAudit($cms,$site['site_id'],$actor,'site.localization_changed','site',$site['site_id'],['settings'=>$values],gmdate('Y-m-d\TH:i:s\Z'));
    });
}

/** Parse bounded Accept-Language values; preserve ordering at equal quality. */
function splitLocalePreferences(string $header): array
{
    $result = [];
    foreach (array_slice(explode(',', substr($header, 0, 2048)), 0, 64) as $order=>$range) {
        if (preg_match('/\A\s*(\*|[a-z]{2}(?:-[a-z0-9]{1,8}){0,8})(?:\s*;\s*q\s*=\s*(0(?:\.\d{0,3})?|1(?:\.0{0,3})?))?\s*\z/iD', $range, $m) !== 1) continue;
        $tag = strtolower($m[1]);
        $parts = explode('-', $tag);
        $locale = $parts[0];
        // BCP47 script and variant tags cannot enter the historic storage schema.
        // Use the first ordinary region before any extension/private-use singleton.
        foreach (array_slice($parts, 1) as $part) {
            if (strlen($part) === 1) break;
            if (preg_match('/\A[a-z]{2}\z/D', $part) === 1) { $locale .= '-' . strtoupper($part); break; }
        }
        $quality = isset($m[2]) ? (float) $m[2] : 1.0;
        $result[] = ['locale'=>$locale,'quality'=>$quality,'order'=>$order];
    }
    usort($result, static fn(array $a,array $b): int => ($b['quality'] <=> $a['quality']) ?: ($a['order'] <=> $b['order']));
    return $result;
}
function splitLocaleAvailable(array $publishedLanguages, array $enabled = []): array
{
    $available = [];
    foreach ($publishedLanguages as $raw) {
        $locale = splitLocaleNormalize($raw);
        if ($locale !== null && $locale === $raw && splitLocaleEnabled($locale, $enabled) && !in_array($locale,$available,true)) $available[] = $locale;
    }
    sort($available, SORT_STRING);
    return $available;
}
function splitLocaleMatch(string $candidate, array $available, string $fallback): ?string
{
    if (in_array($candidate,$available,true)) return $candidate;
    $base = substr($candidate,0,2);
    if (in_array($base,$available,true)) return $base;
    if (substr($fallback,0,2) === $base && in_array($fallback,$available,true)) return $fallback;
    foreach ($available as $locale) if (substr($locale,0,2) === $base) return $locale;
    return null;
}
function splitLocalePreferred(array $publishedLanguages, string $fallback, string $header, array $enabled = [], bool $legacy = false): ?string
{
    $available = splitLocaleAvailable($publishedLanguages,$enabled);
    $preferences = splitLocalePreferences($header);
    $excluded = [];
    foreach ($preferences as $preference) if ($preference['quality'] === 0.0) $excluded[] = $preference['locale'];
    $eligible = array_values(array_filter($available, static function (string $candidate) use ($excluded,$preferences): bool {
        $base = substr($candidate,0,2);
        foreach ($preferences as $preference) {
            // An explicit positive exact match is more specific than a disabled parent range.
            if ($preference['locale'] === $candidate && $preference['quality'] > 0) return !in_array($candidate,$excluded,true);
        }
        return !in_array($candidate,$excluded,true) && !in_array($base,$excluded,true) && !in_array('*',$excluded,true);
    }));
    foreach ($preferences as $preference) {
        if ($preference['quality'] === 0.0) continue;
        if ($preference['locale'] === '*') {
            $candidate = splitLocaleMatch($fallback,$eligible,$fallback) ?? ($eligible[0] ?? null);
        } else $candidate = splitLocaleMatch($preference['locale'],$eligible,$fallback);
        if ($candidate !== null) return $candidate;
    }
    // Negotiation has no match. Retain the former exact site-language behavior
    // when localization is not configured; no valid content is made unreachable.
    if ($legacy) return in_array($fallback,$available,true) ? $fallback : null;
    return splitLocaleMatch($fallback,$available,$fallback) ?? ($available[0] ?? null);
}
function splitLocaleMode(array $policy, ?array $themeSettings): string
{
    if ($policy['content_mode'] !== 'inherit') return $policy['content_mode'];
    if ($themeSettings === null) return 'all';
    return match ($themeSettings['language_default'] ?? 'browser') { 'all'=>'all','site'=>'default',default=>'browser' };
}
function splitLocaleInitialize(array $site, array $policy, ?string $content = null, ?string $filter = null, bool $explicit = false): void
{
    $requested = match ($policy['ui_mode']) {
        'inherit' => 'de', 'site' => $site['language'], 'content' => $content ?? $policy['default_locale'],
        default => $policy['ui_mode'],
    };
    splitLocaleRequest($requested,$filter,$explicit,$policy['ui_mode']==='inherit' ? $site['language'] : null);
}
function splitLocaleFilterQuery(): array
{
    $context = splitLocaleRequest();
    if ($context['initialized']) return $context['filter'] !== null || $context['explicit'] ? ['sprache'=>$context['filter'] ?? ''] : [];
    // Other public routes historically passed the explicit filter in their navigation.
    $requested = $_GET['sprache'] ?? null;
    return is_string($requested) && ($requested === '' || splitLocaleNormalize($requested) === $requested) ? ['sprache'=>$requested] : [];
}
function splitLocaleListingHref(string $view = ''): string
{
    $params = ($view === '' ? [] : ['ansicht'=>$view]) + splitLocaleFilterQuery();
    return 'index.php' . ($params === [] ? '' : '?' . http_build_query($params,'','&',PHP_QUERY_RFC3986));
}
function splitLocaleViewLabel(string $view, bool $timeline = false): string
{
    return splitLocaleText(match ($view) {
        'beitraege'=>'view.stories','sagen'=>'view.legends','chronik'=>$timeline?'view.timeline':'view.chronology','orte'=>'view.places',
        'themen'=>'view.topics','personen'=>'view.directory','quellen'=>'view.sources','sammlungen'=>'view.collections','alle'=>'view.all',
        default=>'nav.home',
    });
}

/** A lightweight read of current listed publications; no media/body hydration. */
function splitPublishedLocaleCounts(PDO $db, string $siteId, string $now): array
{
    $query = $db->prepare(<<<'SQL'
SELECT v.language, COUNT(*) AS amount
FROM content_publications p
JOIN content_versions v ON v.site_id=p.site_id AND v.version_id=p.version_id AND v.content_id=p.content_id
JOIN content_items i ON i.site_id=p.site_id AND i.content_id=p.content_id AND i.deleted_at IS NULL
WHERE p.site_id=:site AND v.lifecycle='published'
  AND COALESCE(p.published_at,p.scheduled_at)<=:now AND (p.expires_at IS NULL OR p.expires_at>:now)
  AND p.version_id=(SELECT p2.version_id FROM content_publications p2
      JOIN content_versions v2 ON v2.site_id=p2.site_id AND v2.version_id=p2.version_id AND v2.content_id=p2.content_id
      WHERE p2.site_id=p.site_id AND p2.content_id=p.content_id AND v2.lifecycle='published'
        AND COALESCE(p2.published_at,p2.scheduled_at)<=:now AND (p2.expires_at IS NULL OR p2.expires_at>:now)
      ORDER BY COALESCE(p2.published_at,p2.scheduled_at) DESC,v2.version_no DESC LIMIT 1)
  AND COALESCE(json_type(v.metadata_json,'$.public_unlisted'),'')<>'true'
GROUP BY v.language ORDER BY v.language
SQL);
    $query->execute(['site'=>$siteId,'now'=>$now]);
    $counts = [];
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (splitLocaleNormalize($row['language']) === $row['language']) $counts[$row['language']] = (int) $row['amount'];
    }
    return $counts;
}
