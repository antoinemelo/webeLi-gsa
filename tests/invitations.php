<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    exit;
}
// Force PHP mail() to use an isolated file. Never use the machine's real mailer in this test.
if (!isset($argv[1])) {
    $dir = sys_get_temp_dir() . '/msa-invite-' . bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    try {
        $cmd = [PHP_BINARY, '-d', 'sendmail_path=/bin/cat > ' . escapeshellarg($dir . '/mail'), __FILE__, $dir];
        $status = proc_close(proc_open($cmd, [STDIN, STDOUT, STDERR], $pipes));
    } finally {
        foreach (glob("$dir/*") as $path) unlink($path);
        rmdir($dir);
    }
    exit($status);
}
$dir = $argv[1];
if (ini_get('sendmail_path') !== '/bin/cat > ' . escapeshellarg($dir . '/mail')) {
    throw new RuntimeException('Boîte de test absente.');
}
putenv("MSA_STORAGE_DIR=$dir");
putenv('MSA_DEV=0');
putenv('MSA_MAIL_FROM=noreply@example.invalid');
putenv('MSA_PUBLIC_URL=https://example.invalid/msa/');
require dirname(__DIR__) . '/bootstrap.php';
require "$app/Accounts.php";
require "$app/Projects.php";
require "$app/Rates.php";
require "$app/DocumentMail.php";

function check(bool $ok): void
{
    if (!$ok) throw new RuntimeException('Échec ligne ' . debug_backtrace()[0]['line']);
}
function rejects(Closure $operation): void
{
    try {
        $operation();
    } catch (DomainException) {
        return;
    }
    throw new RuntimeException('Échec ligne ' . debug_backtrace()[0]['line']);
}

