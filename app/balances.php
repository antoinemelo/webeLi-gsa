<?php
declare(strict_types=1);

$dues = $page === 'debitors';
$title = $dues ? $debtor . 's' : $creditor . 's';
$entity = mb_strtolower($dues ? $debtor : $creditor);
$type = $dues ? 'participant' : 'provider';
$param = $dues ? 'person' : 'provider';
$listUrl = $base . $page;
$paymentKey = $dues ? 'received' : 'paid';
$invoiceHeading = $dues ? ($project['debtors'] === 'clients' ? 'Créances' : $charge) : 'Facturé';
$columns = [
    'name' => $dues ? $debtor : $creditor, $paymentKey => $dues ? 'Encaissé' : 'Versé',
    'total' => $invoiceHeading, 'due' => 'Dû', 'overdue' => 'Échu',
];
$resumeList = isset($_GET['resume']) && $_SERVER['REQUEST_METHOD'] === 'GET';
[$order, $descending] = ($resumeList || input('action') === 'search')
    ? ($_SESSION['sort'][$projectId][$page] ?? ['overdue', true]) : ['overdue', true];
$order = match ($order) {
    'fee' => 'total', 'remaining' => 'due', default => $order,
};
if (!$error && input('action') === 'search' && isset($columns[input('sort')])) {
    $order = input('sort');
    $descending = ($_GET['direction'] ?? '') === 'desc';
}
$_SESSION['sort'][$projectId][$page] = [$order, $descending];
$showAll = !$archived && ($resumeList ? ($_SESSION['lists'][$projectId][$page][3] ?? false) : ($_GET['show'] ?? '') === 'all');
$parties = $dues ? $project['people'] : $project['providers'];
$hiddenCount = count(array_filter($parties, static fn ($row) => !$row['archived'] && !$row['due']));
// La recherche et les fiches retirées incluent aussi les soldes nuls ou inconnus.
$all = $archived || $showAll || $search !== '' ? $parties : array_filter($parties, static fn ($row) => $row['due'] || $row['archived']);
$all = Projects::sortedParties($all, $order, $descending);
$listing = Projects::directory($all, $search, $resultPage, $size, $archived);
$returnRow = (int) ($_GET['row'] ?? 0);
if (!$archived && $returnRow > 0 && in_array($returnRow, array_column($all, 'id'), true)
    && !in_array($returnRow, array_column($listing['rows'], 'id'), true)) {
    // Un lien direct peut viser une autre page ou une fiche hors de la dernière recherche.
    if (!in_array($returnRow, array_column($listing['matched'], 'id'), true)) {
        $search = '';
        $listing = Projects::directory($all, '', 1, $size);
    }
    $pos = array_search($returnRow, array_column($listing['matched'], 'id'), true);
    if ($pos !== false && $size) {
        $listing = Projects::directory($all, $search, intdiv($pos, $size) + 1, $size);
    }
}
if (!$archived) $_SESSION['lists'][$projectId][$page] = [$search, $listing['page'], $size, $showAll];
$lines = $listing['rows'];
$canPay = !$readOnly && !$archived && !$editing;
$canCorrect = $editing && $canManage && !$archived;
$editDebtors = $dues && $canCorrect;
if ($editDebtors) {
    $_SESSION['debtor_list'][$projectId] = true;
}
$matched = $listing['matched'];
$toggleUrl = $listUrl . ($editing ? '&amp;edit=1' : '') . ($showAll ? '' : '&amp;show=all');
$listUrl .= ($editing ? '&amp;edit=1' : '') . ($archived ? '&amp;archived=1' : '') . ($showAll ? '&amp;show=all' : '');
?>
<div class="balance-heading party-heading">
    <h2 id="balance-title"><?= $title ?></h2>
    <?php if (!$archived && !$readOnly): ?>
        <form class="edit-mode" method="post" action="<?= $base . $page . ($editing ? '' : '&amp;edit=1') . ($showAll ? '&amp;show=all' : '') ?>">
            <?php actionField('search'); ?>
            <input type="hidden" name="q" value="<?= h($search) ?>">
            <input type="hidden" name="result_page" value="<?= $listing['page'] ?? 1 ?>">
            <button class="pencil" type="submit" aria-pressed="<?= $editing ? 'true' : 'false' ?>"
                aria-label="<?= 'Modifier les ' . mb_strtolower($title) ?>"><?php pencil(); ?></button>
        </form>
    <?php endif; ?>
    <?php if (!$archived && !$readOnly && ($canManage || $editing)): ?>
        <div class="party-actions">
            <?php if ($canManage): ?>
                <a href="<?= $base . ($dues ? 'claim&amp;kind=quote' : 'quote&amp;from=creditors') . ($editing ? '&amp;edit=1' : '') ?>">+ Devis</a>
            <?php endif; ?>
            <?php if ($editing): ?><a href="<?= $base . $type ?>&amp;edit=1">+ Ajouter</a><?php endif; ?>
        </div>
    <?php endif; ?>
