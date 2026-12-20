<?php
declare(strict_types=1);
$allEntries = $projects->entries($project);
$withoutDate = array_filter($allEntries, static fn ($entry) => !$entry['date']);
$entries = $undatedOnly ? $withoutDate : array_filter($allEntries,
    static fn ($entry) => $entry['date'] >= $start && $entry['date'] <= $end);
$editing = $canManage && $editing;
$journalUrl = $base . 'documents&amp;report=journal' . h($periodQuery);
$adding = $canManage && (($_GET['new'] ?? '') === '1' || ($error && input('action') === 'manual-entry'));
$selected = $editing && is_string($_GET['entry'] ?? null) ? ($entries[$_GET['entry']] ?? null) : null;
$batch = $editing && $undatedOnly && !$selected && !$adding && $entries;
?>
<div class="balance-heading">
    <h2 id="report-title">Journal</h2>
    <?php if ($canManage): ?>
        <form class="edit-mode" method="get">
            <input type="hidden" name="p" value="<?= $projectId ?>">
            <input type="hidden" name="page" value="documents">
            <input type="hidden" name="report" value="journal">
            <input type="hidden" name="start" value="<?= h($start) ?>">
            <input type="hidden" name="end" value="<?= h($end) ?>">
            <?php if ($undatedOnly): ?><input type="hidden" name="undated" value="1"><?php endif; ?>
            <?php if (!$editing): ?><input type="hidden" name="edit" value="1"><?php endif; ?>
            <button class="pencil" aria-label="Modifier le journal" aria-pressed="<?= $editing ? 'true' : 'false' ?>"><?php pencil(); ?></button>
        </form>
        <?php if (!$editing && !$adding && !$undatedOnly): ?><a href="<?= $journalUrl ?>&amp;new=1#correction">+ Écriture</a><?php endif; ?>
    <?php endif; ?>
</div>
<?php if ($selected || $adding):
    $adding = !$selected;
    $returnUrl = $fromOps ? $base . h($opsBack) : $journalUrl . ($editing ? '&amp;edit=1' : '');
