<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/core/app/split-calculators.php';
function requirePreset(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
$state=['schema_version'=>1,'site_id'=>'preset-fixture','enabled'=>true,'definitions'=>[]];
$presets=splitCalculatorPresets();
requirePreset(count($presets)>=14,'Expected core starter library');
foreach($presets as $key=>$preset) {
    $selected=splitCalculatorPresetDraft($key,$state);
    $definition=$selected['definition'];
    requirePreset($definition['status']==='draft','Preset unexpectedly published');
    $state['definitions'][]=$definition;
    if ($definition['kind']==='calculator') {
        $result=\HybridCms\Calculator\evaluateCalculator(\HybridCms\Calculator\CalculatorDefinition::fromArray($definition),$selected['example']);
        requirePreset(abs($result['result']-$preset['expected'])<0.000001,'Wrong sample result for '.$key);
    } else requirePreset($definition['rows']===[],'Table starter contains fictitious data');
}
requirePreset(splitPublicCalculatorDefinitions($state)===[],'Private templates leaked');
$duplicate=splitCalculatorPresetDraft('rectangle_area',$state);
requirePreset($duplicate['definition']['id']==='rectangle_area_2','Template identifier collision');
$state['definitions'][]=$duplicate['definition'];
requirePreset(splitCalculatorPresetDraft('rectangle_area',$state)['definition']['id']==='rectangle_area_3','Repeated template identifier collision');
$form=['id'=>'test','title'=>'Rechner','formula'=>'a*2','unit'=>'m','hints'=>"Erster Hinweis\n\nZweiter Hinweis",'inputs'=>[
    ['key'=>'a','label'=>'A','unit'=>'m','min'=>'0','max'=>'','sample'=>'7'],
    ['key'=>'','label'=>'','unit'=>'','min'=>'','max'=>'','sample'=>'']]];
$draft=splitCalculatorBuildDraft($form,'preset-fixture');
requirePreset($draft['definition']['status']==='draft' && count($draft['definition']['inputs'])===1 && count($draft['definition']['hints'])===2,'Builder did not normalize correctly');
requirePreset(\HybridCms\Calculator\evaluateCalculator(\HybridCms\Calculator\CalculatorDefinition::fromArray($draft['definition']),$draft['example'])['result']===14.0,'Builder sample evaluation');
function expectInvalidPreset(callable $fn):void {
    try {$fn();} catch (InvalidArgumentException $expected) {return;}
    throw new RuntimeException('Invalid definition was accepted');
}
expectInvalidPreset(static fn()=>splitCalculatorBuildDraft(array_replace($form,['formula'=>'unknown+2']),'preset-fixture'));
expectInvalidPreset(static fn()=>splitCalculatorBuildDraft(array_replace($form,['formula'=>'system("id")']),'preset-fixture'));
expectInvalidPreset(static fn()=>splitCalculatorBuildDraft(array_replace($form,['status'=>'published']),'preset-fixture'));
expectInvalidPreset(static fn()=>splitCalculatorBuildDraft(array_replace($form,['inputs'=>array_fill(0,9,$form['inputs'][0])]),'preset-fixture'));
expectInvalidPreset(static fn()=>splitCalculatorPresetDraft('not-a-template',$state));
echo 'All core calculator starter samples, draft visibility, identifier collisions and validated no-code builder passed.'.PHP_EOL;
