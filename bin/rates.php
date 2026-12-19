<?php
declare(strict_types=1);

// Offline report. Only recording a foreign-currency movement may request an OFDF rate.
if (PHP_SAPI !== 'cli') {
    exit;
}
require dirname(__DIR__) . '/bootstrap.php';
require $app . '/Rates.php';
if (!is_file("$storage/msa.sqlite")) {
    exit("Aucun mouvement.\n");
}
$db = new PDO('sqlite:' . $storage . '/msa.sqlite');
$db->exec('PRAGMA query_only = ON');
if (!$db->query("SELECT 1 FROM pragma_table_info('movements') WHERE name = 'base_amount'")->fetchColumn()) {
    exit("Aucun projet au format multidevise.\n");
}
$rows = $db->query('SELECT DISTINCT m.paid_on, m.currency, p.base_currency, m.rate_numerator, m.rate_denominator
    FROM movements m JOIN projects p ON p.id = m.project_id
    WHERE m.currency <> p.base_currency ORDER BY m.paid_on DESC')->fetchAll(PDO::FETCH_ASSOC);
if (!$rows) {
    exit("Aucun mouvement en devise étrangère.\n");
}
foreach ($rows as $row) {
    echo $row['paid_on'], ' · 1 ', $row['currency'], ' = ',
        Rates::display($row['rate_numerator'], $row['rate_denominator']), ' ', $row['base_currency'], "\n";
}
