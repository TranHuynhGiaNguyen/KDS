<?php
declare(strict_types=1);

/**
 * SmartDine - Cơ chế chống spam & giới hạn lượt gọi cho Chatbot AI (Gemini).
 * Lưu trữ nguyên tử trên MySQL (đồng bộ qua nhiều worker trên shared hosting).
 *
 * Ngưỡng bảo vệ (tối ưu cho Wi-Fi dùng chung của nhà hàng + Free Tier Flash-Lite):
 * - Cooldown mỗi phiên: 1 câu hỏi / 5 giây
 * - Phiên khách: tối đa 10 câu / phút và 30 câu / giờ
 * - IP (nhiều bàn dùng chung Wi-Fi): tối đa 12 câu / phút và 120 câu / giờ
 * - Toàn hệ thống (tổng 3 model luân phiên): tối đa 30 câu / phút và 1.200 câu / 24 giờ
 */

if (!defined('AI_CHAT_MAX_MESSAGE_CHARS')) {
    define('AI_CHAT_MAX_MESSAGE_CHARS', 300);
}
if (!defined('AI_CHAT_COOLDOWN_SECONDS')) {
    define('AI_CHAT_COOLDOWN_SECONDS', 5);
}
if (!defined('AI_CHAT_MAX_OUTPUT_TOKENS')) {
    define('AI_CHAT_MAX_OUTPUT_TOKENS', 350);
}

