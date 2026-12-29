<?php
declare(strict_types=1);

/** Optional conservative server-side reading cache; authority remains the current public projection. */
const SPLIT_HTML_CACHE_MAX_BYTES = 2097152;
const SPLIT_HTML_CACHE_MAX_ENTRIES = 4096;
const SPLIT_HTML_CACHE_FINGERPRINT_MAX_FILES = 12000;
const SPLIT_HTML_CACHE_FINGERPRINT_MAX_BYTES = 268435456;

function splitPublicHtmlCacheSettings(): array
{
    $disabled = ['enabled' => false, 'ttl_seconds' => 300, 'valid' => true];
    try {
        $path = splitSiteConfigFile('public-delivery.json');
        if (!file_exists($path) && !is_link($path)) return $disabled;
        if (is_link($path) || !is_file($path) || !is_readable($path)) return ['enabled'=>false,'ttl_seconds'=>300,'valid'=>false];
        $bytes = file_get_contents($path, false, null, 0, 8193);
        if (!is_string($bytes) || strlen($bytes) > 8192) return ['enabled'=>false,'ttl_seconds'=>300,'valid'=>false];
        $config = json_decode($bytes, true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($config) || count($config) !== 4 || array_diff(array_keys($config), ['schema_version','site_id','mode','html_cache']) !== [] || ($config['schema_version'] ?? null) !== 1
            || ($config['site_id'] ?? null) !== splitSiteConfig()['site_id']
            || !in_array($config['mode'] ?? null, ['dynamic','hybrid','static'], true)
            || !is_array($config['html_cache'] ?? null) || count($config['html_cache']) !== 2
            || array_diff(array_keys($config['html_cache']), ['enabled','ttl_seconds']) !== [] || !is_bool($config['html_cache']['enabled'] ?? null)
            || !is_int($config['html_cache']['ttl_seconds'] ?? null)
            || $config['html_cache']['ttl_seconds'] < 30 || $config['html_cache']['ttl_seconds'] > 900
            || ($config['mode'] !== 'hybrid' && $config['html_cache']['enabled'])) {
            return ['enabled'=>false,'ttl_seconds'=>300,'valid'=>false];
        }
        return ['enabled'=>$config['mode'] === 'hybrid' && $config['html_cache']['enabled'],
            'ttl_seconds'=>$config['html_cache']['ttl_seconds'], 'valid'=>true];
    } catch (Throwable) {
        return ['enabled'=>false,'ttl_seconds'=>300,'valid'=>false];
    }
}

/** Whitelist just canonical, anonymous reading routes. No cookies, auth, conditional/partial retrieval or preview. */
function splitPublicHtmlCacheRequest(array $server, array $query, array $cookies, bool $session, bool $warm = false): ?array
{
    if (($server['REQUEST_METHOD'] ?? '') !== 'GET' || $cookies !== [] || $session
        || (!empty($server['HTTP_COOKIE']) || !empty($server['HTTP_AUTHORIZATION']) || !empty($server['REDIRECT_HTTP_AUTHORIZATION'])
            || !empty($server['PHP_AUTH_USER']) || !empty($server['PHP_AUTH_PW']) || !empty($server['REMOTE_USER'])
            || !empty($server['AUTH_TYPE']) || !empty($server['HTTP_RANGE']) || !empty($server['HTTP_IF_NONE_MATCH'])
            || !empty($server['HTTP_IF_MODIFIED_SINCE']) || !empty($server['HTTP_IF_MATCH']) || !empty($server['HTTP_IF_UNMODIFIED_SINCE'])
            || !empty($server['HTTP_IF_RANGE']) || preg_match('/(?:^|[,\s])no-(?:cache|store)(?:[,\s]|$)/i',(string)($server['HTTP_CACHE_CONTROL']??''))===1
            || strcasecmp(trim((string)($server['HTTP_PRAGMA']??'')),'no-cache')===0)) return null;
    if (array_diff(array_keys($query), ['seite','sprache']) !== [] || !is_string($query['seite'] ?? null)
        || strlen($query['seite']) > 200 || preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $query['seite']) !== 1) return null;
    $language = $query['sprache'] ?? null;
    if ($language !== null && (!is_string($language) || preg_match('/\A[a-z]{2}(?:-[A-Z]{2})?\z/D', $language) !== 1)) return null;
    $script = $server['SCRIPT_NAME'] ?? null;
    $uri = $server['REQUEST_URI'] ?? null;
    if (!is_string($script) || preg_match('~\A/(?:[A-Za-z0-9_-]+/)*index\.php\z~D', $script) !== 1
        || !is_string($uri) || strlen($uri) > 1024 || parse_url($uri, PHP_URL_PATH) !== $script) return null;
    $raw = parse_url($uri, PHP_URL_QUERY);
    // Reject duplicate/coerced/encoded or extra parameters, rather than normalizing arbitrary input.
    $canonical = 'seite=' . $query['seite'] . ($language === null ? '' : '&sprache=' . $language);
    $reversed = $language === null ? $canonical : 'sprache=' . $language . '&seite=' . $query['seite'];
    if (!is_string($raw) || !in_array($raw, [$canonical,$reversed], true)) return null;
    return ['slug'=>$query['seite'], 'language'=>$language, 'script'=>$script, 'warm'=>$warm];
}

