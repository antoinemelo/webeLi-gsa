<?php
declare(strict_types=1);

if (isset($_GET['asset']) || isset($_GET['style']) || isset($_GET['entry-js']) || isset($_GET['calendar-js'])
    || isset($_GET['favicon']) || isset($_GET['icon-font']) || isset($_GET['chevron'])) {
    require __DIR__ . '/assets.php';
    return;
}

require __DIR__ . '/Accounts.php';
require __DIR__ . '/Updates.php';
require __DIR__ . '/Projects.php';
require __DIR__ . '/Rates.php';

function input(string $name): string
{
    $value = is_string($_POST[$name] ?? null) ? $_POST[$name] : '';
    return in_array($name, ['date', 'due', 'start', 'end', 'fiscal_start', 'fiscal_end'], true) ? dateInput($value) : $value;
}

function dateInput(string $value): string
{
    if (preg_match('~^(\d{1,2})(?:[./](\d{1,2})(?:[./](\d{4}))?)?$~D', trim($value), $parts)) {
        [$year, $month] = explode('-', Rates::today());
        return sprintf('%04d-%02d-%02d', $parts[3] ?? $year, $parts[2] ?? $month, $parts[1]);
    }
    return $value;
}

function rateNotice(?string $validOn, string $date): string
{
    return $validOn && $validOn < $date ? ' Cours OFDF du ' . implode('.', array_reverse(explode('-', $validOn))) . ' utilisé.' : '';
}

function documentUrl(int $project, string $page, int $party, int $id): string
{
    $params = ['p' => $project, 'page' => $page];
    if (in_array($page, ['claim','invoice'], true)) {
        $params[$page === 'claim' ? 'person' : 'provider'] = $party;
    }
    return '?' . http_build_query($params + ['doc' => $id]);
}

function sessionCookie(int $expires): void
{
    $params = session_get_cookie_params();
    unset($params['lifetime']);
    setcookie(session_name(), session_id(), ['expires' => $expires] + $params);
}

function redirectHome(): never
{
    header('Location: ./', true, 303);
    exit;
}

$accounts = new Accounts($storage);
define('APP_VERSION', trim(file_get_contents(__DIR__ . '/VERSION')));
$version = APP_VERSION;
$local = getenv('MSA_DEV') === '1';
$setup = $accounts->needsSetup();
$profile = isset($_SESSION['user']) ? $accounts->profile($_SESSION['user']) : null;
if (isset($_SESSION['user']) && (!$profile || $profile['revision'] !== ($_SESSION['revision'] ?? 0))) {
    session_regenerate_id(true);
    $_SESSION = [];
    redirectHome();
}
$email = $profile['email'] ?? null;
$attachmentRequest = $_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['attachment']);
$printRequest = $_SERVER['REQUEST_METHOD'] === 'POST' && input('action') === 'count-print';
if ($attachmentRequest || $printRequest) session_write_close();
$passwordUnconfirmed = !empty($_SESSION['via_code']) && $profile && $profile['mode'] === 'both';
$siteAdmin = $email && $profile['site_admin'];
$codeLogin = !$setup && !$email && ($_GET['page'] ?? '') === 'code';
$notice = $_SESSION['notice'] ?? '';
$savedPrint = $_SESSION['saved_print'] ?? null;
unset($_SESSION['notice'], $_SESSION['saved_print']);
$error = '';
$forecastOverlap = null;
$candidate = null;
$projects = $email ? $accounts->projects($_SESSION['user']) : null;
$catalogue = $projects?->catalogue() ?? [];
$active = array_filter($catalogue, static fn ($row) => !$row['archived']);
$projectId = (int) ($_GET['p'] ?? (count($active) === 1 ? array_key_first($active) : 0));
$page = $_GET['page'] ?? 'overview';
$sitePages = ['roles', 'updates', 'new-project'];
if ($email && !$siteAdmin && in_array($page, $sitePages, true)) {
    http_response_code(403);
    exit('Accès réservé à l’administration du site.');
}
if (($catalogue[$projectId]['role'] ?? '') === 'sharing' && !in_array($page, $sitePages, true)) {
    if ($page === 'overview' && $_SERVER['REQUEST_METHOD'] === 'GET') redirectProject($projectId, 'sharing');
    if (!in_array($page, ['sharing','projects','profile'], true)) {
        http_response_code(403);
        exit('Accès limité au partage des frais.');
    }
}
if ($printRequest) {
    if (!$projects || !hash_equals($_SESSION['csrf'], input('csrf')) || ($_GET['print'] ?? '') !== '1'
        || !in_array($page, ['claim','quote','invoice'], true)) {
        http_response_code(403);
        exit;
    }
    try {
        $count = $projects->countDocumentAction($projectId, $page, (int) ($_GET['doc'] ?? 0));
        header('Content-Type: application/json');
        echo json_encode(['prints' => $count]);
    } catch (DomainException) {
        http_response_code(404);
    }
    return;
}
if ($attachmentRequest) {
    $documentId = (int) ($_GET['doc'] ?? 0);
    $file = $projects && in_array($page, ['quote', 'invoice'], true)
        ? $projects->attachment($projectId, $page, $documentId, true) : null;
    if (!$file) {
        http_response_code(404);
        exit('Justificatif indisponible.');
    }
    header('Content-Type: ' . $file['mime']);
    if (($_GET['preview'] ?? '') === '1') {
        // Toujours vérifier le rôle et la pièce avant de valider l’aperçu en mémoire.
        $tag = '"' . hash('sha256', $file['mime'] . "\0" . $file['content']) . '"';
        header('ETag: ' . $tag);
        header('Cache-Control: private, no-store');
        if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $tag) {
            http_response_code(304);
            return;
        }
        if ($file['mime'] === 'image/jpeg') $file['content'] = Attachment::previewJpeg($file['content']);
    }
    $name = ($page === 'quote' ? 'devis' : 'facture') . '-' . $documentId . '.' . Attachment::EXTENSIONS[$file['mime']];
    header('Content-Disposition: attachment; filename="' . $name . '"');
    echo $file['content'];
    return;
}

