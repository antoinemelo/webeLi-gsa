<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit;
}
require dirname(__DIR__) . '/bootstrap.php';
require $app . '/Accounts.php';
require $app . '/Projects.php';
require $app . '/Rates.php';
try {
    $data = json_decode(stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
    $id = (new Accounts($storage))->importProject($data);
    echo "Projet ajouté (#$id).\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Import annulé. Vérifiez les données, les adresses et les doublons.\n");
    exit(1);
}
