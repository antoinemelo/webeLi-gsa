<?php
declare(strict_types=1);
require __DIR__ . '/listing.php';

$members = $group['people'];
$activeMembers = array_filter($members, static fn ($person) => $person['active']);
$me = $members[$group['me']] ?? null;
$balance = $me['peers'] ?? 0;
$currency = h($group['base_currency']);
$failed = $error ? input('action') : '';
$adding = $failed === 'shared-expense' || !empty($rateRefreshed);
$editId = (int) ($adding ? input('expense') : ($_GET['expense'] ?? 0));
$expenseEdit = $group['expenses'][$editId] ?? null;
if (($expenseEdit['author_id'] ?? null) !== $group['me']) $expenseEdit = null;
$chosen = $adding ? (array) ($_POST['shares'] ?? []) : array_keys($expenseEdit['parts'] ?? $activeMembers);
$shareChoices = $activeMembers + array_intersect_key($members, $expenseEdit['parts'] ?? []);
$payerChoices = $activeMembers + array_intersect_key($members, [$expenseEdit['payer_id'] ?? 0 => true]);
$expenseCodes = $group['currencies'];
if (!empty($expenseEdit['currency']) && !in_array($expenseEdit['currency'], $expenseCodes, true)) {
    $expenseCodes[] = $expenseEdit['currency'];
}
$expenseCode = $adding ? input('currency') : ($expenseEdit['currency'] ?? $group['base_currency']);
$sharingUrl = '?p=' . $projectId . '&amp;page=sharing';
?>
<div class="report-tools">
    <?php if ($group['role'] === 'sharing'): ?>
        <span><?= h($group['name']) ?></span>
    <?php else: ?>
        <a class="back" href="?p=<?= $projectId ?>">‹ <?= h($group['name']) ?></a>
    <?php endif; ?>
    <button type="button" class="text" data-print><?php printLabel(); ?></button>
</div>
<h1>Partage des frais</h1>
<p class="group-subtitle"><span><?= h($group['name']) ?> · </span><?= countLabel(count($activeMembers), 'personne') ?> · <?= $currency ?><?= $readOnly ? ' · Archivé' : '' ?></p>
<?php if (!$readOnly && ($group['site_admin'] || !$group['participates'])): ?>
    <form method="post" action="<?= $sharingUrl ?>" class="share-participation">
        <?php actionField('share-participation'); ?>
        <button type="submit" role="switch" aria-checked="<?= $group['participates'] ? 'true' : 'false' ?>"
            name="participate" value="<?= $group['participates'] ? '0' : '1' ?>">
            <span aria-hidden="true"></span>Me compter dans les nouvelles dépenses
        </button>
    </form>
<?php endif; ?>
<?php if ($error && !isset($missingDay)): ?><p role="alert"><?= h($error) ?></p><?php endif; ?>
<?php if ($notice): ?><p role="status"><?= h($notice) ?></p><?php endif; ?>
<section class="cash group-totals">
    <div><span>Total des dépenses</span><strong><?= wholeUnits($group['total']) ?></strong></div>
    <?php if ($me): ?>
        <div><span>Ma part</span><strong><?= wholeUnits($me['part']) ?></strong></div>
        <div><span><?= $balance > 0 ? 'À recevoir' : ($balance < 0 ? 'À verser' : 'Mon solde') ?></span><strong><?= units(abs($balance)) ?></strong></div>
    <?php endif; ?>
