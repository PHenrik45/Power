<?php
declare(strict_types=1);
// Kun til include: direkte kald giver 404
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

date_default_timezone_set('Europe/Copenhagen');

/** Kører scriptet som cron (php-cli eller php-cgi uden webserver)? */
function is_cli(): bool
{
    return PHP_SAPI === 'cli' || empty($_SERVER['REQUEST_METHOD']);
}

/**
 * Det aktive nummer (= én varmepumpe/husstand). På web kommer det KUN fra adgangssystemet
 * ($bruger['nummer']); i cron sættes det af collect.php for hver forbundet varmepumpe.
 */
final class Nummer
{
    private static ?int $n = null;

    public static function set(?int $n): void
    {
        self::$n = $n;
    }

    public static function get(): ?int
    {
        return self::$n;
    }
}

/** Det aktive nummer til databasekald. Kaster en fejl, hvis intet nummer er valgt. */
function nummer(): int
{
    $n = Nummer::get();
    if ($n === null) {
        throw new LogicException('Intet nummer valgt');
    }
    return $n;
}

/** Brugeren fra adgangssystemet (kun web). */
function bruger(): ?array
{
    return $GLOBALS['vp_bruger'] ?? null;
}

// --- Adgang ---
// Sider der også må ses uden adgang bruger adgang_bruger(): har brugeren adgang til projektet, vises
// brugerens nummer; ellers (ukendt enhed eller ingen adgang) en offentlig, skrivebeskyttet visning af
// 'offentligt_nummer' (standard 1; 0 = slået fra, så kræves adgang overalt).
// Sider der kræver adgang sætter $GLOBALS['vp_kraev_login'] = true og bruger adgang_kraev().

/** Er dette en anonym, skrivebeskyttet visning? */
function offentlig(): bool
{
    return !empty($GLOBALS['vp_offentlig']);
}

/** Afviser skrivende handlinger i den offentlige visning. */
function kraev_skriveadgang(): void
{
    if (offentlig()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        exit('Kun visning – log ind for at ændre');
    }
}

// Maskine-endpoints (fx gulvvarme_ind.php) godkendes med egen nøgle og sætter selv nummeret
if (!is_cli() && empty($GLOBALS['vp_maskine'])) {
    require dirname(__DIR__, 3) . '/Web/admin/adgang.php';
    $offNr = (int)(cfg_find('offentligt_nummer') !== '' ? cfg_find('offentligt_nummer') : 1);
    $b = !empty($GLOBALS['vp_kraev_login']) || $offNr <= 0 ? adgang_kraev() : adgang_bruger();
    $GLOBALS['vp_tilmeldt'] = $b; // tilmeldt enhed (også uden adgang) – null = ukendt enhed
    if ($b !== null && !empty($b['har_adgang'])) {
        $GLOBALS['vp_bruger'] = $b;
        Nummer::set($b['nummer'] === null ? null : (int)$b['nummer']);
    } else {
        $GLOBALS['vp_bruger'] = null;
        $GLOBALS['vp_offentlig'] = true;
        Nummer::set($offNr);
    }
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    header('Cache-Control: no-store');
    unset($b, $offNr);
}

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
        'Alarms' => 'vp_alarms', 'Meta' => 'vp_meta', 'Prices' => 'vp_prices', 'Gulvvarme' => 'vp_gulvvarme',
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

/** Værdi i Meta for det aktive nummer (eller et bestemt nummer; 0 = fælles for hele siden). */
function meta_get(string $key, ?int $nr = null): ?string
{
    $st = db()->prepare('SELECT v FROM ' . t('Meta') . ' WHERE nummer = ? AND k = ?');
    $st->execute([$nr ?? nummer(), $key]);
    $v = $st->fetchColumn();
    return $v === false ? null : $v;
}

function meta_set(string $key, string $value, ?int $nr = null): void
{
    db()->prepare('INSERT INTO ' . t('Meta') . ' (nummer, k, v) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')
        ->execute([$nr ?? nummer(), $key, $value]);
}

function meta_delete(string $key, ?int $nr = null): void
{
    db()->prepare('DELETE FROM ' . t('Meta') . ' WHERE nummer = ? AND k = ?')->execute([$nr ?? nummer(), $key]);
}

/**
 * Tilmeldte brugere (ikke admin) ser kun data, når deres eget nummer er forbundet med myUplink.
 * Returnerer beskeden der skal vises i stedet for data – eller null, når data må vises.
 * Ukendte enheder (offentlig visning) og admin påvirkes ikke.
 */
