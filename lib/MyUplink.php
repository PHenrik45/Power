<?php
declare(strict_types=1);

/**
 * Minimal klient til myUplink API (https://api.myuplink.com).
 * Bruger OAuth2 "client credentials", som giver adgang til de anlæg
 * der hører til den myUplink-konto, appen er oprettet under.
 */
final class MyUplink
{
    private const BASE = 'https://api.myuplink.com';

    public function __construct(
        private string $clientId,
        private string $clientSecret,
        private string $language = 'da-DK',
    ) {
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
        $res = $this->http('POST', '/oauth/token', null, http_build_query([
            'grant_type'    => 'client_credentials',
            'client_id'     => $this->clientId,
            'client_secret' => $this->clientSecret,
            'scope'         => 'READSYSTEM',
        ]), ['Content-Type: application/x-www-form-urlencoded']);

        if (empty($res['access_token'])) {
            throw new RuntimeException('Kunne ikke hente token fra myUplink');
        }
        meta_set('token', json_encode([
            'access_token' => $res['access_token'],
            'expires'      => time() + (int)($res['expires_in'] ?? 3600),
        ]));
        return $res['access_token'];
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
        if ($code < 200 || $code >= 300) {
            throw new RuntimeException("myUplink $method $path gav HTTP $code: " . substr((string)$raw, 0, 300));
        }
        $data = json_decode((string)$raw, true);
        return is_array($data) ? $data : [];
    }
}
