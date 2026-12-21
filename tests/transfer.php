<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;
$dir = sys_get_temp_dir() . '/msa-transfer-' . bin2hex(random_bytes(8));
putenv("MSA_STORAGE_DIR=$dir");
require dirname(__DIR__) . '/bootstrap.php';
require "$app/Accounts.php";
require "$app/Projects.php";
require "$app/Rates.php";
require "$app/Reports.php";

function check(bool $condition): void
{
    if (!$condition) throw new RuntimeException('Échec ligne ' . debug_backtrace()[0]['line']);
}

function rejects(Closure $action): void
{
    try {
        $action();
    } catch (DomainException) {
        return;
    }
    throw new RuntimeException('Refus attendu ligne ' . debug_backtrace()[0]['line']);
}

function streamOf(string $data)
{
    $stream = fopen('php://temp', 'w+b');
    fwrite($stream, $data);
    rewind($stream);
    return $stream;
}

try {
    $accounts = new Accounts($dir);
    file_put_contents("$dir/activation", $pin = bin2hex(random_bytes(12)));
    $user = $accounts->authenticate('owner@example.invalid', bin2hex(random_bytes(12)), $pin, 'test');
    $p = $accounts->projects($user);
    $db = new PDO("sqlite:$dir/msa.sqlite");
    $id = $p->createProject('Course', '150', 'CHF', ['CHF','USD'], 'clients', 'suppliers', 'tent');
    $types = Budget::DEFAULTS;
    $types[6]['name'] = 'Dépenses';
    $p->configureBudgetTypes($id, $types);
    $p->addBudgetItem($id, 'Train', '120', accountNumber:'6001');
    $p->addBudgetItem($id, 'Recettes', '240', 'income', accountNumber:'3001');
    $p->saveBudgetVersion($id, 0, 'Version 2', '2025-01-01', '2025-12-31', 1);
    $p->saveLayout($id, 'budget', 'Trajet : 6000-6099', 'Revenus', 'Coûts', false);
    $p->saveParticipant($id, 0, 'Alex', 'alex@example.invalid', 'Contact', 'Note privée');
    $vendor = $p->saveProvider($id, 0, 'Rail', '80', 1);
    $key = static fn () => bin2hex(random_bytes(16));
    $date = '2025-05-01';
    $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');
    $p->saveQuote($id, 0, 1, $vendor, '95', 'Offre', 'pending', $key(), Attachment::prepare(streamOf($image)),
        currency:'USD', receivedOn:$date);
    $p->saveClaim($id, 1, 0, 'quote', '100', 'Prix', '', 'pending', $key(), 'USD', 2);
    $p->record($id, 'receive', 1, '75', $date, 'CHF', 'Premier', $key(), match:'1', incomeItem:2);
    $p->record($id, 'spend', 1, '50', $date, 'CHF', 'Billets', $key(), $vendor, match:'1',
        resolution:['snapshot'=>'f-1-8000-5000','partial'=>'no','reduction'=>'yes','discount'=>'25','account'=>'1']);
    $db->exec("INSERT INTO users(email,password_hash) VALUES ('invite@example.invalid','');
        INSERT INTO project_access VALUES(1,2,'admin')");
    new Rates($db);
    $db->exec("INSERT INTO fx_daily VALUES ('2025-05-01','2025-05-01',90000000,50000000)");
    $p->saveInvoice($id, $vendor, 1, '160', 'Billet', '', $key(), currency:'USD', receivedOn:$date);
    $p->addSharedExpense($id, 'Pique-nique', '20.06', $date, [1,2], $key(), 2, currency:'USD');
    $p->refundShare($id, 1, 2, '2', $date, $key());
    $p->record($id, 'spend', 1, '15.01', $date, 'CHF', 'Partage', $key(), payer:1, shares:[1,2]);
    $p->settle($id, 2, 1, '7.50', $date, $key());
    $p->manualEntry($id, '1', 'advance1', $date, '40', 'Avance', $key());
    $guest = $accounts->projects(2);
    rejects(fn () => $guest->exportProject($id, streamOf('')));
    $original = $p->read($id);
    $p->archiveProject($id, true);
    $stream = streamOf('');
    $p->exportProject($id, $stream);
    rewind($stream);
    $data = stream_get_contents($stream);
    foreach (['owner@example.invalid','invite@example.invalid','password_hash','request_id','"actor"','project_access'] as $secret) {
        check(!str_contains($data, $secret));
    }
    rejects(fn () => $guest->restoreProject(streamOf($data), 'Copie'));
    rejects(fn () => $p->restoreProject(streamOf($data)));
    rejects(fn () => $p->restoreProject(streamOf(substr($data, 0, -9)), 'Copie'));
    rejects(fn () => $p->restoreProject(streamOf(str_replace('Premier', 'Altéré', $data)), 'Copie'));
    // Une référence à un autre projet, même avec une somme de contrôle valide, doit faire échouer toute l’opération.
    $body = substr($data, 0, -65);
    foreach (['"claim_id":1'=>'"claim_id":99', '"credit":"advance1"'=>'"credit":"advance99"',
        '"version":6'=>'"version":9', '"expense_id":1'=>'"expense_id":99', '"amount":502'=>'"amount":501',
        '"discount_item":1'=>'"discount_item":99', '"exchange_difference":500'=>'"exchange_difference":510',
        '"original_amount":2006'=>'"original_amount":4400', '"base_amount":8000'=>'"base_amount":8001',
        '"mime":"image/png"'=>'"mime":"application/pdf"'] as $from => $to) {
        $broken = str_replace($from, $to, $body);
        check($broken !== $body);
        rejects(fn () => $p->restoreProject(streamOf($broken . hash('sha256', $broken) . "\n"), 'Copie'));
    }
    check(count($p->catalogue()) === 1);
    $copy = $p->restoreProject(streamOf($data), 'Copie');
    $view = $p->read($copy);
    check($copy === 2 && !$view['archived'] && $view['role'] === 'owner');
    check(count($accounts->accessList($user, $copy)) === 1 && !isset($guest->catalogue()[$copy]));
    foreach (['icon','debtors','creditors','currencies','budget_types','expected','applied','received','cash','planned','spent'] as $field) {
        check($original[$field] === $view[$field]);
    }
    check(Reports::financials($original) === Reports::financials($view));
    check($view['version']['title'] === 'Version 2' && count($view['versions']) === 2);
    check($view['layouts']['budget']['group_text'] === 'Trajet : 6000-6099');
    check($view['codes'][3] === '6001' && $view['codes'][4] === '3001');
    check($view['manual'][0]['debit'] === '3' && $view['manual'][0]['credit'] === 'advance3');
    check($view['sharing']['parts'][6] === [3=>751, 4=>750]);
    check($p->matching($copy, true)['links'][4][3] === 7500 && $p->matching($copy, false)['links'][5][2] === 8000);
    check($p->movement($copy,5)['discount_item'] === 3 && $p->movement($copy,5)['exchange_difference'] === 500);
    $bill = $p->invoices($copy, array_key_first($view['providers']))[2];
    check($bill['currency'] === 'USD' && $bill['amount'] === 16000 && $bill['base_amount'] === 8000);
    check($p->attachment($copy, 'quote', 2, true)['content'] === $image);
    check($p->attachment($copy, 'quote', 1, true) === null);
    check(array_column($p->entries($id), 'number') === array_column($p->entries($copy), 'number'));
    $group = $p->expenseGroup($copy);
    check($group['me'] === 3 && $group['total'] === 1003 && $group['suggestions'] === [[3,4,302]]);
    check(!$group['people'][4]['active']);
    rejects(fn () => $guest->expenseGroup($copy));
    rejects(fn () => $p->addSharedExpense($copy, 'Nouveau', '10', $date, [3,4], $key()));
    check(reset($group['expenses'])['cancellation'] === 'blocked');
    check(reset($group['expenses'])['currency'] === 'USD' && reset($group['expenses'])['original_amount'] === 2006);
    $version5 = str_replace('"version":6','"version":5',preg_replace('/,"discount_amount":\d+,"discount_item":(null|\d+),"exchange_difference":-?\d+/', '', $body));
    $version5 = str_replace("\"project_openings\"\nnull\n\"opening_balances\"\nnull\n", '', $version5);
    $fifth = $p->restoreProject(streamOf($version5 . hash('sha256', $version5) . "\n"), 'Version 5');
    check(array_values($p->matching($fifth,false)['bills'])[0]['open'] === 3000);
    $version4 = str_replace('"version":5','"version":4',substr($version5,0,strpos($version5,'"shared_exchange"')));
    $version4 = preg_replace('/,"currency":"USD","received_on":"2025-05-01","base_amount":8000,[^}]+/', '', $version4);
    $version4 = str_replace('"amount":16000,"label":"Billet"', '"amount":8000,"label":"Billet"', $version4);
    $fourth = $p->restoreProject(streamOf($version4 . hash('sha256', $version4) . "\n"), 'Version 4');
    check($p->expenseGroup($fourth)['total'] === 1003);
    $version3 = str_replace('"version":4','"version":3',str_replace(',"cancellation":"blocked"', '', $version4));
    $third = $p->restoreProject(streamOf($version3 . hash('sha256', $version3) . "\n"), 'Version 3');
    check(array_column($p->expenseGroup($third)['expenses'], 'cancellation') === ['blocked']);
    $version2 = str_replace('"version":3','"version":2',preg_replace('/,"(?:sharing_state|author_id|rate_valid_on)":(?:null|[0-9]+|"[^"]*")/', '', $version3));
    $older = $p->restoreProject(streamOf($version2 . hash('sha256', $version2) . "\n"), 'Version 2');
    check($p->expenseGroup($older)['total'] === 1003);
    $legacy = str_replace('"version":2','"version":1',substr($version2,0,strpos($version2,'"shared_expenses"')));
    $old = $p->restoreProject(streamOf($legacy . hash('sha256', $legacy) . "\n"), 'Version 1');
    check(!$p->expenseGroup($old)['expenses'] && $p->read($old)['cash'] === $original['cash']);
    $p->archiveProject($id, false);
    $p->saveChart($id, "1000 - Liquidité : 500\n2800 - Capital : 500", '', [], Chart::revision($p->read($id)));
    $archive = streamOf('');
    $p->exportProject($id, $archive);
    rewind($archive);
    $withOpening = stream_get_contents($archive);
    $restored = $p->restoreProject(streamOf($withOpening), 'Ouverture');
    $balances = $p->read($restored)['opening']['balances'];
    $capital = array_column($p->read($restored)['items'], 'id', 'name')['Capital'];
    check($balances === ['cash'=>50000, $capital=>-50000]);
    check(array_column($p->entries($id), 'number') === array_column($p->entries($restored), 'number'));
    $broken = str_replace('"balance":50000', '"balance":50001', substr($withOpening, 0, -65));
    rejects(fn () => $p->restoreProject(streamOf($broken . hash('sha256', $broken) . "\n"), 'Déséquilibré'));

    // Une facture réglée, même partiellement, ne peut jamais être effacée.
    foreach ([true, false] as $issued) {
        $revision = $p->invoiceRemoval($id, $issued, 1, 1);
        check(count($revision['payments']) === 1);
        rejects(fn () => $p->deleteInvoice($id, $issued, 1, 1, $revision['revision']));
    }
    rejects(fn () => $p->invoiceRemoval($id, true, 1, 2)); // devis
    $case = $p->createProject('Suppression');
    $p->saveParticipant($case, 0, 'Léa', 'lea@example.invalid');
    $client = $p->read($case)['people'][0]['id'];
    $p->addBudgetItem($case, 'Train', '100');
    $item = $p->read($case)['items'][0]['id'];
    $supplier = $p->saveProvider($case, 0, 'Agence', '', $item);
    $p->saveClaim($case, $client, 0, 'invoice', '100', 'Erreur émise', '', '', $key());
    $claim = array_key_first($p->claims($case));
    $before = $p->invoiceRemoval($case, true, $client, $claim);
    $p->record($case, 'receive', $client, '20', $date, 'CHF', 'Acompte', $key(), match:'auto');
    $linked = $p->invoiceRemoval($case, true, $client, $claim);
    check(count($linked['payments']) === 1);
    rejects(fn () => $p->deleteInvoice($case, true, $client, $claim, $before['revision']));
    rejects(fn () => $p->deleteInvoice($case, true, $client, $claim, $linked['revision']));
    $p->record($case, 'receive', $client, '20', $date, 'CHF', 'Acompte', $key(), match:'none',
        edit:array_key_first($linked['payments']));
    $p->saveClaim($case, $client, $claim, 'invoice', '101', 'Erreur corrigée', '', '', $key());
    rejects(fn () => $p->deleteInvoice($case, true, $client, $claim, $before['revision']));
    $current = $p->invoiceRemoval($case, true, $client, $claim);
    rejects(fn () => $guest->deleteInvoice($case, true, $client, $claim, $current['revision']));
    $db->exec("INSERT INTO project_access VALUES($case,2,'entry')");
    rejects(fn () => $guest->deleteInvoice($case, true, $client, $claim, $current['revision']));
    $db->exec("UPDATE project_access SET role='viewer' WHERE project_id=$case AND user_id=2");
    rejects(fn () => $guest->deleteInvoice($case, true, $client, $claim, $current['revision']));
    $db->exec("UPDATE project_access SET role='admin' WHERE project_id=$case AND user_id=2");
    rejects(fn () => $p->deleteInvoice($id, true, $client, $claim, $current['revision']));
    $guest->deleteInvoice($case, true, $client, $claim, $current['revision']);
    check(!$p->claims($case) && $p->read($case)['people'][0]['due'] === null && $p->read($case)['cash'] === 2000);
    check(!isset($p->entries($case)['d'.$claim]));
    $p->saveInvoice($case, $supplier, 0, '50', 'Erreur reçue', '', $key(), $item);
    $invoice = array_key_first($p->invoices($case, $supplier));
    $old = $p->invoiceRemoval($case, false, $supplier, $invoice);
    $p->saveInvoice($case, $supplier, $invoice, '50', 'Erreur reçue', '', $key(), $item, Attachment::prepare(streamOf($image)));
    rejects(fn () => $p->deleteInvoice($case, false, $supplier, $invoice, $old['revision']));
    $current = $p->invoiceRemoval($case, false, $supplier, $invoice);
    check($current['attached'] && $current['number'] === 100002);
    $p->archiveProject($case, true);
    rejects(fn () => $p->deleteInvoice($case, false, $supplier, $invoice, $current['revision']));
    $p->archiveProject($case, false);
    $p->deleteInvoice($case, false, $supplier, $invoice, $current['revision']);
    check(!$p->invoices($case, $supplier) && !$p->attachment($case, 'invoice', $invoice, true));
    check(!(int) $db->query("SELECT COUNT(*) FROM received_attachments WHERE invoice_id=$invoice")->fetchColumn());
    check($p->read($case)['providers'][$supplier]['total'] === null && !isset($p->entries($case)['f'.$invoice]));
    $archive = streamOf('');
    $p->exportProject($case, $archive);
    rewind($archive);
    $deleted = stream_get_contents($archive);
    check(!str_contains($deleted, 'Erreur') && str_contains($deleted, '"entry_key":"x100002"'));
    $broken = str_replace('"entry_key":"x100002"', '"entry_key":"x100009"', substr($deleted, 0, -65));
    rejects(fn () => $p->restoreProject(streamOf($broken . hash('sha256', $broken) . "\n"), 'Numéro incohérent'));
    $restored = $p->restoreProject(streamOf($deleted), 'Numéros réservés');
    foreach ([$case, $restored] as $projectId) {
        $view = $p->read($projectId);
        $supplierId = array_key_first($view['providers']);
        $p->saveInvoice($projectId, $supplierId, 0, '60', 'Nouvelle', '', $key());
        $next = array_key_first($p->invoices($projectId, $supplierId));
        check($next > $invoice && $p->pieceNumbers($projectId)['f'.$next] === 100003);
        $p->saveClaim($projectId, $view['people'][0]['id'], 0, 'invoice', '10', 'Autre', '', '', $key());
        check(array_key_first($p->claims($projectId)) > $claim);
    }
    echo "OK — suppression après détachement, justificatifs, anciens liens et numéros réservés après transfert.\n";
    $billing = ['billing_name'=>'Cercle du Lac', 'billing_address'=>"Rue du Lac 9\n1000 Lausanne", 'billing_phone'=>'+41 21 000 00 00',
        'payment_details'=>"Compte de test\nIBAN CH00 0000 0000 0000 0000 0"];
    $other = $p->createProject('Coordonnées', billing:$billing);
    check(Projects::issuerName($p->read($other)) === $billing['billing_name']);
    check(Projects::issuerInfo($p->read($other), true) === $billing['billing_address']);
    check(Projects::issuerInfo($p->read($other)) === $billing['billing_address'] . "\nTél. " . $billing['billing_phone']);
    check(Projects::issuerInfo($p->read($restored)) === '' && $p->read($restored)['payment_details'] === '');
    $p->saveSettings($case, 'CHF', ['EUR'], null, null, billing:$billing);
    $p->saveCurrencies($case, 'CHF', ['EUR','USD']);
    check(array_intersect_key($p->read($case), $billing) == $billing);
    rejects(fn () => $p->saveSettings($case, 'CHF', [], null, null, billing:['payment_details'=>str_repeat('X',1001)]));
    rejects(fn () => $p->saveSettings($case, 'CHF', [], null, null, billing:['billing_phone'=>"01\n02"]));
    $issuedId = array_key_first($p->claims($case));
    $receivedId = array_key_first($p->invoices($case, $supplier));
    rejects(fn () => $p->countDocumentAction($other, 'claim', $issuedId));
    rejects(fn () => $p->countDocumentAction($case, 'invoice', $receivedId, true));
    check($p->countDocumentAction($case, 'invoice', $receivedId) === 1);
    check($p->countDocumentAction($case, 'claim', $issuedId) === 1);
    check($guest->countDocumentAction($case, 'claim', $issuedId) === 2);
    check($p->countDocumentAction($case, 'claim', $issuedId, true) === 1);
    $archive = streamOf('');
    $p->exportProject($case, $archive);
    rewind($archive);
    $copy = $p->restoreProject($archive, 'Coordonnées restaurées');
    check(array_intersect_key($p->read($copy), $billing) == $billing);
    $sent = array_values($p->claims($copy))[0];
    check($sent['print_count'] === 2 && $sent['email_count'] === 1);
    $received = array_values($p->invoices($copy, array_key_first($p->read($copy)['providers'])))[0];
    check($received['print_count'] === 1);
    check($db->query("SELECT COUNT(*) FROM journal_numbers WHERE project_id=$copy AND entry_key LIKE 'x%'")->fetchColumn() === 2);
    $p->saveSettings($copy, 'CHF', [], null, null, billing:array_fill_keys(array_keys($billing), ''));
    check(Projects::issuerName($p->read($copy)) === 'Coordonnées restaurées');
    check(Projects::issuerInfo($p->read($copy)) === '' && $p->read($copy)['payment_details'] === '');
    echo "OK — coordonnées propres à chaque activité, modification, transfert et effacement.\n";
    check($db->query('PRAGMA foreign_key_check')->fetch() === false);
    echo "OK — transfert privé, pièces, lettrage, avances, budgets, doublons et annulation intégrale.\n";
} finally {
    foreach (glob("$dir/*") as $path) unlink($path);
    rmdir($dir);
}
