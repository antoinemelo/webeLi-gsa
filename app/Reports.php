<?php
declare(strict_types=1);

// Read-only reports from the same project snapshot as the overview and balances.
final class Reports
{
    private const RESULT_LABEL = 'Résultat de l’exercice';

    public const TITLES = [
        'budget' => 'Budget',
        'balance' => 'Bilan',
        'result' => 'Compte de résultat',
        'trial' => 'Balances de vérifications',
        'journal' => 'Journal',
        'statement' => 'Extrait de compte',
        'receivables' => 'État des créances',
        'payables' => 'État des dettes',
    ];

    public static function financials(array $project): array
    {
        [, $charge] = Projects::DEBTORS[$project['debtors']];
        $companies = $project['providers'];
        $nets = $project['manual_net'];
        $billed = array_sum(array_column($companies, 'total'));
        $paid = array_sum(array_column($companies, 'paid'));
        $open = array_sum(array_column($companies, 'due'));
        $advanced = $recoverable = $shared = 0;
        foreach ($project['sharing']['people'] as $member) {
            $position = $member['project'] - ($nets['advance' . $member['id']] ?? 0);
            $advanced += max(0, $position);
            $recoverable += max(0, -$position);
            $shared += $member['part'];
        }

        // A matched payment settles the invoice. It must not create a second expense.
        $income = [$charge . 's' => $project['expected'] - ($nets['called'] ?? 0)];
        $shared -= $nets['shared'] ?? 0;
        if ($project['budget']['income']['direct']) {
            $income['Autres revenus nets'] = $project['budget']['income']['direct'];
        }
        $expenses = [
            'Factures reçues' => $billed,
            'Dépenses sans ' . mb_strtolower(Projects::CREDITORS[$project['creditors']]) => $project['spent'] - $paid,
        ];
        if ($shared) {
            $expenses['Frais pris en charge par le groupe'] = -$shared;
        }
        if ($project['receipt_adjustments']) $expenses['Écarts sur encaissements'] = $project['receipt_adjustments'];
        if ($project['payment_adjustments']) $income['Écarts sur versements'] = $project['payment_adjustments'];
        $result = array_sum($income) - array_sum($expenses);
        $assets = [
            'Liquidités disponibles' => max(0, $project['cash']),
            'Créances ouvertes' => $project['expected'] - $project['applied'] + ($nets['receivables'] ?? 0),
            'Versements non affectés' => $paid + $project['payment_adjustments'] - ($billed - $open) + ($nets['prepaid'] ?? 0),
        ];
        if ($recoverable) {
            $assets['Avances à récupérer'] = $recoverable;
        }
        if ($project['budget']['asset']['direct']) {
            $assets['Autres actifs nets'] = $project['budget']['asset']['direct'];
        }
        $liabilities = [
            'Factures à payer' => $open - ($nets['payables'] ?? 0),
            'Encaissements non affectés' => $project['received'] + $project['receipt_adjustments'] - $project['applied'] - ($nets['unapplied'] ?? 0),
            'Avances à rembourser' => $advanced,
        ];
        if ($project['budget']['liability']['direct']) {
            $liabilities['Autres passifs nets'] = $project['budget']['liability']['direct'];
        }
        if ($project['cash'] < 0) {
            $liabilities['Découvert'] = -$project['cash'];
        }
        $liabilities[self::RESULT_LABEL] = $result;
        return compact('income', 'expenses', 'result', 'assets', 'liabilities');
    }

