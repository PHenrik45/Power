<?php
/**
 * Henter data fra myUplink og gemmer i databasen – for hver forbundet varmepumpe (nummer).
 * Kun som cron på webhotellet (hvert 5.–10. minut):
 *     php /sti/til/public_html/Web/Power/collect.php
 * Hurtig opsamling (hvert minut) af kun de parametre, der skifter hurtigt – fx afrimning:
 *     php /sti/til/public_html/Web/Power/collect.php hurtig
 * Hent elpriser med det samme (ellers højst én gang i timen):
 *     php /sti/til/public_html/Web/Power/collect.php priser
 *
 * Kan ikke kaldes via web (giver 404).
 */
declare(strict_types=1);

// Cron på webhoteller kører ofte php-cgi i stedet for php-cli: begge har ingen REQUEST_METHOD
if (!(PHP_SAPI === 'cli' || empty($_SERVER['REQUEST_METHOD']))) {
    http_response_code(404);
    exit;
}
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/MyUplink.php';
require __DIR__ . '/lib/Elpris.php';

$args = $argv ?? [];
$via  = 'cron (' . PHP_SAPI . ')';
$fast = in_array('hurtig', $args, true);
$forcePrices = in_array('priser', $args, true);
@set_time_limit(300);

// Undgå at to kørsler overlapper
$lock = @fopen(sys_get_temp_dir() . '/vp_collect_' . md5(__DIR__) . ($fast ? '_hurtig' : '') . '.lock', 'c')
    ?: @fopen(__DIR__ . '/.collect' . ($fast ? '_hurtig' : '') . '.lock', 'c');
if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) {
    exit("Kører allerede\n");
}

try {
    check_tables();
    $api = MyUplink::fromConfig();
} catch (Throwable $e) {
    error_log('collect.php: ' . $e->getMessage());
    echo 'FEJL: ' . $e->getMessage() . "\n";
    exit(1);
}

$fejl = 0;
foreach (MyUplink::connectedNumbers() as $nr) {
    Nummer::set($nr);
    try {
        $msg = collect_one($api, $fast, $forcePrices);
        if (!$fast) {
            run_log(true, $via, $msg);
        }
        echo "[$nr] $msg\n";
    } catch (Throwable $e) {
        $fejl++;
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        error_log("collect.php [$nr]: " . $e->getMessage());
        if (!$fast) {
            run_log(false, $via, 'FEJL: ' . $e->getMessage());
        }
        echo "[$nr] FEJL: " . $e->getMessage() . "\n";
    }
}
Nummer::set(null);
exit($fejl ? 1 : 0);

/** Log af forespørgsler efter ekstra parametre (varmekurve m.m.) – vises under Indstillinger. Seneste 40. */
function kurve_diag(array $ids, bool $ok, array $svar, string $fejl = ''): void
{
    sort($ids);
    $ud = [];
    foreach ($svar as $p) {
        $ud[] = ['id' => (int)($p['parameterId'] ?? 0), 'navn' => mb_substr((string)($p['parameterName'] ?? ''), 0, 60),
            'v' => $p['value'] ?? null, 'str' => mb_substr((string)($p['strVal'] ?? ''), 0, 30)];
    }
    $log = json_decode((string)meta_get('kurve_diag'), true) ?: [];
    $log[] = ['t' => time(), 'ids' => count($ids) > 12 ? $ids[0] . '–' . end($ids) . ' (' . count($ids) . ' id\'er)' : implode(', ', $ids),
        'ok' => $ok, 'n' => count($svar), 'svar' => array_slice($ud, 0, 50), 'fejl' => mb_substr($fejl, 0, 300)];
    meta_set('kurve_diag', json_encode(array_slice($log, -40), JSON_UNESCAPED_UNICODE));
}

