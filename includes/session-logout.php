
<?php
/**
 * SmartDine - Shared session logout.
 * KDS & Warehouse.
 */

function smartdineDestroyCurrentSession(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }

    $_SESSION = [];

    $params = session_get_cookie_params();
    $name = session_name();

    session_destroy();

    if (ini_get('session.use_cookies')) {
        setcookie($name, '', [
            'expires'  => time() - 42000,
            'path'     => $params['path'],
            'domain'   => $params['domain'],
            'secure'   => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => $params['samesite'] ?? 'Lax',
        ]);
    }

    unset($_COOKIE[$name]);
}