    public static function trialBalance(Projects $projects, array $project, ?string $start = null, ?string $end = null,
        bool $carry = false): array
    {
        if ($end !== null) Projects::checkPeriod($start ?? $end, $end);
        $id = $project['id'];
        $types = $project['budget_types'];
        $accounts = Chart::accounts($project);
        $entries = $undated = [];
        $openings = 0;
        foreach ($projects->entries($project) as $entry) {
            if ($entry['internal']) continue;
            // Les montants initiaux non datés font partie des soldes cumulés du projet.
            // Ils ne constituent pas un produit de chaque période sélectionnée.
            if ($end !== null && !$entry['date']) {
                if (!$entry['initial'] || (!$carry && $start !== null)) {
                    $undated[] = $entry['number'];
                    continue;
                }
                ++$openings;
            }
            if ($end !== null && $entry['date'] > $end) continue;
            $before = $start !== null && ($entry['date'] < $start
                || ($carry && $entry['key'][0] === 'o' && $entry['date'] === $start));
            if ($before && !$carry) continue;
            foreach ($entry['postings'] as $line) {
                $d = $line['debit'];
                $c = $line['credit'];
                if ($before) {
                    $entries[$d]['opening'] = ($entries[$d]['opening'] ?? 0) + $line['amount'];
                    $entries[$c]['opening'] = ($entries[$c]['opening'] ?? 0) - $line['amount'];
                    continue;
                }
                $entries[$d]['debit'] = ($entries[$d]['debit'] ?? 0) + $line['amount'];
                $entries[$c]['credit'] = ($entries[$c]['credit'] ?? 0) + $line['amount'];
            }
        }
        $sections = [];
        $debit = $credit = 0;
        foreach ($accounts as $key => $account) {
            $number = $account['type'];
            $name = $account['label'];
            if ($account['family'] === 'offbook' || !isset($entries[$key])) {
                continue;
            }
            $d = $entries[$key]['debit'] ?? 0;
            $c = $entries[$key]['credit'] ?? 0;
            $opening = $entries[$key]['opening'] ?? 0;
            if (!$opening && !$d && !$c) continue;
            $sections[$number][$key] = ['name' => $name, 'debit' => $d, 'credit' => $c, 'balance' => $opening + $d - $c];
            if ($carry) $sections[$number][$key]['opening'] = $opening;
            $debit += $d;
            $credit += $c;
        }
        $sections = Budget::ordered($sections, $types);
        return compact('sections', 'debit', 'credit', 'undated', 'openings');
    }

    public static function groupedStatement(array $project, array $trial, string $report, array $groups): array
    {
        $balance = $report === 'balance';
        $first = $second = [];
        $result = 0;
        $accounts = Chart::accounts($project);
        foreach ($trial['sections'] as $rows) {
            foreach ($rows as $key => $line) {
                $family = $accounts[$key]['family'];
                if ($family === 'income' || $family === 'expense') $result -= $line['balance'];
                if (str_starts_with((string) $key, 'advance')) {
                    $family = $line['balance'] > 0 ? 'asset' : 'liability';
                }
                if ($key === 'cash' && $line['balance'] < 0) {
                    $family = 'liability';
                    $line['name'] .= ' · Découvert';
                }
                if ($family === ($balance ? 'asset' : 'income')) {
                    $first[$key] = ['name' => $line['name'], 'value' => ($balance ? 1 : -1) * $line['balance']];
                } elseif ($family === ($balance ? 'liability' : 'expense')) {
                    $second[$key] = ['name' => $line['name'], 'value' => ($balance ? -1 : 1) * $line['balance']];
                }
            }
        }
        $first = Chart::blocks($first, $groups);
        $second = Chart::blocks($second, $groups);
        if ($balance) {
            $second[] = ['title' => self::RESULT_LABEL, 'rows' => [['name' => self::RESULT_LABEL, 'value' => $result]]];
        }
        return compact('first', 'second', 'result');
    }

