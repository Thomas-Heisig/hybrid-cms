<?php
declare(strict_types=1);

namespace HybridCms\EditorialWorkflowSchema;

/**
 * Pure validation contract for existing editorial workflow metadata.
 * Deliberately not connected to storage, public routes or editor actions.
 */
const FIELDS = [
    'editorial_custom_type',
    'editorial_custom_fields',
    'editorial_lifecycle',
    'editorial_publish_at',
    'editorial_expires_at',
    'editorial_trashed',
];
const LIFECYCLES = ['', 'draft', 'review', 'approved', 'published', 'archived'];
const CUSTOM_FIELD_LIMIT = 40;
const RESERVED_MENU_FIELD = '_show_in_main_menu';

final class WorkflowSchemaException extends \InvalidArgumentException {}

function validText(mixed $value, int $maximumCharacters): bool
{
    return is_string($value) && strlen($value) <= $maximumCharacters * 4
        && mb_check_encoding($value, 'UTF-8') && mb_strlen($value, 'UTF-8') <= $maximumCharacters
        && preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value) !== 1;
}

/**
 * Empty means no boundary. Otherwise the instant must carry an unambiguous
 * timezone. Historical date-only or local wall-clock values require a
 * separately approved migration timezone; never infer one from the host.
 */
function epochSeconds(mixed $value): ?int
{
    if ($value === '') { return null; }
    if (!is_string($value) || !preg_match(
        '/\A([0-9]{4})-([0-9]{2})-([0-9]{2})T([0-9]{2}):([0-9]{2})(?::([0-9]{2}))?(Z|[+-][0-9]{2}:[0-9]{2})\z/D',
        $value,
        $parts,
    )) {
        throw new WorkflowSchemaException('Geplante Zeit benötigt einen eindeutigen Zeitpunkt mit Zeitzone.');
    }
    $seconds = (int)($parts[6] ?? 0);
    if (!checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])
        || (int)$parts[4] > 23 || (int)$parts[5] > 59 || $seconds > 59) {
        throw new WorkflowSchemaException('Ungültiger kalendarischer Zeitpunkt.');
    }
    $zone = $parts[7] === 'Z' ? '+00:00' : $parts[7];
    $zoneHour = (int)substr($zone, 1, 2);
    $zoneMinute = (int)substr($zone, 4, 2);
    // RFC3339 -00:00 denotes unknown local offset, not a confirmed timezone.
    if ($zone === '-00:00' || $zoneHour > 14 || $zoneMinute > 59 || ($zoneHour === 14 && $zoneMinute !== 0)) {
        throw new WorkflowSchemaException('Ungültige oder unbekannte Zeitzone.');
    }
    $canonical = sprintf('%s-%s-%sT%s:%s:%02d%s', $parts[1], $parts[2], $parts[3], $parts[4], $parts[5], $seconds, $zone);
    $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $canonical);
    $errors = \DateTimeImmutable::getLastErrors();
    if ($date === false || ($errors !== false && ($errors['error_count'] || $errors['warning_count']))
        || $date->format('Y-m-d\TH:i:sP') !== $canonical) {
        throw new WorkflowSchemaException('Zeitpunkt konnte nicht eindeutig geprüft werden.');
    }
    return $date->getTimestamp();
}

function validateCustomFields(mixed $fields): void
{
    if (!is_array($fields) || count($fields) > CUSTOM_FIELD_LIMIT + 1) {
        throw new WorkflowSchemaException('Ungültige benutzerdefinierte Felder.');
    }
    $customCount = 0;
    foreach ($fields as $key => $value) {
        if ($key === RESERVED_MENU_FIELD) {
            if (!in_array($value, ['', '1'], true)) {
                throw new WorkflowSchemaException('Ungültiger Menüstatus.');
            }
            continue;
        }
        if (!is_string($key) || !preg_match('/\A[a-z][a-z0-9-]{0,63}\z/D', $key)
            || !validText($value, 4096) || ++$customCount > CUSTOM_FIELD_LIMIT) {
            throw new WorkflowSchemaException('Ungültiges benutzerdefiniertes Feld.');
        }
    }
}

/**
 * Lossless projection of the six known fields from a stored snapshot.
 * Keep absent keys absent and preserve historical values exactly; validation
 * of new authoring and public visibility is a separate, strict operation.
 * Fixed key order makes SQL/JSON revision comparisons deterministic.
 */
function snapshotFields(array $snapshot): array
{
    $fields = [];
    foreach (FIELDS as $key) {
        if (array_key_exists($key, $snapshot)) { $fields[$key] = $snapshot[$key]; }
    }
    return $fields;
}

function projectSnapshot(array $row, array $snapshot): array
{
    return array_diff_key($row, array_fill_keys(FIELDS, true)) + snapshotFields($snapshot);
}

/**
 * Validate only the six workflow keys without adding defaults or modifying
 * original values. Optional keys absent in legacy histories stay absent.
 * Content type definitions and publication permissions are separate checks.
 */
function validate(array $snapshot): array
{
    $fields = array_intersect_key($snapshot, array_fill_keys(FIELDS, true));
    if (array_key_exists('editorial_custom_type', $fields)) {
        $type = $fields['editorial_custom_type'];
        if (!is_string($type) || ($type !== '' && !preg_match('/\A[a-z][a-z0-9-]{0,31}\z/D', $type))) {
            throw new WorkflowSchemaException('Ungültiger benutzerdefinierter Inhaltstyp.');
        }
    }
    if (array_key_exists('editorial_custom_fields', $fields)) {
        validateCustomFields($fields['editorial_custom_fields']);
    }
    if (array_key_exists('editorial_lifecycle', $fields)
        && !in_array($fields['editorial_lifecycle'], LIFECYCLES, true)) {
        throw new WorkflowSchemaException('Ungültiger Lifecycle-Status.');
    }
    if (array_key_exists('editorial_trashed', $fields)
        && !in_array($fields['editorial_trashed'], ['', '1'], true)) {
        throw new WorkflowSchemaException('Ungültiger Papierkorbstatus.');
    }
    $start = array_key_exists('editorial_publish_at', $fields) ? epochSeconds($fields['editorial_publish_at']) : null;
    $end = array_key_exists('editorial_expires_at', $fields) ? epochSeconds($fields['editorial_expires_at']) : null;
    if ($start !== null && $end !== null && $end <= $start) {
        throw new WorkflowSchemaException('Der Ablauf muss nach der Veröffentlichung liegen.');
    }
    return $fields;
}

/**
 * A fail-closed supplementary predicate for an already pinned published
 * revision. Caller MUST verify the actual publication pointer and permissions.
 * It must never be used to select or publish a working draft.
 */
function visiblePublishedSnapshot(array $snapshot, int $asOf): bool
{
    if (($snapshot['status'] ?? null) !== 'published') { return false; }
    try {
        $meta = validate($snapshot);
        if (($meta['editorial_trashed'] ?? '') === '1') { return false; }
        if (!in_array($meta['editorial_lifecycle'] ?? '', ['', 'approved', 'published'], true)) {
            return false;
        }
        $start = epochSeconds($meta['editorial_publish_at'] ?? '');
        $end = epochSeconds($meta['editorial_expires_at'] ?? '');
        return ($start === null || $asOf >= $start) && ($end === null || $asOf < $end);
    } catch (WorkflowSchemaException) {
        return false;
    }
}