</div>
<?php if (array_sum(array_column($all, 'archived')) || $archived): ?>
    <div class="list-tabs">
        <a href="<?= $base . $page ?>" <?= !$archived ? 'aria-current="page"' : '' ?>>Actifs</a>
        <a href="<?= $base . $page ?>&amp;archived=1" <?= $archived ? 'aria-current="page"' : '' ?>>Retirés</a>
    </div>
<?php endif; ?>
<?php if ($editDebtors): ?>
<div id="debtor-table" data-search="<?= h($search) ?>" data-page="<?= $listing['page'] ?>" data-size="<?= $size ?>">
<?php endif; ?>
<?php
$canToggle = !$archived && $search === '' && ($hiddenCount || $showAll);
searchControls($listUrl, $entity, $search, $size, (bool) $lines || $canToggle,
    sizeAction: $canToggle ? static function () use ($showAll, $hiddenCount, $toggleUrl) { ?>
        <button type="submit" class="balance-filter" formaction="<?= $toggleUrl ?>" aria-pressed="<?= $showAll ? 'true' : 'false' ?>">
            Fiches sans montant dû (<?= $hiddenCount ?>)
        </button>
    <?php } : null);
?>
<?php if ($canToggle && !$lines): ?><p class="muted">Aucun montant dû.</p><?php endif; ?>
<?php if ($lines): ?>
<form hidden method="post" id="party-sort" action="<?= $listUrl ?>">
    <?php actionField('search'); ?>
    <input type="hidden" name="q" value="<?= h($search) ?>">
    <input type="hidden" name="size" value="<?= $size ?>">
