<?php
declare(strict_types=1);

namespace HybridCms\ClassicMetadata;

/** Optional editorial first-publication date. It is not the CMS publication timestamp. */
const FIELD = 'editorial_publication_date';

function validEditorialDate(mixed $value): bool
{
    if (!is_string($value)) { return false; }
    if ($value === '') { return true; }
    return preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/D', $value, $parts) === 1
        && checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1]);
}

function validatedEditorialDate(mixed $value): string
{
    if (!validEditorialDate($value)) {
        throw new \InvalidArgumentException('Bitte ein gültiges Erstveröffentlichungsdatum angeben oder das Feld leeren.');
    }
    return $value;
}

/** Preserve absence versus an explicitly cleared editorial date in revision snapshots. */
function withEditorialDate(array $row, array $snapshot): array
{
    unset($row[FIELD]);
    if (array_key_exists(FIELD, $snapshot)) {
        $row[FIELD] = validatedEditorialDate($snapshot[FIELD]);
    }
    return $row;
}

/** Old forms/clients omit the field; a blank first-time form is not an invented date. */
function submitted(array $post, array $previous): array
{
    if (!array_key_exists(FIELD, $post)) {
        return withEditorialDate([], $previous);
    }
    $value = validatedEditorialDate($post[FIELD]);
    return $value !== '' || array_key_exists(FIELD, $previous) ? [FIELD=>$value] : [];
}

function date(array $row): ?string
{
    $value = $row[FIELD] ?? null;
    return $value !== '' && validEditorialDate($value) ? $value : null;
}

function displayDate(array $row): ?string
{
    $value = date($row);
    return $value === null ? null : substr($value, 8, 2) . '.' . substr($value, 5, 2) . '.' . substr($value, 0, 4);
}
