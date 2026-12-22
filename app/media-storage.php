<?php
declare(strict_types=1);

require_once __DIR__ . '/media.php';

/**
 * Private file storage shared by the JSON and SQL metadata backends.
 * Callers use relative media paths and never receive filesystem paths.
 */
trait StarterMediaFileStorage
{
    private function mediaFilePath(string $relative, bool $createDirectory = false): string
    {
        $parts = \HybridCms\Media\mediaFilePathParts($relative);
        if ($parts === null) { throw new StorageException('CMS-09-Dateipfad ist ungültig.'); }
        [$key, $filename] = $parts;
        $private = starterPrivate();
        $root = $private . DIRECTORY_SEPARATOR . 'media';
        if (is_link($root)) { throw new StorageException('Das Medienverzeichnis darf kein symbolischer Link sein.'); }
        if ($createDirectory && !is_dir($root) && !mkdir($root, 0700) && !is_dir($root)) {
            throw new StorageException('Das private Medienverzeichnis konnte nicht angelegt werden.');
        }
        if (!is_dir($root) || realpath($root) !== $root) {
            throw new StorageException('Das private Medienverzeichnis fehlt oder ist unsicher.');
        }
        $directory = $root . DIRECTORY_SEPARATOR . $key;
        if (is_link($directory)) { throw new StorageException('Ein Medienpfad ist ein symbolischer Link.'); }
        if ($createDirectory && !is_dir($directory) && !mkdir($directory, 0700) && !is_dir($directory)) {
            throw new StorageException('Der private Medienordner konnte nicht angelegt werden.');
        }
        if (!is_dir($directory) || realpath($directory) !== $directory) {
            throw new StorageException('Der private Medienordner fehlt oder ist unsicher.');
        }
        $path = $directory . DIRECTORY_SEPARATOR . $filename;
        if (is_link($path)) { throw new StorageException('Eine Mediendatei ist ein symbolischer Link.'); }
        return $path;
    }

    public function readMediaUpload(array $file, int $limit): string
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK ||
            !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
            throw new InvalidArgumentException('Bitte eine Datei auswählen und den Upload erneut versuchen.');
        }
        $size = $file['size'] ?? null;
        if (!is_int($size) || $size < 1 || $size > $limit) {
            throw new InvalidArgumentException('Die Datei überschreitet das zulässige Größenlimit.');
        }
        $bytes = file_get_contents($file['tmp_name'], false, null, 0, $limit + 1);
        if (!is_string($bytes) || strlen($bytes) !== $size) {
            throw new InvalidArgumentException('Die hochgeladene Datei ist unvollständig oder zu groß.');
        }
        return $bytes;
    }

    public function readMediaFile(string $relative): string
    {
        $path = $this->mediaFilePath($relative);
        if (!is_file($path) || realpath($path) !== $path) {
            throw new StorageException('Die private Mediendatei fehlt oder ist unsicher.');
        }
        $bytes = file_get_contents($path);
        if (!is_string($bytes)) { throw new StorageException('Die Mediendatei konnte nicht gelesen werden.'); }
        return $bytes;
    }

    public function mediaFileSize(string $relative): int
    {
        $path = $this->mediaFilePath($relative);
        if (!is_file($path) || realpath($path) !== $path) {
            throw new StorageException('Die private Mediendatei fehlt oder ist unsicher.');
        }
        $size = filesize($path);
        if ($size === false) { throw new StorageException('Die Mediendateigröße konnte nicht gelesen werden.'); }
        return $size;
    }

    /** Returns false if an identical file already existed. */
    public function writeMediaFile(string $relative, string $bytes, bool $allowExisting = false): bool
    {
        $path = $this->mediaFilePath($relative, true);
        if ($allowExisting && is_file($path)) {
            if (!hash_equals($this->readMediaFile($relative), $bytes)) {
                throw new InvalidArgumentException('Vorhandene Mediendatei stimmt nicht mit dem Backup überein.');
            }
            return false;
        }
        $mask = umask(0077);
        try { $file = fopen($path, 'xb'); } finally { umask($mask); }
        if ($file === false) { throw new StorageException('Private Mediendatei konnte nicht exklusiv angelegt werden.'); }
        try {
            $offset = 0;
            while ($offset < strlen($bytes)) {
                $written = fwrite($file, substr($bytes, $offset, 65536));
                if (!$written) { throw new StorageException('Private Mediendatei konnte nicht vollständig geschrieben werden.'); }
                $offset += $written;
            }
            if (!fflush($file) || !fsync($file)) { throw new StorageException('Private Mediendatei konnte nicht synchronisiert werden.'); }
        } catch (Throwable $error) {
            fclose($file);
            if (!unlink($path)) { error_log('Unvollständige Mediendatei konnte nicht entfernt werden.'); }
            throw $error;
        }
        fclose($file);
        return true;
    }

    public function deleteMediaFile(string $relative): void
    {
        $path = $this->mediaFilePath($relative);
        if (is_file($path) && !unlink($path)) { throw new StorageException('Mediendatei konnte nicht gelöscht werden.'); }
        $directory = dirname($path);
        $entries = scandir($directory);
        if ($entries === false) { throw new StorageException('Medienordner konnte nicht gelesen werden.'); }
        if (count($entries) === 2 && !rmdir($directory)) {
            throw new StorageException('Der Medienordner konnte nicht entfernt werden.');
        }
    }

    public function deleteMediaFiles(string $key): void
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/D', $key)) { throw new StorageException('CMS-09-Speicherschlüssel ist ungültig.'); }
        $probe = $this->mediaFilePath('media/' . $key . '/original.pdf');
        $directory = dirname($probe);
        $entries = scandir($directory);
        if ($entries === false) { throw new StorageException('Medienordner konnte nicht gelesen werden.'); }
        $names = \HybridCms\Media\allowedMediaFileNames();
        foreach ($entries as $entry) {
            if (str_starts_with($entry, 'source-') &&
                \HybridCms\Media\mediaFilePathParts('media/' . $key . '/' . $entry) !== null) {
                $names[] = $entry;
            }
        }
        foreach ($names as $name) {
            $path = $directory . DIRECTORY_SEPARATOR . $name;
            if (is_link($path)) { throw new StorageException('Ein Medienpfad ist ein symbolischer Link.'); }
            if (is_file($path) && !unlink($path)) { throw new StorageException('Mediendatei konnte nicht gelöscht werden.'); }
        }
        if (!rmdir($directory)) { throw new StorageException('Der Medienordner konnte nicht entfernt werden.'); }
    }
}