$accounts = new Accounts($dir);
file_put_contents("$dir/activation", $pin = bin2hex(random_bytes(12)));
$ownerEmail = 'owner@example.invalid';
rejects(fn () => $accounts->authenticate($ownerEmail, 'Début!1', $pin, 'tester'));
$owner = $accounts->authenticate($ownerEmail, 'Début!12', $pin, 'tester');
$service = $accounts->projects($owner);
$id = $service->createProject('Projet de test');
$other = $service->createProject('Autre projet');
check(array_column($accounts->accessList($owner, $id), 'role') === ['owner']);
$service->addBudgetItem($id, 'Bus', '500');
$email = 'guest@example.invalid';
$accounts->invite($owner, $id, $email, 'entry');
$mail = file_get_contents("$dir/mail");
check(str_contains($mail, 'Projet de test') && preg_match('/code GSA est ([0-9]{4})/', $mail, $match) === 1);
$code = $match[1];
$guest = $accounts->verifyCode($email, $code);
check($accounts->profile($guest)['mode'] === 'code' && !$accounts->profile($guest)['has_password']);
rejects(fn () => $accounts->saveProfile($guest, 0, 'luc', 'password', '', ''));
foreach (['École!1', 'abcde123!', 'A1234567'] as $invalid) {
    rejects(fn () => $accounts->saveProfile($guest, 0, 'luc', 'both', $invalid, $invalid));
}
$password = 'Essai!42';
$accounts->saveProfile($guest, 0, 'luc', 'both', $password, $password);
check($accounts->authenticate('LUC', $password, '', 'guest') === $guest);
check($accounts->profile($guest)['mode'] === 'both' && !isset($accounts->profile($guest)['password_hash']));
rejects(fn () => $accounts->saveProfile($owner, 0, 'Luc', 'both', '', ''));
rejects(fn () => $accounts->saveProfile($owner, 0, '', 'password', 'Accès!1', 'Accès!1'));
$accounts->saveProfile($owner, 0, '', 'password', 'Accès!12', 'Accès!12');
check($accounts->authenticate($ownerEmail, 'Accès!12', '', 'tester') === $owner);
rejects(fn () => $accounts->saveProfile($guest, 0, 'luc', 'both', '', ''));
check(array_column($accounts->accessList($owner, $id), 'role') === ['owner', 'entry']);
check(array_column($accounts->accessList($owner, $other), 'id') === [$owner]);
rejects(fn () => $accounts->accessList($guest, $id));
rejects(fn () => $accounts->verifyCode($email, $code));
check(!$accounts->siteAdmin($guest) && $accounts->authenticate($email, $password, '', 'guest') === $guest);
$entry = $accounts->projects($guest);
check(array_keys($entry->catalogue()) === [$id] && $entry->read($id)['role'] === 'entry');
rejects(fn () => $entry->read($other));
rejects(fn () => $entry->contactNotes($id, 1, true));
rejects(fn () => $entry->contactNotes($id, 1, false));
rejects(fn () => $entry->addBudgetItem($id, 'Refus', '100'));
$initial = $entry->read($id)['version']['id'];
$next = $service->saveBudgetVersion($id, 0, 'Autre budget', '2025-01-01', '2025-12-31');
check($entry->read($id)['version']['id'] === $initial && $entry->read($id)['planned'] === 50000);
$entry->chooseBudget($id, $next);
$service->chooseBudget($id, $initial);
check($entry->read($id)['planned'] === 0 && $service->read($id)['planned'] === 50000);
rejects(fn () => $entry->saveBudgetVersion($id, $initial, 'Refus', '2025-01-01', '2025-02-01'));
rejects(fn () => $entry->saveBudgetVersion($id, 0, 'Refus', '2025-01-01', '2025-02-01'));
rejects(fn () => $entry->deleteBudgetVersion($id, $next));
rejects(fn () => $entry->chooseBudget($other, $service->read($other)['version']['id']));
rejects(fn () => $entry->manualEntry($id, 'cash', 'called', '2025-01-01', '50', 'Refus', bin2hex(random_bytes(16))));
rejects(fn () => $entry->saveChart($id, '6000 - Bus', '', [], Chart::revision($entry->read($id))));
$service->addBudgetItem($id, 'Compte inutilisé', '');
$unused = $service->read($id);
$unusedId = $unused['items'][1]['id'];
rejects(fn () => $entry->deleteAccount($id, $unusedId, Chart::revision($unused)));
rejects(fn () => $entry->saveLayout($id, 'result', '', '', '', false));
rejects(fn () => $entry->configureBudgetTypes($id, Budget::DEFAULTS));
rejects(fn () => $entry->saveSettings($id, 'CHF', [], null, null, null, Budget::DEFAULTS));
rejects(fn () => $entry->saveSettings($id, 'CHF', [], null, null, billing:['payment_details'=>'Autre banque']));
rejects(fn () => $entry->archiveProject($id, true));
rejects(fn () => $entry->createProject('Interdit'));
rejects(fn () => $accounts->invite($guest, $id, 'no@example.invalid', 'admin'));
$entry->record($id, 'spend', 1, '8', Rates::today(), 'CHF', 'Ticket', bin2hex(random_bytes(16)));
check(count($entry->search($id)['rows']) === 1 && $service->read($id)['spent'] === 800);
$db = new PDO('sqlite:' . $dir . '/msa.sqlite');
$db->exec('UPDATE access_codes SET sent = sent - 100');
$accounts->requestCode('Luc', 'test');
$mail = file_get_contents("$dir/mail");
check(str_contains($mail, 'From: GSA <noreply@example.invalid>') && str_contains($mail, 'Subject: Code GSA'));
check(str_contains($mail, 'https://example.invalid/msa/?page=code') && str_contains($mail, 'Content-Transfer-Encoding: 8bit'));
preg_match('/code GSA est ([0-9]{4})/', $mail, $match);
check($accounts->verifyCode($email, $match[1]) === $guest);
rejects(fn () => $accounts->verifyCode('Luc', $match[1]));
$accounts->saveProfile($guest, 1, 'luc', 'password', '', '');
$db->exec('UPDATE access_codes SET sent = sent - 100');
$accounts->requestCode('luc', 'test');
check($db->query('SELECT hash FROM access_codes')->fetchColumn() === '');
$accounts->saveProfile($guest, 2, 'luc', 'code', '', '');
rejects(fn () => $accounts->authenticate($email, $password, '', 'guest'));
rejects(fn () => $accounts->saveProfile($guest, 3, 'luc', 'both', '', ''));
$db->exec('UPDATE access_codes SET sent = sent - 100');
$accounts->invite($owner, $id, $email, 'admin');
check(array_column($accounts->accessList($guest, $id), 'role') === ['owner', 'admin']);
rejects(fn () => $accounts->revoke($guest, $id, $owner));
rejects(fn () => $accounts->revoke($guest, $id, $guest));
$entry->deleteAccount($id, $unusedId, Chart::revision($entry->read($id)));
check(count($service->read($id)['items']) === 1);
$entry->saveBudgetItem($id, 1, 'Transport', '800');
check($entry->read($id)['planned'] === 80000);
check($service->read($id)['planned'] === 50000);
preg_match('/code GSA est ([0-9]{4})/', file_get_contents("$dir/mail"), $match);
for ($n = 0; $n < 5; $n++) {
    rejects(fn () => $accounts->verifyCode($email, $match[1] === '1111' ? '2222' : '1111'));
}
rejects(fn () => $accounts->verifyCode($email, $match[1]));
$accounts->revoke($owner, $id, $guest);
check(array_column($accounts->accessList($owner, $id), 'id') === [$owner]);
check(!$entry->catalogue() && !$entry->search($id)['rows']);
rejects(fn () => $entry->read($id));
rejects(fn () => $entry->chooseBudget($id, $initial));

