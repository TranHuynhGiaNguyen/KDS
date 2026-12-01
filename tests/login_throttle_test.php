<?php

declare(strict_types=1);

require_once __DIR__ . '/database-safety.php';

$pdo = kdsRequireTestDatabase();

require_once __DIR__ . '/../includes/login-throttle.php';

$passed = 0;
$keys = [];

function check(bool $condition, string $message): void
{
    global $passed;

    if (!$condition) {
        throw new RuntimeException($message);
    }

    $passed++;
    echo "[PASS] $message\n";
}

function attempt(
    PDO $pdo,
    int $userId,
    string $ip,
    bool $correct
): array {
    global $keys;

    foreach (kdsLoginScopes($userId, $ip) as $key => $scope) {
        $keys[$key] = true;
    }

    return kdsLoginThrottle(
        $pdo,
        $userId,
        $ip,
        static fn(): bool => $correct
    );
}

$userId = random_int(100000000, 200000000);
$ip = '2001:db8::' . bin2hex(random_bytes(2));
$ip2 = '2001:db8:1::' . bin2hex(random_bytes(2));

$exitCode = 0;

try {
    echo "===== LOGIN THROTTLE TEST =====\n";

    check(
        $pdo->query('SELECT DATABASE()')->fetchColumn()
            === 'smartdine_kds_auth_test',
        'Correct test database'
    );

    // Test 1: Correct credentials.
    $result = attempt($pdo, $userId, $ip, true);

    check(
        $result['success'] && !$result['blocked'],
        'Correct credentials accepted'
    );

    // Test 2: First four failures.
    for ($i = 1; $i <= 4; $i++) {
        $result = attempt($pdo, $userId, $ip, false);

        check(
            !$result['success'] && !$result['blocked'],
            "Failed attempt $i not blocked"
        );
    }

    // Test 3: Fifth failure.
    $result = attempt($pdo, $userId, $ip, false);

    check(
        $result['blocked']
            && $result['retry_after'] > 0
            && $result['retry_after'] <= 60,
        'Fifth failure triggers temporary block'
    );

    // Test 4: Blocked credentials are not verified.
    $called = false;

    $result = kdsLoginThrottle(
        $pdo,
        $userId,
        $ip,
        static function () use (&$called): bool {
            $called = true;
            return true;
        }
    );

    check(
        $result['blocked'] && !$called,
        'Blocked request cannot verify credentials'
    );

    // Test 5: Simulate block expiration.
    $expire = $pdo->prepare("
        UPDATE login_attempts
        SET blocked_until = NOW() - INTERVAL 1 SECOND
        WHERE scope_key = ?
        AND blocked_until IS NOT NULL
    ");

    foreach (array_keys($keys) as $key) {
        $expire->execute([$key]);
    }

    $result = attempt($pdo, $userId, $ip, true);

    check(
        $result['success'] && !$result['blocked'],
        'Login accepted after block expiration'
    );

    // Test 6: Successful login resets account failures.
    attempt($pdo, $userId, $ip, false);
    attempt($pdo, $userId, $ip, false);
    attempt($pdo, $userId, $ip, true);

    $result = attempt($pdo, $userId, $ip, false);

    check(
        !$result['blocked'],
        'Successful login resets account failures'
    );

    // Reset account counters before cross-IP test.
    attempt($pdo, $userId, $ip, true);

    // Test 7: Account limit across two IP addresses.
    for ($i = 1; $i <= 5; $i++) {
        attempt($pdo, $userId, $ip, false);
    }

    for ($i = 1; $i <= 5; $i++) {
        attempt($pdo, $userId, $ip2, false);
    }

    $ip3 = '2001:db8:2::' . bin2hex(random_bytes(2));

    $result = attempt($pdo, $userId, $ip3, true);

    check(
        $result['blocked'],
        'Account limit applies across different IPs'
    );

    check(
        !$pdo->inTransaction(),
        'No unfinished database transaction'
    );
} catch (Throwable $e) {
    echo '[FAIL] ' . $e->getMessage() . "\n";
    $exitCode = 1;
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    $delete = $pdo->prepare(
        'DELETE FROM login_attempts WHERE scope_key = ?'
    );

    foreach (array_keys($keys) as $key) {
        $delete->execute([$key]);
    }

    echo "[INFO] Temporary test records removed.\n";
}

echo "\nTotal passed: $passed\n";

if ($exitCode === 0) {
    echo "[PASS] Login throttle tests completed.\n";
}

exit($exitCode);
