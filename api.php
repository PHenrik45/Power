<?php
/**
 * JSON til graferne.
 *   api.php?ids=40004,40008&range=24h      (range: 24h, 7d, 30d, 1y)
 *   api.php?ids=...&range=30d&mode=daily   (døgnforbrug for tællere, fx kWh)
 *   api.php?mode=csv&dage=30               (CSV time for time for alle husstande, se lib/Eksport.php)
 */
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php'; // adgang_bruger(): brugerens nummer, ellers offentlig visning
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

// Admin uden valgt nummer: ingen data uden filter
if (Nummer::get() === null) {
    http_response_code(409);
    echo json_encode(['error' => 'Vælg et nummer']);
    exit;
}

// Tilmeldt bruger uden myUplink-forbindelse (ikke admin): ingen data
if (($spaerret = data_spaerret()) !== null) {
    http_response_code(403);
    echo json_encode(['error' => $spaerret], JSON_UNESCAPED_UNICODE);
    exit;
}

// Brugerens egne tal til sammenligning på fliserne, når en anden husstand vises
if (($_GET['egen'] ?? '') === '1' && Nummer::egen() !== null) {
    Nummer::set(Nummer::egen());
}

// Gem valg af nøgletal (fra siden "Alle parametre")
if (($_GET['mode'] ?? '') === 'settings') {
    require __DIR__ . '/lib/Elpris.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['error' => 'Kun POST']);
        exit;
    }
    if (offentlig()) {
        http_response_code(403);
        echo json_encode(['error' => 'Kun visning – log ind for at ændre']);
        exit;
    }
    // Kun fra sidens egen side (beskytter mod at andre sites gemmer på dine vegne)
    if (!same_origin()) {
        http_response_code(403);
        echo json_encode(['error' => 'Forkert oprindelse']);
        exit;
    }
    try {
        $in = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($in) || !isset($in['noegletal']) || !is_array($in['noegletal'])) {
            http_response_code(400);
            echo json_encode(['error' => 'Ugyldige data']);
            exit;
        }
        if (Nummer::egen() === null) {
            http_response_code(400);
            echo json_encode(['error' => 'Vælg et nummer først']);
            exit;
        }
        $sel = keyfig_clean($in['noegletal'], load_points());
        meta_set('noegletal_valg', json_encode($sel), Nummer::egen()); // kun brugerens eget nummer
        echo json_encode(['ok' => true, 'noegletal' => $sel]);
    } catch (Throwable $e) {
        http_response_code(500);
        error_log('api.php settings: ' . $e->getMessage());
        echo json_encode(['error' => 'Databasefejl']);
    }
    exit;
}

// CSV time for time for alle husstande man kan se: api.php?mode=csv&dage=30 (virker også med &del=…)
if (($_GET['mode'] ?? '') === 'csv') {
    require __DIR__ . '/lib/Elpris.php';
    require __DIR__ . '/lib/Eksport.php';
    require_once __DIR__ . '/lib/Gulvvarme.php';
    $dage = max(1, min(90, (int)($_GET['dage'] ?? 30)));
    try {
        $numre = husstand_muligheder() ?: [nummer()];
        usort($numre, fn($a, $b) => [(int)($a !== nummer()), $a] <=> [(int)($b !== nummer()), $b]); // den viste først
        $navne = husstand_beskrivelser();
        $husstande = [];
        foreach ($numre as $n) {
            $husstande[$n] = $navne[$n] ?? 'Husstand nr. ' . $n;
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: inline; filename="varmepumper-' . $dage . 'dage.csv"');
        header('X-Robots-Tag: noindex');
        Eksport::skriv($husstande, $dage);
    } catch (Throwable $e) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        error_log('api.php csv: ' . $e->getMessage());
        echo 'Databasefejl';
    }
    exit;
}