const BUDGET_PAGE = 'documents&report=budget';
const PLAN_PAGE = 'settings&report=plan';
const BOOK_PAGE = 'documents&report=journal&edit=1';
$aliases = ['journal' => 'ops', 'budget' => 'documents', 'participants' => 'debitors', 'providers' => 'creditors', 'currencies' => 'settings'];
if ($page === 'budget') {
    $_GET['report'] = 'budget';
}
// Preserve links to the former filtered journal, including bookmarks and forms already open.
if (array_intersect(['kind', 'party', 'item', 'resume', 'edit'], array_keys($_GET)) && !isset($_GET['report'])) {
    $aliases['documents'] = 'ops';
}
if (is_string($page) && isset($aliases[$page])) {
    $page = $aliases[$page];
    if (($email || $page === 'ops') && $_SERVER['REQUEST_METHOD'] === 'GET') {
        header('Location: ./?' . http_build_query(array_replace($_GET, ['page' => $page])), true, 302);
        exit;
    }
}
if ($email && $page === 'documents' && ($_GET['report'] ?? '') === 'plan') {
    $page = 'settings';
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        redirectProject($projectId, PLAN_PAGE . (($_GET['edit'] ?? '') === '1' ? '&edit=1' : ''));
    }
}
if ($email && isset($catalogue[$projectId]) && in_array($page, ['payment', 'receipt', 'quotes', 'fee'], true)) {
    $incoming = in_array($page, ['fee','receipt'], true);
    $party = (int) ($_GET[$incoming ? 'person' : 'provider'] ?? 0);
    $kind = match ($page) { 'quotes' => 'quote', 'fee' => 'billed', default => $page };
    if (in_array($page, ['payment','receipt'], true) && $_SERVER['REQUEST_METHOD'] === 'GET') {
        $old = $projects->payments($projectId, $party, $incoming);
        $selected = (int) ($_GET['doc'] ?? (count($old) === 1 ? array_key_first($old) : 0));
        if ($selected && isset($old[$selected]) && !$catalogue[$projectId]['archived'] && in_array($catalogue[$projectId]['role'], ['owner','admin'], true)) {
            header('Location: ./?p=' . $projectId . '&page=' . ($incoming ? 'receive' : 'spend&provider=' . $party)
                . '&edit=1&doc=' . $selected, true, 302);
            exit;
        }
    }
    header('Location: ./?p=' . $projectId . '&page=ops&edit=1&kind=' . $kind
        . ($party ? '&party=' . ($incoming ? 'd' : 'c') . $party : '') . '&item=' . (int) ($_GET['target'] ?? 0), true, 303);
    exit;
}
$documents = ['quote', 'invoice', 'claim'];
$groups = ['documents', 'ops', 'sharing', 'advances', 'settlement', 'budget-flow'];
$globalPages = ['profile', 'projects', ...$sitePages];
if (!in_array($page, ['overview', 'debitors', 'participant', 'creditors', 'provider', 'budget-item', 'receive', 'spend', 'settings', ...$globalPages, ...$groups, ...$documents], true)) {
    $page = 'overview';
}
if ($email && !$projectId && !in_array($page, $globalPages, true)) {
    $page = 'projects';
}
if ($page === 'projects' || in_array($page, $sitePages, true)) {
    $projectId = 0;
}
$archived = ($_GET['archived'] ?? '') === '1';
$readOnly = false;
$project = null;
$search = '';
$register = $page === 'documents' && in_array($_GET['report'] ?? '', ['invoices', 'quotes'], true);
$side = in_array($_GET['side'] ?? '', ['d', 'c'], true) ? $_GET['side'] : '';
$listKey = $register ? $_GET['report'] . $side : $page;
$size = $_SESSION['sizes'][$projectId][$listKey] ?? Projects::PAGE_SIZE;
$resultPage = 1;
$results = null;
$today = Rates::today();
// The document menu needs only the project name, icon and access rights.
if ($email && $page === 'documents' && !isset($_GET['report']) && isset($catalogue[$projectId])
    && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $project = $catalogue[$projectId];
    $base = '?p=' . $projectId . '&amp;page=';
    require __DIR__ . '/view.php';
    return;
}
if ($email && $page === 'sharing') {
    try {
        $group = $projects->expenseGroup($projectId);
        $readOnly = (bool) $group['archived'];
    } catch (DomainException) {
        http_response_code(404);
        exit('Partage indisponible.');
    }
} elseif ($email && !in_array($page, $globalPages, true)) {
    if (!isset($catalogue[$projectId])) {
        http_response_code(404);
        exit('Projet indisponible.');
    }
    $requestedBudget = $page === 'budget-item' && isset($_GET['budget']) ? (int) $_GET['budget'] : null;
    try {
        $project = $projects->read($projectId, $requestedBudget);
    } catch (DomainException) {
        http_response_code(404);
        exit('Projet ou budget indisponible. Rouvrez le projet.');
    }
    $budgetId = $project['version']['id'];
    $readOnly = $project['archived'] || $project['role'] === 'viewer';
    $canManage = !$readOnly && in_array($project['role'], ['owner','admin'], true);
    $statementPreview = $_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['from'] ?? '') === 'statement'
        && ($_GET['print'] ?? '') === '1' && (int) ($_GET['doc'] ?? 0) > 0
        && in_array($page, ['claim','invoice','receive','spend','budget-flow'], true);
    $fromRegister = ($_GET['from'] ?? '') === 'register' && (int) ($_GET['doc'] ?? 0) > 0 && in_array($page, $documents, true)
        && ($canManage || ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['print'] ?? '') === '1'));
    if ($readOnly && !$statementPreview && !$fromRegister && !in_array($page, ['overview', 'debitors', 'creditors', 'documents', 'ops', 'advances'], true)) {
        if ($project['role'] === 'viewer') {
            http_response_code(403);
            exit('Accès en lecture seule.');
        }
        $page = 'overview';
    }
    [$debtor, $charge] = Projects::DEBTORS[$project['debtors']];
    $creditor = Projects::CREDITORS[$project['creditors']];
    $providerId = (int) ($_GET['provider'] ?? 0);
    if ($providerId && !isset($project['providers'][$providerId])) {
        http_response_code(404);
        exit($creditor . ' indisponible.');
    }
    $provider = $project['providers'][$providerId] ?? null;
    $editing = !$readOnly && ($_GET['edit'] ?? '') === '1';
    $personId = (int) ($_GET['person'] ?? 0);
    $participant = array_column($project['people'], null, 'id')[$personId] ?? null;
    if ($personId && !$participant) {
        http_response_code(404);
        exit($debtor . ' indisponible.');
    }
    $actorDetail = in_array($_GET['detail'] ?? '', ['quotes','invoices','paid','due'], true) ? $_GET['detail'] : '';
    $selectedActor = $actorDetail && $_SERVER['REQUEST_METHOD'] === 'GET'
        ? match ($page) { 'debitors' => $participant, 'creditors' => $provider, default => null } : null;
    $itemId = $page === 'receive' ? 0 : (int) ($_GET['target'] ?? 0);
    $item = array_column($project['items'], null, 'id')[$itemId] ?? null;
    $documentId = (int) ($_GET['doc'] ?? 0);
    if (!$canManage && !$readOnly && !$statementPreview && !$fromRegister && (in_array($page, ['settings','budget-item','claim','invoice','quote','settlement'], true)
        || $documentId || ($page === 'participant' && $personId) || ($page === 'provider' && $providerId))) {
        http_response_code(403);
        exit('Administration du projet requise.');
    }
    $document = null;
    $fromOps = in_array($_GET['from'] ?? '', ['ops', 'journal', 'documents'], true);
    $fromCreditors = $page === 'quote' && ($_GET['from'] ?? '') === 'creditors';
    $fromPlan = $page === 'budget-item' && ($_GET['from'] ?? '') === 'plan';
    $reportKey = $page === 'documents' && is_string($_GET['report'] ?? null) ? $_GET['report']
        : ($page === 'settings' && ($_GET['report'] ?? '') === 'plan' ? 'plan' : '');
    $periodQuery = '';
    $datedReport = in_array($reportKey, ['balance','result','trial','journal'], true);
    if ($datedReport) {
        $asOf = $reportKey === 'balance';
        $start = $project['fiscal_start'];
        $end = $project['fiscal_end'];
        $periodError = null;
        try {
            $requestedStart = $asOf ? null : dateInput(is_string($_GET['start'] ?? null) ? $_GET['start'] : $start);
            $requestedEnd = dateInput(is_string($_GET['end'] ?? null) ? $_GET['end'] : $end);
            Projects::checkPeriod($requestedStart ?? $requestedEnd, $requestedEnd);
            $start = $requestedStart;
            $end = $requestedEnd;
        } catch (DomainException $e) {
            $periodError = $e->getMessage();
        }
        $periodQuery = '&' . http_build_query(['start' => $asOf ? null : $start, 'end' => $end]);
        $undatedOnly = $reportKey === 'journal' && ($_GET['undated'] ?? '') === '1';
        $cashCorrection = $reportKey === 'journal' && ($_GET['from'] ?? '') === 'statement'
            ? 'documents&report=statement&account=cash&edit=1' : null;
        if ($undatedOnly) $periodQuery .= '&undated=1';
    }
    $opsBack = 'ops&resume=1' . ($editing ? '&edit=1' : '');
    $directDebtor = false;
    $debtorPanel = $canManage && $editing && ($_SERVER['HTTP_X_MSA_PANEL'] ?? '') === 'debitors';
    if ($page === 'ops' && !$debtorPanel) {
        unset($_SESSION['debtor_list'][$projectId]);
    } elseif (in_array($page, ['receive', 'claim'], true) && $editing && $fromOps && $documentId
        && ($debtorPanel || (isset($_SESSION['debtor_list'][$projectId])
            && in_array($documentId, array_column($project['people'], $page === 'claim' ? 'single_invoice' : 'single_receipt'), true)))) {
        $directDebtor = true;
        $opsBack = 'debitors&edit=1&resume=1';
    }
    if (in_array($page, ['debitors', 'creditors', 'overview'], true) && !$archived
        && isset($_GET['resume'], $_SESSION['lists'][$projectId][$page]) && $_SERVER['REQUEST_METHOD'] === 'GET') {
        [$search, $resultPage, $size] = $_SESSION['lists'][$projectId][$page];
    }
    if ($itemId && !$item) {
        http_response_code(404);
        exit('Poste indisponible.');
    }
    if ($page === 'budget-item') {
        $amounts = $item['forecasts'] ?? [];
        $forecastId = (int) ($_GET['forecast'] ?? (count($amounts) === 1 ? array_key_first($amounts) : 0));
        if ($forecastId && !isset($amounts[$forecastId])) {
            http_response_code(404);
            exit('Montant indisponible. Rouvrez le poste du budget.');
        }
    }
    if ($documentId) {
        try {
            $document = match ($page) {
                'invoice' => $projects->invoices($projectId, $providerId)[$documentId] ?? null,
                'claim' => $projects->claims($projectId)[$documentId] ?? null,
                'quote' => $projects->quotes($projectId)[$documentId] ?? null,
                'settlement' => $project['sharing']['settlements'][$documentId] ?? null,
                'receive', 'spend', 'budget-flow' => $projects->movement($projectId, $documentId),
                default => null,
            };
        } catch (DomainException) {
            $document = null;
        }
        if (!$document || ($page === 'claim' && ($document['participant_id'] !== $personId
                || ($statementPreview && $document['kind'] === 'quote')))
            || (in_array($page, ['receive', 'spend', 'budget-flow'], true) && $page !== Budget::movementPage($document))) {
            http_response_code(404);
            exit('Document indisponible.');
        }
    }
    $claimKind = $page === 'claim' ? ($document['kind'] ?? (($_GET['kind'] ?? '') === 'quote' ? 'quote' : 'invoice')) : null;
    // Le lien de retour et la redirection après saisie reprennent la même vue.
    // La fiche ou le poste choisi dans le formulaire ne change pas la provenance.
    $receivedFor = $page === 'receive' ? (int) ($_GET['target'] ?? $document['participant_id'] ?? 0) : 0;
    $fixedParty = null;
    if (($page === 'receive' && isset($_GET['target'])) || ($page === 'spend' && isset($_GET['provider']))) {
        $incoming = $page === 'receive';
        $fixedParty = $incoming ? (array_column($project['people'], null, 'id')[$receivedFor] ?? null) : $provider;
        if (!$fixedParty || $fixedParty['archived']
            || ($document && $document[$incoming ? 'participant_id' : 'provider_id'] !== $fixedParty['id'])) {
            http_response_code(404);
            exit(($incoming ? $debtor : $creditor) . ' indisponible.');
        }
    }
    $incomePost = (int) ($_GET['income_item'] ?? 0);
    $origin = match ($page) {
        'claim' => $claimKind === 'quote' && $incomePost ? BUDGET_PAGE : 'debitors',
        'participant' => 'debitors',
        'invoice', 'provider' => 'creditors',
        'quote' => $provider || $fromCreditors ? 'creditors' : BUDGET_PAGE,
        'receive' => $receivedFor ? 'debitors' : ($incomePost && ($_GET['from'] ?? '') !== 'overview' ? BUDGET_PAGE : 'overview'),
        'spend' => $provider ? 'creditors' : ($itemId ? BUDGET_PAGE : 'overview'),
        'budget-flow' => match ($_GET['from'] ?? '') {
            'overview' => 'overview', 'debitors' => 'debitors', default => BUDGET_PAGE,
        },
        default => null,
    };
    $formBack = $origin;
    if ($origin !== null) {
        $rowId = match ($origin) {
            'debitors' => $receivedFor ?: $personId,
            'creditors' => $providerId,
            BUDGET_PAGE => $itemId ?: $incomePost,
            default => 0,
        };
        if ($editing && in_array($page, ['claim', 'invoice', 'quote', 'participant', 'provider'], true)) {
            $formBack .= '&edit=1';
        }
        if ($origin !== BUDGET_PAGE) $formBack .= '&resume=1';
        if ($rowId > 0) $formBack .= '&row=' . $rowId;
        if ($fromOps) $formBack = $opsBack;
    }
    $fromStatement = $document && ($_GET['from'] ?? '') === 'statement'
        && in_array($page, ['receive','spend','budget-flow','claim','invoice'], true);
    if ($fromRegister) {
        $formBack = 'documents&report=' . ($page === 'quote' || $claimKind === 'quote' ? 'quotes' : 'invoices')
            . '&side=' . $side . '&resume=1' . (($_GET['return'] ?? '') === 'edit' ? '&edit=1' : '');
    }
    if ($fromStatement) {
        $statementAccount = match ($page) {
            'claim' => 'd' . $document['participant_id'],
            'invoice' => 'c' . $document['provider_id'],
            default => ($_GET['account'] ?? '') === 'cash' ? 'cash' : ($document['participant_id']
                ? 'd' . $document['participant_id'] : ($document['provider_id'] ? 'c' . $document['provider_id'] : 'cash')),
        };
        $formBack = 'documents&report=statement&account=' . $statementAccount . (($_GET['return'] ?? '') === 'edit' ? '&edit=1' : '');
    }
    // Revenir à la fiche du tiers porté par la pièce, y compris en lecture seule.
    $actorSource = match (true) {
        $fromRegister || $fromStatement => $document,
        $page === 'participant' && $participant => ['participant_id' => $personId],
        $page === 'provider' && $provider => ['provider_id' => $providerId],
        default => null,
    };
    $fromActor = $actorDetail && ($actorSource['participant_id'] ?? $actorSource['provider_id'] ?? null);
    if ($fromActor) {
        $formBack = (isset($actorSource['participant_id']) ? 'debitors&person=' . $actorSource['participant_id']
            : 'creditors&provider=' . $actorSource['provider_id']) . '&detail=' . $actorDetail;
    }
    if ($page === 'budget-flow') {
        $flowKind = $document['budget_kind'] ?? $item['kind'] ?? '';
        if (!in_array($flowKind, Budget::FLOWS, true) || (!$document && $item['source'] !== 'movements')) {
            http_response_code(404);
            exit('Poste indisponible.');
        }
    }
    if ($register) {
        $kind = $reportKey === 'quotes' ? 'quote' : 'invoice';
        $partyFilter = $side;
        $postFilter = 0;
        [$search, $resultPage, $opsOrder, $opsDescending] = isset($_GET['resume'])
            ? ($_SESSION['register'][$projectId][$listKey] ?? ['', 1, 'date', true]) : ['', 1, 'date', true];
    } elseif ($page === 'ops') {
        [$opsOrder, $opsDescending] = isset($_GET['resume'])
            ? ($_SESSION['sort'][$projectId]['ops'] ?? ['date', true]) : ['date', true];
        [$kind, $partyFilter, $postFilter, $search, $resultPage] = isset($_GET['resume'], $_SESSION['journal'][$projectId])
            ? $_SESSION['journal'][$projectId]
            : [is_string($_GET['kind'] ?? null) ? $_GET['kind'] : '', is_string($_GET['party'] ?? null) ? $_GET['party'] : '',
                (int) ($_GET['item'] ?? 0), is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 80) : '', 1];
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'PUT') {
    header('Content-Type: text/plain; charset=utf-8');
    if (empty($canManage) || !in_array($page, ['quote', 'invoice', 'provider'], true)
        || !hash_equals($_SESSION['csrf'], $_SERVER['HTTP_X_MSA_CSRF'] ?? '')) {
        http_response_code(403);
        exit('Rechargez le formulaire.');
    }
    session_write_close();
    try {
        $file = Attachment::prepare(fopen('php://input', 'rb'));
        header('Content-Type: ' . $file->type);
        header('Content-Disposition: attachment');
        echo $file->data;
    } catch (DomainException $exception) {
        http_response_code(422);
        echo $exception->getMessage();
    }
    return;
}
function redirectProject(int $id, string $page): never
{
    header('Location: ./?p=' . $id . '&page=' . $page, true, 303);
    exit;
}

