<?php
declare(strict_types=1);

$version = $project['version'];
$current = $amounts[$forecastId] ?? null;
$forecastUrl = $base . 'budget-item&amp;target=' . $itemId . '&amp;budget=' . $budgetId
    . ($fromPlan ? '&amp;from=plan' . ($automatic ? '&amp;source=' . h($linkSource) : '') : ($fromOps ? '&amp;from=ops' : ''))
    . ($editing ? '&amp;edit=1' : '') . '&amp;forecast=';
$periodLabel = static fn (array $row): string => $row['starts_on']
    ? dayLabel($row['starts_on']) . ' – ' . dayLabel($row['ends_on']) : 'Toute la période';
?>
<input type="hidden" name="forecast" value="<?= $forecastId ?>">
<input type="hidden" name="forecast_revision" value="<?= h($error ? input('forecast_revision') : BudgetAmounts::revision($version, $amounts)) ?>">
<?php if ($amounts): ?>
    <div class="forecast-list" id="forecasts">
        <div>Montants du poste <strong><?= h($currency) ?></strong></div>
        <?php foreach ($amounts as $key => $row): ?>
            <a href="<?= $forecastUrl . $key ?>#forecasts" <?= $forecastId === $key ? 'aria-current="true"' : '' ?>>
                <span><?= h($periodLabel($row)) ?></span><strong><?= units($row['planned']) ?></strong>
            </a>
        <?php endforeach; ?>
        <a href="<?= $forecastUrl ?>0#forecasts" <?= !$forecastId ? 'aria-current="true"' : '' ?>>+ Ajouter un montant</a>
    </div>
<?php endif; ?>
<label>Montant du budget<input name="amount" placeholder="Facultatif" inputmode="decimal"
    value="<?= h($error ? input('amount') : ($current ? units($current['planned'], true) : '')) ?>"></label>
<label>Date de saisie<input name="date" type="date" max="<?= $today ?>"
    value="<?= h($error ? input('date') : ($current ? ($current['created_on'] ?? '') : $today)) ?>"></label>
<div class="date-pair">
    <label>Date de début<input name="start" type="date" value="<?= h($error ? input('start') : ($current['starts_on'] ?? '')) ?>"></label>
    <label>Date de fin<input name="end" type="date" value="<?= h($error ? input('end') : ($current['ends_on'] ?? '')) ?>"></label>
</div>
<small>Sans dates, le montant couvre toute la période du budget.
    <?php if ($version['starts_on']): ?>
        Seule la part du <?= dayLabel($version['starts_on']) ?> au <?= dayLabel($version['ends_on']) ?> est comptée, au prorata des jours.
    <?php endif; ?>
    <?php if ($current): ?>Videz le montant pour supprimer cette ligne.<?php endif; ?>
</small>
<?php if ($forecastOverlap): ?>
    <fieldset class="forecast-overlap">
        <legend>Chevauchement de périodes</legend>
        <input type="hidden" name="confirmation" value="<?= $forecastOverlap->confirmation ?>">
        <div role="alert">Le montant saisi recouvre <?= countLabel(count($forecastOverlap->conflicts), 'montant') ?>.</div>
        <?php foreach ($forecastOverlap->conflicts as $row):
            $kept = array_sum(array_column($row['remaining'], 2));
        ?>
            <small><?= h($periodLabel($row)) ?> · <?= units($row['planned']) ?> <?= h($currency) ?>
                <?php if ($kept): ?>· <?= units($kept) ?> conservés après remplacement<?php endif; ?>
                <?php if (!$row['starts_on']): ?>· sans dates, ce montant sera remplacé en entier<?php endif; ?>
            </small>
        <?php endforeach; ?>
        <div class="decisions">
            <label><input type="radio" name="overlap" value="add" required autofocus>Additionner</label>
            <label><input type="radio" name="overlap" value="replace" required>Remplacer</label>
        </div>
        <small>« Additionner » conserve les montants existants. « Remplacer » conserve au prorata les jours en dehors de la nouvelle période.</small>
    </fieldset>
<?php endif; ?>
