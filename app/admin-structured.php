<?php
declare(strict_types=1);

namespace HybridCms\AdminStructured;

use HybridCms\Content\ContentStatus;
use HybridCms\Content\StructuredItem;
use HybridCms\Content\StructuredType;
use InvalidArgumentException;
use StarterStorage;
use StorageValidationException;

const ACTIONS = ['save-structured', 'publish-structured', 'withdraw-structured', 'restore-structured-version'];
const MIGRATION_NOTICE = 'Vor Änderungen bitte die Fassungsspeicherung mit php bin/migrate-cms04-structured.php vorbereiten.';
const EDITOR_CONFLICT = 'Der Datensatz wurde inzwischen geändert. Bitte den aktuellen Arbeitsentwurf öffnen.';

function isAction(mixed $action): bool
{
    return in_array($action, ACTIONS, true);
}

function number(mixed $value, int $min = 1): ?int
{
    if (!is_int($value) && (!is_string($value) || !ctype_digit($value))) {
        return null;
    }
    $validated = filter_var($value, FILTER_VALIDATE_INT, ['options'=>['min_range'=>$min]]);
    return $validated === false ? null : $validated;
}

function editorPath(int $id): string
{
    return 'admin.php?strukturiert=' . $id;
}

/** The edit form cannot publish or withdraw by posting a crafted status value. */
function submittedDraft(array $post): array
{
    return [
        'type' => \starterText($post, 'structured_type', 16),
        'status' => ContentStatus::draft->value,
        'slug' => \starterText($post, 'structured_slug', 100),
        'title' => \starterText($post, 'structured_title', 180),
        'summary' => \starterText($post, 'structured_summary', 1000),
        'body' => \starterText($post, 'structured_body', 65536),
        'image' => \starterText($post + ['structured_image'=>''], 'structured_image', 128),
        'target' => \starterText($post + ['structured_target'=>''], 'structured_target', 2048),
    ];
}

function submittedStructuredBlock(array $post, string $prefix, array $fields): array
{
    $values = [];
    foreach ($fields as $key => $limit) {
        $name = $prefix . $key;
        $values[$key] = \starterText($post + [$name=>''], $name, $limit);
    }
    return $values;
}

function structuredEditorFields(array $values): array
{
    if (isset($values['chronology_form'], $values['research_form'])) { return $values; }
    try {
        $chronology = \HybridCms\Chronology\parse($values['body']);
        $research = \HybridCms\Research\parse($chronology['content']);
        $values['body'] = $research['content'];
        $values['chronology_form'] = $chronology['meta'];
        $values['research_form'] = $research['meta'];
    } catch (InvalidArgumentException) {
        // Keep conflicting legacy source text visible to the editor for manual recovery.
        $values['chronology_form'] = $values['research_form'] = [];
    }
    return $values;
}

/** @return array<string,list<int>> */
function workingRelationIds(StarterStorage $store, int $id): array
{
    $ids = [];
    foreach ($store->structuredRelations($id) as $edge) {
        $ids[$edge->type->value][] = $edge->targetId;
    }
    return $ids;
}

