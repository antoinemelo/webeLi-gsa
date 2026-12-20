<?php
declare(strict_types=1);

$editing = $canManage && $editing;
$sections = $projects->budgetSections($project, $layout['groups']);
$counts = array_count_values(array_column($sections, 'family'));
$forecasts = [];
foreach ($sections as $section) {
    $family = $section['family'];
    $forecasts[$family] = ($forecasts[$family] ?? 0) + $section['planned'];
}
$chosenBudget = $project['version'];
$versions = $project['versions'];
ksort($versions);
$period = $chosenBudget['starts_on'] ? dayLabel($chosenBudget['starts_on']) . ' – ' . dayLabel($chosenBudget['ends_on']) : 'Depuis le début du projet';
?>
<div class="balance-heading">
    <h2 id="report-title">
        <span class="budget-screen">Budget</span>
        <span class="period-print"><?= h($chosenBudget['title']) ?> (<?= h($currency) ?>) · <?= h($period) ?></span>
    </h2>
    <?php if ($canManage): ?>
        <form class="edit-mode" method="get">
            <input type="hidden" name="p" value="<?= $projectId ?>">
            <input type="hidden" name="page" value="documents">
            <input type="hidden" name="report" value="budget">
            <?php if (!$editing): ?><input type="hidden" name="edit" value="1"><?php endif; ?>
            <button class="pencil" aria-pressed="<?= $editing ? 'true' : 'false' ?>" aria-label="Modifier le budget"><?php pencil(); ?></button>
        </form>
        <div class="budget-actions">
            <?php if (!$editing && $expenseItems && isset($counts['expense'])): ?><a href="<?= $base ?>quote">+ Devis</a><?php endif; ?>
            <?php if ($editing): ?>
                <button type="button" class="text" aria-haspopup="dialog" aria-controls="new-budget">+ Budget</button>
                <a href="<?= $base ?>budget-item&amp;budget=<?= $budgetId ?>">+ Poste</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>
<div class="version-line">
    <form method="post" class="version-picker">
        <?php actionField('choose-budget'); ?>
        <select name="budget" aria-label="Budget affiché">
            <?php foreach ($versions as $v): ?>
                <option value="<?= $v['id'] ?>" <?= $budgetId === $v['id'] ? 'selected' : '' ?>><?= h($v['title']) ?></option>
            <?php endforeach; ?>
        </select>
        <noscript><button>Afficher</button></noscript>
    </form>
    <?php if ($editing): ?>
        <button type="button" class="text" aria-haspopup="dialog" aria-controls="edit-budget">Modifier la version</button>
    <?php endif; ?>
</div>
<small class="budget-screen"><?= h($period) ?></small>
<?php undatedNotice(count($project['undated']), $base, $chosenBudget['starts_on']
    ? '&start=' . $chosenBudget['starts_on'] . '&end=' . $chosenBudget['ends_on'] : ''); ?>
<?php if ($editing): ?>
    <?php require __DIR__ . '/budget-dialogs.php'; ?>
    <script src="?asset=calendar-js&amp;v=<?= APP_VERSION ?>" defer></script>
<?php endif; ?>
<?php if (!$sections): ?><p class="muted"><?= $project['items'] ? 'Aucun poste ne correspond à cette composition.' : 'Aucun poste pour le moment.' ?></p><?php endif; ?>
<?php foreach ($sections as $number => $section):
    $group = $section['family'];
    $title = $section['title'] ?? Budget::typeLabel($project['budget_types'], $number);
    $offbook = $group === 'offbook';
    $costs = $group === 'expense';
    $showQuotes = $costs || $group === 'income';
    $balanceSheet = $group === 'asset' || $group === 'liability';
    $actualLabel = $balanceSheet ? 'Solde' : ($costs ? 'Dépenses' : 'Collecté');
    $gap = $section['planned'] - $section['actual'] - $section['reserved'];
