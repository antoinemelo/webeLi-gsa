<?php
declare(strict_types=1);
require __DIR__ . '/listing.php';
?>
<?php if ($page === 'new-project'): ?>
    <a class="back" href="?page=projects">‹ Mes activités</a>
    <?php if ($error): ?><p role="alert"><?= h($error) ?></p><?php endif; ?>
    <?php require __DIR__ . '/settings.php'; ?>
<?php else:
    $url = '?page=projects' . ($archived ? '&amp;archived=1' : '');
?>
    <div class="balance-heading">
        <h1>Mes activités</h1>
        <?php if ($siteAdmin): ?><a class="add-project" href="?page=new-project">+ Ajouter</a><?php endif; ?>
    </div>
    <div class="list-tabs">
        <a href="?page=projects" <?= !$archived ? 'aria-current="page"' : '' ?>>Actives · <?= count($active) ?></a>
        <a href="?page=projects&amp;archived=1" <?= $archived ? 'aria-current="page"' : '' ?>>Archivées · <?= count($catalogue) - count($active) ?></a>
    </div>
    <?php if ($error): ?><p role="alert"><?= h($error) ?></p><?php endif; ?>
    <?php if ($notice): ?><p role="status"><?= h($notice) ?></p><?php endif; ?>
    <?php searchControls($url, 'activité', $search, $size, (bool) $listing['rows']); ?>
    <?php if ($archived && $listing['rows']): ?><small>Les activités archivées sont en lecture seule.</small><?php endif; ?>
    <ul class="project-list">
        <?php foreach ($listing['rows'] as $row):
            $limited = $row['role'] === 'sharing';
            $description = 'Partage des frais';
            if (!$limited) {
                $stats = $counts[$row['id']];
                $description = countLabel($stats['debtor_count'], Projects::DEBTORS[$stats['debtors']][0])
                    . ' · ' . countLabel($stats['creditor_count'], Projects::CREDITORS[$stats['creditors']]);
            }
        ?>
            <li>
                <a href="?p=<?= $row['id'] ?><?= $limited ? '&amp;page=sharing' : '' ?>" aria-labelledby="name-<?= $row['id'] ?>" aria-describedby="counts-<?= $row['id'] ?>">
                    <i class="project-glyph" aria-hidden="true">&#<?= ProjectIcons::glyph($row) ?>;</i>
                    <span id="name-<?= $row['id'] ?>" title="<?= h($row['name']) ?>"><?= h($row['name']) ?></span>
                    <small id="counts-<?= $row['id'] ?>" aria-label="<?= h($description) ?>">
                        <span<?= $limited ? '' : ' class="count-detail"' ?>><?= h($description) ?></span>
                        <?php if (!$limited): ?>
                            <span class="count-short" aria-hidden="true">
                                <span><?php appIcon('user'); ?><?= $stats['debtor_count'] ?></span>
                                +
                                <span><?php appIcon('storefront'); ?><?= $stats['creditor_count'] ?></span>
                            </span>
                        <?php endif; ?>
                    </small>
                </a>
                <?php if ($row['role'] === 'owner'): ?>
                <form method="post" action="<?= $url ?>">
                    <?php actionField($archived ? 'restore-project' : 'archive-project'); ?>
                    <input type="hidden" name="q" value="<?= h($search) ?>">
                    <input type="hidden" name="result_page" value="<?= $listing['page'] ?>">
                    <button class="text" name="project" value="<?= $row['id'] ?>" title="<?= $archived ? 'Réactiver' : 'Archiver' ?>"
                        aria-label="<?= $archived ? 'Réactiver' : 'Archiver' ?> <?= h($row['name']) ?>">
                        <span><?= $archived ? 'Réactiver' : 'Archiver' ?></span>
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                             stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <?php if ($archived): ?>
                                <path d="M3 11h5m-5 0V6m0 5a9 9 0 1 1 2.6 7.4"/>
                            <?php else: ?>
                                <rect x="2" y="3" width="20" height="5" rx="1.5"/>
                                <path d="M4 8v11a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8m-11 5h6"/>
                            <?php endif; ?>
                        </svg>
                    </button>
                </form>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>
    <?php pageControls($url, $search, $size, $listing['page'], $listing['more']); ?>
    <?php if ($siteAdmin): ?>
        <details class="transfer" <?= $error && input('action') === 'import-project' ? 'open' : '' ?>>
            <summary>Importer un projet</summary>
            <form class="stack" method="post" enctype="multipart/form-data" action="?page=projects">
                <?php actionField('import-project'); ?>
                <small>L’import crée un nouveau projet privé. Les comptes de connexion et les accès ne sont pas transférés.</small>
                <label>Fichier du projet (.msa)
                    <input type="file" name="archive" accept=".msa" required>
                </label>
                <label>Nouveau nom (facultatif)
                    <input name="name" maxlength="100" value="<?= h(input('name')) ?>" placeholder="Conserver le nom d’origine">
                    <small>Si le nom existe déjà, choisissez-en un autre. Le projet existant reste intact.</small>
                </label>
                <button>Importer le projet</button>
            </form>
        </details>
    <?php endif; ?>
    <?php $owned = array_filter($catalogue, static fn ($row) => $row['role'] === 'owner'); ?>
    <?php if ($owned): ?>
        <details class="transfer" <?= $error && input('action') === 'export-project' ? 'open' : '' ?>>
            <summary>Exporter un projet</summary>
            <form class="stack" method="post" action="?page=projects">
                <?php actionField('export-project'); ?>
                <label>Projet à exporter
                    <select name="source" required>
                        <?php foreach ($owned as $row): ?>
                            <option value="<?= $row['id'] ?>"><?= h($row['name']) ?><?= $row['archived'] ? ' (archivé)' : '' ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <small>Ce fichier contient les coordonnées, les écritures et les justificatifs. Conservez-le dans un emplacement privé.</small>
                <button>Exporter le projet</button>
            </form>
        </details>
    <?php endif; ?>
<?php endif; ?>
