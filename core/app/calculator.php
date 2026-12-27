<?php
declare(strict_types=1);

namespace HybridCms\Calculator;

require_once __DIR__ . '/storage.php';

function enabled(): bool
{
    return getenv('CMS_CALCULATOR_ENABLED') === '1';
}

function text(mixed $value, string $field, int $limit = 180, bool $required = false): string
{
    if (!is_string($value) || strlen($value) > $limit || !mb_check_encoding($value, 'UTF-8') ||
        ($required && trim($value) === '')) {
        throw new \InvalidArgumentException('Bitte ' . $field . ' als gültigen Text angeben.');
    }
    return trim($value);
}

function identifier(mixed $value): string
{
    $id = text($value, 'Kennung', 80, true);
    if (!preg_match('/\A[a-zA-Z][a-zA-Z0-9_]*\z/D', $id)) {
        throw new \InvalidArgumentException('Kennungen dürfen nur Buchstaben, Zahlen und Unterstriche enthalten.');
    }
    return $id;
}

function number(mixed $value, string $label): float
{
    if ((!is_int($value) && !is_float($value) && !is_string($value)) ||
        (is_string($value) && !preg_match('/\A[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?\z/D', trim($value)))) {
        throw new \InvalidArgumentException('Bitte für „' . $label . '“ eine gültige Zahl angeben (Dezimalpunkt verwenden).');
    }
    $result = (float)$value;
    if (!is_finite($result)) {
        throw new \InvalidArgumentException('Die Zahl für „' . $label . '“ ist zu groß oder ungültig.');
    }
    return $result;
}

function listValue(mixed $value, string $label, int $limit): array
{
    if (!is_array($value) || !array_is_list($value) || count($value) > $limit) {
        throw new \InvalidArgumentException('Bitte ' . $label . ' als Liste mit höchstens ' . $limit . ' Einträgen angeben.');
    }
    return $value;
}

/** A bounded expression grammar, not PHP: literals, declared variables, + - * / and parentheses. */
final class Expression
{
    private array $tokens = [];
    private int $position = 0;
    public readonly array $tree;

    public function __construct(string $formula, array $keys)
    {
        if ($formula === '' || strlen($formula) > 2048) {
            throw new \InvalidArgumentException('Die Formel fehlt oder ist zu lang.');
        }
        $offset = 0;
        while ($offset < strlen($formula)) {
            if (!preg_match('/\G\s*(\d+(?:\.\d*)?(?:[eE][+-]?\d+)?|\.\d+(?:[eE][+-]?\d+)?|[a-zA-Z][a-zA-Z0-9_]*|[()+*\/-])/A',
                $formula, $match, 0, $offset)) {
                if (trim(substr($formula, $offset)) === '') { break; }
                throw new \InvalidArgumentException('Die Formel enthält ein unzulässiges Zeichen.');
            }
            $token = $match[1];
            if (ctype_alpha($token[0]) && !in_array($token, $keys, true)) {
                throw new \InvalidArgumentException('Unbekannte Eingabe in der Formel: ' . $token);
            }
            $this->tokens[] = $token;
            $offset += strlen($match[0]);
            if (count($this->tokens) > 256) {
                throw new \InvalidArgumentException('Die Formel ist zu komplex.');
            }
        }
        $this->tree = $this->parse(0, 0);
        if ($this->position !== count($this->tokens)) {
            throw new \InvalidArgumentException('Die Formel ist syntaktisch ungültig.');
        }
    }

    private function parse(int $minimum, int $depth): array
    {
        if ($depth > 32) { throw new \InvalidArgumentException('Die Formel ist zu tief verschachtelt.'); }
        $token = $this->tokens[$this->position++] ?? null;
        if ($token === '+' || $token === '-') {
            $left = ['unary', $token, $this->parse(3, $depth + 1)];
        } elseif ($token === '(') {
            $left = $this->parse(0, $depth + 1);
            if (($this->tokens[$this->position++] ?? null) !== ')') {
                throw new \InvalidArgumentException('In der Formel fehlt eine schließende Klammer.');
            }
        } elseif ($token !== null && ctype_alpha($token[0])) {
            $left = ['input', $token];
        } elseif ($token !== null && (ctype_digit($token[0]) || $token[0] === '.')) {
            $left = ['number', number($token, 'Formel')];
        } else {
            throw new \InvalidArgumentException('In der Formel fehlt eine Zahl oder Eingabe.');
        }
        while (isset($this->tokens[$this->position])) {
            $operator = $this->tokens[$this->position];
            $precedence = match ($operator) { '+', '-' => 1, '*', '/' => 2, default => -1 };
            if ($precedence < $minimum) { break; }
            $this->position++;
            $left = ['binary', $operator, $left, $this->parse($precedence + 1, $depth + 1)];
        }
        return $left;
    }

