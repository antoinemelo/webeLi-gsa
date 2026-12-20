<?php
declare(strict_types=1);

// Les données de la pièce enregistrée déterminent les parties et le solde.
$issued = $page === 'claim';
$attached = $canManage && !$issued && $projects->attachment($projectId, $page, $documentId);
$quote = $page === 'quote' || $claimKind === 'quote';
$documentDate = $document['received_on'] ?? $document['created_on'];
$contact = $issued ? $participant : $project['providers'][$document['provider_id']];
$projectParty = ['name' => $project['name'], 'public_info' => ''];
$parties = $issued ? [$projectParty, $contact] : [$contact, $projectParty];
$heading = $quote ? ($issued ? 'Devis' : 'Devis reçu') : ($issued ? 'Facture' : 'Facture reçue');
$number = $quote ? $documentId : ($projects->pieceNumbers($projectId)[($issued ? 'd' : 'f') . $documentId] ?? null);
$caption = $document['label'] !== '' ? $document['label'] : ($issued ? $charge : ($quote ? 'Montant devisé' : 'Montant facturé'));
$paid = $quote ? 0 : $document['amount'] - $projects->matching($projectId, $issued)['bills'][$documentId]['open'];
$decisions = ['accepted' => 'Accepté', 'refused' => 'Refusé', 'pending' => 'En attente'];
$backUrl = '?p=' . $projectId . '&page=' . $formBack;
if (($_GET['from'] ?? '') === 'editor') {
    $backUrl = documentUrl($projectId, $page, $contact['id'], $documentId) . ($editing ? '&edit=1' : '')
        . (($_GET['return'] ?? '') === 'ops' ? '&from=ops' : '');
}
?>
<div class="report-tools">
    <a href="<?= h($backUrl) ?>">‹ <?= $fromStatement ? 'Extrait de compte' : 'Retour' ?></a>
    <?php if ($attached): ?>
        <a data-view-file aria-haspopup="dialog" data-title="<?= h($heading . ' · ' . $contact['name']) ?>"
           href="<?= h(documentUrl($projectId, $page, $contact['id'], $documentId)) ?>&amp;attachment=1">Voir le justificatif</a>
    <?php endif; ?>
    <button type="button" class="text" data-print><?php printLabel(); ?></button>
</div>
<article class="paper" aria-labelledby="paper-title">
    <div class="paper-heading">
        <h1 id="paper-title"><?= $heading ?><?php if ($number): ?> <span>n° <?= $number ?></span><?php endif; ?></h1>
        <?php if ($documentDate): ?>
            <time datetime="<?= h($documentDate) ?>"><?= h(dayLabel($documentDate)) ?></time>
        <?php endif; ?>
    </div>
    <div class="paper-parties">
        <?php foreach ($parties as $i => $party): ?>
            <div>
                <small><?= $i ? 'Destinataire' : 'Émetteur' ?></small>
                <strong><?= h($party['name']) ?></strong>
                <?php if ($party['public_info'] !== ''): ?>
                    <div class="contact-info"><?= h($party['public_info']) ?></div>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>
    <dl>
        <div><dt><?= h($caption) ?></dt><dd><?= units($document['amount']) ?></dd></div>
        <div class="paper-total"><dt>Total</dt><dd><?= units($document['amount']) ?> <?= h($document['currency'] ?? $currency) ?></dd></div>
        <?php if ($paid): ?>
            <div><dt><?= $issued ? 'Déjà réglé' : 'Déjà versé' ?></dt><dd><?= units($paid) ?></dd></div>
            <div class="paper-due"><dt>Reste à payer</dt><dd><?= units($document['amount'] - $paid) ?> <?= h($currency) ?></dd></div>
        <?php endif; ?>
    </dl>
    <?php if (!empty($document['rate_valid_on'])): ?>
        <small>Contre-valeur <?= tableAmount($document['base_amount']) ?> <?= h($currency) ?> · Cours OFDF du <?= h(dayLabel($document['rate_valid_on'])) ?></small>
    <?php endif; ?>
    <?php if ($quote): ?>
        <p><?= $decisions[$document['status']] ?></p>
    <?php elseif ($document['due_on']): ?>
        <p>Échéance du <?= h(dayLabel($document['due_on'])) ?></p>
    <?php endif; ?>
</article>
<script src="?asset=print-js&amp;v=<?= APP_VERSION ?>" defer></script>
<?php if ($attached) require __DIR__ . '/file-viewer.php'; ?>
