/**
 * SmartDine - Điều khiển nút "Phân tích bằng AI" (4 ô gọn: Doanh thu, Giờ đông nhất, Món bán chạy, Hàng sắp hết).
 * Render hoàn toàn bằng createElement + textContent.
 */
(() => {
    const panel = document.querySelector('[data-ai-report-panel]');
    if (!panel) return;

    const apiUrl = panel.dataset.apiUrl || 'api/ai-report.php';
    const csrfToken = panel.dataset.csrfToken || '';
    const mode = panel.dataset.mode || 'day';
    const date = panel.dataset.date || '';
    const month = panel.dataset.month || '';
    const startDate = panel.dataset.startDate || '';
    const endDate = panel.dataset.endDate || '';

    const runBtn = panel.querySelector('[data-ai-report-run]');
    const refreshBtn = panel.querySelector('[data-ai-report-refresh]');
    const statusEl = panel.querySelector('[data-ai-report-status]');
    const outputEl = panel.querySelector('[data-ai-report-output]');
    const metaEl = panel.querySelector('[data-ai-report-meta]');

    let busy = false;

    const clearChildren = (node) => {
        if (!node) return;
        while (node.firstChild) {
            node.removeChild(node.firstChild);
        }
    };

    const setStatus = (text, kind = 'info') => {
        if (!statusEl) return;
        if (!text) {
            statusEl.hidden = true;
            statusEl.textContent = '';
            return;
        }
        statusEl.hidden = false;
        statusEl.className = `ai-report-status is-${kind}`;
        statusEl.textContent = text;
    };

    const setButtonsDisabled = (disabled) => {
        busy = disabled;
        if (runBtn) runBtn.disabled = disabled;
        if (refreshBtn) refreshBtn.disabled = disabled;
    };

    const buildMetricCard = (icon, titleText, bodyText, cardClass) => {
        const box = document.createElement('div');
        box.className = `ai-report-block ${cardClass}`;

        const h4 = document.createElement('h4');
        h4.textContent = `${icon} ${titleText}`;
        box.appendChild(h4);

        const p = document.createElement('p');
        p.className = 'ai-report-card-text';
        p.textContent = bodyText || 'Chưa có dữ liệu trong kỳ này.';
        box.appendChild(p);

        return box;
    };

    const renderAnalysis = (data) => {
        clearChildren(outputEl);
        const analysis = data.analysis || {};
        const peakTitle = data.peak_kind === 'day' ? 'Ngày đông nhất' : 'Khung giờ đông nhất';

        const grid = document.createElement('div');
        grid.className = 'ai-report-grid-4';
        grid.appendChild(buildMetricCard('💰', 'Doanh thu vs kỳ trước', analysis.revenue_insight, 'is-act'));
        grid.appendChild(buildMetricCard('⏰', peakTitle, analysis.peak_time_insight, 'is-good'));
        grid.appendChild(buildMetricCard('🔥', 'Món bán chạy nhất', analysis.top_dish_insight, 'is-hot'));
        grid.appendChild(buildMetricCard('📦', 'Cảnh báo hàng sắp hết', analysis.low_stock_insight, 'is-warn'));
        outputEl.appendChild(grid);

        const summaryBox = document.createElement('div');
        summaryBox.className = 'ai-report-summary';

        const summaryP = document.createElement('p');
        summaryP.className = 'ai-report-summary-line';
        const label = document.createElement('strong');
        label.textContent = 'Kết luận: ';
        summaryP.appendChild(label);
        summaryP.appendChild(document.createTextNode(String(analysis.summary || '')));
        summaryBox.appendChild(summaryP);

        if (Array.isArray(analysis.actions) && analysis.actions.length > 0) {
            const ul = document.createElement('ul');
            ul.className = 'ai-report-action-list';
            analysis.actions.forEach((act) => {
                const li = document.createElement('li');
                li.textContent = String(act);
                ul.appendChild(li);
            });
            summaryBox.appendChild(ul);
        }

        outputEl.appendChild(summaryBox);
        outputEl.hidden = false;

        if (metaEl) {
            const cacheLabel = data.cached ? 'Từ bộ nhớ đệm (0 token)' : 'Vừa phân tích mới';
            const timeStr = data.generated_at ? ` · ${data.generated_at}` : '';
            metaEl.textContent = `${data.period || ''} · ${data.source || ''} · ${cacheLabel}${timeStr}`;
            metaEl.hidden = false;
        }
        if (refreshBtn) {
            refreshBtn.hidden = false;
        }
    };

    const executeAnalysis = async (refresh = false) => {
        if (busy) return;
        setButtonsDisabled(true);
        setStatus('AI đang tổng hợp 4 chỉ số cần thiết...', 'loading');

        try {
            const res = await fetch(apiUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': csrfToken,
                },
                body: JSON.stringify({
                    csrf_token: csrfToken,
                    mode,
                    date,
                    month,
                    start_date: startDate,
                    end_date: endDate,
                    refresh,
                }),
            });

            const data = await res.json().catch(() => null);
            if (!res.ok || !data || !data.success) {
                setStatus((data && data.message) || `Không phân tích được bằng AI (HTTP ${res.status}).`, 'error');
                return;
            }

            setStatus('', 'info');
            renderAnalysis(data);
        } catch (err) {
            setStatus('Lỗi kết nối máy chủ khi gọi AI. Vui lòng thử lại.', 'error');
        } finally {
            setButtonsDisabled(false);
        }
    };

    runBtn?.addEventListener('click', () => executeAnalysis(false));
    refreshBtn?.addEventListener('click', () => executeAnalysis(true));
})();
