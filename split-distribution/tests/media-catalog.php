<?php
declare(strict_types=1);

$projectRoot = dirname(__DIR__);
$builder = $projectRoot . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'build-media-catalog.php';
$temporaryRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hybrid-cms-media-catalog-' . bin2hex(random_bytes(8));
$cmsData = $temporaryRoot . DIRECTORY_SEPARATOR . 'content' . DIRECTORY_SEPARATOR . 'cms';
$native = $cmsData . DIRECTORY_SEPARATOR . 'native';
$mediaDirectory = $native . DIRECTORY_SEPARATOR . 'media' . DIRECTORY_SEPARATOR . 'asset-key';
$unassignedDirectory = $native . DIRECTORY_SEPARATOR . 'media' . DIRECTORY_SEPARATOR . 'unassigned-key';
$output = $cmsData . DIRECTORY_SEPARATOR . 'media-catalog.json';

if (!mkdir($mediaDirectory, 0700, true) || !mkdir($unassignedDirectory, 0700, true)) {
    throw new RuntimeException('Testverzeichnisse konnten nicht angelegt werden.');
}

try {
    $assetBytes = "test-media\n";
    $unassignedBytes = "unassigned\n";
    file_put_contents($mediaDirectory . DIRECTORY_SEPARATOR . 'original.bin', $assetBytes);
    file_put_contents($unassignedDirectory . DIRECTORY_SEPARATOR . 'original.bin', $unassignedBytes);
    $backup = [
        'data' => [
            'media_state' => [
                'items' => [[
                    'id' => 7,
                    'storageKey' => 'asset-key',
                    'deleted' => false,
                    'title' => 'Test',
                ]],
                'versions' => [[
                    'id' => 13,
                    'media_id' => 7,
                    'version_number' => 1,
                    'snapshot' => ['title' => 'Test'],
                ]],
            ],
        ],
    ];
    $manifest = [
        'files' => [
            [
                'path' => 'media/asset-key/original.bin',
                'size' => strlen($assetBytes),
                'sha256' => hash('sha256', $assetBytes),
            ],
            [
                'path' => 'media/unassigned-key/original.bin',
                'size' => strlen($unassignedBytes),
                'sha256' => hash('sha256', $unassignedBytes),
            ],
        ],
    ];
    file_put_contents($native . DIRECTORY_SEPARATOR . 'backup.json', json_encode($backup, JSON_THROW_ON_ERROR));
    file_put_contents($native . DIRECTORY_SEPARATOR . 'manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));

    $result = runBuilder($builder, $cmsData, $output);
    expect($result['code'] === 0, 'Der Medienkatalog wurde nicht erstellt: ' . $result['output']);
    $catalog = json_decode((string) file_get_contents($output), true, 512, JSON_THROW_ON_ERROR);
    expect($catalog['summary']['asset_count'] === 1, 'Die Legacy-Medien-ID wurde nicht übernommen.');
    expect($catalog['summary']['version_count'] === 1, 'Die Medienversion wurde nicht übernommen.');
    expect($catalog['summary']['file_count'] === 2, 'Nicht alle Mediendateien wurden inventarisiert.');
    expect($catalog['summary']['unassigned_file_count'] === 1, 'Eine nicht zugeordnete Datei wurde verborgen.');
    expect($catalog['assets'][0]['legacy_record']['id'] === 7, 'Der ursprüngliche Medien-Datensatz fehlt.');
    expect($catalog['assets'][0]['files'][0]['sha256'] === hash('sha256', $assetBytes),
        'Die Prüfsumme wurde nicht in den Katalog übernommen.');
} finally {
    removeTestDirectory($temporaryRoot);
}

fwrite(STDOUT, "Medienkatalogtests bestanden.\n");

function runBuilder(string $builder, string $cmsData, string $output): array
{
    $process = proc_open(
        [PHP_BINARY, $builder, $cmsData, $output, 'media-catalog-test', 'hybrid-cms-media-catalog'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Medienkatalog-Werkzeug konnte nicht gestartet werden.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    return ['code' => $code, 'output' => $stdout . $stderr];
}

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function removeTestDirectory(string $path): void
{
    $realPath = realpath($path);
    $temporaryPrefix = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
        . DIRECTORY_SEPARATOR . 'hybrid-cms-media-catalog-';
    if ($realPath === false || stripos($realPath, $temporaryPrefix) !== 0) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($realPath, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $entry) {
        if ($entry->isDir() && !$entry->isLink()) {
            rmdir($entry->getPathname());
        } else {
            unlink($entry->getPathname());
        }
    }
    rmdir($realPath);
}
