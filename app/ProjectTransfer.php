<?php
declare(strict_types=1);

// Archives MSA v6, v7 (numéros réservés) ou v8 (coordonnées et compteurs), avec lecture des versions 1 à 5.
// Les tables, les colonnes et l’ordre d’insertion sont exclusivement définis ici.
trait ProjectTransfer
{
    private const ARCHIVE_TABLES = [
        'project_budget_types' => 'number,name,family,negative,prefix',
        'budget' => 'id,name,created_on,kind,type_number,source',
        'budget_versions' => 'id,title,starts_on,ends_on',
        'budget_amounts' => 'id,version_id,item_id,planned,starts_on,ends_on,created_on',
        'participants' => 'id,name,email,fee_override,archived,public_info,notes',
        'providers' => 'id,name,budget_id,archived,public_info,notes',
        'share_members' => 'id,name,participant_id',
        'debtor_documents' => 'id,participant_id,kind,amount,label,due_on,created_on,status,currency,income_budget_id',
        'quotes' => 'id,budget_id,provider_id,amount,label,status,created_on,currency,base_amount,rate_numerator,rate_denominator,published_on,received_on',
        'invoices' => 'id,provider_id,amount,label,due_on,budget_id,created_on',
        'movements' => 'id,participant_id,budget_id,label,paid_on,amount,currency,base_amount,rate_numerator,rate_denominator,published_on,provider_id,deposit,unassigned,claim_id,invoice_id,payer_id,reversal,income_budget_id',
        'expense_shares' => 'movement_id,member_id,amount',
        'settlements' => 'id,sender,recipient,amount,paid_on,label',
        'manual_entries' => 'id,paid_on,debit,credit,label,amount',
        'project_openings' => 'id,paid_on',
        'opening_balances' => 'account_key,balance',
        'project_account_codes' => 'account_key,code',
        'project_charts' => 'group_text',
        'report_layouts' => 'report,group_text,first_title,second_title',
        'received_attachments' => 'quote_id,invoice_id,mime,content',
        'journal_numbers' => 'entry_key,number',
        'shared_expenses' => 'id,payer_id,label,amount,paid_on',
        'shared_parts' => 'expense_id,member_id,amount',
        'shared_refunds' => 'id,sender,recipient,amount,paid_on',
        'shared_exchange' => 'expense_id,currency,original_amount,rate_numerator,rate_denominator,published_on,rate_valid_on',
    ];
    private const EXTRA_COLUMNS = ['share_members'=>',sharing_state', 'shared_expenses'=>',author_id',
        'shared_refunds'=>',author_id', 'movements'=>',rate_valid_on', 'quotes'=>',rate_valid_on'];
    private const INVOICE_COLUMNS = ',currency,received_on,base_amount,rate_numerator,rate_denominator,published_on,rate_valid_on';
    private const PAYMENT_COLUMNS = ',discount_amount,discount_item,exchange_difference';
    private const COUNT_COLUMNS = ['debtor_documents'=>',print_count,email_count','quotes'=>',print_count','invoices'=>',print_count'];
    private const ARCHIVE_REFS = [
        'author_id' => 'share_members', 'discount_item' => 'budget',
        'version_id' => 'budget_versions', 'item_id' => 'budget', 'budget_id' => 'budget', 'income_budget_id' => 'budget',
        'participant_id' => 'participants', 'provider_id' => 'providers', 'claim_id' => 'debtor_documents',
        'invoice_id' => 'invoices', 'quote_id' => 'quotes', 'movement_id' => 'movements', 'expense_id' => 'shared_expenses',
        'member_id' => 'share_members', 'payer_id' => 'share_members', 'sender' => 'share_members', 'recipient' => 'share_members',
    ];
    private const ARCHIVE_ENTRIES = ['m'=>'movements', 'd'=>'debtor_documents', 'f'=>'invoices', 's'=>'settlements', 'j'=>'manual_entries', 'o'=>'project_openings'];
    private const ARCHIVE_FIELDS = ['name','fee','base_currency','currencies','debtors','creditors','icon','fiscal_start','fiscal_end'];

