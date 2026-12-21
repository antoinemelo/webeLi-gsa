<?php
declare(strict_types=1);

trait ProjectLedger
{
    private function budgetTypes(int $id): array
    {
        $types = Budget::DEFAULTS;
        foreach ($this->query('SELECT number, name, family, negative, prefix FROM project_budget_types WHERE project_id = ?', [$id]) as $row) {
            $number = $row['number'];
            unset($row['number']);
            if ($row['prefix'] === null || $row['prefix'] === (string) $number) {
                unset($row['prefix']);
            }
            $types[$number] = $row;
        }
        return $types;
    }

    public function configureBudgetTypes(int $id, array $types): void
    {
        $this->updateLedger($id, fn () => $this->saveBudgetTypes($id, $types));
    }

    // Called inside the settings transaction, after the project role check.
    private function saveBudgetTypes(int $id, array $types): void
    {
        $current = $this->budgetTypes($id);
        if (count($types) !== count($current)) {
            throw new DomainException('Vérifiez la liste des types de postes.');
        }
        $seen = [];
        foreach ($current as $number => $old) {
            $type = $types[$number] ?? [];
            $prefix = Chart::number((string) ($type['prefix'] ?? $number));
            if ($prefix === '' || isset($seen[$prefix])) {
                throw new DomainException('Chaque type doit avoir un numéro unique.');
            }
            $seen[$prefix] = true;
            $name = is_string($type['name'] ?? null) ? trim($type['name']) : '';
            $family = $type['family'] ?? null;
            $negative = $type['negative'] ?? null;
            if (!$name || mb_strlen($name) > 64 || !is_string($family) || !isset(Budget::BEHAVIORS[$family])
                || !in_array($negative, [0, 1], true)) {
                throw new DomainException("Vérifiez les paramètres du type $number.");
            }
            if (($old['prefix'] ?? (string) $number) === $prefix && $old['name'] === $name
                && $old['family'] === $family && $old['negative'] === $negative) {
                continue;
            }
            if ($family !== $old['family'] || !$negative) {
                $items = $this->query('SELECT id, kind, source FROM budget WHERE project_id = ? AND type_number = ?',
                    [$id, $number])->fetchAll();
                foreach ($items as $item) {
                    $inverse = Budget::sign($item['kind']) < 0;
                    if (!$negative && $inverse) {
                        throw new DomainException("Le type $number contient déjà un poste négatif.");
                    }
                    if ($family !== $old['family']) {
                        if ($item['source'] !== 'movements' || $this->budgetInUse($id, $item['id'])) {
                            throw new DomainException("Le type $number contient un poste lié. Reclassez-le avant de changer le fonctionnement.");
                        }
                        $this->query('UPDATE budget SET kind = ? WHERE project_id = ? AND id = ?',
                            [$family . ($inverse ? '_negative' : ''), $id, $item['id']]);
                    }
                }
            }
            $this->query('INSERT INTO project_budget_types (project_id, number, name, family, negative, prefix)
                VALUES (?, ?, ?, ?, ?, ?) ON CONFLICT(project_id, number) DO UPDATE SET
                name = excluded.name, family = excluded.family, negative = excluded.negative, prefix = excluded.prefix',
                [$id, $number, $name, $family, $negative, $prefix]);
        }
    }

    private function hasBudgetItem(int $id, int $item, string $kind): bool
    {
        return (bool) $this->query("SELECT 1 FROM budget WHERE project_id = ? AND id = ? AND kind = ? AND source = 'movements'",
            [$id, $item, $kind])->fetchColumn();
    }

    public function budgetInUse(int $id, int $item): bool
    {
        return $this->budgetLink($id, $item) !== null;
    }

