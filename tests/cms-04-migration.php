<?php
declare(strict_types=1);

require __DIR__ . '/../app/storage.php';

function checkMigration(bool $ok, string $message): void
{
    if (!$ok) { throw new RuntimeException($message); }
}

$driver = $argv[1] ?? '';
checkMigration(PHP_SAPI === 'cli' && getenv('HYBRID_CMS_MIGRATION_FIXTURE') === '1'
    && in_array($driver,['json','sqlite','mysql'],true), 'Use the isolated migration fixture only.');
if ($driver === 'mysql') {
    checkMigration(getenv('HYBRID_CMS_TEST_DATABASE') === 'ephemeral-mariadb'
        && getenv('CMS_DB_HOST') === '127.0.0.1' && getenv('CMS_DB_NAME') === 'hybrid_cms_ci',
        'The SQL migration fixture requires a disposable loopback database.');
}
starterSetup('Synthetische Migration CMS-04',$driver);
$store = starterStorage();
$base = ['title'=>'Fiktive Seite äö','excerpt'=>'Jetzt','body'=>'Originalfassung','body_format'=>'plain','type'=>'page'];
$published = $store->save(0,0,$base + ['slug'=>'legacy-public','status'=>'published']);
$draft = $store->save(0,0,$base + ['slug'=>'legacy-draft','status'=>'draft']);
$structured = $store->saveStructuredItem(0,0,[
    'title'=>'Bestehendes Thema','slug'=>'legacy-topic','summary'=>'Themenbeschreibung',
    'body'=>'Themeninhalt','type'=>'topic','status'=>'published',
],[]);
$publishedBefore = $store->publicPage('legacy-public');
checkMigration(($publishedBefore['body'] ?? '') === 'Originalfassung' && $store->publicPage('legacy-draft') === null,'Fixture precondition');

if ($driver === 'json') {
    starterLocked('content.lock',LOCK_EX,static function(): void {
        $path = starterPrivateFile('content.json');
        $state = starterReadJson($path);
        unset($state['cms_versions'],$state['cms_working_drafts'],$state['next_version_id'],
            $state['cms_structured_versions'],$state['next_structured_version_id']);
        foreach ($state['structured_content'] as &$row) { unset($row['published_version_id']); }
        unset($row);
        foreach ($state['content'] as &$row) { unset($row['published_version_id']); }
        unset($row);
        starterAtomicJson($path,$state);
    });
} else {
    $db = $driver === 'mysql' ? starterMysqlConnect(starterMysqlTarget()) : starterSqliteConnect();
    $db->exec('DROP TABLE cms_structured_public_edges');
    $db->exec('DROP TABLE cms_structured_public');
    $db->exec('DROP TABLE cms_structured_versions');
    $db->exec('DROP TABLE cms_working_drafts');
    $db->exec('DROP TABLE cms_content_versions');
    $db->exec('ALTER TABLE content DROP COLUMN published_version_id');
    $db->exec('UPDATE starter_settings SET schema_version=2 WHERE id=1');
}

$store->migrateVersions();
$publicVersion = $store->listVersions($published);
$draftVersion = $store->listVersions($draft);
foreach ([[$published,$publicVersion],[$draft,$draftVersion]] as [$id,$versions]) {
    checkMigration(count($versions) === 1,'Migration must create exactly one version per legacy row');
    $row = $store->getVersion($id,(int)$versions[0]['id']);
    checkMigration(($row['snapshot']['title'] ?? null) === $base['title'],'Migrated immutable snapshot differs');
}
$publicAfter = $store->publicPage('legacy-public');
checkMigration(($publicAfter['id'] ?? null) == $published && ($publicAfter['body'] ?? null) === $base['body'] &&
    ($publicAfter['published_at'] ?? null) === ($publishedBefore['published_at'] ?? null),'Publication or original publication date lost');
checkMigration($store->publicContentSummary($published) !== null && $store->publicContentSummary($draft) === null,'API visibility changed');
checkMigration($store->publicPage('legacy-draft') === null && $store->editorPage($draft) !== null,'Draft became public or was lost');
checkMigration($store->structuredItem($structured,true)?->title === 'Bestehendes Thema','Migration changed previous CMS-03 contents');
$before = $driver === 'json' ? file_get_contents(starterPrivateFile('content.json')) : null;
$store->migrateVersions();
checkMigration($store->listVersions($published) === $publicVersion && $store->listVersions($draft) === $draftVersion,'Migration is not idempotent');
checkMigration($driver !== 'json' || file_get_contents(starterPrivateFile('content.json')) === $before,'JSON changed on second migration');
checkMigration(!$store->structuredVersioningReady(), 'Legacy fixture still has structured revisions');
checkMigration($store->structuredItem($structured,true)?->title === 'Bestehendes Thema', 'Legacy public read failed');
try {
    $store->saveStructuredItem($structured,1,[
        'title'=>'Gesperrter Schreibvorgang','slug'=>'legacy-topic','summary'=>'',
        'body'=>'','type'=>'topic','status'=>'draft',
    ],[]);
    throw new LogicException('Unmigrated structured write accepted');
} catch (StorageValidationException) {}
$store->migrateRedirects();
$store->migrateStructuredVersions();
$structuredHistory = $store->listStructuredVersions($structured);
checkMigration($store->structuredVersioningReady() &&
    $store->structuredItem($structured,true)?->title === 'Bestehendes Thema' &&
    count($structuredHistory) === 1 && $structuredHistory[0]['published'] &&
    $structuredHistory[0]['updated_by'] === 'migration',
    'Structured migration lost publication, manufactured history or did not record its source');
$store->migrateStructuredVersions();
checkMigration($store->listStructuredVersions($structured) === $structuredHistory, 'Structured migration is not idempotent');
echo "PASS CMS-04 classic and structured migrations ($driver)\n";
