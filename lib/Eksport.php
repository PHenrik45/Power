<?php
declare(strict_types=1);
// Kun til include: direkte kald giver 404
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

/**
 * CSV-udtræk time for time til analyse (fx af en AI): api.php?mode=csv&dage=30.
 * Én række pr. husstand og time med de vigtigste målinger. Med et delingslink (&del=…) kan
 * udtrækket hentes uden login. Gulvvarme er privat og er ikke med.
 */
final class Eksport
{
    /** Kolonner: navn => beskrivelse (vises også på siden Indstillinger). */
    public const KOLONNER = [
        'husstand'               => 'Husstandens beskrivelse',
        'tid'                    => 'Timens start, lokal tid (ÅÅÅÅ-MM-DD TT:00)',
        'ude_c'                  => 'Udetemperatur BT1, gns. °C',
        'el_kwh'                 => 'Elforbrug i timen, kWh',
        'varme_kwh'              => 'Afgivet varme (varme + varmtvand) i timen, kWh',
        'cop'                    => 'varme_kwh ÷ el_kwh (tom ved under 0,05 kWh el)',
        'effekt_kw'              => 'Elektrisk effekt, gns. kW',
        'kompressor_hz'          => 'Kompressorfrekvens, gns. Hz (0 = stopper)',
        'kompressor_drift_t'     => 'Kompressorens driftstid i timen, timer (fra driftstidstæller)',
        'kompressor_starter'     => 'Kompressorstarter i timen (fra tæller)',
        'drift_varme_min'        => 'Minutter med driftsprioritering Varme',
        'drift_varmtvand_min'    => 'Minutter med driftsprioritering Varmtvand',
        'tilskud_kw'             => 'Internt eltilskud (elpatron), gns. kW',
        'fremloeb_bt2_c'         => 'Fremløb BT2, gns. °C',
        'fremloeb_bt12_c'        => 'Kondensator fremløb BT12, gns. °C',
        'retur_bt3_c'            => 'Retur BT3, gns. °C',
        'gp1_pct'                => 'Cirkulationspumpe GP1 hastighed, gns. %',
        'flow_l_min'             => 'Flow BF1, gns. l/min',
        'gradminutter'           => 'Gradminutter, gns. DM (negativ = varmeunderskud)',
        'varmtvand_top_bt7_c'    => 'Varmtvand top BT7, gns. °C',
        'udsugning_bt20_c'       => 'Udsugningsluft BT20, gns. °C',
        'afkast_bt21_c'          => 'Afkastluft BT21, gns. °C',
        'luftflow_m3h'           => 'Luftflow, gns. m³/h',
    ];

    /** Parametre der hentes som timegennemsnit: kolonne => id. */
    private static function maalinger(array $points): array
    {
        $vk = heating_circuit_ids($points);
        $p = fn(string $re, array $units, string $cfg = '') => find_point($points, $cfg, $re, $units);
        $eff = current_power($points);
        return [
            'ude_c'               => outdoor_id($points),
            'effekt_kw'           => $eff['id'] ?? null,
            'kompressor_hz'       => $vk['hz'],
            'tilskud_kw'          => internal_addition_id($points),
            'fremloeb_bt2_c'      => $p('/\bBT2\b/u', ['°C'], 'fremloeb_id'),
            'fremloeb_bt12_c'     => $vk['bt12'],
            'retur_bt3_c'         => $vk['bt3'],
            'gp1_pct'             => $vk['gp1'],
            'flow_l_min'          => $vk['flow'],
            'gradminutter'        => $vk['dm'],
            'varmtvand_top_bt7_c' => $p('/\bBT7\b/u', ['°C']),
            'udsugning_bt20_c'    => $p('/\bBT20\b/u', ['°C']),
            'afkast_bt21_c'       => $p('/\bBT21\b/u', ['°C']),
            'luftflow_m3h'        => $p('/luftflow|air ?flow/iu', ['m³/h', 'm3/h']),
        ];
    }

