<?php
declare(strict_types=1);
error_reporting(E_ALL);
ini_set('display_errors', '1');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/reservation-guard.php';

echo "=== KIỂM THỬ CHỐNG SPAM ĐẶT BÀN CÔNG KHAI ===\n";

// 1. Chuẩn hóa & kiểm tra SĐT Việt Nam
assert(normalizeReservationPhone('090 123 4567') === '0901234567', 'Bỏ khoảng trắng');
assert(normalizeReservationPhone('+84 90-123.4567') === '0901234567', 'Đổi +84 về 0');
assert(normalizeReservationPhone('0084987654321') === '0987654321', 'Đổi 0084 về 0');
assert(normalizeReservationPhone('84912345678') === '0912345678', 'Đổi 84 đầu về 0');
assert(isValidReservationPhone('0901234567') === true, 'Di động 09 hợp lệ');
assert(isValidReservationPhone('0351234567') === true, 'Di động 03 hợp lệ');
assert(isValidReservationPhone('02838123456') === true, 'Máy bàn 028 hợp lệ');
assert(isValidReservationPhone('1234567890') === false, 'Đầu số sai phải bị chặn');
assert(isValidReservationPhone('09012345') === false, 'Thiếu số phải bị chặn');
assert(isValidReservationPhone('090123456789') === false, 'Thừa số phải bị chặn');
$cands = reservationPhoneCandidates('0901234567', '+84 901234567');
assert(in_array('0901234567', $cands, true) && in_array('+84901234567', $cands, true) && in_array('84901234567', $cands, true), 'Đủ biến thể tương thích ngược');
echo "  [PASS] Chuẩn hóa & kiểm tra định dạng SĐT Việt Nam\n";

// 2. Bẫy bot (Honeypot + thời gian điền tối thiểu)
$rHp = checkReservationBotTrap(['website' => 'https://spam.example'], time() - 10, time());
assert(!$rHp['ok'] && $rHp['reason'] === 'honeypot', 'Honeypot có dữ liệu phải bị chặn');
$rFast = checkReservationBotTrap(['website' => ''], time() - 1, time());
assert(!$rFast['ok'] && $rFast['reason'] === 'too_fast', 'Gửi quá nhanh (<3s) phải bị chặn');
$rMiss = checkReservationBotTrap(['website' => ''], 0, time());
assert(!$rMiss['ok'] && $rMiss['reason'] === 'missing_ts', 'Thiếu timestamp mở form phải bị chặn');
$rOk = checkReservationBotTrap(['website' => ''], time() - 5, time());
assert($rOk['ok'] === true, 'Người dùng thật (>=3s, honeypot trống) phải được qua');
echo "  [PASS] Bẫy bot Honeypot & thời gian điền form tối thiểu\n";

// 3. Kiểm thử DB (chống trùng 120 phút, giới hạn 2 pending, rate limit MySQL atomic)
$pdo = getDbConnection();
assert($pdo instanceof PDO, 'Cần kết nối MySQL');
ensureReservationRateLimitSchema($pdo);

$testIp = '203.0.113.249'; // RFC 5737 TEST-NET-3
$testPhone = '0909887766';
$testPhoneIntl = '+84909887766';
$testDate = date('Y-m-d', strtotime('+10 days'));
$createdIds = [];
$customScopes = buildReservationRateScopes($testIp, $testPhone);
$scopeKeys = array_keys($customScopes);

