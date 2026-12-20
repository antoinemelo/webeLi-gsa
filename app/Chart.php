<?php
declare(strict_types=1);

final class Chart
{
    public static function key(array $item): int|string
    {
        return $item['source'] === 'movements' ? $item['id'] : $item['source'];
    }

    public static function label(string $code, string $name): string
    {
        return $code === '' ? $name : "$code · $name";
    }

    public static function number(string $value): string
    {
        $code = trim($value);
        if ($code !== '' && !preg_match('/^[1-9][0-9]{0,11}$/D', $code)) {
            throw new DomainException('Un numéro de compte comporte de 1 à 12 chiffres et commence par 1 à 9.');
        }
        return $code;
    }

    public static function typeFor(string $code, array $types): int
    {
        $best = $length = 0;
        foreach ($types as $key => $type) {
            $prefix = (string) ($type['prefix'] ?? $key);
            if (strlen($prefix) > $length && str_starts_with($code, $prefix)) {
                $best = $key;
                $length = strlen($prefix);
            }
        }
        return $best;
    }

    // The plan and trial balance share one account for each linked balance.
    public static function accounts(array $project): array
    {
        $types = $project['budget_types'];
        $asset = Budget::defaultNumber($types, 'asset');
        $liability = Budget::defaultNumber($types, 'liability');
        $income = Budget::defaultNumber($types, 'income');
        $accounts = [
            'cash' => [$asset, 'Liquidités disponibles'],
            'receivables' => [$asset, 'Créances ouvertes'],
            'prepaid' => [$asset, Budget::SOURCES['prepaid']],
            'payables' => [$liability, 'Factures à payer'],
            'unapplied' => [$liability, Budget::SOURCES['unapplied']],
            'called' => [$income, Budget::sourceLabel('called', $project['debtors'])],
            'shared' => [Budget::defaultNumber($types, 'expense'), 'Frais pris en charge par le groupe'],
            'discount_granted' => [Budget::defaultNumber($types, 'expense'), 'Réductions accordées'],
            'discount_received' => [$income, 'Réductions obtenues'],
            'exchange' => [$income, 'Variation de change'],
        ];
        foreach ($project['sharing']['people'] as $person) {
            $position = $person['project'] - ($project['manual_net']['advance' . $person['id']] ?? 0);
            $accounts['advance' . $person['id']] = [$position < 0 ? $asset : $liability, 'Avances · ' . $person['name']];
        }
        foreach ($project['items'] as $item) {
            $accounts[self::key($item)] = [$item['type_number'], $item['name'], $item['id']];
        }
        $rows = [];
        foreach ($accounts as $key => $account) {
            [$number, $name] = $account;
            $code = $project['codes'][$key] ?? '';
            $fallback = match ($key) {
                'cash','receivables','prepaid' => 'asset', 'called','discount_received','exchange' => 'income',
                'shared','discount_granted' => 'expense',
                'payables','unapplied' => 'liability', default => 'liability',
            };
            $rows[$key] = ['name' => $name, 'type' => $number, 'family' => $types[$number]['family'] ?? $fallback,
                'item' => $account[2] ?? null, 'code' => $code, 'label' => self::label($code, $name)];
        }
        uasort($rows, static fn ($a, $b) => [$a['code'] === '', (int) $a['code'], $a['type']]
            <=> [$b['code'] === '', (int) $b['code'], $b['type']]);
        return $rows;
    }

    public static function openingSign(string $family): int
    {
        return $family === 'liability' ? -1 : 1;
    }

    public static function parseAccount(string $line, int $i, array $names): array
    {
        if (!preg_match('/^([1-9][0-9]{0,11})?\s*[-–]\s*(.+)$/uD', $line, $match)) {
            throw new DomainException("Comptes, ligne $i. Utilisez la forme « 1000 - Liquidité : 500 ».");
        }
        [, $code, $name] = $match;
        $initial = null;
        $colon = strrpos($name, ':');
        // Préserver les anciens libellés contenant déjà deux-points.
        if ($colon !== false && !isset($names[mb_strtolower($name)])) {
            $input = trim(substr($name, $colon + 1));
            $name = rtrim(substr($name, 0, $colon));
            $negative = preg_match('/^[-−]/u', $input);
            $value = preg_replace('/^[-−+]\s*/u', '', $input);
            try {
                $initial = preg_match('/^0+(?:[.,]0{1,2}|\.-)?$/D', $value) ? 0 : Projects::cents($value) * ($negative ? -1 : 1);
            } catch (DomainException) {
                throw new DomainException("Comptes, ligne $i. Vérifiez le solde initial après « : ».");
            }
        }
        if ($name === '' || mb_strlen($name) > 100) {
            throw new DomainException("Comptes, ligne $i. Indiquez un nom de 1 à 100 caractères.");
        }
        return [$code, $name, $initial];
    }

