<?php
declare(strict_types=1);

// Stable across releases. Only app/ is replaced by the update mechanism.
umask(0077);
$storage = getenv('MSA_STORAGE_DIR') ?: __DIR__ . '/storage';
if (!str_starts_with($storage, '/')) {
    throw new RuntimeException('Le chemin de stockage doit être absolu.');
}
if (!is_dir($storage) && !mkdir($storage, 0700, true) && !is_dir($storage)) {
    throw new RuntimeException('Stockage indisponible.');
}

function activeRelease(string $storage): string
{
    $file = $storage . '/active';
    if (!is_file($file)) {
        return 'source';
    }
    $id = trim((string) file_get_contents($file));
    if (!preg_match('/\A[a-f0-9]{64}\z/', $id)) {
        throw new RuntimeException('Version active invalide.');
    }
    return $id;
}

function releasePath(string $storage, string $id): string
{
    return $id === 'source' ? __DIR__ . '/app' : $storage . '/releases/' . $id;
}

$lock = fopen($storage . '/deployment.lock', 'c');
if (!$lock || !flock($lock, LOCK_SH)) {
    throw new RuntimeException('Verrou indisponible.');
}
$release = getenv('MSA_DEV') === '1' ? 'source' : activeRelease($storage);
$app = releasePath($storage, $release);
