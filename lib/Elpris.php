<?php
declare(strict_types=1);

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
        $c = cfg('elpris') ?? [];
        $net = $c['netselskab'] ?? 'radius';
        if (is_string($net)) {
            $net = self::NETSELSKABER[strtolower($net)] ?? self::NETSELSKABER['radius'];
        }
        return [
            'omraade'    => strtoupper((string)($c['omraade'] ?? 'DK2')),
            'net'        => $net + ['navn' => 'Netselskab'],
            'tillaeg'    => (float)($c['tillaeg'] ?? 0.0),
            'moms'       => (float)($c['moms'] ?? 0.25),
            'forbrug_id' => $c['forbrug_id'] ?? null,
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
            (hour_ts, spot, nettarif, systemtarif, transmission, elafgift, tillaeg, total, updated)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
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
                $h, $parts['spot'], $parts['nettarif'], $parts['systemtarif'], $parts['transmission'],
                $parts['elafgift'], $s['tillaeg'], round($sum * (1 + $s['moms']), 6), time(),
            ]);
            $n++;
        }
        return $n;
    }

    /** Spotpris i kr/kWh pr. time (UTC-timestamp for timens start). */
    private function spot(string $area, int $from, int $to): array
    {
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
        return $out;
    }

    /** Prislister for en afgift/tarif (caches i 12 timer). */
    private function charge(string $gln, string $code): array
    {
        $key = 'tarif_' . md5($gln . '|' . $code);
        $cached = json_decode((string)meta_get($key), true);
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
        meta_set($key, json_encode(['t' => time(), 'r' => $records]));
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
    $cfgIds = Elpris::settings()['forbrug_id'];
    if ($cfgIds !== null && $cfgIds !== '' && $cfgIds !== []) {
        return array_values(array_filter(array_map('intval', (array)$cfgIds), fn($id) => isset($points[$id])));
    }
    $best = [];
    foreach ($points as $id => $p) {
        if (!in_array($p['unit'], ['kWh', 'MWh'], true) || $p['writable']) {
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
 * Forbrug og pris pr. time i [from, to).
 * Returnerer [hour_ts => ['kwh' => ?float, 'pris' => ?float, 'kr' => ?float]]
 */
function hourly_cost(array $ids, array $points, int $from, int $to): array
{
    $from = intdiv($from, 3600) * 3600;
    $pdo = db();
    $rows = [];

    // Priser
    $st = $pdo->prepare('SELECT hour_ts, total FROM ' . t('Prices') . ' WHERE hour_ts >= ? AND hour_ts < ? ORDER BY hour_ts');
    $st->execute([$from, $to]);
    foreach ($st as $r) {
        $rows[(int)$r['hour_ts']] = ['kwh' => null, 'pris' => (float)$r['total'], 'kr' => null];
    }

    // Forbrug = stigning i tæller(e) fra timen før
    if ($ids) {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = $pdo->prepare('SELECT parameter_id, hour_ts, max_value FROM ' . t('Hourly') . "
            WHERE parameter_id IN ($ph) AND hour_ts >= ? AND hour_ts < ? ORDER BY hour_ts");
        $st->execute([...$ids, $from - 3 * 3600, $to]);
        $series = [];
        foreach ($st as $r) {
            $f = ($points[(int)$r['parameter_id']]['unit'] ?? '') === 'MWh' ? 1000 : 1;
            $series[(int)$r['parameter_id']][(int)$r['hour_ts']] = (float)$r['max_value'] * $f;
        }
        foreach ($series as $vals) {
            $prev = null;
            foreach ($vals as $h => $v) {
                if ($prev !== null && $h >= $from) {
                    $d = $v - $prev[1];
                    $hours = max(1, ($h - $prev[0]) / 3600);
                    // Spring nulstillinger og urimelige spring over
                    if ($d >= 0 && $d <= 30 * $hours) {
                        // fordel jævnt hvis der mangler timer imellem
                        for ($k = 0; $k < $hours; $k++) {
                            $hh = $h - (int)($k * 3600);
                            $rows[$hh] ??= ['kwh' => null, 'pris' => null, 'kr' => null];
                            $rows[$hh]['kwh'] = ($rows[$hh]['kwh'] ?? 0) + $d / $hours;
                        }
                    }
                }
                $prev = [$h, $v];
            }
        }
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
        switch ($gran) {
            case 'day':   $key = date('Y-m-d', $h); $start = strtotime($key); break;
            case 'week':  $key = date('o-\\WW', $h); $start = strtotime(date('o', $h) . 'W' . date('W', $h)); break;
            case 'month': $key = date('Y-m', $h); $start = strtotime($key . '-01'); break;
            default:      $key = (string)$h; $start = $h;
        }
        $g = &$out[$key];
        $g ??= ['start' => $start, 'kwh' => 0.0, 'kr' => 0.0, 'pris_sum' => 0.0, 'pris_n' => 0, 'timer_med_forbrug' => 0];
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
    $mdr = ['jan', 'feb', 'mar', 'apr', 'maj', 'jun', 'jul', 'aug', 'sep', 'okt', 'nov', 'dec'];
    $res = [];
    foreach ($out as $key => $g) {
        $t = $g['start'];
        $label = match ($gran) {
            'day'   => date('j/n', $t),
            'week'  => 'uge ' . (int)date('W', $t),
            'month' => $mdr[(int)date('n', $t) - 1] . ' ' . date('y', $t),
            default => date('H', $t) . ':00',
        };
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
