<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/Elpris.php';
require_login();

$side  = in_array($_GET['side'] ?? '', ['alle', 'elpris'], true) ? $_GET['side'] : 'oversigt';
$error = null;
$points = $members = $alarms = $history = [];
$lastCollect = null;
$lastRun = null;
$deviceName = 'Vølund S735-7';

try {
    ensure_schema();
    $points  = load_points();
    $members = section_members($points);
    $alarms  = db()->query('SELECT * FROM ' . t('Alarms') . ' WHERE active = 1 ORDER BY created DESC')->fetchAll();
    $history = db()->query('SELECT * FROM ' . t('Alarms') . ' WHERE active = 0 ORDER BY created DESC LIMIT 10')->fetchAll();
    $lastCollect = meta_get('last_collect');
    $lastRun     = json_decode((string)meta_get('last_run'), true) ?: null;
    $deviceName  = meta_get('device_name') ?: $deviceName;
} catch (Throwable $e) {
    error_log('index.php: ' . $e->getMessage());
    $error = 'Kunne ikke læse databasen. Tjek config.php.';
}

/** Graf-konfiguration pr. sektion: linjer (målinger) og evt. døgnforbrug (kWh-tællere). */
function chart_ids(array $ids, array $points): array
{
    $line = $daily = [];
    foreach ($ids as $id) {
        $p = $points[$id];
        if ($p['value'] === null || !empty($p['enum_values'])) {
            continue;
        }
        if (in_array($p['unit'], ['kWh', 'MWh'], true)) {
            $daily[] = $id;
        } else {
            $line[] = $id;
        }
    }
    return ['line' => array_slice($line, 0, 8), 'daily' => array_slice($daily, 0, 4)];
}

$stale = $lastCollect && (time() - (int)$lastCollect) > 1800;
?>
<!DOCTYPE html>
<html lang="da">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($deviceName) ?> – varmepumpe</title>
<link rel="stylesheet" href="assets/style.css">
</head>
<body>
<header class="top">
  <div>
    <h1><?= h($deviceName) ?></h1>
    <p class="sub">
      <?php if ($lastCollect): ?>
        Opdateret <?= h(date('d-m-Y H:i', (int)$lastCollect)) ?>
        <?php if ($stale): ?><span class="warn">· data er mere end 30 min gamle</span><?php endif; ?>
      <?php else: ?>
        Ingen data endnu – kør collect.php
      <?php endif; ?>
    </p>
    <?php if ($lastRun): ?>
    <p class="sub <?= $lastRun['ok'] ? '' : 'warn' ?>" title="<?= h($lastRun['msg']) ?>">
      Seneste kørsel <?= h(date('d-m H:i', (int)$lastRun['t'])) ?> via <?= h($lastRun['via']) ?>:
      <?= h($lastRun['ok'] && !str_contains($lastRun['msg'], 'kunne ikke') ? mb_strimwidth(trim($lastRun['msg']), 0, 90, '…') : trim($lastRun['msg'])) ?>
    </p>
    <?php endif; ?>
  </div>
  <nav>
    <a href="./" class="<?= $side === 'oversigt' ? 'on' : '' ?>">Oversigt</a>
    <a href="?side=elpris" class="<?= $side === 'elpris' ? 'on' : '' ?>">Elpris</a>
    <a href="?side=alle" class="<?= $side === 'alle' ? 'on' : '' ?>">Alle parametre</a>
  </nav>
</header>

<main>
<?php if ($error): ?>
  <div class="card alarm"><?= h($error) ?></div>
<?php elseif ($side === 'elpris'):
    $es = Elpris::settings();
    $cids = consumption_ids($points);
    $now = (int)(intdiv(time(), 3600) * 3600);
    $priser = [];
    try {
        $st = db()->prepare('SELECT * FROM ' . t('Prices') . ' WHERE hour_ts >= ? AND hour_ts < ? ORDER BY hour_ts');
        $st->execute([strtotime('today'), strtotime('today +2 day')]);
        foreach ($st as $r) { $priser[(int)$r['hour_ts']] = $r; }
    } catch (Throwable $e) { error_log('elpris: ' . $e->getMessage()); }
    $nu = $priser[$now] ?? null;
    $kommende = array_filter($priser, fn($r, $h) => $h >= $now, ARRAY_FILTER_USE_BOTH);
    $billigst = null;
    if ($kommende) {
        $bp = INF;
        foreach ($kommende as $h => $r) { if ((float)$r['total'] < $bp) { $bp = (float)$r['total']; $billigst = $h; } }
    }
    $kr = fn(?float $v, int $d = 2) => $v === null ? '–' : number_format($v, $d, ',', '.');
