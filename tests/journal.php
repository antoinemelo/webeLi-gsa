<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    exit;
}
$dir = sys_get_temp_dir() . '/msa-journal-' . bin2hex(random_bytes(8));
putenv("MSA_STORAGE_DIR=$dir");
require dirname(__DIR__) . '/bootstrap.php';
require "$app/Accounts.php";
require "$app/Projects.php";
require "$app/Rates.php";
require "$app/Reports.php";

function check(bool $ok): void
{
    if (!$ok) {
        throw new RuntimeException('Échec ligne ' . debug_backtrace()[0]['line']);
    }
}
function rejects(Closure $operation): void
{
    try {
        $operation();
    } catch (DomainException) {
        return;
    }
    throw new RuntimeException('Opération acceptée ligne ' . debug_backtrace()[0]['line']);
}

try {
    check(wholeUnits(61749) === '617.-' && wholeUnits(61750) === '618.-');
    check(wholeUnits(-49) === '0.-' && wholeUnits(-150) === '−2.-');
    check(wholeUnits(99950) === "1'000.-" && units(61750) === '617.50');
    check(wholeUnits(653999) === "6'540.-" && Projects::cents("6'540.-") === 654000);
    check(wholeUnits(-653950) === "−6'540.-" && wholeUnits(123456749) === "1'234'567.-");
    check(Projects::cents("1'234'567.89") === 123456789 && Projects::cents("6’540,20") === 654020);
    foreach (["6'54", "6'540.10.-", "6'54'00", "6'5400", "6'540.123"] as $bad) {
        rejects(fn () => Projects::cents($bad));
    }
    check(units(654019, true) === '6540.19' && units(654019) === "6'540.19");
    $account = new Accounts($storage);
    file_put_contents("$dir/activation", $pin = bin2hex(random_bytes(12)));
    $owner = $account->authenticate('admin@example.invalid', bin2hex(random_bytes(12)), $pin, 'tester');
    $service = $account->projects($owner);
    $id = $service->createProject('Voyage', '450');
    $service->saveParticipant($id, 0, 'Léa', 'lea@example.invalid');
    $service->addBudgetItem($id, 'Logement', '1600');
    $hotel = $service->saveProvider($id, 0, 'Hôtel', '', 1);
    $key = fn () => bin2hex(random_bytes(16));
    $date = '2025-01-02';
    $once = $key();
    for ($i = 0; $i < 2; $i++) {
        $service->saveClaim($id, 1, 0, 'invoice', '50', 'Visite', $date, '', $once);
    }
    $service->saveClaim($id, 1, 0, 'quote', '100', 'Offre', '', 'accepted', $key());
    check($service->savedDocumentId($id, 'claim', $once) === 2);
    check($service->read($id)['people'][0]['single_invoice'] === null);
    check($service->journal($id, 'quote', 'd', 0, '', 1, 10)['count'] === 1);
    check($service->journal($id, 'quote', 'c', 0, '', 1, 10)['count'] === 0);
    $service->saveClaim($id, 1, 0, 'charge', '20', 'Repas', Rates::today(), '', $key());
    check($service->journal($id, 'invoice', 'd1', 0, '', 1, 10)['count'] === 3);
    check($service->read($id)['expected'] === 52000);
    $service->record($id, 'receive', 1, '30', $date, 'CHF', 'Visite', $key());
    check($service->read($id)['applied'] === 0 && $service->read($id)['cash'] === 3000);
    $debtor = $service->read($id)['people'][0];
    check($debtor['received'] === 3000 && $debtor['total'] === 52000);
    check($debtor['due'] === 52000 && $debtor['overdue'] === 5000);
    $unmatched = Reports::financials($service->read($id));
    check($unmatched['result'] === 52000 && array_sum($unmatched['assets']) === 55000);
    check(array_sum($unmatched['liabilities']) === 55000);
    $service->record($id, 'receive', 1, '30', $date, 'CHF', 'Visite', $key(), null, false, '2', 0, [], 1);
    check($service->matching($id, true)['bills'][2]['open'] === 2000);
    $debtor = $service->read($id)['people'][0];
    check($debtor['due'] === 49000 && $debtor['overdue'] === 2000);
    check(count($service->claims($id)) === 4);
    rejects(fn () => $service->saveClaim($id, 1, 2, 'invoice', '29', '', '', '', $key()));
    rejects(fn () => $service->record($id, 'receive', 1, '21', $date, 'CHF', 'A', $key(), null, false, '2'));
    $service->saveInvoice($id, $hotel, 0, '500', 'Première', $date, $key());
    $service->saveInvoice($id, $hotel, 0, '300', 'Seconde', '', $key());
    $invoices = $service->journal($id, 'invoice', 'c1', 0, '', 1, 10)['rows'];
    check(array_column($invoices, 'date') === [$date, '']);
    check($invoices[0]['accountingDate'] === $service->entries($id)['f1']['date']);
    check($invoices[0]['accountingDate'] === Rates::today());
    check($service->journal($id, 'invoice', 'c1', 0, '02.01.2025', 1, 10)['count'] === 1);
    check($service->journal($id, 'invoice', 'd1', 0, '02.01.2025', 1, 10)['rows'][0]['date'] === $date);
    check(array_column($service->journal($id, 'invoice', 'd1', 0, '', 1, 10, 'date', false)['rows'], 'date')
        === [$date, Rates::today(), '']);
    $service->record($id, 'spend', 1, '200', $date, 'CHF', 'Solde', $key(), $hotel, true, '2');
    $service->record($id, 'spend', 1, '50', $date, 'CHF', 'Autre', $key(), $hotel);
    $line = $service->read($id)['providers'][$hotel];
    check($line['due'] === 60000 && $line['overdue'] === 50000 && $line['paid'] === 25000);
    check($service->matching($id, false)['bills'][2]['open'] === 10000);
    rejects(fn () => $service->saveInvoice($id, $hotel, 2, '100', 'Seconde', '', $key()));
    $service->saveQuote($id, 0, 1, $hotel, '1200', 'Hôtel', 'accepted', $key());
    $service->saveBudgetItem($id, 1, 'Nuitées', '1700');
    $view = $service->read($id);
    check($view['planned'] === 170000 && $view['spent'] === 25000 && $view['reserved'] === 95000);
    check($service->journal($id, 'cost', 'c1', 1, 'nuitees', 1, 10)['count'] === 2);
    check($service->journal($id, 'invoice', 'd1', 0, 'Visite', 1, 10)['count'] === 1);
    check($service->journal($id, 'invoice', 'c1', 0, '', 1, 10)['count'] === 2);
    $db = new PDO("sqlite:$dir/msa.sqlite");
    $db->exec("INSERT INTO users(email,password_hash) VALUES ('lea@example.invalid',''),('mae@example.invalid','');
        INSERT INTO project_access VALUES(1,2,'entry'),(1,3,'entry')");
    $cash = $service->read($id)['cash'];
    $service->record($id, 'spend', 1, '60', $date, 'CHF', 'Avance', $key(), null, false, 'none', 1);
    check($service->read($id)['cash'] === $cash);
    $service->settle($id, 0, 1, '15', $date, $key());
    $service->record($id, 'spend', 1, '10', $date, 'CHF', 'Partage', $key(), null, false, 'none', 1, [1,2,3]);
    $view = $service->read($id);
    check($view['cash'] === $cash - 1500 && $view['spent'] === 32000);
    check($view['sharing']['parts'][5] === [1 => 334, 2 => 333, 3 => 333]);
    $service->settle($id, 2, 1, '3.33', $date, $key());
    check($service->read($id)['cash'] === $cash - 1500);
    rejects(fn () => $service->settle($id, 2, 1, '1', $date, $key()));
    check($service->read($id)['sharing']['suggestions'] === [[0,1,4500],[3,1,333]]);
    $service->settle($id, 0, 1, '10', $date, $key(), 1);
    check($service->read($id)['cash'] === $cash - 1000);
    $other = $service->createProject('Autre');
    rejects(fn () => $service->record($id, 'spend', 1, '5', $date, 'CHF', 'Refus', $key(), null, false, 'none', 4));
    rejects(fn () => $service->saveBudgetItem($other, 1, 'Hors projet', '2200'));
    check($service->journal($other, '', '', 0, '', 1, 10)['count'] === 0);
    check($service->journal($id, '', '', 0, '', 1, 10)['more']);
    check($service->journal($id, '', '', 0, '', 1, 0)['count'] === 15);
    $all = $service->journal($id, '', '', 0, '', 1, 0)['rows'];
    $dates = array_column($all, 'date');
    rsort($dates);
    check($dates === array_column($all, 'date'));
    $amounts = array_column($all, 'amount');
    sort($amounts);
    $first = $service->journal($id, '', '', 0, '', 1, 10, 'amount', false);
    $second = $service->journal($id, '', '', 0, '', 2, 10, 'amount', false);
    check(array_column([...$first['rows'], ...$second['rows']], 'amount') === $amounts);
    $receipt = $service->journal($id, 'receipt', 'd1', 0, '#100001', 1, 10)['rows'][0];
    check($receipt['assigned'] && str_contains($receipt['details'], 'Facture #100001'));
    $view = $service->read($id);
    $figures = Reports::financials($view);
    $trial = Reports::trialBalance($service, $view);
    check($trial['debit'] === $trial['credit'] && $trial['sections'][1]['cash']['balance'] === $view['cash']);
    check($trial['sections'][2]['payables']['debit'] === 20000 && $trial['sections'][2]['payables']['credit'] === 80000);
    check($trial['sections'][1]['prepaid']['balance'] === 5000 && $trial['sections'][2]['advance1']['balance'] === -5000);
    check($trial['sections'][6]['shared']['credit'] === 1000 && $trial['sections'][6][1]['debit'] === 87000);
    check($figures['expenses']['Frais pris en charge par le groupe'] === -1000);
    $statement = Reports::groupedStatement($view, $trial, 'result', []);
    check($statement['second'][0]['rows']['shared']['value'] === -1000 && $statement['result'] === $figures['result']);
    check($figures['result'] === -34000);
    check(array_sum($figures['assets']) === 54000 && array_sum($figures['liabilities']) === 54000);
    $cashRows = Reports::statement($service, $view, 'cash')['rows'];
    check(array_sum(array_column($cashRows, 2)) === $view['cash']);
    check(array_sum(array_column(Reports::statement($service, $view, 'd1')['rows'], 2)) === 49000);
    $creditor = Reports::statement($service, $view, 'c1');
    check(array_sum(array_column($creditor['rows'], 2)) === 55000 && $creditor['unassigned'] === 5000);
    rejects(fn () => Reports::statement($service, $service->read($other), 'd1'));
    $service->saveParticipant($id, 1, 'Léa', '', "Rue du Lac\r\nGenève", "Privé\nDébiteur");
    $service->saveProvider($id, $hotel, 'Hôtel', null, 1, '', '', "Chalet\nAlpes", "Privé\nCréancier");
    $service->saveParticipant($id, 1, 'Léa');
    $service->saveProvider($id, $hotel, 'Hôtel', null, 1);
    $withDetails = $service->read($id);
    check(Reports::statement($service, $withDetails, 'd1')['info'] === "Rue du Lac\nGenève");
    check(Reports::statement($service, $withDetails, 'c1')['info'] === "Chalet\nAlpes");
    check($service->contactNotes($id, 1, true) === "Privé\nDébiteur");
    check($service->contactNotes($id, $hotel, false) === "Privé\nCréancier");
    check($service->contactNotes($other, 1, true) === '');
    $entries = $service->journal($id, 'entries', '', 0, '', 1, 0);
    check($entries['count'] === 12 && !str_contains(serialize([$entries, $withDetails]), 'Privé'));
    $book = $service->entries($id);
    check($book['d1']['number'] === 100000 && $book['d2']['number'] === 100001 && $book['d4']['number'] === 100002);
    check(count(array_unique(array_column($book, 'number'))) === count($book));
    check($service->search($id, (string) $book['m1']['number'])['rows'][0]['id'] === 1);
    check($service->journal($id, 'invoice', 'd', 0, '100001', 1, 10)['count'] === 1);
    check($book['m1']['postings'][0]['credit'] === 'receivables');
    check($book['m2']['postings'][0]['debit'] === 'payables');
    check($book['m3']['postings'][0]['debit'] === 'prepaid');
    check($book['s2']['internal'] && !str_contains(serialize($book), 'Privé'));
    $newDate = '2025-03-02';
    foreach (['m1','m2','m4','m5','d1','d2','f1','s1','s2'] as $entry) {
        $item = $service->entries($id)[$entry];
        $service->correctEntry($id, $entry, $item['version'], $newDate, units($item['amount'], true), 'Correction');
        $updated = $service->entries($id)[$entry];
        check($updated['number'] === $item['number']);
        check($updated['date'] === $newDate && $updated['postings'] === $item['postings'] && $updated['label'] === 'Correction');
        rejects(fn () => $service->correctEntry($id, $entry, $item['version'], $date, '5', 'Ancienne version'));
    }
    check(count($book) === count($service->entries($id)));
    rejects(fn () => $service->manualEntry($id, 'cash', 'cash', $date, '20', 'Faux', $key()));
    rejects(fn () => $service->manualEntry($other, 'cash', '1', $date, '20', 'Faux', $key()));
    $once = $key();
    $service->manualEntry($id, 'cash', '1', $date, '20', 'Extourne', $once);
    $service->manualEntry($id, 'cash', '1', $date, '20', 'Extourne', $once);
    $corrected = $service->read($id);
    check($corrected['cash'] === $view['cash'] + 2000 && $corrected['spent'] === $view['spent'] - 2000);
    check(Reports::financials($corrected)['result'] === $figures['result'] + 2000);
    check(array_sum(array_column(Reports::statement($service, $corrected, 'cash')['rows'], 2)) === $corrected['cash']);
    $journal = $service->entries($id);
    check(count($journal) === count($book) + 1);
    $manual = $service->journal($id, 'manual', '', 1, 'Extourne liquidités', 1, 10);
    check($manual['count'] === 1 && $manual['rows'][0]['number'] === $journal['j1']['number']);
    check($service->journal($id, '', '', 0, (string) $journal['j1']['number'], 1, 10)['count'] === 1);
    $service->correctEntry($id, 'j1', $journal['j1']['version'], $newDate, '10', 'Extourne partielle');
    $service->manualEntry($id, '1', 'cash', $date, '10', 'Frais', $key());
    check(Reports::financials($service->read($id)) === $figures);
    $cashRows = Reports::statement($service, $service->read($id), 'cash')['rows'];
    $service->addBudgetItem($other, 'Chalet', '500');
    $post = $service->read($other)['items'][0]['id'];
    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII='));
    rewind($stream);
    $file = Attachment::prepare($stream);
    $company = $service->saveProvider($other, 0, 'Pension', '50', $post, file: $file);
    $invoice = array_key_first($service->invoices($other, $company));
    check($service->pieceNumbers($other)['f' . $invoice] === 100000);
    check($service->attachment($id, 'invoice', $invoice, true) === null);
    check($service->attachment($other, 'invoice', $invoice, true)['content'] === $file->data);
    rejects(fn () => $service->saveInvoice($other, $company, $invoice, '90', '', '', $key(), $post, $file, true));
    check($service->invoices($other, $company)[$invoice]['amount'] === 5000);
    check($service->attachment($other, 'invoice', $invoice)['mime'] === 'image/png');
    $service->saveInvoice($other, $company, $invoice, '50', '', '', $key(), $post, null, true);
    check($service->attachment($other, 'invoice', $invoice) === null);
    $service->archiveProject($id, true);
    rejects(fn () => $service->manualEntry($id, '1', 'cash', $date, '20', 'Archivé', $key()));
    check(Reports::financials($service->read($id)) === $figures);
    check(Reports::statement($service, $service->read($id), 'cash')['rows'] === $cashRows);
    $school = $service->createProject('Classe', '450');
    $service->addBudgetItem($school, 'Débiteurs', '', 'asset', 'receivables', accountNumber: '1100');
    for ($i = 1; $i <= 17; ++$i) {
        $service->saveParticipant($school, 0, "Élève $i", "eleve$i@example.invalid");
    }
    $class = $service->read($school);
    foreach ($class['people'] as $n => $student) {
        $service->record($school, 'receive', $student['id'], $n < 13 ? '450' : '375', $date, 'CHF', '', $key(), match: 'auto');
        if ($n === 13) break;
    }
    $class = $service->read($school);
    $trial = Reports::trialBalance($service, $class, '2025-01-01', '2025-12-31', true);
    check($trial['openings'] === 17 && $trial['undated'] === []);
    check($trial['sections'][1]['receivables'] === ['name'=>'1100 · Débiteurs','debit'=>0,'credit'=>622500,'balance'=>142500,'opening'=>765000]);
    check($trial['sections'][3]['called']['opening'] === -765000);
    $asOf = Reports::trialBalance($service, $class, null, '2025-12-31');
    check($asOf['sections'][1]['receivables']['balance'] === $class['expected'] - $class['applied']);
    $period = Reports::trialBalance($service, $class, '2025-01-01', '2025-12-31');
    check(!isset($period['sections'][3]['called']) && count($period['undated']) === 17);
    $initial = 'd' . array_key_first($service->claims($school));
    $entry = $service->entries($school)[$initial];
    $service->correctEntry($school, $initial, $entry['version'], $date, '450', '');
    $trial = Reports::trialBalance($service, $service->read($school), '2025-01-01', '2025-12-31', true);
    check($trial['openings'] === 16 && $trial['sections'][1]['receivables']['balance'] === 142500);
    check($trial['sections'][1]['receivables']['debit'] === 45000);
    $before = $service->entries($school);
    $batch = array_column(array_filter($before, static fn ($row) => !$row['date']), 'version', 'key');
    check(count($batch) === 16);
    rejects(fn () => $service->dateEntries($school, [], $date));
    rejects(fn () => $service->dateEntries($school, $batch, '2999-01-01'));
    rejects(fn () => $service->dateEntries($other, $batch, $date));
    rejects(fn () => $service->dateEntries($school, $batch + [$initial => $before[$initial]['version']], $date));
    $changed = $batch;
    $changed[array_key_last($changed)] = 'ancienne version';
    rejects(fn () => $service->dateEntries($school, $changed, $date));
    check($before === $service->entries($school));
    $service->dateEntries($school, $batch, $date);
    foreach ($service->entries($school) as $entryKey => $row) {
        check($row['date'] === $date && $row['number'] === $before[$entryKey]['number']);
        check($row['postings'] === $before[$entryKey]['postings']);
    }
    $trial = Reports::trialBalance($service, $service->read($school), '2025-01-01', '2025-12-31', true);
    check(!$trial['openings'] && $trial['sections'][1]['receivables']['balance'] === 142500);
    check($trial['sections'][1]['receivables']['debit'] === 765000);
    // Deux factures de 100. Les liquidités restent au montant réellement payé.
    $case = $service->createProject('Soldes et change', '100');
    $service->saveParticipant($case, 0, 'Lou', 'lou2@example.invalid');
    $service->addBudgetItem($case, 'Repas', '100');
    $service->addBudgetItem($case, 'Rabais', '', accountNumber:'6900');
    $view = $service->read($case);
    $buyer = $view['people'][0]['id'];
    $items = array_column($view['items'],'id','name');
    $seller = $service->saveProvider($case, 0, 'Café', '100', $items['Repas']);
    $claim = array_key_first($service->matching($case,true)['bills']);
    $invoice = array_key_first($service->invoices($case,$seller));
    $collect = fn ($price,$answer) => $service->record($case,'receive',$buyer,$price,$date,'CHF','Paiement',$key(),
        match:(string)$claim,resolution:$answer);
    try {
        $collect('25',[]);
        check(false);
    } catch (PaymentGap $gap) {
        check($gap->due === 10000 && $gap->paid === 2500 && !$service->payments($case,$buyer,true));
        $partial = ['snapshot'=>$gap->snapshot,'partial'=>'yes'];
    }
    $collect('25',$partial);
    check($service->read($case)['people'][0]['due'] === 7500);
    rejects(fn () => $collect('25',$partial));
    $answer = ['snapshot'=>"d-$claim-7500-6500",'partial'=>'no','reduction'=>'yes','discount'=>'8'];
    rejects(fn () => $collect('65',$answer));
    rejects(fn () => $collect('65',$answer + ['account'=>'1']));
    $collect('65',$answer + ['account'=>(string)$items['Rabais']]);
    $service->record($case,'spend',$items['Repas'],'95',$date,'CHF','Repas',$key(),$seller,match:(string)$invoice,
        resolution:['snapshot'=>"f-$invoice-10000-9500",'partial'=>'no','reduction'=>'no']);
    $view = $service->read($case);
    check($view['cash'] === -500 && $view['received'] === 9000 && $view['applied'] === 10000);
    check($view['people'][0]['due'] === 0 && $view['providers'][$seller]['due'] === 0);
    check($view['providers'][$seller]['paid'] === 9500 && $view['providers'][$seller]['applied'] === 10000);
    $history = $service->paymentHistory($case, true, $buyer);
    check($history[0]['allocations'] === [['bill' => $claim, 'paid' => 6500, 'balance' => 0]]);
    check($history[1]['allocations'] === [['bill' => $claim, 'paid' => 2500, 'balance' => 7500]]);
    check(Projects::invoiceAging($service->matching($case, true, actor: $buyer)['bills'], $date) === []);
    $trial = Reports::trialBalance($service,$view);
    check($trial['debit'] === $trial['credit'] && $trial['sections'][1]['receivables']['balance'] === 0);
    check($trial['sections'][2]['payables']['balance'] === 0 && $trial['sections'][3]['exchange']['balance'] === -300);
    check($trial['sections'][6][$items['Rabais']]['debit'] === 800);
    check(Reports::financials($view)['result'] === -500);
    foreach (['d'.$buyer,'c'.$seller] as $account) {
        $statement = Reports::statement($service,$view,$account);
        check(array_sum(array_column($statement['rows'],2)) === 0 && $statement['unassigned'] === 0);
    }
    $payment = array_key_first($service->payments($case,$seller));
    $service->record($case,'spend',$items['Repas'],'105',$date,'CHF','Repas',$key(),$seller,match:(string)$invoice,
        edit:$payment,resolution:['snapshot'=>"f-$invoice-10000-10500",'partial'=>'no','reduction'=>'no']);
    $view = $service->read($case);
    check($view['cash'] === -1500 && $view['providers'][$seller]['due'] === 0);
    check($service->paymentHistory($case, false, $seller)[0]['allocations']
        === [['bill' => $invoice, 'paid' => 10500, 'balance' => 0]]);
    check(Reports::trialBalance($service,$view)['sections'][3]['exchange']['balance'] === 700);
    $service->record($case,'spend',$items['Repas'],'90',$date,'CHF','Repas',$key(),$seller,match:(string)$invoice,
        edit:$payment,resolution:['snapshot'=>"f-$invoice-10000-9000",'partial'=>'no','reduction'=>'yes','account'=>'discount_received','discount'=>'10']);
    $view = $service->read($case);
    check($view['cash'] === 0 && Reports::trialBalance($service,$view)['sections'][3]['discount_received']['credit'] === 1000);
    check($service->movement($case,$payment)['exchange_difference'] === 0);
    $today = new DateTimeImmutable('2024-04-01');
    $bills = [];
    foreach ([91,90,61,60,31,30,1,0,-1] as $days) {
        $bills[] = ['due_on' => $today->modify((-1 * $days) . ' days')->format('Y-m-d'), 'open' => 100];
    }
    $bills[] = ['due_on' => null, 'open' => 100];
    $bills[] = ['due_on' => null, 'open' => 0];
    $aging = Projects::invoiceAging($bills, $today->format('Y-m-d'));
    check(array_map('count', $aging) === [
        'Retard de plus de 90 jours' => 1, 'Retard de 61 à 90 jours' => 2,
        'Retard de 31 à 60 jours' => 2, 'Retard de 1 à 30 jours' => 2,
        'Échéance aujourd’hui' => 1, 'À échoir' => 1, 'Sans échéance' => 1,
    ]);
    echo "OK — soldes après paiement et tranches de l’échéancier.\n";
    echo "OK — paiements partiels, réductions, écarts de change, excédent et corrections.\n";
    echo "OK — solde initial et encaissements lettrés du compte 1100.\n";
    echo "OK — rapports, documents, lettrage manuel, postes, avances, partage égal et remboursements.\n";
} finally {
    foreach (glob("$dir/*") as $path) unlink($path);
    rmdir($dir);
}
