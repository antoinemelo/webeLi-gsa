<?php
declare(strict_types=1);

require_once __DIR__ . '/Chart.php';

trait ProjectChart
{
    public function saveLayout(int $id, string $report, string $text, string $first, string $second, bool $reset): void
    {
        if (!in_array($report, ['budget', 'trial', 'balance', 'result'], true)) {
            throw new DomainException('Document indisponible.');
        }
        $this->updateLedger($id, function () use ($id, $report, $text, $first, $second, $reset) {
            $this->query('DELETE FROM report_layouts WHERE project_id = ? AND report = ?', [$id, $report]);
            if (!$reset) {
                Chart::groups($text, $this->accountCodes($id));
                if (mb_strlen($first) > 60 || mb_strlen($second) > 60) {
                    throw new DomainException('Limitez les titres à 60 caractères.');
                }
                $this->query('INSERT INTO report_layouts(project_id, report, group_text, first_title, second_title)
                    VALUES (?, ?, ?, ?, ?)', [$id, $report, trim($text), trim($first), trim($second)]);
            }
        });
    }

    private function accountCodes(int $id): array
    {
        return $this->query('SELECT account_key, code FROM project_account_codes WHERE project_id = ?', [$id])
            ->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    private function writeCodes(int $id, array $codes): void
    {
        $seen = [];
        foreach ($codes as $code) {
            if ($code !== '' && isset($seen[$code])) {
                throw new DomainException("Le numéro $code est déjà utilisé dans ce projet.");
            }
            $seen[$code] = true;
        }
        $this->query('DELETE FROM project_account_codes WHERE project_id = ?', [$id]);
        foreach ($codes as $key => $code) {
            if ($code !== '') {
                $this->query('INSERT INTO project_account_codes(project_id, account_key, code) VALUES (?, ?, ?)', [$id, $key, $code]);
            }
        }
    }

    private function saveItemNumber(int $id, int $item, ?string $old, string $source, ?string $value): void
    {
        $codes = $this->accountCodes($id);
        $key = $source === 'movements' ? $item : $source;
        $previous = $old === 'movements' ? $item : $old;
        $code = $value === null ? ($codes[$previous] ?? '') : Chart::number($value);
        if ($previous !== $key && isset($codes[$key])) {
            if ($code !== '' && $code !== $codes[$key]) {
                throw new DomainException('Ce solde possède déjà un numéro. Modifiez-le dans le plan comptable.');
            }
            $code = $codes[$key];
        }
        if ($previous !== null && $previous !== $key) {
            unset($codes[$previous]);
        }
        $codes[$key] = $code;
        $this->writeCodes($id, $codes);
    }

    public function accountRestrictions(int $id, array $item): array
    {
        $link = $this->budgetLink($id, $item['id']);
        $reason = null;
        if ($item['source'] !== 'movements') {
            $reason = 'Ce compte suit un solde automatique.';
        } elseif ($link !== null) {
            $reason = "Ce compte est lié à $link.";
        } else {
            $version = $this->query('SELECT v.title FROM budget_amounts a
                JOIN budget_versions v ON v.project_id = a.project_id AND v.id = a.version_id
                WHERE a.project_id = ? AND a.item_id = ? ORDER BY v.id LIMIT 1', [$id, $item['id']])->fetchColumn();
            if ($version !== false) {
                $reason = "Une prévision existe dans le budget « $version ».";
            }
        }
        return ['fixed' => $link !== null, 'deletion' => $reason];
    }

    public function deleteAccount(int $id, int $itemId, string $revision): void
    {
        $this->updateLedger($id, function () use ($id, $itemId, $revision) {
            $project = $this->read($id);
            $item = array_column($project['items'], null, 'id')[$itemId] ?? null;
            if (!$item || Chart::revision($project) !== $revision) {
                throw new DomainException('Le plan a changé. Vérifiez le compte avant de le supprimer.');
            }
            $reason = $this->accountRestrictions($id, $item)['deletion'];
            if ($reason !== null) {
                throw new DomainException('Suppression impossible. ' . $reason);
            }
            $this->query('DELETE FROM project_account_codes WHERE project_id = ? AND account_key = ?', [$id, $itemId]);
            $this->query('DELETE FROM budget WHERE project_id = ? AND id = ?', [$id, $itemId]);
        });
    }

    private function openingEntry(int $id): array
    {
        $rows = $this->query('SELECT o.id, o.paid_on, b.account_key, b.balance FROM project_openings o
            JOIN opening_balances b ON b.project_id=o.project_id WHERE o.project_id=? ORDER BY b.rowid', [$id])->fetchAll();
        $balances = array_column($rows, 'balance', 'account_key');
        if (array_sum($balances) !== 0) throw new DomainException('Les soldes initiaux ne sont pas équilibrés.');
        return ['id'=>$rows[0]['id'] ?? null, 'paid_on'=>$rows[0]['paid_on'] ?? null, 'balances'=>$balances,
            'amount'=>array_sum(array_filter($balances, static fn ($value) => $value > 0))];
    }

    // Ventiler une pièce composée sans créer de compte intermédiaire ni de paiement.
    private static function openingPostings(array $balances): array
    {
        $credits = array_filter($balances, static fn ($value) => $value < 0);
        $lines = [];
        foreach ($balances as $debit => $left) {
            while ($left > 0) {
                $credit = array_key_first($credits);
                $amount = min($left, -$credits[$credit]);
                $lines[] = [$debit, $credit, $amount];
                $left -= $amount;
                $credits[$credit] += $amount;
                if (!$credits[$credit]) unset($credits[$credit]);
            }
        }
        return $lines;
    }

    private function writeOpening(array $project, array $balances, ?string $date): void
    {
        $id = $project['id'];
        $previous = $project['opening'];
        $date ??= $previous['paid_on'] ?? $project['fiscal_start'];
        if ($balances === $previous['balances'] && (!$balances || $date === $previous['paid_on'])) return;
        $debit = array_sum(array_filter($balances, static fn ($value) => $value > 0));
        $credit = $debit - array_sum($balances);
        if ($debit !== $credit) {
            throw new DomainException('Soldes initiaux déséquilibrés. Débit ' . tableAmount($debit) . ', crédit '
                . tableAmount($credit) . '. Il manque ' . tableAmount(abs($debit - $credit)) . ' ' . $project['base_currency']
                . ($debit > $credit ? ' au crédit.' : ' au débit.'));
        }
        if ($balances) {
            Rates::checkDay($date);
            $this->query('INSERT INTO project_openings(project_id, paid_on, actor) VALUES (?, ?, ?)
                ON CONFLICT(project_id) DO UPDATE SET paid_on=excluded.paid_on, actor=excluded.actor', [$id, $date, $this->owner]);
        }
        // Conserver la pièce et son numéro, même si tous les soldes reviennent à zéro.
        $this->query('DELETE FROM opening_balances WHERE project_id=?', [$id]);
        foreach ($balances as $key => $value) {
            $this->query('INSERT INTO opening_balances(project_id, account_key, balance) VALUES (?, ?, ?)', [$id, $key, $value]);
        }
    }

    public function saveChart(int $id, string $text, string $groups, array $automatic, string $revision, ?string $date = null): void
    {
        $this->updateLedger($id, function () use ($id, $text, $groups, $automatic, $revision, $date) {
            $project = $this->read($id);
            if ($revision !== Chart::revision($project)) {
                throw new DomainException('Le plan a changé. Rouvrez-le avant de poursuivre.');
            }
            $accounts = Chart::accounts($project);
            $balances = $project['opening']['balances'];
            $codes = $project['codes'];
            $names = [];
            foreach ($accounts as $key => $account) {
                if ($account['item']) {
                    $names[mb_strtolower($account['name'])] = $key;
                } elseif (isset($automatic[$key]) && is_string($automatic[$key])) {
                    $codes[$key] = Chart::number($automatic[$key]);
                }
            }
            $original = array_flip($project['codes']);
            $used = $labels = [];
            foreach (Chart::lines($text) as $i => $line) {
                [$code, $name, $initial] = Chart::parseAccount($line, $i, $names);
                $folded = mb_strtolower($name);
                $key = $names[$folded] ?? null;
                if (isset($labels[$folded])) {
                    throw new DomainException("Comptes, ligne $i. Ce nom figure deux fois.");
                }
                $labels[$folded] = true;
                if ($key === null && $code === '') {
                    throw new DomainException("Comptes, ligne $i. Indiquez un numéro pour ce nouveau compte.");
                }
                // Match by name to renumber, or by number to rename. Never recreate a posting.
                if ($key === null && isset($original[$code]) && $accounts[$original[$code]]['item']) {
                    $key = $original[$code];
                }
                $family = $accounts[$key]['family'] ?? null;
                if ($key === null) {
                    $type = Chart::typeFor($code, $project['budget_types']);
                    if (!$type) {
                        throw new DomainException("Comptes, ligne $i. Aucun type ne correspond au début de $code. Créez le compte avec le formulaire ou adaptez le numéro du type.");
                    }
                    $family = $project['budget_types'][$type]['family'];
                    $source = match ([$family, $folded]) {
                        ['asset', 'caisse'], ['asset', 'liquidité'], ['asset', 'liquidités'], ['asset', 'liquidités disponibles'] => 'cash',
                        ['asset', 'créances ouvertes'] => 'receivables',
                        ['asset', 'versements non affectés'] => 'prepaid',
                        ['liability', 'factures à payer'], ['liability', 'dettes ouvertes'] => 'payables',
                        ['liability', 'encaissements non affectés'] => 'unapplied',
                        ['income', mb_strtolower(Projects::DEBTORS[$project['debtors']][1] . 's')] => 'called',
                        default => 'movements',
                    };
                    if ($source !== 'movements' && (isset($accounts[$source]['item']) || isset($used[$source])
                        || (($codes[$source] ?? '') !== '' && $codes[$source] !== $code))) {
                        throw new DomainException("Comptes, ligne $i. Ce solde est déjà lié à un compte.");
                    }
                    $this->query('INSERT INTO budget(project_id, name, type_number, kind, source, created_on)
                        VALUES (?, ?, ?, ?, ?, ?)', [$id, $name, $type, $family, $source, Rates::today()]);
                    $key = $source === 'movements' ? (int) $this->db->lastInsertId() : $source;
                } elseif (isset($used[$key])) {
                    throw new DomainException("Comptes, ligne $i. Ce compte figure deux fois.");
                } elseif ($accounts[$key]['name'] !== $name) {
                    $this->query('UPDATE budget SET name = ? WHERE project_id = ? AND id = ?', [$name, $id, $accounts[$key]['item']]);
                }
                $used[$key] = true;
                $codes[$key] = $code;
                if ($initial !== null) {
                    if (!in_array($family, ['asset','liability'], true)) {
                        throw new DomainException("Comptes, ligne $i. Seuls les comptes d’actif et de passif acceptent un solde initial.");
                    }
                    if ($initial) $balances[$key] = $initial * Chart::openingSign($family);
                    else unset($balances[$key]);
                }
            }
            Chart::groups($groups, $codes);
            $this->writeOpening($project, $balances, $date);
            $this->writeCodes($id, $codes);
            $this->query('INSERT INTO project_charts(project_id, group_text) VALUES (?, ?)
                ON CONFLICT(project_id) DO UPDATE SET group_text = excluded.group_text', [$id, trim($groups)]);
        });
    }
}
