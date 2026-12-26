<?php
declare(strict_types=1);
// Kun til include: direkte kald giver 404
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

/**
 * CSV-udtræk time for time til analyse (fx af en AI): api.php?mode=csv&dage=30.
 * Én række pr. husstand og time med de vigtigste målinger. Med et delingslink (&del=…) kan
 * udtrækket hentes uden login. Rumtemperaturer fra gulvvarmen (Uponor) kommer kun med for den
 * husstand, hvis gulvvarme brugeren må se (egen husstand / husstandens eget delingslink).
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
        'varme_el_kwh'           => 'Elforbrug til varme (gulvvarme/rum) i timen, kWh',
        'varme_prod_kwh'         => 'Afgivet varme til varme (gulvvarme/rum) i timen, kWh',
        'cop_varme'              => 'COP for varme i timen',
        'cop_varme_dag'          => 'COP for varme for dagen indtil nu (sum fra midnat til og med timen)',
        'varmtvand_el_kwh'       => 'Elforbrug til varmtvand i timen, kWh (samlet − varme, hvis pumpen ikke logger det særskilt)',
        'varmtvand_prod_kwh'     => 'Afgivet varme til varmtvand i timen, kWh',
        'cop_varmtvand'          => 'COP for varmtvand i timen',
        'cop_varmtvand_dag'      => 'COP for varmtvand for dagen indtil nu (sum fra midnat til og med timen)',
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
        'rum_bt50_c'             => 'Rumføler BT50 på varmepumpen, gns. °C',
    ];

    /** Kolonner pr. rum fra gulvvarmen (navnet afhænger af rummet). */
    public const RUM_KOLONNER = [
        'rum_<rum>_c'         => 'Rumtemperatur fra gulvvarmens termostat, gns. °C (kun egen husstand)',
        'rum_<rum>_sp_c'      => 'Setpunkt for rummet, gns. °C',
        'rum_<rum>_varme_pct' => 'Andel af timen med varme til i rummet, %',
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
            'rum_bt50_c'          => $p('/\bBT50\b/u', ['°C']),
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

            // energi opdelt på varme og varmtvand, med løbende COP for dagen (nulstilles ved midnat)
            $opdelt = energi_opdelt($points, $fra, $til);
            foreach (['varme' => 'varme', 'vv' => 'varmtvand'] as $del => $navnDel) {
                $sum = [0.0, 0.0];
                $dag = null;
                foreach (array_keys($timer) as $h) {
                    if (date('Y-m-d', $h) !== $dag) {
                        $dag = date('Y-m-d', $h);
                        $sum = [0.0, 0.0];
                    }
                    $e = isset($opdelt[$del]['el'][$h]) ? (float)$opdelt[$del]['el'][$h] : null;
                    $p = isset($opdelt[$del]['prod'][$h]) ? (float)$opdelt[$del]['prod'][$h] : null;
                    if ($e === null && $p === null) {
                        continue;
                    }
                    $timer[$h][$navnDel . '_el_kwh'] = $e === null ? null : round($e, 3);
                    $timer[$h][$navnDel . '_prod_kwh'] = $p === null ? null : round($p, 3);
                    $timer[$h]['cop_' . $navnDel] = $e !== null && $p !== null && $e >= 0.05 ? round($p / $e, 2) : null;
                    if ($e !== null && $p !== null) {
                        $sum[0] += $e;
                        $sum[1] += $p;
                    }
                    $timer[$h]['cop_' . $navnDel . '_dag'] = $sum[0] >= 0.05 ? round($sum[1] / $sum[0], 2) : null;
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
                    } elseif (in_array($txt, ['varmtvand', 'varmt vand', 'hot water'], true)) {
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

            // rumtemperaturer fra gulvvarmen – privat, så kun når husstandens gulvvarme må ses
            foreach (self::rum($nr, $fra, $til) as $h => $rum) {
                if (isset($timer[$h])) {
                    $timer[$h] += $rum;
                }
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

    /** Kolonnenavn ud fra rummets navn: "Stue udgang 2" → "stue". */
    private static function rumSlug(string $navn): string
    {
        $n = preg_replace('/\s+udgang\s+\d+\s*$/iu', '', trim($navn));
        $n = strtr(mb_strtolower($n), ['æ' => 'ae', 'ø' => 'oe', 'å' => 'aa', 'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'é' => 'e']);
        $n = trim((string)preg_replace('/[^a-z0-9]+/', '_', $n), '_');
        return $n !== '' ? $n : 'rum';
    }

    /** Timegennemsnit pr. rum fra gulvvarmetabellen: [time => [kolonne => værdi]]. Tom, hvis den ikke må ses. */
    private static function rum(int $nr, int $fra, int $til): array
    {
        if (!class_exists('Gulvvarme') || !Gulvvarme::maaSes() || !Gulvvarme::tabelFindes()) {
            return [];
        }
        // seneste navn pr. termostat; ens navne får termostat-id'et med, så kolonnerne er entydige
        $st = db()->prepare('SELECT g.termostat, g.navn FROM ' . t('Gulvvarme') . ' g
            JOIN (SELECT termostat, MAX(ts) ts FROM ' . t('Gulvvarme') . ' WHERE nummer = ? GROUP BY termostat) m
              ON m.termostat = g.termostat AND m.ts = g.ts WHERE g.nummer = ? ORDER BY LENGTH(g.termostat), g.termostat');
        $st->execute([$nr, $nr]);
        $slug = [];
        foreach ($st as $r) {
            $s = self::rumSlug((string)$r['navn']);
            $slug[$r['termostat']] = in_array($s, $slug, true) ? $s . '_' . strtolower((string)$r['termostat']) : $s;
        }
        if (!$slug) {
            return [];
        }
        $st = db()->prepare('SELECT termostat, FLOOR(ts / 3600) * 3600 AS h, AVG(rum) rum, AVG(setpunkt) sp, AVG(varme) varme
            FROM ' . t('Gulvvarme') . ' WHERE nummer = ? AND ts >= ? AND ts < ? GROUP BY termostat, h');
        $st->execute([$nr, $fra, $til]);
        $ud = [];
        foreach ($st as $r) {
            $k = 'rum_' . ($slug[$r['termostat']] ?? self::rumSlug((string)$r['termostat']));
            $h = (int)$r['h'];
            $ud[$h][$k . '_c'] = $r['rum'] === null ? null : round((float)$r['rum'], 2);
            $ud[$h][$k . '_sp_c'] = $r['sp'] === null ? null : round((float)$r['sp'], 1);
            $ud[$h][$k . '_varme_pct'] = $r['varme'] === null ? null : round((float)$r['varme'] * 100, 0);
        }
        return $ud;
    }

    /** Skriver CSV (komma, punktum som decimaltegn, UTF-8) for husstandene til output. */
    public static function skriv(array $husstande, int $dage): void
    {
        $til = intdiv(time(), 3600) * 3600 + 3600;
        $fra = strtotime('today', time()) - ($dage - 1) * 86400;
        // alle rækker først, så rumkolonnerne (som afhænger af husstandens rum) kan komme med i overskriften
        $alle = [];
        $kolonner = array_keys(self::KOLONNER);
        foreach ($husstande as $nr => $navn) {
            foreach (self::raekker((int)$nr, $navn, $fra, $til) as $r) {
                if (count(array_filter(array_slice($r, 2), fn($v) => $v !== null)) === 0) {
                    continue; // time helt uden data
                }
                foreach (array_keys($r) as $k) {
                    if (!in_array($k, $kolonner, true)) {
                        $kolonner[] = $k;
                    }
                }
                $alle[] = $r;
            }
        }
        $out = fopen('php://output', 'w');
        fputcsv($out, $kolonner, ',', '"', '');
        foreach ($alle as $r) {
            fputcsv($out, array_map(fn($k) => ($v = $r[$k] ?? null) === null ? '' : (is_float($v) ? rtrim(rtrim(sprintf('%.3F', $v), '0'), '.') : $v), $kolonner), ',', '"', '');
        }
        fclose($out);
    }
}
