#!/usr/bin/env python3
"""A structured draft may change its slug without invalidating the pinned history."""
import os
from pathlib import Path
import shutil
import subprocess
import tempfile

from starter_behavior import ROOT, fixture_environment

SEED = r"""
require 'app/storage.php';
require 'app/backup.php';
$store = starterStorage();
$store->migrateStructuredVersions();
$base = ['type'=>'project','status'=>'published','slug'=>'struktur-alt','title'=>'Veröffentlicht A',
    'summary'=>'A','body'=>'LIVE_A','image'=>'','target'=>''];
$id = $store->saveStructuredItem(0, 0, $base, []);
$store->saveStructuredItem($id, 1, array_replace($base, ['status'=>'draft','slug'=>'struktur-neu','title'=>'PRIVATE_B','body'=>'PRIVATE_B']), []);
$snapshot = $store->exportSnapshot();
$working = $snapshot['structured_content'];
$relations = $snapshot['structured_relations'];
$versions = $snapshot['structured_versions'];
$check = static function (array $rows, array $history, bool $valid, string $test) use ($relations): void {
    $problems = [];
    HybridCms\Backup\validateStructuredRevisions($rows, $relations, $history, $problems);
    if (($problems === []) !== $valid) { throw new LogicException('Validation mismatch: '.$test); }
};
$check($working, $versions, true, 'historical slug differs from legitimate draft');
$mutate = static function (array $history, int $number, string $field, string $value): array {
    foreach ($history as &$revision) {
        if ((int)$revision['version_number'] !== $number) { continue; }
        $encoded = is_string($revision['snapshot']);
        $body = $encoded ? json_decode($revision['snapshot'], true, 64, JSON_THROW_ON_ERROR) : $revision['snapshot'];
        $body[$field] = $value;
        $revision['snapshot'] = $encoded ? json_encode($body, JSON_THROW_ON_ERROR) : $body;
    }
    unset($revision);
    return $history;
};
$check($working, $mutate($versions, 1, 'slug', '../invalid-history'), false, 'malformed historical slug');
$draftId = 0;
foreach ($versions as $revision) { if ((int)$revision['version_number'] === 2) { $draftId = (int)$revision['id']; } }
if ($draftId < 1) { throw new LogicException('Fixture must contain draft revision'); }
$wrong = $working;
$wrong[0]['published_version_id'] = $draftId;
$check($wrong, $versions, false, 'draft is not a valid public pointer');
$check($working, $mutate($versions, 2, 'body', 'WRONG_CURRENT_REVISION'), false, 'current revision must match working row');
// Clone another working draft with an otherwise valid second pin that claims A's address.
$other = $working[0];
$other['id'] = 2;
$other['slug'] = 'andere-arbeitsfassung';
$other['published_version_id'] = 3;
$cloned = $versions;
foreach ($versions as $revision) {
    $number = (int)$revision['version_number'];
    $revision['id'] = $number + 2;
    $revision['content_id'] = 2;
    $encoded = is_string($revision['snapshot']);
    $body = $encoded ? json_decode($revision['snapshot'], true, 64, JSON_THROW_ON_ERROR) : $revision['snapshot'];
    $body['id'] = 2;
    if ($number === 2) { $body['slug'] = 'andere-arbeitsfassung'; }
    $revision['snapshot'] = $encoded ? json_encode($body, JSON_THROW_ON_ERROR) : $body;
    $cloned[] = $revision;
}
$collision = [];
HybridCms\Backup\validateStructuredRevisions([...$working, $other], $relations, $cloned, $collision);
if (!str_contains(json_encode($collision, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'Öffentliche strukturierte Adresse ist mehrfach belegt.')) {
    throw new LogicException('Duplicate pinned historical address not rejected');
}
echo "PASS history identity, malformed pin and duplicate public slug checks\n";
"""

VERIFY = r"""
require 'app/storage.php';
$store = starterStorage();
$old = $store->structuredItemBySlug('struktur-alt', true);
$new = $store->structuredItem(1, false);
if ($old === null || $old->body !== 'LIVE_A' || $new === null || $new->body !== 'PRIVATE_B'
    || $store->structuredItemBySlug('struktur-neu', true) !== null) {
    throw new LogicException('Public/working boundary changed');
}
$history = $store->listStructuredVersions(1);
if (count($history) !== 2 || $history[0]['snapshot']['slug'] !== 'struktur-neu'
    || $history[1]['snapshot']['slug'] !== 'struktur-alt'
    || $history[0]['published'] || !$history[1]['published']) {
    throw new LogicException('Historical address or pointer changed');
}
"""

def cli(path, env, php, args):
    run = subprocess.run([php, *args], cwd=path, env=env, text=True, capture_output=True, timeout=30)
    assert run.returncode == 0, run.stdout + "\n" + run.stderr


def prepare(path, env, php, backend):
    path.mkdir()
    for folder in ("app", "bin", "config", "public"):
        source = ROOT / folder
        if source.exists():
            shutil.copytree(source, path / folder)
    (path / "var").mkdir(mode=0o700)
    cli(path, env, php, ["bin/setup.php", "Structured revision backup fixture", backend])


def case(backend):
    php = os.environ.get("PHP", "php")
    source_env = fixture_environment("json")
    env = fixture_environment(backend)
    with tempfile.TemporaryDirectory(prefix="structured-slug-history-") as work:
        root = Path(work)
        origin, target = root / "origin", root / "target"
        prepare(origin, source_env, php, "json")
        prepare(target, env, php, backend)
        cli(origin, source_env, php, ["-r", SEED])
        cli(origin, source_env, php, ["-r", VERIFY])
        backup = root / "backup.json"
        cli(origin, source_env, php, ["bin/export-backup.php", str(backup)])
        cli(target, env, php, ["bin/import-backup.php", str(backup), "--confirm-empty-target"])
        cli(target, env, php, ["-r", VERIFY])
        print(f"PASS historical structured slug and pinned public revision backup: json -> {backend}")

if __name__ == "__main__":
    for driver in ("json", "sqlite"):
        case(driver)
