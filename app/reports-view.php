<?php
declare(strict_types=1);
require_once __DIR__ . '/Reports.php';
$report = is_string($_GET['report'] ?? null) ? $_GET['report'] : '';
$url = $base . 'documents';
if (!isset(Reports::TITLES[$report])) {
    $icons = [
        'quotes' => 'M5 3h10l4 4v14H5z M14 3v5h5 M8 12h8 M8 16h5',
        'invoices' => 'M5 3h14v18l-3-2-4 2-4-2-3 2V3z M8 8h8 M8 12h3 M15 12h1',
        'budget' => 'M4 4h16v16H4z M4 10h16 M4 15h16 M10 10v10',
        'balance' => 'M12 3v17 M6 20h12 M4 6h16 M6 6l-4 8h8L6 6 M18 6l-4 8h8l-4-8',
        'result' => 'M3 4v16h18 M7 15l4-5 3 2 6-7 M15 5h5v5',
        'trial' => 'M3 4h18v16H3z M3 9h18 M3 15h18 M11 9v11 M16 9v11',
        'journal' => 'M12 6Q8 3 2 5v14q6-2 10 1 4-3 10-1V5q-6-2-10 1v14',
        'statement' => 'M5 3h10l4 4v14H5z M14 3v5h5 M9 12h6 M9 16h6',
        'receivables' => 'M19 5L6 18 M6 7v11h11',
        'payables' => 'M5 19L18 6 M7 6h11v11',
    ];
    ?>
    <h2 id="report-heading">Documents</h2>
    <ul class="report-list" aria-labelledby="report-heading">
        <?php foreach (['quotes' => 'Devis', 'invoices' => 'Factures'] + Reports::TITLES as $key => $label): ?>
            <li><a href="<?= $url ?>&amp;report=<?= $key ?>">
                <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="<?= $icons[$key] ?>"/>
                </svg>
                <?= $label ?>
            </a></li>
        <?php endforeach; ?>
    </ul>
    <?php
    return;
}

function undatedNotice(int $count, string $base, string $query = ''): void
{
    if (!$count) return;
    ?>
    <small class="undated"><a href="<?= $base ?>documents&amp;report=journal&amp;undated=1<?= h($query) ?>">
        <?= countLabel($count, 'écriture') ?> sans date <?= $count === 1 ? 'exclue' : 'exclues' ?> du calcul ›
    </a></small>
    <?php
}

function periodFields(int $projectId, string $report, ?string $start, string $end, bool $edit = false): void
{
    ?>
    <form method="get" class="period-choice">
        <input type="hidden" name="p" value="<?= $projectId ?>">
        <input type="hidden" name="page" value="documents">
        <input type="hidden" name="report" value="<?= h($report) ?>">
        <?php if ($edit): ?><input type="hidden" name="edit" value="1"><?php endif; ?>
        <?php if ($start): ?>
            <label>Du<input type="date" name="start" value="<?= h($start) ?>" required></label>
        <?php endif; ?>
        <label><?= $start ? 'Au' : 'Bilan au' ?><input type="date" name="end" value="<?= h($end) ?>" required></label>
        <button type="submit">Afficher</button>
    </form>
    <small class="period-print"><?= $start ? 'Du ' . dayLabel($start) . ' au ' : 'Au ' ?><?= dayLabel($end) ?></small>
    <?php
}

function groupedSection(string $title, array $blocks, bool $grouped): void
{
    $total = 0;
    ?>
    <section class="report-section">
        <h3><?= h($title) ?></h3>
        <?php foreach ($blocks as $block):
            $subtotal = array_sum(array_column($block['rows'], 'value'));
            $total += $subtotal;
        ?>
            <?php if (!$grouped): ?>
                <dl><?php foreach ($block['rows'] as $row): ?>
                    <div><dt><?= h($row['name']) ?></dt><dd><?= tableAmount($row['value']) ?></dd></div>
                <?php endforeach; ?></dl>
                <?php continue; ?>
            <?php endif; ?>
            <details class="subtotal">
                <summary><span><?= h($block['title']) ?></span><strong><?= tableAmount($subtotal) ?></strong></summary>
                <dl><?php foreach ($block['rows'] as $row): ?>
                    <div><dt><?= h($row['name']) ?></dt><dd><?= tableAmount($row['value']) ?></dd></div>
                <?php endforeach; ?></dl>
            </details>
        <?php endforeach; ?>
        <dl><div class="report-total"><dt>Total · <?= h($title) ?></dt><dd><?= tableAmount($total) ?></dd></div></dl>
    </section>
    <?php
}

$composable = in_array($report, ['balance','result','budget','trial'], true);
$layout = $composable ? Chart::layout($project, $report) : null;
$account = is_string($_GET['account'] ?? null) ? $_GET['account'] : 'cash';
?>
<div class="report-tools">
    <a href="<?= $url ?>">‹ Documents</a>
    <?php if ($canManage && $report === 'budget'): ?>
        <button type="button" class="text" aria-haspopup="dialog" aria-controls="layout">Composer</button>
    <?php endif; ?>
    <button type="button" class="text" data-print><?php printLabel(); ?></button>
