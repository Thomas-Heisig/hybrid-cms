<?php
declare(strict_types=1);
/**
 * TEST ONLY: actual public PHP readers over the existing isolated compatibility adapter.
 * Never install this as public/index.php or webserver configuration.
 */
if (PHP_SAPI !== 'cli-server' || getenv('CMS_CANONICAL_PUBLIC_QUERY_TEST') !== '1'
    || getenv('CMS_CANONICAL_ISOLATED_TEST') !== '1' || getenv('CMS_CANONICAL_REAL_RENDER_TEST') !== '1'
    || !in_array($_SERVER['SERVER_NAME'] ?? '', ['127.0.0.1','::1'], true)
    || !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1','::1'], true)) {
    http_response_code(503); exit('Private query fixture unavailable.');
}
define('CANONICAL_TEST_ROUTER', true);
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET','HEAD'], true)) {
    header('Allow: GET, HEAD', true, 405); exit;
}
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($path === '/') $path = '/index.php';
if ($path === '/suche') $path = '/suche.php';
if (!in_array($path, ['/index.php','/structured.php','/topics.php','/suche.php','/chronologie.php',
    '/rechtliches.php','/content-api-v1.php','/structured-content-v1.php','/search-metadata.php'], true)) {
    http_response_code(404); exit;
}
$public = realpath(dirname(__DIR__).'/public');
$file = $public === false ? '' : $public.$path;
if ($file === '' || !is_file($file) || is_link($file) || realpath($file) !== $file) {
    http_response_code(404); exit;
}
require_once dirname(__DIR__).'/app/starter.php';
require_once dirname(__DIR__).'/app/canonical-editorial-http.php';
require_once dirname(__DIR__).'/app/canonical-public-render-storage.php';
try {
    // All reads use one immutable canonical projection created at a fixed fixture clock.
    // The existing fixture gate accepts the bootstrap index entry only; after it
    // selects the protected reader, the allowlisted actual reader is dispatched.
    // No HTTP value can select the bootstrap, clock, store or a private path.
    $native = starterStorage();
    $context = canonicalTestContext($native);
    if (function_exists('HybridCms\\UnifiedContent\\isActive') && \HybridCms\UnifiedContent\isActive()) {
        throw new LogicException('Second active authority forbidden.');
    }
    $clock = getenv('CMS_CANONICAL_PUBLIC_QUERY_AS_OF');
    if (!is_string($clock) || !ctype_digit($clock) || strlen($clock) > 10 || (int)$clock < 1) {
        throw new LogicException('Invalid fixture clock.');
    }
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    canonicalRenderStorage(new CanonicalPublicRenderStorage($context['store'], $native->name(), (int)$clock));
    canonicalRenderOutputBoundary();
    if (starterStorage() !== canonicalRenderStorage()) throw new LogicException('Public reader not selected.');
    // Suppress only the older *diagnostic test route* (topics.php/index.php)
    // after the mandatory empty-fixture selection. The selected reader remains
    // immutable and all normal public visibility/route guards execute.
    putenv('CMS_CANONICAL_ISOLATED_TEST');
    putenv('CMS_CANONICAL_REAL_RENDER_TEST');
    $_SERVER['SCRIPT_NAME'] = $path;
    $_SERVER['PHP_SELF'] = $path;
    $_SERVER['SCRIPT_FILENAME'] = $file;
    require $file;
} catch (Throwable $problem) {
    canonicalRenderAbort();
    http_response_code(503);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Private query fixture unavailable.';
}
return true;
