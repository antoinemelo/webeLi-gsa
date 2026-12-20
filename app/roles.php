<?php
declare(strict_types=1);
require __DIR__ . '/listing.php';

$url = '?page=roles';
$fields = static function (string $action, int $id) use ($search, $listing): void {
    actionField($action); ?>
    <input type="hidden" name="guest" value="<?= $id ?>">
    <input type="hidden" name="q" value="<?= h($search) ?>">
    <input type="hidden" name="result_page" value="<?= $listing['page'] ?>">
<?php }; ?>
<main class="workspace role-directory">
    <a class="back" href="?page=projects">‹ Mes activités</a>
    <h1>Utilisateurs et rôles</h1>
    <p class="muted">Chaque compte a un rôle sur le site et des droits propres à chaque projet.</p>
    <?php if ($error): ?><p role="alert"><?= h($error) ?></p><?php endif; ?>
    <?php if ($notice): ?><p role="status"><?= h($notice) ?></p><?php endif; ?>
    <?php searchControls($url, 'utilisateur', $search, $size, (bool) $listing['rows']); ?>
    <?php foreach ($listing['rows'] as $person):
        $isAdmin = $person['site_admin'];
        $id = $person['id'];
    ?>
        <section class="account-roles" aria-labelledby="account-<?= $id ?>">
            <div class="account-heading">
                <div>
                    <h2 id="account-<?= $id ?>"><?= h($person['name']) ?></h2>
                    <?php if ($person['name'] !== $person['email']): ?><small><?= h($person['email']) ?></small><?php endif; ?>
                </div>
                <span class="badge"><?= $isAdmin ? 'Superadmin' : 'Utilisateur' ?></span>
            </div>
            <?php foreach ($person['projects'] as $membership): ?>
                <div class="member-role">
                    <div class="role-project">
                        <i class="project-glyph" aria-hidden="true">&#<?= ProjectIcons::glyph($membership) ?>;</i>
                        <div><?= h($membership['name']) ?>
                            <?php if ($membership['archived']): ?><small>Archivé</small><?php endif; ?>
                            <?php if (!$membership['sharing']): ?><small>Sans accès au partage</small><?php endif; ?>
                        </div>
                    </div>
                    <?php if ($membership['archived'] || $membership['role'] === 'owner'): ?>
                        <span class="muted"><?= Accounts::PROJECT_ROLES[$membership['role']] ?></span>
                    <?php else: ?>
                        <form method="post" class="role-choice">
                            <?php $fields('change-role', $id); ?>
                            <input type="hidden" name="project" value="<?= $membership['id'] ?>">
                            <input type="hidden" name="previous" value="<?= $membership['role'] ?>">
                            <select name="role" aria-label="Rôle de <?= h($person['email']) ?> dans <?= h($membership['name']) ?>">
                                <?php foreach (Accounts::ROLES as $value => $label): ?>
                                    <option value="<?= $value ?>" <?= $membership['role'] === $value ? 'selected' : '' ?>><?= $label ?></option>
                                <?php endforeach; ?>
                            </select>
                            <button class="text">Appliquer</button>
                        </form>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            <?php if (!$person['projects']): ?><small>Aucun accès à un projet</small><?php endif; ?>
            <details class="site-role" name="site-role">
                <summary><?php appIcon('shield-check'); ?><?= $isAdmin ? 'Retirer le rôle de superadmin' : 'Nommer superadmin' ?></summary>
                <form method="post">
                    <?php $fields($isAdmin ? 'remove-superadmin' : 'grant-superadmin', $id); ?>
                    <p><strong><?= h($person['email']) ?></strong>
                    <?= $isAdmin ? 'ne pourra plus administrer le site, gérer les rôles de tous les projets ni installer les mises à jour.'
                        : 'pourra nommer et retirer des superadmins, gérer les rôles de tous les projets, créer ou importer des projets et installer les mises à jour.' ?></p>
                    <small>Les droits propres à chaque projet sont conservés. La personne devra se reconnecter.</small>
                    <button><?= $isAdmin ? 'Confirmer le retrait' : 'Confirmer la nomination' ?></button>
                </form>
            </details>
        </section>
    <?php endforeach; ?>
    <?php pageControls($url, $search, $size, $listing['page'], $listing['more']); ?>
</main>
