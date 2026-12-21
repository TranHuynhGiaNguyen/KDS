<?php
declare(strict_types=1);

/**
 * SmartDine - Trợ lý AI Phân tích Doanh thu & Kho (chỉ dành cho Admin / Quản trị).
 * - PHP/SQL tổng hợp trước thành JSON gọn (~700–1.200 input tokens/lần), KHÔNG gửi dữ liệu thô / thông tin cá nhân.
 * - Tái sử dụng cụm 3 model Gemini luân phiên + bảng ai_model_cooldowns từ config/ai.php & includes/ai-rate-limit.php.
 * - Tự cache kết quả phân tích tổng quan trong MySQL (ai_report_cache) theo bộ lọc + hash số liệu -> xem lại tốn 0 token.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/revenue.php';
require_once __DIR__ . '/kitchen-metrics.php';
require_once __DIR__ . '/shift-reconciliation.php';
require_once __DIR__ . '/ai-rate-limit.php';

if (!defined('AI_REPORT_MAX_QUESTION_CHARS')) {
    define('AI_REPORT_MAX_QUESTION_CHARS', 250);
}
if (!defined('AI_REPORT_MAX_OUTPUT_TOKENS')) {
    define('AI_REPORT_MAX_OUTPUT_TOKENS', 550);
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
            `cache_key`    CHAR(64) NOT NULL PRIMARY KEY,
            `response_json` TEXT NOT NULL,
            `model_used`   VARCHAR(80) NOT NULL DEFAULT '',
            `generated_at` DATETIME NOT NULL,
            `expires_at`   DATETIME NOT NULL,
            INDEX `idx_airc_expires` (`expires_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $ready[$key] = true;
}

/**
 * Tổng hợp số liệu gọn cho AI (TUYỆT ĐỐI không kèm tên/SĐT/email/MST khách hàng hay nhận xét thô).
 */
