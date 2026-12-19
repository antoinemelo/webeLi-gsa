<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit;
}
require dirname(__DIR__) . '/bootstrap.php';
require $app . '/Accounts.php';
if (!flock($lock, LOCK_EX)) {
    throw new RuntimeException('Verrou indisponible.');
}
$accounts = new Accounts($storage);
if ($accounts->needsSetup()) {
    $path = $storage . '/activation';
    if (!is_file($path) && !file_put_contents($path, bin2hex(random_bytes(12)))) {
        throw new RuntimeException('Impossible de créer le code.');
    }
    echo "Code d’activation à usage unique : ", file_get_contents($path), PHP_EOL;
}
