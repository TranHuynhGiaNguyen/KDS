<?php
declare(strict_types=1);

/**
 * SmartDine - Cơ chế chống spam cho đặt bàn công khai (public_reservations).
 *
 * Lớp bảo vệ:
 * 1. Chuẩn hóa & kiểm tra SĐT Việt Nam; chặn trùng khoảng 120 phút; tối đa 2 đơn pending/SĐT.
 * 2. Rate limit nguyên tử trên MySQL (reservation_rate_limits):
 *    - IP: cooldown 45s giữa 2 lần đặt thành công; tối đa 3 đơn / 15 phút; 8 đơn / 24 giờ.
 *    - SĐT chuẩn hóa: tối đa 3 đơn / 24 giờ.
 * 3. Honeypot ẩn ("website") + thời gian tối thiểu điền biểu mẫu (3 giây).
 */

if (!defined('RESERVATION_MAX_PENDING_PER_PHONE')) {
    define('RESERVATION_MAX_PENDING_PER_PHONE', 2);
}
if (!defined('RESERVATION_MIN_FILL_SECONDS')) {
    define('RESERVATION_MIN_FILL_SECONDS', 3);
}
if (!defined('RESERVATION_IP_COOLDOWN_SECONDS')) {
    define('RESERVATION_IP_COOLDOWN_SECONDS', 45);
}

/**
 * Chuẩn hóa số điện thoại về dạng 0xxxxxxxxx (chỉ giữ chữ số, đổi +84/0084/84 -> 0).
 */
function normalizeReservationPhone(string $raw): string
{
    $digits = preg_replace('/\D+/', '', $raw) ?? '';
    if ($digits === '') {
        return '';
    }
    if (strpos($digits, '0084') === 0) {
        $digits = '0' . substr($digits, 4);
    } elseif (strpos($digits, '84') === 0 && (strlen($digits) === 11 || strlen($digits) === 12)) {
        $digits = '0' . substr($digits, 2);
    }
    return $digits;
}

/**
 * Kiểm tra SĐT Việt Nam hợp lệ (di động 10 số 03/05/07/08/09 hoặc máy bàn 02 10–11 số).
 */
function isValidReservationPhone(string $normalizedPhone): bool
{
    return preg_match('/^0(?:2[0-9]{8,9}|[35789][0-9]{8})$/', $normalizedPhone) === 1;
}

/**
 * Trả về các biến thể SĐT thường gặp để tương thích ngược khi tra cứu bản ghi cũ.
 *
 * @return string[]
 */
function reservationPhoneCandidates(string $normalizedPhone, string $rawPhone = ''): array
{
    $candidates = [];
    if ($normalizedPhone !== '') {
        $candidates[] = $normalizedPhone;
        if (strpos($normalizedPhone, '0') === 0) {
            $tail = substr($normalizedPhone, 1);
            $candidates[] = '+84' . $tail;
            $candidates[] = '84' . $tail;
        }
    }
    $trimmedRaw = trim($rawPhone);
    if ($trimmedRaw !== '') {
        $candidates[] = $trimmedRaw;
    }
    return array_values(array_unique($candidates));
}

function normalizeReservationClientIp(string $ip): string
{
    $trimmed = trim($ip);
    $packed = @inet_pton($trimmed);
    if ($packed === false) {
        return 'unknown';
    }
    if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\x00", 10) . "\xff\xff") {
        $packed = substr($packed, 12);
    }
    return bin2hex($packed);
}

/**
 * Chỉ dùng REMOTE_ADDR (không tin header X-Forwarded-For có thể giả mạo).
 */
function getReservationClientIp(): string
{
    return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
}

