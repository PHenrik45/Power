<?php
declare(strict_types=1);
// Kun til include: direkte kald giver 404
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

/**
 * Forenklet tegning (SVG) af varmepumpens kredse med de aktuelle målinger:
 * ventilationsluft → fordamper → kompressor → kondensator → (BT12) → skifteventil →
 * varme: tilskud → BT2 → huset → BT3 → BF1/GP1 → kondensator · varmtvand: beholder (BT6/BT7).
 * Den aktive vej (varme eller varmtvand) tegnes i farve, den anden gråt.
 */
function varmekreds_tegning(array $points, array $vk, bool $varmeNu, ?float $flowNu, ?int $tid = null): string
{
    $id = tegning_ekstra_ids($points);
    if ($tid !== null) {   // tidligere tidspunkt: værdierne fra målingerne på det tidspunkt
        $points = points_paa_tid($points, array_merge(array_values($vk), array_values($id)), $tid);
    }
    $fp = fn(string $re, array $u = ['°C']) => find_point($points, '', $re, $u);
    $num = fn(?int $id) => $id !== null && isset($points[$id]) && $points[$id]['value'] !== null ? (float)$points[$id]['value'] : null;
    $vis = fn(?int $id) => $id !== null && isset($points[$id]) ? point_display($points[$id]) : '–';
    $tal = fn(?float $v, int $d, string $u) => $v === null ? '–' : number_format($v, $d, ',', '.') . ' ' . $u;
    $e = fn(string $s) => htmlspecialchars($s, ENT_QUOTES);

    $hz = $num($vk['hz']);
    $koerer = $hz !== null && $hz >= 1;
    $prioTxt = mb_strtolower($vis($vk['prio']));
    $vv = !$varmeNu && preg_match('/varmt ?vand|hot ?water|brugsvand/iu', $prioTxt);
    $tilskudKw = $num($id['tilskud']);
    $d23 = $num($vk['bt2']) !== null && $num($vk['bt3']) !== null ? $num($vk['bt2']) - $num($vk['bt3']) : null;
    $d122 = $num($vk['bt12']) !== null && $num($vk['bt2']) !== null ? $num($vk['bt2']) - $num($vk['bt12']) : null;   // stigning over tilskuddet

    $VARM = '#d64545'; $KOLD = '#2a78d6'; $KOEL = '#a05fd1'; $LUFT = '#7a7f87'; $INAKTIV = 'var(--grid)';
    $varmeFarve = $varmeNu ? $VARM : $INAKTIV;
    $returFarve = $varmeNu ? $KOLD : $INAKTIV;
    $vvFarve = $vv ? $VARM : $INAKTIV;
    $vvRetur = $vv ? $KOLD : $INAKTIV;

    $o = [];
    $linje = function (string $d, string $farve, float $b = 5, string $ekstra = '') use (&$o) {
        $o[] = '<path d="' . $d . '" fill="none" stroke="' . $farve . '" stroke-width="' . $b . '" stroke-linejoin="round" stroke-linecap="round"' . $ekstra . '/>';
    };
    $tekst = function (float $x, float $y, string $t, string $kl = '', string $anker = 'middle') use (&$o, $e) {
        $o[] = '<text x="' . $x . '" y="' . $y . '" text-anchor="' . $anker . '" class="' . $kl . '">' . $e($t) . '</text>';
    };
    // Følerbrik: prik på linjen og en etiket med navn og værdi over (dy < 0) eller under
    $foeler = function (float $x, float $y, string $navn, string $vaerdi, int $dy = -30, string $titel = '') use (&$o, $e) {
        $by = $y + $dy;
        $w = max(64, 8 + 7.2 * mb_strlen($navn . ' ' . $vaerdi));
        $o[] = '<g class="foeler"><title>' . $e($titel !== '' ? $titel : $navn) . '</title>'
            . '<line x1="' . $x . '" y1="' . $y . '" x2="' . $x . '" y2="' . ($by + ($dy < 0 ? 10 : -10)) . '" class="foeler-streg"/>'
            . '<circle cx="' . $x . '" cy="' . $y . '" r="5" class="foeler-prik"/>'
            . '<rect x="' . ($x - $w / 2) . '" y="' . ($by - 11) . '" width="' . $w . '" height="22" rx="6" class="foeler-boks"/>'
            . '<text x="' . $x . '" y="' . ($by + 4.5) . '" text-anchor="middle"><tspan class="foeler-navn">' . $e($navn) . '</tspan> ' . $e($vaerdi) . '</text></g>';
    };
    $navn = fn(?int $i) => $i !== null && isset($points[$i]) ? (string)$points[$i]['name'] . ' (id ' . $i . ')' : 'ikke fundet';

    // --- rammer ---
    $o[] = '<rect x="180" y="20" width="520" height="420" rx="14" class="kabinet"/>';
    $tekst(196, 42, 'Varmepumpe', 'titel', 'start');
    $afId = $id['afrim'] ?? null;
    $afrimer = $afId !== null && isset($points[$afId]) && afrim_aktiv($points[$afId], $num($afId));
    if ($afrimer) {
        $o[] = '<g class="foeler"><title>' . $e('Afrimning: ' . $navn($afId)) . '</title><rect x="196" y="256" width="78" height="22" rx="6" class="afrim-boks"/>';
        $tekst(235, 271, '❄ afrimer', 'afrim-tekst');
        $o[] = '</g>';
    }
    $tekst(300, 42, $afrimer ? 'Afrimning i gang' : ($koerer ? 'Kompressor kører' . ($vv ? ' · varmtvand' : ($varmeNu ? ' · varme' : '')) : 'Kompressor står stille'), $afrimer ? 'afrim-tekst' : 'status', 'start');

    // --- luftside ---
    $o[] = '<rect x="12" y="60" width="150" height="200" rx="10" class="boks"/>';
    $tekst(87, 80, 'Ventilationsluft', 'titel');
    $tekst(87, 97, 'luftflow ' . $vis($id['luft']), 'lille');
    if ($id['ventilator'] !== null) {
        $o[] = '<g class="foeler"><title>' . $e('Ventilatorhastighed: ' . $navn($id['ventilator'])) . '</title>';
        $tekst(87, 114, 'ventilator ' . $vis($id['ventilator']), 'lille vent-tekst');
        $o[] = '</g>';
    }
    $linje('M 30 130 L 220 130', $LUFT, 4, ' marker-end="url(#pil-luft)"');
    $foeler(95, 130, 'BT20', $vis($id['bt20']), 26, 'Udsugningsluft fra huset: ' . $navn($id['bt20']));
    $linje('M 220 220 L 30 220', $LUFT, 4, ' marker-end="url(#pil-luft)" stroke-dasharray="8 5"');
    $foeler(95, 220, 'BT21', $vis($id['bt21']), -26, 'Afkastluft ud af huset: ' . $navn($id['bt21']));

    // --- kølekreds ---
    $kf = $koerer ? $KOEL : $INAKTIV;
    $linje('M 250 120 L 296 120', $kf, 3);                       // fordamper → kompressor
    $linje('M 364 120 L 400 120', $kf, 3);                       // kompressor → kondensator
    $linje('M 400 230 L 250 230', $kf, 3, ' stroke-dasharray="6 4"');   // kondensator → ekspansionsventil → fordamper
    $o[] = '<path d="M 316 222 L 334 238 M 316 238 L 334 222" stroke="' . $kf . '" stroke-width="3"/>';
    $tekst(325, 256, 'ekspansionsventil', 'lille');
    $o[] = '<rect x="220" y="80" width="30" height="170" rx="6" class="veksler' . ($afrimer ? ' afrim' : '') . '"/>';
    $tekst(235, 72, 'Fordamper', 'lille');
    $o[] = '<circle cx="330" cy="120" r="34" class="komponent' . ($koerer ? ' aktiv' : '') . '"/>';
    $tekst(330, 172, 'Kompressor', 'lille');
    $tekst(330, 126, $vis($vk['hz']), 'vaerdi');
    $o[] = '<rect x="400" y="80" width="40" height="170" rx="6" class="veksler"/>';
    $tekst(412, 272, 'Kondensator', 'lille', 'end');

    // --- vandside: fælles fremløb fra kondensatoren (BT12 → tilskud → BT2 → skifteventil) ---
    // BT2 og BT3 sidder på den fælles del af kredsen (de følger med under varmtvand – set i data)
    $fremFarve = $varmeNu || $vv ? $VARM : $INAKTIV;
    $linje('M 440 100 L 626 100', $fremFarve);
    $foeler(458, 100, 'BT12', $vis($vk['bt12']), -32, 'Kondensator ud: ' . $navn($vk['bt12']));
    $o[] = '<rect x="478" y="84" width="44" height="32" rx="5" class="komponent' . ($tilskudKw > 0 ? ' tilskud' : '') . '"/>';
    $tekst(500, 104, '⚡', 'lille');
    $tekst(500, 136, 'tilskud ' . $vis($id['tilskud']), 'lille');
    $foeler(558, 100, 'BT2', $vis($vk['bt2']), -32, 'Fremløb (fælles, før skifteventilen): ' . $navn($vk['bt2']));
    // ønsket (beregnet) fremløb som setpunkt lige over BT2
    if ($vk['beregnet'] !== null) {
        $sp = 'SP ' . $vis($vk['beregnet']);
        $w = max(64, 8 + 7.2 * mb_strlen($sp));
        $o[] = '<g class="foeler"><title>' . $e('Ønsket (beregnet) fremløb efter varmekurven: ' . $navn($vk['beregnet'])) . '</title>'
            . '<rect x="' . (558 - $w / 2) . '" y="30" width="' . $w . '" height="20" rx="6" class="sp-boks"/>'
            . '<text x="558" y="44" text-anchor="middle" class="sp-tekst">' . $e($sp) . '</text></g>';
    }
    if ($d122 !== null) {
        $tekst(500, 160, 'BT2 − BT12: ' . ($d122 > 0 ? '+' : '') . $tal($d122, 1, '°C'), 'lille');
    }
    // skifteventil
    $o[] = '<path d="M 628 88 L 652 112 M 628 112 L 652 88" stroke="var(--text)" stroke-width="2"/><circle cx="640" cy="100" r="14" class="ventil"/>';
    $tekst(640, 76, 'skifteventil', 'lille');
    // varme-gren til huset
    $linje('M 654 100 L 780 100', $varmeFarve, 5, ' marker-end="url(#pil-' . ($varmeNu ? 'varm' : 'graa') . ')"');
    // varmtvands-gren
    $linje('M 640 114 L 640 190', $vvFarve, 5, ' marker-end="url(#pil-' . ($vv ? 'varm' : 'graa') . ')"');
    $o[] = '<rect x="588" y="196" width="104" height="140" rx="40" class="beholder' . ($vv ? ' aktiv' : '') . '"/>';
    $tekst(640, 232, 'Varmtvand', 'titel');
    $tekst(640, 256, 'top BT7 ' . $vis($id['bt7']), 'lille');
    $tekst(640, 276, 'BT6 ' . $vis($id['bt6']), 'lille');
    $linje('M 640 336 L 640 390', $vvRetur);
    if ($vv) {
        $tekst(640, 306, $koerer ? 'opvarmes nu' : 'varmtvand valgt', 'vv-tekst');
    }

    // --- retur: husets retur (grå under varmtvand) løber sammen med beholderens; derefter fælles retur ---
    $linje('M 780 390 L 640 390', $returFarve, 5);
    $linje('M 640 390 L 420 390 L 420 250', $varmeNu || $vv ? $KOLD : $INAKTIV, 5, ' marker-end="url(#pil-' . ($varmeNu || $vv ? 'kold' : 'graa') . ')"');
    $foeler(590, 390, 'BT3', $vis($vk['bt3']), 32, 'Retur (fælles, efter sammenløb med varmtvand): ' . $navn($vk['bt3']));
    $o[] = '<circle cx="470" cy="390" r="15" class="komponent' . ($koerer || $num($vk['gp1']) > 0 ? ' aktiv' : '') . '"/><path d="M 478 382 L 460 390 L 478 398 Z" fill="var(--text)"/>';
    $tekst(458, 424, 'GP1 ' . $vis($vk['gp1']) . ($vk['modtryk'] !== null ? ' · modtryk ' . $vis($vk['modtryk']) : ''), 'lille', 'end');
    $o[] = '<rect x="496" y="380" width="34" height="20" rx="4" class="komponent"/>';
    $tekst(513, 394, 'BF1', 'lille');
    $tekst(513, 368, 'flow ' . $tal($flowNu, 1, 'l/min'), 'lille');

    // --- ekstra føler lige ved siden af huset ---
    $f1 = $id['foeler1'] ?? null;
    $harF1 = $f1 !== null && isset($points[$f1]) && $points[$f1]['value'] !== null;
    if ($harF1) {
        $o[] = '<g class="foeler"><title>' . $e($navn($f1)) . '</title><rect x="952" y="150" width="96" height="64" rx="8" class="boks"/>';
        $tekst(1000, 170, 'Føler1', 'lille');
        $tekst(1000, 196, $vis($f1), 'vaerdi');
        $o[] = '</g>';
    }

    // --- huset ---
    $o[] = '<path d="M 780 70 L 860 20 L 940 70 L 940 420 L 780 420 Z" class="hus"/>';
    $tekst(860, 92, 'Huset', 'titel');
    // radiator/gulvvarme som slange
    $linje('M 780 100 L 800 100 L 800 140 L 920 140 L 920 180 L 800 180 L 800 220 L 920 220 L 920 260 L 800 260 L 800 300 L 920 300 L 920 340 L 800 340 L 800 390 L 780 390',
        $varmeNu ? 'url(#hus-grad)' : $INAKTIV, 4);
    $o[] = '<rect x="806" y="150" width="108" height="64" rx="8" class="info"/>';
    $tekst(860, 170, 'rum BT50', 'lille');
    $tekst(860, 196, $vis($id['bt50']), 'vaerdi');
    $o[] = '<rect x="806" y="268" width="108" height="64" rx="8" class="info"/>';
    $tekst(860, 288, $vv ? 'BT2 − BT3 (beholder)' : 'BT2 − BT3', 'lille');
    $tekst(860, 314, $tal($d23, 1, '°C'), 'vaerdi');
    // Gulvvarme: hvor mange kredse (termostater) der varmer lige nu – kun når der er gulvvarmedata, som må ses
    if (class_exists('Gulvvarme') && Gulvvarme::harData()) {
        $rk = Gulvvarme::seneste($tid);
        if ($rk) {
            $varmer = array_values(array_filter($rk, fn($r) => (int)$r['varme'] === 1));
            $udg = Gulvvarme::udgange();
            $roer = $roerVarm = [];
            foreach ($rk as $r) {
                foreach (Gulvvarme::fordelerFor((string)$r['navn'], $udg) as $f) {
                    $roer[$f] = true;
                    if ((int)$r['varme'] === 1) {
                        $roerVarm[$f] = true;
                    }
                }
            }
            $nyeste = max(array_map(fn($r) => (int)$r['ts'], $rk));
            $gammel = ($tid ?? time()) - $nyeste > 2 * 3600;
            $titel = 'Varmer nu: ' . ($varmer ? implode(', ', array_map(fn($r) => (string)$r['navn'], $varmer)) : 'ingen')
                . ' · data fra ' . date('d.m. H:i', $nyeste);
            $o[] = '<g class="foeler"><title>' . $e($titel) . '</title><rect x="806" y="222" width="108" height="40" rx="8" class="info gulv"/>';
            $tekst(860, 238, 'Gulvvarme' . ($gammel ? ' (' . date(date('Y-m-d', $nyeste) === date('Y-m-d') ? 'H:i' : 'd.m.', $nyeste) . ')' : ''), 'lille');
            $tekst(860, 255, count($varmer) . ' af ' . count($rk) . ($vv ? ' åbne' : ' varmer'), 'gulv-tal');
            $o[] = '</g>';
            if ($roer) {
                $tekst(860, 412, 'fordelerrør: ' . count($roerVarm) . ' af ' . count($roer) . ($vv ? ' åbne' : ' varmer'), 'lille');
            }
        }
    }
    // Varmtvandsproduktion: huset (og gulvvarmen) får ikke varme fra varmepumpen lige nu
    if ($vv) {
        $o[] = '<rect x="790" y="104" width="140" height="44" rx="8" class="vv-banner"/>';
        $tekst(860, 122, 'Ingen varme til huset', 'vv-banner-tekst');
        $tekst(860, 140, 'varmt vand produceres', 'vv-banner-lille');
    }
    // ude
    $o[] = '<rect x="12" y="290" width="150" height="64" rx="10" class="boks"/>';
    $tekst(87, 312, 'Ude BT1', 'lille');
    $tekst(87, 338, $vis($id['bt1']), 'vaerdi');

    $defs = '<defs>'
        . '<linearGradient id="hus-grad" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="' . $VARM . '"/><stop offset="1" stop-color="' . $KOLD . '"/></linearGradient>';
    foreach (['varm' => $VARM, 'kold' => $KOLD, 'luft' => $LUFT, 'graa' => 'var(--muted)'] as $k => $c) {
        $defs .= '<marker id="pil-' . $k . '" viewBox="0 0 10 10" refX="6" refY="5" markerWidth="4" markerHeight="4" orient="auto-start-reverse"><path d="M0 0 L10 5 L0 10 z" fill="' . $c . '"/></marker>';
    }
    $defs .= '</defs>';
    return '<svg class="vk-tegning" viewBox="0 0 ' . ($harF1 ? 1056 : 950) . ' 450" role="img" aria-label="Tegning af varmepumpens kredse med aktuelle målinger">'
        . $defs . implode('', $o) . '</svg>';
}

