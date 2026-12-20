<?php
declare(strict_types=1);

final class MissingRate extends DomainException
{
    public function __construct(public readonly string $day, string $reason = '', public readonly int $retryIn = 0)
    {
        $date = implode('.', array_reverse(explode('-', $day)));
        parent::__construct(trim("Cours OFDF indisponible pour le $date. $reason"));
    }
}

final class OutsideRateValidity extends DomainException {}

final class Rates
{
    // Same daily source and integer scale as the ERP's PublicMarketDataService.
    private const URL = 'https://www.backend-rates.bazg.admin.ch/api/xmldaily';
    public const SCALE = 100000000;
    public const CODES = ['CHF', 'EUR', 'USD'];
    private array $quotePairs = [];

    public function __construct(private readonly PDO $db)
    {
        $db->exec('CREATE TABLE IF NOT EXISTS fx_daily (
            valid_on TEXT PRIMARY KEY, published_on TEXT NOT NULL,
            EUR INTEGER NOT NULL CHECK (EUR > 0), USD INTEGER NOT NULL CHECK (USD > 0)
        )');
        $db->exec('CREATE TABLE IF NOT EXISTS fx_attempts (day TEXT PRIMARY KEY, retry_after INTEGER NOT NULL)');
    }

    public static function today(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('Europe/Zurich')))->format('Y-m-d');
    }

    public static function checkDay(string $day): void
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $day, $date)
            || !checkdate((int) $date[2], (int) $date[3], (int) $date[1])
            || $day > self::today()) {
            throw new DomainException('Choisissez une date valide au plus tard aujourd’hui.');
        }
    }

    public static function inBase(int $cents, ?array $rate): int
    {
        if ($rate === null) {
            return $cents;
        }
        $n = $rate['numerator'];
        $d = $rate['denominator'];
        return intdiv($cents, $d) * $n + intdiv(($cents % $d) * $n + intdiv($d, 2), $d);
    }

    public static function display(int $numerator, int $denominator = self::SCALE): string
    {
        $scaled = self::inBase(self::SCALE, ['numerator' => $numerator, 'denominator' => $denominator]);
        return rtrim(rtrim(sprintf('%d.%08d', intdiv($scaled, self::SCALE), $scaled % self::SCALE), '0'), '.');
    }

    // Une seule recherche par date et paire de devises pour chaque liste de devis.
    public function quotePair(?string $day, string $from, string $to): ?array
    {
        if (!$day) return null;
        $key = $day . $from . $to;
        if (!array_key_exists($key, $this->quotePairs)) {
            $this->quotePairs[$key] = $this->pair($day, $from, $to, false);
        }
        return $this->quotePairs[$key];
    }

    public function pair(string $day, string $from, string $to, bool $download = true): ?array
    {
        if ($from === $to || !in_array($from, self::CODES, true) || !in_array($to, self::CODES, true)) {
            return null;
        }
        self::checkDay($day);
        $quote = $this->cached($day);
        // The original CHF projects already have some daily EUR rates. Reuse them offline.
        if (!$quote && $from !== 'USD' && $to !== 'USD'
            && $this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'eur_chf'")->fetchColumn()) {
            $query = $this->db->prepare('SELECT scaled AS EUR, published_on FROM eur_chf WHERE valid_on = ?');
            $query->execute([$day]);
            if ($row = $query->fetch(PDO::FETCH_ASSOC)) {
                $quote = $row + ['CHF' => self::SCALE];
            }
        }
        if ($download) $quote ??= $this->forDay($day);
        if (!$quote) {
            return null;
        }
        // Both quotes come from the same publication. Round only the final amount.
        return ['numerator' => $quote[$from], 'denominator' => $quote[$to], 'published_on' => $quote['published_on']];
    }

    public function cached(string $day): ?array
    {
        $query = $this->db->prepare('SELECT * FROM fx_daily WHERE valid_on = ?');
        $query->execute([$day]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        return $row ? $row + ['CHF' => self::SCALE] : null;
    }

    private static function parseDate(string $source): string
    {
        $date = DateTimeImmutable::createFromFormat('!d.m.Y', trim($source));
        if (!$date || $date->format('d.m.Y') !== trim($source)) {
            throw new DomainException('Date OFDF invalide.');
        }
        return $date->format('Y-m-d');
    }

    public function import(string $xml, string $day): void
    {
        // Restrict parsing to the few fields we use, including on PHP without SimpleXML.
        if (strlen($xml) > 300000 || str_contains($xml, '<!')
            || !preg_match('~</wechselkurse>\s*$~', $xml)
            || !preg_match('~<datum>([^<]+)</datum>~', $xml, $publication)
            || !preg_match('~<gueltigkeit>([^<]+)</gueltigkeit>~', $xml, $valid)) {
            throw new DomainException('Réponse OFDF invalide.');
        }
        $published = self::parseDate($publication[1]);
        $days = array_map(self::parseDate(...), explode(',', $valid[1]));
        if (!in_array($day, $days, true)) {
            throw new OutsideRateValidity('La publication de l’OFDF ne couvre pas cette date.');
        }
        $rates = [];
        foreach (['EUR', 'USD'] as $code) {
            if (!preg_match('~<devise\s+code="' . $code . '">(.*?)</devise>~is', $xml, $block)
                || !preg_match('~<waehrung>\s*1\s+' . $code . '\s*</waehrung>~', $block[1])
                || !preg_match('~<kurs>\s*(\d)(?:\.(\d{1,8}))?\s*</kurs>~', $block[1], $rate)) {
                throw new DomainException("Cours $code invalide.");
            }
            $rates[$code] = (int) $rate[1] * self::SCALE + (int) str_pad($rate[2] ?? '', 8, '0');
        }
        if (!min($rates) || $published > self::today() || min($days) < $published
            || max($days) > (new DateTimeImmutable($published))->modify('+10 days')->format('Y-m-d')) {
            throw new DomainException('Taux ou période OFDF invalide.');
        }
        // Une même publication peut couvrir plusieurs jours, notamment le week-end.
        // Enregistrer uniquement les dates explicites, en une seule écriture.
        $rows = $values = [];
        foreach (array_unique($days) as $validOn) {
            $rows[] = '(?, ?, ?, ?)';
            array_push($values, $validOn, $published, $rates['EUR'], $rates['USD']);
        }
        $save = $this->db->prepare('INSERT INTO fx_daily VALUES ' . implode(',', $rows) . '
            ON CONFLICT(valid_on) DO UPDATE SET published_on = excluded.published_on, EUR = excluded.EUR, USD = excluded.USD
            WHERE excluded.published_on >= fx_daily.published_on');
        $save->execute($values);
        $this->quotePairs = [];
    }

    public static function download(string $day): ?string
    {
        $request = curl_init(self::URL . '?d=' . str_replace('-', '', $day) . '&locale=fr');
        curl_setopt_array($request, [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 4, CURLOPT_MAXFILESIZE => 300000,
            CURLOPT_USERAGENT => 'WebeLi-GSA',
        ]);
        $xml = curl_exec($request);
        $status = curl_getinfo($request, CURLINFO_RESPONSE_CODE);
        if ($status === 404) {
            return null;
        }
        if ($status !== 200 || !is_string($xml)) {
            $detail = $status && $status !== 200 ? " (HTTP $status)" : '';
            throw new DomainException("Le service de l’OFDF est momentanément inaccessible$detail.");
        }
        return $xml;
    }

    public function forDay(string $day, ?Closure $fetch = null, bool $manual = false): ?array
    {
        self::checkDay($day);
        if ($known = $this->cached($day)) {
            return $known;
        }
        // Reserve a retry window before contacting the OFDF so parallel requests share it.
        $claim = $this->db->prepare('INSERT INTO fx_attempts VALUES (?, ?)
            ON CONFLICT(day) DO UPDATE SET retry_after = excluded.retry_after WHERE retry_after <= ?');
        // One explicit retry is possible even during the automatic 15-minute backoff.
        $key = $manual ? 'manual:' . $day : $day;
        $until = time() + ($manual ? 30 : 900);
        $claim->execute([$key, $until, time()]);
        if (!$claim->rowCount()) {
            $known = $this->cached($day);
            if ($known || !$manual) return $known;
            $retry = $this->db->prepare('SELECT retry_after FROM fx_attempts WHERE day = ?');
            $retry->execute([$key]);
            throw new MissingRate($day, 'Une demande vient déjà d’être envoyée.', max(1, (int) $retry->fetchColumn() - time()));
        }

        $fetch ??= self::download(...);
        try {
            $dates = [$day];
            if ($manual) {
                // Certains jours, seule la publication du jour ouvrable précédent est accessible.
                // Toujours vérifier la validité pour le jour demandé, jamais pour la date de recherche.
                $dates[] = (new DateTimeImmutable($day))->modify('previous weekday')->format('Y-m-d');
            }
            foreach ($dates as $date) {
                $xml = $fetch($date);
                if ($xml === null) continue;
                try {
                    $this->import($xml, $day);
                    return $this->cached($day);
                } catch (OutsideRateValidity $e) {
                    if (!$manual || $date !== $day) throw $e;
                }
            }
            if (!$manual) return null;
            throw new DomainException('Aucune publication trouvée pour cette date.');
        } catch (DomainException $e) {
            error_log("GSA OFDF $day: " . $e->getMessage());
            throw new MissingRate($day, $e->getMessage(), $manual ? max(1, $until - time()) : 0);
        }
    }
}
