<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php'; // kræver adgang (adgang_kraev) og vælger nummer
require __DIR__ . '/lib/Elpris.php';
require __DIR__ . '/lib/MyUplink.php';

$side  = in_array($_GET['side'] ?? '', ['alle', 'elpris', 'energilog', 'varmekreds', 'indstillinger'], true) ? $_GET['side'] : 'oversigt';
$error = null;
$points = $members = $alarms = $history = [];
$lastCollect = null;
$lastRun = null;
$deviceName = 'Varmepumpe';
$forbundet = false;
$besked = $_SESSION['vp_besked'] ?? null;
unset($_SESSION['vp_besked']);

/** Felter på siden Indstillinger: nøgle => [etiket, type, hjælp] */
const INDSTILLING_FELTER = [
    'Elpris' => [
        'omraade'    => ['Prisområde', 'omraade', 'DK1 = Jylland/Fyn, DK2 = Sjælland/øerne'],
        'netselskab' => ['Netselskab', 'netselskab', ''],
        'tillaeg'    => ['Elleverandørens tillæg (kr/kWh ekskl. moms)', 'tal', 'Se elregningen'],
        'moms'       => ['Moms (0,25 = 25 %)', 'tal', ''],
    ],
    'Alarmer' => [
        'mail_til' => ['Send alarmer til e-mail', 'mail', 'Tom = ingen mails'],
    ],
    'Parametre (tom = find automatisk)' => [
        'forbrug_id'         => ['Elforbrug, kWh-tæller(e)', 'ids', 'Flere lægges sammen: 1234, 5678'],
        'produktion_id'      => ['Afgivet varme, kWh-tæller(e)', 'ids', ''],
        'effekt_id'          => ['Effektforbrug nu (kW)', 'id', ''],
        'ude_id'             => ['Udetemperatur BT1', 'id', ''],
        'fremloeb_id'        => ['Fremløb BT2', 'id', ''],
        'kompressor_id'      => ['Kompressorfrekvens', 'id', ''],
        'tilskud_kwh_id'     => ['Eltilskud, kWh-tæller', 'id', ''],
        'tilskud_id'         => ['Eltilskud, effekt', 'id', ''],
        'internt_tilskud_id' => ['Internt tilskud, effekt (kW)', 'id', ''],
        'afrimning_id'       => ['Afrimning, parameter', 'id', ''],
        'afrimning_vaerdi'   => ['Afrimning, tekst', 'tekst', 'Fx Afrimer'],
        'gp1_id'             => ['Varmekreds: GP1 hastighed', 'id', ''],
        'bt12_id'            => ['Varmekreds: BT12', 'id', ''],
        'bt3_id'             => ['Varmekreds: BT3', 'id', ''],
        'hurtig_ids'         => ['Hurtig opsamling', 'ids', 'Ekstra parametre der hentes hvert minut'],
    ],
];

