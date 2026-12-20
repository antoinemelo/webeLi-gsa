<?php
declare(strict_types=1);

$docUrl = $base . ($register ? 'documents&amp;report=' . $reportKey . '&amp;side=' . $side : 'ops');
if ($register) $editing = false;
$filterUrl = $docUrl . '&amp;resume=1' . ($editing ? '&amp;edit=1' : '');
$whoId = (int) substr($partyFilter, 1);
$debtorFilter = str_starts_with($partyFilter, 'd');
$creditorFilter = str_starts_with($partyFilter, 'c');
$customer = $debtorFilter && $whoId ? '&amp;person=' . $whoId : '';
$company = $creditorFilter && $whoId ? '&amp;provider=' . $whoId : '';
$selectedItem = array_column($project['items'], null, 'id')[$postFilter] ?? null;
$budgetParam = ($selectedItem['kind'] ?? '') === 'expense' ? '&amp;target=' . $postFilter : '';
$revenueParam = ($selectedItem['kind'] ?? '') === 'income' && $selectedItem['source'] === 'movements' ? '&amp;income_item=' . $postFilter : '';
$types = ['' => 'Tous les types', 'budget' => 'Budget', 'quote' => 'Devis',
    'invoice' => 'Factures', 'receipt' => 'Encaissements', 'cost' => 'Toutes les dépenses', 'expense' => 'Dépenses sans tiers',
    'payment' => 'Versements', 'settlement' => 'Remboursements', 'shared' => 'Avances comptables', 'manual' => 'Écritures manuelles'];
if ($incomeItems || $automaticIncome) {
    $types['revenue'] = 'Revenus par poste';
    if (!$automaticIncome) $types['no-income-item'] = 'Encaissements sans poste';
}
foreach (Budget::FLOWS as $kindName) {
    if (Budget::items($project, $kindName)) {
        $types[$kindName] = $kindName === 'income' ? 'Revenus sans ' . mb_strtolower($debtor) : Budget::TYPES[$kindName];
    }
}
?>
<?php if ($register): ?>
    <div class="report-tools"><a href="<?= $base ?>documents">‹ Documents</a></div>
    <div class="register-header">
        <h2 id="operations-title"><?= $kind === 'quote' ? 'Devis' : 'Factures' ?></h2>
        <div class="list-tabs" role="group" aria-label="Sens du document">
            <?php foreach (['' => 'Tous', 'd' => 'Émis', 'c' => 'Reçus'] as $key => $label): ?>
                <a href="<?= $base ?>documents&amp;report=<?= $reportKey ?>&amp;side=<?= $key ?>"
                    <?= $side === $key ? 'aria-current="page"' : '' ?>><?= $kind === 'quote' ? $label : ['' => 'Toutes', 'd' => 'Émises', 'c' => 'Reçues'][$key] ?></a>
            <?php endforeach; ?>
        </div>
    </div>
<?php else: ?>
<div class="balance-heading">
    <h2 id="operations-title">Opérations</h2>
    <?php if ($canManage && !$editing): ?>
            <details class="new-doc">
                <summary>+ Nouveau</summary>
                <div>
                    <section data-side="d" <?= $creditorFilter ? 'hidden' : '' ?>>
                        <h3><?= $debtor ?>s</h3>
                        <a data-param="target" href="<?= $base ?>receive<?= ($customer ? '&amp;target=' . $whoId : '') . $revenueParam ?>&amp;from=ops">Encaissement</a>
                        <a data-param="person" href="<?= $base ?>claim<?= $customer ?>&amp;kind=invoice&amp;from=ops">Facture émise</a>
                        <a data-param="person" href="<?= $base ?>claim<?= $customer . $revenueParam ?>&amp;kind=quote&amp;from=ops">Devis émis</a>
                    </section>
                    <section data-side="c" <?= $debtorFilter ? 'hidden' : '' ?>>
                        <h3><?= $creditor ?>s</h3>
                        <a data-param="provider" href="<?= $base ?>spend<?= $company . $budgetParam ?>&amp;from=ops">Dépense ou versement</a>
                        <a data-param="provider" href="<?= $base ?>invoice<?= $company . $budgetParam ?>&amp;from=ops">Facture reçue</a>
                        <a data-param="provider" href="<?= $base ?>quote<?= $company . $budgetParam ?>&amp;from=ops">Devis reçu</a>
                    </section>
                    <section data-side="project" <?= $debtorFilter || $creditorFilter ? 'hidden' : '' ?>>
                        <?php if ($selectedItem && $selectedItem['source'] === 'movements' && in_array($selectedItem['kind'], Budget::FLOWS, true)): ?>
                            <a href="<?= $base ?>budget-flow&amp;target=<?= $postFilter ?>&amp;from=ops"><?= Budget::TYPES[$selectedItem['kind']] ?></a>
                        <?php endif; ?>
                        <a href="<?= $base ?>budget-item&amp;from=ops">Poste du budget</a>
                    </section>
                </div>
            </details>
    <?php endif; ?>
