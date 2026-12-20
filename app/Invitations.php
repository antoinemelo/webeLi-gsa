<?php
declare(strict_types=1);

trait Invitations
{
    public const ROLES = ['sharing' => 'Partage uniquement', 'viewer' => 'Visualisation', 'entry' => 'Saisie', 'admin' => 'Administration'];

    private function run(string $sql, array $args): PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($args);
        return $statement;
    }

    private function manager(int $admin, int $project): string
    {
        $name = $this->run("SELECT p.name FROM projects p JOIN project_users a ON a.project_id = p.id
            WHERE p.id = ? AND a.user_id = ? AND a.role IN ('owner','admin') AND p.archived = 0",
            [$project, $admin])->fetchColumn();
        if ($name === false) {
            throw new DomainException('Administration du projet requise.');
        }
        return $name;
    }

    public function accessList(int $admin, int $project): array
    {
        $this->manager($admin, $project);
        return $this->run("SELECT u.id, u.email, p.name, a.role FROM project_members a
            JOIN users u ON u.id = a.user_id LEFT JOIN profiles p ON p.user_id = u.id
            WHERE a.project_id = ? ORDER BY a.role = 'owner' DESC, u.email", [$project])->fetchAll();
    }

    public function revoke(int $admin, int $project, int $user): void
    {
        $this->manager($admin, $project);
        if ($user === $admin || !$this->run('DELETE FROM project_access WHERE project_id = ? AND user_id = ?',
            [$project, $user])->rowCount()) {
            throw new DomainException('Accès introuvable.');
        }
    }

    public function changeRole(int $admin, int $project, int $user, string $role): void
    {
        if ($admin === $user || !isset(self::ROLES[$role]) || !$this->run("UPDATE project_access SET role = ?
            WHERE project_id = ? AND user_id = ? AND EXISTS (
                SELECT 1 FROM project_users a JOIN projects p ON p.id = a.project_id
                WHERE p.id = ? AND a.user_id = ? AND a.role IN ('admin', 'owner') AND p.archived = 0
            )", [$role, $project, $user, $project, $admin])->rowCount()) {
            throw new DomainException('Modification de rôle indisponible.');
        }
    }

    public function invite(int $admin, int $project, string $email, string $role, bool $newOnly = false): void
    {
        $email = trim($email);
        if (!isset(self::ROLES[$role]) || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || strlen($email) > 254 || preg_match('/[\r\n,]/', $email)) {
            throw new DomainException('Vérifiez le rôle et l’adresse courriel.');
        }
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $name = $this->manager($admin, $project);
            $this->run("INSERT INTO users(email, password_hash) VALUES (?, '') ON CONFLICT(email) DO NOTHING", [$email]);
            $user = $this->guest($email);
            if (!$user || $user['id'] === $admin) {
                throw new DomainException('Ce compte ne peut pas être invité.');
            }
            if ($newOnly && $this->run('SELECT 1 FROM project_members WHERE project_id=? AND user_id=?',
                [$project, $user['id']])->fetchColumn()) {
                throw new DomainException('Cette personne a déjà accès au projet. Si elle a été retirée du partage, choisissez « Réintégrer » dans la liste des personnes.');
            }
            $this->run('INSERT INTO project_access(project_id,user_id,role) VALUES (?,?,?)
                ON CONFLICT(project_id,user_id) DO UPDATE SET role = excluded.role', [$project, $user['id'], $role]);
            $this->run("UPDATE share_members SET sharing_state='account' WHERE project_id=? AND user_id=?", [$project, $user['id']]);
            $invitation = "Invitation au projet « " . $name . " ».\n";
            if ($role === 'sharing') {
                $invitation .= "Accès au partage des frais uniquement. Ajoutez vos dépenses et consultez la répartition et le décompte final.\n";
            } else {
                $invitation .= "Accès au partage des frais et à la gestion du projet · " . self::ROLES[$role] . ".\n";
            }
            if ($this->account($user['id'])['mode'] === 'password') {
                $this->deliver($user, $invitation . "Connectez-vous avec votre mot de passe habituel.\n", true);
            } else {
                $this->issue($user, $invitation);
            }
            $this->db->exec('COMMIT');
        } catch (Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    private function guest(string $email): ?array
    {
        return $this->run('SELECT id, email, password_hash FROM users WHERE site_admin = 0 AND email = ?',
            [trim($email)])->fetch() ?: null;
    }

    public static function localMailbox(): bool
    {
        return getenv('MSA_DEV') === '1' && (getenv('MSA_MAIL_TEST') === '1'
            || !is_executable(explode(' ', trim((string) ini_get('sendmail_path')))[0]));
    }

    private function issue(array $user, string $invitation = ''): void
    {
        $now = time();
        $previous = $this->run('SELECT * FROM access_codes WHERE user_id = ?', [$user['id']])->fetch();
        $recent = $previous && $previous['started'] > $now - 900;
        if ($recent && ($previous['sent'] > $now - 60 || $previous['requests'] >= 4 || $previous['failures'] >= 5)) {
            throw new DomainException('Envoi limité. Réessayez plus tard.');
        }
        $code = sprintf('%04d', random_int(0, 9999));
        $this->run('INSERT OR REPLACE INTO access_codes(user_id, hash, sent, started, requests, failures)
            VALUES (?,?,?,?,?,?)', [$user['id'], password_hash($code, PASSWORD_DEFAULT), $now,
            $recent ? $previous['started'] : $now, $recent ? $previous['requests'] + 1 : 1, $recent ? $previous['failures'] : 0]);
        $url = getenv('MSA_PUBLIC_URL') ?: (getenv('MSA_DEV') === '1'
            ? 'http://127.0.0.1:' . (int) ($_SERVER['SERVER_PORT'] ?? 8091) . '/' : '');
        $body = $invitation . "Votre code GSA est " . $code . ". Il est valable 5 minutes, une seule fois.\n"
            . "Choisissez la connexion par code.\n" . ($url ? $url . "?page=code\n" : '')
            . "Ne communiquez ce code à personne.";
        $this->deliver($user, $body, $invitation !== '');
    }

    private function deliver(array $user, string $body, bool $invitation): void
    {
        if (self::localMailbox()) {
            $dir = $this->storage . '/mail-test';
            if (!is_dir($dir)) {
                mkdir($dir, 0700);
            }
            if (file_put_contents($dir . '/' . $user['id'] . '.txt', $user['email'] . "\n" . $body, LOCK_EX) !== false) {
                return;
            }
        } else {
            $from = getenv('MSA_MAIL_FROM') ?: 'no-reply@localhost.localdomain';
            if (filter_var($from, FILTER_VALIDATE_EMAIL) && function_exists('mail')
                && mail($user['email'], $invitation ? 'Invitation GSA' : 'Code GSA', $body,
                    ['From' => 'GSA <' . $from . '>', 'MIME-Version' => '1.0',
                        'Content-Type' => 'text/plain; charset=UTF-8', 'Content-Transfer-Encoding' => '8bit'])) {
                return;
            }
            error_log('GSA: échec de l’envoi du courriel. Vérifiez MSA_MAIL_FROM et le service de messagerie.');
        }
        throw new DomainException('Envoi impossible. Vérifiez la configuration du courrier.');
    }

    public function requestCode(string $email, string $client): void
    {
        $now = time();
        $key = 'mail:' . $client;
        if ((int) $this->run('SELECT attempts FROM limits WHERE client = ? AND expires > ?', [$key, $now])->fetchColumn() >= 8) {
            return;
        }
        $this->run('INSERT INTO limits VALUES (?,1,?) ON CONFLICT(client) DO UPDATE SET
            attempts = CASE WHEN expires > ? THEN attempts + 1 ELSE 1 END, expires = excluded.expires', [$key, $now + 300, $now]);
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $user = $this->loginAccount($email);
            if ($user && $user['mode'] !== 'password') {
                $this->issue($user);
            }
            $this->db->exec('COMMIT');
        } catch (Throwable $e) {
            $this->db->exec('ROLLBACK');
            if (!$e instanceof DomainException) {
                throw $e;
            }
        }
    }

    public function verifyCode(string $identifier, string $code): int
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $user = $this->loginAccount($identifier);
            $row = $user && $user['mode'] !== 'password' ? $this->run("SELECT * FROM access_codes
                WHERE user_id = ? AND sent > ? AND failures < 5 AND hash <> ''", [$user['id'], time() - 300])->fetch() : null;
            $valid = $row && preg_match('/^[0-9]{4}$/D', $code) && password_verify($code, $row['hash']);
            if ($valid) {
                $this->run("UPDATE access_codes SET hash = '' WHERE user_id = ?", [$user['id']]);
            } elseif ($row) {
                $this->run('UPDATE access_codes SET failures = failures + 1 WHERE user_id = ?', [$user['id']]);
            }
            $this->db->exec('COMMIT');
        } catch (Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
        if (!$valid) {
            throw new DomainException('Code incorrect ou expiré.');
        }
        return $user['id'];
    }
}
