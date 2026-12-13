<?php
/**
 * Henter data fra myUplink og gemmer i databasen.
 * Kør hvert 5.–10. minut, enten som cron på webhotellet:
 *     php /sti/til/public_html/Web/Power/collect.php
 * eller via URL (fx fra en ekstern cron-tjeneste):
 *     https://.../Power/collect.php?key=<cron_key>
 *
 * Hurtig opsamling (hvert minut) af kun de parametre, der skifter hurtigt – fx afrimning:
 *     php /sti/til/public_html/Web/Power/collect.php hurtig
 *     https://.../Power/collect.php?key=<cron_key>&hurtig=1
 * Gemmer kun, når værdien skifter. Parametre: afrimningens kilde + 'hurtig_ids' i config.php.
 */
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/MyUplink.php';
require __DIR__ . '/lib/Elpris.php';

// Cron på webhoteller kører ofte php-cgi i stedet for php-cli: begge har ingen REQUEST_METHOD
$cli = PHP_SAPI === 'cli' || empty($_SERVER['REQUEST_METHOD']);
$via = $cli ? 'cron (' . PHP_SAPI . ')' : 'web';
$fast = in_array('hurtig', $argv ?? [], true) || !empty($_GET['hurtig']);
if (!$cli) {
    header('Content-Type: text/plain; charset=utf-8');
    $key   = cfg_find('cron_key');
    $given = trim((string)($_GET['key'] ?? ''));
    // '+' i en URL bliver til mellemrum – tillad begge
    if ($key !== '' && !hash_equals($key, $given) && hash_equals($key, str_replace(' ', '+', $given))) {
        $given = $key;
    }
    if ($key === '') {
        http_response_code(403);
        run_log(false, $via, "cron_key mangler eller er tom i config.php\n");
        exit("cron_key mangler eller er tom i config.php\n");
    }
    if ($given === '') {
        http_response_code(403);
        run_log(false, $via, "Ingen nøgle i URL'en – brug collect.php?key=...\n");
        exit("Ingen nøgle i URL'en – brug collect.php?key=...\n");
    }
    if (!hash_equals($key, $given)) {
        http_response_code(403);
        run_log(false, $via, "Forkert nøgle (config.php har " . strlen($key) . " tegn, URL'en " . strlen($given) . " tegn)\n");
        exit("Forkert nøgle (config.php har " . strlen($key) . " tegn, URL'en " . strlen($given) . " tegn)\n");
    }
}

// Undgå at to kørsler overlapper
$lock = @fopen(sys_get_temp_dir() . '/vp_collect_' . md5(__DIR__) . '.lock', 'c')
    ?: @fopen(__DIR__ . '/.collect.lock', 'c');
if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) {
    exit("Kører allerede\n");
}

