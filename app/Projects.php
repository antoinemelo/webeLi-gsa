<?php
declare(strict_types=1);

require_once __DIR__ . '/ProjectLedger.php';
require_once __DIR__ . '/ProjectTransfer.php';
require_once __DIR__ . '/Attachment.php';
require_once __DIR__ . '/Sharing.php';
require_once __DIR__ . '/Matching.php';
require_once __DIR__ . '/Journal.php';
require_once __DIR__ . '/Budget.php';
require_once __DIR__ . '/BudgetVersions.php';
require_once __DIR__ . '/ProjectChart.php';
require_once __DIR__ . '/Book.php';
require_once __DIR__ . '/ProjectIcons.php';

final class Projects
{
    use ProjectLedger, ProjectTransfer, Sharing, Journal, Matching, ProjectChart, Book, BudgetVersions;

    public const PAGE_SIZE = 10;
    public const SIZES = [10, 20, 50, 0];
    public const BILLING_FIELDS = ['billing_name' => 100, 'billing_address' => 500, 'billing_phone' => 50, 'payment_details' => 1000];
    public const DEBTORS = [
        'participants' => ['Participant', 'Participation'],
        'clients' => ['Client', 'Créance'],
        'members' => ['Membre', 'Cotisation'],
    ];
    public const CREDITORS = ['providers' => 'Prestataire', 'suppliers' => 'Fournisseur'];

    public function __construct(private readonly PDO $db, private readonly int $owner)
    {
        require_once __DIR__ . '/ProjectSchema.php';
        ProjectSchema::ensure($db);
    }

    private function query(string $sql, array $args): PDOStatement
    {
        $query = $this->db->prepare($sql);
        $query->execute($args);
        return $query;
    }

    private static function amountInput(string $value): string
    {
        $value = trim($value);
        if (preg_match("/^\d{1,3}(?:['’]\d{3})+(?:[.,]\d{1,2}|\.-)?$/Du", $value)) {
            $value = str_replace(["'", '’'], '', $value);
        }
        return preg_match('/^\d+\.-$/D', $value) ? substr($value, 0, -2) : $value;
    }

    public static function cents(string|int $value): int
    {
        $value = self::amountInput((string) $value);
        if (!preg_match('/^(\d{1,8})(?:[.,](\d{1,2}))?$/D', $value, $digits)) {
            throw new DomainException('Saisissez un montant avec deux décimales au maximum.');
        }
        $amount = (int) $digits[1] * 100 + (int) str_pad($digits[2] ?? '', 2, '0');
        if (!$amount) {
            throw new DomainException('Le montant doit être positif.');
        }
        return $amount;
    }

