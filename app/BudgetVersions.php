<?php
declare(strict_types=1);

require_once __DIR__ . '/BudgetAmounts.php';

trait BudgetVersions
{
    public static function checkPeriod(string $start, string $end): void
    {
        foreach ([$start, $end] as $day) {
            if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $day, $d) || !checkdate((int) $d[2], (int) $d[3], (int) $d[1])) {
                throw new DomainException('Indiquez des dates valides.');
            }
        }
        if ($end < $start) {
            throw new DomainException('La date de fin précède la date de début.');
        }
    }

    private function initialBudget(int $id): void
    {
        $this->query("INSERT INTO budget_versions(project_id,title) VALUES (?, 'Budget initial')", [$id]);
    }

    private function budgetVersions(int $id): array
    {
        $rows = $this->query('SELECT v.* FROM budget_versions v
            LEFT JOIN budget_choices c ON c.project_id=v.project_id AND c.user_id=?
            WHERE v.project_id=? ORDER BY (v.id=c.version_id) DESC, v.id', [$this->owner, $id])->fetchAll();
        return array_column($rows, null, 'id');
    }

    private function currentBudget(int $id, ?int $version = null): array
    {
        $versions = $this->budgetVersions($id);
        $version ??= array_key_first($versions);
        if (!isset($versions[$version])) {
            throw new DomainException('Ce budget est indisponible. Rouvrez le budget du projet.');
        }
        return $versions[$version];
    }

    private function forecasts(int $id, int $version, ?int $item = null): array
    {
        $filter = $item === null ? '' : ' AND item_id=?';
        $rows = [];
        foreach ($this->query("SELECT id, item_id, planned, starts_on, ends_on, created_on FROM budget_amounts
            WHERE project_id=? AND version_id=? $filter ORDER BY item_id, starts_on, ends_on, id",
            $item === null ? [$id, $version] : [$id, $version, $item]) as $row) {
            $rows[$row['item_id']][$row['id']] = $row;
        }
        return $rows;
    }

    private function insertForecast(int $id, int $version, int $item, int $amount, ?string $date, ?string $start = null, ?string $end = null): void
    {
        $this->query('INSERT INTO budget_amounts(project_id,version_id,item_id,planned,created_on,starts_on,ends_on)
            VALUES (?,?,?,?,?,?,?)', [$id, $version, $item, $amount, $date, $start, $end]);
    }

    private function setForecast(int $id, array $version, int $item, ?int $amount, ?array $change): void
    {
        $versionId = $version['id'];
        $rows = $this->forecasts($id, $versionId, $item)[$item] ?? [];
        $revision = BudgetAmounts::revision($version, $rows);
        if ($change !== null && ($change['revision'] ?? '') !== $revision) {
            throw new DomainException('Les montants ou la période du budget ont changé. Rouvrez le poste.');
        }
        if ($change === null && count($rows) > 1) {
            throw new DomainException('Choisissez le montant à modifier.');
        }
        $selected = $change['id'] ?? array_key_first($rows) ?? 0;
        $old = $rows[$selected] ?? null;
        if ($selected && !$old) throw new DomainException('Montant introuvable dans ce poste.');
        $start = $change === null ? ($old['starts_on'] ?? null) : ($change['start'] === '' ? null : $change['start']);
        $end = $change === null ? ($old['ends_on'] ?? null) : ($change['end'] === '' ? null : $change['end']);
        if (!$amount) {
            if (!$selected && ($start || $end)) throw new DomainException('Indiquez un montant pour cette période.');
            if ($selected) $this->query('DELETE FROM budget_amounts WHERE id=?', [$selected]);
            return;
        }
        if ($start !== null || $end !== null) self::checkPeriod($start ?? '', $end ?? '');
        $date = $change['date'] ?? ($old ? $old['created_on'] : Rates::today());
        if ($date === '') $date = null;
        if ($date !== null) Rates::checkDay($date);
        if ($old && [$old['planned'], $old['starts_on'], $old['ends_on']] === [$amount, $start, $end]) {
            if ($date !== $old['created_on']) $this->query('UPDATE budget_amounts SET created_on=? WHERE id=?', [$date, $selected]);
            return;
        }

        $conflicts = BudgetAmounts::conflicts($rows, $version, $selected, $start, $end);
        if ($conflicts) {
            $confirmation = hash('sha256', serialize([$revision, $selected, $amount, $start, $end]));
            $choice = $change['overlap'] ?? '';
            if (($change['confirmation'] ?? '') !== $confirmation || !in_array($choice, ['add','replace'], true)) {
                throw new BudgetOverlap($conflicts, $confirmation);
            }
            if ($choice === 'replace') {
                foreach ($conflicts as $key => $row) {
                    $this->query('DELETE FROM budget_amounts WHERE id=?', [$key]);
                    foreach ($row['remaining'] as [$from, $until, $part]) {
                        if ($part > 0) $this->insertForecast($id, $versionId, $item, $part, $row['created_on'], $from, $until);
                    }
                }
            }
        }
        if ($selected) {
            $this->query('UPDATE budget_amounts SET planned=?, starts_on=?, ends_on=?, created_on=? WHERE id=?',
                [$amount, $start, $end, $date, $selected]);
        } else {
            $this->insertForecast($id, $versionId, $item, $amount, $date, $start, $end);
        }
    }

    public function chooseBudget(int $id, int $version): void
    {
        // This preference is personal, including for read-only projects.
        $saved = $this->query('INSERT INTO budget_choices(project_id,user_id,version_id)
            SELECT v.project_id,p.user_id,v.id FROM budget_versions v JOIN project_users p ON p.project_id=v.project_id
            WHERE v.project_id=? AND p.user_id=? AND v.id=?
            ON CONFLICT(project_id,user_id) DO UPDATE SET version_id=excluded.version_id', [$id, $this->owner, $version]);
        if (!$saved->rowCount()) {
            throw new DomainException('Ce budget est indisponible.');
        }
    }

    public function saveBudgetVersion(int $id, int $version, string $title, string $start, string $end, ?int $copy = null): int
    {
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > 80) {
            throw new DomainException('Indiquez un nom de budget de 80 caractères maximum.');
        }
        self::checkPeriod($start, $end);
        $this->updateLedger($id, function () use ($id, &$version, $title, $start, $end, $copy) {
            if ($this->query('SELECT 1 FROM budget_versions WHERE project_id=? AND title=? AND id<>?', [$id, $title, $version])->fetchColumn()) {
                throw new DomainException('Un budget porte déjà ce nom.');
            }
            if ($version) {
                $this->currentBudget($id, $version);
                $this->query('UPDATE budget_versions SET title=?, starts_on=?, ends_on=? WHERE project_id=? AND id=?',
                    [$title, $start, $end, $id, $version]);
            } else {
                if ($copy !== null) $this->currentBudget($id, $copy);
                $this->query('INSERT INTO budget_versions(project_id,title,starts_on,ends_on) VALUES (?,?,?,?)',
                    [$id, $title, $start, $end]);
                $version = (int) $this->db->lastInsertId();
                if ($copy !== null) {
                    $this->query('INSERT INTO budget_amounts(project_id,version_id,item_id,planned,starts_on,ends_on,created_on)
                        SELECT project_id,?,item_id,planned,starts_on,ends_on,created_on FROM budget_amounts WHERE project_id=? AND version_id=?',
                        [$version, $id, $copy]);
                }
            }
            $this->chooseBudget($id, $version);
        });
        return $version;
    }

    public function deleteBudgetVersion(int $id, int $version): void
    {
        $this->updateLedger($id, function () use ($id, $version) {
            $this->currentBudget($id, $version);
            $this->query('DELETE FROM budget_versions WHERE project_id=? AND id=?', [$id, $version]);
            if (!$this->budgetVersions($id)) $this->initialBudget($id);
        });
    }

    // Les devis émis sont indicatifs. Seuls les postes affichés nécessitent une conversion.
    public function budgetSections(array $project, array $groups): array
    {
        $sections = $groups ? Budget::groupedSections($project['budget'], $groups)
            : Budget::sections($project['budget'], $project['budget_types']);
        $quoted = [];
        $called = null;
        foreach ($sections as $section) {
            if ($section['family'] !== 'income') continue;
            foreach ($section['rows'] as $row) {
                if ($row['kind'] !== 'income') continue;
                $quoted[$row['id']] = 0;
                if ($row['source'] === 'called') $called = $row['id'];
            }
        }
        if (!$quoted) return $sections;

        $version = $project['version'];
        $period = $version['starts_on'] ? ' AND created_on BETWEEN ? AND ?' : '';
        $dates = $period ? [$version['starts_on'], $version['ends_on']] : [];
        $quotes = $this->query("SELECT income_budget_id, created_on, amount, currency FROM debtor_documents d
            WHERE project_id = ? AND kind = 'quote' AND status = 'accepted' $period
            AND EXISTS (SELECT 1 FROM project_users u WHERE u.project_id = d.project_id AND u.user_id = ?)",
            [$project['id'], ...$dates, $this->owner])->fetchAll();
        $base = $project['base_currency'];
        foreach ($quotes as $quote) {
            $item = $quote['income_budget_id'] ?? $called;
            if (!isset($quoted[$item])) continue;
            $amount = $quote['amount'];
            if ($quote['currency'] !== $base) {
                $rates ??= new Rates($this->db);
                $rate = $rates->quotePair($quote['created_on'], $quote['currency'], $base);
                if (!$rate) {
                    $quoted[$item] = null;
                    continue;
                }
                $amount = Rates::inBase($amount, $rate);
            }
            $quoted[$item] += $amount;
        }
        foreach ($sections as &$section) {
            if ($section['family'] !== 'income') continue;
            foreach ($section['rows'] as &$row) {
                if ($row['kind'] === 'income') $row['quoted'] = $quoted[$row['id']];
            }
            unset($row);
            $amounts = array_column($section['rows'], 'quoted');
            $section['quoted'] = in_array(null, $amounts, true) ? null : array_sum($amounts);
        }
        return $sections;
    }

    // Only the budget view and its overview card use period figures. The ledger remains complete.
    public function budgetReport(array $project): array
    {
        $version = $project['version'];
        $start = $version['starts_on'];
        $end = $version['ends_on'];
        $project['undated'] = [];
        $project['budget_received'] = $project['received'];
        $project['budget_expected'] = $project['expected'];
        if (!$start) return $project;

        $items = $this->budgetItems($project['id'], $start, $end);
        $accounts = array_column($project['items'], null, 'id');
        foreach ($items as &$item) {
            $item += $accounts[$item['id']];
        }
        unset($item);
        $manual = $nets = $opening = [];
        $project['budget_received'] = $project['budget_expected'] = 0;
        foreach ($this->entries($project) as $key => $entry) {
            if ($entry['internal']) continue;
            if (!$entry['date']) {
                $project['undated'][] = $entry['number'];
                continue;
            }
            if ($entry['date'] < $start || $entry['date'] > $end) continue;
            foreach ($entry['postings'] as $line) {
                $d = $line['debit'];
                $c = $line['credit'];
                $amount = $line['amount'];
                $nets[$d] = ($nets[$d] ?? 0) + $amount;
                $nets[$c] = ($nets[$c] ?? 0) - $amount;
                if ($key[0] === 'o') {
                    $opening = $project['opening']['balances'];
                } elseif ($key[0] === 'j') {
                    $manual[] = $line;
                } elseif ($key[0] === 'm' && $d === 'cash' && in_array($c, ['receivables','unapplied'], true)) {
                    $project['budget_received'] += $amount;
                } elseif ($key[0] === 'd') {
                    $project['budget_expected'] += $amount;
                }
            }
        }
        $balances = [
            'cash' => $nets['cash'] ?? 0, 'receivables' => $nets['receivables'] ?? 0, 'prepaid' => $nets['prepaid'] ?? 0,
            'payables' => -($nets['payables'] ?? 0), 'unapplied' => -($nets['unapplied'] ?? 0),
            'received' => $project['budget_received'],
        ];
        [$manualNets, $cashFlows] = Budget::manualBalances($manual);
        foreach ($opening as $key => $balance) $manualNets[$key] = ($manualNets[$key] ?? 0) + $balance;
        [$budget] = Budget::totals($items, 0, $balances, $manualNets, $cashFlows);
        $project['items'] = $items;
        $project['budget'] = $budget;
        $project['planned'] = $budget['expense']['planned'];
        $project['spent'] = $budget['expense']['actual'];
        $project['reserved'] = $budget['expense']['reserved'];
        $project['quoted'] = array_sum(array_column($items, 'quoted'));
        return $project;
    }
}
