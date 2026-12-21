<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../app/starter-profiles.php';

use function HybridCms\StarterProfiles\catalog;
use function HybridCms\StarterProfiles\profile;
use function HybridCms\StarterProfiles\proposals;

const PROFILE_USAGE = "Aufruf:\n"
    . "  php bin/setup-profile.php --list\n"
    . "  php bin/setup-profile.php --plan <typ>\n"
    . "  php bin/setup-profile.php --create <typ> \"Name der neuen Website\" [sqlite|json]\n";

try {
    $action = $argv[1] ?? '';
    if ($action === '--list' && $argc === 2) {
        foreach (catalog() as $key => $item) {
            echo $key . "\t" . $item['label'] . PHP_EOL;
        }
    } elseif ($action === '--plan' && $argc === 3) {
        $item = profile($argv[2]);
        echo json_encode([
            'id' => $argv[2], 'label' => $item['label'], 'emphasis' => $item['emphasis'],
            'drafts' => proposals($item),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
    } elseif ($action === '--create' && in_array($argc, [4, 5], true)) {
        $items = proposals(profile($argv[2]));
        $name = trim($argv[3]);
        $driver = $argv[4] ?? 'sqlite';
        if ($name === '' || strlen($name) > 120 || !mb_check_encoding($name, 'UTF-8') ||
            preg_match('/[\x00-\x1F\x7F]/u', $name) !== 0 || !in_array($driver, ['sqlite', 'json'], true)) {
            throw new InvalidArgumentException('Website-Name oder Speicher ungültig. Erlaubt sind SQLite und JSON.');
        }
        require_once __DIR__ . '/../app/starter.php';
        require_once __DIR__ . '/../app/content-update.php';
        $items = HybridCms\ContentUpdate\validatedEntries($items);
        $entries = scandir(starterPrivate());
        if (!is_array($entries) || array_diff($entries, ['.', '..', '.gitkeep', 'install.lock']) !== []) {
            throw new InvalidArgumentException('Bestehender oder nicht leerer Speicher. Einen getrennten neuen CMS-Checkout verwenden.');
        }
        starterSetup($name, $driver);
        $result = starterStorage()->createNewContentDrafts($items);
        if ($result['skipped'] !== [] || count($result['created']) !== count($items)) {
            throw new RuntimeException('Entwurfsstand konnte nicht bestätigt werden.');
        }
        echo count($items) . " Seitenentwürfe angelegt. Nichts veröffentlicht.\n";
        echo "Administrator-Passwort setzen und Inhalte in Redaktion → Inhalte prüfen.\n";
    } else {
        throw new InvalidArgumentException(trim(PROFILE_USAGE));
    }
} catch (InvalidArgumentException $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(2);
} catch (Throwable) {
    fwrite(STDERR, "Profileinrichtung nicht abgeschlossen. Einen neuen getrennten Checkout prüfen; nichts automatisch löschen.\n");
    exit(1);
}
