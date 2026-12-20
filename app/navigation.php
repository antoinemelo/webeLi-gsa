<?php
declare(strict_types=1);

$actors = in_array($page, ['debitors', 'creditors'], true);
$editLabel = null;
if ($project && $actors && !$readOnly && !$archived) {
    $editLabel = 'Modifier les ' . mb_strtolower($page === 'debitors' ? $debtor : $creditor) . 's';
} elseif ($project && $page === 'ops' && $canManage) {
    $editLabel = 'Modifier les opérations';
}
function editToggle(string $label, bool $editing, int $id, bool $actors): void
{
    $hint = $editing ? 'Quitter le mode édition' : $label;
    if ($actors): ?>
        <button form="edit-actors" class="edit-toggle pencil" type="submit" title="<?= $hint ?>"
            aria-label="<?= $label ?>" aria-pressed="<?= $editing ? 'true' : 'false' ?>"><?php appIcon('pencil-simple'); ?></button>
    <?php else: ?>
        <a class="edit-toggle pencil" href="?p=<?= $id ?>&amp;page=ops&amp;resume=1<?= $editing ? '' : '&amp;edit=1' ?>"
            title="<?= $hint ?>" aria-label="<?= $label ?>" <?= $editing ? 'aria-current="true"' : '' ?>><?php appIcon('pencil-simple'); ?></a>
    <?php endif;
}
?>
<header class="topbar">
    <?php if ($currentProject): ?>
        <a class="project-brand" href="?p=<?= $projectId ?><?= $limitedAccess ? '&amp;page=sharing' : '' ?>"
            aria-label="<?= $limitedAccess ? 'Partage des frais' : 'Aperçu' ?>" title="<?= h($currentProject['name']) ?>">
            <i class="project-glyph" aria-hidden="true">&#<?= ProjectIcons::glyph($currentProject) ?>;</i>
            <?php if ($page === 'overview'): ?>
                <h1><?= h($currentProject['name']) ?></h1>
            <?php else: ?>
                <span><?= h($currentProject['name']) ?></span>
            <?php endif; ?>
        </a>
        <?php if ($currentProject['archived']): ?>
            <a class="badge" href="?page=projects&amp;archived=1">Archivé</a>
        <?php elseif ($currentProject['role'] === 'viewer' && $page !== 'sharing'): ?>
            <span class="badge">Lecture seule</span>
        <?php endif; ?>
    <?php else: ?>
        <a class="brand" href="<?= $email ? '?page=projects' : './' ?>" aria-label="<?= $email ? 'GSA · Mes projets' : 'GSA · Gérer ses activités' ?>">
            <?php readfile(__DIR__ . '/brand.svg'); ?>
            GSA
        </a>
    <?php endif; ?>
    <?php if ($email):
        $context = $projectId && isset($catalogue[$projectId]) ? '&amp;p=' . $projectId : '';
        $tools = [];
        if ($currentProject && !$currentProject['archived'] && in_array($currentProject['role'], ['owner', 'admin'], true)) {
            $tools['Configuration du projet'] = ['gear-six', '?page=settings' . $context, 'settings-link'];
        }
        if ($currentProject) $tools['Mes projets'] = ['squares-four', '?page=projects', ''];
        if ($siteAdmin && $page !== 'updates') {
            $tools['Mises à jour'] = ['arrows-clockwise', '?page=updates' . $context, ''];
        } elseif ($page === 'updates' && $context) {
            $tools['Mon projet'] = ['house', '?p=' . $projectId, ''];
        }
        $tools['Mon profil'] = ['user', '?page=profile' . $context, 'profile-link'];
    ?>
        <div class="header-actions">
            <?php if ($editLabel) editToggle($editLabel, $editing, $projectId, $actors); ?>
            <button class="menu-button" type="button" aria-controls="tools" aria-expanded="false" aria-label="Menu">
                <?php appIcon('list'); appIcon('x'); ?>
            </button>
            <div class="tools" id="tools">
                <?php foreach ($tools as $label => [$icon, $url, $class]): ?>
                    <a class="<?= $class ?>" href="<?= $url ?>" aria-label="<?= $label ?>" title="<?= $label ?>">
                        <?php appIcon($icon); ?><span><?= $label ?></span>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>
</header>
<?php if ($withNav):
    $section = match (true) {
        $page === 'sharing' => 'sharing',
        !empty($fromStatement) || !empty($fromRegister) => 'documents',
        !empty($fromOps) => 'ops',
        $actors || in_array($origin ?? '', ['debitors', 'creditors'], true) => 'actors',
        $page === 'documents' || ($origin ?? '') === BUDGET_PAGE || ($page === 'budget-item' && !$fromPlan) => 'documents',
        default => $page,
    };
?>
<nav aria-label="Projet" class="project-nav">
    <?php foreach ([
        'actors' => ['Acteurs économiques', 'debitors', null],
        'ops' => ['Opérations', 'ops', 'arrows-left-right'],
        'documents' => ['Documents', 'documents', 'files'],
        'sharing' => ['Partage', 'sharing', 'hand-coins'],
    ] as $key => [$label, $route, $icon]): ?>
        <?php if ($key === 'documents' && $editLabel) editToggle($editLabel, $editing, $projectId, $actors); ?>
        <a class="nav-<?= $key ?>" href="?p=<?= $projectId ?>&amp;page=<?= $route ?>"
            aria-label="<?= $label ?>" title="<?= $label ?>" <?= $key === $section ? 'aria-current="page"' : '' ?>>
            <?php if ($icon): ?>
                <?php appIcon($icon); ?>
            <?php else: ?>
                <svg class="actors-icon" width="32" height="32" viewBox="0 0 32 32" fill="none"
                    stroke="currentColor" stroke-width="2" stroke-linejoin="round" stroke-linecap="round" aria-hidden="true">
                    <path d="M9 11l2-6h16l2 6H9zm0 0c0 5 6.7 5 6.7 0 0 5 6.6 5 6.6 0 0 5 6.7 5 6.7 0M27 15v10h-9m1-7h4v7"/>
                    <circle cx="8" cy="19" r="4"/><path d="M1.5 28a7 7 0 0 1 13 0"/>
                </svg>
            <?php endif; ?>
            <span><?= $label ?></span>
        </a>
    <?php endforeach; ?>
</nav>
<?php endif; ?>
<?php if ($email): ?><script src="?asset=navigation-js&amp;v=<?= APP_VERSION ?>" defer></script><?php endif; ?>