// Le rôle restreint ne figure jamais dans les droits de la comptabilité.
$db->exec('DELETE FROM access_codes');
$accounts->invite($owner, $id, $email, 'sharing');
check(str_contains(file_get_contents("$dir/mail"), 'partage des frais uniquement'));
check($entry->catalogue()[$id]['role'] === 'sharing' && !$entry->projectCounts([$id]));
check(!$entry->search($id)['rows'] && !$entry->pieceNumbers($id));
rejects(fn () => $entry->read($id));
rejects(fn () => $entry->chooseBudget($id, $initial));
rejects(fn () => $entry->record($id, 'spend', 1, '1', Rates::today(), 'CHF', 'Refus', bin2hex(random_bytes(16))));
rejects(fn () => $entry->expenseGroup($other));
rejects(fn () => $accounts->invite($guest, $id, 'non@example.invalid', 'admin'));
rejects(fn () => $accounts->invite($owner, $id, $email, 'sharing', true));
$group = $entry->expenseGroup($id);
$mine = $group['me'];
$admin = $service->expenseGroup($id)['me'];
$outside = $service->expenseGroup($other)['me'];
check(count($group['people']) === 2 && $admin !== $mine && !$group['manage']);
$before = $service->read($id);
check(!isset($before['sharing']['people'][$mine]));
$key = static fn () => bin2hex(random_bytes(16));
$today = Rates::today();
// Le choix concerne uniquement le compte connecté dans ce projet.
rejects(fn () => $entry->setShareParticipation($id, false));
rejects(fn () => $entry->setShareParticipation($other, true));
$service->setShareParticipation($id, false);
$observing = $service->expenseGroup($id);
check($observing['manage'] && !$observing['participates'] && $observing['me'] === $admin);
check($service->catalogue()[$id]['can_share'] && $service->expenseGroup($other)['participates']);
check(array_keys($observing['people']) === [$mine] && !isset($entry->expenseGroup($id)['people'][$admin]));
check(isset($service->read($id)['sharing']['people'][$admin]));
rejects(fn () => $entry->addSharedExpense($id, 'Ancien formulaire', '10', $today, [$admin,$mine], $key()));
rejects(fn () => $service->addSharedExpense($id, 'Avance', '10', $today, [$mine], $key(), $admin));
$service->addSharedExpense($id, 'Saisie pour autrui', '10', $today, [$mine], $key(), $mine);
$forGuest = array_key_first($service->expenseGroup($id)['expenses']);
check($entry->expenseGroup($id)['expenses'][$forGuest]['author_id'] === $admin);
$service->cancelSharedExpense($id, $forGuest);
$service->setShareParticipation($id, true);
foreach ([[],[$mine,$mine],[$outside],['1xx'],[[$mine]]] as $invalid) {
    rejects(fn () => $entry->addSharedExpense($id, 'Repas', '12', $today, $invalid, $key()));
}
rejects(fn () => $entry->addSharedExpense($id, 'Repas', '10', $today, [$mine], $key(), $admin));
rejects(fn () => $service->addSharedExpense($id, 'Repas', '10', $today, [$mine], $key(), $outside));
rejects(fn () => $entry->addSharedExpense($id, 'Repas', '10', '2025-02-30', [$mine], $key()));
$once = $key();
for ($n = 0; $n < 2; $n++) {
    $entry->addSharedExpense($id, 'Repas', "6’540.01", $today, [$mine,$admin], $once);
}
$group = $entry->expenseGroup($id);
check($group['total'] === 654001 && count($group['expenses']) === 1);
check($group['people'][$mine]['advanced'] === 654001 && $group['people'][$mine]['part'] === 327000);
check($group['suggestions'] === [[$admin,$mine,327001]]);
$service->setShareParticipation($id, false);
$historical = $entry->expenseGroup($id);
check(!$historical['people'][$admin]['active'] && $historical['expenses'] === $group['expenses']);
check($historical['suggestions'] === $group['suggestions']);
rejects(fn () => $entry->refundShare($id, $admin, $mine, '1', $today, $key()));
rejects(fn () => $service->refundShare($id, $admin, $mine, '3270.02', $today, $key()));
$service->refundShare($id, $admin, $mine, '3270', $today, $key());
$service->setShareParticipation($id, true);
check($entry->expenseGroup($id)['suggestions'] === [[$admin,$mine,1]]);
$originalExpense = array_key_first($group['expenses']);
rejects(fn () => $entry->cancelSharedExpense($id, $originalExpense));
$duplicate = $key();
$entry->addSharedExpense($id, 'Doublon', '9', $today, [$mine,$admin], $duplicate);
$extra = max(array_keys($entry->expenseGroup($id)['expenses']));
rejects(fn () => $service->cancelSharedExpense($id, $extra));
rejects(fn () => $service->cancelSharedExpense($other, $extra));
$entry->cancelSharedExpense($id, $extra);
rejects(fn () => $entry->cancelSharedExpense($id, $extra));
rejects(fn () => $entry->addSharedExpense($id, 'Double', '1', $today, [$mine], $key(),0,$extra));
$entry->addSharedExpense($id, 'Doublon', '9', $today, [$mine,$admin], $duplicate);
check($entry->expenseGroup($id)['total'] === 654001 && $entry->expenseGroup($id)['suggestions'] === [[$admin,$mine,1]]);
$refund = array_key_first($entry->expenseGroup($id)['refunds']);
$service->refundShare($id, $admin, $mine, '3000', $today, $key(), $refund);
check($service->expenseGroup($id)['suggestions'] === [[$admin,$mine,27001]]);
$service->refundShare($id, $admin, $mine, '3270', $today, $key(), $refund);
$service->archiveProject($id, true);
rejects(fn () => $service->setShareParticipation($id, false));
rejects(fn () => $entry->addSharedExpense($id, 'Repas', '1', $today, [$mine], $key()));
$service->archiveProject($id, false);
$accounts->revoke($owner, $id, $guest);
rejects(fn () => $entry->expenseGroup($id));
rejects(fn () => $service->addSharedExpense($id, 'Repas', '1', $today, [$mine], $key()));
check(!$service->expenseGroup($id)['people'][$mine]['active']);
$db->exec('DELETE FROM access_codes');
$accounts->invite($owner, $id, $email, 'sharing');
check($entry->expenseGroup($id)['me'] === $mine);
$service->refundShare($id, $admin, $mine, '0.01', $today, $key());
check(!$entry->expenseGroup($id)['suggestions']);
$after = $service->read($id);
foreach (['cash','spent','planned','received','budget'] as $field) check($before[$field] === $after[$field]);
check(count($service->entries($id)) === 1);
// Changer les droits comptables ne crée ni fiche de tiers ni nouvelle personne à rembourser.
rejects(fn () => $accounts->changeRole($guest, $id, $guest, 'admin'));
rejects(fn () => $accounts->changeRole($owner, $id, $guest, 'owner'));
$accounts->changeRole($owner, $id, $guest, 'viewer');
check($entry->read($id)['role'] === 'viewer' && count($entry->entries($id)) === 1);
rejects(fn () => $entry->record($id, 'spend', 1, '1', $today, 'CHF', 'Refus', $key()));
rejects(fn () => $entry->saveParticipant($id, 0, 'Luc', $email));
rejects(fn () => $entry->saveProvider($id, 0, 'Librairie', '', 1, ''));
rejects(fn () => $entry->saveBudgetItem($id, 1, 'Transport', '600'));
rejects(fn () => $accounts->changeRole($guest, $id, $owner, 'entry'));
$entry->addSharedExpense($id, 'Train', '20', $today, [$mine, $admin], $key());
foreach (['entry','admin','sharing'] as $role) {
    $accounts->changeRole($owner, $id, $guest, $role);
    $current = $entry->expenseGroup($id);
    check($current['me'] === $mine && count($current['expenses']) === 2);
    check($entry->catalogue()[$id]['role'] === $role);
    check($current['manage'] === ($role === 'admin'));
}
rejects(fn () => $entry->read($id));
check($service->read($id)['people'] === $after['people']);
rejects(fn () => $entry->entries($after));
rejects(fn () => $entry->journal($after, '', '', 0, '', 1, 10));
// Seul l’auteur peut réviser une dépense, même si un autre membre a payé.
$service->changeShareMember($id, 0, true, 'Sans compte');
$people = $service->expenseGroup($id)['people'];
$named = array_key_last($people);
check($people[$named]['name'] === 'Sans compte' && $people[$named]['active']);
rejects(fn () => $entry->changeShareMember($id, 0, true, 'Interdit'));
rejects(fn () => $service->changeShareMember($id, $admin, false));
rejects(fn () => $service->changeShareMember($id, $outside, false));
$service->addSharedExpense($id,'Train','24',$today,[$mine,$named],$key(),$mine);
$expense = max(array_keys($service->expenseGroup($id)['expenses']));
rejects(fn () => $entry->addSharedExpense($id,'Refus','44',$today,[$mine],$key(),0,$expense));
$service->addSharedExpense($id,'Bus','20.01',$today,[$mine,$named],$key(),$named,$expense);
$changed = $service->expenseGroup($id)['expenses'][$expense];
check($changed['label'] === 'Bus' && $changed['amount'] === 2001 && array_sum($changed['parts']) === 2001);
$service->changeShareMember($id, $named, false);
check(!$service->expenseGroup($id)['people'][$named]['active']);
rejects(fn () => $service->addSharedExpense($id,'Repas','6',$today,[$named],$key()));
$service->changeShareMember($id, $named, true);
check($service->expenseGroup($id)['people'][$named]['active'] === 1);
$accounts->changeRole($owner, $id, $guest, 'entry');
$service->changeShareMember($id, $mine, false);
check($entry->read($id)['role'] === 'entry' && !$entry->catalogue()[$id]['can_share']);
rejects(fn () => $entry->expenseGroup($id));
rejects(fn () => $entry->addSharedExpense($id,'Non','6',$today,[$mine],$key()));
rejects(fn () => $accounts->invite($owner, $id, $email, 'sharing', true));
check($entry->read($id)['role'] === 'entry' && !$entry->catalogue()[$id]['can_share']);
$service->changeShareMember($id, $mine, true);
check($entry->expenseGroup($id)['me'] === $mine);
$service->changeShareMember($id, $mine, false);
$accounts->changeRole($owner, $id, $guest, 'sharing');
check($entry->expenseGroup($id)['me'] === $mine && $entry->catalogue()[$id]['can_share']);
rejects(fn () => $entry->read($id));
$service->changeShareMember($id, $mine, false);
check(!$entry->catalogue());
rejects(fn () => $entry->expenseGroup($id));
check($service->expenseGroup($id)['expenses'][$expense] === $changed);
// Le rôle du site est indépendant de celui des projets. Le créateur reste propriétaire après retrait.
rejects(fn () => $accounts->roleDirectory($guest));
rejects(fn () => $accounts->changeSiteAdmin($guest, $owner, false));
rejects(fn () => $accounts->changeSiteAdmin($owner, $owner, false));
$prior = $accounts->profile($guest)['revision'];
$accounts->changeSiteAdmin($owner, $guest, true);
check($accounts->profile($guest)['revision'] === $prior+1 && $accounts->siteAdmin($guest) === $email);
check(!isset($accounts->roleDirectory($guest)[$guest]));
$newProject = $entry->createProject('Nouveau');
$db->exec("INSERT INTO users(email,password_hash) VALUES ('participant@example.invalid','')");
$third = (int) $db->lastInsertId();
$db->exec("INSERT INTO project_access VALUES ($newProject,$third,'viewer')");
// Le nom affiché est indépendant de l’identifiant et accepte les homonymes.
rejects(fn () => $accounts->saveProfile($third, 0, '', 'code', '', '', str_repeat('É', 101)));
$accounts->saveProfile($third, 0, '', 'code', '', '', '  Léa de La Tour  ');
check($accounts->profile($third)['name'] === 'Léa de La Tour' && $accounts->profile($third)['username'] === null);
check(in_array('Léa de La Tour', array_column($entry->expenseGroup($newProject)['people'], 'name'), true));
$accounts->saveProfile($third, 1, 'lea', 'code', '', '', 'Léa Durand');
check($accounts->profile($third)['username'] === 'lea' && $accounts->profile($third)['name'] === 'Léa Durand');
$accounts->saveProfile($third, 2, 'lea', 'code', '', '', $accounts->profile($guest)['name']);
$homonyms = array_column($entry->expenseGroup($newProject)['people'], 'name');
check(count(array_unique($homonyms)) === 2 && str_contains($homonyms[0], ' · '));
$directory = $accounts->roleDirectory($owner);
check($directory[$third]['projects'][0]['role'] === 'viewer');
check($directory[$guest]['site_admin'] && $directory[$guest]['projects'][0]['role'] === 'owner');
$accounts->changeRole($owner, $newProject, $third, 'entry', 'viewer');
rejects(fn () => $accounts->changeRole($owner, $newProject, $third, 'admin', 'viewer'));
rejects(fn () => $accounts->changeRole($owner, $newProject, $guest, 'entry'));
$entry->archiveProject($newProject, true);
rejects(fn () => $accounts->changeRole($owner, $newProject, $third, 'admin'));
$entry->archiveProject($newProject, false);
$accounts->changeSiteAdmin($owner, $guest, false);
check(!$accounts->siteAdmin($guest) && $accounts->profile($guest)['revision'] === $prior+2);
rejects(fn () => $accounts->changeSiteAdmin($guest, $owner, false));
rejects(fn () => $entry->createProject('Interdit'));
check($entry->read($newProject)['role'] === 'owner');
$db->exec('DELETE FROM access_codes');
$accounts->requestCode($email, 'owner-test');
preg_match('/code GSA est ([0-9]{4})/', file_get_contents("$dir/mail"), $match);
check($accounts->verifyCode($email, $match[1]) === $guest);
// L’envoi reprend le courriel enregistré et exclut les données privées.
$entry->saveParticipant($newProject, 0, 'Zoé', 'avant@example.invalid');
$person = $entry->read($newProject)['people'][0]['id'];
$entry->saveParticipant($newProject, $person, 'Zoé', 'zoe@example.invalid', "Rue de l'Église 1", 'Note privée');
check($entry->participantEmail($newProject, $person) === 'zoe@example.invalid');
$entry->saveClaim($newProject,$person,0,'invoice','120.50','Entrée','2026-01-10','',$key());
$project = $entry->read($newProject);
$claim = array_values($entry->claims($newProject));
$bill = end($claim);
rejects(fn () => $service->claimRecipient($newProject, $bill['id'], $person));
rejects(fn () => $entry->claimRecipient($newProject, $bill['id'], $person+1));
rejects(fn () => $accounts->projects($third)->claimRecipient($newProject, $bill['id'], $person));
$mail = DocumentMail::prepare($entry, $project, $project['people'][0], $bill);
check($mail['pdf'] && $mail['recipient'] === 'zoe@example.invalid' && $mail['data']['total'] === '120.50 CHF');
check(!str_contains(serialize($mail), 'Note privée'));
rejects(fn () => DocumentMail::send(['recipient'=>"test@example.invalid\r\nBcc: autre@example.invalid"]+$mail, 'Test', $dir));
DocumentMail::send($mail, 'Bonjour', $dir);
$mime = file_get_contents("$dir/mail");
check(str_contains($mime, 'To: zoe@example.invalid') && str_contains($mime, 'multipart/mixed')
    && str_contains($mime, 'application/pdf') && str_contains($mime, 'JVBERi0'));