    public static function calculate(array $node, array $values): float
    {
        if ($node[0] === 'number') { return $node[1]; }
        if ($node[0] === 'input') {
            if (!array_key_exists($node[1], $values)) {
                throw new \InvalidArgumentException('Bitte die Zahl für „' . $node[1] . '“ angeben; sie wird für die Formel benötigt.');
            }
            return $values[$node[1]];
        }
        $left = self::calculate($node[2], $values);
        if ($node[0] === 'unary') { return $node[1] === '-' ? -$left : $left; }
        $right = self::calculate($node[3], $values);
        if ($node[1] === '/' && $right == 0.0) {
            throw new \InvalidArgumentException('Die Berechnung ist nicht möglich: Division durch null.');
        }
        $result = match ($node[1]) {
            '+' => $left + $right, '-' => $left - $right, '*' => $left * $right, '/' => $left / $right,
        };
        if (!is_finite($result)) { throw new \InvalidArgumentException('Das Ergebnis ist zu groß oder ungültig.'); }
        return $result;
    }
}

final readonly class CalculatorDefinition
{
    public array $inputs;
    public array $hints;
    public Expression $expression;

    public function __construct(
        public string $id,
        public string $title,
        array $inputs,
        public string $formula,
        array $hints = [],
        public string $unit = '',
    ) {
        identifier($id);
        text($title, 'Titel', 180, true);
        text($unit, 'Ergebniseinheit', 40);
        $normalized = [];
        foreach (listValue($inputs, 'Eingaben', 32) as $input) {
            if (!is_array($input)) { throw new \InvalidArgumentException('Eine Eingabedefinition ist ungültig.'); }
            $key = identifier($input['key'] ?? null);
            if (isset($normalized[$key])) { throw new \InvalidArgumentException('Doppelte Eingabekennung: ' . $key); }
            $label = text($input['label'] ?? null, 'Eingabebezeichnung', 180, true);
            $inputUnit = text($input['unit'] ?? '', 'Einheit', 40);
            $type = $input['type'] ?? null;
            if (!in_array($type, ['number', 'select'], true) || !is_bool($input['required'] ?? null)) {
                throw new \InvalidArgumentException('Eingabetyp oder Pflichtfeldangabe ist ungültig.');
            }
            $min = isset($input['min']) ? number($input['min'], $label . ' Minimum') : null;
            $max = isset($input['max']) ? number($input['max'], $label . ' Maximum') : null;
            if ($min !== null && $max !== null && $min > $max) {
                throw new \InvalidArgumentException('Minimum darf nicht größer als Maximum sein: ' . $label);
            }
            $options = [];
            if ($type === 'select') {
                foreach (listValue($input['options'] ?? null, 'Auswahloptionen', 100) as $option) {
                    if (!is_array($option)) { throw new \InvalidArgumentException('Auswahloption ist ungültig.'); }
                    $value = number($option['value'] ?? null, $label);
                    if (in_array($value, array_column($options, 'value'), true) ||
                        ($min !== null && $value < $min) || ($max !== null && $value > $max)) {
                        throw new \InvalidArgumentException('Auswahloption ist doppelt oder außerhalb der Grenzen: ' . $label);
                    }
                    $options[] = ['value'=>$value, 'label'=>text($option['label'] ?? null, 'Optionsbezeichnung', 180, true)];
                }
                if ($options === []) { throw new \InvalidArgumentException('Auswahloptionen fehlen: ' . $label); }
            }
            $normalized[$key] = ['key'=>$key, 'label'=>$label, 'unit'=>$inputUnit, 'type'=>$type,
                'required'=>$input['required'], 'min'=>$min, 'max'=>$max, 'options'=>$options];
        }
        $this->inputs = array_values($normalized);
        $this->hints = array_map(static fn($hint): string => text($hint, 'Hinweis', 1000, true), listValue($hints, 'Hinweise', 20));
        $this->expression = new Expression($formula, array_keys($normalized));
    }

    public static function fromArray(array $data): self
    {
        return new self(identifier($data['id'] ?? null), text($data['title'] ?? null, 'Titel', 180, true),
            listValue($data['inputs'] ?? null, 'Eingaben', 32), text($data['formula'] ?? null, 'Formel', 2048, true),
            listValue($data['hints'] ?? [], 'Hinweise', 20), text($data['unit'] ?? '', 'Ergebniseinheit', 40));
    }

    public function toArray(): array
    {
        return ['id'=>$this->id, 'title'=>$this->title, 'inputs'=>$this->inputs, 'formula'=>$this->formula,
            'hints'=>$this->hints, 'unit'=>$this->unit];
    }
}

