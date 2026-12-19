<?php
declare(strict_types=1);

final class Budget
{
    public const DEFAULTS = [
        1 => ['name' => 'Actifs', 'family' => 'asset', 'negative' => 1],
        2 => ['name' => 'Passifs', 'family' => 'liability', 'negative' => 1],
        3 => ['name' => 'Revenu', 'family' => 'income', 'negative' => 1],
        4 => ['name' => 'Charge de vente', 'family' => 'expense', 'negative' => 1],
        5 => ['name' => 'Salaire', 'family' => 'expense', 'negative' => 1],
        6 => ['name' => 'Charge d’exploitation', 'family' => 'expense', 'negative' => 1],
        7 => ['name' => 'Charges annexes', 'family' => 'expense', 'negative' => 1],
        8 => ['name' => 'Impôts et charges extraordinaires', 'family' => 'expense', 'negative' => 1],
        9 => ['name' => 'Clôture et hors comptabilité', 'family' => 'offbook', 'negative' => 0],
    ];
    public const BEHAVIORS = ['asset' => 'Actif (+/−)', 'liability' => 'Passif (−/+)',
        'income' => 'Revenu (−/+)', 'expense' => 'Charge (+/−)', 'offbook' => 'Hors comptabilité'];
    public const TYPES = [
        'expense' => 'Charge', 'expense_negative' => 'Charge négative',
        'income' => 'Revenu', 'income_negative' => 'Revenu négatif',
        'asset' => 'Actif', 'asset_negative' => 'Actif négatif',
        'liability' => 'Passif', 'liability_negative' => 'Passif négatif',
        'offbook' => 'Hors comptabilité', 'offbook_negative' => 'Hors comptabilité · négatif',
    ];
    public const GROUPS = ['income' => 'Revenus', 'expense' => 'Charges', 'asset' => 'Actif', 'liability' => 'Passif', 'offbook' => 'Hors comptabilité'];
    public const FLOWS = ['income', 'income_negative', 'expense_negative', 'asset', 'asset_negative', 'liability', 'liability_negative'];
    public const SOURCES = ['cash' => 'Liquidités disponibles', 'receivables' => 'Créances ouvertes',
        'prepaid' => 'Versements non affectés', 'unapplied' => 'Encaissements non affectés',
        'payables' => 'Dettes ouvertes', 'movements' => 'Mouvements du poste'];

    public static function sourceLabel(string $source, string $debtors): string
    {
        return $source === 'called' ? Projects::DEBTORS[$debtors][1] . 's' : self::SOURCES[$source];
    }

    public static function sources(string $kind): array
    {
        return match ($kind) {
            'asset' => ['cash', 'receivables', 'prepaid', 'movements'],
            'liability' => ['movements', 'payables', 'unapplied'],
            'income' => ['movements', 'called'],
            default => ['movements'],
        };
    }

    public static function group(string $kind): string
    {
        return explode('_', $kind)[0];
    }

    public static function sign(string $kind): int
    {
        return str_ends_with($kind, '_negative') ? -1 : 1;
    }

    public static function defaultNumber(array $types, string $kind): int
    {
        foreach ([6, ...array_keys($types)] as $number) {
            if ($types[$number]['family'] === self::group($kind)
                && ($types[$number]['negative'] || self::sign($kind) > 0)) {
                return $number;
            }
        }
        return 0;
    }

    public static function typeLabel(array $types, int $number): string
    {
        return isset($types[$number]) ? ($types[$number]['prefix'] ?? $number) . '. ' . $types[$number]['name'] : 'Comptes du projet';
    }

    public static function ordered(array $sections, array $types): array
    {
        uksort($sections, static fn ($a, $b) => ($types[$a]['prefix'] ?? $a) <=> ($types[$b]['prefix'] ?? $b));
        return $sections;
    }

    public static function sections(array $budget, array $types = []): array
    {
        $sections = [];
        foreach ($budget as $family => $group) {
            foreach ($group['rows'] as $item) {
                $number = $item['type_number'];
                $sections[$number] ??= ['family' => $family, 'rows' => [], 'planned' => 0, 'actual' => 0, 'quoted' => 0, 'reserved' => 0];
                $sections[$number]['rows'][] = $item;
                $sections[$number]['planned'] += $item['target'];
                foreach (['actual', 'quoted', 'reserved'] as $key) {
                    $sections[$number][$key] += $item[$key];
                }
            }
        }
        foreach ($sections as &$section) {
            usort($section['rows'], static fn ($a, $b) => ($a['code'] ?: PHP_INT_MAX) <=> ($b['code'] ?: PHP_INT_MAX));
        }
        return self::ordered($sections, $types);
    }

