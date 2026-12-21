<?php
declare(strict_types=1);

function dayLabel(string $date): string
{
    return implode('.', array_reverse(explode('-', $date)));
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function rememberLogin(): void
{
    $checked = $_POST ? input('remember') === '1' : !empty($_SESSION['remember_code']);
    ?>
    <label class="deposit remember"><input type="checkbox" name="remember" value="1" <?= $checked ? 'checked' : '' ?>>Rester connecté pendant 7 jours</label>
    <?php
}

function countLabel(int $count, string $singular): string
{
    return $count . ' ' . mb_strtolower($singular) . ($count > 1 ? 's' : '');
}

function appIcon(string $name): void
{
    $symbol = ProjectIcons::catalog()[$name][0];
    echo '<i class="app-icon" aria-hidden="true" data-symbol="&#', $symbol, ';"></i>';
}

function actionField(string $action): void
{
    echo '<input type="hidden" name="csrf" value="', h($_SESSION['csrf']), '">';
    echo '<input type="hidden" name="action" value="', h($action), '">';
}

$minPasswordLength = Accounts::MIN_PASSWORD_LENGTH;
$title = $group['name'] ?? $project['name'] ?? (!$email ? ($setup ? 'Créer mon accès' : 'Connexion') : match ($page) {
    'profile' => 'Mon profil', 'projects' => 'Mes activités', 'new-project' => 'Nouveau projet',
    'roles' => 'Utilisateurs et rôles', default => 'Mises à jour',
});
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
    <meta name="theme-color" content="#007C80">
    <meta name="apple-mobile-web-app-title" content="GSA">
    <meta name="mobile-web-app-capable" content="yes">
    <title><?= h($title) ?> · GSA</title>
    <link rel="manifest" href="?asset=manifest&amp;v=<?= APP_VERSION ?>">
    <link rel="icon" type="image/svg+xml" href="?asset=favicon&amp;v=<?= APP_VERSION ?>">
    <link rel="apple-touch-icon" sizes="180x180" href="?asset=icon-180&amp;v=<?= APP_VERSION ?>">
    <link rel="stylesheet" href="?asset=style&amp;v=<?= APP_VERSION ?>">
</head>
<?php
$currentProject = ($project || isset($group)) ? $catalogue[$projectId] : null;
$profileProject = $page === 'profile' ? ($catalogue[$projectId] ?? null) : null;
$limitedAccess = ($currentProject['role'] ?? '') === 'sharing';
$withNav = $currentProject && !$limitedAccess;
?>
<body<?= !$email ? ' class="sign-in"' : ($withNav ? ' class="with-nav"' : '') ?>>
<?php if ($email): ?>
    <?php require __DIR__ . '/navigation.php'; ?>
<?php else: ?>
    <header>
        <a class="brand" href="./">
            <picture>
                <source media="(max-height: 740px) and (prefers-color-scheme: dark)" srcset="?asset=gsa-compact-fond-fonce&amp;v=<?= APP_VERSION ?>">
                <source media="(max-height: 740px)" srcset="?asset=gsa-compact&amp;v=<?= APP_VERSION ?>">
                <source media="(prefers-color-scheme: dark)" srcset="?asset=gsa-complet-fond-fonce&amp;v=<?= APP_VERSION ?>">
                <img src="?asset=gsa-complet&amp;v=<?= APP_VERSION ?>" alt="GSA · Gérer ses activités" width="949" height="634">
            </picture>
        </a>
    </header>
<?php endif; ?>
<?php if ($siteAdmin && $page === 'roles'): ?>
    <?php require __DIR__ . '/roles.php'; ?>
<?php elseif ($email && in_array($page, ['projects', 'new-project'], true)): ?>
    <main class="workspace catalogue">
        <?php require __DIR__ . '/catalogue.php'; ?>
    </main>
<?php elseif ($email && $page === 'profile'): ?>
    <?php
    $mode = $error ? input('mode') : $profile['mode'];
    ?>
    <main class="workspace">
        <div class="entry">
            <?php if (!$profileProject): ?><a class="back" href="?page=projects">‹ Mes activités</a><?php endif; ?>
            <div class="profile-heading">
                <h1>Mon profil</h1>
                <form method="post">
                    <?php actionField('logout'); ?>
                    <button class="text" type="submit"><?php appIcon('sign-out'); ?>Se déconnecter</button>
                </form>
            </div>
            <p class="caption"><?= h($email) ?><?= $siteAdmin ? ' · Superadmin' : '' ?></p>
            <?php if ($notice): ?><p role="status"><?= h($notice) ?></p><?php endif; ?>
            <?php if ($error): ?><p role="alert"><?= h($error) ?></p><?php endif; ?>
            <form class="stack profile-form" method="post">
                <?php actionField('profile'); ?>
                <div>
                    <input name="name" autocomplete="name" maxlength="100" placeholder="Prénom et nom"
                        aria-label="Prénom et nom" aria-describedby="name-help"
                        value="<?= h($error ? input('name') : ($profile['name'] ?? '')) ?>">
                    <small id="name-help">Apparaît dans vos partages de frais.</small>
                </div>
                <label>Pseudonyme
                    <input name="username" autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="64"
                        value="<?= h($error ? input('username') : ($profile['username'] ?? '')) ?>" <?= $profile['username'] ? 'required' : 'placeholder="Facultatif"' ?>>
                    <small>Nom d'utilisateur utilisé lors de la connexion.</small>
                </label>
                <label>Mode de connexion
                    <select name="mode">
                        <?php foreach (Accounts::MODES as $key => $label): ?>
                            <option value="<?= $key ?>" <?= $mode === $key ? 'selected' : '' ?>><?= $label ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <small class="code-help"><?= Accounts::localMailbox() ? 'En test, les codes restent sur cet ordinateur dans le dossier privé storage/mail-test/.' : 'Le code à 4 chiffres envoyé par courriel.' ?></small>
                <fieldset class="stack profile-password">
                    <label>Nouveau mot de passe
                        <input type="password" name="password" autocomplete="new-password" minlength="<?= $minPasswordLength ?>" maxlength="72">
                        <small><?= $minPasswordLength ?> caractères, dont une majuscule et un caractère spécial.</small>
                    </label>
                    <label>Confirmer le mot de passe
                        <input type="password" name="confirm_password" autocomplete="new-password" maxlength="72">
                    </label>
                    <?php if ($passwordUnconfirmed): ?>
                        <small>Pour désactiver la connexion par code, définissez d’abord un mot de passe.</small>
                    <?php elseif ($profile['has_password'] && $profile['mode'] !== 'code'): ?>
                        <small>Si aucun mot de passe n'est précisé, l'actuel est conservé.</small>
                    <?php endif; ?>
                </fieldset>
                <button type="submit">Enregistrer mon profil</button>
            </form>
        </div>
    </main>
<?php elseif ($email && $page === 'sharing'): ?>
    <main class="workspace group">
        <?php require __DIR__ . '/sharing-view.php'; ?>
    </main>
<?php elseif ($project): ?>
    <main class="workspace">
        <?php require __DIR__ . ($page === 'documents' && !isset($_GET['report']) ? '/reports-view.php' : '/project.php'); ?>
    </main>
<?php else: ?>
<main class="<?= $email ? 'admin' : 'login' ?>">
    <?php if ($email): ?><a class="back" href="?page=projects">‹ Mes activités</a><?php endif; ?>
    <h1><?= h($title) ?></h1>
    <?php if ($error): ?><p role="alert"><?= h($error) ?></p><?php endif; ?>
    <?php if ($codeLogin): ?>
        <?php if ($notice): ?><p role="status"><?= h($notice) ?></p><?php endif; ?>
        <form method="post" class="stack code-login">
            <?php actionField('verify-code'); ?>
            <label>Adresse courriel ou identifiant
                <input name="email" autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="254"
                    value="<?= h(input('email') ?: ($_SESSION['code_address'] ?? '')) ?>" required>
            </label>
            <label>Code à 4 chiffres
                <input name="code" autocomplete="one-time-code" inputmode="numeric" pattern="[0-9]{4}" maxlength="4" required>
            </label>
            <?php rememberLogin(); ?>
            <button type="submit">Valider le code</button>
            <button class="text" type="submit" name="request_code" value="1" formnovalidate><?= Accounts::localMailbox() ? 'Demander un code local' : 'Envoyer le code par courriel' ?></button>
        </form>
        <?php if (Accounts::localMailbox() && !$notice): ?><small>Essai local · Les codes restent dans le dossier privé storage/mail-test/ sur cet ordinateur.</small><?php endif; ?>
        <a class="back" href="./">Connexion par mot de passe</a>
    <?php elseif (!$email): ?>
        <?php if ($setup) $progressMessage = 'Configuration de GSA en cours…'; ?>
        <form method="post" class="stack">
            <?php actionField('login'); ?>
            <?php if ($setup): ?>
                <label>Code d’activation
                    <small>Affiché au démarrage du serveur.</small>
                    <input name="code" autocomplete="one-time-code" autocapitalize="none" spellcheck="false" required>
                </label>
            <?php endif; ?>
            <label>Adresse courriel ou identifiant
                <input name="email" value="<?= h(input('email')) ?>" autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="254" required>
            </label>
            <div>
                <label for="login-password">Mot de passe</label>
                <?php if ($setup): ?><small><?= $minPasswordLength ?> caractères minimum.</small><?php endif; ?>
                <div class="password-entry">
                    <input type="password" id="login-password" name="password" autocomplete="<?= $setup ? 'new-password' : 'current-password' ?>"
                           autocapitalize="none" autocorrect="off" spellcheck="false"
                           <?= $setup ? 'minlength="' . $minPasswordLength . '"' : '' ?> maxlength="72" required>
                    <button type="button" aria-controls="login-password" hidden>
                        <span class="visually-hidden">Afficher le mot de passe</span>
                        <?php appIcon('eye'); appIcon('eye-slash'); ?>
                    </button>
                </div>
            </div>
            <?php rememberLogin(); ?>
            <button type="submit"><?= $setup ? 'Créer mon compte administrateur' : 'Se connecter' ?></button>
        </form>
        <script src="?asset=login-js&amp;v=<?= APP_VERSION ?>" defer></script>
        <?php if (!$setup): ?><a class="back" href="?page=code"><?= Accounts::localMailbox() ? 'Connexion par code local' : 'Code par courriel' ?></a><?php endif; ?>
    <?php else: ?>
        <div class="version">
            <span>Version installée</span>
            <strong><?= h(Updates::versionLabel($version)) ?></strong>
            <?php if ($local): ?><span class="badge">Test local</span><?php endif; ?>
        </div>
        <?php if ($notice): ?><p role="status"><?= h($notice) ?></p><?php endif; ?>
        <?php if ($candidate && !$local): ?>
            <?php $progressMessage = 'Installation en cours…'; ?>
            <form method="post" class="stack">
                <?php actionField('install'); ?>
                <input type="hidden" name="id" value="<?= h($candidate['id']) ?>">
                <span>Une sauvegarde sera créée avant l’installation.</span>
                <button type="submit">Installer la version <?= h(Updates::versionLabel($candidate['version'])) ?></button>
                <a class="text" href="?page=projects">Plus tard</a>
            </form>
        <?php else: ?>
            <?php $progressMessage = 'Vérification des mises à jour…'; ?>
            <form method="post">
                <?php actionField('check'); ?>
                <button type="submit">Vérifier les mises à jour</button>
            </form>
            <?php if ($local): ?><small>En test, la vérification laisse vos fichiers intacts.</small><?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
    <?php if (isset($progressMessage)): ?>
        <div class="install-progress" hidden>
            <strong role="status"><?= h($progressMessage) ?></strong>
            <span role="timer" aria-label="Temps écoulé">00:00</span>
            <?php if ($email && $candidate && !$local): ?>
                <p>GSA <?= h(Updates::versionLabel($candidate['version'])) ?> · Gardez cette page ouverte jusqu’à la fin de l’installation.</p>
            <?php endif; ?>
        </div>
        <script src="?asset=installation-js&amp;v=<?= APP_VERSION ?>" defer></script>
    <?php endif; ?>
</main>
<?php endif; ?>
<?php if ($project && in_array($page, ['provider','invoice','quote','claim','settlement','receive','spend','budget-flow','budget-item'], true)): ?>
    <script src="?asset=calendar-js&amp;v=<?= APP_VERSION ?>" defer></script>
<?php endif; ?>
</body>
</html>
