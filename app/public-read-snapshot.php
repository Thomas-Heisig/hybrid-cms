<?php
declare(strict_types=1);

namespace HybridCms\PublicReads;

/**
 * An in-memory snapshot of public read projections for one HTML GET/HEAD.
 * This is not a response, disk or cross-request cache. Write paths and
 * protected/admin requests keep live reads; identifiers are scoped by store.
 */
final class Snapshot
{
    private static bool $enabled = false;
    private static ?\WeakMap $byStore = null;
    private static array $global = [];

    public static function forRequest(bool $admin, mixed $method, mixed $script): void
    {
        self::end();
        if (!$admin && is_string($method) && in_array($method, ['GET', 'HEAD'], true)
            && is_string($script) && in_array(basename($script), [
                'index.php', 'structured.php', 'topics.php', 'suche.php', 'chronologie.php',
                'bilderbibliothek.php', 'rechtliches.php',
            ], true)) {
            self::$enabled = true;
            self::$byStore = new \WeakMap();
        }
    }

    /**
     * The link audit renders many public sources in one bounded, read-only
     * operation. Reuse exactly the normal public projections without pretending
     * the administrative/CLI request is a public HTTP GET, and always clear
     * the scope even when a renderer throws.
     */
    public static function duringPublicAudit(callable $audit): mixed
    {
        self::end();
        self::$enabled = true;
        self::$byStore = new \WeakMap();
        try {
            return $audit();
        } finally {
            self::end();
        }
    }

    public static function enabled(): bool
    {
        return self::$enabled;
    }

    /** End the scope before mutations, previews and file-serving operations. */
    public static function end(): void
    {
        self::$enabled = false;
        self::$byStore = null;
        self::$global = [];
    }

    public static function read(string $key, callable $loader, ?object $store = null): mixed
    {
        if (!self::$enabled) { return $loader(); }
        if ($store === null) {
            if (!array_key_exists($key, self::$global)) {
                self::$global[$key] = $loader();
            }
            return self::$global[$key];
        }
        // ArrayObject avoids copying a growing map on every new slug lookup.
        $bucket = self::$byStore[$store] ??= new \ArrayObject();
        // Wrap even null results so negative lookups are cached unambiguously.
        if (!$bucket->offsetExists($key)) { $bucket[$key] = ['value' => $loader()]; }
        return $bucket[$key]['value'];
    }
}
