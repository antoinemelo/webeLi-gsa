<?php
declare(strict_types=1);
?>
<div class="entry">
<?php if ($page === 'settlement'):
    $sender = (int) ($document ? $document['sender'] : ($_GET['sender'] ?? 0));
    $recipient = (int) ($document ? $document['recipient'] : ($_GET['recipient'] ?? 0));
    $amount = $document['amount'] ?? 0;
    foreach ($sharing['suggestions'] as [$from, $to, $value]) {
        if (!$document && $sender === $from && $recipient === $to) {
            $amount = $value;
        }
    }
?>
    <h1><?= $document ? 'Modifier le remboursement' : 'Remboursement' ?></h1>
    <?php if ($amount): ?>
        <form class="stack" method="post">
            <?php actionField('settlement'); ?>
            <input type="hidden" name="request" value="<?= bin2hex(random_bytes(16)) ?>">
            <input type="hidden" name="sender" value="<?= $sender ?>">
            <input type="hidden" name="recipient" value="<?= $recipient ?>">
            <strong><?= h($members[$sender]) ?> → <?= h($members[$recipient]) ?></strong>
            <label>Montant<input name="amount" inputmode="decimal" required value="<?= h($error ? input('amount') : units($amount, true)) ?>"></label>
            <label>Date<input name="date" type="date" max="<?= $today ?>" required value="<?= h($error ? input('date') : ($document['paid_on'] ?? $today)) ?>"></label>
            <small><?= $sender && $recipient ? 'Entre personnes, sans effet sur les liquidités du projet.' : 'Le remboursement change les liquidités du projet.' ?> Le budget reste inchangé.</small>
            <button>Enregistrer le remboursement</button>
        </form>
    <?php else: ?><p>Ce remboursement n’est plus nécessaire.</p><?php endif; ?>
<?php else: ?>
    <h1>Avances comptables</h1>
    <h2>Qui doit quoi ?</h2>
    <?php if (!$sharing['suggestions']): ?><p class="muted">Aucun remboursement en attente.</p><?php endif; ?>
    <?php foreach ($sharing['suggestions'] as [$from, $to, $value]): ?>
        <a class="row" <?php if ($canManage): ?>href="<?= $base ?>settlement&amp;sender=<?= $from ?>&amp;recipient=<?= $to ?>"<?php endif; ?>>
            <div><?= h($members[$from]) ?> → <?= h($members[$to]) ?><?php if ($canManage): ?><small>Rembourser ›</small><?php endif; ?></div>
            <strong><?= units($value) ?></strong>
        </a>
    <?php endforeach; ?>
    <div class="table-wrap">
        <table class="balance">
            <thead><tr><th>Personne</th><th>Avancé</th><th>Part</th><th>Solde</th></tr></thead>
            <tbody>
                <?php foreach ($sharing['people'] as $row): ?>
                    <tr><th scope="row"><a href="<?= $base ?>ops&amp;party=m<?= $row['id'] ?>"><?= h($row['name']) ?></a></th>
                        <td><?= tableAmount($row['advanced']) ?></td><td><?= tableAmount($row['part']) ?></td>
                        <td><?= tableAmount($row['project'] + $row['peers']) ?></td></tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <small>Solde positif à recevoir, solde négatif à verser.</small>
    <a class="share-link" href="<?= $base ?>ops&amp;kind=shared">Dépenses et remboursements ›</a>
<?php endif; ?>
</div>