/** @return array{result:float,unit:string,hints:array} Validation failures are explicit exceptions. */
function evaluateCalculator(CalculatorDefinition $def, array $input): array
{
    if (array_diff(array_keys($input), array_column($def->inputs, 'key')) !== []) {
        throw new \InvalidArgumentException('Es wurden nicht definierte Eingaben übermittelt.');
    }
    $values = [];
    foreach ($def->inputs as $field) {
        $raw = $input[$field['key']] ?? null;
        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            if ($field['required']) {
                throw new \InvalidArgumentException('Bitte die Zahl für „' . $field['label'] . '“ angeben.');
            }
            continue;
        }
        $value = number($raw, $field['label']);
        if (($field['min'] !== null && $value < $field['min']) || ($field['max'] !== null && $value > $field['max'])) {
            throw new \InvalidArgumentException('Die Zahl für „' . $field['label'] . '“ liegt außerhalb der Grenzen (' .
                ($field['min'] ?? 'offen') . ' bis ' . ($field['max'] ?? 'offen') . ').');
        }
        if ($field['type'] === 'select' && !in_array($value, array_column($field['options'], 'value'), true)) {
            throw new \InvalidArgumentException('Bitte für „' . $field['label'] . '“ eine gültige Option wählen.');
        }
        $values[$field['key']] = $value;
    }
    return ['result'=>Expression::calculate($def->expression->tree, $values), 'unit'=>$def->unit, 'hints'=>$def->hints];
}

function normalizeTable(array $table): array
{
    $columns = [];
    foreach (listValue($table['columns'] ?? null, 'Spalten', 32) as $column) {
        if (!is_array($column)) { throw new \InvalidArgumentException('Spaltendefinition ist ungültig.'); }
        $key = identifier($column['key'] ?? null);
        $type = $column['type'] ?? null;
        $format = $column['format'] ?? null;
        if (isset($columns[$key]) || !in_array($type, ['number', 'text'], true) ||
            ($format !== null && ($type !== 'number' || !is_int($format) || $format < 0 || $format > 10))) {
            throw new \InvalidArgumentException('Spaltentyp, Kennung oder Formatierung ist ungültig.');
        }
        $columns[$key] = ['key'=>$key, 'label'=>text($column['label'] ?? null, 'Spaltenbezeichnung', 180, true),
            'unit'=>text($column['unit'] ?? '', 'Spalteneinheit', 40), 'type'=>$type, 'format'=>$format];
    }
    if ($columns === []) { throw new \InvalidArgumentException('Bitte mindestens eine Tabellenspalte definieren.'); }
    $rows = [];
    foreach (listValue($table['rows'] ?? null, 'Zeilen', 500) as $row) {
        if (!is_array($row) || array_diff(array_keys($row), array_keys($columns)) !== []) {
            throw new \InvalidArgumentException('Tabellenzeile enthält unbekannte Spalten.');
        }
        $normalized = [];
        foreach ($columns as $key => $column) {
            $normalized[$key] = $column['type'] === 'number'
                ? number($row[$key] ?? null, $column['label'])
                : text($row[$key] ?? null, $column['label'], 1000);
        }
        $rows[] = $normalized;
    }
    return ['id'=>identifier($table['id'] ?? null), 'title'=>text($table['title'] ?? null, 'Titel', 180, true),
        'columns'=>array_values($columns), 'rows'=>$rows];
}

