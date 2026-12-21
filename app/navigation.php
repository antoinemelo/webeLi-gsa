<?php
declare(strict_types=1);

$actors = in_array($page, ['debitors', 'creditors'], true);
$editing ??= false;
$editLabel = $editUrl = $editForm = null;
$editLayout = false;
if (!empty($selectedActor)) {
    if ($canManage && !$selectedActor['archived']) {
        $editLabel = 'Modifier la fiche';
        $editUrl = "?p=$projectId&page=" . ($page === 'debitors' ? 'participant&person=' : 'provider&provider=')
            . $selectedActor['id'] . '&edit=1&detail=' . $actorDetail;
    }
} elseif ($project && $actors && !$readOnly && !$archived) {
    $editLabel = 'Modifier les ' . mb_strtolower($page === 'debitors' ? $debtor : $creditor) . 's';
    $editForm = 'edit-actors';
} elseif (!empty($canManage) && $page === 'ops') {
    $editLabel = 'Modifier les opérations';
    $editUrl = "?p=$projectId&page=ops&resume=1" . ($editing ? '' : '&edit=1');
} elseif (!empty($canManage) && $page === 'documents') {
    $editLabel = match ($reportKey) {
        'balance' => 'Modifier le bilan', 'result' => 'Modifier le résultat', 'trial' => 'Modifier les balances',
        'journal' => 'Modifier le journal', 'budget' => 'Modifier le budget', 'statement' => 'Modifier l’extrait de compte',
        'quotes' => 'Modifier les devis', 'invoices' => 'Modifier les factures', default => null,
    };
    $editLayout = in_array($reportKey, ['balance','result','trial'], true);
    if ($editLabel && !$editLayout) {
        $editForm = 'edit-report';
        $params = ['p' => $projectId, 'page' => 'documents', 'report' => $reportKey];
        if ($reportKey === 'journal') {
            $params += ['start' => $start, 'end' => $end];
            if ($undatedOnly) $params['undated'] = '1';
        } elseif ($reportKey === 'statement') {
            $params['account'] = is_string($_GET['account'] ?? null) ? $_GET['account'] : 'cash';
        } elseif ($register) {
            $params += ['side' => $side, 'resume' => 1];
        }
        if (!$editing) $params['edit'] = 1;
        ?>
        <form hidden id="edit-report" method="get">
            <?php foreach ($params as $key => $value): ?>
                <input type="hidden" name="<?= $key ?>" value="<?= h((string) $value) ?>">
            <?php endforeach; ?>
        </form>
        <?php
    }
} elseif (!empty($canManage) && !empty($document) && ($_GET['print'] ?? '') === '1'
    && ($statementPreview || in_array($page, $documents, true))) {
    $contact = isset($document['participant_id']) ? array_column($project['people'], null, 'id')[$document['participant_id']]
        : ($project['providers'][$document['provider_id'] ?? 0] ?? null);
    if (empty($contact['archived'])) {
        $editLabel = 'Modifier';
        $editUrl = documentUrl($projectId, $page, $contact['id'] ?? 0, $documentId) . '&edit=1';
        if ($fromRegister) $editUrl .= '&from=register&side=' . $side;
        elseif ($fromStatement) $editUrl .= '&from=statement&account=' . $statementAccount;
        elseif ($fromOps || ($_GET['return'] ?? '') === 'ops') $editUrl .= '&from=ops';
        elseif ($fromCreditors) $editUrl .= '&from=creditors';
        elseif ($incomePost) $editUrl .= '&income_item=' . $incomePost;
        if ($fromActor) $editUrl .= '&detail=' . $actorDetail;
    }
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
        <a class="brand" href="?page=projects" aria-label="GSA · Mes activités">
            <img src="?asset=gsa-logo&amp;v=<?= APP_VERSION ?>" alt="GSA" width="947" height="490">
        </a>
    <?php endif; ?>
    <?php if ($profileProject): ?>
        <a class="header-actions project-brand" href="?p=<?= $projectId ?><?= $profileProject['role'] === 'sharing' ? '&amp;page=sharing' : '' ?>"
            aria-label="<?= h($profileProject['name']) ?>" title="<?= h($profileProject['name']) ?>">
            <i class="project-glyph" aria-hidden="true">&#<?= ProjectIcons::glyph($profileProject) ?>;</i>
        </a>
    <?php else:
        $context = $projectId && isset($catalogue[$projectId]) ? '&amp;p=' . $projectId : '';
        $tools = [];
        if ($currentProject && !$currentProject['archived'] && in_array($currentProject['role'], ['owner', 'admin'], true)) {
            $tools['Configuration du projet'] = ['gear-six', '?page=settings' . $context, 'settings-link'];
        }
        if ($currentProject) $tools['Mes activités'] = ['squares-four', '?page=projects', ''];
        if ($siteAdmin && $page === 'projects') {
            $tools['Utilisateurs et rôles'] = ['user-gear', '?page=roles', ''];
            $tools['Mises à jour'] = ['arrows-clockwise', '?page=updates', ''];
        }
        $tools['Mon profil'] = ['user', '?page=profile' . $context, 'profile-link'];
    ?>
        <div class="header-actions">
            <?php if ($editLabel):
                $on = $editing && ($editForm || $page === 'ops');
                $hint = $on ? 'Quitter le mode édition' : $editLabel;
                if ($editUrl): ?>
                    <a class="edit-toggle pencil" href="<?= h($editUrl) ?>" title="<?= $hint ?>"
                        aria-label="<?= $editLabel ?>" <?= $on ? 'aria-current="true"' : '' ?>><?php appIcon('pencil-simple'); ?></a>
                <?php else: ?>
                    <button class="edit-toggle pencil" title="<?= $hint ?>" aria-label="<?= $editLabel ?>"
                        <?php if ($editLayout): ?>type="button" aria-haspopup="dialog" aria-controls="layout"
                        <?php else: ?>type="submit" form="<?= $editForm ?>" aria-pressed="<?= $on ? 'true' : 'false' ?>"<?php endif; ?>>
                        <?php appIcon('pencil-simple'); ?>
                    </button>
                <?php endif;
            endif; ?>
            <button class="menu-button" type="button" aria-controls="tools" aria-expanded="false" aria-label="Menu">
                <?php appIcon('list'); appIcon('x'); ?>
            </button>
            <div class="tools" id="tools">
                <?php foreach ($tools as $label => [$icon, $url, $class]): ?>
                    <a class="<?= $class ?>" href="<?= $url ?>" aria-label="<?= $label ?>" title="<?= $label ?>">
                        <?php appIcon($icon); ?><span><?= $label ?></span>
                    </a>
                <?php endforeach; ?>
                <?php if ($page !== 'profile'): ?>
                    <form method="post" action="?page=projects">
                        <?php actionField('logout'); ?>
                        <button type="submit" aria-label="Se déconnecter" title="Se déconnecter">
                            <?php appIcon('sign-out'); ?><span>Se déconnecter</span>
                        </button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
</header>
<?php if ($withNav):
    $section = match (true) {
        $page === 'sharing' => 'sharing',
        !empty($fromActor) => 'actors',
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
    ] as $key => [$label, $route, $icon]):
        if ($key === 'sharing' && !$currentProject['can_share']) continue; ?>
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
<?php if (!$profileProject): ?>
    <script src="?asset=navigation-js&amp;v=<?= APP_VERSION ?>" defer></script>
<?php endif; ?>
