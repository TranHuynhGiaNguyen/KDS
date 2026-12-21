<?php
declare(strict_types=1);

/**
 * SmartDine - API (POST): Trợ lý AI phân tích Báo cáo Doanh thu, Bếp & Tồn kho.
 * Chỉ dành cho vai trò được phép truy cập trang Quản trị (admin / shift_manager).
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/ai-report.php';

if (!isLoggedIn() || !canRoleAccessPage(currentRole(), 'admin')) {
    respondJson(403, ['success' => false, 'message' => 'Bạn không có quyền sử dụng trợ lý AI báo cáo.']);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    respondJson(405, ['success' => false, 'message' => 'Chỉ chấp nhận phương thức POST.']);
}

$raw = file_get_contents('php://input');
$payload = json_decode((string) $raw, true);
if (!is_array($payload)) {
    $payload = $_POST;
}

$sessionCsrf = (string) ($_SESSION['csrf_token'] ?? '');
$requestCsrf = (string) ($payload['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
if ($sessionCsrf === '' || $requestCsrf === '' || !hash_equals($sessionCsrf, $requestCsrf)) {
    respondJson(403, ['success' => false, 'message' => 'Phiên làm việc hết hạn, vui lòng tải lại trang.']);
}

$adminId = (int) ($_SESSION['user_id'] ?? 0);
session_write_close();

$mode         = trim((string) ($payload['mode'] ?? 'day'));
$question     = trim((string) ($payload['question'] ?? ''));
$forceRefresh = !empty($payload['refresh']);
$filters      = [
    'date'       => (string) ($payload['date'] ?? ''),
    'month'      => (string) ($payload['month'] ?? ''),
    'start_date' => (string) ($payload['start_date'] ?? ''),
    'end_date'   => (string) ($payload['end_date'] ?? ''),
];

try {
    $pdo = getRevenueDb();

    // Giới hạn chống spam riêng cho admin (không đụng tới quota khách quét QR)
    $adminScopes = [
        hash('sha256', 'ai:report:admin:' . $adminId) => [
            'window'   => 3600,
            'limit'    => 25,
            'cooldown' => 5,
            'reason'   => 'admin_report_limit',
            'message'  => 'Bạn thao tác hơi nhanh. Vui lòng chờ %d giây trước khi phân tích lại.',
        ],
    ];
    $rl = consumeAiChatRateLimit($pdo, '', '', $adminScopes);
    if (empty($rl['allowed'])) {
        $retry = max(1, (int) ($rl['retry_after'] ?? 5));
        header('Retry-After: ' . $retry);
        respondJson(429, [
            'success'     => false,
            'retry_after' => $retry,
            'message'     => (string) $rl['message'],
        ]);
    }

    $summary = buildCompactAdminReportSummary($pdo, $mode, $filters);
    $result  = runAdminAiReportAnalysis($pdo, $summary, $question, $forceRefresh);

    if (empty($result['ok'])) {
        $code = (int) ($result['http_code'] ?? 502);
        if (!empty($result['retry_after'])) {
            header('Retry-After: ' . (int) $result['retry_after']);
        }
        respondJson($code, [
            'success' => false,
            'message' => (string) ($result['message'] ?? 'Không thể phân tích bằng AI.'),
        ]);
    }

    respondJson(200, [
        'success'      => true,
        'cached'       => !empty($result['cached']),
        'source'       => (string) ($result['source'] ?? ''),
        'generated_at' => (string) ($result['generated_at'] ?? ''),
        'period'       => (string) ($summary['period'] ?? ''),
        'analysis'     => $result['analysis'],
    ]);
} catch (Throwable $e) {
    error_log('api/ai-report error: ' . $e->getMessage());
    respondJson(500, ['success' => false, 'message' => 'Lỗi hệ thống khi phân tích AI, vui lòng thử lại.']);
}
