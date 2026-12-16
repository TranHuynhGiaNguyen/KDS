document.addEventListener('DOMContentLoaded', () => {
    'use strict';

    const root = document.getElementById('attendance-page');

    if (!root) return;

    const api = root.dataset.api;
    const csrf = root.dataset.csrf;

    const timer = document.getElementById('attendance-timer');
    const status = document.getElementById('attendance-status');
    const start = document.getElementById('attendance-start');
    const message = document.getElementById('attendance-message');
    const history = document.getElementById('attendance-history');

    const checkIn = document.getElementById('attendance-check-in');
    const checkOut = document.getElementById('attendance-check-out');
    const refresh = document.getElementById('attendance-refresh');

    const qrStage = document.getElementById('attendance-qr-stage');
    const qrStageTitle = document.getElementById('attendance-qr-stage-title');
    const qrStageDesc = document.getElementById('attendance-qr-stage-desc');
    const qrCancelBtn = document.getElementById('attendance-qr-cancel');
    const qrRetryBtn = document.getElementById('attendance-qr-retry');
    const qrProgressFill = document.getElementById('attendance-qr-progress-fill');
    const qrCountdown = document.getElementById('attendance-qr-countdown');
    const pinForm = document.getElementById('attendance-pin-form');
    const pinInput = document.getElementById('attendance-pin-input');
    const pinSubmit = document.getElementById('attendance-pin-submit');

    const methodLabels = {
        qr_dynamic: 'Quét QR',
        qr_pin: 'Mã 6 số',
        manual: 'Thủ công',
        manager_adjust: 'Quản lý sửa',
        auto_missed: 'Quên ra ca (chờ sửa)'
    };

    let activeShift = null;
    let activeShiftIsStale = false;
    let baseSeconds = 0;
    let baseTime = performance.now();
    let busy = false;
    let ready = false;

    let activeChallenge = null;
    let challengeExpiresAtMs = 0;
    let challengePollTimer = null;
    let challengeCountdownTimer = null;
    let challengeExpired = false;

    document.getElementById('attendance-date').textContent =
        new Intl.DateTimeFormat('vi-VN', {
            dateStyle: 'full',
            timeZone: 'Asia/Ho_Chi_Minh'
        }).format(new Date());

    function formatDuration(value) {
        const seconds = Math.max(
            0,
            Math.floor(Number(value) || 0)
        );

        const hours = Math.floor(seconds / 3600);
        const minutes = Math.floor((seconds % 3600) / 60);
        const remaining = seconds % 60;

        return [hours, minutes, remaining]
            .map(v => String(v).padStart(2, '0'))
            .join(':');
    }

    function formatDate(value) {
        if (!value) return '—';

        const [year, month, day] =
            value.slice(0, 10).split('-');

        return `${day}/${month}/${year}`;
    }

    function formatTime(value) {
        return value ? value.slice(11, 19) : '—';
    }

    function formatMethod(item) {
        const inMethod = methodLabels[item.check_in_method || 'qr_dynamic'] || 'Quét QR';
        if (!item.check_out_at) {
            return inMethod;
        }
        const outMethod = methodLabels[item.check_out_method || 'qr_dynamic'] || 'Quét QR';
        return inMethod === outMethod ? inMethod : `${inMethod} → ${outMethod}`;
    }

    function updateTimer() {
        const elapsed = activeShift
            ? baseSeconds +
            (performance.now() - baseTime) / 1000
            : 0;

        const next = formatDuration(elapsed);

        if (timer.textContent !== next) {
            timer.textContent = next;
        }
    }

    function updateButtons() {
        checkIn.disabled =
            busy || !ready || (Boolean(activeShift) && !activeShiftIsStale);

        checkOut.disabled =
            busy || !ready || !activeShift;

        if (pinSubmit) {
            pinSubmit.disabled = busy || !activeChallenge || challengeExpired;
        }
        if (pinInput) {
            pinInput.disabled = busy || !activeChallenge || challengeExpired;
        }

        refresh.disabled = busy;
    }

    function showMessage(text, error = false) {
        message.textContent = text;
        message.classList.toggle('is-error', error);
    }

    function renderShift(shift, isStale = false) {
        activeShift = shift || null;
        activeShiftIsStale = Boolean(shift && isStale);
        baseSeconds = Number(shift?.worked_seconds || 0);
        baseTime = performance.now();

        if (activeShift && activeShiftIsStale) {
            status.textContent = 'Quên ra ca hôm trước';
            status.classList.remove('is-working');
            start.textContent = 'Ca ngày ' +
                formatDate(shift.check_in_at) +
                ' (' + formatTime(shift.check_in_at) +
                ') chưa chốt ra ca — Bạn vẫn có thể bấm "Bắt đầu vào ca" cho hôm nay (ca cũ sẽ chuyển chờ Quản lý sửa).';
        } else {
            status.textContent = activeShift
                ? 'Đang làm việc'
                : 'Chưa vào ca';

            status.classList.toggle(
                'is-working',
                Boolean(activeShift)
            );

            start.textContent = activeShift
                ? 'Vào ca: ' +
                formatTime(shift.check_in_at) +
                ' - ' +
                formatDate(shift.check_in_at)
                : 'Không có ca làm việc đang mở';
        }

        updateTimer();
        updateButtons();
    }

    function clearChildren(el) {
        if (!el) return;
        while (el.firstChild) {
            el.removeChild(el.firstChild);
        }
    }

    function renderHistory(rows) {
        clearChildren(history);

        if (!Array.isArray(rows) || rows.length === 0) {
            const row = history.insertRow();
            const cell = row.insertCell();

            cell.colSpan = 6;
            cell.textContent = 'Chưa có lịch sử chấm công.';

            return;
        }

        rows.forEach(item => {
            const row = history.insertRow();

            const values = [
                formatDate(item.check_in_at),
                formatTime(item.check_in_at),
                item.check_out_at
                    ? formatDate(item.check_out_at) +
                    ' ' + formatTime(item.check_out_at)
                    : '—',
                item.check_out_at
                    ? formatDuration(item.worked_seconds)
                    : 'Đang tính'
            ];

            values.forEach(value => {
                row.insertCell().textContent = value;
            });

            const methodCell = row.insertCell();
            const methodPill = document.createElement('span');
            const mKey = item.check_in_method || '';
            const isQrOrPin = (mKey === 'qr_dynamic' || mKey === 'qr_pin');
            methodPill.className = 'attendance-method-pill' + (isQrOrPin ? ' is-qr' : '');
            methodPill.textContent = formatMethod(item);
            methodCell.appendChild(methodPill);

            row.insertCell().textContent = item.check_out_at
                ? 'Đã kết thúc'
                : 'Đang làm việc';
        });
    }

    async function request(options = {}, querySuffix = '') {
        const response = await fetch(api + querySuffix, {
            credentials: 'same-origin',
            cache: 'no-store',
            ...options
        });

        const result = await response.json();

        if (!response.ok || !result.success) {
            throw new Error(
                result.message || 'Không thể xử lý yêu cầu.'
            );
        }

        return result;
    }

    async function loadData() {
        const result = await request();

        ready = true;

        renderShift(result.data.open_shift, Boolean(result.data.open_shift_is_stale));
        renderHistory(result.data.history);
    }

    async function refreshData() {
        if (busy) return;

        busy = true;
        updateButtons();

        try {
            await loadData();
        } catch (error) {
            ready = false;
            showMessage(error.message, true);
        } finally {
            busy = false;
            updateButtons();
        }
    }

    function stopTimers() {
        if (challengePollTimer) {
            clearInterval(challengePollTimer);
            challengePollTimer = null;
        }
        if (challengeCountdownTimer) {
            clearInterval(challengeCountdownTimer);
            challengeCountdownTimer = null;
        }
    }

    function closeWaitingStage() {
        stopTimers();
        activeChallenge = null;
        challengeExpiresAtMs = 0;
        challengeExpired = false;
        if (qrStage) {
            qrStage.hidden = true;
        }
        if (qrRetryBtn) {
            qrRetryBtn.hidden = true;
        }
        if (pinInput) {
            pinInput.value = '';
        }
        updateButtons();
    }

    function markChallengeExpired() {
        challengeExpired = true;
        stopTimers();
        if (qrCountdown) {
            qrCountdown.textContent = 'Mã QR trên POS đã hết hạn (30 giây).';
        }
        if (qrProgressFill) {
            qrProgressFill.style.width = '0%';
        }
        if (qrRetryBtn) {
            qrRetryBtn.hidden = false;
        }
        updateButtons();
    }

    function updateChallengeCountdown() {
        if (!activeChallenge || !qrStage || qrStage.hidden || challengeExpired) {
            return;
        }

        const winSec = Math.max(1, Number(activeChallenge.window_seconds) || 30);
        const remain = Math.max(0, Math.ceil((challengeExpiresAtMs - performance.now()) / 1000));
        const pct = Math.max(0, Math.min(100, (remain / winSec) * 100));

        if (qrCountdown) {
            qrCountdown.textContent = `Mã QR trên POS còn hiệu lực: ${remain}s`;
        }
        if (qrProgressFill) {
            qrProgressFill.style.width = `${pct}%`;
        }

        if (remain <= 0) {
            pollChallengeStatus(true);
        }
    }

    function openWaitingStage(challenge) {
        activeChallenge = challenge;
        challengeExpired = false;
        const winSec = Math.max(1, Number(challenge.window_seconds) || 30);
        const expiresIn = Math.max(1, Number(challenge.expires_in) || winSec);
        challengeExpiresAtMs = performance.now() + expiresIn * 1000;

        if (qrStageTitle) {
            qrStageTitle.textContent = challenge.intent === 'check_out'
                ? 'Đang hiển thị mã QR RA CA trên màn hình POS'
                : 'Đang hiển thị mã QR VÀO CA trên màn hình POS';
        }
        if (qrStageDesc) {
            qrStageDesc.textContent = challenge.intent === 'check_out'
                ? 'Hãy hướng camera điện thoại quét mã QR vừa hiện trên máy POS của Quản lý ca / Admin để hoàn tất ra ca.'
                : 'Hãy hướng camera điện thoại quét mã QR vừa hiện trên máy POS của Quản lý ca / Admin để hoàn tất vào ca.';
        }
        if (qrRetryBtn) {
            qrRetryBtn.hidden = true;
        }
        if (pinInput) {
            pinInput.value = '';
        }
        if (qrStage) {
            qrStage.hidden = false;
        }

        stopTimers();
        challengeCountdownTimer = setInterval(updateChallengeCountdown, 500);
        challengePollTimer = setInterval(() => pollChallengeStatus(false), 1500);

        updateChallengeCountdown();
        updateButtons();
    }

    async function requestQrChallenge(intent) {
        if (busy || !ready) return;

        busy = true;
        updateButtons();

        try {
            const result = await request({
                method: 'POST',
                body: new URLSearchParams({
                    action: 'create_qr_challenge',
                    intent,
                    csrf_token: csrf
                })
            });

            openWaitingStage(result.data);
            showMessage('');
            window.dispatchEvent(new CustomEvent('smartdine:qr-attendance-updated'));
        } catch (error) {
            showMessage(error.message, true);
            await loadData().catch(() => {});
        } finally {
            busy = false;
            updateButtons();
        }
    }

    async function cancelQrChallenge() {
        const challengeId = activeChallenge?.challenge_id || 0;
        closeWaitingStage();
        if (!challengeId) return;

        try {
            await request({
                method: 'POST',
                body: new URLSearchParams({
                    action: 'cancel_qr_challenge',
                    challenge_id: String(challengeId),
                    csrf_token: csrf
                })
            });
            window.dispatchEvent(new CustomEvent('smartdine:qr-attendance-updated'));
        } catch {
            // Bỏ qua lỗi khi hủy phiên đã hết hạn.
        }
    }

    async function pollChallengeStatus(expireOnZero = false) {
        if (!activeChallenge || root.hidden || document.hidden) {
            return;
        }

        const checkedId = activeChallenge.challenge_id;
        try {
            const result = await request(
                { method: 'GET' },
                `?action=challenge_status&challenge_id=${encodeURIComponent(checkedId)}`
            );
            if (!activeChallenge || activeChallenge.challenge_id !== checkedId) {
                return;
            }

            if (result.data.status === 'used') {
                const actionWord = result.data.intent === 'check_out' ? 'ra ca' : 'vào ca';
                closeWaitingStage();
                showMessage(`Chấm công ${actionWord} thành công qua mã QR!`);
                await loadData();
                window.dispatchEvent(new CustomEvent('smartdine:qr-attendance-updated'));
            } else if (result.data.status === 'expired' || result.data.status === 'cancelled' || expireOnZero) {
                markChallengeExpired();
            }
        } catch {
            if (expireOnZero) {
                markChallengeExpired();
            }
        }
    }

    async function submitPinFallback() {
        if (busy || !activeChallenge || challengeExpired) return;

        const cleanPin = (pinInput ? pinInput.value : '').replace(/\D+/g, '').slice(0, 6);
        if (pinInput) {
            pinInput.value = cleanPin;
        }
        if (cleanPin.length !== 6) {
            showMessage('Vui lòng nhập đủ 6 chữ số hiển thị dưới QR trên màn hình POS.', true);
            pinInput?.focus();
            return;
        }

        busy = true;
        updateButtons();

        try {
            const result = await request({
                method: 'POST',
                body: new URLSearchParams({
                    action: 'verify_pin_challenge',
                    challenge_id: String(activeChallenge.challenge_id),
                    pin_code: cleanPin,
                    csrf_token: csrf
                })
            });

            closeWaitingStage();
            showMessage(result.message);
            await loadData();
            window.dispatchEvent(new CustomEvent('smartdine:qr-attendance-updated'));
        } catch (error) {
            showMessage(error.message, true);
            await loadData().catch(() => {});
        } finally {
            busy = false;
            updateButtons();
        }
    }

    checkIn.addEventListener('click', () => {
        requestQrChallenge('check_in');
    });

    checkOut.addEventListener('click', () => {
        requestQrChallenge('check_out');
    });

    if (qrCancelBtn) {
        qrCancelBtn.addEventListener('click', cancelQrChallenge);
    }

    if (qrRetryBtn) {
        qrRetryBtn.addEventListener('click', () => {
            const intent = activeChallenge?.intent || (activeShift ? 'check_out' : 'check_in');
            requestQrChallenge(intent);
        });
    }

    if (pinInput) {
        pinInput.addEventListener('input', () => {
            pinInput.value = pinInput.value.replace(/\D+/g, '').slice(0, 6);
        });
    }

    if (pinForm) {
        pinForm.addEventListener('submit', event => {
            event.preventDefault();
            submitPinFallback();
        });
    }

    refresh.addEventListener('click', refreshData);

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) {
            refreshData();
            if (activeChallenge && !challengeExpired) {
                pollChallengeStatus(false);
            }
        }
    });

    setInterval(updateTimer, 1000);
    setInterval(refreshData, 30000);

    refreshData();
});
