<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/session-bootstrap.php';
require_once __DIR__ . '/includes/attendance-qr.php';

smartdineSessionStart();
if (empty($_SESSION['qr_att_csrf']) || !is_string($_SESSION['qr_att_csrf'])) {
    $_SESSION['qr_att_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['qr_att_csrf'];

$token = is_string($_REQUEST['token'] ?? null) ? trim($_REQUEST['token']) : '';
$viewState = 'invalid';
$errorMsg = '';
$resultData = null;
$challenge = null;

try {
    $pdo = attendanceDb();

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $postedCsrf = is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '';
        if ($postedCsrf === '' || !hash_equals($csrfToken, $postedCsrf)) {
            $viewState = 'error';
            $errorMsg = 'Phiên xác nhận không hợp lệ. Vui lòng quét lại mã QR mới trên màn hình.';
        } else {
            $resultData = attendanceConsumeQrToken($pdo, $token);
            $_SESSION['qr_att_csrf'] = bin2hex(random_bytes(32));
            $viewState = 'success';
        }
    } else {
        $challenge = attendanceGetQrChallengeByToken($pdo, $token);
        if (!$challenge) {
            $viewState = 'invalid';
            $errorMsg = 'Mã QR không hợp lệ hoặc đã bị thu hồi.';
        } elseif ($challenge['effective_status'] === 'used') {
            $viewState = 'used';
            $errorMsg = 'Mã QR này đã được sử dụng để chấm công trước đó.';
        } elseif ($challenge['effective_status'] !== 'pending' || (int) $challenge['remaining_seconds'] <= 0) {
            $viewState = 'expired';
            $errorMsg = 'Mã QR đã hết hạn (30 giây). Vui lòng quét mã QR mới trên màn hình.';
        } elseif (($challenge['user_status'] ?? '') !== 'active') {
            $viewState = 'error';
            $errorMsg = 'Tài khoản nhân viên hiện không còn hoạt động.';
        } else {
            $viewState = 'confirm';
        }
    }
} catch (AttendanceException $e) {
    $viewState = 'error';
    $errorMsg = $e->getMessage();
} catch (Throwable $e) {
    error_log('qr-attendance error: ' . $e->getMessage());
    $viewState = 'error';
    $errorMsg = 'Hệ thống tạm thời gián đoạn. Vui lòng thử quét lại mã mới.';
}

$isCheckOut = (
    ($resultData['action_taken'] ?? ($challenge['intent'] ?? '')) === 'check_out'
);
$actionLabel = $isCheckOut ? 'Ra ca' : 'Vào ca';
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Xác nhận Chấm công QR — SmartDine</title>
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100vh;
            padding: 20px;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            background: #f8fafc;
            color: #0f172a;
            display: grid;
            place-items: center;
        }
        .qr-mob-card {
            width: min(420px, 100%);
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 20px;
            padding: 26px 22px;
            box-shadow: 0 12px 32px rgba(15, 23, 42, .08);
            text-align: center;
        }
        .qr-mob-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 12px;
            border-radius: 999px;
            background: #fff7ed;
            color: #c2410c;
            font-size: 12px;
            font-weight: 700;
            letter-spacing: .4px;
            margin-bottom: 16px;
        }
        .qr-mob-icon {
            width: 60px;
            height: 60px;
            margin: 0 auto 14px;
            border-radius: 16px;
            display: grid;
            place-items: center;
            background: #fff7ed;
            color: #c2410c;
        }
        .qr-mob-icon.is-success {
            background: #dcfce7;
            color: #15803d;
        }
        .qr-mob-icon.is-error {
            background: #fee2e2;
            color: #b91c1c;
        }
        h1 {
            margin: 0 0 8px;
            font-size: 22px;
            line-height: 1.3;
        }
        p {
            margin: 0 0 16px;
            color: #475569;
            font-size: 14.5px;
            line-height: 1.5;
        }
        .qr-mob-info {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            padding: 14px 16px;
            margin-bottom: 18px;
            text-align: left;
            font-size: 14px;
        }
        .qr-mob-info div {
            display: flex;
            justify-content: space-between;
            gap: 10px;
            padding: 5px 0;
        }
        .qr-mob-info span { color: #64748b; }
        .qr-mob-info strong { color: #0f172a; text-align: right; }
        .qr-mob-btn {
            width: 100%;
            min-height: 54px;
            border: 0;
            border-radius: 14px;
            font-size: 16px;
            font-weight: 700;
            color: #fff;
            background: #16a34a;
            cursor: pointer;
        }
        .qr-mob-btn.is-out { background: #dc2626; }
        .qr-mob-btn:disabled {
            background: #cbd5e1;
            color: #475569;
            cursor: not-allowed;
        }
        .qr-mob-ttl {
            margin-top: 12px;
            font-size: 13px;
            font-weight: 600;
            color: #c2410c;
            font-variant-numeric: tabular-nums;
        }
    </style>
</head>
<body>
    <main class="qr-mob-card">
        <div class="qr-mob-badge">SMARTDINE CHẤM CÔNG QR</div>

        <?php if ($viewState === 'confirm' && is_array($challenge)): ?>
            <div class="qr-mob-icon">
                <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <rect x="3" y="3" width="7" height="7"></rect>
                    <rect x="14" y="3" width="7" height="7"></rect>
                    <rect x="3" y="14" width="7" height="7"></rect>
                    <path d="M14 14h3v3h-3z"></path>
                    <path d="M17 17h4v4h-4z"></path>
                </svg>
            </div>
            <h1>Xác nhận <?= htmlspecialchars($actionLabel, ENT_QUOTES, 'UTF-8') ?></h1>
            <p>Vui lòng bấm xác nhận bên dưới để hoàn tất chấm công trên hệ thống.</p>

            <div class="qr-mob-info">
                <div><span>Nhân viên</span><strong><?= htmlspecialchars((string) $challenge['fullname'], ENT_QUOTES, 'UTF-8') ?></strong></div>
                <div><span>Mã NV</span><strong><?= htmlspecialchars((string) ($challenge['employee_code'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></strong></div>
                <div><span>Loại chấm công</span><strong><?= htmlspecialchars($actionLabel, ENT_QUOTES, 'UTF-8') ?></strong></div>
            </div>

            <form method="POST" action="">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="token" value="<?= htmlspecialchars((string) $challenge['token'], ENT_QUOTES, 'UTF-8') ?>">
                <button type="submit" id="qr-mob-submit" class="qr-mob-btn <?= $isCheckOut ? 'is-out' : '' ?>">
                    Xác nhận <?= htmlspecialchars($actionLabel, ENT_QUOTES, 'UTF-8') ?> ngay
                </button>
            </form>

            <div class="qr-mob-ttl" id="qr-mob-ttl" data-seconds="<?= (int) $challenge['remaining_seconds'] ?>">
                Mã hết hạn sau <?= (int) $challenge['remaining_seconds'] ?> giây
            </div>

            <script>
            (() => {
                const el = document.getElementById('qr-mob-ttl');
                const btn = document.getElementById('qr-mob-submit');
                if (!el || !btn) return;
                let left = Number(el.dataset.seconds || 0);
                const t = setInterval(() => {
                    left -= 1;
                    if (left <= 0) {
                        clearInterval(t);
                        el.textContent = 'Mã QR đã hết hạn. Vui lòng quét lại mã mới trên màn hình.';
                        btn.disabled = true;
                    } else {
                        el.textContent = `Mã hết hạn sau ${left} giây`;
                    }
                }, 1000);
            })();
            </script>

        <?php elseif ($viewState === 'success' && is_array($resultData)): ?>
            <div class="qr-mob-icon is-success">
                <svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                    <polyline points="22 4 12 14.01 9 11.01"></polyline>
                </svg>
            </div>
            <h1>Chấm công <?= htmlspecialchars(mb_strtolower($actionLabel, 'UTF-8'), ENT_QUOTES, 'UTF-8') ?> thành công!</h1>
            <p>Màn hình chấm công của bạn sẽ tự động cập nhật trong giây lát. Bạn có thể đóng trang này.</p>

            <div class="qr-mob-info">
                <div><span>Nhân viên</span><strong><?= htmlspecialchars((string) ($resultData['employee']['fullname'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></strong></div>
                <div><span>Mã NV</span><strong><?= htmlspecialchars((string) ($resultData['employee']['employee_code'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></strong></div>
                <div>
                    <span><?= $isCheckOut ? 'Giờ ra ca' : 'Giờ vào ca' ?></span>
                    <strong><?= htmlspecialchars((string) ($isCheckOut ? ($resultData['shift']['check_out_at'] ?? '—') : ($resultData['shift']['check_in_at'] ?? '—')), ENT_QUOTES, 'UTF-8') ?></strong>
                </div>
                <?php if ($isCheckOut && isset($resultData['shift']['worked_seconds'])): ?>
                    <div><span>Tổng thời gian</span><strong><?= htmlspecialchars(attendanceFormatDuration((int) $resultData['shift']['worked_seconds']), ENT_QUOTES, 'UTF-8') ?></strong></div>
                <?php endif; ?>
            </div>

        <?php else: ?>
            <div class="qr-mob-icon is-error">
                <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="12" cy="12" r="10"></circle>
                    <line x1="15" y1="9" x2="9" y2="15"></line>
                    <line x1="9" y1="9" x2="15" y2="15"></line>
                </svg>
            </div>
            <h1>Không thể xác nhận mã QR</h1>
            <p><?= htmlspecialchars($errorMsg !== '' ? $errorMsg : 'Vui lòng quét lại mã QR mới trên màn hình chấm công.', ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>
    </main>
</body>
</html>
