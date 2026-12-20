<?php
declare(strict_types=1);

namespace HybridCms\Content;

enum StructuredType: string
{
    case service = 'service';
    case reference = 'reference';
    case project = 'project';
    case chapter = 'chapter';
    case source = 'source';
    case topic = 'topic';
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
        );
    }

    /**
     * @return array{id:int,type:string,status:string,created_at:string,updated_at:string,slug:string,title:string,summary:string,body:string,version:int}
     */
    public function toArray(): array
    {
        return [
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
        ];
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

/**
 * Validate and normalize editor fields. IDs and timestamps are assigned by storage.
 *
 * @param array<string, mixed> $input
 * @return array{type:StructuredType,status:ContentStatus,slug:string,title:string,summary:string,body:string}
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
    if ($fields['title'] === '' || !preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $fields['slug'])) {
        throw new \InvalidArgumentException('Bitte Titel und eine gültige Adresse angeben.');
    }
    return ['type' => $type, 'status' => $status] + $fields;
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
