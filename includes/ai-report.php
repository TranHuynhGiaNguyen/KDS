<?php
declare(strict_types=1);

/**
 * SmartDine - Trợ lý AI Phân tích nhanh (4 điểm cốt lõi theo kỳ đang lọc).
 * Chỉ gửi 4 nhóm số liệu tổng hợp (KHÔNG gửi thông tin cá nhân):
 *   1. Doanh thu & số bill so sánh với ngày/kỳ liền trước
 *   2. Khung giờ đông nhất (hoặc ngày đông nhất khi lọc tháng / khoảng ngày)
 *   3. Top món bán chạy nhất
 *   4. Cảnh báo hàng sắp hết / hết hàng trong kho
 * Tái sử dụng cụm 3 model Gemini luân phiên + bảng ai_model_cooldowns + cache MySQL (xem lại 0 token).
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/revenue.php';
require_once __DIR__ . '/ai-rate-limit.php';

if (!defined('AI_REPORT_MAX_OUTPUT_TOKENS')) {
    define('AI_REPORT_MAX_OUTPUT_TOKENS', 450);
}

function ensureAiReportCacheSchema(PDO $pdo): void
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
    $key = spl_object_id($pdo) . ':' . $dbName;
    if (isset($ready[$key])) {
        return;
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `ai_report_cache` (
            `cache_key`     CHAR(64) NOT NULL PRIMARY KEY,
            `response_json` TEXT NOT NULL,
            `model_used`    VARCHAR(80) NOT NULL DEFAULT '',
            `generated_at`  DATETIME NOT NULL,
            `expires_at`    DATETIME NOT NULL,
            INDEX `idx_airc_expires` (`expires_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $ready[$key] = true;
}

/**
 * Tổng hợp đúng 4 nhóm số liệu cốt lõi (siêu gọn, không dữ liệu cá nhân).
 */