function ensureReservationRateLimitSchema(PDO $pdo): void
{
    static $ready = [];

    if ($pdo->inTransaction()) {
        return;
    }

    $dbName = '';
    try {
        $dbName = (string) ($pdo->query('SELECT DATABASE()')->fetchColumn() ?: '');
    } catch (Throwable $e) {
        $dbName = '';
    }
    $cacheKey = spl_object_id($pdo) . ':' . $dbName;
    if (isset($ready[$cacheKey])) {
        return;
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `reservation_rate_limits` (
            `scope_key`         CHAR(64) NOT NULL PRIMARY KEY,
            `request_count`     INT UNSIGNED NOT NULL DEFAULT 0,
            `window_started_at` DATETIME NOT NULL,
            `last_request_at`   DATETIME NOT NULL,
            `updated_at`        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX `idx_res_rl_updated` (`updated_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $ready[$cacheKey] = true;
}

/**
 * Kiểm tra bẫy bot (honeypot ẩn + thời gian tối thiểu kể từ khi mở form).
 *
 * @return array{ok:bool,reason:string,message:string}
 */
function checkReservationBotTrap(
    array $post,
    int $formLoadedAt,
    ?int $nowTs = null,
    int $minFillSeconds = RESERVATION_MIN_FILL_SECONDS
): array {
    $honeypot = trim((string) ($post['website'] ?? ''));
    if ($honeypot !== '') {
        return [
            'ok'      => false,
            'reason'  => 'honeypot',
            'message' => 'Yêu cầu không hợp lệ. Vui lòng tải lại trang và thử lại.',
        ];
    }

    $now = $nowTs ?? time();
    if ($formLoadedAt <= 0) {
        return [
            'ok'      => false,
            'reason'  => 'missing_ts',
            'message' => 'Phiên gửi biểu mẫu không hợp lệ. Vui lòng tải lại trang.',
        ];
    }

    if ($minFillSeconds > 0 && ($now - $formLoadedAt) < $minFillSeconds) {
        return [
            'ok'      => false,
            'reason'  => 'too_fast',
            'message' => 'Bạn thao tác hơi nhanh. Vui lòng kiểm tra lại thông tin và gửi lại sau vài giây.',
        ];
    }

    return ['ok' => true, 'reason' => '', 'message' => ''];
}

/**
 * Xây dựng các khóa rate limit theo thứ tự cố định (tránh deadlock).
 *
 * @return array<string, array{window:int,limit:int,cooldown:int,reason:string,message:string}>
 */
function buildReservationRateScopes(string $ip, string $normalizedPhone): array
{
    $ipHex = normalizeReservationClientIp($ip);

    $scopes = [
        hash('sha256', 'res:ip:15m:' . $ipHex) => [
            'window'   => 900,
            'limit'    => 3,
            'cooldown' => RESERVATION_IP_COOLDOWN_SECONDS,
            'reason'   => 'ip_15m',
            'message'  => 'Bạn đã gửi nhiều yêu cầu đặt bàn liên tiếp. Vui lòng thử lại sau %d giây.',
        ],
        hash('sha256', 'res:ip:day:' . $ipHex) => [
            'window'   => 86400,
            'limit'    => 8,
            'cooldown' => 0,
            'reason'   => 'ip_day',
            'message'  => 'Địa chỉ mạng hiện tại đã đạt giới hạn đặt bàn trong 24 giờ. Vui lòng liên hệ trực tiếp nhà hàng để được hỗ trợ.',
        ],
    ];

    if ($normalizedPhone !== '') {
        $phoneHash = hash('sha256', $normalizedPhone);
        $scopes[hash('sha256', 'res:phone:day:' . $phoneHash)] = [
            'window'   => 86400,
            'limit'    => 3,
            'cooldown' => 0,
            'reason'   => 'phone_day',
            'message'  => 'Số điện thoại này đã đạt giới hạn đặt bàn trong 24 giờ. Vui lòng liên hệ trực tiếp nhà hàng nếu cần hỗ trợ thêm.',
        ];
    }

    ksort($scopes, SORT_STRING);
    return $scopes;
}

/**
 * Kiểm tra rate limit bên trong transaction hiện tại (khóa dòng FOR UPDATE).
 * Chỉ trừ lượt khi gọi consumeReservationRateLimitInTx() sau khi INSERT thành công.
 *
 * @return array{allowed:bool,retry_after:int,reason:string,message:string,rows:array,scopes:array,now:int}
 */
function checkReservationRateLimitInTx(
    PDO $pdo,
    string $ip,
    string $normalizedPhone,
    ?array $customScopes = null,
    ?int $nowOverride = null
): array {
    if (!$pdo->inTransaction()) {
        throw new LogicException('checkReservationRateLimitInTx phải chạy bên trong transaction.');
    }

    $scopes = $customScopes ?? buildReservationRateScopes($ip, $normalizedPhone);
    ksort($scopes, SORT_STRING);

    $ins = $pdo->prepare("
        INSERT INTO `reservation_rate_limits` (`scope_key`, `request_count`, `window_started_at`, `last_request_at`)
        VALUES (?, 0, NOW(), '1970-01-01 00:00:00')
        ON DUPLICATE KEY UPDATE `scope_key` = VALUES(`scope_key`)
    ");
    $sel = $pdo->prepare("
        SELECT `request_count`,
               UNIX_TIMESTAMP(`window_started_at`) AS `window_ts`,
               UNIX_TIMESTAMP(`last_request_at`) AS `last_ts`
        FROM `reservation_rate_limits`
        WHERE `scope_key` = ?
        FOR UPDATE
    ");

    $rows = [];
    foreach ($scopes as $key => $cfg) {
        $ins->execute([$key]);
        $sel->execute([$key]);
        $row = $sel->fetch(PDO::FETCH_ASSOC);
        $sel->closeCursor();
        if (!$row) {
            throw new RuntimeException('Không thể đọc bộ đếm giới hạn đặt bàn.');
        }
        $rows[$key] = $row;
    }

    $now = $nowOverride ?? (int) $pdo->query('SELECT UNIX_TIMESTAMP()')->fetchColumn();
    $retryAfter = 0;
    $blockReason = '';
    $blockMsg = '';

    foreach ($scopes as $key => $cfg) {
        $row = $rows[$key];
        $count = (int) $row['request_count'];
        $windowStart = (int) $row['window_ts'];
        $lastTs = (int) $row['last_ts'];

        if ($cfg['cooldown'] > 0 && $lastTs > 0) {
            $wait = $cfg['cooldown'] - ($now - $lastTs);
            if ($wait > $retryAfter) {
                $retryAfter = $wait;
                $blockReason = 'cooldown';
                $blockMsg = sprintf('Bạn thao tác quá nhanh. Vui lòng chờ %d giây trước khi đặt bàn tiếp.', $wait);
            }
        }

        $windowElapsed = $now - $windowStart;
        if ($windowElapsed < $cfg['window'] && $count >= $cfg['limit']) {
            $wait = max(1, $cfg['window'] - $windowElapsed);
            if ($wait > $retryAfter) {
                $retryAfter = $wait;
                $blockReason = $cfg['reason'];
                $blockMsg = strpos($cfg['message'], '%d') !== false
                    ? sprintf($cfg['message'], $wait)
                    : $cfg['message'];
            }
        }
    }

    return [
        'allowed'     => $retryAfter === 0,
        'retry_after' => $retryAfter,
        'reason'      => $blockReason,
        'message'     => $blockMsg,
        'rows'        => $rows,
        'scopes'      => $scopes,
        'now'         => $now,
    ];
}

/**
 * Ghi nhận 1 lượt đặt bàn thành công vào reservation_rate_limits (bên trong transaction).
 */
function consumeReservationRateLimitInTx(PDO $pdo, array $state): void
{
    $now = (int) $state['now'];
    $rows = $state['rows'];
    $scopes = $state['scopes'];

    $upd = $pdo->prepare("
        UPDATE `reservation_rate_limits`
        SET `request_count` = ?,
            `window_started_at` = FROM_UNIXTIME(?),
            `last_request_at` = FROM_UNIXTIME(?),
            `updated_at` = NOW()
        WHERE `scope_key` = ?
    ");

    foreach ($scopes as $key => $cfg) {
        $row = $rows[$key];
        $count = (int) $row['request_count'];
        $windowStart = (int) $row['window_ts'];

        if ($now - $windowStart >= $cfg['window']) {
            $count = 0;
            $windowStart = $now;
        }
        $count++;
        $upd->execute([$count, $windowStart, $now, $key]);
    }
}

/**
 * Dọn ngẫu nhiên (1%) các bản ghi bộ đếm cũ hơn 7 ngày để bảng luôn nhẹ.
 */
function pruneReservationRateLimits(PDO $pdo): void
{
    if (mt_rand(1, 100) !== 1) {
        return;
    }
    try {
        $pdo->exec("DELETE FROM `reservation_rate_limits` WHERE `updated_at` < DATE_SUB(NOW(), INTERVAL 7 DAY)");
    } catch (Throwable $e) {
        // Bỏ qua lỗi dọn dẹp phụ
    }
}

/**
 * Đếm số đơn đang chờ duyệt (pending) của cùng một SĐT đã chuẩn hóa.
 */
function countActivePendingByPhone(PDO $pdo, string $normalizedPhone, string $rawPhone = ''): int
{
    $candidates = reservationPhoneCandidates($normalizedPhone, $rawPhone);
    if ($candidates === []) {
        return 0;
    }
    $placeholders = implode(', ', array_fill(0, count($candidates), '?'));
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM `public_reservations`
        WHERE `phone` IN ($placeholders)
          AND `status` = 'pending'
    ");
    $stmt->execute($candidates);
    return (int) $stmt->fetchColumn();
}

/**
 * Kiểm tra cùng SĐT đã có đơn đặt bàn trùng trong khoảng thời gian (120 phút) hay chưa.
 */
function hasOverlappingPhoneReservation(
    PDO $pdo,
    string $normalizedPhone,
    string $requestedStartSql,
    string $requestedEndSql,
    string $rawPhone = ''
): bool {
    $candidates = reservationPhoneCandidates($normalizedPhone, $rawPhone);
    if ($candidates === []) {
        return false;
    }
    $placeholders = implode(', ', array_fill(0, count($candidates), '?'));
    $params = array_merge($candidates, [$requestedEndSql, $requestedStartSql]);

    $stmt = $pdo->prepare("
        SELECT `id`
        FROM `public_reservations`
        WHERE `phone` IN ($placeholders)
          AND `status` IN ('pending', 'confirmed', 'seated')
          AND TIMESTAMP(`reservation_date`, `reservation_time`) < ?
          AND DATE_ADD(
              TIMESTAMP(`reservation_date`, `reservation_time`),
              INTERVAL `duration_minutes` MINUTE
          ) > ?
        LIMIT 1
    ");
    $stmt->execute($params);
    return $stmt->fetchColumn() !== false;
}
