<?php
declare(strict_types=1);

$income = $page === 'debitors';
$actorId = $selectedActor['id'];
$actorUrl = $base . $page . ($income ? '&amp;person=' : '&amp;provider=') . $actorId;
$actorEmail = $income && $canManage ? $projects->participantEmail($projectId, $actorId) : '';
$actorNotes = $canManage ? $projects->contactNotes($projectId, $actorId, $income) : '';
$hasInfo = !$income || $selectedActor['public_info'] !== '' || $actorEmail !== '';
$actorType = $income ? $debtor : $creditor;
$today = Rates::today();
$quotes = $projects->journal($project, 'quote', ($income ? 'd' : 'c') . $actorId, 0, '', 1, 0)['rows'];
$valued = array_filter(array_column($quotes, 'amount'), 'is_int');
$missing = count($quotes) - count($valued);
$summary = [
    'quotes' => ['Devisé', $missing && !$valued ? null : array_sum($valued)],
    'invoices' => ['Facturé', $selectedActor['total']],
    'paid' => [$income ? 'Encaissé' : 'Versé', $selectedActor[$income ? 'received' : 'paid']],
    'due' => ['Solde dû', $selectedActor['due']],
];
[$heading, $empty] = match ($actorDetail) {
    'quotes' => [$income ? 'Devis émis' : 'Devis reçus', 'Aucun devis.'],
    'invoices' => [$income ? 'Factures émises' : 'Factures reçues', 'Aucune facture.'],
    'paid' => [$income ? 'Encaissements' : 'Versements', 'Aucun paiement.'],
    'due' => ['Échéancier', $selectedActor['total'] === null ? 'Aucune facture.' : 'Toutes les factures sont réglées.'],
};
$isQuote = $actorDetail === 'quotes';
$isAging = $actorDetail === 'due';
$isPayment = $actorDetail === 'paid';
$numbers = $isQuote ? [] : $projects->pieceNumbers($projectId);
$billPrefix = $income ? 'd' : 'f';
$type = match (true) {
    $isPayment => $income ? 'receive' : 'spend',
    $income => 'claim',
    default => $isQuote ? 'quote' : 'invoice',
};
$originalAmount = static function (int $amount, string $code) use ($currency): string {
    return tableAmount($amount) . ($code === $currency ? '' : ' <span class="actor-currency">' . h($code) . '</span>');
};
$previewParams = '&print=1&from=' . ($isPayment ? 'statement' : 'register') . '&detail=' . $actorDetail;
$groups = [];
if ($isQuote) {
    foreach ($quotes as $quote) $groups[$quote['state']][] = $quote;
} elseif ($isPayment) {
    $payments = $projects->paymentHistory($projectId, $income, $actorId);
    if ($payments) $groups[''] = $payments;
} else {
    $bills = $projects->matching($projectId, $income, actor: $actorId)['bills'];
    if ($isAging) {
        $groups = Projects::invoiceAging($bills, $today);
    } elseif ($bills) {
        usort($bills, static fn ($a, $b) => [$b['received_on'] ?? $b['created_on'], $b['id']]
            <=> [$a['received_on'] ?? $a['created_on'], $a['id']]);
        $groups[''] = $bills;
    }
}
$mixed = false;
foreach ($groups as $rows) {
    foreach ($rows as $row) {
        if (($row['currency'] ?? $currency) !== $currency) {
            $mixed = true;
            break 2;
        }
    }
}
?>
<section class="actor-sheet" aria-labelledby="actor-name">
    <div class="report-tools">
        <a href="<?= $base . $page ?>&amp;resume=1&amp;row=<?= $actorId ?><?= $selectedActor['archived'] ? '&amp;archived=1' : '' ?>">‹ <?= h($actorType) ?>s</a>
        <span class="muted">Base <?= h($currency) ?></span>
    </div>
    <h1 id="actor-name"><?= h($selectedActor['name']) ?></h1>
    <?php if ($hasInfo || $actorNotes !== ''): ?>
        <details>
            <summary><?= !$hasInfo ? 'Notes et commentaires' : ($actorNotes !== '' ? 'Informations et notes' : 'Informations') ?></summary>
            <div>
                <?php if (!$income): ?><div class="caption"><?= h($selectedActor['category']) ?></div><?php endif; ?>
                <?php if ($selectedActor['public_info'] !== ''): ?><div class="contact-info"><?= h($selectedActor['public_info']) ?></div><?php endif; ?>
                <?php if ($actorEmail): ?><a href="mailto:<?= h($actorEmail) ?>"><?= h($actorEmail) ?></a><?php endif; ?>
                <?php if ($actorNotes !== ''): ?>
                    <div class="actor-notes">
                        <?php if ($hasInfo): ?><div class="caption">Notes et commentaires</div><?php endif; ?>
                        <div class="contact-info"><?= h($actorNotes) ?></div>
                    </div>
                <?php endif; ?>
            </div>
        </details>
    <?php endif; ?>
    <nav class="metrics" aria-label="Synthèse des montants">
        <?php foreach ($summary as $key => [$label, $value]): ?>
            <a href="<?= $actorUrl ?>&amp;detail=<?= $key ?>" <?= $key === $actorDetail ? 'aria-current="page"' : '' ?>>
                <span><?= $label ?></span>
                <strong><?= $value === null ? '—' : tableAmount($value) ?></strong>
                <?php if ($key === 'quotes' && $missing): ?><small><?= $missing ?> devis sans cours</small><?php endif; ?>
            </a>
        <?php endforeach; ?>
    </nav>
    <div class="actor-heading">
        <h2 id="actor-detail"><?= $heading ?></h2>
        <?php if ($isAging): ?>
            <span class="muted">Au <?= dayLabel($today) ?></span>
        <?php endif; ?>
    </div>
    <?php if (!$groups): ?>
        <p class="muted"><?= $empty ?></p>
    <?php else: ?>
        <?php if ($isQuote && $missing): ?><p class="muted">Les devis sans cours OFDF sont exclus du total en <?= h($currency) ?>.</p><?php endif; ?>
        <div class="table-wrap">
            <table class="balance actor-ledger" aria-labelledby="actor-detail">
                <thead><tr>
                    <?php if ($isPayment): ?>
                        <th>Date</th><th>Référence</th>
                    <?php else: ?>
                        <th><?= $isAging ? 'Référence' : ($isQuote ? 'Devis' : 'Facture') ?></th>
                        <th><?= $isAging ? 'Échéance' : 'Date' ?></th>
                    <?php endif; ?>
                    <th>Montant</th>
                    <?php if (!$isQuote): ?><th>Solde<?php if ($mixed): ?> <span class="actor-currency"><?= h($currency) ?></span><?php endif; ?></th><?php endif; ?>
                </tr></thead>
                <?php foreach ($groups as $group => $rows): ?>
                <tbody>
                    <?php if ($group !== ''):
                        $totals = [];
                        foreach ($rows as $row) {
                            $code = $isQuote ? $row['original_currency'] : $currency;
                            $totals[$code] = ($totals[$code] ?? 0) + ($isQuote ? $row['original_amount'] : $row['open']);
                        }
                    ?>
                        <tr class="actor-subtotal">
                            <th scope="rowgroup" colspan="<?= $isQuote ? 2 : 3 ?>"><?= h($group) ?></th>
                            <td><?= implode('<br>', array_map($originalAmount, $totals, array_keys($totals))) ?></td>
                        </tr>
                    <?php endif; ?>
                    <?php foreach ($rows as $row):
                        $url = h(documentUrl($projectId, $type, $actorId, $row['id']) . $previewParams);
                        $amount = $row['original_amount'] ?? $row['amount'];
                        $code = $row['original_currency'] ?? $row['currency'] ?? $currency;
                        if ($isPayment):
                            $balances = array_filter(array_column($row['allocations'], 'balance'), 'is_int');
                    ?>
                        <tr>
                            <th scope="row"><a href="<?= $url ?>"><?= $row['paid_on'] ? dayLabel($row['paid_on']) : 'Sans date' ?></a></th>
                            <td><a href="<?= $url ?>"># <?= $numbers['m' . $row['id']] ?></a></td>
                            <td><?= $originalAmount($amount, $code) ?></td>
                            <td><?= $balances ? tableAmount(array_sum($balances)) : '—' ?></td>
                        </tr>
                    <?php else:
                        $number = $isQuote ? $row['id'] : ($numbers[$billPrefix . $row['id']] ?? null);
                        $date = $isQuote ? $row['date'] : ($isAging ? $row['due_on'] : ($row['received_on'] ?? $row['created_on']));
                    ?>
                        <tr>
                            <th scope="row"><a href="<?= $url ?>"><?= $number === null ? '—' : '# ' . $number ?></a></th>
                            <td><?= $date ? dayLabel($date) : '—' ?></td>
                            <td><?= $originalAmount($amount, $code) ?></td>
                            <?php if (!$isQuote): ?><td><?= tableAmount($row['open']) ?></td><?php endif; ?>
                        </tr>
                    <?php endif;
                    endforeach; ?>
                </tbody>
                <?php endforeach; ?>
            </table>
        </div>
    <?php endif; ?>
</section>
