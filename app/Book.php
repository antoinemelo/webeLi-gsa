<?php
declare(strict_types=1);

trait Book
{
    private bool $editingEntry = false;

    public function pieceNumbers(int $id): array
    {
        return $this->query("SELECT n.entry_key, n.number FROM journal_numbers n JOIN project_users p ON p.project_id=n.project_id
            WHERE n.project_id=? AND p.user_id=? AND n.entry_key NOT LIKE 'x%'", [$id, $this->owner])->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    public function manualEntry(int $id, string $debit, string $credit, string $date, string $amount, string $label, string $request): void
    {
        Rates::checkDay($date);
        self::checkRequest($request);
        self::checkLabel($label);
        $this->updateLedger($id, function () use ($id, $debit, $credit, $date, $amount, $label, $request) {
            $accounts = Chart::accounts($this->read($id));
            if ($debit === $credit || !isset($accounts[$debit], $accounts[$credit])
                || $accounts[$debit]['family'] === 'offbook' || $accounts[$credit]['family'] === 'offbook') {
                throw new DomainException('Choisissez deux comptes comptables différents de ce projet.');
            }
            $this->query('INSERT INTO manual_entries(project_id, paid_on, actor, debit, credit, label, amount, request_id)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?) ON CONFLICT(request_id) DO NOTHING',
                [$id, $date, $this->owner, $debit, $credit, trim($label), self::cents($amount), $request]);
        });
    }

    public function dateEntries(int $id, array $versions, string $date): void
    {
        Rates::checkDay($date);
        if (!$versions) {
            throw new DomainException('Sélectionnez au moins une écriture à dater.');
        }
        $this->updateLedger($id, function () use ($id, $versions, $date) {
            $entries = $this->entries($id);
            foreach ($versions as $key => $version) {
                $entry = $entries[$key] ?? null;
                if (!$entry || $entry['date'] !== '' || $entry['version'] !== $version) {
                    throw new DomainException('Une écriture a changé. Aucune date modifiée. Vérifiez la sélection.');
                }
                // Seule la date de la pièce change, y compris pour une écriture ventilée.
                $sql = match ($key[0]) {
                    'd' => 'UPDATE debtor_documents SET created_on = ? WHERE project_id = ? AND id = ?',
                    'f' => 'UPDATE invoices SET created_on = ? WHERE project_id = ? AND id = ?',
                    'm' => 'UPDATE movements SET paid_on = ? WHERE project_id = ? AND id = ?',
                    default => throw new DomainException('Cette écriture ne peut pas être datée en groupe.'),
                };
                $this->query($sql, [$date, $id, (int) substr($key, 1)]);
            }
        });
    }

    public function correctEntry(int $id, string $key, string $version, string $date, string $amount, string $label): void
    {
        $this->updateLedger($id, function () use ($id, $key, $version, $date, $amount, $label) {
            $entry = $this->entries($id)[$key] ?? throw new DomainException('Écriture introuvable.');
            if ($entry['version'] !== $version) {
                throw new DomainException('Cette écriture a changé. Rouvrez le journal.');
            }
            if ($key[0] === 'o') throw new DomainException('Modifiez les soldes initiaux dans le plan comptable.');
            $doc = (int) substr($key, 1);
            $request = bin2hex(random_bytes(16));
            self::cents($amount);
            if ($date !== '' || $entry['date'] !== '') Rates::checkDay($date);
            $this->editingEntry = true;
            try {
                if ($key[0] === 'm') {
                    $m = $this->movement($id, $doc);
                    $action = $m['participant_id'] ? 'receive' : ($m['budget_kind'] === 'expense' ? 'spend' : $m['budget_kind']);
                    $this->record($id, $action, $m['participant_id'] ?? $m['budget_id'], $amount, $date,
                        $m['currency'], $label, $request, $m['provider_id'], (bool) $m['deposit'], $m['match'],
                        (int) $m['payer_id'], array_keys($m['parts']), $doc, (int) $m['income_budget_id'], (bool) $m['reversal']);
                } elseif ($key[0] === 'j') {
                    self::checkLabel($label);
                    $this->query('UPDATE manual_entries SET paid_on = ?, amount = ?, label = ? WHERE project_id = ? AND id = ?',
                        [$date, self::cents($amount), trim($label), $id, $doc]);
                } elseif ($key[0] === 'f') {
                    $bill = $this->matching($id, false)['bills'][$doc];
                    $this->saveInvoice($id, $bill['provider_id'], $doc, $amount, $label, (string) $bill['due_on'], $request, (int) $bill['budget_id']);
                    $this->query('UPDATE invoices SET created_on = ? WHERE project_id = ? AND id = ?', [$date ?: null, $id, $doc]);
                } elseif ($key[0] === 'd') {
                    $bill = $this->claims($id)[$doc];
                    $this->saveClaim($id, $bill['participant_id'], $doc, $bill['kind'], $amount, $label, (string) $bill['due_on'], '', $request);
                    $this->query('UPDATE debtor_documents SET created_on = ? WHERE project_id = ? AND id = ?', [$date ?: null, $id, $doc]);
                } else {
                    $payment = $this->query('SELECT * FROM settlements WHERE project_id = ? AND id = ?', [$id, $doc])->fetch();
                    $this->settle($id, (int) $payment['sender'], (int) $payment['recipient'], $amount,
                        $date, $request, $doc, $label);
                }
                $updated = $this->entries($id)[$key] ?? null;
                $sides = static fn ($row) => array_map(static fn ($line) => [$line['debit'], $line['credit']], $row['postings']);
                if (!$updated || $sides($updated) !== $sides($entry)) {
                    throw new DomainException('Cette correction changerait les comptes de l’écriture. Utilisez une extourne manuelle.');
                }
            } finally {
                $this->editingEntry = false;
            }
        });
    }

    // Each entry is a document with one or more balanced postings in the project currency.
    public function entries(int|array $project): array
    {
        $project = $this->readableProject($project);
        $id = $project['id'];
        $accounts = Chart::accounts($project);
        $debtors = array_column($project['people'], null, 'id');
        $suppliers = $project['providers'];
        $members = [0 => 'Projet'] + array_column($project['sharing']['people'], 'name', 'id');
        $incoming = $this->matching($id, true);
        $outgoing = $this->matching($id, false);
        $entries = $allocations = [];
        $numbers = $this->pieceNumbers($id);
        $add = static function (string $key, array $source, string $title, string $party, string $info,
            array $lines, bool $internal = false) use (&$entries, $accounts, $project, $numbers) {
            $postings = [];
            foreach ($lines as [$debit, $credit, $amount]) {
                if ($amount > 0) {
                    $postings[] = ['debit' => $debit, 'credit' => $credit, 'amount' => $amount,
                        'debit_name' => $accounts[$debit]['label'], 'credit_name' => $accounts[$credit]['label']];
                }
            }
            if (!$postings) return;
            $entries[$key] = compact('key', 'title', 'party', 'info', 'postings', 'internal') + [
                'number' => $numbers[$key],
                'initial' => $key[0] === 'd' && $source['kind'] === 'initial',
                'date' => $source['paid_on'] ?? $source['created_on'] ?? '', 'amount' => $source['original_amount'] ?? $source['amount'],
                'currency' => $source['currency'] ?? $project['base_currency'], 'label' => $source['label'] ?? '',
                'version' => hash('sha256', serialize([$source, $postings])),
            ];
        };
        $opening = $project['opening'];
        if ($opening['balances']) {
            $add('o' . $opening['id'], $opening, 'Soldes initiaux', '', '', self::openingPostings($opening['balances']));
        }
        foreach ($outgoing['bills'] as $bill) {
            $company = $suppliers[$bill['provider_id']];
            $item = $bill['budget_id'] ?? $company['budget_id'];
            $add('f' . $bill['id'], $bill, 'Facture reçue', $company['name'], $company['public_info'],
                [[$item, 'payables', $bill['amount']]]);
        }
        foreach ($this->search($id, '', 1, 0)['rows'] as $row) {
            $amount = $row['base_amount'];
            $lines = [];
            $party = '';
            $info = '';
            if ($row['participant_id']) {
                $person = $debtors[$row['participant_id']];
                $party = $person['name'];
                $info = $person['public_info'];
                $title = 'Encaissement';
                $lines[] = ['cash', $row['unassigned'] ? 'unapplied' : 'receivables', $amount];
                if ($row['income_budget_id']) {
                    foreach ($incoming['links'][$row['id']] ?? [] as $bill => $paid) {
                        $allocations[$bill][] = ['receivables', $row['income_budget_id'], $paid];
                    }
                }
            } else {
                $title = $row['budget_kind'] === 'expense' ? 'Dépense' : Budget::TYPES[$row['budget_kind']];
                $funds = 'cash';
                if ($row['payer_id']) {
                    $funds = isset($project['sharing']['parts'][$row['id']]) ? 'shared' : 'advance' . $row['payer_id'];
                }
                if ($row['provider_id']) {
                    $title = 'Versement';
                    $company = $suppliers[$row['provider_id']];
                    $party = $company['name'];
                    $info = $company['public_info'];
                    $matched = array_sum($outgoing['links'][$row['id']] ?? []);
                    if ($row['provider_id'] && $row['settled_amount'] !== $amount) $matched = $amount;
                    $lines[] = ['payables', $funds, $matched];
                    $lines[] = ['prepaid', $funds, $amount - $matched];
                } else {
                    $lines[] = $row['incoming'] ? [$funds, $row['budget_id'], $amount] : [$row['budget_id'], $funds, $amount];
                }
            }
            // Un seul mouvement de liquidités, complété par les lignes de règlement sans flux de caisse.
            $receipt = (bool) $row['participant_id'];
            $balance = $receipt ? 'receivables' : 'payables';
            if ($row['discount_amount']) {
                $account = $row['discount_item'] ?? ($receipt ? 'discount_granted' : 'discount_received');
                $lines[] = $receipt ? [$account, $balance, $row['discount_amount']] : [$balance, $account, $row['discount_amount']];
            }
            if ($fx = $row['exchange_difference']) {
                $lines[] = ($fx > 0) === $receipt ? ['exchange', $balance, abs($fx)] : [$balance, 'exchange', abs($fx)];
            }
            $add('m' . $row['id'], $row, $title, $party, $info, $lines);
        }
        foreach ($incoming['bills'] as $bill) {
            $person = $debtors[$bill['participant_id']];
            if ($person['archived']) continue;
            $lines = $allocations[$bill['id']] ?? [];
            $lines[] = ['receivables', 'called', $bill['called']];
            $add('d' . $bill['id'], $bill, 'Facture émise', $person['name'], $person['public_info'],
                $lines);
        }
        foreach ($project['sharing']['settlements'] as $row) {
            $from = (int) $row['sender'];
            $to = (int) $row['recipient'];
            $add('s' . $row['id'], $row, 'Remboursement', $members[$from] . ' → ' . $members[$to], '',
                [[$to ? 'advance' . $to : 'cash', $from ? 'advance' . $from : 'cash', $row['amount']]],
                (bool) ($from && $to));
        }
        foreach ($project['manual'] as $row) {
            $add('j' . $row['id'], $row, 'Écriture manuelle', '', '',
                [[$row['debit'], $row['credit'], $row['amount']]]);
        }
        uasort($entries, static fn ($a, $b) => [$a['date'], $a['number']] <=> [$b['date'], $b['number']]);
        return $entries;
    }
}
