<?php
/** Skift til den offentlige visning på denne enhed (logger ikke ud af adgangssystemet). */
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';

setcookie(VP_LOGIN_COOKIE, '0', [
    'expires'  => time() + 400 * 86400,
    'path'     => rtrim(str_replace('\\', '/', dirname((string)$_SERVER['SCRIPT_NAME'])), '/') . '/',
    'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true,
    'samesite' => 'Lax',
]);
header('Location: ./');