    public static function incoming(string $kind, bool $reversal = false): bool
    {
        return in_array($kind, ['income', 'expense_negative', 'liability', 'asset_negative'], true) !== $reversal;
    }

    public static function groupedSections(array $budget, array $groups): array
    {
        $rows = [];
        foreach ($budget as $family => $section) {
            foreach ($section['rows'] as $row) {
                $rows[Chart::key($row)] = $row;
            }
        }
        $sections = [];
        foreach (Chart::blocks($rows, $groups, includeOthers: false) as $block) {
            $families = [];
            foreach ($block['rows'] as $row) {
                $families[self::group($row['kind'])][] = $row;
            }
            foreach ($families as $family => $lines) {
                usort($lines, static fn ($a, $b) => ($a['code'] ?: PHP_INT_MAX) <=> ($b['code'] ?: PHP_INT_MAX));
                $sections[] = ['family' => $family, 'rows' => $lines,
                    'title' => $block['title'] . (count($families) > 1 ? ' · ' . self::GROUPS[$family] : ''),
                    'planned' => array_sum(array_column($lines, 'target')), 'actual' => array_sum(array_column($lines, 'actual')),
                    'quoted' => array_sum(array_column($lines, 'quoted')), 'reserved' => array_sum(array_column($lines, 'reserved'))];
            }
        }
        return $sections;
    }

    public static function movementPage(array $row): string
    {
        return $row['participant_id'] ? 'receive' : ($row['budget_kind'] === 'expense' ? 'spend' : 'budget-flow');
    }

    public static function items(array $project, string $kind): array
    {
        return array_filter($project['items'], static fn ($item) => $item['kind'] === $kind && $item['source'] === 'movements');
    }

    public static function manualBalances(array $lines): array
    {
        $nets = $cashFlows = [];
        foreach ($lines as $line) {
            $debit = $line['debit'];
            $credit = $line['credit'];
            $amount = $line['amount'];
            $nets[$debit] = ($nets[$debit] ?? 0) + $amount;
            $nets[$credit] = ($nets[$credit] ?? 0) - $amount;
            if ($debit === 'cash' || $credit === 'cash') {
                $other = $debit === 'cash' ? $credit : $debit;
                $cashFlows[$other] = ($cashFlows[$other] ?? 0) + ($debit === 'cash' ? $amount : -$amount);
            }
        }
        return [$nets, $cashFlows];
    }

    public static function totals(array $items, int $openingCash, array $balances, array $nets, array $cashFlows): array
    {
        // A linked budget line reflects an existing balance, never a second posting.
        $cash = $openingCash;
        foreach ($items as $item) {
            if ($item['source'] === 'movements' && self::group($item['kind']) !== 'offbook') {
                $cash += (self::incoming($item['kind']) ? 1 : -1) * ($item['spent'] - $item['allocated']);
            }
        }
        $cash = $balances['cash'] ?? $cash;
        $balances['cash'] = $cash;
        // Un encaissement de débiteur revient à un seul poste, même sans lettrage.
        $participations = $balances['received'] - array_sum(array_column($items, 'allocated'));
        $groups = array_fill_keys(array_keys(self::GROUPS), [
            'rows' => [], 'planned' => 0, 'actual' => 0, 'direct' => 0, 'reserved' => 0,
        ]);
        foreach ($items as $item) {
            $kind = $item['kind'];
            $group = self::group($kind);
            $sign = self::sign($kind);
            $item['target'] = $sign * ($item['planned'] ?? 0);
            $movement = $sign * $item['spent'];
            if ($item['source'] === 'movements') {
                // Le compte de résultat conserve aussi les écritures sans mouvement de liquidités.
                $item['spent'] += (self::incoming($kind) ? -1 : 1) * ($nets[$item['id']] ?? 0);
            }
            $item['actual'] = match (true) {
                $group === 'income' => ($item['source'] === 'called' ? $participations : $movement)
                    + ($cashFlows[Chart::key($item)] ?? 0),
                $item['source'] === 'movements' => $sign * $item['spent'],
                default => $balances[$item['source']],
            };
            $groups[$group]['rows'][] = $item;
            $groups[$group]['planned'] += $item['target'];
            $groups[$group]['actual'] += $item['actual'];
            $groups[$group]['direct'] += $sign * ($item['spent'] - $item['allocated']);
            $groups[$group]['reserved'] += $item['reserved'];
        }
        return [$groups, $cash];
    }
}
