<?php
declare(strict_types=1);
$root=$argv[1]??'';
require_once $root.'/app/format.php';
require_once $root.'/app/canonical-editorial-store.php';
use HybridCms\PageBlocks\PublicBlockScope;
use HybridCms\PageBlocks\PublicBlockProvider;
use HybridCms\CanonicalEditorialStore\Store;
use function HybridCms\CanonicalEditorialMigration\plan;
$block=':::block content-filter {"version":"1"}';
function guard(bool $ok):void { if (!$ok) throw new LogicException('Native/canonical block authority boundary failed'); }
guard(str_contains(renderBody($block,'structured'),'Native adapter fixture'));
guard(renderBody(':::block content-filter {"version":"2"}','structured')==='');
$empty=['content'=>[],'versions'=>[],'working_drafts'=>[],'structured_content'=>[],'structured_versions'=>[],
    'structured_relations'=>[],'redirects'=>[]];
$store=Store::fromPlan('json',$root.'/state.json',plan($empty));
$provider=PublicBlockProvider::fromCanonicalSnapshot($store->backup(),time());
$canonical=PublicBlockScope::run($provider,fn()=>renderBody($block,'structured'));
guard(!str_contains($canonical,'Native adapter fixture')&&str_contains($canonical,'Keine veröffentlichten Inhalte'));
guard(PublicBlockScope::run($provider,fn()=>renderBody(':::block content-filter {"version":"2"}','structured'))==='');
guard(str_contains(renderBody($block,'structured'),'Native adapter fixture'));
echo "PASS fixed native adapter and exclusive canonical projection, real renderer\n";