function buildCompactAdminReportSummary(PDO $pdo, string $mode, array $filters): array
{
    $mode  = in_array($mode, ['day', 'month', 'range', 'kitchen', 'reconcile'], true) ? $mode : 'day';
    $today = date('Y-m-d');

    $date      = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($filters['date'] ?? '')) ? (string) $filters['date'] : $today;
    $month     = preg_match('/^\d{4}-\d{2}$/', (string) ($filters['month'] ?? '')) ? (string) $filters['month'] : date('Y-m');
    $startDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($filters['start_date'] ?? '')) ? (string) $filters['start_date'] : date('Y-m-d', strtotime('-6 days'));
    $endDate   = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($filters['end_date'] ?? '')) ? (string) $filters['end_date'] : $today;
    if ($startDate > $endDate) {
        [$startDate, $endDate] = [$endDate, $startDate];
    }

    $isDailyView     = ($mode === 'day' || $mode === 'reconcile');
    $periodLabel     = $date;
    $compareLabel    = 'ngày liền trước';
    $isCurrentPeriod = false;

    if ($mode === 'month') {
        $revenue         = getRevenueByMonth($pdo, $month);
        $periodLabel     = 'Tháng ' . ($revenue['month_display'] ?? $month);
        $compareLabel    = 'tháng trước';
        $isCurrentPeriod = ($month === date('Y-m'));
    } elseif ($mode === 'range' || $mode === 'kitchen') {
        $revenue         = getRevenueByRange($pdo, $startDate, $endDate);
        $periodLabel     = (string) ($revenue['date_display'] ?? ($startDate . ' - ' . $endDate));
        $compareLabel    = 'kỳ liền trước (' . ($revenue['comparison']['prev_date'] ?? '') . ')';
        $isCurrentPeriod = ($endDate >= $today);
    } else {
        $revenue         = getRevenueByDate($pdo, $date);
        $periodLabel     = 'Ngày ' . ($revenue['date_display'] ?? $date);
        $prevDateRaw     = (string) ($revenue['comparison']['prev_date'] ?? date('Y-m-d', strtotime($date . ' -1 day')));
        $compareLabel    = ($date === $today) ? 'hôm qua (' . date('d/m', strtotime($prevDateRaw)) . ')' : ('ngày ' . date('d/m', strtotime($prevDateRaw)));
        $isCurrentPeriod = ($date >= $today);
    }

    // 1. Doanh thu so với ngày/kỳ liền trước
    $revenueSummary = [
        'total_vnd'      => (int) ($revenue['total_revenue'] ?? 0),
        'invoices'       => (int) ($revenue['total_invoices'] ?? 0),
        'prev_label'     => $compareLabel,
        'prev_total_vnd' => (int) ($revenue['comparison']['prev_revenue'] ?? 0),
        'prev_invoices'  => (int) ($revenue['comparison']['prev_invoices'] ?? 0),
        'diff_vnd'       => (int) ($revenue['comparison']['diff_amount'] ?? 0),
        'diff_percent'   => (float) ($revenue['comparison']['diff_percent'] ?? 0),
    ];

    // 2. Khung giờ đông nhất (chế độ ngày) hoặc ngày đông nhất (tháng / khoảng ngày)
    $peakTime = null;
    if ($isDailyView && !empty($revenue['hourly_data']) && is_array($revenue['hourly_data'])) {
        foreach ($revenue['hourly_data'] as $h) {
            $rev = (int) ($h['revenue'] ?? 0);
            $inv = (int) ($h['invoices'] ?? 0);
            if (($rev > 0 || $inv > 0) && ($peakTime === null || $inv > $peakTime['invoices'] || ($inv === $peakTime['invoices'] && $rev > $peakTime['revenue_vnd']))) {
                $peakTime = [
                    'type'        => 'hour',
                    'label'       => (string) ($h['label'] ?? ''),
                    'revenue_vnd' => $rev,
                    'invoices'    => $inv,
                ];
            }
        }
    } elseif (!empty($revenue['daily_data']) && is_array($revenue['daily_data'])) {
        foreach ($revenue['daily_data'] as $d) {
            $rev = (int) ($d['revenue'] ?? 0);
            $inv = (int) ($d['invoices'] ?? 0);
            if (($rev > 0 || $inv > 0) && ($peakTime === null || $rev > $peakTime['revenue_vnd'])) {
                $peakTime = [
                    'type'        => 'day',
                    'label'       => (string) ($d['label'] ?? ($d['date'] ?? '')),
                    'revenue_vnd' => $rev,
                    'invoices'    => $inv,
                ];
            }
        }
    }

    // 3. Top 5 món bán chạy nhất
    $topDishes = [];
    foreach (array_slice((array) ($revenue['top_dishes'] ?? []), 0, 5) as $d) {
        $name = (string) ($d['name'] ?? ($d['item_name'] ?? ''));
        if ($name === '') {
            continue;
        }
        $topDishes[] = [
            'name'        => $name,
            'qty'         => (int) ($d['qty'] ?? ($d['total_qty'] ?? 0)),
            'revenue_vnd' => (int) ($d['total_amount'] ?? ($d['revenue'] ?? ($d['total_revenue'] ?? 0))),
        ];
    }

    // 4. Cảnh báo hàng sắp hết / hết hàng trong kho (ngưỡng <= 15)
    $lowStock = [
        'available'     => false,
        'out_of_stock'  => 0,
        'items'         => [],
    ];
    try {
        if ($pdo->query("SHOW TABLES LIKE 'products'")->fetchColumn() !== false) {
            $outCount = (int) $pdo->query("SELECT COUNT(*) FROM `products` WHERE `quantity` <= 0")->fetchColumn();
            $rows = $pdo->query("
                SELECT `name`, `sku`, `quantity`
                FROM `products`
                WHERE `quantity` <= 15
                ORDER BY `quantity` ASC, `id` ASC
                LIMIT 8
            ")->fetchAll(PDO::FETCH_ASSOC);

            $items = [];
            foreach ($rows as $r) {
                $items[] = [
                    'name' => (string) ($r['name'] ?? ''),
                    'sku'  => (string) ($r['sku'] ?? ''),
                    'qty'  => (int) ($r['quantity'] ?? 0),
                ];
            }
            $lowStock = [
                'available'    => true,
                'out_of_stock' => $outCount,
                'items'        => $items,
            ];
        }
    } catch (Throwable $e) {
        error_log('ai-report low stock summary: ' . $e->getMessage());
    }

    return [
        'mode'              => $mode,
        'period'            => $periodLabel,
        'peak_kind'         => $isDailyView ? 'hour' : 'day',
        'is_current_period' => $isCurrentPeriod,
        'revenue'           => $revenueSummary,
        'peak_time'         => $peakTime,
        'top_dishes'        => $topDishes,
        'low_stock'         => $lowStock,
    ];
}

