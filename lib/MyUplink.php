<?php
declare(strict_types=1);
// Kun til include: direkte kald giver 404
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

/**
 * Minimal klient til myUplink API (https://api.myuplink.com).
 *
 * Hvert nummer (husstand) forbinder sin egen myUplink-konto via OAuth2 "authorization code":
 * brugeren logger ind hos myUplink og giver siden lov til at LÆSE anlægget (READSYSTEM).
 * Siden gemmer kun et refresh-token (krypteret) – aldrig brugerens kodeord.
 *
 * Ejerens nummer kan desuden bruge "client credentials" (appens egen konto), hvis det ikke er forbundet.
 * Alle kald gælder det aktive nummer (Nummer::get()).
 */
final class MyUplink
{
    private const BASE  = 'https://api.myuplink.com';
    private const SCOPE = 'READSYSTEM offline_access';

    public function __construct(
        private string $clientId,
        private string $clientSecret,
        private string $language = 'da-DK',
    ) {
    }

    public static function fromConfig(): self
    {
        $mu = cfg('myuplink') ?? [];
        $clientId     = cfg_find('myuplinkIdentifier') ?: (string)($mu['client_id'] ?? '');
        $clientSecret = cfg_find('myuplinkSecret') ?: (string)($mu['client_secret'] ?? '');
        if ($clientId === '' || $clientSecret === '') {
            throw new RuntimeException("myUplink-nøgler mangler: udfyld 'myuplinkIdentifier' og 'myuplinkSecret' i config.php");
        }
        return new self($clientId, $clientSecret, (string)($mu['sprog'] ?? 'da-DK'));
    }

    /** Numre der skal hentes data for: alle forbundne + ejerens (client credentials). */
    public static function connectedNumbers(): array
    {
        $st = db()->prepare('SELECT DISTINCT nummer FROM ' . t('Meta') . ' WHERE k = ? AND nummer > 0');
        $st->execute(['mu_auth']);
        $nums = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        $nums[] = ejer_nummer();
        $nums = array_values(array_unique($nums));
        sort($nums);
        return $nums;
    }

    /** Er det aktive nummer forbundet med sin egen myUplink-konto? */
    public static function isConnected(): bool
    {
        return (string)meta_get('mu_auth') !== '';
    }

    /** Adressen myUplink sender brugeren tilbage til (skal stå præcis sådan i appen på dev.myuplink.com). */
    public static function redirectUri(): string
    {
        $cfg = cfg_find('myuplink_redirect');
        if ($cfg !== '') {
            return $cfg;
        }
        $dir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
        return 'https://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir . '/myuplink.php';
    }

    public function authorizeUrl(string $state): string
    {
        return self::BASE . '/oauth/authorize?' . http_build_query([
            'response_type' => 'code',
            'client_id'     => $this->clientId,
            'scope'         => self::SCOPE,
            'redirect_uri'  => self::redirectUri(),
            'state'         => $state,
        ]);
    }

    /** Bytter koden fra myUplink til tokens og gemmer dem for det aktive nummer. */
    public function exchangeCode(string $code): void
    {
        $res = $this->tokenRequest([
            'grant_type'   => 'authorization_code',
            'code'         => $code,
            'redirect_uri' => self::redirectUri(),
        ]);
        if (empty($res['refresh_token'])) {
            throw new RuntimeException('myUplink gav ikke et refresh-token (mangler scope offline_access?)');
        }
        $this->storeTokens($res);
    }

    /** Fjerner forbindelsen for det aktive nummer. */
    public static function disconnect(): void
    {
        foreach (['mu_auth', 'token', 'device_id', 'system_id', 'device_name', 'mu_fejl'] as $k) {
            meta_delete($k);
        }
    }