/** The current public projection must independently permit the page on every HIT. */
function splitPublicHtmlCacheCurrentPage(array $request): ?array
{
    $pages = splitPublishedPages(slug:$request['slug'], language:$request['language']);
    if (count($pages) !== 1) return null;
    $page = $pages[0];
    if (!empty($page['public_unlisted']) || !in_array($page['role_key'] ?? '',
            ['post','page','chapter','place','person','source','reference','chronology'], true)
        || !in_array($page['body_format'] ?? '', ['plain','structured'], true)
        || !is_string($page['content_id'] ?? null) || preg_match('/\A[a-f0-9]{32}\z/D',$page['content_id']) !== 1
        || !is_string($page['version_id'] ?? null) || preg_match('/\A[a-f0-9]{32}\z/D',$page['version_id']) !== 1) return null;
    // Functional blocks may contain time-dependent values, external applications or dynamic forms.
    if ($page['body_format'] === 'structured' && str_contains(splitPlainBody($page['body_json'], 200000), ':::block')) return null;
    return $page;
}

function splitPublicHtmlCacheDatabaseVersions(): array
{
    return [(string) splitCmsDatabase()->query('PRAGMA data_version')->fetchColumn(),
        (string) splitContentDatabase()->query('PRAGMA data_version')->fetchColumn()];
}

/** Bound the cached representation by the next global public activation/expiry, including related content. */
function splitPublicHtmlCacheDeadline(string $siteId, int $at, int $ttl): ?int
{
    $now = gmdate('Y-m-d\TH:i:s\Z', $at);
    $db = splitContentDatabase();
    $query = $db->prepare(<<<'SQL'
SELECT MIN(boundary) FROM (
 SELECT COALESCE(p.published_at,p.scheduled_at) AS boundary
 FROM content_publications p WHERE p.site_id=:site1 AND COALESCE(p.published_at,p.scheduled_at) > :now1
 UNION ALL
 SELECT p.expires_at AS boundary FROM content_publications p WHERE p.site_id=:site2 AND p.expires_at > :now2
)
SQL);
    $query->execute(['site1'=>$siteId,'now1'=>$now,'site2'=>$siteId,'now2'=>$now]);
    $next = $query->fetchColumn();
    if ($next === null || $next === false) return $at + $ttl;
    if (!is_string($next) || preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/D',$next) !== 1) return null;
    $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $next, new DateTimeZone('UTC'));
    if (!$date instanceof DateTimeImmutable || $date->format('Y-m-d\TH:i:s\Z') !== $next || $date->getTimestamp() <= $at) return null;
    return min($at + $ttl, $date->getTimestamp());
}