function mutate(StarterStorage $store, string $action, array $post, array &$attempt): never
{
    if (!$store->structuredVersioningReady()) {
        throw new InvalidArgumentException(MIGRATION_NOTICE);
    }
    $id = number($post['structured_id'] ?? null, 0);
    $expected = number($post['structured_version'] ?? null, 0);
    if ($id === null || $expected === null || (($id === 0) !== ($expected === 0))) {
        throw new InvalidArgumentException('Datensatz oder Fassungsnummer fehlt.');
    }
    $attempt = ['id'=>$id, 'version'=>$expected];

    if ($action === 'save-structured') {
        $draft = submittedDraft($post);
        $draft['chronology_form'] = submittedStructuredBlock($post, 'chronology_', \HybridCms\Chronology\FIELDS);
        // Older forms omit newly introduced metadata. Preserve it only from
        // the exact draft revision being edited; never use a newer snapshot.
        $missingChronologyFields = array_filter(array_merge(['subject','verification'], \HybridCms\Chronology\MAP_FIELDS),
            static fn(string $field): bool => !array_key_exists('chronology_' . $field, $post));
        if ($id > 0 && $missingChronologyFields !== []) {
            $current = $store->structuredItem($id, false);
            if ($current !== null && $current->version === $expected) {
                $currentMeta = \HybridCms\Chronology\readable($current->body)['meta'];
                $defaults = \HybridCms\Chronology\defaultFields();
                foreach ($missingChronologyFields as $field) {
                    $draft['chronology_form'][$field] = $currentMeta[$field] ?? $defaults[$field];
                }
            }
        }
        $draft['research_form'] = submittedStructuredBlock($post, 'research_', \HybridCms\Research\FIELDS);
        $relations = $post['relations'] ?? [];
        if (!is_array($relations)) {
            throw new InvalidArgumentException('Bitte die ausgewählten Beziehungen prüfen.');
        }
        // Keep submitted text and selected IDs on 422. A failed stale POST must
        // never be re-rendered with a newly fetched expected revision.
        $attempt['values'] = $draft;
        $attempt['relations'] = submittedRelationIds($relations);
        $draft['body'] = \HybridCms\Research\encode($draft['body'], $draft['research_form']);
        $draft['body'] = \HybridCms\Chronology\encode($draft['body'], $draft['chronology_form']);
        unset($draft['chronology_form'], $draft['research_form']);
        $saved = $store->saveStructuredItem($id, $expected, $draft, $relations);
        recordSiteEvent('draft-saved', $saved);
        \redirect(editorPath($saved) . '#cms03');
    }

    $item = $id > 0 ? $store->structuredItem($id, false) : null;
    if ($item === null) {
        throw new InvalidArgumentException('Dieser gespeicherte Datensatz ist nicht vorhanden.');
    }
    if ($item->version !== $expected) {
        throw new StorageValidationException(\STORAGE_RECORD_REVISION_CONFLICT);
    }

    match ($action) {
        'publish-structured' => changePublication($store, $item, $expected, ContentStatus::published),
        'withdraw-structured' => changePublication($store, $item, $expected, ContentStatus::withdrawn),
        'restore-structured-version' => restoreVersion($store, $id, $expected, $post),
        default => throw new InvalidArgumentException('Diese Redaktionsaktion ist nicht verfügbar.'),
    };
    \redirect(editorPath($id) . '#cms03');
}

/** Inform trusted site code after a successful structured write. */
function recordSiteEvent(string $event, int $id, ?string $title = null): void
{
    if (\function_exists('hybridCmsSiteStructuredEvent')) {
        \hybridCmsSiteStructuredEvent($event, $id, $title);
    }
}

function changePublication(StarterStorage $store, StructuredItem $item, int $expected, ContentStatus $status): int
{
    if ($status === ContentStatus::published && $item->publishedVersionId !== null && $item->status === ContentStatus::published) {
        throw new InvalidArgumentException('Diese Fassung ist bereits öffentlich.');
    }
    if ($status === ContentStatus::withdrawn && $item->publishedVersionId === null) {
        throw new InvalidArgumentException('Es ist keine öffentliche Fassung vorhanden.');
    }
    $saved = $store->saveStructuredItem(
        $item->id,
        $expected,
        array_replace($item->toArray(), ['status'=>$status->value]),
        workingRelationIds($store, $item->id),
    );
    recordSiteEvent($status->value, $saved, $item->title);
    return $saved;
}

function restoreVersion(StarterStorage $store, int $id, int $expected, array $post): bool
{
    $versionId = number($post['structured_history_id'] ?? null);
    if ($versionId === null || $store->getStructuredVersion($id, $versionId) === null) {
        throw new InvalidArgumentException('Diese Fassung gehört nicht zum gewählten Datensatz.');
    }
    $result = $store->restoreStructuredAsDraft($id, $versionId, $expected);
    if ($result['conflict'] ?? false) {
        throw new StorageValidationException(\STORAGE_RECORD_REVISION_CONFLICT);
    }
    if (!($result['draft_created'] ?? false)) {
        throw new InvalidArgumentException('Aus dieser Fassung konnte kein neuer Arbeitsentwurf angelegt werden.');
    }
    recordSiteEvent('restored', $id);
    return true;
}

