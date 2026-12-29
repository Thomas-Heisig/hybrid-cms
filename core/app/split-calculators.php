<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'calculator.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-site-config.php';
require_once __DIR__.'/split-calculator-tools.php';

function splitCalculatorState(): array
{
    $siteId = splitSiteConfig()['site_id'];
    $path = splitSiteConfigFile('calculators.json');
    if (is_link($path)) {
        throw new SplitRuntimeException('Die Rechnerkonfiguration darf kein symbolischer Link sein.');
    }
    if (!file_exists($path)) {
        return ['schema_version' => 1, 'site_id' => $siteId, 'enabled' => false, 'definitions' => []];
    }
    $bytes = is_file($path) && is_readable($path) ? file_get_contents($path, false, null, 0, 60001) : false;
    if (!is_string($bytes) || strlen($bytes) > 60000) {
        throw new SplitRuntimeException('Die Rechnerkonfiguration ist nicht lesbar oder zu groß.');
    }
    try {
        return splitValidateCalculatorState(json_decode($bytes, true, 32, JSON_THROW_ON_ERROR), $siteId);
    } catch (JsonException | InvalidArgumentException $error) {
        throw new SplitRuntimeException('Die Rechnerkonfiguration ist ungültig.', 0, $error);
    }
}

function splitValidateCalculatorState(mixed $state, string $siteId): array
{
    if (!is_array($state) || count($state) !== 4
        || ($state['schema_version'] ?? null) !== 1 || ($state['site_id'] ?? null) !== $siteId
        || !is_bool($state['enabled'] ?? null) || !is_array($state['definitions'] ?? null)
        || !array_is_list($state['definitions']) || count($state['definitions']) > 100) {
        throw new InvalidArgumentException('Ungültiger Rechnerbestand.');
    }
    $items = [];
    foreach ($state['definitions'] as $definition) {
        if (!is_array($definition)) {
            throw new InvalidArgumentException('Eine Rechnerdefinition ist ungültig.');
        }
        $allowed = ($definition['kind'] ?? null) === 'calculator'
            ? ['kind', 'status', 'id', 'title', 'inputs', 'formula', 'hints', 'unit']
            : ['kind', 'status', 'id', 'title', 'columns', 'rows'];
        if (array_diff(array_keys($definition), $allowed) !== []) {
            throw new InvalidArgumentException('Die Definition enthält unbekannte Felder.');
        }
        foreach (['inputs' => ['key', 'label', 'unit', 'type', 'required', 'min', 'max', 'options'],
            'columns' => ['key', 'label', 'unit', 'type', 'format']] as $group => $keys) {
            if (!isset($definition[$group]) || !is_array($definition[$group])) {
                continue;
            }
            foreach ($definition[$group] as $entry) {
                if (!is_array($entry) || array_diff(array_keys($entry), $keys) !== []) {
                    throw new InvalidArgumentException('Eine Eingabe oder Spalte enthält unbekannte Felder.');
                }
                $options = $entry['options'] ?? [];
                if (!is_array($options) || !array_is_list($options)) {
                    throw new InvalidArgumentException('Die Auswahloptionen sind ungültig.');
                }
                foreach ($options as $option) {
                    if (!is_array($option) || array_diff(array_keys($option), ['value', 'label']) !== []) {
                        throw new InvalidArgumentException('Eine Auswahloption enthält unbekannte Felder.');
                    }
                }
            }
        }
        $definition = \HybridCms\Calculator\normalizeDefinition($definition);
        if (isset($items[$definition['id']])) {
            throw new InvalidArgumentException('Eine Rechnerkennung ist doppelt.');
        }
        $items[$definition['id']] = $definition;
    }
    $state['definitions'] = array_values($items);
    return $state;
}

/** Public output exists only when enabled and at least one usable item is published. */
function splitPublicCalculatorDefinitions(?array $state = null): array
{
    $state ??= splitCalculatorState();
    if (!$state['enabled']) {
        return [];
    }
    return array_values(array_filter($state['definitions'], static fn(array $item): bool =>
        $item['status'] === 'published' && ($item['kind'] === 'calculator' || $item['rows'] !== [])
    ));
}

function splitPublicCalculatorAvailable():bool {
    return splitPublicCalculatorDefinitions()!==[]||splitPublicAuditedCalculatorTools()!==[];
}