// Benchmark mod gas: api.php?mode=gas&gran=day|week|month|year&offset=0&andel=alle|varme|vv · api.php?mode=gaspris&range=90d|1y|alle
if (in_array($_GET['mode'] ?? '', ['gas', 'gaspris'], true)) {
    require __DIR__ . '/lib/Elpris.php';
    require __DIR__ . '/lib/Gas.php';
    try {
        if ($_GET['mode'] === 'gaspris') {
            $r = (string)($_GET['range'] ?? '1y');
            $fra = $r === '90d' ? strtotime('today -90 day') : ($r === 'alle' ? strtotime('2022-10-01') : strtotime('today -1 year'));
            $gp = gas_dagspriser($fra, strtotime('tomorrow +1 day'));
            echo json_encode(['indstillinger' => gas_settings(), 'kwh_m3' => GAS_KWH_M3,
                'data' => array_map(fn($d, $v) => [strtotime($d) * 1000, round($v['neutral'], 4), round($v['total'], 4)], array_keys($gp), $gp)]);
        } else {
            $gran = in_array($_GET['gran'] ?? '', ['day', 'week', 'month', 'year'], true) ? $_GET['gran'] : 'day';
            $offset = max(-100, min(0, (int)($_GET['offset'] ?? 0)));
            $del = in_array($_GET['andel'] ?? '', ['varme', 'vv'], true) ? $_GET['andel'] : 'alle';
            [$from, $to, $label] = period_range($gran === 'day' ? 'day' : ($gran === 'week' ? 'week' : ($gran === 'month' ? 'month' : 'year')), $offset);
            $rows = gas_benchmark(load_points(), $gran, $from, $to, $del);
            $sum = [];
            foreach (['prod', 'el', 'elkr', 'gas', 'gas_m3', 'gaskr', 'spar'] as $k) {
                $sum[$k] = round(array_sum(array_column($rows, $k)), 2);
            }
            $sum['el_kr_varme'] = $sum['prod'] > 0.05 ? round($sum['elkr'] / $sum['prod'], 3) : null;
            $sum['gas_kr_varme'] = $sum['prod'] > 0.05 ? round($sum['gaskr'] / $sum['prod'], 3) : null;
            echo json_encode(['gran' => $gran, 'offset' => $offset, 'label' => $label, 'del' => $del, 'rows' => $rows, 'sum' => $sum], JSON_UNESCAPED_UNICODE);
        }
    } catch (Throwable $e) {
        http_response_code(500);
        error_log('api.php gas: ' . $e->getMessage());
        echo json_encode(['error' => 'Databasefejl']);
    }
    exit;
}