</div>
<?php endif; ?>
<script src="?asset=return-js&amp;v=<?= APP_VERSION ?>" defer></script>
<?php
$entity = $register ? ($kind === 'invoice' ? 'facture' : 'devis') : 'opération';
searchControls($filterUrl, $entity, $search, $size, (bool) $listing['rows'],
    $register ? null : static function () use ($kind, $types, $partyFilter, $debtor, $creditor, $project, $postFilter, $sharing) { ?>
    <div class="doc-filters">
        <select name="kind" aria-label="Type de document">
            <?php foreach ($types as $code => $title): ?>
                <option value="<?= $code ?>" <?= $kind === $code ? 'selected' : '' ?>><?= $title ?></option>
            <?php endforeach; ?>
        </select>
        <select name="party" aria-label="Personne ou entreprise">
            <option value="">Tout le monde</option>
            <option value="d" <?= $partyFilter === 'd' ? 'selected' : '' ?>>Tous les <?= mb_strtolower($debtor) ?>s</option>
            <option value="c" <?= $partyFilter === 'c' ? 'selected' : '' ?>>Tous les <?= mb_strtolower($creditor) ?>s</option>
            <?php foreach ([['d', $debtor . 's', $project['people']], ['c', $creditor . 's', $project['providers']],
                ['m', 'Avances comptables', $sharing['people']]] as [$prefix, $title, $group]): ?>
                <optgroup label="<?= $title ?>">
                    <?php foreach ($group as $row): $key = $prefix . $row['id']; ?>
                        <option value="<?= $key ?>" <?= $partyFilter === $key ? 'selected' : '' ?>><?= h($row['name']) ?><?= empty($row['archived']) ? '' : ' · retiré' ?></option>
                    <?php endforeach; ?>
                </optgroup>
            <?php endforeach; ?>
        </select>
        <select name="item" aria-label="Poste du budget">
            <option value="0">Tous les postes</option>
            <?php foreach ($project['items'] as $row): ?>
                <option value="<?= $row['id'] ?>" <?= $postFilter === $row['id'] ? 'selected' : '' ?>><?= h($row['display_name']) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
<?php }, static function () use ($listing, $entity) { ?>
    <small class="op-count"><?= $entity === 'devis' ? $listing['count'] . ' devis' : countLabel($listing['count'], $entity) ?></small>
<?php }); ?>
<?php if (!$register && ($editing || $kind || $partyFilter || $postFilter || $search)): ?>
<div class="doc-options">
    <?php if ($editing): ?><small>Sélectionnez une ligne à corriger.</small><?php endif; ?>
    <?php if ($kind || $partyFilter || $postFilter || $search): ?>
        <a href="<?= $docUrl . ($editing ? '&amp;edit=1' : '') ?>">Tout effacer</a>
    <?php endif; ?>
