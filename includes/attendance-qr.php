<?php

declare(strict_types=1);

require_once __DIR__ . '/attendance.php';

const ATTENDANCE_QR_WINDOW_SECONDS = 30;
const ATTENDANCE_QR_GRACE_SECONDS = 5;
const ATTENDANCE_QR_MAX_FAILS = 5;
const ATTENDANCE_QR_FAIL_WINDOW = 120;
const ATTENDANCE_QR_BLOCK_SECONDS = 60;
const ATTENDANCE_QR_ALLOWED_METHODS = ['qr_dynamic', 'qr_pin', 'manual', 'manager_adjust', 'auto_missed'];

/**
 * Khởi tạo bảng lưu phiên QR 30s, giới hạn thử PIN và cột phương thức chấm công.
 * Luôn gọi trước khi mở transaction vì DDL tự commit trong MySQL.
 */
function ensureAttendanceQrSchema(PDO $pdo): void
{
    static $ensuredKeys = [];

    if ($pdo->inTransaction()) {
        return;
    }

    try {
        $dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
    } catch (Throwable $e) {
        $dbName = '';
    }

    $cacheKey = $dbName . '#' . spl_object_id($pdo);
    if (isset($ensuredKeys[$cacheKey])) {
        return;
    }

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS attendance_qr_challenges (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id INT NOT NULL,
            intent ENUM('check_in', 'check_out') NOT NULL,
            token_hash CHAR(64)
                CHARACTER SET ascii
                COLLATE ascii_bin
                NOT NULL,
            qr_token VARCHAR(80)
                CHARACTER SET ascii
                COLLATE ascii_bin
                DEFAULT NULL,
            pin_code CHAR(6)
                CHARACTER SET ascii
                COLLATE ascii_bin
                NOT NULL,
            status ENUM('pending', 'used', 'cancelled') NOT NULL DEFAULT 'pending',
            used_method VARCHAR(20) DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            expires_at DATETIME NOT NULL,
            used_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_att_qr_token_hash (token_hash),
            KEY idx_att_qr_user_status (user_id, status, expires_at),
            CONSTRAINT fk_att_qr_challenges_user
                FOREIGN KEY (user_id)
                REFERENCES users(id)
                ON DELETE CASCADE
        ) ENGINE=InnoDB
          DEFAULT CHARSET=utf8mb4
          COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS attendance_qr_attempts (
            user_id INT NOT NULL,
            failed_count INT UNSIGNED NOT NULL DEFAULT 0,
            window_started_at DATETIME NOT NULL
                DEFAULT CURRENT_TIMESTAMP,
            blocked_until DATETIME DEFAULT NULL,
            updated_at DATETIME NOT NULL
                DEFAULT CURRENT_TIMESTAMP
                ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (user_id),
            CONSTRAINT fk_att_qr_attempts_user
                FOREIGN KEY (user_id)
                REFERENCES users(id)
                ON DELETE CASCADE
        ) ENGINE=InnoDB
          DEFAULT CHARSET=utf8mb4
          COLLATE=utf8mb4_unicode_ci"
    );

    $colQrToken = $pdo->query("SHOW COLUMNS FROM `attendance_qr_challenges` LIKE 'qr_token'")->fetch();
    if (!$colQrToken) {
        $pdo->exec("ALTER TABLE `attendance_qr_challenges` ADD COLUMN `qr_token` VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL AFTER `token_hash`");
    }

    $colIn = $pdo->query("SHOW COLUMNS FROM `employee_attendance` LIKE 'check_in_method'")->fetch();
    if (!$colIn) {
        $pdo->exec("ALTER TABLE `employee_attendance` ADD COLUMN `check_in_method` VARCHAR(20) NOT NULL DEFAULT 'manual'");
    }

    $colOut = $pdo->query("SHOW COLUMNS FROM `employee_attendance` LIKE 'check_out_method'")->fetch();
    if (!$colOut) {
        $pdo->exec("ALTER TABLE `employee_attendance` ADD COLUMN `check_out_method` VARCHAR(20) DEFAULT NULL");
    }

    $ensuredKeys[$cacheKey] = true;
}

