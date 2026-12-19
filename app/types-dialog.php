<?php
declare(strict_types=1);
?>
<dialog class="sheet type-sheet" id="types" aria-labelledby="types-heading">
    <form method="post" id="type-form">
        <?php actionField('budget-types'); ?>
        <div class="sheet-head">
            <h2 id="types-heading">Types de postes du budget</h2>
            <button type="button" class="text close" aria-label="Fermer" data-close>×</button>
        </div>
        <div class="sheet-content">
            <?php if ($typeError): ?><p role="alert"><?= h($error) ?></p><?php endif; ?>
            <div class="mode-tabs">
                <button type="button" class="text" aria-pressed="true" data-mode="fields">Formulaire</button>
                <button type="button" class="text" aria-pressed="false" data-mode="text">Texte</button>
            </div>
            <div id="type-fields">
                <small>Le numéro sert de préfixe aux nouveaux comptes. Les signes indiquent l’effet du débit et du crédit.</small>
                <?php foreach ($submittedTypes ?? $project['budget_types'] as $number => $type):
                    $prefix = (string) ($type['prefix'] ?? $number);
                ?>
                    <div class="type-setting">
                        <input name="type_prefix_<?= $number ?>" aria-label="Numéro du type <?= h($prefix) ?>" required inputmode="numeric"
                            pattern="[1-9][0-9]{0,11}" maxlength="12" value="<?= h($prefix) ?>">
                        <input name="type_name_<?= $number ?>" aria-label="Nom du type <?= h($prefix) ?>"
                            required maxlength="64" value="<?= h($type['name']) ?>">
                        <select name="type_family_<?= $number ?>" aria-label="Fonctionnement du type <?= h($prefix) ?>">
                            <?php foreach (Budget::BEHAVIORS as $family => $label): ?>
                                <option value="<?= $family ?>" <?= $type['family'] === $family ? 'selected' : '' ?>><?= $label ?></option>
                            <?php endforeach; ?>
                        </select>
                        <label class="deposit"><input type="checkbox" name="type_negative_<?= $number ?>" value="1"
                            aria-label="Autoriser les postes négatifs du type <?= h($prefix) ?>" <?= $type['negative'] ? 'checked' : '' ?>>Négatif autorisé</label>
                    </div>
                <?php endforeach; ?>
            </div>
            <div id="type-text" hidden>
                <small>Gardez les neuf lignes dans le même ordre. Chaque ligne contient le numéro, le nom, le fonctionnement et l’autorisation des postes négatifs.</small>
                <textarea class="source-text" id="types-source" rows="11" aria-label="Types en texte" spellcheck="false"></textarea>
                <div class="file-tools" data-editor="types-source" data-file="types"></div>
                <small>Fonctionnements possibles · actif, passif, revenu, charge, hors comptabilité. Terminez par oui ou non.</small>
                <p role="alert" hidden></p>
            </div>
        </div>
        <div class="sheet-foot">
            <button type="button" class="text" data-close>Annuler</button>
            <button type="submit">Enregistrer les types</button>
        </div>
    </form>
</dialog>
