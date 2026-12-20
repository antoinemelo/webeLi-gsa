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
    <a href="<?= $base . h($formBack) ?>">‹ Extrait de compte</a>
    <?php if ($canManage && empty($party['archived'])): ?>
        <a href="<?= $base . $page ?>&amp;doc=<?= $documentId ?>&amp;edit=1&amp;from=statement&amp;account=<?= h($statementAccount) ?>">Modifier</a>
    <?php endif; ?>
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
            <div><dt>Contre-valeur</dt><dd><?= units($document['base_amount']) ?> <?= h($currency) ?></dd></div>
        <?php endif; ?>
        <?php foreach ($links as $bill => $value): ?>
            <div><dt>Facture n° <?= $numbers[($income ? 'd' : 'f') . $bill] ?></dt><dd><?= units($value) ?> <?= h($currency) ?></dd></div>
        <?php endforeach; ?>
        <?php if ($party && ($rest = $document['base_amount'] - array_sum($links))): ?>
            <div><dt>Non affecté</dt><dd><?= units($rest) ?> <?= h($currency) ?></dd></div>
        <?php endif; ?>
    </dl>
</article>
<script src="?asset=print-js&amp;v=<?= APP_VERSION ?>" defer></script>
