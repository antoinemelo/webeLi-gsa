<?php
declare(strict_types=1);

$submitted = ($error && input('action') !== 'delete-invoice') || !empty($rateRefreshed);
$statuses = ['pending' => 'En attente', 'accepted' => 'Accepté', 'refused' => 'Refusé'];
$amountValue = $submitted ? input('amount') : ($document ? units($document['amount'], true) : '');
$note = $submitted ? input('label') : ($document['label'] ?? '');
$decision = $submitted ? input('status') : ($document['status'] ?? 'pending');
$claim = $page === 'claim';
$isQuote = $page === 'quote' || ($claim && $claimKind === 'quote');
$chooseCurrency = $isQuote || $page === 'invoice';
$documentCode = $submitted && isset($_POST['currency']) ? input('currency') : ($document['currency'] ?? $currency);
$documentCodes = array_unique([...$project['currencies'], $document['currency'] ?? $currency]);
$contact = $claim ? $participant : $provider;
$number = $removal = null;
if (!$isQuote && $document) {
    if ($canManage && $contact && !$contact['archived']) {
        $removal = $projects->invoiceRemoval($projectId, $claim, $contact['id'], $documentId);
        $number = $removal['number'];
    } else {
        $number = $projects->pieceNumbers($projectId)[($claim ? 'd' : 'f') . $documentId] ?? null;
    }
}
$active = array_filter($claim ? $project['people'] : $project['providers'], static fn ($row) => !$row['archived']);
$partyKey = $claim ? 'person' : 'provider';
$chosen = $submitted ? (int) input($partyKey) : ($claim ? $personId : ($document['provider_id'] ?? $providerId));
$category = $submitted ? (int) input('target') : ($document['budget_id'] ?? $itemId ?: $provider['budget_id'] ?? 0);
?>
<div class="entry documents">
<?php if ($page === 'participant'): ?>
    <h1><?= ($participant ? 'Modifier le ' : 'Ajouter un ') . mb_strtolower($debtor) ?></h1>
    <form method="post" class="stack">
        <?php actionField('participant'); ?>
        <label>Nom<input name="name" required maxlength="100" value="<?= h($submitted ? input('name') : ($participant['name'] ?? '')) ?>"></label>
        <label>Adresse courriel<input type="email" name="email" required maxlength="254"
            value="<?= h($submitted || !$participant ? input('email') : $projects->participantEmail($projectId, $participant['id'])) ?>"></label>
        <?php if (!$participant): ?>
            <small><?= $charge ?> initiale de <?= wholeUnits($fee) ?>. Le crayon permet de la corriger.</small>
        <?php endif; ?>
        <?php contactFields($projects, $projectId, $participant, true, $error); ?>
        <button type="submit">Enregistrer le <?= mb_strtolower($debtor) ?></button>
    </form>
    <?php if ($participant): ?><?php withdrawalControl($participant['received'], $debtor, false); ?><?php endif; ?>
<?php elseif (!$active): ?>
    <p>Ajoutez d’abord un <?= mb_strtolower($claim ? $debtor : $creditor) ?>.</p>
    <a href="<?= $base . ($claim ? 'participant' : 'provider') ?>">+ Ajouter</a>
