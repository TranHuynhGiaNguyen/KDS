<?php

declare(strict_types=1);

require_once __DIR__ . '/attendance.php';

const SCHEDULE_TIMELINE_START_HOUR = 8;
const SCHEDULE_TIMELINE_END_HOUR   = 24;
const SCHEDULE_MIN_MINUTE          = 360;  // 06:00
const SCHEDULE_MAX_MINUTE          = 1440; // 24:00 (00:00)
const SCHEDULE_MIN_DURATION        = 30;
const SCHEDULE_ALLOWED_AREAS       = ['QL', 'BOH', 'FOH'];
const SCHEDULE_ALLOWED_SHIFT_TYPES = ['FT', 'PT'];
const SCHEDULE_ALLOWED_ROLES       = ['admin', 'shift_manager', 'staff', 'kitchen'];
const SCHEDULE_MANAGER_ROLES       = ['admin', 'shift_manager'];

/**
 * Tự động tạo bảng lịch làm việc & định mức nhân sự theo giờ (an toàn khi gọi ngoài transaction).
 */
function ensureWorkScheduleSchema(PDO $pdo): void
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
        "CREATE TABLE IF NOT EXISTS employee_work_schedules (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id INT NOT NULL,
            work_date DATE NOT NULL,
            start_minute SMALLINT UNSIGNED NOT NULL,
            end_minute SMALLINT UNSIGNED NOT NULL,
            area VARCHAR(16) NOT NULL DEFAULT 'FOH',
            position_label VARCHAR(80) NOT NULL DEFAULT '',
            shift_type VARCHAR(16) NOT NULL DEFAULT 'FT',
            shift_name VARCHAR(60) NOT NULL DEFAULT '',
            note VARCHAR(255) NOT NULL DEFAULT '',
            created_by INT DEFAULT NULL,
            updated_by INT DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_work_sched_date (work_date),
            KEY idx_work_sched_user_date (user_id, work_date),
            CONSTRAINT fk_work_sched_user
                FOREIGN KEY (user_id)
                REFERENCES users(id)
                ON DELETE CASCADE,
            CONSTRAINT chk_work_sched_minutes
                CHECK (
                    start_minute >= 360
                    AND end_minute <= 1440
                    AND end_minute > start_minute
                )
        ) ENGINE=InnoDB
          DEFAULT CHARSET=utf8mb4
          COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS schedule_coverage_targets (
            area VARCHAR(16) NOT NULL,
            hour_slot TINYINT UNSIGNED NOT NULL,
            target_count TINYINT UNSIGNED NOT NULL DEFAULT 1,
            updated_by INT DEFAULT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (area, hour_slot)
        ) ENGINE=InnoDB
          DEFAULT CHARSET=utf8mb4
          COLLATE=utf8mb4_unicode_ci"
    );

    $ensuredKeys[$cacheKey] = true;
}

function scheduleTodayDate(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh')))->format('Y-m-d');
}

function scheduleValidateDate(string $date): string
{
    $trimmed = trim($date);
    $parsed  = DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed);
    if (!$parsed || $parsed->format('Y-m-d') !== $trimmed) {
        throw new AttendanceException('Ngày làm việc không hợp lệ (định dạng YYYY-MM-DD).');
    }

    return $trimmed;
}

function scheduleDefaultAreaForRole(string $role): string
{
    if (in_array($role, SCHEDULE_MANAGER_ROLES, true)) {
        return 'QL';
    }
    if ($role === 'kitchen') {
        return 'BOH';
    }
    return 'FOH';
}

function scheduleDefaultPositionForRole(string $role): string
{
    switch ($role) {
        case 'admin':
            return 'Quản trị viên';
        case 'shift_manager':
            return 'Quản lý ca';
        case 'kitchen':
            return 'Bếp KDS';
        case 'staff':
            return 'Phục vụ';
        default:
            return 'Nhân viên';
    }
}

function scheduleAreaOrder(string $area): int
{
    switch ($area) {
        case 'QL':
            return 1;
        case 'BOH':
            return 2;
        case 'FOH':
        default:
            return 3;
    }
}