function data_spaerret(): ?string
{
    $b = $GLOBALS['vp_tilmeldt'] ?? null;
    if (is_cli() || $b === null || !empty($b['admin'])) {
        return null;
    }
    if (empty($b['har_adgang'])) {
        return 'Din bruger har endnu ikke adgang til et nummer i Power. Kontakt administratoren.';
    }
    if (Nummer::get() === null || nummer() === ejer_nummer()) {
        return null; // ejerens nummer hentes med sidens egen myUplink-nøgle
    }
    try {
        $forbundet = (string)meta_get('mu_auth') !== '';
    } catch (Throwable $e) {
        return null; // databasefejl vises andetsteds
    }
    return $forbundet ? null : 'Din varmepumpe er ikke forbundet med myUplink endnu. Forbind den under Indstillinger for at se data.';
}

/** Nummeret for den oprindelige installation (dine egne data). Standard 1. */
function ejer_nummer(): int
{
    return (int)(cfg_find('ejer_nummer') ?: 1);
}

/** Som cfg_find, men returnerer også lister (fx 'forbrug_id' => [1, 2]). null hvis ikke fundet. */
function cfg_any(string $name, ?array $arr = null)
{
    $arr ??= cfg();
    $want = strtolower(str_replace(['-', ' '], '_', $name));
    foreach ($arr as $k => $v) {
        if (is_string($k) && strtolower(str_replace(['-', ' '], '_', trim($k))) === $want && (is_scalar($v) || (is_array($v) && $v === array_values($v)))) {
            return $v;
        }
    }
    foreach ($arr as $v) {
        if (is_array($v) && $v !== array_values($v) && ($found = cfg_any($name, $v)) !== null) {
            return $found;
        }
    }
    return null;
}

/** Personlige indstillinger for det aktive nummer (siden "Indstillinger"). */
function indstillinger(?array $set = null): array
{
    static $cache = [];
    $n = nummer();
    if ($set !== null) {
        meta_set('indstillinger', json_encode($set, JSON_UNESCAPED_UNICODE));
        $cache[$n] = $set;
    }
    return $cache[$n] ??= (json_decode((string)meta_get('indstillinger'), true) ?: []);
}

/** Indstilling: personlig værdi, ellers fra config.php (fælles standard, fx prisområde). */
function opt(string $key)
{
    $v = indstillinger()[$key] ?? null;
    return $v !== null && $v !== '' ? $v : cfg_any($key);
}

/**
 * Parameter-id: personlig værdi, ellers fra config.php – men kun for ejerens nummer,
 * da id'er i config.php hører til ejerens varmepumpe. Andre numre finder dem efter navn.
 */
function opt_id(string $key): string
{
    $v = indstillinger()[$key] ?? null;
    if ($v !== null && $v !== '') {
        return trim((string)$v);
    }
    if (nummer() !== ejer_nummer()) {
        return '';
    }
    $c = cfg_any($key);
    return is_array($c) ? implode(',', $c) : trim((string)$c);
}

/**
 * Tjekker at tabellerne findes. Siden opretter ALDRIG selv tabeller – det styrer du
 * (se schema.sql). Mangler en tabel, kastes en fejl med en forklaring.
 */
function check_tables(): void
{
    static $ok = false;
    if ($ok) {
        return;
    }
    $missing = [];
    foreach (['Points', 'Readings', 'Hourly', 'Alarms', 'Meta', 'Prices'] as $syn) {
        try {
            db()->query('SELECT 1 FROM ' . t($syn) . ' LIMIT 0');
        } catch (PDOException $e) {
            $configured = isset((cfg('tables') ?? [])[$syn]);
            $missing[] = trim(t($syn), '`') . " ('$syn'" . ($configured ? '' : ' mangler under \'tables\' i config.php') . ')';
            continue;
        }
        try {
            db()->query('SELECT nummer FROM ' . t($syn) . ' LIMIT 0');
        } catch (PDOException $e) {
            $noCol[] = trim(t($syn), '`');
        }
    }
    if ($missing) {
        throw new RuntimeException('Tabel findes ikke: ' . implode(', ', $missing) . '. Opret den selv (se schema.sql) eller ret navnet i config.php.');
    }
    if (!empty($noCol)) {
        throw new RuntimeException('Tabel findes ikke med kolonnen nummer: ' . implode(', ', $noCol) . '. Kør SQL\'en til brugerstyring (se schema.sql).');
    }
    $ok = true;
}

/** Kom POST-kaldet fra sidens egen side? (beskytter mod at andre sites gemmer på brugerens vegne) */
function same_origin(): bool
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? $_SERVER['HTTP_REFERER'] ?? '';
    return $origin !== '' && parse_url($origin, PHP_URL_HOST) === parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST);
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
    $override = nummer() === ejer_nummer() ? (cfg('visning') ?? []) : [];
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
    $st = db()->prepare('SELECT * FROM ' . t('Points') . ' WHERE nummer = ? ORDER BY category, name');
    $st->execute([nummer()]);
    $rows = $st->fetchAll();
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