if (Nummer::get() === null) {
    $error = 'Vælg et nummer i vælgeren foroven for at se data.';
} else {
    // Gem indstillinger (POST → redirect, så en genindlæsning ikke sender formularen igen)
    if ($side === 'indstillinger' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if (!same_origin()) {
            http_response_code(403);
            exit('Forkert oprindelse');
        }
        $ny = [];
        $fejl = [];
        foreach (INDSTILLING_FELTER as $felter) {
            foreach ($felter as $k => [$label, $type]) {
                $v = trim((string)($_POST[$k] ?? ''));
                if ($v === '') {
                    continue;
                }
                $ok = match ($type) {
                    'omraade'    => in_array($v, ['DK1', 'DK2'], true),
                    'netselskab' => isset(Elpris::NETSELSKABER[$v]),
                    'tal'        => is_numeric(str_replace(',', '.', $v)) && ($v = (string)(float)str_replace(',', '.', $v)) !== '',
                    'mail'       => (bool)filter_var($v, FILTER_VALIDATE_EMAIL),
                    'id'         => ctype_digit($v),
                    'ids'        => (bool)preg_match('/^\d+([,\s]+\d+)*$/', $v) && ($v = implode(',', preg_split('/[,\s]+/', $v))) !== '',
                    default      => ($v = mb_substr($v, 0, 100)) !== '',
                };
                if ($ok) {
                    $ny[$k] = $v;
                } else {
                    $fejl[] = $label;
                }
            }
        }
        try {
            if ($fejl) {
                $_SESSION['vp_besked'] = ['ok' => false, 'tekst' => 'Ugyldig værdi – ikke gemt: ' . implode(', ', $fejl)];
            } else {
                indstillinger($ny);
                $_SESSION['vp_besked'] = ['ok' => true, 'tekst' => 'Indstillingerne er gemt. Elpriser genberegnes ved næste opsamling.'];
                meta_set('last_prices', '0');
                meta_delete('prices_until');
            }
        } catch (Throwable $e) {
            error_log('index.php indstillinger: ' . $e->getMessage());
            $_SESSION['vp_besked'] = ['ok' => false, 'tekst' => 'Kunne ikke gemme indstillingerne.'];
        }
        header('Location: ?side=indstillinger');
        exit;
    }

    try {
        check_tables();
        $points  = load_points();
        $members = section_members($points);
        $st = db()->prepare('SELECT * FROM ' . t('Alarms') . ' WHERE nummer = ? AND active = 1 ORDER BY created DESC');
        $st->execute([nummer()]);
        $alarms  = $st->fetchAll();
        $st = db()->prepare('SELECT * FROM ' . t('Alarms') . ' WHERE nummer = ? AND active = 0 ORDER BY created DESC LIMIT 10');
        $st->execute([nummer()]);
        $history = $st->fetchAll();
        $lastCollect = meta_get('last_collect');
        $lastRun     = json_decode((string)meta_get('last_run'), true) ?: null;
        $deviceName  = meta_get('device_name') ?: $deviceName;
        $forbundet   = MyUplink::isConnected() || nummer() === ejer_nummer();
    } catch (Throwable $e) {
        error_log('index.php: ' . $e->getMessage());
        $error = str_starts_with($e->getMessage(), 'Tabel findes ikke')
            ? $e->getMessage()
            : 'Kunne ikke læse databasen. Tjek config.php.';
    }
}

/** Graf-konfiguration pr. sektion: linjer (målinger) og evt. døgnforbrug (kWh-tællere). */
function chart_ids(array $ids, array $points): array
{
    $line = $daily = $enum = [];
    foreach ($ids as $id) {
        $p = $points[$id];
        if ($p['value'] === null) {
            continue;
        }
        if (!empty($p['enum_values'])) {
            $enum[] = $id; // tekstværdi: egen trappegraf med tilstandene på y-aksen
            continue;
        }
        if (in_array($p['unit'], ['kWh', 'MWh'], true)) {
            $daily[] = $id;
        } else {
            $line[] = $id;
        }
    }
    return ['line' => array_slice($line, 0, 8), 'daily' => array_slice($daily, 0, 4), 'enum' => array_slice($enum, 0, 6)];
}