    private function budgetLink(int $id, int $item): ?string
    {
        $this->settings($id, false, true);
        $row = $this->query('SELECT id, source FROM budget WHERE project_id = ? AND id = ?', [$id, $item])->fetch();
        if ($row) {
            $key = Chart::key($row);
            if ($this->query('SELECT 1 FROM opening_balances WHERE project_id = ? AND account_key = ?', [$id, $key])->fetchColumn()) {
                return 'un solde initial';
            }
            if ($this->query('SELECT 1 FROM manual_entries WHERE project_id = ? AND (debit = ? OR credit = ?)', [$id, $key, $key])->fetchColumn()) {
                return 'une écriture manuelle';
            }
        }
        $link = $this->query("SELECT CASE
            WHEN EXISTS (SELECT 1 FROM movements WHERE project_id = :project AND (budget_id = :item OR income_budget_id = :item OR discount_item = :item)) THEN 'movement'
            WHEN EXISTS (SELECT 1 FROM providers WHERE project_id = :project AND budget_id = :item) THEN 'provider'
            WHEN EXISTS (SELECT 1 FROM quotes WHERE project_id = :project AND budget_id = :item) THEN 'quote'
            WHEN EXISTS (SELECT 1 FROM debtor_documents WHERE project_id = :project AND income_budget_id = :item) THEN 'issued'
            WHEN EXISTS (SELECT 1 FROM invoices WHERE project_id = :project AND budget_id = :item) THEN 'invoice'
            END", ['project' => $id, 'item' => $item])->fetchColumn();
        return match ($link) {
            'movement' => 'un mouvement',
            'provider' => 'une fiche de créancier',
            'quote' => 'un devis reçu',
            'issued' => 'un devis émis',
            'invoice' => 'une facture reçue',
            null => null,
        };
    }

    // Match payments and accepted quotes within the same budget item and company.
    private function budgetItems(int $id, ?string $start = null, ?string $end = null): array
    {
        $movementDates = $start ? ' AND paid_on BETWEEN ? AND ?' : '';
        $quoteDates = $start ? ' AND received_on BETWEEN ? AND ?' : '';
        $scope = $start ? [$id, $start, $end] : [$id];
        return $this->query("WITH amounts AS (
            SELECT COALESCE(budget_id, income_budget_id) AS budget_id, provider_id,
                   CASE WHEN reversal THEN -base_amount ELSE base_amount END AS spent,
                   CASE WHEN participant_id IS NOT NULL THEN base_amount ELSE 0 END AS allocated, 0 AS quoted, 1 AS entries
              FROM movements WHERE project_id = ? AND (budget_id IS NOT NULL OR income_budget_id IS NOT NULL) $movementDates
            UNION ALL
            SELECT budget_id, provider_id, 0, 0, COALESCE(base_amount, amount), 0
              FROM quotes WHERE project_id = ? AND status = 'accepted' $quoteDates
        ), grouped AS (
            SELECT budget_id, provider_id, SUM(spent) AS spent, SUM(allocated) AS allocated, SUM(quoted) AS quoted,
                   SUM(entries) AS entries
              FROM amounts GROUP BY budget_id, provider_id
        )
        SELECT b.*, COALESCE(SUM(g.spent),0) AS spent, COALESCE(SUM(g.allocated),0) AS allocated,
               COALESCE(SUM(g.quoted),0) AS quoted, COALESCE(SUM(g.entries),0) AS entries,
               CASE WHEN b.kind = 'expense' THEN COALESCE(SUM(MAX(g.quoted - g.spent,0)),0) ELSE 0 END AS reserved
          FROM budget b LEFT JOIN grouped g ON g.budget_id = b.id
         WHERE b.project_id = ? GROUP BY b.id ORDER BY b.id", [...$scope, ...$scope, $id])->fetchAll();
    }

    private function providers(int $id): array
    {
        $rows = $this->query("SELECT p.id, p.project_id, p.name, p.archived, p.budget_id, p.public_info,
                b.name AS category, COALESCE(m.paid, 0) AS paid,
                COALESCE(m.applied, 0) AS applied, COALESCE(m.adjustment,0) AS adjustment, COALESCE(q.quoted, 0) AS quoted
            FROM providers p JOIN budget b ON b.id = p.budget_id
            LEFT JOIN (SELECT provider_id, SUM(base_amount) AS paid, SUM(settled_amount - base_amount) AS adjustment,
                SUM(CASE WHEN unassigned = 0 THEN settled_amount ELSE 0 END) AS applied FROM movements
                WHERE project_id = ? AND provider_id IS NOT NULL GROUP BY provider_id) m ON m.provider_id = p.id
            LEFT JOIN (SELECT provider_id, SUM(COALESCE(base_amount, amount)) AS quoted FROM quotes
                WHERE project_id = ? AND status = 'accepted' GROUP BY provider_id) q ON q.provider_id = p.id
            WHERE p.project_id = ? ORDER BY p.name", [$id, $id, $id])->fetchAll();
        return array_column($this->withInvoiceBalances($id, $rows, false), null, 'id');
    }

    private function withInvoiceBalances(int $id, array $rows, bool $income): array
    {
        $column = $income ? 'participant_id' : 'provider_id';
        $balances = [];
        $today = Rates::today();
        foreach ($this->matching($id, $income)['bills'] as $bill) {
            $party = $bill[$column];
            $balances[$party] ??= ['total' => 0, 'due' => 0, 'overdue' => 0];
            $balances[$party]['total'] += $bill['amount'];
            if ($income) {
                $balances[$party]['single_invoice'] = isset($balances[$party]['called']) ? null : $bill['id'];
                $balances[$party]['called'] = ($balances[$party]['called'] ?? 0) + $bill['called'];
            }
            $balances[$party]['due'] += $bill['open'];
            if ($bill['due_on'] && $bill['due_on'] < $today) {
                $balances[$party]['overdue'] += $bill['open'];
            }
        }
        // Une fiche sans facture se distingue d’une facture soldée.
        foreach ($rows as $i => $row) {
            $rows[$i] += $balances[$row['id']] ?? ['total' => null, 'due' => null, 'overdue' => null];
            if ($income) $rows[$i] += ['fee' => $rows[$i]['total'] ?? 0, 'single_invoice' => null];
        }
        return $rows;
    }

    private function updateLedger(int $id, Closure $write, bool $management = true): void
    {
        if ($this->editingEntry) {
            // The journal already holds the write lock and checked the manager's role.
            $write();
            return;
        }
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $this->settings($id, false, $management);
            $write();
            $this->db->exec('COMMIT');
        } catch (Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    public function setArchived(int $id, string $type, int $party, bool $archive): void
    {
        [$table, $column] = match ($type) {
            'participant' => ['participants', 'participant_id'],
            'provider' => ['providers', 'provider_id'],
            default => throw new DomainException('Fiche invalide.'),
        };
        $this->updateLedger($id, function () use ($id, $party, $archive, $table, $column) {
            if ($archive && $this->query("SELECT 1 FROM movements WHERE project_id = ? AND $column = ?",
                [$id, $party])->fetchColumn()) {
                throw new DomainException('Retrait impossible. Un paiement est déjà enregistré.');
            }
            if (!$this->query("UPDATE $table SET archived = ? WHERE project_id = ? AND id = ?",
                [(int) $archive, $id, $party])->rowCount()) {
                throw new DomainException('Fiche introuvable.');
            }
        });
    }

    private static function documentLabel(string $label): string
    {
        $label = trim($label);
        if (mb_strlen($label) > 200) {
            throw new DomainException('Le libellé doit tenir en 200 caractères.');
        }
        return $label;
    }

    private static function checkRequest(string $key): void
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $key)) {
            throw new DomainException('Rechargez le formulaire.');
        }
    }