function buildCompactAdminReportSummary(PDO $pdo, string $mode, array $filters): array
{
    $mode = in_array($mode, ['day', 'month', 'range', 'kitchen', 'reconcile'], true) ? $mode : 'day';
    $today = date('Y-m-d');

    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($filters['date'] ?? '')) ? (string) $filters['date'] : $today;
    $month = preg_match('/^\d{4}-\d{2}$/', (string) ($filters['month'] ?? '')) ? (string) $filters['month'] : date('Y-m');
    $startDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($filters['start_date'] ?? '')) ? (string) $filters['start_date'] : date('Y-m-d', strtotime('-6 days'));
    $endDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($filters['end_date'] ?? '')) ? (string) $filters['end_date'] : $today;
    if ($startDate > $endDate) {
        [$startDate, $endDate] = [$endDate, $startDate];
    }

    $periodLabel = $date;
    $isCurrentPeriod = false;
    $revenue = null;
    $rangeStart = $date;
    $rangeEnd = $date;

    if ($mode === 'month') {
        $revenue = getRevenueByMonth($pdo, $month);
        $periodLabel = 'Tháng ' . ($revenue['month_display'] ?? $month);
        $rangeStart = $month . '-01';
        $rangeEnd = date('Y-m-t', strtotime($rangeStart));
        $isCurrentPeriod = ($month === date('Y-m'));
    } elseif ($mode === 'range' || $mode === 'kitchen') {
        $revenue = getRevenueByRange($pdo, $startDate, $endDate);
        $periodLabel = (string) ($revenue['date_display'] ?? ($startDate . ' - ' . $endDate));
        $rangeStart = $startDate;
        $rangeEnd = $endDate;
        $isCurrentPeriod = ($endDate >= $today);
    } else {
        $revenue = getRevenueByDate($pdo, $date);
        $periodLabel = 'Ngày ' . ($revenue['date_display'] ?? $date);
        $rangeStart = $date;
        $rangeEnd = $date;
        $isCurrentPeriod = ($date >= $today);
    }

    // 1. Doanh thu gọn
    $topDishes = [];
    foreach (array_slice((array) ($revenue['top_dishes'] ?? []), 0, 8) as $d) {
        $topDishes[] = [
            'name'    => (string) ($d['name'] ?? ($d['item_name'] ?? '')),
            'qty'     => (int) ($d['qty'] ?? ($d['total_qty'] ?? 0)),
            'revenue' => (int) ($d['revenue'] ?? ($d['total_revenue'] ?? 0)),
        ];
    }

    $areas = [];
    foreach (array_slice((array) ($revenue['area_breakdown'] ?? []), 0, 5) as $a) {
        $areas[] = [
            'name'     => (string) ($a['name'] ?? ($a['area_name'] ?? '')),
            'revenue'  => (int) ($a['revenue'] ?? ($a['total_revenue'] ?? 0)),
            'invoices' => (int) ($a['invoices'] ?? ($a['invoice_count'] ?? 0)),
        ];
    }

    $payMethods = [];
    foreach ((array) ($revenue['payment_methods'] ?? []) as $k => $pm) {
        $payMethods[is_string($k) ? $k : (string) ($pm['method'] ?? $k)] = is_array($pm)
            ? ['total' => (int) ($pm['total'] ?? ($pm['amount'] ?? 0)), 'count' => (int) ($pm['count'] ?? ($pm['invoices'] ?? 0))]
            : (int) $pm;
    }

    // Tìm khung giờ cao điểm (chỉ chế độ ngày)
    $peakHour = null;
    if (!empty($revenue['hourly_data']) && is_array($revenue['hourly_data'])) {
        $best = null;
        foreach ($revenue['hourly_data'] as $h) {
            $rev = (int) ($h['revenue'] ?? 0);
            if ($rev > 0 && ($best === null || $rev > (int) ($best['revenue'] ?? 0))) {
                $best = ['hour' => (string) ($h['label'] ?? ''), 'revenue' => $rev, 'invoices' => (int) ($h['invoices'] ?? 0)];
            }
        }
        $peakHour = $best;
    }

    $summary = [
        'mode'              => $mode,
        'period'            => $periodLabel,
        'is_current_period' => $isCurrentPeriod,
        'revenue'           => [
            'total_vnd'       => (int) ($revenue['total_revenue'] ?? 0),
            'invoices'        => (int) ($revenue['total_invoices'] ?? 0),
            'items_sold'      => (int) ($revenue['total_items_sold'] ?? 0),
            'avg_order_vnd'   => (int) ($revenue['avg_order_value'] ?? 0),
            'discount_vnd'    => (int) ($revenue['total_discount'] ?? 0),
            'vat_vnd'         => (int) ($revenue['total_vat'] ?? 0),
            'prev_total_vnd'  => (int) ($revenue['comparison']['prev_revenue'] ?? 0),
            'diff_percent'    => (float) ($revenue['comparison']['diff_percent'] ?? 0),
            'payment_methods' => $payMethods,
            'peak_hour'       => $peakHour,
            'top_dishes'      => $topDishes,
            'areas'           => $areas,
        ],
    ];

    // 2. Hiệu suất bếp gọn
    try {
        $kitchen = getKitchenPerformanceReport($rangeStart, $rangeEnd);
        $summary['kitchen'] = [
            'avg_cook_min'   => (float) ($kitchen['avg_cook_minutes'] ?? 0),
            'avg_wait_min'   => (float) ($kitchen['avg_wait_minutes'] ?? 0),
            'total_items'    => (int) ($kitchen['total_completed'] ?? ($kitchen['total_items'] ?? 0)),
            'delayed_items'  => (int) ($kitchen['delayed_count'] ?? 0),
        ];
    } catch (Throwable $e) {
        // Bỏ qua nếu không tải được số liệu bếp
    }

    // 3. Tồn kho & cảnh báo sắp hết (nếu bảng products tồn tại trong DB)
    try {
        if ($pdo->query("SHOW TABLES LIKE 'products'")->fetchColumn() !== false) {
            $totalProducts = (int) $pdo->query("SELECT COUNT(*) FROM `products`")->fetchColumn();
            $outOfStock = (int) $pdo->query("SELECT COUNT(*) FROM `products` WHERE `quantity` <= 0")->fetchColumn();
            $lowRows = $pdo->query("
                SELECT `name`, `sku`, `quantity`
                FROM `products`
                WHERE `quantity` <= 15
                ORDER BY `quantity` ASC, `id` ASC
                LIMIT 8
            ")->fetchAll(PDO::FETCH_ASSOC);

            $lowStock = [];
            foreach ($lowRows as $lr) {
                $lowStock[] = [
                    'name' => (string) ($lr['name'] ?? ''),
                    'sku'  => (string) ($lr['sku'] ?? ''),
                    'qty'  => (int) ($lr['quantity'] ?? 0),
                ];
            }

            $summary['warehouse'] = [
                'total_products'   => $totalProducts,
                'out_of_stock'     => $outOfStock,
                'low_stock_items'  => $lowStock,
            ];
        }
    } catch (Throwable $e) {
        error_log('ai-report warehouse summary: ' . $e->getMessage());
    }

    // 4. Đối chiếu thực xuất KDS vs kho (chế độ ngày / reconcile)
    if ($mode === 'day' || $mode === 'reconcile') {
        try {
            $rec = getShiftReconciliationReport($pdo, $date);
            $diffs = [];
            foreach ((array) ($rec['items'] ?? ($rec['rows'] ?? [])) as $it) {
                $variance = (int) ($it['variance'] ?? ($it['diff_qty'] ?? 0));
                if ($variance !== 0) {
                    $diffs[] = [
                        'name'     => (string) ($it['name'] ?? ($it['item_name'] ?? '')),
                        'kds_sold' => (int) ($it['actual_out_qty'] ?? ($it['sold_qty'] ?? 0)),
                        'variance' => $variance,
                    ];
                }
            }
            if ($diffs !== []) {
                $summary['warehouse_variance'] = array_slice($diffs, 0, 5);
            }
        } catch (Throwable $e) {
            // Bỏ qua nếu chưa có snapshot đối chiếu
        }
    }

    // 5. Thống kê đánh giá sao gọn (KHÔNG gửi comment hay tên khách)
    try {
        if ($pdo->query("SHOW TABLES LIKE 'service_ratings'")->fetchColumn() !== false) {
            $rStmt = $pdo->prepare("
                SELECT COUNT(*) AS `total`,
                       AVG(`rating`) AS `avg_star`,
                       SUM(CASE WHEN `rating` <= 2 THEN 1 ELSE 0 END) AS `low_count`
                FROM `service_ratings`
                WHERE `rating` IS NOT NULL
                  AND DATE(COALESCE(`rated_at`, `created_at`)) BETWEEN :s AND :e
            ");
            $rStmt->execute([':s' => $rangeStart, ':e' => $rangeEnd]);
            $rr = $rStmt->fetch(PDO::FETCH_ASSOC);
            if ($rr && (int) ($rr['total'] ?? 0) > 0) {
                $summary['ratings'] = [
                    'count'    => (int) $rr['total'],
                    'avg_star' => round((float) $rr['avg_star'], 2),
                    'low_1_2'  => (int) ($rr['low_count'] ?? 0),
                ];
            }
        }
    } catch (Throwable $e) {
        error_log('ai-report ratings summary: ' . $e->getMessage());
    }

    return $summary;
}

/**
 * Chạy phân tích báo cáo bằng cụm 3 model Gemini luân phiên + cache MySQL.
 */
function runAdminAiReportAnalysis(
    PDO $pdo,
    array $summary,
    string $question = '',
    bool $forceRefresh = false
): array {
    $aiConfig = is_file(__DIR__ . '/../config/ai.php') ? require __DIR__ . '/../config/ai.php' : [];
    $geminiConfig = is_array($aiConfig['gemini'] ?? null) ? $aiConfig['gemini'] : [];
    $geminiKey = trim((string) ($geminiConfig['api_key'] ?? ''));
    if ($geminiKey === '' || $geminiKey === 'YOUR_GEMINI_API_KEY_HERE') {
        return ['ok' => false, 'http_code' => 503, 'message' => 'Chưa cấu hình Gemini API Key hợp lệ.'];
    }

    $cleanQuestion = trim($question);
    if (mb_strlen($cleanQuestion, 'UTF-8') > AI_REPORT_MAX_QUESTION_CHARS) {
        return ['ok' => false, 'http_code' => 422, 'message' => 'Câu hỏi tối đa ' . AI_REPORT_MAX_QUESTION_CHARS . ' ký tự.'];
    }

    $summaryJson = json_encode($summary, JSON_UNESCAPED_UNICODE);
    $isDefaultSummary = ($cleanQuestion === '');
    $cacheKey = '';

    if ($isDefaultSummary) {
        ensureAiReportCacheSchema($pdo);
        $cacheKey = hash('sha256', 'v1:' . $summaryJson);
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
    $modelOptions = is_array($geminiConfig['model_options'] ?? null) ? $geminiConfig['model_options'] : [];
    $timeoutPerModel = max(5, min(20, (int) ($geminiConfig['timeout_per_model'] ?? 9)));
    $endpoint = rtrim((string) ($geminiConfig['endpoint'] ?? 'https://generativelanguage.googleapis.com/v1beta/models'), '/');
    $temperature = (float) ($geminiConfig['temperature'] ?? 0.35);

    $taskText = $isDefaultSummary
        ? 'Hãy phân tích ngắn gọn hiệu quả doanh thu, món bán chạy, hiệu suất bếp, đánh giá sao (nếu có) và cảnh báo tồn kho sắp hết / chênh lệch kho KDS.'
        : 'Hãy trả lời trực tiếp câu hỏi của Quản trị viên dựa trên số liệu trên: "' . $cleanQuestion . '"';

    $prompt = "Bạn là Chuyên gia phân tích vận hành nhà hàng SmartDine.\n"
        . "Dưới đây là số liệu tổng hợp THỰC TẾ (JSON):\n"
        . $summaryJson . "\n\n"
        . $taskText . "\n\n"
        . "QUY TẮC BẮT BUỘC:\n"
        . "1. CHỈ sử dụng con số có trong JSON trên, tuyệt đối KHÔNG tự bịa số liệu hay tên món/mặt hàng.\n"
        . "2. Trả lời tiếng Việt ngắn gọn, rõ ràng, thực tế cho chủ quán/quản lý.\n"
        . "3. Trả về ĐÚNG 1 JSON object hợp lệ (không kèm markdown):\n"
        . '{"summary":"2-3 câu nhận định chính","highlights":["tối đa 3 ý ngắn"],"risks":["tối đa 3 rủi ro/cảnh báo ngắn"],"actions":["tối đa 3 việc nên làm ngay"]}';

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

    $parsed = null;
    $usedModel = '';
    $lastHttp = 0;
    $saw429 = false;
    $lastErr = '';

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
        $ch = curl_init($url);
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
        $resp = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        $lastHttp = $httpCode;

        if ($curlErr !== '' || $resp === false || $httpCode !== 200) {
            $apiErr = '';
            $cd = 30;
            if (is_string($resp) && $resp !== '') {
                $ej = json_decode($resp, true);
                $apiErr = (string) ($ej['error']['message'] ?? '');
                if ($httpCode === 429) {
                    $saw429 = true;
                    $cd = stripos($apiErr, 'PerDay') !== false ? 300 : 60;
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

        $rj = json_decode($resp, true);
        $txt = trim((string) ($rj['candidates'][0]['content']['parts'][0]['text'] ?? ''));
        $clean = preg_replace('/^```(?:json)?\s*|\s*```$/iu', '', $txt);
        $cand = json_decode((string) $clean, true);
        if (is_array($cand) && trim((string) ($cand['summary'] ?? '')) !== '') {
            $parsed = [
                'summary'    => trim((string) $cand['summary']),
                'highlights' => array_values(array_slice(array_filter(array_map('strval', (array) ($cand['highlights'] ?? [])), static fn($s) => trim($s) !== ''), 0, 4)),
                'risks'      => array_values(array_slice(array_filter(array_map('strval', (array) ($cand['risks'] ?? [])), static fn($s) => trim($s) !== ''), 0, 4)),
                'actions'    => array_values(array_slice(array_filter(array_map('strval', (array) ($cand['actions'] ?? [])), static fn($s) => trim($s) !== ''), 0, 4)),
            ];
            $usedModel = $model;
            break;
        }
        $lastErr = 'invalid JSON from ' . $model;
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
    if ($isDefaultSummary && $cacheKey !== '') {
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
    }

    return [
        'ok'           => true,
        'cached'       => false,
        'source'       => 'gemini (' . $usedModel . ')',
        'generated_at' => $generatedAt,
        'analysis'     => $parsed,
    ];
}