</div>
<article class="report" aria-labelledby="report-title">
    <?php if (!in_array($report, ['budget','journal'], true)): ?>
        <h2 id="report-title"><?= Reports::TITLES[$report] ?></h2>
        <?php if (!$datedReport): ?><small>Depuis le début du projet · <?= dayLabel($today) ?></small><?php endif; ?>
    <?php endif; ?>
    <?php if ($datedReport): ?>
        <script src="?asset=calendar-js&amp;v=<?= APP_VERSION ?>" defer></script>
        <?php if ($periodError): ?><p role="alert"><?= h($periodError) ?> Les dates de l’exercice sont affichées.</p><?php endif; ?>
        <?php if ($report !== 'journal'):
            periodFields($projectId, $report, $asOf ? null : $start, $end);
            $trial = Reports::trialBalance($projects, $project, $asOf ? null : $start, $end, $report === 'trial');
            undatedNotice(count($trial['undated']), $base, $asOf ? '' : $periodQuery);
            if ($trial['openings']): ?>
                <small><a href="<?= $base ?>documents&amp;report=journal&amp;undated=1<?= $asOf ? '' : h($periodQuery) ?>">
                    <?= countLabel($trial['openings'], $charge) ?> <?= $trial['openings'] === 1 ? 'initiale sans date incluse' : 'initiales sans date incluses' ?> dans le solde d’ouverture ›
                </a></small>
            <?php endif;
        endif; ?>
    <?php endif; ?>
    <?php if ($report === 'budget'):
        require __DIR__ . '/budget-view.php';
    elseif (in_array($report, ['balance','result'], true)):
        $grouped = Reports::groupedStatement($project, $trial, $report, $layout['groups']);
        groupedSection($layout['first'], $grouped['first'], (bool) $layout['groups']);
        groupedSection($layout['second'], $grouped['second'], (bool) $layout['groups']);
        if ($report === 'result'): ?>
            <dl><div class="report-total"><dt>Résultat de la période</dt><dd><?= tableAmount($grouped['result']) ?></dd></div></dl>
        <?php endif; ?>
    <?php elseif ($report === 'trial'):
        $blocks = $all = [];
        foreach ($trial['sections'] as $number => $rows) {
            $blocks[] = ['title' => Budget::typeLabel($project['budget_types'], $number), 'rows' => $rows];
            $all += $rows;
        }
        if ($layout['groups']) {
            $blocks = Chart::blocks($all, $layout['groups']);
        }
        ?>
        <div class="table-wrap">
            <table class="balance trial" aria-labelledby="report-title">
                <thead><tr>
                    <th scope="col">Compte</th><th scope="col">Solde initial</th><th scope="col">Débit</th><th scope="col">Crédit</th><th scope="col">Solde final</th>
                </tr></thead>
                <?php foreach ($blocks as $block): $accountsInGroup = $block['rows']; ?>
                    <tbody>
                        <tr class="trial-group"><th scope="rowgroup" colspan="5"><?= h($block['title']) ?></th></tr>
                        <?php foreach ($accountsInGroup as $line): ?>
                            <tr><th scope="row"><?= h($line['name']) ?></th>
                                <td><?= tableAmount($line['opening']) ?></td><td><?= tableAmount($line['debit']) ?></td><td><?= tableAmount($line['credit']) ?></td><td><?= tableAmount($line['balance']) ?></td></tr>
                        <?php endforeach; ?>
                        <?php if ($layout['groups']): ?>
                            <tr class="block-total"><th>Sous-total</th>
                            <?php foreach (['opening','debit','credit','balance'] as $key): ?>
                                <td><?= tableAmount(array_sum(array_column($accountsInGroup, $key))) ?></td>
                            <?php endforeach; ?>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                <?php endforeach; ?>
                <tfoot><tr><th scope="row">Total</th><td><?= tableAmount(array_sum(array_column($all, 'opening'))) ?></td><td><?= tableAmount($trial['debit']) ?></td><td><?= tableAmount($trial['credit']) ?></td>
                    <td><?= tableAmount(array_sum(array_column($all, 'balance'))) ?></td></tr></tfoot>
            </table>
        </div>
        <?php if (!$trial['sections']): ?><p class="muted">Aucun solde ni mouvement pour cette période.</p><?php endif; ?>
        <small>Solde final = solde initial + débit − crédit. Un solde négatif est créditeur. Les prévisions et les devis sont exclus.</small>
    <?php elseif ($report === 'journal'):
        require __DIR__ . '/book-view.php';
    elseif ($report === 'statement'): ?>
        <form method="get" class="statement-choice">
            <input type="hidden" name="p" value="<?= $projectId ?>">
            <input type="hidden" name="page" value="documents">
            <input type="hidden" name="report" value="statement">
            <?php if ($editing && $canManage): ?><input type="hidden" name="edit" value="1"><?php endif; ?>
            <select name="account" aria-label="Compte">
                <option value="cash">Liquidités</option>
                <?php foreach ([['d', $debtor, $project['people']], ['c', $creditor, $project['providers']]] as [$prefix, $label, $group]): ?>
                    <optgroup label="<?= $label ?>s">
                    <?php foreach ($group as $row): $key = $prefix . $row['id']; ?>
                        <option value="<?= $key ?>" <?= $account === $key ? 'selected' : '' ?>><?= h($row['name']) ?><?= $row['archived'] ? ' · retiré' : '' ?></option>
                    <?php endforeach; ?>
                    </optgroup>
                <?php endforeach; ?>
            </select>
            <button>Afficher</button>
        </form>
        <?php
        try {
            $statement = Reports::statement($projects, $project, $account);
        } catch (DomainException $e) {
            $statement = null;
        }
        ?>
        <?php if (!$statement): ?>
            <p role="alert">Compte indisponible.</p>
        <?php else: ?>
            <h3><?= h($statement['title']) ?></h3>
            <?php if ($statement['info'] !== ''): ?><small class="contact-info"><?= h($statement['info']) ?></small><?php endif; ?>
            <div class="table-wrap">
                <table class="balance statement">
                    <thead><tr><th>Libellé</th><th>Montant</th><th>Solde</th></tr></thead>
                    <tbody>
                    <?php $running = 0;
                    foreach ($statement['rows'] as $line):
                        [$date, $label, $amount, $id] = $line;
                        $running += $amount;
                        $piece = $line[4] ?? null;
                        $detail = $piece ? documentUrl($projectId, $piece, (int) substr($account, 1), $id)
                            . '&from=statement&account=' . $account : null;
                        $editable = $canManage && $editing && empty($statement['archived']);
                        if ($detail) $detail .= $editable ? '&edit=1&return=edit' : '&print=1';
                        if ($editable && ($line[5][0] ?? '') === 'o') {
                            $detail = '?p=' . $projectId . '&page=settings&report=plan&edit=1#accounts-source';
                        } elseif ($editable && isset($line[5])) {
                            $detail = '?p=' . $projectId . '&page=documents&report=journal&from=statement&edit=1&entry=' . $line[5]
                                . ($date ? '&start=' . $date . '&end=' . $date : '&undated=1') . '#correction';
                        } ?>
                        <tr><th scope="row"><?php if ($detail): ?><a href="<?= h($detail) ?>"><?php if ($editable) pencil(); ?><?= h($label) ?></a><?php else: ?><?= h($label) ?><?php endif; ?><small><?= $date ? dayLabel($date) : 'Sans date' ?></small></th>
                            <td><?= $amount > 0 ? '+' : '' ?><?= tableAmount($amount) ?></td><td><?= tableAmount($running) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                    <tfoot><tr><th colspan="2">Solde net</th><td><?= tableAmount($running) ?></td></tr></tfoot>
                </table>
            </div>
            <?php if ($statement['unassigned']): ?>
                <small>Le solde net inclut <?= tableAmount($statement['unassigned']) ?> de paiements non affectés. Les pièces correspondantes restent ouvertes.</small>
            <?php endif; ?>
        <?php endif; ?>
    <?php else:
        $receivable = $report === 'receivables';
        $rows = $receivable ? array_filter($project['people'], static fn ($row) => !$row['archived']) : $project['providers'];
        $total = $matched = $open = 0;
        ?>
        <div class="table-wrap">
            <table class="balance">
                <thead><tr><th><?= $receivable ? $debtor : $creditor ?></th><th><?= $receivable ? $charge : 'Facturé' ?></th>
                    <th>Affecté</th><th><?= $receivable ? 'À recevoir' : 'Dû' ?></th></tr></thead>
                <tbody>
                <?php foreach ($rows as $row):
                    $amount = $receivable ? $row['fee'] : $row['total'];
                    if (!$amount) { continue; }
                    $pending = $amount - $row['applied'];
                    $total += $amount;
                    $matched += $row['applied'];
                    $open += $pending; ?>
                    <tr><th scope="row"><?= h($row['name']) ?>
                        <?php if ($row['public_info'] !== ''): ?><small class="contact-info"><?= h($row['public_info']) ?></small><?php endif; ?>
                        </th><td><?= tableAmount($amount) ?></td>
                        <td><?= tableAmount($row['applied']) ?></td><td><?= tableAmount($pending) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot><tr><th>Total</th><td><?= tableAmount($total) ?></td><td><?= tableAmount($matched) ?></td><td><?= tableAmount($open) ?></td></tr></tfoot>
            </table>
        </div>
        <small>Seuls les paiements affectés réduisent le montant ouvert.</small>
    <?php endif; ?>
</article>
<?php if ($canManage && $composable): ?>
    <?php require __DIR__ . '/group-view.php'; ?>
    <script src="?asset=settings-js&amp;v=<?= APP_VERSION ?>" defer></script>
<?php endif; ?>
<script src="?asset=print-js&amp;v=<?= APP_VERSION ?>" defer></script>