function ensureAiChatRateLimitSchema(PDO $pdo): void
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
        CREATE TABLE IF NOT EXISTS `ai_chat_rate_limits` (
            `scope_key`         CHAR(64) NOT NULL PRIMARY KEY,
            `request_count`     INT UNSIGNED NOT NULL DEFAULT 0,
            `window_started_at` DATETIME NOT NULL,
            `last_request_at`   DATETIME NOT NULL,
            `updated_at`        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX `idx_ai_rl_updated` (`updated_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $ready[$cacheKey] = true;
}

function normalizeAiClientIp(string $ip): string
{
    $trimmed = trim($ip);
    $packed  = @inet_pton($trimmed);
    if ($packed === false) {
        return 'unknown';
    }
    // Chuẩn hóa địa chỉ IPv4-mapped IPv6 về IPv4
    if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\x00", 10) . "\xff\xff") {
        $packed = substr($packed, 12);
    }
    return bin2hex($packed);
}

/**
 * Xây dựng danh sách khóa giới hạn theo thứ tự cố định (tránh deadlock).
 *
 * @return array<string, array{window:int,limit:int,cooldown:int,reason:string,message:string}>
 */
function buildAiChatRateScopes(string $sessionId, string $ip): array
{
    $ipHex  = normalizeAiClientIp($ip);
    $sessId = trim($sessionId);

    $scopes = [
        hash('sha256', 'ai:ip:min:' . $ipHex) => [
            'window'   => 60,
            'limit'    => 12,
            'cooldown' => 0,
            'reason'   => 'ip_minute',
            'message'  => 'Mạng Wi-Fi này đang gửi quá nhiều câu hỏi cho AI. Vui lòng thử lại sau %d giây.',
        ],
        hash('sha256', 'ai:ip:hour:' . $ipHex) => [
            'window'   => 3600,
            'limit'    => 120,
            'cooldown' => 0,
            'reason'   => 'ip_hour',
            'message'  => 'Mạng hiện tại đã đạt giới hạn hỏi AI trong giờ này. Vui lòng thử lại sau.',
        ],
        hash('sha256', 'ai:global:min') => [
            'window'   => 60,
            'limit'    => 30,
            'cooldown' => 0,
            'reason'   => 'global_minute',
            'message'  => 'Trợ lý AI đang đông khách hỏi cùng lúc. Vui lòng chờ %d giây rồi thử lại.',
        ],
        hash('sha256', 'ai:global:day') => [
            'window'   => 86400,
            'limit'    => 1200,
            'cooldown' => 0,
            'reason'   => 'global_day',
            'message'  => 'Trợ lý AI đã tạm đạt hạn mức phục vụ trong ngày. Quý khách vui lòng xem thực đơn hoặc gọi nhân viên hỗ trợ.',
        ],
    ];

    if ($sessId !== '') {
        $scopes[hash('sha256', 'ai:sess:min:' . $sessId)] = [
            'window'   => 60,
            'limit'    => 10,
            'cooldown' => AI_CHAT_COOLDOWN_SECONDS,
            'reason'   => 'session_minute',
            'message'  => 'Bạn thao tác hơi nhanh. Vui lòng chờ %d giây trước khi gửi câu tiếp theo.',
        ];
        $scopes[hash('sha256', 'ai:sess:hour:' . $sessId)] = [
            'window'   => 3600,
            'limit'    => 30,
            'cooldown' => 0,
            'reason'   => 'session_hour',
            'message'  => 'Bạn đã hỏi khá nhiều câu trong giờ này. Vui lòng thử lại sau ít phút hoặc gọi nhân viên hỗ trợ.',
        ];
    }

    ksort($scopes, SORT_STRING);
    return $scopes;
}

/**
 * Kiểm tra và tiêu thụ 1 lượt gọi AI một cách nguyên tử.
 *
 * @return array{allowed:bool,retry_after:int,reason:string,message:string}
 */
function consumeAiChatRateLimit(PDO $pdo, string $sessionId, string $ip, ?array $customScopes = null): array
{
    if ($pdo->inTransaction()) {
        throw new LogicException('AI rate limit requires its own transaction.');
    }

    ensureAiChatRateLimitSchema($pdo);
    $scopes = $customScopes ?? buildAiChatRateScopes($sessionId, $ip);
    ksort($scopes, SORT_STRING);

    $ownTx = !$pdo->inTransaction();
    try {
        if ($ownTx) {
            $pdo->beginTransaction();
        }

        $ins = $pdo->prepare("
            INSERT INTO `ai_chat_rate_limits` (`scope_key`, `request_count`, `window_started_at`, `last_request_at`)
            VALUES (?, 0, NOW(), '1970-01-01 00:00:00')
            ON DUPLICATE KEY UPDATE `scope_key` = VALUES(`scope_key`)
        ");

        $sel = $pdo->prepare("
            SELECT `request_count`,
                   UNIX_TIMESTAMP(`window_started_at`) AS `window_ts`,
                   UNIX_TIMESTAMP(`last_request_at`) AS `last_ts`
            FROM `ai_chat_rate_limits`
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
                throw new RuntimeException('AI rate limit row unavailable.');
            }
            $rows[$key] = $row;
        }

        $now        = (int) $pdo->query('SELECT UNIX_TIMESTAMP()')->fetchColumn();
        $retryAfter = 0;
        $blockReason = '';
        $blockMsg    = '';

        foreach ($scopes as $key => $cfg) {
            $row         = $rows[$key];
            $count       = (int) $row['request_count'];
            $windowStart = (int) $row['window_ts'];
            $lastTs      = (int) $row['last_ts'];

            if ($cfg['cooldown'] > 0 && $lastTs > 0) {
                $wait = $cfg['cooldown'] - ($now - $lastTs);
                if ($wait > $retryAfter) {
                    $retryAfter  = $wait;
                    $blockReason = 'cooldown';
                    $blockMsg    = sprintf($cfg['message'], $wait);
                }
            }

            $windowElapsed = $now - $windowStart;
            if ($windowElapsed < $cfg['window'] && $count >= $cfg['limit']) {
                $wait = max(1, $cfg['window'] - $windowElapsed);
                if ($wait > $retryAfter) {
                    $retryAfter  = $wait;
                    $blockReason = $cfg['reason'];
                    $blockMsg    = strpos($cfg['message'], '%d') !== false
                        ? sprintf($cfg['message'], $wait)
                        : $cfg['message'];
                }
            }
        }

        if ($retryAfter > 0) {
            if ($ownTx) {
                $pdo->commit();
            }
            return [
                'allowed'     => false,
                'retry_after' => $retryAfter,
                'reason'      => $blockReason,
                'message'     => $blockMsg,
            ];
        }

        $upd = $pdo->prepare("
            UPDATE `ai_chat_rate_limits`
            SET `request_count` = ?,
                `window_started_at` = FROM_UNIXTIME(?),
                `last_request_at` = FROM_UNIXTIME(?),
                `updated_at` = NOW()
            WHERE `scope_key` = ?
        ");

        foreach ($scopes as $key => $cfg) {
            $row         = $rows[$key];
            $count       = (int) $row['request_count'];
            $windowStart = (int) $row['window_ts'];

            if ($now - $windowStart >= $cfg['window']) {
                $count       = 0;
                $windowStart = $now;
            }
            $count++;
            $upd->execute([$count, $windowStart, $now, $key]);
        }

        if ($ownTx) {
            $pdo->commit();
        }

        return [
            'allowed'     => true,
            'retry_after' => 0,
            'reason'      => '',
            'message'     => '',
        ];
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Dọn các bản ghi hết hạn quá 2 ngày (gọi xác suất ngoài transaction).
 */
function cleanupAiChatRateLimits(PDO $pdo): int
{
    if ($pdo->inTransaction()) {
        return 0;
    }
    return (int) $pdo->exec("
        DELETE FROM `ai_chat_rate_limits`
        WHERE `updated_at` < NOW() - INTERVAL 2 DAY
        LIMIT 500
    ");
}

function ensureAiModelCooldownsSchema(PDO $pdo): void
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
        CREATE TABLE IF NOT EXISTS `ai_model_cooldowns` (
            `model_name`     VARCHAR(80) NOT NULL PRIMARY KEY,
            `cooldown_until` DATETIME NOT NULL,
            `last_http_code` SMALLINT NOT NULL DEFAULT 0,
            `reason`         VARCHAR(255) NOT NULL DEFAULT '',
            `updated_at`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $ready[$cacheKey] = true;
}

/**
 * Lấy danh sách các model đang tạm nghỉ kèm số giây còn lại.
 *
 * @return array<string, int>
 */
function getAiModelCooldownMap(PDO $pdo): array
{
    ensureAiModelCooldownsSchema($pdo);
    $stmt = $pdo->query("
        SELECT `model_name`, GREATEST(1, TIMESTAMPDIFF(SECOND, NOW(), `cooldown_until`)) AS `remaining`
        FROM `ai_model_cooldowns`
        WHERE `cooldown_until` > NOW()
    ");
    $map = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $name = trim((string) ($row['model_name'] ?? ''));
        if ($name !== '') {
            $map[$name] = (int) ($row['remaining'] ?? 1);
        }
    }
    return $map;
}

/**
 * Đánh dấu tạm bỏ qua 1 model khi gặp 429/503/500/404/timeout.
 */
function markAiModelCooldown(PDO $pdo, string $modelName, int $seconds, int $httpCode, string $reason = ''): void
{
    $model = mb_substr(trim($modelName), 0, 80, 'UTF-8');
    if ($model === '') {
        return;
    }
    ensureAiModelCooldownsSchema($pdo);
    $sec = max(15, min(600, $seconds));
    $cleanReason = mb_substr(trim($reason), 0, 255, 'UTF-8');
    $stmt = $pdo->prepare("
        INSERT INTO `ai_model_cooldowns` (`model_name`, `cooldown_until`, `last_http_code`, `reason`)
        VALUES (:model, DATE_ADD(NOW(), INTERVAL {$sec} SECOND), :code, :reason)
        ON DUPLICATE KEY UPDATE
            `cooldown_until` = DATE_ADD(NOW(), INTERVAL {$sec} SECOND),
            `last_http_code` = VALUES(`last_http_code`),
            `reason` = VALUES(`reason`)
    ");
    $stmt->execute([
        ':model'  => $model,
        ':code'   => $httpCode,
        ':reason' => $cleanReason,
    ]);
}