$sendable = $project && !empty($canManage) && $page === 'claim' && $document
    && ($_GET['print'] ?? '') === '1' && $participant && !$participant['archived'];
if ($sendable) {
    require_once __DIR__ . '/DocumentMail.php';
    $outgoing = DocumentMail::prepare($projects, $project, $participant, $document);
    $snapshot = hash('sha256', serialize([$projectId, $documentId, $outgoing]));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if ($siteAdmin && $page === 'projects' && !$_POST && !$_FILES && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            throw new DomainException('Transfert incomplet. Vérifiez la taille maximale autorisée par le serveur.');
        }
        if (!hash_equals($_SESSION['csrf'], input('csrf'))) {
            http_response_code(403);
            throw new DomainException('Cette page a expiré. Rechargez-la et réessayez.');
        }
        $action = input('action');
        if (!empty($debtorPanel) && $directDebtor && ($action === $page || $action === 'delete-invoice')) {
            $_SESSION['lists'][$projectId]['debitors'] = [mb_substr(input('q'), 0, 80), max(1, (int) input('result_page')),
                in_array((int) input('size'), Projects::SIZES, true) ? (int) input('size') : Projects::PAGE_SIZE,
                $_SESSION['lists'][$projectId]['debitors'][3] ?? false];
        }
        if ($action === 'logout') {
            $_SESSION = [];
            sessionCookie(1);
            session_destroy();
            redirectHome();
        }
        if ($codeLogin && ($action === 'request-code' || ($action === 'verify-code' && input('request_code') === '1'))) {
            $identifier = trim(input('email'));
            if ($identifier === '' || strlen($identifier) > 254) {
                throw new DomainException('Indiquez votre adresse courriel ou votre pseudonyme.');
            }
            $accounts->requestCode($identifier, $_SERVER['REMOTE_ADDR']);
            $_SESSION['notice'] = Accounts::localMailbox()
                ? 'Si ce compte autorise les codes, consultez le dossier privé storage/mail-test/ sur cet ordinateur. Le code est valable 5 minutes.'
                : 'Si ce compte autorise les codes, vérifiez votre boîte de réception et vos courriels indésirables. Le code est valable 5 minutes.';
            $_SESSION['code_address'] = $identifier;
            $_SESSION['remember_code'] = input('remember') === '1';
            header('Location: ./?page=code', true, 303);
            exit;
        }
        if (($codeLogin && $action === 'verify-code') || ($action === 'login' && !$email)) {
            $userId = $action === 'verify-code' ? $accounts->verifyCode(input('email'), input('code'))
                : $accounts->authenticate(input('email'), input('password'), input('code'), $_SERVER['REMOTE_ADDR']);
            session_regenerate_id(true);
            $_SESSION = ['user' => $userId, 'revision' => $accounts->profile($userId)['revision'],
                'via_code' => $action === 'verify-code', 'last' => time()];
            if (input('remember') === '1') {
                $_SESSION['expires'] = time() + 7 * 86400;
                sessionCookie($_SESSION['expires']);
            }
            redirectHome();
        }
        if (!$email) {
            http_response_code(403);
            throw new DomainException('Connectez-vous avec un compte administrateur du site.');
        }
        if ($action === 'send-document') {
            if (!$sendable) {
                http_response_code(403);
                throw new DomainException('Envoi réservé aux pièces émises d’un projet actif.');
            }
            $token = input('send_token');
            $expected = $_SESSION['outgoing'][$token] ?? null;
            unset($_SESSION['outgoing'][$token]);
            if ($expected !== $snapshot) {
                throw new DomainException('Envoi expiré ou pièce modifiée. Vérifiez la pièce avant de confirmer à nouveau.');
            }
            DocumentMail::send($outgoing, input('message'), $storage);
            $_SESSION['notice'] = $local ? 'Courriel de test déposé dans storage/mail-test. Aucun envoi externe.'
                : 'Courriel transmis au serveur de messagerie pour ' . $outgoing['recipient'] . '.';
            try {
                $projects->countDocumentAction($projectId, 'claim', $documentId, true);
            } catch (Throwable $exception) {
                // Ne pas proposer un nouvel envoi après acceptation du courriel.
                error_log('GSA compteur de courriels : ' . $exception->getMessage());
                $_SESSION['notice'] .= ' Le compteur d’envois n’a pas pu être mis à jour.';
            }
            unset($_GET['send']);
            header('Location: ./?' . http_build_query($_GET), true, 303);
            exit;
        }
        if ($siteAdmin && $page === 'roles' && in_array($action, ['change-role','grant-superadmin','remove-superadmin'], true)) {
            $guest = (int) input('guest');
            $search = mb_substr(trim(input('q')), 0, 80);
            $resultPage = max(1, (int) input('result_page'));
            if ($action === 'change-role') {
                $accounts->changeRole($_SESSION['user'], (int) input('project'), $guest, input('role'), input('previous'));
                $_SESSION['notice'] = 'Rôle du projet enregistré.';
            } else {
                $grant = $action === 'grant-superadmin';
                $accounts->changeSiteAdmin($_SESSION['user'], $guest, $grant);
                $_SESSION['notice'] = $grant ? 'Rôle de superadmin accordé.' : 'Rôle de superadmin retiré.';
            }
            $_SESSION['roles_filter'] = [$search, $resultPage];
            header('Location: ./?page=roles', true, 303);
            exit;
        }
        if ($page === 'projects' && $action === 'export-project') {
            $id = (int) input('source');
            if (($catalogue[$id]['role'] ?? null) !== 'owner') {
                http_response_code(403);
                throw new DomainException('Export réservé au propriétaire du projet.');
            }
            $stream = tmpfile();
            if (!$stream) throw new DomainException('Stockage temporaire indisponible.');
            $projects->exportProject($id, $stream);
            if (!rewind($stream)) throw new DomainException('Lecture de l’export impossible.');
            $slug = trim(preg_replace('/[^a-zA-Z0-9]+/', '-', $catalogue[$id]['name']), '-') ?: 'projet';
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="' . $slug . '-' . $today . '.msa"');
            fpassthru($stream);
            fclose($stream);
            return;
        }
        if ($page === 'projects' && $action === 'import-project') {
            if (!$siteAdmin) {
                http_response_code(403);
                throw new DomainException('Import réservé à l’administration du site.');
            }
            $file = $_FILES['archive'] ?? [];
            if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
                throw new DomainException('Transfert impossible. Choisissez un fichier .msa et vérifiez sa taille.');
            }
            $stream = fopen($file['tmp_name'], 'rb');
            if (!$stream) throw new DomainException('Lecture du fichier impossible.');
            $id = $projects->restoreProject($stream, input('name'));
            fclose($stream);
            $_SESSION['notice'] = 'Projet importé. Vous pouvez inviter les personnes autorisées depuis la configuration.';
            redirectProject($id, 'overview');
        }
        if ($page === 'profile' && $action === 'profile') {
            $codeOnly = input('mode') === 'code';
            if ($passwordUnconfirmed && input('mode') === 'password' && input('password') === '') {
                throw new DomainException('Définissez un mot de passe avant de désactiver la connexion par code.');
            }
            $accounts->saveProfile($_SESSION['user'], $profile['revision'], input('username'), input('mode'),
                $codeOnly ? '' : input('password'), $codeOnly ? '' : input('confirm_password'),
                isset($_POST['name']) ? input('name') : null);
            if (!$codeOnly && input('password') !== '') {
                unset($_SESSION['via_code']);
            }
            session_regenerate_id(true);
            if (isset($_SESSION['expires'])) sessionCookie($_SESSION['expires']);
            $_SESSION['revision'] = $profile['revision'] + 1;
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            $_SESSION['notice'] = 'Profil enregistré.';
            header('Location: ./?page=profile' . ($projectId ? '&p=' . $projectId : ''), true, 303);
            exit;
        }
        if ($project && $reportKey === 'budget' && $action === 'choose-budget') {
            $projects->chooseBudget($projectId, (int) input('budget'));
            redirectProject($projectId, BUDGET_PAGE . ($editing && $canManage ? '&edit=1' : ''));
        }
        if ($readOnly && $action !== 'search') {
            http_response_code(403);
            throw new DomainException('Ce projet est en lecture seule.');
        }
        if ($project && !$canManage && !in_array($action, ['search', 'participant', 'provider', 'receive', 'spend', 'budget-flow'], true)) {
            http_response_code(403);
            throw new DomainException('Administration du projet requise.');
        }
        if ($project && $reportKey === 'journal' && $undatedOnly && $editing && $action === 'date-entries') {
            if (input('complete') !== '1') {
                throw new DomainException('Sélection incomplète. Réduisez le nombre d’écritures et réessayez.');
            }
            $versions = is_array($_POST['entries'] ?? null) ? $_POST['entries'] : [];
            $date = input('date');
            $projects->dateEntries($projectId, $versions, $date);
            $count = count($versions);
            $_SESSION['notice'] = ($count === 1 ? '1 écriture datée' : "$count écritures datées")
                . ' du ' . implode('.', array_reverse(explode('-', $date))) . '.';
            if ($date < $start || $date > $end) {
                $_SESSION['notice'] .= ' Cette date se situe hors de la période affichée.';
            }
            redirectProject($projectId, 'documents&report=journal' . $periodQuery . ($editing ? '&edit=1' : ''));
        }
        if ($project && $reportKey === 'journal' && $action === 'correct-entry' && $editing) {
            $projects->correctEntry($projectId, input('entry'), input('version'), input('date'), input('amount'), input('label'));
            $_SESSION['notice'] = 'Écriture corrigée.';
            if ($cashCorrection) redirectProject($projectId, $cashCorrection);
            if ($undatedOnly && input('date') !== '') {
                $_SESSION['notice'] .= ' Elle figure désormais dans le journal du ' . implode('.', array_reverse(explode('-', input('date')))) . '.';
            } elseif (!$undatedOnly && (input('date') < $start || input('date') > $end)) {
                $_SESSION['notice'] .= ' La nouvelle date se situe hors de la période affichée.';
            }
            redirectProject($projectId, $fromOps ? $opsBack : BOOK_PAGE . $periodQuery);
        }
        if ($project && $reportKey === 'journal' && $action === 'manual-entry') {
            $projects->manualEntry($projectId, input('debit'), input('credit'), input('date'), input('amount'), input('label'), input('request'));
            $_SESSION['notice'] = 'Écriture enregistrée.';
            if (input('date') < $start || input('date') > $end) {
                $_SESSION['notice'] .= ' Sa date se situe hors de la période affichée.';
            }
            redirectProject($projectId, 'documents&report=journal' . $periodQuery);
        }
        if ($project && $page === 'settings' && in_array($action, ['invite', 'change-role', 'revoke'], true)) {
            if ($action === 'invite') {
                $accounts->invite($_SESSION['user'], $projectId, input('email'), input('role'));
                $_SESSION['notice'] = Accounts::localMailbox() ? 'Invitation de test déposée dans storage/mail-test.' : 'Invitation envoyée.';
            } elseif ($action === 'change-role') {
                $accounts->changeRole($_SESSION['user'], $projectId, (int) input('guest'), input('role'), input('previous') ?: null);
                $_SESSION['notice'] = 'Rôle enregistré.';
            } else {
                $accounts->revoke($_SESSION['user'], $projectId, (int) input('guest'));
                $_SESSION['notice'] = 'Accès retiré.';
            }
            redirectProject($projectId, 'settings');
        }
        if ($page === 'new-project' && $action === 'create-project') {
            $id = $projects->createProject(input('name'), input('fee'), input('base'), $_POST['codes'] ?? [],
                input('debtors'), input('creditors'), input('icon'), input('fiscal_start'), input('fiscal_end'),
                array_intersect_key($_POST, Projects::BILLING_FIELDS));
            $_SESSION['notice'] = 'Projet créé.';
            header('Location: ./?p=' . $id, true, 303);
            exit;
        }
        if ($page === 'projects' && in_array($action, ['archive-project', 'restore-project'], true)) {
            $id = (int) input('project');
            $archive = $action === 'archive-project';
            $projects->archiveProject($id, $archive);
            $_SESSION['notice'] = $catalogue[$id]['name'] . ($archive ? ' a été archivé.' : ' a été réactivé.');
            $_SESSION['project_filter'] = [mb_substr(trim(input('q')), 0, 80), max(1, (int) input('result_page'))];
            header('Location: ./?page=projects' . ($archived ? '&archived=1' : ''), true, 303);
            exit;
        }
        if ($project && $action === 'budget-types' && $page === 'settings' && !$reportKey) {
            $submittedTypes = [];
            foreach (Budget::DEFAULTS as $number => $default) {
                $submittedTypes[$number] = ['prefix' => input("type_prefix_$number"), 'name' => input("type_name_$number"),
                    'family' => input("type_family_$number"), 'negative' => (int) (input("type_negative_$number") === '1')];
            }
            $projects->configureBudgetTypes($projectId, $submittedTypes);
            $_SESSION['notice'] = 'Types de postes enregistrés.';
            redirectProject($projectId, 'settings');
        }
        if ($project && $action === 'chart' && $reportKey === 'plan') {
            $projects->saveChart($projectId, input('chart'), input('groups'), (array) ($_POST['automatic'] ?? []),
                input('revision'), input('opening_date') ?: null);
            $_SESSION['notice'] = 'Plan comptable enregistré.';
            redirectProject($projectId, PLAN_PAGE);
        }
        if ($project && $action === 'delete-account' && $reportKey === 'plan') {
            $projects->deleteAccount($projectId, (int) input('target'), input('revision'));
            $_SESSION['notice'] = 'Compte supprimé.';
            redirectProject($projectId, PLAN_PAGE);
        }
        if ($project && $action === 'layout' && in_array($reportKey, ['budget','balance','result','trial'], true)) {
            $projects->saveLayout($projectId, $reportKey, input('groups'), input('first_title'), input('second_title'), input('reset') === '1');
            $_SESSION['notice'] = 'Composition enregistrée.';
            redirectProject($projectId, 'documents&report=' . $reportKey . $periodQuery);
        }
        if ($project && $reportKey === 'budget' && $editing && $action === 'budget-version') {
            $selected = (int) input('budget');
            if (input('delete') === '1') {
                $projects->deleteBudgetVersion($projectId, $selected);
                $_SESSION['notice'] = 'Budget supprimé. Les comptes et les écritures sont conservés.';
            } else {
                $new = input('mode') === 'new';
                $projects->saveBudgetVersion($projectId, $new ? 0 : $selected, input('title'), input('start'), input('end'),
                    $new && input('copy') === '1' ? $selected : null);
                $_SESSION['notice'] = $new ? 'Budget créé.' : 'Budget modifié.';
            }
            redirectProject($projectId, BUDGET_PAGE . '&edit=1');
        }
        if ($project && $action === 'budget-item' && $page === 'budget-item') {
            if ((int) input('budget') !== $budgetId || (int) input('forecast') !== $forecastId) {
                throw new DomainException('La sélection a changé. Rouvrez le poste du budget.');
            }
            $number = isset($_POST['type_number']) ? (int) input('type_number') : null;
            $type = $project['budget_types'][$number] ?? null;
            $kind = $type ? $type['family'] . (input('negative') === '1' ? '_negative' : '') : null;
            $source = in_array($kind, ['asset', 'liability', 'income'], true) ? input($kind . '_source') : null;
            $projects->saveBudgetItem($projectId, $itemId, input('name'), input('amount'), $kind, $source ?: null, $number,
                isset($_POST['account_number']) ? input('account_number') : null, $budgetId,
                ['id' => $forecastId, 'start' => input('start'), 'end' => input('end'), 'date' => input('date'), 'revision' => input('forecast_revision'),
                    'overlap' => input('overlap'), 'confirmation' => input('confirmation')]);
            $_SESSION['notice'] = $itemId ? 'Poste modifié.' : 'Poste ajouté.';
            redirectProject($projectId, $fromOps ? $opsBack : ($fromPlan ? PLAN_PAGE : BUDGET_PAGE));
        }
        if ($project && $action === 'archive' && in_array($page, ['participant', 'provider'], true)) {
            $party = $page === 'participant' ? $personId : $providerId;
            $archive = input('archived') === '1';
            $projects->setArchived($projectId, $page, $party, $archive);
            $_SESSION['notice'] = $archive ? 'Fiche retirée. Vous pouvez la réactiver dans « Retirés ».' : 'Fiche réactivée.';
            $return = $page === 'participant' ? 'debitors' : 'creditors';
            header('Location: ./?p=' . $projectId . '&page=' . $return, true, 303);
            exit;
        }
        if ($project && $action === 'provider' && $page === 'provider') {
            $companyId = $projects->saveProvider($projectId, $providerId, input('name'), ($provider || !$canManage) ? null : input('total'),
                (int) input('target'), input('label'), input('due'), input('public_info'), input('notes'),
                !$provider && $canManage ? Attachment::upload() : null);
            $_SESSION['notice'] = $creditor . ' enregistré.';
            if (!$provider && $canManage && trim(input('total')) !== '') {
                $first = array_key_first($projects->invoices($projectId, $companyId));
                if ($first) $_SESSION['saved_print'] = [$projectId, documentUrl($projectId, 'invoice', $companyId, $first) . '&print=1'];
            }
            redirectProject($projectId, $formBack);
        }
        if ($project && $page === 'participant' && $action === 'participant') {
            $projects->saveParticipant($projectId, $personId, input('name'), input('email'), input('public_info'), input('notes'));
            $_SESSION['notice'] = $debtor . ' enregistré.';
            redirectProject($projectId, $formBack);
        }
        $sharedRate = $page === 'sharing' && $action === 'shared-expense' && input('refresh_rate') !== '';
        if ($page === 'sharing' && !$sharedRate) {
            if ($action === 'share-participation' && in_array(input('participate'), ['0','1'], true)
                && ($siteAdmin || (!$group['participates'] && input('participate') === '1'))) {
                $participate = input('participate') === '1';
                $projects->setShareParticipation($projectId, $participate);
                $_SESSION['notice'] = $participate ? 'Vous participez aux nouvelles dépenses de ce projet.'
                    : 'Vous ne comptez plus dans les nouvelles dépenses. Les parts déjà enregistrées sont conservées.';
            } elseif ($action === 'shared-expense') {
                if (!$group['manage'] && isset($_POST['payer'])) {
                    http_response_code(403);
                    throw new DomainException('Vous ne pouvez ajouter que vos propres dépenses.');
                }
                $validOn = $projects->addSharedExpense($projectId, input('label'), input('amount'), input('date'),
                    (array) ($_POST['shares'] ?? []), input('request'), (int) input('payer'), (int) input('expense'),
                    isset($_POST['currency']) ? input('currency') : null, input('base') ?: null);
                $_SESSION['notice'] = (input('expense') ? 'Dépense modifiée.' : 'Dépense partagée.')
                    . rateNotice($validOn, input('date'));
            } elseif ($action === 'cancel-shared-expense') {
                $projects->cancelSharedExpense($projectId, (int) input('expense'));
                $_SESSION['notice'] = 'Dépense annulée. Les parts et les soldes ont été recalculés.';
            } elseif ($group['manage'] && $action === 'shared-refund') {
                $projects->refundShare($projectId, (int) input('sender'), (int) input('recipient'),
                    input('amount'), input('date'), input('request'), (int) input('refund'));
                $_SESSION['notice'] = input('refund') ? 'Remboursement modifié.' : 'Remboursement enregistré.';
            } elseif ($group['manage'] && in_array($action, ['share-add','share-remove','share-restore'], true)) {
                $projects->changeShareMember($projectId, $action === 'share-add' ? 0 : (int) input('member'),
                    $action !== 'share-remove', input('name'));
                $_SESSION['notice'] = $action === 'share-remove' ? 'Personne retirée du partage. Historique conservé.' : 'Personne ajoutée au partage.';
            } elseif ($group['manage'] && $action === 'share-invite') {
                $accounts->invite($_SESSION['user'], $projectId, input('email'), 'sharing', true);
                $_SESSION['notice'] = Accounts::localMailbox() ? 'Invitation de test déposée dans storage/mail-test.' : 'Invitation envoyée.';
            } else {
                http_response_code(403);
                throw new DomainException('Action indisponible.');
            }
            redirectProject($projectId, 'sharing');
        }
        if ($project && $page === 'settlement' && $action === 'settlement') {
            $projects->settle($projectId, (int) input('sender'), (int) input('recipient'), input('amount'),
                input('date'), input('request'), $documentId);
            $_SESSION['notice'] = 'Remboursement enregistré.';
            redirectProject($projectId, $fromOps ? $opsBack : 'advances');
        }
        if ($sharedRate || ($project && input('refresh_rate') !== ''
            && (($page === $action && in_array($page, ['receive','spend','budget-flow'], true))
                || ($canManage && $page === $action && in_array($page, ['quote','invoice','settings'], true))
                || ($canManage && $page === 'ops' && $action === 'refresh-rate')))) {
            $rateJson = ($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json';
            $rateProject = $sharedRate ? $group : $project;
            $fromForm = !in_array($page, ['settings', 'ops'], true);
            $day = $fromForm ? input('date') : input('refresh_rate');
            $code = input('currency');
            if ($fromForm && ($code === $rateProject['base_currency']
                || (!in_array($code, $rateProject['currencies'], true) && $code !== ($document['currency'] ?? null)))) {
                throw new DomainException('Choisissez une devise étrangère du projet.');
            }
            if ($rateJson || $page !== 'ops') session_write_close();
            $rates = $accounts->rates();
            $daily = $rates->forDay($day, manual: true);
            if (!$daily) throw new MissingRate($day);
            $notice = 'Cours OFDF du ' . implode('.', array_reverse(explode('-', $daily['valid_on'])));
            if ($daily['valid_on'] !== $day) $notice .= ' retenu pour le ' . implode('.', array_reverse(explode('-', $day)));
            if ($fromForm) {
                $rate = $rates->pair($day, $code, $rateProject['base_currency'], false);
                $notice .= ' · 1 ' . $code . ' = ' . Rates::display($rate['numerator'], $rate['denominator'])
                    . ' ' . $rateProject['base_currency'] . '. Vérifiez ' . match ($page) {
                        'sharing' => 'la dépense', 'quote' => 'le devis', 'invoice' => 'la facture', default => 'le mouvement',
                    }
                    . ' avant de l’enregistrer.';
            } else {
                $notice .= $page === 'settings' ? ' disponible. Vérifiez la configuration avant de l’enregistrer.' : ' disponible.';
            }
            if ($rateJson) {
                header('Content-Type: application/json');
                echo json_encode(['notice' => $notice]);
                return;
            }
            $rateRefreshed = true;
            if ($page === 'ops') {
                $_SESSION['notice'] = $notice;
                redirectProject($projectId, 'ops&resume=1');
            }
            require __DIR__ . '/view.php';
            return;
        }
        if ($action === 'delete-invoice') {
            if (empty($canManage) || !$document || !in_array($page, ['claim','invoice'], true) || $claimKind === 'quote'
                || input('confirm') !== 'delete') {
                http_response_code(403);
                throw new DomainException('Suppression de facture indisponible.');
            }
            $issued = $page === 'claim';
            $projects->deleteInvoice($projectId, $issued, $issued ? $personId : $providerId, $documentId, input('revision'));
            $_SESSION['notice'] = 'Facture supprimée.';
            redirectProject($projectId, $formBack);
        }
        if ($project && $page === $action && in_array($page, $documents, true)) {
            $validOn = null;
            if ($page === 'claim') {
                if (input('kind') !== $claimKind) {
                    throw new DomainException('Le type de document a changé. Rechargez le formulaire.');
                }
                $contactId = $personId ?: (int) input('person');
                $projects->saveClaim($projectId, $contactId, $documentId, $claimKind,
                    input('amount'), input('label'), input('due'), input('status'), input('request'),
                    isset($_POST['currency']) ? input('currency') : null,
                    isset($_POST['income_item']) ? (int) input('income_item') : null);
            } elseif ($page === 'quote') {
                $contactId = (int) input('provider');
                $validOn = $projects->saveQuote($projectId, $documentId, (int) input('target'), $contactId,
                    input('amount'), input('label'), input('status'), input('request'), Attachment::upload(), input('remove_file') === '1',
                    isset($_POST['currency']) ? input('currency') : null, isset($_POST['date']) ? input('date') : null);
            } else {
                $contactId = $providerId ?: (int) input('provider');
                $validOn = $projects->saveInvoice($projectId, $contactId, $documentId, input('amount'),
                    input('label'), input('due'), input('request'), (int) input('target'), Attachment::upload(), input('remove_file') === '1',
                    isset($_POST['currency']) ? input('currency') : null, isset($_POST['date']) ? input('date') : null);
            }
            $quoteSaved = $page === 'quote' || $claimKind === 'quote';
            $_SESSION['notice'] = ($quoteSaved ? 'Devis enregistré.' : 'Facture enregistrée.') . rateNotice($validOn, input('date'));
            $savedId = $documentId ?: $projects->savedDocumentId($projectId, $page, input('request'));
            if (!$debtorPanel && $savedId) {
                $_SESSION['saved_print'] = [$projectId, documentUrl($projectId, $page, $contactId, $savedId)
                    . ($page === 'claim' && $origin === BUDGET_PAGE ? '&income_item=' . $incomePost : '')
                    . '&print=1&from=' . ($fromRegister ? 'register&side=' . $side : ($fromStatement ? 'statement' : ($fromOps ? 'ops' : ($fromCreditors ? 'creditors' : 'list')))) . ($editing ? '&edit=1' : '')];
            }
            redirectProject($projectId, $formBack);
        }
        if ($project && $action === 'settings' && $page === 'settings') {
            $projects->saveSettings($projectId, input('base'), $_POST['codes'] ?? [], input('debtors'), input('creditors'),
                input('name'), icon: isset($_POST['icon']) ? input('icon') : null,
                fiscalStart: input('fiscal_start'), fiscalEnd: input('fiscal_end'),
                billing: array_intersect_key($_POST, Projects::BILLING_FIELDS));
            $_SESSION['notice'] = 'Configuration enregistrée.';
            header('Location: ./?p=' . $projectId . '&page=settings', true, 303);
            exit;
        }
        if ($project && $action === $page && in_array($action, ['receive', 'spend', 'budget-flow'], true)) {
            if (input('base') !== $project['base_currency']) {
                throw new DomainException('Rechargez le formulaire pour vérifier la devise de base.');
            }
            $match = input('match') ?: 'none';
            $income = $action === 'receive';
            if ($fixedParty && (int) input($income ? 'target' : 'provider') !== $fixedParty['id']) {
                throw new DomainException('Le tiers ne correspond pas à la fiche ouverte. Rechargez le formulaire.');
            }
            if ($match === 'auto' && ($document['match'] ?? null) !== 'auto') {
                throw new DomainException('Sélectionnez une facture ou laissez le paiement non affecté.');
            }
            $flow = $action === 'budget-flow';
            if ($flow && input('flow_kind') !== $flowKind) {
                throw new DomainException('Le type du poste a changé. Rechargez le formulaire.');
            }
            $label = input('label');
            if ($flow && trim($label) === '') {
                $label = array_column($project['items'], 'name', 'id')[(int) input('target')] ?? '';
            }
            $validOn = $projects->record($projectId, $flow ? $flowKind : $action, (int) input('target'), input('amount'), input('date'),
                input('currency'), $label, input('request'), (int) input('provider') ?: null, input('deposit') === '1',
                $match, (int) input('payer'), array_keys($document['parts'] ?? []), $documentId,
                isset($_POST['income_item']) ? (int) input('income_item') : null, input('reversal') === '1',
                ['snapshot'=>input('balance_snapshot'), 'partial'=>input('partial'), 'reduction'=>input('reduction'),
                    'discount'=>input('discount'), 'account'=>input('discount_account')]);
            $_SESSION['notice'] = $documentId ? 'Mouvement modifié.' : ($flow ? 'Mouvement enregistré.'
                : ($income ? 'Encaissement enregistré.' : 'Dépense enregistrée.'));
            $_SESSION['notice'] .= rateNotice($validOn, input('date'));
            redirectProject($projectId, $formBack);
        }
        if ($action === 'search' && $page === 'documents' && ($_GET['report'] ?? '') === 'budget') {
            redirectProject($projectId, BUDGET_PAGE . ($editing ? '&edit=1' : ''));
        }
        if (($register || in_array($page, ['overview', 'debitors', 'creditors', 'projects', 'roles', 'ops'], true)) && $action === 'search') {
            if ($page === 'ops' && isset($_POST['kind'])) {
                $kind = input('kind');
                $partyFilter = input('party');
                $postFilter = (int) input('item');
            }
            if (($register || $page === 'ops') && isset(Projects::OPERATION_COLUMNS[input('sort')])) {
                $opsOrder = input('sort');
                $opsDescending = ($_GET['direction'] ?? '') === 'desc';
            }
            $search = mb_substr(trim(input('q')), 0, 80);
            if (in_array(input('size'), ['10', '20', '50', '0'], true)) {
                $size = $_SESSION['sizes'][$projectId][$listKey] = (int) input('size');
            }
            $resultPage = $size ? max(1, (int) input('result_page')) : 1;
        } elseif ($page !== 'updates') {
            http_response_code(403);
            throw new DomainException('Action indisponible.');
        } elseif ($action === 'check') {
            $updates = new Updates(Updates::github(...));
            unset($_SESSION['candidate']);
            $candidate = $updates->check();
            if (!$candidate) {
                $notice = 'Aucune version publiée sur GitHub pour le moment.';
            } elseif (version_compare($candidate['version'], $version, '>')) {
                $_SESSION['candidate'] = $candidate['id'];
                $notice = 'La version ' . Updates::versionLabel($candidate['version']) . ' est disponible.';
            } else {
                $notice = 'Vous utilisez déjà la dernière version disponible.';
                $candidate = null;
            }
        } elseif ($action === 'install' && !$local && isset($_SESSION['candidate'])
            && hash_equals($_SESSION['candidate'], input('id'))) {
            $updates = new Updates(Updates::github(...));
            unset($_SESSION['candidate']);
            $updates->install(input('id'), $storage, $release, $lock, $accounts);
            $_SESSION['notice'] = 'Mise à jour installée.';
            redirectHome();
        } else {
            http_response_code(403);
            throw new DomainException('Action indisponible. Relancez la vérification.');
        }
    } catch (PaymentGap $paymentGap) {
        // Le formulaire présente les choix sans enregistrer de mouvement intermédiaire.
    } catch (DomainException $exception) {
        $error = $exception->getMessage();
        if ($exception instanceof MissingRate) {
            $missingDay = $exception->day;
            if ($page === 'quote') $error .= ' Vous pouvez garder le devis en attente.';
        }
        if (!empty($rateJson)) {
            header('Content-Type: application/json');
            echo json_encode(['error' => $error, 'retryIn' => $exception->retryIn ?? 0]);
            return;
        }
        if (!empty($exception->retryIn)) $error .= " Réessayez dans $exception->retryIn s.";
        if ($exception instanceof BudgetOverlap) $forecastOverlap = $exception;
    } catch (Throwable $exception) {
        error_log('GSA: ' . $exception->getMessage());
        $error = 'L’opération a échoué. Consultez le journal du serveur.';
    }
}

