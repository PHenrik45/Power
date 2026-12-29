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
            $points = load_points();
            $linjer = [];
            foreach (keyfig_tiles($points, keyfig_selection($points)) as $t) {
                $linjer[] = ['tekst' => $t['label'], 'vaerdi' => $t['value']];
            }
            $sidst = (int)(meta_get('last_collect') ?? 0);
            $gammel = $sidst > 0 && time() - $sidst > 3600;
            return ['linjer' => $linjer ?: [['tekst' => 'Ingen nøgletal valgt']], 'status' => $gammel ? 'advarsel' : 'neutral'];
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
            $status = $nu === null ? 'neutral' : ($nu >= $snit * 1.2 ? 'advarsel' : ($nu <= $snit * 0.85 ? 'ok' : 'neutral'));
            $ud = [
                'punkter' => $punkter,
                'form'    => 'soejler',
                'vaerdi'  => $nu !== null ? round($nu, 2) : '–',
                'enhed'   => 'kr/kWh',
                'tekst'   => $billigst !== null ? 'billigst ' . date('H', $billigst) . '–' . date('H', $billigst + 3600) : '',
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
