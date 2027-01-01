<?php
/**
 * Fliser til det fælles dashboard (Web/admin/dashboard.php). Se Web/admin/dashboard_lib.php for formatet.
 *   dashboard.php?liste        fliserne, enheden må se
 *   dashboard.php?flise=<id>   data til én flise (JSON)
 * Alle fliser kræver adgang til Power og viser kun brugerens eget nummer (som siden selv).
 */
declare(strict_types=1);

// bootstrap må ikke selv kræve adgang og omdirigere til tilmeldingen: dashboard_lib svarer altid med JSON.
$GLOBALS['vp_maskine'] = true;
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/Elpris.php';
require dirname(__DIR__, 2) . '/Web/admin/dashboard_lib.php';

/**
 * Sætter brugerens eget nummer som aktivt (admin uden nummer: ejerens).
 * Returnerer en besked i stedet for data, hvis brugeren ikke kan se data.
 */
function dash_klar(?array $b): ?string
{
    if ($b === null || empty($b['har_adgang'])) {
        return 'Ingen adgang';
    }
    $GLOBALS['vp_tilmeldt'] = $b;
    $GLOBALS['vp_bruger'] = $b;
    $nr = $b['nummer'] !== null ? (int)$b['nummer'] : (!empty($b['admin']) ? ejer_nummer() : null);
    if ($nr === null) {
        return 'Intet nummer';
    }
    Nummer::set($nr);
    Nummer::setEgen($nr);
    return data_spaerret();
}

/** Flise med en forklaring, når der ikke kan vises data. */
function dash_besked(string $tekst): array
{
    return ['tekst' => $tekst, 'status' => 'advarsel', 'linjer' => [['tekst' => $tekst]], 'vaerdi' => '–', 'punkter' => []];
}

/**
 * Varmepumpens tal for én husstand: COP for gulvvarme og elforbrug det seneste døgn, og nu-værdierne
 * for beregnet fremløb, kompressorfrekvens og BT2 − BT3. Manglende tal er null.
 */
function dash_varmepumpe(int $nr): array
{
    static $cache = [];
    return $cache[$nr] ??= med_nummer($nr, function (): array {
        $points = load_points();
        $nu = time();
        $vk = heating_circuit_ids($points);
        $v = fn(?int $id) => $id !== null && isset($points[$id]) && $points[$id]['value'] !== null ? (float)$points[$id]['value'] : null;
        $el = energy_hourly('use', $points, $nu - 86400, $nu);
        $dele = energi_opdelt($points, $nu - 86400, $nu);
        // COP for én del (varme eller vv) over døgnet: kun timer, hvor både el og produktion kendes
        $cop = function (string $del) use ($dele): ?float {
            $e = $p = 0.0;
            foreach ($dele[$del]['el'] ?? [] as $h => $kwh) {
                if (isset($dele[$del]['prod'][$h])) {
                    $e += (float)$kwh;
                    $p += (float)$dele[$del]['prod'][$h];
                }
            }
            return $e >= 0.05 ? $p / $e : null;
        };
        $bt2 = $v($vk['bt2']);
        $bt3 = $v($vk['bt3']);
        return [
            'cop_gulv' => $cop('varme'),
            'cop_vv'   => $cop('vv'),
            'el_doegn' => $el ? array_sum($el) : null,
            'beregnet' => $v($vk['beregnet']),
            'hz'       => $v($vk['hz']),
            'bt2_bt3'  => $bt2 !== null && $bt3 !== null ? $bt2 - $bt3 : null,
        ];
    });
}

/** Gennemsnittet af de andre husstande (kun dem, der har tallet): COP gulv, COP varmtvand og beregnet fremløb; n = flest husstande i et tal. */
function dash_andre_gns(int $egen): array
{
    $sum = ['cop_gulv' => [], 'cop_vv' => [], 'beregnet' => []];
    foreach (husstande() as $nr) {
        if ($nr === $egen) {
            continue;
        }
        try {
            $d = dash_varmepumpe($nr);
        } catch (Throwable $e) {
            error_log('dashboard andre ' . $nr . ': ' . $e->getMessage());
            continue;
        }
        foreach ($sum as $k => $_) {
            if ($d[$k] !== null) {
                $sum[$k][] = $d[$k];
            }
        }
    }
    $ud = ['n' => max(array_map('count', $sum))];
    foreach ($sum as $k => $vals) {
        $ud[$k] = $vals ? array_sum($vals) / count($vals) : null;
    }
    return $ud;
}

