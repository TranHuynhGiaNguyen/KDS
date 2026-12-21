<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/../includes/session-bootstrap.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/ai-rate-limit.php';

smartdineSessionStart();
$aiSessionId = session_id();
session_write_close();

$aiConfig = is_file(__DIR__ . '/../config/ai.php')
    ? require __DIR__ . '/../config/ai.php'
    : [];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'message' => 'Phương thức không hợp lệ (chỉ hỗ trợ POST).',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$rawInput = file_get_contents('php://input');
$data = json_decode((string) $rawInput, true);
if (!is_array($data)) {
    $data = [];
}

$message = trim((string) ($data['message'] ?? ''));
$cart = is_array($data['cart'] ?? null) ? $data['cart'] : [];

if ($message === '') {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Nội dung câu hỏi không được để trống.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if (mb_strlen($message, 'UTF-8') > AI_CHAT_MAX_MESSAGE_CHARS) {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'message' => 'Câu hỏi tối đa ' . AI_CHAT_MAX_MESSAGE_CHARS . ' ký tự. Bạn vui lòng viết ngắn gọn hơn nhé.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// 1. Kiểm tra kết nối DB và kiểm tra chống spam trước khi gọi Gemini
$pdo = getDbConnection();
if (!$pdo) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Lỗi hệ thống: Không thể kết nối cơ sở dữ liệu thực đơn.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $clientIp = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $rateRes  = consumeAiChatRateLimit($pdo, $aiSessionId, $clientIp);
    if (empty($rateRes['allowed'])) {
        $retryAfter = max(1, (int) ($rateRes['retry_after'] ?? AI_CHAT_COOLDOWN_SECONDS));
        header('Retry-After: ' . $retryAfter);
        http_response_code(429);
        echo json_encode([
            'success'     => false,
            'rate_limit'  => true,
            'retry_after' => $retryAfter,
            'message'     => (string) $rateRes['message'],
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (random_int(1, 50) === 1) {
        cleanupAiChatRateLimits($pdo);
    }
} catch (Throwable $e) {
    error_log('ai-chat rate limit error: ' . $e->getMessage());
}

$dishes = getAllDishes('', 'visible', '');

$menuList = [];
$orderableDishMap = [];

foreach ($dishes as $d) {
    $isOutOfStock = (($d['status'] ?? '') === 'out_of_stock');
    $dishItem = [
        'id'          => (int) $d['id'],
        'name'        => (string) $d['name'],
        'price'       => (float) $d['price'],
        'category'    => (string) ($d['category_name'] ?? ''),
        'description' => (string) ($d['description'] ?? ''),
        'tag'         => (string) ($d['tag'] ?? ''),
        'rating'      => isset($d['rating']) ? (float) $d['rating'] : null,
        'status'      => $isOutOfStock ? 'Tạm hết' : 'Đang mở bán',
        'image'       => htmlspecialchars_decode((string) getDishImageUrl($d['image'] ?? ''), ENT_QUOTES),
    ];

    $menuList[] = [
        'id'          => $dishItem['id'],
        'name'        => $dishItem['name'],
        'price'       => $dishItem['price'],
        'category'    => $dishItem['category'],
        'description' => $dishItem['description'],
        'tag'         => $dishItem['tag'],
        'status'      => $dishItem['status'],
    ];

    // Chỉ những món đang mở bán mới cho phép thêm vào giỏ từ thẻ gợi ý
    if (!$isOutOfStock) {
        $orderableDishMap[$dishItem['id']] = $dishItem;
    }
}

// 2. Đọc cấu hình Gemini API (tuyệt đối không fallback câu trả lời cứng)
$geminiConfig = is_array($aiConfig['gemini'] ?? null) ? $aiConfig['gemini'] : [];
$geminiKey = trim((string) ($geminiConfig['api_key'] ?? $aiConfig['gemini_api_key'] ?? ''));
$geminiModel = trim((string) ($geminiConfig['model'] ?? $aiConfig['gemini_model'] ?? 'gemini-3.5-flash-lite'));
$geminiModelsRaw = is_array($geminiConfig['models'] ?? null) ? $geminiConfig['models'] : [$geminiModel];
$geminiModels = [];
foreach ($geminiModelsRaw as $mName) {
    $cleanM = trim((string) $mName);
    if ($cleanM !== '' && !in_array($cleanM, $geminiModels, true)) {
        $geminiModels[] = $cleanM;
    }
}
if ($geminiModels === []) {
    $geminiModels[] = $geminiModel;
}
$modelOptions = is_array($geminiConfig['model_options'] ?? null) ? $geminiConfig['model_options'] : [];
$timeoutPerModel = max(5, min(20, (int) ($geminiConfig['timeout_per_model'] ?? 9)));
$geminiEndpoint = rtrim((string) ($geminiConfig['endpoint'] ?? 'https://generativelanguage.googleapis.com/v1beta/models'), '/');
$temperature = (float) ($geminiConfig['temperature'] ?? $aiConfig['temperature'] ?? 0.35);

if ($geminiKey === '' || $geminiKey === 'YOUR_GEMINI_API_KEY_HERE') {
    http_response_code(503);
    echo json_encode([
        'success' => false,
        'message' => 'Chatbot AI chưa được cấu hình Gemini API Key hợp lệ.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if (!function_exists('curl_init')) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Máy chủ chưa kích hoạt PHP cURL để kết nối tới AI.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$cartSummary = [];
foreach (array_slice($cart, 0, 30) as $cItem) {
    if (is_array($cItem) && !empty($cItem['name'])) {
        $cartSummary[] = [
            'name' => mb_substr((string) $cItem['name'], 0, 80, 'UTF-8'),
            'qty'  => max(1, (int) ($cItem['qty'] ?? 1)),
        ];
    }
}

$systemInstruction = "Bạn là Trợ lý AI tư vấn thực đơn trực tuyến của nhà hàng trên website.\n"
    . "Dưới đây là toàn bộ danh sách món ăn THỰC TẾ hiện có trên website (JSON):\n"
    . json_encode($menuList, JSON_UNESCAPED_UNICODE) . "\n\n"
    . "Giỏ hàng hiện tại của khách (JSON):\n"
    . json_encode($cartSummary, JSON_UNESCAPED_UNICODE) . "\n\n"
    . "QUY TẮC BẮT BUỘC:\n"
    . "1. CHỈ sử dụng dữ liệu từ danh sách món ăn thực tế ở trên (tên món, giá tiền, danh mục, mô tả, trạng thái Đang mở bán/Tạm hết). Tuyệt đối KHÔNG tự bịa tên món, giá tiền, combo hay thông tin không có trên website.\n"
    . "2. Trả lời bằng tiếng Việt ngắn gọn, tự nhiên, lịch sự (tối đa 1-3 câu).\n"
    . "3. Nếu website hiện chưa có món nào (danh sách rỗng) hoặc không có món nào phù hợp yêu cầu khách, hãy trả lời trung thực dựa trên thực đơn hiện có và để recommended_dish_ids là [].\n"
    . "4. Chỉ đưa vào recommended_dish_ids các id của món có status là \"Đang mở bán\". Không đưa id món \"Tạm hết\" vào recommended_dish_ids.\n"
    . "5. Trả về ĐÚNG 1 JSON object hợp lệ (không kèm markdown): {\"reply\": \"câu trả lời\", \"recommended_dish_ids\": [id1, id2]}\n";

$promptText = $systemInstruction . "\nCâu hỏi của khách hàng: " . $message;

// Bật kiểm tra SSL chuẩn khi server có CA bundle; chỉ fallback khi dev local thiếu chứng chỉ CA
$caCandidates = array_filter([
    (string) ini_get('curl.cainfo'),
    (string) ini_get('openssl.cafile'),
    '/etc/ssl/certs/ca-certificates.crt',
    '/etc/pki/tls/certs/ca-bundle.crt',
]);
$caFile = '';
foreach ($caCandidates as $candidate) {
    if ($candidate !== '' && is_file($candidate) && is_readable($candidate)) {
        $caFile = $candidate;
        break;
    }
}
$verifySsl = ($caFile !== '');

$cooldownMap = [];
try {
    $cooldownMap = getAiModelCooldownMap($pdo);
} catch (Throwable $e) {
    error_log('ai-chat cooldown load error: ' . $e->getMessage());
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
    $retryAfter = max(15, min(300, $minCooldown ?: 30));
    header('Retry-After: ' . $retryAfter);
    http_response_code(429);
    echo json_encode([
        'success'     => false,
        'rate_limit'  => true,
        'retry_after' => $retryAfter,
        'message'     => 'Tất cả model AI đang tạm chạm giới hạn lượt gọi. Vui lòng thử lại sau khoảng ' . $retryAfter . ' giây.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$parsedAi       = null;
$usedModel      = '';
$lastHttpCode   = 0;
$lastErrMsg     = '';
$lastCurlErr    = '';
$sawRateLimit   = false;
$primaryModel   = $geminiModels[0];

foreach ($modelsToTry as $candidateModel) {
    $genConfig = [
        'temperature'      => $temperature,
        'maxOutputTokens'  => AI_CHAT_MAX_OUTPUT_TOKENS,
        'responseMimeType' => 'application/json',
    ];
    if (isset($modelOptions[$candidateModel]) && is_array($modelOptions[$candidateModel])) {
        $genConfig = array_merge($genConfig, $modelOptions[$candidateModel]);
    }

    $promptPayload = [
        'contents' => [
            [
                'role' => 'user',
                'parts' => [
                    ['text' => $promptText],
                ],
            ],
        ],
        'generationConfig' => $genConfig,
    ];

    $url = "{$geminiEndpoint}/" . rawurlencode($candidateModel) . ":generateContent?key=" . urlencode($geminiKey);
    $ch = curl_init($url);
    $curlOpts = [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($promptPayload, JSON_UNESCAPED_UNICODE),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeoutPerModel,
        CURLOPT_SSL_VERIFYPEER => $verifySsl,
        CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
    ];
    if ($caFile !== '') {
        $curlOpts[CURLOPT_CAINFO] = $caFile;
    }
    curl_setopt_array($ch, $curlOpts);

    $response = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    $lastHttpCode = $httpCode;
    $lastCurlErr  = $curlErr;

    if ($curlErr !== '' || $response === false || $httpCode !== 200) {
        $apiErrMsg = '';
        $cooldownSec = 30;
        if (is_string($response) && $response !== '') {
            $errJson = json_decode($response, true);
            $apiErrMsg = (string) ($errJson['error']['message'] ?? '');
            if ($httpCode === 429) {
                $sawRateLimit = true;
                $cooldownSec = stripos($apiErrMsg, 'PerDay') !== false ? 300 : 60;
                foreach ((array) ($errJson['error']['details'] ?? []) as $detail) {
                    if (isset($detail['retryDelay']) && preg_match('/^(\d+(?:\.\d+)?)s$/', (string) $detail['retryDelay'], $dm)) {
                        $cooldownSec = max(30, min(600, (int) ceil((float) $dm[1])));
                        break;
                    }
                }
            } elseif ($httpCode === 404) {
                $cooldownSec = 600;
            }
        }
        $lastErrMsg = $apiErrMsg !== '' ? $apiErrMsg : $curlErr;
        error_log(sprintf('ai-chat model=%s error: HTTP=%d curlErr=%s apiErr=%s', $candidateModel, $httpCode, $curlErr, $apiErrMsg));

        // Lỗi key/cấu hình request -> dừng ngay, không retry sang model khác
        if (in_array($httpCode, [400, 401, 403], true)) {
            break;
        }

        try {
            markAiModelCooldown($pdo, $candidateModel, $cooldownSec, $httpCode, $lastErrMsg);
        } catch (Throwable $e) {
            error_log('ai-chat mark cooldown error: ' . $e->getMessage());
        }
        continue;
    }

    $resData = json_decode($response, true);
    $aiText = trim((string) ($resData['candidates'][0]['content']['parts'][0]['text'] ?? ''));
    $cleanJsonText = preg_replace('/^```(?:json)?\s*|\s*```$/iu', '', $aiText);
    $candidateParsed = json_decode((string) $cleanJsonText, true);

    if (is_array($candidateParsed) && trim((string) ($candidateParsed['reply'] ?? '')) !== '') {
        $parsedAi  = $candidateParsed;
        $usedModel = $candidateModel;
        break;
    }

    $lastErrMsg = 'invalid JSON from ' . $candidateModel;
    error_log('ai-chat invalid AI JSON response model=' . $candidateModel . ': ' . $aiText);
}

if (!is_array($parsedAi)) {
    if ($sawRateLimit || $lastHttpCode === 429) {
        header('Retry-After: 30');
        http_response_code(429);
        echo json_encode([
            'success'     => false,
            'rate_limit'  => true,
            'retry_after' => 30,
            'message'     => 'Tất cả model AI đang tạm chạm giới hạn lượt gọi. Vui lòng thử lại sau ít phút.',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    http_response_code(502);
    echo json_encode([
        'success' => false,
        'message' => 'Chatbot AI hiện không hoạt động (' . ($lastCurlErr !== '' ? 'lỗi kết nối mạng' : 'lỗi phản hồi từ Gemini HTTP ' . $lastHttpCode) . '). Vui lòng thử lại sau.',
        'error'   => $lastErrMsg,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$reply = trim((string) $parsedAi['reply']);
$recommendedDishes = [];
$seenIds = [];

foreach ((array) ($parsedAi['recommended_dish_ids'] ?? []) as $rawId) {
    $id = (int) $rawId;
    if ($id > 0 && isset($orderableDishMap[$id]) && !isset($seenIds[$id])) {
        $seenIds[$id] = true;
        $recommendedDishes[] = $orderableDishMap[$id];
    }
}

echo json_encode([
    'success'       => true,
    'reply'         => $reply,
    'dishes'        => array_slice($recommendedDishes, 0, 5),
    'source'        => 'gemini (' . $usedModel . ')',
    'fallback_used' => ($usedModel !== $primaryModel),
], JSON_UNESCAPED_UNICODE);