?>

  <section class="card">
    <h2>Elpris lige nu</h2>
    <div class="tiles">
      <div class="tile"><div class="label">Pris nu (inkl. moms, afgifter og tariffer)</div>
        <div class="value"><?= $nu ? $kr((float)$nu['total']) . ' kr/kWh' : '–' ?></div></div>
      <?php if ($billigst !== null): ?>
      <div class="tile"><div class="label">Billigste kommende time</div>
        <div class="value"><?= h(date('H', $billigst)) ?>–<?= h(date('H', $billigst + 3600)) ?> · <?= $kr((float)$priser[$billigst]['total']) ?> kr</div></div>
      <?php endif; ?>
      <div class="tile"><div class="label">Forbrug i dag</div><div class="value" id="sum-today-kwh">–</div></div>
      <div class="tile"><div class="label">Pris i dag</div><div class="value" id="sum-today-kr">–</div></div>
      <div class="tile"><div class="label">Pris denne måned</div><div class="value" id="sum-month-kr">–</div></div>
    </div>
    <?php if ($nu): ?>
    <p class="hint">
      Prisen nu: spot <?= $kr((float)$nu['spot'], 3) ?> + nettarif <?= $kr((float)$nu['nettarif'], 3) ?>
      + systemtarif <?= $kr((float)$nu['systemtarif'], 3) ?> + transmission <?= $kr((float)$nu['transmission'], 3) ?>
      + elafgift <?= $kr((float)$nu['elafgift'], 3) ?> + tillæg <?= $kr((float)$nu['tillaeg'], 3) ?> kr/kWh
      plus <?= (int)round($es['moms'] * 100) ?> % moms.
    </p>
    <?php endif; ?>
  </section>

  <section class="card">
    <div class="row">
      <h2>Forbrug og pris</h2>
      <div class="ranges" role="group" aria-label="Opdeling" style="margin:0">
        <button type="button" data-gran="hour" class="on">Time</button>
        <button type="button" data-gran="day">Dag</button>
        <button type="button" data-gran="week">Uge</button>
        <button type="button" data-gran="month">Måned</button>
      </div>
    </div>
    <div class="row periodnav">
      <button type="button" id="prev" aria-label="Forrige periode">‹</button>
      <strong id="period-label">…</strong>
      <button type="button" id="next" aria-label="Næste periode">›</button>
      <span class="hint" id="period-sum"></span>
    </div>
    <div class="chart tall"><canvas id="cost-chart"></canvas></div>
    <p class="hint legend-hint">Klik på et navn under grafen for at slå det til eller fra.</p>
    <div class="tablewrap">
      <table id="cost-table">
        <thead><tr><th>Periode</th><th class="num">kWh</th><th class="num">Pris (kr)</th><th class="num">Betalt kr/kWh</th><th class="num">Gns. elpris kr/kWh</th></tr></thead>
        <tbody></tbody>
      </table>
    </div>
    <p class="hint">"Betalt kr/kWh" er vægtet efter hvornår pumpen brugte strøm. "Gns. elpris" er et simpelt gennemsnit af timepriserne i perioden – er din betalte pris lavere, kører pumpen i de billige timer.</p>
  </section>

  <section class="card">
    <h2>Opsætning</h2>
    <ul class="settings">
      <li>Prisområde: <strong><?= h($es['omraade']) ?></strong></li>
      <li>Netselskab: <strong><?= h($es['net']['navn']) ?></strong> (tarif <?= h($es['net']['kode']) ?>)</li>
      <li>Leverandørtillæg: <strong><?= $kr($es['tillaeg'], 3) ?> kr/kWh</strong> ekskl. moms</li>
      <li>Forbrugstæller:
        <?php if ($cids): ?>
          <strong><?= h(implode(' + ', array_map(fn($id) => $points[$id]['name'] . " ($id)", $cids))) ?></strong>
        <?php else: ?>
          <strong class="warn">ikke fundet</strong> – angiv <code>'forbrug_id'</code> under <code>'elpris'</code> i config.php
        <?php endif; ?>
      </li>
    </ul>
    <?php $kw = kwh_points($points); if ($kw): ?>
    <details>
      <summary>kWh-parametre fra pumpen (<?= count($kw) ?>)</summary>
      <table>
        <thead><tr><th>Id</th><th>Navn</th><th class="num">Værdi</th></tr></thead>
        <tbody>
        <?php foreach ($kw as $id => $p): ?>
          <tr><td class="num"><?= (int)$id ?></td><td><?= h($p['name']) ?></td><td class="num"><?= h(point_display($p)) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </details>
    <?php endif; ?>
  </section>

