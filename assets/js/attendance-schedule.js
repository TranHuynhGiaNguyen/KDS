document.addEventListener('DOMContentLoaded', () => {
    'use strict';

    const root = document.getElementById('attendance-schedule');
    if (!root) return;

    const personalSection = document.getElementById('attendance-page');
    const managerSection = document.getElementById('attendance-management');
    const tabPersonal = document.getElementById('am-tab-personal');
    const tabSchedule = document.getElementById('am-tab-schedule');
    const tabManagement = document.getElementById('am-tab-management');
    const quickViewScheduleBtn = document.getElementById('attendance-open-schedule');

    const api = root.dataset.api;
    const csrf = root.dataset.csrf || '';
    const canManage = root.dataset.canManage === '1';

    const TIMELINE_START_MIN = 480; // 08:00
    const TIMELINE_END_MIN = 1440;  // 24:00 (00:00)
    const TIMELINE_SPAN = TIMELINE_END_MIN - TIMELINE_START_MIN; // 960 phút

    const AREA_TITLES = {
        QL: 'QL · Quản lý',
        BOH: 'BOH · Bếp',
        FOH: 'FOH · Phục vụ & Quầy'
    };

    let state = {
        mode: 'day',
        date: root.dataset.today || '',
        areaFilter: '',
        onlyMe: false,
        loadedOnce: false,
        loading: false,
        data: null
    };

    const $ = (id) => document.getElementById(id);

    function setTab(activeTab) {
        const showPersonal = activeTab === 'personal';
        const showSchedule = activeTab === 'schedule';
        const showManagement = activeTab === 'management' && !!managerSection;

        if (personalSection) personalSection.hidden = !showPersonal;
        root.hidden = !showSchedule;
        if (managerSection) managerSection.hidden = !showManagement;

        if (tabPersonal) {
            tabPersonal.classList.toggle('am-active', showPersonal);
            tabPersonal.setAttribute('aria-pressed', String(showPersonal));
        }
        if (tabSchedule) {
            tabSchedule.classList.toggle('am-active', showSchedule);
            tabSchedule.setAttribute('aria-pressed', String(showSchedule));
        }
        if (tabManagement) {
            tabManagement.classList.toggle('am-active', showManagement);
            tabManagement.setAttribute('aria-pressed', String(showManagement));
        }

        if (showSchedule) {
            loadSchedule();
        }

        window.dispatchEvent(
            new CustomEvent('smartdine:attendance-tab-switched', {
                detail: { tab: activeTab }
            })
        );
    }

    if (tabPersonal) {
        tabPersonal.addEventListener('click', () => setTab('personal'));
    }
    if (tabSchedule) {
        tabSchedule.addEventListener('click', () => setTab('schedule'));
    }
    if (tabManagement) {
        tabManagement.addEventListener('click', () => setTab('management'));
    }
    if (quickViewScheduleBtn) {
        quickViewScheduleBtn.addEventListener('click', () => setTab('schedule'));
    }

    function showMessage(text, isError = false) {
        const box = $('sched-message');
        if (!box) return;
        box.textContent = text || '';
        box.classList.toggle('is-error', Boolean(isError && text));
    }

    function formatMin(minute, endAsMidnight = true) {
        if (minute >= 1440) return endAsMidnight ? '00:00' : '24:00';
        const h = Math.floor(Math.max(0, minute) / 60);
        const m = Math.max(0, minute) % 60;
        return `${String(h).padStart(2, '0')}:${String(m).padStart(2, '0')}`;
    }

    function formatDisplayDate(isoDate) {
        if (!isoDate) return '—';
        const parts = isoDate.split('-');
        if (parts.length !== 3) return isoDate;
        const dt = new Date(`${isoDate}T12:00:00+07:00`);
        const dayNames = ['Chủ nhật', 'Thứ 2', 'Thứ 3', 'Thứ 4', 'Thứ 5', 'Thứ 6', 'Thứ 7'];
        const dayName = Number.isNaN(dt.getTime()) ? '' : dayNames[dt.getDay()];
        return `${dayName ? dayName + ', ' : ''}${parts[2]}/${parts[1]}/${parts[0]}`;
    }

    function addDays(isoDate, deltaDays) {
        const dt = new Date(`${isoDate}T12:00:00Z`);
        dt.setUTCDate(dt.getUTCDate() + deltaDays);
        return dt.toISOString().slice(0, 10);
    }

    async function apiGet(mode, date) {
        const q = new URLSearchParams({
            action: 'schedule',
            mode,
            date
        });
        const res = await fetch(`${api}?${q}`, {
            credentials: 'same-origin',
            cache: 'no-store'
        });
        const json = await res.json();
        if (!res.ok || !json.success) {
            throw new Error(json.message || 'Không thể tải lịch làm việc.');
        }
        return json.data;
    }

    async function apiPost(payload) {
        const res = await fetch(api, {
            method: 'POST',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrf
            },
            body: JSON.stringify({
                ...payload,
                csrf_token: csrf
            })
        });
        const json = await res.json();
        if (!res.ok || !json.success) {
            throw new Error(json.message || 'Thao tác không thành công.');
        }
        return json;
    }

    async function loadSchedule() {
        if (state.loading) return;
        state.loading = true;
        try {
            const data = await apiGet(state.mode, state.date);
            state.data = data;
            state.date = data.date;
            state.loadedOnce = true;

            const picker = $('sched-date-picker');
            if (picker) picker.value = data.date;

            render();
        } catch (err) {
            showMessage(err.message, true);
        } finally {
            state.loading = false;
        }
    }

    function getFilteredEmployees() {
        if (!state.data) return [];
        return state.data.employees.filter((emp) => {
            if (state.onlyMe && !emp.is_me) return false;
            if (state.areaFilter && emp.area !== state.areaFilter) return false;
            return true;
        });
    }

    function renderStats() {
        const s = state.data?.summary || {};
        $('sched-stat-shifts').textContent = String(s.total_shifts ?? 0);
        $('sched-stat-hours').textContent = `${s.total_hours ?? 0}h`;
        $('sched-stat-my').textContent = `${s.my_shifts ?? 0} ca · ${s.my_hours ?? 0}h`;
        $('sched-stat-staff').textContent = String(s.scheduled_staff_count ?? 0);
    }

    function clearChildren(el) {
        if (!el) return;
        while (el.firstChild) {
            el.removeChild(el.firstChild);
        }
    }

    function renderCoverageGrid() {
        const grid = $('sched-coverage-grid');
        if (!grid || !state.data) return;
        clearChildren(grid);

        const cov = state.data.coverage || [];
        const corner = document.createElement('div');
        corner.className = 'sched-cov-head';
        corner.textContent = 'Bộ phận';
        grid.appendChild(corner);

        cov.forEach((slot) => {
            const head = document.createElement('div');
            head.className = 'sched-cov-head';
            head.textContent = slot.label;
            grid.appendChild(head);
        });

        ['BOH', 'FOH'].forEach((areaKey) => {
            const labelCell = document.createElement('div');
            labelCell.className = 'sched-cov-area';
            labelCell.textContent = areaKey;
            grid.appendChild(labelCell);

            cov.forEach((slot) => {
                const info = slot[areaKey];
                const cell = document.createElement('div');
                cell.className = `sched-cov-cell is-${info.status}`;
                cell.textContent = info.text;
                cell.title = `${areaKey} (${slot.label}): Đã xếp ${info.scheduled} / Định mức ${info.target}`;
                grid.appendChild(cell);
            });
        });
    }

    function attachBarDrag(bar, shift, track, employeesById) {
        const resizeL = bar.querySelector('.sched-resize-l');
        const resizeR = bar.querySelector('.sched-resize-r');
        const labelEl = bar.querySelector('.sched-bar-label');

        const startDrag = (mode, downEvent) => {
            downEvent.stopPropagation();
            if (downEvent.button !== 0) return;

            const trackRect = track.getBoundingClientRect();
            if (!trackRect.width) return;

            const startX = downEvent.clientX;
            const origStart = shift.start_minute;
            const origEnd = shift.end_minute;
            let curStart = origStart;
            let curEnd = origEnd;
            let dragged = false;

            const snap = downEvent.shiftKey ? 15 : 30;
            bar.classList.add('is-dragging');

            const onMove = (moveEvent) => {
                const dx = moveEvent.clientX - startX;
                if (Math.abs(dx) > 4) dragged = true;

                const rawDeltaMin = (dx / trackRect.width) * TIMELINE_SPAN;
                const deltaMin = Math.round(rawDeltaMin / snap) * snap;

                if (mode === 'move') {
                    const duration = origEnd - origStart;
                    let nextStart = origStart + deltaMin;
                    nextStart = Math.max(360, Math.min(TIMELINE_END_MIN - duration, nextStart));
                    curStart = nextStart;
                    curEnd = nextStart + duration;
                } else if (mode === 'left') {
                    curStart = Math.max(360, Math.min(origEnd - 30, origStart + deltaMin));
                    curEnd = origEnd;
                } else if (mode === 'right') {
                    curStart = origStart;
                    curEnd = Math.min(TIMELINE_END_MIN, Math.max(origStart + 30, origEnd + deltaMin));
                }

                const visStart = Math.max(TIMELINE_START_MIN, curStart);
                const visEnd = Math.min(TIMELINE_END_MIN, curEnd);
                const leftPct = Math.max(0, ((visStart - TIMELINE_START_MIN) / TIMELINE_SPAN) * 100);
                const widthPct = Math.max(2, ((visEnd - visStart) / TIMELINE_SPAN) * 100);
                bar.style.left = `${leftPct}%`;
                bar.style.width = `${widthPct}%`;
                if (labelEl) {
                    labelEl.textContent = `${formatMin(curStart, false)}-${formatMin(curEnd, true)}`;
                }
            };

            const onUp = async () => {
                document.removeEventListener('pointermove', onMove);
                document.removeEventListener('pointerup', onUp);
                bar.classList.remove('is-dragging');

                if (!dragged) {
                    openShiftModalForEdit(shift, employeesById.get(shift.user_id));
                    return;
                }

                if (curStart === origStart && curEnd === origEnd) return;

                try {
                    const res = await apiPost({
                        action: 'update_shift',
                        id: shift.id,
                        start_minute: curStart,
                        end_minute: curEnd
                    });
                    showMessage(res.message);
                    await loadSchedule();
                } catch (err) {
                    showMessage(err.message, true);
                    await loadSchedule();
                }
            };

            document.addEventListener('pointermove', onMove);
            document.addEventListener('pointerup', onUp);
        };

        if (resizeL) resizeL.addEventListener('pointerdown', (e) => startDrag('left', e));
        if (resizeR) resizeR.addEventListener('pointerdown', (e) => startDrag('right', e));
        bar.addEventListener('pointerdown', (e) => {
            if (e.target.closest('.sched-resize')) return;
            startDrag('move', e);
        });
    }

    function renderDayTimeline() {
        const container = $('sched-timeline');
        if (!container || !state.data) return;
        clearChildren(container);

        const dayLabel = formatDisplayDate(state.data.date);
        $('sched-day-period-label').textContent = dayLabel;
        $('sched-timeline-title').textContent = `Lịch ngày ${dayLabel}`;

        const copyBtn = $('sched-btn-copy');
        if (copyBtn) copyBtn.textContent = 'Sao chép hôm trước';

        // Header trục giờ
        const header = document.createElement('div');
        header.className = 'sched-tl-header';

        const corner = document.createElement('div');
        corner.className = 'sched-tl-corner';
        corner.innerHTML = '<span>Nhân viên / Vị trí</span><span>Giờ ngày</span>';
        header.appendChild(corner);

        const axis = document.createElement('div');
        axis.className = 'sched-tl-axis';

        const phases = document.createElement('div');
        phases.className = 'sched-tl-phases';
        [
            { title: 'Mở ca', start: 480, end: 630 },
            { title: 'Vận hành sáng', start: 630, end: 870 },
            { title: 'Giao ca', start: 870, end: 1020 },
            { title: 'Vận hành tối', start: 1020, end: 1320 },
            { title: 'Đóng ca', start: 1320, end: 1440 }
        ].forEach((p) => {
            const div = document.createElement('div');
            div.className = 'sched-tl-phase';
            div.style.left = `${((p.start - TIMELINE_START_MIN) / TIMELINE_SPAN) * 100}%`;
            div.style.width = `${((p.end - p.start) / TIMELINE_SPAN) * 100}%`;
            div.textContent = p.title;
            phases.appendChild(div);
        });
        axis.appendChild(phases);

        const hoursRow = document.createElement('div');
        hoursRow.className = 'sched-tl-hours';
        for (let h = 8; h < 24; h++) {
            const col = document.createElement('div');
            col.className = 'sched-tl-hour';
            const leftSpan = document.createElement('span');
            leftSpan.textContent = `${String(h).padStart(2, '0')}h`;
            col.appendChild(leftSpan);
            if (h === 23) {
                const rightSpan = document.createElement('span');
                rightSpan.textContent = '00h';
                col.appendChild(rightSpan);
            }
            hoursRow.appendChild(col);
        }
        axis.appendChild(hoursRow);
        header.appendChild(axis);
        container.appendChild(header);

        const employees = getFilteredEmployees();
        if (employees.length === 0) {
            const empty = document.createElement('div');
            empty.style.padding = '28px';
            empty.style.textAlign = 'center';
            empty.style.color = '#64748b';
            empty.textContent = 'Không có nhân viên phù hợp với bộ lọc hiện tại.';
            container.appendChild(empty);
            return;
        }

        const empById = new Map(employees.map((e) => [e.id, e]));
        const shiftsByEmp = new Map();
        (state.data.shifts || []).forEach((s) => {
            if (!shiftsByEmp.has(s.user_id)) shiftsByEmp.set(s.user_id, []);
            shiftsByEmp.get(s.user_id).push(s);
        });

        // Đường kẻ giờ hiện tại nếu xem hôm nay
        let nowLinePct = null;
        if (state.data.date === state.data.today) {
            const now = new Date();
            const curMin = now.getHours() * 60 + now.getMinutes();
            if (curMin >= TIMELINE_START_MIN && curMin <= TIMELINE_END_MIN) {
                nowLinePct = ((curMin - TIMELINE_START_MIN) / TIMELINE_SPAN) * 100;
            }
        }

        ['QL', 'BOH', 'FOH'].forEach((areaKey) => {
            const groupEmps = employees.filter((e) => e.area === areaKey);
            if (groupEmps.length === 0) return;

            const group = document.createElement('div');
            group.className = 'sched-tl-group';

            const rail = document.createElement('div');
            rail.className = `sched-area-rail is-${areaKey.toLowerCase()}`;
            rail.textContent = areaKey;
            group.appendChild(rail);

            const rowsWrap = document.createElement('div');
            rowsWrap.className = 'sched-tl-group-rows';

            groupEmps.forEach((emp) => {
                const empShifts = shiftsByEmp.get(emp.id) || [];
                const totalHours = empShifts.reduce((sum, s) => sum + Number(s.duration_hours || 0), 0);

                const row = document.createElement('div');
                row.className = 'sched-tl-row' + (emp.is_me ? ' is-me' : '');

                const empCell = document.createElement('div');
                empCell.className = 'sched-emp-cell';

                const typeBadge = document.createElement('span');
                const shiftType = empShifts[0]?.shift_type || emp.shift_type || 'FT';
                typeBadge.className = `sched-type-badge is-${shiftType.toLowerCase()}`;
                typeBadge.textContent = shiftType;

                const meta = document.createElement('div');
                meta.className = 'sched-emp-meta';

                const nameLine = document.createElement('div');
                nameLine.className = 'sched-emp-name';
                nameLine.textContent = emp.fullname;
                if (emp.is_me) {
                    const meTag = document.createElement('span');
                    meTag.className = 'sched-me-tag';
                    meTag.textContent = 'Bạn';
                    nameLine.appendChild(meTag);
                }

                const posLine = document.createElement('div');
                posLine.className = 'sched-emp-pos';
                const posSpan = document.createElement('span');
                posSpan.textContent = empShifts[0]?.position_label || emp.position_label;
                const hoursSpan = document.createElement('b');
                hoursSpan.textContent = totalHours > 0 ? `${Number(totalHours.toFixed(1))}h` : 'Nghỉ';
                posLine.append(posSpan, hoursSpan);

                meta.append(nameLine, posLine);
                empCell.append(typeBadge, meta);

                const track = document.createElement('div');
                track.className = 'sched-track' + (canManage ? ' can-manage' : '');

                if (nowLinePct !== null) {
                    const nowLine = document.createElement('div');
                    nowLine.className = 'sched-now-line';
                    nowLine.style.left = `${nowLinePct}%`;
                    track.appendChild(nowLine);
                }

                if (canManage) {
                    track.addEventListener('click', (e) => {
                        if (e.target.closest('.sched-bar')) return;
                        const rect = track.getBoundingClientRect();
                        const pct = Math.max(0, Math.min(1, (e.clientX - rect.left) / rect.width));
                        const clickedMin = Math.min(1410, TIMELINE_START_MIN + Math.floor((pct * TIMELINE_SPAN) / 30) * 30);
                        const defaultEnd = Math.min(TIMELINE_END_MIN, clickedMin + 360);
                        openShiftModalForCreate(emp.id, state.data.date, clickedMin, Math.min(TIMELINE_END_MIN, Math.max(clickedMin + 30, defaultEnd)));
                    });
                }

                empShifts.forEach((s) => {
                    const visStart = Math.max(TIMELINE_START_MIN, s.start_minute);
                    const visEnd = Math.min(TIMELINE_END_MIN, s.end_minute);
                    if (visEnd <= visStart) return;

                    const leftPct = ((visStart - TIMELINE_START_MIN) / TIMELINE_SPAN) * 100;
                    const widthPct = ((visEnd - visStart) / TIMELINE_SPAN) * 100;

                    const bar = document.createElement('div');
                    bar.className = `sched-bar is-${(s.area || emp.area).toLowerCase()}`;
                    bar.style.left = `${leftPct}%`;
                    bar.style.width = `${widthPct}%`;
                    bar.title = `${emp.fullname} (${s.position_label}): ${s.time_range}${s.shift_name ? ' · ' + s.shift_name : ''}`;

                    if (canManage) {
                        const rL = document.createElement('div');
                        rL.className = 'sched-resize sched-resize-l';
                        const rR = document.createElement('div');
                        rR.className = 'sched-resize sched-resize-r';
                        bar.appendChild(rL);
                        bar.appendChild(rR);
                    }

                    const label = document.createElement('span');
                    label.className = 'sched-bar-label';
                    if (s.start_minute < TIMELINE_START_MIN) {
                        const early = document.createElement('span');
                        early.className = 'sched-early-badge';
                        early.textContent = 'Sớm';
                        bar.appendChild(early);
                    }
                    label.textContent = s.time_range;
                    bar.appendChild(label);

                    if (canManage) {
                        attachBarDrag(bar, s, track, empById);
                    } else {
                        bar.addEventListener('click', () => openDetailModal(s, emp));
                    }

                    track.appendChild(bar);
                });

                row.append(empCell, track);
                rowsWrap.appendChild(row);
            });

            group.appendChild(rowsWrap);
            container.appendChild(group);
        });
    }

    function renderWeekMatrix() {
        const thead = $('sched-week-head');
        const tbody = $('sched-week-body');
        if (!thead || !tbody || !state.data) return;
        clearChildren(thead);
        clearChildren(tbody);

        const days = state.data.days || [];
        const ws = state.data.week_start ? state.data.week_start.split('-').reverse().slice(0, 2).join('/') : '';
        const we = state.data.week_end ? state.data.week_end.split('-').reverse().slice(0, 2).join('/') : '';
        $('sched-week-title').textContent = `Lịch tuần ${state.data.week_number || ''} (${ws} – ${we})`;

        const copyBtn = $('sched-btn-copy');
        if (copyBtn) copyBtn.textContent = 'Sao chép tuần trước';

        const headRow = document.createElement('tr');
        const empTh = document.createElement('th');
        empTh.textContent = 'Nhân viên / Bộ phận';
        headRow.appendChild(empTh);

        days.forEach((d) => {
            const th = document.createElement('th');
            if (d.date === state.data.today) th.className = 'sched-week-today-col';

            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'sched-week-day-btn';
            btn.textContent = `${d.short_label} · ${d.day_month}`;
            btn.title = `Mở lịch chi tiết ngày ${formatDisplayDate(d.date)}`;
            btn.addEventListener('click', () => {
                state.mode = 'day';
                state.date = d.date;
                updateModeButtons();
                loadSchedule();
            });
            th.appendChild(btn);

            const hc = state.data.daily_headcounts?.[d.date];
            if (hc) {
                const mini = document.createElement('div');
                mini.className = 'sched-week-cov-mini';
                mini.textContent = `BOH: ${hc.BOH} · FOH: ${hc.FOH}`;
                th.appendChild(mini);
            }
            headRow.appendChild(th);
        });

        const totalTh = document.createElement('th');
        totalTh.textContent = 'Tổng tuần';
        headRow.appendChild(totalTh);
        thead.appendChild(headRow);

        const employees = getFilteredEmployees();
        if (employees.length === 0) {
            const tr = document.createElement('tr');
            const td = document.createElement('td');
            td.colSpan = days.length + 2;
            td.style.textAlign = 'center';
            td.style.padding = '24px';
            td.style.color = '#64748b';
            td.textContent = 'Không có nhân viên phù hợp với bộ lọc.';
            tr.appendChild(td);
            tbody.appendChild(tr);
            return;
        }

        const shiftMap = new Map();
        (state.data.shifts || []).forEach((s) => {
            const key = `${s.user_id}|${s.work_date}`;
            if (!shiftMap.has(key)) shiftMap.set(key, []);
            shiftMap.get(key).push(s);
        });

        ['QL', 'BOH', 'FOH'].forEach((areaKey) => {
            const groupEmps = employees.filter((e) => e.area === areaKey);
            if (groupEmps.length === 0) return;

            const groupTr = document.createElement('tr');
            groupTr.className = 'sched-week-group-row';
            const groupTd = document.createElement('td');
            groupTd.colSpan = days.length + 2;
            groupTd.textContent = AREA_TITLES[areaKey] || areaKey;
            groupTr.appendChild(groupTd);
            tbody.appendChild(groupTr);

            groupEmps.forEach((emp) => {
                const tr = document.createElement('tr');
                tr.className = 'sched-week-emp-row' + (emp.is_me ? ' is-me' : '');

                const nameTd = document.createElement('td');
                const top = document.createElement('div');
                top.className = 'sched-emp-name';
                top.textContent = emp.fullname;
                if (emp.is_me) {
                    const me = document.createElement('span');
                    me.className = 'sched-me-tag';
                    me.textContent = 'Bạn';
                    top.appendChild(me);
                }
                const sub = document.createElement('div');
                sub.style.fontSize = '12px';
                sub.style.color = '#64748b';
                sub.style.marginTop = '2px';
                sub.textContent = `${emp.position_label} · ${emp.shift_type}`;
                nameTd.append(top, sub);
                tr.appendChild(nameTd);

                let weekHours = 0;
                let weekShifts = 0;

                days.forEach((d) => {
                    const td = document.createElement('td');
                    td.className = 'sched-week-cell' + (d.date === state.data.today ? ' sched-week-today-col' : '');

                    const cellShifts = shiftMap.get(`${emp.id}|${d.date}`) || [];
                    const list = document.createElement('div');
                    list.className = 'sched-week-pills';

                    cellShifts.forEach((s) => {
                        weekShifts++;
                        weekHours += Number(s.duration_hours || 0);

                        const pill = document.createElement('button');
                        pill.type = 'button';
                        pill.className = `sched-week-pill is-${(s.area || emp.area).toLowerCase()}`;
                        const strong = document.createElement('span');
                        strong.textContent = s.time_range;
                        const small = document.createElement('small');
                        small.textContent = s.shift_name || s.position_label;
                        pill.append(strong, small);
                        pill.addEventListener('click', () => {
                            if (canManage) {
                                openShiftModalForEdit(s, emp);
                            } else {
                                openDetailModal(s, emp);
                            }
                        });
                        list.appendChild(pill);
                    });

                    if (cellShifts.length === 0 && !canManage) {
                        const empty = document.createElement('span');
                        empty.className = 'sched-week-empty';
                        empty.textContent = '—';
                        td.appendChild(empty);
                    } else {
                        td.appendChild(list);
                    }

                    if (canManage) {
                        const addBtn = document.createElement('button');
                        addBtn.type = 'button';
                        addBtn.className = 'sched-week-add-btn';
                        addBtn.textContent = '+';
                        addBtn.title = `Phân ca cho ${emp.fullname} ngày ${d.day_month}`;
                        addBtn.addEventListener('click', () => openShiftModalForCreate(emp.id, d.date, 540, 900));
                        td.appendChild(addBtn);
                    }

                    tr.appendChild(td);
                });

                const sumTd = document.createElement('td');
                sumTd.style.textAlign = 'center';
                sumTd.style.fontWeight = '700';
                sumTd.innerHTML = `${Number(weekHours.toFixed(1))}h<br><small style="color:#64748b;font-weight:500;">${weekShifts} ca</small>`;
                tr.appendChild(sumTd);

                tbody.appendChild(tr);
            });
        });
    }

    function render() {
        if (!state.data) return;
        renderStats();
        const isDay = state.mode === 'day';
        $('sched-day-view').hidden = !isDay;
        $('sched-week-view').hidden = isDay;
        if (isDay) {
            renderCoverageGrid();
            renderDayTimeline();
        } else {
            renderWeekMatrix();
        }
    }

    function updateModeButtons() {
        const isDay = state.mode === 'day';
        $('sched-mode-day').classList.toggle('sched-mode-active', isDay);
        $('sched-mode-week').classList.toggle('sched-mode-active', !isDay);
        $('sched-mode-day').setAttribute('aria-pressed', String(isDay));
        $('sched-mode-week').setAttribute('aria-pressed', String(!isDay));
    }

    // POPULATE TIME OPTIONS (06:00 -> 24:00)
    function populateTimeSelects(selectedStart = '09:00', selectedEnd = '17:00') {
        const startSel = $('sched-form-start');
        const endSel = $('sched-form-end');
        if (!startSel || !endSel) return;

        const build = (sel, minM, maxM, selectedVal, isEnd) => {
            clearChildren(sel);
            const seen = new Set();
            for (let m = minM; m <= maxM; m += 30) {
                const val = formatMin(m, false);
                seen.add(val);
                const opt = document.createElement('option');
                opt.value = val;
                opt.textContent = m === 1440 ? '00:00 (24:00 đóng ca)' : val;
                sel.appendChild(opt);
            }
            if (selectedVal && !seen.has(selectedVal)) {
                const opt = document.createElement('option');
                opt.value = selectedVal;
                opt.textContent = selectedVal;
                sel.appendChild(opt);
            }
            sel.value = selectedVal;
        };

        build(startSel, 360, 1410, selectedStart, false);
        build(endSel, 390, 1440, selectedEnd, true);
    }

    function getWeekDaysForDate(anchorDate) {
        const dt = new Date(`${anchorDate}T12:00:00Z`);
        if (Number.isNaN(dt.getTime())) return state.data?.days || [];
        const isoDay = dt.getUTCDay() === 0 ? 7 : dt.getUTCDay();
        const monday = new Date(dt);
        monday.setUTCDate(dt.getUTCDate() - (isoDay - 1));
        const shortLabels = ['T2', 'T3', 'T4', 'T5', 'T6', 'T7', 'CN'];
        const days = [];
        for (let i = 0; i < 7; i++) {
            const cur = new Date(monday);
            cur.setUTCDate(monday.getUTCDate() + i);
            const iso = cur.toISOString().slice(0, 10);
            const [, mm, dd] = iso.split('-');
            days.push({
                date: iso,
                short_label: shortLabels[i],
                day_month: `${dd}/${mm}`
            });
        }
        return days;
    }

    function populateBatchDays(anchorDate) {
        const wrap = $('sched-batch-days');
        if (!wrap) return;
        clearChildren(wrap);
        getWeekDaysForDate(anchorDate).forEach((d) => {
            const lbl = document.createElement('label');
            lbl.className = 'sched-day-chip';
            const cb = document.createElement('input');
            cb.type = 'checkbox';
            cb.value = d.date;
            cb.checked = d.date === anchorDate;
            const span = document.createElement('span');
            span.textContent = `${d.short_label} (${d.day_month})`;
            lbl.append(cb, span);
            wrap.appendChild(lbl);
        });
    }

    function populateUserDropdown(selectedUserId) {
        const sel = $('sched-form-user');
        if (!sel || !state.data) return;
        clearChildren(sel);
        state.data.employees.forEach((emp) => {
            const opt = document.createElement('option');
            opt.value = String(emp.id);
            opt.textContent = `${emp.fullname} (${emp.area} · ${emp.position_label})`;
            sel.appendChild(opt);
        });
        if (selectedUserId) sel.value = String(selectedUserId);
    }

    function syncFormEmpDefaults() {
        const sel = $('sched-form-user');
        if (!sel || !state.data || $('sched-form-id').value !== '') return;
        const emp = state.data.employees.find((e) => e.id === Number(sel.value));
        if (!emp) return;
        $('sched-form-area').value = emp.area;
        $('sched-form-position').value = emp.position_label;
        $('sched-form-type').value = emp.shift_type || 'FT';
    }

    function openShiftModalForCreate(userId = 0, date = '', startMin = 510, endMin = 900) {
        const dlg = $('sched-modal-shift');
        if (!dlg || !state.data) return;

        $('sched-form-id').value = '';
        $('sched-modal-title').textContent = 'Phân ca làm việc mới';
        $('sched-modal-delete').hidden = true;
        $('sched-batch-days-wrap').hidden = false;
        $('sched-modal-error').textContent = '';

        const targetDate = date || state.data.date;
        const defaultUid = userId || state.data.employees[0]?.id || 0;
        populateUserDropdown(defaultUid);
        $('sched-form-date').value = targetDate;
        populateTimeSelects(formatMin(startMin, false), formatMin(endMin, false));
        populateBatchDays(targetDate);

        const emp = state.data.employees.find((e) => e.id === Number(defaultUid));
        $('sched-form-area').value = emp?.area || 'FOH';
        $('sched-form-position').value = emp?.position_label || '';
        $('sched-form-type').value = emp?.shift_type || 'FT';
        $('sched-form-name').value = '';
        $('sched-form-note').value = '';

        dlg.showModal();
    }

    function openShiftModalForEdit(shift, emp) {
        const dlg = $('sched-modal-shift');
        if (!dlg || !state.data) return;

        $('sched-form-id').value = String(shift.id);
        $('sched-modal-title').textContent = `Cập nhật ca — ${emp?.fullname || ''}`;
        $('sched-modal-delete').hidden = false;
        $('sched-batch-days-wrap').hidden = true;
        $('sched-modal-error').textContent = '';

        populateUserDropdown(shift.user_id);
        $('sched-form-date').value = shift.work_date;
        populateTimeSelects(shift.start_time, shift.end_time_input || formatMin(shift.end_minute, false));
        $('sched-form-area').value = shift.area;
        $('sched-form-position').value = shift.position_label;
        $('sched-form-type').value = shift.shift_type;
        $('sched-form-name').value = shift.shift_name;
        $('sched-form-note').value = shift.note;

        dlg.showModal();
    }

    function openDetailModal(shift, emp) {
        const dlg = $('sched-modal-detail');
        const list = $('sched-detail-list');
        if (!dlg || !list) return;
        clearChildren(list);

        const rows = [
            ['Nhân viên', `${emp?.fullname || '—'} (${emp?.employee_code || ''})`],
            ['Ngày làm', formatDisplayDate(shift.work_date)],
            ['Khung giờ', `${shift.time_range} (${shift.duration_hours} giờ)`],
            ['Bộ phận / Vị trí', `${shift.area} · ${shift.position_label}`],
            ['Loại ca', shift.shift_type === 'FT' ? 'FT (Toàn thời gian)' : 'PT (Bán thời gian)'],
            ['Tên ca', shift.shift_name || '—'],
            ['Ghi chú', shift.note || 'Không có']
        ];
        rows.forEach(([label, val]) => {
            const div = document.createElement('div');
            const dt = document.createElement('dt');
            dt.textContent = label;
            const dd = document.createElement('dd');
            dd.textContent = val;
            div.append(dt, dd);
            list.appendChild(div);
        });

        dlg.showModal();
    }

    function openTargetsModal() {
        const dlg = $('sched-modal-targets');
        const table = $('sched-targets-table');
        if (!dlg || !table || !state.data) return;
        clearChildren(table);
        $('sched-targets-error').textContent = '';

        const targets = state.data.targets || { BOH: {}, FOH: {} };
        const thead = document.createElement('thead');
        const hTr = document.createElement('tr');
        const areaTh = document.createElement('th');
        areaTh.textContent = 'Khu vực';
        hTr.appendChild(areaTh);
        for (let h = 8; h < 24; h++) {
            const th = document.createElement('th');
            th.textContent = `${String(h).padStart(2, '0')}h`;
            hTr.appendChild(th);
        }
        thead.appendChild(hTr);

        const tbody = document.createElement('tbody');
        ['BOH', 'FOH'].forEach((areaKey) => {
            const tr = document.createElement('tr');
            const nameTd = document.createElement('td');
            nameTd.style.fontWeight = '700';
            nameTd.textContent = areaKey === 'BOH' ? 'Bếp (BOH)' : 'Phục vụ (FOH)';
            tr.appendChild(nameTd);

            for (let h = 8; h < 24; h++) {
                const td = document.createElement('td');
                const inp = document.createElement('input');
                inp.type = 'number';
                inp.min = '0';
                inp.max = '30';
                inp.dataset.area = areaKey;
                inp.dataset.hour = String(h);
                inp.value = String(targets[areaKey]?.[h] ?? 1);
                td.appendChild(inp);
                tr.appendChild(td);
            }
            tbody.appendChild(tr);
        });

        table.append(thead, tbody);
        dlg.showModal();
    }

    // FIX ID ALIAS: form hidden id is sched-form-id (also guard reference cleanly)
    const hiddenIdInput = $('sched-form-id');
    if (hiddenIdInput) {
        // Ensure helper above doesn't reference wrong id
    }

    // Gắn sự kiện điều khiển chung
    $('sched-mode-day')?.addEventListener('click', () => {
        if (state.mode === 'day') return;
        state.mode = 'day';
        updateModeButtons();
        loadSchedule();
    });

    $('sched-mode-week')?.addEventListener('click', () => {
        if (state.mode === 'week') return;
        state.mode = 'week';
        updateModeButtons();
        loadSchedule();
    });

    $('sched-prev')?.addEventListener('click', () => {
        state.date = addDays(state.date || root.dataset.today, state.mode === 'week' ? -7 : -1);
        loadSchedule();
    });

    $('sched-next')?.addEventListener('click', () => {
        state.date = addDays(state.date || root.dataset.today, state.mode === 'week' ? 7 : 1);
        loadSchedule();
    });

    $('sched-today-btn')?.addEventListener('click', () => {
        state.date = root.dataset.today || '';
        loadSchedule();
    });

    $('sched-date-picker')?.addEventListener('change', (e) => {
        if (!e.target.value) return;
        state.date = e.target.value;
        loadSchedule();
    });

    $('sched-refresh')?.addEventListener('click', loadSchedule);

    document.querySelectorAll('[data-area-filter]').forEach((pill) => {
        pill.addEventListener('click', () => {
            document.querySelectorAll('[data-area-filter]').forEach((p) => p.classList.remove('is-active'));
            pill.classList.add('is-active');
            state.areaFilter = pill.dataset.areaFilter || '';
            render();
        });
    });

    $('sched-only-me')?.addEventListener('change', (e) => {
        state.onlyMe = Boolean(e.target.checked);
        render();
    });

    if (canManage) {
        $('sched-btn-add')?.addEventListener('click', () => openShiftModalForCreate());
        $('sched-form-user')?.addEventListener('change', syncFormEmpDefaults);
        $('sched-form-date')?.addEventListener('change', (e) => {
            if ($('sched-form-id')?.value === '') populateBatchDays(e.target.value);
        });

        document.querySelectorAll('.sched-preset-btn').forEach((btn) => {
            btn.addEventListener('click', () => {
                const [st, en] = (btn.dataset.preset || '').split('-');
                if (st && en) {
                    populateTimeSelects(st, en);
                    if (!$('sched-form-name').value.trim()) {
                        $('sched-form-name').value = btn.dataset.name || '';
                    }
                }
            });
        });

        $('sched-modal-close')?.addEventListener('click', () => $('sched-modal-shift')?.close());
        $('sched-modal-cancel')?.addEventListener('click', () => $('sched-modal-shift')?.close());

        $('sched-shift-form')?.addEventListener('submit', async (e) => {
            e.preventDefault();
            const errBox = $('sched-modal-error');
            errBox.textContent = '';

            const shiftId = Number($('sched-form-id')?.value || 0);
            const saveBtn = $('sched-modal-save');
            saveBtn.disabled = true;

            try {
                const basePayload = {
                    user_id: Number($('sched-form-user').value),
                    work_date: $('sched-form-date').value,
                    start_time: $('sched-form-start').value,
                    end_time: $('sched-form-end').value,
                    area: $('sched-form-area').value,
                    position_label: $('sched-form-position').value,
                    shift_type: $('sched-form-type').value,
                    shift_name: $('sched-form-name').value,
                    note: $('sched-form-note').value
                };

                let res;
                if (shiftId > 0) {
                    res = await apiPost({ action: 'update_shift', id: shiftId, ...basePayload });
                } else {
                    const checkedDates = Array.from(document.querySelectorAll('#sched-batch-days input:checked')).map((i) => i.value);
                    if (checkedDates.length > 1) {
                        res = await apiPost({ action: 'create_shift', ...basePayload, work_dates: checkedDates });
                    } else {
                        if (checkedDates.length === 1) basePayload.work_date = checkedDates[0];
                        res = await apiPost({ action: 'create_shift', ...basePayload });
                    }
                }

                $('sched-modal-shift').close();
                showMessage(res.message);
                await loadSchedule();
            } catch (err) {
                errBox.textContent = err.message;
            } finally {
                saveBtn.disabled = false;
            }
        });

        $('sched-modal-delete')?.addEventListener('click', async () => {
            const shiftId = Number($('sched-form-id')?.value || 0);
            if (shiftId <= 0) return;
            const errBox = $('sched-modal-error');
            errBox.textContent = '';
            try {
                const res = await apiPost({ action: 'delete_shift', id: shiftId });
                $('sched-modal-shift').close();
                showMessage(res.message);
                await loadSchedule();
            } catch (err) {
                errBox.textContent = err.message;
            }
        });

        $('sched-btn-copy')?.addEventListener('click', async () => {
            try {
                const res = await apiPost({
                    action: 'copy_previous',
                    mode: state.mode,
                    date: state.date
                });
                showMessage(res.message);
                await loadSchedule();
            } catch (err) {
                showMessage(err.message, true);
            }
        });

        $('sched-btn-targets')?.addEventListener('click', openTargetsModal);
        $('sched-targets-close')?.addEventListener('click', () => $('sched-modal-targets')?.close());
        $('sched-targets-cancel')?.addEventListener('click', () => $('sched-modal-targets')?.close());

        $('sched-targets-form')?.addEventListener('submit', async (e) => {
            e.preventDefault();
            const targets = { BOH: {}, FOH: {} };
            document.querySelectorAll('#sched-targets-table input').forEach((inp) => {
                targets[inp.dataset.area][inp.dataset.hour] = Number(inp.value || 0);
            });
            try {
                const res = await apiPost({ action: 'save_targets', targets });
                $('sched-modal-targets').close();
                showMessage(res.message);
                await loadSchedule();
            } catch (err) {
                $('sched-targets-error').textContent = err.message;
            }
        });
    } else {
        $('sched-detail-close')?.addEventListener('click', () => $('sched-modal-detail')?.close());
        $('sched-detail-ok')?.addEventListener('click', () => $('sched-modal-detail')?.close());
    }

    // Kiểm tra tham số ?tab=schedule khi vào trang Chấm công
    const params = new URLSearchParams(window.location.search);
    if (params.get('tab') === 'schedule') {
        setTab('schedule');
    } else {
        setTab('personal');
    }
});
