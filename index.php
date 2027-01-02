<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php'; // adgang_bruger(): brugerens nummer, ellers offentlig visning
require __DIR__ . '/lib/Elpris.php';
require __DIR__ . '/lib/MyUplink.php';
require __DIR__ . '/lib/Gulvvarme.php';
require __DIR__ . '/lib/Admin.php';
require __DIR__ . '/lib/Eksport.php';
require __DIR__ . '/lib/Tegning.php';
require __DIR__ . '/lib/Gas.php';

$side  = in_array($_GET['side'] ?? '', ['forside', 'energilog', 'alle', 'elpris', 'gas', 'oversigt', 'historik', 'varmekreds', 'effektivitet', 'gulvvarme', 'indstillinger', 'temperaturer', 'ventilation'], true)
    || ($_GET['side'] ?? '') === 'administration' && er_admin() ? $_GET['side'] : 'forside';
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
    'Benchmark gas' => [
        'gas_virkning'     => ['Gasfyrets virkningsgrad (0,92 = 92 %)', 'tal', 'Standard 0,92 – nyt kondenserende fyr ca. 0,90–0,96 af øvre brændværdi'],
        'gas_afgift'       => ['Afgifter på gas (kr/kWh ekskl. moms)', 'tal', 'Energi-, CO2- og NOx-afgift. Standard 0,32 (se gasregningen; kr/m³ ÷ 11)'],
        'gas_distribution' => ['Distribution, Evida (kr/kWh ekskl. moms)', 'tal', 'Standard 0,14'],
        'gas_tillaeg'      => ['Gasleverandørens tillæg (kr/kWh ekskl. moms)', 'tal', 'Standard 0,02'],
    ],
    'Gulvvarme' => [
        'gulv_gul'  => ['Gul trekant ved afvigelse fra setpunkt (°C)', 'tal', 'Standard 1'],
        'gulv_roed' => ['Rødt udråbstegn ved afvigelse fra setpunkt (°C)', 'tal', 'Standard 2'],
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
        'flow_id'            => ['Varmekreds: flow BF1', 'id', ''],
        'dm_id'              => ['Varmekreds: gradminutter', 'id', ''],
        'prio_id'            => ['Varmekreds: driftsprioritering', 'id', ''],
        'modtryk_id'         => ['Varmekreds: modtryk GP1 (LIN-bus)', 'id', ''],
        'afrim_id'           => ['Afrimning (status, til/fra)', 'id', ''],
        'ventilator_id'      => ['Ventilatorhastighed (%)', 'id', ''],
        'kurve_id'           => ['Varmekreds: varmekurve', 'id', ''],
        'offset_id'          => ['Varmekreds: forskydning', 'id', ''],
        'min_fremlob_id'     => ['Varmekreds: min. fremløb', 'id', ''],
        'max_fremlob_id'     => ['Varmekreds: maks. fremløb', 'id', ''],
        'hurtig_ids'         => ['Hurtig opsamling', 'ids', 'Ekstra parametre der hentes hvert minut'],
    ],
];

if ($side === 'administration') {
    // Administration: ikke bundet til et nummer – kun admin (tjekket ovenfor og her igen)
    Admin::kraevAdmin();
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if (!same_origin()) {
            http_response_code(403);
            exit('Forkert oprindelse');
        }
        $nr = filter_var($_POST['nummer'] ?? null, FILTER_VALIDATE_INT);
        $omfang = (string)($_POST['omfang'] ?? '');
        try {
            if ($nr === false || $nr === null || (string)($_POST['bekraeft'] ?? '') !== (string)$nr) {
                throw new InvalidArgumentException('Skriv nummeret i feltet for at bekræfte sletningen.');
            }
            $slettet = Admin::slet($nr, $omfang);
            $_SESSION['vp_besked'] = ['ok' => true, 'tekst' => ($omfang === 'alt' ? 'Alle data' : 'Historikken') . " for nummer $nr er slettet ("
                . number_format(array_sum($slettet), 0, ',', '.') . ' rækker).'];
        } catch (InvalidArgumentException $e) {
            $_SESSION['vp_besked'] = ['ok' => false, 'tekst' => $e->getMessage()];
        } catch (Throwable $e) {
            error_log('administration: ' . $e->getMessage());
            $_SESSION['vp_besked'] = ['ok' => false, 'tekst' => 'Sletningen mislykkedes – intet er slettet.'];
        }
        header('Location: ?side=administration');
        exit;
    }
} elseif (Nummer::get() === null) {
    $error = 'Vælg et nummer i menuen øverst til højre for at se data.';
} else {
    // Gulvvarme: udgang → fordelerrør (kun husstanden selv, ikke når en anden husstand vises)
    if ($side === 'gulvvarme' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        kraev_skriveadgang();
        if (!same_origin()) {
            http_response_code(403);
            exit('Forkert oprindelse');
        }
        if (viser_anden() || !Gulvvarme::maaSes()) {
            http_response_code(403);
            exit('Kun din egen husstand kan ændres');
        }
        try {
            $raekker = [];
            foreach ((array)($_POST['udgang'] ?? []) as $i => $u) {
                $raekker[] = ['udgang' => $u, 'fordeler' => $_POST['fordeler'][$i] ?? '', 'note' => $_POST['note'][$i] ?? ''];
            }
            $n = Gulvvarme::gemUdgange($raekker);
            $_SESSION['vp_besked'] = ['ok' => true, 'tekst' => "Udgange og fordelerrør er gemt ($n rækker)."];
        } catch (Throwable $e) {
            error_log('index.php gulv_udgange: ' . $e->getMessage());
            $_SESSION['vp_besked'] = ['ok' => false, 'tekst' => 'Kunne ikke gemme udgangene.'];
        }
        header('Location: ?side=gulvvarme#fordeler');
        exit;
    }
    // Gem indstillinger (POST → redirect, så en genindlæsning ikke sender formularen igen)
    if ($side === 'indstillinger' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        kraev_skriveadgang();
        if (!same_origin()) {
            http_response_code(403);
            exit('Forkert oprindelse');
        }
        $handling = (string)($_POST['handling'] ?? '');
        if ($handling === 'del_ny' || $handling === 'del_stop') {
            try {
                if ($handling === 'del_stop') {
                    del_stop();
                    $_SESSION['vp_besked'] = ['ok' => true, 'tekst' => 'Deling er stoppet. Linkene virker ikke længere.'];
                } elseif (data_spaerret() !== null) {
                    $_SESSION['vp_besked'] = ['ok' => false, 'tekst' => 'Der er ingen data at dele endnu.'];
                } else {
                    $_SESSION['vp_del_link'] = del_ny();
                }
            } catch (Throwable $e) {
                error_log('index.php deling: ' . $e->getMessage());
                $_SESSION['vp_besked'] = ['ok' => false, 'tekst' => 'Kunne ikke lave delingslinket.'];
            }
            header('Location: ?side=indstillinger#deling');
            exit;
        }
        if ($handling === 'kurve_diag') {
            meta_set('kurve_diag_nu', '1', Nummer::egen());
            meta_set('kurve_diag', '[]', Nummer::egen());
            $_SESSION['vp_besked'] = ['ok' => true, 'tekst' => 'Testen køres ved næste opsamling (inden for 10 minutter). Genindlæs siden bagefter.'];
            header('Location: ?side=indstillinger#diagnose');
            exit;
        }
        if ($handling === 'gulv_noegle' || $handling === 'gulv_slet') {
            try {
                if ($handling === 'gulv_noegle') {
                    $_SESSION['vp_gulv_noegle'] = Gulvvarme::nyNoegle();
                    $_SESSION['vp_besked'] = ['ok' => true, 'tekst' => 'Ny nøgle til gulvvarme er oprettet. Den gamle virker ikke længere.'];
                } else {
                    Gulvvarme::sletNoegle();
                    $_SESSION['vp_besked'] = ['ok' => true, 'tekst' => 'Nøglen til gulvvarme er slettet.'];
                }
            } catch (Throwable $e) {
                error_log('index.php gulvvarme: ' . $e->getMessage());
                $_SESSION['vp_besked'] = ['ok' => false, 'tekst' => 'Kunne ikke gemme nøglen.'];
            }
            header('Location: ?side=indstillinger#gulvvarme');
            exit;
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
        // eget nummers forbindelse (en anden husstands data kan vises, men det er ens egen pumpe, der skal forbindes)
        $egenNr      = Nummer::egen();
        $forbundet   = $egenNr === null || $egenNr === ejer_nummer() || (string)meta_get('mu_auth', $egenNr) !== '';
    } catch (Throwable $e) {
        error_log('index.php: ' . $e->getMessage());
        $error = str_starts_with($e->getMessage(), 'Tabel findes ikke')
            ? $e->getMessage()
            : 'Kunne ikke læse databasen. Tjek config.php.';
    }
}

/** Graf-konfiguration pr. sektion: linjer (målinger) og evt. døgnforbrug (kWh-tællere). */
function chart_ids(array $ids, array $points, int $maxLine = 8): array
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
    return ['line' => array_slice($line, 0, $maxLine), 'daily' => array_slice($daily, 0, 4), 'enum' => array_slice($enum, 0, 6)];
}

// Tilmeldt bruger uden myUplink-forbindelse (ikke admin): ingen data – kun Indstillinger, hvis brugeren har et nummer
$spaerret = $error ? null : data_spaerret();
$spaerretSide = $spaerret !== null && !($side === 'indstillinger' && !offentlig());
if ($spaerret !== null) {
    $deviceName = 'Varmepumpe';
    $lastCollect = $lastRun = null;
    $alarms = $history = [];
}
$stale = $lastCollect && (time() - (int)$lastCollect) > 1800;
if (del_noegle() !== null) { ob_start('del_links'); }
?>
<!DOCTYPE html>
<html lang="da">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h(kort_titel($deviceName)) ?></title>
<link rel="stylesheet" href="<?= asset('assets/style.css') ?>">
</head>
<body<?= del_noegle() !== null ? ' data-del="' . h(del_noegle()) . '"' . (viser_anden() ? ' data-hus="' . (int)Nummer::get() . '"' : '') : '' ?>>
<header class="top">
  <div class="titel">
    <div class="titel-linje">
    <h1><?= h(kort_titel($deviceName)) ?></h1>
    <?php
    // Valg af husstand øverst (ikke i delt visning, på Indstillinger eller Administration)
    $husMul = husstand_valg_her() ? husstand_muligheder() : [];
    if (count($husMul) > 1 || ($husMul && Nummer::egen() === null)):
        $hb = husstand_beskrivelser();
        foreach (($GLOBALS['vp_bruger']['numre'] ?? []) as $bn) {
            if (!isset($hb[(int)$bn['nummer']]) && trim((string)$bn['beskrivelse']) !== '') {
                $hb[(int)$bn['nummer']] = trim((string)$bn['beskrivelse']);
            }
        }
        $hNavn = fn(int $n) => $hb[$n] ?? 'Husstand nr. ' . $n;
    ?>
      <nav class="hus-valg" aria-label="Vis data fra">
        <strong>Vis data fra</strong>
        <?php foreach ($husMul as $hn): ?>
          <a class="valg<?= $hn === Nummer::get() ? ' on' : '' ?>" href="?side=<?= h($side) ?>&amp;hus=<?= (int)$hn ?>"<?= $hn === Nummer::get() ? ' aria-current="true"' : '' ?>><?= h($hNavn($hn)) ?><?= $hn === Nummer::egen() ? (delt() ? ' (har delt linket)' : ' (min husstand)') : '' ?></a>
        <?php endforeach; ?>
        <?php if (viser_anden() && Nummer::egen() !== null): ?>
          <span class="hint">Du ser data fra <?= h($hNavn((int)Nummer::get())) ?> med <?= delt() ? 'indstillingerne fra ' . h($hNavn((int)Nummer::egen())) : 'dine egne indstillinger og parametervalg' ?>.</span>
        <?php endif; ?>
      </nav>
    <?php endif; ?>
    </div>
    <?php
      $kortKl = $lastCollect ? (date('Y-m-d', (int)$lastCollect) === date('Y-m-d') ? 'kl. ' . date('H:i', (int)$lastCollect) : date('d-m', (int)$lastCollect) . ' kl. ' . date('H:i', (int)$lastCollect)) : null;
      $korselOk = !$lastRun || ($lastRun['ok'] && !str_contains((string)$lastRun['msg'], 'kunne ikke'));
      $statusOk = $lastCollect && !$stale && $korselOk;
    ?>
    <details class="status-linje">
      <summary>
        <span><?= $kortKl ? 'Opdateret ' . h($kortKl) : 'Ingen data endnu' ?></span>
        <?php if ($statusOk): ?>
          <svg class="status-ikon ok" viewBox="0 0 24 24" aria-label="Detaljer"><circle cx="12" cy="12" r="10" fill="none" stroke="currentColor" stroke-width="2"/><path d="M12 11v6M12 7.5v.5" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg>
        <?php else: ?>
          <svg class="status-ikon gul" viewBox="0 0 24 24" aria-label="Advarsel – se detaljer"><path d="M12 3 2 21h20L12 3z" fill="#f2c200" stroke="#b38f00" stroke-width="1.2" stroke-linejoin="round"/><path d="M12 10v5M12 17.5v.5" stroke="#3a2f00" stroke-width="2" stroke-linecap="round"/></svg>
        <?php endif; ?>
      </summary>
      <div class="status-tekst">
        <?php if ($lastCollect): ?>
          <p>Opdateret <?= h(date('d-m-Y H:i', (int)$lastCollect)) ?><?php if ($stale): ?> – <span class="warn">data er mere end 30 min gamle</span><?php endif; ?>.</p>
        <?php else: ?>
          <p>Ingen data endnu<?= $forbundet ? ' – data hentes inden for 10 minutter' : '' ?>.</p>
        <?php endif; ?>
        <?php if ($lastRun): ?>
          <p class="<?= $korselOk ? '' : 'warn' ?>">Seneste kørsel <?= h(date('d-m-Y H:i', (int)$lastRun['t'])) ?> via <?= h($lastRun['via']) ?>: <?= h(trim((string)$lastRun['msg'])) ?></p>
        <?php endif; ?>
      </div>
    </details>
  </div>
  <?php if (offentlig() && !$spaerret): ?><span class="hint kun-visning">Kun visning</span><?php endif; ?>
  <?= adgang_dropdown('<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"/></svg>', 'projekt-menu') ?>
  <nav>
    <a href="?side=forside" class="<?= $side === 'forside' ? 'on' : '' ?>">Forside</a>
    <a href="?side=energilog" class="<?= $side === 'energilog' ? 'on' : '' ?>">Energilog</a>
    <a href="?side=elpris" class="<?= $side === 'elpris' ? 'on' : '' ?>">Elpris</a>
    <a href="?side=gas" class="<?= $side === 'gas' ? 'on' : '' ?>">Benchmark gas</a>
    <a href="?side=oversigt" class="<?= $side === 'oversigt' ? 'on' : '' ?>">Nøgletal</a>
    <a href="?side=historik" class="<?= $side === 'historik' ? 'on' : '' ?>">Historik</a>
    <a href="?side=temperaturer" class="<?= $side === 'temperaturer' ? 'on' : '' ?>">Temperaturer</a>
    <a href="?side=ventilation" class="<?= $side === 'ventilation' ? 'on' : '' ?>">Ventilation</a>
    <a href="?side=varmekreds" class="<?= $side === 'varmekreds' ? 'on' : '' ?>">Varmekreds</a>
    <a href="?side=effektivitet" class="<?= $side === 'effektivitet' ? 'on' : '' ?>">Energieffektivitet</a>
    <?php if (Gulvvarme::harData()): ?>
    <a href="?side=gulvvarme" class="<?= $side === 'gulvvarme' ? 'on' : '' ?>">Gulvvarme</a>
    <?php endif; ?>
    <a href="?side=alle" class="<?= $side === 'alle' ? 'on' : '' ?>">Alle parametre</a>
    <?php if (!offentlig()): ?>
    <a href="?side=indstillinger" class="<?= $side === 'indstillinger' ? 'on' : '' ?>">Indstillinger</a>
    <?php endif; ?>
    <?php if (er_admin()): ?>
    <a href="?side=administration" class="<?= $side === 'administration' ? 'on' : '' ?>">Administration</a>
    <?php endif; ?>
  </nav>
