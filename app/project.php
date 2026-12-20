<?php
declare(strict_types=1);
require __DIR__ . '/listing.php';

$currency = $project['base_currency'];
$fee = $project['fee'];
$due = $project['expected'] - $project['applied'];
$sharing = $project['sharing'];
$members = [0 => 'Projet'] + array_column($sharing['people'], 'name', 'id');
$expenseItems = Budget::items($project, 'expense');
$incomeItems = Budget::items($project, 'income');
$incomeBudget = $project['budget']['income'];
$automaticIncome = array_column($incomeBudget['rows'], 'display_name', 'source')['called'] ?? null;
$hasIncomePlan = (bool) array_filter(array_column($incomeBudget['rows'], 'planned'));
$gap = $project['planned'] - ($hasIncomePlan ? $incomeBudget['planned'] : ($project['budget_expected'] ?? $project['expected']));
$left = $project['planned'] - $project['spent'] - $project['reserved'];
$base = '?p=' . $project['id'] . '&amp;page=';
$inviteError = $page === 'settings' && $error && input('action') === 'invite';
$typeError = $canManage && $error && input('action') === 'budget-types' && $page === 'settings' && !$reportKey;
$layoutError = $canManage && $error && input('action') === 'layout' && in_array($reportKey, ['budget','trial','balance','result'], true);
$budgetError = $canManage && $error && input('action') === 'budget-version' && $reportKey === 'budget' && $editing;
$tab = $origin ?? match ($page) {
    'settings' => 'overview', 'budget-item' => $fromPlan ? PLAN_PAGE : BUDGET_PAGE,
    'advances' => 'overview', 'settlement' => 'advances', default => $page,
};
if ($statementPreview && !in_array($page, $documents, true)) {
    require __DIR__ . '/payment-detail.php';
    return;
}
if ($document && in_array($page, $documents, true) && ($_GET['print'] ?? '') === '1' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    require __DIR__ . '/print-document.php';
    return;
}
?>
<?php if ($page === 'settings' && $reportKey === 'plan'): ?>
    <div class="report-tools">
        <a href="<?= $base ?>settings">‹ Configuration</a>
        <button type="button" class="text" data-print><?php printLabel(); ?></button>
    </div>
<?php elseif ($page !== $tab): ?>
    <?php
    $back = h($formBack ?? ($fromOps ? $opsBack : $tab . ($editing ? '&edit=1' : '')));
    $backTitle = $fromOps ? ($directDebtor ? $debtor . 's' : 'Opérations') : match ($tab) {
        'creditors' => $creditor . 's', 'debitors' => $debtor . 's', BUDGET_PAGE => 'Budget',
        'advances' => 'Avances comptables', PLAN_PAGE => 'Plan comptable', default => h($project['name']),
    };
    if ($fromStatement) $backTitle = 'Extrait de compte';
    ?>
    <a class="back" href="<?= $base . $back ?>">‹ <?= $backTitle ?></a>
<?php else: ?>
<div class="project-head">
    <div>
        <h1><?= h($project['name']) ?></h1>
        <p class="caption"><?= h(countLabel($project['active_count'], $debtor)) ?> · <?= h(countLabel(count(array_filter($project['providers'], static fn ($provider) => !$provider['archived'])), $creditor)) ?></p>
    </div>
    <div class="project-tools">
    <?php if ($readOnly): ?>
        <a class="badge" href="?page=projects&amp;archived=1">Archivé</a>
    <?php elseif ($canManage): ?>
    <a class="settings-link" href="<?= $base ?>settings" aria-label="Configuration du projet" title="Configuration du projet">
        <?php appIcon('gear-six'); ?><span>Configuration</span>
    </a>
    <?php endif; ?>
    </div>