// Tegningen af varmepumpen på et tidspunkt (forsiden): api.php?mode=tegning&t=UNIX (t=0: live)
if (($_GET['mode'] ?? '') === 'tegning') {
    require __DIR__ . '/lib/Elpris.php';
    require_once __DIR__ . '/lib/Gulvvarme.php';
    require __DIR__ . '/lib/Tegning.php';
    try {
        $t = (int)($_GET['t'] ?? 0);
        $tid = $t <= 0 || $t >= time() - 60 ? null : max($t, time() - 400 * 86400);
        echo json_encode(['tid' => $tid, 'svg' => tegning_paa(load_points(), $tid)], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        http_response_code(500);
        error_log('api.php tegning: ' . $e->getMessage());
        echo json_encode(['error' => 'Databasefejl']);
    }
    exit;
}

// Graf for ét beregnet nøgletal: api.php?mode=keyfig&key=k:cop&range=24h
if (($_GET['mode'] ?? '') === 'keyfig') {
    require __DIR__ . '/lib/Elpris.php';
    try {
        $range = in_array($_GET['range'] ?? '', ['24h', '7d', '30d', '1y'], true) ? $_GET['range'] : '24h';
        $kKey = (string)($_GET['key'] ?? '');
        $kf = keyfig_chart(load_points(), $kKey, $range);
        // Ser man en anden husstand, kommer ens egne tal med i grafen
        if (sammenlign_egen()) {
            $mine = med_nummer(Nummer::egen(), fn() => keyfig_chart(egne_points(), $kKey, $range));
            $kf = keyfig_merge($kf, $mine, min_etiket());
        }
        echo json_encode($kf, JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        http_response_code(500);
        error_log('api.php keyfig: ' . $e->getMessage());
        echo json_encode(['error' => 'Databasefejl']);
    }
    exit;
}

if (in_array($_GET['mode'] ?? '', ['cost', 'energy'], true)) {
    require __DIR__ . '/lib/Elpris.php';
    try {
        echo json_encode($_GET['mode'] === 'cost' ? cost_response() : energy_response(), JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        http_response_code(500);
        error_log('api.php cost: ' . $e->getMessage());
        echo json_encode(['error' => 'Databasefejl']);
    }
    exit;
}

/**
 * api.php?mode=cost&gran=hour|day|week|month&offset=0
 *   hour : et døgn (offset 0 = i dag, -1 = i går, 1 = i morgen)
 *   day  : en måned, week: 13 uger, month: 12 måneder
 */
function cost_response(): array
{
    $gran   = in_array($_GET['gran'] ?? '', ['hour', 'day', 'week', 'month'], true) ? $_GET['gran'] : 'hour';
    $offset = max(-500, min(1, (int)($_GET['offset'] ?? 0)));
    [$from, $to, $label] = period_range($gran, $offset);
    $points = load_points();
    $ids    = consumption_ids($points);
    $rows   = group_cost(hourly_cost($ids, $points, $from, $to), $gran);
    $sumKwh = array_sum(array_column($rows, 'kwh'));
    $sumKr  = array_sum(array_column($rows, 'kr'));
    return [
        'gran'   => $gran,
        'offset' => $offset,
        'label'  => $label,
        'from'   => $from,
        'to'     => $to,
        'counters' => array_map(fn($id) => ['id' => $id, 'name' => $points[$id]['name']], $ids),
        'sum'    => ['kwh' => round($sumKwh, 2), 'kr' => round($sumKr, 2), 'kr_kwh' => $sumKwh > 0 ? round($sumKr / $sumKwh, 3) : null],
        'rows'   => array_map(fn($r) => $r + ['ts' => $r['start'] * 1000], $rows),
    ];
}

/** api.php?mode=energy&gran=hour|day|week|month&offset=0 – forbrug, produktion og COP */
function energy_response(): array
{
    $gran   = in_array($_GET['gran'] ?? '', ['hour', 'day', 'week', 'month'], true) ? $_GET['gran'] : 'day';
    $offset = max(-500, min(0, (int)($_GET['offset'] ?? 0)));
    [$from, $to, $label] = period_range($gran, $offset);
    $points = load_points();
    $rows = energy_periods($points, $gran, $from, $to);
    $use  = array_sum(array_map(fn($r) => $r['forbrug'] ?? 0, $rows));
    $prod = array_sum(array_map(fn($r) => $r['produktion'] ?? 0, $rows));
    return [
        'gran'   => $gran,
        'offset' => $offset,
        'label'  => $label,
        'sum'    => ['forbrug' => round($use, 1), 'produktion' => round($prod, 1), 'cop' => $use > 0 ? round($prod / $use, 2) : null],
        'rows'   => $rows,
    ];
}

$ranges = ['24h' => 86400, '7d' => 7 * 86400, '30d' => 30 * 86400, '1y' => 365 * 86400];
$range  = array_key_exists($_GET['range'] ?? '', $ranges) ? $_GET['range'] : '24h';
$mode   = ($_GET['mode'] ?? '') === 'daily' ? 'daily' : 'line';
$ids    = array_slice(array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_GET['ids'] ?? '')))))), 0, 20);

if (!$ids) {
    echo json_encode(['series' => []]);
    exit;
}