/** Opsamling for det aktive nummer. Returnerer en kort status. */
function collect_one(MyUplink $api, bool $fast, bool $forcePrices): string
{
    $now = time();
    $pdo = db();
    $nr  = nummer();

    // --- System og enhed (gemt ved forbindelse; ellers første enhed på kontoen) ---
    $deviceId = (string)meta_get('device_id');
    if ($deviceId === '' && $nr === ejer_nummer()) {
        $deviceId = (string)((cfg('myuplink') ?? [])['device_id'] ?? '');
    }
    $systemId = (string)meta_get('system_id');
    if ($deviceId === '' || $systemId === '') {
        [$systemId, $deviceId] = $api->pickDevice($deviceId);
    }

    // --- Parametre ---
    if ($fast) {
        $fastIds = array_map('intval', array_filter(explode(',', str_replace(' ', '', opt_id('hurtig_ids')))));
        $src = defrost_source(load_points());
        if ($src && $src['id']) {
            $fastIds[] = (int)$src['id'];
        }
        $fastIds = array_values(array_unique(array_filter($fastIds)));
        if (!$fastIds) {
            return 'Hurtig: ingen parametre at hente';
        }
        $points = $api->points($deviceId, $fastIds);
    } else {
        $points = $api->points($deviceId);
        // Varmekurve og forskydning for klimasystem 1 er ikke altid med i den fulde liste: spørg efter dem direkte.
        // Kendte id'er: 47007 (kurve) og 47011 (forskydning). Findes kurven ikke dér, søges der en gang om ugen
        // i 47000–47100 efter en parameter med "kurve"/"curve" i navnet; fundne id'er huskes i Meta 'kurve_ids'.
        $kendte = array_map(fn($p) => (int)($p['parameterId'] ?? 0), $points);
        $husk = array_map('intval', array_filter(explode(',', (string)meta_get('kurve_ids'))));
        // valgt selv under Indstillinger: hentes altid
        $valgt = array_map('intval', array_filter([opt_id('kurve_id'), opt_id('offset_id'), opt_id('min_fremlob_id'), opt_id('max_fremlob_id')], 'ctype_digit'));
        $husk = array_values(array_unique(array_merge($husk, $valgt)));
        $faste = array_merge(...array_values(PUMPE_INDSTILLINGER));
        $spoerg = array_values(array_diff(array_unique(array_merge($faste, $husk)), $kendte));
        $erKurve = fn(string $n) => preg_match('/kurve|curve|hældning|slope/iu', $n) && !preg_match('/min|max|køl|cool|forskyd|offset|shift/iu', $n);
        $harKurve = (bool)array_filter($points, fn($p) => $erKurve((string)($p['parameterName'] ?? '')));
        $sonde = !$harKurve && time() - (int)meta_get('kurve_sonde3') > 7 * 86400;
        if ($sonde) {
            meta_set('kurve_sonde3', (string)time());
            // S-serien bruger andre id'er end F-serien: søg også omkring de id'er, forskydningen har
            $omkring = range(47000, 47100);
            foreach ($points as $p) {
                $n = (string)($p['parameterName'] ?? '');
                if (preg_match('/forskydning|offset/iu', $n) && !preg_match('/køl|cool|varmtvand|hot water|rum|room|ventil|pris|price/iu', $n)) {
                    $i = (int)($p['parameterId'] ?? 0);
                    $omkring = array_merge($omkring, range(max(1, $i - 60), $i + 60));
                }
            }
            $spoerg = array_values(array_diff(array_unique(array_merge($spoerg, $omkring)), $kendte));
        }
        // Id'er, som myUplink har afvist enkeltvis, hviler en uge (ellers koster de kald ved hver kørsel)
        $ukendte = array_filter(json_decode((string)meta_get('kurve_ukendte'), true) ?: [], fn($t) => time() - (int)$t < 7 * 86400);
        $spoerg = array_values(array_diff($spoerg, array_map('intval', array_keys($ukendte))));
        // Diagnose bestilt fra Indstillinger: spørg efter hvert kandidat-id for sig og log svarene
        $diagNu = meta_get('kurve_diag_nu') === '1';
        if ($diagNu) {
            meta_delete('kurve_diag_nu');
            $spoerg = array_values(array_unique(array_merge($spoerg, $faste, $valgt)));
        }
        if ($spoerg && ($diagNu || $sonde || $husk || time() - (int)meta_get('kurve_forsoeg') > 86400)) {
            meta_set('kurve_forsoeg', (string)time());
            $svar = [];
            $hent = function (array $ids) use ($api, $deviceId, &$svar, &$ukendte): bool {
                try {
                    $r = $api->points($deviceId, $ids);
                    $svar = array_merge($svar, $r);
                    kurve_diag($ids, true, $r);
                    if (count($ids) === 1 && !$r) {
                        $ukendte[$ids[0]] = time();
                    }
                    return true;
                } catch (Throwable $e) {
                    error_log('collect varmekurve: ' . $e->getMessage());
                    kurve_diag($ids, false, [], $e->getMessage());
                    if (count($ids) === 1 && str_contains($e->getMessage(), 'HTTP 4')) {
                        $ukendte[$ids[0]] = time();
                    }
                    return false;
                }
            };
            if ($diagNu) {
                foreach (array_values(array_unique(array_merge($faste, $valgt))) as $id) {
                    $hent([$id]);
                }
                $hent(array_values(array_unique(array_merge($faste, $valgt))));   // samme id'er i én forespørgsel
                // bred søgning: alle id'er 3400–3899 (S-seriens område omkring forskydningen 3671), uanset navn
                foreach (array_chunk(range(3400, 3899), 50) as $bid) {
                    $hent($bid);
                }
            } else {
                foreach (array_chunk($spoerg, 50) as $bid) {   // ikke for mange id'er i én forespørgsel
                    // fejler en samlet forespørgsel (fx pga. ét ukendt id), prøves de vigtige id'er enkeltvis
                    if (!$hent($bid)) {
                        foreach (array_intersect($bid, array_merge($faste, $husk)) as $id) {
                            $hent([$id]);
                        }
                    }
                }
            }
            try {
                foreach ($svar as $p) {
                    $id = (int)($p['parameterId'] ?? 0);
                    $navn = (string)($p['parameterName'] ?? '');
                    // kurve og forskydning (også dem, der ikke vælges automatisk, så de kan ses under Alle parametre)
                    $kurve = $erKurve($navn) || (preg_match('/forskydning|offset/iu', $navn) && !preg_match('/køl|cool|varmtvand|hot water|ventil/iu', $navn));
                    if ($id === 0 || in_array($id, $kendte, true) || !(in_array($id, $faste, true) || in_array($id, $husk, true) || $kurve)) {
                        continue;
                    }
                    $points[] = $p;
                    $kendte[] = $id;
                    if (!in_array($id, $husk, true)) {
                        $husk[] = $id;
                    }
                }
                meta_set('kurve_ids', implode(',', $husk));
                meta_set('kurve_ukendte', json_encode($ukendte));
            } catch (Throwable $e) {
                error_log('collect varmekurve: ' . $e->getMessage());
            }
        }
    }
    $last = [];
    $st = $pdo->prepare('SELECT parameter_id, value FROM ' . t('Points') . ' WHERE nummer = ?');
    $st->execute([$nr]);
    foreach ($st as $r) {
        $last[(int)$r['parameter_id']] = $r['value'];
    }

    $upPoint = $pdo->prepare('INSERT INTO ' . t('Points') . '
        (nummer, parameter_id, name, category, unit, writable, value, str_val, enum_values, ts, updated)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE name=VALUES(name), category=VALUES(category), unit=VALUES(unit),
            writable=VALUES(writable), value=VALUES(value), str_val=VALUES(str_val),
            enum_values=VALUES(enum_values), ts=VALUES(ts), updated=VALUES(updated)');
    $insReading = $pdo->prepare('INSERT IGNORE INTO ' . t('Readings') . ' (nummer, parameter_id, ts, value) VALUES (?, ?, ?, ?)');

    $pdo->beginTransaction();
    $n = 0;
    foreach ($points as $p) {
        $id = (int)($p['parameterId'] ?? 0);
        if ($id === 0) {
            continue;
        }
        $value    = is_numeric($p['value'] ?? null) ? (float)$p['value'] : null;
        $ts       = !empty($p['timestamp']) ? (strtotime($p['timestamp']) ?: $now) : $now;
        $writable = !empty($p['writable']);
        $enums    = !empty($p['enumValues']) ? json_encode($p['enumValues'], JSON_UNESCAPED_UNICODE) : null;
        // Tekstværdi uden kendte koder: giv den en fast talkode, så den logges over tid
        if ($enums === null && is_text_value($p['strVal'] ?? null)) {
            [$value, $enums] = text_code($id, $value, trim((string)$p['strVal']));
        }

        $upPoint->execute([
            $nr,
            $id,
            mb_substr(trim((string)($p['parameterName'] ?? (string)$id)), 0, 255),
            mb_substr((string)($p['category'] ?? ''), 0, 255),
            mb_substr((string)($p['parameterUnit'] ?? ''), 0, 32),
            $writable ? 1 : 0,
            $value,
            isset($p['strVal']) ? mb_substr((string)$p['strVal'], 0, 255) : null,
            $enums,
            $ts,
            $now,
        ]);

        // Historik: målinger gemmes hver gang, indstillinger kun når de ændres
        if ($value !== null) {
            $changed = !array_key_exists($id, $last) || (string)$last[$id] !== (string)$value;
            if ((!$writable && !$fast) || $changed) { // hurtig: kun skift
                $insReading->execute([$nr, $id, $now, $value]);
            }
        }
        $n++;
    }
    $pdo->commit();
    if ($fast) {
        meta_set('last_fast', json_encode(['t' => $now, 'n' => $n]));
        return "Hurtig: $n parametre hentet";
    }
    meta_set('last_collect', (string)$now);

    // --- Timegennemsnit for de seneste 3 timer ---
    $from = intdiv($now, 3600) * 3600 - 2 * 3600;
    $pdo->prepare('INSERT INTO ' . t('Hourly') . ' (nummer, parameter_id, hour_ts, avg_value, min_value, max_value, n)
        SELECT nummer, parameter_id, ts - MOD(ts, 3600) AS h, AVG(value), MIN(value), MAX(value), COUNT(*)
        FROM ' . t('Readings') . ' WHERE nummer = ? AND ts >= ?
        GROUP BY nummer, parameter_id, h
        ON DUPLICATE KEY UPDATE avg_value=VALUES(avg_value), min_value=VALUES(min_value),
            max_value=VALUES(max_value), n=VALUES(n)')->execute([$nr, $from]);

    // --- Oprydning af rå data (højst én gang i døgnet) ---
    if ((int)meta_get('last_cleanup') < $now - 86400) {
        $days = max(2, (int)(cfg('raa_dage') ?? 35));
        $pdo->prepare('DELETE FROM ' . t('Readings') . ' WHERE nummer = ? AND ts < ?')->execute([$nr, $now - $days * 86400]);
        meta_set('last_cleanup', (string)$now);
    }

    // --- Alarmer ---
    $alarmMsg = '';
    if ($systemId !== '') {
        try {
            $alarmMsg = sync_alarms($api->activeAlarms($systemId)['notifications'] ?? [], $now);
        } catch (Throwable $e) {
            $alarmMsg = 'Alarmer kunne ikke hentes: ' . $e->getMessage();
        }
    }

    // --- Elpriser (højst én gang i timen, eller med argumentet 'priser') ---
    $priceMsg = '';
    if ((int)meta_get('last_prices') < $now - 3600 || $forcePrices) {
        try {
            $fst = $pdo->prepare('SELECT MIN(hour_ts) FROM ' . t('Hourly') . ' WHERE nummer = ?');
            $fst->execute([$nr]);
            $first = (int)$fst->fetchColumn();
            $done  = (int)meta_get('prices_until');
            // Første gang: fra første måling; derefter de seneste 2 døgn (tariffer kan rettes) + i morgen
            $from  = $done ? $done - 2 * 86400 : ($first ?: $now - 7 * 86400);
            $from  = max($from, $now - 400 * 86400);
            $to    = strtotime('tomorrow +1 day');
            $cnt   = (new Elpris())->update($from, $to);
            meta_set('last_prices', (string)$now);
            meta_set('prices_until', (string)min($now, $to));
            $priceMsg = " $cnt timepriser opdateret.";
        } catch (Throwable $e) {
            $priceMsg = ' Elpriser kunne ikke hentes: ' . $e->getMessage();
        }
    }

    return "OK: $n parametre gemt. $alarmMsg$priceMsg";
}

/** Gemmer resultatet af seneste kørsel for det aktive nummer, så det kan ses på siden. */
function run_log(bool $ok, string $via, string $msg): void
{
    try {
        meta_set('last_run', json_encode(['t' => time(), 'ok' => $ok, 'via' => $via, 'msg' => mb_substr($msg, 0, 500)], JSON_UNESCAPED_UNICODE));
    } catch (Throwable $e) {
        error_log('collect.php run_log: ' . $e->getMessage());
    }
}

/** Mailadresse til alarmer for det aktive nummer: personlig indstilling, for ejeren også config.php. */
function alarm_mail_to(): string
{
    $to = trim((string)(indstillinger()['mail_til'] ?? ''));
    if ($to === '' && nummer() === ejer_nummer()) {
        $mail = cfg('mail') ?? [];
        $to = !empty($mail['aktiv']) ? trim((string)($mail['til'] ?? '')) : '';
    }
    return filter_var($to, FILTER_VALIDATE_EMAIL) ? $to : '';
}

function sync_alarms(array $notifications, int $now): string
{
    $pdo = db();
    $nr = nummer();
    $seen = [];
    $ins = $pdo->prepare('INSERT INTO ' . t('Alarms') . '
        (nummer, alarm_key, alarm_number, severity, header, description, created, last_seen, active)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)
        ON DUPLICATE KEY UPDATE last_seen=VALUES(last_seen), active=1,
            header=VALUES(header), description=VALUES(description)');
    foreach ($notifications as $a) {
        $created = !empty($a['createdDatetime']) ? (strtotime($a['createdDatetime']) ?: $now) : $now;
        $key = ($a['alarmNumber'] ?? '') . '@' . ($a['createdDatetime'] ?? ($a['id'] ?? $created));
        $seen[] = mb_substr($key, 0, 191);
        $ins->execute([
            $nr,
            mb_substr($key, 0, 191),
            isset($a['alarmNumber']) ? (int)$a['alarmNumber'] : null,
            isset($a['severity']) ? (int)$a['severity'] : null,
            mb_substr((string)($a['header'] ?? 'Alarm'), 0, 255),
            (string)($a['description'] ?? ''),
            $created,
            $now,
        ]);
    }
    // Alarmer der ikke længere er aktive
    if ($seen) {
        $ph = implode(',', array_fill(0, count($seen), '?'));
        $pdo->prepare('UPDATE ' . t('Alarms') . " SET active = 0 WHERE nummer = ? AND active = 1 AND alarm_key NOT IN ($ph)")
            ->execute([$nr, ...$seen]);
    } else {
        $pdo->prepare('UPDATE ' . t('Alarms') . ' SET active = 0 WHERE nummer = ? AND active = 1')->execute([$nr]);
    }

    // Mail om nye alarmer
    $to = alarm_mail_to();
    $st = $pdo->prepare('SELECT * FROM ' . t('Alarms') . ' WHERE nummer = ? AND active = 1 AND mailed = 0');
    $st->execute([$nr]);
    $new = $st->fetchAll();
    if ($new && $to !== '') {
        $mail = cfg('mail') ?? [];
        $body = "Nye alarmer fra varmepumpen:\n\n";
        foreach ($new as $a) {
            $body .= '- ' . date('d-m-Y H:i', (int)$a['created']) . ': '
                . ($a['alarm_number'] ? "[{$a['alarm_number']}] " : '')
                . $a['header'] . "\n  " . trim((string)$a['description']) . "\n\n";
        }
        $headers = 'From: ' . ($mail['fra'] ?? '') . "\r\n" . "Content-Type: text/plain; charset=UTF-8\r\n";
        $subject = '=?UTF-8?B?' . base64_encode((string)($mail['emne'] ?? 'Varmepumpe: alarm')) . '?=';
        if (@mail($to, $subject, $body, $headers)) {
            $pdo->prepare('UPDATE ' . t('Alarms') . ' SET mailed = 1 WHERE nummer = ? AND active = 1 AND mailed = 0')->execute([$nr]);
        }
    }
    return count($notifications) . ' aktive alarmer.';
}