dashboard_fliser([
    'noegletal' => [
        'titel'    => 'Varmepumpe',
        'ikon'     => 'flamme',
        'type'     => 'liste',
        'str'      => '1x2',
        'interval' => 300,
        'adgang'   => true,
        'data'     => function (?array $b): array {
            if (($besked = dash_klar($b)) !== null) {
                return dash_besked($besked);
            }
            $egen = dash_varmepumpe(Nummer::get());
            $andre = dash_andre_gns(Nummer::get());
            $f = fn(?float $v, int $d = 1, string $e = '') => $v === null ? '–' : number_format($v, $d, ',', '.') . $e;
            $mod = fn(string $k, int $d, string $e = '') => $andre[$k] !== null ? ' · andre ' . $f($andre[$k], $d, $e) : '';
            $sidst = (int)(meta_get('last_collect') ?? 0);
            $gammel = $sidst > 0 && time() - $sidst > 3600;
            return [
                'linjer' => [
                    ['tekst' => 'COP gulv, døgn' . $mod('cop_gulv', 2), 'vaerdi' => $f($egen['cop_gulv'], 2), 'ikon' => 'flamme'],
                    ['tekst' => 'COP varmtvand, døgn' . $mod('cop_vv', 2), 'vaerdi' => $f($egen['cop_vv'], 2), 'ikon' => 'draabe'],
                    ['tekst' => 'Elforbrug, døgn', 'vaerdi' => $f($egen['el_doegn'], 1, ' kWh'), 'ikon' => 'stik'],
                    ['tekst' => 'Beregnet fremløb' . $mod('beregnet', 1, '°'), 'vaerdi' => $f($egen['beregnet'], 1, '°'), 'ikon' => 'temperatur'],
                    ['tekst' => 'Kompressor', 'vaerdi' => $f($egen['hz'], 0, ' Hz'), 'ikon' => 'blaeser'],
                    ['tekst' => 'BT2 − BT3', 'vaerdi' => $f($egen['bt2_bt3'], 1, ' °C'), 'ikon' => 'draabe'],
                ],
                'status' => $gammel ? 'advarsel' : 'neutral',
            ];
        },
    ],
    'elpris' => [
        'titel'    => 'Elpris i dag',
        'ikon'     => 'lyn',
        'type'     => 'graf',
        'str'      => '2x1',
        'interval' => 900,
        'adgang'   => true,
        'data'     => function (?array $b): array {
            if (($besked = dash_klar($b)) !== null) {
                return dash_besked($besked);
            }
            $fra = strtotime('today');
            $st = db()->prepare('SELECT hour_ts, total FROM ' . t('Prices') . ' WHERE nummer = ? AND hour_ts >= ? AND hour_ts < ? ORDER BY hour_ts');
            $st->execute([nummer(), $fra, strtotime('tomorrow')]);
            $priser = [];
            foreach ($st as $r) {
                if ($r['total'] !== null) {
                    $priser[(int)$r['hour_ts']] = (float)$r['total'];
                }
            }
            if (!$priser) {
                return ['punkter' => [], 'tekst' => 'Ingen priser for i dag endnu'];
            }
            $nuTs = intdiv(time(), 3600) * 3600;
            $punkter = [];
            $markering = null;
            foreach ($priser as $h => $p) {
                if ($h === $nuTs) {
                    $markering = count($punkter);
                }
                $punkter[] = ['x' => date('H', $h), 'y' => round($p, 3)];
            }
            $nu = $priser[$nuTs] ?? null;
            $snit = array_sum($priser) / count($priser);
            $kommende = array_filter($priser, fn($h) => $h >= $nuTs, ARRAY_FILTER_USE_KEY);
            $billigst = $kommende ? array_keys($kommende, min($kommende))[0] : null;
            $kr = fn(float $v) => number_format($v, 2, ',', '.');
            $minP = min($priser);
            $minH = array_keys($priser, $minP)[0];
            $maksP = max($priser);
            $maksH = array_keys($priser, $maksP)[0];
            $status = $nu === null ? 'neutral' : ($nu >= $snit * 1.2 ? 'advarsel' : ($nu <= $snit * 0.85 ? 'ok' : 'neutral'));
            $ud = [
                'punkter' => $punkter,
                'form'    => 'soejler',
                'vaerdi'  => $nu !== null ? round($nu, 2) : '–',
                'enhed'   => 'kr/kWh',
                'tekst'   => implode(' · ', array_filter([
                    'min ' . $kr($minP) . ' kl. ' . date('H', $minH),
                    'maks ' . $kr($maksP) . ' kl. ' . date('H', $maksH),
                    $billigst !== null && $billigst !== $minH ? 'billigst herfra ' . date('H', $billigst) . '–' . date('H', $billigst + 3600) : '',
                ])),
                'status'  => $status,
                'min'     => 0,
            ];
            if ($markering !== null) {
                $ud['markering'] = $markering;
            }
            return $ud;
        },
    ],
    'alarmer' => [
        'titel'    => 'Varmepumpe-alarmer',
        'ikon'     => 'alarm',
        'type'     => 'tekst',
        'interval' => 300,
        'adgang'   => true,
        'data'     => function (?array $b): array {
            if (($besked = dash_klar($b)) !== null) {
                return dash_besked($besked);
            }
            $st = db()->prepare('SELECT header, created FROM ' . t('Alarms') . ' WHERE nummer = ? AND active = 1 ORDER BY created DESC');
            $st->execute([nummer()]);
            $aktive = $st->fetchAll();
            $sidst = (int)(meta_get('last_collect') ?? 0);
            $hentet = $sidst > 0 ? 'hentet ' . date('H:i', $sidst) : 'aldrig hentet';
            if ($aktive) {
                $foerste = $aktive[0];
                $flere = count($aktive) > 1 ? ' (+' . (count($aktive) - 1) . ' mere)' : '';
                return ['tekst' => trim((string)$foerste['header']) . $flere, 'undertekst' => 'siden ' . date('d.m. H:i', (int)$foerste['created']) . ' · ' . $hentet, 'status' => 'fejl', 'ikon' => 'alarm'];
            }
            if ($sidst === 0 || time() - $sidst > 3600) {
                return ['tekst' => 'Ingen nye data', 'undertekst' => $hentet, 'status' => 'advarsel', 'ikon' => 'ur'];
            }
            return ['tekst' => 'Ingen alarmer', 'undertekst' => $hentet, 'status' => 'ok', 'ikon' => 'ok'];
        },
    ],
]);
