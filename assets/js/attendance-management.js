document.addEventListener('DOMContentLoaded', () => {
    const root = document.getElementById('attendance-management');

    if (!root) return;

    const $ = id => document.getElementById(id);

    const api = root.dataset.api;
    const csrf = root.dataset.csrf;
    const actorRole = root.dataset.role;
    const actorId = Number(root.dataset.userId);

    const roles = {
        admin: 'Quản trị viên',
        shift_manager: 'Quản lý ca',
        staff: 'Phục vụ',
        kitchen: 'Bếp KDS'
    };

    const statuses = {
        working: 'Đang làm việc',
        completed: 'Đã ra ca',
        not_started: 'Chưa vào ca'
    };

    const methodLabels = {
        qr_dynamic: 'Quét QR',
        qr_pin: 'Mã 6 số',
        manual: 'Thủ công',
        manager_adjust: 'Quản lý sửa',
        auto_missed: 'Quên ra ca (chờ sửa)'
    };

    let employees = [];
    let busy = false;

    function today() {
        return new Intl.DateTimeFormat('en-CA', {
            timeZone: 'Asia/Ho_Chi_Minh',
            year: 'numeric',
            month: '2-digit',
            day: '2-digit'
        }).format(new Date());
    }

    function formatDateTime(value) {
        if (!value) return '—';

        const [date, time] = value.split(' ');
        return date.split('-').reverse().join('/') +
            ' ' + (time || '');
    }

    function duration(seconds) {
        if (seconds === null || seconds === undefined) {
            return 'Chưa kết thúc';
        }

        const n = Math.max(0, Number(seconds) || 0);

        return [
            Math.floor(n / 3600),
            Math.floor(n % 3600 / 60),
            n % 60
        ].map(v => String(v).padStart(2, '0')).join(':');
    }

    function message(text, error = false) {
        $('am-message').textContent = text;
        $('am-message').classList.toggle('am-error', error);
    }

    async function request(params, post = false) {
        const query = new URLSearchParams(params);

        const response = await fetch(
            post ? api : `${api}?${query}`,
            {
                method: post ? 'POST' : 'GET',
                credentials: 'same-origin',
                cache: 'no-store',
                ...(post ? { body: query } : {})
            }
        );

        const result = await response.json();

        if (!response.ok || !result.success) {
            throw new Error(
                result.message || 'Không thể tải dữ liệu.'
            );
        }

        return result.data;
    }

    function cell(row, value) {
        const td = document.createElement('td');
        td.textContent = value ?? '—';
        row.appendChild(td);
        return td;
    }

    function clearChildren(el) {
        if (!el) return;
        while (el.firstChild) {
            el.removeChild(el.firstChild);
        }
    }

    function emptyTable(body, columns, text) {
        clearChildren(body);

        const row = document.createElement('tr');
        const td = cell(row, text);
        td.colSpan = columns;

        body.appendChild(row);
    }

    function renderEmployees() {
        const body = $('am-employees');
        clearChildren(body);

        if (!employees.length) {
            emptyTable(body, 5, 'Không có nhân viên.');
            return;
        }

        employees.forEach(employee => {
            const row = document.createElement('tr');

            cell(row, employee.employee_code);
            cell(row, employee.fullname);
            cell(row, roles[employee.role] || employee.role);
            cell(row, formatDateTime(employee.check_in_at));

            const statusCell = cell(row, '');
            const badge = document.createElement('span');

            if (employee.is_stale_open) {
                badge.className = 'am-status am-status-stale';
                badge.textContent = 'Quên ra ca (hôm trước)';
            } else {
                badge.className = 'am-status am-status-' +
                    employee.attendance_status;

                badge.textContent =
                    statuses[employee.attendance_status] || '—';
            }

            statusCell.appendChild(badge);
            body.appendChild(row);
        });
    }

    function renderMissedShifts(missedShifts) {
        const card = $('am-missed-card');
        const body = $('am-missed-tbody');
        const badge = $('am-missed-count');
        if (!card || !body) return;

        const rows = Array.isArray(missedShifts) ? missedShifts : [];
        if (!rows.length) {
            card.hidden = true;
            clearChildren(body);
            return;
        }

        card.hidden = false;
        if (badge) {
            badge.textContent = `${rows.length} ca chờ sửa`;
        }
        clearChildren(body);

        rows.forEach(item => {
            const row = document.createElement('tr');
            cell(row, `${item.employee_code} - ${item.fullname}`);
            cell(row, roles[item.role] || item.role);
            cell(row, formatDateTime(item.check_in_at));

            const stateCell = cell(row, '');
            const stateBadge = document.createElement('span');
            stateBadge.className = 'am-status am-status-stale';
            stateBadge.textContent = item.missed_state === 'stale_open'
                ? 'Chưa chốt giờ ra ca'
                : 'Tự đóng 0h (Quên ra ca)';
            stateCell.appendChild(stateBadge);

            const actions = cell(row, '');
            const wrap = document.createElement('div');
            wrap.className = 'am-row-actions';
            if (canAdjust(item)) {
                wrap.appendChild(actionButton('Điều chỉnh giờ ra', () => openAdjust(item)));
            }
            wrap.appendChild(actionButton('Lịch sử', () => openHistory(item.id)));
            actions.appendChild(wrap);
            body.appendChild(row);
        });
    }

    function renderEmployeeFilter() {
        const select = $('am-user');
        const previous = select.value;
        const role = $('am-role').value;

        clearChildren(select);
        select.add(new Option('Tất cả nhân viên', '0'));

        employees
            .filter(e => !role || e.role === role)
            .forEach(e => {
                select.add(new Option(
                    `${e.employee_code} - ${e.fullname}`,
                    String(e.id)
                ));
            });

        if ([...select.options].some(o => o.value === previous)) {
            select.value = previous;
        }
    }

    async function loadOverview() {
        const data = await request({ action: 'overview' });

        employees = data.employees;

        $('am-total').textContent = data.summary.total;
        $('am-working').textContent = data.summary.working;
        $('am-completed').textContent = data.summary.completed;
        $('am-not-started').textContent = data.summary.not_started;

        renderEmployees();
        renderMissedShifts(data.missed_shifts);
        renderEmployeeFilter();
    }

    function canAdjust(row) {
        if (Number(row.user_id) === actorId) {
            return false;
        }

        if (actorRole === 'admin') {
            return true;
        }

        return actorRole === 'shift_manager' &&
            ['staff', 'kitchen'].includes(row.role);
    }

    function appendMethodTag(td, method) {
        const key = method || 'qr_dynamic';
        const tag = document.createElement('small');
        tag.className = 'am-method-tag' +
            ((key === 'qr_dynamic' || key === 'qr_pin') ? ' is-qr' : '') +
            (key === 'auto_missed' ? ' is-missed' : '');
        tag.textContent = methodLabels[key] || 'Quét QR';
        td.appendChild(document.createElement('br'));
        td.appendChild(tag);
    }

    function actionButton(label, handler) {
        const button = document.createElement('button');

        button.type = 'button';
        button.className = 'am-btn';
        button.textContent = label;
        button.addEventListener('click', handler);

        return button;
    }

    function renderReport(data) {
        const body = $('am-report');
        clearChildren(body);

        $('am-shifts').textContent = data.summary.total_shifts;
        $('am-closed').textContent = data.summary.completed_shifts;
        $('am-open').textContent = data.summary.open_shifts;
        $('am-duration').textContent = data.summary.total_duration;

        if (!data.rows.length) {
            emptyTable(body, 6, 'Không có dữ liệu chấm công.');
            return;
        }

        data.rows.forEach(item => {
            const row = document.createElement('tr');

            cell(row, `${item.employee_code} - ${item.fullname}`);
            cell(row, roles[item.role] || item.role);
            const inCell = cell(row, formatDateTime(item.check_in_at));
            appendMethodTag(inCell, item.check_in_method);

            const outCell = cell(row, formatDateTime(item.check_out_at));
            if (item.check_out_at) {
                appendMethodTag(outCell, item.check_out_method);
            }
            cell(row, duration(item.worked_seconds));

            const actions = cell(row, '');
            const wrap = document.createElement('div');

            wrap.className = 'am-row-actions';

            if (canAdjust(item)) {
                wrap.appendChild(actionButton(
                    'Điều chỉnh',
                    () => openAdjust(item)
                ));
            }

            wrap.appendChild(actionButton(
                'Lịch sử',
                () => openHistory(item.id)
            ));

            actions.appendChild(wrap);
            body.appendChild(row);
        });
    }

    async function loadReport() {
        const data = await request({
            action: 'report',
            from: $('am-from').value,
            to: $('am-to').value,
            role: $('am-role').value,
            user_id: $('am-user').value
        });

        renderReport(data);
    }

    async function refresh() {
        if (busy) return;

        busy = true;
        $('am-refresh').disabled = true;

        try {
            await loadOverview();
            await loadReport();
            message('');
        } catch (error) {
            message(error.message, true);
        } finally {
            busy = false;
            $('am-refresh').disabled = false;
        }
    }

    function openAdjust(item) {
        $('am-adjust-id').value = item.id;
        $('am-adjust-name').textContent = `${item.employee_code} - ${item.fullname}`;

        $('am-adjust-in').value =
            item.check_in_at.replace(' ', 'T');

        $('am-adjust-out').value = item.check_out_at
            ? item.check_out_at.replace(' ', 'T')
            : '';

        $('am-adjust-reason').value = '';
        $('am-adjust-error').textContent = '';

        $('am-adjust-dialog').showModal();
    }

    $('am-adjust-form').addEventListener('submit', async event => {
        event.preventDefault();

        const button = $('am-adjust-save');

        if (button.disabled) return;

        button.disabled = true;
        $('am-adjust-error').textContent = '';

        try {
            await request({
                action: 'adjust',
                attendance_id: $('am-adjust-id').value,
                check_in_at: $('am-adjust-in').value,
                check_out_at: $('am-adjust-out').value,
                reason: $('am-adjust-reason').value.trim(),
                csrf_token: csrf
            }, true);

            $('am-adjust-dialog').close();

            await refresh();
            message('Đã lưu điều chỉnh giờ công.');
        } catch (error) {
            $('am-adjust-error').textContent = error.message;
        } finally {
            button.disabled = false;
        }
    });

    async function openHistory(id) {
        const content = $('am-history-content');

        content.textContent = 'Đang tải lịch sử...';
        $('am-history-dialog').showModal();

        try {
            const data = await request({
                action: 'adjustment_history',
                attendance_id: id
            });

            clearChildren(content);

            if (!data.rows.length) {
                content.textContent = 'Chưa có điều chỉnh.';
                return;
            }

            data.rows.forEach(item => {
                const block = document.createElement('div');

                block.className = 'am-history-item';

                block.textContent = [
                    'Thời gian: ' +
                    formatDateTime(item.created_at),
                    'Vào ca cũ: ' +
                    formatDateTime(item.old_check_in_at),
                    'Ra ca cũ: ' +
                    formatDateTime(item.old_check_out_at),
                    'Vào ca mới: ' +
                    formatDateTime(item.new_check_in_at),
                    'Ra ca mới: ' +
                    formatDateTime(item.new_check_out_at),
                    'Người điều chỉnh: ' +
                    `${item.adjusted_by_code || '—'} - ${item.adjusted_by_name || '—'}`,
                    'Lý do: ' + (item.reason || '—')
                ].join('\n');

                content.appendChild(block);
            });
        } catch (error) {
            content.textContent = error.message;
        }
    }

    $('am-adjust-cancel').addEventListener('click', () => {
        $('am-adjust-dialog').close();
    });

    $('am-history-close').addEventListener('click', () => {
        $('am-history-dialog').close();
    });

    $('am-role').addEventListener('change', renderEmployeeFilter);

    $('am-filter').addEventListener('submit', async event => {
        event.preventDefault();

        if (busy) return;
        busy = true;

        try {
            await loadReport();
            message('');
        } catch (error) {
            message(error.message, true);
        } finally {
            busy = false;
        }
    });

    $('am-refresh').addEventListener('click', refresh);
    $('am-export').addEventListener('click', async () => {
        if (!$('am-filter').reportValidity()) {
            return;
        }

        const button = $('am-export');

        if (button.disabled) return;

        if ($('am-from').value > $('am-to').value) {
            message('Khoảng ngày không hợp lệ.', true);
            return;
        }

        const params = new URLSearchParams({
            from: $('am-from').value,
            to: $('am-to').value,
            role: $('am-role').value,
            user_id: $('am-user').value
        });

        button.disabled = true;
        button.textContent = 'Đang xuất...';

        try {
            const response = await fetch(
                `api/attendance-export.php?${params}`,
                {
                    credentials: 'same-origin',
                    cache: 'no-store'
                }
            );

            const contentType =
                response.headers.get('Content-Type') || '';

            if (
                !response.ok ||
                !contentType.includes(
                    'spreadsheetml.sheet'
                )
            ) {
                const result = await response
                    .json()
                    .catch(() => ({}));

                throw new Error(
                    result.message ||
                    'Không thể xuất báo cáo Excel.'
                );
            }

            const blob = await response.blob();
            const url = URL.createObjectURL(blob);

            const link = document.createElement('a');

            link.href = url;

            link.download =
                `Bao_cao_cham_cong_${params.get('from')}_${params.get('to')}.xlsx`;

            document.body.appendChild(link);
            link.click();
            link.remove();

            setTimeout(() => {
                URL.revokeObjectURL(url);
            }, 1000);

            message('Đã tạo báo cáo Excel thành công.');

        } catch (error) {
            message(error.message, true);

        } finally {
            button.disabled = false;
            button.textContent = 'Xuất Excel';
        }
    });

    const date = today();

    $('am-from').value = date.slice(0, 7) + '-01';
    $('am-to').value = date;

    const personal = $('attendance-page');
    const scheduleSection = $('attendance-schedule');

    if (scheduleSection) {
        window.addEventListener('smartdine:attendance-tab-switched', (event) => {
            if (event.detail?.tab === 'management') {
                refresh();
            }
        });
    } else if (personal) {
        const personalTab = $('am-tab-personal');
        const managerTab = $('am-tab-management');
        if (personalTab && managerTab) {
            const legacySwitch = (management) => {
                personal.hidden = management;
                root.hidden = !management;
                personalTab.classList.toggle('am-active', !management);
                managerTab.classList.toggle('am-active', management);
                personalTab.setAttribute('aria-pressed', String(!management));
                managerTab.setAttribute('aria-pressed', String(management));
                if (management) refresh();
            };
            personalTab.addEventListener('click', () => legacySwitch(false));
            managerTab.addEventListener('click', () => legacySwitch(true));
            legacySwitch(false);
        } else {
            refresh();
        }
    } else {
        refresh();
    }

    setInterval(() => {
        if (!root.hidden && !busy) {
            loadOverview().catch(error => {
                message(error.message, true);
            });
        }
    }, 30000);

    window.addEventListener('smartdine:qr-queue-changed', () => {
        if (!root.hidden && !busy) {
            loadOverview().catch(() => {});
            loadReport().catch(() => {});
        }
    });
});