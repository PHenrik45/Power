<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require_login();

$side  = ($_GET['side'] ?? '') === 'alle' ? 'alle' : 'oversigt';
$error = null;
$points = $members = $alarms = $history = [];
$lastCollect = null;
$deviceName = 'Vølund S735-7';

try {
    ensure_schema();
    $points  = load_points();
    $members = section_members($points);
    $alarms  = db()->query('SELECT * FROM ' . t('Alarms') . ' WHERE active = 1 ORDER BY created DESC')->fetchAll();
    $history = db()->query('SELECT * FROM ' . t('Alarms') . ' WHERE active = 0 ORDER BY created DESC LIMIT 10')->fetchAll();
    $lastCollect = meta_get('last_collect');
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
  </div>
  <nav>
    <a href="./" class="<?= $side === 'oversigt' ? 'on' : '' ?>">Oversigt</a>
    <a href="?side=alle" class="<?= $side === 'alle' ? 'on' : '' ?>">Alle parametre</a>
  </nav>
</header>

<main>
<?php if ($error): ?>
  <div class="card alarm"><?= h($error) ?></div>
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

<?php else: ?>

  <section class="card <?= $alarms ? 'alarm' : 'ok' ?>">
    <h2>Drift &amp; alarmer</h2>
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

  <div class="ranges" role="group" aria-label="Periode">
    <?php foreach (['24h' => '24 timer', '7d' => '7 dage', '30d' => '30 dage', '1y' => '1 år'] as $k => $label): ?>
      <button type="button" data-range="<?= $k ?>" class="<?= $k === '24h' ? 'on' : '' ?>"><?= $label ?></button>
    <?php endforeach; ?>
  </div>

  <?php foreach (['temperaturer', 'energi', 'drift', 'ventilation'] as $sec):
      $ids = $members[$sec] ?? [];
      if (!$ids) { continue; }
      $charts = chart_ids($ids, $points);
  ?>
  <section class="card">
    <h2><?= h(sections()[$sec]['titel']) ?></h2>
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

<?php if (!$error && $side === 'oversigt'): ?>
<script src="assets/vendor/chart.umd.min.js"></script>
<script src="assets/vendor/chartjs-adapter-date-fns.bundle.min.js"></script>
<?php endif; ?>
<script src="assets/app.js"></script>
</body>
</html>
