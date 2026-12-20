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

    // À l’installation, compléter le cache sans remplacer les bulletins déjà présents.
    public function restoreArchive(): void
    {
        $insert = $this->db->prepare('INSERT INTO fx_daily(valid_on,published_on,EUR,USD)
            VALUES(?,?,?,?) ON CONFLICT(valid_on) DO NOTHING');
        foreach (require __DIR__ . '/ofdf-archive.php' as $row) $insert->execute($row);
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
        $legacy = null;
        if ($from !== 'USD' && $to !== 'USD'
            && $this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'eur_chf'")->fetchColumn()) {
            $query = $this->db->prepare('SELECT scaled AS EUR, published_on, valid_on FROM eur_chf
                WHERE valid_on <= ? ORDER BY valid_on DESC LIMIT 1');
            $query->execute([$day]);
            if ($row = $query->fetch(PDO::FETCH_ASSOC)) $legacy = $row + ['CHF' => self::SCALE];
        }
        $quote = $this->latest($day);
        if ($download && ($quote['valid_on'] ?? null) !== $day && ($legacy['valid_on'] ?? null) !== $day) {
            try {
                $quote = $this->forDay($day);
            } catch (MissingRate $e) {
                if (!$legacy) throw $e;
            }
        }
        if ($legacy && $legacy['valid_on'] > ($quote['valid_on'] ?? '')) $quote = $legacy;
        if (!$quote) return null;
        // Les deux devises proviennent toujours de la même publication.
        return ['numerator' => $quote[$from], 'denominator' => $quote[$to],
            'published_on' => $quote['published_on'], 'valid_on' => $quote['valid_on']];
    }

    private function latest(string $day): ?array
    {
        $query = $this->db->prepare('SELECT * FROM fx_daily WHERE valid_on <= ? ORDER BY valid_on DESC LIMIT 1');
        $query->execute([$day]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        return $row ? $row + ['CHF' => self::SCALE] : null;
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

    public function import(string $xml, string $day, ?string $earliest = null): void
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
        // Un bulletin du vendredi peut couvrir le week-end sans couvrir le lundi demandé.
        $earliest ??= $day;
        if (!array_filter($days, static fn ($validOn) => $validOn >= $earliest && $validOn <= $day)) {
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

    public static function download(string $day, ?float $limit = null): ?string
    {
        $request = curl_init(self::URL . '?d=' . str_replace('-', '', $day) . '&locale=fr');
        curl_setopt_array($request, [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT_MS => $limit ? min(1800, max(1, (int) (($limit - microtime(true)) * 1000))) : 4000,
            CURLOPT_MAXFILESIZE => 300000,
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
            $known = $this->latest($day);
            if ($known || !$manual) return $known;
            $retry = $this->db->prepare('SELECT retry_after FROM fx_attempts WHERE day = ?');
            $retry->execute([$key]);
            throw new MissingRate($day, 'Une demande vient déjà d’être envoyée.', max(1, (int) $retry->fetchColumn() - time()));
        }

        // Chercher du plus récent au plus ancien. La consultation hors ligne reste sans limite
        // d’ancienneté. Ne jamais recopier un taux de repli sous la date demandée.
        $limit = microtime(true) + 4;
        $previous = $this->latest($day);
        $reason = null;
        $date = new DateTimeImmutable($day);
        for ($offset = 0; $offset <= 7; $offset++, $date = $date->modify('-1 day')) {
            $candidate = $date->format('Y-m-d');
            if ($candidate <= ($previous['valid_on'] ?? '') || microtime(true) >= $limit) break;
            try {
                $xml = $fetch ? $fetch($candidate) : self::download($candidate, $limit);
                if ($xml === null) continue;
                $this->import($xml, $day, $candidate);
                break;
            } catch (DomainException $e) {
                // Une erreur 503 sur plusieurs dates ne doit pas masquer un bulletin antérieur.
                $reason ??= $e->getMessage();
            }
        }
        if ($known = $this->latest($day)) return $known;
        if (!$manual && !$reason) return null;
        $reason ??= 'Aucune publication disponible à cette date ou avant.';
        error_log("GSA OFDF $day: $reason");
        throw new MissingRate($day, $reason, $manual ? max(1, $until - time()) : 0);
    }
}