if ($siteAdmin && $page === 'roles') {
    if (isset($_SESSION['roles_filter']) && $_SERVER['REQUEST_METHOD'] === 'GET') {
        [$search, $resultPage] = $_SESSION['roles_filter'];
        unset($_SESSION['roles_filter']);
    }
    $listing = Projects::directory($accounts->roleDirectory($_SESSION['user']), $search, $resultPage, $size);
} elseif ($email && $page === 'projects') {
    if (isset($_SESSION['project_filter']) && $_SERVER['REQUEST_METHOD'] === 'GET') {
        [$search, $resultPage] = $_SESSION['project_filter'];
        unset($_SESSION['project_filter']);
    }
    $listing = Projects::directory($catalogue, $search, $resultPage, $size, $archived);
    $counts = $projects->projectCounts(array_column($listing['rows'], 'id'));
} elseif ($project && $register) {
    $listing = $projects->journal($project, $kind, $side, 0, $search, $resultPage, $size, $opsOrder, $opsDescending);
    $_SESSION['register'][$projectId][$listKey] = [$search, $listing['page'], $opsOrder, $opsDescending];
} elseif ($project && $page === 'ops') {
    if (in_array($kind, ['billed', 'charge'], true)) {
        $kind = 'invoice';
    }
    if ($debtorPanel && in_array($kind, ['receipt', 'invoice'], true)) {
        $listing = $projects->journal($project, $kind, $partyFilter, 0, '', 1, 0);
    } else {
        $listing = $projects->journal($project, $kind, $partyFilter, $postFilter, $search, $resultPage, $size, $opsOrder, $opsDescending);
        $_SESSION['sort'][$projectId]['ops'] = [$opsOrder, $opsDescending];
        $_SESSION['journal'][$projectId] = [$kind, $partyFilter, $postFilter, $search, $listing['page']];
    }
} elseif ($project && $page === 'overview') {
    $results = $projects->search($projectId, $search, $resultPage, $size);
    $_SESSION['lists'][$projectId]['overview'] = [$search, $resultPage, $size];
}
if ($project && ($reportKey === 'budget' || $page === 'overview')) {
    $project = $projects->budgetReport($project);
}
require __DIR__ . '/view.php';
