<?php

declare(strict_types=1);

require_once __DIR__ . '/attendance-management.php';
require_once __DIR__ . '/../warehouse/vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Chuyển vai trò sang tiếng Việt.
 */
function attendanceExportRole(string $role): string
{
    return [
        'admin' => 'Quản trị viên',
        'shift_manager' => 'Quản lý ca',
        'staff' => 'Phục vụ',
        'kitchen' => 'Bếp KDS'
    ][$role] ?? $role;
}

/**
 * Tạo bảng Excel và định dạng.
 */
function attendanceExportTable(
    Worksheet $sheet,
    string $title,
    string $period,
    array $headers,
    array $rows,
    array $durationColumns = []
): void {
    $lastCol = Coordinate::stringFromColumnIndex(
        count($headers)
    );

    $sheet->mergeCells("A1:{$lastCol}1");
    $sheet->setCellValue('A1', $title);

    $sheet->getStyle("A1:{$lastCol}1")
        ->getFont()
        ->setName('Calibri')
        ->setBold(true)
        ->setSize(18)
        ->getColor()
        ->setARGB('FFC2410C');

    $sheet->getRowDimension(1)->setRowHeight(30);

    $sheet->mergeCells("A2:{$lastCol}2");

    $sheet->setCellValueExplicit(
        'A2',
        $period,
        DataType::TYPE_STRING
    );

    $sheet->fromArray($headers, null, 'A4');

    $sheet->getStyle("A4:{$lastCol}4")
        ->applyFromArray([
            'font' => [
                'bold' => true,
                'color' => ['argb' => 'FFFFFFFF']
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['argb' => 'FFEA580C']
            ]
        ]);

    $sheet->getRowDimension(4)->setRowHeight(25);

    $rowNumber = 5;

    foreach ($rows as $row) {
        foreach ($row as $index => $value) {
            $column = Coordinate::stringFromColumnIndex(
                $index + 1
            );

            $cell = $column . $rowNumber;

            if ($value === null) {
                continue;
            }

            if (is_int($value) || is_float($value)) {
                $sheet->setCellValue($cell, $value);
            } else {
                // Không cho chuỗi người dùng trở thành công thức.
                $sheet->setCellValueExplicit(
                    $cell,
                    (string) $value,
                    DataType::TYPE_STRING
                );
            }
        }

        if ($rowNumber % 2 === 0) {
            $sheet->getStyle(
                "A{$rowNumber}:{$lastCol}{$rowNumber}"
            )->getFill()
                ->setFillType(Fill::FILL_SOLID)
                ->getStartColor()
                ->setARGB('FFFFF7ED');
        }

        $rowNumber++;
    }

    $lastRow = max(4, $rowNumber - 1);

    $sheet->getStyle("A4:{$lastCol}{$lastRow}")
        ->getBorders()
        ->getAllBorders()
        ->setBorderStyle(Border::BORDER_THIN)
        ->getColor()
        ->setARGB('FFE2E8F0');

    if ($lastRow >= 5) {
        foreach ($durationColumns as $column) {
            $sheet->getStyle(
                "{$column}5:{$column}{$lastRow}"
            )->getNumberFormat()
                ->setFormatCode('[h]:mm:ss');
        }
    }

    for ($i = 1; $i <= count($headers); $i++) {
        $column = Coordinate::stringFromColumnIndex($i);

        $sheet->getColumnDimension($column)
            ->setAutoSize(true);
    }

    $sheet->setAutoFilter("A4:{$lastCol}{$lastRow}");
    $sheet->freezePane('A5');
}

/**
 * Tạo báo cáo chấm công gồm 3 sheet.
 */