/** @return array{attempt: array, error: string, conflict:bool} */
function handleAction(StarterStorage $store, string $action, array $post): array
{
    $attempt = [];
    try {
        mutate($store, $action, $post, $attempt);
    } catch (InvalidArgumentException $problem) {
        $conflict = $problem->getMessage() === \STORAGE_RECORD_REVISION_CONFLICT;
        http_response_code($conflict ? 409 : 422);
        return ['attempt'=>$attempt, 'error'=>$conflict ? EDITOR_CONFLICT : $problem->getMessage(), 'conflict'=>$conflict];
    }
}

/** Ignore unusable values only for redisplay; storage still validates the original POST. */
function submittedRelationIds(array $values): array
{
    $ids = [];
    foreach (array_keys(relationTargets()) as $type) {
        $submitted = $values[$type] ?? null;
        if (!is_array($submitted)) {
            continue;
        }
        foreach ($submitted as $value) {
            $id = number($value);
            if ($id !== null) {
                $ids[$type][] = $id;
            }
        }
    }
    return $ids;
}

function typeLabel(StructuredType $type): string
{
    return $type->label();
}

function statusLabel(StructuredItem $item): string
{
    if ($item->status === ContentStatus::withdrawn) {
        return 'Zurückgezogen';
    }
    if ($item->status === ContentStatus::published) {
        return 'Veröffentlicht';
    }
    return $item->publishedVersionId !== null ? 'Arbeitsentwurf + öffentliche Fassung' : 'Nicht veröffentlicht';
}

function relationTargets(): array
{
    return [
        'belongsTo' => ['Themen', [StructuredType::topic]],
        'references' => ['Referenzen', [StructuredType::reference]],
        'partOf' => ['Teil von Projekt oder Kapitel', [StructuredType::project, StructuredType::chapter]],
        'cites' => ['Quellen', [StructuredType::source]],
        'relatedTo' => ['Verwandte Datensätze', StructuredType::cases()],
    ];
}

function viewState(StarterStorage $store, array $query, array $result): array
{
    $attempt = $result['attempt'] ?? [];
    $id = $attempt['id'] ?? number($query['strukturiert'] ?? null, 0);
    $ready = $store->structuredVersioningReady();
    $items = $store->structuredItems(false);
    $item = $id !== null && $id > 0 ? $store->structuredItem($id, false) : null;
    $history = $item === null || !$ready ? [] : $store->listStructuredVersions($item->id);
    $byId = array_column($history, null, 'id');
    $public = $item?->publishedVersionId !== null ? ($byId[$item->publishedVersionId] ?? null) : null;
    $aId = number($query['struktur_fassung_a'] ?? null);
    $bId = number($query['struktur_fassung_b'] ?? null);
    $a = $aId === null ? null : ($byId[$aId] ?? null);
    $b = $bId === null ? null : ($byId[$bId] ?? null);
    $rawType = $query['struktur_typ'] ?? null;
    $rawStatus = $query['struktur_status'] ?? null;
    $listingType = is_string($rawType) ? StructuredType::tryFrom($rawType) : null;
    $listingStatus = is_string($rawStatus) ? ContentStatus::tryFrom($rawStatus) : null;
    [$listing, $search] = filteredItems($items, $query['struktur_suche'] ?? null, $listingType, $listingStatus);
    $working = $item === null ? [] : workingRelationIds($store, $item->id);
    return [
        'id'=>$id, 'items'=>$items, 'item'=>$item, 'history'=>$history, 'public'=>$public, 'ready'=>$ready,
        'listing'=>$listing, 'search'=>$search, 'listing_type'=>$listingType, 'listing_status'=>$listingStatus,
        'compare_a'=>$a, 'compare_b'=>$b, 'conflict'=>$result['conflict'] ?? false,
        'version'=>$attempt['version'] ?? $item?->version ?? 0,
        'relation_ids'=>$attempt['relations'] ?? $working,
        'values'=>structuredEditorFields($attempt['values'] ?? $item?->toArray() ?? [
            'type'=>StructuredType::service->value, 'slug'=>'', 'title'=>'', 'summary'=>'', 'body'=>'', 'image'=>'', 'target'=>'',
        ]),
    ];
}

