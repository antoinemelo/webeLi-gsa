<?php
declare(strict_types=1);

trait Matching
{
    // A selected bill has priority. Only automatic payments are distributed over the remaining balances.
    public function matching(int $id, bool $income, int $exclude = 0): array
    {
        $party = $income ? 'participant_id' : 'provider_id';
        $column = $income ? 'claim_id' : 'invoice_id';
        $table = $income ? 'debtor_documents' : 'invoices';
        $filter = $income ? "AND d.kind <> 'quote'" : '';
        $rows = $this->query("SELECT d.* FROM $table d JOIN projects p ON p.id = d.project_id
            WHERE d.project_id = ? AND EXISTS (SELECT 1 FROM project_users a WHERE a.project_id = p.id AND a.user_id = ?) $filter
            ORDER BY d.due_on IS NULL, d.due_on, d.id", [$id, $this->owner])->fetchAll();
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
        $payments = $this->query("SELECT m.id, m.$party AS party, m.$column AS bill, m.base_amount, m.income_budget_id
            FROM movements m JOIN projects p ON p.id = m.project_id
            WHERE m.project_id = ? AND EXISTS (SELECT 1 FROM project_users a WHERE a.project_id = p.id AND a.user_id = ?) AND m.$party IS NOT NULL AND m.unassigned = 0 AND m.id <> ?
            ORDER BY m.$column IS NULL, m.id", [$id, $this->owner, $exclude]);
        $positions = [];
        foreach ($payments as $payment) {
            $who = $payment['party'];
            $left = $payment['base_amount'];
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

    private function checkMatch(int $id, bool $income, int $target, ?int $provider, string $match, int $exclude = 0): void
    {
        if (in_array($match, ['auto', 'none'], true)) {
            return;
        }
        $bill = $this->matching($id, $income, $exclude)['bills'][(int) $match] ?? null;
        if (!$bill || (string) $bill['id'] !== $match || ($income ? $bill['participant_id'] !== $target
            : $bill['provider_id'] !== $provider || ($bill['budget_id'] && $bill['budget_id'] !== $target))) {
            throw new DomainException('Vérifiez la facture, la fiche et le poste du budget.');
        }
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
