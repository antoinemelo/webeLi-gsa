<?php
declare(strict_types=1);

// Exercise the actual installer without publishing anything or using production data.
if (PHP_SAPI !== 'cli') {
    exit;
}
$root = dirname(__DIR__);
$temp = sys_get_temp_dir() . '/msa-test-' . bin2hex(random_bytes(8));
putenv("MSA_STORAGE_DIR=$temp");
putenv('MSA_DEV=0');
require "$root/bootstrap.php";
require "$app/Accounts.php";
require "$app/Updates.php";

function verify(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function mustRefuse(Closure $action, string $message): void
{
    try {
        $action();
    } catch (DomainException $e) {
        verify(str_contains($e->getMessage(), $message), $e->getMessage());
        return;
    }
    throw new RuntimeException("Refus attendu : $message");
}

try {
    $accounts = new Accounts($storage);
    $code = bin2hex(random_bytes(12));
    file_put_contents("$storage/activation", $code);
    $email = 'admin@example.invalid';
    $id = $accounts->authenticate($email, bin2hex(random_bytes(12)), $code, 'localhost');
    $manifest = Updates::manifest($app);
    verify($manifest === json_decode(file_get_contents("$root/RELEASE.json"), true),
        'Régénérer le manifeste local avec php bin/manifest.php.');
    $files = [];
    foreach (array_keys($manifest['files']) as $name) {
        $files[$name] = file_get_contents("$app/$name");
    }
    verify(Updates::versionLabel('2026.4.07') === '2026Q4.07' && Updates::versionLabel('2027.1.1') === '2027Q1.01'
        && Updates::versionLabel('0.6.14') === '0.6.14', 'Libellé de version incorrect.');
    $files['VERSION'] = "9999.4.99\n";
    $manifest['version'] = trim($files['VERSION']);
    $manifest['display_version'] = Updates::versionLabel($manifest['version']);
    $manifest['files']['VERSION'] = hash('sha256', $files['VERSION']);
    $commit = str_repeat('a', 40);
    $remote = null;
    $updates = new Updates(static function (string $url) use (&$commit, &$remote, &$files) {
        $repo = Updates::REPOSITORY;
        if ($url === "https://api.github.com/repos/$repo/commits/main") {
            return $commit;
        }
        $base = "https://raw.githubusercontent.com/$repo/$commit";
        if ($url === "$base/RELEASE.json") {
            return $remote;
        }
        verify(str_starts_with($url, "$base/app/"), 'La source doit être fixée au commit contrôlé.');
        return $files[basename($url)] ?? null;
    });
    verify($updates->check() === null, 'Dépôt sans publication.');
    $invalid = $manifest;
    $invalid['files']['../storage/msa.sqlite'] = str_repeat('a', 64);
    $remote = json_encode($invalid);
    mustRefuse(fn () => $updates->check(), 'invalide');
    $remote = json_encode($manifest);
    $confirmation = $updates->check()['id'];
    $install = fn () => $updates->install($confirmation, $storage, $release, $lock, $accounts);
    putenv('MSA_DEV=1');
    mustRefuse($install, 'désactivées');
    putenv('MSA_DEV=0');
    $commit = str_repeat('b', 40);
    mustRefuse($install, 'version a changé');
    $commit = str_repeat('a', 40);
    $files['index.php'] .= 'corruption';
    mustRefuse($install, 'altéré');
    verify(activeRelease($storage) === 'source' && !glob("$storage/releases/*"), 'Contenu invalide activé.');
    $files['index.php'] = file_get_contents("$app/index.php");

    $install();
    verify(activeRelease($storage) === $confirmation, 'Version inactive.');
    verify(Updates::manifest(releasePath($storage, $confirmation)) === $manifest, 'Installation incomplète.');
    verify($accounts->siteAdmin($id) === $email, 'Compte perdu.');
    $backup = glob("$storage/backups/*")[0];
    $copy = new PDO("sqlite:$backup/msa.sqlite");
    verify($copy->query('SELECT email FROM users')->fetchColumn() === $email, 'Sauvegarde incomplète.');
    mustRefuse(fn () => $updates->install($confirmation, $storage, $confirmation, $lock, $accounts), 'version a changé');

    flock($lock, LOCK_UN);
    $rollback = proc_open([PHP_BINARY, "$root/bin/rollback.php", basename($backup)], [], $pipes);
    verify(proc_close($rollback) === 0, 'Échec du retour arrière.');
    clearstatcache();
    verify(activeRelease($storage) === 'source' && $accounts->siteAdmin($id) === $email, 'Retour arrière incorrect.');
    echo "OK — contrôle, installation, sauvegarde et retour arrière.\n";
} finally {
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($temp, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($temp);
}
