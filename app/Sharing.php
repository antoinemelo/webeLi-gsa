<?php
declare(strict_types=1);

trait Sharing
{
    private function sharePeople(int $id, bool $accounting): array
    {
        // Les anciennes fiches manuelles restent lisibles dans la comptabilité.
        // Le partage privé ne consulte que les invités et son propre historique.
        $name = $accounting ? 'c.name,' : '';
        $legacy = $accounting ? 'LEFT JOIN participants c ON c.id=s.participant_id' : '';
        $access = $accounting ? 'project_users' : 'project_members';
        $filter = $accounting ? "AND (a.user_id IS NOT NULL
            OR s.id IN (SELECT payer_id FROM movements WHERE project_id=s.project_id AND payer_id IS NOT NULL)
            OR s.id IN (SELECT member_id FROM expense_shares WHERE project_id=s.project_id)
            OR s.id IN (SELECT sender FROM settlements WHERE project_id=s.project_id)
            OR s.id IN (SELECT recipient FROM settlements WHERE project_id=s.project_id)
            OR EXISTS (SELECT 1 FROM manual_entries WHERE project_id=s.project_id AND 'advance'||s.id IN (debit,credit))
            OR EXISTS (SELECT 1 FROM project_account_codes WHERE project_id=s.project_id AND account_key='advance'||s.id))"
            : 'AND (a.user_id IS NOT NULL
            OR s.id IN (SELECT payer_id FROM shared_expenses WHERE project_id=s.project_id)
            OR s.id IN (SELECT member_id FROM shared_parts WHERE project_id=s.project_id)
            OR s.id IN (SELECT sender FROM shared_refunds WHERE project_id=s.project_id)
            OR s.id IN (SELECT recipient FROM shared_refunds WHERE project_id=s.project_id))';
        $rows = $this->query("SELECT s.id,s.participant_id,a.user_id IS NOT NULL AS active,
            s.user_id = ? AS me, COALESCE($name NULLIF(p.name,''),substr(u.email,1,instr(u.email,'@')-1),s.name) AS name
            FROM share_members s $legacy LEFT JOIN users u ON u.id=s.user_id
            LEFT JOIN profiles p ON p.user_id=s.user_id
            LEFT JOIN $access a ON a.project_id=s.project_id AND a.user_id=s.user_id
            WHERE s.project_id=? $filter ORDER BY s.id", [$this->owner,$id])->fetchAll();
        $counts = array_count_values(array_column($rows, 'name'));
        $people = [];
        foreach ($rows as $row) {
            if ($counts[$row['name']] > 1) $row['name'] .= ' · ' . $row['id'];
            $people[$row['id']] = $row + ['advanced'=>0, 'part'=>0, 'project'=>0, 'peers'=>0];
        }
        return $people;
    }

    private static function equalParts(int $amount, array $members): array
    {
        sort($members, SORT_NUMERIC);
        $count = count($members);
        $parts = [];
        foreach ($members as $index => $member) {
            $parts[$member] = intdiv($amount, $count) + (int) ($index < $amount % $count);
        }
        return $parts;
    }

    public function expenseGroup(int $id): array
    {
        // Lire les dépenses et leurs parts dans un même instantané.
        $this->db->beginTransaction();
        try {
            $group = $this->groupData($id);
            $this->db->commit();
            return $group;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    private function groupData(int $id): array
    {
        $group = $this->query('SELECT p.id,p.name,p.base_currency,p.archived,a.role FROM projects p
            JOIN project_members a ON a.project_id=p.id WHERE p.id=? AND a.user_id=?', [$id,$this->owner])->fetch();
        if (!$group) throw new DomainException('Partage indisponible.');
        $people = $this->sharePeople($id, false);
        $me = array_search(1, array_column($people, 'me', 'id'), true);
        if (!$me) throw new DomainException('Invitation indisponible.');
        $expenses = [];
        $total = 0;
        foreach ($this->query('SELECT id,label,amount,payer_id,paid_on FROM shared_expenses
                WHERE project_id=? ORDER BY paid_on DESC,id DESC', [$id]) as $row) {
            $expenses[$row['id']] = $row + ['parts'=>[]];
            $people[$row['payer_id']]['advanced'] += $row['amount'];
            $people[$row['payer_id']]['peers'] += $row['amount'];
            $total += $row['amount'];
        }
        foreach ($this->query('SELECT expense_id,member_id,amount FROM shared_parts WHERE project_id=? ORDER BY member_id', [$id]) as $row) {
            $expenses[$row['expense_id']]['parts'][$row['member_id']] = $row['amount'];
            $people[$row['member_id']]['part'] += $row['amount'];
            $people[$row['member_id']]['peers'] -= $row['amount'];
        }
        $refunds = $this->query('SELECT sender,recipient,paid_on,amount FROM shared_refunds
            WHERE project_id=? ORDER BY paid_on DESC,id DESC', [$id])->fetchAll();
        foreach ($refunds as $row) {
            $people[$row['sender']]['peers'] += $row['amount'];
            $people[$row['recipient']]['peers'] -= $row['amount'];
        }
        $suggestions = self::suggestions($people);
        $manage = !$group['archived'] && in_array($group['role'], ['admin','owner'], true);
        return $group + compact('people','me','expenses','total','refunds','suggestions','manage');
    }

    private function updateGroup(int $id, string $key, string $date, string $amount, Closure $write): void
    {
        self::checkRequest($key);
        Rates::checkDay($date);
        $value = self::cents($amount);
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $group = $this->groupData($id);
            if ($group['archived']) throw new DomainException('Projet archivé.');
            if (!$this->query('SELECT 1 FROM shared_expenses WHERE request_id=?
                UNION ALL SELECT 1 FROM shared_refunds WHERE request_id=?', [$key,$key])->fetchColumn()) {
                $write($group, $value);
            }
            $this->db->exec('COMMIT');
        } catch (Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    public function addSharedExpense(int $id, string $label, string $amount, string $date, array $shares, string $key,
        int $payer = 0): void
    {
        $label = trim($label);
        self::checkLabel($label);
        $this->updateGroup($id, $key, $date, $amount, function ($group, $value) use ($id,$label,$date,$shares,$key,$payer) {
            $payer = $payer ?: $group['me'];
            if ((!$group['manage'] && $payer !== $group['me']) || empty($group['people'][$payer]['active'])) {
                throw new DomainException('Vous ne pouvez ajouter que vos propres dépenses.');
            }
            $members = [];
            foreach ($shares as $member) {
                if ((!is_int($member) && !is_string($member)) || empty($group['people'][$member]['active']) || isset($members[$member])) {
                    throw new DomainException('Vérifiez les personnes invitées.');
                }
                $members[$member] = (int) $member;
            }
            if (!$members) throw new DomainException('Sélectionnez au moins une personne.');
            $this->query('INSERT INTO shared_expenses(project_id,payer_id,label,amount,paid_on,request_id) VALUES(?,?,?,?,?,?)',
                [$id,$payer,$label,$value,$date,$key]);
            $expense = (int) $this->db->lastInsertId();
            foreach (self::equalParts($value, $members) as $member => $part) {
                $this->query('INSERT INTO shared_parts(project_id,expense_id,member_id,amount) VALUES(?,?,?,?)',
                    [$id,$expense,$member,$part]);
            }
        });
    }

    public function refundShare(int $id, int $sender, int $recipient, string $amount, string $date, string $key): void
    {
        $this->updateGroup($id, $key, $date, $amount, function ($group, $value) use ($id,$sender,$recipient,$date,$key) {
            if (!$group['manage']) throw new DomainException('Administration du projet requise.');
            $room = min(-($group['people'][$sender]['peers'] ?? 0), $group['people'][$recipient]['peers'] ?? 0);
            if ($value > $room) throw new DomainException('Le remboursement dépasse le solde à régler.');
            $this->query('INSERT INTO shared_refunds(project_id,sender,recipient,amount,paid_on,request_id) VALUES(?,?,?,?,?,?)',
                [$id,$sender,$recipient,$value,$date,$key]);
        });
    }

    private function splitExpense(int $id, int $doc, int $amount, int $payer, array $shares): void
    {
        $people = $this->query('SELECT s.id FROM share_members s JOIN project_users a
            ON a.project_id=s.project_id AND a.user_id=s.user_id WHERE s.project_id=?', [$id])->fetchAll(PDO::FETCH_COLUMN);
        $prior = $this->query('SELECT payer_id FROM movements WHERE project_id=? AND id=?', [$id,$doc])->fetchColumn();
        $previousShares = $this->query('SELECT member_id FROM expense_shares WHERE project_id=? AND movement_id=?',
            [$id,$doc])->fetchAll(PDO::FETCH_COLUMN);
        $members = array_values(array_unique(array_map('intval', $shares)));
        if (($payer && $payer !== $prior && !in_array($payer, $people, true)) || ($members && !$payer) || array_diff($members, $people, $previousShares)) {
            throw new DomainException('Choisissez une personne qui a avancé les frais et vérifiez la répartition.');
        }
        $this->query('UPDATE movements SET payer_id = ? WHERE project_id = ? AND id = ?', [$payer ?: null, $id, $doc]);
        $this->query('DELETE FROM expense_shares WHERE project_id = ? AND movement_id = ?', [$id, $doc]);
        foreach (self::equalParts($amount, $members) as $member => $part) {
            $this->query('INSERT INTO expense_shares(project_id, movement_id, member_id, amount) VALUES (?, ?, ?, ?)',
                [$id, $doc, $member, $part]);
        }
    }

    // Keep project advances separate from debts between people.
    private function sharing(int $id, int $exclude = 0): array
    {
        $people = $this->sharePeople($id, true);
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
        return ['people' => $people, 'cash_adjustment' => $adjustment, 'suggestions' => self::suggestions($people),
            'settlements' => array_column($settlements, null, 'id'), 'parts' => $parts];
    }

    private static function suggestions(array $people): array
    {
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
                if ($to === null) throw new DomainException('Les parts ne correspondent pas aux dépenses.');
                $value = min($credit[$to], $amount);
                $suggestions[] = [$sender, $to, $value];
                $amount -= $value;
                $credit[$to] -= $value;
                if (!$credit[$to]) {
                    unset($credit[$to]);
                }
            }
        }
        return $suggestions;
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