/** Hash bytes, not coarse mtimes: direct imports and same-second edits must invalidate. Never return file contents. */
function splitPublicHtmlCacheFingerprint(string $siteId): string
{
    $root = splitRuntimeRoot();
    // Compatibility templates may contain arbitrary trusted site-specific behavior, so always bypass them.
    if (file_exists($root . '/private/config/trusted-presentation.json') || is_link($root . '/private/config/trusted-presentation.json')) {
        throw new RuntimeException('Cache unterstützt keine Kompatibilitätsprojektion.');
    }
    $files = []; $tree = static function(string $relative, callable $allow, bool $recursive = false) use ($root,&$files): void {
        $path = $root . '/' . $relative;
        clearstatcache(true, $path);
        if (!file_exists($path) && !is_link($path)) return;
        if (!is_dir($path) || is_link($path) || realpath($path) !== str_replace('/', DIRECTORY_SEPARATOR, $path)) {
            throw new RuntimeException('Ungültiger Cache-Quellpfad.');
        }
        $entries = $recursive ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST)
            : new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS);
        $visited=0;
        foreach ($entries as $entry) {
            if (++$visited>50000)throw new RuntimeException('Zu viele Cache-Dateipfade.');
            if ($entry->isLink()) throw new RuntimeException('Verlinkte Cache-Quelle.');
            if ($entry->isFile()) {
                $name = str_replace(DIRECTORY_SEPARATOR, '/', substr($entry->getPathname(), strlen($root) + 1));
                if ($allow($name)) $files[$name] = true;
                if (count($files) > SPLIT_HTML_CACHE_FINGERPRINT_MAX_FILES) throw new RuntimeException('Zu viele Cache-Abhängigkeiten.');
            }
        }
    };
    $add = static function(string $name, bool $required=false) use($root,&$files): void {
        $path=$root.'/'.$name; clearstatcache(true,$path);
        if (is_link($path) || (file_exists($path) && !is_file($path))) throw new RuntimeException('Ungültige Cache-Abhängigkeit.');
        if (is_file($path)) $files[$name]=true;
        elseif ($required) throw new RuntimeException('Cache-Abhängigkeit fehlt.');
        else $files[$name]=false;
    };
    foreach (['cms.sqlite','content.sqlite'] as $name) {
        $add('private/state/'.$name, true);
        // WAL/journal changes can carry committed data even when the main DB file has not changed.
        $add('private/state/'.$name.'-wal'); $add('private/state/'.$name.'-journal');
    }
    $add('private/config/theme-releases.json');
    $add('release-manifest.json'); $add('split-program-manifest.json');
    $add('public/index.php', true);
    $tree('core/app', static fn($name):bool=>str_ends_with($name,'.php'), true);
    $tree('core/themes', static fn($name):bool=>preg_match('/\.(?:json|css)\z/D',$name)===1, true);
    $tree('core/config', static fn($name):bool=>str_ends_with($name,'.json'), true);
    $tree('content-data/site-config', static fn($name):bool=>str_ends_with($name,'.json') && !str_ends_with($name,'/public-delivery.json'));
    $tree('content-data/config', static fn($name):bool=>str_ends_with($name,'.json'), true);
    $tree('content-data/content/cms/media-metadata', static fn($name):bool=>preg_match('~/[a-f0-9]{32}\.json\z~D',$name)===1);
    // Approved uploads have an independent asset.json rights validator; never hash/read binary uploads.
    $tree('content-data/content/cms/uploads', static fn($name):bool=>preg_match('~/[a-f0-9]{32}/asset\.json\z~D',$name)===1, true);
    $tree('public/assets', static fn($name):bool=>preg_match('/\.(?:css|js)\z/D',$name)===1, true);
    // Public theme art presence influences presentation; hash only configured image metadata/path state below,
    // and leave all media byte delivery to the existing rights-checked public endpoints.
    $theme = splitThemeSelection();
    if ($theme !== null) {
        foreach (splitThemeEffectiveSettings($theme) as $value) {
            if (!is_string($value)) continue;
            if (preg_match('/\Aasset:([a-z0-9][a-z0-9_-]{0,100}\.(?:png|jpg|webp))\z/D',$value,$m) === 1) $add('public/assets/'.$m[1]);
            if (preg_match('/\Asiteasset:([a-z0-9][a-z0-9_-]{0,100}\.(?:png|jpg|webp))\z/D',$value,$m) === 1) $add('content-data/site-assets/'.$m[1]);
        }
    }
    // Only the two public settings are queried; private inbox submissions and mail are never read.
    $contact = splitContactPublicLinkAvailable($siteId);
    $workshop = splitWorkshopInboxEnabled(splitWorkshopInbox(false),$siteId);
    require_once __DIR__.'/split-project-catalog.php';
    $projects = splitProjectPublicCatalogAvailable();
    require_once __DIR__ . '/split-application-navigation.php';
    // Include only the safe public projection: revocation, altered pins, project listing and locale labels invalidate cached menus.
    $applicationTargets = splitApplicationPublicTargets();
    $hash = hash_init('sha256'); hash_update($hash, json_encode([$siteId,$contact,$workshop,$projects,$applicationTargets,PHP_VERSION_ID],JSON_THROW_ON_ERROR));
    ksort($files,SORT_STRING); $total=0;
    foreach ($files as $name=>$exists) {
        $path=$root.'/'.$name; clearstatcache(true,$path);
        if (!$exists) {
            if (file_exists($path) || is_link($path)) throw new RuntimeException('Cache-Abhängigkeit wurde geändert.');
            hash_update($hash,$name."\0absent\0"); continue;
        }
        $real=realpath($path);
        if ($real===false || is_link($path) || $real!==str_replace('/',DIRECTORY_SEPARATOR,$path) || !is_file($real) || !is_readable($real)) throw new RuntimeException('Cache-Abhängigkeit ist nicht sicher lesbar.');
        $handle=@fopen($real,'rb'); if($handle===false) throw new RuntimeException('Cache-Abhängigkeit nicht lesbar.');
        try {
            $before=fstat($handle);
            if ($before===false || $before['size']<0 || ($total += $before['size'])>SPLIT_HTML_CACHE_FINGERPRINT_MAX_BYTES) throw new RuntimeException('Zu große Cache-Abhängigkeit.');
            $fileHash=hash_init('sha256'); $read=hash_update_stream($fileHash,$handle); $after=fstat($handle);
            clearstatcache(true,$path); $current=@stat($path);
            if ($read!==$before['size'] || $after===false || $current===false || is_link($path)
                || !$after || array_intersect_key($before,array_flip(['dev','ino','size','mtime','ctime'])) !== array_intersect_key($after,array_flip(['dev','ino','size','mtime','ctime']))
                || array_intersect_key($after,array_flip(['dev','ino','size','mtime','ctime'])) !== array_intersect_key($current,array_flip(['dev','ino','size','mtime','ctime']))) {
                throw new RuntimeException('Cache-Abhängigkeit wurde geändert.');
            }
            hash_update($hash,$name."\0".hash_final($fileHash)."\0");
        } finally { fclose($handle); }
    }
    return hash_final($hash);
}

