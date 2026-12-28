<?php
declare(strict_types=1);
$project = dirname(__DIR__);

function expect(bool $ok, string $reason): void { if (!$ok) { throw new RuntimeException($reason); } }
function reject(callable $fn, string $reason): void { try { $fn(); } catch (InvalidArgumentException | RuntimeException $error) { return; } throw new RuntimeException($reason); }
function removeTestTree(string $path): void {
    if (is_dir($path) && !is_link($path)) { foreach (new FilesystemIterator($path) as $entry) { removeTestTree($entry->getPathname()); } rmdir($path); }
    else { unlink($path); }
}
// Use a child process so SQLite handles are closed before cleanup on Windows.
if (count($argv) === 1) {
    $testRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cms-design-history-test-' . bin2hex(random_bytes(8));
    $process = proc_open([PHP_BINARY, __FILE__, $testRoot], [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes);
    expect(is_resource($process), 'Test worker');
    fclose($pipes[0]); echo stream_get_contents($pipes[1]); fwrite(STDERR, stream_get_contents($pipes[2])); fclose($pipes[1]); fclose($pipes[2]);
    $status = proc_close($process);
    if (is_dir($testRoot) && !is_link($testRoot) && realpath(dirname($testRoot)) === realpath(sys_get_temp_dir())) { removeTestTree($testRoot); }
    exit($status);
}
$root = $argv[1];
expect(count($argv) === 2 && preg_match('/\Acms-design-history-test-[a-f0-9]{16}\z/D', basename($root))===1 && realpath(dirname($root))===realpath(sys_get_temp_dir()) && !file_exists($root), 'Test isolation');
$beforeRoot = getenv('CMS_INSTANCE_ROOT'); $beforePassword = getenv('CMS_BOOTSTRAP_PASSWORD');
try {
    foreach ([$root . '/content-data/site-config', $root . '/private/state', $root . '/content-data/site-assets'] as $directory) {
        expect(mkdir($directory, 0700, true), 'Test root');
    }
    file_put_contents($root . '/content-data/site-config/site.json', json_encode(['schema_version' => 1, 'site_id' => 'design-test', 'site_key' => 'design-test', 'site_name' => 'Design test', 'language' => 'de']));
    putenv('CMS_INSTANCE_ROOT=' . $root); putenv('CMS_BOOTSTRAP_PASSWORD=' . bin2hex(random_bytes(24)));
    foreach ([['initialize-split-databases.php', $root], ['initialize-site.php'], ['bootstrap-admin.php', 'history-admin', 'Test']] as $arguments) {
        $command = array_shift($arguments);
        $proc = proc_open([PHP_BINARY, $project . '/core/bin/' . $command, ...$arguments], [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes);
        expect(is_resource($proc), 'Bootstrap process'); fclose($pipes[0]); $output=stream_get_contents($pipes[1]).stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]); expect(proc_close($proc)===0,$output);
    }
    require_once $project . '/core/app/split-runtime.php';
    require_once $project . '/core/app/split-website-elements.php';
    $cms = splitCmsDatabase(); $actor = (string) $cms->query("SELECT user_id FROM cms_users WHERE login_name='history-admin'")->fetchColumn();
    expect($actor !== '', 'Actor');
    expect(splitDesignHistoryList('theme-settings')['total'] === 0, 'Initial history');
    splitSaveThemeSettings('heimatatlas', ['accent'=>'#112233'], splitThemeSettingsRevision(splitThemeSettings()), $actor);
    expect(splitDesignHistoryList('theme-settings')['total'] === 1, 'First write');
    $default = splitDesignHistoryList('theme-settings')['items'][0]['id'];
    expect(splitDesignHistoryRead($default)['before_json'] === null,'Default captured');
    splitSaveThemeSettings('heimatatlas', ['accent'=>'#112233'], splitThemeSettingsRevision(splitThemeSettings()), $actor);
    expect(splitDesignHistoryList('theme-settings')['total'] === 1, 'No-op should not add history');
    $stale = splitDesignHistoryRevision('theme-settings');
    splitSaveThemeSettings('heimatatlas', ['accent'=>'#445566'], splitThemeSettingsRevision(splitThemeSettings()), $actor);
    $list = splitDesignHistoryList('theme-settings'); expect($list['total'] === 2, 'Second write');
    $previous = null; foreach ($list['items'] as $item) { if (!$item['default']) { $previous=$item['id']; } }
    expect(is_string($previous), 'Prior settings saved');
    reject(fn()=>splitDesignHistoryRestore($previous,$stale,$actor),'Stale revision accepted');
    reject(fn()=>splitDesignHistoryRestore($previous,splitDesignHistoryRevision('theme-settings'),str_repeat('a',32)),'Unknown actor accepted');
    splitDesignHistoryRestore($previous,splitDesignHistoryRevision('theme-settings'),$actor);
    expect(splitThemeSettings()['heimatatlas']['accent']==='#112233','Restore prior setting');
    expect(splitDesignHistoryList('theme-settings')['total']===3,'Restore must save prior current config');
    splitDesignHistoryRestore($default,splitDesignHistoryRevision('theme-settings'),$actor);
    expect(splitThemeSettings()===[],'Restore defaults');
    $elements = splitWebsiteElementsDefaults(); $elements['enabled']=true; $elements['navigation']=[['label'=>'Start','target'=>'route:home']];
    splitSaveWebsiteElements($elements,splitWebsiteElementsRevision(splitWebsiteElements()),$actor);
    $elements['navigation']=[['label'=>'Zeitreise','target'=>'route:chronology']];
    splitSaveWebsiteElements($elements,splitWebsiteElementsRevision(splitWebsiteElements()),$actor);
    $priorNavigation = null;foreach(splitDesignHistoryList('website-elements')['items'] as $item){if(!$item['default']){$priorNavigation=$item['id'];}}
    expect(is_string($priorNavigation),'Navigation history');
    splitDesignHistoryRestore($priorNavigation,splitDesignHistoryRevision('website-elements'),$actor);
    expect(splitWebsiteElements()['navigation'][0]['label']==='Start','Navigation restored');
    splitSaveThemeSelection('heimatatlas',null,$actor);
    splitSaveThemeSelection('klar','heimatatlas',$actor);
    $priorTheme=null;foreach(splitDesignHistoryList('theme-selection')['items'] as $item){if(!$item['default']){$priorTheme=$item['id'];}}
    expect(is_string($priorTheme),'Selection captured');
    splitDesignHistoryRestore($priorTheme,splitDesignHistoryRevision('theme-selection'),$actor);
    expect(splitThemeSelection()==='heimatatlas','Theme selection restored through regular API');
    reject(fn()=>splitDesignHistoryRead('../site.json'),'Traversal accepted');
    $target = splitDesignHistoryDirectory().DIRECTORY_SEPARATOR.$priorNavigation.'.json';
    $entry = json_decode(file_get_contents($target),true); $entry['site_id']='other-site'; file_put_contents($target,json_encode($entry));
    reject(fn()=>splitDesignHistoryRead($priorNavigation),'Foreign site accepted');
    expect(!is_file($root.'/content-data/site-config/design-history.json'),'Private history exposed');
    echo "Design history OK: changes/default/no-op/restore/conflicts/auth/site isolation/navigation/selection\n";
} finally {
    putenv($beforeRoot === false ? 'CMS_INSTANCE_ROOT' : 'CMS_INSTANCE_ROOT='.$beforeRoot);
    putenv($beforePassword === false ? 'CMS_BOOTSTRAP_PASSWORD' : 'CMS_BOOTSTRAP_PASSWORD='.$beforePassword);
    // Parent process removes the isolated test directory once handles close.
}