function scheduleFormatMinute(int $minute, bool $endOfDayAsMidnight = true): string
{
    if ($minute >= 1440) {
        return $endOfDayAsMidnight ? '00:00' : '24:00';
    }
    $h = intdiv(max(0, $minute), 60);
    $m = max(0, $minute) % 60;
    return sprintf('%02d:%02d', $h, $m);
}

function scheduleParseTimeMinute(string $raw, bool $isEndTime = false): int
{
    $clean = trim($raw);
    if ($clean === '') {
        throw new AttendanceException('Vui lòng nhập đầy đủ giờ bắt đầu và giờ kết thúc.');
    }

    if ($clean === '24:00' || $clean === '24:00:00') {
        if (!$isEndTime) {
            throw new AttendanceException('Giờ bắt đầu không được là 24:00.');
        }
        return 1440;
    }

    if (!preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', $clean, $m)) {
        throw new AttendanceException('Định dạng giờ không hợp lệ: ' . $clean);
    }

    $hour = (int) $m[1];
    $min  = (int) $m[2];
    if ($hour > 23 || $min > 59) {
        throw new AttendanceException('Giá trị giờ/phút không hợp lệ.');
    }

    $total = $hour * 60 + $min;
    if ($isEndTime && $total === 0) {
        return 1440; // Kết thúc 00:00 cuối ngày = 24:00
    }

    return $total;
}

function scheduleValidateMinuteRange(int $startMin, int $endMin): void
{
    if ($startMin < SCHEDULE_MIN_MINUTE || $startMin >= SCHEDULE_MAX_MINUTE) {
        throw new AttendanceException('Giờ bắt đầu ca phải trong khoảng 06:00 đến 23:30.');
    }
    if ($endMin <= $startMin || $endMin > SCHEDULE_MAX_MINUTE) {
        throw new AttendanceException('Giờ kết thúc ca phải sau giờ bắt đầu và tối đa 00:00 (24:00).');
    }
    if (($endMin - $startMin) < SCHEDULE_MIN_DURATION) {
        throw new AttendanceException('Mỗi ca làm việc tối thiểu ' . SCHEDULE_MIN_DURATION . ' phút.');
    }
}

function scheduleDefaultShiftName(int $startMin, int $endMin): string
{
    if ($endMin - $startMin >= 540) {
        return 'Ca dài';
    }
    if ($startMin < 660 && $endMin <= 960) {
        return 'Ca sáng';
    }
    if ($startMin >= 600 && $startMin < 810 && $endMin <= 960) {
        return 'Ca trưa';
    }
    if ($startMin >= 810 && $endMin <= 1140) {
        return 'Ca chiều';
    }
    if ($startMin >= 960) {
        return 'Ca tối';
    }
    return 'Ca linh hoạt';
}