</section>
<?php if (!$readOnly): ?>
<div class="group-actions">
    <?php if ($expenseEdit || ($activeMembers && ($group['manage'] || $group['participates']))): ?>
    <details id="expense" class="group-add" name="group-actions" <?= $adding || $expenseEdit ? 'open' : '' ?>>
        <summary><?php appIcon($expenseEdit ? 'pencil-simple' : 'plus'); ?><?= $expenseEdit ? 'Modifier ma dépense' : 'Ajouter une dépense' ?></summary>
        <form id="expense-form" class="stack" method="post">
            <?php actionField('shared-expense'); ?>
            <input type="hidden" name="base" value="<?= $currency ?>">
            <?php if ($expenseEdit): ?><input type="hidden" name="expense" value="<?= $expenseEdit['id'] ?>"><?php endif; ?>
            <input type="hidden" name="request" value="<?= bin2hex(random_bytes(16)) ?>">
            <input name="label" aria-label="Libellé" placeholder="Repas, train…" maxlength="100" required value="<?= h($adding ? input('label') : ($expenseEdit['label'] ?? '')) ?>">
            <div class="expense-fields">
                <label>Montant<?= count($expenseCodes) === 1 ? ' (' . $currency . ')' : '' ?>
                    <input name="amount" required inputmode="decimal" placeholder="0.00" value="<?= h($adding ? input('amount')
                        : ($expenseEdit ? units($expenseEdit['original_amount'] ?? $expenseEdit['amount'], true) : '')) ?>">
                </label>
                <?php if (count($expenseCodes) > 1): ?>
                    <label>Devise<select name="currency" required>
                        <?php foreach ($expenseCodes as $code): ?>
                            <option value="<?= h($code) ?>" <?= $code === $expenseCode ? 'selected' : '' ?>><?= h($code) ?></option>
                        <?php endforeach; ?>
                    </select></label>
                <?php endif; ?>
                <label>Date<input name="date" type="date" required max="<?= $today ?>" value="<?= h($adding ? input('date') : ($expenseEdit['paid_on'] ?? $today)) ?>"></label>
            </div>
            <?php if (isset($missingDay)): ?>
                <p id="rate-message" role="alert"><?= h($error) ?></p>
                <button type="submit" class="refresh-rate" name="refresh_rate" value="<?= h($missingDay) ?>">
                    <?php appIcon('arrows-clockwise'); ?> Mettre à jour le cours OFDF
                </button>
                <script src="?asset=rates-js&amp;v=<?= APP_VERSION ?>" defer></script>
            <?php endif; ?>
            <?php if ($group['manage']): ?>
                <label>Payé par<select name="payer" required>
                    <?php if (!$group['participates'] && !$expenseEdit): ?>
                        <option value="">Choisir une personne</option>
                    <?php endif; ?>
                    <?php foreach ($payerChoices as $person): ?>
                        <option value="<?= $person['id'] ?>" <?= $person['id'] === ($adding ? (int) input('payer') : ($expenseEdit['payer_id'] ?? $group['me'])) ? 'selected' : '' ?>><?= h($person['name']) ?><?= $person['me'] ? ' (vous)' : (!$person['active'] ? ' (ancien membre)' : '') ?></option>
                    <?php endforeach; ?>
                </select></label>
            <?php endif; ?>
            <fieldset>
                <legend>Répartir à parts égales entre</legend>
                <div class="choices">
                    <?php foreach ($shareChoices as $person): ?>
                        <label><input type="checkbox" name="shares[]" value="<?= $person['id'] ?>" <?= in_array($person['id'], $chosen) ? 'checked' : '' ?>><?= h($person['name']) ?><?= $person['me'] ? ' (vous)' : (!$person['active'] ? ' (ancien membre)' : '') ?></label>
                    <?php endforeach; ?>
                </div>
            </fieldset>
            <button><?= $expenseEdit ? 'Enregistrer les modifications' : 'Enregistrer la dépense' ?></button>
            <?php if ($expenseEdit): ?><a href="<?= $sharingUrl ?>">Annuler la modification</a><?php endif; ?>
        </form>
    </details>
    <?php endif; ?>
    <?php if ($group['manage']): ?>
        <details class="group-invite" name="group-actions" <?= str_starts_with($failed, 'share-') && $failed !== 'share-participation' ? 'open' : '' ?>>
            <summary><?php appIcon('user-plus'); ?>Personnes</summary>
            <form class="stack" method="post">
                <?php actionField('share-add'); ?>
                <label>Nom de la personne<input name="name" required maxlength="100" value="<?= h(input('name')) ?>"></label>
                <small>Sans compte ni courriel. Vous pourrez saisir ses dépenses pour elle.</small>
                <button>Ajouter par nom</button>
            </form>
            <form class="stack" method="post">
                <?php actionField('share-invite'); ?>
                <label>Adresse courriel<input type="email" name="email" maxlength="254" required value="<?= h(input('email')) ?>"></label>
                <small>La personne invitée pourra ajouter ses dépenses et voir la répartition et le décompte final. La comptabilité restera privée.</small>
                <button>Inviter au partage</button>
            </form>
            <div class="stack share-roster">
                <?php foreach ($group['roster'] as $person):
                    $enabled = in_array($person['sharing_state'], ['account','named'], true);
                    $title = $members[$person['id']]['name'] ?? $person['name']; ?>
                    <form method="post" class="row">
                        <?php actionField($enabled ? 'share-remove' : 'share-restore'); ?>
                        <input type="hidden" name="member" value="<?= $person['id'] ?>">
                        <div><?= h($title) ?><small><?= $person['role'] ? Accounts::ROLES[$person['role']] : 'Sans compte' ?>
                            <?= $enabled && !$person['participates'] ? ' · Hors répartition' : '' ?></small></div>
                        <?php if ($enabled): ?>
                            <details>
                                <summary>Retirer</summary>
                                <small><?= $person['role'] === 'sharing' ? 'L’accès au projet prendra fin.' :
                                    ($person['role'] ? 'L’accès à la gestion reste inchangé.' : 'Les dépenses passées restent visibles.') ?></small>
                                <button type="submit">Retirer du partage</button>
                            </details>
                        <?php else: ?>
                            <button type="submit" class="text">Réintégrer</button>
                        <?php endif; ?>
                    </form>
                <?php endforeach; ?>
            </div>
        </details>
    <?php endif; ?>
