<?php
declare(strict_types=1);

$creating = $page === 'new-project';
$form = $project ?? [
    'name' => '', 'base_currency' => 'CHF', 'currencies' => ['CHF', 'EUR'],
    'debtors' => 'participants', 'creditors' => 'providers', 'locked' => false,
    'fiscal_start' => substr($today, 0, 4) . '-01-01', 'fiscal_end' => substr($today, 0, 4) . '-12-31',
];
if (($error || !empty($rateRefreshed)) && in_array(input('action'), ['create-project','settings'], true)) {
    $form['name'] = input('name');
    $form['fiscal_start'] = input('fiscal_start');
    $form['fiscal_end'] = input('fiscal_end');
    $form['icon'] = input('icon');
    $form['debtors'] = input('debtors');
    $form['creditors'] = input('creditors');
    foreach (Projects::BILLING_FIELDS as $field => $max) {
        if (isset($_POST[$field])) $form[$field] = input($field);
    }
    if (!$form['locked']) {
        $form['base_currency'] = input('base');
    }
    $form['currencies'] = [$form['base_currency'], ...(array) ($_POST['codes'] ?? [])];
}
$currency = $form['base_currency'];
?>
<div class="entry">
    <h1><?= $creating ? 'Nouveau projet' : 'Configuration du projet' ?></h1>
    <?php if (!$creating):
        $access = $accounts->accessList($_SESSION['user'], $projectId);
        $roles = Accounts::PROJECT_ROLES;
    ?>
        <section class="access" aria-labelledby="access">
            <div class="balance-heading">
                <h2 id="access">Accès au projet</h2>
                <button type="button" class="text" aria-haspopup="dialog" aria-controls="invite">+ Inviter</button>
            </div>
            <ul>
                <?php foreach ($access as $guest): $self = $guest['id'] === $_SESSION['user']; ?>
                    <li class="row">
                        <div>
                            <?php if ($guest['name']): ?><strong><?= h($guest['name']) ?></strong> · <?php endif; ?>
                            <?= h($guest['email']) ?>
                            <?php if ($self || $guest['role'] === 'owner'): ?>
                                <small><?= $roles[$guest['role']] ?><?= $self ? ' · Vous' : '' ?></small>
                            <?php else: ?>
                                <form method="post" class="role-choice">
                                    <?php actionField('change-role'); ?>
                                    <input type="hidden" name="guest" value="<?= $guest['id'] ?>">
                                    <input type="hidden" name="previous" value="<?= $guest['role'] ?>">
                                    <select name="role" aria-label="Accès de <?= h($guest['email']) ?>">
                                        <?php foreach (Accounts::ROLES as $value => $label): ?>
                                            <option value="<?= $value ?>" <?= $guest['role'] === $value ? 'selected' : '' ?>><?= $label ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <button class="text">Appliquer</button>
                                </form>
                            <?php endif; ?>
                        </div>
                        <?php if (!$self && $guest['role'] !== 'owner'): ?>
                            <form method="post">
                                <?php actionField('revoke'); ?>
                                <button class="text" name="guest" value="<?= $guest['id'] ?>" aria-label="Retirer l’accès de <?= h($guest['email']) ?>">Retirer l’accès</button>
                            </form>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
        <dialog id="invite" aria-labelledby="invite-title">
            <h2 id="invite-title">Inviter une personne</h2>
            <p class="caption"><?= h($project['name']) ?></p>
            <?php if ($inviteError): ?><p role="alert"><?= h($error) ?></p><?php endif; ?>
            <form class="stack" method="post">
                <?php actionField('invite'); ?>
                <label>Adresse courriel<input type="email" name="email" maxlength="254" value="<?= h(input('email')) ?>" required autofocus></label>
                <label>Rôle<select name="role">
                    <?php foreach (Accounts::ROLES as $value => $label): ?>
                        <option value="<?= $value ?>" <?= input('role') === $value ? 'selected' : '' ?>><?= $label ?></option>
                    <?php endforeach; ?>
                </select></label>
                <small>Chaque invité participe au partage des frais, sans fiche de tiers. La visualisation permet aussi de consulter la gestion. La saisie ajoute la création de fiches et les paiements. L’administration permet de corriger, de configurer et d’inviter.</small>
                <?php if (Accounts::localMailbox()): ?><small>Essai local · Aucun courriel ne sera envoyé.</small><?php endif; ?>
                <div class="invite-actions">
                    <button type="submit">Envoyer l’invitation</button>
                    <button type="submit" class="text" formmethod="dialog" formnovalidate>Annuler</button>
                </div>
            </form>
        </dialog>
        <div class="plan-actions settings-actions">
            <button type="button" class="text" aria-haspopup="dialog" aria-controls="types">Types de postes du budget</button>
            <a href="<?= $base . h(PLAN_PAGE) ?>">Plan comptable ›</a>
        </div>
        <?php require __DIR__ . '/types-dialog.php'; ?>
        <script src="?asset=settings-js&amp;v=<?= APP_VERSION ?>" defer></script>
    <?php endif; ?>
    <form method="post" class="stack" id="settings-form">
        <?php actionField($creating ? 'create-project' : 'settings'); ?>
        <label>Nom du projet<input name="name" required maxlength="100" value="<?= h($form['name']) ?>"></label>
        <?php ProjectIcons::picker($form); ?>
        <fieldset>
            <legend>Exercice comptable</legend>
            <div class="date-pair">
                <label>Début de l’exercice<input type="date" name="fiscal_start" required value="<?= h($form['fiscal_start']) ?>"></label>
                <label>Fin de l’exercice<input type="date" name="fiscal_end" required value="<?= h($form['fiscal_end']) ?>"></label>
            </div>
        </fieldset>
        <script src="?asset=calendar-js&amp;v=<?= APP_VERSION ?>" defer></script>
        <?php if ($creating): ?>
            <label>Montant par personne
                <input name="fee" inputmode="decimal" placeholder="Facultatif" value="<?= h(input('fee')) ?>">
                <small>Vous pourrez ajuster le montant pour chaque personne.</small>
            </label>
        <?php endif; ?>
        <label>Débiteurs
            <select name="debtors">
            <?php foreach (Projects::DEBTORS as $key => [$who, $what]): ?>
                <option value="<?= $key ?>" <?= $form['debtors'] === $key ? 'selected' : '' ?>><?= $who ?>s (<?= mb_strtolower($what) ?>s)</option>
            <?php endforeach; ?>
            </select>
        </label>
        <label>Créanciers
            <select name="creditors">
            <?php foreach (Projects::CREDITORS as $key => $who): ?>
                <option value="<?= $key ?>" <?= $form['creditors'] === $key ? 'selected' : '' ?>><?= $who ?>s (dettes)</option>
            <?php endforeach; ?>
            </select>
        </label>
        <label>Devise de base
            <select name="base" <?= $form['locked'] ? 'disabled' : '' ?>>
                <?php foreach (Rates::CODES as $code): ?>
                    <option <?= $code === $currency ? 'selected' : '' ?>><?= $code ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <?php if ($form['locked']): ?>
            <input type="hidden" name="base" value="<?= h($currency) ?>">
            <small>La devise de base est verrouillée depuis le premier mouvement.</small>
        <?php else: ?>
            <small>Le premier mouvement verrouille ce choix. Les montants saisis restent identiques.</small>
        <?php endif; ?>
        <fieldset>
            <legend>Devises de saisie</legend>
            <small>La devise de base est toujours acceptée.</small>
            <div class="choices">
                <?php foreach (Rates::CODES as $code): ?>
                    <label><input type="checkbox" name="codes[]" value="<?= $code ?>"
                        <?= in_array($code, $form['currencies'], true) ? 'checked' : '' ?>
                        <?= $form['locked'] && $code === $currency ? 'disabled' : '' ?>><?= $code ?></label>
                <?php endforeach; ?>
            </div>
        </fieldset>
        <fieldset class="billing-settings">
            <legend>Factures et devis émis</legend>
            <small>Le nom et l’adresse figurent sur les deux documents. Le téléphone et les coordonnées de paiement sont réservés aux factures.</small>
            <label>Nom de l’émetteur
                <input name="billing_name" maxlength="<?= Projects::BILLING_FIELDS['billing_name'] ?>"
                    value="<?= h($form['billing_name'] ?? '') ?>" placeholder="Nom du projet par défaut">
            </label>
            <label>Adresse de l’émetteur
                <textarea name="billing_address" rows="3" maxlength="<?= Projects::BILLING_FIELDS['billing_address'] ?>"
                    placeholder="Rue et numéro, code postal et localité"><?= h($form['billing_address'] ?? '') ?></textarea>
            </label>
            <label>Téléphone
                <input name="billing_phone" type="tel" maxlength="<?= Projects::BILLING_FIELDS['billing_phone'] ?>"
                    value="<?= h($form['billing_phone'] ?? '') ?>" placeholder="+41 …">
            </label>
            <label>Coordonnées de paiement
                <textarea name="payment_details" rows="4" maxlength="<?= Projects::BILLING_FIELDS['payment_details'] ?>"
                    placeholder="Bénéficiaire, IBAN, banque ou instructions de paiement"><?= h($form['payment_details'] ?? '') ?></textarea>
            </label>
        </fieldset>
        <button type="submit"><?= $creating ? 'Créer le projet' : 'Enregistrer la configuration' ?></button>
    </form>
    <?php if (!$creating && $project['role'] === 'owner'): ?>
        <form method="post" action="?page=projects" class="transfer">
            <?php actionField('export-project'); ?>
            <input type="hidden" name="source" value="<?= $projectId ?>">
            <button class="text">Exporter le projet</button>
            <small>Le fichier .msa contient des données privées. Conservez-le en lieu sûr.</small>
        </form>
    <?php endif; ?>
</div>
