<?php

declare(strict_types=1);

/**
 * SmartDine KDS
 * Login rate limiting.
 *
 * Limits:
 * - Account + IP: 5 failures
 * - Account: 10 failures
 * - IP: 30 failures
 *
 * Window: 300 seconds.
 * Block duration: 60 seconds.
 */

const KDS_LOGIN_WINDOW = 300;
const KDS_LOGIN_BLOCK = 60;


/**
 * Build rate-limit scopes.
 */
function kdsLoginScopes(?int $userId, string $ip): array
{
    $packedIp = inet_pton($ip);

    if ($packedIp === false) {
        throw new InvalidArgumentException('Invalid client IP.');
    }

    // Normalize IPv4-mapped IPv6 addresses.
    if (
        strlen($packedIp) === 16 &&
        substr($packedIp, 0, 12) ===
        str_repeat("\x00", 10) . "\xff\xff"
    ) {
        $packedIp = substr($packedIp, 12);
    }

    $ipKey = bin2hex($packedIp);

    $scopes = [
        hash('sha256', 'ip:' . $ipKey) => [
            'limit' => 30,
            'reset_on_success' => false
        ]
    ];

    if ($userId !== null && $userId > 0) {
        $scopes[hash(
            'sha256',
            'account:' . $userId
        )] = [
            'limit' => 10,
            'reset_on_success' => true
        ];

        $scopes[hash(
            'sha256',
            'account-ip:' . $userId . ':' . $ipKey
        )] = [
            'limit' => 5,
            'reset_on_success' => true
        ];
    } else {
        $scopes[hash(
            'sha256',
            'unknown-account-ip:' . $ipKey
        )] = [
            'limit' => 5,
            'reset_on_success' => false
        ];
    }

    // Consistent locking order reduces deadlock risk.
    ksort($scopes, SORT_STRING);

    return $scopes;
}

/**
 * Check limits and execute password verification
 * while holding the relevant database row locks.
 *
 * The callback must only verify credentials.
 * It must not create a login session or commit a transaction.
 */
function kdsLoginThrottle(
    PDO $pdo,
    ?int $userId,
    string $ip,
    callable $verify
): array {
    if ($pdo->inTransaction()) {
        throw new LogicException(
            'Login throttle requires its own transaction.'
        );
    }

    $scopes = kdsLoginScopes($userId, $ip);

    try {
        $pdo->beginTransaction();

        $insert = $pdo->prepare("
            INSERT INTO login_attempts (
                scope_key,
                failed_count,
                window_started_at
            )
            VALUES (?, 0, NOW())
            ON DUPLICATE KEY UPDATE
                scope_key = VALUES(scope_key)
        ");

        $select = $pdo->prepare("
            SELECT
                failed_count,
                UNIX_TIMESTAMP(window_started_at) AS window_ts,
                UNIX_TIMESTAMP(blocked_until) AS blocked_ts
            FROM login_attempts
            WHERE scope_key = ?
            FOR UPDATE
        ");

        $rows = [];

        foreach ($scopes as $key => $scope) {
            $insert->execute([$key]);

            $select->execute([$key]);

            $row = $select->fetch(PDO::FETCH_ASSOC);

            $select->closeCursor();

            if (!$row) {
                throw new RuntimeException(
                    'Login throttle row unavailable.'
                );
            }

            $rows[$key] = $row;
        }

        // Use database time after obtaining the locks.
        $now = (int) $pdo
            ->query("SELECT UNIX_TIMESTAMP()")
            ->fetchColumn();

        $retryAfter = 0;

        foreach ($rows as $row) {
            $blockedUntil = (int) ($row['blocked_ts'] ?? 0);

            if ($blockedUntil > $now) {
                $retryAfter = max(
                    $retryAfter,
                    $blockedUntil - $now
                );
            }
        }

        if ($retryAfter > 0) {
            $pdo->commit();

            return [
                'success' => false,
                'blocked' => true,
                'retry_after' => $retryAfter
            ];
        }

        // Verify credentials only after checking all scopes.
        $matched = $verify() === true;

        if ($matched) {
            $reset = $pdo->prepare("
                DELETE FROM login_attempts
                WHERE scope_key = ?
            ");

            foreach ($scopes as $key => $scope) {
                if ($scope['reset_on_success']) {
                    $reset->execute([$key]);
                }
            }

            $pdo->commit();

            return [
                'success' => true,
                'blocked' => false,
                'retry_after' => 0
            ];
        }

        $update = $pdo->prepare("
            UPDATE login_attempts
            SET
                failed_count = ?,
                window_started_at = FROM_UNIXTIME(?),
                blocked_until = FROM_UNIXTIME(?),
                updated_at = NOW()
            WHERE scope_key = ?
        ");

        foreach ($scopes as $key => $scope) {
            $row = $rows[$key];

            $count = (int) $row['failed_count'];
            $windowStart = (int) $row['window_ts'];
            $previousBlock = (int) ($row['blocked_ts'] ?? 0);

            // Reset expired windows and completed blocks.
            if (
                $now - $windowStart >= KDS_LOGIN_WINDOW ||
                $previousBlock > 0
            ) {
                $count = 0;
                $windowStart = $now;
            }

            $count++;

            $blockedUntil = null;

            if ($count >= $scope['limit']) {
                $blockedUntil = $now + KDS_LOGIN_BLOCK;

                $retryAfter = max(
                    $retryAfter,
                    KDS_LOGIN_BLOCK
                );
            }

            $update->execute([
                $count,
                $windowStart,
                $blockedUntil,
                $key
            ]);
        }

        $pdo->commit();

        return [
            'success' => false,
            'blocked' => $retryAfter > 0,
            'retry_after' => $retryAfter
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $e;
    }
}

/**
 * Remove expired throttle records older than 24 hours.
 * Run separately from authentication transactions.
 */
function kdsLoginThrottleCleanup(PDO $pdo): int
{
    if ($pdo->inTransaction()) {
        throw new LogicException(
            'Cleanup cannot run inside a transaction.'
        );
    }

    return $pdo->exec("
        DELETE FROM login_attempts
        WHERE updated_at < NOW() - INTERVAL 1 DAY
        AND (
            blocked_until IS NULL
            OR blocked_until <= NOW()
        )
        LIMIT 500
    ");
}