</header>

<main>
<?php if ($dl = delt()): ?>
  <div class="card delt-banner">Delt visning – kun til læsning. Linket udløber kl. <?= h(date('H:i', $dl['udloeb'])) ?>.
    <a href="?del=slut">Afslut</a></div>
<?php endif; ?>
<?php if ($besked): ?>
  <div class="card <?= $besked['ok'] ? 'ok' : 'alarm' ?>"><?= h($besked['tekst']) ?></div>
<?php endif; ?>
<?php if (!$error && !$spaerret && !$forbundet && !in_array($side, ['indstillinger', 'administration'], true) && !offentlig()): ?>
  <div class="card alarm">Din varmepumpe er ikke forbundet endnu. <a href="?side=indstillinger">Forbind den med myUplink under Indstillinger</a>.</div>
<?php endif; ?>
<?php if ($side === 'administration'):
    $oversigt = Admin::oversigt();
    $navne = husstand_beskrivelser();
    $tNavne = Admin::tabelNavne();
?>
  <section class="card admin">
    <h2>Administration</h2>
    <p class="hint">Data pr. nummer i projektets tabeller. Slet historikken for en husstand eller testbruger, der ikke længere skal vises.
      Brugere og adgang styres fortsat i adgangssystemet – her slettes kun varmepumpedata.</p>
    <ul class="hint">
      <li><strong>Slet historik:</strong> rå målinger, timegennemsnit, alarmer og gulvvarme. Forbindelse og indstillinger bevares, så opsamlingen fortsætter og ny historik opbygges.</li>
      <li><strong>Slet alt:</strong> også parametre, elpris-cache, indstillinger og myUplink-forbindelsen. Opsamlingen stopper, og husstanden forsvinder fra sammenligningen.<?= ' Nummer ' . ejer_nummer() . ' (ejeren) opsamles dog altid via sidens egen nøgle.' ?></li>
    </ul>
    <?php if (!$oversigt): ?>
      <p>Ingen data.</p>
    <?php else: ?>
    <div class="table-wrap"><table class="vk-tabel admin-tabel">
      <thead><tr><th>Nummer</th><th>Beskrivelse</th><th>Seneste data</th><th>myUplink</th><th>Slet</th>
        <?php foreach ($tNavne as $tn): ?><th class="tal"><?= h($tn) ?></th><?php endforeach; ?></tr></thead>
      <tbody>
      <?php foreach ($oversigt as $nr => $o): ?>
        <tr>
          <td><strong><?= (int)$nr ?></strong></td>
          <td><?= $nr === 0 ? '<em>fælles cache</em>' : h($navne[$nr] ?? '–') ?><?= $nr === ejer_nummer() ? ' <span class="hint">(ejer)</span>' : '' ?></td>
          <td><?= $o['opdateret'] ? h(date('d-m-Y H:i', $o['opdateret'])) : '–' ?></td>
          <td><?= $o['forbundet'] ? 'forbundet' : '–' ?></td>
          <td>
            <?php if ($nr > 0): ?>
            <form method="post" action="?side=administration" class="admin-slet"
              onsubmit="var o=this.omfang.value;return confirm((o==='alt'?'Slet ALLE data':'Slet historikken')+' for nummer <?= (int)$nr ?>? Det kan ikke fortrydes.')">
              <input type="hidden" name="nummer" value="<?= (int)$nr ?>">
              <select name="omfang"><option value="historik">Slet historik</option><option value="alt">Slet alt</option></select>
              <input type="text" name="bekraeft" inputmode="numeric" size="4" placeholder="<?= (int)$nr ?>" aria-label="Skriv nummeret for at bekræfte" required>
              <button type="submit" class="farlig">Slet</button>
            </form>
            <?php endif; ?>
          </td>
          <?php foreach ($tNavne as $syn => $tn): ?><td class="tal"><?= number_format($o['raekker'][$syn] ?? 0, 0, ',', '.') ?></td><?php endforeach; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <p class="hint">Antal rækker pr. tabel. Skriv nummeret i feltet ved siden af Slet-knappen for at bekræfte.</p>
    <?php endif; ?>
  </section>
<?php elseif ($error): ?>
  <div class="card alarm"><?= h($error) ?></div>
<?php elseif ($spaerretSide): ?>
  <div class="card">
    <h2>Ingen data endnu</h2>
    <p><?= h($spaerret) ?></p>
    <?php if (!offentlig()): ?><p><a href="?side=indstillinger">Gå til Indstillinger</a></p><?php endif; ?>
  </div>
<?php elseif ($side === 'indstillinger' && offentlig()): ?>
  <div class="card">Indstillinger kræver adgang til projektet.</div>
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

  <?php $diag = json_decode((string)meta_get('kurve_diag', Nummer::egen()), true) ?: []; ?>
  <section class="card" id="diagnose">
    <h2>myUplink-diagnose: ekstra parametre</h2>
    <p class="hint">Varmekurve, forskydning og min./maks. fremløb er ikke altid med i myUplinks almindelige liste, så de hentes direkte på id
      (<?= h(implode(', ', array_merge(...array_values(PUMPE_INDSTILLINGER)))) ?><?php $eg = array_filter([opt_id('kurve_id'), opt_id('offset_id'), opt_id('min_fremlob_id'), opt_id('max_fremlob_id')]); echo $eg ? ' + dine egne: ' . h(implode(', ', $eg)) : ''; ?>).
      Her ses hvad myUplink svarede. <em>Testen</em> spørger efter hvert id for sig ved næste opsamling (brug den sparsomt – myUplink har en grænse for antal kald).</p>
    <form method="post" action="?side=indstillinger#diagnose"><input type="hidden" name="handling" value="kurve_diag"><button type="submit">Test hentning af id'er</button>
      <?= meta_get('kurve_diag_nu', Nummer::egen()) === '1' ? '<span class="hint"> – venter på næste opsamling …</span>' : '' ?></form>
    <?php if ($diag): ?>
    <div class="table-wrap"><table class="vk-tabel diag-tabel">
      <thead><tr><th>Tid</th><th>Spurgt efter</th><th>Svar</th></tr></thead>
      <tbody>
      <?php foreach (array_reverse($diag) as $d): ?>
        <tr>
          <td><?= h(date('d-m H:i', (int)$d['t'])) ?></td>
          <td><?= h((string)$d['ids']) ?></td>
          <td><?php if (!$d['ok']): ?><span class="warn">Fejl: <?= h((string)$d['fejl']) ?></span>
            <?php elseif (!$d['n']): ?><span class="warn">OK, men ingen parametre i svaret</span>
            <?php else: ?><?= (int)$d['n'] ?> parametre: <?= h(implode(' · ', array_map(fn($x) => $x['id'] . ' ' . $x['navn'] . ' = ' . ($x['str'] !== '' ? $x['str'] : (string)$x['v']), $d['svar']))) ?><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php else: ?>
      <p class="hint">Ingen forespørgsler logget endnu.</p>
    <?php endif; ?>
  </section>

  <section class="card" id="udtraek">
    <h2>Dataudtræk (CSV)</h2>
    <p class="hint">Time for time for alle husstande, du kan se – til fx Excel eller en AI. Rumtemperaturer fra gulvvarmen kommer kun med for din egen husstand.</p>
    <p><?php foreach ([7, 30, 90] as $ud): ?><a class="valg" href="api.php?mode=csv&amp;dage=<?= $ud ?>" download>Hent <?= $ud ?> dage</a> <?php endforeach; ?></p>
    <details><summary class="hint">Kolonner</summary>
      <table class="vk-tabel"><tbody>
      <?php foreach (Eksport::KOLONNER + Eksport::RUM_KOLONNER as $k => $b): ?><tr><td><code><?= h($k) ?></code></td><td><?= h($b) ?></td></tr><?php endforeach; ?>
      </tbody></table>
    </details>
  </section>

  <?php $delLink = $_SESSION['vp_del_link'] ?? null; unset($_SESSION['vp_del_link']);
        $delUrl = $delLink ? 'https://' . ($_SERVER['HTTP_HOST'] ?? '') . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/') . '/?del=' . $delLink[0] : null;
        $delAktiv = del_aktiv(); ?>
  <section class="card" id="deling">
    <h2>Del dine data</h2>
    <p class="hint">Lav et link, som andre kan åbne uden at være tilmeldt. Det viser dine data og – ligesom for dig – de andre husstandes data (gulvvarme kun din egen), kun til læsning,
      og virker i <?= DEL_MINUTTER ?> minutter. Alle med linket kan se data, så længe det virker.</p>
    <?php if ($delUrl): ?>
      <p><strong>Dit delingslink</strong> – virker til kl. <?= h(date('H:i', (int)$delLink[1])) ?>:</p>
      <p class="del-link"><input type="text" readonly value="<?= h($delUrl) ?>" class="noegle" id="del-url" onclick="this.select()">
        <button type="button" onclick="var i=document.getElementById('del-url');i.select();(navigator.clipboard?navigator.clipboard.writeText(i.value):Promise.reject()).then(function(){this.textContent='Kopieret';}.bind(this),function(){document.execCommand('copy');})">Kopiér</button></p>
      <p><strong>Data til AI (CSV)</strong> – time for time for alle husstande de seneste 30 dage. Giv adressen til fx ChatGPT,
        så kan den selv hente tallene, mens linket virker:</p>
      <?php $csvUrl = 'https://' . ($_SERVER['HTTP_HOST'] ?? '') . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/') . '/api.php?csv=' . $delLink[0]; ?>
      <p class="del-link"><input type="text" readonly value="<?= h($csvUrl) ?>" class="noegle" id="del-csv" onclick="this.select()">
        <button type="button" onclick="var i=document.getElementById('del-csv');i.select();(navigator.clipboard?navigator.clipboard.writeText(i.value):Promise.reject()).then(function(){this.textContent='Kopieret';}.bind(this),function(){document.execCommand('copy');})">Kopiér</button></p>
      <p class="hint">Fx: “Hent CSV-filen på denne adresse og sammenlign COP, elforbrug, varmeproduktion og kompressorens drift for de to husstande over samme tidsrum: …”.
        Virker det ikke, så hent filen under <a href="#udtraek">Dataudtræk</a> og upload den til AI'en i stedet.</p>
    <?php elseif ($delAktiv): ?>
      <p>Der er et aktivt delingslink, som virker til kl. <?= h(date('H:i', $delAktiv)) ?>.</p>
    <?php endif; ?>
    <form method="post" action="?side=indstillinger" class="inline">
      <input type="hidden" name="handling" value="del_ny">
      <button type="submit"><?= $delUrl || $delAktiv ? 'Lav et nyt link' : 'Lav delingslink' ?></button>
    </form>
    <?php if ($delUrl || $delAktiv): ?>
    <form method="post" action="?side=indstillinger" class="inline">
      <input type="hidden" name="handling" value="del_stop">
      <button type="submit">Stop deling nu</button>
    </form>
    <?php endif; ?>
  </section>

  <?php $gNoegle = $_SESSION['vp_gulv_noegle'] ?? null; unset($_SESSION['vp_gulv_noegle']);
        $gSidst = (int)meta_get('gulv_sidst'); ?>
  <section class="card" id="gulvvarme">
    <h2>Gulvvarme (Uponor Smatrix Pulse)</h2>
    <p class="hint">Målinger sendes fra en Raspberry Pi med scriptet uponor_log.py til
      <code><?= h((isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? '') . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/') . '/gulvvarme_ind.php') ?></code>
      med en nøgle. Nøglen vises kun én gang.</p>
    <?php if (!Gulvvarme::tabelFindes()): ?>
      <p class="warn">Tabellen findes ikke. Tilføj <code>'Gulvvarme' => 'tabelnavn'</code> under 'tables' i config.php.</p>
    <?php endif; ?>
    <?php if ($gNoegle): ?>
      <p><strong>Din nye nøgle</strong> (kopiér den nu – den kan ikke vises igen):</p>
      <p><input type="text" readonly value="<?= h($gNoegle) ?>" class="noegle" onclick="this.select()"></p>
    <?php endif; ?>
    <p><?= Gulvvarme::harNoegle() ? 'Der er oprettet en nøgle.' : 'Der er ingen nøgle endnu.' ?>
      <?= $gSidst ? 'Seneste data modtaget ' . h(date('d-m-Y H:i', $gSidst)) . '.' : '' ?></p>
    <form method="post" action="?side=indstillinger" class="inline"<?= Gulvvarme::harNoegle() ? ' onsubmit="return confirm(\'Lav en ny nøgle? Den gamle holder op med at virke.\')"' : '' ?>>
      <input type="hidden" name="handling" value="gulv_noegle">
      <button type="submit"><?= Gulvvarme::harNoegle() ? 'Lav ny nøgle' : 'Opret nøgle' ?></button>
    </form>
    <?php if (Gulvvarme::harNoegle()): ?>
    <form method="post" action="?side=indstillinger" class="inline" onsubmit="return confirm('Slet nøglen? Pi\'en kan så ikke sende data.')">
      <input type="hidden" name="handling" value="gulv_slet">
      <button type="submit">Slet nøgle</button>
    </form>
    <?php endif; ?>
  </section>
<?php elseif ($side === 'forside'):
    $iDag = date('Y-m-d');
    $dato = (string)($_GET['dato'] ?? '');
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $dato, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || $dato > $iDag) {
        $dato = $iDag;
    }
    $t0 = strtotime($dato . ' 00:00');
    $t1 = strtotime('+1 day', $t0);
    $live = $dato === $iDag;
    $maks = intdiv(min($t1, time()) - $t0, 60);          // minutter fra midnat
    $start = $live ? $maks : min($maks, 12 * 60);        // i dag: live; tidligere dage: kl. 12
    $tidslinje = tegning_tidslinje($points, $t0, $t1);
    $forrige = date('Y-m-d', strtotime('-1 day', $t0));
    $naeste = date('Y-m-d', $t1);
