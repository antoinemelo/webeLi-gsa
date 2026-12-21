<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit;
}
$root = dirname(__DIR__);
require $root . '/app/Updates.php';
$manifest = Updates::manifest($root . '/app');
$json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
if (file_put_contents($root . '/RELEASE.json', $json) !== strlen($json)) {
    throw new RuntimeException('Impossible d’écrire RELEASE.json.');
}
echo 'Manifeste local GSA ', $manifest['display_version'], " prêt. Aucun envoi.\n";
