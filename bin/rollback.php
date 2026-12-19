<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit;
}
require dirname(__DIR__) . '/bootstrap.php';
$name = $argv[1] ?? '';
if (!preg_match('/\A\d{8}-\d{6}-[a-f0-9]{8}\z/', $name) || !is_file("$storage/backups/$name/previous")) {
    fwrite(STDERR, "Usage : php bin/rollback.php NOM_DU_DOSSIER_DE_SAUVEGARDE\n");
    exit(1);
}
if (!flock($lock, LOCK_EX)) {
    throw new RuntimeException('Verrou indisponible.');
}
$previous = trim(file_get_contents("$storage/backups/$name/previous"));
if (($previous !== 'source' && !preg_match('/\A[a-f0-9]{64}\z/', $previous))
    || !is_file(releasePath($storage, $previous) . '/index.php')) {
    throw new RuntimeException('Version précédente indisponible.');
}
if ($previous === 'source') {
    if (is_file("$storage/active") && !unlink("$storage/active")) {
        throw new RuntimeException('Retour à la source impossible.');
    }
} elseif (file_put_contents("$storage/active.tmp", $previous) !== strlen($previous)
    || !rename("$storage/active.tmp", "$storage/active")) {
    throw new RuntimeException('Retour à la version précédente impossible.');
}
echo "Version précédente réactivée. La base actuelle est conservée.\n";