/**
 * Chuẩn hóa chuỗi token QR dạng KDSAC.<48hex> (hoặc lấy từ URL).
 */
function attendanceQrExtractToken(string $raw): string
{
    $trimmed = trim($raw);
    if ($trimmed === '') {
        return '';
    }

    if (preg_match('/^KDSAC\.[a-f0-9]{48}$/', $trimmed) === 1) {
        return $trimmed;
    }

    $parts = parse_url($trimmed);
    if (is_array($parts) && !empty($parts['query'])) {
        parse_str($parts['query'], $query);
        $candidate = is_string($query['token'] ?? null) ? trim($query['token']) : '';
        if (preg_match('/^KDSAC\.[a-f0-9]{48}$/', $candidate) === 1) {
            return $candidate;
        }
    }

    return '';
}

/**
 * Tạo phiên QR 30s + mã dự phòng 6 chữ số gắn chặt với nhân viên và hành động (vào/ra ca).
 */
function attendanceCreateQrChallenge(
    PDO $pdo,
    int $userId,
    string $requestedIntent = ''
): array {
    ensureAttendanceQrSchema($pdo);

    $ttlSeconds = ATTENDANCE_QR_WINDOW_SECONDS + ATTENDANCE_QR_GRACE_SECONDS;

    $pdo->beginTransaction();
    try {
        attendanceLockUser($pdo, $userId);

        $openShift = attendanceGetOpenShift($pdo, $userId);
        $openShiftIsStale = ($openShift !== null && attendanceIsShiftStale($pdo, $openShift));
        $intent = $requestedIntent;
        if ($intent === '') {
            $intent = ($openShift && !$openShiftIsStale) ? 'check_out' : 'check_in';
        }

        if (!in_array($intent, ['check_in', 'check_out'], true)) {
            throw new AttendanceException('Loại chấm công không hợp lệ.');
        }

        if ($intent === 'check_in' && $openShift !== null && !$openShiftIsStale) {
            throw new AttendanceException('Bạn đang có ca làm việc chưa kết thúc.');
        }
        if ($intent === 'check_out' && $openShift === null) {
            throw new AttendanceException('Bạn chưa chấm công vào ca.');
        }

        if ($intent === 'check_in') {
            $futureStmt = $pdo->prepare(
                "SELECT COUNT(*) FROM `employee_attendance` WHERE `user_id` = ? AND `check_out_at` > NOW()"
            );
            $futureStmt->execute([$userId]);
            if ((int) $futureStmt->fetchColumn() > 0) {
                throw new AttendanceException('Thời gian ca trước chưa hợp lệ.');
            }
        }

        $cancelStmt = $pdo->prepare(
            "UPDATE `attendance_qr_challenges`
             SET `status` = 'cancelled', `qr_token` = NULL
             WHERE `user_id` = ? AND `status` = 'pending'"
        );
        $cancelStmt->execute([$userId]);

        // Dọn dữ liệu challenge cũ quá 24 giờ.
        $pdo->exec(
            "DELETE FROM `attendance_qr_challenges`
             WHERE `expires_at` < NOW() - INTERVAL 1 DAY"
        );

        $rawToken = 'KDSAC.' . bin2hex(random_bytes(24));
        $tokenHash = hash('sha256', $rawToken);
        $pinCode = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        $insStmt = $pdo->prepare(
            "INSERT INTO `attendance_qr_challenges`
             (`user_id`, `intent`, `token_hash`, `qr_token`, `pin_code`, `status`, `expires_at`)
             VALUES (?, ?, ?, ?, ?, 'pending', NOW() + INTERVAL {$ttlSeconds} SECOND)"
        );
        $insStmt->execute([$userId, $intent, $tokenHash, $rawToken, $pinCode]);
        $challengeId = (int) $pdo->lastInsertId();

        $pdo->commit();

        return [
            'challenge_id'   => $challengeId,
            'intent'         => $intent,
            'token'          => $rawToken,
            'pin_code'       => $pinCode,
            'window_seconds' => ATTENDANCE_QR_WINDOW_SECONDS,
            'expires_in'     => ATTENDANCE_QR_WINDOW_SECONDS,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Đọc trạng thái phiên QR theo user để giao diện tự động đóng QR sau khi điện thoại xác nhận xong.
 */
function attendanceGetUserChallengeStatus(PDO $pdo, int $userId, int $challengeId): array
{
    ensureAttendanceQrSchema($pdo);

    $stmt = $pdo->prepare(
        "SELECT `id`, `intent`, `status`, `used_method`, `used_at`,
                GREATEST(0, TIMESTAMPDIFF(SECOND, NOW(), `expires_at`)) AS remaining_ttl,
                (`expires_at` < NOW()) AS is_expired
         FROM `attendance_qr_challenges`
         WHERE `id` = ? AND `user_id` = ?
         LIMIT 1"
    );
    $stmt->execute([$challengeId, $userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        throw new AttendanceException('Không tìm thấy phiên mã QR.');
    }

    $effectiveStatus = (string) $row['status'];
    if ($effectiveStatus === 'pending' && (int) $row['is_expired'] === 1) {
        $effectiveStatus = 'expired';
    }

    return [
        'challenge_id'  => (int) $row['id'],
        'intent'        => (string) $row['intent'],
        'status'        => $effectiveStatus,
        'used_method'   => $row['used_method'],
        'used_at'       => $row['used_at'],
        'remaining_ttl' => (int) $row['remaining_ttl'],
    ];
}

/**
 * Đọc thông tin phiên QR (chỉ đọc, phục vụ màn hình xác nhận trên điện thoại).
 */
function attendanceGetQrChallengeByToken(PDO $pdo, string $rawToken): ?array
{
    ensureAttendanceQrSchema($pdo);

    $token = attendanceQrExtractToken($rawToken);
    if ($token === '') {
        return null;
    }

    $tokenHash = hash('sha256', $token);
    $stmt = $pdo->prepare(
        "SELECT c.`id`, c.`user_id`, c.`intent`, c.`status`, c.`used_method`,
                c.`created_at`, c.`expires_at`, c.`used_at`,
                GREATEST(0, TIMESTAMPDIFF(SECOND, NOW(), c.`expires_at`)) AS remaining_seconds,
                (c.`expires_at` < NOW()) AS is_expired,
                u.`fullname`, u.`employee_code`, u.`role`, u.`status` AS user_status
         FROM `attendance_qr_challenges` c
         INNER JOIN `users` u ON u.`id` = c.`user_id`
         WHERE c.`token_hash` = ?
         LIMIT 1"
    );
    $stmt->execute([$tokenHash]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        return null;
    }

    $effectiveStatus = (string) $row['status'];
    if ($effectiveStatus === 'pending' && (int) $row['is_expired'] === 1) {
        $effectiveStatus = 'expired';
    }

    $row['effective_status'] = $effectiveStatus;
    $row['token'] = $token;
    return $row;
}

/**
 * Thực thi Vào ca hoặc Ra ca bên trong transaction đang mở.
 */
function attendanceCompleteShiftInTx(PDO $pdo, int $userId, string $intent, string $method): array
{
    if ($intent === 'check_in') {
        return attendanceCheckInInTx($pdo, $userId, $method);
    }
    if ($intent === 'check_out') {
        return attendanceCheckOutInTx($pdo, $userId, $method);
    }
    throw new AttendanceException('Hành động chấm công không hợp lệ.');
}

/**
 * Điện thoại xác nhận chấm công từ mã QR đã quét (một lần duy nhất trong cửa sổ 30s + grace).
 */
function attendanceConsumeQrToken(PDO $pdo, string $rawToken): array
{
    ensureAttendanceQrSchema($pdo);

    $token = attendanceQrExtractToken($rawToken);
    if ($token === '') {
        throw new AttendanceException('Mã QR không hợp lệ hoặc sai định dạng.');
    }

    $tokenHash = hash('sha256', $token);

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            "SELECT `id`, `user_id`, `intent`, `status`,
                    (`expires_at` < NOW()) AS is_expired
             FROM `attendance_qr_challenges`
             WHERE `token_hash` = ?
             LIMIT 1
             FOR UPDATE"
        );
        $stmt->execute([$tokenHash]);
        $challenge = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$challenge) {
            throw new AttendanceException('Mã QR không tồn tại hoặc đã bị hủy.');
        }

        if ($challenge['status'] === 'used') {
            throw new AttendanceException('Mã QR này đã được sử dụng.');
        }

        if ($challenge['status'] !== 'pending' || (int) $challenge['is_expired'] === 1) {
            throw new AttendanceException('Mã QR đã hết hạn (30 giây). Vui lòng quét mã mới trên màn hình.');
        }

        $userId = (int) $challenge['user_id'];
        $intent = (string) $challenge['intent'];

        $user = attendanceLockUser($pdo, $userId);
        $shift = attendanceCompleteShiftInTx($pdo, $userId, $intent, 'qr_dynamic');

        $upd = $pdo->prepare(
            "UPDATE `attendance_qr_challenges`
             SET `status` = 'used', `used_method` = 'qr_dynamic', `used_at` = NOW(), `qr_token` = NULL
             WHERE `id` = ? AND `status` = 'pending'"
        );
        $upd->execute([(int) $challenge['id']]);
        if ($upd->rowCount() !== 1) {
            throw new AttendanceException('Không thể xác nhận mã QR này.');
        }

        $pdo->commit();

        return [
            'action_taken' => $intent,
            'method'       => 'qr_dynamic',
            'shift'        => $shift,
            'employee'     => [
                'id'            => (int) $user['id'],
                'fullname'      => (string) $user['fullname'],
                'employee_code' => (string) ($user['employee_code'] ?? ''),
            ],
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Kiểm tra trạng thái khóa thử sai mã 6 số của nhân viên (transaction riêng để giữ bộ đếm khi thất bại).
 */
function attendanceQrAssertNotPinBlocked(PDO $pdo, int $userId): void
{
    $pdo->beginTransaction();
    try {
        $ins = $pdo->prepare(
            "INSERT IGNORE INTO `attendance_qr_attempts` (`user_id`, `failed_count`, `window_started_at`, `blocked_until`)
             VALUES (?, 0, NOW(), NULL)"
        );
        $ins->execute([$userId]);

        $sel = $pdo->prepare(
            "SELECT UNIX_TIMESTAMP(`blocked_until`) AS blocked_ts, UNIX_TIMESTAMP() AS now_ts
             FROM `attendance_qr_attempts`
             WHERE `user_id` = ?
             FOR UPDATE"
        );
        $sel->execute([$userId]);
        $row = $sel->fetch(PDO::FETCH_ASSOC);

        $nowDb = (int) ($row['now_ts'] ?? time());
        $blockedTs = (int) ($row['blocked_ts'] ?? 0);
        $pdo->commit();

        if ($blockedTs > $nowDb) {
            $retryAfter = max(1, $blockedTs - $nowDb);
            throw new AttendanceException(
                'Bạn đã nhập sai mã 6 số quá nhiều lần. Vui lòng thử lại sau ' . $retryAfter . ' giây.'
            );
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function attendanceQrRecordPinFailure(PDO $pdo, int $userId, string $errorMessage): void
{
    $pdo->beginTransaction();
    try {
        $sel = $pdo->prepare(
            "SELECT `failed_count`,
                    UNIX_TIMESTAMP(`window_started_at`) AS window_ts,
                    UNIX_TIMESTAMP() AS now_ts
             FROM `attendance_qr_attempts`
             WHERE `user_id` = ?
             FOR UPDATE"
        );
        $sel->execute([$userId]);
        $row = $sel->fetch(PDO::FETCH_ASSOC);

        $nowDb = (int) ($row['now_ts'] ?? time());
        $windowTs = (int) ($row['window_ts'] ?? 0);
        $prevFails = (int) ($row['failed_count'] ?? 0);
        $windowExpired = ($nowDb - $windowTs) > ATTENDANCE_QR_FAIL_WINDOW;
        $nextFails = $windowExpired ? 1 : ($prevFails + 1);
        $shouldBlock = $nextFails >= ATTENDANCE_QR_MAX_FAILS;

        if ($windowExpired) {
            $upd = $pdo->prepare(
                "UPDATE `attendance_qr_attempts`
                 SET `failed_count` = ?, `window_started_at` = NOW(),
                     `blocked_until` = CASE WHEN ? THEN NOW() + INTERVAL " . ATTENDANCE_QR_BLOCK_SECONDS . " SECOND ELSE NULL END
                 WHERE `user_id` = ?"
            );
            $upd->execute([$nextFails, $shouldBlock ? 1 : 0, $userId]);
        } else {
            $upd = $pdo->prepare(
                "UPDATE `attendance_qr_attempts`
                 SET `failed_count` = ?,
                     `blocked_until` = CASE WHEN ? THEN NOW() + INTERVAL " . ATTENDANCE_QR_BLOCK_SECONDS . " SECOND ELSE NULL END
                 WHERE `user_id` = ?"
            );
            $upd->execute([$nextFails, $shouldBlock ? 1 : 0, $userId]);
        }

        $pdo->commit();

        if ($shouldBlock) {
            throw new AttendanceException(
                'Nhập sai mã 6 số quá ' . ATTENDANCE_QR_MAX_FAILS . ' lần. Tạm khóa xác nhận trong ' . ATTENDANCE_QR_BLOCK_SECONDS . ' giây.'
            );
        }

        throw new AttendanceException($errorMessage);
    } catch (AttendanceException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Phương án dự phòng: xác nhận chấm công bằng mã 6 chữ số khi không thể quét mã QR.
 */
function attendanceVerifyPinChallenge(
    PDO $pdo,
    int $userId,
    int $challengeId,
    string $pinRaw
): array {
    ensureAttendanceQrSchema($pdo);

    $pinClean = preg_replace('/\s+/', '', trim($pinRaw)) ?? '';
    if (preg_match('/^\d{6}$/', $pinClean) !== 1) {
        throw new AttendanceException('Vui lòng nhập đủ 6 chữ số.');
    }

    attendanceQrAssertNotPinBlocked($pdo, $userId);

    $pdo->beginTransaction();
    try {
        attendanceLockUser($pdo, $userId);

        if ($challengeId > 0) {
            $stmt = $pdo->prepare(
                "SELECT `id`, `intent`, `pin_code`, `status`,
                        (`expires_at` < NOW()) AS is_expired
                 FROM `attendance_qr_challenges`
                 WHERE `id` = ? AND `user_id` = ?
                 LIMIT 1
                 FOR UPDATE"
            );
            $stmt->execute([$challengeId, $userId]);
        } else {
            $stmt = $pdo->prepare(
                "SELECT `id`, `intent`, `pin_code`, `status`,
                        (`expires_at` < NOW()) AS is_expired
                 FROM `attendance_qr_challenges`
                 WHERE `user_id` = ? AND `status` = 'pending'
                 ORDER BY `id` DESC
                 LIMIT 1
                 FOR UPDATE"
            );
            $stmt->execute([$userId]);
        }

        $challenge = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$challenge || $challenge['status'] !== 'pending' || (int) $challenge['is_expired'] === 1) {
            $pdo->rollBack();
            attendanceQrRecordPinFailure($pdo, $userId, 'Mã 6 số đã hết hạn hoặc không còn hiệu lực. Vui lòng lấy mã mới.');
        }

        if (!hash_equals((string) $challenge['pin_code'], $pinClean)) {
            $pdo->rollBack();
            attendanceQrRecordPinFailure($pdo, $userId, 'Mã 6 chữ số không chính xác. Vui lòng kiểm tra lại.');
        }

        $intent = (string) $challenge['intent'];
        $shift = attendanceCompleteShiftInTx($pdo, $userId, $intent, 'qr_pin');

        $upd = $pdo->prepare(
            "UPDATE `attendance_qr_challenges`
             SET `status` = 'used', `used_method` = 'qr_pin', `used_at` = NOW(), `qr_token` = NULL
             WHERE `id` = ? AND `status` = 'pending'"
        );
        $upd->execute([(int) $challenge['id']]);
        if ($upd->rowCount() !== 1) {
            throw new AttendanceException('Không thể xác nhận mã 6 số lúc này.');
        }

        $reset = $pdo->prepare(
            "UPDATE `attendance_qr_attempts`
             SET `failed_count` = 0, `window_started_at` = NOW(), `blocked_until` = NULL
             WHERE `user_id` = ?"
        );
        $reset->execute([$userId]);

        $pdo->commit();

        return [
            'action_taken' => $intent,
            'method'       => 'qr_pin',
            'shift'        => $shift,
        ];
    } catch (AttendanceException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Nhân viên hủy yêu cầu QR đang chờ trên điện thoại.
 */
function attendanceCancelQrChallenge(PDO $pdo, int $userId, int $challengeId): void
{
    ensureAttendanceQrSchema($pdo);

    if ($challengeId > 0) {
        $stmt = $pdo->prepare(
            "UPDATE `attendance_qr_challenges`
             SET `status` = 'cancelled', `qr_token` = NULL
             WHERE `id` = ? AND `user_id` = ? AND `status` = 'pending'"
        );
        $stmt->execute([$challengeId, $userId]);
        return;
    }

    $stmt = $pdo->prepare(
        "UPDATE `attendance_qr_challenges`
         SET `status` = 'cancelled', `qr_token` = NULL
         WHERE `user_id` = ? AND `status` = 'pending'"
    );
    $stmt->execute([$userId]);
}

/**
 * Hàng đợi yêu cầu chấm công QR 30s hiển thị trên máy POS của Admin & Quản lý ca.
 * Không bị khóa kể cả khi Quản lý ca hoặc Admin đã tự chấm công cho bản thân.
 */
function attendanceManagerGetQrQueue(PDO $pdo, int $actorId): array
{
    ensureAttendanceQrSchema($pdo);

    $stmt = $pdo->prepare(
        "SELECT id, role, status FROM users WHERE id = ? LIMIT 1"
    );
    $stmt->execute([$actorId]);
    $actor = $stmt->fetch(PDO::FETCH_ASSOC);

    if (
        !$actor ||
        $actor['status'] !== 'active' ||
        !in_array($actor['role'], ['admin', 'shift_manager'], true)
    ) {
        throw new AttendanceException('Bạn không có quyền xem màn hình QR chấm công POS.');
    }

    $window = ATTENDANCE_QR_WINDOW_SECONDS;
    $sql = "SELECT c.`id` AS challenge_id,
                   c.`user_id`,
                   u.`employee_code`,
                   u.`fullname`,
                   u.`role`,
                   c.`intent`,
                   c.`qr_token` AS token,
                   c.`pin_code`,
                   {$window} AS window_seconds,
                   GREATEST(1, {$window} - TIMESTAMPDIFF(SECOND, c.`created_at`, NOW())) AS expires_in,
                   c.`created_at`
            FROM `attendance_qr_challenges` c
            INNER JOIN `users` u ON u.`id` = c.`user_id`
            WHERE c.`status` = 'pending'
              AND c.`qr_token` IS NOT NULL
              AND c.`expires_at` > NOW()
              AND TIMESTAMPDIFF(SECOND, c.`created_at`, NOW()) <= {$window}
              AND u.`status` = 'active'
            ORDER BY c.`created_at` ASC, c.`id` ASC";

    $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

    return array_map(static function (array $row): array {
        return [
            'challenge_id'   => (int) $row['challenge_id'],
            'user_id'        => (int) $row['user_id'],
            'employee_code'  => (string) ($row['employee_code'] ?? ''),
            'fullname'       => (string) $row['fullname'],
            'role'           => (string) $row['role'],
            'intent'         => (string) $row['intent'],
            'token'          => (string) $row['token'],
            'pin_code'       => (string) $row['pin_code'],
            'window_seconds' => (int) $row['window_seconds'],
            'expires_in'     => (int) $row['expires_in'],
            'created_at'     => (string) $row['created_at'],
        ];
    }, $rows);
}