function scheduleRequireActiveViewer(PDO $pdo, int $userId): array
{
    $stmt = $pdo->prepare(
        "SELECT id, employee_code, fullname, role, status
         FROM users
         WHERE id = ?
         LIMIT 1"
    );
    $stmt->execute([$userId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (
        !$user ||
        ($user['status'] ?? '') !== 'active' ||
        !in_array((string) ($user['role'] ?? ''), SCHEDULE_ALLOWED_ROLES, true)
    ) {
        throw new AttendanceException('Tài khoản không có quyền xem lịch làm việc.');
    }

    return $user;
}

function scheduleRequireManager(PDO $pdo, int $actorId): array
{
    $user = scheduleRequireActiveViewer($pdo, $actorId);
    if (!in_array((string) $user['role'], SCHEDULE_MANAGER_ROLES, true)) {
        throw new AttendanceException('Chỉ Quản trị viên hoặc Quản lý ca mới được phép chỉnh sửa lịch làm việc.');
    }
    return $user;
}

function scheduleDefaultTargets(): array
{
    $targets = ['BOH' => [], 'FOH' => []];
    for ($h = SCHEDULE_TIMELINE_START_HOUR; $h < SCHEDULE_TIMELINE_END_HOUR; $h++) {
        $isPeak = ($h >= 11 && $h <= 14) || ($h >= 17 && $h <= 22);
        $defaultCount = $isPeak ? 2 : 1;
        $targets['BOH'][$h] = $defaultCount;
        $targets['FOH'][$h] = $defaultCount;
    }
    return $targets;
}

function scheduleLoadTargets(PDO $pdo): array
{
    ensureWorkScheduleSchema($pdo);
    $targets = scheduleDefaultTargets();

    $rows = $pdo->query("SELECT area, hour_slot, target_count FROM schedule_coverage_targets")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        $area = (string) ($r['area'] ?? '');
        $hour = (int) ($r['hour_slot'] ?? -1);
        if (isset($targets[$area]) && isset($targets[$area][$hour])) {
            $targets[$area][$hour] = max(0, (int) $r['target_count']);
        }
    }

    return $targets;
}

function scheduleWeekDaysMeta(string $anchorDate): array
{
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $anchorDate, new DateTimeZone('Asia/Ho_Chi_Minh'));
    $isoDay = (int) $dt->format('N'); // 1 (Mon) .. 7 (Sun)
    $monday = $dt->modify('-' . ($isoDay - 1) . ' days');

    $shortLabels = [1 => 'T2', 2 => 'T3', 3 => 'T4', 4 => 'T5', 5 => 'T6', 6 => 'T7', 7 => 'CN'];
    $fullLabels  = [
        1 => 'Thứ 2', 2 => 'Thứ 3', 3 => 'Thứ 4', 4 => 'Thứ 5',
        5 => 'Thứ 6', 6 => 'Thứ 7', 7 => 'Chủ nhật',
    ];

    $days = [];
    for ($i = 0; $i < 7; $i++) {
        $cur = $monday->modify('+' . $i . ' days');
        $n   = (int) $cur->format('N');
        $days[] = [
            'date'        => $cur->format('Y-m-d'),
            'short_label' => $shortLabels[$n],
            'full_label'  => $fullLabels[$n],
            'day_month'   => $cur->format('d/m'),
        ];
    }

    return [
        'week_start'  => $monday->format('Y-m-d'),
        'week_end'    => $monday->modify('+6 days')->format('Y-m-d'),
        'week_number' => (int) $monday->format('W'),
        'days'        => $days,
    ];
}

function scheduleAssertNoOverlap(
    PDO $pdo,
    int $userId,
    string $workDate,
    int $startMin,
    int $endMin,
    int $excludeShiftId = 0
): void {
    $sql = "SELECT id, start_minute, end_minute
            FROM employee_work_schedules
            WHERE user_id = ?
              AND work_date = ?
              AND start_minute < ?
              AND end_minute > ?";
    $params = [$userId, $workDate, $endMin, $startMin];

    if ($excludeShiftId > 0) {
        $sql .= " AND id <> ?";
        $params[] = $excludeShiftId;
    }

    $sql .= $pdo->inTransaction() ? " LIMIT 1 FOR UPDATE" : " LIMIT 1";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $conflict = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($conflict) {
        $from = scheduleFormatMinute((int) $conflict['start_minute'], false);
        $to   = scheduleFormatMinute((int) $conflict['end_minute'], true);
        throw new AttendanceException("Nhân viên đã có ca làm việc trùng khung giờ ({$from}–{$to}) trong ngày này.");
    }
}

function scheduleNormalizeShiftRow(array $row): array
{
    $startMin = (int) $row['start_minute'];
    $endMin   = (int) $row['end_minute'];
    return [
        'id'             => (int) $row['id'],
        'user_id'        => (int) $row['user_id'],
        'work_date'      => (string) $row['work_date'],
        'start_minute'   => $startMin,
        'end_minute'     => $endMin,
        'start_time'     => scheduleFormatMinute($startMin, false),
        'end_time'       => scheduleFormatMinute($endMin, true),
        'end_time_input' => scheduleFormatMinute($endMin, false),
        'time_range'     => scheduleFormatMinute($startMin, false) . '-' . scheduleFormatMinute($endMin, true),
        'duration_hours' => round(($endMin - $startMin) / 60, 2),
        'area'           => (string) $row['area'],
        'position_label' => (string) $row['position_label'],
        'shift_type'     => (string) $row['shift_type'],
        'shift_name'     => (string) $row['shift_name'],
        'note'           => (string) $row['note'],
    ];
}