</div>
<nav class="project-nav" aria-label="Projet">
    <?php foreach ([
        'overview' => ['Aperçu', null], 'debitors' => [$debtor . 's', 'users-three'],
        'creditors' => [$creditor . 's', 'storefront'], 'ops' => ['Opérations', 'arrows-left-right'],
        'documents' => ['Documents', 'files'], 'sharing' => ['Partage', 'hand-coins'],
    ] as $key => [$title, $icon]): ?>
        <a class="nav-<?= $key ?>" href="<?= $base . $key ?>" aria-label="<?= $title ?>" <?= $key === $tab ? 'aria-current="page"' : '' ?>>
            <?php if ($icon): ?>
                <?php appIcon($icon); ?>
            <?php else: ?>
                <i class="project-glyph" aria-hidden="true">&#<?= ProjectIcons::glyph($project) ?>;</i>
            <?php endif; ?>
            <span><?= $title ?></span>
        </a>
    <?php endforeach; ?>
</nav>
<?php endif; ?>
<?php if ($error && !$inviteError && !$typeError && !$layoutError && !$budgetError && !$forecastOverlap): ?><p role="alert"><?= h($error) ?></p><?php endif; ?>
<?php if ($notice): ?>
    <p role="status"><?= h($notice) ?>
        <?php if ($canManage && ($savedPrint[0] ?? null) === $projectId): ?>
            <a class="saved-print" href="<?= h($savedPrint[1]) ?>"><?php printLabel(); ?></a>
        <?php endif; ?>
    </p>
<?php endif; ?>

