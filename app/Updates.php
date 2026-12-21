<?php
declare(strict_types=1);

final class Updates
{
    public const REPOSITORY = 'antoinemelo/webeLi-gsa';
    private const REQUIRED = ['VERSION', 'index.php', 'Accounts.php', 'Updates.php', 'view.php', 'style.css', 'brand.svg',
        'gsa-logo.svg', 'gsa-complet.svg', 'gsa-compact.svg', 'gsa-complet-fond-fonce.svg', 'gsa-compact-fond-fonce.svg',
        'assets.php', 'manifest.json', 'icon-180.png', 'icon-192.png', 'icon-512.png', 'chevron.svg', 'print.js',
        'navigation.php', 'navigation.js', 'installation.js', 'login.js', 'viewer.js', 'pdfjs.js', 'pdf-worker.js', 'pdfjs-LICENSE.txt',
        'Projects.php', 'ProjectSchema.php', 'Rates.php', 'ofdf-archive.php', 'rates.js', 'project.php', 'ProjectLedger.php', 'ProjectTransfer.php',
        'documents.php', 'balances.php', 'actor-view.php', 'Budget.php', 'BudgetVersions.php', 'BudgetAmounts.php',
        'Chart.php', 'ProjectChart.php', 'plan-view.php', 'types-dialog.php', 'group-view.php', 'Book.php', 'book-view.php',
        'ProjectIcons.php', 'icons.js', 'icons.json', 'Phosphor.woff2', 'Phosphor-LICENSE.txt',
        'listing.php', 'catalogue.php', 'settings.php', 'roles.php', 'Matching.php', 'Sharing.php', 'Invitations.php', 'Journal.php',
        'entry.php', 'entry.js', 'calendar.js', 'receipts.js', 'settings.js', 'budget-view.php', 'budget-dialogs.php', 'share-view.php', 'sharing-view.php', 'document-list.php',
        'print-document.php', 'DocumentMail.php', 'DocumentPdf.php', 'payment-detail.php', 'Attachment.php', 'attachment-field.php', 'file-viewer.php', 'attachment.js', 'return.js', 'Reports.php', 'reports-view.php'];
    private const NAME = '/\A(?:VERSION|Phosphor\.woff2|(?:icons|manifest)\.json|(?:Phosphor|pdfjs)-LICENSE\.txt|icon-(?:180|192|512)\.png|[a-zA-Z][a-zA-Z0-9_-]*\.(?:php|css|js|svg))\z/';

    public function __construct(private readonly Closure $download)
    {
    }