<?php else: ?>
    <?php if ($claim && $participant || !$claim && $provider): ?>
        <p class="caption"><?= h($claim ? $participant['name'] : $provider['name']) ?><?= $number ? ' · N° ' . $number : '' ?></p>
    <?php endif; ?>
    <div class="document-heading">
        <h1><?= $document ? 'Modifier' : 'Ajouter' ?> <?= $isQuote ? 'un devis' : 'une facture' ?></h1>
        <?php if ($document): ?>
            <a href="<?= h(documentUrl($projectId, $page, $chosen, $documentId)) ?>&amp;print=1&amp;from=<?= $fromRegister ? 'register&amp;side=' . $side : ($fromStatement ? 'statement' : 'editor') ?><?= $fromOps ? '&amp;return=ops' : '' ?><?= $editing ? '&amp;edit=1' : '' ?>"
                title="Version enregistrée"><?php printLabel(); ?></a>
        <?php endif; ?>
    </div>
    <?php if ($isQuote && !$document): ?>
        <a class="quote-history" href="<?= $base ?>ops&amp;kind=quote&amp;party=<?= $claim ? 'd' : 'c' ?><?= $chosen ?: '' ?><?= $editing ? '&amp;edit=1' : '' ?>">
            <?= $claim ? 'Devis émis' : 'Devis reçus' ?> ›
        </a>
    <?php endif; ?>
    <?php if ($page === 'invoice' && $provider): ?>
        <div class="doc-summary">
            <a href="<?= $base ?>ops&amp;kind=quote&amp;party=c<?= $providerId ?>"><small>Total devisé ›</small><strong><?= wholeUnits($provider['quoted']) ?></strong></a>
            <a href="<?= $base ?>ops&amp;kind=invoice&amp;party=c<?= $providerId ?>"><small>Total facturé ›</small><strong><?= $provider['total'] === null ? '—' : wholeUnits($provider['total']) ?></strong></a>
        </div>
    <?php endif; ?>
    <form method="post" class="stack document-form" id="document-form" <?= $claim ? '' : 'enctype="multipart/form-data"' ?>>
        <?php actionField($page); ?>
        <input type="hidden" name="request" value="<?= bin2hex(random_bytes(16)) ?>">
        <?php if (($claim && $participant) || ($page === 'invoice' && $provider)): ?>
            <input type="hidden" name="<?= $partyKey ?>" value="<?= $claim ? $personId : $providerId ?>">
        <?php else: ?>
            <label><?= $claim ? $debtor : $creditor ?>
                <select name="<?= $partyKey ?>" required>
                    <option value="">Choisir</option>
                    <?php foreach ($active as $row): ?>
                        <option value="<?= $row['id'] ?>" <?= $chosen === $row['id'] ? 'selected' : '' ?>><?= h($row['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        <?php endif; ?>
        <?php if ($claim): ?>
            <input type="hidden" name="kind" value="<?= h($claimKind) ?>">
            <?php if ($isQuote):
                $incomeItem = $submitted ? (int) input('income_item') : ($document ? $document['income_budget_id'] : $incomePost);
            ?>
                <?php if ($incomeItems || $automaticIncome): ?>
                    <label>Poste de revenu
                        <select name="income_item">
                            <option value=""><?= h($automaticIncome ?? 'Aucun') ?></option>
                            <?php foreach ($incomeItems as $row): ?>
                                <option value="<?= $row['id'] ?>" <?= $incomeItem === $row['id'] ? 'selected' : '' ?>><?= h($row['display_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                <?php endif; ?>
            <?php endif; ?>
        <?php else: ?>
            <label>Poste du budget
                <select name="target" <?= $page === 'quote' ? 'required' : '' ?>>
                    <option value=""><?= $page === 'quote' ? 'Choisir' : 'Poste de la fiche' ?></option>
                    <?php foreach ($expenseItems as $row): ?>
                        <option value="<?= $row['id'] ?>" <?= $row['id'] === $category ? 'selected' : '' ?>><?= h($row['display_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        <?php endif; ?>
        <div class="amount">
            <label><?= $isQuote ? 'Montant devisé' : 'Montant facturé' ?>
                <input required inputmode="decimal" name="amount" value="<?= h($amountValue) ?>">
            </label>
            <?php if ($chooseCurrency): ?>
                <label>Devise<select name="currency" required>
                    <?php foreach ($documentCodes as $choice): ?>
                        <option value="<?= h($choice) ?>" <?= $choice === $documentCode ? 'selected' : '' ?>><?= h($choice) ?></option>
                    <?php endforeach; ?>
                </select></label>
            <?php endif; ?>
        </div>
        <?php if (!$claim): ?>
            <label>Date de réception
                <input type="date" name="date" required max="<?= $today ?>"
                    value="<?= h($submitted && isset($_POST['date']) ? input('date') : ($document['received_on'] ?? $document['created_on'] ?? $today)) ?>">
            </label>
        <?php endif; ?>
        <?php if ($chooseCurrency && count($documentCodes) === 1): ?>
            <small>Vous pouvez activer d’autres devises dans la configuration du projet.</small>
        <?php elseif (!$claim): ?>
            <?php foreach (array_diff($documentCodes, [$currency]) as $choice): ?>
                <small class="fx fx-<?= h($choice) ?>">Conversion en <?= h($currency) ?> au cours OFDF de la date de réception ou au dernier cours antérieur disponible.</small>
            <?php endforeach; ?>
        <?php endif; ?>
        <label>Libellé<input name="label" maxlength="200" placeholder="Facultatif" value="<?= h($note) ?>"></label>
        <?php if (!$isQuote): ?>
            <label class="due-date">Échéance<input type="date" name="due" value="<?= h($submitted ? input('due') : ($document['due_on'] ?? '')) ?>"></label>
        <?php else: ?>
            <fieldset>
                <legend>Décision</legend>
                <div class="decisions">
                    <?php foreach ($statuses as $state => $title): ?>
                        <label><input type="radio" name="status" value="<?= $state ?>" <?= $state === $decision ? 'checked' : '' ?>><?= $title ?></label>
                    <?php endforeach; ?>
                </div>
                <?php if ($claim): ?><small>Un devis ne modifie pas le montant dû.</small><?php endif; ?>
            </fieldset>
        <?php endif; ?>
        <?php if (!$claim): ?><?php require __DIR__ . '/attachment-field.php'; ?><?php endif; ?>
        <button type="submit"><?= $isQuote ? 'Enregistrer le devis' : 'Enregistrer la facture' ?></button>
    </form>
    <?php if ($removal): ?>
        <details class="withdraw delete-invoice" <?= input('action') === 'delete-invoice' ? 'open' : '' ?>>
            <summary>Supprimer la facture</summary>
            <?php if ($removal['payments']): ?>
                <small>Suppression impossible. Ouvrez chaque paiement lié, choisissez « Non affecté » et enregistrez.</small>
                <?php foreach ($removal['payments'] as $paymentId => $reference): ?>
                    <a href="<?= $base . ($claim ? 'receive' : 'spend') ?>&amp;doc=<?= $paymentId ?>&amp;edit=1&amp;from=ops">
                        <?= $claim ? 'Encaissement' : 'Versement' ?> # <?= $reference ?> ›
                    </a>
                <?php endforeach; ?>
            <?php else: ?>
                <form method="post">
                    <?php actionField('delete-invoice'); ?>
                    <input type="hidden" name="revision" value="<?= $removal['revision'] ?>">
                    <strong><?= h($contact['name']) ?> · <?= tableAmount($document['amount']) ?> <?= h($document['currency'] ?? $currency) ?></strong>
                    <small><?= $removal['attached'] ? 'La facture et son justificatif seront définitivement supprimés.' : 'La facture sera définitivement supprimée.' ?>
                        <?php if ($number): ?>Le numéro # <?= $number ?> restera réservé.<?php endif; ?></small>
                    <button type="submit" name="confirm" value="delete">Confirmer la suppression</button>
                </form>
            <?php endif; ?>
        </details>
    <?php endif; ?>
    <?php if ($document) documentCounts($document); ?>
    <?php if (!empty($attached)) require __DIR__ . '/file-viewer.php'; ?>
<?php endif; ?>
</div>
