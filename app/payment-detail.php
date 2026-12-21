<?php
declare(strict_types=1);

$income = $page === 'receive';
$party = $income ? array_column($project['people'], null, 'id')[$document['participant_id']]
    : ($project['providers'][$document['provider_id']] ?? null);
$title = $income ? 'Encaissement' : ($party ? 'Versement' : ($page === 'spend' ? 'Dépense' : 'Mouvement'));
$numbers = $projects->pieceNumbers($projectId);
$links = $party ? ($projects->matching($projectId, $income)['links'][$documentId] ?? []) : [];
$post = array_column($project['items'], 'display_name', 'id')[$document['budget_id'] ?? $document['income_budget_id']] ?? '';
?>
<div class="report-tools">
    <a href="<?= $base . h($formBack) ?>">‹ <?= $fromActor ? 'Fiche récapitulative' : 'Extrait de compte' ?></a>
    <button type="button" class="text" data-print><?php printLabel(); ?></button>
</div>
<article class="paper" aria-labelledby="paper-title">
    <div class="paper-heading">
        <h1 id="paper-title"><?= $title ?> <span>n° <?= $numbers['m' . $documentId] ?></span></h1>
        <time><?= $document['paid_on'] ? dayLabel($document['paid_on']) : 'Sans date' ?></time>
    </div>
    <p><?= h($project['name']) ?><?= $party ? ' · ' . h($party['name']) : '' ?></p>
    <?php if ($post): ?><small><?= h($post) ?></small><?php endif; ?>
    <dl>
        <div class="paper-total"><dt><?= h($document['label'] ?: $title) ?></dt><dd><?= units($document['amount']) ?> <?= h($document['currency']) ?></dd></div>
        <?php if ($document['currency'] !== $currency): ?>
            <div><dt>Contre-valeur<?php if ($document['rate_valid_on']): ?><small>Cours OFDF du <?= h(dayLabel($document['rate_valid_on'])) ?></small><?php endif; ?></dt><dd><?= units($document['base_amount']) ?> <?= h($currency) ?></dd></div>
        <?php endif; ?>
        <?php foreach ($links as $bill => $value):
            $reference = 'Facture n° ' . $numbers[($income ? 'd' : 'f') . $bill]; ?>
            <div>
                <dt>
                    <?php if ($fromActor): ?>
                        <a href="<?= h(documentUrl($projectId, $income ? 'claim' : 'invoice', $party['id'], $bill)) ?>&amp;print=1&amp;from=register&amp;detail=paid"><?= $reference ?></a>
                    <?php else: ?><?= $reference ?><?php endif; ?>
                </dt>
                <dd><?= units($value) ?> <?= h($currency) ?></dd>
            </div>
        <?php endforeach; ?>
        <?php if ($document['discount_amount']): ?>
            <div><dt><?= $income ? 'Réduction accordée' : 'Réduction obtenue' ?></dt><dd><?= tableAmount($document['discount_amount']) ?> <?= h($currency) ?></dd></div>
        <?php endif; ?>
        <?php if ($document['exchange_difference']): ?>
            <div><dt>Variation de change</dt><dd><?= tableAmount($document['exchange_difference']) ?> <?= h($currency) ?></dd></div>
        <?php endif; ?>
        <?php if ($party && ($rest = $document['settled_amount'] - array_sum($links))): ?>
            <div><dt>Non affecté</dt><dd><?= units($rest) ?> <?= h($currency) ?></dd></div>
        <?php endif; ?>
    </dl>
</article>
<script src="?asset=print-js&amp;v=<?= APP_VERSION ?>" defer></script>
