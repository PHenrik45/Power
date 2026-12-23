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
    private static ?int $egen = null;
    private static bool $harEgen = false;

    /** Nummeret, hvis data vises og hentes. */
    public static function set(?int $n): void
    {
        self::$n = $n;
    }

    public static function get(): ?int
    {
        return self::$n;
    }

    /** Brugerens eget nummer: dets indstillinger og valg bruges, også når en anden husstands data vises. */
    public static function setEgen(?int $n): void
    {
        self::$egen = $n;
        self::$harEgen = true;
    }

    /** Eget nummer – uden for webben (cron) det samme som det aktive nummer. */
    public static function egen(): ?int
    {
        return self::$harEgen ? self::$egen : self::$n;
    }
}

/** Ser brugeren en anden husstands data end sin egen? */
function viser_anden(): bool
{
    return Nummer::get() !== null && Nummer::get() !== Nummer::egen();
}

/** Kør $fn med et andet data-nummer (fx brugerens eget) og stil det tilbage bagefter. */
function med_nummer(int $nr, callable $fn)
{
    $gammel = Nummer::get();
    Nummer::set($nr);
    try {
        return $fn();
    } finally {
        Nummer::set($gammel);
    }
}

/** Vises en anden husstand, så fliserne også skal vise brugerens egne tal? */
function sammenlign_egen(): bool
{
    return viser_anden() && Nummer::egen() !== null;
}

/** Brugerens egne parametre (kun når en anden husstand vises). */
function egne_points(): array
{
    static $p = null;
    // Afhænger ikke af det aktuelle data-nummer, så den også virker inde i med_nummer()
    $egen = Nummer::egen();
    return $p ??= $egen !== null ? med_nummer($egen, 'load_points') : [];
}

/** "Min" – i delt visning navnet på husstanden, der har delt linket. */
function min_etiket(): string
{
    if (!delt()) {
        return 'Min';
    }
    $b = function_exists('husstand_beskrivelser') ? husstand_beskrivelser() : [];
    return $b[Nummer::egen()] ?? 'Husstand nr. ' . Nummer::egen();
}