/** Øvrige følere på tegningen (findes ud fra de aktuelle punkter). */
function tegning_ekstra_ids(array $points): array
{
    $fp = fn(string $re, array $u = ['°C']) => find_point($points, '', $re, $u);
    return [
        'bt1' => outdoor_id($points), 'bt50' => $fp('/\bBT50\b/u'),
        'bt20' => $fp('/\bBT20\b/u'), 'bt21' => $fp('/\bBT21\b/u'),
        'luft' => $fp('/luftflow|air ?flow/iu', ['m³/h', 'm3/h']),
        'bt6' => $fp('/\bBT6\b/u'), 'bt7' => $fp('/\bBT7\b/u'),
        'tilskud' => internal_addition_id($points),
        'afrim' => afrim_id($points),
        // ventilatorens hastighed (S735: "Ventilatorhastighed udsugning", %); faktisk hastighed frem for indstilling
        'ventilator' => ($v = opt_id('ventilator_id')) !== '' && isset($points[(int)$v]) ? (int)$v
            : (array_values(array_filter(find_points($points, '/ventilator|blæser|\bfan\b|GQ2/iu', ['%']), fn($i) => !$points[$i]['writable']))[0]
               ?? find_points($points, '/ventilator|blæser|\bfan\b|GQ2/iu', ['%'])[0] ?? null),
        // ekstra temperaturføler (S735: "Temperatur Føler1", id 50660) – vises ved huset, hvis den har data
        'foeler1' => isset($points[50660]) ? 50660 : find_point($points, '', '/temperatur ?føler ?1\b|temperature ?sensor ?1\b/iu', ['°C']),
    ];
}