    public function quotes(int $id, int $item = 0, int $provider = 0): array
    {
        $rows = $this->query('SELECT q.*, b.name AS category, s.name AS company
            FROM quotes q JOIN projects p ON p.id = q.project_id
            JOIN budget b ON b.id = q.budget_id JOIN providers s ON s.id = q.provider_id
            WHERE p.id = ? AND EXISTS (SELECT 1 FROM project_users a WHERE a.project_id = p.id AND a.user_id = ?) AND (q.budget_id = ? OR ? IS NULL)
              AND (q.provider_id = ? OR ? IS NULL) ORDER BY q.id DESC',
            [$id, $this->owner, $item, $item ?: null, $provider, $provider ?: null])->fetchAll();
        return array_column($rows, null, 'id');
    }

    // Le même formulaire peut être soumis deux fois. Retrouver la pièce par sa clé unique.
    public function savedDocumentId(int $id, string $page, string $request): int
    {
        $table = match ($page) {
            'claim' => 'debtor_documents', 'quote' => 'quotes', 'invoice' => 'invoices',
        };
        return (int) $this->query("SELECT d.id FROM $table d JOIN project_users p ON p.project_id = d.project_id
            WHERE d.project_id = ? AND p.user_id = ? AND d.request_id = ?", [$id, $this->owner, $request])->fetchColumn();
    }

    public function attachment(int $id, string $page, int $document, bool $download = false): ?array
    {
        [$table, $column] = match ($page) {
            'quote' => ['quotes', 'quote_id'], 'invoice' => ['invoices', 'invoice_id'],
        };
        $content = $download ? ', a.content' : '';
        return $this->query("SELECT a.mime, length(a.content) AS bytes $content FROM received_attachments a
            JOIN $table d ON d.id = a.$column JOIN project_users u ON u.project_id = d.project_id
            WHERE d.project_id = ? AND d.id = ? AND u.user_id = ? AND u.role IN ('owner','admin')",
            [$id, $document, $this->owner])->fetch() ?: null;
    }

    private function writeAttachment(string $column, int $document, ?Attachment $file, bool $remove): void
    {
        if ($file && $remove) {
            throw new DomainException('Choisissez entre retirer le justificatif et le remplacer.');
        }
        if ($remove) {
            $this->query("DELETE FROM received_attachments WHERE $column = ?", [$document]);
        } elseif ($file) {
            $this->query("INSERT INTO received_attachments($column, mime, content) VALUES (?, ?, CAST(? AS BLOB))
                ON CONFLICT($column) DO UPDATE SET mime=excluded.mime, content=excluded.content",
                [$document, $file->type, $file->data]);
        }
    }

    private static function documentCurrency(array $project, ?string $code, ?string $previous): string
    {
        $code ??= $previous ?? $project['base_currency'];
        if ($code !== $previous && !in_array($code, $project['currencies'], true)) {
            throw new DomainException('Choisissez une devise activée pour ce projet.');
        }
        return $code;
    }

    private function receivedAmounts(int $id): array
    {
        return $this->query("SELECT 'quote' AS kind, id, amount, currency, received_on FROM quotes
            WHERE project_id = ? AND status = 'accepted'
            UNION ALL SELECT 'invoice', id, amount, currency, received_on FROM invoices
            WHERE project_id = ? AND currency IS NOT NULL ORDER BY kind, id", [$id,$id])->fetchAll();
    }

    private function checkQuoteTarget(int $id, int $item, int $provider): void
    {
        if (!$this->query('SELECT 1 FROM providers WHERE project_id = ? AND id = ? AND archived = 0', [$id, $provider])->fetchColumn()
            || !$this->hasBudgetItem($id, $item, 'expense')) {
            throw new DomainException('Choisissez une entreprise et un poste du projet.');
        }
    }

    // Les factures reçues et les devis acceptés conservent le cours de réception.
    private function receivedValue(int $amount, string $code, string $base, string $day, ?array $previous = null): array
    {
        if ($code === $base) {
            return [$amount, null, null, null, null];
        }
        if (($previous['currency'] ?? null) === $code && $previous['received_on'] === $day && $previous['rate_numerator']) {
            $rate = ['numerator' => $previous['rate_numerator'], 'denominator' => $previous['rate_denominator'],
                'published_on' => $previous['published_on'], 'valid_on' => $previous['rate_valid_on']];
        } else {
            $rate = (new Rates($this->db))->pair($day, $code, $base);
            if (!$rate) {
                throw new MissingRate($day);
            }
        }
        $value = Rates::inBase($amount, $rate);
        if ($value < 1) {
            throw new DomainException('Le montant doit représenter au moins un centime dans la devise de base.');
        }
        return [$value, $rate['numerator'], $rate['denominator'], $rate['published_on'], $rate['valid_on']];
    }

    public function saveQuote(int $id, int $quote, int $item, int $provider, string $amount,
        string $label, string $status, string $key, ?Attachment $file = null, bool $remove = false, ?string $currency = null,
        ?string $receivedOn = null): ?string
    {
        self::checkRequest($key);
        $price = self::cents($amount);
        $label = self::documentLabel($label);
        if (!in_array($status, ['pending', 'accepted', 'refused'], true)) {
            throw new DomainException('Choisissez le statut du devis.');
        }
        $project = $this->settings($id, false, true);
        if (!$quote && $this->savedDocumentId($id, 'quote', $key)) {
            return null;
        }
        $previous = $quote ? $this->query('SELECT * FROM quotes WHERE project_id = ? AND id = ?', [$id, $quote])->fetch() : null;
        if ($quote && !$previous) {
            throw new DomainException('Devis introuvable.');
        }
        $code = self::documentCurrency($project, $currency, $previous['currency'] ?? null);
        $day = $receivedOn ?? $previous['received_on'] ?? Rates::today();
        Rates::checkDay($day);
        // La recherche éventuelle du cours se fait avant le verrou d’écriture.
        if ($status === 'accepted' && $code !== $project['base_currency']) {
            $this->checkQuoteTarget($id, $item, $provider);
        }
        $value = $status === 'accepted' ? $this->receivedValue($price, $code, $project['base_currency'], $day, $previous)
            : [null, null, null, null, null];
        $this->updateLedger($id, function () use ($id, $quote, $item, $provider, $price, $label, $status, $key, $file, $remove,
            $project, $previous, $code, $day, $value) {
            $current = $this->settings($id);
            if ($current['currencies'] !== $project['currencies']
                || ($quote && $previous !== $this->query('SELECT * FROM quotes WHERE project_id = ? AND id = ?', [$id, $quote])->fetch())) {
                throw new DomainException('Le projet ou le devis a changé. Rechargez le formulaire.');
            }
            $this->checkQuoteTarget($id, $item, $provider);
            $fields = [$item, $provider, $price, $label, $status, $code, $day, ...$value];
            if ($quote) {
                $this->query('UPDATE quotes SET budget_id = ?, provider_id = ?, amount = ?, label = ?, status = ?,
                    currency = ?, received_on = ?, base_amount = ?, rate_numerator = ?, rate_denominator = ?, published_on = ?, rate_valid_on = ?
                    WHERE project_id = ? AND id = ?', [...$fields, $id, $quote]);
            } else {
                $quote = (int) $this->query('INSERT INTO quotes(project_id, budget_id, provider_id, amount, label, status,
                    currency, received_on, base_amount, rate_numerator, rate_denominator, published_on, rate_valid_on, created_on, request_id)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON CONFLICT(request_id) DO NOTHING RETURNING id',
                    [$id, ...$fields, Rates::today(), $key])->fetchColumn();
                if (!$quote) return;
            }
            $this->writeAttachment('quote_id', $quote, $file, $remove);
        });
        return $value[4];
    }

    public function invoices(int $id, int $provider): array
    {
        $rows = $this->query('SELECT i.* FROM invoices i JOIN projects p ON p.id = i.project_id
            WHERE p.id = ? AND EXISTS (SELECT 1 FROM project_users a WHERE a.project_id = p.id AND a.user_id = ?) AND i.provider_id = ?
            ORDER BY i.due_on IS NULL, i.due_on, i.id', [$id, $this->owner, $provider])->fetchAll();
        return array_column($rows, null, 'id');
    }

    public function saveInvoice(int $id, int $provider, int $invoice, string $amount,
        string $label, string $due, string $key, int $item = 0, ?Attachment $file = null, bool $remove = false,
        ?string $currency = null, ?string $receivedOn = null): ?string
    {
        self::checkRequest($key);
        $project = $this->settings($id, false, true);
        if (!$invoice && $this->savedDocumentId($id, 'invoice', $key)) return null;
        $previous = $invoice ? ($this->invoices($id, $provider)[$invoice] ?? throw new DomainException('Facture introuvable.')) : null;
        $code = self::documentCurrency($project, $currency, $previous['currency'] ?? null);
        $day = $receivedOn ?? $previous['received_on'] ?? $previous['created_on'] ?? Rates::today();
        Rates::checkDay($day);
        self::checkDue($due);
        $price = self::cents($amount);
        // Une requête OFDF ne doit pas bloquer les autres saisies.
        $value = $this->receivedValue($price, $code, $project['base_currency'], $day, $previous);
        $this->updateLedger($id, function () use ($id, $provider, $invoice, $price, $label, $due, $key, $item, $file, $remove,
            $project, $previous, $code, $day, $value) {
            if ($this->settings($id)['currencies'] !== $project['currencies']
                || ($invoice && $previous !== ($this->invoices($id, $provider)[$invoice] ?? null))) {
                throw new DomainException('Le projet ou la facture a changé. Rechargez le formulaire.');
            }
            $this->writeInvoice($id, $provider, $invoice, $price, $label, $due, $key, [$code,$day,...$value], $item, $file, $remove);
        });
        return $value[4];
    }

    private function writeInvoice(int $id, int $provider, int $invoice, int $price,
        string $label, string $due, ?string $key, array $valuation, int $item = 0, ?Attachment $file = null, bool $remove = false): void
    {
        $label = self::documentLabel($label);
        $supplier = $this->providers($id)[$provider] ?? throw new DomainException('Entreprise introuvable.');
        $item = $item ?: $supplier['budget_id'];
        if (!$this->hasBudgetItem($id, $item, 'expense')) {
            throw new DomainException('Poste indisponible.');
        }
        if ($supplier['archived']) {
            throw new DomainException('Réactivez la fiche pour modifier ses factures.');
        }
        if ($invoice) {
            $prior = $this->invoices($id, $provider)[$invoice] ?? throw new DomainException('Facture introuvable.');
            if (($prior['budget_id'] ?? $supplier['budget_id']) !== $item) {
                throw new DomainException('Le compte de la facture est fixe. Utilisez une extourne manuelle dans le journal.');
            }
            if ($this->query('SELECT 1 FROM movements WHERE project_id = ? AND invoice_id = ? AND budget_id <> ?',
                [$id, $invoice, $item])->fetchColumn()) {
                throw new DomainException('Détachez d’abord les versements de la facture pour changer de poste.');
            }
            $result = $this->query('UPDATE invoices SET amount = ?, label = ?, due_on = ?, budget_id = ?,
                currency = ?, received_on = ?, base_amount = ?, rate_numerator = ?, rate_denominator = ?, published_on = ?, rate_valid_on = ?
                WHERE project_id = ? AND provider_id = ? AND id = ?',
                [$price, $label, $due ?: null, $item, ...$valuation, $id, $provider, $invoice]);
            if (!$result->rowCount()) {
                throw new DomainException('Facture introuvable.');
            }
        } else {
            $invoice = (int) $this->query('INSERT INTO invoices(id, project_id, provider_id, amount, label, due_on, request_id, budget_id, created_on,
                currency, received_on, base_amount, rate_numerator, rate_denominator, published_on, rate_valid_on)
                VALUES ((SELECT invoice_id FROM next_document_ids), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON CONFLICT(request_id) DO NOTHING RETURNING id',
                [$id, $provider, $price, $label, $due ?: null, $key, $item, Rates::today(), ...$valuation])->fetchColumn();
            if (!$invoice) return;
        }
        if ($this->providers($id)[$provider]['total'] < $supplier['applied']) {
            throw new DomainException('Le total facturé ne peut pas être inférieur aux versements.');
        }
        $this->writeAttachment('invoice_id', $invoice, $file, $remove);
    }

    public function invoiceRemoval(int $id, bool $issued, int $party, int $doc): array
    {
        $this->settings($id, false, true);
        $contacts = $issued ? 'participants' : 'providers';
        if (!$this->query("SELECT 1 FROM $contacts WHERE project_id=? AND id=? AND archived=0", [$id, $party])->fetchColumn()) {
            throw new DomainException('Fiche indisponible ou retirée.');
        }
        // Le lettrage inclut aussi les anciens paiements répartis automatiquement.
        $match = $this->matching($id, $issued, actor: $party);
        $bill = $match['bills'][$doc] ?? throw new DomainException('Facture introuvable.');
        $numbers = $this->pieceNumbers($id);
        $number = $numbers[($issued ? 'd' : 'f') . $doc] ?? null;
        $payments = [];
        foreach ($match['links'] as $movement => $parts) {
            if (isset($parts[$doc])) $payments[$movement] = $numbers['m' . $movement];
        }
        $file = $issued ? null : $this->attachment($id, 'invoice', $doc, true);
        return ['payments' => $payments, 'number' => $number, 'attached' => $file !== null,
            'revision' => hash('sha256', serialize([$issued, $bill, $number, $file]))];
    }

    public function deleteInvoice(int $id, bool $issued, int $party, int $doc, string $revision): void
    {
        $this->updateLedger($id, function () use ($id, $issued, $party, $doc, $revision) {
            $state = $this->invoiceRemoval($id, $issued, $party, $doc);
            if ($state['payments']) {
                throw new DomainException('Suppression impossible. Détachez d’abord les paiements affectés à cette facture.');
            }
            if (!hash_equals($state['revision'], $revision)) {
                throw new DomainException('La facture ou son justificatif a changé. Vérifiez la facture avant de confirmer à nouveau.');
            }
            $table = $issued ? 'debtor_documents' : 'invoices';
            $key = ($issued ? 'd' : 'f') . $doc;
            // Seul le numéro reste réservé, sans référence à la facture ni au tiers.
            $this->query("UPDATE journal_numbers SET entry_key='x' || number WHERE project_id=? AND entry_key=?", [$id, $key]);
            $this->query('INSERT INTO document_counters(source,last_id) VALUES (?,?)
                ON CONFLICT(source) DO UPDATE SET last_id=MAX(last_id,excluded.last_id)', [$table, $doc]);
            // Le justificatif reçu est supprimé par la clé étrangère ON DELETE CASCADE.
            if (!$this->query("DELETE FROM $table WHERE project_id=? AND id=?", [$id, $doc])->rowCount()) {
                throw new DomainException('Facture introuvable.');
            }
        });
    }

    private static function contactText(?string $text): ?string
    {
        return $text === null ? null : trim(str_replace(["\r\n", "\r"], "\n", $text));
    }

    // Les notes restent réservées aux administrateurs sur la fiche et dans son éditeur.
    public function contactNotes(int $id, int $party, bool $debtor): string
    {
        $this->settings($id, false, true);
        $table = $debtor ? 'participants' : 'providers';
        return (string) $this->query("SELECT notes FROM $table WHERE project_id = ? AND id = ?", [$id, $party])->fetchColumn();
    }

    public function countDocumentAction(int $id, string $page, int $doc, bool $email = false): int
    {
        $table = match ($page) {
            'claim' => 'debtor_documents', 'quote' => 'quotes', 'invoice' => 'invoices',
            default => throw new DomainException('Document indisponible.'),
        };
        if ($email && $page !== 'claim') throw new DomainException('Envoi réservé aux pièces émises.');
        $column = $email ? 'email_count' : 'print_count';
        $role = $email ? "AND a.role IN ('owner','admin')" : '';
        // Compter chaque action une seule fois, même si deux postes travaillent en parallèle.
        $count = $this->query("UPDATE $table SET $column = $column + 1 WHERE project_id=? AND id=?
            AND EXISTS (SELECT 1 FROM projects p JOIN project_users a ON a.project_id=p.id
                WHERE p.id=? AND p.archived=0 AND a.user_id=? $role) RETURNING $column",
            [$id, $doc, $id, $this->owner])->fetchColumn();
        if ($count === false) throw new DomainException('Document indisponible.');
        return $count;
    }

    public function claimRecipient(int $id, int $doc, int $person): string
    {
        $email = $this->query("SELECT c.email FROM participants c JOIN debtor_documents d
            ON d.project_id=c.project_id AND d.participant_id=c.id
            JOIN projects p ON p.id=c.project_id JOIN project_users a ON a.project_id=p.id
            WHERE p.id=? AND d.id=? AND c.id=? AND a.user_id=? AND a.role IN ('owner','admin')
                AND p.archived=0 AND c.archived=0", [$id,$doc,$person,$this->owner])->fetchColumn();
        if (!$email) throw new DomainException('Destinataire indisponible pour cette pièce.');
        return $email;
    }

    public function participantEmail(int $id, int $person): string
    {
        $this->settings($id, false, true);
        return (string) $this->query('SELECT email FROM participants WHERE project_id=? AND id=?', [$id,$person])->fetchColumn();
    }

    public function saveParticipant(int $id, int $person, string $name, string $email = '',
        ?string $info = null, ?string $notes = null): void
    {
        $name = trim($name);
        $email = trim($email);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new DomainException('Indiquez un nom.');
        }
        $this->updateLedger($id, function () use ($id, $person, $name, $email, $info, $notes) {
            if ((!$person || $email !== '') && (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254
                || preg_match('/[\r\n,]/', $email)
                || $this->query('SELECT 1 FROM participants WHERE project_id=? AND email=? AND id<>?', [$id,$email,$person])->fetchColumn())) {
                throw new DomainException('Adresse invalide ou déjà utilisée pour ce projet.');
            }
            if ($person) {
                if (!$this->query('UPDATE participants SET name = ?, email = COALESCE(?, email), public_info = COALESCE(?, public_info),
                    notes = COALESCE(?, notes) WHERE project_id = ? AND id = ?',
                    [$name, $email === '' ? null : $email, self::contactText($info), self::contactText($notes), $id, $person])->rowCount()) {
                    throw new DomainException('Fiche introuvable.');
                }
                return;
            }
            $this->query('INSERT INTO participants(project_id, name, email, public_info, notes) VALUES (?, ?, ?, ?, ?)',
                [$id, $name, $email, self::contactText($info ?? ''), self::contactText($notes ?? '')]);
        }, (bool) $person);
    }

    public function saveFee(int $id, int $person, string $amount): void
    {
        $price = self::feeCents($amount);
        $this->updateLedger($id, function () use ($id, $person, $price) {
            $this->query("INSERT INTO debtor_documents(id, project_id, participant_id, kind, amount)
                SELECT (SELECT claim_id FROM next_document_ids), project_id, id, 'initial', ? FROM participants WHERE project_id = ? AND id = ?
                ON CONFLICT(participant_id) WHERE kind = 'initial' DO UPDATE SET amount = excluded.amount",
                [$price, $id, $person]);
            $this->checkReceivable($id, $person);
            $this->matching($id, true);
        });
    }

    private static function checkDue(string $due): void
    {
        if ($due !== '' && (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $due, $d)
            || !checkdate((int) $d[2], (int) $d[3], (int) $d[1]))) {
            throw new DomainException('Vérifiez la date d’échéance.');
        }
    }

    private function checkReceivable(int $id, int $person): void
    {
        if (!$this->query('SELECT 1 FROM debtor_balances WHERE project_id = ? AND id = ? AND archived = 0 AND fee >= applied',
            [$id, $person])->fetchColumn()) {
            throw new DomainException('Vérifiez la fiche. Le total dû doit couvrir le montant déjà encaissé.');
        }
    }

    public function saveClaim(int $id, int $person, int $doc, string $kind, string $amount, string $label,
        string $due, string $status, string $key, ?string $currency = null, ?int $incomeItem = null): void
    {
        self::checkRequest($key);
        if (!in_array($kind, ['charge', 'invoice', 'quote'], true) && !($doc && $kind === 'initial')) {
            throw new DomainException('Type de document inconnu.');
        }
        if ($kind === 'quote' && !in_array($status, ['accepted', 'pending', 'refused'], true)) {
            throw new DomainException('Vérifiez la décision.');
        }
        self::checkDue($due);
        $fields = [$kind === 'initial' ? self::feeCents($amount) : self::cents($amount),
            self::documentLabel($label), $kind !== 'quote' && $due !== '' ? $due : null, $kind === 'quote' ? $status : null];
        $this->updateLedger($id, function () use ($id, $person, $doc, $kind, $fields, $key, $currency, $incomeItem) {
            $this->checkReceivable($id, $person);
            if ($kind === 'quote') {
                $previous = $doc ? $this->query("SELECT currency, income_budget_id FROM debtor_documents WHERE project_id = ? AND id = ?
                    AND participant_id = ? AND kind = 'quote'", [$id, $doc, $person])->fetch() : null;
                $fields[] = self::documentCurrency($this->settings($id), $currency, $previous['currency'] ?? null);
                $incomeItem ??= $previous['income_budget_id'] ?? 0;
                if ($incomeItem && !$this->hasBudgetItem($id, $incomeItem, 'income')) {
                    throw new DomainException('Choisissez un poste de revenu du projet.');
                }
                $fields[] = $incomeItem ?: null;
            } else {
                $fields[] = null;
                $fields[] = null;
            }
            if ($doc) {
                $changed = $this->query('UPDATE debtor_documents SET amount = ?, label = ?, due_on = ?, status = ?, currency = ?, income_budget_id = ?
                    WHERE project_id = ? AND participant_id = ? AND kind = ? AND id = ?', [...$fields, $id, $person, $kind, $doc]);
                if (!$changed->rowCount()) {
                    throw new DomainException('Document introuvable.');
                }
            } else {
                $this->query('INSERT INTO debtor_documents(id, amount, label, due_on, status, currency, income_budget_id, project_id, participant_id, kind, created_on, request_id)
                    VALUES ((SELECT claim_id FROM next_document_ids), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON CONFLICT(request_id) DO NOTHING',
                    [...$fields, $id, $person, $kind, Rates::today(), $key]);
            }
            $this->checkReceivable($id, $person);
            $this->matching($id, true);
        });
    }

    public function payments(int $id, int $party, bool $income = false): array
    {
        $column = $income ? 'participant_id' : 'provider_id';
        $rows = $this->query('SELECT m.*, b.name AS category FROM movements m
            JOIN projects p ON p.id = m.project_id LEFT JOIN budget b ON b.id = m.budget_id
            WHERE p.id = ? AND EXISTS (SELECT 1 FROM project_users a WHERE a.project_id = p.id AND a.user_id = ?) AND m.' . $column . ' = ? ORDER BY m.id DESC',
            [$id, $this->owner, $party])->fetchAll();
        return array_column($rows, null, 'id');
    }

    public function editPayment(int $id, int $party, int $payment, string $amount, string $label, bool $income = false): void
    {
        $row = $this->movement($id, $payment);
        if (($income ? $row['participant_id'] : $row['provider_id']) !== $party) {
            throw new DomainException('Paiement introuvable.');
        }
        $this->record($id, $income ? 'receive' : 'spend', $income ? $party : $row['budget_id'], $amount,
            (string) $row['paid_on'], $row['currency'], $label, bin2hex(random_bytes(16)), $row['provider_id'],
            (bool) $row['deposit'], $row['match'], (int) $row['payer_id'], array_keys($row['parts']), $payment);
    }
}
