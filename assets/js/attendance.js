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

    let activeShift = null;
    let baseSeconds = 0;
    let baseTime = performance.now();
    let busy = false;
    let ready = false;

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

            cell.colSpan = 5;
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
                    : 'Đang tính',
                item.check_out_at
                    ? 'Đã kết thúc'
                    : 'Đang làm việc'
            ];

            values.forEach(value => {
                row.insertCell().textContent = value;
            });
        });
    }

    async function request(options = {}) {
        const response = await fetch(api, {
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

    async function submitAttendance(action) {
        if (busy || !ready) return;

        busy = true;
        updateButtons();

        try {
            const body = new URLSearchParams({
                action,
                csrf_token: csrf
            });

            const result = await request({
                method: 'POST',
                body
            });

            showMessage(result.message);

            await loadData();

        } catch (error) {
            showMessage(error.message, true);

            // Đồng bộ lại nếu yêu cầu trước đó
            // đã được máy chủ xử lý.
            try {
                await loadData();
            } catch {
                ready = false;
            }

        } finally {
            busy = false;
            updateButtons();
        }
    }

    checkIn.addEventListener('click', () => {
        submitAttendance('check_in');
    });

    checkOut.addEventListener('click', () => {
        submitAttendance('check_out');
    });

    refresh.addEventListener('click', refreshData);

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) refreshData();
    });

    setInterval(updateTimer, 1000);
    setInterval(refreshData, 30000);

    refreshData();
});
