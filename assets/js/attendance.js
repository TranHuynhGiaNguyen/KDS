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
    const qrCancelBtn = document.getElementById('attendance-qr-cancel');
    const qrSvgWrap = document.getElementById('attendance-qr-svg');
    const qrProgressFill = document.getElementById('attendance-qr-progress-fill');
    const qrCountdown = document.getElementById('attendance-qr-countdown');
    const pinDisplay = document.getElementById('attendance-pin-display');
    const pinForm = document.getElementById('attendance-pin-form');
    const pinInput = document.getElementById('attendance-pin-input');
    const pinSubmit = document.getElementById('attendance-pin-submit');

    const methodLabels = {
        qr_dynamic: 'Quét QR',
        qr_pin: 'Mã 6 số',
        manual: 'Thủ công',
        manager_adjust: 'Quản lý sửa'
    };

    let activeShift = null;
    let baseSeconds = 0;
    let baseTime = performance.now();
    let busy = false;
    let ready = false;

    let activeChallenge = null;
    let challengeExpiresAtMs = 0;
    let challengePollTimer = null;
    let challengeCountdownTimer = null;
    let challengeRefreshing = false;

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
            busy || !ready || Boolean(activeShift);

        checkOut.disabled =
            busy || !ready || !activeShift;

        if (pinSubmit) {
            pinSubmit.disabled = busy || !activeChallenge;
        }

        refresh.disabled = busy;
    }

    function showMessage(text, error = false) {
        message.textContent = text;
        message.classList.toggle('is-error', error);
    }

    function renderShift(shift) {
        activeShift = shift || null;
        baseSeconds = Number(shift?.worked_seconds || 0);
        baseTime = performance.now();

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

        updateTimer();
        updateButtons();
    }

    function renderHistory(rows) {
        history.replaceChildren();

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

        renderShift(result.data.open_shift);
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

    function buildPhoneQrUrl(token) {
        const url = new URL('qr-attendance.php', window.location.href);
        url.search = '';
        url.hash = '';
        url.searchParams.set('token', token);
        return url.toString();
    }

    function formatPinDisplay(pin) {
        const str = String(pin || '');
        return str.length === 6 ? `${str.slice(0, 3)} ${str.slice(3)}` : '------';
    }

    function closeQrStage() {
        if (challengePollTimer) {
            clearInterval(challengePollTimer);
            challengePollTimer = null;
        }
        if (challengeCountdownTimer) {
            clearInterval(challengeCountdownTimer);
            challengeCountdownTimer = null;
        }
        activeChallenge = null;
        challengeExpiresAtMs = 0;
        if (qrStage) {
            qrStage.hidden = true;
        }
        if (qrSvgWrap) {
            qrSvgWrap.replaceChildren();
        }
        if (pinInput) {
            pinInput.value = '';
        }
        updateButtons();
    }

    function updateChallengeCountdown() {
        if (!activeChallenge || !qrStage || qrStage.hidden) {
            return;
        }

        const winSec = Math.max(1, Number(activeChallenge.window_seconds) || 30);
        const remain = Math.max(0, Math.ceil((challengeExpiresAtMs - performance.now()) / 1000));
        const pct = Math.max(0, Math.min(100, (remain / winSec) * 100));

        if (qrCountdown) {
            qrCountdown.textContent = `Tự làm mới sau ${remain}s`;
        }
        if (qrProgressFill) {
            qrProgressFill.style.width = `${pct}%`;
        }

        if (remain <= 0 && !challengeRefreshing && !root.hidden) {
            requestQrChallenge(activeChallenge.intent, true);
        }
    }

    function renderQrChallenge(challenge) {
        activeChallenge = challenge;
        const winSec = Math.max(1, Number(challenge.window_seconds) || 30);
        const expiresIn = Math.max(1, Number(challenge.expires_in) || winSec);
        challengeExpiresAtMs = performance.now() + expiresIn * 1000;

        if (qrStageTitle) {
            qrStageTitle.textContent = challenge.intent === 'check_out'
                ? 'Quét mã QR bằng điện thoại để ra ca'
                : 'Quét mã QR bằng điện thoại để vào ca';
        }
        if (pinDisplay) {
            pinDisplay.textContent = formatPinDisplay(challenge.pin_code);
        }
        if (qrSvgWrap && typeof qrcode === 'function') {
            const qr = qrcode(0, 'M');
            qr.addData(buildPhoneQrUrl(challenge.token));
            qr.make();
            qrSvgWrap.innerHTML = qr.createSvgTag({ cellSize: 5, margin: 1, scalable: true });
        }
        if (qrStage) {
            qrStage.hidden = false;
        }

        if (!challengeCountdownTimer) {
            challengeCountdownTimer = setInterval(updateChallengeCountdown, 500);
        }
        if (!challengePollTimer) {
            challengePollTimer = setInterval(pollChallengeStatus, 1500);
        }

        updateChallengeCountdown();
        updateButtons();
    }

    async function requestQrChallenge(intent, isAutoRefresh = false) {
        if (challengeRefreshing || (!isAutoRefresh && (busy || !ready))) {
            return;
        }

        challengeRefreshing = true;
        if (!isAutoRefresh) {
            busy = true;
            updateButtons();
        }

        try {
            const result = await request({
                method: 'POST',
                body: new URLSearchParams({
                    action: 'create_qr_challenge',
                    intent,
                    csrf_token: csrf
                })
            });

            renderQrChallenge(result.data);
            if (!isAutoRefresh) {
                showMessage('');
            }
        } catch (error) {
            if (isAutoRefresh) {
                closeQrStage();
            }
            showMessage(error.message, true);
            await loadData().catch(() => {});
        } finally {
            challengeRefreshing = false;
            if (!isAutoRefresh) {
                busy = false;
                updateButtons();
            }
        }
    }

    async function pollChallengeStatus() {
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
                closeQrStage();
                showMessage(`Chấm công ${actionWord} thành công qua mã QR!`);
                await loadData();
            } else if (result.data.status === 'expired' && !challengeRefreshing) {
                await requestQrChallenge(activeChallenge.intent, true);
            }
        } catch {
            // Bỏ qua lỗi mạng tạm thời trong chu kỳ poll.
        }
    }

    async function submitPinFallback() {
        if (busy || !activeChallenge) return;

        const cleanPin = (pinInput ? pinInput.value : '').replace(/\D+/g, '').slice(0, 6);
        if (pinInput) {
            pinInput.value = cleanPin;
        }
        if (cleanPin.length !== 6) {
            showMessage('Vui lòng nhập đủ 6 chữ số hiển thị trên màn hình.', true);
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

            closeQrStage();
            showMessage(result.message);
            await loadData();
        } catch (error) {
            showMessage(error.message, true);
            await loadData().catch(() => {});
        } finally {
            busy = false;
            updateButtons();
        }
    }

    checkIn.addEventListener('click', () => {
        requestQrChallenge('check_in', false);
    });

    checkOut.addEventListener('click', () => {
        requestQrChallenge('check_out', false);
    });

    if (qrCancelBtn) {
        qrCancelBtn.addEventListener('click', closeQrStage);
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
            if (activeChallenge) {
                pollChallengeStatus();
            }
        }
    });

    setInterval(updateTimer, 1000);
    setInterval(refreshData, 30000);

    refreshData();
});
