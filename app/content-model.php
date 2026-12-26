<?php
declare(strict_types=1);

namespace HybridCms\Content;

require_once __DIR__ . '/local-image-paths.php';
require_once __DIR__ . '/chronology.php';
require_once __DIR__ . '/research.php';
require_once __DIR__ . '/editorial-workflow-schema.php';

enum StructuredType: string
{
    case service = 'service';
    case reference = 'reference';
    case project = 'project';
    case chapter = 'chapter';
    case source = 'source';
    case topic = 'topic';

    public function label(): string
    {
        return match ($this) {
            self::service => 'Leistung',
            self::reference => 'Referenz',
            self::project => 'Projekt',
            self::chapter => 'Kapitel',
            self::source => 'Quelle',
            self::topic => 'Thema',
        };
    }
}

enum ContentStatus: string
{
    case draft = 'draft';
    case published = 'published';
    case withdrawn = 'withdrawn';
}

enum RelationType: string
{
    case belongsTo = 'belongsTo';
    case references = 'references';
    case partOf = 'partOf';
    case cites = 'cites';
    case relatedTo = 'relatedTo';
}

function structuredRelationAllows(StructuredType $source, RelationType $relation, StructuredType $target): bool
{
    return match ($relation) {
        RelationType::belongsTo => $source !== StructuredType::topic && $target === StructuredType::topic,
        RelationType::references => $target === StructuredType::reference,
        RelationType::partOf => in_array($target, [StructuredType::project, StructuredType::chapter], true),
        RelationType::cites => $target === StructuredType::source,
        RelationType::relatedTo => true,
    };
}

final readonly class StructuredItem
{
    public function __construct(
        public int $id,
        public StructuredType $type,
        public ContentStatus $status,
        public string $createdAt,
        public string $updatedAt,
        public string $slug,
        public string $title,
        public string $summary,
        public string $body,
        public int $version,
        public ?int $publishedVersionId = null,
        public string $image = '',
        public string $target = '',
        public array $workflow = [],
    ) {}

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $type = StructuredType::tryFrom((string)($row['type'] ?? ''));
        $status = ContentStatus::tryFrom((string)($row['status'] ?? ''));
        if ($type === null || $status === null) {
            throw new \UnexpectedValueException('Strukturierter Datensatz hat einen ungültigen Typ oder Status.');
        }
        // Preserve the pinned workflow metadata in one deterministic order.
        $workflow = \HybridCms\EditorialWorkflowSchema\snapshotFields($row);
        return new self(
            (int)$row['id'],
            $type,
            $status,
            (string)$row['created_at'],
            (string)$row['updated_at'],
            (string)$row['slug'],
            (string)$row['title'],
            (string)$row['summary'],
            (string)$row['body'],
            (int)$row['version'],
            isset($row['published_version_id']) ? (int)$row['published_version_id'] : null,
            (string)($row['image'] ?? ''),
            (string)($row['target'] ?? ''),
            $workflow,
        );
    }

    /**
     * @return array{id:int,type:string,status:string,created_at:string,updated_at:string,slug:string,title:string,summary:string,body:string,version:int,image:string,target:string}
     */
    public function toArray(): array
    {
        $array = [
            'id' => $this->id,
            'type' => $this->type->value,
            'status' => $this->status->value,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
            'slug' => $this->slug,
            'title' => $this->title,
            'summary' => $this->summary,
            'body' => $this->body,
            'version' => $this->version,
            'image' => $this->image,
            'target' => $this->target,
        ];
        return $array + \HybridCms\EditorialWorkflowSchema\snapshotFields($this->workflow);
    }
}

final readonly class ContentRelation
{
    public function __construct(
        public int $sourceId,
        public RelationType $type,
        public int $targetId,
    ) {}

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $type = RelationType::tryFrom((string)($row['relation_type'] ?? ''));
        if ($type === null) {
            throw new \UnexpectedValueException('Inhaltsbeziehung hat einen ungültigen Typ.');
        }
        return new self((int)$row['source_id'], $type, (int)$row['target_id']);
    }
}