<?php elseif ($side === 'alle'): ?>

  <section class="card">
    <div class="row">
      <h2>Alle parametre (<?= count($points) ?>)</h2>
      <input type="search" id="filter" placeholder="Søg navn eller id …">
    </div>
    <p class="hint">Brug id'erne i <code>'visning'</code> i config.php for selv at vælge, hvad der vises på oversigten.</p>
    <div class="tablewrap">
    <table id="params">
      <thead><tr><th>Id</th><th>Navn</th><th>Kategori</th><th>Værdi</th><th>Sektion</th></tr></thead>
      <tbody>
      <?php
      $where = [];
      foreach ($members as $sec => $ids) {
          foreach ($ids as $id) {
              $where[$id][] = sections()[$sec]['titel'];
          }
      }
      foreach ($points as $id => $p): ?>
        <tr>
          <td class="num"><?= (int)$id ?></td>
          <td><?= h($p['name']) ?><?= $p['writable'] ? ' <span class="tag">indstilling</span>' : '' ?></td>
          <td><?= h($p['category']) ?></td>
          <td class="num"><?= h(point_display($p)) ?></td>
          <td><?= h(implode(', ', $where[$id] ?? [])) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  </section>

<?php else:
    $kf = [];
    try { $kf = key_figures($points); } catch (Throwable $e) { error_log('nøgletal: ' . $e->getMessage()); }
    $nf = fn(?float $v, int $d = 1) => $v === null ? '–' : number_format($v, $d, ',', '.');
    // "(seneste 3 t)" hvis data ikke dækker hele perioden endnu
    $cov = function (?array $x, int $full): string {
        if (!$x || ($x['covered'] ?? $x[1] ?? $full) >= $full - 900) { return ''; }
        $c = $x['covered'] ?? $x[1];
        return ' · kun ' . max(1, (int)round($c / 3600)) . ' t data';
    };
