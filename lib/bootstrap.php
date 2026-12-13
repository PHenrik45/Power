<?php
declare(strict_types=1);

date_default_timezone_set('Europe/Copenhagen');

function cfg(?string $key = null)
{
    static $cfg = null;
    if ($cfg === null) {
        $file = dirname(__DIR__) . '/config.php';
        if (!is_file($file)) {
            http_response_code(500);
            exit('config.php mangler – se config.example.php');
        }
        $cfg = require $file;
    }
    return $key === null ? $cfg : ($cfg[$key] ?? null);
}

/**
 * Finder en værdi hvor som helst i config.php (fx under 'Token' eller 'Tokens'),
 * uanset store/små bogstaver. Returnerer '' hvis den ikke findes.
 */
function cfg_find(string $name, ?array $arr = null): string
{
    $arr ??= cfg();
    $want = strtolower(str_replace(['-', ' '], '_', $name));
    foreach ($arr as $k => $v) {
        if (is_string($k) && is_scalar($v) && strtolower(str_replace(['-', ' '], '_', trim($k))) === $want) {
            return trim((string)$v);
        }
    }
    foreach ($arr as $v) {
        if (is_array($v) && ($found = cfg_find($name, $v)) !== '') {
            return $found;
        }
    }
    return '';
}

/** Faktisk (backtick-escaped) tabelnavn ud fra synonym i config. */
function t(string $synonym): string
{
    $defaults = [
        'Points' => 'vp_points', 'Readings' => 'vp_readings', 'Hourly' => 'vp_hourly',
        'Alarms' => 'vp_alarms', 'Meta' => 'vp_meta', 'Prices' => 'vp_prices',
    ];
    $name = cfg('tables')[$synonym] ?? $defaults[$synonym] ?? $synonym;
    return '`' . str_replace('`', '``', $name) . '`';
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $c = cfg('db');
        $dsn = sprintf('mysql:host=%s;dbname=%s;charset=%s', $c['host'], $c['database'], $c['charset'] ?? 'utf8mb4');
        $pdo = new PDO($dsn, $c['user'], $c['password'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    }
    return $pdo;
}

function meta_get(string $key): ?string
{
    $st = db()->prepare('SELECT v FROM ' . t('Meta') . ' WHERE k = ?');
    $st->execute([$key]);
    $v = $st->fetchColumn();
    return $v === false ? null : $v;
}

function meta_set(string $key, string $value): void
{
    db()->prepare('INSERT INTO ' . t('Meta') . ' (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')
        ->execute([$key, $value]);
}

function ensure_schema(): void
{
    $pdo = db();
    $pdo->exec('CREATE TABLE IF NOT EXISTS ' . t('Meta') . ' (
        k VARCHAR(64) NOT NULL PRIMARY KEY,
        v TEXT NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

    $pdo->exec('CREATE TABLE IF NOT EXISTS ' . t('Points') . ' (
        parameter_id INT NOT NULL PRIMARY KEY,
        name VARCHAR(255) NOT NULL,
        category VARCHAR(255) NOT NULL DEFAULT \'\',
        unit VARCHAR(32) NOT NULL DEFAULT \'\',
        writable TINYINT(1) NOT NULL DEFAULT 0,
        value DOUBLE NULL,
        str_val VARCHAR(255) NULL,
        enum_values TEXT NULL,
        ts INT UNSIGNED NOT NULL,
        updated INT UNSIGNED NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

    $pdo->exec('CREATE TABLE IF NOT EXISTS ' . t('Readings') . ' (
        parameter_id INT NOT NULL,
        ts INT UNSIGNED NOT NULL,
        value DOUBLE NOT NULL,
        PRIMARY KEY (parameter_id, ts),
        KEY ix_ts (ts)
    ) ENGINE=InnoDB');

    $pdo->exec('CREATE TABLE IF NOT EXISTS ' . t('Hourly') . ' (
        parameter_id INT NOT NULL,
        hour_ts INT UNSIGNED NOT NULL,
        avg_value DOUBLE NOT NULL,
        min_value DOUBLE NOT NULL,
        max_value DOUBLE NOT NULL,
        n INT NOT NULL,
        PRIMARY KEY (parameter_id, hour_ts)
    ) ENGINE=InnoDB');

    $pdo->exec('CREATE TABLE IF NOT EXISTS ' . t('Alarms') . ' (
        id INT AUTO_INCREMENT PRIMARY KEY,
        alarm_key VARCHAR(191) NOT NULL UNIQUE,
        alarm_number INT NULL,
        severity INT NULL,
        header VARCHAR(255) NOT NULL DEFAULT \'\',
        description TEXT NULL,
        created INT UNSIGNED NOT NULL,
        last_seen INT UNSIGNED NOT NULL,
        active TINYINT(1) NOT NULL DEFAULT 1,
        mailed TINYINT(1) NOT NULL DEFAULT 0
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

    $pdo->exec('CREATE TABLE IF NOT EXISTS ' . t('Prices') . ' (
        hour_ts INT UNSIGNED NOT NULL PRIMARY KEY,
        spot DOUBLE NULL,
        nettarif DOUBLE NULL,
        systemtarif DOUBLE NULL,
        transmission DOUBLE NULL,
        elafgift DOUBLE NULL,
        tillaeg DOUBLE NULL,
        total DOUBLE NULL,
        updated INT UNSIGNED NOT NULL
    ) ENGINE=InnoDB');
}

/** Filsti med versionsnummer (ændringstid), så browseren henter ny CSS/JS efter en opdatering. */
function asset(string $path): string
{
    $file = dirname(__DIR__) . '/' . $path;
    return h($path . (is_file($file) ? '?v=' . filemtime($file) : ''));
}

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function require_login(): void
{
    $a = cfg('adgang') ?? [];
    if (empty($a['bruger'])) {
        return;
    }
    $u = $_SERVER['PHP_AUTH_USER'] ?? '';
    $p = $_SERVER['PHP_AUTH_PW'] ?? '';
    if (!hash_equals((string)$a['bruger'], $u) || !hash_equals((string)$a['kode'], $p)) {
        header('WWW-Authenticate: Basic realm="Varmepumpe"');
        http_response_code(401);
        exit('Adgang nægtet');
    }
}

/**
 * Sektioner på dashboardet. Hvis 'visning' i config angiver id'er, bruges de;
 * ellers matches på navn (dansk/engelsk) og enhed.
 */
function sections(): array
{
    return [
        'temperaturer' => [
            'titel' => 'Temperaturer',
            'regex' => '/\b(BT1|BT2|BT3|BT6|BT7|BT12|BT25|BT50|BT71)\b|ude|outdoor|fremløb|supply|retur|return|varmt ?vand|hot ?water|rum|room/iu',
            'enhed' => ['°C'],
            // Vises først, i denne rækkefølge: ude, fremløb, retur
            'prioritet' => [
                '/\bBT1\b|^ude|udetemp|outdoor/iu',
                '/\bBT2\b|fremløb|supply/iu',
                '/\bBT3\b|retur|return/iu',
            ],
        ],
        'energi' => [
            'titel' => 'Energi & effekt',
            'regex' => '/kompressor|compressor|effekt|power|energi|energy|tilskud|add(ition)?|el-?patron|frekvens|frequency|strøm|current|forbrug|consum/iu',
            'enhed' => ['kW', 'kWh', 'W', 'Hz', 'A', 'MWh'],
        ],
        'drift' => [
            'titel' => 'Drift',
            'regex' => '/prioritet|priority|drift|operat|status|gradminut|degree ?minutes|pumpe|pump|blok|block|start|tid|time/iu',
            'enhed' => null,
        ],
        'ventilation' => [
            'titel' => 'Ventilation',
            'regex' => '/\b(BT20|BT21|GQ2|GQ3)\b|ventil|fan|blæser|afkast|fraluft|udsugning|exhaust|extract|luft|air/iu',
            'enhed' => null,
            // Vises først, i denne rækkefølge: hastighed, afkastluft, udsugningsluft
            'prioritet' => [
                '/hastighed|speed|\bfan\b|blæser|\bGQ2\b|\bGQ3\b/iu',
                '/afkast|\bBT21\b|exhaust air|vented/iu',
                '/udsugning|fraluft|\bBT20\b|extract/iu',
            ],
        ],
    ];
}

/** Returnerer ['temperaturer' => [parameter_id, ...], ...] */
function section_members(array $points): array
{
    $override = cfg('visning') ?? [];
    $out = [];
    foreach (sections() as $key => $s) {
        if (!empty($override[$key])) {
            $out[$key] = array_values(array_filter(
                array_map('intval', $override[$key]),
                fn($id) => isset($points[$id])
            ));
            continue;
        }
        $ids = [];
        foreach ($points as $id => $p) {
            if ($p['writable']) {
                continue; // indstillinger vises kun under "Alle parametre"
            }
            $text = str_replace("\u{AD}", '', $p['name'] . ' ' . $p['category']);
            if (!preg_match($s['regex'], $text)) {
                continue;
            }
            if ($s['enhed'] !== null && !in_array($p['unit'], $s['enhed'], true)) {
                continue;
            }
            $ids[] = (int)$id;
        }
        if (!empty($s['prioritet'])) {
            $rank = function (int $id) use ($points, $s): int {
                foreach ($s['prioritet'] as $i => $re) {
                    if (preg_match($re, $points[$id]['name'])) {
                        return $i;
                    }
                }
                return count($s['prioritet']);
            };
            $pos = array_flip($ids);
            usort($ids, fn($a, $b) => [$rank($a), $pos[$a]] <=> [$rank($b), $pos[$b]]);
        }
        $out[$key] = array_slice($ids, 0, 16);
    }
    // Ventilationens lufttemperaturer skal ikke også stå under temperaturer
    if (empty($override['temperaturer'])) {
        $out['temperaturer'] = array_values(array_diff($out['temperaturer'], $out['ventilation']));
    }
    // Drift: undgå dubletter med andre sektioner
    if (empty($override['drift'])) {
        $out['drift'] = array_values(array_diff($out['drift'], $out['energi'], $out['temperaturer'], $out['ventilation']));
    }
    return $out;
}

function load_points(): array
{
    $rows = db()->query('SELECT * FROM ' . t('Points') . ' ORDER BY category, name')->fetchAll();
    $out = [];
    foreach ($rows as $r) {
        $out[(int)$r['parameter_id']] = $r;
    }
    return $out;
}

/**
 * Tekstværdier uden kendte koder (fx status "Afrimer") får faste talkoder, så de kan logges
 * og vises over tid. Koblingen kode → tekst gemmes i Meta under 'tekst:<id>'.
 * Returnerer [kode, enum_values-JSON].
 */
function text_code(int $id, ?float $value, string $text): array
{
    $key = "tekst:$id";
    $map = json_decode((string)meta_get($key), true) ?: [];
    $code = null;
    if ($value !== null) {
        $code = (string)(0 + $value);
    } else {
        foreach ($map as $k => $t) {
            if (mb_strtolower((string)$t) === mb_strtolower($text)) {
                $code = (string)$k;
                break;
            }
        }
        $code ??= (string)($map ? max(array_map('intval', array_keys($map))) + 1 : 1);
    }
    if (($map[$code] ?? null) !== $text) {
        $map[$code] = $text;
        meta_set($key, json_encode($map, JSON_UNESCAPED_UNICODE));
    }
    $enums = [];
    foreach ($map as $k => $t) {
        $enums[] = ['value' => (string)$k, 'text' => (string)$t];
    }
    return [(float)$code, json_encode($enums, JSON_UNESCAPED_UNICODE)];
}

/** Er strVal en tekst (og ikke bare et formateret tal som "2.8°C")? */
function is_text_value(?string $s): bool
{
    $s = trim((string)$s);
    return $s !== '' && !preg_match('/^[-+]?\.?\d/', $s);
}

/** Visningstekst for et punkt (bruger enum-tekst hvis muligt). */
function point_display(array $p): string
{
    if ($p['value'] === null) {
        return $p['str_val'] ?? '–';
    }
    if (!empty($p['enum_values'])) {
        $enums = json_decode($p['enum_values'], true) ?: [];
        foreach ($enums as $e) {
            if ((string)($e['value'] ?? '') === (string)(int)$p['value'] && !empty($e['text'])) {
                return $e['text'];
            }
        }
    }
    $v = (float)$p['value'];
    $txt = (fmod($v, 1.0) == 0.0) ? number_format($v, 0, ',', '.') : number_format($v, 1, ',', '.');
    return $txt . ($p['unit'] !== '' ? ' ' . $p['unit'] : '');
}