    public function exportProject(int $id, $stream): void
    {
        $hash = hash_init('sha256');
        $write = static function (mixed $record) use ($stream, $hash): void {
            $line = json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
            if (strlen($line) > 1048576 || fwrite($stream, $line) !== strlen($line)) {
                throw new DomainException('Export incomplet. Vérifiez l’espace disponible.');
            }
            hash_update($hash, $line);
        };
        $this->db->beginTransaction();
        try {
            $project = $this->settings($id, true);
            if ($project['role'] !== 'owner') throw new DomainException('Export réservé au propriétaire du projet.');
            $data = array_intersect_key($project, array_flip(self::ARCHIVE_FIELDS));
            $reserved = $this->query("SELECT 1 FROM journal_numbers WHERE project_id=? AND entry_key LIKE 'x%' LIMIT 1", [$id])->fetchColumn();
            $version = $reserved ? 7 : 6;
            $billing = array_intersect_key($project, self::BILLING_FIELDS);
            if (array_diff($billing, ['']) || $this->query("SELECT 1 WHERE
                EXISTS(SELECT 1 FROM debtor_documents WHERE project_id=? AND (print_count>0 OR email_count>0))
                OR EXISTS(SELECT 1 FROM invoices WHERE project_id=? AND print_count>0)
                OR EXISTS(SELECT 1 FROM quotes WHERE project_id=? AND print_count>0)", [$id,$id,$id])->fetchColumn()) {
                $data += $billing;
                $version = 8;
            }
            $write(['format'=>'MSA', 'version'=>$version, 'project'=>$data, 'budget'=>$this->currentBudget($id)['id']]);
            foreach (self::ARCHIVE_TABLES as $table => $columns) {
                $columns .= self::EXTRA_COLUMNS[$table] ?? '';
                if ($table === 'shared_expenses') $columns .= ',cancellation';
                if ($table === 'invoices') $columns .= self::INVOICE_COLUMNS;
                if ($table === 'movements') $columns .= self::PAYMENT_COLUMNS;
                if ($version >= 8) $columns .= self::COUNT_COLUMNS[$table] ?? '';
                $write($table);
                if ($table === 'share_members') {
                    // Ne conserver qu'un nom lisible. Aucun identifiant de connexion ne voyage.
                    $rows = $this->query("SELECT s.id,COALESCE(NULLIF(p.name,''),substr(u.email,1,instr(u.email,'@')-1),s.name) AS name,
                        s.participant_id, s.sharing_state FROM share_members s LEFT JOIN users u ON u.id=s.user_id
                        LEFT JOIN profiles p ON p.user_id=s.user_id WHERE s.project_id=? ORDER BY s.id", [$id]);
                    $used = [];
                } elseif ($table === 'received_attachments') {
                    $rows = $this->query("SELECT $columns FROM received_attachments WHERE
                        quote_id IN (SELECT id FROM quotes WHERE project_id=?) OR
                        invoice_id IN (SELECT id FROM invoices WHERE project_id=?) ORDER BY rowid", [$id, $id]);
                } else {
                    $rows = $this->query("SELECT $columns FROM $table WHERE project_id=? ORDER BY rowid", [$id]);
                }
                foreach ($rows as $row) {
                    if ($table === 'share_members') {
                        while (isset($used[strtolower($row['name'])])) $row['name'] .= ' · ' . $row['id'];
                        $used[strtolower($row['name'])] = true;
                    }
                    if ($table === 'received_attachments') $row['content'] = base64_encode($row['content']);
                    $write($row);
                }
                $write(null);
            }
            $digest = hash_final($hash) . "\n";
            if (fwrite($stream, $digest) !== strlen($digest)) throw new DomainException('Export incomplet.');
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    private static function checkArchive(bool $valid): void
    {
        if (!$valid) throw new DomainException('Fichier de projet incomplet ou incohérent. Aucun projet importé.');
    }

    private static function archiveAccount(string $key, array $ids): string
    {
        if (ctype_digit($key)) {
            self::checkArchive(isset($ids['budget'][$key]));
            return (string) $ids['budget'][$key];
        }
        if (preg_match('/^advance([1-9][0-9]*)$/D', $key, $match)) {
            self::checkArchive(isset($ids['share_members'][$match[1]]));
            return 'advance' . $ids['share_members'][$match[1]];
        }
        return $key;
    }

    private function restoreRow(int $project, string $table, array $row, array $types, array &$ids, int $version): void
    {
        foreach ($row as $field => $value) {
            if ($value === null) continue;
            self::checkArchive($types[$field] === 'INTEGER' ? is_int($value) : is_string($value) && !str_contains($value, "\0"));
            if (isset(self::ARCHIVE_REFS[$field])) {
                $ref = self::ARCHIVE_REFS[$field];
                self::checkArchive(isset($ids[$ref][$value]));
                $row[$field] = $ids[$ref][$value];
            } elseif (in_array($field, ['debit','credit','account_key'], true)) {
                $row[$field] = self::archiveAccount($value, $ids);
            } elseif (str_ends_with($field, '_on')) {
                self::checkPeriod($value, $value);
            } elseif (in_array($field, ['amount','fee_override','planned','base_amount','rate_numerator','rate_denominator','print_count','email_count'], true)) {
                self::checkArchive($value >= 0 && $value <= 99999999999);
            }
        }
        $oldId = $row['id'] ?? null;
        if (array_key_exists('id', $row)) {
            self::checkArchive($oldId > 0 && !isset($ids[$table][$oldId]));
            unset($row['id']);
        }
        if ($table === 'movements') {
            self::checkArchive((!$row['claim_id'] || ($row['participant_id'] && !$row['unassigned']))
                && (!$row['invoice_id'] || ($row['provider_id'] && !$row['unassigned']))
                && (!$row['payer_id'] || $row['budget_id']));
        }
        if ($table === 'journal_numbers' && $version >= 7 && str_starts_with($row['entry_key'], 'x')) {
            self::checkArchive($row['entry_key'] === 'x' . $row['number']);
        } elseif ($table === 'journal_numbers') {
            self::checkArchive((bool) preg_match('/^([mdfsjo])([1-9][0-9]*)$/D', $row['entry_key'], $match));
            $newId = $ids[self::ARCHIVE_ENTRIES[$match[1]]][$match[2]] ?? null;
            self::checkArchive($newId !== null);
            $row['entry_key'] = $match[1] . $newId;
        }
        if ($table === 'received_attachments') {
            $data = base64_decode($row['content'], true);
            self::checkArchive($data !== false && strlen($data) <= Attachment::LIMIT && isset(Attachment::EXTENSIONS[$row['mime']])
                && (new finfo(FILEINFO_MIME_TYPE))->buffer($data) === $row['mime']);
            $row['content'] = $data;
        } else {
            $row['project_id'] = $project;
        }
        if (isset($types['actor'])) $row['actor'] = $this->owner;
        if (isset($types['request_id'])) $row['request_id'] = bin2hex(random_bytes(16));
        $columns = implode(',', array_keys($row));
        $values = implode(',', array_fill(0, count($row), '?'));
        if (in_array($table, ['invoices','debtor_documents'], true)) {
            $column = $table === 'invoices' ? 'invoice_id' : 'claim_id';
            $columns .= ',id';
            $values .= ",(SELECT $column FROM next_document_ids)";
        }
        $statement = $this->db->prepare("INSERT INTO $table ($columns) VALUES ($values)");
        $i = 0;
        foreach ($row as $field => $value) {
            $type = match (true) {
                $value === null => PDO::PARAM_NULL, $field === 'content' => PDO::PARAM_LOB,
                is_int($value) => PDO::PARAM_INT, default => PDO::PARAM_STR,
            };
            $statement->bindValue(++$i, $value, $type);
        }
        $statement->execute();
        if ($oldId) $ids[$table][$oldId] = (int) $this->db->lastInsertId();
    }

    public function restoreProject($stream, string $name = ''): int
    {
        if (!$this->query('SELECT site_admin FROM users WHERE id=?', [$this->owner])->fetchColumn()) {
            throw new DomainException('Import réservé à l’administration du site.');
        }
        $hash = hash_init('sha256');
        $read = static function () use ($stream, $hash): mixed {
            $line = fgets($stream, 1048577);
            self::checkArchive($line !== false && str_ends_with($line, "\n"));
            hash_update($hash, $line);
            return json_decode($line, true, 8, JSON_THROW_ON_ERROR);
        };
        $this->db->beginTransaction();
        try {
            $header = $read();
            $data = $header['project'] ?? null;
            $fields = self::ARCHIVE_FIELDS;
            if (($header['version'] ?? 0) === 8) $fields = [...$fields, ...array_keys(self::BILLING_FIELDS)];
            self::checkArchive(($header['format'] ?? '') === 'MSA' && in_array($header['version'] ?? 0, [1,2,3,4,5,6,7,8], true)
                && is_int($header['budget'] ?? null) && is_array($data) && count($data) === count($fields)
                && !array_diff($fields, array_keys($data))
                && is_int($data['fee']) && $data['fee'] >= 0 && $data['fee'] <= 9999999999
                && is_array($data['currencies']) && array_is_list($data['currencies'])
                && ($data['currencies'][0] ?? null) === $data['base_currency']);
            foreach (array_diff($fields, ['fee','currencies']) as $field) {
                self::checkArchive(is_string($data[$field]) && !str_contains($data[$field], "\0"));
            }
            $id = $this->createProject(trim($name) === '' ? $data['name'] : $name, units($data['fee'], true),
                $data['base_currency'], $data['currencies'], $data['debtors'], $data['creditors'], $data['icon'],
                $data['fiscal_start'], $data['fiscal_end'], array_intersect_key($data, self::BILLING_FIELDS));
            // Ne remplacer que les lignes par défaut créées dans ce nouveau projet.
            $this->query('DELETE FROM budget_versions WHERE project_id=?', [$id]);
            $this->query('DELETE FROM share_members WHERE project_id=?', [$id]);
            $ids = [];
            foreach (self::ARCHIVE_TABLES as $table => $columns) {
                if ($header['version'] < 6 && in_array($table, ['project_openings','opening_balances'], true)) continue;
                if ($header['version'] === 1 && $table === 'shared_expenses') break;
                if ($header['version'] < 5 && $table === 'shared_exchange') break;
                self::checkArchive($read() === $table);
                $types = $this->query('SELECT name,type FROM pragma_table_info(?)', [$table])->fetchAll(PDO::FETCH_KEY_PAIR);
                if ($header['version'] >= 3) $columns .= self::EXTRA_COLUMNS[$table] ?? '';
                if ($header['version'] >= 4 && $table === 'shared_expenses') $columns .= ',cancellation';
                if ($header['version'] >= 5 && $table === 'invoices') $columns .= self::INVOICE_COLUMNS;
                if ($header['version'] >= 6 && $table === 'movements') $columns .= self::PAYMENT_COLUMNS;
                if ($header['version'] >= 8) $columns .= self::COUNT_COLUMNS[$table] ?? '';
                $keys = explode(',', $columns);
                if ($table === 'journal_numbers') {
                    $expected = $this->pieceNumbers($id);
                    $this->query('DELETE FROM journal_numbers WHERE project_id=?', [$id]);
                }
                while (($row = $read()) !== null) {
                    self::checkArchive(is_array($row) && array_keys($row) === $keys);
                    $this->restoreRow($id, $table, $row, $types, $ids, $header['version']);
                }
                if ($table === 'participants') {
                    // Le déclencheur d’ouverture a généré des factures et des numéros provisoires.
                    $this->query('DELETE FROM journal_numbers WHERE project_id=?', [$id]);
                    $this->query('DELETE FROM debtor_documents WHERE project_id=?', [$id]);
                }
            }
            self::checkArchive(fgets($stream, 66) === hash_final($hash) . "\n" && fgetc($stream) === false);
            self::checkArchive(isset($ids['budget_versions'][$header['budget']]) && !empty($ids['share_members']));
            // Le propriétaire est toujours la première personne créée dans un projet.
            // Un import n’accorde aucun accès aux anciens invités.
            if ($header['version'] < 3) {
                $this->query('UPDATE shared_expenses SET author_id=payer_id WHERE project_id=?', [$id]);
                $this->query('UPDATE movements SET rate_valid_on=paid_on WHERE project_id=? AND published_on IS NOT NULL', [$id]);
                $this->query('UPDATE quotes SET rate_valid_on=received_on WHERE project_id=? AND published_on IS NOT NULL', [$id]);
            }
            if ($header['version'] < 4) ProjectSchema::protectExpenses($this->db, $id);
            $this->query("UPDATE share_members SET user_id=?,sharing_state='account' WHERE project_id=? AND id=?",
                [$this->owner, $id, reset($ids['share_members'])]);
            $this->chooseBudget($id, $ids['budget_versions'][$header['budget']]);
            $this->validateRestoredProject($id, $expected);
            $this->db->commit();
            return $id;
        } catch (Throwable $e) {
            $this->db->rollBack();
            if ($e instanceof DomainException) throw $e;
            throw new DomainException('Import impossible. Vérifiez le fichier .msa. Aucun projet ajouté.', previous: $e);
        }
    }

    private function validateRestoredProject(int $id, array $expected): void
    {
        $numbers = $this->pieceNumbers($id);
        self::checkArchive(!array_diff_key($expected, $numbers));
        foreach (array_diff_key($numbers, $expected) as $key => $number) {
            // Une participation initiale ramenée à zéro peut conserver son numéro.
            self::checkArchive($key[0] === 'd' && (bool) $this->query("SELECT 1 FROM debtor_documents
                WHERE project_id=? AND id=? AND kind='initial' AND amount=0", [$id, substr($key, 1)])->fetchColumn());
        }
        $project = $this->read($id);
        $prefixes = [];
        foreach ($project['budget_types'] as $number => $type) {
            $prefix = (string) ($type['prefix'] ?? $number);
            self::checkArchive($prefix !== '' && Chart::number($prefix) === $prefix && !isset($prefixes[$prefix]));
            $prefixes[$prefix] = true;
        }
        self::checkArchive(!$this->query('SELECT 1 FROM expense_shares s JOIN movements m ON m.id=s.movement_id
            WHERE s.project_id=? GROUP BY m.id HAVING m.payer_id IS NULL OR SUM(s.amount) <> m.base_amount', [$id])->fetchColumn());
        self::checkArchive(!$this->query('SELECT 1 FROM shared_expenses e LEFT JOIN shared_parts s
            ON s.project_id=e.project_id AND s.expense_id=e.id WHERE e.project_id=?
            GROUP BY e.id HAVING COALESCE(SUM(s.amount),0) <> e.amount', [$id])->fetchColumn());
        foreach ($this->query('SELECT * FROM invoices WHERE project_id=?', [$id]) as $bill) {
            if (!$bill['currency'] || $bill['currency'] === $project['base_currency']) {
                self::checkArchive($bill['rate_numerator'] === null && $bill['rate_denominator'] === null
                    && $bill['published_on'] === null && $bill['rate_valid_on'] === null
                    && ($bill['currency'] ? $bill['received_on'] && $bill['amount'] === $bill['base_amount']
                        : $bill['received_on'] === null && $bill['base_amount'] === null));
            } else {
                self::checkArchive($bill['rate_numerator'] && $bill['rate_denominator'] && $bill['published_on']
                    && $bill['published_on'] <= $bill['rate_valid_on'] && $bill['rate_valid_on'] <= $bill['received_on']
                    && Rates::inBase($bill['amount'], ['numerator'=>$bill['rate_numerator'],
                        'denominator'=>$bill['rate_denominator']]) === $bill['base_amount']);
            }
        }
        foreach ($this->sharedExpenses($id) as $expense) {
            if (!$expense['currency']) continue;
            self::checkArchive($expense['currency'] !== $project['base_currency']
                && $expense['rate_valid_on'] <= $expense['paid_on']
                && Rates::inBase($expense['original_amount'], ['numerator'=>$expense['rate_numerator'],
                    'denominator'=>$expense['rate_denominator']]) === $expense['amount']);
        }
        $accounts = Chart::accounts($project);
        foreach ($this->query('SELECT * FROM movements WHERE project_id=? AND
            (discount_amount<>0 OR discount_item IS NOT NULL OR exchange_difference<>0)', [$id]) as $row) {
            self::checkArchive(($row['invoice_id'] || $row['claim_id']) && $row['discount_amount'] < $row['settled_amount']
                && (!$row['discount_item'] || ($row['discount_amount'] > 0
                    && in_array($accounts[$row['discount_item']]['family'] ?? '', ['income','expense'], true))));
        }
        foreach ($project['opening']['balances'] as $key => $amount) {
            self::checkArchive(in_array($accounts[$key]['family'] ?? null, ['asset','liability'], true));
        }
        foreach ($project['manual'] as $row) {
            foreach (['debit','credit'] as $side) {
                $account = $accounts[$row[$side]] ?? null;
                self::checkArchive($account && $account['family'] !== 'offbook');
            }
        }
        foreach ($project['codes'] as $key => $code) {
            self::checkArchive(isset($accounts[$key]) && Chart::number($code) === $code);
        }
        foreach ($project['items'] as $item) {
            $type = $project['budget_types'][$item['type_number']];
            self::checkArchive($type['family'] === Budget::group($item['kind']) && ($type['negative'] || Budget::sign($item['kind']) > 0));
        }
        Chart::groups($project['groups_text'], $project['codes']);
        foreach ($project['layouts'] as $layout) Chart::groups($layout['group_text'], $project['codes']);
    }
}