?>
    <form class="stack book-edit" method="post" id="correction">
        <?php if ($adding): ?>
            <?php actionField('manual-entry'); ?>
            <input type="hidden" name="request" value="<?= bin2hex(random_bytes(16)) ?>">
            <strong>Écriture manuelle</strong>
            <small>Pour une extourne, saisissez les comptes en sens inverse. Aucune référence n’est nécessaire.</small>
            <?php $choices = Chart::accounts($project);
            foreach (['debit' => 'Débit', 'credit' => 'Crédit'] as $side => $caption): ?>
                <label><?= $caption ?>
                    <select name="<?= $side ?>" required>
                        <option value="">Choisir un compte</option>
                        <?php foreach ($choices as $key => $choice): if ($choice['family'] === 'offbook') continue; ?>
                            <option value="<?= h((string) $key) ?>" <?= input($side) === (string) $key ? 'selected' : '' ?>><?= h($choice['label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            <?php endforeach; ?>
            <small>Cette écriture concerne les comptes du projet. Les factures et paiements des tiers se règlent depuis leurs fiches.</small>
        <?php else: ?>
            <?php actionField('correct-entry'); ?>
            <input type="hidden" name="entry" value="<?= h($selected['key']) ?>">
            <input type="hidden" name="version" value="<?= h($error ? input('version') : $selected['version']) ?>">
            <strong>N° <?= $selected['number'] ?> · <?= h(trim($selected['title'] . ' ' . $selected['party'])) ?></strong>
            <?php foreach ($selected['postings'] as $part): ?>
                <small>Débit · <?= h($part['debit_name']) ?><br>Crédit · <?= h($part['credit_name']) ?></small>
            <?php endforeach; ?>
            <small>Les comptes sont fixes. Pour les corriger, saisissez une extourne manuelle.</small>
        <?php endif; ?>
        <label>Date<input type="date" name="date" max="<?= $today ?>" <?= $adding || $selected['date'] ? 'required' : '' ?>
            value="<?= h($error ? input('date') : ($selected['date'] ?? $today)) ?>"></label>
        <label>Montant<?= ($selected['currency'] ?? $currency) === $currency ? '' : ' (' . h($selected['currency']) . ')' ?>
            <input name="amount" inputmode="decimal" required value="<?= h($error ? input('amount') : ($selected ? units($selected['amount'], true) : '')) ?>">
        </label>
        <label>Libellé<input name="label" maxlength="200" <?= $adding ? 'required' : '' ?> value="<?= h($error ? input('label') : ($selected['label'] ?? '')) ?>"></label>
        <div class="sheet-foot">
            <a href="<?= $returnUrl ?>">Annuler</a>
            <button type="submit"><?= $adding ? 'Enregistrer l’écriture' : 'Enregistrer la correction' ?></button>
        </div>
    </form>
<?php elseif ($undatedOnly): ?>
    <small>Écritures sans date · <a href="<?= $base ?>documents&amp;report=journal&amp;start=<?= h($start) ?>&amp;end=<?= h($end) ?>">Revenir à la période ›</a></small>
    <?php if ($batch):
        $initials = count(array_filter($entries, static fn ($entry) => $entry['initial']));
        $retry = $error && input('action') === 'date-entries';
    ?>
        <form id="date-entries" method="post">
            <?php actionField('date-entries'); ?>
            <div class="period-choice">
                <label>Date commune<input type="date" name="date" max="<?= $today ?>" required
                    value="<?= h($retry ? input('date') : '') ?>"></label>
                <button type="submit">Appliquer<span aria-live="polite"></span></button>
            </div>
            <div class="entry-selection" hidden>
                <label class="deposit"><input type="checkbox" data-all>Tout sélectionner</label>
                <?php if ($initials && $initials < count($entries)): ?>
                    <button type="button" class="text" data-initials><?= $charge ?>s initiales (<?= $initials ?>)</button>
                <?php endif; ?>
            </div>
        </form>
    <?php endif; ?>
<?php else: ?>
    <?php periodFields($projectId, 'journal', $start, $end, $editing); ?>
    <?php undatedNotice(count($withoutDate), $base, $periodQuery . ($editing ? '&edit=1' : '')); ?>
    <?php if ($editing): ?><small>Sélectionnez une écriture pour corriger la date, le montant ou le libellé.</small><?php endif; ?>
<?php endif; ?>
<div class="table-wrap ledger-table">
    <table class="balance entries" aria-labelledby="report-title">
        <thead><tr><th>Écriture</th><th>Débit</th><th>Crédit</th><th>Montant</th></tr></thead>
        <?php foreach ($entries as $key => $entry):
            $details = implode(' · ', array_filter(array_unique([$entry['party'], $entry['label']])));
        ?>
        <tbody>
        <?php foreach ($entry['postings'] as $index => $part): ?>
            <tr>
                <th scope="row">
                    <?php if ($editing): ?>
                        <a class="pencil" aria-label="Corriger <?= h($entry['title'] . ' ' . $entry['number']) ?>" href="<?= $journalUrl ?>&amp;edit=1&amp;entry=<?= h($key) ?>#correction"><?php pencil(); ?></a>
                    <?php endif; ?>
                    <?php if ($batch && !$index): ?>
                        <label class="date-entry">
                            <input type="checkbox" form="date-entries" name="entries[<?= h($key) ?>]" value="<?= $entry['version'] ?>"
                                aria-label="Sélectionner l’écriture n° <?= $entry['number'] ?><?= $details ? ' · ' . h($details) : '' ?>"
                                <?= $entry['initial'] ? 'data-initial' : '' ?>
                                <?= $retry && ($_POST['entries'][$key] ?? null) === $entry['version'] ? 'checked' : '' ?>>
                            <?= h($entry['title']) ?>
                        </label>
                    <?php else: ?><?= h($entry['title']) ?><?php endif; ?>
                    <small>N° <?= $entry['number'] ?> · <?= $entry['date'] ? dayLabel($entry['date']) : 'Sans date' ?></small>
                    <?php if ($details !== ''): ?><small><?= h($details) ?></small><?php endif; ?>
                    <?php if ($entry['internal']): ?><small>Entre personnes · hors projet</small><?php endif; ?>
                    <?php if ($entry['info'] !== '' && !$index): ?><small class="contact-info"><?= h($entry['info']) ?></small><?php endif; ?>
                </th>
                <td data-label="Débit"><?= h($part['debit_name']) ?></td>
                <td data-label="Crédit"><?= h($part['credit_name']) ?></td>
                <td><?= tableAmount($part['amount']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
        <?php endforeach; ?>
    </table>
</div>
<?php if ($batch): ?>
    <input type="hidden" form="date-entries" name="complete" value="1">
<?php endif; ?>
<?php if (!$entries): ?><p class="muted"><?= $undatedOnly ? 'Aucune écriture sans date.' : 'Aucune écriture pour cette période.' ?></p><?php endif; ?>
