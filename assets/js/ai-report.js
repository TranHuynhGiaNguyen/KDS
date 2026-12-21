/**
 * SmartDine - Điều khiển khối "Trợ lý AI Phân tích Doanh thu & Kho" trên trang Quản trị.
 * Render hoàn toàn bằng createElement + textContent (không dùng innerHTML, không dùng replaceChildren).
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
    const form = panel.querySelector('[data-ai-report-form]');
    const input = panel.querySelector('[data-ai-report-input]');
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
        const submitBtn = form ? form.querySelector('button[type="submit"]') : null;
        if (submitBtn) submitBtn.disabled = disabled;
        panel.querySelectorAll('[data-ai-report-chip]').forEach((b) => { b.disabled = disabled; });
    };

    const buildListBlock = (titleText, items, blockClass) => {
        if (!Array.isArray(items) || items.length === 0) return null;
        const box = document.createElement('div');
        box.className = `ai-report-block ${blockClass}`;

        const h4 = document.createElement('h4');
        h4.textContent = titleText;
        box.appendChild(h4);

        const ul = document.createElement('ul');
        items.forEach((item) => {
            const li = document.createElement('li');
            li.textContent = String(item);
            ul.appendChild(li);
        });
        box.appendChild(ul);
        return box;
    };

    const renderAnalysis = (data) => {
        clearChildren(outputEl);
        const analysis = data.analysis || {};

        const summaryBox = document.createElement('div');
        summaryBox.className = 'ai-report-summary';
        const summaryLabel = document.createElement('strong');
        summaryLabel.textContent = 'Nhận định tổng quan: ';
        summaryBox.appendChild(summaryLabel);
        summaryBox.appendChild(document.createTextNode(String(analysis.summary || '')));
        outputEl.appendChild(summaryBox);

        const grid = document.createElement('div');
        grid.className = 'ai-report-grid';
        const b1 = buildListBlock('Điểm nổi bật', analysis.highlights, 'is-good');
        const b2 = buildListBlock('Cần chú ý / Rủi ro', analysis.risks, 'is-warn');
        const b3 = buildListBlock('Đề xuất hành động', analysis.actions, 'is-act');
        if (b1) grid.appendChild(b1);
        if (b2) grid.appendChild(b2);
        if (b3) grid.appendChild(b3);
        if (grid.childNodes.length > 0) {
            outputEl.appendChild(grid);
        }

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

    const executeAnalysis = async ({ question = '', refresh = false } = {}) => {
        if (busy) return;
        setButtonsDisabled(true);
        setStatus('AI đang tổng hợp số liệu và phân tích...', 'loading');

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
                    question,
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

    runBtn?.addEventListener('click', () => executeAnalysis({ question: '', refresh: false }));
    refreshBtn?.addEventListener('click', () => executeAnalysis({ question: '', refresh: true }));

    panel.querySelectorAll('[data-ai-report-chip]').forEach((chip) => {
        chip.addEventListener('click', () => {
            const q = chip.dataset.aiReportChip || '';
            if (input) input.value = q;
            executeAnalysis({ question: q, refresh: false });
        });
    });

    form?.addEventListener('submit', (e) => {
        e.preventDefault();
        const q = (input ? input.value : '').trim();
        executeAnalysis({ question: q, refresh: false });
    });
})();
