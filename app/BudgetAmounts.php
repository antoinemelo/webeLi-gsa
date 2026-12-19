<?php
declare(strict_types=1);

final class BudgetOverlap extends DomainException
{
    public function __construct(public readonly array $conflicts, public readonly string $confirmation)
    {
        parent::__construct('Des montants se chevauchent. Choisissez comment les traiter.');
    }
}

final class BudgetAmounts
{
    public static function revision(array $version, array $amounts): string
    {
        return hash('sha256', serialize([$version['id'], $version['starts_on'], $version['ends_on'], $amounts]));
    }

    // Les bornes sont incluses. La différence de deux cumuls arrondis conserve
    // le total au centime quand une période est divisée en plusieurs parties.
    public static function portion(array $row, ?string $start, ?string $end): int
    {
        $first = $row['starts_on'];
        $last = $row['ends_on'];
        if (!$first || !$start || ($start <= $first && $end >= $last)) return $row['planned'];
        if ($start > $last || $end < $first) return 0;
        $origin = new DateTimeImmutable($first);
        $days = $origin->diff(new DateTimeImmutable($last))->days + 1;
        $before = $origin->diff(new DateTimeImmutable(max($first, $start)))->days;
        $through = $origin->diff(new DateTimeImmutable(min($last, $end)))->days + 1;
        $cumulative = static fn (int $n): int => intdiv($row['planned'] * $n + intdiv($days, 2), $days);
        return $cumulative($through) - $cumulative($before);
    }

    // Sans dates propres, une prévision couvre toute la version.
    public static function conflicts(array $rows, array $version, int $selected, ?string $start, ?string $end): array
    {
        $start ??= $version['starts_on'];
        $end ??= $version['ends_on'];
        $conflicts = [];
        foreach ($rows as $id => $row) {
            if ($id === $selected) continue;
            $row['starts_on'] ??= $version['starts_on'];
            $row['ends_on'] ??= $version['ends_on'];
            if ($start && $row['starts_on'] && ($row['ends_on'] < $start || $row['starts_on'] > $end)) continue;
            $row['remaining'] = [];
            if ($start && $row['starts_on']) {
                if ($row['starts_on'] < $start) {
                    $until = (new DateTimeImmutable($start))->modify('-1 day')->format('Y-m-d');
                    $row['remaining'][] = [$row['starts_on'], $until, self::portion($row, $row['starts_on'], $until)];
                }
                if ($row['ends_on'] > $end) {
                    $from = (new DateTimeImmutable($end))->modify('+1 day')->format('Y-m-d');
                    $row['remaining'][] = [$from, $row['ends_on'], self::portion($row, $from, $row['ends_on'])];
                }
            }
            $conflicts[$id] = $row;
        }
        return $conflicts;
    }
}
