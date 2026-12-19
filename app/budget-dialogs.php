<?php
declare(strict_types=1);

foreach (['new' => 'Nouveau budget', 'edit' => 'Modifier la version'] as $mode => $caption):
    $new = $mode === 'new';
    $retry = $budgetError && input('mode') === $mode;
    $titleValue = $retry ? input('title') : ($new ? '' : $chosenBudget['title']);
    $startValue = $retry ? input('start') : ($chosenBudget['starts_on'] ?? $project['fiscal_start']);
    $endValue = $retry ? input('end') : ($chosenBudget['ends_on'] ?? $project['fiscal_end']);
?>
<dialog id="<?= $mode ?>-budget" class="sheet budget-sheet" aria-labelledby="<?= $mode ?>-heading">
    <form method="post">
        <?php actionField('budget-version'); ?>
        <input type="hidden" name="budget" value="<?= $budgetId ?>">
        <input type="hidden" name="mode" value="<?= $mode ?>">
        <div class="sheet-head">
            <h2 id="<?= $mode ?>-heading"><?= $caption ?></h2>
            <button type="button" class="text close" data-close aria-label="Fermer">×</button>
        </div>
        <div class="sheet-content stack">
            <?php if ($retry): ?><p role="alert"><?= h($error) ?></p><?php endif; ?>
            <label>Nom du budget<input name="title" maxlength="80" required value="<?= h($titleValue) ?>" placeholder="Ex. Budget révisé"></label>
            <div class="date-pair">
                <label>Date de début<input name="start" type="date" required value="<?= h($startValue) ?>"></label>
                <label>Date de fin<input name="end" type="date" required value="<?= h($endValue) ?>"></label>
            </div>
            <?php if ($new): ?>
                <label class="copy-budget"><input type="checkbox" name="copy" value="1" <?= !$retry || input('copy') === '1' ? 'checked' : '' ?>>
                    Reprendre les montants de « <?= h($chosenBudget['title']) ?> »</label>
                <small>Les montants pourront être modifiés indépendamment dans chaque budget.</small>
            <?php else: ?>
                <details class="delete-budget">
                    <summary>Supprimer cette version</summary>
                    <small>Les prévisions de « <?= h($chosenBudget['title']) ?> » seront effacées. Les comptes et les écritures seront conservés.
                    <?= count($versions) === 1 ? 'Un budget vide prendra sa place.' : '' ?></small>
                    <button form="delete-version" type="submit">Confirmer la suppression</button>
                </details>
            <?php endif; ?>
        </div>
        <div class="sheet-foot">
            <button type="button" class="text" data-close>Annuler</button>
            <button type="submit"><?= $new ? 'Créer le budget' : 'Enregistrer la version' ?></button>
        </div>
    </form>
</dialog>
<?php endforeach; ?>
<form hidden id="delete-version" method="post">
    <?php actionField('budget-version'); ?>
    <input type="hidden" name="budget" value="<?= $budgetId ?>">
    <input type="hidden" name="mode" value="edit">
    <input type="hidden" name="delete" value="1">
</form>