    public static function github(string $url): ?string
    {
        $request = curl_init($url);
        $body = '';
        curl_setopt_array($request, [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => 'WebeLi-GSA',
            CURLOPT_HTTPHEADER => ['Accept: application/vnd.github.sha'],
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 2_000_000) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        $success = curl_exec($request);
        $status = curl_getinfo($request, CURLINFO_RESPONSE_CODE);
        if ($success && $status === 404) {
            return null;
        }
        if (!$success || $status !== 200) {
            throw new DomainException('GitHub est inaccessible pour le moment. Réessayez plus tard.');
        }
        return $body;
    }

    // Le programme de mise à jour des anciennes installations attend trois nombres.
    public static function versionLabel(string $version): string
    {
        if (!preg_match('/\A(\d{4})\.([1-4])\.(\d+)\z/', $version, $parts)) return $version;
        return $parts[1] . 'Q' . $parts[2] . '.' . str_pad($parts[3], 2, '0', STR_PAD_LEFT);
    }

    public static function manifest(string $app): array
    {
        $files = [];
        foreach (scandir($app) as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            if (!preg_match(self::NAME, $name) || is_link("$app/$name") || !is_file("$app/$name")) {
                throw new DomainException("Fichier non publiable : $name");
            }
            $files[$name] = hash_file('sha256', "$app/$name");
        }
        $version = trim(file_get_contents("$app/VERSION"));
        $data = [
            'repository' => self::REPOSITORY,
            'format' => 1,
            'version' => $version,
            'display_version' => self::versionLabel($version),
            'files' => $files,
        ];
        self::validate($data);
        return $data;
    }

    private static function validate(mixed $data): void
    {
        $files = $data['files'] ?? null;
        if (($data['repository'] ?? null) !== self::REPOSITORY || ($data['format'] ?? null) !== 1
            || !is_string($data['version'] ?? null) || !preg_match('/\A\d+\.\d+\.\d+\z/', $data['version'])
            || !is_array($files) || count($files) > 100 || array_diff(self::REQUIRED, array_keys($files))) {
            throw new DomainException('Cette publication est incomplète ou incompatible.');
        }
        foreach ($files as $name => $hash) {
            if (!is_string($name) || !preg_match(self::NAME, $name)
                || !is_string($hash) || !preg_match('/\A[a-f0-9]{64}\z/', $hash)) {
                throw new DomainException('Le contenu de cette publication est invalide.');
            }
        }
    }

    public function check(): ?array
    {
        $repo = self::REPOSITORY;
        $commit = trim((string) ($this->download)("https://api.github.com/repos/$repo/commits/main"));
        if (!preg_match('/\A[a-f0-9]{40}\z/', $commit)) {
            throw new DomainException('La version GitHub n’a pas pu être identifiée.');
        }
        $base = "https://raw.githubusercontent.com/$repo/$commit";
        $json = ($this->download)("$base/RELEASE.json");
        if ($json === null) {
            return null;
        }
        $data = json_decode($json, true);
        self::validate($data);
        return [
            'id' => hash('sha256', $commit . $json),
            'version' => $data['version'],
            'files' => $data['files'],
            'base' => $base,
        ];
    }

    public function install(string $confirmation, string $storage, string $release, $lock, Accounts $accounts): void
    {
        if (getenv('MSA_DEV') === '1') {
            throw new DomainException('Les installations sont désactivées sur le serveur de test.');
        }
        $candidate = $this->check();
        $current = trim(file_get_contents(releasePath($storage, $release) . '/VERSION'));
        if (!$candidate || !hash_equals($candidate['id'], $confirmation)
            || !version_compare($candidate['version'], $current, '>')) {
            throw new DomainException('La version a changé. Relancez la vérification.');
        }

        $root = "$storage/releases";
        $stage = $root . '/tmp-' . bin2hex(random_bytes(8));
        if (!mkdir($stage, 0700, true)) {
            throw new RuntimeException('Préparation impossible.');
        }
        try {
            foreach ($candidate['files'] as $name => $hash) {
                $body = ($this->download)($candidate['base'] . '/app/' . $name);
                if ($body === null || !hash_equals($hash, hash('sha256', $body))) {
                    throw new DomainException('Fichier manquant ou altéré. Installation annulée.');
                }
                if (str_ends_with($name, '.php')) {
                    token_get_all($body, TOKEN_PARSE);
                }
                if (file_put_contents("$stage/$name", $body) !== strlen($body)) {
                    throw new RuntimeException('Écriture incomplète.');
                }
            }
            if (trim(file_get_contents("$stage/VERSION")) !== $candidate['version']) {
                throw new DomainException('Le numéro de version ne correspond pas.');
            }
            // All normal requests hold a shared lock. Switch only once they are finished.
            if (!flock($lock, LOCK_EX) || activeRelease($storage) !== $release) {
                throw new DomainException('Une autre mise à jour est en cours ou vient de se terminer.');
            }
            $backup = $storage . '/backups/' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4));
            if (!mkdir($backup, 0700, true) || !file_put_contents("$backup/previous", $release)) {
                throw new RuntimeException('Sauvegarde impossible.');
            }
            $accounts->backup("$backup/msa.sqlite");
            $destination = "$root/$confirmation";
            if (is_dir($destination)) {
                if (self::manifest($destination) !== self::manifest($stage)) {
                    throw new DomainException('La copie existante a été modifiée.');
                }
            } elseif (!rename($stage, $destination)) {
                throw new RuntimeException('Installation impossible.');
            }
            if (file_put_contents("$storage/active.tmp", $confirmation) !== strlen($confirmation)
                || !rename("$storage/active.tmp", "$storage/active")) {
                throw new RuntimeException('Activation impossible.');
            }
        } finally {
            if (is_dir($stage)) {
                foreach (array_keys($candidate['files']) as $name) {
                    if (is_file("$stage/$name")) {
                        unlink("$stage/$name");
                    }
                }
                rmdir($stage);
            }
        }
    }
}
