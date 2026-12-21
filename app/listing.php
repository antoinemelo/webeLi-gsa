<?php
declare(strict_types=1);

function pencil(): void
{
    ?>
    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9"
         stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <path d="M15.5 5.5l3 3M4 20l4.2-1L20 7.2a2.25 2.25 0 0 0-3.2-3.2L5 15.8 4 20Z"/>
    </svg>
    <?php
}

function attachmentLink(string $url, string $mime, string $title): void
{
    ?>
    <a class="view-file" type="<?= h($mime) ?>" href="<?= h($url) ?>&amp;attachment=1"
        aria-label="Ouvrir le justificatif · <?= h($title) ?>" aria-haspopup="dialog" data-title="<?= h($title) ?>">
        <svg class="op-file" role="img" aria-label="Justificatif joint" viewBox="0 0 20 20"
            fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">
            <title>Justificatif joint</title>
            <path d="M4 2h8l4 4v12H4z M12 2v5h4 M7 10h6 M7 13h5"/>
        </svg>
    </a>
    <?php
}

function printLabel(): void
{
    ?>
    <svg class="printer" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor"
         stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <path d="M6 8V3h12v5M6 17H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2M17 11h1"/>
        <path d="M6 14h12v7H6z"/>
    </svg>
    Imprimer
    <?php
}

function documentCounts(array $document, bool $trackPrint = false): void
{
    ?>
    <div class="document-counts" <?= $trackPrint ? 'data-print-csrf="' . h($_SESSION['csrf']) . '"' : '' ?>>
        <span title="Impressions demandées">
            <?php appIcon('printer'); ?><span class="visually-hidden">Impressions demandées </span><b data-prints><?= $document['print_count'] ?></b>
        </span>
        <?php if (isset($document['email_count'])): ?>
            <span title="Courriels envoyés">
                <?php appIcon('at'); ?><span class="visually-hidden">Courriels envoyés </span><b data-emails><?= $document['email_count'] ?></b>
            </span>
        <?php endif; ?>
    </div>
    <?php
}

function contactFields(Projects $projects, int $id, ?array $contact, bool $debtor, string $error): void
{
    $info = $error ? input('public_info') : ($contact['public_info'] ?? '');
    $notes = $error ? input('notes') : ($contact ? $projects->contactNotes($id, $contact['id'], $debtor) : '');
    ?>
    <label>Informations sur les documents
        <textarea name="public_info" rows="3" placeholder="Adresse, référence…"><?= h($info) ?></textarea>
    </label>
    <label class="internal-notes">Notes et commentaires
        <textarea name="notes" rows="3" placeholder="Notes internes, hors documents"><?= h($notes) ?></textarea>
    </label>
    <?php
}

function searchControls(string $url, string $entity, string $search, int $size, bool $hasRows,
    ?Closure $filters = null, ?Closure $sizeAction = null): void
{
    $feminine = in_array($entity, ['activité', 'opération', 'facture'], true);
    $plural = $entity === 'devis' ? 'devis' : $entity . 's';
    $placeholder = match ($entity) {
        'activité' => 'Nom de l’activité…',
        'utilisateur' => 'Nom, courriel, projet ou rôle…',
        'opération', 'facture', 'devis' => 'Nom, n°, montant, date…',
        'mouvement' => 'Nom, poste, montant, date…', 'prestataire', 'fournisseur' => 'Nom ou poste…', default => "Nom du {$entity}…",
    };
    ?>
    <form method="post" action="<?= $url ?>" role="search" class="listing" id="list-search">
        <?php actionField('search'); ?>
        <?php if ($filters) { $filters(); } ?>
        <div class="movement-search">
            <input type="search" name="q" maxlength="80" autocomplete="off" value="<?= h($search) ?>"
                   aria-label="Rechercher <?= ($feminine ? 'une ' : 'un ') . $entity ?>" placeholder="<?= $placeholder ?>">
            <button type="submit" aria-label="Rechercher">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                    <circle cx="10" cy="10" r="7"/><path d="m15 15 6 6"/>
                </svg>
            </button>
        </div>
        <div class="sizes" role="group" aria-label="Nombre de <?= $plural ?> à afficher">
            <?php foreach (Projects::SIZES as $choice): ?>
                <button type="submit" name="size" value="<?= $choice ?>" aria-pressed="<?= $choice === $size ? 'true' : 'false' ?>"><?= $choice ?: 'Tous' ?></button>
            <?php endforeach; ?>
            <?php if ($search !== '' && !$filters): ?><a href="<?= str_replace('#movements', '&amp;clear=1#movements', $url) ?>">Effacer</a><?php endif; ?>
            <?php if ($sizeAction) { $sizeAction(); } ?>
        </div>
    </form>
    <?php if (!$hasRows): ?><p class="muted"><?= $feminine ? "Aucune $entity trouvée." : "Aucun $entity " . ($search === '' ? 'pour le moment.' : 'trouvé') ?></p><?php endif; ?>
    <?php
}

function pageControls(string $url, string $search, int $size, int $page, bool $more): void
{
    if (!$more && $page === 1) {
        return;
    }
    ?>
    <form class="pages" method="post" action="<?= $url ?>">
        <?php actionField('search'); ?>
        <input type="hidden" name="q" value="<?= h($search) ?>">
        <input type="hidden" name="size" value="<?= $size ?>">
        <?php if ($page > 1): ?><button class="text" name="result_page" value="<?= $page - 1 ?>">‹ Précédents</button><?php endif; ?>
        <small>Page <?= $page ?></small>
        <?php if ($more): ?><button class="text next" name="result_page" value="<?= $page + 1 ?>">Suivants ›</button><?php endif; ?>
    </form>
    <?php
}

function withdrawalControl(int $paid, string $entity, bool $supplier): void
{
    ?>
    <div class="withdraw">
        <?php if ($paid): ?>
            <small>Retrait impossible. Un paiement est déjà enregistré.</small>
        <?php else: ?>
            <details>
                <summary>Retirer ce <?= mb_strtolower($entity) ?></summary>
                <small><?= $supplier ? 'Les devis et factures sont conservés. Les devis acceptés restent réservés.' : 'Le montant dû sera retiré du total prévu.' ?> Vous pourrez réactiver la fiche.</small>
                <form method="post">
                    <?php actionField('archive'); ?>
                    <button type="submit" name="archived" value="1">Confirmer le retrait</button>
                </form>
            </details>
        <?php endif; ?>
    </div>
    <?php
}
