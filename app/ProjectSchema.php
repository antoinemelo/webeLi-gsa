<?php
declare(strict_types=1);

final class ProjectSchema
{
    public static function ensure(PDO $db): void
    {
        if (self::ready($db)) {
            return;
        }
        // New imports already hold the account transaction.
        $standalone = !$db->inTransaction();
        if ($standalone) {
            $db->exec('BEGIN IMMEDIATE');
        }
        try {
            if (!$db->query("SELECT 1 FROM pragma_table_info('movements') WHERE name = 'base_amount'")->fetchColumn()) {
                self::install($db);
            }
            if (!$db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'quotes'")->fetchColumn()) {
                self::installDocuments($db);
            }
            if (!$db->query("SELECT 1 FROM pragma_table_info('projects') WHERE name = 'archived'")->fetchColumn()) {
                // A project can now start without a default fee.
                $db->exec("ALTER TABLE projects ADD COLUMN default_fee INTEGER NOT NULL DEFAULT 0 CHECK (default_fee >= 0);
                    UPDATE projects SET default_fee = fee;
                    ALTER TABLE projects DROP COLUMN fee;
                    ALTER TABLE projects RENAME COLUMN default_fee TO fee;
                    ALTER TABLE projects ADD COLUMN archived INTEGER NOT NULL DEFAULT 0 CHECK (archived IN (0,1));");
            }
            if (!$db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'debtor_documents'")->fetchColumn()) {
                self::installJournal($db);
            }
            if (!$db->query("SELECT 1 FROM pragma_table_info('providers') WHERE name = 'notes'")->fetchColumn()) {
                $db->exec("ALTER TABLE participants ADD COLUMN public_info TEXT NOT NULL DEFAULT '';
                    ALTER TABLE participants ADD COLUMN notes TEXT NOT NULL DEFAULT '';
                    ALTER TABLE providers ADD COLUMN public_info TEXT NOT NULL DEFAULT '';
                    ALTER TABLE providers ADD COLUMN notes TEXT NOT NULL DEFAULT '';");
            }
            if (!$db->query("SELECT 1 FROM pragma_table_info('movements') WHERE name = 'income_budget_id'")->fetchColumn()) {
                $db->exec("ALTER TABLE budget ADD COLUMN kind TEXT NOT NULL DEFAULT 'expense'
                    CHECK (kind IN ('expense','expense_negative','income','income_negative',
                        'asset','asset_negative','liability','liability_negative','offbook','offbook_negative'));
                    ALTER TABLE budget ADD COLUMN source TEXT NOT NULL DEFAULT 'movements'
                        CHECK (source = 'movements' OR (kind = 'asset' AND source IN ('cash','receivables'))
                            OR (kind = 'liability' AND source = 'payables'));
                    CREATE UNIQUE INDEX budget_balance_source ON budget(project_id, source) WHERE source <> 'movements';
                    ALTER TABLE movements ADD COLUMN reversal INTEGER NOT NULL DEFAULT 0 CHECK (reversal IN (0,1));
                    ALTER TABLE movements ADD COLUMN income_budget_id INTEGER REFERENCES budget(id)
                        CHECK (income_budget_id IS NULL OR participant_id IS NOT NULL);");
            }
            if (!$db->query("SELECT 1 FROM pragma_table_info('budget') WHERE name = 'type_number'")->fetchColumn()) {
                $db->exec("CREATE TABLE project_budget_types (
                    project_id INTEGER NOT NULL REFERENCES projects(id),
                    number INTEGER NOT NULL CHECK(number BETWEEN 1 AND 9),
                    name TEXT NOT NULL CHECK(length(name) BETWEEN 1 AND 64),
                    family TEXT NOT NULL CHECK(family IN ('asset','liability','income','expense','offbook')),
                    negative INTEGER NOT NULL CHECK(negative IN (0,1)),
                    PRIMARY KEY(project_id, number)
                );
                ALTER TABLE budget ADD COLUMN type_number INTEGER NOT NULL DEFAULT 6 CHECK(type_number BETWEEN 1 AND 9);
                UPDATE budget SET type_number = CASE
                    WHEN kind IN ('asset','asset_negative') THEN 1 WHEN kind IN ('liability','liability_negative') THEN 2
                    WHEN kind IN ('income','income_negative') THEN 3 ELSE 6 END WHERE kind <> 'expense';");
            }
            if (!$db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'project_charts'")->fetchColumn()) {
                // Preserve ids and foreign keys. NULL means there is no forecast for this account.
                $db->exec("ALTER TABLE projects ADD COLUMN icon TEXT NOT NULL DEFAULT '';
                    ALTER TABLE project_budget_types ADD COLUMN prefix TEXT;
                    ALTER TABLE budget ADD COLUMN forecast INTEGER CHECK (forecast > 0);
                    UPDATE budget SET forecast = planned;
                    ALTER TABLE budget DROP COLUMN planned;
                    ALTER TABLE budget RENAME COLUMN forecast TO planned;
                    CREATE TABLE project_account_codes (
                        project_id INTEGER NOT NULL REFERENCES projects(id),
                        account_key TEXT NOT NULL, code TEXT NOT NULL,
                        PRIMARY KEY(project_id, account_key), UNIQUE(project_id, code)
                    );
                    ALTER TABLE settlements ADD COLUMN label TEXT NOT NULL DEFAULT '';
                    CREATE TABLE manual_entries (
                        id INTEGER PRIMARY KEY, project_id INTEGER NOT NULL REFERENCES projects(id),
                        paid_on TEXT NOT NULL, actor INTEGER NOT NULL REFERENCES users(id),
                        debit TEXT NOT NULL, credit TEXT NOT NULL CHECK(debit <> credit),
                        label TEXT NOT NULL, amount INTEGER NOT NULL CHECK(amount > 0),
                        request_id TEXT NOT NULL UNIQUE
                    );
                    CREATE INDEX manual_project ON manual_entries(project_id);
                    CREATE TRIGGER lock_manual_currency BEFORE UPDATE OF base_currency ON projects
                        WHEN NEW.base_currency <> OLD.base_currency AND EXISTS (SELECT 1 FROM manual_entries WHERE project_id = OLD.id)
                        BEGIN SELECT RAISE(ABORT, 'Devise de base verrouillée'); END;
                    CREATE TABLE project_charts (
                        project_id INTEGER PRIMARY KEY REFERENCES projects(id), group_text TEXT NOT NULL
                    );
                    CREATE TABLE report_layouts (
                        project_id INTEGER NOT NULL REFERENCES projects(id),
                        report TEXT NOT NULL CHECK(report IN ('budget','trial','balance','result')),
                        group_text TEXT NOT NULL, first_title TEXT NOT NULL, second_title TEXT NOT NULL,
                        PRIMARY KEY(project_id, report)
                    );");
            }
            $db->exec("CREATE TABLE IF NOT EXISTS received_attachments (
                quote_id INTEGER UNIQUE REFERENCES quotes(id) ON DELETE CASCADE,
                invoice_id INTEGER UNIQUE REFERENCES invoices(id) ON DELETE CASCADE,
                mime TEXT NOT NULL CHECK(mime IN ('application/pdf','image/jpeg','image/png','image/webp')),
                content BLOB NOT NULL CHECK(typeof(content)='blob' AND length(content) BETWEEN 1 AND 500000),
                CHECK ((invoice_id IS NULL) <> (quote_id IS NULL))
            )");
            if (!$db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'journal_numbers'")->fetchColumn()) {
                self::installNumbers($db);
            }
            if (!$db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'budget_versions'")->fetchColumn()) {
                self::installBudgets($db);
            }
            if (!$db->query("SELECT 1 FROM pragma_table_info('budget_amounts') WHERE name = 'starts_on'")->fetchColumn()) {
                $db->exec("ALTER TABLE budget_amounts RENAME TO previous_budget_amounts");
                self::installAmounts($db);
                $db->exec("INSERT INTO budget_amounts(project_id, version_id, item_id, planned)
                        SELECT project_id, version_id, item_id, planned FROM previous_budget_amounts;
                    DROP TABLE previous_budget_amounts;");
            }
            if (!$db->query("SELECT 1 FROM pragma_table_info('budget_amounts') WHERE name = 'created_on'")->fetchColumn()) {
                $db->exec("ALTER TABLE budget_amounts ADD COLUMN created_on TEXT;
                    UPDATE budget_amounts SET created_on = (SELECT created_on FROM budget WHERE id = budget_amounts.item_id);");
            }
            if (!$db->query("SELECT 1 FROM pragma_table_info('quotes') WHERE name = 'base_amount'")->fetchColumn()) {
                // Les anciens devis étaient tous saisis dans la devise de base de leur projet.
                $db->exec("ALTER TABLE debtor_documents ADD COLUMN currency TEXT
                        CHECK (currency IS NULL OR (kind = 'quote' AND currency IN ('CHF','EUR','USD')));
                    UPDATE debtor_documents SET currency = (SELECT base_currency FROM projects WHERE id = debtor_documents.project_id)
                        WHERE kind = 'quote';
                    ALTER TABLE quotes ADD COLUMN currency TEXT CHECK (currency IN ('CHF','EUR','USD'));
                    ALTER TABLE quotes ADD COLUMN base_amount INTEGER CHECK (base_amount > 0);
                    ALTER TABLE quotes ADD COLUMN rate_numerator INTEGER CHECK (rate_numerator > 0);
                    ALTER TABLE quotes ADD COLUMN rate_denominator INTEGER CHECK (rate_denominator > 0);
                    ALTER TABLE quotes ADD COLUMN published_on TEXT;
                    UPDATE quotes SET currency = (SELECT base_currency FROM projects WHERE id = quotes.project_id),
                        base_amount = CASE WHEN status = 'accepted' THEN amount END;");
            }
            if (!$db->query("SELECT 1 FROM pragma_table_info('quotes') WHERE name = 'received_on'")->fetchColumn()) {
                $db->exec("ALTER TABLE quotes ADD COLUMN received_on TEXT;
                    UPDATE quotes SET received_on = created_on;");
            }
            if (!$db->query("SELECT 1 FROM pragma_table_info('debtor_documents') WHERE name = 'income_budget_id'")->fetchColumn()) {
                $db->exec("ALTER TABLE debtor_documents ADD COLUMN income_budget_id INTEGER REFERENCES budget(id)
                    CHECK (income_budget_id IS NULL OR kind = 'quote')");
            }
            if (!$db->query("SELECT 1 FROM sqlite_master WHERE type = 'index' AND name = 'budget_automatic_source'")->fetchColumn()) {
                // Étendre la contrainte de source sans recréer les comptes ni déplacer leurs écritures.
                $db->exec("ALTER TABLE budget ADD COLUMN linked_source TEXT NOT NULL DEFAULT 'movements'
                        CHECK (linked_source = 'movements' OR (kind = 'asset' AND linked_source IN ('cash','receivables','prepaid'))
                            OR (kind = 'liability' AND linked_source IN ('payables','unapplied'))
                            OR (kind = 'income' AND linked_source = 'called'));
                    UPDATE budget SET linked_source = source;
                    DROP INDEX IF EXISTS budget_balance_source;
                    DROP INDEX IF EXISTS budget_linked_source;
                    ALTER TABLE budget DROP COLUMN source;
                    ALTER TABLE budget RENAME COLUMN linked_source TO source;
                    CREATE UNIQUE INDEX budget_automatic_source ON budget(project_id, source) WHERE source <> 'movements';");
            }
            if (!$db->query("SELECT 1 FROM sqlite_master WHERE name = 'shared_expenses'")->fetchColumn()) {
                self::installSharing($db);
            } elseif (!$db->query("SELECT 1 FROM sqlite_master WHERE name = 'project_access' AND sql LIKE '%viewer%'")->fetchColumn()) {
                self::installAccess($db);
            }
            if (!$db->query("SELECT 1 FROM pragma_table_info('share_members') WHERE name = 'sharing_state'")->fetchColumn()) {
                $db->exec("ALTER TABLE share_members ADD COLUMN sharing_state TEXT NOT NULL DEFAULT 'account'
                        CHECK(sharing_state IN ('account','excluded','named','removed'));
                    CREATE TRIGGER sharing_role AFTER UPDATE OF role ON project_access WHEN NEW.role='sharing' BEGIN
                        UPDATE share_members SET sharing_state='account' WHERE project_id=NEW.project_id AND user_id=NEW.user_id;
                    END;
                    ALTER TABLE shared_expenses ADD COLUMN author_id INTEGER REFERENCES share_members(id);
                    ALTER TABLE shared_refunds ADD COLUMN author_id INTEGER REFERENCES share_members(id);
                    UPDATE shared_expenses SET author_id = payer_id;
                    ALTER TABLE movements ADD COLUMN rate_valid_on TEXT;
                    ALTER TABLE quotes ADD COLUMN rate_valid_on TEXT;
                    UPDATE movements SET rate_valid_on = paid_on WHERE published_on IS NOT NULL;
                    UPDATE quotes SET rate_valid_on = received_on WHERE published_on IS NOT NULL;");
            }
            if (!$db->query("SELECT 1 FROM pragma_table_info('shared_expenses') WHERE name = 'cancellation'")->fetchColumn()) {
                $db->exec("ALTER TABLE shared_expenses ADD COLUMN cancellation TEXT NOT NULL DEFAULT 'allowed'
                    CHECK(cancellation IN ('allowed','blocked','cancelled'))");
                self::protectExpenses($db);
            }
            if (!$db->query("SELECT 1 FROM pragma_table_info('share_members') WHERE name = 'participates'")->fetchColumn()) {
                $db->exec("ALTER TABLE share_members ADD COLUMN participates INTEGER NOT NULL DEFAULT 1
                    CHECK(participates IN (0,1))");
            }
            if (!$db->query("SELECT 1 FROM pragma_table_info('invoices') WHERE name = 'currency'")->fetchColumn()) {
                $db->exec("ALTER TABLE invoices ADD COLUMN currency TEXT CHECK(currency IN ('CHF','EUR','USD'));
                    ALTER TABLE invoices ADD COLUMN received_on TEXT;
                    ALTER TABLE invoices ADD COLUMN base_amount INTEGER CHECK(base_amount > 0);
                    ALTER TABLE invoices ADD COLUMN rate_numerator INTEGER CHECK(rate_numerator BETWEEN 1 AND 999999999);
                    ALTER TABLE invoices ADD COLUMN rate_denominator INTEGER CHECK(rate_denominator BETWEEN 1 AND 999999999);
                    ALTER TABLE invoices ADD COLUMN published_on TEXT;
                    ALTER TABLE invoices ADD COLUMN rate_valid_on TEXT;");
            }
            if (!$db->query("SELECT 1 FROM pragma_table_info('movements') WHERE name = 'discount_amount'")->fetchColumn()) {
                // Le montant encaissé ou versé reste intact. Seul le lettrage inclut les écarts.
                $db->exec("ALTER TABLE movements ADD COLUMN discount_amount INTEGER NOT NULL DEFAULT 0 CHECK(discount_amount BETWEEN 0 AND 9999999999);
                    ALTER TABLE movements ADD COLUMN discount_item INTEGER REFERENCES budget(id);
                    ALTER TABLE movements ADD COLUMN exchange_difference INTEGER NOT NULL DEFAULT 0;
                    ALTER TABLE movements ADD COLUMN settled_amount INTEGER GENERATED ALWAYS AS (base_amount + discount_amount + exchange_difference) VIRTUAL;
                    DROP VIEW debtor_balances;
                    CREATE VIEW debtor_balances AS SELECT c.id, c.project_id, c.name, c.archived,
                        COALESCE((SELECT SUM(amount) FROM debtor_documents WHERE participant_id=c.id AND kind <> 'quote'),0) AS fee,
                        COALESCE((SELECT SUM(base_amount) FROM movements WHERE project_id=c.project_id AND participant_id=c.id),0) AS received,
                        COALESCE((SELECT SUM(settled_amount) FROM movements WHERE project_id=c.project_id AND participant_id=c.id AND unassigned=0),0) AS applied
                        FROM participants c;");
            }
            if (!$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='project_openings'")->fetchColumn()) {
                $db->exec("CREATE TABLE project_openings (
                    id INTEGER PRIMARY KEY, project_id INTEGER NOT NULL UNIQUE REFERENCES projects(id),
                    paid_on TEXT NOT NULL, actor INTEGER NOT NULL REFERENCES users(id)
                );
                CREATE TABLE opening_balances (
                    project_id INTEGER NOT NULL REFERENCES project_openings(project_id),
                    account_key TEXT NOT NULL, balance INTEGER NOT NULL CHECK(balance <> 0 AND balance BETWEEN -9999999999 AND 9999999999),
                    PRIMARY KEY(project_id, account_key)
                );
                CREATE TRIGGER number_project_openings AFTER INSERT ON project_openings BEGIN
                    INSERT INTO journal_numbers(project_id,entry_key,number)
                    SELECT NEW.project_id, 'o' || NEW.id, COALESCE(MAX(number),99999) + 1
                    FROM journal_numbers WHERE project_id = NEW.project_id;
                END;
                CREATE TRIGGER lock_opening_currency BEFORE UPDATE OF base_currency ON projects
                    WHEN NEW.base_currency <> OLD.base_currency AND EXISTS (SELECT 1 FROM opening_balances WHERE project_id = OLD.id)
                    BEGIN SELECT RAISE(ABORT, 'Devise de base verrouillée'); END;");
            }
            if (!$db->query("SELECT 1 FROM sqlite_master WHERE type='view' AND name='next_document_ids'")->fetchColumn()) {
                // INTEGER PRIMARY KEY peut réattribuer l'id de la dernière facture supprimée.
                // Deux compteurs techniques suffisent pour que les anciennes URL restent invalides.
                $db->exec("CREATE TABLE document_counters (
                    source TEXT PRIMARY KEY, last_id INTEGER NOT NULL
                );
                CREATE VIEW next_document_ids AS SELECT
                    MAX(COALESCE((SELECT MAX(id) FROM debtor_documents),0),
                        COALESCE((SELECT last_id FROM document_counters WHERE source='debtor_documents'),0))+1 AS claim_id,
                    MAX(COALESCE((SELECT MAX(id) FROM invoices),0),
                        COALESCE((SELECT last_id FROM document_counters WHERE source='invoices'),0))+1 AS invoice_id;
                DROP TRIGGER IF EXISTS participant_opening;
                CREATE TRIGGER participant_opening AFTER INSERT ON participants BEGIN
                    INSERT INTO debtor_documents(id, project_id, participant_id, kind, amount)
                        SELECT (SELECT claim_id FROM next_document_ids), NEW.project_id, NEW.id, 'initial', COALESCE(NEW.fee_override, fee)
                        FROM projects WHERE id = NEW.project_id AND COALESCE(NEW.fee_override, fee) > 0;
                END;");
            }
            if (!$db->query("SELECT 1 FROM pragma_table_info('projects') WHERE name='payment_details'")->fetchColumn()) {
                $db->exec("ALTER TABLE projects ADD COLUMN billing_address TEXT NOT NULL DEFAULT '';
                    ALTER TABLE projects ADD COLUMN billing_phone TEXT NOT NULL DEFAULT '';
                    ALTER TABLE projects ADD COLUMN payment_details TEXT NOT NULL DEFAULT '';");
            }
            if (!$db->query("SELECT 1 FROM pragma_table_info('projects') WHERE name='billing_name'")->fetchColumn()) {
                $db->exec("ALTER TABLE projects ADD COLUMN billing_name TEXT NOT NULL DEFAULT '';
                    ALTER TABLE debtor_documents ADD COLUMN email_count INTEGER NOT NULL DEFAULT 0 CHECK(email_count >= 0);
                    ALTER TABLE debtor_documents ADD COLUMN print_count INTEGER NOT NULL DEFAULT 0 CHECK(print_count >= 0);
                    ALTER TABLE invoices ADD COLUMN print_count INTEGER NOT NULL DEFAULT 0 CHECK(print_count >= 0);
                    ALTER TABLE quotes ADD COLUMN print_count INTEGER NOT NULL DEFAULT 0 CHECK(print_count >= 0);");
            }
            // Les parts et les soldes restent toujours dans la devise de base.
            $db->exec("CREATE TABLE IF NOT EXISTS shared_exchange (
                project_id INTEGER NOT NULL, expense_id INTEGER PRIMARY KEY,
                currency TEXT NOT NULL CHECK(currency IN ('CHF','EUR','USD')),
                original_amount INTEGER NOT NULL CHECK(original_amount BETWEEN 1 AND 9999999999),
                rate_numerator INTEGER NOT NULL CHECK(rate_numerator BETWEEN 1 AND 999999999),
                rate_denominator INTEGER NOT NULL CHECK(rate_denominator BETWEEN 1 AND 999999999),
                published_on TEXT NOT NULL, rate_valid_on TEXT NOT NULL CHECK(rate_valid_on >= published_on),
                FOREIGN KEY(project_id,expense_id) REFERENCES shared_expenses(project_id,id) ON DELETE CASCADE
            )");
            require_once __DIR__ . '/Rates.php';
            (new Rates($db))->restoreArchive();
            if ($standalone) {
                $db->exec('COMMIT');
            }
        } catch (Throwable $e) {
            if ($standalone) {
                $db->exec('ROLLBACK');
            }
            throw $e;
        }
    }

    private static function ready(PDO $db): bool
    {
        return (bool) $db->query("SELECT 1 FROM sqlite_master WHERE type = 'index' AND name = 'budget_automatic_source'
            AND EXISTS (SELECT 1 FROM pragma_table_info('shared_expenses') WHERE name = 'cancellation')
            AND EXISTS (SELECT 1 FROM pragma_table_info('share_members') WHERE name = 'participates')
            AND EXISTS (SELECT 1 FROM sqlite_master WHERE type='table' AND name='opening_balances')
            AND EXISTS (SELECT 1 FROM sqlite_master WHERE type='view' AND name='next_document_ids')
            AND EXISTS (SELECT 1 FROM pragma_table_info('projects') WHERE name='billing_name')
            AND EXISTS (SELECT 1 FROM sqlite_master WHERE type='table' AND name='shared_exchange')
            AND EXISTS (SELECT 1 FROM pragma_table_info('invoices') WHERE name = 'currency')
            AND EXISTS (SELECT 1 FROM pragma_table_info('movements') WHERE name = 'discount_amount')
            AND EXISTS (SELECT 1 FROM sqlite_master WHERE name = 'project_access' AND sql LIKE '%viewer%')
            AND EXISTS (SELECT 1 FROM pragma_table_info('quotes') WHERE name = 'received_on')
            AND EXISTS (SELECT 1 FROM pragma_table_info('budget_amounts') WHERE name = 'created_on')
            AND EXISTS (SELECT 1 FROM pragma_table_info('debtor_documents') WHERE name = 'income_budget_id')")->fetchColumn();
    }

    // Les remboursements restent indépendants. Seule la possibilité d’annuler change.
    // Pour les anciennes données, la date est le seul repère disponible pour l’ordre des saisies.
    public static function protectExpenses(PDO $db, ?int $project = null, ?int $refund = null): void
    {
        $filter = $project === null ? '' : 'AND r.project_id = :project';
        $filter .= $refund === null ? ' AND e.paid_on <= r.paid_on' : ' AND r.id = :refund';
        $statement = $db->prepare("WITH involved AS (
            SELECT r.id AS refund, e.id AS expense,
                (e.payer_id = r.recipient AND s.member_id = r.sender) AS direct
            FROM shared_refunds r JOIN shared_expenses e ON e.project_id = r.project_id
            JOIN shared_parts s ON s.expense_id = e.id
            WHERE e.cancellation <> 'cancelled' AND s.amount > 0 AND s.member_id <> e.payer_id
                AND (e.payer_id = r.recipient OR s.member_id = r.sender) $filter
        )
        UPDATE shared_expenses SET cancellation = 'blocked' WHERE cancellation = 'allowed'
            AND id IN (SELECT expense FROM involved WHERE direct
                OR refund NOT IN (SELECT refund FROM involved WHERE direct))");
        if ($project !== null) $statement->bindValue(':project', $project, PDO::PARAM_INT);
        if ($refund !== null) $statement->bindValue(':refund', $refund, PDO::PARAM_INT);
        $statement->execute();
    }

    private static function installAccess(PDO $db): void
    {
        // Toutes les requêtes comptables passent par project_users. Les invités au
        // partage ne figurent que dans project_members et gardent leur propre espace.
        $db->exec("DROP VIEW project_users;
        DROP VIEW IF EXISTS project_members;
        CREATE TABLE new_access (
            project_id INTEGER NOT NULL REFERENCES projects(id), user_id INTEGER NOT NULL REFERENCES users(id),
            role TEXT NOT NULL CHECK(role IN ('admin','entry','viewer','sharing')), PRIMARY KEY(project_id,user_id)
        );
        INSERT INTO new_access SELECT project_id,user_id,role FROM project_access;
        DROP TABLE project_access;
        ALTER TABLE new_access RENAME TO project_access;
        CREATE VIEW project_members AS SELECT id AS project_id, owner_id AS user_id, 'owner' AS role FROM projects
            UNION ALL SELECT project_id,user_id,role FROM project_access;
        CREATE VIEW project_users AS SELECT * FROM project_members WHERE role <> 'sharing';");
        // Une réinvitation retrouve le même historique, même si le nom a changé.
        $insert = "INSERT INTO share_members(project_id,user_id,name)
            SELECT a.project_id,a.user_id,'Invité ' || lower(hex(randomblob(12))) FROM project_access a";
        $db->exec("$insert WHERE 1 ON CONFLICT(project_id,user_id) DO NOTHING;
            CREATE TRIGGER invited_member AFTER INSERT ON project_access BEGIN
                $insert WHERE a.project_id=NEW.project_id AND a.user_id=NEW.user_id
                ON CONFLICT(project_id,user_id) DO NOTHING;
            END;");
    }

    private static function installSharing(PDO $db): void
    {
        $db->exec("ALTER TABLE share_members ADD COLUMN user_id INTEGER REFERENCES users(id);
        CREATE UNIQUE INDEX share_user ON share_members(project_id,user_id);
        UPDATE share_members SET user_id = (SELECT owner_id FROM projects WHERE id = project_id)
            WHERE id IN (SELECT MIN(id) FROM share_members GROUP BY project_id);
        DROP TRIGGER project_owner_share;
        CREATE TRIGGER project_owner_share AFTER INSERT ON projects BEGIN
            INSERT INTO share_members(project_id,user_id,name)
                VALUES(NEW.id,NEW.owner_id,COALESCE((SELECT name FROM profiles WHERE user_id=NEW.owner_id),'Administration'));
        END;

        CREATE TABLE shared_expenses (
            id INTEGER PRIMARY KEY, project_id INTEGER NOT NULL, payer_id INTEGER NOT NULL,
            label TEXT NOT NULL, amount INTEGER NOT NULL CHECK(amount > 0), paid_on TEXT NOT NULL,
            request_id TEXT NOT NULL UNIQUE, UNIQUE(project_id,id),
            FOREIGN KEY(project_id,payer_id) REFERENCES share_members(project_id,id)
        );
        CREATE TABLE shared_parts (
            project_id INTEGER NOT NULL, expense_id INTEGER NOT NULL, member_id INTEGER NOT NULL,
            amount INTEGER NOT NULL CHECK(amount >= 0), PRIMARY KEY(expense_id,member_id),
            FOREIGN KEY(project_id,expense_id) REFERENCES shared_expenses(project_id,id),
            FOREIGN KEY(project_id,member_id) REFERENCES share_members(project_id,id)
        );
        CREATE TABLE shared_refunds (
            id INTEGER PRIMARY KEY, project_id INTEGER NOT NULL, sender INTEGER NOT NULL, recipient INTEGER NOT NULL,
            amount INTEGER NOT NULL CHECK(amount > 0), paid_on TEXT NOT NULL, request_id TEXT NOT NULL UNIQUE,
            CHECK(sender <> recipient),
            FOREIGN KEY(project_id,sender) REFERENCES share_members(project_id,id),
            FOREIGN KEY(project_id,recipient) REFERENCES share_members(project_id,id)
        );");

        self::installAccess($db);
    }

    private static function installAmounts(PDO $db): void
    {
        $db->exec("CREATE TABLE budget_amounts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            project_id INTEGER NOT NULL, version_id INTEGER NOT NULL, item_id INTEGER NOT NULL,
            planned INTEGER NOT NULL CHECK(planned > 0), starts_on TEXT, ends_on TEXT,
            CHECK ((starts_on IS NULL AND ends_on IS NULL) OR
                (starts_on IS NOT NULL AND ends_on IS NOT NULL AND starts_on <= ends_on)),
            FOREIGN KEY(project_id, version_id) REFERENCES budget_versions(project_id, id) ON DELETE CASCADE,
            FOREIGN KEY(project_id, item_id) REFERENCES budget(project_id, id)
        );
        CREATE INDEX budget_amounts_item ON budget_amounts(version_id, item_id, starts_on);");
    }

    private static function installBudgets(PDO $db): void
    {
        // Accounts remain shared. Only forecasts belong to a particular version.
        $db->exec("CREATE TABLE budget_versions (
            id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER NOT NULL REFERENCES projects(id),
            title TEXT NOT NULL COLLATE NOCASE CHECK(length(title) BETWEEN 1 AND 80),
            starts_on TEXT, ends_on TEXT,
            CHECK ((starts_on IS NULL AND ends_on IS NULL) OR
                (starts_on IS NOT NULL AND ends_on IS NOT NULL AND starts_on <= ends_on)),
            UNIQUE(project_id, title), UNIQUE(project_id, id)
        );");
        self::installAmounts($db);
        $db->exec("CREATE TABLE budget_choices (
            project_id INTEGER NOT NULL, user_id INTEGER NOT NULL REFERENCES users(id), version_id INTEGER NOT NULL,
            PRIMARY KEY(project_id, user_id),
            FOREIGN KEY(project_id, version_id) REFERENCES budget_versions(project_id, id) ON DELETE CASCADE
        );
        INSERT INTO budget_versions(project_id, title) SELECT id, 'Budget initial' FROM projects;
        INSERT INTO budget_amounts(project_id, version_id, item_id, planned)
            SELECT b.project_id, v.id, b.id, b.planned FROM budget b JOIN budget_versions v ON v.project_id=b.project_id
            WHERE b.planned IS NOT NULL;
        ALTER TABLE budget DROP COLUMN planned;
        ALTER TABLE projects ADD COLUMN fiscal_start TEXT;
        ALTER TABLE projects ADD COLUMN fiscal_end TEXT;");
    }

    private static function installNumbers(PDO $db): void
    {
        // Numérotation initiale par projet et par date. Une correction ultérieure ne change jamais le numéro.
        $db->exec("CREATE TABLE journal_numbers (
            project_id INTEGER NOT NULL REFERENCES projects(id),
            entry_key TEXT NOT NULL, number INTEGER NOT NULL CHECK(number BETWEEN 100000 AND 999999),
            PRIMARY KEY(project_id,entry_key), UNIQUE(project_id,number)
        );
        INSERT INTO journal_numbers(project_id,entry_key,number)
        SELECT project_id, prefix || id, 99999 + ROW_NUMBER() OVER (PARTITION BY project_id ORDER BY day, prefix, id)
        FROM (
            SELECT project_id, 'd' AS prefix, id, created_on AS day FROM debtor_documents WHERE kind <> 'quote' AND amount > 0
            UNION ALL SELECT project_id, 'f', id, created_on FROM invoices
            UNION ALL SELECT project_id, 'm', id, paid_on FROM movements
            UNION ALL SELECT project_id, 's', id, paid_on FROM settlements
            UNION ALL SELECT project_id, 'j', id, paid_on FROM manual_entries
        )");
        foreach (['movements' => 'm', 'invoices' => 'f', 'debtor_documents' => 'd', 'settlements' => 's', 'manual_entries' => 'j'] as $table => $prefix) {
            $condition = $prefix === 'd' ? "WHEN NEW.kind <> 'quote' AND NEW.amount > 0" : '';
            $write = "INSERT INTO journal_numbers(project_id,entry_key,number)
                SELECT NEW.project_id, '$prefix' || NEW.id, COALESCE(MAX(number),99999) + 1
                FROM journal_numbers WHERE project_id = NEW.project_id;";
            $db->exec("CREATE TRIGGER number_$table AFTER INSERT ON $table $condition BEGIN $write END");
            if ($prefix === 'd') {
                $db->exec("CREATE TRIGGER number_opening AFTER UPDATE OF amount ON debtor_documents $condition
                    AND OLD.amount = 0 AND NOT EXISTS (SELECT 1 FROM journal_numbers WHERE project_id = NEW.project_id
                        AND entry_key = 'd' || NEW.id) BEGIN $write END");
            }
        }
    }

    private static function installJournal(PDO $db): void
    {
        // Keep opening amounts undated. A subsequent invoice is always a separate charge.
        $db->exec("CREATE TABLE project_access (
            project_id INTEGER NOT NULL REFERENCES projects(id), user_id INTEGER NOT NULL REFERENCES users(id),
            role TEXT NOT NULL CHECK(role IN ('admin','entry')), PRIMARY KEY(project_id,user_id)
        );
        CREATE VIEW project_users AS SELECT id AS project_id, owner_id AS user_id, 'owner' AS role FROM projects
            UNION ALL SELECT project_id, user_id, role FROM project_access;
        CREATE TABLE debtor_documents (
            id INTEGER PRIMARY KEY, project_id INTEGER NOT NULL, participant_id INTEGER NOT NULL,
            kind TEXT NOT NULL CHECK(kind IN ('initial','charge','invoice','quote')),
            amount INTEGER NOT NULL CHECK(amount > 0 OR (kind = 'initial' AND amount = 0)),
            label TEXT NOT NULL DEFAULT '', due_on TEXT, created_on TEXT, request_id TEXT UNIQUE,
            status TEXT CHECK(status IN ('pending','accepted','refused')),
            CHECK((kind = 'quote') = (status IS NOT NULL)),
            FOREIGN KEY(project_id, participant_id) REFERENCES participants(project_id, id)
        );
        CREATE UNIQUE INDEX initial_charge ON debtor_documents(participant_id) WHERE kind = 'initial';
        CREATE INDEX charges_due ON debtor_documents(project_id, participant_id, due_on);
        INSERT INTO debtor_documents(project_id, participant_id, kind, amount)
            SELECT c.project_id, c.id, 'initial', COALESCE(c.fee_override, p.fee)
            FROM participants c JOIN projects p ON p.id = c.project_id WHERE COALESCE(c.fee_override, p.fee) > 0;
        CREATE TRIGGER participant_opening AFTER INSERT ON participants BEGIN
            INSERT INTO debtor_documents(project_id, participant_id, kind, amount)
                SELECT NEW.project_id, NEW.id, 'initial', COALESCE(NEW.fee_override, fee)
                FROM projects WHERE id = NEW.project_id AND COALESCE(NEW.fee_override, fee) > 0;
        END;
        ALTER TABLE movements ADD COLUMN unassigned INTEGER NOT NULL DEFAULT 0 CHECK(unassigned IN (0,1));
        ALTER TABLE movements ADD COLUMN claim_id INTEGER REFERENCES debtor_documents(id);
        ALTER TABLE movements ADD COLUMN invoice_id INTEGER REFERENCES invoices(id);
        UPDATE movements SET claim_id = (SELECT id FROM debtor_documents d
            WHERE d.participant_id = movements.participant_id AND d.kind = 'initial')
            WHERE participant_id IS NOT NULL;
        UPDATE movements SET invoice_id = (SELECT MIN(id) FROM invoices i WHERE i.provider_id = movements.provider_id)
            WHERE provider_id IS NOT NULL AND (SELECT COUNT(*) FROM invoices i WHERE i.provider_id = movements.provider_id) = 1;
        UPDATE movements SET unassigned = 1 WHERE provider_id IS NOT NULL
            AND NOT EXISTS(SELECT 1 FROM invoices i WHERE i.provider_id = movements.provider_id);
        CREATE VIEW debtor_balances AS SELECT c.id, c.project_id, c.name, c.archived,
            COALESCE((SELECT SUM(amount) FROM debtor_documents WHERE participant_id = c.id AND kind <> 'quote'),0) AS fee,
            COALESCE((SELECT SUM(base_amount) FROM movements WHERE project_id = c.project_id AND participant_id = c.id),0) AS received,
            COALESCE((SELECT SUM(base_amount) FROM movements WHERE project_id = c.project_id AND participant_id = c.id AND unassigned = 0),0) AS applied
            FROM participants c;
        ALTER TABLE invoices ADD COLUMN budget_id INTEGER REFERENCES budget(id);
        ALTER TABLE invoices ADD COLUMN created_on TEXT;
        ALTER TABLE budget ADD COLUMN created_on TEXT;
        CREATE TABLE share_members (
            id INTEGER PRIMARY KEY, project_id INTEGER NOT NULL REFERENCES projects(id),
            name TEXT NOT NULL COLLATE NOCASE, participant_id INTEGER, UNIQUE(project_id, id),
            UNIQUE(project_id, name), UNIQUE(project_id, participant_id),
            FOREIGN KEY(project_id, participant_id) REFERENCES participants(project_id, id)
        );
        ALTER TABLE movements ADD COLUMN payer_id INTEGER REFERENCES share_members(id);
        INSERT INTO share_members(project_id, name)
            SELECT p.id, COALESCE(u.name, 'Administration') FROM projects p LEFT JOIN profiles u ON u.user_id = p.owner_id;
        CREATE TRIGGER project_owner_share AFTER INSERT ON projects BEGIN
            INSERT INTO share_members(project_id, name)
                VALUES(NEW.id, COALESCE((SELECT name FROM profiles WHERE user_id = NEW.owner_id), 'Administration'));
        END;
        CREATE UNIQUE INDEX movement_key ON movements(project_id, id);
        CREATE TABLE expense_shares (
            project_id INTEGER NOT NULL, movement_id INTEGER NOT NULL, member_id INTEGER NOT NULL,
            amount INTEGER NOT NULL CHECK(amount >= 0), PRIMARY KEY(movement_id, member_id),
            FOREIGN KEY(project_id, movement_id) REFERENCES movements(project_id, id),
            FOREIGN KEY(project_id, member_id) REFERENCES share_members(project_id, id)
        );
        CREATE TABLE settlements (
            id INTEGER PRIMARY KEY, project_id INTEGER NOT NULL REFERENCES projects(id),
            sender INTEGER, recipient INTEGER, amount INTEGER NOT NULL CHECK(amount > 0),
            paid_on TEXT NOT NULL, request_id TEXT NOT NULL UNIQUE, CHECK(sender IS NOT recipient),
            FOREIGN KEY(project_id, sender) REFERENCES share_members(project_id, id),
            FOREIGN KEY(project_id, recipient) REFERENCES share_members(project_id, id)
        );");
    }

    private static function installDocuments(PDO $db): void
    {
        $db->exec("ALTER TABLE projects ADD COLUMN debtors TEXT NOT NULL DEFAULT 'participants'
            CHECK (debtors IN ('participants','clients','members'));
        ALTER TABLE projects ADD COLUMN creditors TEXT NOT NULL DEFAULT 'providers'
            CHECK (creditors IN ('providers','suppliers'));
        CREATE TABLE quotes (
            id INTEGER PRIMARY KEY, project_id INTEGER NOT NULL, budget_id INTEGER NOT NULL,
            provider_id INTEGER NOT NULL, amount INTEGER NOT NULL CHECK (amount > 0),
            label TEXT NOT NULL DEFAULT '', status TEXT NOT NULL CHECK (status IN ('pending','accepted','refused')),
            created_on TEXT NOT NULL, request_id TEXT UNIQUE NOT NULL,
            FOREIGN KEY (project_id, budget_id) REFERENCES budget(project_id, id),
            FOREIGN KEY (project_id, provider_id) REFERENCES providers(project_id, id)
        );
        CREATE INDEX quotes_budget ON quotes(project_id, budget_id, provider_id, status);
        CREATE TABLE invoices (
            id INTEGER PRIMARY KEY, project_id INTEGER NOT NULL, provider_id INTEGER NOT NULL,
            amount INTEGER NOT NULL CHECK (amount > 0), label TEXT NOT NULL DEFAULT '', due_on TEXT,
            request_id TEXT UNIQUE,
            FOREIGN KEY (project_id, provider_id) REFERENCES providers(project_id, id)
        );
        CREATE INDEX invoices_due ON invoices(project_id, provider_id, due_on);
        INSERT INTO invoices(project_id, provider_id, amount)
            SELECT project_id, id, total FROM providers WHERE total IS NOT NULL;
        ALTER TABLE providers DROP COLUMN total;
        ALTER TABLE participants ADD COLUMN fee_override INTEGER CHECK (fee_override >= 0);
        ALTER TABLE participants ADD COLUMN archived INTEGER NOT NULL DEFAULT 0 CHECK (archived IN (0,1));
        ALTER TABLE providers ADD COLUMN archived INTEGER NOT NULL DEFAULT 0 CHECK (archived IN (0,1));
        CREATE INDEX movements_provider ON movements(project_id, provider_id);
        CREATE TRIGGER keep_participant BEFORE UPDATE OF archived ON participants
            WHEN NEW.archived = 1 AND EXISTS (SELECT 1 FROM movements WHERE participant_id = OLD.id)
            BEGIN SELECT RAISE(ABORT, 'Encaissement existant'); END;
        CREATE TRIGGER keep_provider BEFORE UPDATE OF archived ON providers
            WHEN NEW.archived = 1 AND EXISTS (SELECT 1 FROM movements WHERE provider_id = OLD.id)
            BEGIN SELECT RAISE(ABORT, 'Versement existant'); END;");
    }

    private static function install(PDO $db): void
    {
        $db->exec("CREATE TABLE IF NOT EXISTS projects (
            id INTEGER PRIMARY KEY, owner_id INTEGER NOT NULL REFERENCES users(id),
            name TEXT NOT NULL COLLATE NOCASE CHECK (length(name) > 0),
            fee INTEGER NOT NULL CHECK (fee > 0),
            base_currency TEXT NOT NULL DEFAULT 'CHF' CHECK (base_currency IN ('CHF','EUR','USD')), UNIQUE(owner_id, name)
        );
        CREATE TABLE IF NOT EXISTS participants (
            id INTEGER PRIMARY KEY, project_id INTEGER NOT NULL REFERENCES projects(id),
            name TEXT NOT NULL CHECK (length(name) > 0), email TEXT NOT NULL COLLATE NOCASE,
            UNIQUE (project_id, email), UNIQUE (project_id, id)
        );
        CREATE TABLE IF NOT EXISTS budget (
            id INTEGER PRIMARY KEY, project_id INTEGER NOT NULL REFERENCES projects(id),
            name TEXT NOT NULL COLLATE NOCASE CHECK (length(name) > 0),
            planned INTEGER NOT NULL CHECK (planned > 0),
            UNIQUE (project_id, name), UNIQUE (project_id, id)
        );");
        $legacy = (bool) $db->query("SELECT 1 FROM pragma_table_info('movements') WHERE name = 'chf'")->fetchColumn();
        $db->exec("CREATE TABLE project_currencies (
            project_id INTEGER NOT NULL REFERENCES projects(id),
            currency TEXT NOT NULL CHECK (currency IN ('CHF', 'EUR', 'USD')),
            PRIMARY KEY(project_id, currency)
        )");
        if ($legacy) {
            // Original projects always used CHF, with EUR available for expenses.
            $db->exec("ALTER TABLE projects ADD COLUMN base_currency TEXT NOT NULL DEFAULT 'CHF'
                CHECK (base_currency IN ('CHF','EUR','USD'));
                INSERT INTO project_currencies SELECT id, 'EUR' FROM projects;
                ALTER TABLE movements RENAME TO movements_v1");
        }
        $db->exec("CREATE TABLE providers (
            id INTEGER PRIMARY KEY, project_id INTEGER NOT NULL REFERENCES projects(id),
            name TEXT NOT NULL CHECK (length(name) > 0), total INTEGER CHECK (total > 0),
            budget_id INTEGER NOT NULL, UNIQUE(project_id, name), UNIQUE(project_id, id),
            FOREIGN KEY (project_id, budget_id) REFERENCES budget(project_id, id)
        );
        CREATE TABLE movements (
            id INTEGER PRIMARY KEY, project_id INTEGER NOT NULL REFERENCES projects(id),
            participant_id INTEGER, budget_id INTEGER, label TEXT NOT NULL,
            actor INTEGER NOT NULL REFERENCES users(id), paid_on TEXT,
            amount INTEGER NOT NULL CHECK (amount > 0),
            currency TEXT NOT NULL CHECK (currency IN ('CHF', 'EUR', 'USD')),
            base_amount INTEGER NOT NULL CHECK (base_amount > 0),
            rate_numerator INTEGER, rate_denominator INTEGER, published_on TEXT,
            request_id TEXT UNIQUE,
            provider_id INTEGER, deposit INTEGER NOT NULL DEFAULT 0 CHECK(deposit IN (0,1)),
            FOREIGN KEY (project_id, provider_id) REFERENCES providers(project_id, id),
            CHECK (provider_id IS NULL OR budget_id IS NOT NULL),
            CHECK (deposit = 0 OR provider_id IS NOT NULL),
            FOREIGN KEY (project_id, participant_id) REFERENCES participants(project_id, id),
            FOREIGN KEY (project_id, budget_id) REFERENCES budget(project_id, id),
            CHECK ((participant_id IS NULL) <> (budget_id IS NULL)),
            CHECK ((amount = base_amount AND rate_numerator IS NULL AND rate_denominator IS NULL AND published_on IS NULL)
                OR (rate_numerator IS NOT NULL AND rate_numerator > 0 AND rate_denominator IS NOT NULL AND rate_denominator > 0
                    AND paid_on IS NOT NULL AND published_on IS NOT NULL AND published_on <= paid_on))
        )");
        if ($legacy) {
            $db->exec("INSERT INTO movements (id, project_id, participant_id, budget_id, label, actor, paid_on,
                    amount, currency, base_amount, rate_numerator, rate_denominator, published_on, request_id)
                SELECT id, project_id, participant_id, budget_id, label, actor, paid_on,
                    amount, currency, chf, rate_scaled, CASE WHEN rate_scaled IS NOT NULL THEN 100000000 END,
                    published_on, request_id FROM movements_v1");
            if ($db->query('PRAGMA foreign_key_check')->fetch()) {
                throw new RuntimeException('Migration interrompue. Références invalides.');
            }
            $db->exec('DROP TABLE movements_v1');
        }
        $db->exec("CREATE INDEX movements_project ON movements(project_id, participant_id, budget_id);
            CREATE TRIGGER lock_base_currency BEFORE UPDATE OF base_currency ON projects
            WHEN NEW.base_currency <> OLD.base_currency AND EXISTS (SELECT 1 FROM movements WHERE project_id = OLD.id)
            BEGIN SELECT RAISE(ABORT, 'Devise de base verrouillée'); END");
    }
}
