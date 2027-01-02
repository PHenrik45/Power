<?php
declare(strict_types=1);
// Kun til include: direkte kald giver 404
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

/**
 * Elpris pr. time fra Energi Data Service (https://www.energidataservice.dk):
 * spotpris + nettarif (netselskab) + Energinets tariffer + elafgift + leverandørtillæg, plus moms.
 * Alle komponenter gemmes i kr/kWh ekskl. moms; 'total' er inkl. moms.
 */
final class Elpris
{
    private const API = 'https://api.energidataservice.dk/dataset/';
    private const ENERGINET_GLN = '5790000432752';

    /** Kendte netselskaber: nettarif C (husholdning). */
    public const NETSELSKABER = [
        'radius' => ['navn' => 'Radius',   'gln' => '5790000705689', 'kode' => 'DT_C_01'],
        'cerius' => ['navn' => 'Cerius',   'gln' => '5790000705184', 'kode' => '30TR_C_ET'],
        'trefor' => ['navn' => 'TREFOR',   'gln' => '5790000392261', 'kode' => 'C'],
        'flow'   => ['navn' => 'FLOW Elnet', 'gln' => '5790000392551', 'kode' => 'FE1 NT-01'],
    ];

    public static function settings(): array
    {
        $c = [];
        foreach (['omraade', 'netselskab', 'tillaeg', 'moms'] as $k) {
            $c[$k] = opt($k); // personlig indstilling, ellers config.php
        }
        $net = $c['netselskab'] ?? 'radius';
        if (is_string($net)) {
            $net = self::NETSELSKABER[strtolower($net)] ?? self::NETSELSKABER['radius'];
        }
        return [
            'omraade'    => strtoupper((string)($c['omraade'] ?? 'DK2')),
            'net'        => $net + ['navn' => 'Netselskab'],
            'tillaeg'    => (float)($c['tillaeg'] ?? 0.0),
            'moms'       => (float)($c['moms'] ?? 0.25),
        ];
    }

    /** Hent og gem priser for timerne [from, to). */
    public function update(int $from, int $to): int
    {
        $s = self::settings();
        $from = intdiv($from, 3600) * 3600;
        $spot = $this->spot($s['omraade'], $from, $to);

        $tariffs = [
            'nettarif'     => $this->charge($s['net']['gln'], $s['net']['kode']),
            'systemtarif'  => $this->charge(self::ENERGINET_GLN, '41000'),
            'transmission' => $this->charge(self::ENERGINET_GLN, '40000'),
            'elafgift'     => $this->charge(self::ENERGINET_GLN, 'EA-001'),
        ];

        $st = db()->prepare('INSERT INTO ' . t('Prices') . '
            (nummer, hour_ts, spot, nettarif, systemtarif, transmission, elafgift, tillaeg, total, updated)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE spot=VALUES(spot), nettarif=VALUES(nettarif), systemtarif=VALUES(systemtarif),
                transmission=VALUES(transmission), elafgift=VALUES(elafgift), tillaeg=VALUES(tillaeg),
                total=VALUES(total), updated=VALUES(updated)');

        $n = 0;
        for ($h = $from; $h < $to; $h += 3600) {
            if (!isset($spot[$h])) {
                continue; // ingen spotpris endnu (fx morgendagen før kl. 13)
            }
            $parts = ['spot' => $spot[$h]];
            foreach ($tariffs as $k => $records) {
                $parts[$k] = self::priceAt($records, $h);
            }
            $sum = $parts['spot'] + $s['tillaeg'];
            foreach (['nettarif', 'systemtarif', 'transmission', 'elafgift'] as $k) {
                $sum += $parts[$k] ?? 0.0;
            }
            $st->execute([
                nummer(), $h, $parts['spot'], $parts['nettarif'], $parts['systemtarif'], $parts['transmission'],
                $parts['elafgift'], $s['tillaeg'], round($sum * (1 + $s['moms']), 6), time(),
            ]);
            $n++;
        }
        return $n;
    }

    /** Spotpris i kr/kWh pr. time (UTC-timestamp for timens start). */
    private function spot(string $area, int $from, int $to): array
    {
        // Samme område og periode for flere numre i samme cron-kørsel: hent kun én gang
        static $memo = [];
        $mk = "$area|$from|$to";
        if (isset($memo[$mk])) {
            return $memo[$mk];
        }
        $out = [];
        $sum = [];
        $start = gmdate('Y-m-d\TH:i', $from);
        $end   = gmdate('Y-m-d\TH:i', $to);
        $filter = json_encode(['PriceArea' => [$area]]);

        // Fra 1/10-2025: 15-minutters priser (DayAheadPrices) – gennemsnit pr. time
        if ($to > strtotime('2025-10-01 00:00 UTC')) {
            $rows = $this->get('DayAheadPrices', ['start' => $start, 'end' => $end, 'filter' => $filter, 'timezone' => 'UTC', 'limit' => 20000]);
            foreach ($rows as $r) {
                if (!isset($r['DayAheadPriceDKK'])) {
                    continue;
                }
                $h = intdiv(strtotime($r['TimeUTC'] . 'Z'), 3600) * 3600;
                $sum[$h][] = $r['DayAheadPriceDKK'] / 1000;
            }
        }
        // Før 1/10-2025: timepriser (Elspotprices)
        if ($from < strtotime('2025-10-01 00:00 UTC')) {
            $rows = $this->get('Elspotprices', ['start' => $start, 'end' => $end, 'filter' => $filter, 'timezone' => 'UTC', 'limit' => 20000]);
            foreach ($rows as $r) {
                if (!isset($r['SpotPriceDKK'])) {
                    continue;
                }
                $h = strtotime($r['HourUTC'] . 'Z');
                $sum[$h] ??= [$r['SpotPriceDKK'] / 1000];
            }
        }
        foreach ($sum as $h => $vals) {
            $out[$h] = array_sum($vals) / count($vals);
        }
        return $memo[$mk] = $out;
    }

    /** Prislister for en afgift/tarif (caches i 12 timer). */
    private function charge(string $gln, string $code): array
    {
        $key = 'tarif_' . md5($gln . '|' . $code);
        $cached = json_decode((string)meta_get($key, 0), true); // fælles for alle numre
        if (is_array($cached) && ($cached['t'] ?? 0) > time() - 43200) {
            return $cached['r'];
        }
        $rows = $this->get('DatahubPricelist', [
            'filter' => json_encode(['GLN_Number' => [$gln], 'ChargeTypeCode' => [$code], 'ChargeType' => ['D03']]),
            'sort'   => 'ValidFrom desc',
            'limit'  => 200,
        ]);
        $records = [];
        foreach ($rows as $r) {
            $p = [];
            for ($i = 1; $i <= 24; $i++) {
                $p[] = $r['Price' . $i] ?? null;
            }
            $records[] = [
                'from'   => strtotime($r['ValidFrom']),               // dansk tid
                'to'     => $r['ValidTo'] ? strtotime($r['ValidTo']) : PHP_INT_MAX,
                'prices' => $p,
            ];
        }
        meta_set($key, json_encode(['t' => time(), 'r' => $records]), 0);
        return $records;
    }

    private static function priceAt(array $records, int $h): ?float
    {
        foreach ($records as $r) {
            if ($h >= $r['from'] && $h < $r['to']) {
                $i = (int)date('G', $h); // lokal time 0-23
                $v = $r['prices'][$i] ?? null;
                return (float)($v ?? $r['prices'][0] ?? 0.0);
            }
        }
        return null;
    }

    /**
     * Daglig neutral gaspris (kr/kWh, ekskl. afgifter, distribution og moms) fra Energinet for dagene [from, to):
     * [Y-m-d => kr/kWh]. Gemmes pr. måned i Meta (nummer 0); den aktuelle måned hentes igen efter 3 timer.
     */
    public static function gasDage(int $from, int $to): array
    {
        $ud = [];
        $mangler = [];
        $nuMd = date('Y-m');
        for ($m = strtotime(date('Y-m-01', $from)); $m < $to; $m = strtotime('+1 month', $m)) {
            $md = date('Y-m', $m);
            $c = json_decode((string)meta_get('gas:' . $md, 0), true);
            $gammel = !is_array($c) || ($md >= $nuMd && (int)($c['_t'] ?? 0) < time() - 3 * 3600)
                || ($md === date('Y-m', strtotime('-1 month')) && (int)($c['_t'] ?? 0) < strtotime(date('Y-m-01')) + 3 * 86400);
            if ($gammel) {
                $mangler[] = $m;
            } else {
                unset($c['_t']);
                $ud += $c;
            }
        }
        if ($mangler) {
            try {
                $start = date('Y-m-d', min($mangler));
                $slut  = date('Y-m-d', strtotime('+1 month', max($mangler)));
                $rec = (new self())->get('GasDailyBalancingPrice', [
                    'start' => $start, 'end' => $slut, 'columns' => 'GasDay,NeutralGasPriceDKK_kWh', 'sort' => 'GasDay asc', 'limit' => 0,
                ]);
                $pr = [];
                foreach ($rec as $r) {
                    if (isset($r['NeutralGasPriceDKK_kWh'])) {
                        $d = substr((string)$r['GasDay'], 0, 10);
                        $pr[substr($d, 0, 7)][$d] = (float)$r['NeutralGasPriceDKK_kWh'];
                    }
                }
                foreach ($mangler as $m) {
                    $md = date('Y-m', $m);
                    $v = $pr[$md] ?? [];
                    meta_set('gas:' . $md, json_encode($v + ['_t' => time()]), 0);
                    $ud += $v;
                }
            } catch (Throwable $e) {
                error_log('gaspris: ' . $e->getMessage());
            }
        }
        $fra = date('Y-m-d', $from);
        $til = date('Y-m-d', $to);
        $ud = array_filter($ud, fn($d) => $d >= $fra && $d < $til, ARRAY_FILTER_USE_KEY);
        ksort($ud);
        return $ud;
    }

    private function get(string $dataset, array $params): array
    {
        $url = self::API . $dataset . '?' . http_build_query($params);
        $last = '';
        // Energi Data Service begrænser antal kald: prøv igen med pause ved 429/5xx/netværksfejl
        for ($try = 1; $try <= 4; $try++) {
            if (self::$lastCall) {
                $wait = 1.5 - (microtime(true) - self::$lastCall);
                if ($wait > 0) {
                    usleep((int)($wait * 1e6));
                }
            }
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 60,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_HTTPHEADER     => ['Accept: application/json'],
                CURLOPT_USERAGENT      => 'Varmepumpe-dashboard',
            ]);
            $raw   = curl_exec($ch);
            $code  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            curl_close($ch);
            self::$lastCall = microtime(true);

            if ($raw !== false && $code === 200) {
                $data = json_decode((string)$raw, true);
                return $data['records'] ?? [];
            }
            $last = $raw === false || $code === 0
                ? "netværksfejl: $error"
                : "HTTP $code" . ($code === 429 ? ' (for mange kald – prøver igen senere)' : '');
            if ($code !== 0 && $code !== 429 && $code < 500) {
                break; // fejl der ikke hjælper at gentage
            }
            sleep(3 * $try);
        }
        throw new RuntimeException("Energi Data Service ($dataset): $last");
    }

    private static float $lastCall = 0.0;
}

/**
 * Hvilke parametre (kWh-tællere) der udgør varmepumpens elforbrug.
 * Bruger 'forbrug_id' fra config (ét id eller en liste), ellers gættes ud fra navn.
 */
function consumption_ids(array $points): array
{
    $cfgIds = opt_id('forbrug_id');
    if ($cfgIds !== '') {
        $cfgIds = preg_split('/[\s,;]+/', $cfgIds, -1, PREG_SPLIT_NO_EMPTY);
        return array_values(array_filter(array_map('intval', (array)$cfgIds), fn($id) => isset($points[$id])));
    }
    $best = [];
    foreach ($points as $id => $p) {
        if (!in_array($p['unit'], ['kWh', 'MWh'], true) || $p['writable'] || preg_match('/seneste time|last hour|previous hour/iu', $p['name'])) {
            continue;
        }
        $n = $p['name'];
        if (preg_match('/produc|produkt|afgivet|leveret|delivered|generated|varmemængde/iu', $n)) {
            continue;
        }
        if (preg_match('/forbrug|forbrugt|consum|used|tilført|supplied|input|elmåler|energy meter|el-?energi/iu', $n)) {
            $best[] = (int)$id;
        }
    }
    // Hellere én samlet tæller end at lægge delmålere sammen
    foreach ($best as $id) {
        if (preg_match('/total|samlet|i alt|akkumul|accumul/iu', $points[$id]['name'])) {
            return [$id];
        }
    }
    return array_slice($best, 0, 1);
}

/** kWh-kandidater til visning på elpris-siden. */
function kwh_points(array $points): array
{
    return array_filter($points, fn($p) => in_array($p['unit'], ['kWh', 'MWh'], true));
}