function renderTable(array $tableDef): string
{
    $table = normalizeTable($tableDef);
    if ($table['rows'] === []) { return '<p class="public-empty">Für diese Tabelle sind noch keine Daten vorhanden.</p>'; }
    $html = '<div class="calculator-table" role="region" aria-label="' . \h($table['title']) .
        '" tabindex="0"><table><caption>' . \h($table['title']) . '</caption><thead><tr>';
    foreach ($table['columns'] as $column) {
        $html .= '<th scope="col">' . \h($column['label']) .
            ($column['unit'] === '' ? '' : ' (' . \h($column['unit']) . ')') . '</th>';
    }
    $html .= '</tr></thead><tbody>';
    foreach ($table['rows'] as $row) {
        $html .= '<tr>';
        foreach ($table['columns'] as $column) {
            $value = $row[$column['key']];
            $formatted = $column['type'] === 'number' && $column['format'] !== null
                ? number_format($value, $column['format'], ',', '.') : (string)$value;
            $html .= '<td>' . \h($formatted) . '</td>';
        }
        $html .= '</tr>';
    }
    return $html . '</tbody></table></div>';
}

function normalizeDefinition(array $data): array
{
    $kind = $data['kind'] ?? null;
    $status = $data['status'] ?? null;
    if (!in_array($kind, ['calculator', 'table'], true) || !in_array($status, ['draft', 'published', 'withdrawn'], true)) {
        throw new \InvalidArgumentException('Bitte einen gültigen Definitionstyp und Status wählen.');
    }
    return ['kind'=>$kind, 'status'=>$status] + ($kind === 'calculator'
        ? CalculatorDefinition::fromArray($data)->toArray() : normalizeTable($data));
}

function definitions(\StarterStorage $store, bool $public): array
{
    $state = $store->calculatorState();
    $items = array_map(normalizeDefinition(...), $state['definitions']);
    return array_values(array_filter($items, static fn(array $item): bool =>
        !$public || \HybridCms\Content\isPubliclyVisible($item)));
}

function saveDefinition(\StarterStorage $store, int $revision, string $originalId, ?array $definition): void
{
    $state = $store->calculatorState();
    if ($state['revision'] !== $revision) { throw new \StorageValidationException(\STORAGE_RECORD_REVISION_CONFLICT); }
    $items = array_column($state['definitions'], null, 'id');
    if ($originalId !== '' && !isset($items[$originalId])) {
        throw new \InvalidArgumentException('Die gespeicherte Definition ist nicht vorhanden.');
    }
    if ($definition !== null) {
        $definition = normalizeDefinition($definition);
        if (isset($items[$definition['id']]) && $definition['id'] !== $originalId) {
            throw new \InvalidArgumentException('Diese Kennung ist bereits vergeben.');
        }
    } elseif ($originalId === '') { throw new \InvalidArgumentException('Bitte eine gespeicherte Definition zum Löschen wählen.'); }
    unset($items[$originalId]);
    if ($definition !== null) { $items[$definition['id']] = $definition; }
    $store->saveCalculatorState($revision, array_values($items));
}

function renderCalculatorForm(CalculatorDefinition $def, array $values = []): string
{
    $html = '';
    foreach ($def->inputs as $field) {
        $key = $field['key'];
        $id = 'calculator-' . $key;
        $raw = $values[$key] ?? '';
        $value = is_scalar($raw) ? (string)$raw : '';
        $html .= '<label for="' . \h($id) . '">' . \h($field['label']) .
            ($field['unit'] === '' ? '' : ' (' . \h($field['unit']) . ')') . '</label>';
        $attributes = ' id="' . \h($id) . '" name="input[' . \h($key) . ']"' . ($field['required'] ? ' required' : '');
        if ($field['type'] === 'select') {
            $html .= '<select' . $attributes . '><option value="">Bitte wählen</option>';
            foreach ($field['options'] as $option) {
                $html .= '<option value="' . \h((string)$option['value']) . '"' .
                    ($value === (string)$option['value'] ? ' selected' : '') . '>' . \h($option['label']) . '</option>';
            }
            $html .= '</select>';
        } else {
            $html .= '<input type="number" step="any"' . $attributes . ' value="' . \h($value) . '"' .
                ($field['min'] === null ? '' : ' min="' . \h((string)$field['min']) . '"') .
                ($field['max'] === null ? '' : ' max="' . \h((string)$field['max']) . '"') . '>';
        }
    }
    return $html;
}

function renderHints(array $hints): string
{
    return $hints === [] ? '' : '<ul class="calculator-hints"><li>' .
        implode('</li><li>', array_map(\h(...), $hints)) . '</li></ul>';
}