function attendanceBuildSpreadsheet(
    PDO $pdo,
    int $actorId,
    string $from,
    string $to,
    int $userId = 0,
    string $role = ''
): Spreadsheet {
    // Tận dụng kiểm tra quyền và bộ lọc hiện có.
    $report = attendanceManagerReport(
        $pdo,
        $actorId,
        $from,
        $to,
        $userId,
        $role
    );

    $overview = attendanceManagerOverview(
        $pdo,
        $actorId
    );

    $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');

    $periodStart = new DateTimeImmutable(
        $from . ' 00:00:00',
        $timezone
    );

    $periodEnd = (
        new DateTimeImmutable($to, $timezone)
    )->modify('+1 day');

    $summary = [];
    $details = [];
    $adjustments = [];

    // Bao gồm cả nhân viên chưa có ca làm việc.
    foreach ($overview['employees'] as $employee) {
        $id = (int) $employee['id'];

        if ($userId > 0 && $id !== $userId) {
            continue;
        }

        if ($role !== '' && $employee['role'] !== $role) {
            continue;
        }

        $summary[$id] = [
            'code' => $employee['employee_code'],
            'name' => $employee['fullname'],
            'role' => $employee['role'],
            'days' => [],
            'shifts' => 0,
            'completed' => 0,
            'open' => 0,
            'seconds' => 0
        ];
    }

    foreach ($report['rows'] as $item) {
        $id = (int) $item['user_id'];

        // Giữ cả lịch sử của nhân viên đã ngừng hoạt động.
        if (!isset($summary[$id])) {
            $summary[$id] = [
                'code' => $item['employee_code'],
                'name' => $item['fullname'],
                'role' => $item['role'],
                'days' => [],
                'shifts' => 0,
                'completed' => 0,
                'open' => 0,
                'seconds' => 0
            ];
        }

        $summary[$id]['shifts']++;

        $closed = $item['check_out_at'] !== null;

        if ($closed) {
            $seconds = (int) $item['worked_seconds'];

            $summary[$id]['completed']++;
            $summary[$id]['seconds'] += $seconds;

            // Tính ngày làm việc, kể cả ca qua đêm.
            $start = new DateTimeImmutable(
                $item['check_in_at'],
                $timezone
            );

            $end = new DateTimeImmutable(
                $item['check_out_at'],
                $timezone
            );

            if ($start < $periodStart) {
                $start = $periodStart;
            }

            if ($end > $periodEnd) {
                $end = $periodEnd;
            }

            while ($start < $end) {
                $summary[$id]['days'][$start->format('Y-m-d')] = true;

                $start = $start
                    ->modify('+1 day')
                    ->setTime(0, 0, 0);
            }
        } else {
            $summary[$id]['open']++;
        }

        $details[] = [
            (int) $item['id'],
            $item['employee_code'],
            $item['fullname'],
            attendanceExportRole($item['role']),
            $item['check_in_at'],
            $item['check_out_at'] ?? '',
            $closed
                ? (int) $item['worked_seconds'] / 86400
                : null,
            $closed ? 'Hoàn thành' : 'Đang làm việc'
        ];

        $history = attendanceManagerAdjustmentHistory(
            $pdo,
            $actorId,
            (int) $item['id']
        );

        foreach ($history as $entry) {
            $adjustments[] = [
                (int) $item['id'],
                $item['employee_code'],
                $item['fullname'],
                $entry['old_check_in_at'],
                $entry['old_check_out_at'] ?? '',
                $entry['new_check_in_at'],
                $entry['new_check_out_at'] ?? '',
                $entry['adjusted_by_code'],
                $entry['adjusted_by_name'] ?? '',
                $entry['reason'],
                $entry['created_at']
            ];
        }
    }

    uasort($summary, static function ($a, $b): int {
        return strnatcmp($a['code'], $b['code']);
    });

    $summaryRows = [];

    foreach ($summary as $id => $employee) {
        $summaryRows[] = [
            $employee['code'],
            $employee['name'],
            attendanceExportRole($employee['role']),
            count($employee['days']),
            $employee['shifts'],
            $employee['completed'],
            $employee['open'],
            $employee['seconds'] / 86400
        ];
    }

    $period = "Từ ngày {$from} đến ngày {$to}";

    $book = new Spreadsheet();

    $book->getProperties()
        ->setCreator('SmartDine')
        ->setTitle('Báo cáo chấm công nhân viên');

    // SHEET 1: Tổng hợp.
    $sheet = $book->getActiveSheet();
    $sheet->setTitle('Tổng hợp giờ công');

    attendanceExportTable(
        $sheet,
        'TỔNG HỢP GIỜ CÔNG NHÂN VIÊN',
        $period,
        [
            'Mã nhân viên',
            'Họ và tên',
            'Vai trò',
            'Số ngày làm việc',
            'Tổng số ca',
            'Ca hoàn thành',
            'Ca chưa kết thúc',
            'Tổng giờ công'
        ],
        $summaryRows,
        ['H']
    );

    $totalRow = 5 + count($summaryRows);

    $sheet->mergeCells("A{$totalRow}:D{$totalRow}");
    $sheet->setCellValue("A{$totalRow}", 'TỔNG CỘNG');

    $sheet->setCellValue(
        "E{$totalRow}",
        $report['summary']['total_shifts']
    );

    $sheet->setCellValue(
        "F{$totalRow}",
        $report['summary']['completed_shifts']
    );

    $sheet->setCellValue(
        "G{$totalRow}",
        $report['summary']['open_shifts']
    );

    $sheet->setCellValue(
        "H{$totalRow}",
        $report['summary']['total_seconds'] / 86400
    );

    $sheet->getStyle("H{$totalRow}")
        ->getNumberFormat()
        ->setFormatCode('[h]:mm:ss');

    $sheet->getStyle("A{$totalRow}:H{$totalRow}")
        ->applyFromArray([
            'font' => [
                'bold' => true,
                'color' => ['argb' => 'FF166534']
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['argb' => 'FFDCFCE7']
            ],
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['argb' => 'FFBBF7D0']
                ]
            ]
        ]);

    $sheet->getRowDimension($totalRow)->setRowHeight(26);

    // SHEET 2: Chi tiết.
    $sheet = $book->createSheet();
    $sheet->setTitle('Chi tiết chấm công');

    attendanceExportTable(
        $sheet,
        'CHI TIẾT CHẤM CÔNG',
        $period,
        [
            'ID ca',
            'Mã nhân viên',
            'Họ và tên',
            'Vai trò',
            'Giờ vào ca',
            'Giờ ra ca',
            'Giờ công',
            'Trạng thái'
        ],
        $details,
        ['G']
    );

    // SHEET 3: Lịch sử điều chỉnh.
    $sheet = $book->createSheet();
    $sheet->setTitle('Lịch sử điều chỉnh');

    attendanceExportTable(
        $sheet,
        'LỊCH SỬ ĐIỀU CHỈNH GIỜ CÔNG',
        $period,
        [
            'ID ca',
            'Mã nhân viên',
            'Nhân viên',
            'Vào ca cũ',
            'Ra ca cũ',
            'Vào ca mới',
            'Ra ca mới',
            'Mã người điều chỉnh',
            'Người điều chỉnh',
            'Lý do',
            'Thời gian điều chỉnh'
        ],
        $adjustments
    );

    $sheet->getColumnDimension('J')
        ->setAutoSize(false)
        ->setWidth(55);

    $sheet->getStyle('J:J')
        ->getAlignment()
        ->setWrapText(true);

    $book->setActiveSheetIndex(0);

    return $book;
}
