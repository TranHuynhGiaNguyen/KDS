document.addEventListener('DOMContentLoaded', () => {
    'use strict';

    const widget = document.getElementById('pos-qr-widget');
    const drawer = document.getElementById('pos-qr-expanded');
    const widgetGrid = document.getElementById('pos-qr-widget-grid');
    const widgetCount = document.getElementById('pos-qr-widget-count');
    const minimizeBtn = document.getElementById('pos-qr-minimize-btn');
    const pillBtn = document.getElementById('pos-qr-pill');
    const pillText = document.getElementById('pos-qr-pill-text');

    const inlineRoot = document.getElementById('attendance-management');
    const inlineGrid = document.getElementById('am-qr-queue-grid');
    const inlineEmpty = document.getElementById('am-qr-queue-empty');
    const inlineBadge = document.getElementById('am-qr-queue-badge');

    if (!widget && !inlineGrid) return;

    const api = 'api/attendance-management.php';
    const roleLabels = {
        admin: 'Quản trị viên',
        shift_manager: 'Quản lý ca',
        staff: 'Phục vụ',
        kitchen: 'Bếp KDS'
    };

    let currentItems = [];
    let lastIdsKey = '';
    let minimized = false;
    let polling = false;

    function clearChildren(el) {
        if (!el) return;
        while (el.firstChild) {
            el.removeChild(el.firstChild);
        }
    }

    function formatPin(pin) {
        const s = String(pin || '');
        return s.length === 6 ? `${s.slice(0, 3)} ${s.slice(3)}` : '------';
    }

    function buildPhoneQrUrl(token) {
        const url = new URL('qr-attendance.php', window.location.href);
        url.search = '';
        url.hash = '';
        url.searchParams.set('token', token);
        return url.toString();
    }

    function buildCard(item) {
        const card = document.createElement('div');
        card.className = 'pos-qr-card';
        const winSec = Math.max(1, Number(item.window_seconds) || 30);
        const expiresIn = Math.max(0, Number(item.expires_in) || 0);
        card.dataset.challengeId = String(item.challenge_id);
        card.dataset.windowSeconds = String(winSec);
        card.dataset.expiresAtMs = String(performance.now() + expiresIn * 1000);

        const top = document.createElement('div');
        top.className = 'pos-qr-card-top';

        const info = document.createElement('div');
        const nameEl = document.createElement('strong');
        nameEl.className = 'pos-qr-emp-name';
        nameEl.textContent = item.fullname || 'Nhân viên';

        const metaEl = document.createElement('span');
        metaEl.className = 'pos-qr-emp-meta';
        metaEl.textContent = `${item.employee_code || '—'} · ${roleLabels[item.role] || item.role}`;

        info.appendChild(nameEl);
        info.appendChild(metaEl);

        const intentBadge = document.createElement('span');
        const isOut = item.intent === 'check_out';
        intentBadge.className = 'pos-qr-intent-badge ' + (isOut ? 'is-out' : 'is-in');
        intentBadge.textContent = isOut ? 'Ra ca' : 'Vào ca';

        top.appendChild(info);
        top.appendChild(intentBadge);

        const qrBox = document.createElement('div');
        qrBox.className = 'pos-qr-svg';
        if (typeof qrcode === 'function' && item.token) {
            const qr = qrcode(0, 'M');
            qr.addData(buildPhoneQrUrl(item.token));
            qr.make();
            qrBox.innerHTML = qr.createSvgTag({ cellSize: 5, margin: 1, scalable: true });
        }

        const prog = document.createElement('div');
        prog.className = 'pos-qr-progress';
        const fill = document.createElement('div');
        fill.className = 'pos-qr-progress-fill';
        prog.appendChild(fill);

        const foot = document.createElement('div');
        foot.className = 'pos-qr-card-foot';

        const pinWrap = document.createElement('div');
        pinWrap.className = 'pos-qr-pin-box';
        const pinLbl = document.createElement('span');
        pinLbl.textContent = 'Mã 6 số:';
        const pinVal = document.createElement('strong');
        pinVal.className = 'pos-qr-pin';
        pinVal.textContent = formatPin(item.pin_code);
        pinWrap.appendChild(pinLbl);
        pinWrap.appendChild(pinVal);

        const timerEl = document.createElement('span');
        timerEl.className = 'pos-qr-timer';
        timerEl.textContent = `${expiresIn}s`;

        foot.appendChild(pinWrap);
        foot.appendChild(timerEl);

        card.appendChild(top);
        card.appendChild(qrBox);
        card.appendChild(prog);
        card.appendChild(foot);

        return card;
    }

    function syncGrid(container, items) {
        if (!container) return;

        const existingMap = new Map();
        container.querySelectorAll('.pos-qr-card').forEach(node => {
            existingMap.set(node.dataset.challengeId, node);
        });

        const incomingIds = new Set(items.map(i => String(i.challenge_id)));
        existingMap.forEach((node, cid) => {
            if (!incomingIds.has(cid)) {
                node.remove();
            }
        });

        items.forEach(item => {
            const cid = String(item.challenge_id);
            const winSec = Math.max(1, Number(item.window_seconds) || 30);
            const expiresAtMs = performance.now() + Math.max(0, Number(item.expires_in) || 0) * 1000;
            const existing = existingMap.get(cid);
            if (existing) {
                existing.dataset.windowSeconds = String(winSec);
                existing.dataset.expiresAtMs = String(expiresAtMs);
            } else {
                container.appendChild(buildCard(item));
            }
        });
    }

    function isInlineQueueVisible() {
        return Boolean(inlineRoot && !inlineRoot.hidden && inlineGrid);
    }

    function renderContainers() {
        const inlineVisible = isInlineQueueVisible();
        const hasItems = currentItems.length > 0;

        if (inlineGrid) {
            syncGrid(inlineGrid, currentItems);
            inlineGrid.hidden = !hasItems;
            if (inlineEmpty) inlineEmpty.hidden = hasItems;
            if (inlineBadge) {
                inlineBadge.classList.toggle('is-active', hasItems);
                inlineBadge.textContent = hasItems
                    ? `Đang chờ quét: ${currentItems.length} nhân viên`
                    : 'Sẵn sàng nhận yêu cầu (30s)';
            }
        }

        if (widget && widgetGrid) {
            if (!hasItems || inlineVisible) {
                widget.hidden = true;
                clearChildren(widgetGrid);
            } else {
                widget.hidden = false;
                syncGrid(widgetGrid, currentItems);
                if (widgetCount) widgetCount.textContent = String(currentItems.length);
                if (drawer) drawer.hidden = minimized;
                if (pillBtn) pillBtn.hidden = !minimized;
                if (pillText) pillText.textContent = `Có ${currentItems.length} QR chấm công`;
            }
        }
    }

    function tickTimers() {
        const now = performance.now();
        let anyExpired = false;

        document.querySelectorAll('.pos-qr-card').forEach(card => {
            const winSec = Math.max(1, Number(card.dataset.windowSeconds) || 30);
            const expMs = Number(card.dataset.expiresAtMs) || 0;
            const remain = Math.max(0, Math.ceil((expMs - now) / 1000));
            const pct = Math.max(0, Math.min(100, (remain / winSec) * 100));

            const fill = card.querySelector('.pos-qr-progress-fill');
            const timerEl = card.querySelector('.pos-qr-timer');
            if (fill) fill.style.width = `${pct}%`;
            if (timerEl) timerEl.textContent = `${remain}s`;

            if (remain <= 0) {
                anyExpired = true;
            }
        });

        if (anyExpired) {
            pollQueue();
        }
    }

    async function pollQueue() {
        if (polling || document.hidden) return;
        polling = true;

        try {
            const response = await fetch(`${api}?action=qr_queue`, {
                credentials: 'same-origin',
                cache: 'no-store'
            });
            if (!response.ok) return;
            const payload = await response.json();
            if (!payload.success || !payload.data || !Array.isArray(payload.data.items)) {
                return;
            }

            const prevKey = lastIdsKey;
            currentItems = payload.data.items;
            lastIdsKey = currentItems.map(i => String(i.challenge_id)).join(',');

            renderContainers();
            tickTimers();

            if (prevKey !== '' && prevKey !== lastIdsKey) {
                window.dispatchEvent(new CustomEvent('smartdine:qr-queue-changed'));
            }
        } catch {
            // Bỏ qua lỗi mạng thoáng qua khi poll hàng đợi POS.
        } finally {
            polling = false;
        }
    }

    if (minimizeBtn) {
        minimizeBtn.addEventListener('click', () => {
            minimized = true;
            renderContainers();
        });
    }

    if (pillBtn) {
        pillBtn.addEventListener('click', () => {
            minimized = false;
            renderContainers();
        });
    }

    window.addEventListener('smartdine:qr-attendance-updated', () => {
        pollQueue();
    });
    window.addEventListener('smartdine:attendance-tab-switched', () => {
        renderContainers();
        pollQueue();
    });

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) {
            pollQueue();
        }
    });

    setInterval(tickTimers, 500);
    setInterval(pollQueue, 1800);
    pollQueue();
});