    /** Kompressorens tællere: driftstid (h) og antal starter. */
    private static function taellere(array $points): array
    {
        $find = function (string $re, array $units, string $skip) use ($points): ?int {
            $ids = [];
            foreach ($points as $id => $p) {
                $navn = str_replace("\u{AD}", '', (string)$p['name']);
                if ($p['value'] !== null && in_array($p['unit'], $units, true) && preg_match($re, $navn) && !preg_match($skip, $navn)) {
                    $ids[] = (int)$id;
                }
            }
            sort($ids);
            return $ids[0] ?? null;
        };
        return [
            'kompressor_drift_t' => $find('/driftstid.*kompressor|compressor.*(operat|running)/iu', ['h'], '/køling|varmtvand|varme\b|cool|hot water|heat/iu'),
            'kompressor_starter' => $find('/kompressorstart|compressor start/iu', ['', 'stk', 'pcs'], '/\bmaks|\bmax|indstil/iu'),
        ];
    }

    /** Rækker for ét nummer i [fra, til). Nummeret skiftes midlertidigt og gendannes bagefter. */
    public static function raekker(int $nr, string $navn, int $fra, int $til): array
    {
        $gammel = Nummer::get();
        try {
            Nummer::set($nr);
            $points = load_points();
            $timer = [];
            for ($h = $fra; $h < $til; $h += 3600) {
                $timer[$h] = array_fill_keys(array_keys(self::KOLONNER), null);
                $timer[$h]['husstand'] = $navn;
                $timer[$h]['tid'] = date('Y-m-d H:00', $h);
            }

            // energi
            foreach (['use' => 'el_kwh', 'prod' => 'varme_kwh'] as $kind => $kol) {
                foreach (energy_hourly($kind, $points, $fra, $til) as $h => $kwh) {
                    if (isset($timer[$h])) {
                        $timer[$h][$kol] = round($kwh, 3);
                    }
                }
            }

            // timegennemsnit
            $ids = array_filter(self::maalinger($points));
            $kolFor = [];
            foreach ($ids as $kol => $id) {
                $kolFor[$id][] = $kol;
            }
            if ($ids) {
                $ph = implode(',', array_fill(0, count($kolFor), '?'));
                $st = db()->prepare('SELECT parameter_id, hour_ts, avg_value FROM ' . t('Hourly')
                    . " WHERE nummer = ? AND parameter_id IN ($ph) AND hour_ts >= ? AND hour_ts < ?");
                $st->execute(array_merge([$nr], array_keys($kolFor), [$fra, $til]));
                foreach ($st as $r) {
                    $h = (int)$r['hour_ts'];
                    foreach ($kolFor[(int)$r['parameter_id']] as $kol) {
                        if (isset($timer[$h])) {
                            $v = (float)$r['avg_value'];
                            if ($kol === 'effekt_kw' || $kol === 'tilskud_kw') {
                                $v *= ($points[(int)$r['parameter_id']]['unit'] ?? '') === 'W' ? 0.001 : 1;
                            }
                            if ($kol === 'flow_l_min' && ($points[(int)$r['parameter_id']]['unit'] ?? '') === 'l/h') {
                                $v /= 60;
                            }
                            $timer[$h][$kol] = round($v, 2);
                        }
                    }
                }
            }

            // tællere: stigning fra forrige times højeste værdi
            foreach (self::taellere($points) as $kol => $id) {
                if ($id === null) {
                    continue;
                }
                $st = db()->prepare('SELECT hour_ts, max_value FROM ' . t('Hourly') . ' WHERE nummer = ? AND parameter_id = ? AND hour_ts >= ? AND hour_ts < ? ORDER BY hour_ts');
                $st->execute([$nr, $id, $fra - 3600, $til]);
                $forrige = null;
                foreach ($st as $r) {
                    $h = (int)$r['hour_ts'];
                    $v = (float)$r['max_value'];
                    if ($forrige !== null && $forrige[0] === $h - 3600 && $v >= $forrige[1] && isset($timer[$h])) {
                        $timer[$h][$kol] = round($v - $forrige[1], 2);
                    }
                    $forrige = [$h, $v];
                }
            }

            // driftsprioritering: minutter pr. time i Varme og Varmtvand (gemmes kun ved ændring)
            $vk = heating_circuit_ids($points);
            if ($vk['prio'] !== null) {
                $koder = [];
                foreach (json_decode((string)($points[$vk['prio']]['enum_values'] ?? ''), true) ?: [] as $e) {
                    $txt = mb_strtolower(trim((string)($e['text'] ?? '')));
                    if (in_array($txt, ['varme', 'heat', 'heating'], true)) {
                        $koder[(string)(float)$e['value']] = 'drift_varme_min';
                    } elseif (in_array($txt, ['varmtvand', 'hot water'], true)) {
                        $koder[(string)(float)$e['value']] = 'drift_varmtvand_min';
                    }
                }
                $b = db()->prepare('SELECT ts, value FROM ' . t('Readings') . ' WHERE nummer = ? AND parameter_id = ? AND ts < ? ORDER BY ts DESC LIMIT 1');
                $b->execute([$nr, $vk['prio'], $fra]);
                $skift = $b->fetchAll(PDO::FETCH_NUM);
                $a = db()->prepare('SELECT ts, value FROM ' . t('Readings') . ' WHERE nummer = ? AND parameter_id = ? AND ts >= ? AND ts < ? ORDER BY ts');
                $a->execute([$nr, $vk['prio'], $fra, $til]);
                $skift = array_merge($skift, $a->fetchAll(PDO::FETCH_NUM));
                $slut = min($til, time());
                foreach ($skift as $i => [$t0, $v]) {
                    $kol = $koder[(string)(float)$v] ?? null;
                    $t0 = max((int)$t0, $fra);
                    $t1 = isset($skift[$i + 1]) ? (int)$skift[$i + 1][0] : $slut;
                    while ($kol !== null && $t0 < $t1) {
                        $h = intdiv($t0, 3600) * 3600;
                        $e = min($t1, $h + 3600);
                        if (isset($timer[$h])) {
                            $timer[$h][$kol] = round(($timer[$h][$kol] ?? 0) + ($e - $t0) / 60, 1);
                        }
                        $t0 = $e;
                    }
                }
                foreach ($timer as $h => &$r) { // målt time uden den tilstand = 0 minutter
                    if ($skift && $h < $slut && $h >= (int)$skift[0][0] - 3600) {
                        $r['drift_varme_min'] ??= 0;
                        $r['drift_varmtvand_min'] ??= 0;
                    }
                }
                unset($r);
            }

            foreach ($timer as &$r) {
                $r['cop'] = $r['el_kwh'] !== null && $r['varme_kwh'] !== null && $r['el_kwh'] >= 0.05
                    ? round($r['varme_kwh'] / $r['el_kwh'], 2) : null;
            }
            unset($r);
            // fremtidige timer uden data udelades
            return array_values(array_filter($timer, fn($r, $h) => $h < time(), ARRAY_FILTER_USE_BOTH));
        } finally {
            Nummer::set($gammel);
        }
    }

    /** Skriver CSV (komma, punktum som decimaltegn, UTF-8) for husstandene til output. */
    public static function skriv(array $husstande, int $dage): void
    {
        $til = intdiv(time(), 3600) * 3600 + 3600;
        $fra = strtotime('today', time()) - ($dage - 1) * 86400;
        $out = fopen('php://output', 'w');
        fputcsv($out, array_keys(self::KOLONNER), ',', '"', '');
        foreach ($husstande as $nr => $navn) {
            foreach (self::raekker((int)$nr, $navn, $fra, $til) as $r) {
                if (count(array_filter(array_slice($r, 2), fn($v) => $v !== null)) === 0) {
                    continue; // time helt uden data
                }
                fputcsv($out, array_map(fn($v) => $v === null ? '' : (is_float($v) ? rtrim(rtrim(sprintf('%.3F', $v), '0'), '.') : $v), $r), ',', '"', '');
            }
        }
        fclose($out);
    }
}
