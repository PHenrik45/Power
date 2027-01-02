<?php
declare(strict_types=1);
// Kun til include: direkte kald giver 404
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

/**
 * Benchmark mod gas: hvad ville den varme, varmepumpen har leveret, have kostet med et gasfyr?
 *   gas (kWh) = varme (kWh) ÷ fyrets virkningsgrad
 *   gaspris (kr/kWh) = (Energinets neutrale gaspris + afgifter + distribution + tillæg) × (1 + moms)
 * Priserne er pr. kWh gas (øvre brændværdi); 1 m³ naturgas ≈ GAS_KWH_M3 kWh.
 */

const GAS_KWH_M3 = 11.0;

/** Indstillinger (personlige, ellers config.php, ellers standard). */
function gas_settings(): array
{
    $tal = function (string $k, float $std): float {
        $v = opt($k);
        return $v !== null && $v !== '' && is_numeric(str_replace(',', '.', (string)$v)) ? (float)str_replace(',', '.', (string)$v) : $std;
    };
    $virk = $tal('gas_virkning', 0.92);
    return [
        'virkning'     => $virk > 0.3 && $virk <= 1.2 ? $virk : 0.92,
        'afgift'       => $tal('gas_afgift', 0.32),        // energi-, CO2- og NOx-afgift, kr/kWh ekskl. moms
        'distribution' => $tal('gas_distribution', 0.14),  // Evida, kr/kWh ekskl. moms
        'tillaeg'      => $tal('gas_tillaeg', 0.02),       // gasleverandørens tillæg, kr/kWh ekskl. moms
        'moms'         => (float)(Elpris::settings()['moms']),
    ];
}

/** Forbrugerpris for gas pr. dag: [Y-m-d => ['neutral' => kr/kWh ekskl. moms, 'total' => kr/kWh inkl. alt]]. */
function gas_dagspriser(int $from, int $to): array
{
    $s = gas_settings();
    $ud = [];
    foreach (Elpris::gasDage($from, $to) as $d => $neutral) {
        $ud[$d] = ['neutral' => $neutral, 'total' => ($neutral + $s['afgift'] + $s['distribution'] + $s['tillaeg']) * (1 + $s['moms'])];
    }
    return $ud;
}

/**
 * Timer med varme, el og elpris: [h => ['prod' => kWh varme, 'el' => kWh, 'elkr' => kr]].
 * $del: 'alle' (varme + varmtvand), 'varme' (gulv) eller 'vv' (varmtvand) – de to sidste ud fra energi_opdelt().
 */
function gas_timer(array $points, int $from, int $to, string $del): array
{
    $pris = [];
    $st = db()->prepare('SELECT hour_ts, total FROM ' . t('Prices') . ' WHERE nummer = ? AND hour_ts >= ? AND hour_ts < ?');
    $st->execute([nummer(), $from, $to]);
    foreach ($st as $r) {
        if ($r['total'] !== null) {
            $pris[(int)$r['hour_ts']] = (float)$r['total'];
        }
    }
    if ($del === 'alle') {
        $el = energy_hourly('use', $points, $from, $to);
        $prod = energy_hourly('prod', $points, $from, $to);
    } else {
        $od = energi_opdelt($points, $from, $to)[$del] ?? ['el' => [], 'prod' => []];
        $el = $od['el'];
        $prod = $od['prod'];
    }
    $ud = [];
    foreach ($prod as $h => $p) {
        $h = (int)$h;
        if ($p === null || !isset($el[$h], $pris[$h])) {
            continue; // kun timer hvor både varme, el og elpris kendes – ellers er sammenligningen skæv
        }
        $ud[$h] = ['prod' => (float)$p, 'el' => (float)$el[$h], 'elkr' => (float)$el[$h] * $pris[$h]];
    }
    ksort($ud);
    return $ud;
}

/** Perioder med varme, elpris og hvad samme varme ville koste med gas. */
function gas_benchmark(array $points, string $gran, int $from, int $to, string $del): array
{
    $to = min($to, (intdiv(time(), 3600)) * 3600);
    $s = gas_settings();
    $gp = gas_dagspriser($from, $to + 86400);
    $g = [];
    foreach (gas_timer($points, $from, $to, $del) as $h => $r) {
        $dp = $gp[date('Y-m-d', $h)] ?? null;
        if ($dp === null) {
            continue;
        }
        [$k, $start, $label] = period_of($h, $gran);
        $x = &$g[$k];
        $x ??= ['start' => $start, 'label' => $label, 'prod' => 0.0, 'el' => 0.0, 'elkr' => 0.0, 'gas' => 0.0, 'gaskr' => 0.0, 'timer' => 0];
        $gas = $r['prod'] / $s['virkning'];
        $x['prod']  += $r['prod'];
        $x['el']    += $r['el'];
        $x['elkr']  += $r['elkr'];
        $x['gas']   += $gas;
        $x['gaskr'] += $gas * $dp['total'];
        $x['timer']++;
        unset($x);
    }
    ksort($g);
    $rows = [];
    foreach ($g as $k => $x) {
        $rows[] = [
            'key'      => (string)$k,
            'label'    => $x['label'],
            'prod'     => round($x['prod'], 2),
            'el'       => round($x['el'], 2),
            'elkr'     => round($x['elkr'], 2),
            'gas'      => round($x['gas'], 2),
            'gas_m3'   => round($x['gas'] / GAS_KWH_M3, 2),
            'gaskr'    => round($x['gaskr'], 2),
            'spar'     => round($x['gaskr'] - $x['elkr'], 2),
            'el_kr_varme'  => $x['prod'] > 0.05 ? round($x['elkr'] / $x['prod'], 3) : null,
            'gas_kr_varme' => $x['prod'] > 0.05 ? round($x['gaskr'] / $x['prod'], 3) : null,
            'timer'    => $x['timer'],
        ];
    }
    return $rows;
}