?>
  <section class="card forside">
    <h2>Varmepumpen <span id="tegning-tid"><?= $live ? 'lige nu' : h(date('j/n', $t0)) . ' kl. ' . sprintf('%02d:%02d', intdiv($start, 60), $start % 60) ?></span></h2>
    <form class="hist-nav" method="get">
      <input type="hidden" name="side" value="forside">
      <a class="btn" href="?side=forside&amp;dato=<?= h($forrige) ?>" aria-label="Forrige dag">‹</a>
      <input type="date" name="dato" value="<?= h($dato) ?>" max="<?= h($iDag) ?>" onchange="this.form.submit()">
      <?php if ($naeste <= $iDag): ?><a class="btn" href="?side=forside&amp;dato=<?= h($naeste) ?>" aria-label="Næste dag">›</a><?php endif; ?>
      <?php if (!$live): ?><a class="btn" href="?side=forside">I dag / live</a><?php endif; ?>
      <noscript><button type="submit">Vis</button></noscript>
    </form>
    <div class="tidsrejse" data-t0="<?= $t0 ?>" data-live="<?= $live ? 1 : 0 ?>" data-dag="<?= h(date('j/n', $t0)) ?>">
      <div class="tidslinje" aria-hidden="true"><?php foreach ($tidslinje as $st): ?><i class="tl-<?= h($st) ?>"></i><?php endforeach; ?><?php for ($i = count($tidslinje); $i < 288; $i++): ?><i class="tl-fremtid"></i><?php endfor; ?></div>
      <input type="range" id="tegning-slider" min="0" max="1440" step="5" value="<?= $start ?>" data-maks="<?= $maks ?>" aria-label="Tidspunkt">
      <div class="tidsakse"><span>00</span><span>06</span><span>12</span><span>18</span><span>24</span></div>
      <div class="tl-forklaring"><span><i class="tl-varme"></i> varme til gulv/hus</span><span><i class="tl-vv"></i> varmtvand</span><span><i class="tl-afrim"></i> afrimning</span><span><i class="tl-stop"></i> stop</span>
        <?php if ($live): ?><button type="button" class="btn" id="tegning-live">Live</button><?php endif; ?></div>
    </div>
    <p class="hint">Træk i slideren for at se anlægget på et tidligere tidspunkt; helt til højre i dag er live. Den aktive vej (varme eller varmtvand) er farvet: rød = varmt fremløb, blå = retur, lilla = kølekreds.
      Hold musen over (eller tryk på) en føler for at se, hvilken parameter den kommer fra. Flere detaljer under <a href="?side=varmekreds">Varmekreds</a>.<?= viser_anden() ? ' Tegningen viser ' . h(husstand_beskrivelser()[nummer()] ?? 'den valgte husstand') . '.' : '' ?></p>
    <div class="vk-tegning-wrap" id="tegning-wrap"><?= tegning_paa($points, $live ? null : $t0 + $start * 60) ?></div>
  </section>
<?php elseif ($side === 'varmekreds'):
    $vk = heating_circuit_ids($points);
    $num = fn(?int $id) => $id !== null && $points[$id]['value'] !== null ? (float)$points[$id]['value'] : null;
    $val = fn(?int $id) => $id !== null ? point_display($points[$id]) : '–';
    $nm  = fn(?int $id) => $id !== null ? $points[$id]['name'] . " ($id)" : 'ikke fundet';
    $f   = fn(?float $v, int $d = 1, string $u = '') => $v === null ? '–' : number_format($v, $d, ',', '.') . ($u !== '' ? " $u" : '');
    $flowFaktor = $vk['flow'] !== null && $points[$vk['flow']]['unit'] === 'l/h' ? 1 / 60 : 1.0;
    $flowNu = $num($vk['flow']) !== null ? $num($vk['flow']) * $flowFaktor : null;
    $gp1Nu  = $num($vk['gp1']);
    $hzNu   = $num($vk['hz']);
    $diff   = $num($vk['bt12']) !== null && $num($vk['bt3']) !== null ? $num($vk['bt12']) - $num($vk['bt3']) : null;
    // BT2 (fremløb til huset) mod BT3 (retur) – og BT12 (efter kondensatoren) mod BT2
    $d23    = $num($vk['bt2']) !== null && $num($vk['bt3']) !== null ? $num($vk['bt2']) - $num($vk['bt3']) : null;
    $d122   = $num($vk['bt12']) !== null && $num($vk['bt2']) !== null ? $num($vk['bt2']) - $num($vk['bt12']) : null;   // BT2 − BT12: stigning over tilskuddet
    $kwNu   = kreds_effekt($flowNu, $diff);
    $varmeNu = $vk['prio'] === null || $num($vk['prio']) === $vk['prio_varme'];
    $vkDage = varmekreds_dage($vk, 30, $flowFaktor);
    $vurd   = varmekreds_vurdering($vkDage);
    $refs   = array_values(array_filter(array_column(array_filter($vkDage, fn($d) => $d['n'] >= 6), 'flow_pr_gp1')));
    sort($refs);
    $ref    = $refs ? $refs[intdiv(count($refs), 2)] : null;
    $prNu   = $flowNu !== null && $gp1Nu > 0 ? $flowNu / $gp1Nu * 10 : null;

    // vurdering af øjeblikket – kun meningsfuld når kompressoren kører på varme
    if ($hzNu === null || $flowNu === null || $gp1Nu === null || $diff === null) {
        $nuNiveau = 'ukendt'; $nuTekst = 'Der mangler målinger for at vurdere varmekredsen lige nu.';
    } elseif ($hzNu < 1) {
        $nuNiveau = 'ukendt'; $nuTekst = 'Kompressoren står stille, så flow og temperaturforskel siger ikke meget lige nu.';
    } elseif (!$varmeNu) {
        $nuNiveau = 'ukendt'; $nuTekst = 'Anlægget kører på ' . mb_strtolower($val($vk['prio'])) . ' lige nu – vurderingen gælder varmedrift.';
    } elseif ($gp1Nu >= 70 && $ref !== null && $prNu !== null && $prNu < $ref * 0.85) {
        $nuNiveau = 'gul'; $nuTekst = 'Høj pumpehastighed og lavere flow end normalt for den hastighed – mulig modstand eller begrænsning i vandkredsen.';
    } elseif ($gp1Nu >= 70) {
        $nuNiveau = 'ok'; $nuTekst = 'Pumpen arbejder hårdt, men flowet er normalt for den hastighed – ikke tegn på en blokering. GP1 regulerer selv efter behovet.';
    } else {
        $nuNiveau = 'ok'; $nuTekst = 'Normal varmedrift.';
    }
    $ikon = ['ok' => '✓', 'gul' => '⚠', 'roed' => '!', 'ukendt' => 'i'];
    // Brugerens egne tal til sammenligning, når en anden husstand vises
    $vkMin = [];
    if (sammenlign_egen()) {
        $vkMin = med_nummer(Nummer::egen(), function () use ($f) {
            $p = egne_points();
            $v = heating_circuit_ids($p);
            $num = fn(?int $id) => $id !== null && isset($p[$id]) && $p[$id]['value'] !== null ? (float)$p[$id]['value'] : null;
            $vl = fn(?int $id) => $id !== null && isset($p[$id]) ? point_display($p[$id]) : '–';
            $ff = $v['flow'] !== null && isset($p[$v['flow']]) && $p[$v['flow']]['unit'] === 'l/h' ? 1 / 60 : 1.0;
            $fl = $num($v['flow']) !== null ? $num($v['flow']) * $ff : null;
            $d = $num($v['bt12']) !== null && $num($v['bt3']) !== null ? $num($v['bt12']) - $num($v['bt3']) : null;
            $d23 = $num($v['bt2']) !== null && $num($v['bt3']) !== null ? $num($v['bt2']) - $num($v['bt3']) : null;
            $d122 = $num($v['bt12']) !== null && $num($v['bt2']) !== null ? $num($v['bt2']) - $num($v['bt12']) : null;
            return ['modtryk' => $vl($v['modtryk']), 'bt2' => $vl($v['bt2']), 'd23' => $f($d23, 1, '°C'), 'd122' => ($d122 !== null && $d122 > 0 ? '+' : '') . $f($d122, 1, '°C'),'gp1' => $vl($v['gp1']), 'flow' => $f($fl, 1, 'l/min'), 'bt12' => $vl($v['bt12']), 'beregnet' => $vl($v['beregnet']), 'kurve' => $vl($v['kurve']) . ' / ' . $vl($v['offset']), 'fremlob' => $vl($v['min_fremlob']) . ' / ' . $vl($v['max_fremlob']), 'bt3' => $vl($v['bt3']),
                'diff' => $f($d, 1, '°C'), 'kw' => $f(kreds_effekt($fl, $d), 1, 'kW'), 'dm' => $vl($v['dm']), 'hz' => $vl($v['hz'])];
        });
    }
    $vm = fn(string $k) => min_linje($vkMin[$k] ?? null);
    $vkKurve = varmekurve_faktisk($points);
    $vkKurveMin = sammenlign_egen() ? med_nummer(Nummer::egen(), fn() => varmekurve_faktisk(egne_points())) : [];
    $vkJson = ['dage' => $vkDage, 'ref' => $ref, 'kurve' => $vkKurve, 'kurve_min' => $vkKurveMin ?: null,
        'navn' => viser_anden() ? (husstand_beskrivelser()[nummer()] ?? 'Husstand nr. ' . nummer()) : 'Beregnet fremløb', 'navn_min' => min_etiket()];