function splitCalculatorRevision(array $state): string
{
    return hash('sha256', json_encode($state, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}

function splitSaveCalculatorState(array $state, string $expected, string $actorId): bool
{
    $siteId = splitSiteConfig()['site_id'];
    $state = splitValidateCalculatorState($state, $siteId);
    $bytes = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    if (strlen($bytes) > 60000 || preg_match('/\A[a-f0-9]{64}\z/D', $expected) !== 1) {
        throw new InvalidArgumentException('Der Rechnerbestand ist zu groß oder die Revision ungültig.');
    }
    $cms = splitCmsDatabase();
    splitAssertAdminActor($cms, $siteId, $actorId);
    $reportSaved = true;
    splitAtomicSiteConfigUpdate(splitSiteConfigFile('calculators.json'), 'calculators',
        static function () use ($state, $expected, $bytes, $cms, $siteId, $actorId): ?string {
            $current = splitCalculatorState();
            if (!hash_equals(splitCalculatorRevision($current), $expected)) {
                throw new InvalidArgumentException('Die Rechner wurden zwischenzeitlich geändert. Bitte neu laden.');
            }
            if (hash_equals(splitCalculatorRevision($current), splitCalculatorRevision($state))) {
                return null;
            }
            splitRecordAudit($cms, $siteId, $actorId, 'calculators.change_requested', 'site', $siteId,
                ['definitions' => count($state['definitions'])], gmdate('Y-m-d\TH:i:s\Z'));
            return $bytes;
        },
        static function () use ($cms, $siteId, $actorId, &$reportSaved): void {
            try {
                splitRecordAudit($cms, $siteId, $actorId, 'calculators.changed', 'site', $siteId,
                    [], gmdate('Y-m-d\TH:i:s\Z'));
            } catch (PDOException $error) {
                error_log('Calculator configuration saved but audit event failed: ' . $error->getMessage());
                $reportSaved = false;
            }
        }
    );
    return $reportSaved;
}

/** Neutral core starter library; each choice becomes a new private, editable definition. */
function splitCalculatorPresets(): array
{
    $number = static fn(string $key, string $label, string $unit = '', ?float $min = 0.0, ?float $max = null): array =>
        ['key'=>$key, 'label'=>$label, 'unit'=>$unit, 'type'=>'number', 'required'=>true, 'min'=>$min, 'max'=>$max];
    $make = static fn(string $id, string $title, array $inputs, string $formula, string $unit, array $example, float $expected, array $hints = []): array => [
        'definition'=>['kind'=>'calculator', 'status'=>'draft', 'id'=>$id, 'title'=>$title, 'inputs'=>$inputs,
            'formula'=>$formula, 'unit'=>$unit, 'hints'=>$hints], 'example'=>$example, 'expected'=>$expected,
    ];
    $templates = [
        'percent_value'=>$make('percent_value','Prozentwert',[$number('base','Grundwert'),$number('rate','Prozentsatz','%',0,100)],'base*rate/100','',['base'=>250,'rate'=>10],25),
        'percent_share'=>$make('percent_share','Prozentualer Anteil',[$number('part','Anteil'),$number('total','Gesamtwert','',0.000001)],'part/total*100','%',['part'=>30,'total'=>120],25),
        'discount_price'=>$make('discount_price','Preis nach Rabatt',[$number('price','Ursprünglicher Preis','€'),$number('discount','Rabatt','%',0,100)],'price*(1-discount/100)','€',['price'=>80,'discount'=>25],60),
        'net_to_gross'=>$make('net_to_gross','Nettobetrag in Bruttobetrag',[$number('net','Nettobetrag','€'),$number('rate','Gewählter Aufschlag','%')],'net*(1+rate/100)','€',['net'=>100,'rate'=>10],110,['Der Prozentsatz wird eingegeben, nicht aus Rechts- oder Steuervorschriften abgeleitet.']),
        'gross_to_net'=>$make('gross_to_net','Bruttobetrag in Nettobetrag',[$number('gross','Bruttobetrag','€'),$number('rate','Gewählter Aufschlag','%')],'gross/(1+rate/100)','€',['gross'=>110,'rate'=>10],100,['Der Prozentsatz wird eingegeben, nicht aus Rechts- oder Steuervorschriften abgeleitet.']),
        'rectangle_area'=>$make('rectangle_area','Rechteckfläche',[$number('length','Länge','m'),$number('width','Breite','m')],'length*width','m²',['length'=>4,'width'=>3],12),
        'cuboid_volume'=>$make('cuboid_volume','Quadervolumen',[$number('length','Länge','m'),$number('width','Breite','m'),$number('height','Höhe','m')],'length*width*height','m³',['length'=>4,'width'=>3,'height'=>2],24),
        'circle_area'=>$make('circle_area','Kreisfläche',[$number('radius','Radius','m')],'3.141592653589793*radius*radius','m²',['radius'=>2],4*M_PI),
        'travel_minutes'=>$make('travel_minutes','Reisezeit einschließlich Pause',[$number('distance','Entfernung','km'),$number('speed','Mittlere Geschwindigkeit','km/h',0.1),$number('pause','Pause','min')],'distance/speed*60+pause','min',['distance'=>8,'speed'=>4,'pause'=>15],135,['Einfache Schätzung ohne Verkehr, Umwege oder Höhenunterschiede.']),
        'map_distance'=>$make('map_distance','Kartenmaßstab',[$number('cm','Länge auf Karte','cm'),$number('scale','Maßstabsnenner (1:n)','',1)],'cm*scale/100000','km',['cm'=>3,'scale'=>25000],0.75),
        'years_difference'=>$make('years_difference','Differenz zweier Jahreszahlen',[$number('start','Erstes Jahr','',null),$number('end','Zweites Jahr','',null)],'end-start','Jahre',['start'=>860,'end'=>1960],1100,['Rechnet nur numerisch; Kalenderdaten, Jahreswechsel und historische Jahreszählungen müssen gesondert beurteilt werden.']),
        'temperature'=>$make('temperature','Celsius in Fahrenheit',[$number('celsius','Temperatur','°C',-273.15)],'celsius*9/5+32','°F',['celsius'=>20],68),
        'area_hectare'=>$make('area_hectare','Quadratmeter in Hektar',[$number('square_meters','Fläche','m²')],'square_meters/10000','ha',['square_meters'=>20000],2),
        'comparison_table'=>['definition'=>['kind'=>'table','status'=>'draft','id'=>'comparison_table','title'=>'Vergleichstabelle',
            'columns'=>[['key'=>'name','label'=>'Bezeichnung','type'=>'text'],['key'=>'value','label'=>'Wert','type'=>'number','format'=>2]], 'rows'=>[]], 'example'=>[], 'expected'=>null],
    ];
    return $templates;
}

function splitCalculatorPresetDraft(string $key, array $state): array
{
    $preset = splitCalculatorPresets()[$key] ?? null;
    if ($preset === null) throw new InvalidArgumentException('Unbekannte Rechner-Vorlage.');
    $definition = $preset['definition'];
    $used = array_fill_keys(array_column($state['definitions'], 'id'), true);
    $base = $definition['id'];
    for ($suffix = 2; isset($used[$definition['id']]); $suffix++) $definition['id'] = $base . '_' . $suffix;
    $definition = splitValidateCalculatorState(['schema_version'=>1,'site_id'=>$state['site_id'],'enabled'=>false,'definitions'=>[$definition]],$state['site_id'])['definitions'][0];
    return ['definition'=>$definition,'example'=>$preset['example']];
}

/** Converts a bounded no-code numeric form to the same validated draft used by the JSON editor. */
function splitCalculatorBuildDraft(mixed $form, string $siteId): array
{
    if (!is_array($form) || array_diff(array_keys($form), ['id','title','formula','unit','hints','inputs']) !== []
        || !is_array($form['inputs'] ?? null) || !array_is_list($form['inputs']) || count($form['inputs']) > 8) {
        throw new InvalidArgumentException('Ungültige Eingaben für den Rechner-Assistenten.');
    }
    foreach (['id','title','formula','unit','hints'] as $field) {
        if (!is_string($form[$field] ?? null) || !mb_check_encoding($form[$field],'UTF-8')) throw new InvalidArgumentException('Ungültiges Textfeld im Rechner-Assistenten.');
    }
    if (strlen($form['hints']) > 20000) throw new InvalidArgumentException('Hinweise sind zu lang.');
    $inputs = []; $example = [];
    foreach ($form['inputs'] as $row) {
        if (!is_array($row) || array_diff(array_keys($row),['key','label','unit','min','max','sample']) !== []) throw new InvalidArgumentException('Ungültige Eingabezeile.');
        foreach (['key','label','unit','min','max','sample'] as $field) {
            if (!is_string($row[$field] ?? null) || strlen($row[$field]) > 180 || !mb_check_encoding($row[$field],'UTF-8')) throw new InvalidArgumentException('Ungültiges Feld in einer Eingabezeile.');
            $row[$field] = trim($row[$field]);
        }
        if (implode('', $row) === '') continue;
        $input = ['key'=>$row['key'],'label'=>$row['label'],'unit'=>$row['unit'],'type'=>'number','required'=>true];
        foreach (['min','max'] as $bound) if ($row[$bound] !== '') $input[$bound] = $row[$bound];
        $inputs[] = $input;
        if ($row['sample'] !== '') $example[$row['key']] = \HybridCms\Calculator\number($row['sample'], $row['label']);
    }
    if ($inputs === []) throw new InvalidArgumentException('Bitte mindestens eine Recheneingabe definieren.');
    $hints = array_values(array_filter(array_map('trim', preg_split('/\R/u',$form['hints']) ?: []), static fn(string $line): bool => $line !== ''));
    $draft = ['kind'=>'calculator','status'=>'draft','id'=>$form['id'],'title'=>$form['title'],'inputs'=>$inputs,'formula'=>$form['formula'],'unit'=>$form['unit'],'hints'=>$hints];
    $definition = splitValidateCalculatorState(['schema_version'=>1,'site_id'=>$siteId,'enabled'=>false,'definitions'=>[$draft]],$siteId)['definitions'][0];
    return ['definition'=>$definition,'example'=>$example];
}
