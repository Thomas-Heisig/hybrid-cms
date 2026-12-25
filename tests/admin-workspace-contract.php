<?php
declare(strict_types=1);

$root=$argv[1]??dirname(__DIR__);
require_once $root.'/app/admin-layout.php';
require_once $root.'/app/admin-workspace.php';
function requireWorkspace(bool $ok):void { if (!$ok) throw new LogicException('Admin workspace contract failed'); }
$keys=array_keys(adminNavItems());
requireWorkspace(array_keys(adminWorkspaceLinks())===$keys);
$grouped=[];foreach(adminNavGroups(adminNavItems()) as $group) foreach($group as $key=>$item) $grouped[]=$key;
sort($keys);sort($grouped);requireWorkspace($keys===$grouped);
requireWorkspace(adminNavActiveKey(['inhalte'=>[],'struktur'=>[]],'struktur')==='struktur');
requireWorkspace(adminNavActiveKey(['inhalte'=>[]],'struktur')==='inhalte');
requireWorkspace(adminNavActiveKey(['inhalte'=>[]],'medien')==='medien');
if (($argv[2]??'')==='adapter') {
    requireWorkspace(adminWorkspaceSection(['bereich'=>'legacy'],null)==='betrieb');
    requireWorkspace(adminWorkspaceSection([], 'save')==='inhalte');
    try {
        adminWorkspaceSection([], 'invalid-adapter-result');
        throw new RuntimeException('Invalid site section accepted');
    } catch (LogicException) {}
} else {
    requireWorkspace(adminWorkspaceSection(['bereich'=>'struktur'],null)==='struktur');
    requireWorkspace(adminWorkspaceSection(['bearbeiten'=>'1'],null)==='inhalte');
    requireWorkspace(adminWorkspaceSection([], 'create-youtube-media')==='medien');
    requireWorkspace(adminWorkspaceSection([], 'apply-core-patch')==='updates');
    foreach (['git-sync-baseline','git-sync-export','git-sync-plan','git-sync-retire'] as $action) {
        requireWorkspace(adminWorkspaceSection([], $action)==='sicherung');
    }
    requireWorkspace(adminWorkspaceSection([], 'load-demo-data')==='uebersicht');
    requireWorkspace(adminWorkspaceSection(['bereich'=>['inhalte']],null)==='uebersicht');
    requireWorkspace(adminWorkspaceSection(['bereich'=>'unknown'],null)==='uebersicht');
}
echo "PASS shared menu registry and fixed workspace classification\n";