function splitPublicHtmlCacheDirectory(bool $create): ?string
{
    $root=splitRuntimeRoot(); $state=$root.'/private/state'; $directory=$state.'/public-html-cache';
    if (!is_dir($state) || is_link($state) || realpath($state)!==str_replace('/',DIRECTORY_SEPARATOR,$state) || is_link($directory)) return null;
    if (!file_exists($directory)) {
        if (!$create) return null;
        if (!@mkdir($directory,0700) && !is_dir($directory)) return null;
    }
    if (!is_dir($directory) || is_link($directory) || realpath($directory)!==str_replace('/',DIRECTORY_SEPARATOR,$directory)) return null;
    if (PHP_OS_FAMILY !== 'Windows' && ((fileperms($directory) ?: 0) & 0077) !== 0) return null;
    return $directory;
}

function splitPublicHtmlCacheKey(string $siteId,array $request): string
{
    return hash('sha256',json_encode([$siteId,$request['slug'],$request['language'],$request['script']],JSON_THROW_ON_ERROR));
}

function splitPublicHtmlCacheRead(array $context): ?string
{
    $directory=splitPublicHtmlCacheDirectory(false); if($directory===null)return null;
    $path=$directory.'/'.$context['key'].'.json'; clearstatcache(true,$path);
    if (is_link($path) || !is_file($path) || !is_readable($path) || filesize($path)>SPLIT_HTML_CACHE_MAX_BYTES*2+4096) return null;
    if (PHP_OS_FAMILY !== 'Windows' && ((fileperms($path) ?: 0)&0077)!==0) return null;
    $bytes=@file_get_contents($path,false,null,0,SPLIT_HTML_CACHE_MAX_BYTES*2+4097);
    if (!is_string($bytes))return null;
    $entry=json_decode($bytes,true,8,JSON_THROW_ON_ERROR);
    $now=time();
    if (!is_array($entry) || ($entry['format']??null)!=='hybrid-public-html-cache-v1'
        || ($entry['key']??null)!==$context['key'] || ($entry['fingerprint']??null)!==$context['fingerprint']
        || ($entry['content_id']??null)!==$context['page']['content_id'] || ($entry['version_id']??null)!==$context['page']['version_id']
        || !is_int($entry['created_at']??null)||!is_int($entry['expires_at']??null)||$entry['created_at']>$now
        || $entry['expires_at']<=$now || $entry['created_at']+$context['settings']['ttl_seconds']<=$now || $context['deadline']<=$now
        || !is_string($entry['body']??null)||strlen($entry['body'])>SPLIT_HTML_CACHE_MAX_BYTES
        || !is_string($entry['body_sha256']??null)||!hash_equals($entry['body_sha256'],hash('sha256',$entry['body']))) return null;
    return $entry['body'];
}