$stale = $lastCollect && (time() - (int)$lastCollect) > 1800;
?>
<!DOCTYPE html>
<html lang="da">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($deviceName) ?> – varmepumpe</title>
<link rel="stylesheet" href="<?= asset('assets/style.css') ?>">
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
        Ingen data endnu<?= $forbundet ? ' – data hentes inden for 10 minutter' : '' ?>
      <?php endif; ?>
    </p>
    <?php if ($lastRun): ?>
    <p class="sub <?= $lastRun['ok'] ? '' : 'warn' ?>" title="<?= h($lastRun['msg']) ?>">
      Seneste kørsel <?= h(date('d-m H:i', (int)$lastRun['t'])) ?> via <?= h($lastRun['via']) ?>:
      <?= h($lastRun['ok'] && !str_contains($lastRun['msg'], 'kunne ikke') ? mb_strimwidth(trim($lastRun['msg']), 0, 90, '…') : trim($lastRun['msg'])) ?>
    </p>
    <?php endif; ?>
  </div>
  <div class="adgang"><?= adgang_vaelger() ?></div>
  <nav>
    <a href="./" class="<?= $side === 'oversigt' ? 'on' : '' ?>">Oversigt</a>
    <a href="?side=energilog" class="<?= $side === 'energilog' ? 'on' : '' ?>">Energilog</a>
    <a href="?side=varmekreds" class="<?= $side === 'varmekreds' ? 'on' : '' ?>">Varmekreds</a>
    <a href="?side=elpris" class="<?= $side === 'elpris' ? 'on' : '' ?>">Elpris</a>
    <a href="?side=alle" class="<?= $side === 'alle' ? 'on' : '' ?>">Alle parametre</a>
    <a href="?side=indstillinger" class="<?= $side === 'indstillinger' ? 'on' : '' ?>">Indstillinger</a>
  </nav>
</header>

<main>
<?php if ($besked): ?>
  <div class="card <?= $besked['ok'] ? 'ok' : 'alarm' ?>"><?= h($besked['tekst']) ?></div>
<?php endif; ?>
<?php if (!$error && !$forbundet && $side !== 'indstillinger'): ?>
  <div class="card alarm">Din varmepumpe er ikke forbundet endnu. <a href="?side=indstillinger">Forbind den med myUplink under Indstillinger</a>.</div>
<?php endif; ?>
<?php if ($error): ?>
  <div class="card alarm"><?= h($error) ?></div>
<?php elseif ($side === 'indstillinger'):
    $ind = indstillinger();
    $fejlMu = (string)meta_get('mu_fejl');
    $egen = MyUplink::isConnected();
?>
  <section class="card">
    <h2>Forbindelse til myUplink</h2>
    <?php if ($fejlMu !== ''): ?><p class="warn"><?= h($fejlMu) ?></p><?php endif; ?>
    <?php if ($egen): ?>
      <p>Forbundet til din myUplink-konto<?= meta_get('device_name') ? ': <strong>' . h(meta_get('device_name')) . '</strong>' : '' ?>.
        Siden har kun læseadgang. Du kan altid trække adgangen tilbage her eller på myuplink.com.</p>
      <form method="post" action="myuplink.php" onsubmit="return confirm('Fjern forbindelsen til myUplink? Gemte data bevares.')">
        <input type="hidden" name="handling" value="afbryd">
        <button type="submit">Fjern forbindelsen</button>
      </form>
    <?php else: ?>
      <p><?= nummer() === ejer_nummer() ? 'Data hentes med sidens egen myUplink-nøgle. Du kan i stedet forbinde din egen konto.' : 'Forbind din varmepumpe, så siden kan hente data. Du logger ind hos myUplink og giver siden læseadgang – siden ser aldrig dit kodeord.' ?></p>
      <form method="post" action="myuplink.php">
        <input type="hidden" name="handling" value="forbind">
        <button type="submit">Forbind med myUplink</button>
      </form>
    <?php endif; ?>
  </section>

  <form method="post" action="?side=indstillinger" class="card settings">
    <h2>Indstillinger</h2>
    <p class="hint">Gælder kun for dette nummer. Tomme felter bruger standardværdien.<?= nummer() === ejer_nummer() ? ' (For dit nummer gælder config.php som standard.)' : '' ?>
      Parameter-id'er findes under "Alle parametre".</p>
    <?php foreach (INDSTILLING_FELTER as $gruppe => $felter): ?>
      <h3><?= h($gruppe) ?></h3>
      <div class="fields">
      <?php foreach ($felter as $k => [$label, $type, $hj]): $v = (string)($ind[$k] ?? ''); ?>
        <label><span><?= h($label) ?></span>
        <?php if ($type === 'omraade' || $type === 'netselskab'):
            $valg = $type === 'omraade' ? ['DK1' => 'DK1 (Vest)', 'DK2' => 'DK2 (Øst)'] : array_map(fn($n) => $n['navn'], Elpris::NETSELSKABER); ?>
          <select name="<?= h($k) ?>">
            <option value="">Standard</option>
            <?php foreach ($valg as $vk => $vn): ?><option value="<?= h($vk) ?>"<?= $v === (string)$vk ? ' selected' : '' ?>><?= h($vn) ?></option><?php endforeach; ?>
          </select>
        <?php else: ?>
          <input name="<?= h($k) ?>" value="<?= h($v) ?>" <?= $type === 'mail' ? 'type="email"' : 'type="text"' ?> <?= in_array($type, ['id', 'tal'], true) ? 'inputmode="decimal"' : '' ?> placeholder="<?= h($hj) ?>">
        <?php endif; ?>
        </label>
      <?php endforeach; ?>
      </div>
    <?php endforeach; ?>
    <p><button type="submit">Gem</button></p>
  </form>
