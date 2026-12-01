<?php

function smartdineSessionStart(): void
{
    if (session_status() !== PHP_SESSION_NONE) {
        return;
    }

    if (headers_sent()) {
        return;
    }

    $forwardedProto = strtolower(trim(explode(
        ',',
        (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')
    )[0]));

    $cfVisitor = (string) ($_SERVER['HTTP_CF_VISITOR'] ?? '');

    $isHttps =
        (!empty($_SERVER['HTTPS'])
            && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || (($_SERVER['SERVER_PORT'] ?? '') === '443')
        || ($forwardedProto === 'https')
        || (strtolower((string)
        ($_SERVER['HTTP_X_FORWARDED_SSL'] ?? '')) === 'on')
        || (strpos($cfVisitor, '"https"') !== false);

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');

    session_name('PHPSESSID');

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_start();
}