try {
    $pdo  = db();
    $from = time() - $ranges[$range];
    $ph   = implode(',', array_fill(0, count($ids), '?'));

    $meta = [];
    $st = $pdo->prepare('SELECT parameter_id, name, unit, writable, value, enum_values FROM ' . t('Points') . " WHERE nummer = ? AND parameter_id IN ($ph)");
    $st->execute([nummer(), ...$ids]);
    foreach ($st as $r) {
        $meta[(int)$r['parameter_id']] = $r;
    }

    $data = array_fill_keys($ids, []);
    if ($mode === 'daily') {
        // Forbrug pr. døgn = største minus mindste tællerværdi i døgnet (lokal tid)
        $st = $pdo->prepare('SELECT parameter_id, hour_ts, min_value, max_value FROM ' . t('Hourly') . "
            WHERE nummer = ? AND parameter_id IN ($ph) AND hour_ts >= ? ORDER BY hour_ts");
        $st->execute([nummer(), ...$ids, $from]);
        $days = [];
        foreach ($st as $r) {
            $d = date('Y-m-d', (int)$r['hour_ts']);
            $id = (int)$r['parameter_id'];
            $days[$id][$d]['min'] = min($days[$id][$d]['min'] ?? INF, (float)$r['min_value']);
            $days[$id][$d]['max'] = max($days[$id][$d]['max'] ?? -INF, (float)$r['max_value']);
        }
        foreach ($days as $id => $list) {
            foreach ($list as $d => $mm) {
                $data[$id][] = [strtotime($d . ' 12:00') * 1000, round($mm['max'] - $mm['min'], 2)];
            }
        }
    } elseif ($range === '24h' || $range === '7d') {
        $st = $pdo->prepare('SELECT parameter_id, ts, value FROM ' . t('Readings') . "
            WHERE nummer = ? AND parameter_id IN ($ph) AND ts >= ? ORDER BY ts");
        $st->execute([nummer(), ...$ids, $from]);
        foreach ($st as $r) {
            $data[(int)$r['parameter_id']][] = [(int)$r['ts'] * 1000, (float)$r['value']];
        }
    } else {
        $st = $pdo->prepare('SELECT parameter_id, hour_ts, avg_value FROM ' . t('Hourly') . "
            WHERE nummer = ? AND parameter_id IN ($ph) AND hour_ts >= ? ORDER BY hour_ts");
        $st->execute([nummer(), ...$ids, $from]);
        foreach ($st as $r) {
            $data[(int)$r['parameter_id']][] = [(int)$r['hour_ts'] * 1000, round((float)$r['avg_value'], 2)];
        }
    }

    // Tilstande (tekstværdier) og indstillinger vises som trappekurve ud fra de rå målinger,
    // så der ikke tegnes gennemsnit mellem to tilstande
    $enumOf = function (array $m): array {
        $out = [];
        foreach (json_decode((string)$m['enum_values'], true) ?: [] as $e) {
            if (isset($e['value']) && is_numeric($e['value'])) {
                $out[] = [(float)$e['value'], (string)($e['text'] ?? $e['value'])];
            }
        }
        usort($out, fn($a, $b) => $a[0] <=> $b[0]);
        return $out;
    };
    $steps = function (int $id) use ($pdo, $from, $meta): array {
        $first = $pdo->prepare('SELECT ts, value FROM ' . t('Readings') . ' WHERE nummer = ? AND parameter_id = ? AND ts < ? ORDER BY ts DESC LIMIT 1');
        $first->execute([nummer(), $id, $from]);
        $st = $pdo->prepare('SELECT ts, value FROM ' . t('Readings') . ' WHERE nummer = ? AND parameter_id = ? AND ts >= ? ORDER BY ts');
        $st->execute([nummer(), $id, $from]);
        $out = [];
        $prev = null;
        if ($r = $first->fetch()) {
            $out[] = [$from * 1000, (float)$r['value']];
            $prev = (float)$r['value'];
        }
        $lastTs = null;
        foreach ($st as $r) {
            $v = (float)$r['value'];
            $lastTs = (int)$r['ts'];
            if ($v !== $prev) {
                $out[] = [$lastTs * 1000, $v];
                $prev = $v;
            }
        }
        // Træk den seneste tilstand frem til nu
        $now = $meta[$id]['value'] !== null ? (float)$meta[$id]['value'] : $prev;
        if ($now !== null) {
            $out[] = [time() * 1000, $now];
        }
        return $out;
    };

    $series = [];
    foreach ($ids as $id) {
        if (!isset($meta[$id])) {
            continue;
        }
        $enum = $meta[$id]['enum_values'] ? $enumOf($meta[$id]) : [];
        $stepped = $mode === 'line' && ($enum || $meta[$id]['writable']);
        $series[] = [
            'id'      => $id,
            'name'    => $meta[$id]['name'],
            'unit'    => $meta[$id]['unit'],
            'enum'    => $enum ?: null,
            'stepped' => $stepped,
            'data'    => $stepped ? $steps($id) : $data[$id],
        ];
    }
    echo json_encode(['range' => $range, 'mode' => $mode, 'series' => $series], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    error_log('api.php: ' . $e->getMessage());
    echo json_encode(['error' => 'Databasefejl']);
}