<?php elseif ($side === 'varmekreds'):
    $vk = heating_circuit_ids($points);
    $val = fn(?int $id) => $id !== null ? point_display($points[$id]) : '–';
    $nm  = fn(?int $id) => $id !== null ? $points[$id]['name'] . " ($id)" : 'ikke fundet';
    $diff = $vk['bt12'] !== null && $vk['bt3'] !== null && $points[$vk['bt12']]['value'] !== null && $points[$vk['bt3']]['value'] !== null
        ? (float)$points[$vk['bt12']]['value'] - (float)$points[$vk['bt3']]['value'] : null;
?>
  <div class="ranges" role="group" aria-label="Periode">
    <?php foreach (['24h' => '24 timer', '7d' => '7 dage', '30d' => '30 dage', '1y' => '1 år'] as $k => $label): ?>
      <button type="button" data-vrange="<?= $k ?>" class="<?= $k === '24h' ? 'on' : '' ?>"><?= $label ?></button>
    <?php endforeach; ?>
  </div>
  <section class="card" id="varmekreds" data-gp1="<?= (int)$vk['gp1'] ?>" data-bt12="<?= (int)$vk['bt12'] ?>" data-bt3="<?= (int)$vk['bt3'] ?>">
    <h2>Tilstoppet varmekreds?</h2>
    <p class="hint">Tegn på en tilstoppet varmekreds (snavsfilter, luft, lukkede ventiler): cirkulationspumpen GP1 skal køre
      hurtigt for at få vandet rundt, og temperaturforskellen mellem fremløb (BT12) og retur (BT3) bliver lille.
      Vurder kun tallene, mens kompressoren kører.</p>
    <div class="tiles">
      <div class="tile" title="<?= h($nm($vk['gp1'])) ?>"><div class="label">GP1 hastighed nu</div><div class="value"><?= h($val($vk['gp1'])) ?></div><div class="sub">normal 50 % og derunder · over 70 % unormal</div></div>
      <div class="tile" title="<?= h($nm($vk['bt12'])) ?>"><div class="label">BT12 fremløb kondensator</div><div class="value"><?= h($val($vk['bt12'])) ?></div></div>
      <div class="tile" title="<?= h($nm($vk['bt3'])) ?>"><div class="label">BT3 retur</div><div class="value"><?= h($val($vk['bt3'])) ?></div></div>
      <div class="tile<?= $diff !== null && $diff < 2 ? ' bad' : '' ?>"><div class="label">BT12 − BT3 nu</div><div class="value"><?= $diff === null ? '–' : h(number_format($diff, 1, ',', '.')) . ' °C' ?></div><div class="sub">under 2 °C unormal</div></div>
    </div>

    <h3>Cirkulationspumpe GP1</h3>
    <div class="chart"><canvas id="vk-gp1"></canvas></div>

    <div class="row" style="margin-top:18px">
      <h3 style="margin:0">Fremløb og retur</h3>
      <span class="ranges" role="group" aria-label="Visning" style="margin:0">
        <button type="button" data-vview="diff" class="on">BT12 − BT3</button>
        <button type="button" data-vview="temps">BT12 og BT3</button>
      </span>
    </div>
    <div class="chart"><canvas id="vk-temp"></canvas></div>
    <p class="hint">GP1: <?= h($nm($vk['gp1'])) ?> · BT12: <?= h($nm($vk['bt12'])) ?> · BT3: <?= h($nm($vk['bt3'])) ?>.
      Vælg selv under <a href="?side=indstillinger">Indstillinger</a>.</p>
  </section>