</div>
<?php endif; ?>
<?php if ($listing['rows']): ?>
<div class="journal table-wrap">
    <table class="ops-table" aria-labelledby="operations-title">
        <thead>
            <tr>
            <?php foreach (Projects::OPERATION_COLUMNS as $column => $heading):
                $active = $opsOrder === $column;
                $nextDesc = $active ? !$opsDescending : in_array($column, ['date', 'amount'], true); ?>
                <th scope="col" <?= $active ? 'aria-sort="' . ($opsDescending ? 'descending' : 'ascending') . '"' : '' ?>>
                <?php if ($debtorPanel): ?>
                    <?= $heading ?>
                <?php else: ?>
                    <button class="sort-by" form="list-search" name="sort" value="<?= $column ?>"
                        formaction="<?= $filterUrl ?>&amp;direction=<?= $nextDesc ? 'desc' : 'asc' ?>"
                        title="Trier par ordre <?= $nextDesc ? 'décroissant' : 'croissant' ?>"><?= $heading ?></button>
                <?php endif; ?>
                </th>
            <?php endforeach; ?>
            </tr>
        </thead>
    <?php foreach ($listing['rows'] as $index => $row):
        $editable = $canManage && $row['edit'];
        $direct = $register || ($editable && $editing);
        $editUrl = $base . h($row['edit']) . ($editing || $row['type'] === 'manual' ? '&amp;edit=1' : '') . '&amp;from=ops';
        if ($register) $editUrl = $base . h($row['source']) . '&amp;print=1&amp;from=register&amp;side=' . $side;
        $label = $row['label'] !== $row['name'] ? $row['label'] : '';
        $invoice = $row['invoiceStatus'];
        $invoiceLabel = match ($invoice) {
            'open' => 'Facture ouverte', 'overdue' => 'Facture échue', 'paid' => 'Facture réglée', default => '',
        };
        $tooltip = implode(' · ', array_filter([$row['name'], $direct && $invoice ? $label : '',
            $invoice || $row['assigned'] || $row['decision'] ? $row['state'] : '',
            $row['attached'] ? 'Justificatif joint' : '']));
        $description = implode(' · ', array_filter([$label, $row['details']], 'strlen'));
        $more = implode(' · ', array_filter([$row['post'] !== $row['name'] ? $row['post'] : '',
            $row['accountingDate'] ? 'Date comptable ' . dayLabel($row['accountingDate']) : '',
            $invoice === 'paid' || $row['assigned'] ? '' : $row['state']]));
    ?>
        <tbody class="document">
            <tr class="doc-line">
                <th scope="row">
                    <?php if ($direct): ?>
                        <a class="op-trigger" href="<?= $editUrl ?>" title="<?= h($tooltip) ?>"><?php if (!$register) pencil(); ?><span class="op-name"><?= h($row['name']) ?></span></a>
                    <?php else: ?>
                        <details><summary class="op-trigger" aria-controls="op-info-<?= $index ?>" title="<?= h($tooltip) ?>"><span class="op-name"><?= h($row['name']) ?></span></summary></details>
                    <?php endif; ?>
                </th>
                <td class="doc-kind<?= $invoice ? ' invoice-kind' : '' ?>">
                    <?php if ($invoice): ?><span class="invoice-short" aria-hidden="true">Fact.</span><span class="invoice-full">Facture</span> <?= str_ends_with($row['title'], 'émise') ? 'émise' : 'reçue' ?>
                    <?php else: ?><?= h($row['title']) ?><?php endif; ?>
                    <?php if ($row['number'] || $invoice): ?>
                        <span class="op-number"><?= $row['number'] ? '#' . $row['number'] : '' ?>
                            <?php if ($invoice): ?>
                                <span class="op-invoice <?= $invoice ?>" role="img" aria-label="<?= $invoiceLabel ?>" title="<?= h($row['state']) ?>"></span>
                            <?php endif; ?>
                            <?php if ($row['assigned']): ?>
                                <span class="op-matched" role="img" aria-label="Lettré" title="Lettré">é</span>
                            <?php endif; ?>
                            <?php if ($row['decision']): ?>
                                <svg class="op-decision <?= h($row['decision']) ?>" role="img" aria-label="<?= h($row['state']) ?>" viewBox="0 0 12 12">
                                    <title><?= h($row['state']) ?></title>
                                    <circle cx="6" cy="6" r="5" fill="currentColor"/>
                                </svg>
                            <?php endif; ?>
                            <?php if ($row['attached']): ?>
                                <a class="view-file" href="<?= $base . h($row['source']) ?>&amp;attachment=1"
                                    aria-label="Ouvrir le justificatif · <?= h($row['name']) ?>" aria-haspopup="dialog">
                                <svg class="op-file" role="img" aria-label="Justificatif joint" viewBox="0 0 20 20"
                                    fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">
                                    <title>Justificatif joint</title>
                                    <path d="M4 2h8l4 4v12H4z M12 2v5h4 M7 10h6 M7 13h5"/>
                                </svg>
                                </a>
                            <?php endif; ?>
                        </span>
                    <?php endif; ?>
                    <?php if ($direct && $label && (!$invoice || $debtorPanel)): ?><small><?= h($label) ?></small><?php endif; ?>
                </td>
                <td<?= $invoice ? ' title="' . ($row['date'] ? 'Échéance de paiement' : 'Sans échéance') . '"' : '' ?>>
                    <?php if ($row['date']): ?><time datetime="<?= h($row['date']) ?>"><?= dayLabel($row['date']) ?></time><?php else: ?>—<?php endif; ?>
                </td>
                <td>
                    <?php if ($row['amount'] === null): ?>
                        <span title="Cours OFDF indisponible">—</span>
                    <?php else: ?>
                        <strong><?= tableAmount($row['amount'], true) ?></strong>
                    <?php endif; ?>
                </td>
            </tr>
            <?php if (!$direct): ?>
                <tr class="op-details" id="op-info-<?= $index ?>">
                    <td colspan="4" class="movement-info">
                        <div class="op-full-name" hidden><?= h($row['name']) ?></div>
                        <?php if ($description !== ''): ?><div><?= h($description) ?></div><?php endif; ?>
                        <?php if ($row['amount'] !== null && $row['amount'] % 100): ?>
                            <small>Montant exact · <?= tableAmount($row['amount']) ?></small>
                        <?php endif; ?>
                        <?php if ($more !== ''): ?><small><?= h($more) ?></small><?php endif; ?>
                        <?php if ($row['info'] !== ''): ?><small class="contact-info"><?= h($row['info']) ?></small><?php endif; ?>
                        <?php if ($canManage && $row['amount'] === null && $row['date']): ?>
                            <form method="post" action="<?= $filterUrl ?>">
                                <?php actionField('refresh-rate'); ?>
                                <button class="text" name="refresh_rate" value="<?= h($row['date']) ?>">Mettre à jour le cours OFDF</button>
                            </form>
                        <?php endif; ?>
                        <?php if ($editable): ?>
                            <a class="doc-edit" href="<?= $editUrl ?>"><?php pencil(); ?> Modifier</a>
                            <?php if (in_array($row['type'], ['invoice', 'quote'], true)): ?>
                                <a class="doc-edit" href="<?= $base . h($row['edit']) ?>&amp;print=1&amp;from=ops"><?php printLabel(); ?></a>
                            <?php endif; ?>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endif; ?>
        </tbody>
    <?php endforeach; ?>
    </table>
</div>
<?php endif; ?>
<?php pageControls($filterUrl, $search, $size, $listing['page'], $listing['more']); ?>
<?php if (array_filter(array_column($listing['rows'], 'attached'))): ?>
<dialog class="file-viewer" aria-labelledby="file-title">
    <div class="viewer-toolbar">
        <strong id="file-title">Justificatif</strong>
        <a download aria-label="Télécharger" title="Télécharger"><?php appIcon('download-simple'); ?></a>
        <button type="button" data-close aria-label="Fermer le justificatif" autofocus><?php appIcon('x'); ?></button>
    </div>
    <div class="viewer-page"></div>
    <div class="viewer-toolbar" data-pages hidden>
        <button type="button" data-prev aria-label="Page précédente"><?php appIcon('caret-left'); ?></button>
        <output aria-live="polite"></output>
        <button type="button" data-next aria-label="Page suivante"><?php appIcon('caret-right'); ?></button>
    </div>
</dialog>
<script src="?asset=viewer-js&amp;v=<?= APP_VERSION ?>" defer></script>
<?php endif; ?>
