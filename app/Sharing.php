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
        $active = $accounting ? 'a.user_id IS NOT NULL'
            : "(s.sharing_state='named' OR (s.sharing_state='account' AND a.user_id IS NOT NULL))";
        $filter = $accounting ? "AND (a.user_id IS NOT NULL
            OR s.id IN (SELECT payer_id FROM movements WHERE project_id=s.project_id AND payer_id IS NOT NULL)
            OR s.id IN (SELECT member_id FROM expense_shares WHERE project_id=s.project_id)
            OR s.id IN (SELECT sender FROM settlements WHERE project_id=s.project_id)
            OR s.id IN (SELECT recipient FROM settlements WHERE project_id=s.project_id)
            OR EXISTS (SELECT 1 FROM manual_entries WHERE project_id=s.project_id AND 'advance'||s.id IN (debit,credit))
            OR EXISTS (SELECT 1 FROM project_account_codes WHERE project_id=s.project_id AND account_key='advance'||s.id))"
            : "AND ($active
            OR s.id IN (SELECT payer_id FROM shared_expenses WHERE project_id=s.project_id AND cancellation<>'cancelled')
            OR s.id IN (SELECT member_id FROM shared_parts t JOIN shared_expenses e ON e.id=t.expense_id
                WHERE t.project_id=s.project_id AND e.cancellation<>'cancelled')
            OR s.id IN (SELECT sender FROM shared_refunds WHERE project_id=s.project_id)
            OR s.id IN (SELECT recipient FROM shared_refunds WHERE project_id=s.project_id))";
        $rows = $this->query("SELECT s.id,s.participant_id,$active AS active,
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
        if (!$me || !$people[$me]['active']) throw new DomainException('Invitation indisponible.');
        $expenses = [];
        $total = 0;
        foreach ($this->query("SELECT id,label,amount,payer_id,paid_on,author_id,cancellation FROM shared_expenses
                WHERE project_id=? AND cancellation<>'cancelled' ORDER BY paid_on DESC,id DESC", [$id]) as $row) {
            $expenses[$row['id']] = $row + ['parts'=>[]];
            $people[$row['payer_id']]['advanced'] += $row['amount'];
            $people[$row['payer_id']]['peers'] += $row['amount'];
            $total += $row['amount'];
        }
        foreach ($this->query('SELECT expense_id,member_id,amount FROM shared_parts WHERE project_id=? ORDER BY member_id', [$id]) as $row) {
            if (!isset($expenses[$row['expense_id']])) continue;
            $expenses[$row['expense_id']]['parts'][$row['member_id']] = $row['amount'];
            $people[$row['member_id']]['part'] += $row['amount'];
            $people[$row['member_id']]['peers'] -= $row['amount'];
        }
        $refunds = $this->query('SELECT id,sender,recipient,paid_on,amount,author_id FROM shared_refunds
            WHERE project_id=? ORDER BY paid_on DESC,id DESC', [$id])->fetchAll();
        $refunds = array_column($refunds, null, 'id');
        foreach ($refunds as $row) {
            $people[$row['sender']]['peers'] += $row['amount'];
            $people[$row['recipient']]['peers'] -= $row['amount'];
        }
        $suggestions = self::suggestions($people);
        $manage = !$group['archived'] && in_array($group['role'], ['admin','owner'], true);
        $roster = $manage ? $this->query("SELECT s.id,s.sharing_state,a.role,
            COALESCE(NULLIF(p.name,''),substr(u.email,1,instr(u.email,'@')-1),s.name) AS name
            FROM share_members s LEFT JOIN project_members a ON a.project_id=s.project_id AND a.user_id=s.user_id
            LEFT JOIN users u ON u.id=s.user_id LEFT JOIN profiles p ON p.user_id=s.user_id
            WHERE s.project_id=? AND s.id<>? AND (s.sharing_state IN ('named','removed')
                OR a.role IN ('admin','entry','viewer','sharing')) ORDER BY name COLLATE NOCASE", [$id,$me])->fetchAll() : [];
        $roster = array_column($roster, null, 'id');
        return $group + compact('people','me','expenses','total','refunds','suggestions','manage','roster');
    }

    public function changeShareMember(int $id, int $member, bool $active, string $name = ''): void
    {
        $this->writeGroup($id, function ($group) use ($id,$member,$active,$name) {
            if (!$group['manage']) throw new DomainException('Administration du projet requise.');
            if (!$member && $active) {
                $name = trim($name);
                if ($name === '' || mb_strlen($name) > 100) throw new DomainException('Indiquez un nom de 100 caractères maximum.');
                foreach ([...$group['people'], ...$group['roster']] as $person) {
                    if (self::fold($person['name']) === self::fold($name)) {
                        throw new DomainException('Ce nom existe déjà. Vérifiez la liste ou précisez le nom.');
                    }
                }
                if (!$this->query("INSERT INTO share_members(project_id,name,sharing_state) VALUES(?,?,'named')
                        ON CONFLICT(project_id,name) DO NOTHING", [$id,$name])->rowCount()) {
                    throw new DomainException('Ce nom est déjà utilisé. Précisez le nom.');
                }
                return;
            }
            $row = $group['roster'][$member] ?? throw new DomainException('Personne indisponible.');
            $current = $row['sharing_state'];
            if (in_array($current, ['named','account'], true) === $active) {
                throw new DomainException('La liste a changé. Rechargez la page.');
            }
            if ($row['role'] === 'sharing' && !$active) {
                // L’invitation ne donne aucun autre accès. Conserver la personne et ses soldes.
                $this->query("DELETE FROM project_access WHERE project_id=? AND role='sharing'
                    AND user_id=(SELECT user_id FROM share_members WHERE project_id=? AND id=?)", [$id,$id,$member]);
                return;
            }
            $state = $row['role'] ? ($active ? 'account' : 'excluded') : ($active ? 'named' : 'removed');
            $this->query('UPDATE share_members SET sharing_state=? WHERE project_id=? AND id=?', [$state,$id,$member]);
        });
    }

    private function writeGroup(int $id, Closure $write): void
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $group = $this->groupData($id);
            if ($group['archived']) throw new DomainException('Projet archivé.');
            $write($group);
            $this->db->exec('COMMIT');
        } catch (Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    private function updateGroup(int $id, string $key, string $date, string $amount, Closure $write): void
    {
        self::checkRequest($key);
        Rates::checkDay($date);
        $value = self::cents($amount);
        $this->writeGroup($id, function ($group) use ($key,$value,$write) {
            if (!$this->query('SELECT 1 FROM shared_expenses WHERE request_id=?
                UNION ALL SELECT 1 FROM shared_refunds WHERE request_id=?', [$key,$key])->fetchColumn()) {
                $write($group, $value);
            }
        });
    }

    public function addSharedExpense(int $id, string $label, string $amount, string $date, array $shares, string $key,
        int $payer = 0, int $edit = 0): void
    {
        $label = trim($label);
        self::checkLabel($label);
        $this->updateGroup($id, $key, $date, $amount, function ($group, $value) use ($id,$label,$date,$shares,$key,$payer,$edit) {
            $old = $group['expenses'][$edit] ?? null;
            if ($edit && ($old['author_id'] ?? null) !== $group['me']) {
                throw new DomainException('Vous ne pouvez modifier que vos propres dépenses.');
            }
            $payer = $payer ?: ($old['payer_id'] ?? $group['me']);
            if ((!$group['manage'] && $payer !== ($old['payer_id'] ?? $group['me']))
                || (empty($group['people'][$payer]['active']) && $payer !== ($old['payer_id'] ?? null))) {
                throw new DomainException('Vous ne pouvez ajouter que vos propres dépenses.');
            }
            $members = [];
            foreach ($shares as $member) {
                if ((!is_int($member) && !is_string($member)) || isset($members[$member])
                    || (empty($group['people'][$member]['active']) && !isset($old['parts'][$member]))) {
                    throw new DomainException('Vérifiez les personnes invitées.');
                }
                $members[$member] = (int) $member;
            }
            if (!$members) throw new DomainException('Sélectionnez au moins une personne.');
            if ($edit) {
                $expense = $edit;
                $this->query('UPDATE shared_expenses SET payer_id=?,label=?,amount=?,paid_on=? WHERE project_id=? AND id=?',
                    [$payer,$label,$value,$date,$id,$expense]);
                $this->query('DELETE FROM shared_parts WHERE project_id=? AND expense_id=?', [$id,$expense]);
            } else {
                $this->query('INSERT INTO shared_expenses(project_id,payer_id,label,amount,paid_on,request_id,author_id)
                    VALUES(?,?,?,?,?,?,?)', [$id,$payer,$label,$value,$date,$key,$group['me']]);
                $expense = (int) $this->db->lastInsertId();
            }
            foreach (self::equalParts($value, $members) as $member => $part) {
                $this->query('INSERT INTO shared_parts(project_id,expense_id,member_id,amount) VALUES(?,?,?,?)',
                    [$id,$expense,$member,$part]);
            }
        });
    }

    public function cancelSharedExpense(int $id, int $expense): void
    {
        $this->writeGroup($id, function ($group) use ($id, $expense) {
            $row = $group['expenses'][$expense] ?? null;
            if (!$row || $row['author_id'] !== $group['me']) {
                throw new DomainException('Vous ne pouvez annuler que vos propres dépenses.');
            }
            if ($row['cancellation'] !== 'allowed') {
                throw new DomainException('Annulation impossible. Un remboursement a déjà été enregistré.');
            }
            $this->query("UPDATE shared_expenses SET cancellation='cancelled' WHERE project_id=? AND id=?", [$id,$expense]);
        });
    }

    public function refundShare(int $id, int $sender, int $recipient, string $amount, string $date, string $key, int $edit = 0): void
    {
        $this->updateGroup($id, $key, $date, $amount, function ($group, $value) use ($id,$sender,$recipient,$date,$key,$edit) {
            if (!$group['manage']) throw new DomainException('Administration du projet requise.');
            $old = $group['refunds'][$edit] ?? null;
            if ($edit && (!$old || $old['author_id'] !== $group['me'] || $old['sender'] !== $sender || $old['recipient'] !== $recipient)) {
                throw new DomainException('Ce remboursement ne peut pas être modifié.');
            }
            $room = min(-($group['people'][$sender]['peers'] ?? 0), $group['people'][$recipient]['peers'] ?? 0) + ($old['amount'] ?? 0);
            if ($value > $room) throw new DomainException('Le remboursement dépasse le solde à régler.');
            if ($edit) {
                $this->query('UPDATE shared_refunds SET amount=?,paid_on=? WHERE project_id=? AND id=?', [$value,$date,$id,$edit]);
            } else {
                $this->query('INSERT INTO shared_refunds(project_id,sender,recipient,amount,paid_on,request_id,author_id)
                    VALUES(?,?,?,?,?,?,?)', [$id,$sender,$recipient,$value,$date,$key,$group['me']]);
                ProjectSchema::protectExpenses($this->db, $id, (int) $this->db->lastInsertId());
            }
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