<?php elseif ($side === 'energilog'):
    $el = energilog($points);
    $f = fn(?float $v, int $d = 1) => $v === null ? '–' : number_format($v, $d, ',', '.');
    $fk = fn(?float $v) => $v === null ? '–' : number_format($v, $v >= 100 ? 0 : 1, ',', '.') . ' kWh';
    $names = fn(array $ids) => implode(' + ', array_map(fn($i) => $points[$i]['name'] . " ($i)", $ids));
?>
  <section class="card energilog">
    <h2>Energilog</h2>
    <p class="hint">Hvor meget strøm varmepumpen har brugt, og hvor meget varme den har produceret – samme tal som energiloggen i appen.</p>
    <div class="el-box">
      <div class="el-row">
        <span>Forbrug nu<?php if ($el['effekt']): ?><small><?= h($el['effekt']['name']) ?> (<?= (int)$el['effekt']['id'] ?>)</small><?php endif; ?></span>
        <strong><?= $el['effekt'] ? $f($el['effekt']['kw']) . ' kW' : '–' ?></strong>
      </div>
    </div>
    <?php foreach ($el['rows'] as $r):
        $suffix = ['I dag' => 'i dag', 'Denne uge' => 'denne uge', 'Denne måned' => 'denne måned', 'I år' => 'i år', 'I alt' => 'i alt'][$r['label']];
    ?>
    <div class="el-box">
      <div class="el-row"><span>Energiforbrug <?= h($suffix) ?><?= $r['fra_start'] ? ' *' : '' ?></span><strong><?= $fk($r['forbrug']) ?></strong></div>
      <div class="el-row"><span>Energiproduktion <?= h($suffix) ?><?= $r['fra_start'] ? ' *' : '' ?></span><strong><?= $fk($r['produktion']) ?></strong></div>
      <div class="el-row el-extra">
        <span>COP <?= $f($r['cop'], 2) ?></span>
        <?php if ($r['kr'] !== null): ?><span>Pris for el <?= $f($r['kr'], 2) ?> kr</span><?php endif; ?>
      </div>
    </div>
    <?php endforeach; ?>
    <p class="hint">
      <?php if ($el['log_use'] || $el['log_prod']): ?>
        Beregnet time for time fra pumpens energilog (afsluttede timer) – forbrug: <?= h($names($el['log_use']) ?: 'ikke fundet') ?> · produktion: <?= h($names($el['log_prod']) ?: 'ikke fundet') ?>.<br>
        Samlede tællere (hele kWh, bruges før energiloggen blev målt): <?= h($names($el['use']) ?: 'ikke fundet') ?> · <?= h($names($el['prod']) ?: 'ikke fundet') ?>.
      <?php else: ?>
      Forbrug: <?= h($names($el['use']) ?: 'ikke fundet') ?> · Produktion: <?= h($names($el['prod']) ?: 'ikke fundet') ?>.
      <?php endif; ?>
      <?php foreach (array_merge($el['use'], $el['prod']) as $cid): $cp = $points[$cid]; ?>
        <br><?= h($cp['name']) ?> (<?= (int)$cid ?>): <?= h(number_format((float)$cp['value'], 2, ',', '.') . ' ' . $cp['unit']) ?>
        · ændret i myUplink <?= h(date('d-m H:i', (int)$cp['ts'])) ?> · hentet <?= h(date('d-m H:i', (int)$cp['updated'])) ?>
      <?php endforeach; ?>
      <?php if (array_filter(array_column($el['rows'], 'fra_start'))): ?>
        <br>* Målingerne startede <?= h(date('d-m-Y H:i', (int)$el['first'])) ?>. For perioder der begynder før, regnes fra tællerens start (0), ligesom appen gør for en ny varmepumpe.
      <?php endif; ?>
    </p>
  </section>