function validStructuredImage(string $image): bool
{
    return $image === '' ||
        preg_match('/\Amedia:[1-9][0-9]{0,8}\z/D', $image) === 1 ||
        \HybridCms\LocalImages\accepts($image);
}

function validStructuredTarget(string $target): bool
{
    return $target === '' || (strlen($target) <= 100 && preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $target) === 1) ||
        (filter_var($target, FILTER_VALIDATE_URL) !== false &&
            in_array(parse_url($target, PHP_URL_SCHEME), ['http', 'https'], true) &&
            parse_url($target, PHP_URL_USER) === null);
}

/**
 * Validate and normalize editor fields. IDs and timestamps are assigned by storage.
 *
 * @param array<string, mixed> $input
 * @return array{type:StructuredType,status:ContentStatus,slug:string,title:string,summary:string,body:string,image:string,target:string}
 */
function normalizeStructuredInput(array $input): array
{
    $type = StructuredType::tryFrom(is_string($input['type'] ?? null) ? $input['type'] : '');
    $status = ContentStatus::tryFrom(is_string($input['status'] ?? null) ? $input['status'] : '');
    if ($type === null || $status === null) {
        throw new \InvalidArgumentException('Bitte einen gültigen Datensatztyp und Status wählen.');
    }

    $fields = [];
    foreach (['slug' => 100, 'title' => 180, 'summary' => 1000, 'body' => 65536] as $key => $max) {
        $value = $input[$key] ?? null;
        if (!is_string($value) || strlen($value) > $max || !mb_check_encoding($value, 'UTF-8')) {
            throw new \InvalidArgumentException('Eingabe nicht gültig: ' . $key);
        }
        $fields[$key] = trim($value);
    }
    foreach (['image' => 128, 'target' => 2048] as $key => $max) {
        $value = $input[$key] ?? '';
        if (!is_string($value) || strlen($value) > $max || !mb_check_encoding($value, 'UTF-8')) {
            throw new \InvalidArgumentException('Eingabe nicht gültig: ' . $key);
        }
        $fields[$key] = trim($value);
    }
    if (!validStructuredImage($fields['image']) || !validStructuredTarget($fields['target'])) {
        throw new \InvalidArgumentException('Bitte einen gültigen Bildpfad und ein gültiges Kartenziel angeben.');
    }
    if ($fields['title'] === '' || !preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $fields['slug'])) {
        throw new \InvalidArgumentException('Bitte Titel und eine gültige Adresse angeben.');
    }
    $chronology = \HybridCms\Chronology\parse($fields['body']);
    $research = \HybridCms\Research\parse($chronology['content']);
    if ($type === StructuredType::topic && ($chronology['meta'] !== [] || $research['meta'] !== [])) {
        throw new \InvalidArgumentException('Themen sind Filter. Chronologie- und Forschungsangaben gehören zu Inhalten.');
    }
    if ($type === StructuredType::chapter) {
        require_once __DIR__ . '/library.php';
        if (\HybridCms\Library\isLearningChapter($research['content'])) {
            \HybridCms\Library\parseLearningChapter($research['content']);
        }
    }
    $workflow = \HybridCms\EditorialWorkflowSchema\snapshotFields($input);
    if ($workflow !== []) {
        \HybridCms\EditorialWorkflowSchema\validate($workflow);
        // Existing legacy writers that truly persist these fields opt in in
        // installed program code. Until a neutral legacy store implements
        // that contract, do not acknowledge a lossy metadata write.
        if (!function_exists('HybridCms\\EditorialModel\\nativeStructuredWorkflowSupported')
            || \HybridCms\EditorialModel\nativeStructuredWorkflowSupported() !== true) {
            throw new \HybridCms\EditorialWorkflowSchema\WorkflowSchemaException(
                'Dieser native Speicher unterstützt redaktionelle Workflow-Felder noch nicht. Bitte die geprüfte Datenmigration verwenden.');
        }
    }
    return ['type' => $type, 'status' => $status] + $fields + $workflow;
}

/** @return array{RelationType, list<mixed>} */
function normalizeRelationGroup(int|string $name, mixed $targetIds): array
{
    $type = is_string($name) ? RelationType::tryFrom($name) : null;
    if ($type === null || !is_array($targetIds) || !array_is_list($targetIds)) {
        throw new \InvalidArgumentException('Ungültige Inhaltsbeziehungen.');
    }
    return [$type, $targetIds];
}

