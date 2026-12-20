<?php
declare(strict_types=1);

require_once __DIR__ . '/Invitations.php';

final class Accounts
{
    use Invitations;
    public const MIN_PASSWORD_LENGTH = 8;
    public const MODES = ['both' => 'Mot de passe ou code', 'code' => 'Code uniquement', 'password' => 'Mot de passe uniquement'];
    private PDO $db;

    public function __construct(private readonly string $storage)
    {
        $this->db = new PDO('sqlite:' . $storage . '/msa.sqlite', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->db->exec('PRAGMA busy_timeout = 5000');
        $this->db->exec('PRAGMA foreign_keys = ON');
        $this->db->exec("CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY,
            email TEXT NOT NULL UNIQUE COLLATE NOCASE,
            password_hash TEXT NOT NULL,
            site_admin INTEGER NOT NULL DEFAULT 0 CHECK (site_admin IN (0, 1))
        )");
        $this->db->exec('CREATE TABLE IF NOT EXISTS limits (
            client TEXT PRIMARY KEY, attempts INTEGER NOT NULL, expires INTEGER NOT NULL
        )');
        $this->db->exec('CREATE TABLE IF NOT EXISTS access_codes (
            user_id INTEGER PRIMARY KEY REFERENCES users(id), hash TEXT NOT NULL,
            sent INTEGER NOT NULL, started INTEGER NOT NULL, requests INTEGER NOT NULL, failures INTEGER NOT NULL
        )');
        $profiles = 'CREATE TABLE IF NOT EXISTS profiles (
            user_id INTEGER PRIMARY KEY REFERENCES users(id),
            name TEXT NOT NULL,
            username TEXT UNIQUE COLLATE NOCASE
        )';
        $this->db->exec($profiles);
        // Un nom affiché ne doit pas imposer la création d’un identifiant de connexion.
        $needsMigration = "SELECT 1 FROM pragma_table_info('profiles') WHERE name='username' AND \"notnull\"=1";
        if ($this->db->query($needsMigration)->fetchColumn()) {
            $this->db->exec('BEGIN IMMEDIATE');
            try {
                if ($this->db->query($needsMigration)->fetchColumn()) {
                    $this->db->exec("CREATE TEMP TABLE saved_profiles AS SELECT user_id,name,username FROM profiles;
                        DROP TABLE profiles;
                        $profiles;
                        INSERT INTO profiles(user_id,name,username) SELECT user_id,name,username FROM saved_profiles;
                        DROP TABLE saved_profiles");
                }
                $this->db->exec('COMMIT');
            } catch (Throwable $e) {
                $this->db->exec('ROLLBACK');
                throw $e;
            }
        }
        $this->db->exec("CREATE TABLE IF NOT EXISTS login_preferences (
            user_id INTEGER PRIMARY KEY REFERENCES users(id),
            mode TEXT NOT NULL CHECK (mode IN ('both','code','password')),
            revision INTEGER NOT NULL DEFAULT 1
        )");
    }

    private function account(int|string $key): ?array
    {
        $where = is_int($key) ? 'u.id = ?' : (str_contains($key, '@') ? 'u.email = ?' : 'p.username = ?');
        $user = $this->run("SELECT u.id, u.email, u.password_hash, u.site_admin, p.name, p.username,
                l.mode, COALESCE(l.revision, 0) AS revision
            FROM users u LEFT JOIN profiles p ON p.user_id = u.id
            LEFT JOIN login_preferences l ON l.user_id = u.id WHERE $where", [$key])->fetch();
        if (!$user) {
            return null;
        }
        if ($user['mode'] === null) {
            // Keep the existing site administrator password-only outside the local test mailbox.
            $local = self::localMailbox() && (PHP_SAPI === 'cli' || (PHP_SAPI === 'cli-server'
                && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)));
            $user['mode'] = $user['site_admin'] && !$local ? 'password' : ($user['password_hash'] === '' ? 'code' : 'both');
        }
        return $user;
    }

    private function loginAccount(string $identifier): ?array
    {
        $user = $this->account(trim($identifier));
        // L’administrateur réservé avant activation n’a ni mot de passe ni profil de connexion.
        if (!$user || ($user['site_admin'] && $user['password_hash'] === '' && !$user['revision'])) {
            return null;
        }
        if (!$user['site_admin'] && !$this->run('SELECT 1 FROM project_members WHERE user_id = ?', [$user['id']])->fetchColumn()) {
            return null;
        }
        return $user;
    }

    public function profile(int $id): ?array
    {
        $user = $this->account($id);
        if (!$user) {
            return null;
        }
        $user['has_password'] = $user['password_hash'] !== '';
        unset($user['password_hash']);
        return $user;
    }

    private static function validateNewPassword(string $password): void
    {
        $min = self::MIN_PASSWORD_LENGTH;
        if (strlen($password) > 72 || mb_strlen($password, 'UTF-8') < $min) {
            throw new DomainException("Utilisez au moins $min caractères et au maximum 72 octets.");
        }
        if (!mb_check_encoding($password, 'UTF-8') || str_contains($password, "\0")) {
            throw new DomainException('Le mot de passe contient un caractère invalide.');
        }
    }

    public function saveProfile(int $id, int $revision, string $username, string $mode, string $password, string $confirm,
        ?string $name = null): void
    {
        $username = trim($username);
        if ($name !== null) {
            $name = trim($name);
            if (!mb_check_encoding($name, 'UTF-8') || mb_strlen($name) > 100 || preg_match('/[[:cntrl:]]/u', $name)) {
                throw new DomainException('Indiquez un nom de 100 caractères maximum sur une seule ligne.');
            }
        }
        if ($username !== '' && !preg_match('/\A[a-zA-Z0-9_.-]{1,64}\z/', $username)) {
            throw new DomainException('Le nom d’utilisateur accepte les lettres sans accent, les chiffres, le point, le tiret et le tiret bas.');
        }
        if (!isset(self::MODES[$mode])) {
            throw new DomainException('Choisissez un mode de connexion.');
        }
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $user = $this->account($id);
            if (!$user || $user['revision'] !== $revision) {
                throw new DomainException('Votre profil a changé. Reconnectez-vous.');
            }
            if ($username === '' && $user['username'] !== null) {
                throw new DomainException('Indiquez un nom d’utilisateur.');
            }
            if ($username !== '' && $this->run('SELECT 1 FROM profiles WHERE username = ? AND user_id <> ?',
                [$username, $id])->fetchColumn()) {
                throw new DomainException('Ce nom d’utilisateur est déjà utilisé.');
            }
            if ($mode !== 'code' && $password === '' && ($user['password_hash'] === '' || $user['mode'] === 'code')) {
                throw new DomainException('Définissez un mot de passe pour activer cette connexion.');
            }
            if ($password !== '' || $confirm !== '') {
                if ($mode === 'code' || $password !== $confirm) {
                    throw new DomainException('Vérifiez le mode de connexion et la confirmation du mot de passe.');
                }
                self::validateNewPassword($password);
                if (!preg_match('/\p{Lu}/u', $password) || !preg_match('/[\p{P}\p{S}]/u', $password)) {
                    throw new DomainException('Utilisez au moins une majuscule et un caractère spécial.');
                }
                $this->run('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $id]);
            }
            $name ??= $user['name'] ?? '';
            if ($username !== '' || $name !== '') {
                $this->run('INSERT INTO profiles(user_id, name, username) VALUES (?, ?, ?)
                    ON CONFLICT(user_id) DO UPDATE SET name = excluded.name, username = excluded.username',
                    [$id, $name !== '' ? $name : $username, $username !== '' ? $username : null]);
            } elseif ($user['name'] !== null) {
                $this->run('DELETE FROM profiles WHERE user_id = ? AND username IS NULL', [$id]);
            }
            $this->run('INSERT INTO login_preferences(user_id, mode) VALUES (?, ?)
                ON CONFLICT(user_id) DO UPDATE SET mode = excluded.mode, revision = revision + 1', [$id, $mode]);
            $this->run("UPDATE access_codes SET hash = '' WHERE user_id = ?", [$id]);
            $this->db->exec('COMMIT');
        } catch (Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    public function needsSetup(): bool
    {
        return !$this->db->query("SELECT 1 FROM users WHERE password_hash <> '' LIMIT 1")->fetchColumn();
    }

    public function siteAdmin(int $id): ?string
    {
        $query = $this->db->prepare("SELECT email FROM users WHERE id = ? AND site_admin = 1
            AND (password_hash <> '' OR EXISTS (SELECT 1 FROM login_preferences WHERE user_id = users.id))");
        $query->execute([$id]);
        return $query->fetchColumn() ?: null;
    }

    public function changeSiteAdmin(int $admin, int $user, bool $grant): void
    {
        // Sérialiser le contrôle et la modification, y compris si deux superadmins se retirent mutuellement le rôle.
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            if ($admin === $user || !$this->siteAdmin($admin)) {
                throw new DomainException('Seul un autre superadmin peut modifier ce rôle.');
            }
            $target = $this->account($user);
            if (!$target || (bool) $target['site_admin'] === $grant) {
                throw new DomainException('Le compte ou son rôle a changé. Rechargez la liste.');
            }
            // Conserver le mode choisi, y compris pour un invité qui se connecte uniquement par code.
            // Un changement de privilèges impose une nouvelle connexion à la personne concernée.
            $this->run('INSERT INTO login_preferences(user_id,mode) VALUES (?,?)
                ON CONFLICT(user_id) DO UPDATE SET revision = revision + 1', [$user, $target['mode']]);
            $this->run("UPDATE access_codes SET hash = '', sent = 0 WHERE user_id = ?", [$user]);
            $this->run('UPDATE users SET site_admin = ? WHERE id = ?', [(int) $grant, $user]);
            $this->db->exec('COMMIT');
        } catch (Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    public function authenticate(string $email, string $password, string $code, string $client): int
    {
        $now = time();
        $this->db->prepare('DELETE FROM limits WHERE expires <= ?')->execute([$now]);
        $check = $this->db->prepare('SELECT attempts FROM limits WHERE client = ?');
        $check->execute([$client]);
        if ((int) $check->fetchColumn() >= 8) {
            throw new DomainException('Trop de tentatives. Réessayez dans cinq minutes.');
        }

        $email = trim($email);
        $first = $this->needsSetup();
        if ($first) {
            $file = $this->storage . '/activation';
            $expected = is_file($file) ? trim((string) file_get_contents($file)) : '';
            if ($expected !== '' && hash_equals($expected, trim($code))) {
                self::validateNewPassword($password);
                $hash = password_hash($password, PASSWORD_DEFAULT);
                $owner = $this->db->query('SELECT id FROM users LIMIT 1')->fetchColumn();
                if ($owner !== false) {
                    // Imported projects reserve the first administrator without a password.
                    $create = $this->db->prepare("UPDATE users SET password_hash = ?
                        WHERE id = ? AND password_hash = '' AND site_admin = 1
                        AND (email = ? OR id IN (SELECT user_id FROM profiles WHERE username = ?))");
                    $create->execute([$hash, $owner, $email, $email]);
                } else {
                    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
                        throw new DomainException('Vérifiez votre adresse courriel.');
                    }
                    $create = $this->db->prepare('INSERT INTO users(email, password_hash, site_admin)
                        SELECT ?, ?, 1 WHERE NOT EXISTS (SELECT 1 FROM users)');
                    $create->execute([$email, $hash]);
                    $owner = $this->db->lastInsertId();
                }
                if ($create->rowCount() === 1) {
                    unlink($file);
                    $this->db->prepare('DELETE FROM limits WHERE client = ?')->execute([$client]);
                    return (int) $owner;
                }
            }
        } else {
            $user = $this->loginAccount($email);
            if ($user && $user['mode'] !== 'code' && strlen($password) <= 72 && password_verify($password, $user['password_hash'])) {
                $this->db->prepare('DELETE FROM limits WHERE client = ?')->execute([$client]);
                return (int) $user['id'];
            }
        }
        $this->db->prepare('INSERT INTO limits VALUES (?, 1, ?)
            ON CONFLICT(client) DO UPDATE SET attempts = attempts + 1')->execute([$client, $now + 300]);
        throw new DomainException($first ? 'Code d’activation ou identifiant invalide.' : 'Identifiant ou mot de passe incorrect.');
    }

    public function rates(): Rates
    {
        return new Rates($this->db);
    }

    public function projects(int $userId): Projects
    {
        return new Projects($this->db, $userId);
    }

    public function importProject(array $data): int
    {
        if (PHP_SAPI !== 'cli') {
            throw new LogicException('Import local uniquement.');
        }
        $admin = $data['admin'];
        if (!filter_var($admin['email'], FILTER_VALIDATE_EMAIL)
            || !preg_match('/\A[a-zA-Z0-9_.-]+\z/', $admin['username']) || !trim($admin['name'])) {
            throw new DomainException('Identité administrateur invalide.');
        }
        $this->db->beginTransaction();
        try {
            $this->db->prepare("INSERT INTO users(email, password_hash, site_admin)
                SELECT ?, '', 1 WHERE NOT EXISTS (SELECT 1 FROM users)")->execute([$admin['email']]);
            $select = $this->db->prepare('SELECT id FROM users WHERE email = ? AND site_admin = 1');
            $select->execute([$admin['email']]);
            $id = (int) $select->fetchColumn();
            $select->closeCursor();
            if (!$id) {
                throw new DomainException('L’administrateur du site ne correspond pas.');
            }
            $this->db->prepare('INSERT INTO profiles(user_id, name, username) VALUES (?, ?, ?)
                ON CONFLICT(user_id) DO NOTHING')->execute([$id, $admin['name'], $admin['username']]);
            $project = $this->projects($id)->create($data);
            $this->db->commit();
            return $project;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function backup(string $target): void
    {
        $this->db->exec('VACUUM INTO ' . $this->db->quote($target));
        $copy = new PDO('sqlite:' . $target);
        if ($copy->query('PRAGMA integrity_check')->fetchColumn() !== 'ok') {
            throw new RuntimeException('Sauvegarde SQLite invalide.');
        }
    }
}