try {
    // Dọn rác nếu còn từ lần chạy trước
    $pdo->prepare("DELETE FROM `public_reservations` WHERE `phone` IN (?, ?)")->execute([$testPhone, $testPhoneIntl]);
    $ph = implode(',', array_fill(0, count($scopeKeys), '?'));
    $pdo->prepare("DELETE FROM `reservation_rate_limits` WHERE `scope_key` IN ($ph)")->execute($scopeKeys);

    // Lấy 1 bàn & khu vực thật để thỏa schema
    $tbl = $pdo->query("SELECT `id`, `area_id` FROM `dining_tables` LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    assert(is_array($tbl), 'Cần ít nhất 1 bàn trong dining_tables');
    $areaId = (int) $tbl['area_id'];
    $tableId = (int) $tbl['id'];

    $ins = $pdo->prepare("
        INSERT INTO `public_reservations`
            (`customer_name`, `phone`, `guests`, `reservation_date`, `reservation_time`, `duration_minutes`, `area_id`, `table_id`, `status`)
        VALUES (?, ?, 2, ?, ?, 120, ?, ?, 'pending')
    ");
    $ins->execute(['Test AntiSpam 1', $testPhone, $testDate, '18:00:00', $areaId, $tableId]);
    $createdIds[] = (int) $pdo->lastInsertId();

    // Lệch 1 phút (18:01) và đổi định dạng (+84...) -> vẫn bị phát hiện trùng 120 phút!
    assert(
        hasOverlappingPhoneReservation($pdo, $testPhone, "$testDate 18:01:00", "$testDate 20:01:00", $testPhoneIntl) === true,
        'Đặt lệch 1 phút (18:01) phải bị chặn trùng khung 120 phút'
    );
    assert(
        hasOverlappingPhoneReservation($pdo, $testPhone, "$testDate 20:00:00", "$testDate 22:00:00") === false,
        'Đặt nối tiếp đúng 20:00 (sau khi hết 120 phút) phải được phép'
    );
    echo "  [PASS] Chặn trùng lịch theo khoảng 120 phút & xuyên định dạng SĐT\n";

    // Thêm đơn pending thứ 2 -> countActivePendingByPhone = 2 (chạm ngưỡng)
    $ins->execute(['Test AntiSpam 2', $testPhoneIntl, $testDate, '20:30:00', $areaId, $tableId]);
    $createdIds[] = (int) $pdo->lastInsertId();
    assert(countActivePendingByPhone($pdo, $testPhone) === 2, 'Phải đếm cả định dạng +84 là 2 đơn pending');
    assert(countActivePendingByPhone($pdo, $testPhone) >= RESERVATION_MAX_PENDING_PER_PHONE, 'Phải chặn đơn pending thứ 3');
    echo "  [PASS] Giới hạn tối đa 2 đơn pending trên cùng SĐT (kể cả bản ghi cũ +84)\n";

    // Rate limit atomic: lần 1 OK, sau 10s bị chặn cooldown 45s, rollback không trừ lượt
    $baseNow = (int) $pdo->query('SELECT UNIX_TIMESTAMP()')->fetchColumn();

    // Rollback test: không trừ lượt
    $pdo->beginTransaction();
    $s0 = checkReservationRateLimitInTx($pdo, $testIp, $testPhone, $customScopes, $baseNow);
    assert($s0['allowed'] === true, 'Lần đầu phải được phép');
    consumeReservationRateLimitInTx($pdo, $s0);
    $pdo->rollBack();

    // Sau rollback vẫn allowed=true!
    $pdo->beginTransaction();
    $s1 = checkReservationRateLimitInTx($pdo, $testIp, $testPhone, $customScopes, $baseNow);
    assert($s1['allowed'] === true, 'Sau rollback không được trừ lượt');
    consumeReservationRateLimitInTx($pdo, $s1);
    $pdo->commit();

    // Thử lại sau 10s -> bị chặn cooldown
    $pdo->beginTransaction();
    $sCd = checkReservationRateLimitInTx($pdo, $testIp, $testPhone, $customScopes, $baseNow + 10);
    assert($sCd['allowed'] === false && $sCd['reason'] === 'cooldown' && $sCd['retry_after'] === 35, 'Phải chặn cooldown còn 35s');
    $pdo->rollBack();

    // Đủ 3 lần cách nhau 60s -> lần 4 (sau 180s vẫn trong 15 phút) phải bị chặn ip_15m!
    for ($i = 1; $i <= 2; $i++) {
        $pdo->beginTransaction();
        $sx = checkReservationRateLimitInTx($pdo, $testIp, $testPhone, $customScopes, $baseNow + $i * 60);
        assert($sx['allowed'] === true, "Lần " . ($i + 1) . " phải được phép");
        consumeReservationRateLimitInTx($pdo, $sx);
        $pdo->commit();
    }
    $pdo->beginTransaction();
    $s4 = checkReservationRateLimitInTx($pdo, $testIp, $testPhone, $customScopes, $baseNow + 180);
    assert($s4['allowed'] === false && in_array($s4['reason'], ['ip_15m', 'phone_day'], true), 'Lần 4 trong 15 phút phải bị chặn');
    $pdo->rollBack();
    echo "  [PASS] Rate limit MySQL atomic (rollback không trừ lượt, cooldown 45s, ngưỡng 3/15p & 3/ngày)\n";

    echo "\n=== TẤT CẢ KIỂM THỬ CHỐNG SPAM ĐẶT BÀN ĐỀU PASS ===\n";
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($createdIds !== []) {
        $phIds = implode(',', array_fill(0, count($createdIds), '?'));
        $pdo->prepare("DELETE FROM `public_reservations` WHERE `id` IN ($phIds)")->execute($createdIds);
    }
    $phKeys = implode(',', array_fill(0, count($scopeKeys), '?'));
    $pdo->prepare("DELETE FROM `reservation_rate_limits` WHERE `scope_key` IN ($phKeys)")->execute($scopeKeys);
}