/** Linje med brugerens egen værdi på en flise; tom, når brugerens egen husstand vises. */
function min_linje(?string $v): string
{
    if (!sammenlign_egen() || $v === null) {
        return '';
    }
    return '<div class="sub mine">' . h(min_etiket()) . ': ' . h($v) . '</div>';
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
// Alle websider og api.php kræver en tilmeldt enhed med adgang (adgang_kraev()): en ukendt enhed sendes
// til tilmeldingen, og en enhed uden adgang får adgangssystemets 403-side. Der er ingen offentlig visning.

/** Er dette en anonym, skrivebeskyttet visning? */
function offentlig(): bool
{
    return !empty($GLOBALS['vp_offentlig']);
}

/** Er den indloggede bruger administrator (ikke i en delt visning)? */
function er_admin(): bool
{
    return !offentlig() && !empty($GLOBALS['vp_tilmeldt']['admin']);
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
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    header('Cache-Control: no-store');
    $delt = del_visning(); // midlertidigt delingslink (?del=…): kun læsning af ét nummer
    if ($delt !== null) {
        $GLOBALS['vp_delt'] = $delt;
        $GLOBALS['vp_tilmeldt'] = null;
        $GLOBALS['vp_bruger'] = null;
        $GLOBALS['vp_offentlig'] = true; // skrivebeskyttet: kraev_skriveadgang() afviser alt
        Nummer::set($delt['nummer']);
        Nummer::setEgen($delt['nummer']); // den delende husstands indstillinger og valg
        Nummer::set(husstand_valg() ?? $delt['nummer']); // modtageren kan også se de andre husstande
        header('Referrer-Policy: no-referrer');
    } else {
        $b = adgang_kraev(); // ukendt enhed → tilmelding, ingen adgang → 403 (begge stopper her)
        $GLOBALS['vp_tilmeldt'] = $b;
        $GLOBALS['vp_bruger'] = $b;
        $egen = $b['nummer'] === null ? null : (int)$b['nummer'];
        Nummer::set($egen);
        Nummer::setEgen($egen);
        if ($egen !== null) {
            profil_opret($egen); // første besøg: kopiér admins indstillinger som udgangspunkt
        }
        Nummer::set(husstand_valg() ?? $egen); // valgt husstand at se data fra (kun på datasider)
        unset($b, $egen);
    }
    unset($delt);
}

// --- Ny husstand ---

/**
 * Første gang et nummer bruges, kopieres admins (ejerens nummer) indstillinger og nøgletal som
 * udgangspunkt. Derefter er de uafhængige. Eksisterende valg overskrives aldrig, og kopieringen
 * sker kun én gang pr. nummer (Meta 'profil_oprettet').
 */
function profil_opret(int $nr): void
{
    if ($nr <= 0 || $nr === ejer_nummer() || !empty($_SESSION['vp_profil'][$nr])) {
        return;
    }
    try {
        if (meta_get('profil_oprettet', $nr) === null) {
            $kilde = ejer_nummer();
            if (meta_get('indstillinger', $nr) === null) {
                $ind = json_decode((string)meta_get('indstillinger', $kilde), true) ?: [];
                unset($ind['mail_til']); // personlig – kopieres ikke
                if ($ind) {
                    meta_set('indstillinger', json_encode($ind, JSON_UNESCAPED_UNICODE), $nr);
                }
            }
            if (meta_get('noegletal_valg', $nr) === null && ($kf = meta_get('noegletal_valg', $kilde)) !== null) {
                meta_set('noegletal_valg', $kf, $nr);
            }
            meta_set('profil_oprettet', (string)time(), $nr);
        }
        $_SESSION['vp_profil'][$nr] = true;
    } catch (Throwable $e) {
        error_log('profil_opret: ' . $e->getMessage()); // siden virker også uden kopien
    }
}

// --- Valg af husstand ---
// En bruger kan se en anden aktiv husstands data. Brugerens egne indstillinger og parametervalg
// bruges stadig (Nummer::egen()), og de kan kun ændres for brugerens eget nummer.

/** Aktive husstande: numre > 0 med data fra den seneste uge. */
function husstande(): array
{
    static $cache = null;
    if ($cache === null) {
        $st = db()->prepare('SELECT nummer FROM ' . t('Points') . ' WHERE nummer > 0 GROUP BY nummer HAVING MAX(updated) > ? ORDER BY nummer');
        $st->execute([time() - 7 * 86400]);
        $cache = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }
    return $cache;
}

/** Sider, hvor valget gælder: datasider i index.php og datakald i api.php – ikke indstillinger og administration. */
function husstand_valg_her(): bool
{
    $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if ($script === 'index.php') {
        return !in_array($_GET['side'] ?? '', ['indstillinger', 'administration'], true);
    }
    return $script === 'api.php' && ($_GET['mode'] ?? '') !== 'settings';
}

/** Husstande brugeren må vælge mellem (tom liste = intet valg). */
function husstand_muligheder(): array
{
    $b = $GLOBALS['vp_tilmeldt'] ?? null;
    if ($b === null && delt() === null) {
        return [];
    }
    try {
        // delingslink: samme husstande som den delende bruger selv kan vælge
        if (delt() === null && data_spaerret() !== null) {
            return []; // ikke forbundet: ingen data, heller ikke andres
        }
        $mul = husstande();
    } catch (Throwable $e) {
        error_log('husstand_muligheder: ' . $e->getMessage());
        return [];
    }
    $egen = Nummer::egen();
    if ($egen !== null && !in_array($egen, $mul, true)) {
        array_unshift($mul, $egen);
    }
    return $mul;
}

/**
 * Det valgte nummer at vise data fra (?hus=N gemmes i sessionen), eller null = eget nummer.
 * Valget kontrolleres mod listen over aktive husstande hver gang.
 */
function husstand_valg(): ?int
{
    $k = delt() !== null ? 'vp_del_hus' : 'vp_hus'; // delt visning husker sit eget valg
    if (isset($_GET['hus'])) {
        $v = filter_var($_GET['hus'], FILTER_VALIDATE_INT);
        if ($v === false || $v === Nummer::egen()) {
            unset($_SESSION[$k]);
        } else {
            $_SESSION[$k] = $v;
        }
    }
    $v = $_SESSION[$k] ?? null;
    if (!is_int($v) || !husstand_valg_her()) {
        return null;
    }
    if (!in_array($v, husstand_muligheder(), true)) {
        unset($_SESSION[$k]);
        return null;
    }
    return $v;
}

// --- Delingslink ---
// En bruger kan dele sit nummers data i 15 minutter med en, der ikke er tilmeldt. Nøglen står i linket;
// Meta gemmer kun dens SHA-256 (k = 'del:<hash>', v = udløbstid) under brugerens nummer, så linket kun
// kan vise det nummer. Linket virker kun til index.php og api.php og kun til læsning.
const DEL_MINUTTER = 15;

function del_noegle_k(string $noegle): string
{
    return 'del:' . substr(hash('sha256', $noegle), 0, 48);
}

/** Opretter et delingslink for det aktive nummer. Returnerer [nøgle, udløbstid]. */
function del_ny(): array
{
    db()->prepare('DELETE FROM ' . t('Meta') . ' WHERE nummer = ? AND k LIKE ? AND CAST(v AS UNSIGNED) < ?')
        ->execute([nummer(), 'del:%', time()]);
    $noegle = 'd1_' . bin2hex(random_bytes(20));
    $udloeb = time() + DEL_MINUTTER * 60;
    meta_set(del_noegle_k($noegle), (string)$udloeb);
    // projektets navn i adgangssystemet, så delt visning kan vise husstandenes beskrivelser
    $projekt = (string)($GLOBALS['vp_bruger']['projekt'] ?? '');
    if ($projekt !== '') {
        meta_set('del_projekt', $projekt);
    }
    return [$noegle, $udloeb];
}

/** Stopper alle aktive delingslinks for det aktive nummer. */
function del_stop(): int
{
    $st = db()->prepare('DELETE FROM ' . t('Meta') . ' WHERE nummer = ? AND k LIKE ?');
    $st->execute([nummer(), 'del:%']);
    return $st->rowCount();
}

/** Seneste udløbstid for aktive delingslinks for det aktive nummer – eller null. */
function del_aktiv(): ?int
{
    $st = db()->prepare('SELECT MAX(CAST(v AS UNSIGNED)) FROM ' . t('Meta') . ' WHERE nummer = ? AND k LIKE ? AND CAST(v AS UNSIGNED) >= ?');
    $st->execute([nummer(), 'del:%', time()]);
    $v = $st->fetchColumn();
    return $v ? (int)$v : null;
}

/** Gyldigt link → ['nummer', 'udloeb'], ellers null. */
function del_find(string $noegle): ?array
{
    if (!preg_match('/^d1_[0-9a-f]{40}$/', $noegle)) {
        return null;
    }
    $st = db()->prepare('SELECT nummer, v FROM ' . t('Meta') . ' WHERE k = ?');
    $st->execute([del_noegle_k($noegle)]);
    $r = $st->fetch();
    if (!$r || (int)$r['v'] < time()) {
        return null;
    }
    return ['nummer' => (int)$r['nummer'], 'udloeb' => (int)$r['v']];
}

/**
 * Delt visning for denne forespørgsel: ?del=<nøgle> gemmes i sessionen, så graferne (api.php) og
 * menupunkterne også virker. ?del=slut afslutter. Ugyldigt eller udløbet link: besked og stop.
 */
function del_visning(): ?array
{
    if (!in_array(basename((string)($_SERVER['SCRIPT_NAME'] ?? '')), ['index.php', 'api.php'], true)) {
        return null;
    }
    // Kort CSV-adresse til AI-værktøjer: api.php?csv=<nøgle> (ingen &, som nogle værktøjer ødelægger)
    if (basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === 'api.php' && isset($_GET['csv']) && !isset($_GET['del'])) {
        $_GET['del'] = (string)$_GET['csv'];
        $_GET['mode'] = 'csv';
    }
    if (isset($_GET['del'])) {
        $noegle = (string)$_GET['del'];
        unset($_SESSION['vp_del']);
        if ($noegle === 'slut') {
            return null;
        }
        $_SESSION['vp_del'] = $noegle;
    }
    $noegle = $_SESSION['vp_del'] ?? null;
    if (!is_string($noegle) || $noegle === '') {
        return null;
    }
    try {
        $delt = del_find($noegle);
    } catch (Throwable $e) {
        error_log('del_visning: ' . $e->getMessage());
        $delt = null;
    }
    if ($delt === null) {
        unset($_SESSION['vp_del']);
        http_response_code(410);
        if (basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === 'api.php') {
            header('Content-Type: application/json; charset=utf-8');
            exit(json_encode(['error' => 'Delingslinket er udløbet'], JSON_UNESCAPED_UNICODE));
        }
        header('Content-Type: text/html; charset=utf-8');
        exit('<!DOCTYPE html><html lang="da"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>Linket er udløbet</title></head><body style="font-family:system-ui,sans-serif;max-width:520px;margin:15vh auto;padding:0 20px;color:#333">'
            . '<h1 style="font-size:22px">Linket er udløbet</h1><p>Delingslinket virker kun i ' . DEL_MINUTTER . ' minutter, eller også er det ugyldigt eller stoppet. '
            . 'Bed om et nyt link.</p></body></html>');
    }
    return $delt;
}

/** Er dette en delt visning via et delingslink? */
function delt(): ?array
{
    return $GLOBALS['vp_delt'] ?? null;
}

/** Delingsnøglen i en delt visning (null ellers). */
function del_noegle(): ?string
{
    return delt() !== null && is_string($_SESSION['vp_del'] ?? null) ? $_SESSION['vp_del'] : null;
}

/**
 * I en delt visning sættes ?del=<nøgle> på alle interne links, så linket også virker
 * for browsere og værktøjer uden cookies (fx en AI, der henter siderne én for én).
 */
function del_links(string $html): string
{
    $n = del_noegle();
    if ($n === null) {
        return $html;
    }
    // valgt anden husstand følger også med i linkene (uden cookies huskes valget ikke)
    $hus = viser_anden() ? (int)Nummer::get() : null;
    // GET-formularer (fx valg af husstand og sammenligning) får nøglen med som skjult felt
    $html = preg_replace_callback('/<form\b[^>]*\bmethod="get"[^>]*>/i', function ($m) use ($n, $hus) {
        $f = '<input type="hidden" name="del" value="' . h($n) . '">';
        if ($hus !== null && !str_contains($m[0], 'hus-valg')) {
            $f .= '<input type="hidden" name="hus" value="' . $hus . '">';
        }
        return $m[0] . $f;
    }, $html);
    return preg_replace_callback('/\b(href|action)="(\?[^"#]*|\.\/)(#[^"]*)?"/', function ($m) use ($n, $hus) {
        $q = $m[2] === './' ? '?' : $m[2];
        if (preg_match('/(^|[?&;])del=/', $q)) {
            return $m[0];
        }
        if ($hus !== null && !preg_match('/(^|[?&;])hus=/', $q)) {
            $q .= ($q === '?' ? '' : '&amp;') . 'hus=' . $hus;
        }
        $q .= ($q === '?' ? '' : '&amp;') . 'del=' . rawurlencode($n);
        return $m[1] . '="' . $q . ($m[3] ?? '') . '"';
    }, $html);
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
    $egen = Nummer::egen(); // brugerens eget nummer skal være forbundet – også for at se andres data
    if ($egen === null || $egen === ejer_nummer()) {
        return null; // ejerens nummer hentes med sidens egen myUplink-nøgle
    }
    try {
        $forbundet = (string)meta_get('mu_auth', $egen) !== '';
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
    $n = Nummer::egen(); // altid brugerens egne indstillinger – også når en anden husstands data vises
    if ($n === null) {
        if ($set !== null) {
            throw new LogicException('Intet eget nummer');
        }
        return [];
    }
    if ($set !== null) {
        meta_set('indstillinger', json_encode($set, JSON_UNESCAPED_UNICODE), $n);
        $cache[$n] = $set;
    }
    return $cache[$n] ??= (json_decode((string)meta_get('indstillinger', $n), true) ?: []);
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
    if (Nummer::egen() !== ejer_nummer()) { // config.php er ejerens egne valg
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

/** Kort titel ud fra pumpens navn: "NIBE S735-7 E EM 3x400V DK" → "NIBE S735 data". */
function kort_titel(string $navn): string
{
    if (preg_match('/^(\S+)\s+([A-Z]+\d+)/u', trim($navn), $m)) {
        return $m[1] . ' ' . $m[2] . ' data';
    }
    return trim($navn) !== '' ? trim($navn) . ' data' : 'Varmepumpe data';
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
    $override = Nummer::egen() === ejer_nummer() ? (cfg('visning') ?? []) : []; // ejerens egne valg i config.php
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