<?php if ($page === 'overview'): ?>
    <section class="cash">
        <div>
            <span><?php appIcon('wallet'); ?>Liquidités disponibles</span>
            <h2><?= wholeUnits($project['cash']) ?></h2>
        </div>
        <?php if (!$readOnly): ?><div class="actions">
            <a href="<?= $base ?>receive"><?php appIcon('arrow-down-left'); ?>Encaisser</a>
            <?php if ($expenseItems || $canManage): ?><a href="<?= $base . ($expenseItems ? 'spend' : h(BUDGET_PAGE) . '&amp;edit=1') ?>"><?php appIcon($expenseItems ? 'arrow-up-right' : 'chart-pie'); ?><?= $expenseItems ? 'Dépense' : 'Budget' ?></a><?php endif; ?>
        </div><?php endif; ?>
    </section>
    <div class="metrics">
        <a href="<?= $base ?>debitors">
            <span><?php appIcon('hand-coins'); ?>À encaisser</span>
            <strong><?= wholeUnits($due) ?></strong>
            <progress aria-label="<?= $charge ?>s encaissées" max="<?= max(1, $project['expected']) ?>" value="<?= $project['applied'] ?>"></progress>
            <small><?= wholeUnits($project['applied']) ?> sur <?= wholeUnits($project['expected']) ?> réglés</small>
        </a>
        <a href="<?= $base . h(BUDGET_PAGE) ?>">
            <span><?php appIcon('chart-pie-slice'); ?>Budget restant</span>
            <?php if ($project['version']['starts_on'] || count($project['versions']) > 1): ?>
                <small class="version-title"><?= h($project['version']['title']) ?></small>
            <?php endif; ?>
            <strong><?= wholeUnits($left) ?></strong>
            <progress aria-label="Dépenses et engagements" max="<?= max(1, $project['planned']) ?>" value="<?= max(0, min($project['spent'] + $project['reserved'], $project['planned'])) ?>"></progress>
            <?php if ($project['reserved']): ?>
                <small><?= wholeUnits($project['spent']) ?> dépensés · <?= wholeUnits($project['reserved']) ?> réservés</small>
            <?php else: ?>
                <small><?= wholeUnits($project['spent']) ?> sur <?= wholeUnits($project['planned']) ?> dépensés</small>
            <?php endif; ?>
            <?php if ($project['undated']): ?><small><?= countLabel(count($project['undated']), 'écriture') ?> sans date à vérifier</small><?php endif; ?>
        </a>
    </div>
    <?php if ($gap > 0): ?>
        <p class="gap">Il manque <strong><?= wholeUnits($gap) ?></strong> pour couvrir les charges avec les <?= $hasIncomePlan ? 'revenus prévus' : mb_strtolower($charge) . 's prévues' ?>.</p>
    <?php endif; ?>
    <?php if ($sharing['suggestions'] || $sharing['settlements']): ?>
        <a class="share-link" href="<?= $base ?>advances"><?php appIcon('hand-coins'); ?>Avances comptables <span>Remboursements ›</span></a>
    <?php endif; ?>
    <section id="movements">
    <div class="balance-heading movement-heading">
        <h2><?= $search === '' ? 'Derniers mouvements' : 'Recherche de mouvements' ?></h2>
        <a href="<?= $base ?>documents&amp;report=journal">Journal ›</a>
    </div>
    <?php searchControls($base . 'overview#movements', 'mouvement', $search, $size, (bool) $results['rows']); ?>
    <?php foreach ($results['rows'] as $entry):
        $primary = $entry['participant'] ?? $entry['provider'] ?? $entry['label'];
        $detail = $entry['participant_id'] && $entry['label'] === 'Participation' ? $charge : $entry['label'];
        $note = ($entry['deposit'] ? 'Acompte · ' : '') . $detail;
        $secondary = $entry['provider'] || $entry['participant_id'] ? $note : $entry['category'];
    ?>
        <details class="movement">
            <summary class="row">
                <span class="movement-text">
                    <span class="movement-title"><?= h($primary) ?></span>
                    <?php if ($secondary && $secondary !== $primary): ?><span class="movement-extra"><?= h($secondary) ?></span><?php endif; ?>
                </span>
                <?php if ($entry['paid_on']): ?><time datetime="<?= h($entry['paid_on']) ?>"><?= dayLabel($entry['paid_on']) ?></time><?php endif; ?>
                <strong class="<?= $entry['incoming'] ? 'income' : '' ?>"><?= $entry['incoming'] ? '+' : '−' ?><?= wholeUnits($entry['base_amount']) ?></strong>
            </summary>
            <div class="movement-info">
                <small>Pièce n° <?= $entry['piece_number'] ?></small>
                <?php if ($entry['payer_id']): ?><small>Avancé par <?= h($members[$entry['payer_id']]) ?></small><?php endif; ?>
                <?php if ($entry['unassigned'] && ($entry['participant_id'] || $entry['provider'])): ?><small>Non affecté</small><?php endif; ?>
                <strong><?= h($primary) ?></strong>
                <?php if ($primary !== $note): ?><span><?= h($note) ?></span><?php endif; ?>
                <small><?= h(($entry['category'] ? $entry['category'] . ' · ' : '') . $entry['author']) ?></small>
                <?php if ($entry['currency'] !== $currency): ?>
                    <small><?= units($entry['amount']) ?> <?= h($entry['currency']) ?> · Taux OFDF <?= Rates::display($entry['rate_numerator'], $entry['rate_denominator']) ?>
                        du <?= dayLabel($entry['published_on']) ?></small>
                <?php endif; ?>
            </div>
        </details>
    <?php endforeach; ?>
    <?php pageControls($base . 'overview#movements', $search, $size, $resultPage, $results['more']); ?>
    </section>
<?php elseif (in_array($page, ['debitors', 'creditors'], true)): ?>
    <?php require __DIR__ . '/balances.php'; ?>
<?php elseif ($page === 'documents'): ?>
    <?php require __DIR__ . '/reports-view.php'; ?>
<?php elseif ($page === 'ops'): ?>
    <?php require __DIR__ . '/document-list.php'; ?>
<?php elseif (in_array($page, ['advances', 'settlement'], true)): ?>
    <?php require __DIR__ . '/share-view.php'; ?>
<?php elseif (in_array($page, [...$documents, 'participant'], true)): ?>
    <?php require __DIR__ . '/documents.php'; ?>