<?php elseif ($side === 'elpris'):
    $es = Elpris::settings();
    $cids = consumption_ids($points);
    $now = (int)(intdiv(time(), 3600) * 3600);
    $priser = [];
    try {
        $st = db()->prepare('SELECT * FROM ' . t('Prices') . ' WHERE nummer = ? AND hour_ts >= ? AND hour_ts < ? ORDER BY hour_ts');
        $st->execute([nummer(), strtotime('today'), strtotime('today +2 day')]);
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
          <strong class="warn">ikke fundet</strong> – angiv id under <a href="?side=indstillinger">Indstillinger</a>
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

<?php elseif ($side === 'alle'):
    $kfSel = keyfig_selection($points);
    $kfLabels = [];
    foreach (KEYFIG_COMPUTED as $k => $l) { $kfLabels['k:' . $k] = $l; }
    foreach ($points as $id => $p) { $kfLabels['p:' . $id] = $p['name']; }
?>

  <section class="card" id="noegletal">
    <div class="row">
      <h2>Nøgletal på oversigten</h2>
      <span>
        <button type="button" class="btn" id="kf-default">Standardvalg</button>
      </span>
    </div>
    <p class="hint">Klik <strong>+ Vis</strong> ud for en parameter i listen nedenfor for at få den med i toppen af oversigten – klik igen for at fjerne den. Ret rækkefølgen med pilene. Ændringer gemmes med det samme.</p>
    <ol id="kf-list" class="kf-list"></ol>
    <p class="hint" id="kf-status"></p>
    <h3>Beregnede nøgletal</h3>
    <div class="kf-computed">
      <?php foreach (KEYFIG_COMPUTED as $k => $l): ?>
        <span class="kf-computed-item"><button type="button" class="kf-toggle" data-key="k:<?= h($k) ?>">+ Vis</button> <?= h($l) ?></span>
      <?php endforeach; ?>
    </div>
    <script type="application/json" id="kf-data"><?= json_encode(['selection' => $kfSel, 'default' => keyfig_default($points), 'labels' => $kfLabels], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
  </section>

  <div class="searchbar" role="search">
    <input type="search" id="filter" placeholder="Søg i parametre – navn, id, kategori eller værdi …" aria-label="Søg i parametre">
    <label class="hint"><input type="checkbox" id="only-selected"> Vis kun valgte</label>
    <span class="hint" id="filter-count"></span>
  </div>

  <section class="card">
    <div class="row">
      <h2>Alle parametre (<?= count($points) ?>)</h2>

    </div>
    <div class="tablewrap">
    <table id="params">
      <thead><tr><th>I nøgletal</th><th>Id</th><th>Navn</th><th>Kategori</th><th>Værdi</th><th>Sektion</th></tr></thead>
      <tbody>
      <?php
      $where = [];
      foreach ($members as $sec => $ids) {
          foreach ($ids as $id) {
              $where[$id][] = sections()[$sec]['titel'];
          }
      }
      foreach ($points as $id => $p): ?>
        <tr data-key="p:<?= (int)$id ?>">
          <td><button type="button" class="kf-toggle" data-key="p:<?= (int)$id ?>" aria-label="Vis <?= h($p['name']) ?> i nøgletal">+ Vis</button></td>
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
    $tiles = [];
    try { $tiles = keyfig_tiles($points, keyfig_selection($points)); } catch (Throwable $e) { error_log('nøgletal: ' . $e->getMessage()); }
?>

  <?php if ($tiles): ?>
  <section class="card keyfig">
    <div class="row">
      <h2>Nøgletal - tryk på tallet for at se grafen</h2>
      <a class="hint" href="?side=alle#noegletal">Vælg nøgletal</a>
    </div>
    <div class="tiles">
      <?php foreach ($tiles as $t): ?>
      <div class="tile<?= $t['chart'] ? ' clickable' : '' ?>"<?= $t['chart'] ? ' role="button" tabindex="0" aria-expanded="false" data-key="' . h($t['key']) . '" data-chart="' . h($t['chart']) . '"' : '' ?> title="<?= h(trim(($t['title'] ? $t['title'] . ' · ' : '') . ($t['chart'] ? 'Klik for graf' : ''), ' ·')) ?>">
        <div class="label"><?= h($t['label']) ?></div>
        <div class="value"><?= h($t['value']) ?></div>
        <?php if ($t['sub'] !== ''): ?><div class="sub"><?= h($t['sub']) ?></div><?php endif; ?>
      </div>
      <?php endforeach; ?>
    </div>
    <div class="kf-chart" id="kf-chart" hidden>
      <div class="row">
        <h3 id="kf-chart-title"></h3>
        <span class="ranges kf-ranges" role="group" aria-label="Periode for nøgletalsgraf">
          <button type="button" data-kfrange="24h" class="on">24 timer</button>
          <button type="button" data-kfrange="7d">7 dage</button>
          <button type="button" data-kfrange="30d">30 dage</button>
          <button type="button" data-kfrange="1y">1 år</button>
          <button type="button" id="kf-chart-close" aria-label="Luk graf">✕</button>
        </span>
      </div>
      <div class="chart"><canvas id="kf-canvas"></canvas></div>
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
      <p class="hint warn">Fandt ikke <?= !$useIds ? 'forbrugs' : 'produktions' ?>-tælleren automatisk – angiv id under <a href="?side=indstillinger">Indstillinger</a> (se kWh-listen under Elpris → Opsætning).</p>
    <?php endif; ?>
    <?php endif; ?>
    <?php if ($sec === 'drift' && ($defrost = defrost_source($points))): ?>
      <h3>Afrimninger pr. døgn</h3>
      <div class="chart"><canvas class="kf-bars" data-key="k:afrimning" data-range="30d"></canvas></div>
      <p class="hint">Seneste 30 døgn · kilde: <?= h($defrost['kilde']) ?>
        <?php if ($ds = defrost_stats($defrost, $points)): ?><br><?= h($ds) ?><?php endif; ?>
        <?php $lf = json_decode((string)meta_get('last_fast'), true); ?>
        <br><?= $lf && $lf['t'] > time() - 600
            ? 'Hurtig opsamling (hvert minut) kører – sidst ' . h(date('H:i', (int)$lf['t']))
            : 'Hurtig opsamling kører ikke – korte afrimninger kan blive overset (se README: <code>collect.php hurtig</code>)' ?></p>
    <?php endif; ?>
    <?php if ($sec === 'drift' && !empty($GLOBALS['defrost_note'])): ?>
      <p class="hint warn">Afrimninger: <?= h($GLOBALS['defrost_note']) ?></p>
    <?php endif; ?>
    <?php if ($sec === 'drift' && $hasEnergy && $ids): ?><h3>Driftsdata</h3><?php endif; ?>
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
    <?php foreach ($charts['enum'] as $eid): ?>
      <div class="chart enum"><canvas data-ids="<?= (int)$eid ?>"></canvas></div>
    <?php endforeach; ?>
    <?php if ($charts['daily']): ?>
      <h3>Forbrug pr. døgn</h3>
      <div class="chart"><canvas data-ids="<?= h(implode(',', $charts['daily'])) ?>" data-mode="daily"></canvas></div>
    <?php endif; ?>
  </section>
  <?php endforeach; ?>

<?php endif; ?>
</main>

<?php if (!$error && !in_array($side, ['alle', 'indstillinger'], true)): ?>
<script src="assets/vendor/chart.umd.min.js"></script>
<script src="assets/vendor/chartjs-adapter-date-fns.bundle.min.js"></script>
<?php endif; ?>
<script src="<?= asset('assets/app.js') ?>"></script>
</body>
</html>
