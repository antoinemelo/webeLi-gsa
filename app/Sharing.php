<?php
declare(strict_types=1);

trait Sharing
{
    public function addMember(int $id, int $person, string $name): void
    {
        $this->updateLedger($id, function () use ($id, $person, $name) {
            $name = $person ? $this->query('SELECT name FROM participants WHERE project_id = ? AND id = ? AND archived = 0',
                [$id, $person])->fetchColumn() : trim($name);
            if (!$name || mb_strlen($name) > 100) {
                throw new DomainException('Choisissez une fiche ou indiquez un nom.');
            }
            if (!$this->query('INSERT INTO share_members(project_id, name, participant_id) VALUES (?, ?, ?)
                ON CONFLICT DO NOTHING', [$id, $name, $person ?: null])->rowCount()) {
                throw new DomainException('Cette personne figure déjà dans le partage.');
            }
        });
    }

    private function splitExpense(int $id, int $doc, int $amount, int $payer, array $shares): void
    {
        $people = $this->query('SELECT id FROM share_members WHERE project_id = ?', [$id])->fetchAll(PDO::FETCH_COLUMN);
        $members = array_values(array_unique(array_map('intval', $shares)));
        sort($members, SORT_NUMERIC);
        if (($payer && !in_array($payer, $people, true)) || ($members && !$payer) || array_diff($members, $people)) {
            throw new DomainException('Choisissez une personne qui a avancé les frais et vérifiez la répartition.');
        }
        $this->query('UPDATE movements SET payer_id = ? WHERE project_id = ? AND id = ?', [$payer ?: null, $id, $doc]);
        $this->query('DELETE FROM expense_shares WHERE project_id = ? AND movement_id = ?', [$id, $doc]);
        // Stable order distributes indivisible cents exactly once.
        $count = count($members);
        foreach ($members as $index => $member) {
            $part = intdiv($amount, $count) + (int) ($index < $amount % $count);
            $this->query('INSERT INTO expense_shares(project_id, movement_id, member_id, amount) VALUES (?, ?, ?, ?)',
                [$id, $doc, $member, $part]);
        }
    }

    // Keep project advances separate from debts between people.
    private function sharing(int $id, int $exclude = 0): array
    {
        $rows = $this->query('SELECT s.id, s.participant_id, COALESCE(c.name, s.name) AS name
            FROM share_members s LEFT JOIN participants c ON c.id = s.participant_id
            WHERE s.project_id = ? ORDER BY s.id', [$id])->fetchAll();
        $people = [];
        foreach ($rows as $row) {
            $people[$row['id']] = $row + ['advanced' => 0, 'part' => 0, 'project' => 0, 'peers' => 0];
        }
        $adjustment = 0;
        $expenses = $this->query('SELECT m.id, m.payer_id, m.base_amount, EXISTS(
            SELECT 1 FROM expense_shares WHERE movement_id = m.id) AS shared
            FROM movements m WHERE m.project_id = ? AND payer_id IS NOT NULL', [$id]);
        foreach ($expenses as $m) {
            $adjustment += $m['base_amount'];
            $people[$m['payer_id']]['advanced'] += $m['base_amount'];
            $people[$m['payer_id']][$m['shared'] ? 'peers' : 'project'] += $m['base_amount'];
        }
        $parts = [];
        foreach ($this->query('SELECT * FROM expense_shares WHERE project_id = ? ORDER BY member_id', [$id]) as $row) {
            $people[$row['member_id']]['part'] += $row['amount'];
            $people[$row['member_id']]['peers'] -= $row['amount'];
            $parts[$row['movement_id']][$row['member_id']] = $row['amount'];
        }
        $settlements = $this->query('SELECT * FROM settlements WHERE project_id = ? AND id <> ? ORDER BY id DESC',
            [$id, $exclude])->fetchAll();
        foreach ($settlements as $row) {
            $from = $row['sender'];
            $to = $row['recipient'];
            $bucket = $from && $to ? 'peers' : 'project';
            if ($from) {
                $people[$from][$bucket] += $row['amount'];
            } else {
                $adjustment -= $row['amount'];
            }
            if ($to) {
                $people[$to][$bucket] -= $row['amount'];
            } else {
                $adjustment += $row['amount'];
            }
        }
        $suggestions = $credit = $debit = [];
        foreach ($people as $member => $row) {
            if ($row['project']) {
                $suggestions[] = $row['project'] > 0 ? [0, $member, $row['project']] : [$member, 0, -$row['project']];
            }
            if ($row['peers'] > 0) {
                $credit[$member] = $row['peers'];
            } elseif ($row['peers'] < 0) {
                $debit[$member] = -$row['peers'];
            }
        }
        arsort($credit);
        arsort($debit);
        foreach ($debit as $sender => $amount) {
            while ($amount > 0) {
                $to = array_key_first($credit);
                $value = min($credit[$to], $amount);
                $suggestions[] = [$sender, $to, $value];
                $amount -= $value;
                $credit[$to] -= $value;
                if (!$credit[$to]) {
                    unset($credit[$to]);
                }
            }
        }
        return ['people' => $people, 'cash_adjustment' => $adjustment, 'suggestions' => $suggestions,
            'settlements' => array_column($settlements, null, 'id'), 'parts' => $parts];
    }

    public function settle(int $id, int $sender, int $recipient, string $amount, string $date, string $key, int $edit = 0,
        ?string $label = null): void
    {
        self::checkRequest($key);
        Rates::checkDay($date);
        $value = self::cents($amount);
        $this->updateLedger($id, function () use ($id, $sender, $recipient, $value, $date, $key, $edit, $label) {
            if (!$edit && $this->query('SELECT 1 FROM settlements WHERE request_id = ?', [$key])->fetchColumn()) {
                return;
            }
            $members = $this->sharing($id, $edit)['people'];
            $room = match (true) {
                !$sender => $members[$recipient]['project'] ?? 0,
                !$recipient => -($members[$sender]['project'] ?? 0),
                default => min(-($members[$sender]['peers'] ?? 0), $members[$recipient]['peers'] ?? 0),
            };
            if ($value > $room) {
                throw new DomainException('Le remboursement dépasse le solde à régler.');
            }
            if ($edit) {
                $prior = $this->query('SELECT * FROM settlements WHERE project_id = ? AND id = ?', [$id, $edit])->fetch();
                if (!$prior) throw new DomainException('Remboursement inconnu.');
                if (!$this->query('UPDATE settlements SET amount = ?, paid_on = ?, label = ? WHERE project_id = ? AND id = ?
                    AND sender IS ? AND recipient IS ?', [$value, $date, self::documentLabel($label ?? $prior['label']), $id, $edit, $sender ?: null, $recipient ?: null])->rowCount()) {
                    throw new DomainException('Remboursement inconnu.');
                }
            } else {
                $this->query('INSERT INTO settlements(project_id, sender, recipient, amount, paid_on, request_id)
                    VALUES (?, ?, ?, ?, ?, ?)', [$id, $sender ?: null, $recipient ?: null, $value, $date, $key]);
            }
        });
    }
}
