<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('Dieses Werkzeug darf nur über die Kommandozeile ausgeführt werden.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';

$site = splitSiteConfig();
$cms = splitCmsDatabase();
splitContentDatabase();
$cms->beginTransaction();
try {
    $select = $cms->prepare('SELECT site_key, site_name, core_schema_version, data_schema_version '
        . 'FROM cms_instance WHERE site_id = :site_id');
    $select->execute(['site_id' => $site['site_id']]);
    $instance = $select->fetch();
    if ($instance === false) {
        $insert = $cms->prepare(
            'INSERT INTO cms_instance '
            . '(site_id, site_key, site_name, core_version, core_schema_version, data_schema_version, sync_status) '
            . 'VALUES (:site_id, :site_key, :site_name, :core_version, 1, 5, :sync_status)'
        );
        $insert->execute([
            'site_id' => $site['site_id'],
            'site_key' => $site['site_key'],
            'site_name' => $site['site_name'],
            'core_version' => 'local-development',
            'sync_status' => 'idle',
        ]);
    } elseif ($instance['site_key'] !== $site['site_key']
        || $instance['site_name'] !== $site['site_name']
        || (int) $instance['core_schema_version'] !== 1
        || !in_array((int) $instance['data_schema_version'], [4, 5], true)) {
        throw new RuntimeException('Vorhandene Instanzdaten stimmen nicht mit site.json oder Schema 5 überein.');
    } elseif ((int) $instance['data_schema_version'] === 4) {
        $upgrade = $cms->prepare(
            'UPDATE cms_instance SET data_schema_version = 5 '
            . 'WHERE site_id = :site_id AND data_schema_version = 4'
        );
        $upgrade->execute(['site_id' => $site['site_id']]);
    }

    $role = $cms->prepare(
        'INSERT INTO cms_roles (site_id, role_key, name, description) '
        . 'VALUES (:site_id, :role_key, :name, :description) '
        . 'ON CONFLICT (site_id, role_key) DO NOTHING'
    );
    foreach ([
        ['admin', 'Administration', 'Vollständiger Zugriff auf die Website-Redaktion.'],
        ['editor', 'Redaktion', 'Inhalte erstellen und veröffentlichen.'],
        ['reviewer', 'Prüfung', 'Lesender Prüfzugang zu Inhalten und Fassungen.'],
    ] as [$key, $name, $description]) {
        $role->execute([
            'site_id' => $site['site_id'],
            'role_key' => $key,
            'name' => $name,
            'description' => $description,
        ]);
    }
    $cms->commit();
} catch (Throwable $exception) {
    if ($cms->inTransaction()) {
        $cms->rollBack();
    }
    throw $exception;
}

fwrite(STDOUT, "Website-Instanz eingerichtet: " . $site['site_key'] . PHP_EOL);
