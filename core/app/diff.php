<?php
declare(strict_types=1);

namespace HybridCms\Diff;

function lineDiff(string $before, string $after): array
{
    $beforeLines = preg_split('/\R/', $before) ?: [];
    $afterLines = preg_split('/\R/', $after) ?: [];
    $result = [];
    $i = 0;
    $j = 0;
    while ($i < count($beforeLines) || $j < count($afterLines)) {
        if ($i < count($beforeLines) && $j < count($afterLines) && $beforeLines[$i] === $afterLines[$j]) {
            $result[] = ['type' => 'equal', 'before' => $beforeLines[$i], 'after' => $afterLines[$j]];
            $i++;
            $j++;
        } elseif ($j < count($afterLines) && ($i >= count($beforeLines) || !in_array($beforeLines[$i], $afterLines, true))) {
            $result[] = ['type' => 'added', 'before' => '', 'after' => $afterLines[$j]];
            $j++;
        } elseif ($i < count($beforeLines)) {
            $result[] = ['type' => 'removed', 'before' => $beforeLines[$i], 'after' => ''];
            $i++;
        }
    }
    return $result;
}

function diffVersions(array $a, array $b): array
{
    $fields = ['title', 'slug', 'excerpt', 'body', 'type', 'status', 'body_format'];
    $changes = [];
    foreach ($fields as $field) {
        $before = (string)($a[$field] ?? '');
        $after = (string)($b[$field] ?? '');
        if ($before !== $after) {
            $changes[$field] = [
                'before' => $before,
                'after' => $after,
                'lines' => $field === 'body' ? lineDiff($before, $after) : null,
            ];
        }
    }
    $beforeTopics = $a['classic_topics'] ?? null;
    $afterTopics = $b['classic_topics'] ?? null;
    if ($beforeTopics !== $afterTopics) {
        $changes['classic_topics'] = ['before' => $beforeTopics, 'after' => $afterTopics];
    }
    $beforePages = $a['classic_parent_pages'] ?? null;
    $afterPages = $b['classic_parent_pages'] ?? null;
    if ($beforePages !== $afterPages) {
        $changes['classic_parent_pages'] = ['before' => $beforePages, 'after' => $afterPages];
    }
    $beforeDate = $a['editorial_publication_date'] ?? null;
    $afterDate = $b['editorial_publication_date'] ?? null;
    if ($beforeDate !== $afterDate) {
        $changes['editorial_publication_date'] = ['before'=>$beforeDate, 'after'=>$afterDate];
    }
    $beforeRelations = json_encode($a['relations'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $afterRelations = json_encode($b['relations'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($beforeRelations !== $afterRelations) {
        $changes['relations'] = ['before' => $a['relations'] ?? [], 'after' => $b['relations'] ?? []];
    }
    return [
        'a_version_id' => (int)($a['id'] ?? 0),
        'b_version_id' => (int)($b['id'] ?? 0),
        'changes' => $changes,
        'identical' => $changes === [],
    ];
}

function changeSummary(array $before, array $after): string
{
    $labels = [
        'title' => 'Titel', 'slug' => 'Adresse', 'excerpt' => 'Kurztext', 'body' => 'Text',
        'type' => 'Inhaltstyp', 'status' => 'Sichtbarkeit', 'body_format' => 'Textformat',
        'relations' => 'Beziehungen', 'classic_topics' => 'Themenzuordnung', 'classic_parent_pages' => 'Seitenzuordnung', 'editorial_publication_date' => 'Erstveröffentlichung',
    ];
    $diff = diffVersions($before, $after);
    $names = [];
    foreach (array_keys($diff['changes']) as $field) {
        $names[] = $labels[$field] ?? $field;
    }
    if ($names === []) {
        return 'Inhalt unverändert gespeichert';
    }
    return 'Geändert: ' . implode(', ', $names);
}