function scheduleComputeHourlyCoverage(array $shifts, array $targets, string $date): array
{
    $hours = [];
    for ($h = SCHEDULE_TIMELINE_START_HOUR; $h < SCHEDULE_TIMELINE_END_HOUR; $h++) {
        $slotStart = $h * 60;
        $slotEnd   = ($h + 1) * 60;
        $bohCount  = 0;
        $fohCount  = 0;
        $qlCount   = 0;

        foreach ($shifts as $s) {
            if ($s['work_date'] !== $date) {
                continue;
            }
            if ($s['start_minute'] < $slotEnd && $s['end_minute'] > $slotStart) {
                if ($s['area'] === 'BOH') {
                    $bohCount++;
                } elseif ($s['area'] === 'FOH') {
                    $fohCount++;
                } elseif ($s['area'] === 'QL') {
                    $qlCount++;
                }
            }
        }

        $bohTarget = (int) ($targets['BOH'][$h] ?? 1);
        $fohTarget = (int) ($targets['FOH'][$h] ?? 1);
        $bohDiff   = $bohCount - $bohTarget;
        $fohDiff   = $fohCount - $fohTarget;

        $hours[] = [
            'hour'        => $h,
            'label'       => sprintf('%02dh', $h),
            'BOH'         => [
                'scheduled' => $bohCount,
                'target'    => $bohTarget,
                'diff'      => $bohDiff,
                'text'      => $bohDiff === 0 ? '✓' : ($bohDiff > 0 ? '+' . $bohDiff : (string) $bohDiff),
                'status'    => $bohDiff < 0 ? 'short' : ($bohDiff === 0 ? 'exact' : 'over'),
            ],
            'FOH'         => [
                'scheduled' => $fohCount,
                'target'    => $fohTarget,
                'diff'      => $fohDiff,
                'text'      => $fohDiff === 0 ? '✓' : ($fohDiff > 0 ? '+' . $fohDiff : (string) $fohDiff),
                'status'    => $fohDiff < 0 ? 'short' : ($fohDiff === 0 ? 'exact' : 'over'),
            ],
            'QL'          => $qlCount,
        ];
    }

    return $hours;
}

/**
 * Lấy dữ liệu hiển thị lịch làm việc theo ngày hoặc tuần (tất cả role active đều xem được).
 */
