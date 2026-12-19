<?php
declare(strict_types=1);
/**
 * Modtager gulvvarme-målinger fra Raspberry Pi'en (uponor_log.py).
 * POST, JSON {"maalinger": [{termostat, ts, navn, rum, setpunkt, gulv, fugt, varme}, ...]}
 * Header: Authorization: Bearer <nøgle fra Indstillinger>. Nøglen bestemmer nummeret.
 */
$GLOBALS['vp_maskine'] = true;
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/Gulvvarme.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function svar(int $kode, array $data): void
{
    http_response_code($kode);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    svar(405, ['ok' => false, 'fejl' => 'Kun POST']);
}

$auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
$noegle = preg_match('/^Bearer\s+(\S+)$/i', $auth, $m) ? $m[1] : (string)($_SERVER['HTTP_X_NOEGLE'] ?? '');
$nr = Gulvvarme::nummerFraNoegle($noegle);
if ($nr === null) {
    usleep(300000);
    svar(401, ['ok' => false, 'fejl' => 'Ukendt nøgle – opret en under Indstillinger']);
}
Nummer::set($nr);

if (!Gulvvarme::tabelFindes()) {
    svar(500, ['ok' => false, 'fejl' => "Tabellen for 'Gulvvarme' findes ikke – tilføj den under 'tables' i config.php"]);
}

$raw = file_get_contents('php://input', false, null, 0, 2_000_000);
$data = json_decode((string)$raw, true);
if (!is_array($data) || !isset($data['maalinger']) || !is_array($data['maalinger'])) {
    svar(400, ['ok' => false, 'fejl' => 'Forventer JSON med "maalinger"']);
}
if (count($data['maalinger']) > 5000) {
    svar(413, ['ok' => false, 'fejl' => 'Højst 5000 målinger pr. kald']);
}

try {
    [$gemt, $afvist] = Gulvvarme::gem($data['maalinger']);
    meta_set('gulv_sidst', (string)time());
    svar(200, ['ok' => true, 'gemt' => $gemt, 'afvist' => $afvist]);
} catch (Throwable $e) {
    error_log('gulvvarme_ind.php: ' . $e->getMessage());
    svar(500, ['ok' => false, 'fejl' => 'Databasefejl']);
}