/**
 * Punkterne med værdierne, som de var på tidspunktet $t: seneste måling ≤ $t (højst 3 døgn gammel)
 * for de nævnte id'er; uden måling bliver værdien tom.
 */
function points_paa_tid(array $points, array $ids, int $t): array
{
    $st = db()->prepare('SELECT value FROM ' . t('Readings') . ' WHERE nummer = ? AND parameter_id = ? AND ts <= ? AND ts > ? ORDER BY ts DESC LIMIT 1');
    foreach (array_unique(array_filter($ids, 'is_int')) as $id) {
        if (!isset($points[$id])) {
            continue;
        }
        $st->execute([nummer(), $id, $t, $t - 3 * 86400]);
        $v = $st->fetchColumn();
        $points[$id]['value'] = $v === false ? null : (float)$v;
        $points[$id]['str_val'] = $v === false ? '–' : null;
    }
    return $points;
}

/** Tegningen på et tidspunkt (null = live). */
function tegning_paa(array $points, ?int $tid): string
{
    $vk = heating_circuit_ids($points);
    $p = $tid === null ? $points : points_paa_tid($points, array_values($vk), $tid);
    $num = fn(?int $id) => $id !== null && isset($p[$id]) && $p[$id]['value'] !== null ? (float)$p[$id]['value'] : null;
    $flowNu = $num($vk['flow']) !== null ? $num($vk['flow']) * (($points[$vk['flow']]['unit'] ?? '') === 'l/h' ? 1 / 60 : 1.0) : null;
    $varmeNu = $vk['prio'] === null || $num($vk['prio']) === $vk['prio_varme'];
    return varmekreds_tegning($points, $vk, $varmeNu, $flowNu, $tid);
}