try {
    ensure_schema();
    $mu     = cfg('myuplink') ?? [];
    $clientId     = cfg_find('myuplinkIdentifier') ?: (string)($mu['client_id'] ?? '');
    $clientSecret = cfg_find('myuplinkSecret') ?: (string)($mu['client_secret'] ?? '');
    if ($clientId === '' || $clientSecret === '') {
        throw new RuntimeException("myUplink-nøgler mangler: udfyld 'myuplinkIdentifier' og 'myuplinkSecret' i config.php");
    }
    $api = new MyUplink($clientId, $clientSecret, $mu['sprog'] ?? 'da-DK');
    $now = time();

    // --- Find system og enhed (caches i Meta) ---
    $deviceId = (string)($mu['device_id'] ?? '') ?: (string)meta_get('device_id');
    $systemId = (string)meta_get('system_id');
    if ($deviceId === '' || $systemId === '') {
        $systems = $api->systems()['systems'] ?? [];
        foreach ($systems as $s) {
            foreach ($s['devices'] ?? [] as $d) {
                if ($deviceId === '' || $deviceId === (string)$d['id']) {
                    $deviceId = (string)$d['id'];
                    $systemId = (string)$s['systemId'];
                    meta_set('device_name', (string)($d['product']['name'] ?? $s['name'] ?? ''));
                    break 2;
                }
            }
        }
        if ($deviceId === '') {
            throw new RuntimeException('Ingen enheder fundet på myUplink-kontoen');
        }
        meta_set('device_id', $deviceId);
        meta_set('system_id', $systemId);
    }

    // --- Parametre ---
    $pdo = db();
    if ($fast) {
        $fastIds = array_map('intval', array_filter(explode(',', str_replace(' ', '', cfg_find('hurtig_ids')))));
        $src = defrost_source(load_points());
        if ($src && $src['id']) {
            $fastIds[] = (int)$src['id'];
        }
        $fastIds = array_values(array_unique(array_filter($fastIds)));
        if (!$fastIds) {
            exit("Hurtig: ingen parametre at hente (afrimning ikke fundet, og 'hurtig_ids' er tom)\n");
        }
        $points = $api->points($deviceId, $fastIds);
    } else {
        $points = $api->points($deviceId);
    }
    $last = [];
    foreach ($pdo->query('SELECT parameter_id, value FROM ' . t('Points')) as $r) {
        $last[(int)$r['parameter_id']] = $r['value'];
    }

    $upPoint = $pdo->prepare('INSERT INTO ' . t('Points') . '
        (parameter_id, name, category, unit, writable, value, str_val, enum_values, ts, updated)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE name=VALUES(name), category=VALUES(category), unit=VALUES(unit),
            writable=VALUES(writable), value=VALUES(value), str_val=VALUES(str_val),
            enum_values=VALUES(enum_values), ts=VALUES(ts), updated=VALUES(updated)');
    $insReading = $pdo->prepare('INSERT IGNORE INTO ' . t('Readings') . ' (parameter_id, ts, value) VALUES (?, ?, ?)');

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
                $insReading->execute([$id, $now, $value]);
            }
        }
        $n++;
    }
    $pdo->commit();
    if ($fast) {
        meta_set('last_fast', json_encode(['t' => $now, 'n' => $n]));
        echo "Hurtig: $n parametre hentet\n";
        exit;
    }
    meta_set('last_collect', (string)$now);

    // --- Timegennemsnit for de seneste 3 timer ---
    $from = intdiv($now, 3600) * 3600 - 2 * 3600;
    $pdo->prepare('INSERT INTO ' . t('Hourly') . ' (parameter_id, hour_ts, avg_value, min_value, max_value, n)
        SELECT parameter_id, ts - MOD(ts, 3600) AS h, AVG(value), MIN(value), MAX(value), COUNT(*)
        FROM ' . t('Readings') . ' WHERE ts >= ?
        GROUP BY parameter_id, h
        ON DUPLICATE KEY UPDATE avg_value=VALUES(avg_value), min_value=VALUES(min_value),
            max_value=VALUES(max_value), n=VALUES(n)')->execute([$from]);

    // --- Oprydning af rå data (højst én gang i døgnet) ---
    if ((int)meta_get('last_cleanup') < $now - 86400) {
        $days = max(2, (int)(cfg('raa_dage') ?? 35));
        $pdo->prepare('DELETE FROM ' . t('Readings') . ' WHERE ts < ?')->execute([$now - $days * 86400]);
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

    // --- Elpriser (højst én gang i timen, eller hvis ?priser=1) ---
    $priceMsg = '';
    if ((int)meta_get('last_prices') < $now - 3600 || !empty($_GET['priser'])) {
        try {
            $first = (int)$pdo->query('SELECT MIN(hour_ts) FROM ' . t('Hourly'))->fetchColumn();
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

    $msg = "OK: $n parametre gemt. $alarmMsg$priceMsg";
    run_log(true, $via, $msg);
    echo $msg . "\n";
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    error_log('collect.php: ' . $e->getMessage());
    run_log(false, $via, 'FEJL: ' . $e->getMessage());
    echo 'FEJL: ' . $e->getMessage() . "\n";
    exit(1);
}

/** Gemmer resultatet af seneste kørsel, så det kan ses på siden. */
function run_log(bool $ok, string $via, string $msg): void
{
    try {
        ensure_schema();
        meta_set('last_run', json_encode(['t' => time(), 'ok' => $ok, 'via' => $via, 'msg' => mb_substr($msg, 0, 500)], JSON_UNESCAPED_UNICODE));
    } catch (Throwable $e) {
        error_log('collect.php run_log: ' . $e->getMessage());
    }
}

function sync_alarms(array $notifications, int $now): string
{
    $pdo = db();
    $seen = [];
    $ins = $pdo->prepare('INSERT INTO ' . t('Alarms') . '
        (alarm_key, alarm_number, severity, header, description, created, last_seen, active)
        VALUES (?, ?, ?, ?, ?, ?, ?, 1)
        ON DUPLICATE KEY UPDATE last_seen=VALUES(last_seen), active=1,
            header=VALUES(header), description=VALUES(description)');
    foreach ($notifications as $a) {
        $created = !empty($a['createdDatetime']) ? (strtotime($a['createdDatetime']) ?: $now) : $now;
        $key = ($a['alarmNumber'] ?? '') . '@' . ($a['createdDatetime'] ?? ($a['id'] ?? $created));
        $seen[] = $key;
        $ins->execute([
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
        $pdo->prepare('UPDATE ' . t('Alarms') . " SET active = 0 WHERE active = 1 AND alarm_key NOT IN ($ph)")->execute($seen);
    } else {
        $pdo->exec('UPDATE ' . t('Alarms') . ' SET active = 0 WHERE active = 1');
    }

    // Mail om nye alarmer
    $mail = cfg('mail') ?? [];
    $new = $pdo->query('SELECT * FROM ' . t('Alarms') . ' WHERE active = 1 AND mailed = 0')->fetchAll();
    if ($new && !empty($mail['aktiv']) && !empty($mail['til'])) {
        $body = "Nye alarmer fra varmepumpen:\n\n";
        foreach ($new as $a) {
            $body .= '- ' . date('d-m-Y H:i', (int)$a['created']) . ': '
                . ($a['alarm_number'] ? "[{$a['alarm_number']}] " : '')
                . $a['header'] . "\n  " . trim((string)$a['description']) . "\n\n";
        }
        $headers = 'From: ' . ($mail['fra'] ?? '') . "\r\n" . "Content-Type: text/plain; charset=UTF-8\r\n";
        $subject = '=?UTF-8?B?' . base64_encode((string)($mail['emne'] ?? 'Varmepumpe: alarm')) . '?=';
        if (@mail($mail['til'], $subject, $body, $headers)) {
            $pdo->exec('UPDATE ' . t('Alarms') . ' SET mailed = 1 WHERE active = 1 AND mailed = 0');
        }
    }
    return count($notifications) . ' aktive alarmer.';
}