?>

  <?php if ($kf): ?>
  <section class="card keyfig">
    <h2>Nøgletal</h2>
    <div class="tiles">
      <div class="tile">
        <div class="label">Udetemperatur</div>
        <div class="value"><?= $kf['ude'] ? $nf((float)$kf['ude']['p']['value']) . ' °C' : '–' ?></div>
        <?php if ($kf['ude']['stats'] ?? null): ?><div class="sub">24 t: <?= $nf($kf['ude']['stats']['min']) ?> til <?= $nf($kf['ude']['stats']['max']) ?> °C</div><?php endif; ?>
      </div>
      <div class="tile">
        <div class="label">Kompressorfrekvens</div>
        <div class="value"><?= $kf['kompressor'] ? $nf((float)$kf['kompressor']['p']['value'], 0) . ' Hz' : '–' ?></div>
        <?php if ($kf['kompressor']['stats'] ?? null): ?><div class="sub">24 t: maks <?= $nf($kf['kompressor']['stats']['max'], 0) ?> · gns. <?= $nf($kf['kompressor']['stats']['avg'], 0) ?> Hz</div><?php endif; ?>
      </div>
      <div class="tile">
        <div class="label">Fremløbstemperatur</div>
        <div class="value"><?= $kf['fremloeb'] ? $nf((float)$kf['fremloeb']['p']['value']) . ' °C' : '–' ?></div>
        <?php if ($kf['fremloeb']['stats'] ?? null): ?><div class="sub">24 t: maks <?= $nf($kf['fremloeb']['stats']['max']) ?> · gns. <?= $nf($kf['fremloeb']['stats']['avg']) ?> °C</div><?php endif; ?>
      </div>
      <div class="tile" title="<?= h($kf['tilskud_d']['kilde'] ?? 'Ingen tilskuds-parameter fundet') ?>">
        <div class="label">Eltilskud seneste time / døgn</div>
        <div class="value"><?= $nf($kf['tilskud_t']['kwh'] ?? null, 2) ?> / <?= $nf($kf['tilskud_d']['kwh'] ?? null) ?> kWh</div>
        <div class="sub"><?= $kf['tilskud_d'] ? h($kf['tilskud_d']['kilde']) . $cov($kf['tilskud_d'], 86400) : 'ikke fundet – angiv id under noegletal i config.php' ?></div>
      </div>
      <div class="tile">
        <div class="label">COP seneste døgn</div>
        <div class="value"><?= $nf($kf['cop'], 2) ?></div>
        <div class="sub">produktion ÷ forbrug<?= $cov($kf['forbrug'], 86400) ?></div>
      </div>
      <div class="tile">
        <div class="label">Forbrug / produktion seneste døgn</div>
        <div class="value"><?= $nf($kf['forbrug'][0] ?? null) ?> / <?= $nf($kf['produktion'][0] ?? null) ?> kWh</div>
        <div class="sub">el ind / varme ud<?= $cov($kf['forbrug'], 86400) ?></div>
      </div>
      <div class="tile">
        <div class="label">Pris for el seneste døgn</div>
        <div class="value"><?= $kf['pris'] !== null ? $nf($kf['pris'], 2) . ' kr' : '–' ?></div>
        <div class="sub"><?= $kf['pris'] !== null && ($kf['forbrug'][0] ?? 0) > 0 ? $nf($kf['pris'] / $kf['forbrug'][0], 2) . ' kr/kWh i snit' : 'inkl. moms, tariffer og afgifter' ?></div>
      </div>
    </div>
  </section>
  <?php endif; ?>

  <section class="card <?= $alarms ? 'alarm' : 'ok' ?>">
    <h2>Alarmer</h2>
    <?php if ($alarms): ?>
      <ul class="alarms">
      <?php foreach ($alarms as $a): ?>
        <li>
          <strong><?= $a['alarm_number'] ? '[' . (int)$a['alarm_number'] . '] ' : '' ?><?= h($a['header']) ?></strong>
          <span class="time"><?= h(date('d-m-Y H:i', (int)$a['created'])) ?></span>
          <?php if ($a['description']): ?><p><?= nl2br(h($a['description'])) ?></p><?php endif; ?>
        </li>
      <?php endforeach; ?>
      </ul>
    <?php else: ?>
      <p>Ingen aktive alarmer.</p>
    <?php endif; ?>
    <?php if ($history): ?>
      <details>
        <summary>Tidligere alarmer</summary>
        <ul class="alarms old">
        <?php foreach ($history as $a): ?>
          <li><?= h(date('d-m-Y H:i', (int)$a['created'])) ?> – <?= h($a['header']) ?></li>
        <?php endforeach; ?>
        </ul>
      </details>
    <?php endif; ?>
  </section>

  <?php
  $useIds  = consumption_ids($points);
  $prodIds = production_ids($points);
  $hasEnergy = $useIds || $prodIds;
  $rangesShown = false;
  // Drift først (lige efter alarmer), derefter de øvrige sektioner
  foreach (['drift', 'temperaturer', 'energi', 'ventilation'] as $sec):
      $ids = $members[$sec] ?? [];
      // Tællerne vises i energiblokken under Drift
      $ids = array_values(array_diff($ids, $useIds, $prodIds));
      if (!$ids && !($sec === 'drift' && $hasEnergy)) { continue; }
      $charts = chart_ids($ids, $points);
      if (!$rangesShown):
          $rangesShown = true;
  ?>
  <div class="ranges" role="group" aria-label="Periode">
    <?php foreach (['24h' => '24 timer', '7d' => '7 dage', '30d' => '30 dage', '1y' => '1 år'] as $k => $label): ?>
      <button type="button" data-range="<?= $k ?>" class="<?= $k === '24h' ? 'on' : '' ?>"><?= $label ?></button>
    <?php endforeach; ?>
    <span class="hint legend-hint">Klik på en kurves navn under en graf for at slå den til eller fra.</span>
  </div>

  <?php endif; ?>
  <section class="card">
    <h2><?= h(sections()[$sec]['titel']) ?></h2>
    <?php if ($sec === 'drift' && $hasEnergy):
        $fmt = fn(?float $v, int $d = 0) => $v === null ? '–' : number_format($v, $d, ',', '.');
        $totUse  = counter_total($useIds, $points);
        $totProd = counter_total($prodIds, $points);
        $sumOf = function (string $gran, int $from, int $to) use ($points): array {
            $u = $p = 0.0;
            foreach (energy_periods($points, $gran, $from, $to) as $r) { $u += $r['forbrug'] ?? 0; $p += $r['produktion'] ?? 0; }
            return [$u, $p];
        };
        [$dagU, $dagP] = $sumOf('day', strtotime('today'), strtotime('tomorrow'));
        [$mdU, $mdP]   = $sumOf('month', strtotime(date('Y-m-01')), strtotime('tomorrow'));
        $cop = fn(float $p, float $u) => $u > 0.05 ? number_format($p / $u, 2, ',', '.') : '–';
    ?>
    <div class="tiles energy">
      <div class="tile" title="<?= h(implode(' + ', array_map(fn($i) => $points[$i]['name'] . " ($i)", $useIds))) ?>">
        <div class="label">Samlet forbrug</div><div class="value"><?= $fmt($totUse) ?> kWh</div></div>
      <div class="tile" title="<?= h(implode(' + ', array_map(fn($i) => $points[$i]['name'] . " ($i)", $prodIds))) ?>">
        <div class="label">Samlet produktion</div><div class="value"><?= $fmt($totProd) ?> kWh</div></div>
      <div class="tile"><div class="label">COP i alt (produktion ÷ forbrug)</div>
        <div class="value"><?= $totUse && $totProd ? $cop($totProd, $totUse) : '–' ?></div></div>
      <div class="tile"><div class="label">I dag: forbrug / produktion</div>
        <div class="value"><?= $fmt($dagU, 1) ?> / <?= $fmt($dagP, 1) ?> kWh</div></div>
      <div class="tile"><div class="label">Denne måned: forbrug / produktion</div>
        <div class="value"><?= $fmt($mdU) ?> / <?= $fmt($mdP) ?> kWh</div></div>
      <div class="tile"><div class="label">COP denne måned</div><div class="value"><?= $cop($mdP, $mdU) ?></div></div>
    </div>
    <div class="row periodnav">
      <button type="button" id="e-prev" aria-label="Forrige periode">‹</button>
      <strong id="e-label">…</strong>
      <button type="button" id="e-next" aria-label="Næste periode">›</button>
      <span class="hint" id="e-sum"></span>
      <span class="ranges" role="group" aria-label="Opdeling" style="margin:0 0 0 auto">
        <button type="button" data-egran="hour">Time</button>
        <button type="button" data-egran="day" class="on">Dag</button>
        <button type="button" data-egran="week">Uge</button>
        <button type="button" data-egran="month">Måned</button>
      </span>
    </div>
    <div class="chart"><canvas id="energy-chart"></canvas></div>
    <?php if (!$useIds || !$prodIds): ?>
      <p class="hint warn">Fandt ikke <?= !$useIds ? 'forbrugs' : 'produktions' ?>-tælleren automatisk – angiv id under <code>'energi'</code> i config.php (se kWh-listen under Elpris → Opsætning).</p>
    <?php endif; ?>
    <?php if ($ids): ?><h3>Driftsdata</h3><?php endif; ?>
    <?php endif; ?>
    <div class="tiles">
      <?php foreach ($ids as $id): $p = $points[$id]; ?>
        <div class="tile" title="Id <?= (int)$id ?>">
          <div class="label"><?= h($p['name']) ?></div>
          <div class="value"><?= h(point_display($p)) ?></div>
        </div>
      <?php endforeach; ?>
    </div>
    <?php if ($charts['line']): ?>
      <div class="chart"><canvas data-ids="<?= h(implode(',', $charts['line'])) ?>"></canvas></div>
    <?php endif; ?>
    <?php if ($charts['daily']): ?>
      <h3>Forbrug pr. døgn</h3>
      <div class="chart"><canvas data-ids="<?= h(implode(',', $charts['daily'])) ?>" data-mode="daily"></canvas></div>
    <?php endif; ?>
  </section>
  <?php endforeach; ?>

<?php endif; ?>
</main>

<?php if (!$error && $side !== 'alle'): ?>
<script src="assets/vendor/chart.umd.min.js"></script>
<script src="assets/vendor/chartjs-adapter-date-fns.bundle.min.js"></script>
<?php endif; ?>
<script src="assets/app.js"></script>
</body>
</html>