/** Reject anything whose safety cannot be established from the actual response. */
function splitPublicHtmlCacheBodySafe(string $html,array $headers): bool
{
    if(strlen($html)>SPLIT_HTML_CACHE_MAX_BYTES || !str_starts_with($html,'<!doctype html>') || !str_contains($html,'<article') || !str_ends_with($html,'</html>'))return false;
    foreach ($headers as $header) {
        $name=strtolower(trim(explode(':',$header,2)[0]));
        if (!in_array($name,['content-security-policy','x-content-type-options','referrer-policy','cache-control','content-type','x-powered-by'],true))return false;
        if ($name==='content-type' && !str_starts_with(strtolower(trim(explode(':',$header,2)[1]??'')),'text/html'))return false;
    }
    if (preg_match('/\b(?:PHPSESSID|csrf_token|csrf-token)\b/i',$html))return false;
    $doc=new DOMDocument(); $old=libxml_use_internal_errors(true);
    try { if(!$doc->loadHTML('<?xml encoding="UTF-8">'.$html,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING))return false; }
    finally {libxml_clear_errors();libxml_use_internal_errors($old);}
    $xp=new DOMXPath($doc);
    if ($xp->query('//iframe|//object|//embed|//base|//meta[@http-equiv]|//meta[translate(@name,"ROBOTS","robots")="robots" and contains(translate(@content,"NOINDEX","noindex"),"noindex")]')->length!==0)return false;
    foreach($xp->query('//form') as $form) {
        if (strtolower($form->getAttribute('method'))!=='get' || $form->getAttribute('action')!=='suche.php')return false;
        foreach($xp->query('.//input|.//textarea|.//select',$form) as $field) if($field->getAttribute('name')!=='q'||strtolower($field->getAttribute('type'))==='password')return false;
    }
    foreach($xp->query('//script') as $script) {
        if ($script->getAttribute('type')==='application/ld+json' && !$script->hasAttribute('src'))continue;
        if(preg_match('~\Aassets/(?:reader-preferences|ux-interactions|atlas-reading-media|content-layout|article-presentation)\.js(?:\?v=[a-f0-9]{16})?\z~D',$script->getAttribute('src'))!==1 || trim($script->textContent)!=='')return false;
    }
    return true;
}

