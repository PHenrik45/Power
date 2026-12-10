<?php
/**
 * JSON til graferne.
 *   api.php?ids=40004,40008&range=24h      (range: 24h, 7d, 30d, 1y)
 *   api.php?ids=...&range=30d&mode=daily   (døgnforbrug for tællere, fx kWh)
 */
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require_login();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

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
    $st = $pdo->prepare('SELECT parameter_id, name, unit FROM ' . t('Points') . " WHERE parameter_id IN ($ph)");
    $st->execute($ids);
    foreach ($st as $r) {
        $meta[(int)$r['parameter_id']] = $r;
    }

    $data = array_fill_keys($ids, []);
    if ($mode === 'daily') {
        // Forbrug pr. døgn = største minus mindste tællerværdi i døgnet (lokal tid)
        $st = $pdo->prepare('SELECT parameter_id, hour_ts, min_value, max_value FROM ' . t('Hourly') . "
            WHERE parameter_id IN ($ph) AND hour_ts >= ? ORDER BY hour_ts");
        $st->execute([...$ids, $from]);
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
            WHERE parameter_id IN ($ph) AND ts >= ? ORDER BY ts");
        $st->execute([...$ids, $from]);
        foreach ($st as $r) {
            $data[(int)$r['parameter_id']][] = [(int)$r['ts'] * 1000, (float)$r['value']];
        }
    } else {
        $st = $pdo->prepare('SELECT parameter_id, hour_ts, avg_value FROM ' . t('Hourly') . "
            WHERE parameter_id IN ($ph) AND hour_ts >= ? ORDER BY hour_ts");
        $st->execute([...$ids, $from]);
        foreach ($st as $r) {
            $data[(int)$r['parameter_id']][] = [(int)$r['hour_ts'] * 1000, round((float)$r['avg_value'], 2)];
        }
    }

    $series = [];
    foreach ($ids as $id) {
        if (!isset($meta[$id])) {
            continue;
        }
        $series[] = [
            'id'   => $id,
            'name' => $meta[$id]['name'],
            'unit' => $meta[$id]['unit'],
            'data' => $data[$id],
        ];
    }
    echo json_encode(['range' => $range, 'mode' => $mode, 'series' => $series], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    error_log('api.php: ' . $e->getMessage());
    echo json_encode(['error' => 'Databasefejl']);
}
