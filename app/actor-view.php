<?php
declare(strict_types=1);

$income = $page === 'debitors';
$actorId = $selectedActor['id'];
$actorUrl = $base . $page . ($income ? '&amp;person=' : '&amp;provider=') . $actorId;
$actorEmail = $income && $canManage ? $projects->participantEmail($projectId, $actorId) : '';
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
$numbers = $actorDetail === 'quotes' ? [] : $projects->pieceNumbers($projectId);
$billPrefix = $income ? 'd' : 'f';
$preview = static function (string $type, int $id) use ($projectId, $actorId, $actorDetail): string {
    $origin = in_array($type, ['receive', 'spend'], true) ? 'statement' : 'register';
    return h(documentUrl($projectId, $type, $actorId, $id) . '&print=1&from=' . $origin . '&detail=' . $actorDetail);
};
$groups = [];
if ($actorDetail === 'quotes') {
    foreach ($quotes as $quote) $groups[$quote['state']][] = $quote;
} elseif ($actorDetail === 'paid') {
    $payments = $projects->paymentHistory($projectId, $income, $actorId);
    if ($payments) $groups[''] = $payments;
} else {
    $bills = $projects->matching($projectId, $income, actor: $actorId)['bills'];
    if ($actorDetail === 'due') {
        $groups = Projects::invoiceAging($bills, $today);
    } elseif ($bills) {
        usort($bills, static fn ($a, $b) => [$b['received_on'] ?? $b['created_on'], $b['id']]
            <=> [$a['received_on'] ?? $a['created_on'], $a['id']]);
        $groups[''] = $bills;
    }
}
?>
<section class="actor-sheet" aria-labelledby="actor-name">
    <div class="report-tools">
        <a href="<?= $base . $page ?>&amp;resume=1&amp;row=<?= $actorId ?><?= $selectedActor['archived'] ? '&amp;archived=1' : '' ?>">‹ <?= h($actorType) ?>s</a>
        <span class="muted">Base <?= h($currency) ?></span>
    </div>
    <h1 id="actor-name"><?= h($selectedActor['name']) ?></h1>
    <?php if (!$income): ?><div class="caption"><?= h($selectedActor['category']) ?></div><?php endif; ?>
    <?php if ($selectedActor['public_info']): ?><div class="contact-info"><?= h($selectedActor['public_info']) ?></div><?php endif; ?>
    <?php if ($actorEmail): ?><a href="mailto:<?= h($actorEmail) ?>"><?= h($actorEmail) ?></a><?php endif; ?>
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
        <?php if ($actorDetail === 'due'): ?>
            <span class="muted">Au <?= dayLabel($today) ?></span>
        <?php endif; ?>
    </div>
    <?php if (!$groups): ?>
        <p class="muted"><?= $empty ?></p>
    <?php elseif ($actorDetail === 'paid'): ?>
        <p class="muted">Solde de chaque facture après le paiement.</p>
        <div class="table-wrap">
            <table class="balance actor-ledger" aria-labelledby="actor-detail">
                <thead><tr><th>Paiement</th><th>Facture</th><th>Montant</th><th>Solde</th></tr></thead>
                <?php foreach ($payments as $payment):
                    $parts = $payment['allocations']; ?>
                <tbody>
                    <?php foreach ($parts as $i => $part): ?>
                    <tr>
                        <?php if (!$i): ?>
                            <th scope="rowgroup" rowspan="<?= count($parts) ?>">
                                <a href="<?= $preview($income ? 'receive' : 'spend', $payment['id']) ?>">
                                    <?= $payment['paid_on'] ? dayLabel($payment['paid_on']) : 'Sans date' ?>
                                    <small>n° <?= $numbers['m' . $payment['id']] ?> <?= h($payment['label']) ?></small>
                                </a>
                                <?php if (count($parts) > 1): ?><small>Total <?= tableAmount($payment['base_amount']) ?></small><?php endif; ?>
                                <?php if ($payment['currency'] !== $currency): ?><small><?= tableAmount($payment['amount']) ?> <?= h($payment['currency']) ?></small><?php endif; ?>
                                <?php if ($payment['discount_amount']): ?><small>Réduction <?= tableAmount($payment['discount_amount']) ?></small><?php endif; ?>
                                <?php if ($payment['exchange_difference']): ?><small>Variation de change <?= tableAmount($payment['exchange_difference']) ?></small><?php endif; ?>
                            </th>
                        <?php endif; ?>
                        <td><?php if ($part['bill']): ?>
                            <a href="<?= $preview($income ? 'claim' : 'invoice', $part['bill']) ?>">n° <?= $numbers[$billPrefix . $part['bill']] ?></a>
                        <?php else: ?><small>Non affecté</small><?php endif; ?></td>
                        <td><?= tableAmount($part['paid']) ?></td>
                        <td><?= $part['balance'] === null ? '—' : tableAmount($part['balance']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
                <?php endforeach; ?>
            </table>
        </div>
    <?php else:
        $isQuote = $actorDetail === 'quotes';
        $isAging = $actorDetail === 'due';
        $type = $income ? 'claim' : ($isQuote ? 'quote' : 'invoice');
    ?>
        <?php if ($isQuote && $missing): ?><p class="muted">Les devis sans cours OFDF sont exclus des totaux en <?= h($currency) ?>.</p><?php endif; ?>
        <div class="table-wrap">
            <table class="balance actor-ledger" aria-labelledby="actor-detail">
                <thead><tr>
                    <th><?= $isQuote ? 'Devis' : 'Facture' ?></th>
                    <th><?= $isAging ? 'Échéance' : 'Date' ?></th>
                    <th>Montant</th>
                    <?php if (!$isQuote): ?><th>Solde</th><?php endif; ?>
                </tr></thead>
                <?php foreach ($groups as $group => $rows): ?>
                <tbody>
                    <?php if ($group !== ''):
                        $amounts = array_filter(array_column($rows, $isQuote ? 'amount' : 'open'), 'is_int');
                    ?>
                        <tr class="actor-subtotal">
                            <th scope="rowgroup" colspan="<?= $isQuote ? 2 : 3 ?>"><?= h($group) ?></th>
                            <td><?= $amounts ? tableAmount(array_sum($amounts)) : '—' ?></td>
                        </tr>
                    <?php endif; ?>
                    <?php foreach ($rows as $row):
                        $number = $isQuote ? $row['id'] : ($numbers[$billPrefix . $row['id']] ?? null);
                        $date = $isQuote ? $row['date'] : ($isAging ? $row['due_on'] : ($row['received_on'] ?? $row['created_on']));
                        $original = $isQuote ? $row['original_currency'] : ($row['currency'] ?? $currency);
                    ?>
                        <tr>
                            <th scope="row">
                                <a href="<?= $preview($type, $row['id']) ?>">
                                    <?= $number ? 'n° ' . $number : h($charge) ?>
                                    <?php if ($row['label'] !== ''): ?><small><?= h($row['label']) ?></small><?php endif; ?>
                                </a>
                                <?php if (!$isQuote && !$isAging && $row['due_on']): ?><small>Échéance <?= dayLabel($row['due_on']) ?></small><?php endif; ?>
                            </th>
                            <td><?= $date ? dayLabel($date) : '—' ?></td>
                            <td>
                                <?= $row['amount'] === null ? '—' : tableAmount($row['amount']) ?>
                                <?php if ($original !== $currency): ?><small><?= tableAmount($row['original_amount']) ?> <?= h($original) ?></small><?php endif; ?>
                            </td>
                            <?php if (!$isQuote): ?><td><?= tableAmount($row['open']) ?></td><?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
                <?php endforeach; ?>
            </table>
        </div>
    <?php endif; ?>
</section>