function scheduleGetViewData(PDO $pdo, int $viewerId, string $mode = 'day', string $date = ''): array
{
    ensureWorkScheduleSchema($pdo);
    $viewer    = scheduleRequireActiveViewer($pdo, $viewerId);
    $cleanMode = $mode === 'week' ? 'week' : 'day';
    $anchor    = $date !== '' ? scheduleValidateDate($date) : scheduleTodayDate();
    $weekMeta  = scheduleWeekDaysMeta($anchor);

    $rangeFrom = $cleanMode === 'week' ? $weekMeta['week_start'] : $anchor;
    $rangeTo   = $cleanMode === 'week' ? $weekMeta['week_end'] : $anchor;

    $empRows = $pdo->query(
        "SELECT id, employee_code, fullname, role
         FROM users
         WHERE status = 'active'
           AND role IN ('admin', 'shift_manager', 'kitchen', 'staff')
         ORDER BY CHAR_LENGTH(employee_code), employee_code, id"
    )->fetchAll(PDO::FETCH_ASSOC);

    $shiftStmt = $pdo->prepare(
        "SELECT id, user_id, work_date, start_minute, end_minute,
                area, position_label, shift_type, shift_name, note
         FROM employee_work_schedules
         WHERE work_date >= ? AND work_date <= ?
         ORDER BY work_date ASC, start_minute ASC, id ASC"
    );
    $shiftStmt->execute([$rangeFrom, $rangeTo]);
    $rawShifts = $shiftStmt->fetchAll(PDO::FETCH_ASSOC);

    $shifts          = [];
    $empPrimaryMeta  = [];
    $myShifts        = 0;
    $myMinutes       = 0;
    $totalMinutes    = 0;
    $scheduledUsers  = [];

    foreach ($rawShifts as $row) {
        $norm = scheduleNormalizeShiftRow($row);
        $shifts[] = $norm;

        $uid = $norm['user_id'];
        $dur = $norm['end_minute'] - $norm['start_minute'];
        $totalMinutes += $dur;
        $scheduledUsers[$uid] = true;

        if ($uid === $viewerId) {
            $myShifts++;
            $myMinutes += $dur;
        }

        if (!isset($empPrimaryMeta[$uid])) {
            $empPrimaryMeta[$uid] = [
                'area'           => $norm['area'],
                'position_label' => $norm['position_label'],
                'shift_type'     => $norm['shift_type'],
            ];
        }
    }

    $employees = [];
    foreach ($empRows as $emp) {
        $uid        = (int) $emp['id'];
        $role       = (string) $emp['role'];
        $meta       = $empPrimaryMeta[$uid] ?? null;
        $area       = $meta['area'] ?? scheduleDefaultAreaForRole($role);
        $posLabel   = ($meta && $meta['position_label'] !== '') ? $meta['position_label'] : scheduleDefaultPositionForRole($role);
        $shiftType  = $meta['shift_type'] ?? ($role === 'staff' ? 'PT' : 'FT');

        $employees[] = [
            'id'             => $uid,
            'employee_code'  => (string) ($emp['employee_code'] ?? ''),
            'fullname'       => (string) $emp['fullname'],
            'role'           => $role,
            'area'           => $area,
            'area_order'     => scheduleAreaOrder($area),
            'position_label' => $posLabel,
            'shift_type'     => $shiftType,
            'is_me'          => $uid === $viewerId,
        ];
    }

    usort($employees, static function (array $a, array $b): int {
        if ($a['area_order'] !== $b['area_order']) {
            return $a['area_order'] <=> $b['area_order'];
        }
        return strnatcasecmp($a['employee_code'] . ' ' . $a['fullname'], $b['employee_code'] . ' ' . $b['fullname']);
    });

    $targets  = scheduleLoadTargets($pdo);
    $coverage = $cleanMode === 'day' ? scheduleComputeHourlyCoverage($shifts, $targets, $anchor) : [];

    $dailyHeadcounts = [];
    if ($cleanMode === 'week') {
        foreach ($weekMeta['days'] as $dayInfo) {
            $d = $dayInfo['date'];
            $perArea = ['QL' => [], 'BOH' => [], 'FOH' => []];
            $dayShiftCount = 0;
            foreach ($shifts as $s) {
                if ($s['work_date'] !== $d) {
                    continue;
                }
                $dayShiftCount++;
                $perArea[$s['area']][$s['user_id']] = true;
            }
            $dailyHeadcounts[$d] = [
                'shifts' => $dayShiftCount,
                'QL'     => count($perArea['QL']),
                'BOH'    => count($perArea['BOH']),
                'FOH'    => count($perArea['FOH']),
            ];
        }
    }

    return [
        'mode'             => $cleanMode,
        'date'             => $anchor,
        'today'            => scheduleTodayDate(),
        'week_start'       => $weekMeta['week_start'],
        'week_end'         => $weekMeta['week_end'],
        'week_number'      => $weekMeta['week_number'],
        'days'             => $weekMeta['days'],
        'can_manage'       => in_array((string) $viewer['role'], SCHEDULE_MANAGER_ROLES, true),
        'current_user_id'  => $viewerId,
        'current_role'     => (string) $viewer['role'],
        'employees'        => $employees,
        'shifts'           => $shifts,
        'coverage'         => $coverage,
        'daily_headcounts' => $dailyHeadcounts,
        'targets'          => $targets,
        'summary'          => [
            'total_shifts'         => count($shifts),
            'total_hours'          => round($totalMinutes / 60, 1),
            'my_shifts'            => $myShifts,
            'my_hours'             => round($myMinutes / 60, 1),
            'scheduled_staff_count'=> count($scheduledUsers),
        ],
    ];
}

