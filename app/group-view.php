<?php
declare(strict_types=1);
?>
<dialog class="sheet" id="layout" aria-labelledby="layout-title">
    <form method="post">
        <?php actionField('layout'); ?>
        <div class="sheet-head">
            <h2 id="layout-title">Composition · <?= h(Reports::TITLES[$report]) ?></h2>
            <button type="button" class="text close" aria-label="Fermer" data-close>×</button>
        </div>
        <div class="sheet-content stack">
            <?php if ($layoutError): ?><p role="alert"><?= h($error) ?></p><?php endif; ?>
            <?php if (in_array($report, ['balance', 'result'], true)): ?>
                <div class="title-pair">
                    <label>Premier titre<input name="first_title" maxlength="60" value="<?= h($layoutError ? input('first_title') : $layout['first']) ?>"></label>
                    <label>Second titre<input name="second_title" maxlength="60" value="<?= h($layoutError ? input('second_title') : $layout['second']) ?>"></label>
                </div>
            <?php endif; ?>
            <div>
                <label>Rubriques dans l’ordre d’affichage
                    <textarea id="layout-source" name="groups" class="source-text" rows="7" spellcheck="false"
                        placeholder="<?= $report === 'result' ? 'Ventes : 3000-3900' : 'Liquidités : 1000;1010-1050' ?>"><?= h($layoutError ? input('groups') : $layout['text']) ?></textarea>
                </label>
                <div class="file-tools" data-editor="layout-source" data-file="<?= $report ?>"></div>
                <small>Une rubrique par ligne. Le type du compte détermine sa section. Le premier regroupement correspondant l’emporte.
                    <?= $report === 'budget' ? 'Seuls les comptes sélectionnés figurent dans le budget et ses totaux. Laissez le champ vide pour afficher tous les postes.'
                        : 'Les autres comptes restent sous « Autres comptes ».' ?></small>
            </div>
            <details class="chart-reference">
                <summary>Consulter les numéros du plan</summary>
                <?php foreach (Chart::accounts($project) as $account): ?>
                    <?php if ($account['code']): ?><small><?= h($account['label']) ?></small><?php endif; ?>
                <?php endforeach; ?>
                <?php if (!$project['codes']): ?><small>Aucun numéro attribué. Ouvrez le plan comptable pour en ajouter.</small><?php endif; ?>
            </details>
            <?php if (isset($project['layouts'][$report])): ?>
                <button type="submit" class="text" name="reset" value="1" formnovalidate>Reprendre la composition du plan</button>
            <?php else: ?>
                <small>Les regroupements du plan sont proposés par défaut. Enregistrer personnalise uniquement ce document.</small>
            <?php endif; ?>
        </div>
        <div class="sheet-foot">
            <button class="text" type="button" data-close>Annuler</button>
            <button type="submit">Enregistrer la composition</button>
        </div>
    </form>
</dialog>
