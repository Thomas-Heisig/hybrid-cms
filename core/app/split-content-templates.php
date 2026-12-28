<?php
declare(strict_types=1);

require_once __DIR__ . '/split-site-config.php';
require_once __DIR__ . '/split-content-types.php';
require_once __DIR__ . '/split-content-layout.php';

const SPLIT_TEMPLATE_HISTORY_LIMIT = 200;

function splitTemplateDefaultState(string $siteId): array
{
    return ['schema_version'=>1,'site_id'=>$siteId,'active'=>0,'draft'=>null,
        'revisions'=>[['revision'=>0,'at'=>'','layouts'=>[]]]];
}

/** A role default is declarative only. Existing content metadata is never rewritten. */
function splitTemplateLayouts(mixed $raw): array
{
    if (!is_array($raw)) throw new InvalidArgumentException('Ungültige Vorlagenauswahl.');
    $roles = splitContentTypeLabels();
    $result = [];
    foreach ($raw as $role=>$layout) {
        if (!is_string($role) || !isset($roles[$role]) || !is_string($layout)) {
            throw new InvalidArgumentException('Nicht unterstützter Inhaltstyp.');
        }
        if ($layout === '') continue;
        if (!isset(SPLIT_CONTENT_LAYOUT_TYPES[$layout])) throw new InvalidArgumentException('Nicht unterstützte Vorlage.');
        $result[$role] = $layout;
    }
    ksort($result);
    return $result;
}

function splitTemplateStateValidate(array $state, string $siteId): array
{
    if (array_diff(array_keys($state),['schema_version','site_id','active','draft','revisions'])!==[]
        || count($state)!==5 || ($state['schema_version']??null)!==1 || ($state['site_id']??null)!==$siteId
        || !is_int($state['active']??null) || !is_array($state['revisions']??null)
        || !array_is_list($state['revisions']) || count($state['revisions'])<1
        || count($state['revisions'])>SPLIT_TEMPLATE_HISTORY_LIMIT) throw new InvalidArgumentException('Ungültiger Vorlagenstand.');
    $revisions=[];
    foreach ($state['revisions'] as $i=>$entry) {
        if (!is_array($entry) || count($entry)!==3 || ($entry['revision']??null)!==$i
            || !is_string($entry['at']??null) || ($i===0 ? $entry['at']!==''
                : preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z\z/D',$entry['at'])!==1)) {
            throw new InvalidArgumentException('Ungültiger Vorlagenverlauf.');
        }
        $revisions[]=['revision'=>$i,'at'=>$entry['at'],'layouts'=>splitTemplateLayouts($entry['layouts']??null)];
    }
    if ($state['active']!==count($revisions)-1 || $revisions[0]['layouts']!==[]) throw new InvalidArgumentException('Ungültige aktive Vorlage.');
    return ['schema_version'=>1,'site_id'=>$siteId,'active'=>$state['active'],
        'draft'=>$state['draft']===null?null:splitTemplateLayouts($state['draft']),'revisions'=>$revisions];
}

function splitTemplateReadState(): array
{
    $siteId=splitSiteConfig()['site_id'];
    $path=splitSiteConfigFile('content-layout-defaults.json');
    if (!file_exists($path) && !is_link($path)) return splitTemplateDefaultState($siteId);
    if (is_link($path) || !is_file($path)) throw new SplitRuntimeException('Vorlagenkonfiguration nicht verfügbar.');
    $raw=file_get_contents($path,false,null,0,524289);
    if ($raw===false || strlen($raw)>524288) throw new SplitRuntimeException('Vorlagenkonfiguration zu groß oder nicht lesbar.');
    try {
        $state=json_decode($raw,true,12,JSON_THROW_ON_ERROR);
        if (!is_array($state)) throw new InvalidArgumentException('Ungültige Vorlagenkonfiguration.');
        return splitTemplateStateValidate($state,$siteId);
    } catch (InvalidArgumentException|JsonException $error) {
        throw new SplitRuntimeException('Vorlagenkonfiguration ungültig.',0,$error);
    }
}

function splitTemplateRevisionToken(array $state): string
{
    return hash('sha256',json_encode($state,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
}

function splitTemplateTransition(array $state,string $action,mixed $input,string $now): array
{
    $state=splitTemplateStateValidate($state,$state['site_id']);
    if ($action==='save') {
        $state['draft']=splitTemplateLayouts($input);
    } elseif ($action==='discard') {
        $state['draft']=null;
    } elseif ($action==='restore') {
        if (!is_int($input) || !isset($state['revisions'][$input])) throw new InvalidArgumentException('Vorlagenfassung nicht gefunden.');
        $state['draft']=$state['revisions'][$input]['layouts'];
    } elseif ($action==='publish') {
        if ($state['draft']===null) throw new InvalidArgumentException('Kein Vorlagenentwurf gespeichert.');
        if ($state['draft']!==$state['revisions'][$state['active']]['layouts']) {
            if (count($state['revisions'])>=SPLIT_TEMPLATE_HISTORY_LIMIT) throw new InvalidArgumentException('Vorlagenverlauf voll. Bestehende Fassungen bleiben erhalten.');
            $state['active']++;
            $state['revisions'][]=['revision'=>$state['active'],'at'=>$now,'layouts'=>$state['draft']];
        }
        $state['draft']=null;
    } else throw new InvalidArgumentException('Ungültige Vorlagenaktion.');
    return splitTemplateStateValidate($state,$state['site_id']);
}

function splitSaveTemplateState(string $action,mixed $input,string $expected,string $actor): void
{
    $siteId=splitSiteConfig()['site_id'];
    $cms=splitCmsDatabase();
    splitAssertAdminActor($cms,$siteId,$actor);
    if (preg_match('/\A[a-f0-9]{64}\z/D',$expected)!==1) throw new InvalidArgumentException('Ungültige Vorlagenfassung.');
    splitAtomicSiteConfigUpdate(splitSiteConfigFile('content-layout-defaults.json'),'content-layout-defaults',
        static function() use($action,$input,$expected,$cms,$siteId,$actor): ?string {
            $old=splitTemplateReadState();
            if (!hash_equals(splitTemplateRevisionToken($old),$expected)) throw new InvalidArgumentException('Vorlagen wurden geändert. Bitte neu laden.');
            $new=splitTemplateTransition($old,$action,$input,gmdate('Y-m-d\TH:i:s\Z'));
            if ($old===$new) return null;
            splitRecordAudit($cms,$siteId,$actor,'content_template.change_requested','site',$siteId,['action'=>$action,'revision'=>$new['active']],gmdate('Y-m-d\TH:i:s\Z'));
            return json_encode($new,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";
        },static function()use($cms,$siteId,$actor,$action):void {
            splitRecordAudit($cms,$siteId,$actor,'content_template.changed','site',$siteId,['action'=>$action],gmdate('Y-m-d\TH:i:s\Z'));
        });
}

function splitTemplateLayoutMetadata(string $metadata,string $role,array $state): string
{
    $layout=$state['revisions'][$state['active']]['layouts'][$role]??null;
    if ($layout===null || splitContentLayoutRaw($metadata)!==null) return $metadata;
    $toggle=$layout==='bibliografie'?'1':'0';
    return splitContentLayoutMetadata($metadata,['type'=>$layout,'intro'=>'','search'=>$toggle,'letters'=>$toggle,'abbreviations'=>$toggle]);
}

function splitApplyNewContentTemplate(string $metadata,string $role): string
{
    return splitTemplateLayoutMetadata($metadata,$role,splitTemplateReadState());
}