    public static function text(array $accounts, array $balances = []): string
    {
        $lines = [];
        foreach ($accounts as $key => $row) {
            if ($row['item']) {
                $line = ltrim($row['code'] . ' - ' . $row['name']);
                if (isset($balances[$key])) {
                    $line .= ' : ' . units($balances[$key] * self::openingSign($row['family']), true);
                }
                $lines[] = $line;
            }
        }
        return implode("\n", $lines);
    }

    public static function revision(array $project): string
    {
        return hash('sha256', serialize([self::accounts($project), $project['groups_text'], $project['budget_types'],
            $project['opening'], $project['base_currency'], $project['fiscal_start']]));
    }

    public static function layout(array $project, string $report): array
    {
        $layout = $project['layouts'][$report] ?? [];
        $text = $layout['group_text'] ?? $project['groups_text'];
        return ['text' => $text, 'groups' => self::groups($text, $project['codes']),
            'first' => ($layout['first_title'] ?? '') ?: ($report === 'balance' ? 'Actif' : 'Produits'),
            'second' => ($layout['second_title'] ?? '') ?: ($report === 'balance' ? 'Passif' : 'Charges')];
    }

    // Rubrics partition a document. A more general rule can safely follow a specific one.
    public static function blocks(array $rows, array $groups, bool $includeOthers = true): array
    {
        $blocks = [];
        foreach ($groups as $group) {
            $selected = array_intersect_key($rows, $group['keys']);
            if ($selected) {
                $blocks[] = ['title' => $group['title'], 'rows' => $selected];
                $rows = array_diff_key($rows, $selected);
            }
        }
        if ($includeOthers && $rows) {
            $blocks[] = ['title' => 'Autres comptes', 'rows' => $rows];
        }
        return $blocks;
    }

    public static function lines(string $text): Generator
    {
        $text = preg_replace('/^\x{FEFF}/u', '', $text) ?? $text;
        foreach (preg_split('/\R/u', $text) ?: [] as $i => $line) {
            $line = trim($line);
            if ($line !== '' && !str_starts_with($line, '#')) {
                yield $i + 1 => $line;
            }
        }
    }

    // Match only the existing account codes. Even a very wide range never expands into a list.
    public static function groups(string $text, array $codes): array
    {
        $groups = $seen = [];
        foreach (self::lines($text) as $i => $line) {
            [$title, $expression] = array_map('trim', explode(':', $line, 2) + [1 => '']);
            $folded = mb_strtolower($title);
            if ($title === '' || mb_strlen($title) > 100 || $expression === '' || isset($seen[$folded])) {
                throw new DomainException("Regroupements, ligne $i. Indiquez un nom unique suivi de « : » et des comptes.");
            }
            $seen[$folded] = true;
            $keys = [];
            foreach (preg_split('/[,;]/', $expression) as $part) {
                if (!preg_match('/^\s*([1-9][0-9]{0,11})(?:\s*[-–]\s*([1-9][0-9]{0,11}))?\s*$/uD', $part, $match)
                    || (isset($match[2]) && (int) $match[2] < (int) $match[1])) {
                    throw new DomainException("Regroupements, ligne $i. Vérifiez la sélection ou l’ordre des bornes de l’intervalle.");
                }
                $start = $match[1];
                $end = $match[2] ?? $start;
                // As in Compta.py, short classes such as 1 or 10-12 include their subdivisions.
                $prefix = strlen($start) < 4 && strlen($start) === strlen($end);
                foreach ($codes as $key => $code) {
                    $value = $prefix ? substr($code, 0, strlen($start)) : $code;
                    if ($value >= $start && $value <= $end) {
                        $keys[$key] = true;
                    }
                }
            }
            $groups[] = compact('title', 'expression', 'keys');
        }
        return $groups;
    }
}
