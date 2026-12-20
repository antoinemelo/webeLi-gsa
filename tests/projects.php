<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit;
}
$root = dirname(__DIR__);
$dir = sys_get_temp_dir() . '/msa-projects-' . bin2hex(random_bytes(8));
putenv("MSA_STORAGE_DIR=$dir");
require "$root/bootstrap.php";
require "$app/Accounts.php";
require "$app/Projects.php";
require "$app/Rates.php";

function check(bool $ok): void
{
    if (!$ok) {
        throw new RuntimeException('Échec du contrôle ligne ' . debug_backtrace()[0]['line']);
    }
}
function rejects(Closure $operation): void
{
    try {
        $operation();
    } catch (DomainException|PDOException) {
        return;
    }
    throw new RuntimeException('Opération acceptée par erreur.');
}

try {
    $account = new Accounts($dir);
    $data = [
        'name' => 'Camp', 'fee' => 100,
        'admin' => ['email' => 'admin@example.invalid', 'name' => 'Alex', 'username' => 'alex'],
        'participants' => [
            ['name' => 'Sam', 'email' => 'a@example.invalid', 'received' => 100],
            ['name' => 'Lou', 'email' => 'b@example.invalid', 'received' => 10],
        ],
        'budget' => ['Repas' => 100, 'Bus' => 50],
        'expenses' => [['label' => 'Ticket', 'budget' => 'Bus', 'amount' => 20]],
    ];
    $id = $account->importProject($data);
    rejects(fn () => $account->importProject($data));
    check($account->needsSetup() && !$account->siteAdmin(1));
    $code = bin2hex(random_bytes(12));
    file_put_contents("$dir/activation", $code);
    $password = bin2hex(random_bytes(12));
    rejects(fn () => $account->authenticate('other@example.invalid', $password, $code, 'me'));
    $user = $account->authenticate('alex', $password, $code, 'me');
    check(!$account->needsSetup() && $account->siteAdmin($user) === 'admin@example.invalid');
    check($account->authenticate('admin@example.invalid', $password, '', 'me') === $user);
    $projects = $account->projects($user);
    rejects(fn () => $account->projects($user + 1)->read($id));
    $overview = $projects->read($id);
    check($overview['received'] === 11000 && $overview['expected'] === 20000);
    check($overview['spent'] === 2000 && $overview['planned'] === 15000);
    check($overview['items'][1]['spent'] === 2000);
    check(!isset($overview['entries']) && !isset($overview['people'][0]['email']));
    check(count($projects->search($id)['rows']) === 3);
    check(!$account->projects($user + 1)->search($id, 'Ticket')['rows']);
    check(!$projects->search($id, '%')['rows']);
    check(count($projects->search($id, 'PARTICIPATION')['rows']) === 2);
    check(count($projects->search($id, 'Bus 20')['rows']) === 1);
    $date = '2025-03-01';
    $target = array_column($overview['people'], 'id', 'name')['Lou'];
    $initial = (string) array_key_last($projects->claims($id));
    $key = bin2hex(random_bytes(16));
    for ($i = 0; $i < 2; ++$i) {
        $projects->record($id, 'receive', $target, '90', $date, 'CHF', '', $key, null, false, $initial);
    }
    check($projects->read($id)['received'] === 20000);
    rejects(fn () => $projects->record($id, 'receive', $target, '0.01', $date, 'CHF', '', bin2hex(random_bytes(16)), null, false, $initial));
    rejects(fn () => $projects->record($id, 'spend', 99, '20', $date, 'CHF', 'Ticket', bin2hex(random_bytes(16))));
    rejects(fn () => Projects::cents('1.999'));
    rejects(fn () => Rates::checkDay('2025-02-29'));

    $rates = $account->rates();
    if (Rates::today() >= '2026-12-15') {
        $dec = new Rates(new PDO('sqlite::memory:'));
        $dec->restoreArchive();
        check($dec->forDay('2026-12-15', static fn () => throw new DomainException('HTTP 503'))['valid_on'] === '2026-12-13');
        check(!$dec->cached('2026-12-15') && !$dec->quotePair('2026-12-12', 'EUR', 'CHF'));
    }
    $db = new PDO('sqlite:' . $dir . '/msa.sqlite');
    $attempts = static fn () => $db->query('SELECT day FROM fx_attempts ORDER BY day')->fetchAll(PDO::FETCH_COLUMN);
    check($attempts() === []);
    check($rates->pair($date, 'CHF', 'CHF') === null);
    rejects(fn () => $projects->record($id, 'receive', $target, '1', $date, 'EUR', '', bin2hex(random_bytes(16)), null, false, $initial));
    rejects(fn () => $projects->record($id, 'spend', 99, '20', $date, 'EUR', 'Ticket', bin2hex(random_bytes(16))));
    rejects(fn () => $projects->record($id, 'spend', 1, '20', $date, 'EUR', ' ', bin2hex(random_bytes(16))));
    $projects->record($id, 'spend', 1, '20', $date, 'EUR', 'Ticket', $key);
    $db->exec("CREATE TABLE eur_chf(valid_on TEXT PRIMARY KEY, published_on TEXT, scaled INTEGER);
        INSERT INTO eur_chf VALUES ('2025-02-25', '2025-02-24', 91000000)");
    check($rates->pair('2025-02-25', 'EUR', 'CHF')['numerator'] === 91000000);
    check($rates->pair('2025-02-25', 'CHF', 'EUR')['denominator'] === 91000000);
    check($attempts() === []);
    $xml = '<wechselkurse><datum>28.02.2025</datum><gueltigkeit>01.03.2025,02.03.2025,03.03.2025</gueltigkeit>'
        . '<devise code="eur"><waehrung>1 EUR</waehrung><kurs>0.95000</kurs></devise><devise code="usd"><waehrung>1 USD</waehrung><kurs>0.80</kurs></devise></wechselkurse>';
    $calls = 0;
    $fetch = static function (string $day) use (&$calls, $xml) {
        ++$calls;
        return $day === '2025-03-01' ? $xml : null;
    };
    check($rates->forDay($date, $fetch)['EUR'] === 95000000);
    check($rates->forDay($date, $fetch)['published_on'] === '2025-02-28' && $calls === 1);
    check($rates->cached('2025-03-02')['published_on'] === '2025-02-28');
    check($rates->forDay('2025-03-03', $fetch)['EUR'] === 95000000 && $calls === 1);
    check(!$rates->cached('2025-02-28') && !$rates->cached('2025-03-04'));
    rejects(fn () => $rates->import(str_replace('1 EUR', '100 EUR', $xml), $date));
    rejects(fn () => $rates->import('<!DOCTYPE invalid>' . $xml, $date));
    $projects->record($id, 'spend', $overview['items'][0]['id'], '10,50', $date, 'EUR', 'Repas', bin2hex(random_bytes(16)));
    $rates->import(str_replace('0.95000', '0.92000', $xml), $date);
    $record = $projects->search($id, 'Repas 10,50 EUR')['rows'][0];
    check($record['base_amount'] === 998 && $record['rate_numerator'] === 95000000 && $record['amount'] === 1050);
    check($projects->search($id, '9.98 CHF')['rows'][0]['id'] === $record['id']);
    check(count($projects->search($id, '01/03/2025')['rows']) === 2);
    check(count($projects->search($id, 'Lou 90')['rows']) === 1);
    check($projects->read($id)['spent'] === 2998);
    check($attempts() === [$date]);
    check(!$rates->forDay('2025-01-20', $fetch));
    rejects(fn () => $projects->record($id, 'spend', 1, '20', '2025-01-20', 'EUR', 'Repas', bin2hex(random_bytes(16))));
    check($projects->read($id)['spent'] === 2998);
    for ($i = 0; $i <= Projects::PAGE_SIZE; $i++) {
        $projects->record($id, 'spend', 1, '1', $date, 'CHF', 'Dîner', bin2hex(random_bytes(16)));
    }
    $latest = $projects->search($id)['rows'];
    check(count($latest) === 10 && $latest[0]['id'] - $latest[9]['id'] === 9);
    check(count($projects->search($id, '', 2)['rows']) === 6);
    foreach ([20, 50, 0] as $size) {
        check(count($projects->search($id, '', 1, $size)['rows']) === 16);
    }
    check(count($projects->search($id, 'Ticket')['rows']) === 1);
    $first = $projects->search($id, 'diner');
    $second = $projects->search($id, 'DÎNER', 2);
    check($first['more'] && count($first['rows']) === Projects::PAGE_SIZE);
    check(!$second['more'] && count($second['rows']) === 1);
    check(!in_array($second['rows'][0]['id'], array_column($first['rows'], 'id'), true));
    check($projects->read($id)['spent'] === 2998 + 100 * (Projects::PAGE_SIZE + 1));
    rejects(fn () => $projects->saveCurrencies($id, 'USD', ['CHF']));
    rejects(fn () => $projects->saveCurrencies($id, 'CHF', ['GBP']));
    rejects(fn () => $account->projects($user + 1)->saveCurrencies($id, 'CHF', []));
    $projects->saveCurrencies($id, 'CHF', ['USD']);
    rejects(fn () => $projects->record($id, 'spend', 1, '5', $date, 'EUR', 'Bus', bin2hex(random_bytes(16))));
    check($projects->search($id, '10.50 EUR')['rows'][0]['base_amount'] === 998);
    $new = $account->importProject(array_replace($data, [
        'name' => 'Camp bis', 'expenses' => [], 'participants' => [['name' => 'Lou', 'email' => 'b@example.invalid']]
    ]));
    $projects->saveCurrencies($new, 'EUR', ['CHF', 'USD']);
    $empty = $projects->read($new);
    check($empty['base_currency'] === 'EUR' && !$empty['locked']);
    $projects->record($new, 'receive', $empty['people'][0]['id'], '100', $date, 'USD', '', bin2hex(random_bytes(16)));
    $projects->record($new, 'spend', $empty['items'][0]['id'], '46', $date, 'CHF', 'Train', bin2hex(random_bytes(16)));
    check($projects->read($new)['received'] === 8696 && $projects->read($new)['spent'] === 5000);
    rejects(fn () => $projects->saveCurrencies($new, 'CHF', []));
    check(!$projects->search($new, 'diner')['rows']);
    check(!$projects->search($id, 'Train')['rows']);
    $category = $overview['items'][1]['id'];
    $provider = $projects->saveProvider($id, 0, 'café du lac', '', $category);
    rejects(fn () => $projects->saveProvider($id, 0, 'CAFÉ DU LAC', '30', $category));
    // Exercise pre-journal payments still using historical FIFO allocation.
    $projects->record($id, 'spend', $category, '10', $date, 'CHF', 'Achat', bin2hex(random_bytes(16)), $provider, true, 'auto');
    $line = $projects->read($id)['providers'][$provider];
    check($line['total'] === null && $line['paid'] === 1000 && $line['name'] === 'CAFÉ DU LAC');
    check($line['due'] === null && $line['overdue'] === null);
    check(count($projects->search($id, 'cafe acompte')['rows']) === 1);
    rejects(fn () => $projects->saveProvider($id, $provider, 'Café', '5', $category));
    $projects->saveProvider($id, $provider, 'Café', '15', $category);
    rejects(fn () => $projects->record($id, 'spend', $category, '6', $date, 'CHF', 'Achat', bin2hex(random_bytes(16)), $provider, false, 'auto'));
    $projects->record($id, 'spend', $category, '5', $date, 'CHF', 'Solde', bin2hex(random_bytes(16)), $provider, false, 'auto');
    $settled = $projects->read($id)['providers'][$provider];
    check($settled['paid'] === 1500 && $settled['due'] === 0 && $settled['overdue'] === 0);
    check($projects->read($id)['items'][1]['spent'] === 3500);
    check($attempts() === ['2025-01-20', $date]);
    $key = static fn () => bin2hex(random_bytes(16));
    $trip = $account->importProject(array_replace($data, [
        'name' => 'Voyage', 'fee' => 450, 'budget' => ['Logement' => 1600], 'expenses' => [],
        'participants' => [['name' => 'Lou', 'email' => 'a@example.invalid', 'received' => 200]],
    ]));
    $view = $projects->read($trip);
    $room = $view['items'][0]['id'];
    $lou = $view['people'][0]['id'];
    $hotel = $projects->saveProvider($trip, 0, 'Hôtel du lac', '', $room);
    $other = $projects->saveProvider($trip, 0, 'Bord de mer', '', $room);
    $projects->record($trip, 'spend', $room, '200', $date, 'CHF', 'Chambre', $key(), $hotel, true, 'auto');
    $quoteKey = $key();
    for ($i = 0; $i < 2; ++$i) {
        $projects->saveQuote($trip, 0, $room, $hotel, '1200', 'Semaine', 'pending', $quoteKey);
    }
    $quotes = $projects->quotes($trip, $room);
    check(count($quotes) === 1 && $projects->read($trip)['reserved'] === 0);
    $quote = array_key_first($quotes);
    $projects->saveQuote($trip, $quote, $room, $hotel, '1200', 'Semaine', 'accepted', $key());
    $projects->saveQuote($trip, 0, $room, $other, '3000', 'Alternative', 'refused', $key());
    check(count($projects->quotes($trip)) === 2);
    $view = $projects->read($trip);
    check($view['quoted'] === 120000 && $view['reserved'] === 100000 && $view['spent'] === 20000);
    check($view['planned'] - $view['reserved'] - $view['spent'] === 40000);
    $projects->record($trip, 'spend', $room, '50', $date, 'CHF', 'Salle', $key(), $other);
    check($projects->read($trip)['reserved'] === 100000);
    $today = Rates::today();
    $past = (new DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');
    $invoiceKey = $key();
    $projects->saveInvoice($trip, $hotel, 0, '800', 'Seconde', $today, $invoiceKey);
    $projects->saveInvoice($trip, $hotel, 0, '800', 'Seconde', $today, $invoiceKey);
    $projects->saveInvoice($trip, $hotel, 0, '400', 'Première', $past, $key());
    $invoices = $projects->invoices($trip, $hotel);
    check(count($invoices) === 2 && reset($invoices)['label'] === 'Première');
    $company = $projects->read($trip)['providers'][$hotel];
    check($company['total'] === 120000 && $company['due'] === 100000 && $company['overdue'] === 20000);
    $payment = array_key_first($projects->payments($trip, $hotel));
    $projects->editPayment($trip, $hotel, $payment, '500', 'Chambre double');
    $company = $projects->read($trip)['providers'][$hotel];
    check($company['paid'] === 50000 && $company['due'] === 70000 && $company['overdue'] === 0);
    check($projects->read($trip)['reserved'] === 70000 && count($projects->payments($trip, $hotel)) === 1);
    rejects(fn () => $projects->editPayment($trip, $other, $payment, '300', 'Erreur'));
    rejects(fn () => $projects->saveInvoice($trip, $hotel, 0, '20', '', '2026-02-31', $key()));
    rejects(fn () => $projects->saveQuote($trip, 0, $room, $provider, '20', '', 'accepted', $key()));
    rejects(fn () => $account->projects($user + 1)->saveInvoice($trip, $hotel, 0, '20', '', '', $key()));
    rejects(fn () => $projects->setArchived($trip, 'provider', $hotel, true));
    rejects(fn () => $projects->setArchived($trip, 'participant', $lou, true));
    rejects(fn () => $projects->saveFee($trip, $lou, '199'));
    $projects->saveParticipant($trip, $lou, 'Louise');
    $projects->saveFee($trip, $lou, '300');
    $receipt = array_key_first($projects->payments($trip, $lou, true));
    $projects->editPayment($trip, $lou, $receipt, '225', 'Participation', true);
    check($projects->read($trip)['expected'] === 30000 && $projects->read($trip)['received'] === 22500);
    rejects(fn () => $projects->editPayment($trip, $lou, $receipt, '301', 'Participation', true));
    check($projects->payments($trip, $lou, true)[$receipt]['paid_on'] === null);
    for ($n = 1; $n <= 51; ++$n) {
        $projects->saveParticipant($trip, 0, "Élève $n", "test$n@example.invalid");
    }
    $people = $projects->read($trip)['people'];
    foreach ([10, 20, 50, 0] as $size) {
        $list = Projects::directory($people, 'eleve', 1, $size);
        check(count($list['rows']) === ($size ?: 51) && $list['more'] === (bool) $size);
    }
    check(count(Projects::directory($people, 'ÉLÈVE', 2, 50)['rows']) === 1);
    $person = Projects::directory($people, 'élève', 1, 10)['rows'][0]['id'];
    $projects->setArchived($trip, 'participant', $person, true);
    check($projects->projectCounts([$trip])[$trip]['debtor_count'] === 51);
    check($projects->read($trip)['expected'] === 30000 + 50 * 45000);
    rejects(fn () => $projects->record($trip, 'receive', $person, '1', $date, 'CHF', '', $key()));
    $projects->setArchived($trip, 'participant', $person, false);
    $unpaid = $projects->saveProvider($trip, 0, 'Retrait', '', $room);
    $projects->setArchived($trip, 'provider', $unpaid, true);
    $counts = $projects->projectCounts([$trip, $id]);
    check($counts[$trip]['debtor_count'] === 52 && $counts[$trip]['creditor_count'] === 2);
    check($counts[$id]['debtor_count'] === 2 && $counts[$id]['creditor_count'] === 1);
    rejects(fn () => $projects->record($trip, 'spend', $room, '1', $date, 'CHF', 'Règlement', $key(), $unpaid));
    $projects->setArchived($trip, 'provider', $unpaid, false);
    $projects->saveSettings($trip, 'CHF', ['EUR'], 'members', 'suppliers', 'Association');
    $renamed = $projects->read($trip);
    check($renamed['name'] === 'Association' && $renamed['debtors'] === 'members' && $renamed['creditors'] === 'suppliers');
    check($renamed['received'] === 22500 && count($projects->search($trip, 'cotisation')['rows']) === 1);
    rejects(fn () => $projects->saveSettings($trip, 'EUR', [], 'clients', 'providers', 'Changement'));
    rejects(fn () => $projects->saveSettings($trip, 'CHF', [], 'clients', 'providers', 'Camp'));
    rejects(fn () => $projects->saveSettings($trip, 'CHF', [], 'invalid', 'providers', 'Changement'));
    check($projects->read($trip)['name'] === 'Association' && $projects->read($id)['debtors'] === 'participants');
    $projects->archiveProject($trip, true);
    $counts = $projects->projectCounts([$trip])[$trip];
    check($counts['debtors'] === 'members' && $counts['creditors'] === 'suppliers');
    check($counts['debtor_count'] === 52 && $counts['creditor_count'] === 3);
    check($projects->read($trip)['archived'] === 1 && count($projects->search($trip)['rows']) === 3);
    rejects(fn () => $projects->saveParticipant($trip, $lou, 'Autre'));
    rejects(fn () => $projects->editPayment($trip, $lou, $receipt, '25', 'Test', true));
    rejects(fn () => $projects->record($trip, 'spend', $room, '5', $date, 'CHF', 'Repas', $key()));
    rejects(fn () => $projects->saveSettings($trip, 'CHF', [], 'clients', 'providers', 'Changement'));
    rejects(fn () => $projects->addBudgetItem($trip, 'Repas', '300'));
    rejects(fn () => $projects->createProject('Association'));
    $projects->archiveProject($trip, false);
    check($projects->read($trip) === $renamed);
    $db->exec("INSERT INTO users (email, password_hash, site_admin) VALUES ('second@example.invalid', '', 1)");
    $second = $account->projects((int) $db->lastInsertId());
    check($second->catalogue() === []);
    rejects(fn () => $second->archiveProject($trip, true));
    rejects(fn () => $second->createProject('Invalide', '10', 'GBP'));
    check($second->catalogue() === []);
    $emptyProject = $second->createProject('Association');
    check($second->projectCounts([]) === [] && $second->projectCounts([$trip]) === []);
    $counts = $second->projectCounts([$emptyProject])[$emptyProject];
    check($counts['debtor_count'] === 0 && $counts['creditor_count'] === 0);
    $blank = $second->read($emptyProject);
    check($blank['fee'] === 0 && $blank['planned'] === 0 && !$blank['people'] && !$blank['locked']);
    $second->saveParticipant($emptyProject, 0, 'Alex', 'alex@example.invalid');
    $unbilled = $second->read($emptyProject)['people'][0];
    check($unbilled['total'] === null && $unbilled['due'] === null && $unbilled['overdue'] === null);
    check(!isset($projects->catalogue()[$emptyProject]));
    $second->addBudgetItem($emptyProject, 'Train', '90');
    $second->record($emptyProject, 'spend', $second->read($emptyProject)['items'][0]['id'], '25', $date, 'CHF', 'Billet', $key());
    check(count($second->search($emptyProject, 'billet')['rows']) === 1);
    check($second->read($emptyProject)['spent'] === 2500);
    $second->archiveProject($emptyProject, true);
    check(Projects::directory($second->catalogue(), '', 1, 10)['rows'] === []);
    check(count(Projects::directory($second->catalogue(), 'association', 1, 10, true)['rows']) === 1);

    $fx = $projects->createProject('Devis en devises');
    $projects->addBudgetItem($fx, 'Hébergement', '500');
    $room = $projects->read($fx)['items'][0]['id'];
    $hotel = $projects->saveProvider($fx, 0, 'Hôtel', '', $room);
    $projects->saveParticipant($fx, 0, 'Lou', 'lou@example.invalid');
    $person = $projects->read($fx)['people'][0]['id'];
    $projects->saveClaim($fx, $person, 0, 'quote', '80', 'Séjour', '', 'accepted', $key());
    $projects->saveQuote($fx, 0, $room, $hotel, '100', 'Offre', 'accepted', $key());
    $issued = array_key_first($projects->claims($fx));
    $received = array_key_first($projects->quotes($fx));

    // Retrouver le schéma antérieur dans cette base temporaire, puis migrer deux fois.
    $projects->addBudgetItem($fx, 'Caisse', '', 'asset', 'cash', accountNumber: '1000');
    $db->exec("DROP INDEX budget_automatic_source;
        CREATE UNIQUE INDEX budget_balance_source ON budget(project_id, source) WHERE source <> 'movements'");
    $db->exec('ALTER TABLE debtor_documents DROP COLUMN currency');
    $db->exec('ALTER TABLE debtor_documents DROP COLUMN income_budget_id');
    $db->exec("ALTER TABLE budget_amounts RENAME TO sample_amounts;
        CREATE TABLE budget_amounts AS SELECT project_id,version_id,item_id,planned FROM sample_amounts;
        DROP TABLE sample_amounts;");
    foreach (['currency', 'base_amount', 'rate_numerator', 'rate_denominator', 'published_on', 'received_on'] as $column) {
        $db->exec("ALTER TABLE quotes DROP COLUMN $column");
    }
    ProjectSchema::ensure($db);
    ProjectSchema::ensure($db);
    check(Chart::accounts($projects->read($fx))['cash']['code'] === '1000');
    check($projects->read($fx)['items'][0]['id'] === $room);
    check($projects->read($fx)['planned'] === 50000);
    check(count($projects->read($fx)['items'][0]['forecasts']) === 1);
    check($projects->claims($fx)[$issued]['currency'] === 'CHF');
    check($projects->claims($fx)[$issued]['income_budget_id'] === null);
    $projects->addBudgetItem($fx, 'Séjours', '', 'income', 'called');
    $projects->addBudgetItem($fx, 'Excursions', '', 'income');
    $income = array_column($projects->read($fx)['items'], 'id', 'name')['Excursions'];
    check($projects->quotes($fx)[$received]['base_amount'] === 10000);
    check($projects->quotes($fx)[$received]['received_on'] === $projects->quotes($fx)[$received]['created_on']);
    foreach (['', '2025-02-29', '2999-01-01'] as $invalid) {
        rejects(fn () => $projects->saveQuote($fx, $received, $room, $hotel, '10', '', 'pending', $key(), receivedOn: $invalid));
    }
    check($projects->read($fx)['reserved'] === 10000);
    rejects(fn () => $projects->saveClaim($fx, $person, $issued, 'quote', '80', '', '', 'accepted', $key(), 'USD'));
    rejects(fn () => $projects->saveQuote($fx, $received, $room, $hotel, '100', '', 'pending', $key(), currency: 'USD'));
    $projects->saveClaim($fx, $person, $issued, 'quote', '80', 'Séjour', '', 'accepted', $key(), 'EUR');
    $projects->saveQuote($fx, $received, $room, $hotel, '100', 'Offre', 'pending', $key(), currency: 'EUR');
    check($projects->read($fx)['expected'] === 0 && $projects->read($fx)['reserved'] === 0);
    $today = Rates::today();
    // La liste ne contacte pas le réseau. Une relance explicite reste possible
    // après une tentative automatique infructueuse.
    $isolated = new PDO('sqlite::memory:');
    $retry = new Rates($isolated);
    $weekend = '2025-03-02';
    check(!$retry->quotePair($weekend, 'EUR', 'CHF') && !$isolated->query('SELECT COUNT(*) FROM fx_attempts')->fetchColumn());
    check(!$retry->forDay($weekend, static fn () => null));
    check(!$retry->forDay($weekend, static fn () => $xml));
    $requested = [];
    $archive = static function (string $day) use (&$requested, $xml) {
        $requested[] = $day;
        return $day === '2025-02-28' ? $xml : null;
    };
    check($retry->forDay($weekend, $archive, manual: true)['EUR'] === 95000000);
    check($requested === [$weekend, '2025-03-01', '2025-02-28']);
    check($retry->quotePair($weekend, 'EUR', 'CHF')['numerator'] === 95000000);
    $december = '2025-12-15';
    $failed = static function () { throw new DomainException('Service indisponible (HTTP 503).'); };
    check($retry->forDay($december, $failed, manual: true)['valid_on'] === '2025-03-03');
    check(!$retry->cached($december));
    $isolated->exec('DELETE FROM fx_daily; DELETE FROM fx_attempts');
    try {
        $retry->forDay($december, $failed, manual: true);
        check(false);
    } catch (MissingRate $e) {
        check(str_contains($e->getMessage(), 'HTTP 503') && str_contains($e->getMessage(), '15.12.2025') && $e->retryIn > 0);
    }
    try {
        $retry->forDay($december, static fn () => throw new RuntimeException('Relance prématurée'), manual: true);
        check(false);
    } catch (MissingRate $e) {
        check($e->retryIn > 0 && $e->retryIn <= 30);
    }
    $isolated->exec('UPDATE fx_attempts SET retry_after = 0');
    rejects(fn () => $retry->forDay($december, static fn () => $xml, manual: true));
    check(!$retry->cached($december));
    $isolated->exec('UPDATE fx_attempts SET retry_after = 0');
    $publication = str_replace(['28.02.2025', '01.03.2025,02.03.2025,03.03.2025'],
        ['12.12.2025', '13.12.2025,14.12.2025,15.12.2025'], $xml);
    check($retry->forDay($december, static fn ($day) => $day === '2025-12-12' ? $publication : $xml, manual: true)['published_on'] === '2025-12-12');
    check($retry->quotePair('2025-12-14', 'USD', 'CHF')['numerator'] === 80000000);
    $earlier = new Rates(new PDO('sqlite::memory:'));
    $last = $earlier->forDay($december, static fn ($day) => $day === '2025-12-14'
        ? str_replace(',15.12.2025', '', $publication) : null);
    check($last['valid_on'] === '2025-12-14' && !$earlier->cached($december));
    check($earlier->quotePair($december, 'EUR', 'USD')['denominator'] === 80000000);
    check(!$earlier->quotePair('2025-12-12', 'EUR', 'CHF'));
    $friday = new Rates(new PDO('sqlite::memory:'));
    check($friday->forDay($december, static fn ($day) => $day === '2025-12-12'
        ? str_replace(',15.12.2025', '', $publication) : null)['valid_on'] === '2025-12-14');
    check(!$friday->cached($december));
    $week = new Rates(new PDO('sqlite::memory:'));
    $prior = $week->forDay($december, static fn ($day) => $day === '2025-12-12'
        ? str_replace(',15.12.2025', '', $publication) : throw new DomainException('HTTP 503'));
    check($prior['valid_on'] === '2025-12-14' && !$week->cached($december));
    $db->exec('DELETE FROM fx_daily; DELETE FROM eur_chf');
    check(!in_array($today, $attempts(), true));
    $db->prepare('INSERT INTO fx_attempts VALUES (?, ?)')->execute([$today, time() + 900]);
    $unpriced = $projects->journal($fx, 'quote', '', 0, 'EUR', 1, 10);
    check($unpriced['count'] === 2 && array_column($unpriced['rows'], 'amount') === [null, null]);
    check($projects->budgetSections($projects->read($fx), [])[3]['quoted'] === null);
    rejects(fn () => $projects->saveQuote($fx, $received, $room, $hotel, '100', 'Offre', 'accepted', $key()));
    check($projects->quotes($fx)[$received]['status'] === 'pending');
    $db->prepare('INSERT INTO fx_daily VALUES (?, ?, 95000000, 80000000)')->execute([$today, $today]);
    $projects->saveQuote($fx, 0, $room, $hotel, '90', 'Comparaison', 'refused', $key(), currency: 'CHF');
    $projects->saveQuote($fx, 0, $room, $hotel, '94', 'Alternative', 'refused', $key(), currency: 'EUR');
    $converted = $projects->journal($fx, 'quote', '', 0, '', 1, 10, 'amount', false)['rows'];
    check(array_column($converted, 'amount') === [7600, 8930, 9000, 9500]);
    check($projects->budgetSections($projects->read($fx), [])[3]['quoted'] === 7600);
    $projects->saveClaim($fx, $person, $issued, 'quote', '80', 'Séjour', '', 'accepted', $key(), 'EUR', $income);
    $view = $projects->read($fx);
    check(array_column($projects->budgetSections($view, [])[3]['rows'], 'quoted') === [0,7600]);
    $account = array_column($view['items'], null, 'id')[$income];
    check(str_contains($projects->accountRestrictions($fx, $account)['deletion'], 'devis émis'));
    rejects(fn () => $projects->deleteAccount($fx, $income, Chart::revision($view)));
    check(array_unique(array_column($converted, 'currency')) === ['CHF']);
    check(array_column($converted, 'decision') === ['accepted', 'refused', 'refused', 'pending']);
    check($projects->read($fx)['reserved'] === 0);
    $projects->saveQuote($fx, $received, $room, $hotel, '100', 'Offre', 'accepted', $key());
    $view = $projects->read($fx);
    check($view['reserved'] === 9500 && $view['providers'][$hotel]['quoted'] === 9500);
    $line = $projects->journal($fx, 'quote', 'c', 0, '100 EUR', 1, 10)['rows'][0];
    check($line['amount'] === 9500 && str_contains($line['details'], 'Taux OFDF 0.95'));
    check(!str_contains($line['details'], 'EUR'));
    $projects->saveCurrencies($fx, 'CHF', []);
    $db->prepare('UPDATE fx_daily SET EUR = 90000000 WHERE valid_on = ?')->execute([$today]);
    $projects->saveQuote($fx, $received, $room, $hotel, '200', 'Offre', 'accepted', $key(), currency: 'EUR');
    check($projects->read($fx)['reserved'] === 19000);
    check($projects->journal($fx, 'quote', 'c', 0, '190 CHF', 1, 10)['rows'][0]['amount'] === 19000);
    $projects->saveCurrencies($fx, 'USD', []);
    check($projects->read($fx)['reserved'] === 22500 && $projects->claims($fx)[$issued]['currency'] === 'EUR');
    check($projects->journal($fx, 'quote', 'd', 0, 'USD', 1, 10)['rows'][0]['amount'] === 9000);
    $projects->saveCurrencies($fx, 'EUR', []);
    check($projects->read($fx)['reserved'] === 20000 && $projects->quotes($fx)[$received]['rate_numerator'] === null);
    $projects->saveCurrencies($fx, 'CHF', ['EUR']);
    $rates->import(str_replace('0.95000', '0.92000', $xml), $date);
    $db->prepare("INSERT INTO fx_attempts VALUES ('2025-03-04',?)")->execute([time()+900]);
    $projects->saveQuote($fx, $received, $room, $hotel, '200', 'Offre', 'accepted', $key(), receivedOn: '2025-03-04');
    $saved = $projects->quotes($fx)[$received];
    check($saved['rate_valid_on'] === '2025-03-03' && $saved['received_on'] === '2025-03-04' && $saved['base_amount'] === 18400);
    $projects->saveQuote($fx, $received, $room, $hotel, '200', 'Offre', 'accepted', $key(), receivedOn: $today);
    $march = $projects->saveBudgetVersion($fx, 0, 'Mars 2025', '2025-03-01', '2025-03-31');
    check($projects->budgetReport($projects->read($fx, $march))['reserved'] === 0);
    check($projects->budgetSections($projects->budgetReport($projects->read($fx, $march)), [])[3]['quoted'] === 0);
    $projects->saveQuote($fx, $received, $room, $hotel, '200', 'Offre', 'accepted', $key(), receivedOn: '2025-03-01');
    $dated = $projects->quotes($fx)[$received];
    check($dated['created_on'] === $today && $dated['received_on'] === '2025-03-01');
    check($dated['base_amount'] === 18400 && $dated['published_on'] === '2025-02-28');
    check($projects->budgetReport($projects->read($fx, $march))['reserved'] === 18400);
    check($projects->journal($fx, 'quote', 'c', 0, '01.03.2025', 1, 10)['rows'][0]['amount'] === 18400);
    // Une facture garde le montant d'origine. Le lettrage et les écritures utilisent la contre-valeur.
    $day = '2025-03-04';
    rejects(fn () => $projects->saveInvoice($fx, $hotel, 0, '100', 'Séjour', '', $key(), currency:'USD', receivedOn:$day));
    rejects(fn () => $projects->saveInvoice($fx, $hotel, 0, '100', 'Séjour', '', $key(), currency:'EUR', receivedOn:'2999-01-01'));
    $valid = $projects->saveInvoice($fx, $hotel, 0, '100', 'Séjour', '', $key(), currency:'EUR', receivedOn:$day);
    $invoice = array_key_first($projects->invoices($fx, $hotel));
    $bill = $projects->invoices($fx, $hotel)[$invoice];
    check($valid === '2025-03-03' && $bill['received_on'] === $day && $bill['amount'] === 10000 && $bill['base_amount'] === 9200);
    check($projects->read($fx)['providers'][$hotel]['due'] === 9200);
    check($projects->journal($fx, 'invoice', 'c', 0, '100 EUR', 1, 10)['rows'][0]['amount'] === 9200);
    $projects->saveCurrencies($fx, 'EUR', ['CHF']);
    check($projects->read($fx)['providers'][$hotel]['due'] === 10000);
    $projects->saveCurrencies($fx, 'CHF', []);
    $db->exec("INSERT INTO fx_daily VALUES ('2025-03-04','2025-03-04',93000000,81000000)");
    $projects->saveInvoice($fx, $hotel, $invoice, '120', 'Séjour', '', $key(), currency:'EUR', receivedOn:$day);
    $entry = $projects->entries($fx)['f' . $invoice];
    check($entry['currency'] === 'EUR' && $entry['amount'] === 12000 && $entry['postings'][0]['amount'] === 11040);
    $projects->correctEntry($fx, 'f' . $invoice, $entry['version'], $entry['date'], '100', 'Correction');
    check($projects->read($fx)['providers'][$hotel]['due'] === 9200);
    $projects->record($fx, 'spend', $room, '50', $day, 'CHF', 'Acompte', $key(), $hotel, match:(string) $invoice);
    check($projects->matching($fx, false)['bills'][$invoice]['open'] === 4200);
    rejects(fn () => $projects->saveInvoice($fx, $hotel, $invoice, '40', 'Séjour', '', $key(), currency:'CHF'));
    $projects->saveInvoice($fx, $hotel, $invoice, '90', 'Séjour', '', $key(), currency:'CHF');
    $bill = $projects->invoices($fx, $hotel)[$invoice];
    check($bill['rate_numerator'] === null && $bill['currency'] === 'CHF' && $projects->read($fx)['providers'][$hotel]['due'] === 4000);
    check(!$db->query('PRAGMA foreign_key_check')->fetch());
    echo "OK — projets, devis, échéances, corrections, retraits, devises et pagination.\n";
} finally {
    foreach (glob("$dir/*") as $file) {
        unlink($file);
    }
    rmdir($dir);
}
