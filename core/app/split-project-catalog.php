<?php
declare(strict_types=1);
require_once __DIR__ . '/split-runtime.php';
require_once __DIR__ . '/split-site-config.php';

/** Private operator configuration, never a public content file or a repository credential store. */
function splitProjectPrivatePath(string $kind): string
{
    $root = splitRuntimeRoot();
    $private = $root . DIRECTORY_SEPARATOR . 'private';
    $directory = $private . DIRECTORY_SEPARATOR . ($kind === 'registry' ? 'config' : 'state');
    if (!is_dir($directory) || is_link($private) || is_link($directory) || realpath($directory) !== $directory) {
        throw new SplitRuntimeException('Projektverwaltung: privater Ordner nicht verfügbar.');
    }
    return $directory . DIRECTORY_SEPARATOR . ($kind === 'registry' ? 'project-deployments.json' : 'project-catalog.json');
}
function splitProjectRegistryPresent(): bool
{
    try { $path = splitProjectPrivatePath('registry'); return is_file($path) && !is_link($path); }
    catch (SplitRuntimeException) { return false; }
}
function splitProjectReadJson(string $path): ?array
{
    if (is_link($path)) throw new SplitRuntimeException('Ungültige private Projektdatei.');
    if (!file_exists($path)) return null;
    $mode = PHP_OS_FAMILY === 'Windows' ? 0 : @fileperms($path);
    if (!is_file($path) || !is_int($mode) || ($mode & 0077) !== 0) {
        throw new SplitRuntimeException('Projektdatei muss privat sein.');
    }
    $bytes = @file_get_contents($path, false, null, 0, 262145);
    if (!is_string($bytes) || strlen($bytes) > 262144) throw new SplitRuntimeException('Projektdatei ungültig.');
    $data = json_decode($bytes, true, 12, JSON_THROW_ON_ERROR);
    if (!is_array($data)) throw new SplitRuntimeException('Projektdatei ungültig.');
    return $data;
}
function splitProjectId(mixed $id): bool { return is_string($id) && preg_match('/\A[a-z][a-z0-9-]{0,62}\z/D', $id) === 1; }
function splitProjectCommit(mixed $sha): bool { return is_string($sha) && preg_match('/\A[a-f0-9]{40}\z/D', $sha) === 1; }
function splitProjectDate(mixed $date): bool
{
    if (!is_string($date) || preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/D', $date) !== 1) return false;
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $date, new DateTimeZone('UTC'));
    return $parsed !== false && $parsed->format('Y-m-d\TH:i:s\Z') === $date && $parsed->getTimestamp() <= time() + 300;
}
function splitProjectLaunchUrl(string $id, mixed $url, mixed $base): string
{
    if (!splitProjectId($id) || !is_string($url) || !is_string($base)
        || preg_match('~\Ahttps://([a-z0-9](?:[a-z0-9.-]*[a-z0-9])?)/(?:[A-Za-z0-9_-]+/)*\z~D', $base, $match) !== 1
        || !str_contains($match[1], '.') || filter_var($match[1], FILTER_VALIDATE_IP)
        || !filter_var($match[1], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
        throw new InvalidArgumentException('Projekt benötigt die konfigurierte kanonische HTTPS-Website.');
    }
    $path = '/projekte/' . $id . '/';
    $absolute = 'https://' . $match[1] . $path;
    if ($url !== $path && $url !== $absolute) throw new InvalidArgumentException('Projektadresse liegt nicht am freigegebenen Projektpfad.');
    return $absolute;
}
function splitProjectSha256(mixed $sha): bool { return is_string($sha) && preg_match('/\A[a-f0-9]{64}\z/D', $sha) === 1; }
function splitProjectExternalUrl(mixed $host, mixed $url): string
{
    if (!is_string($host) || strlen($host)>253 || !str_contains($host,'.') || filter_var($host,FILTER_VALIDATE_IP)
        || !filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME) || $host!==strtolower($host)
        || !is_string($url) || strlen($url)>1024 || preg_match('~\Ahttps://' . preg_quote($host,'~') . '/(?:[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)?/)*(?:[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)?)?\z~D',$url)!==1) {
        throw new InvalidArgumentException('Externe Projektadresse ungültig.');
    }
    return $url;
}
function splitProjectRegistry(): array
{
    if (!splitProjectRegistryPresent()) return [];
    $data = splitProjectReadJson(splitProjectPrivatePath('registry'));
    $site = splitSiteConfig();
    if ($data === null || array_diff(array_keys($data), ['schema_version','site_id','owner','projects']) !== []
        || ($data['schema_version'] ?? null) !== 1 || ($data['site_id'] ?? null) !== $site['site_id']
        || (isset($data['owner']) && (!is_string($data['owner']) || preg_match('/\A[A-Za-z0-9][A-Za-z0-9-]{0,38}\z/D', $data['owner']) !== 1))
        || !is_array($data['projects'] ?? null) || !array_is_list($data['projects']) || count($data['projects']) > 64) {
        throw new InvalidArgumentException('Ungültiger Projekt-Freigabekatalog.');
    }
    $projects = []; $repositories = [];
    $common=['id','source_type','launch_url','access','status','verified_at'];
    foreach ($data['projects'] as $entry) {
        if (!is_array($entry) || !splitProjectId($entry['id'] ?? null) || isset($projects[$entry['id']])
            || !in_array($entry['access'] ?? null, ['public','separate-auth'], true)
            || !in_array($entry['status'] ?? null, ['verified','pending','blocked'], true)
            || !array_key_exists('verified_at',$entry) || ($entry['verified_at'] !== null && !splitProjectDate($entry['verified_at']))
            || ($entry['status']==='verified' && $entry['verified_at']===null)) {
            throw new InvalidArgumentException('Ungültige Projektfreigabe.');
        }
        $source = array_key_exists('source_type',$entry) ? $entry['source_type'] : 'git';
        $entry['source_type']=$source;
        if ($source==='git') {
            if (array_diff(array_keys($entry),array_merge($common,['repository','branch','approved_commit','deployed_commit']))!==[]
                || !is_string($data['owner']??null) || !is_string($entry['repository']??null)
                || preg_match('~\A' . preg_quote($data['owner'],'~') . '/[A-Za-z0-9][A-Za-z0-9._-]{0,99}\z~D', $entry['repository']) !== 1
                || isset($repositories[strtolower($entry['repository'])]) || ($entry['branch']??null)!=='main'
                || !splitProjectCommit($entry['approved_commit']??null) || !array_key_exists('deployed_commit',$entry)
                || ($entry['deployed_commit']!==null && !splitProjectCommit($entry['deployed_commit']))
                || ($entry['status']==='verified' && $entry['approved_commit']!==$entry['deployed_commit'])) throw new InvalidArgumentException('Ungültige Git-Projektfreigabe.');
            $repositories[strtolower($entry['repository'])]=true;
        } elseif ($source==='local-package') {
            if (array_diff(array_keys($entry),array_merge($common,['package_kind','package_id','approved_sha256','deployed_sha256']))!==[]
                || !in_array($entry['package_kind']??null,['directory','zip'],true) || !splitProjectId($entry['package_id']??null)
                || !splitProjectSha256($entry['approved_sha256']??null) || !array_key_exists('deployed_sha256',$entry)
                || ($entry['deployed_sha256']!==null && !splitProjectSha256($entry['deployed_sha256']))
                || ($entry['status']==='verified' && $entry['approved_sha256']!==$entry['deployed_sha256'])) throw new InvalidArgumentException('Ungültige lokale Paketfreigabe.');
        } elseif ($source==='external') {
            if (array_diff(array_keys($entry),array_merge($common,['approved_host']))!==[]) throw new InvalidArgumentException('Externe Projekte werden nicht installiert.');
            $entry['launch_url']=splitProjectExternalUrl($entry['approved_host']??null,$entry['launch_url']??null);
        } else throw new InvalidArgumentException('Unbekannte Projektquelle.');
        if ($source!=='external') $entry['launch_url']=splitProjectLaunchUrl($entry['id'],$entry['launch_url']??null,$site['public_base_url']??null);
        $projects[$entry['id']]=$entry;
    }
    return $projects;
}
function splitProjectMetadata(mixed $value): array
{
    if (!is_array($value) || count($value) !== 4 || array_diff(array_keys($value), ['title','summary','category','listed']) !== [] || !is_bool($value['listed'] ?? null)) {
        throw new InvalidArgumentException('Ungültige Projektbeschreibung.');
    }
    foreach (['title'=>120,'summary'=>1000,'category'=>80] as $key=>$limit) {
        if (!is_string($value[$key] ?? null) || strlen($value[$key]) > $limit || !mb_check_encoding($value[$key], 'UTF-8')
            || preg_match('/[\p{C}<>]/u', $value[$key]) !== 0 || ($key === 'title' && trim($value[$key]) === '')) {
            throw new InvalidArgumentException('Projektbeschreibung enthält ungültige Zeichen oder ist zu lang.');
        }
        $value[$key] = trim($value[$key]);
    }
    return $value;
}
function splitProjectCatalogState(): array
{
    $site = splitSiteConfig()['site_id'];
    $data = splitProjectReadJson(splitProjectPrivatePath('state')) ?? ['schema_version'=>1,'site_id'=>$site,'entries'=>[]];
    if (array_diff(array_keys($data), ['schema_version','site_id','entries']) !== [] || ($data['schema_version'] ?? null) !== 1
        || ($data['site_id'] ?? null) !== $site || !is_array($data['entries'] ?? null) || count($data['entries']) > 128) {
        throw new InvalidArgumentException('Projektkatalog ungültig.');
    }
    foreach ($data['entries'] as $key=>$entry) {
        if (!splitProjectId($key)) throw new InvalidArgumentException('Projektkennung ungültig.');
        $data['entries'][$key]=splitProjectMetadata($entry);
    }
    ksort($data['entries']); return $data;
}
function splitProjectCatalogRevision(array $registry, array $state): string { return hash('sha256', json_encode([$registry,$state], JSON_THROW_ON_ERROR)); }
function splitProjectPublicCards(array $registry, array $state): array
{
    $cards=[];
    foreach ($registry as $id=>$operator) {
        $editorial = $state['entries'][$id] ?? null;
        if ($operator['access'] !== 'public' || $operator['status'] !== 'verified' || $editorial === null || !$editorial['listed']) continue;
        $cards[]=['id'=>$id,'title'=>$editorial['title'],'summary'=>$editorial['summary'],'category'=>$editorial['category'],'launch_url'=>$operator['launch_url']];
    }
    usort($cards, static fn(array $a,array $b):int=>[$a['category'],$a['title'],$a['id']] <=> [$b['category'],$b['title'],$b['id']]);
    return $cards;
}
function splitProjectPublicCatalogAvailable(): bool
{
    if (!splitProjectRegistryPresent()) return false;
    try { return splitProjectPublicCards(splitProjectRegistry(),splitProjectCatalogState()) !== []; }
    catch (Throwable) { return false; }
}
function splitProjectSaveMetadata(string $id, array $metadata, string $revision, array $admin, bool $privateDraft = false, bool $newDraft = false): void
{
    if (($admin['role_key'] ?? '') !== 'admin' || !preg_match('/\A[a-f0-9]{32}\z/D', $admin['user_id'] ?? '')) throw new InvalidArgumentException('Admin erforderlich.');
    splitAssertAdminActor(splitCmsDatabase(),splitSiteConfig()['site_id'],$admin['user_id']);
    if (!splitProjectId($id) || ($newDraft && !$privateDraft) || ($privateDraft && ($metadata['listed'] ?? false)!==false)) throw new InvalidArgumentException('Ungültiger Projektentwurf.');
    $metadata=splitProjectMetadata($metadata);
    $path=splitProjectPrivatePath('state');
    $mask=umask(0077);
    try {
        splitAtomicSiteConfigUpdate($path,'project-catalog',static function()use($id,$metadata,$revision,$privateDraft,$newDraft):string {
            $registry=splitProjectRegistry();$state=splitProjectCatalogState();
            if (!hash_equals(splitProjectCatalogRevision($registry,$state),$revision)) throw new InvalidArgumentException('Projektliste geändert. Bitte neu laden.');
            if ($privateDraft) {
                if (isset($registry[$id]) || ($newDraft ? isset($state['entries'][$id]) : !isset($state['entries'][$id]))) throw new InvalidArgumentException('Projektkennung bereits vergeben oder Entwurf nicht mehr vorhanden.');
            } elseif (!isset($registry[$id])) throw new InvalidArgumentException('Projekt nicht freigegeben.');
            if (!isset($state['entries'][$id]) && count($state['entries']) >= 128) throw new InvalidArgumentException('Projektkatalog voll.');
            if ($metadata['listed'] && ($registry[$id]['access'] !== 'public' || $registry[$id]['status'] !== 'verified')) throw new InvalidArgumentException('Nur ausdrücklich öffentliche, geprüfte Projekte dürfen gelistet werden.');
            $state['entries'][$id]=$metadata;
            return json_encode($state,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT)."\n";
        },static function()use($id,$admin,$privateDraft,$newDraft):void {
            splitRecordAudit(splitCmsDatabase(),splitSiteConfig()['site_id'],$admin['user_id'], $privateDraft ? ($newDraft ? 'project.draft_created' : 'project.draft_edited') : 'project.catalog_edited','project',$id,[],gmdate('Y-m-d\TH:i:s\Z'));
        });
    } finally { umask($mask); }
}