check(!DocumentPdf::supported(['contact'=>'東京']));
$entry->saveSettings($newProject, 'CHF', [], null, null, billing:['billing_address'=>"Rue du Pré 1\r\nFribourg",
    'billing_phone'=>'+41 26 000 00 00', 'payment_details'=>"Bénéficiaire 東京\nCompte de test"]);
$project = $entry->read($newProject);
$mail = DocumentMail::prepare($entry, $project, $project['people'][0], $bill);
check(!$mail['pdf'] && $mail['data']['issuer_info'] === "Rue du Pré 1\nFribourg\nTél. +41 26 000 00 00");
DocumentMail::send($mail, 'Bonjour', $dir);
check(str_contains(file_get_contents("$dir/mail"), 'text/plain'));
// Le partage répartit la contre-valeur en centimes et garde le cours lors d'une correction.
$fx = $service->createProject('Monnaies', '', 'EUR', ['EUR','CHF','USD']);
$service->changeShareMember($fx, 0, true, 'Kim');
$members = array_keys($service->expenseGroup($fx)['people']);
$db->exec("INSERT INTO fx_daily VALUES ('2025-07-01','2025-07-01',90000000,81000000)");
$db->prepare("INSERT INTO fx_attempts VALUES ('2025-07-02',?)")->execute([time()+900]);
$day = '2025-07-02';
$used = $service->addSharedExpense($fx, 'Taxi', '10.01', $day, $members, $key(), currency:'USD', expectedBase:'EUR');
$expense = array_values($service->expenseGroup($fx)['expenses'])[0];
check($used === '2025-07-01' && $expense['original_amount'] === 1001 && $expense['amount'] === 901);
check(array_values($expense['parts']) === [451,450]);
$edit = $expense['id'];
$db->exec("INSERT INTO fx_daily VALUES ('2025-07-02','2025-07-02',90000000,72000000)");
$service->saveCurrencies($fx, 'EUR', ['CHF','EUR']);
rejects(fn () => $service->addSharedExpense($fx, 'Taxi', '20', $day, $members, $key(), currency:'USD'));
rejects(fn () => $service->addSharedExpense($fx, 'Taxi', '20', $day, $members, $key(), expectedBase:'CHF'));
rejects(fn () => $service->addSharedExpense($fx, 'Taxi', '20', '2025-07-01', $members, $key(), edit:$edit, currency:'USD'));
check($service->addSharedExpense($fx, 'Taxi', '20', $day, $members, $key(), edit:$edit, currency:'USD') === $used);
check($service->expenseGroup($fx)['total'] === 1800);
$service->addSharedExpense($fx, 'Taxi', '9', $day, $members, $key(), edit:$edit, currency:'CHF');
check($service->expenseGroup($fx)['total'] === 1000);
$service->addSharedExpense($fx, 'Taxi', '9', $day, $members, $key(), edit:$edit, currency:'EUR');
$group = $service->expenseGroup($fx);
check($group['total'] === 900 && $group['expenses'][$edit]['currency'] === null);
check(!$db->query('PRAGMA foreign_key_check')->fetch());
echo "OK — courriels et PDF interceptés, code unique, superadmins, rôles, partage, annulations et remboursements.\n";
