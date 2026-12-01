
<?php

function kdsTestHttpLogin(
    string $baseHttp,
    string $username,
    string $password
): string {
    $url = rtrim($baseHttp, '/') . '/index.php?page=login';

    // Get the login page and its session cookie.
    $getCtx = stream_context_create(['http' => [
        'method' => 'GET',
        'ignore_errors' => true,
        'follow_location' => 0,
        'timeout' => 10,
    ]]);

    $html = file_get_contents($url, false, $getCtx);
    $cookie = '';
    $status = 0;

    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
            $status = (int) $m[1];
        }

        if (preg_match(
            '/^Set-Cookie:\s*(PHPSESSID=[^;]+)/i',
            $h,
            $m
        )) {
            $cookie = $m[1];
        }
    }

    if (
        $status !== 200 ||
        $html === false ||
        $cookie === '' ||
        !preg_match(
            '/name="csrf_token"\s+value="([a-f0-9]{64})"/i',
            $html,
            $m
        )
    ) {
        throw new RuntimeException(
            'Unable to obtain login session and CSRF token.'
        );
    }

    $token = $m[1];

    // Submit login with the same session and CSRF token.
    $postCtx = stream_context_create(['http' => [
        'method' => 'POST',
        'header' =>
        "Content-Type: application/x-www-form-urlencoded\r\n" .
            "Cookie: {$cookie}\r\n",
        'content' => http_build_query([
            'login_submit' => '1',
            'username' => $username,
            'password' => $password,
            'csrf_token' => $token,
        ]),
        'ignore_errors' => true,
        'follow_location' => 0,
        'timeout' => 10,
    ]]);

    $http_response_header = [];

    file_get_contents($url, false, $postCtx);

    $status = 0;
    $newCookie = '';

    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
            $status = (int) $m[1];
        }

        if (preg_match(
            '/^Set-Cookie:\s*(PHPSESSID=[^;]+)/i',
            $h,
            $m
        )) {
            $newCookie = $m[1];
        }
    }

    if (
        !in_array($status, [302, 303], true) ||
        $newCookie === '' ||
        $newCookie === $cookie
    ) {
        return '';
    }

    return $newCookie;
}