/**
 * kWh pr. time i [from, to) ud fra stigningen i en eller flere akkumulerede tællere.
 * Returnerer [hour_ts => kWh] (summen af tællerne).
 */
function counter_deltas(array $ids, array $points, int $from, int $to): array
{
    if (!$ids) {
        return [];
    }
    $from = intdiv($from, 3600) * 3600;
    $ph = implode(',', array_fill(0, count($ids), '?'));
    // Hent også et stykke før perioden, så første time kan sammenlignes med timen før
    $st = db()->prepare('SELECT parameter_id, hour_ts, min_value, max_value FROM ' . t('Hourly') . "
        WHERE nummer = ? AND parameter_id IN ($ph) AND hour_ts >= ? AND hour_ts < ? ORDER BY hour_ts");
    $st->execute([nummer(), ...$ids, $from - 3 * 86400, $to]);
    $series = [];
    foreach ($st as $r) {
        $f = ($points[(int)$r['parameter_id']]['unit'] ?? '') === 'MWh' ? 1000 : 1;
        $series[(int)$r['parameter_id']][(int)$r['hour_ts']] = [(float)$r['min_value'] * $f, (float)$r['max_value'] * $f];
    }
    $out = [];
    $add = function (int $h, float $kwh) use (&$out, $from, $to) {
        if ($h >= $from && $h < $to) {
            $out[$h] = ($out[$h] ?? 0.0) + $kwh;
        }
    };
    foreach ($series as $vals) {
        $prev = null;
        foreach ($vals as $h => [$min, $max]) {
            if ($prev === null) {
                // Første time med data: stigningen inden for timen
                if ($max - $min >= 0 && $max - $min <= 40) {
                    $add($h, $max - $min);
                }
            } else {
                $d = $max - $prev[1];
                $hours = max(1, (int)round(($h - $prev[0]) / 3600));
                // Spring nulstillinger og urimelige spring over; fordel jævnt over manglende timer
                if ($d >= 0 && $d <= 40 * $hours) {
                    for ($k = 0; $k < $hours; $k++) {
                        $add($h - $k * 3600, $d / $hours);
                    }
                }
            }
            $prev = [$h, $max];
        }
    }
    ksort($out);
    return $out;
}

/** Periodens nøgle, start og visningstekst for en time. */
function period_of(int $h, string $gran): array
{
    static $mdr = ['jan', 'feb', 'mar', 'apr', 'maj', 'jun', 'jul', 'aug', 'sep', 'okt', 'nov', 'dec'];
    switch ($gran) {
        case 'day':
            $start = strtotime(date('Y-m-d', $h));
            return [date('Y-m-d', $h), $start, date('j/n', $h)];
        case 'week':
            $start = strtotime(date('o', $h) . 'W' . date('W', $h));
            return [date('o-\\WW', $h), $start, 'uge ' . (int)date('W', $h)];
        case 'month':
            $start = strtotime(date('Y-m-01', $h));
            return [date('Y-m', $h), $start, $mdr[(int)date('n', $h) - 1] . ' ' . date('y', $h)];
        case 'year':
            return [date('Y', $h), strtotime(date('Y-01-01', $h)), date('Y', $h)];
        default:
            return [(string)$h, $h, date('H', $h) . ':00'];
    }
}

/**
 * Fra/til og overskrift for en visningsperiode.
 *   hour : et døgn · day : en måned · week : 13 uger · month : 12 måneder
 * offset 0 = nuværende, -1 = forrige osv.
 */
function period_range(string $gran, int $offset): array
{
    switch ($gran) {
        case 'hour':
            $from = strtotime("today $offset day");
            $to   = strtotime('+1 day', $from);
            return [$from, $to, date('d-m-Y', $from)];
        case 'day':
            $from = strtotime(date('Y-m-01') . " $offset month");
            $to   = strtotime('+1 month', $from);
            return [$from, $to, date('m-Y', $from)];
        case 'week':
            $to   = strtotime('monday next week') + $offset * 13 * 7 * 86400;
            $from = $to - 13 * 7 * 86400;
            return [$from, $to, 'uge ' . (int)date('W', $from) . '–' . (int)date('W', $to - 1) . ' ' . date('Y', $to - 1)];
        case 'year':
            $from = strtotime((date('Y') - 4 + 5 * $offset) . '-01-01');
            $to   = strtotime('+5 year', $from);
            return [$from, $to, date('Y', $from) . ' – ' . date('Y', $to - 1)];
        default:
            $from = strtotime(date('Y-m-01') . ' -11 month ' . ($offset * 12) . ' month');
            $to   = strtotime('+12 month', $from);
            return [$from, $to, date('m-Y', $from) . ' – ' . date('m-Y', $to - 1)];
    }
}

/**
 * Varmepumpens produktions-tællere (kWh varme afgivet).
 * 'produktion_id' under 'energi' i config, ellers gættes ud fra navn.
 */
function production_ids(array $points): array
{
    $cfgIds = opt_id('produktion_id');
    if ($cfgIds !== '') {
        $cfgIds = preg_split('/[\s,;]+/', $cfgIds, -1, PREG_SPLIT_NO_EMPTY);
        return array_values(array_filter(array_map('intval', (array)$cfgIds), fn($id) => isset($points[$id])));
    }
    $found = [];
    foreach ($points as $id => $p) {
        if (!in_array($p['unit'], ['kWh', 'MWh'], true) || $p['writable'] || preg_match('/seneste time|last hour|previous hour/iu', $p['name'])) {
            continue;
        }
        if (preg_match('/produc|produkt|afgivet|leveret|delivered|generated|varmemængde|heat meter/iu', $p['name'])
            && !preg_match('/forbrug|consum|used|tilført|supplied/iu', $p['name'])) {
            $found[] = (int)$id;
        }
    }
    foreach ($found as $id) {
        if (preg_match('/total|samlet|i alt|akkumul|accumul/iu', $points[$id]['name'])
            && !preg_match('/varmt ?vand|hot ?water|varme(?!pumpe)|heating|pool|køl|cool/iu', $points[$id]['name'])) {
            return [$id];
        }
    }
    // Ellers summen af delmålere (fx varme + varmt vand)
    return $found;
}

/** Aktuel tællerstand (kWh) – summen af tællerne. */
/**
 * Pumpens energilog: parametre for brugt/produceret energi "i den seneste time" (0,01 kWh opløsning).
 * Mere præcist end de samlede tællere, der kun tæller hele kWh. $kind: 'use' eller 'prod'.
 */
function hourly_log_ids(array $points, string $kind): array
{
    static $cache = [];
    $key = nummer() . $kind;
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    $re = $kind === 'use' ? '/brugt energi|used energy|energy used|consumed energy/iu' : '/produceret energi|produced energy|energy produced/iu';
    $ids = [];
    foreach ($points as $id => $p) {
        if ($p['unit'] !== 'kWh' || $p['writable']) {
            continue;
        }
        $n = str_replace("\u{AD}", '', $p['name']);
        if (preg_match('/seneste time|last hour|previous hour/iu', $n) && preg_match($re, $n)) {
            $ids[] = (int)$id;
        }
    }
    return $cache[$key] = $ids;
}

/**
 * kWh pr. time [hour_ts => kWh] fra energiloggen. Værdien for time H opdateres af pumpen kort efter
 * timeskiftet, så den aflæses som den sidste måling i time H+1.
 */
function hourly_log_kwh(array $ids, int $from, int $to): array
{
    if (!$ids) {
        return [];
    }
    $from = intdiv($from, 3600) * 3600;
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $st = db()->prepare('SELECT parameter_id, ts, value FROM ' . t('Readings') . "
        WHERE nummer = ? AND parameter_id IN ($ph) AND ts >= ? AND ts < ? ORDER BY ts");
    $st->execute([nummer(), ...$ids, $from + 3600, $to + 3600]);
    $last = [];
    foreach ($st as $row) {
        $ts = (int)$row['ts'];
        if ($ts % 3600 < 240) {
            continue; // lige efter timeskiftet kan værdien stadig være den forrige times
        }
        $last[intdiv($ts, 3600) * 3600 - 3600][(int)$row['parameter_id']] = (float)$row['value'];
    }
    $out = [];
    foreach ($last as $h => $vals) {
        if ($h >= $from && $h < $to) {
            $out[$h] = array_sum($vals);
        }
    }
    ksort($out);
    return $out;
}

/**
 * Forbrug ('use') eller produktion ('prod') pr. time: energiloggen hvor den findes,
 * de samlede tællere for timerne før energiloggen blev målt.
 */
function energy_hourly(string $kind, array $points, int $from, int $to): array
{
    $ids = $kind === 'use' ? consumption_ids($points) : production_ids($points);
    $log = hourly_log_kwh(hourly_log_ids($points, $kind), $from, $to);
    if (!$log) {
        return counter_deltas($ids, $points, $from, $to);
    }
    $first = array_key_first($log);
    $out = $first > intdiv($from, 3600) * 3600 ? counter_deltas($ids, $points, $from, $first) : [];
    foreach ($log as $h => $v) {
        $out[$h] = $v;
    }
    ksort($out);
    return $out;
}

/** Tællernes værdi ved første måling (til perioder, der begynder før målingerne). */
function counter_start_value(array $ids, array $points): float
{
    $st = db()->prepare('SELECT min_value FROM ' . t('Hourly') . ' WHERE nummer = ? AND parameter_id = ? ORDER BY hour_ts LIMIT 1');
    $sum = 0.0;
    foreach ($ids as $id) {
        $st->execute([nummer(), $id]);
        $sum += (float)$st->fetchColumn() * (($points[$id]['unit'] ?? '') === 'MWh' ? 1000 : 1);
    }
    return $sum;
}

function counter_total(array $ids, array $points): ?float
{
    if (!$ids) {
        return null;
    }
    $sum = 0.0;
    foreach ($ids as $id) {
        $p = $points[$id];
        $sum += (float)$p['value'] * ($p['unit'] === 'MWh' ? 1000 : 1);
    }
    return $sum;
}

/** Forbrug og produktion grupperet i perioder. */
function energy_periods(array $points, string $gran, int $from, int $to): array
{
    $use  = energy_hourly('use', $points, $from, $to);
    $prod = energy_hourly('prod', $points, $from, $to);
    $out = [];
    foreach ([['forbrug', $use], ['produktion', $prod]] as [$k, $series]) {
        foreach ($series as $h => $kwh) {
            [$key, $start, $label] = period_of($h, $gran);
            $out[$key] ??= ['key' => $key, 'start' => $start, 'label' => $label, 'forbrug' => null, 'produktion' => null];
            $out[$key][$k] = ($out[$key][$k] ?? 0.0) + $kwh;
        }
    }
    ksort($out);
    $rows = [];
    foreach ($out as $r) {
        $r['forbrug']    = $r['forbrug'] === null ? null : round($r['forbrug'], 2);
        $r['produktion'] = $r['produktion'] === null ? null : round($r['produktion'], 2);
        $r['cop'] = ($r['forbrug'] ?? 0) > 0.05 && $r['produktion'] !== null ? round($r['produktion'] / $r['forbrug'], 2) : null;
        $r['ts']  = $r['start'] * 1000;
        $rows[] = $r;
    }
    return $rows;
}

/**
 * Forbrug og pris pr. time i [from, to).
 * Returnerer [hour_ts => ['kwh' => ?float, 'pris' => ?float, 'kr' => ?float]]
 */
function hourly_cost(array $ids, array $points, int $from, int $to): array
{
    $from = intdiv($from, 3600) * 3600;
    $pdo = db();
    $rows = [];

    // Priser
    $st = $pdo->prepare('SELECT hour_ts, total FROM ' . t('Prices') . ' WHERE nummer = ? AND hour_ts >= ? AND hour_ts < ? ORDER BY hour_ts');
    $st->execute([nummer(), $from, $to]);
    foreach ($st as $r) {
        $rows[(int)$r['hour_ts']] = ['kwh' => null, 'pris' => (float)$r['total'], 'kr' => null];
    }

    // Forbrug = stigning i tæller(e) fra timen før
    $deltas = $ids === consumption_ids($points)
        ? energy_hourly('use', $points, $from, $to)
        : counter_deltas($ids, $points, $from, $to);
    foreach ($deltas as $h => $kwh) {
        $rows[$h] ??= ['kwh' => null, 'pris' => null, 'kr' => null];
        $rows[$h]['kwh'] = $kwh;
    }

    foreach ($rows as $h => &$r) {
        if ($r['kwh'] !== null && $r['pris'] !== null) {
            $r['kr'] = $r['kwh'] * $r['pris'];
        }
    }
    unset($r);
    ksort($rows);
    return $rows;
}

/** Grupperer timer i perioder: hour, day, week, month. */
function group_cost(array $hourly, string $gran): array
{
    $out = [];
    foreach ($hourly as $h => $r) {
        [$key, $start, $label] = period_of($h, $gran);
        $g = &$out[$key];
        $g ??= ['start' => $start, 'label' => $label, 'kwh' => 0.0, 'kr' => 0.0, 'pris_sum' => 0.0, 'pris_n' => 0, 'timer_med_forbrug' => 0];
        if ($r['kr'] !== null) {
            $g['kwh'] += $r['kwh'];
            $g['kr']  += $r['kr'];
            $g['timer_med_forbrug']++;
        }
        if ($r['pris'] !== null) {
            $g['pris_sum'] += $r['pris'];
            $g['pris_n']++;
        }
        unset($g);
    }
    $res = [];
    foreach ($out as $key => $g) {
        $label = $g['label'];
        $res[] = [
            'key'       => $key,
            'label'     => $label,
            'start'     => $g['start'],
            'kwh'       => $g['timer_med_forbrug'] ? round($g['kwh'], 3) : null,
            'kr'        => $g['timer_med_forbrug'] ? round($g['kr'], 2) : null,
            'kr_kwh'    => $g['kwh'] > 0 ? round($g['kr'] / $g['kwh'], 3) : null,   // vægtet efter forbrug
            'snitpris'  => $g['pris_n'] ? round($g['pris_sum'] / $g['pris_n'], 3) : null, // simpelt gennemsnit
        ];
    }
    return $res;
}

/* ---------------------------------------------------------------------------
 * Nøgletal (rullende seneste time / seneste 24 timer)
 * ------------------------------------------------------------------------- */

/**
 * Kandidater (ikke-skrivbare parametre hvis navn matcher $re og evt. enhed), bedste først.
 * Parametre for grænser/indstillinger (maks, indstillet, begrænsning …) springes over,
 * og navne med "aktuel"/"current" foretrækkes.
 */
function find_points(array $points, string $re, ?array $units = null): array
{
    $skip = '/\bmaks|\bmax|\bmin\b|indstil|setpunkt|set ?point|grænse|limit|begræns|blokering|tilladt|allowed|sikring|fuse|trin|step/iu';
    $good = [];
    foreach ($points as $id => $p) {
        if ($p['writable'] || $p['value'] === null) {
            continue;
        }
        if ($units !== null && !in_array($p['unit'], $units, true)) {
            continue;
        }
        $name = str_replace("\u{AD}", '', $p['name']); // myUplink-navne kan have bløde bindestreger
        if (preg_match($re, $name) && !preg_match($skip, $name)) {
            $good[] = (int)$id;
        }
    }
    usort($good, fn($a, $b) => (int)!preg_match('/aktuel|current|actual|\bnu\b/iu', $points[$a]['name'])
        <=> (int)!preg_match('/aktuel|current|actual|\bnu\b/iu', $points[$b]['name']));
    return $good;
}

/** Første kandidat – eller id fra config 'noegletal'. */
function find_point(array $points, string $cfgKey, string $re, ?array $units = null): ?int
{
    $cfgId = opt_id($cfgKey);
    if ($cfgId !== null && $cfgId !== '' && isset($points[(int)$cfgId])) {
        return (int)$cfgId;
    }
    return find_points($points, $re, $units)[0] ?? null;
}

/**
 * Stigning i akkumulerede tællere over de seneste $seconds sekunder (fra rå målinger).
 * Returnerer [kWh, dækket_sekunder] eller null hvis ingen data.
 */
function counter_change(array $ids, array $points, int $seconds): ?array
{
    if (!$ids) {
        return null;
    }
    $now = time();
    $sum = 0.0;
    $covered = $seconds;
    $found = false;
    $latest = db()->prepare('SELECT ts, value FROM ' . t('Readings') . ' WHERE nummer = ? AND parameter_id = ? ORDER BY ts DESC LIMIT 1');
    $before = db()->prepare('SELECT ts, value FROM ' . t('Readings') . ' WHERE nummer = ? AND parameter_id = ? AND ts <= ? ORDER BY ts DESC LIMIT 1');
    $after  = db()->prepare('SELECT ts, value FROM ' . t('Readings') . ' WHERE nummer = ? AND parameter_id = ? AND ts > ? ORDER BY ts ASC LIMIT 1');
    foreach ($ids as $id) {
        $latest->execute([nummer(), $id]);
        $l = $latest->fetch();
        if (!$l) {
            continue;
        }
        $before->execute([nummer(), $id, $now - $seconds]);
        $b = $before->fetch();
        if (!$b) {
            // Data dækker ikke hele perioden: brug første måling i perioden
            $after->execute([nummer(), $id, $now - $seconds]);
            $b = $after->fetch();
            if (!$b) {
                continue;
            }
            $covered = min($covered, $now - (int)$b['ts']);
        }
        $f = ($points[$id]['unit'] ?? '') === 'MWh' ? 1000 : 1;
        $d = ((float)$l['value'] - (float)$b['value']) * $f;
        if ($d >= 0) {
            $sum += $d;
            $found = true;
        }
    }
    return $found ? [$sum, $covered] : null;
}

/** Gennemsnit, maks og min af en måling over de seneste $seconds sekunder. */
function reading_stats(int $id, int $seconds): ?array
{
    $st = db()->prepare('SELECT AVG(value) a, MAX(value) mx, MIN(value) mn, MIN(ts) t0, COUNT(*) n FROM ' . t('Readings') . '
        WHERE nummer = ? AND parameter_id = ? AND ts >= ?');
    $st->execute([nummer(), $id, time() - $seconds]);
    $r = $st->fetch();
    return $r && (int)$r['n'] > 0
        ? ['avg' => (float)$r['a'], 'max' => (float)$r['mx'], 'min' => (float)$r['mn'], 'covered' => time() - (int)$r['t0']]
        : null;
}

/**
 * Kilden til eltilskud: kWh-tæller fra config ('tilskud_kwh_id'), ellers effekt fra config
 * ('tilskud_id' / 'internt_tilskud_id') eller "Effekt internt tilskud" fundet efter navn.
 */
function addition_source(array $points): ?array
{
    $counter = opt_id('tilskud_kwh_id');
    if ($counter !== '' && isset($points[(int)$counter])) {
        return ['type' => 'counter', 'id' => (int)$counter, 'kilde' => $points[(int)$counter]['name'] . " ($counter) – tæller"];
    }
    $power = opt_id('tilskud_id');
    $id = $power !== '' && isset($points[(int)$power]) ? (int)$power : internal_addition_id($points);
    return $id === null ? null : ['type' => 'power', 'id' => $id, 'kilde' => $points[$id]['name'] . " ($id) × tid"];
}

/** Eltilskud i kWh de seneste $seconds sekunder: ['kwh', 'covered', 'kilde'] eller null. */
function addition_kwh(array $points, int $seconds): ?array
{
    $src = addition_source($points);
    if (!$src) {
        return null;
    }
    if ($src['type'] === 'counter') {
        $c = counter_change([$src['id']], $points, $seconds);
        return $c ? ['kwh' => $c[0], 'covered' => $c[1], 'kilde' => $src['kilde']] : null;
    }
    $now = time();
    $s = reading_stats($src['id'], $seconds);
    if (!$s) {
        return null;
    }
    return ['kwh' => array_sum(power_kwh_hourly($src['id'], $points, $now - $seconds, $now)),
            'covered' => min($seconds, $s['covered']), 'kilde' => $src['kilde']];
}

/* ---------------------------------------------------------------------------
 * Valgfrie nøgletal: brugeren vælger parametre og beregnede tal + rækkefølge
 * på siden "Alle parametre". Valget gemmes i Meta under 'noegletal_valg'.
 *   'p:<id>' = parameter, 'k:<navn>' = beregnet nøgletal
 * ------------------------------------------------------------------------- */

const KEYFIG_COMPUTED = [
    'tilskud' => 'Eltilskud seneste time / døgn',
    'cop'     => 'COP seneste døgn',
    'cop_varme' => 'COP gulv seneste døgn',
    'cop_vv'    => 'COP varmtvand seneste døgn',
    'energi'  => 'Forbrug / produktion seneste døgn',
    'pris'    => 'Pris for el seneste døgn',
    'afrimning' => 'Afrimninger seneste døgn',
    'internt'   => 'Internt tilskud seneste døgn',
];

function keyfig_default(array $points): array
{
    $sel = [];
    foreach ([
        find_point($points, 'ude_id', '/\bBT1\b|^ude|udetemp|outdoor/iu', ['°C']),
        find_point($points, 'kompressor_id', '/kompressor.*frekv|compressor.*freq|frekvens|frequency/iu', ['Hz']),
        find_point($points, 'fremloeb_id', '/\bBT2\b|fremløb|supply/iu', ['°C']),
    ] as $id) {
        if ($id !== null) {
            $sel[] = 'p:' . $id;
        }
    }
    foreach (array_keys(KEYFIG_COMPUTED) as $k) {
        $sel[] = 'k:' . $k;
    }
    return $sel;
}

/** Rens en liste af nøgler: kun gyldige formater, kendte parametre, ingen dubletter. */
function keyfig_clean(array $items, ?array $points = null): array
{
    $out = [];
    foreach ($items as $it) {
        $it = (string)$it;
        if (preg_match('/^p:(\d+)$/', $it, $m)) {
            if ($points !== null && !isset($points[(int)$m[1]])) {
                continue;
            }
        } elseif (!preg_match('/^k:(\w+)$/', $it, $m) || !isset(KEYFIG_COMPUTED[$m[1]])) {
            continue;
        }
        $out[$it] = true;
    }
    return array_slice(array_keys($out), 0, 40);
}

function keyfig_selection(array $points): array
{
    $egen = Nummer::egen(); // brugerens eget valg – også når en anden husstands data vises
    $saved = $egen === null ? null : json_decode((string)meta_get('noegletal_valg', $egen), true);
    return is_array($saved) ? keyfig_clean($saved, $points) : keyfig_default($points);
}

/** Feltdata for de valgte nøgletal: [['label','value','sub','title'], ...] */
function keyfig_tiles(array $points, array $selection): array
{
    $day = 86400;
    $nf = fn(?float $v, int $d = 1) => $v === null ? '–' : number_format($v, $d, ',', '.');
    $cov = function (?array $x) use ($day): string {
        $c = $x['covered'] ?? $x[1] ?? $day;
        return $x && $c < $day - 900 ? ' · kun ' . max(1, (int)round($c / 3600)) . ' t data' : '';
    };
    $energy = null;
    $energyOf = function () use (&$energy, $points, $day) {
        if ($energy === null) {
            $now = time();
            $e = function (string $kind) use ($points, $day, $now): ?array {
                $s = energy_hourly($kind, $points, $now - $day, $now);
                return $s ? [array_sum($s), min($day, $now - array_key_first($s))] : null;
            };
            $energy = [$e('use'), $e('prod')];
        }
        return $energy;
    };

    $tiles = [];
    foreach ($selection as $item) {
        [$type, $key] = explode(':', $item, 2);
        if ($type === 'p') {
            $id = (int)$key;
            $p = $points[$id] ?? null;
            if (!$p) {
                continue;
            }
            $sub = '';
            if ($p['value'] !== null && empty($p['enum_values']) && !in_array($p['unit'], ['kWh', 'MWh'], true)) {
                $s = reading_stats($id, $day);
                if ($s) {
                    $d = in_array($p['unit'], ['Hz', '%', 'DM', 'W'], true) ? 0 : 1;
                    $sub = '24 t: ' . $nf($s['min'], $d) . ' – ' . $nf($s['max'], $d) . ' · gns. ' . $nf($s['avg'], $d);
                }
            }
            $tiles[] = ['key' => $item, 'label' => $p['name'], 'value' => point_display($p), 'sub' => $sub, 'title' => "Id $id",
                'chart' => $p['value'] !== null ? 'line' : ''];
            continue;
        }
        switch ($key) {
            case 'tilskud':
                $t = addition_kwh($points, 3600);
                $d = addition_kwh($points, $day);
                $tiles[] = [
                    'key'   => $item,
                    'chart' => 'bar',
                    'label' => KEYFIG_COMPUTED[$key],
                    'value' => $nf($t['kwh'] ?? null, 2) . ' / ' . $nf($d['kwh'] ?? null) . ' kWh',
                    'sub'   => $d ? $d['kilde'] . $cov($d) : 'ikke fundet – angiv id under Indstillinger',
                    'title' => '',
                ];
                break;
            case 'cop':
                [$use, $prod] = $energyOf();
                $tiles[] = [
                    'key'   => $item,
                    'chart' => 'bar',
                    'label' => KEYFIG_COMPUTED[$key],
                    'value' => $use && $prod && $use[0] > 0.05 ? $nf($prod[0] / $use[0], 2) : '–',
                    'sub'   => 'produktion ÷ forbrug' . $cov($use),
                    'title' => '',
                ];
                break;
            case 'cop_varme':
            case 'cop_vv':
                $del = $key === 'cop_varme' ? 'varme' : 'vv';
                $now = time();
                $od = energi_opdelt($points, $now - $day, $now)[$del] ?? ['el' => [], 'prod' => []];
                $e = $pr = 0.0;
                foreach ($od['el'] as $h => $kwh) {
                    if (isset($od['prod'][$h])) {
                        $e += (float)$kwh;
                        $pr += (float)$od['prod'][$h];
                    }
                }
                $tiles[] = [
                    'key'   => $item,
                    'chart' => 'bar',
                    'label' => KEYFIG_COMPUTED[$key],
                    'value' => $e >= 0.05 ? $nf($pr / $e, 2) : '–',
                    'sub'   => $od['el'] ? ($del === 'varme' ? 'varme til gulv' : 'varmtvand') . ': ' . $nf($pr) . ' kWh ÷ ' . $nf($e) . ' kWh el'
                                         : 'ingen data seneste døgn',
                    'title' => '',
                ];
                break;
            case 'energi':
                [$use, $prod] = $energyOf();
                $tiles[] = [
                    'key'   => $item,
                    'chart' => 'bar',
                    'label' => KEYFIG_COMPUTED[$key],
                    'value' => $nf($use[0] ?? null) . ' / ' . $nf($prod[0] ?? null) . ' kWh',
                    'sub'   => 'el ind / varme ud' . $cov($use),
                    'title' => '',
                ];
                break;
            case 'internt':
                $iid = internal_addition_id($points);
                $d = $h1 = null;
                if ($iid !== null) {
                    $now = time();
                    $d  = array_sum(power_kwh_hourly($iid, $points, $now - $day, $now));
                    $h1 = array_sum(power_kwh_hourly($iid, $points, $now - 3600, $now));
                }
                $tiles[] = [
                    'key'   => $item,
                    'chart' => $iid !== null ? 'bar' : '',
                    'label' => KEYFIG_COMPUTED[$key],
                    'value' => $nf($d) . ' kWh',
                    'sub'   => $iid !== null ? 'seneste time ' . $nf($h1, 2) . ' kWh · ' . $points[$iid]['name'] . " ($iid) × tid"
                                             : 'ikke fundet – angiv id under Indstillinger',
                    'title' => '',
                ];
                break;
            case 'afrimning':
                $src = defrost_source($points);
                $n = null;
                $last = null;
                if ($src) {
                    $to = time();
                    $hours = defrost_hourly($src, $points, $to - $day, $to);
                    $n = array_sum($hours);
                    foreach ($hours as $h => $c) {
                        if ($c > 0) {
                            $last = $h;
                        }
                    }
                }
                $tiles[] = [
                    'key'   => $item,
                    'chart' => $src ? 'bar' : '',
                    'label' => KEYFIG_COMPUTED[$key],
                    'value' => $n === null ? '–' : (string)$n,
                    'sub'   => $src ? ($last ? 'seneste kl. ' . date('H', $last) . '-tiden · ' : '') . $src['kilde']
                                    : 'ikke fundet – angiv id under Indstillinger',
                    'title' => '',
                ];
                break;
            case 'pris':
                $kr = null;
                try {
                    $to = (intdiv(time(), 3600) + 1) * 3600;
                    foreach (hourly_cost(consumption_ids($points), $points, $to - $day, $to) as $r) {
                        if ($r['kr'] !== null) {
                            $kr = ($kr ?? 0.0) + $r['kr'];
                        }
                    }
                } catch (Throwable $e) {
                    error_log('nøgletal pris: ' . $e->getMessage());
                }
                [$use] = $energyOf();
                $tiles[] = [
                    'key'   => $item,
                    'chart' => 'bar',
                    'label' => KEYFIG_COMPUTED[$key],
                    'value' => $kr !== null ? $nf($kr, 2) . ' kr' : '–',
                    'sub'   => $kr !== null && ($use[0] ?? 0) > 0 ? $nf($kr / $use[0], 2) . ' kr/kWh i snit' : 'inkl. moms, tariffer og afgifter',
                    'title' => '',
                ];
                break;
        }
    }
    return $tiles;
}

/* ---------------------------------------------------------------------------
 * Graf for ét beregnet nøgletal (klik på feltet på oversigten)
 * ------------------------------------------------------------------------- */

/** Eltilskud i kWh pr. time i [from, to). */
function addition_hourly(array $points, int $from, int $to): array
{
    $src = addition_source($points);
    if (!$src) {
        return [];
    }
    return $src['type'] === 'counter'
        ? counter_deltas([$src['id']], $points, $from, $to)
        : power_kwh_hourly($src['id'], $points, $from, min($to, time()));
}

/**
 * Søjledata for et beregnet nøgletal over en periode.
 * range: 24h (pr. time), 7d (pr. time), 30d (pr. dag), 1y (pr. uge)
 */
function keyfig_chart(array $points, string $key, string $range): array
{
    $spans = ['24h' => [86400, 'hour'], '7d' => [7 * 86400, 'hour'], '30d' => [30 * 86400, 'day'], '1y' => [365 * 86400, 'week']];
    [$span, $gran] = $spans[$range] ?? $spans['24h'];
    if (in_array($key, ['k:afrimning', 'k:internt', 'k:tilskud'], true) && $range === '7d') {
        $gran = 'day'; // afrimninger pr. døgn
    }
    $to   = (intdiv(time(), 3600) + 1) * 3600;
    $from = $gran === 'hour' ? $to - $span : strtotime(date('Y-m-d', $to - $span));

    // Saml timeværdier pr. serie og gruppér i perioder
    $group = function (array $hourly) use ($gran, $range): array {
        $g = [];
        foreach ($hourly as $h => $v) {
            if ($v === null) {
                continue;
            }
            [$k, $start, $label] = period_of((int)$h, $gran);
            if ($range === '7d' && $gran === 'hour') {
                $label = date('j/n H', $start) . ':00';
            }
            $g[$k] ??= ['start' => $start, 'label' => $label, 'v' => 0.0];
            $g[$k]['v'] += $v;
        }
        ksort($g);
        return $g;
    };

    $series = [];
    $unit = 'kWh';
    switch ($key) {
        case 'k:tilskud':
            $series['Eltilskud'] = $group(addition_hourly($points, $from, $to));
            break;
        case 'k:energi':
        case 'k:cop':
            $use  = $group(energy_hourly('use', $points, $from, $to));
            $prod = $group(energy_hourly('prod', $points, $from, $to));
            if ($key === 'k:energi') {
                $series['Forbrug'] = $use;
                $series['Produktion'] = $prod;
            } else {
                $unit = '';
                $cop = [];
                foreach ($prod as $k => $r) {
                    if (($use[$k]['v'] ?? 0) > 0.05) {
                        $cop[$k] = ['start' => $r['start'], 'label' => $r['label'], 'v' => $r['v'] / $use[$k]['v']];
                    }
                }
                $series['COP'] = $cop;
            }
            break;
        case 'k:cop_varme':
        case 'k:cop_vv':
            $unit = '';
            $od = energi_opdelt($points, $from, min($to, time()))[$key === 'k:cop_varme' ? 'varme' : 'vv'] ?? ['el' => [], 'prod' => []];
            $el = $pr = [];
            foreach ($od['el'] as $h => $kwh) {
                if (isset($od['prod'][$h])) {
                    $el[$h] = (float)$kwh;
                    $pr[$h] = (float)$od['prod'][$h];
                }
            }
            $ge = $group($el);
            $cop = [];
            foreach ($group($pr) as $k => $r) {
                if (($ge[$k]['v'] ?? 0) >= 0.05) {
                    $cop[$k] = ['start' => $r['start'], 'label' => $r['label'], 'v' => $r['v'] / $ge[$k]['v']];
                }
            }
            $series[$key === 'k:cop_varme' ? 'COP gulv' : 'COP varmtvand'] = $cop;
            break;
        case 'k:internt':
            $iid = internal_addition_id($points);
            if ($iid === null) {
                return ['error' => 'Ingen parameter for internt tilskud fundet'];
            }
            $series['Internt tilskud'] = $group(power_kwh_hourly($iid, $points, $from, min($to, time())));
            break;
        case 'k:afrimning':
            $unit = 'stk';
            $src = defrost_source($points);
            if (!$src) {
                return ['error' => 'Ingen afrimningsparameter fundet'];
            }
            $series['Afrimninger'] = $group(defrost_hourly($src, $points, $from, min($to, time()), true));
            break;
        case 'k:pris':
            $unit = 'kr';
            $kr = [];
            foreach (hourly_cost(consumption_ids($points), $points, $from, $to) as $h => $r) {
                $kr[$h] = $r['kr'];
            }
            $series['Pris'] = $group($kr);
            break;
        default:
            return ['error' => 'Ukendt nøgletal'];
    }

    // Fælles akse med alle perioder
    $labels = [];
    foreach ($series as $rows) {
        foreach ($rows as $k => $r) {
            $labels[$k] = $r;
        }
    }
    ksort($labels);
    $out = [];
    foreach ($series as $name => $rows) {
        $out[] = [
            'name' => $name,
            'data' => array_map(fn($k) => isset($rows[$k]) ? round($rows[$k]['v'], 3) : null, array_keys($labels)),
        ];
    }
    return [
        'key'    => $key,
        'range'  => $range,
        'unit'   => $unit,
        'labels' => array_values(array_map(fn($r) => $r['label'], $labels)),
        'keys'   => array_map('strval', array_keys($labels)),
        'series' => $out,
    ];
}

/** Lægger serierne fra $b (fx brugerens egne tal) ind i $a på en fælles akse; navnene får $prefiks. */
function keyfig_merge(array $a, array $b, string $prefiks): array
{
    if (isset($a['error']) || isset($b['error']) || empty($b['series'])) {
        return $a;
    }
    $lab = [];
    foreach ([$a, $b] as $c) {
        foreach ($c['keys'] as $i => $k) {
            $lab[$k] ??= $c['labels'][$i];
        }
    }
    ksort($lab);
    $keys = array_map('strval', array_keys($lab));
    $map = function (array $c) use ($keys): array {
        $pos = array_flip($c['keys']);
        return array_map(fn($s) => ['name' => $s['name'],
            'data' => array_map(fn($k) => isset($pos[$k]) ? $s['data'][$pos[$k]] : null, $keys)], $c['series']);
    };
    $a['series'] = array_merge($map($a), array_map(fn($s) => ['name' => $prefiks . ': ' . $s['name'], 'data' => $s['data'], 'egen' => true], $map($b)));
    $a['labels'] = array_values($lab);
    $a['keys'] = $keys;
    return $a;
}

/* ---------------------------------------------------------------------------
 * Afrimninger
 * ------------------------------------------------------------------------- */

const DEFROST_RE = '/afrim|defrost/iu';

/** Tekst for en enum-værdi. */
function enum_text(array $p, float $v): ?string
{
    foreach (json_decode((string)($p['enum_values'] ?? ''), true) ?: [] as $e) {
        if (isset($e['value']) && (float)$e['value'] === $v) {
            return (string)($e['text'] ?? '');
        }
    }
    return null;
}

/**
 * Hvor kan afrimninger aflæses? Returnerer
 *   ['type' => counter|state|mode|since|alarm, 'id' => ?int, 'value' => ?float, 'kilde' => tekst]
 *   counter: tæller for antal afrimninger · state: status (til/fra) · mode: driftstilstand med værdien "Afrimning"
 *   since: tid siden seneste afrimning (nulstilles) · alarm: info-meddelelser "Afrimning"
 */
function defrost_source(array $points): ?array
{
    static $cacheAll = [];
    $cache = &$cacheAll[nummer()];
    if ($cache !== null) {
        return $cache ?: null;
    }
    // Personlig indstilling, ellers config.php (ejerens nummer)
    $cfgId = opt_id('afrimning_id');
    $want  = opt_id('afrimning_vaerdi');
    $GLOBALS['defrost_note'] = '';
    if ($cfgId !== '' && !isset($points[(int)$cfgId])) {
        $GLOBALS['defrost_note'] = "afrimning_id $cfgId findes ikke blandt varmepumpens parametre.";
        $cfgId = '';
    }
    $cfgId = $cfgId === '' ? null : (int)$cfgId;
    $candidates = [];
    if ($cfgId) {
        $candidates = [$cfgId];
    } else {
        foreach ($points as $id => $p) {
            if (!$p['writable'] && $p['value'] !== null) {
                $candidates[] = (int)$id;
            }
        }
    }
    $src = null;
    $name = fn(int $id) => $points[$id]['name'] . " ($id)";
    $isDefrost = fn(int $id) => preg_match(DEFROST_RE, $points[$id]['name']);
    $isSince = fn(int $id) => preg_match('/siden|since|tid\b|time|varighed|duration/iu', $points[$id]['name']);

    // 1. Tæller for antal afrimninger
    foreach ($candidates as $id) {
        if ($want === '' && ($cfgId || $isDefrost($id)) && preg_match('/antal|count|number|tæller|counter/iu', $points[$id]['name'])
            && in_array($points[$id]['unit'], ['', 'stk', 'pcs'], true)) {
            $src = ['type' => 'counter', 'id' => $id, 'value' => null, 'kilde' => $name($id) . ' – tæller'];
            break;
        }
    }
    // 2. Driftstilstand der har en værdi "Afrimning"
    if (!$src) {
        foreach ($candidates as $id) {
            // Flere værdier kan have samme tekst (fx afrimningens faser) – alle tæller med
            $values = [];
            $texts = [];
            foreach (json_decode((string)($points[$id]['enum_values'] ?? ''), true) ?: [] as $e) {
                // afrimning_vaerdi kan være teksten (fx "Afrimning") eller tallet bag den
                $match = $want !== ''
                    ? mb_strtolower(trim((string)($e['text'] ?? ''))) === mb_strtolower($want) || (string)($e['value'] ?? '') === $want
                    : preg_match(DEFROST_RE, (string)($e['text'] ?? '')) && !$isDefrost($id);
                if ($match && is_numeric($e['value'] ?? null)) {
                    $values[] = (float)$e['value'];
                    $texts[(string)($e['text'] ?? $e['value'])] = true;
                }
            }
            if ($values) {
                $src = ['type' => 'mode', 'id' => $id, 'value' => $values[0], 'values' => $values,
                        'kilde' => $name($id) . ' = "' . implode('" / "', array_keys($texts)) . '"'
                            . (count($values) > 1 ? ' (værdi ' . implode(', ', array_map(fn($v) => 0 + $v, $values)) . ')' : '')];
                break;
            }
        }
    }
    // Tekst angivet, men ikke set endnu: tekst-parametre får koden reserveret, så den genkendes
    if (!$src && $want !== '') {
        $p = $cfgId ? $points[$cfgId] : null;
        if ($p && (meta_get("tekst:$cfgId") !== null || ($p['value'] === null && is_text_value($p['str_val'])))) {
            [$code] = text_code($cfgId, null, $want);
            $src = ['type' => 'mode', 'id' => $cfgId, 'value' => $code, 'kilde' => $name($cfgId) . ' = "' . $want . '"'];
        } elseif ($p) {
            $known = array_map(fn($e) => (string)($e['text'] ?? $e['value']), json_decode((string)$p['enum_values'], true) ?: []);
            $GLOBALS['defrost_note'] = 'Teksten "' . $want . '" findes ikke blandt værdierne for ' . $name($cfgId)
                . ($known ? ': ' . implode(', ', $known) : '') . '. Nuværende værdi: ' . point_display($p) . '.';
        } else {
            $GLOBALS['defrost_note'] = 'Teksten "' . $want . '" blev ikke fundet i nogen parameter – angiv også afrimning_id.';
        }
        $cache = $src ?? false;
        return $src;
    }
    // 3. Status for afrimning (til/fra)
    if (!$src) {
        foreach ($candidates as $id) {
            $plain = $points[$id]['unit'] === '' || !empty($points[$id]['enum_values']);
            if (!$isSince($id) && ($cfgId || ($isDefrost($id) && $plain))) {
                $src = ['type' => 'state', 'id' => $id, 'value' => null, 'kilde' => $name($id) . ' – status'];
                break;
            }
        }
    }
    // 4. Tid siden seneste afrimning – hver nulstilling er en afrimning
    if (!$src) {
        foreach ($candidates as $id) {
            if (($cfgId || $isDefrost($id)) && $isSince($id)) {
                $src = ['type' => 'since', 'id' => $id, 'value' => null, 'kilde' => $name($id) . ' – nulstillinger'];
                break;
            }
        }
    }
    // 5. Info-meddelelser fra varmepumpen
    if (!$src) {
        try {
            $ast = db()->prepare('SELECT COUNT(*) FROM ' . t('Alarms') . " WHERE nummer = ? AND (header LIKE '%afrim%' OR header LIKE '%defrost%')");
            $ast->execute([nummer()]);
            $n = (int)$ast->fetchColumn();
            if ($n > 0) {
                $src = ['type' => 'alarm', 'id' => null, 'value' => null, 'kilde' => 'meddelelser "Afrimning" fra myUplink'];
            }
        } catch (Throwable $e) {
        }
    }
    $cache = $src ?? false;
    return $src;
}

/** Er afrimning i gang ved denne værdi? */
function defrost_active(array $src, array $p, float $v): bool
{
    if ($src['type'] === 'mode') {
        return in_array($v, $src['values'] ?? [$src['value']], true);
    }
    if (!empty($p['enum_values'])) {
        $t = (string)enum_text($p, $v);
        if (preg_match('/\b(fra|off|ikke|inaktiv|inactive|nej|no|slukket)\b/iu', $t)) {
            return false;
        }
        if ($t !== '' && preg_match('/afrim|defrost|\btil\b|\bon\b|aktiv|active|\bja\b|yes|i gang|running/iu', $t)) {
            return true;
        }
    }
    return $v > 0;
}

/**
 * Antal afrimninger pr. time i [from, to): [hour_ts => antal].
 * Med $fill udfyldes timer uden afrimninger med 0 (kun hvor der findes data).
 */
function defrost_hourly(array $src, array $points, int $from, int $to, bool $fill = false): array
{
    $pdo = db();
    $from = intdiv($from, 3600) * 3600;
    $out = [];
    $dataFrom = $from;

    if ($src['type'] === 'counter') {
        foreach (counter_deltas([$src['id']], $points, $from, $to) as $h => $d) {
            $out[$h] = max(0, (int)round($d));
        }
        $dataFrom = $out ? min(array_keys($out)) : $to;
    } elseif ($src['type'] === 'alarm') {
        $st = $pdo->prepare('SELECT created FROM ' . t('Alarms') . " WHERE nummer = ? AND (header LIKE '%afrim%' OR header LIKE '%defrost%') AND created >= ? AND created < ?");
        $st->execute([nummer(), $from, $to]);
        foreach ($st as $r) {
            $h = intdiv((int)$r['created'], 3600) * 3600;
            $out[$h] = ($out[$h] ?? 0) + 1;
        }
        $fst = $pdo->prepare('SELECT MIN(created) FROM ' . t('Alarms') . ' WHERE nummer = ?');
        $fst->execute([nummer()]);
        $first = (int)$fst->fetchColumn();
        $dataFrom = max($from, intdiv($first ?: $to, 3600) * 3600);
    } else {
        $id = $src['id'];
        $p = $points[$id];
        $prev = $pdo->prepare('SELECT value FROM ' . t('Readings') . ' WHERE nummer = ? AND parameter_id = ? AND ts < ? ORDER BY ts DESC LIMIT 1');
        $prev->execute([nummer(), $id, $from]);
        $last = $prev->fetchColumn();
        $last = $last === false ? null : (float)$last;
        $st = $pdo->prepare('SELECT ts, value FROM ' . t('Readings') . ' WHERE nummer = ? AND parameter_id = ? AND ts >= ? AND ts < ? ORDER BY ts');
        $st->execute([nummer(), $id, $from, $to]);
        $firstTs = null;
        foreach ($st as $r) {
            $v = (float)$r['value'];
            $firstTs ??= (int)$r['ts'];
            if ($last !== null) {
                $event = $src['type'] === 'since'
                    ? $v < $last - 0.01                                                       // nulstillet
                    : defrost_active($src, $p, $v) && !defrost_active($src, $p, $last);      // er gået i gang
                if ($event) {
                    $h = intdiv((int)$r['ts'], 3600) * 3600;
                    $out[$h] = ($out[$h] ?? 0) + 1;
                }
            }
            $last = $v;
        }
        $dataFrom = $firstTs === null ? $to : intdiv($firstTs, 3600) * 3600;
    }

    if ($fill) {
        for ($h = max($from, $dataFrom); $h < $to; $h += 3600) {
            $out[$h] ??= 0;
        }
    }
    ksort($out);
    return $out;
}

/** Til fejlsøgning: hvor mange målinger de seneste 30 døgn viser afrimning, og hvornår sidst. */
function defrost_stats(array $src, array $points): ?string
{
    if (!in_array($src['type'], ['mode', 'state'], true)) {
        return null;
    }
    $p = $points[$src['id']];
    $st = db()->prepare('SELECT ts, value FROM ' . t('Readings') . ' WHERE nummer = ? AND parameter_id = ? AND ts >= ? ORDER BY ts');
    $st->execute([nummer(), $src['id'], time() - 30 * 86400]);
    $n = $hits = 0;
    $last = null;
    $seen = [];
    foreach ($st as $r) {
        $n++;
        $v = (float)$r['value'];
        $seen[enum_text($p, $v) ?? (string)$v] = true;
        if (defrost_active($src, $p, $v)) {
            $hits++;
            $last = (int)$r['ts'];
        }
    }
    $txt = "$n målinger gemt, $hits med afrimning" . ($last ? ', sidst ' . date('d-m H:i', $last) : '');
    if ($seen) {
        $txt .= ' · værdier set: ' . implode(', ', array_keys($seen));
    }
    if ($p['writable']) {
        $txt .= ' · indstilling: gemmes kun når værdien skifter';
    }
    return $txt;
}

/* ---------------------------------------------------------------------------
 * Energilog (som i appen): forbrug og produktion i dag, uge, måned, år og i alt
 * ------------------------------------------------------------------------- */

/**
 * Tællernes samlede værdi præcis ved $start – null hvis der ikke er målt før.
 * Interpoleres mellem den sidste måling før og den første efter (rå målinger), så der ikke mistes
 * forbrug mellem to opsamlinger. Er de rå målinger ryddet, bruges timetabellen (slut på timen før /
 * start på timen efter).
 */
function counter_before(array $ids, array $points, int $start): ?float
{
    $sum = 0.0;
    foreach ($ids as $id) {
        $v = counter_at($id, $start);
        if ($v === null) {
            return null;
        }
        $sum += $v * ($points[$id]['unit'] === 'MWh' ? 1000 : 1);
    }
    return $sum;
}

/** Én tællers værdi ved tidspunktet $t (se counter_before). */
function counter_at(int $id, int $t): ?float
{
    static $q = null;
    $q ??= [
        'rb' => db()->prepare('SELECT ts, value FROM ' . t('Readings') . ' WHERE nummer = ? AND parameter_id = ? AND ts < ? ORDER BY ts DESC LIMIT 1'),
        'ra' => db()->prepare('SELECT ts, value FROM ' . t('Readings') . ' WHERE nummer = ? AND parameter_id = ? AND ts >= ? ORDER BY ts LIMIT 1'),
        'hb' => db()->prepare('SELECT hour_ts, max_value FROM ' . t('Hourly') . ' WHERE nummer = ? AND parameter_id = ? AND hour_ts < ? ORDER BY hour_ts DESC LIMIT 1'),
        'ha' => db()->prepare('SELECT hour_ts, min_value FROM ' . t('Hourly') . ' WHERE nummer = ? AND parameter_id = ? AND hour_ts >= ? ORDER BY hour_ts LIMIT 1'),
    ];
    $q['rb']->execute([nummer(), $id, $t]);
    $b = $q['rb']->fetch(PDO::FETCH_NUM);
    if ($b) {
        $q['ra']->execute([nummer(), $id, $t]);
        $a = $q['ra']->fetch(PDO::FETCH_NUM);
        [$t0, $v0] = [(int)$b[0], (float)$b[1]];
        if ($a && (int)$a[0] > $t0 && (int)$a[0] - $t0 <= 3 * 3600 && (float)$a[1] >= $v0) {
            return $v0 + ((float)$a[1] - $v0) * ($t - $t0) / ((int)$a[0] - $t0);
        }
        if ($t - $t0 <= 3 * 3600 || !$a) {
            return $v0;
        }
    }
    // Rå målinger ryddet (eller hul): brug timetabellen
    $h = intdiv($t, 3600) * 3600;
    $q['hb']->execute([nummer(), $id, $h]);
    $hb = $q['hb']->fetch(PDO::FETCH_NUM);
    if (!$hb) {
        return null;
    }
    $q['ha']->execute([nummer(), $id, $h]);
    $ha = $q['ha']->fetch(PDO::FETCH_NUM);
    if ($ha && (int)$ha[0] === $h && (int)$hb[0] === $h - 3600 && (float)$ha[1] >= (float)$hb[1]) {
        return ((float)$hb[1] + (float)$ha[1]) / 2;
    }
    return (float)$hb[1];
}

/** Første tidspunkt med målinger for tællerne. */
function counter_first(array $ids): ?int
{
    if (!$ids) {
        return null;
    }
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $st = db()->prepare('SELECT MIN(hour_ts) FROM ' . t('Hourly') . " WHERE nummer = ? AND parameter_id IN ($ph)");
    $st->execute([nummer(), ...$ids]);
    $v = $st->fetchColumn();
    return $v ? (int)$v : null;
}

/** Aktuel elektrisk effekt (kW) – som "Forbrug" øverst i appens energilog. */
function current_power(array $points): ?array
{
    $id = find_point($points, 'effekt_id', '/systemets effektforbrug|system power/iu', ['kW', 'W'])
        ?? find_point($points, 'effekt_id', '/effektforbrug|power consumption|momentan benyttet effekt/iu', ['kW', 'W']);
    if ($id === null) {
        return null;
    }
    $p = $points[$id];
    return ['id' => $id, 'name' => $p['name'], 'kw' => (float)$p['value'] * ($p['unit'] === 'W' ? 0.001 : 1)];
}

/**
 * Rækker til energiloggen. Forbrug/produktion i en periode = tællerens værdi nu minus værdien
 * før periodens start. Er der ikke målt før periodens start, markeres det med 'fra_start': for en ny
 * pumpe regnes fra tællerens start (som appen), ellers tælles kun det målte.
 */
function energilog(array $points, ?int $dag = null): array
{
    // $dag: midnat for en tidligere dag. Perioderne regnes så frem til slutningen af den dag
    // (dagen, ugen/måneden/året til og med dagen, i alt til og med dagen).
    $iDag = strtotime('today');
    if ($dag !== null && $dag >= $iDag) {
        $dag = null;
    }
    $ref = $dag ?? $iDag;
    $slut = $dag !== null ? $dag + 86400 : time();
    $use  = consumption_ids($points);
    $prod = production_ids($points);
    $totU = counter_total($use, $points);
    $totP = counter_total($prod, $points);
    $first = counter_first(array_merge($use, $prod));
    $periods = [
        'I dag'       => $ref,
        'Denne uge'   => strtotime('monday this week', $ref),
        'Denne måned' => strtotime(date('Y-m-01', $ref)),
        'I år'        => strtotime(date('Y-01-01', $ref)),
        'I alt'       => null,
    ];
    $now  = $slut;
    $hasU = $use || hourly_log_ids($points, 'use');
    $hasP = $prod || hourly_log_ids($points, 'prod');
    $sumUse  = fn(int $from) => $hasU ? array_sum(energy_hourly('use', $points, $from, $now)) : null;
    $sumProd = fn(int $from) => $hasP ? array_sum(energy_hourly('prod', $points, $from, $now)) : null;
    // COP opdelt på varme (gulv) og varmtvand: energien hentes én gang fra den tidligste periode og summeres pr. periode
    $opdFra = $first ?? strtotime(date('Y-01-01', $ref));
    $opdFra = max($opdFra, $now - 400 * 86400);
    $opdelt = energi_opdelt($points, $opdFra, $now);
    $delCop = function (?int $start) use ($opdelt, $opdFra): array {
        $ud = [];
        foreach ($opdelt as $k => $d) {
            $e = $p = 0.0;
            foreach ($d['el'] as $h => $kwh) {
                if ($h >= ($start ?? $opdFra) && isset($d['prod'][$h])) {
                    $e += (float)$kwh;
                    $p += (float)$d['prod'][$h];
                }
            }
            $ud[$k] = $e >= 0.05 ? $p / $e : null;
        }
        return $ud;
    };
    $rows = [];
    // Ny pumpe: forbrugstælleren stod på højst 50 kWh, da målingerne startede
    $nyPumpe = $first !== null && $hasU && $use && counter_start_value($use, $points) <= 50;
    foreach ($periods as $label => $start) {
        $fromStart = $start === null || $first === null || $start < $first;
        if (!$fromStart) {
            $u = $sumUse($start);
            $p = $sumProd($start);
        } elseif ($first !== null) {
            // Perioden begynder før målingerne. 'I alt' og en ny pumpe (tæller næsten 0 ved første måling):
            // tællerens værdi ved start + energien siden – ligesom appen. Ellers kendes forbruget før
            // målingerne ikke, så kun det målte tælles med (ellers fik dag, uge, måned og år samme tal).
            $medStart = $start === null || $nyPumpe;
            $u = $hasU ? ($medStart ? counter_start_value($use, $points) : 0.0) + $sumUse($first) : null;
            $p = $hasP ? ($medStart ? counter_start_value($prod, $points) : 0.0) + $sumProd($first) : null;
        } else {
            $u = $totU;
            $p = $totP;
        }
        $kr = null;
        if (($start ?? $first) !== null && $hasU) {
            try {
                foreach (hourly_cost($use, $points, $start ?? $first, $dag !== null ? $slut : time() + 3600) as $r) {
                    if ($r['kr'] !== null) {
                        $kr = ($kr ?? 0.0) + $r['kr'];
                    }
                }
            } catch (Throwable $e) {
                error_log('energilog pris: ' . $e->getMessage());
            }
        }
        $rows[] = [
            'label'     => $label,
            'forbrug'   => $u,
            'produktion'=> $p,
            'cop'       => $u !== null && $p !== null && $u > 0.05 ? $p / $u : null,
            'cop_dele'  => $delCop($start),
            'kr'        => $kr,
            'fra_start' => $fromStart && $start !== null,
        ];
    }
    return ['rows' => $rows, 'first' => $first, 'ny_pumpe' => $nyPumpe, 'use' => $use, 'prod' => $prod, 'dag' => $dag,
        'effekt' => $dag === null ? current_power($points) : null,
        'log_use' => hourly_log_ids($points, 'use'), 'log_prod' => hourly_log_ids($points, 'prod')];
}

/* ---------------------------------------------------------------------------
 * Internt tilskud: effekt (kW) lagt sammen over tid = energi (kWh)
 * ------------------------------------------------------------------------- */

/** Parameteren for effekten af det interne tilskud ('internt_tilskud_id' i config, ellers efter navn). */
function internal_addition_id(array $points): ?int
{
    $cfgId = opt_id('internt_tilskud_id');
    if ($cfgId !== '' && isset($points[(int)$cfgId])) {
        return (int)$cfgId;
    }
    return find_points($points, '/effekt internt tilskud|internt tilskud.*effekt|internal addition.*power|power.*internal addition/iu', ['kW', 'W'])[0] ?? null;
}

/**
 * Energi pr. time i [from, to) ud fra en effekt-parameter: hver måling gælder frem til den næste
 * (højst 30 min – længere huller tælles ikke med). Returnerer [hour_ts => kWh].
 */
function power_kwh_hourly(int $id, array $points, int $from, int $to): array
{
    $f = ($points[$id]['unit'] ?? '') === 'W' ? 0.001 : 1.0;
    $maxGap = 1800;
    $prev = db()->prepare('SELECT ts, value FROM ' . t('Readings') . ' WHERE nummer = ? AND parameter_id = ? AND ts < ? ORDER BY ts DESC LIMIT 1');
    $prev->execute([nummer(), $id, $from]);
    $rows = [];
    if ($r = $prev->fetch()) {
        $rows[] = [(int)$r['ts'], (float)$r['value']];
    }
    $st = db()->prepare('SELECT ts, value FROM ' . t('Readings') . ' WHERE nummer = ? AND parameter_id = ? AND ts >= ? AND ts < ? ORDER BY ts');
    $st->execute([nummer(), $id, $from, $to]);
    foreach ($st as $r) {
        $rows[] = [(int)$r['ts'], (float)$r['value']];
    }
    // Seneste måling gælder frem til nu (hvis den er frisk)
    if ($rows) {
        $end = min($to, time());
        [$lt] = end($rows);
        if ($end > $lt && $end - $lt <= $maxGap) {
            $rows[] = [$end, 0.0];
        }
    }
    $out = [];
    for ($i = 0; $i + 1 < count($rows); $i++) {
        [$t1, $v] = $rows[$i];
        $t2 = $rows[$i + 1][0];
        if ($t2 - $t1 > $maxGap) {
            continue;
        }
        $a = max($t1, $from);
        $b = min($t2, $to);
        while ($a < $b) { // fordel over timeskift
            $h = intdiv($a, 3600) * 3600;
            $e = min($b, $h + 3600);
            $out[$h] = ($out[$h] ?? 0.0) + $v * $f * ($e - $a) / 3600;
            $a = $e;
        }
    }
    ksort($out);
    return $out;
}

/* ---------------------------------------------------------------------------
 * Varmekreds: GP1-hastighed, flow (BF1), fremløb/retur, gradminutter og kompressor
 * ------------------------------------------------------------------------- */

/**
 * Id'er til varmekreds-siden – fra Indstillinger eller efter navn.
 * gp1, bt12, bt3, flow (l/min), hz (kompressorfrekvens), dm (gradminutter), prio (driftsprioritering).
 */
/** Kandidat-id'er for pumpens indstillinger for klimasystem 1, i prioriteret rækkefølge. */
const PUMPE_INDSTILLINGER = [
    'kurve'       => [47007, 40027, 26],
    'offset'      => [47011, 3671, 40031, 30], // 3671: bekræftet på S735
    'min_fremlob' => [47015, 40035, 34],
    'max_fremlob' => [47019, 40039, 38],
];

function heating_circuit_ids(array $points): array
{
    $navn = fn(int $id) => str_replace("\u{AD}", '', (string)$points[$id]['name']);
    // $skrivbar: også indstillinger, der kun gemmes ved ændring (gradminutter, driftsprioritering)
    $pick = function (string $cfgKey, string $re, ?array $units, callable $rank, bool $skrivbar = false, string $skip = '')
        use ($points, $navn): ?int {
        $c = opt_id($cfgKey);
        if ($c !== '' && isset($points[(int)$c])) {
            return (int)$c;
        }
        $ids = [];
        foreach ($points as $id => $p) {
            if ((!$skrivbar && $p['writable']) || $p['value'] === null || ($units !== null && !in_array($p['unit'], $units, true))) {
                continue;
            }
            if (preg_match($re, $navn((int)$id)) && ($skip === '' || !preg_match($skip, $navn((int)$id)))) {
                $ids[] = (int)$id;
            }
        }
        usort($ids, fn($a, $b) => [$rank($a), $a] <=> [$rank($b), $b]);
        return $ids[0] ?? null;
    };
    $ingen = fn($id) => 0;
    // Pumpeindstillinger: kun kendte kandidat-id'er (i prioriteret rækkefølge) med en realistisk værdi –
    // eller det id, brugeren selv har valgt under Indstillinger. Ingen gæt ud fra navne (det gav forkerte parametre).
    $indstilling = function (string $cfgKey, array $kandidater, float $min, float $max) use ($points): ?int {
        $c = opt_id($cfgKey);
        if ($c !== '' && isset($points[(int)$c])) {
            return (int)$c;
        }
        foreach ($kandidater as $id) {
            $v = $points[$id]['value'] ?? null;
            if ($v !== null && (float)$v >= $min && (float)$v <= $max) {
                return $id;
            }
        }
        return null;
    };
    $ids = [
        // foretræk den faktiske hastighed (måles hver gang) frem for status/indstilling
        'gp1'  => $pick('gp1_id', '/\bGP1\b/u', ['%'],
            fn($id) => (int)!preg_match('/hastighed|speed/iu', $navn($id)) + 2 * (int)$points[$id]['writable']),
        'bt12' => $pick('bt12_id', '/\bBT12\b/u', ['°C'], $ingen),
        'bt2'  => $pick('fremloeb_id', '/\bBT2\b/u', ['°C'], $ingen),
        'bt3'  => $pick('bt3_id', '/\bBT3\b/u', ['°C'], $ingen),
        // indstillinger: varmekurve (NIBE 0–15) og forskydning (−10…10); kun værdier i det interval kan vælges
        'kurve'      => $indstilling('kurve_id', PUMPE_INDSTILLINGER['kurve'], 0, 15),
        'offset'     => $indstilling('offset_id', PUMPE_INDSTILLINGER['offset'], -10, 10),
        'min_fremlob' => $indstilling('min_fremlob_id', PUMPE_INDSTILLINGER['min_fremlob'], 5, 80),
        'max_fremlob' => $indstilling('max_fremlob_id', PUMPE_INDSTILLINGER['max_fremlob'], 5, 80),
        // beregnet (ønsket) fremløb efter varmekurven – klimasystem 1 foretrækkes, køling udelades
        'beregnet' => $pick('beregnet_id', '/beregnet\s+fremløb|calculated\s+(supply|flow)/iu', ['°C'],
            fn($id) => (int)!preg_match('/\b(1|S1)\b|system 1/iu', $navn($id)), false, '/køl|cool/iu'),
        'flow' => $pick('flow_id', '/\bBF1\b|flowmåler|flow ?meter/iu', ['l/min', 'l/h'],
            fn($id) => (int)(bool)preg_match('/input|linbus/iu', $navn($id))),
        // pumpens eget modtryk via LIN-bus (S735: id 8307 "Modtryk LINbus (pumpe 1)")
        'modtryk' => $pick('modtryk_id', '/modtryk|back ?pressure/iu', null,
            fn($id) => (int)!preg_match('/pumpe ?1|pump ?1|GP1/iu', $navn($id)) + (int)($id !== 8307)),
        'hz'   => find_point($points, 'kompressor_id', '/kompressor.*frekv|compressor.*freq/iu', ['Hz']),
        'dm'   => $pick('dm_id', '/gradminut|degree ?minut/iu', ['DM'], $ingen, true, '/start|tilskud|addition|diff|interval/iu'),
        'prio' => $pick('prio_id', '/driftsprioritering|\bprioritet\b|priority/iu', null,
            fn($id) => (int)empty($points[$id]['enum_values']), true, '/demand|behov|varmtvand|hot water/iu'),
    ];
    // talværdien for "Varme" i driftsprioriteringen (NIBE: 1)
    $ids['prio_varme'] = null;
    if ($ids['prio'] !== null) {
        foreach (json_decode((string)($points[$ids['prio']]['enum_values'] ?? ''), true) ?: [] as $e) {
            if (preg_match('/^(varme|heat|heating)$/iu', trim((string)($e['text'] ?? '')))) {
                $ids['prio_varme'] = (float)$e['value'];
            }
        }
        if ($ids['prio_varme'] === null) {
            $ids['prio'] = null; // ukendt kodning: brug den ikke
        }
    }
    return $ids;
}

/**
 * Den faktiske varmekurve: timegennemsnit af beregnet fremløb mod udetemperaturen (BT1) de seneste $dage.
 * myUplink sender ikke kurvens indstilling for alle pumper (fx S735), men det beregnede fremløb viser,
 * hvad kurven + forskydningen giver i praksis. 'kurve' er medianen pr. hel grad udetemperatur.
 */
function varmekurve_faktisk(array $points, int $dage = 30): array
{
    $vk = heating_circuit_ids($points);
    $ude = outdoor_id($points);
    if ($vk['beregnet'] === null || $ude === null) {
        return [];
    }
    $st = db()->prepare('SELECT u.hour_ts, u.avg_value AS ude, b.avg_value AS fl FROM ' . t('Hourly') . ' u
        JOIN ' . t('Hourly') . ' b ON b.nummer = u.nummer AND b.hour_ts = u.hour_ts AND b.parameter_id = ?
        WHERE u.nummer = ? AND u.parameter_id = ? AND u.hour_ts >= ? ORDER BY u.hour_ts');
    $st->execute([$vk['beregnet'], nummer(), $ude, time() - $dage * 86400]);
    $pkt = [];
    $spand = [];
    foreach ($st as $r) {
        $x = round((float)$r['ude'], 1);
        $y = round((float)$r['fl'], 1);
        $pkt[] = [$x, $y, (int)$r['hour_ts']];
        $spand[(int)round($x)][] = $y;
    }
    ksort($spand);
    $kurve = [];
    foreach ($spand as $x => $ys) {
        sort($ys);
        $kurve[] = [$x, $ys[intdiv(count($ys), 2)], count($ys)];
    }
    $med = array_column($kurve, 1);
    return ['punkter' => $pkt, 'kurve' => $kurve, 'min' => $med ? min($med) : null, 'max' => $med ? max($med) : null,
        'ude_min' => $kurve ? $kurve[0][0] : null, 'ude_max' => $kurve ? end($kurve)[0] : null];
}

/**
 * Energieffektivitet for ét døgn (fra midnat): pr. time el (kWh), varme (kWh), COP for timen og
 * løbende COP for dagen (summeret varme ÷ summeret el fra midnat til og med timen) samt udetemperatur.
 */
function effektivitet_dag(array $points, int $t0): array
{
    $t1 = strtotime('+1 day', $t0);
    $el = energy_hourly('use', $points, $t0, $t1);
    $varme = energy_hourly('prod', $points, $t0, $t1);
    $ude = [];
    if (($uid = outdoor_id($points)) !== null) {
        $st = db()->prepare('SELECT hour_ts, avg_value FROM ' . t('Hourly') . ' WHERE nummer = ? AND parameter_id = ? AND hour_ts >= ? AND hour_ts < ?');
        $st->execute([nummer(), $uid, $t0, $t1]);
        foreach ($st as $r) {
            $ude[(int)$r['hour_ts']] = round((float)$r['avg_value'], 1);
        }
    }
    $opdelt = energi_opdelt($points, $t0, $t1);
    $sum = ['varme' => [0.0, 0.0], 'vv' => [0.0, 0.0]];   // [el, produceret]
    $timer = [];
    $sumEl = $sumVarme = 0.0;
    for ($h = $t0; $h < $t1 && $h <= time(); $h += 3600) {
        $dele = [];
        foreach ($opdelt as $k => $d) {
            $de = isset($d['el'][$h]) ? (float)$d['el'][$h] : null;
            $dp = isset($d['prod'][$h]) ? (float)$d['prod'][$h] : null;
            if ($de !== null && $dp !== null) {
                $sum[$k][0] += $de;
                $sum[$k][1] += $dp;
            }
            $dele[$k . '_el'] = $de === null ? null : round($de, 3);
            $dele[$k . '_prod'] = $dp === null ? null : round($dp, 3);
            $dele[$k . '_cop'] = $de !== null && $dp !== null && $de >= 0.05 ? round($dp / $de, 2) : null;
            $dele[$k . '_cop_dag'] = $sum[$k][0] >= 0.05 ? round($sum[$k][1] / $sum[$k][0], 2) : null;
        }
        $e = isset($el[$h]) ? (float)$el[$h] : null;
        $v = isset($varme[$h]) ? (float)$varme[$h] : null;
        if ($e !== null && $v !== null) {
            $sumEl += $e;
            $sumVarme += $v;
        }
        $timer[] = [
            't' => $h, 'h' => (int)date('G', $h), 'el' => $e === null ? null : round($e, 3), 'varme' => $v === null ? null : round($v, 3),
            'cop' => $e !== null && $v !== null && $e >= 0.05 ? round($v / $e, 2) : null,
            'cop_dag' => $sumEl >= 0.05 ? round($sumVarme / $sumEl, 2) : null,
            'ude' => $ude[$h] ?? null,
        ] + $dele;
    }
    $med = array_values(array_filter($timer, fn($r) => $r['cop'] !== null));
    $hele = array_values(array_filter($med, fn($r) => $r['t'] + 3600 <= time()));   // kun afsluttede timer
    return [
        'timer' => $timer, 'el' => round($sumEl, 2), 'varme' => round($sumVarme, 2),
        'cop' => $sumEl >= 0.05 ? round($sumVarme / $sumEl, 2) : null,
        'seneste' => $hele ? end($hele) : null,
        'bedste' => $med ? max(array_column($med, 'cop')) : null,
        'daarligste' => $med ? min(array_column($med, 'cop')) : null,
        'dele' => array_map(fn($s) => ['el' => round($s[0], 2), 'prod' => round($s[1], 2),
            'cop' => $s[0] >= 0.05 ? round($s[1] / $s[0], 2) : null], $sum),
        'har_dele' => (bool)array_filter($sum, fn($s) => $s[0] > 0 || $s[1] > 0),
    ];
}

/**
 * Energi pr. time opdelt på varme (gulvvarme/rum) og varmtvand: [del => ['el' => [h => kWh], 'prod' => [h => kWh]]].
 * Pumpens energilog for "seneste time" bruges, hvis den findes for typen; ellers de samlede tællere.
 * Mangler elforbruget til varmtvand, regnes det som samlet elforbrug minus elforbruget til varme.
 */
function energi_opdelt(array $points, int $t0, int $t1): array
{
    $type = function (int $id) use ($points): ?string {
        $n = str_replace("\u{AD}", '', (string)$points[$id]['name']);
        if (preg_match('/varmt ?vand|hot ?water|brugsvand/iu', $n)) {
            return 'vv';
        }
        if (preg_match('/køl|cool|pool/iu', $n)) {
            return null;
        }
        return preg_match('/varme|heating/iu', $n) ? 'varme' : null;
    };
    $del = fn(array $ids, string $t) => array_values(array_filter($ids, fn($id) => $type($id) === $t));
    // samlede tællere for produceret energi pr. type
    $taellere = [];
    foreach ($points as $id => $p) {
        if (in_array($p['unit'], ['kWh', 'MWh'], true) && !$p['writable']
            && !preg_match('/seneste time|last hour|previous hour/iu', (string)$p['name'])
            && preg_match('/produc|produkt|afgivet|leveret|delivered|generated/iu', (string)$p['name'])
            && !preg_match('/forbrug|consum|used|brugt|tilført|supplied/iu', (string)$p['name'])) {
            $taellere[] = (int)$id;
        }
    }
    $ud = [];
    foreach (['varme', 'vv'] as $t) {
        $logP = $del(hourly_log_ids($points, 'prod'), $t);
        $logE = $del(hourly_log_ids($points, 'use'), $t);
        $ud[$t] = [
            'prod' => $logP ? hourly_log_kwh($logP, $t0, $t1) : (($tl = $del($taellere, $t)) ? counter_deltas($tl, $points, $t0, $t1) : []),
            'el' => $logE ? hourly_log_kwh($logE, $t0, $t1) : null,
        ];
    }
    // elforbrug til varmtvand = samlet − varme, når pumpen ikke logger det særskilt
    if ($ud['vv']['el'] === null && $ud['varme']['el'] !== null) {
        // samlet elforbrug fra den akkumulerede tæller (energiloggen for "seneste time" dækker her kun varme)
        $total = counter_deltas(consumption_ids($points), $points, $t0, $t1);
        $ud['vv']['el'] = [];
        foreach ($total as $h => $e) {
            if (isset($ud['varme']['el'][$h])) {
                $ud['vv']['el'][$h] = max(0.0, (float)$e - (float)$ud['varme']['el'][$h]);
            }
        }
    }
    foreach ($ud as &$d) {
        $d['el'] ??= [];
    }
    return $ud;
}

/** Varmeeffekt ud fra flow og temperaturforskel (vand: 4,18 kJ/kg·K). */
function kreds_effekt(?float $flowLmin, ?float $dt): ?float
{
    return $flowLmin === null || $dt === null ? null : $flowLmin / 60 * 4.18 * $dt;
}

/**
 * Dag for dag de seneste $dage dage: gennemsnit af GP1, flow, BT12 − BT3, kompressorfrekvens og
 * beregnet varmeeffekt – kun målinger mens kompressoren kører på varme (ikke varmtvand), så dagene
 * kan sammenlignes. 'flow_pr_gp1' = l/min pr. 10 % pumpehastighed: falder det over dage ved samme
 * pumpehastighed, er modstanden i kredsen steget. $flowFaktor omregner flowet til l/min.
 */
/** Margin om perioder uden varmedrift, hvor varmekredsens målinger stadig er påvirket (sekunder). */
const VARME_FOER = 3 * 60;
const VARME_EFTER = 10 * 60;

function varmekreds_dage(array $ids, int $dage = 30, float $flowFaktor = 1.0): array
{
    $need = array_filter([$ids['gp1'], $ids['flow'], $ids['bt12'], $ids['bt3'], $ids['hz']]);
    if (count($need) < 5) {
        return [];
    }
    $from = strtotime('today', time()) - ($dage - 1) * 86400;
    $ph = implode(',', array_fill(0, count($need), '?'));
    $st = db()->prepare('SELECT parameter_id, ts, value FROM ' . t('Readings') . " WHERE nummer = ? AND parameter_id IN ($ph) AND ts >= ? ORDER BY ts");
    $st->execute(array_merge([nummer()], array_values($need), [$from]));
    $byTs = [];
    foreach ($st as $r) {
        $byTs[(int)$r['ts']][(int)$r['parameter_id']] = (float)$r['value'];
    }

    // driftsprioritering gemmes kun ved ændring: tag seneste værdi før hvert tidspunkt
    $prio = [];
    if ($ids['prio'] !== null) {
        $b = db()->prepare('SELECT ts, value FROM ' . t('Readings') . ' WHERE nummer = ? AND parameter_id = ? AND ts < ? ORDER BY ts DESC LIMIT 1');
        $b->execute([nummer(), $ids['prio'], $from]);
        $prio = $b->fetchAll(PDO::FETCH_NUM);
        $a = db()->prepare('SELECT ts, value FROM ' . t('Readings') . ' WHERE nummer = ? AND parameter_id = ? AND ts >= ? ORDER BY ts');
        $a->execute([nummer(), $ids['prio'], $from]);
        $prio = array_merge($prio, $a->fetchAll(PDO::FETCH_NUM));
    }

    // Perioder uden ren varmedrift, udvidet med VARME_FOER før og VARME_EFTER efter
    $vaek = [];
    $start = null;
    foreach ($prio as [$t, $val]) {
        $erVarme = (float)$val === $ids['prio_varme'];
        if (!$erVarme && $start === null) {
            $start = (int)$t;
        } elseif ($erVarme && $start !== null) {
            $vaek[] = [$start - VARME_FOER, (int)$t + VARME_EFTER];
            $start = null;
        }
    }
    if ($start !== null) {
        $vaek[] = [$start - VARME_FOER, PHP_INT_MAX];
    }

    $days = [];
    $vi = 0;
    foreach ($byTs as $ts => $v) {
        while ($vi < count($vaek) && $vaek[$vi][1] <= $ts) {
            $vi++;
        }
        if ($vi < count($vaek) && $ts >= $vaek[$vi][0]) {
            continue; // varmtvand/fra – eller lige før/efter, hvor temperaturerne stadig er påvirket
        }
        if (count($v) < 5 || $v[$ids['hz']] < 1 || $v[$ids['gp1']] <= 0) {
            continue; // kompressoren står stille eller mangler målinger
        }
        $flow = $v[$ids['flow']] * $flowFaktor;
        $dt = $v[$ids['bt12']] - $v[$ids['bt3']];
        $d = date('Y-m-d', $ts);
        $days[$d] ??= ['dato' => $d, 'n' => 0, 'gp1' => 0.0, 'flow' => 0.0, 'dt' => 0.0, 'hz' => 0.0, 'kw' => 0.0];
        $days[$d]['n']++;
        $days[$d]['gp1'] += $v[$ids['gp1']];
        $days[$d]['flow'] += $flow;
        $days[$d]['dt'] += $dt;
        $days[$d]['hz'] += $v[$ids['hz']];
        $days[$d]['kw'] += kreds_effekt($flow, $dt);
    }
    foreach ($days as &$d) {
        foreach (['gp1', 'flow', 'dt', 'hz', 'kw'] as $k) {
            $d[$k] = round($d[$k] / $d['n'], 2);
        }
        $d['flow_pr_gp1'] = $d['gp1'] > 0 ? round($d['flow'] / $d['gp1'] * 10, 2) : null;
    }
    unset($d);
    ksort($days);
    return array_values($days);
}

/**
 * Vurdering af udviklingen: sammenlign flow pr. pumpehastighed de seneste 3 dage med de
 * foregående dage. Kun dage med mindst 6 målinger i varmedrift tæller.
 * Returnerer ['niveau' => 'ok'|'gul'|'roed'|'ukendt', 'tekst' => …, 'aendring' => % eller null].
 */
function varmekreds_vurdering(array $dage): array
{
    $gode = array_values(array_filter($dage, fn($d) => $d['n'] >= 6 && $d['flow_pr_gp1'] !== null));
    if (count($gode) < 6) {
        return ['niveau' => 'ukendt', 'aendring' => null,
            'tekst' => 'Der er endnu ikke nok dage med varmedrift til at vurdere udviklingen (kræver mindst 6).'];
    }
    $med = function (array $a): float {
        sort($a);
        $n = count($a);
        return $n % 2 ? $a[intdiv($n, 2)] : ($a[$n / 2 - 1] + $a[$n / 2]) / 2;
    };
    $nye = array_slice($gode, -3);
    $gamle = array_slice($gode, 0, -3);
    $ref = $med(array_column($gamle, 'flow_pr_gp1'));
    $nu = $med(array_column($nye, 'flow_pr_gp1'));
    if ($ref <= 0) {
        return ['niveau' => 'ukendt', 'aendring' => null, 'tekst' => 'Kan ikke beregne en sammenligning.'];
    }
    $pct = ($nu - $ref) / $ref * 100;
    $tal = number_format(abs($pct), 0, ',', '.') . ' %';
    if ($pct <= -25) {
        return ['niveau' => 'roed', 'aendring' => $pct, 'tekst' => "Flowet ved samme pumpehastighed er faldet $tal de seneste 3 dage i forhold til før. "
            . 'Det tyder på øget modstand i vandkredsen – fx et snavsfilter, luft eller en ventil, der er lukket. Tjek snavsfilteret.'];
    }
    if ($pct <= -12) {
        return ['niveau' => 'gul', 'aendring' => $pct, 'tekst' => "Flowet ved samme pumpehastighed er faldet $tal de seneste 3 dage i forhold til før. "
            . 'Hold øje med, om det fortsætter. Lukkede gulvvarmekredse (termostater) kan også give et fald.'];
    }
    return ['niveau' => 'ok', 'aendring' => $pct, 'tekst' => 'Flowet ved samme pumpehastighed er stabilt'
        . ($pct >= 0 ? ' (' . ($pct >= 0.5 ? '+' : '') . number_format($pct, 0, ',', '.') . ' %)' : " (−$tal)")
        . ' i forhold til de foregående dage – ingen tegn på, at kredsen stopper til.'];
}

/** Id for udetemperaturen (BT1) – samme valg som nøgletallene. */
function outdoor_id(array $points): ?int
{
    return find_point($points, 'ude_id', '/\bBT1\b|^ude|udetemp|outdoor/iu', ['°C']);
}

/**
 * Døgn for døgn i [from, to): gennemsnitlig udetemperatur, forbrug, produktion, pris
 * og forbruget time for time. Nøglen er den lokale dato (Y-m-d).
 */
function history_days(array $points, int $from, int $to): array
{
    $days = [];
    $day = function (int $h) use (&$days): array {
        $d = date('Y-m-d', $h);
        $days[$d] ??= ['dato' => $d, 'ude_sum' => 0.0, 'ude_n' => 0, 'forbrug' => null, 'produktion' => null,
            'kr' => null, 'timer' => 0, 'timer_use' => []];
        return [$d];
    };

    $ude = outdoor_id($points);
    if ($ude !== null) {
        $st = db()->prepare('SELECT hour_ts, avg_value FROM ' . t('Hourly') . ' WHERE nummer = ? AND parameter_id = ? AND hour_ts >= ? AND hour_ts < ?');
        $st->execute([nummer(), $ude, $from, $to]);
        foreach ($st as $r) {
            [$d] = $day((int)$r['hour_ts']);
            $days[$d]['ude_sum'] += (float)$r['avg_value'];
            $days[$d]['ude_n']++;
        }
    }

    $priser = [];
    $st = db()->prepare('SELECT hour_ts, total FROM ' . t('Prices') . ' WHERE nummer = ? AND hour_ts >= ? AND hour_ts < ?');
    $st->execute([nummer(), $from, $to]);
    foreach ($st as $r) {
        $priser[(int)$r['hour_ts']] = (float)$r['total'];
    }

    foreach (energy_hourly('use', $points, $from, $to) as $h => $kwh) {
        [$d] = $day($h);
        $days[$d]['forbrug'] = ($days[$d]['forbrug'] ?? 0.0) + $kwh;
        $days[$d]['timer']++;
        $days[$d]['timer_use'][(int)date('G', $h)] = ($days[$d]['timer_use'][(int)date('G', $h)] ?? 0.0) + $kwh;
        if (isset($priser[$h])) {
            $days[$d]['kr'] = ($days[$d]['kr'] ?? 0.0) + $kwh * $priser[$h];
        }
    }
    foreach (energy_hourly('prod', $points, $from, $to) as $h => $kwh) {
        [$d] = $day($h);
        $days[$d]['produktion'] = ($days[$d]['produktion'] ?? 0.0) + $kwh;
    }

    foreach ($days as &$r) {
        $r['ude'] = $r['ude_n'] ? $r['ude_sum'] / $r['ude_n'] : null;
        $r['cop'] = ($r['forbrug'] ?? 0) > 0.05 && $r['produktion'] !== null ? $r['produktion'] / $r['forbrug'] : null;
        // Et helt døgn: forbrug for (næsten) alle timer og udetemperatur for de fleste
        $r['hel'] = $r['timer'] >= 22 && $r['ude_n'] >= 20;
        unset($r['ude_sum']);
    }
    unset($r);
    ksort($days);
    return $days;
}

/**
 * De $antal seneste hele døgn (før den valgte dag) med omtrent samme gennemsnitlige
 * udetemperatur. Tolerancen udvides fra ±1 til ±3 °C, til der er nok dage; mangler der
 * stadig, bruges også dage efter den valgte dag.
 */
function history_compare(array $days, string $dato, int $antal = 10): array
{
    $ref = $days[$dato]['ude'] ?? null;
    if ($ref === null) {
        return ['tol' => null, 'dage' => []];
    }
    $valgt = [];
    $tol = 1.0;
    foreach ([1.0, 2.0, 3.0] as $tol) {
        $foer = $efter = [];
        foreach ($days as $d => $r) {
            if ($d === $dato || !$r['hel'] || abs($r['ude'] - $ref) > $tol + 1e-9) {
                continue;
            }
            if ($d < $dato) {
                $foer[] = $d;
            } else {
                $efter[] = $d;
            }
        }
        $valgt = array_slice(array_reverse($foer), 0, $antal);
        if (count($valgt) < $antal) {
            $valgt = array_merge($valgt, array_slice($efter, 0, $antal - count($valgt)));
        }
        if (count($valgt) >= $antal) {
            break;
        }
    }
    rsort($valgt);
    return ['tol' => $tol, 'dage' => $valgt];
}

// husstande() ligger i bootstrap.php (bruges også til valg af husstand).

/** energilog() for et andet nummer; det aktive nummer gendannes bagefter. */
function energilog_for(int $nr, ?int $dag = null): array
{
    static $cache = [];
    $k = $nr . ':' . ($dag ?? '');
    if (isset($cache[$k])) {
        return $cache[$k];
    }
    $gammel = Nummer::get();
    try {
        Nummer::set($nr);
        return $cache[$k] = energilog(load_points(), $dag);
    } finally {
        Nummer::set($gammel);
    }
}

/**
 * Tal at sammenligne med: én husstand ($valg = nummer) eller gennemsnittet af alle andre ('gns').
 * Returnerer [label => ['forbrug', 'produktion', 'cop', 'kr', 'n', 'ufuld']] – n = antal husstande i tallet,
 * ufuld = antal af dem, der ikke er målt hele perioden.
 */
function energilog_sammenlign(string $valg, int $egen, ?int $dag = null): array
{
    $numre = $valg === 'gns'
        ? array_values(array_filter(husstande(), fn($n) => $n !== $egen))
        : [(int)$valg];
    $sum = [];
    $effekt = [];
    foreach ($numre as $nr) {
        $el = energilog_for($nr, $dag);
        if ($el['effekt'] !== null) {
            $effekt[] = (float)$el['effekt']['kw'];
        }
        foreach ($el['rows'] as $r) {
            $s = &$sum[$r['label']];
            $s ??= ['forbrug' => [], 'produktion' => [], 'kr' => [], 'ufuld' => 0, 'cop_varme' => [], 'cop_vv' => []];
            if ($r['label'] === 'I alt') {
                continue; // husstandene er startet på forskellige tidspunkter
            }
            // Ikke målt hele perioden (ny pumpe tæller som hel: regnet fra tællerens start). Tallet
            // bruges stadig, men markeres.
            if ($r['fra_start'] && !$el['ny_pumpe']) {
                $s['ufuld']++;
            }
            foreach (['forbrug', 'produktion', 'kr'] as $k) {
                if ($r[$k] !== null) {
                    $s[$k][] = (float)$r[$k];
                }
            }
            foreach (['varme', 'vv'] as $k) {
                if (($r['cop_dele'][$k] ?? null) !== null) {
                    $s['cop_' . $k][] = (float)$r['cop_dele'][$k];
                }
            }
            unset($s);
        }
    }
    $gns = fn(array $v) => $v ? array_sum($v) / count($v) : null;
    $out = [];
    foreach ($sum as $label => $s) {
        $u = $gns($s['forbrug']);
        $p = $gns($s['produktion']);
        $out[$label] = ['forbrug' => $u, 'produktion' => $p, 'kr' => $gns($s['kr']),
            'cop' => $u !== null && $p !== null && $u > 0.05 ? $p / $u : null, 'n' => count($s['forbrug']),
            'ufuld' => $s['ufuld'], 'cop_dele' => ['varme' => $gns($s['cop_varme']), 'vv' => $gns($s['cop_vv'])]];
    }
    $out['_effekt'] = ['kw' => $effekt ? array_sum($effekt) / count($effekt) : null, 'n' => count($effekt)];
    return $out;
}

/**
 * Beskrivelser af husstandene fra adgangssystemet: [nummer => beskrivelse] for dette projekt.
 * Kun læsning (BrugerAdgang styres fra admin-siden); kun beskrivelsen – ikke brugernes navne eller mails.
 */
function husstand_beskrivelser(): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $cache = [];
    $projekt = (string)($GLOBALS['vp_bruger']['projekt'] ?? '');
    if ($projekt === '' && delt() !== null) {
        $projekt = (string)meta_get('del_projekt', (int)delt()['nummer']); // gemt da linket blev lavet
    }
    if ($projekt === '' || !function_exists('auth_config') || !function_exists('auth_connect')) {
        return $cache;
    }
    try {
        $config = auth_config();
        $pdo = auth_connect($config);
        if (!$pdo instanceof PDO) {
            return $cache;
        }
        $t = auth_tables($config);
        $st = $pdo->prepare('SELECT Nummer, MIN(NULLIF(TRIM(Beskrivelse), \'\')) AS B FROM ' . auth_qi($t['adgang'])
            . ' WHERE Projekt = ? GROUP BY Nummer');
        $st->execute([$projekt]);
        foreach ($st as $r) {
            if ($r['B'] !== null) {
                $cache[(int)$r['Nummer']] = (string)$r['B'];
            }
        }
    } catch (Throwable $e) {
        error_log('husstand_beskrivelser: ' . $e->getMessage());
    }
    return $cache;
}