/**
 * Gọi cụm 3 model Gemini luân phiên phân tích đúng 4 mục cốt lõi + kết luận & cache MySQL.
 */
function runAdminAiReportAnalysis(
    PDO $pdo,
    array $summary,
    bool $forceRefresh = false
): array {
    $aiConfig     = is_file(__DIR__ . '/../config/ai.php') ? require __DIR__ . '/../config/ai.php' : [];
    $geminiConfig = is_array($aiConfig['gemini'] ?? null) ? $aiConfig['gemini'] : [];
    $geminiKey    = trim((string) ($geminiConfig['api_key'] ?? ''));
    if ($geminiKey === '' || $geminiKey === 'YOUR_GEMINI_API_KEY_HERE') {
        return ['ok' => false, 'http_code' => 503, 'message' => 'Chưa cấu hình Gemini API Key hợp lệ.'];
    }

    $summaryJson = json_encode($summary, JSON_UNESCAPED_UNICODE);
    ensureAiReportCacheSchema($pdo);
    $cacheKey = hash('sha256', 'v2:' . $summaryJson);

    if (!$forceRefresh) {
        $cStmt = $pdo->prepare("
            SELECT `response_json`, `model_used`, `generated_at`
            FROM `ai_report_cache`
            WHERE `cache_key` = :k AND `expires_at` > NOW()
            LIMIT 1
        ");
        $cStmt->execute([':k' => $cacheKey]);
        $cached = $cStmt->fetch(PDO::FETCH_ASSOC);
        if ($cached) {
            $decoded = json_decode((string) $cached['response_json'], true);
            if (is_array($decoded) && !empty($decoded['summary'])) {
                return [
                    'ok'           => true,
                    'cached'       => true,
                    'source'       => 'gemini (' . $cached['model_used'] . ')',
                    'generated_at' => (string) $cached['generated_at'],
                    'analysis'     => $decoded,
                ];
            }
        }
    }

    $geminiModelsRaw = is_array($geminiConfig['models'] ?? null)
        ? $geminiConfig['models']
        : [(string) ($geminiConfig['model'] ?? 'gemini-3.5-flash-lite')];
    $geminiModels = [];
    foreach ($geminiModelsRaw as $mName) {
        $cm = trim((string) $mName);
        if ($cm !== '' && !in_array($cm, $geminiModels, true)) {
            $geminiModels[] = $cm;
        }
    }
    $modelOptions    = is_array($geminiConfig['model_options'] ?? null) ? $geminiConfig['model_options'] : [];
    $timeoutPerModel = max(5, min(20, (int) ($geminiConfig['timeout_per_model'] ?? 9)));
    $endpoint        = rtrim((string) ($geminiConfig['endpoint'] ?? 'https://generativelanguage.googleapis.com/v1beta/models'), '/');
    $temperature     = (float) ($geminiConfig['temperature'] ?? 0.3);

    $prompt = "Bạn là Trợ lý phân tích ngắn gọn cho quản lý nhà hàng SmartDine.\n"
        . "Dữ liệu THỰC TẾ (JSON):\n"
        . $summaryJson . "\n\n"
        . "QUY TẮC BẮT BUỘC:\n"
        . "1. CHỈ dùng đúng con số và tên trong JSON trên, tuyệt đối KHÔNG tự bịa.\n"
        . "2. Mỗi mục viết 1-2 câu tiếng Việt cực ngắn gọn, dễ đọc lướt ngay cho chủ quán.\n"
        . "3. Nếu mục nào chưa có dữ liệu (vd: peak_time=null, top_dishes=[], low_stock.items=[]), ghi rõ chưa có dữ liệu/chưa có mặt hàng sắp hết.\n"
        . "4. Trả về ĐÚNG 1 JSON object hợp lệ (không kèm markdown):\n"
        . '{"revenue_insight":"Doanh thu kỳ này vs kỳ trước (số tiền, % tăng/giảm, số bill)","peak_time_insight":"Khung giờ hoặc ngày đông nhất (kèm số bill/doanh thu)","top_dish_insight":"Món bán chạy nhất và 1-2 món kế tiếp nếu có","low_stock_insight":"Cảnh báo các mặt hàng sắp hết/hết hàng trong kho","summary":"1 câu kết luận ngắn nhất về tình hình chung","actions":["tối đa 2 việc nên làm ngay"]}';

    $caCandidates = array_filter([
        (string) ini_get('curl.cainfo'),
        (string) ini_get('openssl.cafile'),
        '/etc/ssl/certs/ca-certificates.crt',
        '/etc/pki/tls/certs/ca-bundle.crt',
    ]);
    $caFile = '';
    foreach ($caCandidates as $cand) {
        if ($cand !== '' && is_file($cand) && is_readable($cand)) {
            $caFile = $cand;
            break;
        }
    }
    $verifySsl = ($caFile !== '');

    $cooldownMap = [];
    try {
        $cooldownMap = getAiModelCooldownMap($pdo);
    } catch (Throwable $e) {
        error_log('ai-report cooldown map: ' . $e->getMessage());
    }

    $modelsToTry = [];
    $minCooldown = 0;
    foreach ($geminiModels as $mName) {
        if (isset($cooldownMap[$mName])) {
            $rem = (int) $cooldownMap[$mName];
            $minCooldown = ($minCooldown === 0) ? $rem : min($minCooldown, $rem);
            continue;
        }
        $modelsToTry[] = $mName;
    }

    if ($modelsToTry === []) {
        $retry = max(15, min(300, $minCooldown ?: 30));
        return [
            'ok'          => false,
            'http_code'   => 429,
            'retry_after' => $retry,
            'message'     => 'Tất cả model AI đang tạm chạm giới hạn lượt gọi. Vui lòng thử lại sau khoảng ' . $retry . ' giây.',
        ];
    }

    $parsed    = null;
    $usedModel = '';
    $lastHttp  = 0;
    $saw429    = false;

    foreach ($modelsToTry as $model) {
        $genCfg = [
            'temperature'      => $temperature,
            'maxOutputTokens'  => AI_REPORT_MAX_OUTPUT_TOKENS,
            'responseMimeType' => 'application/json',
        ];
        if (isset($modelOptions[$model]) && is_array($modelOptions[$model])) {
            $genCfg = array_merge($genCfg, $modelOptions[$model]);
        }

        $url = $endpoint . '/' . rawurlencode($model) . ':generateContent?key=' . urlencode($geminiKey);
        $ch  = curl_init($url);
        $opts = [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode([
                'contents'         => [['role' => 'user', 'parts' => [['text' => $prompt]]]],
                'generationConfig' => $genCfg,
            ], JSON_UNESCAPED_UNICODE),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeoutPerModel,
            CURLOPT_SSL_VERIFYPEER => $verifySsl,
            CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        ];
        if ($caFile !== '') {
            $opts[CURLOPT_CAINFO] = $caFile;
        }
        curl_setopt_array($ch, $opts);
        $resp     = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);
        curl_close($ch);

        $lastHttp = $httpCode;

        if ($curlErr !== '' || $resp === false || $httpCode !== 200) {
            $apiErr = '';
            $cd     = 30;
            if (is_string($resp) && $resp !== '') {
                $ej     = json_decode($resp, true);
                $apiErr = (string) ($ej['error']['message'] ?? '');
                if ($httpCode === 429) {
                    $saw429 = true;
                    $cd     = stripos($apiErr, 'PerDay') !== false ? 300 : 60;
                } elseif ($httpCode === 404) {
                    $cd = 600;
                }
            }
            $lastErr = $apiErr !== '' ? $apiErr : $curlErr;
            error_log(sprintf('ai-report model=%s HTTP=%d err=%s', $model, $httpCode, $lastErr));
            if (in_array($httpCode, [400, 401, 403], true)) {
                break;
            }
            try {
                markAiModelCooldown($pdo, $model, $cd, $httpCode, $lastErr);
            } catch (Throwable $e) {
            }
            continue;
        }

        $rj    = json_decode($resp, true);
        $txt   = trim((string) ($rj['candidates'][0]['content']['parts'][0]['text'] ?? ''));
        $clean = preg_replace('/^```(?:json)?\s*|\s*```$/iu', '', $txt);
        $cand  = json_decode((string) $clean, true);
        if (is_array($cand) && trim((string) ($cand['summary'] ?? '')) !== '') {
            $parsed = [
                'revenue_insight'   => trim((string) ($cand['revenue_insight'] ?? '')),
                'peak_time_insight' => trim((string) ($cand['peak_time_insight'] ?? '')),
                'top_dish_insight'  => trim((string) ($cand['top_dish_insight'] ?? '')),
                'low_stock_insight' => trim((string) ($cand['low_stock_insight'] ?? '')),
                'summary'           => trim((string) $cand['summary']),
                'actions'           => array_values(array_slice(array_filter(array_map('strval', (array) ($cand['actions'] ?? [])), static fn($s) => trim($s) !== ''), 0, 2)),
            ];
            $usedModel = $model;
            break;
        }
    }

    if ($parsed === null) {
        if ($saw429 || $lastHttp === 429) {
            return [
                'ok'          => false,
                'http_code'   => 429,
                'retry_after' => 30,
                'message'     => 'Tất cả model AI đang tạm chạm giới hạn lượt gọi. Vui lòng thử lại sau ít phút.',
            ];
        }
        return [
            'ok'        => false,
            'http_code' => 502,
            'message'   => 'Không phân tích được bằng AI lúc này (HTTP ' . $lastHttp . '). Vui lòng thử lại sau.',
        ];
    }

    $generatedAt = date('Y-m-d H:i:s');
    try {
        $ttlSec = !empty($summary['is_current_period']) ? 1800 : 86400;
        $pdo->prepare("
            INSERT INTO `ai_report_cache` (`cache_key`, `response_json`, `model_used`, `generated_at`, `expires_at`)
            VALUES (:k, :json, :model, NOW(), DATE_ADD(NOW(), INTERVAL {$ttlSec} SECOND))
            ON DUPLICATE KEY UPDATE
                `response_json` = VALUES(`response_json`),
                `model_used` = VALUES(`model_used`),
                `generated_at` = NOW(),
                `expires_at` = DATE_ADD(NOW(), INTERVAL {$ttlSec} SECOND)
        ")->execute([
            ':k'     => $cacheKey,
            ':json'  => json_encode($parsed, JSON_UNESCAPED_UNICODE),
            ':model' => $usedModel,
        ]);
    } catch (Throwable $e) {
        error_log('ai-report cache save: ' . $e->getMessage());
    }

    return [
        'ok'           => true,
        'cached'       => false,
        'source'       => 'gemini (' . $usedModel . ')',
        'generated_at' => $generatedAt,
        'analysis'     => $parsed,
    ];
}