?>
<h3 id="budget-<?= $number ?>"><?= h($title) ?></h3>
<div class="table-wrap ledger-table">
    <table class="balance budget" aria-labelledby="budget-<?= $number ?>">
        <thead><tr>
            <th scope="col">Poste</th>
            <?php if (!$offbook): ?><th scope="col"><?= $actualLabel ?></th><?php endif; ?>
            <?php if ($showQuotes): ?><th scope="col">Devis</th><?php endif; ?>
            <th scope="col">Budget</th>
            <?php if (!$offbook): ?><th scope="col"><?= $costs ? 'Solde' : 'Écart' ?></th><?php endif; ?>
        </tr></thead>
        <tbody>
        <?php foreach ($section['rows'] as $line):
            $id = $line['id'];
            $name = h($line['display_name']);
            $kind = $line['kind'];
            $planned = $line['target'];
            $actual = $line['actual'];
            $difference = $planned - $actual - $line['reserved'];
            $edit = $base . 'budget-item&amp;target=' . $id . '&amp;edit=1&amp;budget=' . $budgetId;
            $history = $base . 'ops&amp;edit=1&amp;item=' . $id . '&amp;kind=';
            $filter = match ($kind) { 'expense' => 'cost', 'income' => 'revenue', default => $kind };
            $linked = $line['source'] !== 'movements';
            $url = $base . match ($line['source']) {
                'cash' => 'documents&amp;report=statement&amp;account=cash',
                'called', 'prepaid', 'unapplied' => 'ops&amp;item=' . $id,
                'receivables', 'payables' => 'documents&amp;report=' . $line['source'],
                default => ($kind === 'expense' ? 'spend' : 'budget-flow') . '&amp;target=' . $id,
            };
            $label = $linked ? 'Consulter' : ($kind === 'expense' ? 'Ajouter une dépense pour' : 'Ajouter un mouvement pour');
            $amountUrl = $linked ? $url : ($editing ? ($line['entries'] ? $history . $filter : '') : ($readOnly ? '' : $url));
            if ($line['source'] === 'called') $amountUrl .= '&amp;kind=revenue';
            $forecast = $line['planned'] !== null ? tableAmount($planned, true) : '—';
            $over = $line['planned'] !== null && (($costs && $difference < 0) || ($group === 'income' && $difference > 0));
        ?>
            <tr data-return-row="<?= $id ?>">
                <th scope="row">
                    <?php if ($offbook || $editing || ($readOnly && !$linked)): ?>
                        <span class="line-name"><?= $name ?></span>
                    <?php else: ?>
                        <a class="line-name" href="<?= $url ?>" aria-label="<?= $label ?> <?= $name ?>"><?= $name ?></a>
                    <?php endif; ?>
                    <?php if ($editing): ?><a class="pencil" href="<?= $edit ?>" aria-label="Modifier <?= $name ?>"><?php pencil(); ?></a><?php endif; ?>
                    <?php if (Budget::sign($kind) < 0): ?><small><?= Budget::TYPES[$kind] ?></small><?php endif; ?>
                </th>
                <?php if (!$offbook): ?><td>
                    <?php if ($amountUrl): ?>
                        <a href="<?= $amountUrl ?>" aria-label="<?= $actualLabel ?> pour <?= $name ?>"><?= tableAmount($actual, true) ?></a>
                    <?php else: ?><?= tableAmount($actual, true) ?><?php endif; ?>
                </td><?php endif; ?>
                <?php if ($showQuotes): ?>
                    <td><?php if ($kind === $group):
                        $newQuote = $costs ? 'quote&amp;target=' : 'claim&amp;kind=quote&amp;income_item=';
                        $quoteUrl = !$canManage ? $base . 'ops&amp;kind=quote&amp;item=' . $id : ($editing ? $history . 'quote' : $base . $newQuote . $id);
                    ?>
                        <a href="<?= $quoteUrl ?>" aria-label="Devis pour <?= $name ?>"><?= $line['quoted'] === null ? '—' : tableAmount($line['quoted'], true) ?></a>
                    <?php else: ?>—<?php endif; ?></td>
                <?php endif; ?>
                <td><?php if ($editing): ?><a href="<?= $edit ?>" aria-label="Budget de <?= $name ?>"><?= $forecast ?></a>
                    <?php else: ?><?= $forecast ?><?php endif; ?></td>
                <?php if (!$offbook): ?><td class="<?= $over ? 'over' : '' ?>"><?= $line['planned'] === null ? '—' : tableAmount($difference, true) ?></td><?php endif; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr>
            <th scope="row">Total</th>
            <?php if (!$offbook): ?><td><?= tableAmount($section['actual'], true) ?></td><?php endif; ?>
            <?php if ($showQuotes): ?><td><?= $section['quoted'] === null ? '—' : tableAmount($section['quoted'], true) ?></td><?php endif; ?>
            <td><?= tableAmount($section['planned'], true) ?></td>
            <?php if (!$offbook): ?><td><?= tableAmount($gap, true) ?></td><?php endif; ?>
        </tr></tfoot>
    </table>
</div>
<?php if ($costs && $section['reserved']): ?><small><?= tableAmount($section['reserved'], true) ?> réservés sur les devis acceptés, versements déduits.</small><?php endif; ?>
<?php if ($section['quoted'] === null): ?><small>Le cours OFDF manque pour au moins un devis accepté. Les montants concernés et leur total sont indisponibles.</small><?php endif; ?>
<?php if ($offbook): ?><small>Prévisions hors bilan et hors résultat, sans effet sur les liquidités.</small><?php endif; ?>
<?php endforeach; ?>
<?php if (!$layout['groups'] && !$automaticIncome && $incomeItems && $canManage && ($unallocated = $project['budget_received'] - array_sum(array_column($incomeItems, 'allocated'))) > 0): ?>
    <small class="budget-hint"><a href="<?= $base ?>ops&amp;edit=1&amp;kind=no-income-item"><?= tableAmount($unallocated, true) ?> encaissés sans poste de revenu ›</a></small>
<?php endif; ?>
<script src="?asset=return-js&amp;v=<?= APP_VERSION ?>" defer></script>
<?php if (isset($counts['income'], $counts['expense']) || ($counts['expense'] ?? 0) > 1 || ($counts['income'] ?? 0) > 1): ?>
    <h3>Prévisions</h3>
    <dl class="budget-summary">
        <?php if (isset($counts['income'])): ?><div><dt>Revenus nets</dt><dd><?= tableAmount($forecasts['income'], true) ?></dd></div><?php endif; ?>
        <?php if (isset($counts['expense'])): ?><div><dt>Charges nettes</dt><dd><?= tableAmount($forecasts['expense'], true) ?></dd></div><?php endif; ?>
        <?php if (isset($counts['income'], $counts['expense'])): ?>
            <div class="report-total"><dt>Résultat budgété</dt><dd><?= tableAmount($forecasts['income'] - $forecasts['expense'], true) ?></dd></div>
        <?php endif; ?>
    </dl>
<?php endif; ?>
<?php if ($sections && !$readOnly): ?>
    <small class="budget-hint"><?= $editing ? 'Touchez le crayon d’un poste ou son budget pour le modifier.'
        : 'Touchez un poste pour saisir un mouvement ou consulter son solde.' ?></small>
<?php endif; ?>