</form>
<div class="table-wrap ledger-table">
    <table class="balance <?= $page ?>" aria-labelledby="balance-title">
        <thead>
            <tr>
                <?php foreach ($columns as $column => $heading):
                    $active = $order === $column;
                    $nextDesc = $active ? !$descending : $column !== 'name'; ?>
                    <th scope="col" <?= $active ? 'aria-sort="' . ($descending ? 'descending' : 'ascending') . '"' : '' ?>
                        <?= $column === 'overdue' ? 'title="Part du montant dû dont l’échéance est dépassée"' : '' ?>>
                        <button class="sort-by" form="party-sort" name="sort" value="<?= $column ?>"
                            formaction="<?= $listUrl ?>&amp;direction=<?= $nextDesc ? 'desc' : 'asc' ?>"
                            title="Trier par ordre <?= $nextDesc ? 'décroissant' : 'croissant' ?>"><?= h($heading) ?></button>
                    </th>
                <?php endforeach; ?>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($lines as $line):
            $id = $line['id'];
            $name = h($line['name']);
            $path = $dues ? 'receive&amp;target=' : 'spend&amp;provider=';
            $actionLabel = $dues ? 'Encaisser pour' : 'Verser à';
            $overdueLabel = $dues ? 'Encaisser le montant échu pour' : 'Verser le montant échu à';
            $paid = $line[$paymentKey];
            $totalText = $line['total'] === null ? '—' : wholeUnits($line['total']);
            $dueText = $line['due'] === null ? '—' : wholeUnits($line['due']);
            $link = $base . $path . $id;
            $history = $base . 'ops&amp;edit=1&amp;party=' . ($dues ? 'd' : 'c') . $id . '&amp;kind=';
            $paymentEdit = $dues && $line['single_receipt']
                ? $base . 'receive&amp;doc=' . $line['single_receipt'] . '&amp;edit=1&amp;from=ops'
                : $history . ($dues ? 'receipt' : 'payment');
            $invoiceEdit = $dues && $line['single_invoice']
                ? h(documentUrl($projectId, 'claim', $id, $line['single_invoice'])) . '&amp;edit=1&amp;from=ops'
                : $history . ($dues ? 'billed' : 'invoice');
            $suffix = '&amp;' . $param . '=' . $id;
            $invoiceLink = $editing ? $invoiceEdit : $base . ($dues ? 'claim' : 'invoice') . $suffix;
        ?>
            <tr data-return-row="<?= $id ?>">
                <th scope="row">
                    <?php if ($readOnly || ($archived && !$canManage)): ?>
                        <?= $name ?>
                    <?php elseif ($archived && $canManage): ?>
                        <?= $name ?>
                        <form method="post" action="<?= $base . $type . $suffix ?>">
                            <?php actionField('archive'); ?>
                            <button class="text" name="archived" value="0">Réactiver</button>
                        </form>
                    <?php else: ?>
                        <?= $name ?>
                        <?php if ($editing && $canManage): ?>
                            <a class="pencil" href="<?= $base . $type . $suffix ?>&amp;edit=1" aria-label="Modifier <?= $name ?>"><?php pencil(); ?></a>
                        <?php endif; ?>
                    <?php endif; ?>
                </th>
                <td>
                    <?php if ($canCorrect && $paid): ?>
                        <a href="<?= $paymentEdit ?>" aria-label="<?= $dues ? 'Encaissements de' : 'Versements à' ?> <?= $name ?>"
                            <?php if ($editDebtors): ?>data-debtor-edit="receive-<?= $id ?>" aria-haspopup="dialog"<?php endif; ?>><?= wholeUnits($paid) ?></a>
                    <?php else: ?><?= wholeUnits($paid) ?><?php endif; ?>
                </td>
                <td>
                    <?php if (!$archived && $canManage && (!$editing || $line['total'] !== null)): ?>
                        <a href="<?= $invoiceLink ?>" aria-label="<?= $dues ? $charge : 'Factures' ?> de <?= $name ?>"
                            <?php if ($editDebtors): ?>data-debtor-edit="claim-<?= $id ?>" aria-haspopup="dialog"<?php endif; ?>><?= $totalText ?></a>
                    <?php else: ?><?= $totalText ?><?php endif; ?>
                </td>
                <td>
                    <?php if ($canPay && $line['due'] !== 0): ?>
                        <a href="<?= $link ?>" aria-label="<?= $actionLabel ?> <?= $name ?>"><?= $dueText ?></a>
                    <?php else: ?><?= $dueText ?><?php endif; ?>
                </td>
                <td class="<?= $line['overdue'] ? 'over' : '' ?>">
                    <?php if ($canPay && $line['overdue']): ?>
                        <a href="<?= $link ?>&amp;overdue=1" aria-label="<?= $overdueLabel ?> <?= $name ?>"><?= wholeUnits($line['overdue']) ?></a>
                    <?php else: ?><?= $line['overdue'] === null ? '—' : wholeUnits($line['overdue']) ?><?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
        <?php
        $sum = static fn (string $key): int => array_sum(array_column($matched, $key));
        $known = (bool) array_filter(array_column($matched, 'total'), 'is_int');
        $overdue = $sum('overdue');
        ?>
        <tfoot>
            <tr>
                <th scope="row">Total · <?= count($matched) ?></th>
                <td><?= wholeUnits($sum($paymentKey)) ?></td>
                <td><?= $known ? wholeUnits($sum('total')) : '—' ?></td>
                <td><?= $known ? wholeUnits($sum('due')) : '—' ?></td>
                <td class="<?= $overdue ? 'over' : '' ?>"><?= $known ? wholeUnits($overdue) : '—' ?></td>
            </tr>
        </tfoot>
    </table>
</div>
<?php pageControls($listUrl, $search, $size, $listing['page'], $listing['more']); ?>
<?php if (!$readOnly && !$archived): ?>
    <small class="budget-hint"><?= $editing ? 'Touchez un montant pour choisir le document à corriger ou un crayon pour modifier le nom.'
        : 'Sélectionner Dû ou Échu pour un ' . ($dues ? 'encaissement' : 'versement') . ', ' . $invoiceHeading . ' pour une facture.' ?></small>
    <?php if (($free = $sum($paymentKey) - $sum('applied')) > 0): ?>
        <small><a href="<?= $base ?>ops&amp;kind=<?= $dues ? 'receipt' : 'payment' ?>&amp;edit=1"><?= wholeUnits($free) ?> non affectés · Affecter un paiement ›</a></small>
    <?php endif; ?>
<?php endif; ?>
<?php endif; ?>
<?php if ($editDebtors): ?>
</div>
<dialog class="sheet debtor-sheet" aria-labelledby="debtor-title">
    <div class="sheet-head">
        <h2 id="debtor-title" tabindex="-1"></h2>
        <button type="button" class="text close" aria-label="Fermer">×</button>
    </div>
    <div class="sheet-content">
        <p role="alert" hidden></p>
        <div class="entry"></div>
    </div>
    <div class="sheet-foot" hidden>
        <button type="button" class="text">Annuler</button>
        <button type="submit" form="debtor-form">Enregistrer la modification</button>
    </div>
</dialog>
<div id="debtor-status" role="status"></div>
<script src="?calendar-js" defer></script>
<script src="?entry-js" defer></script>
<script src="?receipts-js" defer></script>
<?php endif; ?>
<script src="?return-js" defer></script>