    public function createProject(string $name, string $fee = '', string $base = 'CHF', array $currencies = ['CHF', 'EUR'],
        string $debtors = 'participants', string $creditors = 'providers', string $icon = '',
        ?string $fiscalStart = null, ?string $fiscalEnd = null, array $billing = []): int
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new DomainException('Indiquez un nom de projet de 100 caractères maximum.');
        }
        if (!$this->query('SELECT site_admin FROM users WHERE id = ?', [$this->owner])->fetchColumn()) {
            throw new DomainException('Création réservée à l’administration du site.');
        }
        $amount = trim($fee) === '' ? 0 : self::feeCents($fee);
        $standalone = !$this->db->inTransaction();
        if ($standalone) {
            $this->db->beginTransaction();
        }
        try {
            $insert = $this->query('INSERT INTO projects (owner_id, name, fee) VALUES (?, ?, ?)
                ON CONFLICT(owner_id, name) DO NOTHING', [$this->owner, $name, $amount]);
            if (!$insert->rowCount()) {
                throw new DomainException('Un projet actif ou archivé porte déjà ce nom.');
            }
            $id = (int) $this->db->lastInsertId();
            $this->initialBudget($id);
            $this->saveSettings($id, $base, $currencies, $debtors, $creditors, icon: $icon,
                fiscalStart: $fiscalStart, fiscalEnd: $fiscalEnd, billing: $billing);
            if ($standalone) {
                $this->db->commit();
            }
            return $id;
        } catch (Throwable $e) {
            if ($standalone) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    private static function feeCents(string $amount): int
    {
        return preg_match('/^0+(?:[.,]0{1,2})?$/D', self::amountInput($amount)) ? 0 : self::cents($amount);
    }

    // Called inside the account import transaction. No invented dates on opening balances.
    public function create(array $data): int
    {
        if (!$this->db->inTransaction() || empty($data['participants']) || empty($data['budget'])) {
            throw new DomainException('Projet incomplet.');
        }
        $fee = self::cents($data['fee']);
        $base = $data['base_currency'] ?? 'CHF';
        $id = $this->createProject($data['name'], (string) $data['fee'], $base, $data['currencies'] ?? ['CHF', 'EUR'],
            $data['debtors'] ?? 'participants', $data['creditors'] ?? 'providers');
        foreach ($data['participants'] as $person) {
            if (!filter_var($person['email'], FILTER_VALIDATE_EMAIL)) {
                throw new DomainException('Adresse invalide.');
            }
            $this->query('INSERT INTO participants (project_id, name, email) VALUES (?, ?, ?)',
                [$id, trim($person['name']), $person['email']]);
            if (isset($person['received'])) {
                $amount = self::cents($person['received']);
                if ($amount > $fee) {
                    throw new DomainException('Encaissement supérieur à la participation.');
                }
                $personId = (int) $this->db->lastInsertId();
                $this->insert($id, $personId, null, 'Participation', $amount, $base);
                $this->query("UPDATE movements SET claim_id = (SELECT id FROM debtor_documents
                    WHERE participant_id = ? AND kind = 'initial') WHERE id = ?", [$personId, (int) $this->db->lastInsertId()]);
            }
        }
        $items = [];
        $version = $this->currentBudget($id);
        foreach ($data['budget'] as $name => $limit) {
            $this->query('INSERT INTO budget (project_id, name) VALUES (?, ?)', [$id, trim($name)]);
            $items[$name] = (int) $this->db->lastInsertId();
            $this->insertForecast($id, $version['id'], $items[$name], self::cents($limit), null);
        }
        foreach ($data['expenses'] ?? [] as $expense) {
            $item = $items[$expense['budget']] ?? throw new DomainException('Poste inconnu.');
            $this->insert($id, null, $item, $expense['label'], self::cents($expense['amount']), $base);
        }
        return $id;
    }

    public function catalogue(): array
    {
        $rows = $this->query("SELECT id, name, icon, archived, role, EXISTS (SELECT 1 FROM share_members s
                WHERE s.project_id=a.project_id AND s.user_id=a.user_id AND s.sharing_state='account') AS can_share
            FROM projects JOIN project_members a ON a.project_id = id
            WHERE a.user_id = ? ORDER BY name COLLATE NOCASE, id",
            [$this->owner])->fetchAll();
        return array_column($rows, null, 'id');
    }

    public function projectCounts(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        // Count each directory separately so multiple providers never multiply the participant count.
        $slots = implode(',', array_fill(0, count($ids), '?'));
        $rows = $this->query("SELECT p.id, p.debtors, p.creditors,
                (SELECT COUNT(*) FROM participants WHERE project_id = p.id AND archived = 0) AS debtor_count,
                (SELECT COUNT(*) FROM providers WHERE project_id = p.id AND archived = 0) AS creditor_count
            FROM projects p WHERE EXISTS (SELECT 1 FROM project_users a WHERE a.project_id = p.id AND a.user_id = ?) AND p.id IN ($slots)", [$this->owner, ...$ids])->fetchAll();
        return array_column($rows, null, 'id');
    }

    public function archiveProject(int $id, bool $archived): void
    {
        $result = $this->query('UPDATE projects SET archived = ? WHERE id = ? AND owner_id = ?',
            [(int) $archived, $id, $this->owner]);
        if (!$result->rowCount()) {
            throw new DomainException('Projet indisponible.');
        }
    }

    public function addBudgetItem(int $id, string $name, string $amount, string $kind = 'expense', ?string $source = null,
        ?int $typeNumber = null, ?string $accountNumber = null): void
    {
        $this->saveBudgetItem($id, 0, $name, $amount, $kind, $source, $typeNumber, $accountNumber);
    }

    public function saveBudgetItem(int $id, int $item, string $name, string $amount, ?string $kind = null, ?string $source = null,
        ?int $typeNumber = null, ?string $accountNumber = null, ?int $versionId = null, ?array $forecast = null): void
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new DomainException('Indiquez un nom de poste de 100 caractères maximum.');
        }
        $this->updateLedger($id, function () use ($id, $item, $name, $amount, $kind, $source, $typeNumber, $accountNumber, $versionId, $forecast) {
            $version = $this->currentBudget($id, $versionId);
            $old = $item ? $this->query('SELECT kind, source, type_number FROM budget WHERE project_id = ? AND id = ?', [$id, $item])->fetch()
                : ['kind' => 'expense', 'source' => 'movements'];
            $kind ??= $old['kind'] ?? '';
            if (!$old || !isset(Budget::TYPES[$kind])) {
                throw new DomainException('Choisissez un type de poste valide.');
            }
            $types = $this->budgetTypes($id);
            $typeNumber ??= $item && $old['kind'] === $kind ? $old['type_number'] : Budget::defaultNumber($types, $kind);
            if (!isset($types[$typeNumber]) || $types[$typeNumber]['family'] !== Budget::group($kind)
                || (Budget::sign($kind) < 0 && !$types[$typeNumber]['negative'])) {
                throw new DomainException('Vérifiez le type et le signe du poste.');
            }
            $source ??= $old['kind'] === $kind ? $old['source'] : Budget::sources($kind)[0];
            if (!in_array($source, Budget::sources($kind), true)) {
                throw new DomainException('Choisissez le solde à suivre pour ce poste.');
            }
            if ($item && ($old['kind'] !== $kind || $old['source'] !== $source) && $this->budgetInUse($id, $item)) {
                throw new DomainException('Ce poste est déjà utilisé. Son type ne peut plus être modifié.');
            }
            if ($source !== 'movements' && $this->query('SELECT 1 FROM budget WHERE project_id = ? AND source = ? AND id <> ?',
                [$id, $source, $item])->fetchColumn()) {
                throw new DomainException('Ce solde est déjà suivi dans le budget.');
            }
            $planned = trim($amount) === '' ? null : self::cents($amount);
            $insert = $item
                ? $this->query('UPDATE OR IGNORE budget SET name = ?, kind = ?, source = ?, type_number = ?
                    WHERE project_id = ? AND id = ?', [$name, $kind, $source, $typeNumber, $id, $item])
                : $this->query('INSERT INTO budget(project_id, name, created_on, kind, source, type_number) VALUES (?, ?, ?, ?, ?, ?)
                    ON CONFLICT(project_id, name) DO NOTHING', [$id, $name, Rates::today(), $kind, $source, $typeNumber]);
            if (!$insert->rowCount()) {
                throw new DomainException('Poste introuvable ou nom déjà utilisé.');
            }
            $itemId = $item ?: (int) $this->db->lastInsertId();
            $this->saveItemNumber($id, $itemId, $item ? $old['source'] : null, $source, $accountNumber);
            $this->setForecast($id, $version, $itemId, $planned, $forecast);
            if ($versionId !== null) $this->chooseBudget($id, $version['id']);
        });
    }

    public function saveProvider(int $id, int $provider, string $name, ?string $total, int $item,
        string $label = '', string $due = '', ?string $info = null, ?string $notes = null, ?Attachment $file = null): int
    {
        $name = mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $name) ?? ''), 'UTF-8');
        if ($name === '' || mb_strlen($name) > 100) {
            throw new DomainException('Indiquez le nom de l’entreprise.');
        }
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $project = $this->settings($id, false, $provider !== 0 || trim($total ?? '') !== '');
            if (!$this->hasBudgetItem($id, $item, 'expense')) {
                throw new DomainException('Poste indisponible.');
            }
            $providers = $this->providers($id);
            foreach ($providers as $row) {
                if ($row['name'] === $name && $row['id'] !== $provider) {
                    throw new DomainException('Cette entreprise existe déjà.');
                }
            }
            if ($provider) {
                if (!isset($providers[$provider])) {
                    throw new DomainException('Entreprise introuvable.');
                }
                $this->query('UPDATE providers SET name = ?, budget_id = ?, public_info = COALESCE(?, public_info),
                    notes = COALESCE(?, notes) WHERE project_id = ? AND id = ?',
                    [$name, $item, self::contactText($info), self::contactText($notes), $id, $provider]);
            } else {
                $this->query('INSERT INTO providers(name, budget_id, project_id, public_info, notes) VALUES (?, ?, ?, ?, ?)',
                    [$name, $item, $id, self::contactText($info ?? ''), self::contactText($notes ?? '')]);
                $provider = (int) $this->db->lastInsertId();
            }
            if (trim($total ?? '') !== '') {
                $invoices = $this->invoices($id, $provider);
                if (count($invoices) > 1) {
                    throw new DomainException('Choisissez la facture à modifier.');
                }
                self::checkDue($due);
                $previous = reset($invoices) ?: null;
                $price = self::cents($total);
                $code = $previous['currency'] ?? $project['base_currency'];
                $day = $previous['received_on'] ?? $previous['created_on'] ?? Rates::today();
                $value = $this->receivedValue($price, $code, $project['base_currency'], $day, $previous);
                $this->writeInvoice($id, $provider, $previous['id'] ?? 0, $price, $label, $due, null, [$code,$day,...$value], file: $file);
            } elseif (trim($label) !== '' || $due !== '' || $file) {
                throw new DomainException('Indiquez un montant pour cette facture.');
            }
            $this->db->exec('COMMIT');
            return $provider;
        } catch (Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    private function settings(int $id, bool $allowArchived = false, bool $management = false): array
    {
        $project = $this->query("SELECT p.*, a.role,
            (EXISTS(SELECT 1 FROM movements WHERE project_id = p.id) OR EXISTS(SELECT 1 FROM manual_entries WHERE project_id = p.id)
              OR EXISTS(SELECT 1 FROM opening_balances WHERE project_id = p.id)
              OR EXISTS(SELECT 1 FROM shared_expenses WHERE project_id = p.id AND cancellation<>'cancelled')
              OR EXISTS(SELECT 1 FROM shared_refunds WHERE project_id = p.id)) AS locked FROM projects p
            JOIN project_users a ON a.project_id = p.id WHERE p.id = ? AND a.user_id = ?", [$id, $this->owner])->fetch();
        if (!$project || (!$allowArchived && $project['role'] === 'viewer')
            || ($management && !in_array($project['role'], ['owner', 'admin'], true))) {
            throw new DomainException('Projet indisponible.');
        }
        if (!$allowArchived && $project['archived']) {
            throw new DomainException('Réactivez le projet avant de le modifier.');
        }
        $project['currencies'] = $this->projectCurrencies($id, $project['base_currency']);
        $year = substr(Rates::today(), 0, 4);
        $project['fiscal_start'] ??= $year . '-01-01';
        $project['fiscal_end'] ??= $year . '-12-31';
        return $project;
    }

    private function projectCurrencies(int $id, string $base): array
    {
        $extras = $this->query('SELECT currency FROM project_currencies WHERE project_id = ? ORDER BY currency',
            [$id])->fetchAll(PDO::FETCH_COLUMN);
        return [$base, ...$extras];
    }

    public function saveCurrencies(int $id, string $base, array $currencies): void
    {
        $this->saveSettings($id, $base, $currencies, null, null);
    }

    public static function issuerName(array $project): string
    {
        return $project['billing_name'] !== '' ? $project['billing_name'] : $project['name'];
    }

    public static function issuerInfo(array $project, bool $quote = false): string
    {
        $phone = $quote ? '' : $project['billing_phone'];
        return trim($project['billing_address'] . ($phone !== '' ? "\nTél. " . $phone : ''));
    }

    public function saveSettings(int $id, string $base, array $currencies, ?string $debtors, ?string $creditors,
        ?string $name = null, ?array $types = null, ?string $icon = null,
        ?string $fiscalStart = null, ?string $fiscalEnd = null, array $billing = []): void
    {
        if (($debtors !== null && !isset(self::DEBTORS[$debtors]))
            || ($creditors !== null && !isset(self::CREDITORS[$creditors]))) {
            throw new DomainException('Vérifiez les libellés du projet.');
        }
        foreach ([$base, ...$currencies] as $code) {
            if (!in_array($code, Rates::CODES, true)) {
                throw new DomainException('Devise inconnue.');
            }
        }
        // Préparer les cours avant de verrouiller la base de données.
        $before = $this->settings($id, false, true);
        foreach (self::BILLING_FIELDS as $field => $max) {
            if (!isset($billing[$field])) continue;
            $value = $billing[$field];
            if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value)) {
                throw new DomainException('Vérifiez les caractères des coordonnées de facturation.');
            }
            $value = self::contactText($value);
            if (mb_strlen($value) > $max || (in_array($field, ['billing_phone','billing_name'], true) && str_contains($value, "\n"))) {
                throw new DomainException("Vérifiez les coordonnées de facturation. Le champ accepte au maximum $max caractères.");
            }
            $billing[$field] = $value;
        }
        $revalue = $base !== $before['base_currency'];
        if ($revalue && $before['locked']) {
            throw new DomainException('La devise de base est verrouillée dès le premier mouvement.');
        }
        $documents = $revalue ? $this->receivedAmounts($id) : [];
        $values = [];
        foreach ($documents as $doc) {
            $values[] = $this->receivedValue($doc['amount'], $doc['currency'], $base, $doc['received_on']);
        }
        $standalone = !$this->db->inTransaction();
        if ($standalone) {
            $this->db->exec('BEGIN IMMEDIATE');
        }
        try {
            $project = $this->settings($id, false, true);
            if ($project['base_currency'] !== $before['base_currency']
                || ($revalue && ($project['locked'] || $documents !== $this->receivedAmounts($id)))) {
                throw new DomainException('Le projet ou les documents ont changé. Rechargez le formulaire.');
            }
            if ($types !== null) {
                $this->saveBudgetTypes($id, $types);
            }
            foreach ($documents as $index => $doc) {
                $table = $doc['kind'] === 'quote' ? 'quotes' : 'invoices';
                $this->query("UPDATE $table SET base_amount = ?, rate_numerator = ?, rate_denominator = ?, published_on = ?, rate_valid_on = ?
                    WHERE project_id = ? AND id = ?", [...$values[$index], $id, $doc['id']]);
            }
            $name = trim($name ?? $project['name']);
            if ($name === '' || mb_strlen($name) > 100) {
                throw new DomainException('Indiquez un nom de projet de 100 caractères maximum.');
            }
            if ($this->query('SELECT 1 FROM projects WHERE owner_id = ? AND name = ? AND id <> ?',
                [$project['owner_id'], $name, $id])->fetchColumn()) {
                throw new DomainException('Un projet porte déjà ce nom.');
            }
            $icon ??= $project['icon'];
            ProjectIcons::validate($icon);
            $fiscalStart ??= $project['fiscal_start'];
            $fiscalEnd ??= $project['fiscal_end'];
            self::checkPeriod($fiscalStart, $fiscalEnd);
            $this->query('UPDATE projects SET name = ?, base_currency = ?, debtors = ?, creditors = ?, icon = ?,
                fiscal_start = ?, fiscal_end = ?, billing_name = ?, billing_address = ?, billing_phone = ?, payment_details = ?
                WHERE id = ? AND owner_id = ?',
                [$name, $base, $debtors ?? $project['debtors'], $creditors ?? $project['creditors'], $icon,
                    $fiscalStart, $fiscalEnd, $billing['billing_name'] ?? $project['billing_name'], $billing['billing_address'] ?? $project['billing_address'],
                    $billing['billing_phone'] ?? $project['billing_phone'], $billing['payment_details'] ?? $project['payment_details'],
                    $id, $project['owner_id']]);
            $this->query('DELETE FROM project_currencies WHERE project_id = ?', [$id]);
            foreach (array_diff(array_unique($currencies), [$base]) as $code) {
                $this->query('INSERT INTO project_currencies VALUES (?, ?)', [$id, $code]);
            }
            if ($standalone) {
                $this->db->exec('COMMIT');
            }
        } catch (Throwable $e) {
            if ($standalone) {
                $this->db->exec('ROLLBACK');
            }
            throw $e;
        }
    }

    // Réutiliser les données déjà chargées pour cette page, après contrôle des droits actuels.
    private function readableProject(int|array $project): array
    {
        if (is_int($project)) return $this->read($project);
        $role = $this->query('SELECT role FROM project_users WHERE project_id = ? AND user_id = ?',
            [$project['id'], $this->owner])->fetchColumn();
        if (!$role || $role !== $project['role']) throw new DomainException('Projet indisponible.');
        return $project;
    }

    public function read(int $id, ?int $versionId = null): array
    {
        $project = $this->settings($id, true);
        // Totals always cover the whole project, independently of the movement search.
        // Group receipts once. The invoice pass below already computes the amount billed per person.
        $people = $this->query('SELECT c.id, c.project_id, c.name, c.archived, c.public_info,
                COALESCE(m.received, 0) AS received, COALESCE(m.applied, 0) AS applied, COALESCE(m.adjustment,0) AS adjustment, m.single_receipt
            FROM participants c LEFT JOIN (
                SELECT participant_id, SUM(base_amount) AS received,
                    SUM(CASE WHEN unassigned = 0 THEN settled_amount ELSE 0 END) AS applied,
                    SUM(settled_amount - base_amount) AS adjustment,
                    CASE WHEN COUNT(*) = 1 THEN MIN(id) END AS single_receipt
                FROM movements WHERE project_id = ? AND participant_id IS NOT NULL GROUP BY participant_id
            ) m ON m.participant_id = c.id
            WHERE c.project_id = ? ORDER BY c.name COLLATE NOCASE, c.id', [$id, $id])->fetchAll();
        $people = $this->withInvoiceBalances($id, $people, true);
        $versions = $this->budgetVersions($id);
        $versionId ??= array_key_first($versions);
        $version = $versions[$versionId] ?? throw new DomainException('Ce budget est indisponible.');
        $items = $this->budgetItems($id);
        $forecasts = $this->forecasts($id, $versionId);
        $codes = $this->accountCodes($id);
        foreach ($items as $i => $row) {
            $amounts = $forecasts[$row['id']] ?? [];
            $planned = 0;
            foreach ($amounts as $amount) {
                $planned += BudgetAmounts::portion($amount, $version['starts_on'], $version['ends_on']);
            }
            $items[$i]['forecasts'] = $amounts;
            $items[$i]['planned'] = $planned ?: null;
            $code = $codes[Chart::key($row)] ?? '';
            $items[$i]['code'] = $code;
            $items[$i]['display_name'] = Chart::label($code, $row['name']);
        }
        $active = array_filter($people, static fn ($row) => !$row['archived']);
        $sharing = $this->sharing($id);
        $received = array_sum(array_column($people, 'received'));
        $expected = array_sum(array_column($active, 'fee'));
        $applied = array_sum(array_column($active, 'applied'));
        $receiptAdjustments = array_sum(array_column($active, 'adjustment'));
        $providers = $this->providers($id);
        $paymentAdjustments = array_sum(array_column($providers, 'adjustment'));
        $manual = $this->query('SELECT * FROM manual_entries WHERE project_id = ? ORDER BY id', [$id])->fetchAll();
        [$nets, $cashFlows] = Budget::manualBalances($manual);
        $opening = $this->openingEntry($id);
        foreach ($opening['balances'] as $key => $balance) {
            $nets[$key] = ($nets[$key] ?? 0) + $balance;
        }
        $open = array_sum(array_column($providers, 'due'));
        $matched = array_sum(array_column($providers, 'total')) - $open;
        $balances = [
            'receivables' => $expected - $applied + ($nets['receivables'] ?? 0),
            'payables' => $open - ($nets['payables'] ?? 0),
            'received' => $received,
            'prepaid' => array_sum(array_column($providers, 'paid')) + $paymentAdjustments - $matched + ($nets['prepaid'] ?? 0),
            'unapplied' => $received + $receiptAdjustments - $applied - ($nets['unapplied'] ?? 0),
        ];
        [$budget, $cash] = Budget::totals($items, $received + $sharing['cash_adjustment'] + ($nets['cash'] ?? 0),
            $balances, $nets, $cashFlows);
        return $project + [
            'versions' => $versions, 'version' => $version,
            'manual' => $manual, 'manual_net' => $nets, 'opening' => $opening,
            'codes' => $codes, 'groups_text' => (string) $this->query('SELECT group_text FROM project_charts WHERE project_id = ?', [$id])->fetchColumn(),
            'layouts' => array_column($this->query('SELECT * FROM report_layouts WHERE project_id = ?', [$id])->fetchAll(), null, 'report'),
            'sharing' => $sharing, 'cash' => $cash, 'budget' => $budget, 'budget_types' => $this->budgetTypes($id),
            'people' => $people, 'items' => $items, 'providers' => $providers,
            'active_count' => count($active),
            'expected' => $expected, 'received' => $received, 'applied' => $applied,
            'receipt_adjustments' => $receiptAdjustments, 'payment_adjustments' => $paymentAdjustments,
            'planned' => $budget['expense']['planned'], 'spent' => $budget['expense']['actual'],
            'quoted' => array_sum(array_column($items, 'quoted')), 'reserved' => array_sum(array_column($items, 'reserved')),
        ];
    }

    private static function fold(string $text): string
    {
        // SQLite's built-in lower() only handles ASCII.
        return strtolower(strtr($text, [
            'à' => 'a', 'â' => 'a', 'ä' => 'a', 'À' => 'a', 'Â' => 'a', 'Ä' => 'a',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'É' => 'e', 'È' => 'e', 'Ê' => 'e', 'Ë' => 'e',
            'î' => 'i', 'ï' => 'i', 'Î' => 'i', 'Ï' => 'i', 'ç' => 'c', 'Ç' => 'c',
            'ô' => 'o', 'ö' => 'o', 'Ô' => 'o', 'Ö' => 'o', 'œ' => 'oe', 'Œ' => 'oe',
            'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'Ù' => 'u', 'Û' => 'u', 'Ü' => 'u',
        ]));
    }

    public function search(int $id, string $term = '', int $page = 1, int $size = self::PAGE_SIZE): array
    {
        $term = trim($term);
        if (strlen($term) > 320 || $page < 1 || $page > 1000000 || !in_array($size, self::SIZES, true)) {
            return ['rows' => [], 'more' => false];
        }
        $this->db->sqliteCreateFunction('msa_fold', self::fold(...), 1);
        $args = [$id, $this->owner];
        $conditions = ['m.project_id = ?', 'EXISTS (SELECT 1 FROM project_users a WHERE a.project_id = project.id AND a.user_id = ?)'];
        foreach (preg_split('/\s+/u', self::fold($term), 8, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $word = self::amountInput($word);
            if (preg_match('/^\d{1,8}(?:[.,]\d{1,2})?$/D', $word) && preg_match('/[1-9]/', $word)) {
                $amount = self::cents($word);
                $conditions[] = '(m.amount = ? OR m.base_amount = ? OR instr(m.label, ?) > 0 OR n.number = ?)';
                array_push($args, $amount, $amount, $word, $word);
            } else {
                $conditions[] = "instr(msa_fold(m.label || ' ' || COALESCE(p.name, '') || ' ' ||
                    COALESCE(b.name, '') || ' ' || COALESCE(v.name, '') ||
                    CASE WHEN m.deposit THEN ' acompte ' ELSE ' ' END || COALESCE(u.name, 'Administration') || ' ' || m.currency || ' ' || project.base_currency || ' ' ||
                    COALESCE(m.paid_on, '') || ' ' || COALESCE(strftime('%d.%m.%Y', m.paid_on), '') ||
                    CASE WHEN m.participant_id IS NULL THEN
                        CASE b.kind WHEN 'income' THEN ' encaissement revenu' WHEN 'income_negative' THEN ' revenu negatif'
                                    WHEN 'expense_negative' THEN ' charge negative' WHEN 'expense' THEN ' depense'
                                    WHEN 'asset' THEN ' actif' WHEN 'asset_negative' THEN ' actif negatif'
                                    WHEN 'liability' THEN ' passif' ELSE ' passif negatif' END
                    ELSE ' encaissement ' ||
                      CASE project.debtors WHEN 'clients' THEN 'creance' WHEN 'members' THEN 'cotisation' ELSE 'participation' END
                    END), ?) > 0";
                $args[] = preg_match('~^\d{2}/\d{2}/\d{4}$~D', $word) ? str_replace('/', '.', $word) : $word;
            }
        }
        $args[] = $size ? $size + 1 : -1;
        $args[] = ($page - 1) * $size;
        $rows = $this->query('SELECT m.id, m.label, m.participant_id, m.provider_id, m.budget_id, m.income_budget_id, m.paid_on, m.base_amount, m.amount,
                m.discount_amount, m.discount_item, m.exchange_difference, m.settled_amount,
                m.currency, m.rate_numerator, m.rate_denominator, m.published_on, m.rate_valid_on, p.name AS participant, n.number AS piece_number,
                b.name AS category, b.kind AS budget_kind, m.reversal, COALESCE(u.name, \'Administration\') AS author, v.name AS provider, m.deposit, m.payer_id, m.unassigned
            FROM movements m JOIN projects project ON project.id = m.project_id
            LEFT JOIN journal_numbers n ON n.project_id = m.project_id AND n.entry_key = \'m\' || m.id
            LEFT JOIN participants p ON m.participant_id = p.id
            LEFT JOIN providers v ON m.provider_id = v.id
            LEFT JOIN budget b ON COALESCE(m.budget_id, m.income_budget_id) = b.id LEFT JOIN profiles u ON u.user_id = m.actor
            WHERE ' . implode(' AND ', $conditions) . '
            ORDER BY m.id DESC LIMIT ? OFFSET ?', $args)->fetchAll();
        $more = $size && count($rows) > $size;
        if ($more) {
            array_pop($rows);
        }
        foreach ($rows as $index => $row) {
            $rows[$index]['incoming'] = $row['participant_id'] !== null || Budget::incoming($row['budget_kind'], (bool) $row['reversal']);
        }
        return ['rows' => $rows, 'more' => $more];
    }

    public static function sortedParties(array $lines, string $column, bool $descending): array
    {
        usort($lines, static function ($a, $b) use ($column, $descending) {
            if ($column !== 'name') {
                $left = $a[$column];
                $right = $b[$column];
                // Une facture non renseignée reste après les montants connus dans les deux sens.
                if (($left === null) !== ($right === null)) return $left === null ? 1 : -1;
                if ($left !== $right) return ($left <=> $right) * ($descending ? -1 : 1);
            }
            $names = strnatcasecmp(self::fold($a['name']), self::fold($b['name']));
            return ($column === 'name' && $descending ? -$names : $names) ?: ($a['id'] <=> $b['id']);
        });
        return $lines;
    }

    public static function directory(array $lines, string $term, int $page, int $size, bool $archived = false): array
    {
        $words = preg_split('/\s+/u', self::fold(trim($term)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $matched = [];
        foreach ($lines as $line) {
            if ((bool) ($line['archived'] ?? false) !== $archived) {
                continue;
            }
            $text = self::fold($line['name'] . ' ' . ($line['category'] ?? ''));
            foreach ($words as $word) {
                if (!str_contains($text, $word)) {
                    continue 2;
                }
            }
            $matched[] = $line;
        }
        $size = in_array($size, self::SIZES, true) ? $size : self::PAGE_SIZE;
        $page = $size ? max(1, min($page, (int) ceil(count($matched) / $size))) : 1;
        return ['matched' => $matched, 'page' => $page,
            'rows' => $size ? array_slice($matched, ($page - 1) * $size, $size) : $matched,
            'more' => $size && count($matched) > $page * $size];
    }

    private function checkTarget(int $id, string $action, int $target, ?int $provider, int $baseAmount, int $incomeItem): void
    {
        if ($action === 'receive') {
            if ($incomeItem && !$this->hasBudgetItem($id, $incomeItem, 'income')) {
                throw new DomainException('Choisissez un poste de revenu du projet.');
            }
            $balance = $this->query('SELECT fee - applied FROM debtor_balances
                WHERE id = ? AND project_id = ? AND archived = 0', [$target, $id])->fetchColumn();
            if ($balance === false || $baseAmount > $balance) {
                throw new DomainException('Vérifiez la personne et le montant restant à encaisser.');
            }
            return;
        }
        if (!$this->hasBudgetItem($id, $target, $action === 'spend' ? 'expense' : $action)) {
            throw new DomainException('Choisissez un poste du projet compatible avec ce mouvement.');
        }
        if ($provider !== null) {
            $supplier = $this->providers($id)[$provider] ?? throw new DomainException('Entreprise introuvable.');
            if ($supplier['archived']) {
                throw new DomainException('Réactivez la fiche avant de saisir un versement.');
            }
            if ($supplier['total'] !== null && $supplier['applied'] + $baseAmount > $supplier['total']) {
                throw new DomainException('Le versement dépasse le solde à payer.');
            }
        }
    }

    private static function checkLabel(string $label): void
    {
        if (trim($label) === '' || strlen($label) > 300) {
            throw new DomainException('Indiquez un libellé court.');
        }
    }

    public function record(int $id, string $action, int $target, string $amount, string $date,
        string $currency, string $label, string $requestId, ?int $provider = null, bool $deposit = false,
        string $match = 'none', int $payer = 0, array $shares = [], int $edit = 0, ?int $incomeItem = null, bool $reversal = false,
        ?array $resolution = null): ?string
    {
        self::checkRequest($requestId);
        $income = $action === 'receive';
        $direct = in_array($action, Budget::FLOWS, true);
        $original = $edit ? $this->movement($id, $edit) : null;
        $incomeItem ??= $original['income_budget_id'] ?? 0;
        if ($date !== '' || !$original || $original['paid_on'] !== null) {
            Rates::checkDay($date);
        }
        $cents = self::cents($amount);
        $project = $this->settings($id);
        $base = $project['base_currency'];
        $sameRate = $original && $currency === $original['currency'] && $date === (string) $original['paid_on'];
        if ((!$direct && !in_array($action, ['receive', 'spend'], true))
            || ($original && ($income !== (bool) $original['participant_id']
                || (!$income && $original['budget_kind'] !== ($direct ? $action : 'expense'))))
            || ($direct && $match !== 'none') || (!$income && $incomeItem)
            || ($reversal && !in_array(Budget::group($action), ['asset', 'liability'], true))
            || (($income || $direct) && ($provider !== null || $payer || $shares)) || ($deposit && !$provider)
            || (!$sameRate && !in_array($currency, $project['currencies'], true))) {
            throw new DomainException('Opération invalide.');
        }
        if (!$edit && $this->query('SELECT 1 FROM movements WHERE request_id = ?', [$requestId])->fetchColumn()) {
            return null;
        }
        $label = $income && trim($label) === '' ? 'Participation' : trim($label);
        self::checkLabel($label);
        $sameParty = $original && ($income ? $target === $original['participant_id'] : $provider === $original['provider_id']);
        $previous = $sameParty && !$original['unassigned'] ? $original['settled_amount'] : 0;
        $rate = null;
        if ($currency !== $base) {
            if ($sameRate) {
                $rate = ['numerator' => $original['rate_numerator'], 'denominator' => $original['rate_denominator'],
                    'published_on' => $original['published_on'], 'valid_on' => $original['rate_valid_on']];
            } else {
                $this->checkMatch($id, $income, $target, $provider, $match, $edit);
                $this->checkTarget($id, $action, $target, $provider, ($match === 'none' ? 0 : 1) - $previous, $incomeItem);
                Rates::checkDay($date);
                $rate = (new Rates($this->db))->pair($date, $currency, $base);
                if (!$rate) {
                    throw new MissingRate($date);
                }
            }
        }
        $converted = Rates::inBase($cents, $rate);
        if ($converted < 1) {
            throw new DomainException('Le mouvement doit représenter au moins un centime.');
        }
        $this->updateLedger($id, function () use ($id, $base, $sameRate, $currency, $original, $edit, $income, $provider,
            $target, $action, $cents, $converted, $date, $requestId, $label, $rate, $deposit, $match, $previous, $payer, $shares, $incomeItem, $reversal, $resolution) {
            if (!$edit && $this->query('SELECT 1 FROM movements WHERE request_id = ?', [$requestId])->fetchColumn()) {
                return;
            }
            $current = $this->settings($id);
            if ($current['base_currency'] !== $base || (!$sameRate && !in_array($currency, $current['currencies'], true))
                || ($edit && $original !== $this->movement($id, $edit))) {
                throw new DomainException('Le projet a changé. Rechargez le formulaire.');
            }
            $selected = $this->checkMatch($id, $income, $target, $provider, $match, $edit);
            [$discount, $discountItem, $difference] = $this->paymentAdjustment($id, $income, $selected, $converted, $original, $resolution);
            $settled = $converted + $discount + $difference;
            $this->checkTarget($id, $action, $target, $provider, ($match === 'none' ? 0 : $settled) - $previous, $incomeItem);
            $person = $income ? $target : null;
            $budget = $income ? null : $target;
            if (!$edit) {
                $this->insert($id, $person, $budget, $label, $cents, $currency, $date, $requestId, $rate, $provider, $deposit);
                $edit = (int) $this->db->lastInsertId();
            } else {
                if ($original['budget_id'] !== $budget || $original['reversal'] !== (int) $reversal
                    || (int) $original['payer_id'] !== $payer || (bool) $original['parts'] !== (bool) $shares
                    || (bool) $original['provider_id'] !== (bool) $provider) {
                    throw new DomainException('Les comptes sont fixes. Saisissez une extourne manuelle dans le journal.');
                }
                $this->query('UPDATE movements SET participant_id = ?, budget_id = ?, provider_id = ?, deposit = ?,
                    label = ?, amount = ?, currency = ?, paid_on = ?, base_amount = ?, rate_numerator = ?,
                    rate_denominator = ?, published_on = ?, rate_valid_on = ? WHERE project_id = ? AND id = ?',
                    [$person, $budget, $provider, (int) $deposit, $label, $cents, $currency, $date ?: null, $converted,
                    $rate['numerator'] ?? null, $rate['denominator'] ?? null, $rate['published_on'] ?? null, $rate['valid_on'] ?? null, $id, $edit]);
            }
            $bill = (int) $match ?: null;
            $this->query('UPDATE movements SET unassigned = ?, claim_id = ?, invoice_id = ?, income_budget_id = ?, reversal = ?,
                discount_amount = ?, discount_item = ?, exchange_difference = ?
                WHERE project_id = ? AND id = ?',
                [(int) ($match === 'none'), $income ? $bill : null, $income ? null : $bill, $incomeItem ?: null, (int) $reversal,
                    $discount, $discountItem, $difference, $id, $edit]);
            if ($bill) {
                $this->matching($id, $income);
            }
            if ($action === 'spend') {
                $this->splitExpense($id, $edit, $converted, $payer, $shares);
            }
        }, (bool) $edit);
        return $rate['valid_on'] ?? null;
    }

    private function insert(int $project, ?int $person, ?int $budget, string $label, int $amount,
        string $currency, ?string $day = null, ?string $request = null, ?array $rate = null,
        ?int $provider = null, bool $deposit = false): void
    {
        self::checkLabel($label);
        $converted = Rates::inBase($amount, $rate);
        if ($converted < 1) {
            throw new DomainException('Le mouvement doit représenter au moins un centime.');
        }
        $this->query('INSERT INTO movements (project_id, participant_id, budget_id, label, actor, paid_on,
            amount, currency, base_amount, rate_numerator, rate_denominator, published_on, rate_valid_on, request_id, provider_id, deposit)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$project, $person, $budget, trim($label), $this->owner, $day, $amount, $currency, $converted,
                $rate['numerator'] ?? null, $rate['denominator'] ?? null, $rate['published_on'] ?? null, $rate['valid_on'] ?? null, $request,
                $provider, (int) $deposit]);
    }
}
