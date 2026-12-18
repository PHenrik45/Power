<?php
/** Log ind: husker på denne enhed, at siden skal bruge adgangssystemet, og sender videre til siden. */
declare(strict_types=1);
$GLOBALS['vp_kraev_login'] = true; // adgang_kraev() kaldes altid her (tilmelding ved behov)
require __DIR__ . '/lib/bootstrap.php';

setcookie(VP_LOGIN_COOKIE, '1', [
    'expires'  => time() + 400 * 86400,
    'path'     => rtrim(str_replace('\\', '/', dirname((string)$_SERVER['SCRIPT_NAME'])), '/') . '/',
    'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true,
    'samesite' => 'Lax',
]);
header('Location: ./');
