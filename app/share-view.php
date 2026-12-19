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
    <h1>Partage des frais</h1>
    <?php if ($canManage): ?>
        <p>Dans une dépense, choisissez qui a payé. Cochez les personnes concernées pour partager le montant, ou laissez le projet rembourser l’avance.</p>
    <?php endif; ?>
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
                        <td><?= units($row['advanced']) ?></td><td><?= units($row['part']) ?></td>
                        <td><?= units($row['project'] + $row['peers']) ?></td></tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <small>Solde positif à recevoir, solde négatif à verser.</small>
    <a class="share-link" href="<?= $base ?>ops&amp;kind=shared">Dépenses et remboursements ›</a>
    <?php if (!$readOnly && $canManage):
        $included = array_column($sharing['people'], 'participant_id');
    ?>
        <details class="first-invoice" <?= $error ? 'open' : '' ?>>
            <summary>+ Ajouter une personne</summary>
            <form method="post" class="stack">
                <?php actionField('member'); ?>
                <label><?= $debtor ?>
                    <select name="person">
                        <option value="0">Autre personne</option>
                        <?php foreach ($project['people'] as $person): ?>
                            <?php if (!$person['archived'] && !in_array($person['id'], $included, true)): ?>
                                <option value="<?= $person['id'] ?>"><?= h($person['name']) ?></option>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="other-name">Nom<input maxlength="100" name="name" value="<?= h(input('name')) ?>"></label>
                <small>Cette liste sert au partage des frais. Les invitations se gèrent dans la configuration du projet.</small>
                <button>Ajouter au partage</button>
            </form>
        </details>
    <?php endif; ?>
<?php endif; ?>
</div>