    public function token(): string
    {
        $cached = meta_get('token');
        if ($cached) {
            $t = json_decode($cached, true);
            if (!empty($t['access_token']) && ($t['expires'] ?? 0) > time() + 60) {
                return $t['access_token'];
            }
        }

        $auth = (string)meta_get('mu_auth');
        if ($auth !== '') {
            $refresh = self::decrypt($auth);
            if ($refresh === null) {
                throw new RuntimeException('Kunne ikke læse den gemte myUplink-forbindelse – forbind igen under Indstillinger');
            }
            try {
                $res = $this->tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $refresh]);
            } catch (MyUplinkAuthError $e) {
                // Adgangen er trukket tilbage eller udløbet: forbindelsen virker ikke længere
                meta_delete('mu_auth');
                meta_delete('token');
                meta_set('mu_fejl', 'Forbindelsen til myUplink er udløbet eller trukket tilbage – forbind igen.');
                throw $e;
            }
            return $this->storeTokens($res);
        }

        if (nummer() !== ejer_nummer()) {
            throw new RuntimeException('Ikke forbundet til myUplink – forbind under Indstillinger');
        }
        $res = $this->tokenRequest(['grant_type' => 'client_credentials', 'scope' => 'READSYSTEM']);
        meta_set('token', json_encode([
            'access_token' => $res['access_token'],
            'expires'      => time() + (int)($res['expires_in'] ?? 3600),
        ]));
        return $res['access_token'];
    }

    /** Vælger enhed (den angivne, ellers den første) og gemmer system, enhed og navn for det aktive nummer. */
    public function pickDevice(string $deviceId = ''): array
    {
        $systemId = '';
        foreach ($this->systems()['systems'] ?? [] as $s) {
            foreach ($s['devices'] ?? [] as $d) {
                if ($deviceId === '' || $deviceId === (string)$d['id']) {
                    $deviceId = (string)$d['id'];
                    $systemId = (string)$s['systemId'];
                    meta_set('device_name', (string)($d['product']['name'] ?? $s['name'] ?? ''));
                    break 2;
                }
            }
        }
        if ($deviceId === '' || $systemId === '') {
            throw new RuntimeException('Ingen enheder fundet på myUplink-kontoen');
        }
        meta_set('device_id', $deviceId);
        meta_set('system_id', $systemId);
        return [$systemId, $deviceId];
    }

    /** @return array{systems: array} */
    public function systems(): array
    {
        return $this->get('/v2/systems/me?page=1&itemsPerPage=20');
    }

    /** Alle parametre – eller kun de angivne id'er. */
    public function points(string $deviceId, array $ids = []): array
    {
        $q = $ids ? '?parameters=' . rawurlencode(implode(',', array_map('intval', $ids))) : '';
        return $this->get('/v2/devices/' . rawurlencode($deviceId) . '/points' . $q);
    }

    public function activeAlarms(string $systemId): array
    {
        return $this->get('/v2/systems/' . rawurlencode($systemId) . '/notifications/active?page=1&itemsPerPage=50');
    }

    private function storeTokens(array $res): string
    {
        if (empty($res['access_token'])) {
            throw new RuntimeException('Kunne ikke hente token fra myUplink');
        }
        // Refresh-tokens skifter ved hver fornyelse: gem altid det nye
        if (!empty($res['refresh_token'])) {
            meta_set('mu_auth', self::encrypt((string)$res['refresh_token']));
            meta_delete('mu_fejl');
        }
        meta_set('token', json_encode([
            'access_token' => $res['access_token'],
            'expires'      => time() + (int)($res['expires_in'] ?? 3600),
        ]));
        return (string)$res['access_token'];
    }

    private function tokenRequest(array $fields): array
    {
        $fields += ['client_id' => $this->clientId, 'client_secret' => $this->clientSecret];
        return $this->http('POST', '/oauth/token', null, http_build_query($fields), ['Content-Type: application/x-www-form-urlencoded']);
    }

    private function get(string $path): array
    {
        return $this->http('GET', $path, $this->token());
    }

    private function http(string $method, string $path, ?string $bearer, ?string $body = null, array $headers = []): array
    {
        $ch = curl_init(self::BASE . $path);
        $headers[] = 'Accept: application/json';
        $headers[] = 'Accept-Language: ' . $this->language;
        if ($bearer) {
            $headers[] = 'Authorization: Bearer ' . $bearer;
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_HTTPHEADER     => $headers,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $raw  = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            throw new RuntimeException("myUplink: netværksfejl ($err)");
        }
        if ($code === 401 && $bearer) {
            meta_set('token', '{}'); // tving nyt token næste gang
        }
        if ($path === '/oauth/token' && in_array($code, [400, 401], true)) {
            $e = json_decode((string)$raw, true);
            if (in_array($e['error'] ?? '', ['invalid_grant', 'unauthorized_client'], true)) {
                throw new MyUplinkAuthError('myUplink afviste adgangen: ' . ($e['error_description'] ?? $e['error']));
            }
        }
        if ($code < 200 || $code >= 300) {
            // Tokens må aldrig komme i fejlbeskeder/logs
            $msg = $path === '/oauth/token' ? '' : ': ' . substr((string)$raw, 0, 300);
            throw new RuntimeException("myUplink $method $path gav HTTP $code$msg");
        }
        $data = json_decode((string)$raw, true);
        return is_array($data) ? $data : [];
    }

    // --- Kryptering af refresh-token i databasen ---

    private static function key(): string
    {
        $base = cfg_find('krypteringsnoegle') ?: cfg_find('myuplinkSecret');
        if ($base === '') {
            throw new RuntimeException("Ingen krypteringsnøgle: udfyld 'krypteringsnoegle' (eller 'myuplinkSecret') i config.php");
        }
        return hash('sha256', 'vp-myuplink|' . $base, true);
    }

    private static function encrypt(string $plain): string
    {
        if (function_exists('sodium_crypto_secretbox')) {
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            return 's1:' . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, self::key()));
        }
        $iv  = random_bytes(12);
        $tag = '';
        $ct  = openssl_encrypt($plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        return 'o1:' . base64_encode($iv . $tag . $ct);
    }

    private static function decrypt(string $stored): ?string
    {
        $raw = base64_decode(substr($stored, 3), true);
        if ($raw === false) {
            return null;
        }
        if (str_starts_with($stored, 's1:') && function_exists('sodium_crypto_secretbox_open')) {
            $n = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
            $p = sodium_crypto_secretbox_open(substr($raw, $n), substr($raw, 0, $n), self::key());
            return $p === false ? null : $p;
        }
        if (str_starts_with($stored, 'o1:')) {
            $p = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
            return $p === false ? null : $p;
        }
        return null;
    }
}

final class MyUplinkAuthError extends RuntimeException
{
}
