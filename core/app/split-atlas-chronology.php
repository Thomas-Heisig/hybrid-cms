<?php
declare(strict_types=1);

require_once __DIR__ . '/chronology.php';

/** Unknown or invalid dates always sort last; preserve the original display value. */
function splitAtlasEventDateCompare(array $a, array $b, bool $descending = false): int
{
    $aDate = $a['event_date'] ?? '';
    $bDate = $b['event_date'] ?? '';
    $aYears = \HybridCms\Chronology\eventDateYears($aDate);
    $bYears = \HybridCms\Chronology\eventDateYears($bDate);
    if (($aYears === null) !== ($bYears === null)) {
        return $aYears === null ? 1 : -1;
    }
    if ($aYears !== null && $bYears !== null) {
        $yearOrder = $aYears[0] <=> $bYears[0];
        if ($yearOrder === 0) {
            $aDetail = preg_match('/\A[0-9]{4}(-[0-9]{2}){1,2}\z/D', $aDate) ? substr($aDate, 5) : '';
            $bDetail = preg_match('/\A[0-9]{4}(-[0-9]{2}){1,2}\z/D', $bDate) ? substr($bDate, 5) : '';
            $yearOrder = strcmp($aDetail, $bDetail);
        }
        if ($yearOrder !== 0) {
            return $descending ? -$yearOrder : $yearOrder;
        }
    }
    return strcasecmp($a['title'], $b['title']) ?: strcmp($a['content_id'], $b['content_id']);
}

function splitAtlasYearParameter(mixed $value): bool
{
    return is_string($value) && ($value === '' || preg_match('/\A[1-9][0-9]{0,3}\z/D', $value) === 1);
}

function splitAtlasPageParameter(mixed $value): bool
{
    return is_string($value) && preg_match('/\A[1-9][0-9]{0,4}\z/D', $value) === 1
        && (int) $value <= 20001;
}

/** Preserve a validated filter set; change just the requested result page. */
function splitAtlasOverviewHref(string $view, ?string $language, string $query, string $sort,
    string $topic, string $year, int $page): string
{
    $params = ['ansicht' => $view, 'sort' => $sort, 'page' => $page];
    if ($language !== null || array_key_exists('sprache', $_GET)) {
        $params['sprache'] = $language ?? '';
    }
    foreach (['q' => $query, 'thema' => $topic, 'jahr' => $year] as $key => $value) {
        if ($value !== '') {
            $params[$key] = $value;
        }
    }
    return 'index.php?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
}