/**
 * Driftsforløb for et døgn i spand á 5 minutter: 'varme' (kompressoren kører på varme – varme til gulvet/huset),
 * 'vv' (varmtvand) eller 'stop'. Bruges til tidslinjen under slideren på forsiden.
 */
function tegning_tidslinje(array $points, int $t0, int $t1): array
{
    $vk = heating_circuit_ids($points);
    $vvKode = null;
    if ($vk['prio'] !== null) {
        foreach (json_decode((string)($points[$vk['prio']]['enum_values'] ?? ''), true) ?: [] as $e) {
            if (preg_match('/^(varmt ?vand|hot ?water)$/iu', trim((string)($e['text'] ?? '')))) {
                $vvKode = (float)$e['value'];
            }
        }
    }
    $hent = function (?int $id) use ($t0, $t1): array {
        if ($id === null) {
            return [];
        }
        $b = db()->prepare('SELECT ts, value FROM ' . t('Readings') . ' WHERE nummer = ? AND parameter_id = ? AND ts < ? ORDER BY ts DESC LIMIT 1');
        $b->execute([nummer(), $id, $t0]);
        $a = db()->prepare('SELECT ts, value FROM ' . t('Readings') . ' WHERE nummer = ? AND parameter_id = ? AND ts >= ? AND ts < ? ORDER BY ts');
        $a->execute([nummer(), $id, $t0, $t1]);
        return array_map(fn($r) => [(int)$r[0], (float)$r[1]], array_merge($b->fetchAll(PDO::FETCH_NUM), $a->fetchAll(PDO::FETCH_NUM)));
    };
    $prio = $hent($vk['prio']);
    $hz = $hent($vk['hz']);
    $afId = afrim_id($points);
    $af = $hent($afId);
    $ia = 0;
    $vaerdi = function (array $s, int &$i, int $t): ?float {
        while ($i + 1 < count($s) && $s[$i + 1][0] <= $t) {
            $i++;
        }
        return $s && $s[$i][0] <= $t ? $s[$i][1] : null;
    };
    $ud = [];
    $ip = $ih = 0;
    $slut = min($t1, time());
    for ($t = $t0; $t < $slut; $t += 300) {
        $m = $t + 150;
        $h = $vaerdi($hz, $ih, $m);
        $p = $vaerdi($prio, $ip, $m);
        $a = $af ? $vaerdi($af, $ia, $m) : null;
        if ($a !== null && afrim_aktiv($points[$afId], $a)) {
            $ud[] = 'afrim';
        } elseif ($h === null && $p === null) {
            $ud[] = 'ingen';
        } elseif ($h !== null && $h < 1) {
            $ud[] = 'stop';
        } elseif ($p !== null && $vvKode !== null && $p === $vvKode) {
            $ud[] = 'vv';
        } elseif ($p === null || $p === $vk['prio_varme']) {
            $ud[] = 'varme';
        } else {
            $ud[] = 'stop';
        }
    }
    return $ud;
}