function filteredItems(
    array $items,
    mixed $rawSearch,
    ?StructuredType $type = null,
    ?ContentStatus $status = null,
): array {
    $search = is_string($rawSearch) && strlen($rawSearch) <= 120 && mb_check_encoding($rawSearch, 'UTF-8')
        ? trim($rawSearch) : '';
    $matching = array_filter($items, static fn(StructuredItem $item): bool =>
        ($type === null || $item->type === $type)
        && ($status === null || $item->status === $status)
        && ($search === '' || mb_stripos($item->title . ' ' . $item->slug . ' ' . typeLabel($item->type), $search) !== false));
    return [$matching, $search];
}

function compareFields(array $a, array $b): array
{
    $labels = [
        'title'=>'Titel', 'slug'=>'Adresse', 'summary'=>'Kurzbeschreibung',
        'body'=>'Text', 'type'=>'Datensatztyp', 'status'=>'Sichtbarkeit der gespeicherten Fassung',
        'image'=>'Kartenbild', 'target'=>'Kartenziel',
    ];
    $changes = [];
    $oldChronology = \HybridCms\Chronology\readable($a['body'] ?? '');
    $newChronology = \HybridCms\Chronology\readable($b['body'] ?? '');
    $oldResearch = \HybridCms\Research\readable($oldChronology['content']);
    $newResearch = \HybridCms\Research\readable($newChronology['content']);
    $a['body'] = $oldResearch['content'];
    $b['body'] = $newResearch['content'];
    foreach (\HybridCms\Research\LABELS as $field => $label) {
        $before = $oldResearch['meta'][$field] ?? '';
        $after = $newResearch['meta'][$field] ?? '';
        if ($before !== $after) { $changes['Forschung: ' . $label] = [$before, $after]; }
    }
    foreach (\HybridCms\Chronology\LABELS as $field => $label) {
        $before = $oldChronology['meta'][$field] ?? '';
        $after = $newChronology['meta'][$field] ?? '';
        if ($field === 'kind') {
            $before = \HybridCms\Chronology\KINDS[$before] ?? '';
            $after = \HybridCms\Chronology\KINDS[$after] ?? '';
        } elseif ($field === 'verification') {
            $before = \HybridCms\Chronology\VERIFICATION_STATUSES[$before] ?? '';
            $after = \HybridCms\Chronology\VERIFICATION_STATUSES[$after] ?? '';
        }
        if ($before !== $after) { $changes[$label] = [$before, $after]; }
    }
    foreach ($labels as $key => $label) {
        $before = $a[$key] ?? '';
        $after = $b[$key] ?? '';
        if ($before !== $after) {
            $changes[$label] = [$before, $after];
        }
    }
    $before = relationLines($a['relations'] ?? []);
    $after = relationLines($b['relations'] ?? []);
    if ($before !== $after) {
        $changes['Beziehungen'] = [$before, $after];
    }
    return $changes;
}

function relationLines(array $relations): string
{
    $labels = relationTargets();
    $lines = [];
    foreach ($relations as $edge) {
        $type = $edge['relation_type'];
        $lines[] = ($labels[$type][0] ?? $type) . ': #' . (int)$edge['target_id'];
    }
    // A SQL backend may report an equivalent edge set in a different order.
    sort($lines, SORT_STRING);
    return implode("\n", $lines);
}
