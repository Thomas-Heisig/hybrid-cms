<?php
declare(strict_types=1);

$startedAt = hrtime(true);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-content-api.php';

header('Content-Type: application/json; charset=UTF-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

$metricsEnabled = false;
$publishedQueryMs = null;
try {
    $metricsSetting = getenv('CMS_API_METRICS');
    if ($metricsSetting !== false && !in_array($metricsSetting, ['', '0', '1'], true)) {
        throw new RuntimeException('CMS_API_METRICS muss 0 oder 1 sein.');
    }
    $metricsEnabled = $metricsSetting === '1';
    $queryObserver = $metricsEnabled ? static function (float $duration) use (&$publishedQueryMs): void {
        $publishedQueryMs = $duration;
    } : null;
    [$status, $response] = splitContentApiResponse($_SERVER['REQUEST_METHOD'] ?? '', $_GET, $queryObserver);
    if ($status === 405) {
        header('Allow: GET');
    }
    $json = json_encode($response, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    header('Server-Timing: cms_api;dur=' . number_format((hrtime(true) - $startedAt) / 1000000, 2, '.', ''));
    if ($status === 200) {
        $config = splitSiteConfig();
        $sharedCache = array_key_exists('public_api_shared_cache', $config)
            ? $config['public_api_shared_cache'] : false;
        if (!is_bool($sharedCache)) {
            throw new SplitRuntimeException('Die öffentliche API-Cache-Konfiguration muss ein boolescher Wert sein.');
        }
        $tag = '"sha256-' . hash('sha256', $json) . '"';
        header('Cache-Control: ' . ($sharedCache ? 'public' : 'private') . ', no-cache');
        header('ETag: W/' . $tag);
        $condition = $_SERVER['HTTP_IF_NONE_MATCH'] ?? '';
        $token = '(?:W/)?"[\x21\x23-\x7e\x80-\xff]*"';
        if (is_string($condition) && strlen($condition) <= 8192
            && preg_match('~\A[ \t]*(?:\*|' . $token . '(?:[ \t]*,[ \t]*' . $token . ')*)[ \t]*\z~D', $condition) === 1) {
            preg_match_all('~' . $token . '~', $condition, $matches);
            foreach ($matches[0] as $candidate) {
                if (str_starts_with($candidate, 'W/')) {
                    $candidate = substr($candidate, 2);
                }
                if ($candidate === $tag) {
                    $status = 304;
                    break;
                }
            }
            if (trim($condition) === '*') {
                $status = 304;
            }
        }
    }
} catch (Throwable $error) {
    error_log('Content API request failed: ' . get_class($error) . ': ' . $error->getMessage());
    header_remove('ETag');
    header('Cache-Control: no-store');
    header('Server-Timing: cms_api;dur=' . number_format((hrtime(true) - $startedAt) / 1000000, 2, '.', ''));
    $status = 503;
    $json = '{"error":{"code":"service_unavailable","message":"Die Inhalts-API ist vorübergehend nicht verfügbar."}}';
}

if ($metricsEnabled) {
    $record = json_encode([
        'version' => 2,
        'at' => gmdate('Y-m-d\TH:i:s\Z'),
        'status' => $status,
        'duration_ms' => (hrtime(true) - $startedAt) / 1000000,
        'published_query_ms' => $publishedQueryMs,
    ], JSON_THROW_ON_ERROR);
    if (!error_log('CMS_API_METRIC ' . $record)) {
        header_remove('ETag');
        header('Cache-Control: no-store');
        $status = 503;
        $json = '{"error":{"code":"service_unavailable","message":"Die Inhalts-API ist vorübergehend nicht verfügbar."}}';
    }
}
http_response_code($status);
if ($status !== 304) {
    echo $json;
}