function normalizeRelationTarget(mixed $value, int $sourceId): int
{
    if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
        throw new \InvalidArgumentException('Ungültige Datensatz-ID in einer Beziehung.');
    }
    $targetId = (int)$value;
    if ($targetId < 1 || ($sourceId > 0 && $targetId === $sourceId)) {
        throw new \InvalidArgumentException('Eine Beziehung muss auf einen anderen Datensatz zeigen.');
    }
    return $targetId;
}

/**
 * Normalize the editor's ID-based relation fields. Target existence and semantic
 * type constraints are checked by the storage backend while it holds its write lock.
 *
 * @param array<string, mixed> $relations
 * @return list<ContentRelation>
 */
function normalizeRelations(array $relations, int $sourceId): array
{
    $normalized = [];
    foreach ($relations as $name => $targetIds) {
        [$type, $targets] = normalizeRelationGroup($name, $targetIds);
        foreach ($targets as $value) {
            $targetId = normalizeRelationTarget($value, $sourceId);
            $key = $type->value . ':' . $targetId;
            $normalized[$key] = new ContentRelation($sourceId, $type, $targetId);
            if (count($normalized) > 250) {
                throw new \InvalidArgumentException('Zu viele Beziehungen für einen Datensatz.');
            }
        }
    }
    return array_values($normalized);
}

/** Snapshot an entire structured revision without installation or credential fields. */
function structuredSnapshot(array $row, array $relations): array
{
    return StructuredItem::fromRow($row)->toArray() + ['relations' => array_map(
        static fn(array $edge): array => [
            'source_id' => (int)$edge['source_id'],
            'relation_type' => (string)$edge['relation_type'],
            'target_id' => (int)$edge['target_id'],
        ],
        $relations
    )];
}

/** Revision data returned to authenticated editors; published means *currently* pinned. */
function structuredVersionProjection(array $row, ?int $pointer): array
{
    $id = (int)$row['id'];
    $snapshot = $row['snapshot'];
    if (is_string($snapshot)) {
        $snapshot = json_decode($snapshot, true, 32, JSON_THROW_ON_ERROR);
    }
    return [
        'id' => $id,
        'content_id' => (int)$row['content_id'],
        'version_number' => (int)$row['version_number'],
        'created_at' => $row['created_at'],
        'updated_by' => $row['updated_by'],
        'change_summary' => $row['change_summary'],
        'published' => $id === $pointer,
        'snapshot' => structuredSnapshot($snapshot, $snapshot['relations']),
    ];
}

function structuredRevision(int $id, array $snapshot, string $author, string $summary): array
{
    return [
        'id' => $id,
        'content_id' => $snapshot['id'],
        'version_number' => $snapshot['version'],
        'created_at' => gmdate('c'),
        'updated_by' => $author,
        'change_summary' => $summary,
        'snapshot' => $snapshot,
    ];
}

function structuredChangeSummary(array $current, array $previous, bool $restoring = false): string
{
    if ($restoring) { return 'Ältere Fassung als Entwurf wiederhergestellt'; }
    if ($previous === []) { return 'Strukturierten Inhalt angelegt'; }
    $labels = [
        'title' => 'Titel', 'summary' => 'Kurzbeschreibung', 'body' => 'Text',
        'type' => 'Typ', 'status' => 'Status', 'relations' => 'Beziehungen',
        'image' => 'Kartenbild', 'target' => 'Kartenziel',
    ];
    $changed = [];
    foreach ($labels as $key => $label) {
        if ($current[$key] !== $previous[$key]) { $changed[] = $label; }
    }
    return $changed === [] ? 'Ohne Inhaltsänderung gespeichert' : implode(', ', $changed);
}

/** Restore literal edge IDs, not copied target content or target visibility. */
function structuredRestoreInput(array $snapshot): array
{
    $relations = [];
    foreach ($snapshot['relations'] as $edge) {
        $relations[$edge['relation_type']][] = $edge['target_id'];
    }
    return [array_replace($snapshot, ['status' => 'draft']), $relations];
}