function splitPublicHtmlCacheWrite(array $context,string $body): bool
{
    $directory=splitPublicHtmlCacheDirectory(true); if($directory===null)return false;
    $path=$directory.'/'.$context['key'].'.json';
    if (is_link($path))return false;
    // Bound the cached working set. Never remove unrelated files or chase directory symlinks.
    $entries=0;$size=0;
    foreach (new FilesystemIterator($directory,FilesystemIterator::SKIP_DOTS) as $file) {
        if ($file->isLink() || !$file->isFile() || preg_match('/\A[a-f0-9]{64}\.json\z/D',$file->getFilename())!==1)continue;
        // Expired generated representations are disposable. Ignore (never delete) unknown/symlinked files.
        if ($file->getMTime()<time()-901 && $file->getFilename()!==$context['key'].'.json') {
            if (!is_link($file->getPathname()))@unlink($file->getPathname()); continue;
        }
        if ($file->getFilename()===$context['key'].'.json')continue;
        $entries++; $size+=$file->getSize();
        if ($entries>=SPLIT_HTML_CACHE_MAX_ENTRIES || $size>134217728)return false;
    }
    $created=$context['created_at']; $expires=$context['deadline'];
    if ($expires<=time())return false;
    $entry=json_encode(['format'=>'hybrid-public-html-cache-v1','key'=>$context['key'],'fingerprint'=>$context['fingerprint'],
        'content_id'=>$context['page']['content_id'],'version_id'=>$context['page']['version_id'],'created_at'=>$created,'expires_at'=>$expires,
        'body_sha256'=>hash('sha256',$body),'body'=>$body],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    $tmp=$directory.'/.'.$context['key'].'.'.bin2hex(random_bytes(6)).'.tmp';
    $mask=umask(0077); $file=null;
    try {
        $file=@fopen($tmp,'xb'); if($file===false)return false;
        if (fwrite($file,$entry)!==strlen($entry)||!fflush($file))return false;
        fclose($file);$file=null;
        if (is_link($path) || !@rename($tmp,$path))return false;
        return true;
    } finally {if(is_resource($file))fclose($file);if(is_file($tmp)&&!is_link($tmp))@unlink($tmp);umask($mask);}
}

/** Guard the two request-static configuration readers before any of them are initialized. */
function splitPublicHtmlCacheEarlyConfigDigest(): string
{
    $root=splitRuntimeRoot(); $values=[];
    foreach (['site.json','website-elements.json'] as $name) {
        $path=$root.'/content-data/site-config/'.$name; clearstatcache(true,$path);
        if (is_link($path))throw new RuntimeException('Cache-Konfiguration verlinkt.');
        if (!file_exists($path)) { if($name==='site.json')throw new RuntimeException('Cache-Konfiguration fehlt.');$values[$name]=null;continue; }
        if (!is_file($path)||!is_readable($path)||filesize($path)>32768)throw new RuntimeException('Cache-Konfiguration ungültig.');
        $bytes=file_get_contents($path,false,null,0,32769);
        if (!is_string($bytes)||strlen($bytes)>32768)throw new RuntimeException('Cache-Konfiguration ungültig.');
        $values[$name]=hash('sha256',$bytes);
    }
    return hash('sha256',json_encode($values,JSON_THROW_ON_ERROR));
}

/** Prepare hit or MISS context. Every failure is a dynamic fallback, never stale output. */
function splitPublicHtmlCacheBegin(): ?array
{
    try {
        $warm=PHP_SAPI==='cli' && getenv('CMS_PUBLIC_HTML_CACHE_WARM')==='1';
        if (PHP_SAPI==='cli' && !$warm)return null;
        $request=splitPublicHtmlCacheRequest($_SERVER,$_GET,$_COOKIE,session_status()===PHP_SESSION_ACTIVE,$warm);
        if ($request===null)return null;
        if (!$warm) {
            $delivery=splitRuntimeRoot().'/content-data/site-config/public-delivery.json';
            if (!is_file($delivery)||is_link($delivery))return null;
        }
        $early=splitPublicHtmlCacheEarlyConfigDigest();
        $settings=splitPublicHtmlCacheSettings(); if(!$settings['valid']||(!$settings['enabled']&&!$warm))return null;
        if (headers_sent() || !empty($_SESSION) || !empty($_POST) || !empty($_FILES))return null;
        $site=splitSiteInstance();
        $created=time(); $versions=splitPublicHtmlCacheDatabaseVersions();
        $fingerprint=splitPublicHtmlCacheFingerprint($site['site_id']);
        $page=splitPublicHtmlCacheCurrentPage($request); if($page===null)return null;
        $deadline=splitPublicHtmlCacheDeadline($site['site_id'],$created,$settings['ttl_seconds']);if($deadline===null||$deadline<=time())return null;
        if ($versions!==splitPublicHtmlCacheDatabaseVersions() || $early!==splitPublicHtmlCacheEarlyConfigDigest())return null;
        $context=['request'=>$request,'site_id'=>$site['site_id'],'page'=>$page,'key'=>splitPublicHtmlCacheKey($site['site_id'],$request),
            'settings'=>$settings,'versions'=>$versions,'fingerprint'=>$fingerprint,'early'=>$early,'created_at'=>$created,'deadline'=>$deadline];
        // Warm requests always regenerate the body; never count a warm request as a page view.
        if (!$warm) {
            $body=splitPublicHtmlCacheRead($context);
            if ($body!==null && $versions===splitPublicHtmlCacheDatabaseVersions() && time()<$deadline) {
                // A final state fingerprint protects the gap while reading the cache file.
                if ($fingerprint===splitPublicHtmlCacheFingerprint($site['site_id']) && $versions===splitPublicHtmlCacheDatabaseVersions()
                    && $early===splitPublicHtmlCacheEarlyConfigDigest() && splitPublicHtmlCacheSettings()===$settings) {
                    $context['hit']=$body; return $context;
                }
                return null;
            }
        }
        if ($fingerprint!==splitPublicHtmlCacheFingerprint($site['site_id']) || $versions!==splitPublicHtmlCacheDatabaseVersions()
            || $early!==splitPublicHtmlCacheEarlyConfigDigest())return null;
        ob_start();$context['buffer_level']=ob_get_level();return $context;
    } catch(Throwable) {return null;}
}

function splitPublicHtmlCacheServe(array $context): void
{
    splitSecurityHeaders();
    header('X-Hybrid-HTML-Cache: HIT');
    // Derive metric identity from the verified current public projection; not from the untrusted cache file.
    splitRecordPageHit($context['site_id'],'GET',200,$context['page'],false);
    echo $context['hit'];
}

function splitPublicHtmlCacheFinish(?array $context, ?array $page, bool $preview): void
{
    if ($context===null || !isset($context['buffer_level']) || ob_get_level()!==$context['buffer_level'])return;
    $body=ob_get_clean(); if(!is_string($body))return;
    try {
        if (!$preview && $page!==null && empty($page['public_unlisted']) && (http_response_code()?:200)===200
            && ($page['content_id']??null)===$context['page']['content_id'] && ($page['version_id']??null)===$context['page']['version_id']
            && session_status()!==PHP_SESSION_ACTIVE && empty($_SESSION) && time()<$context['deadline']
            && splitPublicHtmlCacheBodySafe($body,headers_list())
            && $context['versions']===splitPublicHtmlCacheDatabaseVersions()
            && $context['fingerprint']===splitPublicHtmlCacheFingerprint($context['site_id'])
            && $context['versions']===splitPublicHtmlCacheDatabaseVersions()
            && $context['early']===splitPublicHtmlCacheEarlyConfigDigest()) {
            if (splitPublicHtmlCacheWrite($context,$body)) {
                header('X-Hybrid-HTML-Cache: STORED');
                if ($context['request']['warm'] && PHP_SAPI==='cli')fwrite(STDERR,"\nHTML_CACHE_WARM_STORED=1\n");
            }
        }
    } catch(Throwable) { /* Cached bytes never become an availability dependency. */ }
    echo $body;
}