/**
 * Parameteren der viser afrimning: valgt under Indstillinger ('afrim_id'), ellers en ikke-skrivbar parameter
 * med afrimning/defrost i navnet (ikke tællere, tider, temperaturer eller indstillinger).
 */
function afrim_id(array $points): ?int
{
    $c = opt_id('afrim_id');
    if ($c !== '' && isset($points[(int)$c])) {
        return (int)$c;
    }
    // En statusparameter med tilstanden "Afrimer" (S735: 1965 "Kompressormodul status") foretrækkes
    $status = [];
    foreach ($points as $id => $p) {
        if (!empty($p['enum_values']) && preg_match('/"text"\s*:\s*"[^"]*(afrim|defrost)/iu', (string)$p['enum_values'])) {
            $status[] = (int)$id;
        }
    }
    if ($status) {
        return in_array(1965, $status, true) ? 1965 : $status[0];
    }
    $kand = [];
    foreach ($points as $id => $p) {
        $n = str_replace("\u{AD}", '', (string)$p['name']);
        if ($p['writable'] || !preg_match('/afrim|defrost/iu', $n)
            || preg_match('/tid|time|interval|antal|count|temp|°|grænse|limit|indstil|setting|start|stop|min|max|sidste|last/iu', $n)) {
            continue;
        }
        // foretræk tilstande (enum) og til/fra-værdier
        $kand[(int)$id] = empty($p['enum_values']) ? 1 : 0;
    }
    asort($kand);
    return $kand ? (int)array_key_first($kand) : null;
}

/** Er værdien $v for afrimningsparameteren "aktiv"? */
function afrim_aktiv(array $p, ?float $v): bool
{
    if ($v === null) {
        return false;
    }
    $enum = json_decode((string)($p['enum_values'] ?? ''), true) ?: [];
    // statusparameter med flere tilstande: kun tilstanden "Afrimer"/"Defrost" tæller
    if (array_filter($enum, fn($e) => preg_match('/afrim|defrost/iu', (string)($e['text'] ?? '')))) {
        foreach ($enum as $e) {
            if ((string)($e['value'] ?? '') === (string)(int)$v) {
                return (bool)preg_match('/afrim|defrost/iu', (string)($e['text'] ?? ''));
            }
        }
        return false;
    }
    foreach ($enum as $e) {
        if ((string)($e['value'] ?? '') === (string)(int)$v) {
            $t = mb_strtolower(trim((string)($e['text'] ?? '')));
            return !preg_match('/^(fra|off|nej|no|inaktiv|inactive|0)$/u', $t);
        }
    }
    return $v != 0.0;
}
