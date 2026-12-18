<?php
/**
 * Forbinder det valgte nummer med brugerens egen myUplink-konto (OAuth2 authorization code).
 *   POST handling=forbind   → sender brugeren til myUplinks login
 *   GET  ?code=…&state=…    → myUplink sender brugeren tilbage hertil
 *   POST handling=afbryd    → fjerner forbindelsen
 */
declare(strict_types=1);
$GLOBALS['vp_kraev_login'] = true; // forbindelse til myUplink kræver altid login
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/MyUplink.php';

$tilbage = 'index.php?side=indstillinger';

function slut(string $besked, bool $ok = false): void
{
    $_SESSION['vp_besked'] = ['ok' => $ok, 'tekst' => $besked];
    header('Location: index.php?side=indstillinger');
    exit;
}

if (Nummer::get() === null) {
    slut('Vælg et nummer først.');
}
$nr = nummer();

try {
    check_tables();

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if (!same_origin()) {
            http_response_code(403);
            exit('Forkert oprindelse');
        }
        $handling = (string)($_POST['handling'] ?? '');
        if ($handling === 'afbryd') {
            MyUplink::disconnect();
            slut('Forbindelsen til myUplink er fjernet.', true);
        }
        if ($handling === 'forbind') {
            $state = bin2hex(random_bytes(24));
            // state er bundet til nummeret: svaret kan kun gemmes på det nummer, der startede forbindelsen
            $_SESSION['vp_oauth'] = ['state' => $state, 'nummer' => $nr, 't' => time()];
            header('Location: ' . MyUplink::fromConfig()->authorizeUrl($state));
            exit;
        }
        slut('Ukendt handling.');
    }

    // Svar fra myUplink
    if (isset($_GET['error'])) {
        unset($_SESSION['vp_oauth']);
        slut('myUplink afviste forbindelsen: ' . mb_substr((string)($_GET['error_description'] ?? $_GET['error']), 0, 200));
    }
    if (isset($_GET['code'], $_GET['state'])) {
        $o = $_SESSION['vp_oauth'] ?? null;
        unset($_SESSION['vp_oauth']);
        if (!is_array($o) || !hash_equals((string)$o['state'], (string)$_GET['state']) || ($o['t'] ?? 0) < time() - 900) {
            slut('Forbindelsen kunne ikke bekræftes (udløbet eller ugyldig) – prøv igen.');
        }
        if ((int)$o['nummer'] !== $nr) {
            slut('Du har skiftet nummer undervejs – prøv igen.');
        }
        $api = MyUplink::fromConfig();
        $api->exchangeCode((string)$_GET['code']);
        foreach (['device_id', 'system_id', 'device_name'] as $k) {
            meta_delete($k);
        }
        $api->pickDevice();
        slut('Din varmepumpe er forbundet: ' . (string)meta_get('device_name') . '. Data hentes ved næste opsamling (inden for 10 minutter).', true);
    }

    header('Location: ' . $tilbage);
} catch (Throwable $e) {
    error_log('myuplink.php [' . $nr . ']: ' . $e->getMessage());
    slut('Fejl: ' . $e->getMessage());
}
