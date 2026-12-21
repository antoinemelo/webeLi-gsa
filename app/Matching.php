<?php
declare(strict_types=1);

final class PaymentGap extends DomainException
{
    public function __construct(public readonly int $due, public readonly int $paid, public readonly string $snapshot,
        string $reason = '')
    {
        parent::__construct($reason);
    }
}

trait Matching
{
    // A selected bill has priority. Only automatic payments are distributed over the remaining balances.
    public function matching(int $id, bool $income, int $exclude = 0, int $actor = 0): array
    {
        $party = $income ? 'participant_id' : 'provider_id';
        $column = $income ? 'claim_id' : 'invoice_id';
        $table = $income ? 'debtor_documents' : 'invoices';
        $filter = $income ? "AND d.kind <> 'quote'" : '';
        // Le lettrage est indépendant pour chaque tiers. Limiter les deux lectures ensemble.
        $billFilter = $actor ? "AND d.$party = ?" : '';
        $paymentFilter = $actor ? "AND m.$party = ?" : '';
        $scope = $actor ? [$actor] : [];
        $rows = $this->query("SELECT d.* FROM $table d JOIN projects p ON p.id = d.project_id
            WHERE d.project_id = ? AND EXISTS (SELECT 1 FROM project_users a WHERE a.project_id = p.id AND a.user_id = ?) $filter $billFilter
            ORDER BY d.due_on IS NULL, d.due_on, d.id", [$id, $this->owner, ...$scope])->fetchAll();
        $bills = $links = $queues = [];
        foreach ($rows as $row) {
            if ($income) $row['called'] = $row['amount'];
            // Les versements et tous les soldes du lettrage sont en devise de base.
            if (!$income && isset($row['base_amount'])) {
                $row['original_amount'] = $row['amount'];
                $row['amount'] = $row['base_amount'];
            }
            $bills[$row['id']] = $row + ['open' => $row['amount']];
            $queues[$row[$party]][] = $row['id'];
        }
        $payments = $this->query("SELECT m.id, m.$party AS party, m.$column AS bill, m.settled_amount, m.income_budget_id,
                m.discount_amount, m.exchange_difference
            FROM movements m JOIN projects p ON p.id = m.project_id
            WHERE m.project_id = ? AND EXISTS (SELECT 1 FROM project_users a WHERE a.project_id = p.id AND a.user_id = ?) AND m.$party IS NOT NULL AND m.unassigned = 0 AND m.id <> ?
            $paymentFilter ORDER BY m.$column IS NULL, m.id", [$id, $this->owner, $exclude, ...$scope]);
        $positions = [];
        foreach ($payments as $payment) {
            $who = $payment['party'];
            $left = $payment['settled_amount'];
            $direct = $payment['bill'];
            $positions[$who] ??= 0;
            while ($left > 0) {
                $key = $direct ?? $queues[$who][$positions[$who]] ?? null;
                if (!$key) {
                    break; // e.g. a deposit before the first bill
                }
                if (!isset($bills[$key]) || $bills[$key][$party] !== $who || ($direct && $left > $bills[$key]['open'])) {
                    throw new DomainException('Le paiement affecté dépasse le solde de cette facture ou concerne une autre fiche.');
                }
                $part = min($left, $bills[$key]['open']);
                if ($part) {
                    $links[$payment['id']][$key] = $part;
                    $bills[$key]['open'] -= $part;
                    if ($direct) {
                        $bills[$key]['discount'] = ($bills[$key]['discount'] ?? 0) + $payment['discount_amount'];
                        $bills[$key]['exchange'] = ($bills[$key]['exchange'] ?? 0) + $payment['exchange_difference'];
                    }
                    // Seule la part lettrée sur un autre revenu quitte le compte automatique.
                    if ($income && $payment['income_budget_id']) $bills[$key]['called'] -= $part;
                    $left -= $part;
                }
                if (!$direct && !$bills[$key]['open']) {
                    ++$positions[$who];
                }
            }
        }
        return ['bills' => $bills, 'links' => $links];
    }

    public static function invoiceAging(array $bills, string $today): array
    {
        $day = new DateTimeImmutable($today);
        $groups = [];
        // Les factures du lettrage sont déjà triées par échéance, les plus anciennes en premier.
        foreach ($bills as $bill) {
            if (!$bill['open']) continue;
            $due = $bill['due_on'];
            $days = $due && $due < $today ? $day->diff(new DateTimeImmutable($due))->days : 0;
            $period = match (true) {
                !$due => 'Sans échéance',
                $due > $today => 'À échoir',
                $due === $today => 'Échéance aujourd’hui',
                $days <= 30 => 'Retard de 1 à 30 jours',
                $days <= 60 => 'Retard de 31 à 60 jours',
                $days <= 90 => 'Retard de 61 à 90 jours',
                default => 'Retard de plus de 90 jours',
            };
            $groups[$period][] = $bill;
        }
        return $groups;
    }

    public function paymentHistory(int $id, bool $income, int $actor): array
    {
        $match = $this->matching($id, $income, actor: $actor);
        $payments = $this->payments($id, $actor, $income);
        usort($payments, static fn ($a, $b) => [$a['paid_on'], $a['id']] <=> [$b['paid_on'], $b['id']]);
        $balances = array_column($match['bills'], 'amount', 'id');
        foreach ($payments as $i => $payment) {
            $parts = [];
            $remaining = $payment['base_amount'];
            foreach ($match['links'][$payment['id']] ?? [] as $bill => $settled) {
                // Une réduction ou un écart de change ne s'applique qu'à une facture désignée.
                $paid = $settled - $payment['discount_amount'] - $payment['exchange_difference'];
                $remaining -= $paid;
                $balances[$bill] -= $settled;
                $parts[] = ['bill' => $bill, 'paid' => $paid, 'balance' => $balances[$bill]];
            }
            if ($remaining) $parts[] = ['bill' => null, 'paid' => $remaining, 'balance' => null];
            $payments[$i]['allocations'] = $parts;
        }
        return array_reverse($payments);
    }

    private function checkMatch(int $id, bool $income, int $target, ?int $provider, string $match, int $exclude = 0): ?array
    {
        if (in_array($match, ['auto', 'none'], true)) {
            return null;
        }
        $bill = $this->matching($id, $income, $exclude)['bills'][(int) $match] ?? null;
        if (!$bill || (string) $bill['id'] !== $match || ($income ? $bill['participant_id'] !== $target
            : $bill['provider_id'] !== $provider || ($bill['budget_id'] && $bill['budget_id'] !== $target))) {
            throw new DomainException('Vérifiez la facture, la fiche et le poste du budget.');
        }
        return $bill;
    }

    public static function discountAccounts(array $project, bool $income): array
    {
        $choices = [];
        foreach (Chart::accounts($project) as $key => $account) {
            if ($key === ($income ? 'discount_granted' : 'discount_received')
                || (is_int($key) && in_array($account['family'], ['income','expense'], true))) {
                $choices[$key] = $account['label'];
            }
        }
        return $choices;
    }

    // Le solde est relu sous verrou, après conversion et hors paiement en cours de correction.
    private function paymentAdjustment(int $id, bool $income, ?array $bill, int $paid, ?array $original, ?array $choice): array
    {
        $none = [0, null, 0];
        if (!$bill) return $none;
        $due = $bill['open'];
        if (!$due) throw new DomainException('Cette facture est déjà réglée.');
        if ($paid === $due) {
            if (!empty($choice['snapshot'])) throw new DomainException('Le paiement correspond maintenant au solde. Vérifiez le montant et enregistrez à nouveau.');
            return $none;
        }
        // Les écritures internes et les anciens imports n'imputent jamais un écart automatiquement.
        if ($choice === null) {
            if (!empty($original['discount_amount']) || !empty($original['exchange_difference'])) {
                if ($original['base_amount'] !== $paid || $original['match'] !== (string) $bill['id']) {
                    throw new DomainException('Corrigez ce règlement dans Opérations pour vérifier l’écart.');
                }
                return [$original['discount_amount'], $original['discount_item'], $original['exchange_difference']];
            }
            return $none;
        }
        $snapshot = implode('-', [$income ? 'd' : 'f', $bill['id'], $due, $paid]);
        if (($choice['snapshot'] ?? '') !== $snapshot) {
            throw new PaymentGap($due, $paid, $snapshot, empty($choice['snapshot']) ? '' : 'Le solde ou le paiement a changé. Vérifiez l’écart.');
        }
        $discount = 0;
        $item = null;
        try {
            if (($choice['partial'] ?? '') === 'yes' && $paid < $due) return $none;
            if (($choice['partial'] ?? '') !== 'no') throw new DomainException('Précisez si ce paiement est partiel.');
            if (($choice['reduction'] ?? '') === 'yes') {
                $discount = self::cents($choice['discount'] ?? '');
                if ($discount >= $due) throw new DomainException('La réduction doit être inférieure au solde de la facture.');
                $account = $choice['account'] ?? '';
                if (!isset(self::discountAccounts($this->read($id), $income)[$account])) {
                    throw new DomainException('Choisissez un compte de réduction du projet.');
                }
                $item = (int) $account ?: null;
            } elseif (($choice['reduction'] ?? '') !== 'no') {
                throw new DomainException('Précisez si une réduction s’applique.');
            }
        } catch (DomainException $e) {
            throw new PaymentGap($due, $paid, $snapshot, $e->getMessage());
        }
        return [$discount, $item, $due - $paid - $discount];
    }

    public function movement(int $id, int $doc): array
    {
        $row = $this->query('SELECT m.*, b.kind AS budget_kind FROM movements m JOIN projects p ON p.id = m.project_id
            LEFT JOIN budget b ON m.budget_id = b.id
            WHERE EXISTS (SELECT 1 FROM project_users a WHERE a.project_id = p.id AND a.user_id = ?) AND p.id = ? AND m.id = ?', [$this->owner, $id, $doc])->fetch();
        if (!$row) {
            throw new DomainException('Mouvement introuvable.');
        }
        $row['match'] = $row['unassigned'] ? 'none' : (string) ($row['claim_id'] ?? $row['invoice_id'] ?? 'auto');
        $row['parts'] = $this->query('SELECT member_id, amount FROM expense_shares WHERE project_id = ? AND movement_id = ?',
            [$id, $doc])->fetchAll(PDO::FETCH_KEY_PAIR);
        return $row;
    }
}