?>
  <div class="ranges" role="group" aria-label="Periode">
    <?php foreach (['24h' => '24 timer', '7d' => '7 dage', '30d' => '30 dage', '1y' => '1 år'] as $k => $label): ?>
      <button type="button" data-vrange="<?= $k ?>" class="<?= $k === '24h' ? 'on' : '' ?>"><?= $label ?></button>
    <?php endforeach; ?>
  </div>
  <section class="card" id="varmekreds"<?php foreach (['gp1', 'bt2', 'bt12', 'bt3', 'beregnet', 'flow', 'hz', 'dm', 'prio', 'modtryk'] as $k): ?> data-<?= $k ?>="<?= (int)$vk[$k] ?>"<?php endforeach; ?> data-modtryk-enhed="<?= h($vk['modtryk'] !== null ? (string)($points[$vk['modtryk']]['unit'] ?? '') : '') ?>" data-prio-varme="<?= h((string)$vk['prio_varme']) ?>" data-flow-faktor="<?= h((string)$flowFaktor) ?>">
    <h2>Varmekreds</h2>
    <p class="hint">Cirkulationspumpen GP1 regulerer selv sin hastighed efter anlæggets behov, så en høj hastighed (fx 80 %) er ikke i sig selv en fejl.
      Det vigtige er, hvor meget vand den får rundt (flowet) ved en given hastighed. Tallene vurderes kun, mens kompressoren kører på varme.</p>

    <div class="vk-status vk-<?= $nuNiveau ?>"><span class="vk-ikon"><?= $ikon[$nuNiveau] ?></span><div><strong>Lige nu</strong><br><?= h($nuTekst) ?></div></div>
    <div class="vk-status vk-<?= $vurd['niveau'] ?>"><span class="vk-ikon"><?= $ikon[$vurd['niveau']] ?></span><div><strong>Udvikling over dage</strong><br><?= h($vurd['tekst']) ?></div></div>

    <div class="tiles">
      <div class="tile" title="<?= h($nm($vk['gp1'])) ?>"><div class="label">GP1 hastighed</div><div class="value"><?= h($val($vk['gp1'])) ?></div><div class="sub">reguleres automatisk</div><?= $vm('gp1') ?></div>
      <div class="tile" title="<?= h($nm($vk['flow'])) ?>"><div class="label">Flow (BF1)</div><div class="value"><?= h($f($flowNu, 1, 'l/min')) ?></div><div class="sub"><?= $prNu !== null ? h($f($prNu, 1)) . ' l/min pr. 10 % GP1' . ($ref !== null ? ' · normalt ' . h($f($ref, 1)) : '') : '&nbsp;' ?></div><?= $vm('flow') ?></div>
      <?php if ($vk['modtryk'] !== null || ($vkMin['modtryk'] ?? '–') !== '–'): ?>
      <div class="tile" title="<?= h($nm($vk['modtryk'])) ?>"><div class="label">Modtryk GP1</div><div class="value"><?= h($val($vk['modtryk'])) ?></div><div class="sub">pumpens målte modstand i kredsen</div><?= $vm('modtryk') ?></div>
      <?php endif; ?>
      <div class="tile" title="<?= h($nm($vk['beregnet'])) ?>"><div class="label">Beregnet fremløb</div><div class="value"><?= h($val($vk['beregnet'])) ?></div><div class="sub"><?php
        $bRef = $vk['bt2'] ?? $vk['bt12'];   // pumpen styrer fremløbet (BT2) efter den beregnede værdi
        $bAfv = $num($vk['beregnet']) !== null && $num($bRef) !== null ? $num($bRef) - $num($vk['beregnet']) : null;
        echo $bAfv === null ? 'ønsket efter varmekurven' : ($vk['bt2'] !== null ? 'BT2' : 'BT12') . ' ligger ' . h($f(abs($bAfv), 1, '°C')) . ($bAfv >= 0 ? ' over' : ' under'); ?></div><?= $vm('beregnet') ?></div>
      <div class="tile" title="<?= h($nm($vk['bt2'])) ?>"><div class="label">Fremløb (BT2)</div><div class="value"><?= h($val($vk['bt2'])) ?></div><div class="sub">fælles fremløb før skifteventilen</div><?= $vm('bt2') ?></div>
      <div class="tile" title="<?= h($nm($vk['bt12'])) ?>"><div class="label">Kondensator fremløb (BT12)</div><div class="value"><?= h($val($vk['bt12'])) ?></div><div class="sub">lige efter kondensatoren</div><?= $vm('bt12') ?></div>
      <div class="tile" title="<?= h($nm($vk['bt3'])) ?>"><div class="label">Retur (BT3)</div><div class="value"><?= h($val($vk['bt3'])) ?></div><div class="sub">fælles retur (hus + varmtvand)</div><?= $vm('bt3') ?></div>
      <div class="tile"><div class="label">BT2 − BT3</div><div class="value"><?= h($f($d23, 1, '°C')) ?></div><div class="sub"><?= $varmeNu ? 'forskel fremløb/retur' : 'varmtvand nu – måler beholderen, ikke huset' ?></div><?= $vm('d23') ?></div>
      <div class="tile"><div class="label">BT2 − BT12</div><div class="value"><?= h(($d122 !== null && $d122 > 0 ? '+' : '') . $f($d122, 1, '°C')) ?></div><div class="sub"><?= $d122 === null ? '&nbsp;' : ($d122 > 0.5 ? 'stigning over tilskuddet – elpatronen varmer?' : ($d122 < -1.5 ? 'BT2 koldere end BT12 – varmetab/opblanding' : 'normalt lille forskel')) ?></div><?= $vm('d122') ?></div>
      <div class="tile"><div class="label">Varmeeffekt (beregnet)</div><div class="value"><?= h($f($kwNu, 1, 'kW')) ?></div><div class="sub"><?= $varmeNu ? 'flow × temperaturforskel' : 'varmtvand nu – går til beholderen' ?></div><?= $vm('kw') ?></div>
      <div class="tile" title="<?= h($nm($vk['dm'])) ?>"><div class="label">Gradminutter</div><div class="value"><?= h($val($vk['dm'])) ?></div><div class="sub">negativ = varmeunderskud</div><?= $vm('dm') ?></div>
      <div class="tile" title="<?= h($nm($vk['hz'])) ?>"><div class="label">Kompressor</div><div class="value"><?= h($val($vk['hz'])) ?></div><div class="sub"><?= $vk['prio'] !== null ? 'drift: ' . h(mb_strtolower($val($vk['prio']))) : '&nbsp;' ?></div><?= $vm('hz') ?></div>
      <?php if ($vk['kurve'] !== null || $vk['offset'] !== null || (($vkMin['kurve'] ?? '– / –') !== '– / –')): ?>
      <div class="tile" title="<?= h($nm($vk['kurve'])) ?> · <?= h($nm($vk['offset'])) ?>"><div class="label">Varmekurve / forskydning</div><div class="value"><?= h($val($vk['kurve'])) ?> / <?= h($val($vk['offset'])) ?></div><div class="sub">Kurve: <?= h($nm($vk['kurve'])) ?><br>Forskydning: <?= h($nm($vk['offset'])) ?><?= offentlig() ? '' : '<br><a href="?side=indstillinger">Vælg selv id</a>' ?></div><?= $vm('kurve') ?></div>
      <?php endif; ?>
      <?php if ($vk['min_fremlob'] !== null || $vk['max_fremlob'] !== null || (($vkMin['fremlob'] ?? '– / –') !== '– / –')): ?>
      <div class="tile"><div class="label">Min. / maks. fremløb</div><div class="value"><?= h($val($vk['min_fremlob'])) ?> / <?= h($val($vk['max_fremlob'])) ?></div><div class="sub">Min.: <?= h($nm($vk['min_fremlob'])) ?><br>Maks.: <?= h($nm($vk['max_fremlob'])) ?></div><?= $vm('fremlob') ?></div>
      <?php endif; ?>
    </div>

    <h3>Pumpehastighed, flow og modtryk</h3>
    <p class="hint">Høj GP1 med lavt flow tyder på modstand i kredsen. Høj GP1 med stabilt højt flow betyder blot, at pumpen arbejder hårdt.
      Graferne og dagstabellen bruger kun perioder med ren varmedrift: under varmtvand (skraverede felter) samt 3 minutter før og 10 minutter efter er kurverne afbrudt. Ved 30 dage og 1 år er det timegennemsnit, og kun timer helt uden varmtvand tæller med.</p>
    <div class="chart"><canvas id="vk-gp1"></canvas></div>

    <div class="row" style="margin-top:18px">
      <h3 style="margin:0">Fremløb og retur</h3>
      <span class="ranges" role="group" aria-label="Visning" style="margin:0">
        <button type="button" data-vview="diff" class="on">BT2 − BT3 og BT2 − BT12</button>
        <button type="button" data-vview="temps">Temperaturer</button>
      </span>
    </div>
    <p class="hint">Stor temperaturforskel: lavt flow i forhold til varmeeffekten. Meget lille forskel: højt flow eller lav varmeeffekt.
      En lille forskel er ikke i sig selv tegn på et tilstoppet filter – et tilstoppet filter giver typisk lavere flow og dermed <em>større</em> forskel.</p>
    <div class="chart"><canvas id="vk-temp"></canvas></div>

    <h3 style="margin-top:18px">Faktisk varmekurve – seneste 30 dage</h3>
    <p class="hint">Beregnet fremløb mod udetemperaturen (BT1), time for time. Det er den kurve, pumpen faktisk styrer efter – varmekurve og
      forskydning<?= $vk['offset'] !== null ? ' (nu ' . h($val($vk['offset'])) . ')' : '' ?> lagt sammen. Den fuldt optrukne linje er medianen pr. grad.
      Vandrette stykker i top og bund er typisk maks. og min. fremløb. En ændring af kurven eller forskydningen ses som et nyt sæt punkter.</p>
    <?php if (!$vkKurve || !$vkKurve['punkter']): ?>
      <p class="hint"><?= $vk['beregnet'] === null ? 'Parameteren "Beregnet fremløb" findes ikke for pumpen.' : 'Der er endnu ingen timedata.' ?></p>
    <?php else: ?>
      <div class="chart"><canvas id="vk-kurve"></canvas></div>
      <p class="hint">Beregnet fremløb i perioden: <?= h($f($vkKurve['min'], 1, '°C')) ?> ved <?= h($f((float)$vkKurve['ude_max'], 0, '°C')) ?> ude
        til <?= h($f($vkKurve['max'], 1, '°C')) ?> ved <?= h($f((float)$vkKurve['ude_min'], 0, '°C')) ?> ude (median pr. grad).</p>
    <?php endif; ?>

    <h3 style="margin-top:18px">Gradminutter og kompressor</h3>
    <p class="hint">Falder gradminutterne (bliver mere negative), selvom kompressoren arbejder, vokser varmeunderskuddet – anlægget leverer ikke nok varme til huset.</p>
    <div class="chart"><canvas id="vk-dm"></canvas></div>

    <h3 style="margin-top:18px">Udvikling dag for dag</h3>
    <p class="hint">Gennemsnit kun mens kompressoren kører på varme. Falder flowet pr. pumpehastighed over flere dage, kan kredsen være ved at stoppe til.</p>
    <?php if (!$vkDage): ?>
      <p class="hint">Ingen dage med varmedrift endnu.</p>
    <?php else: ?>
    <div class="chart"><canvas id="vk-dage"></canvas></div>
    <div class="table-wrap"><table class="vk-tabel">
      <thead><tr><th>Dato</th><th>Målinger</th><th>GP1</th><th>Flow</th><th>Flow pr. 10 % GP1</th><th>BT12 − BT3</th><th>Effekt</th><th>Kompressor</th></tr></thead>
      <tbody>
      <?php foreach (array_reverse(array_slice($vkDage, -14)) as $d): ?>
        <tr<?= $d['n'] < 6 ? ' class="faa"' : '' ?>><td><?= h(date('d-m-Y', strtotime($d['dato']))) ?></td><td><?= (int)$d['n'] ?></td>
          <td><?= h($f($d['gp1'], 0, '%')) ?></td><td><?= h($f($d['flow'], 1, 'l/min')) ?></td><td><?= h($f($d['flow_pr_gp1'], 2)) ?></td>
          <td><?= h($f($d['dt'], 1, '°C')) ?></td><td><?= h($f($d['kw'], 1, 'kW')) ?></td><td><?= h($f($d['hz'], 0, 'Hz')) ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
    <script type="application/json" id="vk-data"><?= json_encode($vkJson, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>

    <h3 style="margin-top:18px">Sådan læses tallene</h3>
    <div class="table-wrap"><table class="vk-tabel">
      <thead><tr><th>Observation</th><th>Mulig forklaring</th></tr></thead>
      <tbody>
        <tr><td>BT2 − BT3 (fremløb − retur)</td><td>Den rigtige ΔT over varmesystemet. Typisk 5–8 °C ved radiatorer og 3–5 °C ved gulvvarme; stor ΔT tyder på for lidt flow, lille ΔT på for meget flow eller lavt varmebehov</td></tr>
        <tr><td>BT2 − BT12</td><td>Temperaturstigningen hen over tilskuddet. Normalt tæt på 0 (følerne kan afvige et par tiendedele). Tydeligt positiv: tilskud (elpatron) varmer vandet. Tydeligt negativ: varmetab eller opblanding mellem følerne</td></tr>
        <tr><td>Modtryk GP1 stiger over tid</td><td>Pumpen møder mere modstand ved samme hastighed – fx tilstoppet snavsfilter, luft i kredsen eller flere lukkede gulvvarmekredse/termostater</td></tr>
        <tr><td>Høj GP1 + lavt flow</td><td>Modstand eller begrænsning i vandkredsen (snavsfilter, luft, lukkede ventiler)</td></tr>
        <tr><td>Høj GP1 + stabilt højt flow</td><td>Pumpen arbejder hårdt, men der er ikke nødvendigvis en blokering</td></tr>
        <tr><td>Stor temperaturforskel</td><td>Lav gennemstrømning i forhold til varmeeffekten</td></tr>
        <tr><td>Meget lille temperaturforskel</td><td>Høj gennemstrømning eller lav varmeeffekt</td></tr>
        <tr><td>Flow falder over flere dage</td><td>Mulig tilstopning eller ændring i hydraulikken (fx lukkede gulvvarmekredse)</td></tr>
        <tr><td>BT12 ligger tydeligt under beregnet fremløb i længere tid</td><td>Pumpen kan ikke nå det fremløb, varmekurven beder om (fx stor varmeafgivelse, lavt flow eller begrænset kompressoreffekt)</td></tr>
        <tr><td>Beregnet fremløb højere end nødvendigt</td><td>Varmekurven/forskydningen er sat højt – sænkes den, stiger COP typisk</td></tr>
        <tr><td>Gradminutter falder trods kompressordrift</td><td>Varmeunderskuddet vokser – anlægget leverer ikke nok varme</td></tr>
      </tbody>
    </table></div>
    <p class="hint">GP1: <?= h($nm($vk['gp1'])) ?> · Flow: <?= h($nm($vk['flow'])) ?> · BT12: <?= h($nm($vk['bt12'])) ?> · BT3: <?= h($nm($vk['bt3'])) ?> · Beregnet fremløb: <?= h($nm($vk['beregnet'])) ?> · Varmekurve: <?= h($nm($vk['kurve'])) ?> · Forskydning: <?= h($nm($vk['offset'])) ?>
      · Gradminutter: <?= h($nm($vk['dm'])) ?> · Kompressor: <?= h($nm($vk['hz'])) ?> · Drift: <?= h($nm($vk['prio'])) ?>.
      <?php if (!offentlig()): ?>Vælg selv under <a href="?side=indstillinger">Indstillinger</a>.<?php endif; ?></p>
  </section>

<?php elseif ($side === 'gulvvarme' && !Gulvvarme::maaSes()): ?>
  <section class="card gulvvarme">
    <h2>Gulvvarme</h2>
    <p>Gulvvarme er privat og vises kun for husstanden selv.<?php if (viser_anden() && Nummer::egen() !== null): ?>
      <a href="?side=gulvvarme&amp;hus=<?= (int)Nummer::egen() ?>"><?= delt() ? 'Vis gulvvarmen for ' . h(husstand_beskrivelser()[(int)Nummer::egen()] ?? 'husstanden, der har delt linket') : 'Vis min egen gulvvarme' ?></a><?php endif; ?></p>
  </section>
<?php elseif ($side === 'gulvvarme'):
    $perioder = ['dag' => ['Døgn', 86400, 600], 'uge' => ['Uge', 7 * 86400, 3600], 'maaned' => ['Måned', 30 * 86400, 3 * 3600]];
    $periode = isset($perioder[$_GET['periode'] ?? '']) ? $_GET['periode'] : 'dag';
    [$pNavn, $pLaengde, $pSpand] = $perioder[$periode];
    $gOk = Gulvvarme::tabelFindes();
    $rum = $gOk ? Gulvvarme::seneste() : [];
    $serie = $gOk ? Gulvvarme::serie(time() - $pLaengde, time() + 60, $pSpand) : [];
    $f = fn($v, int $d = 1) => $v === null ? '–' : number_format((float)$v, $d, ',', '.');
    $gData = ['spand' => $pSpand, 'rum' => array_map(fn($r) => [
        'id' => $r['termostat'], 'navn' => $r['navn'],
        'punkter' => $serie[$r['termostat']]['punkter'] ?? [],
        'sp' => $serie[$r['termostat']]['sp'] ?? [],
        'varme_pct' => $serie[$r['termostat']]['varme_pct'] ?? null,
        'afv' => $r['rum'] !== null && $r['setpunkt'] !== null ? round((float)$r['rum'] - (float)$r['setpunkt'], 1) : null,
    ], $rum)];
?>
  <section class="card gulvvarme">
    <h2>Gulvvarme</h2>
    <?php if (!$gOk): ?>
      <p class="hint">Tabellen til gulvvarme findes ikke endnu. Tilføj <code>'Gulvvarme' => 'tabelnavn'</code> under 'tables' i config.php.</p>
    <?php elseif (!$rum): ?>
      <p class="hint">Der er ikke modtaget målinger endnu<?= offentlig() ? '' : ' – opret en nøgle under <a href="?side=indstillinger#gulvvarme">Indstillinger</a> og sæt den ind i scriptet på Raspberry Pi\'en' ?>.</p>
    <?php else:
        $sidst = max(array_map(fn($r) => (int)$r['ts'], $rum));
        $udg = Gulvvarme::udgange();
        $gGul = abs((float)str_replace(',', '.', (string)(opt('gulv_gul') ?? ''))) ?: 1.0;
        $gRoed = abs((float)str_replace(',', '.', (string)(opt('gulv_roed') ?? ''))) ?: 2.0;
        $ikonGul = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2.5 1.5 21h21z" fill="#e0b000" stroke="#a07c00" stroke-width="1" stroke-linejoin="round"/><path d="M12 9v5.5" stroke="#1d1d1d" stroke-width="2.2" stroke-linecap="round"/><circle cx="12" cy="17.6" r="1.3" fill="#1d1d1d"/></svg>';
        $ikonRoed = '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="10.5" fill="#d64545"/><path d="M12 6.5v7" stroke="#fff" stroke-width="2.6" stroke-linecap="round"/><circle cx="12" cy="17.3" r="1.5" fill="#fff"/></svg>'; ?>
      <p class="sub<?= time() - $sidst > 1800 ? ' warn' : '' ?>">Seneste måling <?= h(date('d-m-Y H:i', $sidst)) ?><?= time() - $sidst > 1800 ? ' · data er mere end 30 min gamle' : '' ?></p>
      <div class="tiles">
        <?php foreach ($rum as $i => $r): ?>
          <div class="tile toggle gulv-tile<?= $r['varme'] ? ' varme' : '' ?>" data-rum="<?= h($r['termostat']) ?>" role="button" tabindex="0" aria-pressed="true" title="Tryk for at vise/skjule kurven">
            <?php $afv = $r['rum'] !== null && $r['setpunkt'] !== null ? (float)$r['rum'] - (float)$r['setpunkt'] : null;
                  $niv = $afv === null ? '' : (abs($afv) >= $gRoed ? 'roed' : (abs($afv) >= $gGul ? 'gul' : ''));
                  if ($niv): $tekst = ($afv > 0 ? 'For varmt: ' : 'For koldt: ') . ($afv > 0 ? '+' : '') . $f($afv) . ' °C fra setpunktet'; ?>
              <span class="afv-ikon afv-<?= $niv ?>" role="img" aria-label="<?= h($tekst) ?>" title="<?= h($tekst) ?>"><?= $niv === 'roed' ? $ikonRoed : $ikonGul ?></span>
            <?php endif; ?>
            <div class="label"><?= h(preg_replace('/\s+udgang\s+\d+$/iu', '', $r['navn'])) ?></div>
            <div class="value"><?= $f($r['rum']) ?> °C</div>
            <div class="sub">Setpunkt <?= $f($r['setpunkt']) ?> °C<?= $r['rum'] !== null && $r['setpunkt'] !== null ? ' (' . ((float)$r['rum'] - (float)$r['setpunkt'] >= 0 ? '+' : '') . $f((float)$r['rum'] - (float)$r['setpunkt']) . ')' : '' ?><?= $r['fugt'] !== null ? ' · ' . $f($r['fugt'], 0) . ' %' : '' ?><?= $r['gulv'] !== null ? ' · gulv ' . $f($r['gulv']) . ' °C' : '' ?></div>
            <div class="sub"><?= $r['varme'] ? '<span class="varme-til">● Varme til</span>' : 'Varme fra' ?><?php
              $fr = Gulvvarme::fordelerFor((string)$r['navn'], $udg); if ($fr): ?> · fordelerrør <?= h(implode(', ', $fr)) ?><?php endif; ?></div>
          </div>
        <?php endforeach; ?>
      </div>
      <div class="ranges">
        <?php foreach ($perioder as $k => [$navn]): ?>
          <a class="btn-range<?= $k === $periode ? ' on' : '' ?>" href="?side=gulvvarme&amp;periode=<?= h($k) ?>"><?= h($navn) ?></a>
        <?php endforeach; ?>
      </div>
      <p class="hint afv-forklaring"><span class="afv-ikon afv-gul"><?= $ikonGul ?></span> afviger mindst <?= $f($gGul) ?> °C fra setpunktet ·
        <span class="afv-ikon afv-roed"><?= $ikonRoed ?></span> mindst <?= $f($gRoed) ?> °C<?= offentlig() ? '' : ' · grænserne kan ændres under <a href="?side=indstillinger">Indstillinger</a>' ?>.</p>
      <div class="ranges gulv-vis">
        <button type="button" data-gvis="temp" class="on">Temperatur</button>
        <button type="button" data-gvis="diff">Afvigelse fra setpunkt (PV − SP)</button>
      </div>
      <h3 id="gulv-titel">Rumtemperatur</h3>
      <div class="chart"><canvas id="gulv-temp"></canvas></div>
      <h3>Andel af tiden med varme til – seneste <?= h(mb_strtolower($pNavn)) ?></h3>
      <div class="chart"><canvas id="gulv-varme"></canvas></div>
      <h3>Afvigelse fra setpunkt lige nu (PV − SP)</h3>
      <div class="chart"><canvas id="gulv-afv"></canvas></div>
      <?php $gData['gul'] = $gGul; $gData['roed'] = $gRoed; ?>
      <script type="application/json" id="gulv-data"><?= json_encode($gData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
    <?php endif; ?>
  </section>
  <?php if ($gOk && Gulvvarme::maaSes()):
      $udg = Gulvvarme::udgange();
      $kanRette = !offentlig() && !viser_anden(); ?>
  <section class="card" id="fordeler">
    <h2>Udgange og fordelerrør</h2>
    <p class="hint">Hvilken udgang på Uponor-styringen der styrer hvilket rør på gulvvarmefordeleren, fx udgang <em>1a</em> → fordelerrør <em>5</em>.
      Udgange, der passer til en termostat (fx "udgang 1" → 1, 1a, 1b), vises også på flisen ovenfor.</p>
    <?php if ($kanRette): ?>
    <form method="post" action="?side=gulvvarme#fordeler">
      <div class="table-wrap"><table class="vk-tabel fordeler-tabel">
        <thead><tr><th>Udgang</th><th>Fordelerrør</th><th>Rum / bemærkning</th></tr></thead>
        <tbody>
        <?php foreach (array_merge($udg, array_fill(0, max(3, 8 - count($udg)), ['udgang' => '', 'fordeler' => '', 'note' => ''])) as $r): ?>
          <tr>
            <td><input type="text" name="udgang[]" value="<?= h($r['udgang']) ?>" maxlength="40" placeholder="fx 1a" aria-label="Udgang"></td>
            <td><input type="text" name="fordeler[]" value="<?= h($r['fordeler']) ?>" maxlength="40" placeholder="fx 5" aria-label="Fordelerrør"></td>
            <td><input type="text" name="note[]" value="<?= h($r['note']) ?>" maxlength="40" placeholder="fx Stue" aria-label="Rum eller bemærkning"></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <p><button type="submit">Gem</button> <span class="hint">Tomme rækker fjernes. Gem for at få flere tomme rækker.</span></p>
    </form>
    <?php elseif ($udg): ?>
      <div class="table-wrap"><table class="vk-tabel fordeler-tabel">
        <thead><tr><th>Udgang</th><th>Fordelerrør</th><th>Rum / bemærkning</th></tr></thead>
        <tbody><?php foreach ($udg as $r): ?><tr><td><?= h($r['udgang']) ?></td><td><?= h($r['fordeler']) ?></td><td><?= h($r['note']) ?></td></tr><?php endforeach; ?></tbody>
      </table></div>
    <?php else: ?>
      <p class="hint">Ingen udgange registreret.</p>
    <?php endif; ?>
  </section>
  <?php endif; ?>

<?php elseif ($side === 'effektivitet'):
    $iDag = date('Y-m-d');
    $dato = (string)($_GET['dato'] ?? '');
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $dato, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || $dato > $iDag) {
        $dato = $iDag;
    }
    $t0 = strtotime($dato . ' 00:00');
    $eff = effektivitet_dag($points, $t0);
    $effMin = sammenlign_egen() ? med_nummer(Nummer::egen(), fn() => effektivitet_dag(egne_points(), $t0)) : null;
    $f = fn(?float $v, int $d = 1) => $v === null ? '–' : number_format($v, $d, ',', '.');
    $mm = fn(?string $v) => min_linje($effMin === null ? null : $v);
    $forrige = date('Y-m-d', strtotime('-1 day', $t0));
    $naeste = date('Y-m-d', strtotime('+1 day', $t0));
    $sen = $eff['seneste'];
    $senMin = $effMin['seneste'] ?? null;
    $effData = ['timer' => $eff['timer'], 'min' => $effMin ? $effMin['timer'] : null, 'navn_min' => min_etiket()];
?>
  <section class="card effektivitet">
    <h2>Energieffektivitet</h2>
    <form class="hist-nav" method="get">
      <input type="hidden" name="side" value="effektivitet">
      <a class="btn" href="?side=effektivitet&amp;dato=<?= h($forrige) ?>" aria-label="Forrige dag">‹</a>
      <input type="date" name="dato" value="<?= h($dato) ?>" max="<?= h($iDag) ?>" onchange="this.form.submit()">
      <?php if ($naeste <= $iDag): ?><a class="btn" href="?side=effektivitet&amp;dato=<?= h($naeste) ?>" aria-label="Næste dag">›</a><?php endif; ?>
      <?php if ($dato !== $iDag): ?><a class="btn" href="?side=effektivitet">I dag</a><?php endif; ?>
      <noscript><button type="submit">Vis</button></noscript>
    </form>
    <p class="hint">COP = afgivet varme (varme + varmtvand) ÷ elforbrug. <strong>COP for timen</strong> svinger meget – fx ved afrimning og varmtvand.
      <strong>COP for dagen</strong> er al varme ÷ al el fra midnat og frem til timen, så den viser, hvordan dagens samlede effektivitet udvikler sig.
      Timer med under 0,05 kWh el får ingen COP.
      <?php if ($eff['har_dele']): ?><strong>COP varme</strong> og <strong>COP varmtvand</strong> er dagens COP for hver del for sig, ud fra pumpens egen opdeling af energien.<?php endif; ?></p>
    <div class="tiles">
      <?php $tg = fn(string $k, string $c) => ' toggle" data-serie="' . $k . '" style="--c:' . $c . '" role="button" tabindex="0" aria-pressed="false" title="Tryk for at vise/skjule kurven'; ?>
      <div class="tile<?= $tg('cop_dag', '#1ea672') ?>"><div class="label">COP for dagen<?= $dato === $iDag ? ' (siden midnat)' : '' ?></div><div class="value"><?= $f($eff['cop'], 2) ?></div><?= $mm($effMin ? $f($effMin['cop'], 2) : null) ?></div>
      <div class="tile<?= $tg('cop', '#a05fd1') ?>"><div class="label">COP seneste hele time</div><div class="value"><?= $f($sen['cop'] ?? null, 2) ?></div>
        <div class="sub"><?= $sen ? h(date('H', $sen['t']) . '–' . date('H', $sen['t'] + 3600)) : '&nbsp;' ?></div><?= $mm($effMin ? $f($senMin['cop'] ?? null, 2) : null) ?></div>
      <div class="tile<?= $tg('el', '#2a78d6') ?>"><div class="label">Elforbrug</div><div class="value"><?= $f($eff['el'], 2) ?> kWh</div><?= $mm($effMin ? $f($effMin['el'], 2) . ' kWh' : null) ?></div>
      <div class="tile<?= $tg('varme', '#e8743b') ?>"><div class="label">Afgivet varme</div><div class="value"><?= $f($eff['varme'], 2) ?> kWh</div><?= $mm($effMin ? $f($effMin['varme'], 2) . ' kWh' : null) ?></div>
      <?php $udeV = array_filter(array_column($eff['timer'], 'ude'), fn($v) => $v !== null);
            $udeM = $effMin ? array_filter(array_column($effMin['timer'], 'ude'), fn($v) => $v !== null) : []; ?>
      <div class="tile<?= $tg('ude', '#7a7f87') ?>"><div class="label">Udetemperatur (gns.)</div><div class="value"><?= $udeV ? $f(array_sum($udeV) / count($udeV)) . ' °C' : '–' ?></div><?= $mm($effMin ? ($udeM ? $f(array_sum($udeM) / count($udeM)) . ' °C' : '–') : null) ?></div>
      <?php if ($eff['har_dele']):
          foreach (['varme' => ['COP varme (gulv) for dagen', '#d64545', 'til varme'], 'vv' => ['COP varmtvand for dagen', '#2a9fb0', 'til varmtvand']] as $dk => [$dl, $dc, $dt]):
            $dd = $eff['dele'][$dk]; $dm = $effMin['dele'][$dk] ?? null; ?>
      <div class="tile<?= $tg('cop_' . $dk, $dc) ?>"><div class="label"><?= h($dl) ?></div><div class="value"><?= $f($dd['cop'], 2) ?></div>
        <div class="sub"><?= $f($dd['prod'], 1) ?> kWh varme ÷ <?= $f($dd['el'], 1) ?> kWh el <?= h($dt) ?></div><?= $mm($effMin ? $f($dm['cop'] ?? null, 2) : null) ?></div>
      <?php endforeach; endif; ?>
      <div class="tile"><div class="label">Timer: bedste / dårligste COP</div><div class="value"><?= $f($eff['bedste'], 1) ?> / <?= $f($eff['daarligste'], 1) ?></div><?= $mm($effMin ? $f($effMin['bedste'], 1) . ' / ' . $f($effMin['daarligste'], 1) : null) ?></div>
    </div>
    <?php if (!array_filter(array_column($eff['timer'], 'el'), fn($v) => $v !== null)): ?>
      <p class="hint">Der er ingen energidata for dagen.</p>
    <?php else: ?>
      <h3>COP og elforbrug time for time</h3>
      <p class="hint">Tryk på fliserne ovenfor for at vise eller skjule kurverne – flere kan vises på én gang.</p>
      <div class="chart chart-hoej"><canvas id="eff-chart"></canvas></div>
      <div class="table-wrap"><table class="vk-tabel eff-tabel">
        <thead><tr><th>Time</th><th>El</th><th>Varme</th><th>COP timen</th><th>COP dagen</th><?php if ($eff['har_dele']): ?><th>COP varme dagen</th><th>COP varmtvand dagen</th><?php endif; ?><th>Ude</th></tr></thead>
        <tbody>
        <?php foreach (array_reverse($eff['timer']) as $r): ?>
          <tr><td><?= h(date('H', $r['t']) . '–' . date('H', $r['t'] + 3600)) ?></td>
            <td><?= $f($r['el'], 2) ?> kWh</td><td><?= $f($r['varme'], 2) ?> kWh</td>
            <td><?= $f($r['cop'], 2) ?></td><td><strong><?= $f($r['cop_dag'], 2) ?></strong></td><?php if ($eff['har_dele']): ?><td><?= $f($r['varme_cop_dag'], 2) ?></td><td><?= $f($r['vv_cop_dag'], 2) ?></td><?php endif; ?><td><?= $r['ude'] === null ? '–' : $f($r['ude']) . ' °C' ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <script type="application/json" id="eff-data"><?= json_encode($effData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
    <?php endif; ?>
  </section>
<?php elseif ($side === 'energilog'):
    $iDag = date('Y-m-d');
    $dato = (string)($_GET['dato'] ?? '');
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $dato, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || $dato > $iDag) {
        $dato = $iDag;
    }
    $elDag = $dato === $iDag ? null : strtotime($dato . ' 00:00');
    $el = energilog($points, $elDag);
    $f = fn(?float $v, int $d = 1) => $v === null ? '–' : number_format($v, $d, ',', '.');
    $fk = fn(?float $v) => $v === null ? '–' : number_format($v, $v >= 100 ? 0 : 1, ',', '.') . ' kWh';
    $names = fn(array $ids) => implode(' + ', array_map(fn($i) => $points[$i]['name'] . " ($i)", $ids));
    // Sammenligning med en anden husstand eller gennemsnittet af alle andre
    // Også i delt visning: modtageren kan se de andre husstande, så sammenligningen er med
    $andre = array_values(array_filter(husstande(), fn($n) => $n !== nummer()));
    // Beskrivelsen fra admin (BrugerAdgang) – nummeret kun, hvis der ingen beskrivelse er
    $beskr = husstand_beskrivelser();
    foreach (($GLOBALS['vp_bruger']['numre'] ?? []) as $bn) {
        if (!isset($beskr[(int)$bn['nummer']]) && trim((string)$bn['beskrivelse']) !== '') {
            $beskr[(int)$bn['nummer']] = trim((string)$bn['beskrivelse']);
        }
    }
    $husNavn = fn(int $n) => $beskr[$n] ?? 'Husstand nr. ' . $n;
    $sValg = (string)($_GET['sammen'] ?? '');
    if (!($sValg === 'gns' && $andre) && !(ctype_digit($sValg) && in_array((int)$sValg, $andre, true))) {
        $sValg = '';
    }
    $sam = $sValg !== '' ? energilog_sammenlign($sValg, nummer(), $elDag) : [];
    // Links bevarer både dato og sammenligning
    $elUrl = fn(string $d, string $s) => '?side=energilog' . ($d !== $iDag ? '&dato=' . $d : '') . ($s !== '' ? '&sammen=' . $s : '');
    $forrige = date('Y-m-d', strtotime('-1 day', strtotime($dato)));
    $naeste = date('Y-m-d', strtotime('+1 day', strtotime($dato)));
    $dTxt = date('j/n', strtotime($dato));
    $samNavn = $sValg === 'gns' ? 'gns. af andre husstande' : ($sValg !== '' ? $husNavn((int)$sValg) : '');
    $ikonGulT = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2.5 1.5 21h21z" fill="#e0b000" stroke="#a07c00" stroke-width="1" stroke-linejoin="round"/><path d="M12 9v5.5" stroke="#1d1d1d" stroke-width="2.2" stroke-linecap="round"/><circle cx="12" cy="17.6" r="1.3" fill="#1d1d1d"/></svg>';
    $pct = function (?float $egen, ?float $anden): string {
        if ($egen === null || $anden === null || $anden < 0.05) {
            return '';
        }
        $d = ($egen - $anden) / $anden * 100;
        return ' <span class="' . ($d > 0 ? 'op' : 'ned') . '">(' . ($d > 0 ? '+' : '') . number_format($d, 0, ',', '.') . ' %)</span>';
    };
?>
  <section class="card energilog">
    <h2>Energilog</h2>
    <p class="hint">Hvor meget strøm varmepumpen har brugt, og hvor meget varme den har produceret – samme tal som energiloggen i appen.</p>
    <form class="hist-nav" method="get">
      <input type="hidden" name="side" value="energilog">
      <?php if ($sValg !== ''): ?><input type="hidden" name="sammen" value="<?= h($sValg) ?>"><?php endif; ?>
      <a class="btn" href="<?= h($elUrl($forrige, $sValg)) ?>" aria-label="Forrige dag">‹</a>
      <input type="date" name="dato" value="<?= h($dato) ?>" max="<?= h($iDag) ?>" onchange="this.form.submit()">
      <?php if ($naeste <= $iDag): ?><a class="btn" href="<?= h($elUrl($naeste, $sValg)) ?>" aria-label="Næste dag">›</a><?php endif; ?>
      <?php if ($dato !== $iDag): ?><a class="btn" href="<?= h($elUrl($iDag, $sValg)) ?>">I dag</a><?php endif; ?>
      <noscript><button type="submit">Vis</button></noscript>
    </form>
    <?php if ($elDag !== null): ?>
    <p class="hint">Viser tal til og med <?= h(date('j/n Y', $elDag)) ?>: dagen, ugen, måneden og året frem til og med dagen.</p>
    <?php endif; ?>
    <?php if ($andre): ?>
    <nav class="sammen-valg" aria-label="Sammenlign med">
      <strong>Sammenlign med</strong>
      <?php foreach (['' => 'Ingen', 'gns' => 'Gennemsnit af alle andre husstande (' . count($andre) . ')'] + array_combine(array_map('strval', $andre), array_map($husNavn, $andre)) as $sv => $sn): ?>
        <a class="valg<?= $sValg === (string)$sv ? ' on' : '' ?>" href="<?= h($elUrl($dato, (string)$sv)) ?>"<?= $sValg === (string)$sv ? ' aria-current="true"' : '' ?>><?= h($sn) ?></a>
      <?php endforeach; ?>
    </nav>
    <?php endif; ?>
    <?php if ($sValg !== ''): ?>
    <p class="hint el-forkl">Procent i parentes: dit tal i forhold til <?= h($samNavn) ?> (grøn = lavere end dem, rød = højere).</p>
    <div class="el-head"><span></span><span><?= viser_anden() || delt() ? h($husNavn(nummer())) : 'Dig' ?></span><span><?= h(ucfirst($samNavn)) ?></span></div>
    <?php endif; ?>
    <?php if ($elDag === null): ?>
    <div class="el-box<?= $sValg !== '' ? ' sam' : '' ?>">
      <div class="el-row">
        <span>Forbrug nu<?php if ($el['effekt']): ?><small><?= h($el['effekt']['name']) ?> (<?= (int)$el['effekt']['id'] ?>)</small><?php endif; ?></span>
        <strong><?= $el['effekt'] ? $f($el['effekt']['kw']) . ' kW' : '–' ?></strong>
        <?php if ($sValg !== ''): $se = $sam['_effekt'] ?? null; ?>
        <strong class="el-sam"><?= $se && $se['kw'] !== null ? $f($se['kw']) . ' kW' : '–' ?></strong>
        <?php endif; ?>
      </div>
    </div>
    <?php endif; ?>
    <?php foreach ($el['rows'] as $r):
        $suffix = $elDag === null
            ? ['I dag' => 'i dag', 'Denne uge' => 'denne uge', 'Denne måned' => 'denne måned', 'I år' => 'i år', 'I alt' => 'i alt'][$r['label']]
            : ['I dag' => $dTxt, 'Denne uge' => 'uge ' . (int)date('W', $elDag) . ' til og med ' . $dTxt,
               'Denne måned' => 'i ' . ['januar','februar','marts','april','maj','juni','juli','august','september','oktober','november','december'][(int)date('n', $elDag) - 1] . ' til og med ' . $dTxt,
               'I år' => 'i ' . date('Y', $elDag) . ' til og med ' . $dTxt, 'I alt' => 'i alt til og med ' . $dTxt][$r['label']];
        $sr = $sValg !== '' ? ($sam[$r['label']] ?? null) : null;
        // Den andens tal vises, når den er målt hele perioden; procenten kun når dine tal også er hele
        $sOk = $sr && $sr['n'] && $r['label'] !== 'I alt';
        $egenHel = !$r['fra_start'] || $el['ny_pumpe'];
        $andenHel = $sOk && !$sr['ufuld'];
        // Gul trekant ved den andens tal, når den ikke er målt hele perioden – tallet vises stadig
        $trekant = '';
        if ($sOk && !$andenHel) {
            $tt = $sValg === 'gns' && $sr['n'] > 1
                ? $sr['ufuld'] . ' af ' . $sr['n'] . ' husstande er ikke målt hele perioden'
                : 'Den anden er ikke målt hele perioden';
            $trekant = '<span class="afv-ikon afv-gul el-trekant" role="img" title="' . h($tt) . '" aria-label="' . h($tt) . '">' . $ikonGulT . '</span>';
        }
        $sNote = $sValg === '' ? '' : ($r['label'] === 'I alt' ? 'Sammenlignes ikke – husstandene er startet på forskellige tidspunkter.'
            : (!$sOk ? 'Ingen tal for ' . $samNavn . ' i perioden.' : (!$egenHel ? 'Dine målinger dækker ikke hele perioden – ingen procent.' : '')));
        $sNoteHtml = h($sNote);
        if ($sOk && !$andenHel) {
            $sNoteHtml = trim($sNoteHtml . ' <span class="afv-ikon afv-gul">' . $ikonGulT . '</span> '
                . h($sValg === 'gns' && $sr['n'] > 1 ? $sr['ufuld'] . ' af ' . $sr['n'] . ' husstande er ikke målt hele perioden.' : 'Den anden er ikke målt hele perioden.'));
        }
        $pp = fn(?float $a, ?float $b) => $egenHel && $andenHel ? $pct($a, $b) : '';
        // Kolonne med sammenligningstal (tom uden sammenligning)
        $sc = function (string $txt) use ($sValg): string {
            return $sValg === '' ? '' : '<strong class="el-sam">' . $txt . '</strong>';
        };
    ?>
    <div class="el-box<?= $sValg !== '' ? ' sam' : '' ?>">
      <div class="el-row"><span>Energiforbrug <?= h($suffix) ?><?= $r['fra_start'] ? ' *' : '' ?></span><strong><?= $fk($r['forbrug']) ?></strong><?= $sc($sOk ? $trekant . $fk($sr['forbrug']) . $pp($r['forbrug'], $sr['forbrug']) : '–') ?></div>
      <div class="el-row"><span>Energiproduktion <?= h($suffix) ?><?= $r['fra_start'] ? ' *' : '' ?></span><strong><?= $fk($r['produktion']) ?></strong><?= $sc($sOk ? $trekant . $fk($sr['produktion']) . $pp($r['produktion'], $sr['produktion']) : '–') ?></div>
      <?php if ($sValg === ''): ?>
      <div class="el-row el-extra">
        <span>COP <?= $f($r['cop'], 2) ?></span>
        <?php if ($r['cop_dele']['varme'] !== null || $r['cop_dele']['vv'] !== null): ?>
        <span>COP varme (gulv) <?= $f($r['cop_dele']['varme'], 2) ?></span>
        <span>COP varmtvand <?= $f($r['cop_dele']['vv'], 2) ?></span>
        <?php endif; ?>
        <?php if ($r['kr'] !== null): ?><span>Pris for el <?= $f($r['kr'], 2) ?> kr</span><?php endif; ?>
      </div>
      <?php else: ?>
      <div class="el-row el-extra"><span>COP</span><strong><?= $f($r['cop'], 2) ?></strong><?= $sc($sOk ? $f($sr['cop'], 2) : '–') ?></div>
      <?php if ($r['cop_dele']['varme'] !== null || $r['cop_dele']['vv'] !== null): ?>
      <div class="el-row el-extra"><span>COP varme (gulv)</span><strong><?= $f($r['cop_dele']['varme'], 2) ?></strong><?= $sc($sOk ? $f($sr['cop_dele']['varme'] ?? null, 2) : '–') ?></div>
      <div class="el-row el-extra"><span>COP varmtvand</span><strong><?= $f($r['cop_dele']['vv'], 2) ?></strong><?= $sc($sOk ? $f($sr['cop_dele']['vv'] ?? null, 2) : '–') ?></div>
      <?php endif; ?>
      <div class="el-row el-extra"><span>Pris for el</span><strong><?= $r['kr'] !== null ? $f($r['kr'], 2) . ' kr' : '–' ?></strong><?= $sc($sOk && $sr['kr'] !== null ? $f($sr['kr'], 2) . ' kr' . $pp($r['kr'], $sr['kr']) : '–') ?></div>
      <?php if ($sNoteHtml !== ''): ?><div class="el-note hint"><?= $sNoteHtml ?></div><?php endif; ?>
      <?php if ($sOk && $sValg === 'gns'): ?><div class="el-note hint">Gennemsnit af <?= (int)$sr['n'] ?> husstand<?= $sr['n'] === 1 ? '' : 'e' ?>.</div><?php endif; ?>
      <?php endif; ?>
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
        <br>* Målingerne startede <?= h(date('d-m-Y H:i', (int)$el['first'])) ?>. <?= $el['ny_pumpe']
            ? 'For perioder der begynder før, regnes fra tællerens start (0), ligesom appen gør for en ny varmepumpe.'
            : 'For perioder der begynder før, tælles kun det, der er målt siden.' ?>
      <?php endif; ?>
    </p>
  </section>

<?php elseif ($side === 'historik'):
    $iDag = date('Y-m-d');
    $dato = (string)($_GET['dato'] ?? '');
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $dato, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || $dato > $iDag) {
        $dato = date('Y-m-d', strtotime('yesterday'));
    }
    $t0 = strtotime($dato . ' 00:00');
    $hFrom = strtotime('-365 days', $t0);
    $hTo = min(strtotime('tomorrow'), strtotime('+120 days', $t0));
    $dage = history_days($points, $hFrom, $hTo);
    $dag = $dage[$dato] ?? null;
    $cmp = history_compare($dage, $dato);
    $cmpRows = array_map(fn($d) => $dage[$d], $cmp['dage']);
    $gns = fn(string $k) => ($v = array_filter(array_column($cmpRows, $k), fn($x) => $x !== null)) ? array_sum($v) / count($v) : null;
    $cmpUse = $gns('forbrug');
    $forskel = $dag && $dag['forbrug'] !== null && $cmpUse ? ($dag['forbrug'] - $cmpUse) / $cmpUse * 100 : null;
    $profil = [];
    foreach ($cmpRows as $r) {
        foreach ($r['timer_use'] as $g => $v) {
            $profil[$g][] = $v;
        }
    }
    $f = fn(?float $v, int $d = 1) => $v === null ? '–' : number_format($v, $d, ',', '.');
    // Brugerens egne tal for samme dag, når en anden husstand vises
    $hMin = [];
    if (sammenlign_egen()) {
        $hMin = med_nummer(Nummer::egen(), function () use ($hFrom, $hTo, $dato, $f) {
            $dg = history_days(egne_points(), $hFrom, $hTo);
            $d = $dg[$dato] ?? null;
            $rows = array_map(fn($x) => $dg[$x], history_compare($dg, $dato)['dage']);
            $v = array_filter(array_column($rows, 'forbrug'), fn($x) => $x !== null);
            $cu = $v ? array_sum($v) / count($v) : null;
            $fs = $d && $d['forbrug'] !== null && $cu ? ($d['forbrug'] - $cu) / $cu * 100 : null;
            return [
                'forbrug' => $f($d['forbrug'] ?? null, 2) . ' kWh', 'gns' => $f($cu, 2) . ' kWh',
                'forskel' => $fs === null ? '–' : ($fs > 0 ? '+' : '') . $f($fs, 0) . ' %',
                'ude' => $f($d['ude'] ?? null) . ' °C', 'produktion' => $f($d['produktion'] ?? null, 2) . ' kWh',
                'cop' => $f($d['cop'] ?? null, 2), 'kr' => $f($d['kr'] ?? null, 2) . ' kr',
            ];
        });
    }
    $hm = fn(string $k) => min_linje($hMin[$k] ?? null);
    $forste = array_key_first(array_filter($dage, fn($r) => $r['forbrug'] !== null || $r['ude'] !== null));
    $forrige = date('Y-m-d', strtotime('-1 day', $t0));
    $naeste = date('Y-m-d', strtotime('+1 day', $t0));
    $ugedag = ['søndag', 'mandag', 'tirsdag', 'onsdag', 'torsdag', 'fredag', 'lørdag'][(int)date('w', $t0)];
    $udeId = outdoor_id($points);
    $histData = [
        'dato' => $dato,
        'timer' => array_map(fn($g) => ['t' => $g, 'valgt' => isset($dag['timer_use'][$g]) ? round($dag['timer_use'][$g], 3) : null,
            'sammen' => isset($profil[$g]) ? round(array_sum($profil[$g]) / count($profil[$g]), 3) : null], range(0, 23)),
        'dage' => array_map(fn($r) => ['dato' => $r['dato'], 'forbrug' => $r['forbrug'] === null ? null : round($r['forbrug'], 2),
            'ude' => $r['ude'] === null ? null : round($r['ude'], 1), 'valgt' => $r['dato'] === $dato],
            array_values(array_merge($dag ? [$dag] : [], $cmpRows))),
    ];
    usort($histData['dage'], fn($a, $b) => strcmp($a['dato'], $b['dato']));