</div>
<?php endif; ?>
<div class="group-panels">
    <section>
        <h2><?php appIcon('hand-coins'); ?>Décompte final</h2>
        <?php if (!$group['suggestions']): ?>
            <p class="muted">Aucun remboursement en attente.</p>
        <?php endif; ?>
        <?php foreach ($group['suggestions'] as [$from,$to,$amount]): ?>
            <div class="group-payment">
                <div class="row"><div><?= h($members[$from]['name']) ?> → <?= h($members[$to]['name']) ?></div><strong><?= units($amount) ?></strong></div>
                <?php if ($group['manage']):
                    $retry = $failed === 'shared-refund' && !input('refund') && (int) input('sender') === $from && (int) input('recipient') === $to;
                ?>
                    <details <?= $retry ? 'open' : '' ?>>
                        <summary>Noter un remboursement</summary>
                        <form method="post" class="stack">
                            <?php actionField('shared-refund'); ?>
                            <input type="hidden" name="request" value="<?= bin2hex(random_bytes(16)) ?>">
                            <input type="hidden" name="sender" value="<?= $from ?>">
                            <input type="hidden" name="recipient" value="<?= $to ?>">
                            <div class="date-pair">
                                <label>Montant (<?= $currency ?>)<input name="amount" inputmode="decimal" required value="<?= h($retry ? input('amount') : units($amount, true)) ?>"></label>
                                <label>Date<input name="date" type="date" required max="<?= $today ?>" value="<?= h($retry ? input('date') : $today) ?>"></label>
                            </div>
                            <button>Confirmer le remboursement</button>
                        </form>
                    </details>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </section>
    <section>
        <h2><?php appIcon('users-three'); ?>Répartition</h2>
        <?php if (!$members): ?>
            <p class="muted">Aucune personne dans la répartition pour le moment.</p>
        <?php else: ?>
        <div class="table-wrap">
            <table class="balance">
                <thead><tr><th>Personne</th><th>Payé</th><th>Part</th><th>Solde</th></tr></thead>
                <tbody>
                <?php foreach ($members as $row): ?>
                    <tr <?= $row['me'] ? 'class="income"' : '' ?>>
                        <th scope="row"><?= h($row['name']) ?><?= $row['me'] ? ' (vous)' : '' ?><?= !$row['active'] ? ' (hors répartition)' : '' ?></th>
                        <td><?= tableAmount($row['advanced'], true) ?></td><td><?= tableAmount($row['part'], true) ?></td><td><?= tableAmount($row['peers']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <small>Un solde positif est à recevoir, un solde négatif à verser.</small>
        <?php endif; ?>
    </section>
    <section class="group-expenses">
        <h2><?php appIcon('receipt'); ?>Dépenses</h2>
        <?php if (!$group['expenses']): ?><p class="muted">Aucune dépense partagée pour le moment.</p><?php endif; ?>
        <?php foreach ($group['expenses'] as $expense):
            $payerName = $members[$expense['payer_id']]['name']; ?>
            <details>
                <summary class="row expense-line">
                    <span class="expense-label" title="<?= h($expense['label']) ?>"><?= h($expense['label']) ?></span>
                    <time datetime="<?= h($expense['paid_on']) ?>"><?= dayLabel($expense['paid_on']) ?></time>
                    <span class="expense-payer" title="<?= h($payerName) ?>"><?= h($payerName) ?></span>
                    <strong><?= $expense['currency'] ? tableAmount($expense['original_amount']) . ' ' . h($expense['currency']) : wholeUnits($expense['amount']) ?></strong>
                </summary>
                <p class="expense-info"><?= h($expense['label']) ?> · <?= h($payerName) ?></p>
                <?php if ($expense['currency']): ?>
                    <small><?= tableAmount($expense['original_amount']) ?> <?= h($expense['currency']) ?> = <?= tableAmount($expense['amount']) ?> <?= $currency ?>
                        · Cours OFDF du <?= dayLabel($expense['rate_valid_on']) ?> · <?= Rates::display($expense['rate_numerator'], $expense['rate_denominator']) ?></small>
                <?php elseif ($expense['amount'] % 100): ?>
                    <small>Montant exact · <?= units($expense['amount']) ?></small>
                <?php endif; ?>
                <?php if (!$readOnly && $expense['author_id'] === $group['me']): ?>
                    <div class="expense-actions">
                        <a class="doc-edit" aria-label="Modifier ma dépense" href="<?= $sharingUrl ?>&amp;expense=<?= $expense['id'] ?>#expense"><?php appIcon('pencil-simple'); ?> Modifier</a>
                    <?php if ($expense['cancellation'] === 'allowed'): ?>
                        <details class="cancel-expense">
                            <summary aria-label="Annuler ma dépense"><?php appIcon('x-circle'); ?> Annuler</summary>
                            <form method="post" action="<?= $sharingUrl ?>">
                                <?php actionField('cancel-shared-expense'); ?>
                                <input type="hidden" name="expense" value="<?= $expense['id'] ?>">
                                <small>Retirer « <?= h($expense['label']) ?> » de <?= units($expense['amount']) ?> <?= $currency ?> du partage et recalculer les soldes du groupe ?</small>
                                <button>Confirmer l’annulation</button>
                            </form>
                        </details>
                    <?php else: ?>
                        <small class="cancel-expense">Annulation impossible. Un remboursement a déjà été enregistré.</small>
                    <?php endif; ?>
                    </div>
                <?php endif; ?>
                <?php foreach ($expense['parts'] as $key => $amount): ?>
                    <div class="row"><div><?= h($members[$key]['name']) ?></div><strong><?= units($amount) ?></strong></div>
                <?php endforeach; ?>
            </details>
        <?php endforeach; ?>
    </section>
    <?php if ($group['refunds']): ?>
        <section class="group-expenses">
            <h2><?php appIcon('check-circle'); ?>Remboursements effectués</h2>
            <?php foreach ($group['refunds'] as $row): ?>
                <div class="row"><div><?= h($members[$row['sender']]['name']) ?> → <?= h($members[$row['recipient']]['name']) ?><small><?= dayLabel($row['paid_on']) ?></small></div><strong><?= units($row['amount']) ?></strong></div>
                <?php if ($group['manage'] && $row['author_id'] === $group['me']):
                    $retry = $failed === 'shared-refund' && (int) input('refund') === $row['id']; ?>
                    <details class="refund-edit" <?= $retry ? 'open' : '' ?>>
                        <summary>Modifier le remboursement</summary>
                        <form method="post" class="stack">
                            <?php actionField('shared-refund'); ?>
                            <input type="hidden" name="request" value="<?= bin2hex(random_bytes(16)) ?>">
                            <input type="hidden" name="refund" value="<?= $row['id'] ?>">
                            <input type="hidden" name="sender" value="<?= $row['sender'] ?>">
                            <input type="hidden" name="recipient" value="<?= $row['recipient'] ?>">
                            <div class="date-pair">
                                <label>Montant (<?= $currency ?>)<input name="amount" inputmode="decimal" required value="<?= h($retry ? input('amount') : units($row['amount'], true)) ?>"></label>
                                <label>Date<input name="date" type="date" required max="<?= $today ?>" value="<?= h($retry ? input('date') : $row['paid_on']) ?>"></label>
                            </div>
                            <button>Enregistrer le remboursement</button>
                        </form>
                    </details>
                <?php endif; ?>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>
</div>
<script src="?asset=calendar-js&amp;v=<?= APP_VERSION ?>" defer></script>
<script src="?asset=print-js&amp;v=<?= APP_VERSION ?>" defer></script>
