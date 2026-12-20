<?php
declare(strict_types=1);
$income = $page === 'receive';
$submitted = $error || !empty($rateRefreshed) || isset($paymentGap);
$switchOrigin = $fromOps ? '&amp;from=ops' : match ($origin) {
    'overview' => '&amp;from=overview',
    'debitors' => '&amp;from=debitors&amp;person=' . ($receivedFor ?: $personId),
    default => '',
};
$flow = $page === 'budget-flow';
$balanceFlow = $flow && in_array(Budget::group($flowKind), ['asset', 'liability'], true);
$incomeItem = $submitted ? (int) input('income_item') : ($document['income_budget_id'] ?? (int) ($_GET['income_item'] ?? 0));
$target = $submitted ? (int) input('target') : (int) ($document['participant_id'] ?? $document['budget_id'] ?? $_GET['target'] ?? $provider['budget_id'] ?? 0);
$company = $submitted ? (int) input('provider') : ($document['provider_id'] ?? $providerId);
if ($fixedParty) {
    if ($income) $target = $fixedParty['id'];
    else $company = $fixedParty['id'];
}
$amount = $submitted ? input('amount') : ($document ? units($document['amount'], true) : '');
$label = $submitted ? input('label') : ($document['label'] ?? $provider['category'] ?? '');
if ($income && $label === 'Participation') {
    $label = $charge;
}
$code = $submitted ? input('currency') : ($document['currency'] ?? $currency);
$codes = array_unique([...$project['currencies'], $document['currency'] ?? $currency]);
$match = $submitted ? input('match') : ($document['match'] ?? 'none');
$payer = $submitted ? (int) input('payer') : (int) ($document['payer_id'] ?? 0);
$bills = $flow ? [] : $projects->matching($projectId, $income, $documentId)['bills'];
$numbers = $bills ? $projects->pieceNumbers($projectId) : [];
$clients = array_column($project['people'], null, 'id');
$options = [];
if ($income) {
    foreach ($clients as $row) {
        if (!$row['archived']) {
            $left = $row['due'];
            $options[$row['id']] = $row['name'] . ($left ? ' · reste ' . units($left) : '');
        }
    }
} else {
    $options = array_column($flow ? Budget::items($project, $flowKind) : $expenseItems, 'display_name', 'id');
}
$party = $income ? ($clients[$target] ?? null) : $provider;
if (!$flow && !$document && !$submitted && !empty($party['due']) && !$party['archived']) {
    $amount = units(($_GET['overdue'] ?? '') === '1' && $party['overdue'] ? $party['overdue'] : $party['due'], true);
}
?>
<div class="entry">
    <?php if ($flow): ?>
    <h1><?= $document ? 'Modifier le mouvement' : h($project['budget_types'][$item['type_number']]['name']) ?></h1>
    <?php if (Budget::sign($flowKind) < 0): ?><small>Poste négatif</small><?php endif; ?>
    <?php if (!$balanceFlow): ?><p class="caption"><?= Budget::incoming($flowKind) ? 'Entrée de liquidités' : 'Sortie de liquidités' ?></p><?php endif; ?>
    <?php if (!$document && $flowKind === 'income' && $project['active_count']): ?>
        <p><a href="<?= $base ?>receive&amp;income_item=<?= $target ?><?= $switchOrigin . ($personId ? '&amp;target=' . $personId : '') ?>">Encaisser pour un <?= mb_strtolower($debtor) ?> ›</a></p>
    <?php endif; ?>
    <?php else: ?>
    <h1><?= $document ? ($income ? 'Modifier l’encaissement' : ($company ? 'Modifier le versement' : 'Modifier la dépense'))
        : ($fixedParty ? ($income ? 'Encaisser pour ' : 'Verser à ') . h($fixedParty['name']) : ($income ? 'Encaisser' : 'Ajouter une dépense')) ?></h1>
    <?php if ($income && !$document && $incomeItems): ?>
        <p><a href="<?= $base ?>budget-flow&amp;target=<?= $incomeItem ?: reset($incomeItems)['id'] ?><?= $switchOrigin ?>">Encaisser sans <?= mb_strtolower($debtor) ?> ›</a></p>
    <?php endif; ?>
    <?php endif; ?>
    <?php if (!$options): ?>
        <a href="<?= $base . ($income ? 'participant' : 'budget-item') ?>">+ Ajouter un <?= $income ? mb_strtolower($debtor) : 'poste de dépenses' ?></a>
    <?php else: ?>
    <form method="post" class="stack" id="payment" <?= $document ? 'data-edit="1"' : '' ?>>
        <?php actionField($page); ?>
        <input type="hidden" name="base" value="<?= h($currency) ?>">
        <input type="hidden" name="request" value="<?= bin2hex(random_bytes(16)) ?>">
        <?php if ($flow): ?>
        <input type="hidden" name="flow_kind" value="<?= $flowKind ?>">
        <?php if ($balanceFlow): ?>
            <label>Sens du mouvement
                <select name="reversal">
                    <?php foreach ([0, 1] as $reverse): ?>
                        <option value="<?= $reverse ?>" <?= $reverse === (int) ($submitted ? input('reversal') : ($document['reversal'] ?? 0)) ? 'selected' : '' ?>>
                            <?= Budget::incoming($flowKind, (bool) $reverse) ? 'Entrée de liquidités' : 'Sortie de liquidités' ?>
                            · <?= (Budget::sign($flowKind) < 0) === (bool) $reverse ? 'augmente' : 'réduit' ?>
                            <?= Budget::group($flowKind) === 'asset' ? 'l’actif' : 'le passif' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
        <?php endif; ?>
        <?php else: ?>
        <?php if ($fixedParty): ?>
            <input type="hidden" name="<?= $income ? 'target' : 'provider' ?>" value="<?= $fixedParty['id'] ?>">
            <?php if ($document): ?><strong><?= h($fixedParty['name']) ?></strong><?php endif; ?>
        <?php endif; ?>
        <div class="bill-field">
            <div class="bill-heading">
                <label for="bill-match"><?= $income ? 'Facture émise' : 'Facture reçue' ?></label>
                <button type="button" class="text find-bill" aria-haspopup="dialog" hidden>Rechercher et trier</button>
            </div>
            <select name="match" id="bill-match" aria-describedby="allocation">
                <option value="none">Non affecté</option>
                <?php if (($document['match'] ?? null) === 'auto'): ?>
                    <option value="auto" <?= $match === 'auto' ? 'selected' : '' ?>>Conserver l’affectation initiale</option>
                <?php endif; ?>
                <?php foreach ($bills as $bill):
                    $party = $income ? $clients[$bill['participant_id']] : $project['providers'][$bill['provider_id']];
                    if ($party['archived'] || !$bill['open'] || ($fixedParty && $party['id'] !== $fixedParty['id'])) { continue; }
                    $what = $income ? $charge : 'Facture';
                    $number = $numbers[($income ? 'd' : 'f') . $bill['id']];
                    $description = ($fixedParty ? '' : $party['name'] . ' · ') . 'Facture n° ' . $number . ($bill['label'] ? ' · ' . $bill['label'] : '');
                ?>
                    <option value="<?= $bill['id'] ?>" <?= $match === (string) $bill['id'] ? 'selected' : '' ?>
                        data-party="<?= $party['id'] ?>" data-post="<?= $income ? 0 : ($bill['budget_id'] ?? $party['budget_id']) ?>"
                        data-name="<?= h($party['name']) ?>" data-number="<?= $number ?>" data-amount="<?= units($bill['amount'], true) ?>"
                        data-due="<?= units($bill['open'], true) ?>" data-label="<?= h($bill['label'] ?: $what) ?>">
                        <?= h($description) ?> · <?= units($bill['amount']) ?><?= $bill['open'] !== $bill['amount'] ? ' · reste ' . units($bill['open']) : '' ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <small id="allocation">Sans sélection, le paiement ne solde aucun document.</small>
            <dialog class="sheet bill-picker" aria-labelledby="bill-title">
                <div class="sheet-head">
                    <h2 id="bill-title"><?= $income ? 'Factures émises' : 'Factures reçues' ?></h2>
                    <button type="button" class="text close" aria-label="Fermer la recherche">×</button>
                </div>
                <div class="bill-search">
                    <input type="search" aria-label="Rechercher une facture" placeholder="Nom, numéro ou montant"
                        autocomplete="off" maxlength="100" aria-describedby="bill-help">
                    <small id="bill-help">Saisissez le début du nom, du numéro ou du montant.
                        Pour une valeur exacte, tapez "100". Pour un intervalle, tapez 100-120.</small>
                </div>
                <div class="bill-columns">
                    <?php foreach (['name' => 'Nom', 'number' => 'Numéro', 'amount' => 'Montant'] as $sort => $caption): ?>
                        <button type="button" class="text" data-sort="<?= $sort ?>"><?= $caption ?></button>
                    <?php endforeach; ?>
                </div>
                <div class="bill-results"></div>
                <small class="bill-count" aria-live="polite"></small>
            </dialog>
        </div>
        <?php endif; ?>
        <?php if (!$income || !$fixedParty): ?>
        <label><?= $income ? $debtor : 'Poste du budget' ?>
            <select name="target" required>
                <option value="">Choisir</option>
                <?php foreach ($options as $key => $name): ?>
                    <option value="<?= $key ?>" <?= $target === $key ? 'selected' : '' ?>><?= h($name) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <?php endif; ?>
        <?php if ($income && ($incomeItems || $automaticIncome)): ?>
            <label>Poste de revenu
                <select name="income_item">
                    <option value=""><?= h($automaticIncome ?? 'Aucun') ?></option>
                    <?php foreach ($incomeItems as $row): ?>
                        <option value="<?= $row['id'] ?>" <?= $incomeItem === $row['id'] ? 'selected' : '' ?>><?= h($row['display_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        <?php endif; ?>
        <?php if ($page === 'spend' && $project['providers'] && !$fixedParty): ?>
            <label><?= $creditor ?>
                <select name="provider">
                    <option value="">Aucun</option>
                    <?php foreach ($project['providers'] as $row): ?>
                        <?php if (!$row['archived']): ?><option value="<?= $row['id'] ?>" <?= $company === $row['id'] ? 'selected' : '' ?>><?= h($row['name']) ?></option><?php endif; ?>
                    <?php endforeach; ?>
                </select>
            </label>
        <?php endif; ?>
        <label>Libellé<input name="label" maxlength="100" value="<?= h($label) ?>" <?= $income || $flow ? 'placeholder="Facultatif"' : 'required' ?>></label>
        <div class="amount">
            <label>Montant<input inputmode="decimal" name="amount" value="<?= h($amount) ?>" required></label>
            <?php if (count($codes) > 1): ?>
                <label>Devise<select name="currency">
                    <?php foreach ($codes as $choice): ?><option value="<?= $choice ?>" <?= $choice === $code ? 'selected' : '' ?>><?= $choice ?></option><?php endforeach; ?>
                </select></label>
            <?php else: ?><input type="hidden" name="currency" value="<?= h($currency) ?>"><?php endif; ?>
        </div>
        <label>Date<input type="date" name="date" value="<?= h($submitted ? input('date') : ($document ? (string) $document['paid_on'] : $today)) ?>"
            max="<?= $today ?>" <?= $document && !$document['paid_on'] ? '' : 'required' ?>></label>
        <?php foreach (array_slice($codes, 1) as $choice): ?>
            <small class="fx fx-<?= $choice ?>">Conversion de <?= $choice ?> en <?= $currency ?> au taux OFDF du jour ou au dernier cours antérieur disponible.</small>
        <?php endforeach; ?>
        <?php if ($page === 'spend'): ?>
            <?php if ($project['providers']): ?>
                <label class="deposit"><input type="checkbox" name="deposit" value="1" <?= ($submitted ? input('deposit') : $document['deposit'] ?? false) ? 'checked' : '' ?>>Acompte</label>
            <?php endif; ?>
            <label>Payé par
                <select name="payer">
                    <?php foreach ($members as $key => $name):
                        if ($key && !$sharing['people'][$key]['active'] && $key !== ($document['payer_id'] ?? null)) continue; ?>
                        <option value="<?= $key ?>" <?= $payer === $key ? 'selected' : '' ?>><?= h($name) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php if (!empty($document['parts'])): ?>
                <small>Répartition conservée entre <?= h(implode(', ', array_intersect_key($members, $document['parts']))) ?>.</small>
            <?php endif; ?>
        <?php endif; ?>
        <?php if (isset($paymentGap)):
            $delta = $paymentGap->due - $paymentGap->paid;
            $retry = input('balance_snapshot') === $paymentGap->snapshot;
            $previousDiscount = $document['discount_amount'] ?? 0;
            $discount = $retry ? input('discount') : ($previousDiscount ? units($previousDiscount, true) : '');
            $discountAccount = $retry ? input('discount_account') : ($previousDiscount
                ? ($document['discount_item'] ?? ($income ? 'discount_granted' : 'discount_received')) : '');
        ?>
            <section class="payment-gap" tabindex="-1" aria-label="Écart de règlement" data-gap="<?= $delta ?>" data-base="<?= h($currency) ?>">
                <input type="hidden" name="balance_snapshot" value="<?= h($paymentGap->snapshot) ?>">
                <strong><?= $delta > 0 ? 'Reste à régler' : 'Excédent' ?> · <?= tableAmount(abs($delta)) ?> <?= h($currency) ?></strong>
                <small>Solde avant paiement · <?= tableAmount($paymentGap->due) ?> <?= h($currency) ?><br>
                    <?= $income ? 'Encaissé' : 'Versé' ?> · <?= tableAmount($paymentGap->paid) ?> <?= h($currency) ?></small>
                <?php if ($paymentGap->getMessage()): ?><p class="gap-warning"><?= h($paymentGap->getMessage()) ?></p><?php endif; ?>
                <?php if ($delta > 0): ?>
                    <fieldset>
                        <legend>S’agit-il d’un paiement partiel ?</legend>
                        <div class="choices">
                            <label><input type="radio" name="partial" value="yes" required>Oui, garder le solde</label>
                            <label><input type="radio" name="partial" value="no" <?= $retry && input('partial') === 'no' ? 'checked' : '' ?>>Non, solder la facture</label>
                        </div>
                    </fieldset>
                <?php else: ?>
                    <label class="deposit"><input type="checkbox" name="partial" value="no" required <?= $retry ? 'checked' : '' ?>>Solder la facture malgré l’excédent</label>
                <?php endif; ?>
                <fieldset class="reduction-choice">
                    <legend><?= $income ? 'Une réduction a-t-elle été accordée ?' : 'Une réduction a-t-elle été obtenue ?' ?></legend>
                    <div class="choices">
                        <label><input type="radio" name="reduction" value="yes" <?= ($retry ? input('reduction') === 'yes' : $previousDiscount) ? 'checked' : '' ?>>Oui</label>
                        <label><input type="radio" name="reduction" value="no" <?= $retry && input('reduction') === 'no' ? 'checked' : '' ?>>Non</label>
                    </div>
                </fieldset>
                <div class="reduction-fields">
                    <label>Montant de la réduction (<?= h($currency) ?>)<input inputmode="decimal" name="discount" value="<?= h($discount) ?>" placeholder="0.00"></label>
                    <label>Compte de réduction<select name="discount_account">
                        <option value="">Choisir le compte</option>
                        <?php foreach (Projects::discountAccounts($project, $income) as $key => $name): ?>
                            <option value="<?= h((string) $key) ?>" <?= (string) $discountAccount === (string) $key ? 'selected' : '' ?>><?= h($name) ?></option>
                        <?php endforeach; ?>
                    </select></label>
                </div>
                <output aria-live="polite">Le solde après réduction sera affecté au compte « Variation de change ».</output>
            </section>
        <?php endif; ?>
        <button type="submit"><?= $document ? 'Enregistrer la modification' : ($flow ? 'Enregistrer le mouvement' : ($income ? 'Enregistrer l’encaissement' : 'Enregistrer la dépense')) ?></button>
    </form>
    <?php if (!$flow): ?><script src="?asset=entry-js&amp;v=<?= APP_VERSION ?>" defer></script><?php endif; ?>
    <?php endif; ?>
</div>
