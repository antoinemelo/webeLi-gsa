<?php
declare(strict_types=1);

function wholeUnits(int $cents, bool $input = false): string
{
    return units(roundedCents($cents), $input);
}

function tableAmount(int $cents, bool $round = false): string
{
    return units($round ? roundedCents($cents) : $cents, suffix: false);
}

function roundedCents(int $cents): int
{
    return intdiv($cents + ($cents < 0 ? -50 : 50), 100) * 100;
}

function units(int $cents, bool $input = false, bool $suffix = true): string
{
    $base = number_format(intdiv(abs($cents), 100), 0, '.', $input ? '' : "'");
    $fraction = abs($cents) % 100;
    return ($cents < 0 ? '−' : '') . $base . ($fraction ? sprintf('.%02d', $fraction) : ($input || !$suffix ? '' : '.-'));
}

trait Journal
{
    public const OPERATION_COLUMNS = ['name' => 'Qui', 'title' => 'Quoi', 'date' => 'Quand', 'amount' => 'Combien'];

    public function claims(int $id, int $person = 0): array
    {
        return array_column($this->query('SELECT d.* FROM debtor_documents d JOIN projects p ON p.id = d.project_id
            WHERE p.id = ? AND EXISTS (SELECT 1 FROM project_users a WHERE a.project_id = p.id AND a.user_id = ?)
              AND (d.participant_id = ? OR ? IS NULL)', [$id, $this->owner, $person, $person ?: null])->fetchAll(), null, 'id');
    }

    // One row per source document. The two balances and the budget reuse the same payments.
    public function journal(int|array $project, string $kind, string $party, int $item, string $term, int $page, int $size,
        string $order = 'date', bool $descending = true): array
    {
        $project = $this->readableProject($project);
        $id = $project['id'];
        $debtors = array_column($project['people'], null, 'id');
        $companies = $project['providers'];
        $items = array_column($project['items'], 'display_name', 'id');
        $sharing = $project['sharing'];
        $members = [0 => 'Projet'] + array_column($sharing['people'], 'name', 'id');
        $charge = self::DEBTORS[$project['debtors']][1];
        $quotesOnly = $kind === 'quote';
        $clientQuotes = $quotesOnly && str_starts_with($party, 'd');
        $providerQuotes = $quotesOnly && str_starts_with($party, 'c');
        $incoming = $quotesOnly ? [] : $this->matching($id, true);
        $outgoing = $quotesOnly ? ['bills' => []] : $this->matching($id, false);
        $numbers = $quotesOnly ? [] : $this->pieceNumbers($id);
        // Charger uniquement les références des justificatifs, jamais leur contenu.
        $attached = [];
        if (!$clientQuotes && in_array($project['role'], ['owner','admin'], true)) {
            $files = $this->query("SELECT 'quote' AS kind, q.id, a.mime FROM quotes q
                JOIN received_attachments a ON a.quote_id = q.id WHERE q.project_id = ?
                UNION ALL SELECT 'invoice', i.id, a.mime FROM invoices i
                JOIN received_attachments a ON a.invoice_id = i.id WHERE i.project_id = ?", [$id, $id]);
            foreach ($files as $file) {
                $attached[$file['kind']][$file['id']] = $file['mime'];
            }
        }
        $states = ['pending' => 'En attente', 'accepted' => 'Accepté', 'refused' => 'Refusé'];
        $today = Rates::today();
        $base = $project['base_currency'];
        $rates = null;
        $rows = [];
        $words = preg_split('/\s+/u', self::fold(trim($term)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $add = function (array $doc, string $type, string $title, string $who, string $link, string $state = '',
            string $details = '', array $people = []) use (&$rows, $debtors, $companies, $items, $party, $kind, $item, $words,
                $sharing, $numbers, $base, $today, &$rates) {
            $category = $doc['budget_id'] ?? $doc['income_budget_id'] ?? 0;
            $client = $debtors[$doc['participant_id'] ?? 0] ?? null;
            $company = $companies[$doc['provider_id'] ?? 0] ?? null;
            $key = $client ? 'd' . $client['id'] : ($company ? 'c' . $company['id'] : '');
            $matches = match ($kind) {
                '' => true,
                'entries' => !in_array($type, ['budget', 'quote'], true),
                'cost' => in_array($type, ['expense', 'payment'], true),
                'revenue' => in_array($type, ['income', 'receipt', 'manual'], true) && $category,
                'no-income-item' => $type === 'receipt' && !$category,
                'billed', 'charge' => $type === 'invoice',
                'shared' => $people !== [],
                default => $kind === $type,
            };
            $also = [];
            foreach ($people as $member) {
                $also[] = 'm' . $member;
                if ($person = $sharing['people'][$member]['participant_id'] ?? null) {
                    $also[] = 'd' . $person;
                }
            }
            $matchesParty = in_array($party, ['d', 'c'], true) ? str_starts_with($key, $party)
                : !$party || $key === $party || in_array($party, $also, true);
            if (!$matches || !$matchesParty || ($item && $item !== $category)) {
                return;
            }
            $label = $doc['label'] ?? '';
            $name = $who ?: ($client['name'] ?? $company['name'] ?? ($label ?: $items[$category] ?? ''));
            $due = $doc['due_on'] ?? '';
            $accountingDate = $type === 'invoice' ? ($doc['created_on'] ?? '') : '';
            $date = $type === 'invoice' ? $due : ($doc['paid_on'] ?? $doc['received_on'] ?? $doc['created_on'] ?? '');
            $invoiceStatus = null;
            if ($type === 'invoice') {
                $invoiceStatus = !$doc['open'] ? 'paid' : ($due && $due < $today ? 'overdue' : 'open');
                $state = $invoiceStatus === 'paid' ? 'Réglée'
                    : ($invoiceStatus === 'overdue' ? 'Échu' : 'Dû') . ' · ' . tableAmount($doc['open']);
            }
            $post = $items[$category] ?? '';
            $currency = $type === 'quote' ? $base : '';
            $amount = $doc['base_amount'] ?? $doc['amount'];
            $previousRate = false;
            if ($type === 'invoice' && isset($doc['rate_numerator'])) {
                $details = tableAmount($doc['original_amount']) . ' ' . $doc['currency']
                    . ' · Taux OFDF ' . Rates::display($doc['rate_numerator'], $doc['rate_denominator'])
                    . ' du ' . implode('.', array_reverse(explode('-', $doc['rate_valid_on'])));
            }
            if ($type === 'quote' && $doc['currency'] !== $base) {
                // La contre-valeur d’un devis reçu accepté est figée dans le budget.
                if (isset($doc['base_amount'])) {
                    $rate = ['numerator' => $doc['rate_numerator'], 'denominator' => $doc['rate_denominator'],
                        'valid_on' => $doc['rate_valid_on'] ?? $date];
                } else {
                    $rates ??= new Rates($this->db);
                    $rate = $rates->quotePair($date, $doc['currency'], $base);
                    $previousRate = $rate && $rate['valid_on'] !== $date;
                    $amount = $rate ? Rates::inBase($doc['amount'], $rate) : null;
                }
                $details = $rate
                    ? 'Taux OFDF ' . Rates::display($rate['numerator'], $rate['denominator'])
                        . ' du ' . implode('.', array_reverse(explode('-', $rate['valid_on'])))
                    : 'Cours OFDF indisponible';
            }
            $prefix = match ($type) {
                'invoice' => $client ? 'd' : 'f', 'settlement' => 's', 'manual' => 'j', 'opening' => 'o', 'budget', 'quote' => '', default => 'm',
            };
            $number = $type === 'quote' ? $doc['id'] : ($numbers[$prefix . $doc['id']] ?? null);
            if ($words) {
                $search = self::fold(implode(' ', [$amount === null ? '' : wholeUnits($amount), $title, $name, $label, $post, $state, $details, $number ? '#' . $number : '', $date, $currency,
                    $accountingDate, implode('.', array_reverse(explode('-', $accountingDate))),
                    isset($doc['original_amount']) ? units($doc['original_amount'], true) : '',
                    implode('.', array_reverse(explode('-', $date))), $doc['currency'] ?? '', units($doc['amount'], true),
                    $amount === null ? '' : units($amount, true), $amount === null ? '' : wholeUnits($amount, true)]));
                foreach ($words as $word) {
                    if (!str_contains($search, str_replace(',', '.', $word))) {
                        return;
                    }
                }
            }
            $edit = ($client['archived'] ?? $company['archived'] ?? false) ? '' : $link;
            $info = $client['public_info'] ?? $company['public_info'] ?? '';
            $rows[] = compact('type', 'title', 'name', 'date', 'due', 'accountingDate', 'label', 'amount', 'currency', 'state', 'invoiceStatus', 'details', 'post', 'edit', 'info', 'previousRate')
                + ['id' => $doc['id'], 'key' => $key, 'category' => $category, 'number' => $number,
                    'assigned' => $doc['assigned'] ?? false, 'decision' => $type === 'quote' ? $doc['status'] : null,
                    'source' => $link, 'attachmentMime' => $doc['attachmentMime'] ?? null]
                + ($type === 'quote' ? ['original_amount' => $doc['amount'], 'original_currency' => $doc['currency']] : []);
        };
        foreach ($project['items'] as $row) {
            foreach ($row['forecasts'] as $forecast) {
                $interval = $forecast['starts_on'] ? implode('.', array_reverse(explode('-', $forecast['starts_on'])))
                    . ' – ' . implode('.', array_reverse(explode('-', $forecast['ends_on']))) : '';
                $add(['id' => $forecast['id'], 'budget_id' => $row['id'], 'created_on' => $forecast['created_on'],
                    'amount' => Budget::sign($row['kind']) * $forecast['planned']], 'budget', 'Budget', $row['display_name'],
                    'budget-item&target=' . $row['id'] . '&budget=' . $project['version']['id'] . '&forecast=' . $forecast['id'],
                    Budget::typeLabel($project['budget_types'], $row['type_number'])
                        . (Budget::sign($row['kind']) < 0 ? ' · Poste négatif' : ''), $interval);
            }
        }
        foreach ($kind === 'invoice' || $clientQuotes ? [] : $this->quotes($id, provider: $providerQuotes ? (int) substr($party, 1) : 0) as $row) {
            $row['attachmentMime'] = $attached['quote'][$row['id']] ?? null;
            $add($row, 'quote', 'Devis reçu', '', 'quote&doc=' . $row['id'], $states[$row['status']]);
        }
        foreach ($outgoing['bills'] as $row) {
            $row['attachmentMime'] = $attached['invoice'][$row['id']] ?? null;
            $row['budget_id'] ??= $companies[$row['provider_id']]['budget_id'];
            $add($row, 'invoice', 'Facture reçue', '', 'invoice&provider=' . $row['provider_id'] . '&doc=' . $row['id']);
        }
        $sources = array_column($project['items'], 'id', 'source');
        foreach ($providerQuotes ? [] : $this->claims($id, $clientQuotes ? (int) substr($party, 1) : 0) as $row) {
            if ($quotesOnly && $row['kind'] !== 'quote') continue;
            $type = $row['kind'] === 'quote' ? 'quote' : 'invoice';
            if ($type === 'quote') {
                $row['budget_id'] = $row['income_budget_id'] ?? $sources['called'] ?? null;
            } else {
                $row['open'] = $incoming['bills'][$row['id']]['open'];
            }
            if (isset($sources['called']) && $type === 'invoice' && $incoming['bills'][$row['id']]['called'] && !$debtors[$row['participant_id']]['archived']) {
                $row['budget_id'] = $sources['called'];
            }
            $title = $type === 'quote' ? 'Devis émis' : 'Facture émise';
            $state = $type === 'quote' ? $states[$row['status']] : '';
            $add($row, $type, $title, '', 'claim&person=' . $row['participant_id'] . '&doc=' . $row['id'], $state,
                $row['kind'] === 'initial' ? $charge . ' initiale' : '');
        }
        $kinds = array_column($project['items'], 'kind', 'id');
        // Devis et factures ne contiennent ni mouvements ni règlements.
        $onlyDocuments = in_array($kind, ['invoice', 'quote'], true);
        $movements = $onlyDocuments ? [] : $this->query('SELECT * FROM movements WHERE project_id = ? ORDER BY id DESC', [$id]);
        foreach ($movements as $row) {
            $row['budget_kind'] = $kinds[$row['budget_id']] ?? null;
            $movementPage = Budget::movementPage($row);
            $receipt = (bool) $row['participant_id'];
            $type = $receipt ? 'receipt' : ($row['provider_id'] ? 'payment' : 'expense');
            $title = $receipt ? 'Encaissement' : ($row['provider_id'] ? 'Versement' : 'Dépense');
            if ($movementPage === 'budget-flow') {
                $type = $row['budget_kind'];
                $title = Budget::TYPES[$type];
                if (in_array(Budget::group($type), ['asset', 'liability'], true)) {
                    $title .= Budget::incoming($type, (bool) $row['reversal']) ? ' · entrée' : ' · sortie';
                }
            }
            $extra = $row['deposit'] ? ['Acompte'] : [];
            if ($row['discount_amount']) {
                $extra[] = ($receipt ? 'Réduction accordée ' : 'Réduction obtenue ') . tableAmount($row['discount_amount'])
                    . ($row['discount_item'] ? ' · ' . $items[$row['discount_item']] : '');
            }
            if ($row['exchange_difference']) $extra[] = 'Variation de change ' . tableAmount($row['exchange_difference']);
            if ($receipt && $row['label'] === 'Participation') {
                $row['label'] = $charge;
            }
            $book = $receipt ? $incoming : $outgoing;
            $links = $book['links'][$row['id']] ?? [];
            $row['assigned'] = (bool) $links;
            if ($receipt) $row['income_budget_id'] ??= $sources['called'] ?? null;
            // Une pièce peut concerner à la fois le poste saisi et un compte automatique.
            if ($receipt && $row['unassigned'] && $item === ($sources['unapplied'] ?? null)) {
                $row['budget_id'] = $item;
            } elseif ($row['provider_id'] && $item === ($sources['prepaid'] ?? null) && array_sum($links) < $row['settled_amount']) {
                $row['budget_id'] = $item;
            }
            foreach ($links as $number => $paid) {
                $bill = $book['bills'][$number];
                $piece = $numbers[($receipt ? 'd' : 'f') . $number];
                $extra[] = 'Facture #' . $piece . ($bill['label'] ? ' · ' . $bill['label'] : '')
                    . (count($links) > 1 ? ' · ' . tableAmount($paid) : '');
            }
            $people = [];
            if ($row['payer_id']) {
                $people[] = $row['payer_id'];
                $extra[] = 'Avancé par ' . $members[$row['payer_id']];
                foreach ($sharing['parts'][$row['id']] ?? [] as $member => $part) {
                    $people[] = $member;
                    $extra[] = $members[$member] . ' · ' . tableAmount($part);
                }
            }
            $state = $links ? 'Lettré' : ($receipt || $row['provider_id'] ? 'Non affecté' : '');
            $add($row, $type, $title, '', $movementPage . '&doc=' . $row['id'], $state,
                implode(' · ', $extra), $people);
        }
        $opening = $project['opening'];
        if (!$onlyDocuments && $opening['balances']) {
            $details = [];
            foreach (Chart::accounts($project) as $key => $account) {
                if (!isset($opening['balances'][$key])) continue;
                if ($item && $account['item'] === $item) $opening['budget_id'] = $item;
                $balance = $opening['balances'][$key];
                $details[] = $account['label'] . ' · ' . tableAmount(abs($balance)) . ($balance > 0 ? ' D' : ' C');
            }
            $add($opening, 'opening', 'Ouverture', 'Soldes initiaux', 'settings&report=plan', '', implode(' · ', $details));
        }
        if (!$onlyDocuments && $project['manual']) {
            $accounts = Chart::accounts($project);
            foreach ($project['manual'] as $row) {
                $debit = $accounts[$row['debit']];
                $credit = $accounts[$row['credit']];
                $row['budget_id'] = $item && $item === $credit['item'] ? $item : ($debit['item'] ?? $credit['item']);
                if ($kind === 'revenue') {
                    $other = $row['debit'] === 'cash' ? $credit : ($row['credit'] === 'cash' ? $debit : null);
                    if (($other['family'] ?? null) !== 'income') continue;
                    $row['budget_id'] = $other['item'];
                }
                $link = 'documents&report=journal&entry=j' . $row['id'] . '&start=' . $row['paid_on'] . '&end=' . $row['paid_on'];
                $add($row, 'manual', 'Écriture manuelle', $row['label'], $link, '',
                    'Débit · ' . $debit['label'] . ' · Crédit · ' . $credit['label']);
            }
        }
        foreach ($sharing['settlements'] as $row) {
            $from = (int) $row['sender'];
            $to = (int) $row['recipient'];
            $add($row, 'settlement', 'Remboursement', $members[$from] . ' → ' . $members[$to],
                'settlement&doc=' . $row['id'], '', '', array_filter([$from, $to]));
        }
        // Trier toutes les opérations filtrées avant de découper la liste en pages.
        usort($rows, static function ($a, $b) use ($order, $descending) {
            if ($order === 'date' && ($a['date'] === '') !== ($b['date'] === '')) {
                return $a['date'] === '' ? 1 : -1;
            }
            if ($order === 'amount' && ($a['amount'] === null) !== ($b['amount'] === null)) {
                return $a['amount'] === null ? 1 : -1;
            }
            $comparison = match ($order) {
                'name' => strnatcasecmp(self::fold($a['name']), self::fold($b['name'])),
                'title' => strnatcasecmp(self::fold($a['title']), self::fold($b['title'])) ?: ($a['number'] <=> $b['number']),
                'amount' => $a['amount'] <=> $b['amount'],
                default => $a['date'] <=> $b['date'],
            };
            return ($descending ? -$comparison : $comparison)
                ?: ([$b['date'], $b['number'], $b['id']] <=> [$a['date'], $a['number'], $a['id']]);
        });
        $count = count($rows);
        $size = in_array($size, self::SIZES, true) ? $size : self::PAGE_SIZE;
        $page = $size ? max(1, min($page, (int) ceil($count / $size))) : 1;
        return ['count' => $count, 'page' => $page, 'more' => $size && $count > $page * $size,
            'rows' => $size ? array_slice($rows, ($page - 1) * $size, $size) : $rows];
    }
}
