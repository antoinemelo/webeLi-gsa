<?php
declare(strict_types=1);

$url = $base . 'settings';
$chart = Chart::accounts($project);
$editingChart = $canManage && ($editing || ($error && input('action') === 'chart'));
$groups = Chart::groups($project['groups_text'], $project['codes']);
?>
<div class="balance-heading">
    <h2 id="report-title">Plan comptable</h2>
    <?php if ($canManage): ?>
        <a class="pencil" aria-label="<?= $editingChart ? 'Fermer l’édition' : 'Modifier le plan comptable' ?>"
            href="<?= $url ?>&amp;report=plan<?= $editingChart ? '' : '&amp;edit=1' ?>"><?php pencil(); ?></a>
        <?php if (!$editingChart): ?><a href="<?= $base ?>budget-item&amp;from=plan">+ Compte</a><?php endif; ?>
    <?php endif; ?>
</div>
<?php if ($editingChart):
    $submitted = $error && input('action') === 'chart';
?>
<form method="post" class="stack chart-editor">
    <?php actionField('chart'); ?>
    <input type="hidden" name="revision" value="<?= h($submitted ? input('revision') : Chart::revision($project)) ?>">
    <div>
        <label>Comptes
            <textarea id="accounts-source" class="source-text" name="chart" spellcheck="false" rows="9"
                placeholder="1000 - Caisse&#10;6000 - Logement"><?= h($submitted ? input('chart') : Chart::text($chart)) ?></textarea>
        </label>
        <div class="file-tools" data-editor="accounts-source" data-file="plan_comptable"></div>
        <small>Une ligne par compte, par exemple <b>6000 - Logement</b>. Ajoutez un numéro devant le tiret d’un poste existant. Retirez seulement le numéro pour l’effacer. Les lignes omises restent inchangées.</small>
        <small>Le début du numéro détermine le type des nouveaux comptes. Ils sont créés sans budget. « Caisse » suit les liquidités du projet.</small>
    </div>
    <details class="chart-reference">
        <summary>Numéroter les comptes automatiques</summary>
        <?php foreach ($chart as $key => $account):
            if ($account['item']) continue;
            $value = $submitted && is_string($_POST['automatic'][$key] ?? null) ? $_POST['automatic'][$key] : $account['code'];
        ?>
            <label><?= h($account['name']) ?><input name="automatic[<?= h((string) $key) ?>]" value="<?= h($value) ?>"
                inputmode="numeric" pattern="[1-9][0-9]{0,11}" maxlength="12" placeholder="N°"></label>
        <?php endforeach; ?>
    </details>
    <div>
        <label>Regroupements
            <textarea id="groups-source" name="groups" class="source-text" spellcheck="false" rows="5"
                placeholder="Liquidités : 1000;1010-1050"><?= h($submitted ? input('groups') : $project['groups_text']) ?></textarea>
        </label>
        <div class="file-tools" data-editor="groups-source" data-file="totaux"></div>
        <small>Une rubrique par ligne, par exemple <b>Liquidités : 1000;1010-1050</b>. Les virgules et les points-virgules séparent les numéros ou intervalles. Placez la règle la plus précise en premier.</small>
    </div>
    <div class="sheet-foot">
        <a href="<?= $url ?>&amp;report=plan">Annuler</a>
        <button type="submit">Enregistrer le plan</button>
    </div>
</form>
<?php else: ?>
    <?php if ($canManage): ?>
        <div class="plan-actions">
            <a href="<?= $url ?>&amp;report=plan&amp;edit=1">Modifier en texte</a>
        </div>
    <?php endif; ?>
    <?php if ($groups): ?>
        <h3>Regroupements</h3>
        <dl class="group-list">
            <?php foreach ($groups as $group): ?>
                <div><dt><?= h($group['title']) ?><small><?= h($group['expression']) ?></small></dt>
                    <dd><?= h(countLabel(count($group['keys']), 'Compte')) ?></dd></div>
            <?php endforeach; ?>
        </dl>
    <?php endif; ?>
    <table class="balance chart-table" aria-labelledby="report-title">
        <thead><tr><th>N°</th><th>Compte</th><th>Type</th></tr></thead>
        <tbody>
        <?php foreach ($chart as $key => $account): ?>
            <tr><th scope="row"><?= h($account['code'] ?: '—') ?></th>
                <td>
                    <?php if ($canManage && $account['item']): ?>
                        <a href="<?= $base ?>budget-item&amp;from=plan&amp;target=<?= $account['item'] ?>"><?= h($account['name']) ?></a>
                    <?php else: ?><?= h($account['name']) ?><?php endif; ?>
                    <?php if (!$account['item']): ?><small>Automatique</small><?php endif; ?>
                    <?php if ($account['item'] && is_string($key)):
                        $sourceName = Budget::sourceLabel($key, $project['debtors']);
                    ?>
                        <small><?= $sourceName === $account['name'] ? 'Automatique' : h($sourceName) . ' · automatique' ?></small>
                    <?php elseif ($canManage && $account['type'] && in_array($key, Budget::sources($account['family']), true)):
                        $assign = $base . 'budget-item&amp;from=plan&amp;source=' . $key;
                    ?>
                        <details class="assign-account">
                            <summary>Attribuer</summary>
                            <?php foreach (Budget::items($project, $account['family']) as $target):
                                if ($target['entries'] || isset($project['manual_net'][$target['id']])) continue;
                            ?>
                                <a href="<?= $assign ?>&amp;target=<?= $target['id'] ?>"><?= h($target['display_name']) ?></a>
                            <?php endforeach; ?>
                            <a href="<?= $assign ?>">+ Nouveau compte</a>
                        </details>
                    <?php endif; ?>
                </td>
                <td><?= h(Budget::typeLabel($project['budget_types'], $account['type'])) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php if ($canManage): ?>
        <small class="budget-hint">Touchez le nom d’un compte pour le modifier ou le supprimer s’il est inutilisé.</small>
    <?php endif; ?>
<?php endif; ?>
