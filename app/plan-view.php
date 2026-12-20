<?php
declare(strict_types=1);

$url = $base . 'settings';
$chart = Chart::accounts($project);
$editingChart = $canManage && ($editing || ($error && input('action') === 'chart'));
$opening = $project['opening'];
$balances = $opening['balances'];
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
                placeholder="1000 - Liquidité : 500&#10;2800 - Capital : 500&#10;6000 - Logement"><?= h($submitted ? input('chart') : Chart::text($chart, $balances)) ?></textarea>
        </label>
        <div class="file-tools" data-editor="accounts-source" data-file="plan_comptable"></div>
        <small>Une ligne par compte. Le numéro détermine le type des nouveaux comptes. Les lignes omises restent inchangées.</small>
    </div>
    <div class="opening-help">
        <strong>Soldes initiaux · <?= h($currency) ?></strong>
        <small>Dans le même fichier, indiquez le montant après le nom du compte.</small>
        <code>1000 - Liquidité : 500<br>2800 - Capital : 500</code>
        <small>Uniquement pour les comptes d’actif et de passif. Un montant positif débite un actif ou crédite un passif. Un montant négatif inverse le sens. Les deux totaux doivent être égaux.</small>
        <small>Sans montant, le solde existant est conservé. Utilisez <b>: 0</b> pour l’effacer.</small>
        <label>Date d’ouverture<input type="date" name="opening_date" max="<?= $today ?>"
            value="<?= h($submitted ? input('opening_date') : ($opening['paid_on'] ?? min($today, $project['fiscal_start']))) ?>"></label>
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
    <?php if ($balances): ?>
        <small class="opening-summary">Soldes initiaux au <?= dayLabel($opening['paid_on']) ?> · <?= h($currency) ?> ·
            <a href="<?= $base ?>documents&amp;report=journal&amp;start=<?= $opening['paid_on'] ?>&amp;end=<?= $opening['paid_on'] ?>#opening">Écriture n° <?= $projects->pieceNumbers($projectId)['o' . $opening['id']] ?></a>
        </small>
    <?php endif; ?>
    <table class="balance chart-table<?= $balances ? ' with-opening' : '' ?>" aria-labelledby="report-title">
        <thead><tr><th>N°</th><th>Compte</th><?php if ($balances): ?><th class="initial-amount">Solde initial</th><?php endif; ?><th>Type</th></tr></thead>
        <tbody>
        <?php foreach ($chart as $key => $account): ?>
            <tr<?= isset($balances[$key]) ? ' class="has-initial"' : '' ?>><th scope="row"><?= h($account['code'] ?: '—') ?></th>
                <td>
                    <?php if ($canManage && $account['item']): ?>
                        <a href="<?= $base ?>budget-item&amp;from=plan&amp;target=<?= $account['item'] ?>"><?= h($account['name']) ?></a>
                    <?php else: ?><?= h($account['name']) ?><?php endif; ?>
                    <?php if (is_string($key)):
                        $sourceName = $account['item'] ? Budget::sourceLabel($key, $project['debtors']) : $account['name'];
                    ?>
                        <abbr class="chart-auto" title="Automatique · <?= h($sourceName) ?>"><?= $sourceName === $account['name'] ? 'Auto' : h($sourceName) ?></abbr>
                    <?php endif; ?>
                    <?php if (!$account['item'] && $canManage && $account['type'] && in_array($key, Budget::sources($account['family']), true)):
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
                <?php if ($balances): ?>
                    <td class="initial-amount"><?php if (isset($balances[$key])): ?>
                        <?= tableAmount(abs($balances[$key])) ?> <abbr title="<?= $balances[$key] > 0 ? 'Débit' : 'Crédit' ?>"><?= $balances[$key] > 0 ? 'D' : 'C' ?></abbr>
                    <?php endif; ?></td>
                <?php endif; ?>
                <td><?= h(Budget::typeLabel($project['budget_types'], $account['type'])) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php if ($canManage): ?>
        <small class="budget-hint">Touchez le nom d’un compte pour le modifier ou le supprimer s’il est inutilisé.</small>
    <?php endif; ?>
<?php endif; ?>