?>
  <section class="card historik">
    <h2>Historik</h2>
    <form class="hist-nav" method="get">
      <input type="hidden" name="side" value="historik">
      <?php if ($forste === null || $forrige >= $forste): ?><a class="btn" href="?side=historik&amp;dato=<?= h($forrige) ?>" aria-label="Forrige dag">‹</a><?php endif; ?>
      <input type="date" name="dato" value="<?= h($dato) ?>" max="<?= h($iDag) ?>"<?= $forste ? ' min="' . h($forste) . '"' : '' ?> onchange="this.form.submit()">
      <?php if ($naeste <= $iDag): ?><a class="btn" href="?side=historik&amp;dato=<?= h($naeste) ?>" aria-label="Næste dag">›</a><?php endif; ?>
      <noscript><button type="submit">Vis</button></noscript>
      <span class="hint"><?= h(ucfirst($ugedag) . ' ' . date('j/n Y', $t0)) ?></span>
    </form>
    <?php if (!$dag): ?>
      <p class="hint">Der er ingen data for denne dag.</p>
    <?php else: ?>
      <?php if ($dato === $iDag): ?>
        <p class="hint warn">Dagen er ikke slut endnu – tallene dækker <?= (int)$dag['timer'] ?> timer.</p>
      <?php elseif (!$dag['hel']): ?>
        <p class="hint warn">Der mangler data for en del af dagen (forbrug for <?= (int)$dag['timer'] ?> af 24 timer, udetemperatur for <?= (int)$dag['ude_n'] ?>).</p>
      <?php endif; ?>
      <div class="tiles">
        <div class="tile"><div class="label">Energiforbrug</div><div class="value"><?= $f($dag['forbrug'], 2) ?> kWh</div><?= $hm('forbrug') ?></div>
        <div class="tile"><div class="label">Gns. for <?= count($cmpRows) ?> sammenlignelige dage</div><div class="value"><?= $f($cmpUse, 2) ?> kWh</div><?= $hm('gns') ?></div>
        <div class="tile"><div class="label">Forskel</div><div class="value <?= $forskel === null ? '' : ($forskel > 0 ? 'op' : 'ned') ?>"><?= $forskel === null ? '–' : ($forskel > 0 ? '+' : '') . $f($forskel, 0) . ' %' ?></div><?= $hm('forskel') ?></div>
        <div class="tile"><div class="label">Udetemperatur (gns.)</div><div class="value"><?= $f($dag['ude']) ?> °C</div><?= $hm('ude') ?></div>
        <div class="tile"><div class="label">Energiproduktion</div><div class="value"><?= $f($dag['produktion'], 2) ?> kWh</div><?= $hm('produktion') ?></div>
        <div class="tile"><div class="label">COP</div><div class="value"><?= $f($dag['cop'], 2) ?></div><?= $hm('cop') ?></div>
        <?php if ($dag['kr'] !== null): ?>
        <div class="tile"><div class="label">Pris for el</div><div class="value"><?= $f($dag['kr'], 2) ?> kr</div><?= $hm('kr') ?></div>
        <?php endif; ?>
      </div>

      <h3>Forbrug time for time</h3>
      <div class="chart"><canvas id="hist-timer"></canvas></div>

      <h3>Sammenlignelige dage</h3>
      <?php if ($dag['ude'] === null): ?>
        <p class="hint">Udetemperaturen mangler for dagen, så der kan ikke sammenlignes<?= $udeId === null ? ' – angiv id for udetemperaturen under Indstillinger' : '' ?>.</p>
      <?php elseif (!$cmpRows): ?>
        <p class="hint">Ingen hele dage med en gennemsnitlig udetemperatur inden for ±3 °C af <?= $f($dag['ude']) ?> °C.</p>
      <?php else: ?>
        <p class="hint">De <?= count($cmpRows) ?> seneste hele dage med en gennemsnitlig udetemperatur inden for ±<?= $f($cmp['tol'], 0) ?> °C af <?= $f($dag['ude']) ?> °C<?= count($cmpRows) < 10 ? ' (der findes ikke flere)' : '' ?>.</p>
        <div class="chart"><canvas id="hist-dage"></canvas></div>
        <div class="table-wrap">
        <table class="hist-tabel">
          <thead><tr><th>Dag</th><th>Ude °C</th><th>Forbrug kWh</th><th>Produktion kWh</th><th>COP</th><th>Pris kr</th></tr></thead>
          <tbody>
          <?php foreach (array_merge([$dag], $cmpRows) as $i => $r): ?>
            <tr class="<?= $i === 0 ? 'valgt' : '' ?>">
              <td><?php if ($i === 0): ?><?= h(date('d-m-Y', strtotime($r['dato']))) ?> (valgt)<?php else: ?><a href="?side=historik&amp;dato=<?= h($r['dato']) ?>"><?= h(date('d-m-Y', strtotime($r['dato']))) ?></a><?php endif; ?></td>
              <td><?= $f($r['ude']) ?></td>
              <td><?= $f($r['forbrug'], 2) ?></td>
              <td><?= $f($r['produktion'], 2) ?></td>
              <td><?= $f($r['cop'], 2) ?></td>
              <td><?= $f($r['kr'], 2) ?></td>
            </tr>
          <?php endforeach; ?>
          <?php if (count($cmpRows) > 1): ?>
            <tr class="sum"><td>Gns. sammenlignelige</td><td><?= $f($gns('ude')) ?></td><td><?= $f($cmpUse, 2) ?></td><td><?= $f($gns('produktion'), 2) ?></td><td><?= $f($gns('cop'), 2) ?></td><td><?= $f($gns('kr'), 2) ?></td></tr>
          <?php endif; ?>
          </tbody>
        </table>
        </div>
      <?php endif; ?>
      <p class="hint">Udetemperatur: <?= $udeId !== null ? h($points[$udeId]['name'] . " ($udeId)") : 'ikke fundet' ?>. Forbruget beregnes som på Energilog; dage ældre end de rå målinger regnes fra de samlede tællere (hele kWh).</p>
      <script type="application/json" id="hist-data"><?= json_encode($histData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
    <?php endif; ?>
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
    <h2 id="pris-titel">Elpris lige nu</h2>
    <div class="tiles">
      <div class="tile"><div class="label" id="pris-nu-label">Pris nu (inkl. moms, afgifter og tariffer)</div>
        <div class="value" id="pris-nu"><?= $nu ? $kr((float)$nu['total']) . ' kr/kWh' : '–' ?></div></div>
      <?php if ($billigst !== null): ?>
      <div class="tile"><div class="label" id="billigst-label">Billigste kommende time</div>
        <div class="value" id="billigst"><?= h(date('H', $billigst)) ?>–<?= h(date('H', $billigst + 3600)) ?> · <?= $kr((float)$priser[$billigst]['total']) ?> kr</div></div>
      <?php endif; ?>
      <div class="tile"><div class="label" id="sum-today-kwh-label">Forbrug i dag</div><div class="value" id="sum-today-kwh">–</div><?php if (sammenlign_egen()): ?><div class="sub mine" id="sum-today-kwh-min" data-etiket="<?= h(min_etiket()) ?>"><?= h(min_etiket()) ?>: –</div><?php endif; ?></div>
      <div class="tile"><div class="label" id="sum-today-kr-label">Pris i dag</div><div class="value" id="sum-today-kr">–</div><?php if (sammenlign_egen()): ?><div class="sub mine" id="sum-today-kr-min" data-etiket="<?= h(min_etiket()) ?>"><?= h(min_etiket()) ?>: –</div><?php endif; ?></div>
      <div class="tile"><div class="label" id="sum-month-kr-label">Pris denne måned</div><div class="value" id="sum-month-kr">–</div><?php if (sammenlign_egen()): ?><div class="sub mine" id="sum-month-kr-min" data-etiket="<?= h(min_etiket()) ?>"><?= h(min_etiket()) ?>: –</div><?php endif; ?></div>
    </div>
    <?php if ($nu): ?>
    <p class="hint" id="pris-nu-forkl">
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

<?php elseif ($side === 'gas'):
    $gs = gas_settings();
    $kr3 = fn(float $v) => number_format($v, 3, ',', '.');
?>
  <section class="card gas">
    <div class="row">
      <h2>Gaspris pr. dag</h2>
      <div class="ranges" role="group" aria-label="Periode" style="margin:0">
        <button type="button" data-gasrange="90d">3 måneder</button>
        <button type="button" data-gasrange="1y" class="on">1 år</button>
        <button type="button" data-gasrange="alle">Alle</button>
      </div>
    </div>
    <div class="chart"><canvas id="gaspris-chart"></canvas></div>
    <p class="hint">Dagsprisen er Energinets neutrale gaspris (engros). Forbrugerprisen lægger afgifter <?= $kr3($gs['afgift']) ?>, distribution <?= $kr3($gs['distribution']) ?>
      og tillæg <?= $kr3($gs['tillaeg']) ?> kr/kWh til og derefter <?= (int)round($gs['moms'] * 100) ?> % moms. 1 m³ naturgas ≈ <?= number_format(GAS_KWH_M3, 0) ?> kWh.
      <?php if (!offentlig()): ?>Tallene kan rettes under <a href="?side=indstillinger">Indstillinger</a>.<?php endif; ?></p>
  </section>

  <section class="card gas">
    <div class="row">
      <h2>Varmepumpe mod gasfyr</h2>
      <div class="ranges" role="group" aria-label="Opdeling" style="margin:0">
        <button type="button" data-ggran="day" class="on">Dag</button>
        <button type="button" data-ggran="week">Uge</button>
        <button type="button" data-ggran="month">Måned</button>
        <button type="button" data-ggran="year">År</button>
      </div>
    </div>
    <div class="row periodnav">
      <button type="button" id="gas-prev" aria-label="Forrige periode">‹</button>
      <strong id="gas-label">…</strong>
      <button type="button" id="gas-next" aria-label="Næste periode">›</button>
      <span class="ranges" role="group" aria-label="Varme" style="margin:0 0 0 auto">
        <button type="button" data-gdel="alle" class="on">Varme + varmtvand</button>
        <button type="button" data-gdel="varme">Kun gulvvarme</button>
        <button type="button" data-gdel="vv">Kun varmtvand</button>
      </span>
    </div>
    <div class="tiles">
      <div class="tile"><div class="label">Varme produceret</div><div class="value" id="gas-prod">–</div><div class="sub" id="gas-el">–</div></div>
      <div class="tile"><div class="label">Pris for el (varmepumpe)</div><div class="value" id="gas-elkr">–</div><div class="sub" id="gas-elkrv">–</div></div>
      <div class="tile"><div class="label">Samme varme med gas</div><div class="value" id="gas-gaskr">–</div><div class="sub" id="gas-gas">–</div></div>
      <div class="tile"><div class="label">Sparet i forhold til gas</div><div class="value" id="gas-spar">–</div><div class="sub" id="gas-sparpct">–</div></div>
    </div>
    <div class="chart tall"><canvas id="gas-chart"></canvas></div>
    <div class="tablewrap">
      <table id="gas-table">
        <thead><tr><th>Periode</th><th class="num">Varme kWh</th><th class="num">El kWh</th><th class="num">El kr</th><th class="num">Gas m³</th><th class="num">Gas kr</th><th class="num">Sparet kr</th><th class="num">El kr/kWh varme</th><th class="num">Gas kr/kWh varme</th></tr></thead>
        <tbody></tbody>
      </table>
    </div>
    <p class="hint">For hver time: varmen varmepumpen har leveret ÷ gasfyrets virkningsgrad (<?= number_format($gs['virkning'] * 100, 0) ?> %) = den gas, et fyr skulle have brændt,
      ganget med dagens gaspris inkl. afgifter, distribution, tillæg og moms. Holdes op mod prisen for den strøm, pumpen brugte i samme time (timepris inkl. alt).
      Kun timer, hvor både varme, el og elpris er kendt, tælles med. Faste abonnementer (gas og el) er ikke med.
      "Kun gulvvarme" og "Kun varmtvand" bygger på pumpens egen opdeling af energien.</p>
  </section>

<?php elseif ($side === 'alle'):
    $kfSel = keyfig_selection($points);
    $kfLabels = [];
    foreach (KEYFIG_COMPUTED as $k => $l) { $kfLabels['k:' . $k] = $l; }
    foreach ($points as $id => $p) { $kfLabels['p:' . $id] = $p['name']; }
?>

  <?php if (offentlig()): ?>
  <style>.kf-toggle { display: none; }</style>
  <?php else: ?>
  <section class="card" id="noegletal">
    <div class="row">
      <h2>Nøgletal på oversigten</h2>
      <span>
        <button type="button" class="btn" id="kf-default">Standardvalg</button>
      </span>
    </div>
    <p class="hint">Klik <strong>+ Vis</strong> ud for en parameter i listen nedenfor for at få den med i toppen af oversigten – klik igen for at fjerne den. Ret rækkefølgen ved at trække i ⠿ (eller med pilene). Ændringer gemmes med det samme.</p>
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
  <?php endif; ?>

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
      <thead>
        <tr class="kol-sort">
          <?php foreach (['I nøgletal', 'Id', 'Navn', 'Kategori', 'Værdi', 'Sektion'] as $ki => $kn): ?>
            <th aria-sort="none"><button type="button" data-kol="<?= $ki ?>" title="Sortér efter <?= h(mb_strtolower($kn)) ?>"><?= h($kn) ?> <span class="pil" aria-hidden="true">↕</span></button></th>
          <?php endforeach; ?>
        </tr>
        <tr class="kol-filter">
          <th><select data-kolf="0" aria-label="Filtrér: i nøgletal"><option value="">Alle</option><option value="ja">Valgte</option><option value="nej">Ikke valgte</option></select></th>
          <th><input type="search" data-kolf="1" placeholder="fx 470" aria-label="Filtrér på id"></th>
          <th><input type="search" data-kolf="2" placeholder="Filtrér navn" aria-label="Filtrér på navn"></th>
          <th><input type="search" data-kolf="3" placeholder="Filtrér" aria-label="Filtrér på kategori"></th>
          <th><input type="search" data-kolf="4" placeholder="fx &gt;20" aria-label="Filtrér på værdi – tekst eller &gt;, &lt;, = tal"></th>
          <th><input type="search" data-kolf="5" placeholder="Filtrér" aria-label="Filtrér på sektion"></th>
        </tr>
      </thead>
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
          <td class="num"<?= $p['value'] !== null ? ' data-tal="' . h((string)(float)$p['value']) . '"' : '' ?>><?= h(point_display($p)) ?></td>
          <td><?= h(implode(', ', $where[$id] ?? [])) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  </section>

<?php else:
    $tiles = [];
    if ($side === 'oversigt') {
        try { $tiles = keyfig_tiles($points, keyfig_selection($points)); } catch (Throwable $e) { error_log('nøgletal: ' . $e->getMessage()); }
    }
?>
<?php if ($side === 'oversigt'): ?>

  <?php if ($tiles): ?>
  <section class="card keyfig">
    <div class="row">
      <h2>Nøgletal - tryk på tallet for at se grafen</h2>
      <?php if (!offentlig()): ?><a class="hint" href="?side=alle#noegletal">Vælg nøgletal</a><?php endif; ?>
    </div>
    <?php $kanSortere = !offentlig() && Nummer::egen() !== null;
      $egneT = [];
      if (sammenlign_egen()) {
          try {
              $egneT = array_column(med_nummer(Nummer::egen(), fn() => keyfig_tiles(egne_points(), keyfig_selection(egne_points()))), 'value', 'key');
          } catch (Throwable $e) { error_log('egne nøgletal: ' . $e->getMessage()); }
      } ?>
    <div class="tiles<?= $kanSortere ? ' kf-sorter' : '' ?>"<?= $kanSortere ? ' data-kfsel="' . h(json_encode(array_values(keyfig_selection($points)))) . '"' : '' ?>>
      <?php foreach ($tiles as $t): ?>
      <div class="tile<?= $t['chart'] ? ' clickable' : '' ?>" data-sort="<?= h($t['key']) ?>"<?= $t['chart'] ? ' role="button" tabindex="0" aria-expanded="false" data-key="' . h($t['key']) . '" data-chart="' . h($t['chart']) . '"' : '' ?> title="<?= h(trim(($t['title'] ? $t['title'] . ' · ' : '') . ($t['chart'] ? 'Klik for graf' : ''), ' ·')) ?>">
        <?php if ($kanSortere): ?><span class="kf-greb tile-greb" title="Træk for at flytte" aria-hidden="true">⠿</span><?php endif; ?>
        <div class="label"><?= h($t['label']) ?></div>
        <div class="value"><?= h($t['value']) ?></div>
        <?php if ($t['sub'] !== ''): ?><div class="sub"><?= h($t['sub']) ?></div><?php endif; ?>
        <?= min_linje($egneT[$t['key']] ?? '–') ?>
      </div>
      <?php endforeach; ?>
    </div>
    <div class="kf-chart" id="kf-chart" hidden<?= sammenlign_egen() ? ' data-min-etiket="' . h(min_etiket()) . '"' : '' ?>>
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

<?php endif; ?>
  <?php
  $useIds  = consumption_ids($points);
  $prodIds = production_ids($points);
  $rangesShown = false;
  // Oversigten viser energi; temperaturer og ventilation har egne menupunkter
  foreach ($side === 'oversigt' ? ['energi'] : [$side] as $sec):
      $ids = $members[$sec] ?? [];
      // De samlede tællere vises under Energilog
      $ids = array_values(array_diff($ids, $useIds, $prodIds));
      if (!$ids):
          if ($side !== 'oversigt'): ?>
  <section class="card"><h2><?= h(sections()[$sec]['titel']) ?></h2><p class="hint">Ingen parametre fundet.</p></section>
  <?php   endif;
          continue;
      endif;
      // Egen side (temperaturer, ventilation): fliserne slår kurverne til og fra
      $toggle = $side !== 'oversigt';
      $charts = chart_ids($ids, $points, $toggle ? 20 : 8);
      $chartIds = array_merge($charts['line'], $charts['enum']);
      $default = $chartIds;
      if ($sec === 'ventilation') {
          // Fra start: kun hastighed og afkastluft
          $default = array_values(array_filter($chartIds, fn($id) =>
              (bool)preg_match('/hastighed|speed|afkast|exhaust/iu', str_replace("\u{AD}", '', $points[$id]['name']))));
      }
      if (!$rangesShown):
          $rangesShown = true;
  ?>
  <div class="ranges" role="group" aria-label="Periode">
    <?php foreach (['24h' => '24 timer', '7d' => '7 dage', '30d' => '30 dage', '1y' => '1 år'] as $k => $label): ?>
      <button type="button" data-range="<?= $k ?>" class="<?= $k === '24h' ? 'on' : '' ?>"><?= $label ?></button>
    <?php endforeach; ?>
    <span class="hint legend-hint"><?= $toggle ? 'Tryk på en flise for at vise eller skjule dens kurve.' : 'Klik på en kurves navn under en graf for at slå den til eller fra.' ?></span>
  </div>

  <?php endif; ?>
  <section class="card"<?= $toggle ? ' data-toggle="' . h($sec) . '" data-default="' . h(implode(',', $default)) . '"' : '' ?>>
    <h2><?= h(sections()[$sec]['titel']) ?></h2>
    <div class="tiles">
      <?php foreach ($ids as $id): $p = $points[$id]; $tg = $toggle && in_array($id, $chartIds, true); ?>
        <div class="tile<?= $tg ? ' toggle' : '' ?>" title="Id <?= (int)$id ?><?= $tg ? ' · tryk for at vise/skjule kurven' : '' ?>"<?= $tg ? ' data-pid="' . (int)$id . '" role="button" tabindex="0" aria-pressed="false"' : '' ?>>
          <div class="label"><?= h($p['name']) ?></div>
          <div class="value"><?= h(point_display($p)) ?></div>
          <?= min_linje(isset(egne_points()[$id]) ? point_display(egne_points()[$id]) : '–') ?>
        </div>
      <?php endforeach; ?>
    </div>
    <?php if ($charts['line']): ?>
      <div class="chart"><canvas data-ids="<?= h(implode(',', $charts['line'])) ?>"></canvas></div>
    <?php endif; ?>
    <?php foreach ($charts['enum'] as $eid): ?>
      <div class="chart enum"<?= $toggle ? ' data-enum-pid="' . (int)$eid . '"' : '' ?>><canvas data-ids="<?= (int)$eid ?>"></canvas></div>
    <?php endforeach; ?>
    <?php if ($charts['daily']): ?>
      <h3>Forbrug pr. døgn</h3>
      <div class="chart"><canvas data-ids="<?= h(implode(',', $charts['daily'])) ?>" data-mode="daily"></canvas></div>
    <?php endif; ?>
  </section>
  <?php endforeach; ?>

<?php endif; ?>
</main>

<?php if (!$error && !$spaerretSide && !in_array($side, ['alle', 'indstillinger', 'administration'], true)): ?>
<script src="assets/vendor/chart.umd.min.js"></script>
<script src="assets/vendor/chartjs-adapter-date-fns.bundle.min.js"></script>
<?php endif; ?>
<script src="<?= asset('assets/app.js') ?>"></script>
</body>
</html>