function scheduleCreateShift(PDO $pdo, int $actorId, array $input): array
{
    ensureWorkScheduleSchema($pdo);
    scheduleRequireManager($pdo, $actorId);

    $userId   = (int) ($input['user_id'] ?? 0);
    $workDate = scheduleValidateDate((string) ($input['work_date'] ?? ''));

    $startMin = isset($input['start_minute'])
        ? (int) $input['start_minute']
        : scheduleParseTimeMinute((string) ($input['start_time'] ?? ''), false);
    $endMin   = isset($input['end_minute'])
        ? (int) $input['end_minute']
        : scheduleParseTimeMinute((string) ($input['end_time'] ?? ''), true);
    scheduleValidateMinuteRange($startMin, $endMin);

    $empStmt = $pdo->prepare(
        "SELECT id, fullname, role, status
         FROM users
         WHERE id = ?
         LIMIT 1"
    );
    $empStmt->execute([$userId]);
    $emp = $empStmt->fetch(PDO::FETCH_ASSOC);
    if (!$emp || ($emp['status'] ?? '') !== 'active') {
        throw new AttendanceException('Nhân viên được phân ca không tồn tại hoặc đã khóa.');
    }

    $areaRaw  = strtoupper(trim((string) ($input['area'] ?? '')));
    $area     = in_array($areaRaw, SCHEDULE_ALLOWED_AREAS, true)
        ? $areaRaw
        : scheduleDefaultAreaForRole((string) $emp['role']);

    $typeRaw   = strtoupper(trim((string) ($input['shift_type'] ?? 'FT')));
    $shiftType = in_array($typeRaw, SCHEDULE_ALLOWED_SHIFT_TYPES, true) ? $typeRaw : 'FT';

    $posLabel  = trim((string) ($input['position_label'] ?? ''));
    if ($posLabel === '') {
        $posLabel = scheduleDefaultPositionForRole((string) $emp['role']);
    }
    $posLabel = mb_substr($posLabel, 0, 80, 'UTF-8');

    $shiftName = trim((string) ($input['shift_name'] ?? ''));
    if ($shiftName === '') {
        $shiftName = scheduleDefaultShiftName($startMin, $endMin);
    }
    $shiftName = mb_substr($shiftName, 0, 60, 'UTF-8');
    $note      = mb_substr(trim((string) ($input['note'] ?? '')), 0, 255, 'UTF-8');

    $pdo->beginTransaction();
    try {
        scheduleAssertNoOverlap($pdo, $userId, $workDate, $startMin, $endMin);

        $ins = $pdo->prepare(
            "INSERT INTO employee_work_schedules
                (user_id, work_date, start_minute, end_minute, area, position_label, shift_type, shift_name, note, created_by, updated_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $ins->execute([
            $userId,
            $workDate,
            $startMin,
            $endMin,
            $area,
            $posLabel,
            $shiftType,
            $shiftName,
            $note,
            $actorId,
            $actorId,
        ]);
        $newId = (int) $pdo->lastInsertId();
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    $fetch = $pdo->prepare("SELECT * FROM employee_work_schedules WHERE id = ?");
    $fetch->execute([$newId]);
    return scheduleNormalizeShiftRow($fetch->fetch(PDO::FETCH_ASSOC));
}

function scheduleCreateBatchShifts(PDO $pdo, int $actorId, array $dates, array $input): array
{
    ensureWorkScheduleSchema($pdo);
    scheduleRequireManager($pdo, $actorId);

    $cleanDates = [];
    foreach ($dates as $d) {
        $valid = scheduleValidateDate((string) $d);
        $cleanDates[$valid] = true;
    }
    $uniqueDates = array_keys($cleanDates);
    if ($uniqueDates === []) {
        throw new AttendanceException('Vui lòng chọn ít nhất 1 ngày để phân ca.');
    }

    $created = [];
    foreach ($uniqueDates as $d) {
        $created[] = scheduleCreateShift($pdo, $actorId, array_merge($input, ['work_date' => $d]));
    }
    return ['created' => $created, 'count' => count($created)];
}

function scheduleUpdateShift(PDO $pdo, int $actorId, int $shiftId, array $input): array
{
    ensureWorkScheduleSchema($pdo);
    scheduleRequireManager($pdo, $actorId);

    if ($shiftId <= 0) {
        throw new AttendanceException('Mã ca làm việc không hợp lệ.');
    }

    $pdo->beginTransaction();
    try {
        $curStmt = $pdo->prepare("SELECT * FROM employee_work_schedules WHERE id = ? FOR UPDATE");
        $curStmt->execute([$shiftId]);
        $cur = $curStmt->fetch(PDO::FETCH_ASSOC);
        if (!$cur) {
            throw new AttendanceException('Không tìm thấy ca làm việc cần cập nhật.');
        }

        $userId   = isset($input['user_id']) && (int) $input['user_id'] > 0 ? (int) $input['user_id'] : (int) $cur['user_id'];
        $workDate = isset($input['work_date']) && trim((string) $input['work_date']) !== ''
            ? scheduleValidateDate((string) $input['work_date'])
            : (string) $cur['work_date'];

        $startMin = isset($input['start_minute'])
            ? (int) $input['start_minute']
            : (isset($input['start_time']) ? scheduleParseTimeMinute((string) $input['start_time'], false) : (int) $cur['start_minute']);

        $endMin = isset($input['end_minute'])
            ? (int) $input['end_minute']
            : (isset($input['end_time']) ? scheduleParseTimeMinute((string) $input['end_time'], true) : (int) $cur['end_minute']);

        scheduleValidateMinuteRange($startMin, $endMin);

        $area = (string) $cur['area'];
        if (isset($input['area']) && trim((string) $input['area']) !== '') {
            $areaRaw = strtoupper(trim((string) $input['area']));
            if (in_array($areaRaw, SCHEDULE_ALLOWED_AREAS, true)) {
                $area = $areaRaw;
            }
        }

        $shiftType = (string) $cur['shift_type'];
        if (isset($input['shift_type']) && trim((string) $input['shift_type']) !== '') {
            $typeRaw = strtoupper(trim((string) $input['shift_type']));
            if (in_array($typeRaw, SCHEDULE_ALLOWED_SHIFT_TYPES, true)) {
                $shiftType = $typeRaw;
            }
        }

        $posLabel  = array_key_exists('position_label', $input)
            ? mb_substr(trim((string) $input['position_label']), 0, 80, 'UTF-8')
            : (string) $cur['position_label'];
        $shiftName = array_key_exists('shift_name', $input)
            ? mb_substr(trim((string) $input['shift_name']), 0, 60, 'UTF-8')
            : (string) $cur['shift_name'];
        if ($shiftName === '') {
            $shiftName = scheduleDefaultShiftName($startMin, $endMin);
        }
        $note = array_key_exists('note', $input)
            ? mb_substr(trim((string) $input['note']), 0, 255, 'UTF-8')
            : (string) $cur['note'];

        scheduleAssertNoOverlap($pdo, $userId, $workDate, $startMin, $endMin, $shiftId);

        $upd = $pdo->prepare(
            "UPDATE employee_work_schedules
             SET user_id = ?, work_date = ?, start_minute = ?, end_minute = ?,
                 area = ?, position_label = ?, shift_type = ?, shift_name = ?, note = ?, updated_by = ?
             WHERE id = ?"
        );
        $upd->execute([
            $userId,
            $workDate,
            $startMin,
            $endMin,
            $area,
            $posLabel,
            $shiftType,
            $shiftName,
            $note,
            $actorId,
            $shiftId,
        ]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    $fetch = $pdo->prepare("SELECT * FROM employee_work_schedules WHERE id = ?");
    $fetch->execute([$shiftId]);
    return scheduleNormalizeShiftRow($fetch->fetch(PDO::FETCH_ASSOC));
}

function scheduleDeleteShift(PDO $pdo, int $actorId, int $shiftId): array
{
    ensureWorkScheduleSchema($pdo);
    scheduleRequireManager($pdo, $actorId);

    if ($shiftId <= 0) {
        throw new AttendanceException('Mã ca làm việc không hợp lệ.');
    }

    $stmt = $pdo->prepare("DELETE FROM employee_work_schedules WHERE id = ?");
    $stmt->execute([$shiftId]);
    if ($stmt->rowCount() < 1) {
        throw new AttendanceException('Không tìm thấy ca làm việc để xóa.');
    }

    return ['deleted_id' => $shiftId];
}

function scheduleCopyPrevious(PDO $pdo, int $actorId, string $mode, string $targetDate): array
{
    ensureWorkScheduleSchema($pdo);
    scheduleRequireManager($pdo, $actorId);

    $cleanMode = $mode === 'week' ? 'week' : 'day';
    $target    = scheduleValidateDate($targetDate);

    if ($cleanMode === 'day') {
        $srcDate = DateTimeImmutable::createFromFormat('!Y-m-d', $target)->modify('-1 day')->format('Y-m-d');
        $srcStmt = $pdo->prepare("SELECT * FROM employee_work_schedules WHERE work_date = ? ORDER BY start_minute ASC");
        $srcStmt->execute([$srcDate]);
        $sources = $srcStmt->fetchAll(PDO::FETCH_ASSOC);
        $offsetDays = 1;
    } else {
        $weekMeta = scheduleWeekDaysMeta($target);
        $prevStart = DateTimeImmutable::createFromFormat('!Y-m-d', $weekMeta['week_start'])->modify('-7 days')->format('Y-m-d');
        $prevEnd   = DateTimeImmutable::createFromFormat('!Y-m-d', $weekMeta['week_end'])->modify('-7 days')->format('Y-m-d');
        $srcStmt = $pdo->prepare("SELECT * FROM employee_work_schedules WHERE work_date >= ? AND work_date <= ? ORDER BY work_date ASC, start_minute ASC");
        $srcStmt->execute([$prevStart, $prevEnd]);
        $sources = $srcStmt->fetchAll(PDO::FETCH_ASSOC);
        $offsetDays = 7;
    }

    if ($sources === []) {
        throw new AttendanceException(
            $cleanMode === 'day'
                ? 'Ngày hôm trước chưa có lịch để sao chép.'
                : 'Tuần trước chưa có lịch để sao chép.'
        );
    }

    $copied  = 0;
    $skipped = 0;

    foreach ($sources as $src) {
        $destDate = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $src['work_date'])
            ->modify('+' . $offsetDays . ' days')
            ->format('Y-m-d');
        try {
            scheduleCreateShift($pdo, $actorId, [
                'user_id'        => (int) $src['user_id'],
                'work_date'      => $destDate,
                'start_minute'   => (int) $src['start_minute'],
                'end_minute'     => (int) $src['end_minute'],
                'area'           => (string) $src['area'],
                'position_label' => (string) $src['position_label'],
                'shift_type'     => (string) $src['shift_type'],
                'shift_name'     => (string) $src['shift_name'],
                'note'           => (string) $src['note'],
            ]);
            $copied++;
        } catch (AttendanceException $e) {
            $skipped++;
        }
    }

    return [
        'copied'  => $copied,
        'skipped' => $skipped,
    ];
}

function scheduleSaveTargets(PDO $pdo, int $actorId, array $targetsInput): array
{
    ensureWorkScheduleSchema($pdo);
    scheduleRequireManager($pdo, $actorId);

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            "INSERT INTO schedule_coverage_targets (area, hour_slot, target_count, updated_by)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                target_count = VALUES(target_count),
                updated_by   = VALUES(updated_by)"
        );

        foreach (['BOH', 'FOH'] as $area) {
            if (!isset($targetsInput[$area]) || !is_array($targetsInput[$area])) {
                continue;
            }
            for ($h = SCHEDULE_TIMELINE_START_HOUR; $h < SCHEDULE_TIMELINE_END_HOUR; $h++) {
                if (!array_key_exists((string) $h, $targetsInput[$area]) && !array_key_exists($h, $targetsInput[$area])) {
                    continue;
                }
                $val = max(0, min(30, (int) ($targetsInput[$area][$h] ?? $targetsInput[$area][(string) $h] ?? 1)));
                $stmt->execute([$area, $h, $val, $actorId]);
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return scheduleLoadTargets($pdo);
}

function scheduleGetUserShiftsForDate(PDO $pdo, int $userId, string $date = ''): array
{
    ensureWorkScheduleSchema($pdo);
    $cleanDate = $date !== '' ? scheduleValidateDate($date) : scheduleTodayDate();

    $stmt = $pdo->prepare(
        "SELECT id, user_id, work_date, start_minute, end_minute, area, position_label, shift_type, shift_name, note
         FROM employee_work_schedules
         WHERE user_id = ? AND work_date = ?
         ORDER BY start_minute ASC"
    );
    $stmt->execute([$userId, $cleanDate]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    return array_map('scheduleNormalizeShiftRow', $rows);
}
