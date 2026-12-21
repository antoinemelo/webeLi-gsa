<?php
declare(strict_types=1);

// Les données de la pièce enregistrée déterminent les parties et le solde.
$issued = $page === 'claim';
$attached = $canManage && !$issued ? $projects->attachment($projectId, $page, $documentId) : null;
$quote = $page === 'quote' || $claimKind === 'quote';
$documentDate = $document['received_on'] ?? $document['created_on'];
$contact = $issued ? $participant : $project['providers'][$document['provider_id']];
$projectParty = ['name' => $issued ? Projects::issuerName($project) : $project['name'],
    'public_info' => $issued ? Projects::issuerInfo($project, $quote) : ''];
$parties = $issued ? [$projectParty, $contact] : [$contact, $projectParty];
$heading = $quote ? ($issued ? 'Devis' : 'Devis reçu') : ($issued ? 'Facture' : 'Facture reçue');
$baseAmount = $document['base_amount'] ?? $document['amount'];
if ($attached) {
    $fileSource = documentUrl($projectId, $page, $contact['id'], $documentId);
    $fileTitle = $heading . ' · ' . $contact['name'];
}
if ($sendable) {
    $number = $outgoing['number'];
    $paid = $outgoing['paid'];
    $discount = $outgoing['discount'];
    $exchange = $outgoing['exchange'];
} else {
    $number = $quote ? $documentId : ($projects->pieceNumbers($projectId)[($issued ? 'd' : 'f') . $documentId] ?? null);
    $bill = $quote ? [] : $projects->matching($projectId, $issued)['bills'][$documentId];
    $discount = $bill['discount'] ?? 0;
    $exchange = $bill['exchange'] ?? 0;
    $paid = $quote ? 0 : $baseAmount - $bill['open'] - $discount - $exchange;
}
$caption = $document['label'] !== '' ? $document['label'] : ($issued ? $charge : ($quote ? 'Montant devisé' : 'Montant facturé'));
$decisions = ['accepted' => 'Accepté', 'refused' => 'Refusé', 'pending' => 'En attente'];
$backUrl = '?p=' . $projectId . '&page=' . $formBack;
if (($_GET['from'] ?? '') === 'editor') {
    $backUrl = documentUrl($projectId, $page, $contact['id'], $documentId) . ($editing ? '&edit=1' : '')
        . (($_GET['return'] ?? '') === 'ops' ? '&from=ops' : '');
}
?>
<div class="report-tools">
    <a href="<?= h($backUrl) ?>">‹ <?= $fromActor ? 'Fiche récapitulative' : ($fromStatement ? 'Extrait de compte' : 'Retour') ?></a>
    <?php if ($attached): ?>
        <a class="file-button" data-view-file type="<?= h($attached['mime']) ?>" aria-haspopup="dialog" data-title="<?= h($fileTitle) ?>"
           href="<?= h($fileSource) ?>&amp;attachment=1"><?php appIcon('eye'); ?> Justificatif</a>
    <?php endif; ?>
    <?php if ($sendable): ?>
        <button class="file-button" type="button" aria-haspopup="dialog" aria-controls="send-document">
            <?php appIcon('paper-plane-tilt'); ?> Envoyer
        </button>
    <?php endif; ?>
    <button type="button" class="text" data-print><?php printLabel(); ?></button>
</div>
<?php if ($notice): ?><p role="status"><?= h($notice) ?></p><?php endif; ?>
<?php if ($sendable):
    $sendToken = bin2hex(random_bytes(16));
    $_SESSION['outgoing'][$sendToken] = $snapshot;
    $_SESSION['outgoing'] = array_slice($_SESSION['outgoing'], -16, null, true);
?>
    <dialog id="send-document" aria-labelledby="send-title" <?= ($_GET['send'] ?? '') === '1' ? 'data-open' : '' ?>>
        <h2 id="send-title"><?= $quote ? 'Envoyer le devis' : 'Envoyer la facture' ?></h2>
        <p class="caption"><?= h($outgoing['data']['title']) ?> · <?= h($outgoing['data']['total']) ?></p>
        <?php if ($error): ?><p role="alert"><?= h($error) ?></p><?php endif; ?>
        <form class="stack" method="post">
            <?php actionField('send-document'); ?>
            <input type="hidden" name="send_token" value="<?= $sendToken ?>">
            <div>Destinataire <strong><?= h($contact['name']) ?></strong><small><?= h($outgoing['recipient']) ?></small></div>
            <label>Message
                <textarea rows="4" maxlength="1500" name="message"><?= h($error ? input('message')
                    : "Bonjour,\n\nVoici votre " . ($quote ? 'devis' : 'facture') . " pour le projet « " . $project['name'] . " ».\n\nMeilleures salutations") ?></textarea>
            </label>
            <small><?= $outgoing['pdf'] ? 'Pièce jointe · ' . h($outgoing['filename'])
                : 'Le document sera inclus dans le courriel sans PDF pour conserver tous les caractères.' ?></small>
            <?php if ($local): ?><small>Essai local · Aucun courriel ne sera envoyé.</small><?php endif; ?>
            <div class="invite-actions">
                <button type="submit">Confirmer l’envoi</button>
                <button type="button" class="text" data-close>Annuler</button>
            </div>
        </form>
    </dialog>
    <script src="?asset=settings-js&amp;v=<?= APP_VERSION ?>" defer></script>
<?php endif; ?>
<article class="paper" aria-labelledby="paper-title">
    <div class="paper-heading">
        <h1 id="paper-title" aria-label="<?= $heading . ($number ? ' n° ' . $number : '') ?>"><?php
            if ($attached) {
                attachmentLink($fileSource, $attached['mime'], $fileTitle);
                [$kind, $direction] = explode(' ', $heading);
                echo '<span class="piece-type">', $kind, '</span> ', $direction;
            } else {
                echo $heading;
            }
            if ($number): ?> <span>n° <?= $number ?></span><?php endif; ?></h1>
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
            <div><dt><?= $issued ? 'Déjà réglé' : 'Déjà versé' ?></dt><dd><?= units($paid) ?> <?= h($currency) ?></dd></div>
            <?php if ($discount): ?><div><dt>Réduction <?= $issued ? 'accordée' : 'obtenue' ?></dt><dd><?= tableAmount($discount) ?> <?= h($currency) ?></dd></div><?php endif; ?>
            <?php if ($exchange): ?><div><dt>Variation de change</dt><dd><?= tableAmount($exchange) ?> <?= h($currency) ?></dd></div><?php endif; ?>
            <div class="paper-due"><dt>Reste à payer</dt><dd><?= units($baseAmount - $paid - $discount - $exchange) ?> <?= h($currency) ?></dd></div>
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
    <?php if ($issued && !$quote && $project['payment_details'] !== ''): ?>
        <section class="paper-payment">
            <h2>Coordonnées de paiement</h2>
            <div class="contact-info"><?= h($project['payment_details']) ?></div>
        </section>
    <?php endif; ?>
    <?php documentCounts($document, !$project['archived']); ?>
</article>
<script src="?asset=print-js&amp;v=<?= APP_VERSION ?>" defer></script>
<?php if ($attached) require __DIR__ . '/file-viewer.php'; ?>
