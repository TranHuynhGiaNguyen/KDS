<?php

/**
 * SmartDine - Khách đánh giá nhân viên phục vụ sau khi thanh toán.
 *
 * Luồng:
 *   1. Thu ngân chọn nhân viên phục vụ bàn khi thanh toán (có thể bỏ trống).
 *   2. Hóa đơn được cấp một đường dẫn đánh giá riêng (token ngẫu nhiên), in thành mã QR trên hóa đơn.
 *   3. Khách quét QR, mở trang rate.php (không cần đăng nhập) và chấm 1-5 sao, kèm nhận xét.
 *   Mỗi hóa đơn chỉ được đánh giá một lần.
 */

require_once __DIR__ . '/orders.php';
require_once __DIR__ . '/restaurant.php';

const RATING_MIN = 1;
const RATING_MAX = 5;

const RATING_LABELS = [
    1 => 'Rất tệ',
    2 => 'Chưa tốt',
    3 => 'Bình thường',
    4 => 'Tốt',
    5 => 'Xuất sắc',
];

/** Nhân viên phục vụ đang hoạt động, dùng cho ô chọn nhân viên. */
function fetchWaiters(PDO $pdo): array
{
    return $pdo->query("
        SELECT `id`, `fullname` FROM `users`
        WHERE `role` = 'staff' AND `status` = 'active'
        ORDER BY `fullname`
    ")->fetchAll();
}

/**
 * Gợi ý nhân viên phục vụ của bàn: người gọi nhiều món nhất trong đơn đang mở.
 * Nếu chưa có thì lấy chính người đang thu ngân khi họ là nhân viên phục vụ.
 */
function suggestWaiterId(PDO $pdo, string $tableCode, ?int $currentUserId, ?string $currentRole): ?int
{
    $stmt = $pdo->prepare("
        SELECT i.`sent_by`
        FROM `order_items` i
        JOIN `orders` o ON o.`id` = i.`order_id`
        JOIN `users` u ON u.`id` = i.`sent_by` AND u.`role` = 'staff' AND u.`status` = 'active'
        WHERE o.`table_code` = ? AND o.`status` = 'open' AND i.`status` <> 'cancelled'
        GROUP BY i.`sent_by`
        ORDER BY COUNT(*) DESC, MAX(i.`id`) DESC
        LIMIT 1
    ");
    $stmt->execute([$tableCode]);
    $staffId = $stmt->fetchColumn();

    if ($staffId !== false) {
        return (int) $staffId;
    }

    return $currentRole === 'staff' ? $currentUserId : null;
}

function isValidRatingToken(string $token): bool
{
    return preg_match('/^[a-f0-9]{32}$/', $token) === 1;
}

function isActiveWaiter(PDO $pdo, int $staffId): bool
{
    $stmt = $pdo->prepare("SELECT 1 FROM `users` WHERE `id` = ? AND `role` = 'staff' AND `status` = 'active'");
    $stmt->execute([$staffId]);

    return $stmt->fetchColumn() !== false;
}

/**
 * Lưu thông tin đánh giá cho hóa đơn (gọi trong transaction thanh toán). Trả về token.
 * Nếu thu ngân đã chọn số sao trực tiếp lúc thanh toán, lưu luôn điểm sao và ghi chú.
 *
 * @param int|null $waiterId nhân viên phục vụ bàn, null nếu chưa chọn
 * @param int|null $rating   điểm 1-5 sao (tùy chọn)
 * @param string   $comment  ghi chú đánh giá (không bắt buộc)
 * @throws InvalidArgumentException khi nhân viên hoặc số sao không hợp lệ
 */
function createRatingLink(PDO $pdo, int $invoiceId, ?int $waiterId, ?int $rating = null, string $comment = ''): string
{
    if ($waiterId !== null && !isActiveWaiter($pdo, $waiterId)) {
        throw new InvalidArgumentException('Nhân viên phục vụ được chọn không hợp lệ.');
    }

    if ($rating !== null && ($rating < RATING_MIN || $rating > RATING_MAX)) {
        throw new InvalidArgumentException('Số sao đánh giá phải từ ' . RATING_MIN . ' đến ' . RATING_MAX . '.');
    }

    $cleanComment = mb_substr(trim($comment), 0, 255);
    $token        = bin2hex(random_bytes(16));
    $now          = currentTimeForDb();

    $stmt = $pdo->prepare('
        INSERT INTO `service_ratings` (`invoice_id`, `token`, `staff_id`, `rating`, `comment`, `created_at`, `rated_at`)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ');
    $stmt->execute([
        $invoiceId,
        $token,
        $waiterId,
        $rating,
        $cleanComment === '' ? null : $cleanComment,
        $now,
        $rating !== null ? $now : null,
    ]);

    return $token;
}

/** Địa chỉ gốc của hệ thống, dùng để tạo link trong mã QR. Có thể cố định bằng 'public_url' trong config/restaurant.php. */
function appBaseUrl(): string
{
    $configured = trim((string) (getRestaurantInfo()['public_url'] ?? ''));
    if ($configured !== '') {
        return rtrim($configured, '/');
    }

    $forwardedProto = strtolower(trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
    $cfVisitor      = (string) ($_SERVER['HTTP_CF_VISITOR'] ?? '');
    $isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || (($_SERVER['SERVER_PORT'] ?? '') === '443')
        || ($forwardedProto === 'https')
        || (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_SSL'] ?? '')) === 'on')
        || (strpos($cfVisitor, '"https"') !== false);
    $scheme  = $isHttps ? 'https' : 'http';
    $host    = trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_HOST'] ?? $_SERVER['HTTP_HOST'] ?? 'localhost'))[0]);
    if (!preg_match('/^[a-zA-Z0-9.\-:\[\]]+$/', $host)) {
        $host = 'localhost';
    }
    $root    = str_replace('\\', '/', (string) realpath(__DIR__ . '/..'));
    $docRoot = rtrim(str_replace('\\', '/', (string) ($_SERVER['DOCUMENT_ROOT'] ?? '')), '/');
    $path    = ($docRoot !== '' && stripos($root, $docRoot) === 0)
        ? substr($root, strlen($docRoot))
        : rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? ''))), '/');

    return $scheme . '://' . $host . $path;
}

function buildRatingUrl(string $token): string
{
    return appBaseUrl() . '/rate.php?t=' . $token;
}

/** Thông tin đánh giá của một hóa đơn (cho màn hình thanh toán), null nếu chưa có link. */
function fetchInvoiceRating(PDO $pdo, int $invoiceId): ?array
{
    $stmt = $pdo->prepare("
        SELECT r.`token`, r.`rating`, r.`comment`, u.`fullname`
        FROM `service_ratings` r
        LEFT JOIN `users` u ON u.`id` = r.`staff_id`
        WHERE r.`invoice_id` = ?
    ");
    $stmt->execute([$invoiceId]);
    $row = $stmt->fetch();

    if (!$row) {
        return null;
    }

    return [
        'token'   => $row['token'],
        'url'     => buildRatingUrl($row['token']),
        'rating'  => $row['rating'] === null ? null : (int) $row['rating'],
        'comment' => (string) $row['comment'],
        'staff'   => $row['fullname'],
    ];
}

/** Dữ liệu cho trang khách đánh giá, tìm theo token. Null nếu token không tồn tại. */
function findRatingByToken(PDO $pdo, string $token): ?array
{
    if (!isValidRatingToken($token)) {
        return null;
    }

    $stmt = $pdo->prepare("
        SELECT r.`staff_id`, r.`rating`, r.`comment`, u.`fullname` AS `staff`,
               v.`order_id`, v.`table_code`, v.`created_at` AS `invoice_time`
        FROM `service_ratings` r
        JOIN `invoices` v ON v.`id` = r.`invoice_id`
        LEFT JOIN `users` u ON u.`id` = r.`staff_id`
        WHERE r.`token` = ?
    ");
    $stmt->execute([$token]);
    $row = $stmt->fetch();

    if (!$row) {
        return null;
    }

    return [
        'staff_id'     => $row['staff_id'] === null ? null : (int) $row['staff_id'],
        'staff'        => $row['staff'],
        'rating'       => $row['rating'] === null ? null : (int) $row['rating'],
        'comment'      => (string) $row['comment'],
        'invoice_code' => formatInvoiceCode((int) $row['order_id']),
        'table'        => $row['table_code'],
        'time'         => $row['invoice_time'],
    ];
}

/**
 * Đọc dữ liệu khách gửi từ trang đánh giá.
 *
 * @return array{rating:int, staff_id:?int, comment:string}
 * @throws InvalidArgumentException khi dữ liệu không hợp lệ
 */
function parseRatingSubmission(array $input): array
{
    $rating = (int) ($input['rating'] ?? 0);

    if ($rating < RATING_MIN || $rating > RATING_MAX) {
        throw new InvalidArgumentException('Vui lòng chọn số sao từ ' . RATING_MIN . ' đến ' . RATING_MAX . '.');
    }

    $staffId = (int) ($input['staff_id'] ?? 0);

    return [
        'rating'   => $rating,
        'staff_id' => $staffId > 0 ? $staffId : null,
        'comment'  => mb_substr(trim((string) ($input['comment'] ?? '')), 0, 255),
    ];
}

/**
 * Lưu đánh giá của khách. Mỗi hóa đơn chỉ đánh giá được một lần.
 * Nếu thu ngân đã chọn nhân viên thì dùng nhân viên đó, nếu chưa thì khách phải chọn.
 *
 * @throws InvalidArgumentException khi token sai, đã đánh giá, hoặc thiếu nhân viên
 */
function submitRating(PDO $pdo, string $token, array $submission): void
{
    $link = findRatingByToken($pdo, $token);

    if ($link === null) {
        throw new InvalidArgumentException('Liên kết đánh giá không hợp lệ.');
    }

    if ($link['rating'] !== null) {
        throw new InvalidArgumentException('Hóa đơn này đã được đánh giá rồi. Cảm ơn quý khách!');
    }

    $staffId = $link['staff_id'] ?? $submission['staff_id'];

    if ($staffId === null || !isActiveWaiter($pdo, $staffId)) {
        throw new InvalidArgumentException('Vui lòng chọn nhân viên phục vụ bạn.');
    }

    $stmt = $pdo->prepare("
        UPDATE `service_ratings`
        SET `staff_id` = ?, `rating` = ?, `comment` = ?, `rated_at` = ?
        WHERE `token` = ? AND `rating` IS NULL
    ");
    $stmt->execute([
        $staffId,
        $submission['rating'],
        $submission['comment'] === '' ? null : $submission['comment'],
        currentTimeForDb(),
        $token,
    ]);

    if ($stmt->rowCount() !== 1) {
        throw new InvalidArgumentException('Hóa đơn này đã được đánh giá rồi. Cảm ơn quý khách!');
    }
}

function renderStars(int $rating): string
{
    return str_repeat('★', $rating) . str_repeat('☆', RATING_MAX - $rating);
}

/**
 * Báo cáo tổng hợp đánh giá nhân viên phục vụ cho Admin / Quản lý ca.
 */
function fetchServiceRatingsReport(
    PDO $pdo,
    string $startDate,
    string $endDate,
    int $staffFilter = 0,
    int $starFilter = 0
): array {
    $start = $startDate . ' 00:00:00';
    $end   = (new DateTimeImmutable($endDate, new DateTimeZone('Asia/Ho_Chi_Minh')))
        ->modify('+1 day')
        ->format('Y-m-d 00:00:00');

    // 1. Danh sách nhân viên có thể lọc (tất cả staff active hoặc đã từng có rating)
    $staffOptions = $pdo->query("
        SELECT DISTINCT u.`id`, u.`fullname`, u.`employee_code`
        FROM `users` u
        LEFT JOIN `service_ratings` r ON r.`staff_id` = u.`id` AND r.`rating` IS NOT NULL
        WHERE (u.`role` = 'staff' AND u.`status` = 'active') OR r.`id` IS NOT NULL
        ORDER BY u.`fullname` ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    // 2. Tổng hợp theo nhân viên trong khoảng ngày
    $staffWhere  = ['r.`rating` IS NOT NULL', 'r.`rated_at` >= ?', 'r.`rated_at` < ?'];
    $staffParams = [$start, $end];
    if ($staffFilter > 0) {
        $staffWhere[]  = 'r.`staff_id` = ?';
        $staffParams[] = $staffFilter;
    }

    $staffStmt = $pdo->prepare("
        SELECT
            COALESCE(r.`staff_id`, 0) AS `staff_id`,
            u.`fullname` AS `staff_name`,
            u.`employee_code` AS `employee_code`,
            COUNT(*) AS `rating_count`,
            ROUND(AVG(r.`rating`), 2) AS `avg_rating`,
            SUM(CASE WHEN r.`rating` = 5 THEN 1 ELSE 0 END) AS `s5`,
            SUM(CASE WHEN r.`rating` = 4 THEN 1 ELSE 0 END) AS `s4`,
            SUM(CASE WHEN r.`rating` = 3 THEN 1 ELSE 0 END) AS `s3`,
            SUM(CASE WHEN r.`rating` = 2 THEN 1 ELSE 0 END) AS `s2`,
            SUM(CASE WHEN r.`rating` = 1 THEN 1 ELSE 0 END) AS `s1`,
            SUM(CASE WHEN r.`comment` IS NOT NULL AND TRIM(r.`comment`) <> '' THEN 1 ELSE 0 END) AS `comment_count`
        FROM `service_ratings` r
        LEFT JOIN `users` u ON u.`id` = r.`staff_id`
        WHERE " . implode(' AND ', $staffWhere) . "
        GROUP BY COALESCE(r.`staff_id`, 0), u.`fullname`, u.`employee_code`
        ORDER BY `avg_rating` DESC, `rating_count` DESC, u.`fullname` ASC
    ");
    $staffStmt->execute($staffParams);
    $staffRaw = $staffStmt->fetchAll(PDO::FETCH_ASSOC);

    $starCounts   = [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0];
    $totalRatings = 0;
    $weightedSum  = 0.0;
    $commentCount = 0;
    $staffRows    = [];

    foreach ($staffRaw as $sr) {
        $cnt = (int) $sr['rating_count'];
        $s5  = (int) $sr['s5'];
        $s4  = (int) $sr['s4'];
        $s3  = (int) $sr['s3'];
        $s2  = (int) $sr['s2'];
        $s1  = (int) $sr['s1'];

        $starCounts[5] += $s5;
        $starCounts[4] += $s4;
        $starCounts[3] += $s3;
        $starCounts[2] += $s2;
        $starCounts[1] += $s1;
        $totalRatings  += $cnt;
        $weightedSum   += ($s5 * 5) + ($s4 * 4) + ($s3 * 3) + ($s2 * 2) + ($s1 * 1);
        $commentCount  += (int) $sr['comment_count'];

        $rawName = trim((string) ($sr['staff_name'] ?? ''));
        $rawCode = trim((string) ($sr['employee_code'] ?? ''));

        $staffRows[] = [
            'staff_id'      => (int) $sr['staff_id'],
            'staff_name'    => $rawName !== '' ? $rawName : 'Chưa gán nhân viên',
            'employee_code' => $rawCode !== '' ? $rawCode : '—',
            'rating_count'  => $cnt,
            'avg_rating'    => (float) $sr['avg_rating'],
            's5'            => $s5,
            's4'            => $s4,
            's3'            => $s3,
            's2'            => $s2,
            's1'            => $s1,
            'happy_rate'    => $cnt > 0 ? round((($s5 + $s4) / $cnt) * 100, 1) : 0.0,
        ];
    }

    // 3. Chi tiết từng lượt đánh giá (lọc thêm theo số sao nếu chọn)
    $rowWhere  = $staffWhere;
    $rowParams = $staffParams;
    if ($starFilter >= RATING_MIN && $starFilter <= RATING_MAX) {
        $rowWhere[]  = 'r.`rating` = ?';
        $rowParams[] = $starFilter;
    }

    $detailStmt = $pdo->prepare("
        SELECT
            r.`id`,
            r.`invoice_id`,
            r.`staff_id`,
            r.`rating`,
            r.`comment`,
            r.`rated_at`,
            v.`order_id`,
            v.`table_code`,
            u.`fullname` AS `staff_name`
        FROM `service_ratings` r
        JOIN `invoices` v ON v.`id` = r.`invoice_id`
        LEFT JOIN `users` u ON u.`id` = r.`staff_id`
        WHERE " . implode(' AND ', $rowWhere) . "
        ORDER BY r.`rated_at` DESC, r.`id` DESC
        LIMIT 200
    ");
    $detailStmt->execute($rowParams);

    $rows = array_map(static fn(array $r): array => [
        'id'           => (int) $r['id'],
        'invoice_id'   => (int) $r['invoice_id'],
        'invoice_code' => formatInvoiceCode((int) $r['order_id']),
        'table_code'   => (string) $r['table_code'],
        'staff_name'   => trim((string) ($r['staff_name'] ?? '')) !== '' ? (string) $r['staff_name'] : 'Chưa gán nhân viên',
        'rating'       => (int) $r['rating'],
        'comment'      => (string) ($r['comment'] ?? ''),
        'rated_at'     => (string) $r['rated_at'],
    ], $detailStmt->fetchAll(PDO::FETCH_ASSOC));

    return [
        'start_date'    => $startDate,
        'end_date'      => $endDate,
        'staff_options' => $staffOptions,
        'summary'       => [
            'total_ratings'   => $totalRatings,
            'avg_rating'      => $totalRatings > 0 ? round($weightedSum / $totalRatings, 2) : 0.0,
            'five_star_count' => $starCounts[5],
            'five_star_rate'  => $totalRatings > 0 ? round(($starCounts[5] / $totalRatings) * 100, 1) : 0.0,
            'low_star_count'  => $starCounts[1] + $starCounts[2],
            'comment_count'   => $commentCount,
            'star_counts'     => $starCounts,
        ],
        'staff_rows'    => $staffRows,
        'rows'          => $rows,
    ];
}