    public static function statement(Projects $projects, array $project, string $account): array
    {
        $id = $project['id'];
        $rows = [];
        $unassigned = 0;
        $info = '';
        $archived = false;
        $numbers = $projects->pieceNumbers($id);
        if ($account === 'cash') {
            $title = 'Liquidités';
            $opening = $project['opening'];
            if (isset($opening['balances']['cash'])) {
                $key = 'o' . $opening['id'];
                $rows[] = [$opening['paid_on'], 'N° ' . $numbers[$key] . ' · Solde initial',
                    $opening['balances']['cash'], $opening['id'], null, $key];
            }
            foreach ($project['manual'] as $row) {
                if ($row['debit'] === 'cash' || $row['credit'] === 'cash') {
                    $rows[] = [$row['paid_on'], 'N° ' . $numbers['j' . $row['id']] . ' · ' . $row['label'],
                        $row['debit'] === 'cash' ? $row['amount'] : -$row['amount'], $row['id'], null, 'j' . $row['id']];
                }
            }
            foreach ($projects->search($id, '', 1, 0)['rows'] as $entry) {
                if ($entry['payer_id']) {
                    continue;
                }
                $party = $entry['participant'] ?? $entry['provider'];
                $label = ($party ? $party . ' · ' : '') . ($entry['participant_id'] && $entry['label'] === 'Participation'
                    ? Projects::DEBTORS[$project['debtors']][1] : $entry['label']);
                $amount = $entry['incoming'] ? $entry['base_amount'] : -$entry['base_amount'];
                $rows[] = [$entry['paid_on'], 'N° ' . $entry['piece_number'] . ' · ' . $label, $amount, $entry['id'], Budget::movementPage($entry)];
            }
            $members = $project['sharing']['people'];
            foreach ($project['sharing']['settlements'] as $row) {
                if ($row['sender'] && $row['recipient']) {
                    continue;
                }
                $person = $members[$row['sender'] ?? $row['recipient']];
                $rows[] = [$row['paid_on'], 'Remboursement n° ' . $numbers['s' . $row['id']] . ' · ' . $person['name'],
                    $row['sender'] ? $row['amount'] : -$row['amount'], $row['id'], null, 's' . $row['id']];
            }
        } else {
            $debtor = str_starts_with($account, 'd');
            $party = (int) substr($account, 1);
            $list = $debtor ? array_column($project['people'], null, 'id') : $project['providers'];
            if ($account !== ($debtor ? 'd' : 'c') . $party || !isset($list[$party])) {
                throw new DomainException('Compte indisponible.');
            }
            $title = $list[$party]['name'];
            $archived = $list[$party]['archived'];
            $info = $list[$party]['public_info'];
            $key = $debtor ? 'participant_id' : 'provider_id';
            foreach ($projects->matching($id, $debtor)['bills'] as $bill) {
                if ($bill[$key] !== $party) {
                    continue;
                }
                $number = $numbers[($debtor ? 'd' : 'f') . $bill['id']] ?? null;
                $label = $number ? 'Facture n° ' . $number : 'Facture';
                $rows[] = [$bill['created_on'], $label . ($bill['label'] ? ' · ' . $bill['label'] : ''), $bill['amount'], $bill['id'],
                    $debtor ? 'claim' : 'invoice'];
            }
            foreach ($projects->payments($id, $party, $debtor) as $payment) {
                $label = $debtor ? 'Encaissement' : 'Versement';
                $label .= ' n° ' . $numbers['m' . $payment['id']];
                if ($payment['label'] !== 'Participation') {
                    $label .= ' · ' . $payment['label'];
                }
                if ($payment['unassigned']) {
                    $unassigned += $payment['base_amount'];
                    $label .= ' · non affecté';
                }
                $rows[] = [$payment['paid_on'], $label, -$payment['base_amount'], $payment['id'], $debtor ? 'receive' : 'spend'];
                foreach (['discount_amount' => $debtor ? 'Réduction accordée' : 'Réduction obtenue',
                    'exchange_difference' => 'Variation de change'] as $field => $caption) {
                    if ($payment[$field]) $rows[] = [$payment['paid_on'], $caption . ' · n° ' . $numbers['m' . $payment['id']],
                        -$payment[$field], $payment['id'], $debtor ? 'receive' : 'spend'];
                }
            }
        }
        $order = static fn ($row) => [$row[0], ($row[5][0] ?? '') !== 'o', $row[2] < 0, $row[3]];
        usort($rows, static fn ($a, $b) => $order($a) <=> $order($b));
        return compact('title', 'info', 'rows', 'unassigned', 'archived');
    }
}