<?php elseif ($page === 'provider'): ?>
    <div class="entry">
        <h1><?= ($provider ? 'Modifier le ' : 'Ajouter un ') . mb_strtolower($creditor) ?></h1>
        <?php if (!$expenseItems): ?>
            <p>Choisissez d’abord un poste pour les dépenses de cette entreprise.</p>
            <a href="<?= $base ?>budget-item">+ Ajouter un poste</a>
        <?php else: ?>
        <form method="post" class="stack" enctype="multipart/form-data">
            <?php actionField('provider'); ?>
            <label>Entreprise<input class="company" name="name" maxlength="100" required
                value="<?= h($error ? input('name') : ($provider['name'] ?? '')) ?>"></label>
            <label>Poste du budget
                <select name="target" required>
                    <option value="">Choisir</option>
                    <?php foreach ($expenseItems as $item): ?>
                        <option value="<?= $item['id'] ?>" <?= $item['id'] === (int) (input('target') ?: $provider['budget_id'] ?? 0) ? 'selected' : '' ?>><?= h($item['display_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php if (!$provider && $canManage): ?>
                <details class="first-invoice" <?= $error && (input('total') || input('label') || input('due')) ? 'open' : '' ?>>
                    <summary>Première facture <span class="muted">· facultatif</span></summary>
                    <div class="stack">
                        <label>Total facturé, acomptes compris
                            <input inputmode="decimal" name="total" value="<?= h(input('total')) ?>">
                        </label>
                        <label>Libellé<input name="label" maxlength="200" value="<?= h(input('label')) ?>"></label>
                        <label>Échéance<input type="date" name="due" value="<?= h(input('due')) ?>"></label>
                        <?php require __DIR__ . '/attachment-field.php'; ?>
                    </div>
                </details>
            <?php endif; ?>
            <?php contactFields($projects, $projectId, $provider, false, $error); ?>
            <button type="submit">Enregistrer le <?= mb_strtolower($creditor) ?></button>
        </form>
        <?php if ($provider): ?><?php withdrawalControl($provider['paid'], $creditor, true); ?><?php endif; ?>
        <?php endif; ?>
    </div>
<?php elseif ($page === 'settings' && $reportKey === 'plan'): ?>
    <article class="report" aria-labelledby="report-title"><?php require __DIR__ . '/plan-view.php'; ?></article>
    <script src="?settings-js" defer></script>
    <script src="?print-js" defer></script>
<?php elseif ($page === 'settings'): ?>
    <?php require __DIR__ . '/settings.php'; ?>
<?php elseif ($page === 'budget-item'): ?>
    <?php
    $restrictions = $item ? $projects->accountRestrictions($projectId, $item) : null;
    $fixedType = $restrictions['fixed'] ?? false;
    $types = $project['budget_types'];
    $linkSource = $fromPlan && !$fixedType && is_string($_GET['source'] ?? null) ? $_GET['source'] : '';
    $automatic = $linkSource ? (Chart::accounts($project)[$linkSource] ?? null) : null;
    if (!$automatic || $automatic['item'] || !in_array($linkSource, Budget::sources($automatic['family']), true)
        || ($item && $item['kind'] !== $automatic['family'])) {
        $automatic = null;
    }
    $selectedNumber = $error ? (int) input('type_number')
        : ($item['type_number'] ?? $automatic['type'] ?? (Budget::defaultNumber($types, 'expense') ?: 1));
    $negative = $error && !$fixedType ? input('negative') === '1' : ($item && Budget::sign($item['kind']) < 0);
    $accountNumber = $item['code'] ?? '';
    if ($automatic && $accountNumber === '') $accountNumber = $automatic['code'];
    ?>
    <div class="entry">
        <h1><?= $fromPlan ? ($item ? 'Modifier le compte' : 'Ajouter un compte') : ($item ? 'Modifier le poste' : 'Ajouter un poste') ?></h1>
        <form method="post" class="stack">
            <?php actionField('budget-item'); ?>
            <input type="hidden" name="budget" value="<?= $budgetId ?>">
            <small>Budget · <?= h($project['version']['title']) ?>. Le montant concerne cette version. Le compte est commun à toutes les versions.</small>
            <label>Numéro de compte<input name="account_number" inputmode="numeric" maxlength="12" pattern="[1-9][0-9]{0,11}"
                value="<?= h($error ? input('account_number') : $accountNumber) ?>" <?= $fromPlan && !$item ? 'required' : 'placeholder="Facultatif"' ?>></label>
            <label>Nom du poste<input name="name" required maxlength="100" value="<?= h($error ? input('name') : ($item['name'] ?? $automatic['name'] ?? '')) ?>"></label>
            <label>Type de poste
                <select name="type_number" required>
                    <?php foreach (Budget::ordered($types, $types) as $number => $type):
                        $incompatible = $fixedType && ($type['family'] !== Budget::group($item['kind']) || ($negative && !$type['negative']));
                    ?>
                        <option value="<?= $number ?>" data-prefix="<?= h((string) ($type['prefix'] ?? $number)) ?>" data-family="<?= $type['family'] ?>" data-negative="<?= $type['negative'] ?>"
                            <?= $number === $selectedNumber ? 'selected' : '' ?> <?= $incompatible ? 'disabled' : '' ?>><?= h(Budget::typeLabel($types, $number)) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="deposit negative-choice">
                <input type="checkbox" name="negative" value="1" <?= $negative ? 'checked' : '' ?> <?= $fixedType ? 'disabled' : '' ?>>
                Poste négatif
            </label>
            <?php if ($fixedType && $negative): ?><input type="hidden" name="negative" value="1"><?php endif; ?>
            <?php foreach (['asset', 'liability', 'income'] as $family):
                $selected = $error && !$fixedType ? input($family . '_source') : ($item && $item['kind'] === $family ? $item['source'] : '');
                if (!$error && $automatic && $family === $automatic['family']) $selected = $linkSource;
                $usedSources = array_column($project['items'], 'source');
                if (!$selected && $family === 'asset' && in_array('cash', $usedSources, true)) {
                    $selected = 'movements';
                }
            ?>
                <label class="source-<?= $family ?>">Solde suivi
                    <select name="<?= $family ?>_source" <?= $fixedType ? 'disabled' : '' ?>>
                        <?php foreach (Budget::sources($family) as $source):
                            $used = $source !== 'movements' && in_array($source, $usedSources, true)
                                && ($item['source'] ?? '') !== $source;
                        ?>
                            <option value="<?= $source ?>" <?= $used ? 'disabled' : ($selected === $source ? 'selected' : '') ?>>
                                <?= h(Budget::sourceLabel($source, $project['debtors'])) ?><?= $used ? ' · déjà suivi' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
            <?php endforeach; ?>
            <?php if ($fixedType): ?><small>Ce poste est déjà utilisé. Vous pouvez le reclasser sans changer son fonctionnement ni son signe.</small><?php endif; ?>
            <?php require __DIR__ . '/forecast-fields.php'; ?>
            <button type="submit"><?= $fromPlan ? 'Enregistrer le compte' : ($item ? 'Enregistrer le poste' : 'Ajouter le poste') ?></button>
        </form>
        <?php if ($fromPlan && $item): ?>
            <div class="withdraw">
                <?php if ($restrictions['deletion'] !== null): ?>
                    <small>Suppression impossible. <?= h($restrictions['deletion']) ?></small>
                <?php else: ?>
                    <details>
                        <summary>Supprimer le compte</summary>
                        <small>Le compte « <?= h($item['display_name']) ?> » sera définitivement supprimé du projet.</small>
                        <form method="post" action="<?= $base . h(PLAN_PAGE) ?>">
                            <?php actionField('delete-account'); ?>
                            <input type="hidden" name="target" value="<?= $itemId ?>">
                            <input type="hidden" name="revision" value="<?= Chart::revision($project) ?>">
                            <button type="submit">Confirmer la suppression</button>
                        </form>
                    </details>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <script src="?settings-js" defer></script>
    </div>
<?php else: ?>
    <?php require __DIR__ . '/entry.php'; ?>
<?php endif; ?>
