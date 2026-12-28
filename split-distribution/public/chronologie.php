<?php
declare(strict_types=1);

// Public compatibility route used by previous CMS releases and existing article links.
require_once dirname(__DIR__) . '/core/app/split-runtime.php';
require_once dirname(__DIR__) . '/core/app/split-atlas-chronology.php';

splitSecurityHeaders();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' && ($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD') {
    http_response_code(405);
    header('Allow: GET, HEAD');
    exit;
}
$parameters = ['ansicht' => 'chronik'];
$year = $_GET['jahr'] ?? $_GET['event_year'] ?? '';
$query = $_GET['q'] ?? '';
$language = $_GET['sprache'] ?? null;
$sort = $_GET['sort'] ?? 'chronology_desc';
$early = $_GET['vorgeschichte'] ?? '';
if (!splitAtlasYearParameter($year) || !is_string($query) || strlen($query) > 128
    || !mb_check_encoding($query, 'UTF-8') || !is_string($sort) || !in_array($early, ['', '1'], true)
    || ($language !== null && (!is_string($language) || ($language !== ''
        && preg_match('/\A[a-z]{2}(?:-[A-Z]{2})?\z/D', $language) !== 1)))) {
    http_response_code(400);
    exit('Ungültiger Chronologiefilter.');
}
$parameters['sort'] = match ($sort) {
    'event_desc', 'chronology_desc' => 'chronology_desc',
    'recent', 'oldest', 'title' => $sort,
    'event_asc', 'chronology' => 'chronology',
    default => 'chronology_desc',
};
if ($year !== '') {
    $parameters['jahr'] = $year;
}
if ($early === '1') { $parameters['vorgeschichte'] = '1'; }
if ($query !== '') {
    $parameters['q'] = $query;
}
if ($language !== null) {
    $parameters['sprache'] = $language;
}
header('Location: index.php?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986), true, 301);
exit;
