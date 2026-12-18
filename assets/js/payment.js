(() => {
    const clearChildren = (el) => {
        if (!el) return;
        while (el.firstChild) {
            el.removeChild(el.firstChild);
        }
    };

    const formatMoney = (amount) => `${new Intl.NumberFormat('vi-VN').format(Math.max(0, Math.round(Number(amount || 0))))} đ`;

    // Vẽ mã QR khai báo hóa đơn VAT trên màn hình Hoàn thành & hóa đơn in
    const renderDataQr = (selector) => {
        document.querySelectorAll(selector).forEach((box) => {
            const url = box.dataset.vatQr || box.dataset.rateQr;
            if (!url || typeof qrcode !== 'function') return;
            const qr = qrcode(0, 'M');
            qr.addData(url);
            qr.make();
            box.innerHTML = qr.createSvgTag({ cellSize: 4, margin: 1, scalable: true });
        });
    };

    renderDataQr('[data-vat-qr]');
    renderDataQr('[data-rate-qr]');

    document.querySelectorAll('[data-print-invoice]').forEach((btn) => {
        btn.addEventListener('click', () => window.print());
    });

    const shell = document.getElementById('pk-shell');
    const form = document.querySelector('[data-payment-form]');
    if (!form || !shell) return;

    const alerts = document.querySelector('#payment-alerts');
    const backLink = document.querySelector('[data-pk-back]');
    const backDefaultHref = backLink ? backLink.getAttribute('href') : 'index.php?page=staff';

    const panel1 = document.querySelector('[data-pk-panel="1"]');
    const panel2 = document.querySelector('[data-pk-panel="2"]');
    const step2Footer = document.querySelector('[data-pk-step2-only]');
    const nextBtn = document.querySelector('[data-pk-next-btn]');
    const openPayBtn = document.querySelector('[data-pk-open-pay]');
    const stepBtns = document.querySelectorAll('[data-pk-goto]');
    const line1 = document.querySelector('[data-pk-line="1"]');

    const voucherInput = form.querySelector('#input-payment-voucher');
    const applyBtn = form.querySelector('[data-apply-discount]');
    const clearBtn = form.querySelector('[data-clear-voucher]');
    const voucherFeedback = form.querySelector('[data-voucher-feedback]');
    const voucherFeedbackText = form.querySelector('[data-voucher-feedback-text]');
    const voucherCapEl = form.querySelector('[data-voucher-cap-amount]');

    const discountRow = form.querySelector('[data-discount-row]');
    const discountLabel = form.querySelector('[data-discount-label]');
    const discountAmountEl = form.querySelector('[data-discount-amount]');
    const vatLabel = form.querySelector('[data-vat-label]');
    const vatAmountEl = form.querySelector('[data-bill-vat]');
    const tipRow = form.querySelector('[data-tip-row]');
    const tipDisplay = form.querySelector('[data-tip-display]');

    const tipHidden = form.querySelector('#pk-tip-hidden');
    const tipInput = form.querySelector('#pk-tip-input');
    const tipPresetBtns = form.querySelectorAll('[data-tip-preset]');

    const waiterHidden = form.querySelector('#pk-waiter-hidden');
    const waiterSelect = form.querySelector('#pk-waiter-select');
    const staffAvatar = form.querySelector('[data-staff-avatar]');
    const staffName = form.querySelector('[data-staff-name]');
    const staffRating = form.querySelector('[data-staff-rating]');

    const vatCheckbox = form.querySelector('#pk-vat-checkbox');
    const ratingRadios = form.querySelectorAll('input[name="rating"]');
    const ratingLabel = form.querySelector('[data-pk-rating-label]');
    const ratingCommentInput = form.querySelector('#pk-rating-comment');

    const modal = form.querySelector('#pk-pay-modal');
    const closeModalBtns = form.querySelectorAll('[data-pk-close-modal]');
    const payHidden = form.querySelector('#pk-pay-hidden');
    const payTabs = form.querySelectorAll('[data-pay-tab]');
    const payPanes = form.querySelectorAll('[data-pay-pane]');
    const cashInput = form.querySelector('#pk-cash-input');
    const quickCashBox = form.querySelector('[data-quick-cash]');
    const changeBox = form.querySelector('[data-cash-change]');
    const changeLabel = form.querySelector('[data-cash-change-label]');
    const changeValue = form.querySelector('[data-cash-change-value]');
    const qrBox = form.querySelector('[data-qr-box]');
    const qrStatus = form.querySelector('[data-qr-status]');
    const qrContentEl = form.querySelector('[data-qr-content]');

    let currentStep = Number(shell.dataset.initialStep || 1);
    let billTotal = Number(form.dataset.total || 0);
    let tipAmount = Math.max(0, Number(form.dataset.tip || 0));
    let appliedVoucher = (form.dataset.appliedVoucher || '').trim().toUpperCase();
    let paymentCompleted = false;

    const payableTotal = () => Math.max(0, billTotal + tipAmount);

    const showError = (message) => {
        if (!alerts) return;
        clearChildren(alerts);
        if (!message) return;

        const alert = document.createElement('div');
        alert.className = 'flash-alert flash-error';
        const span = document.createElement('span');
        span.textContent = message;
        alert.appendChild(span);
        alerts.appendChild(alert);
    };

    const setStep = (step) => {
        currentStep = step === 2 ? 2 : 1;
        if (panel1) panel1.classList.toggle('is-hidden', currentStep !== 1);
        if (panel2) panel2.classList.toggle('is-hidden', currentStep !== 2);
        if (step2Footer) step2Footer.classList.toggle('is-hidden', currentStep !== 2);
        if (nextBtn) nextBtn.hidden = currentStep !== 1;
        if (openPayBtn) openPayBtn.hidden = currentStep !== 2;

        stepBtns.forEach((btn) => {
            const target = Number(btn.dataset.pkGoto);
            const dot = btn.querySelector('.pk-step-dot');
            btn.classList.remove('is-active', 'is-done');
            if (target === currentStep) {
                btn.classList.add('is-active');
                if (dot) dot.textContent = '';
            } else if (target < currentStep) {
                btn.classList.add('is-done');
                if (dot) dot.textContent = '✓';
            } else if (dot) {
                dot.textContent = '';
            }
        });
        if (line1) line1.classList.toggle('is-done', currentStep >= 2);
    };

    if (backLink) {
        backLink.addEventListener('click', (event) => {
            if (currentStep === 2) {
                event.preventDefault();
                setStep(1);
                return;
            }
            backLink.setAttribute('href', backDefaultHref);
        });
    }

    if (nextBtn) {
        nextBtn.addEventListener('click', () => setStep(2));
    }

    stepBtns.forEach((btn) => {
        btn.addEventListener('click', () => {
            const target = Number(btn.dataset.pkGoto || 1);
            if (target === 1 || target === 2) setStep(target);
        });
    });

    const renderQr = (payload) => {
        if (!qrBox) return;
        if (!payload) {
            qrBox.hidden = true;
            clearChildren(qrBox);
            return;
        }
        if (typeof qrcode !== 'function') return;
        qrBox.hidden = false;
        const qr = qrcode(0, 'M');
        qr.addData(payload);
        qr.make();
        qrBox.innerHTML = qr.createSvgTag({ cellSize: 5, margin: 2, scalable: true });
    };

    renderQr(form.dataset.qrPayload);

    const updateTotalsUi = () => {
        const grand = payableTotal();
        form.dataset.total = String(billTotal);
        form.dataset.tip = String(tipAmount);
        form.dataset.payable = String(grand);
        if (tipHidden) tipHidden.value = String(tipAmount);

        if (tipRow) tipRow.hidden = tipAmount <= 0;
        if (tipDisplay) tipDisplay.textContent = `+${formatMoney(tipAmount)}`;

        document.querySelectorAll('[data-payable-total]').forEach((el) => {
            el.textContent = formatMoney(grand);
        });

        tipPresetBtns.forEach((btn) => {
            btn.classList.toggle('is-selected', Number(btn.dataset.tipPreset || 0) === tipAmount);
        });

        renderQuickCash();
        updateChange();
    };

    const renderQuickCash = () => {
        if (!quickCashBox) return;
        clearChildren(quickCashBox);
        const total = payableTotal();
        if (total <= 0) return;

        const suggestions = [total];
        [50000, 100000, 200000, 500000].forEach((step) => {
            const rounded = Math.ceil(total / step) * step;
            if (rounded > total && suggestions.indexOf(rounded) === -1) {
                suggestions.push(rounded);
            }
        });
        suggestions.slice(0, 4).forEach((amt) => {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.textContent = amt === total ? 'Đưa đủ' : formatMoney(amt);
            btn.addEventListener('click', () => {
                if (cashInput) {
                    cashInput.value = String(amt);
                    updateChange();
                }
            });
            quickCashBox.appendChild(btn);
        });
    };

    const updateChange = () => {
        if (!cashInput || !changeBox || !changeLabel || !changeValue) return;
        if (cashInput.value === '') {
            changeBox.hidden = true;
            return;
        }
        const diff = Number(cashInput.value) - payableTotal();
        changeBox.hidden = false;
        changeBox.classList.toggle('is-short', diff < 0);
        changeLabel.textContent = diff < 0 ? 'Còn thiếu' : 'Tiền thừa trả khách';
        changeValue.textContent = formatMoney(Math.abs(diff));
    };

    const syncStateToServer = async (voucherOverride = null) => {
        const body = new FormData();
        body.set('table', form.dataset.table || '');
        body.set('voucher_code', voucherOverride !== null ? voucherOverride : (voucherInput ? voucherInput.value.trim() : appliedVoucher));
        body.set('tip_amount', String(tipAmount));
        body.set('vat_requested', vatCheckbox && vatCheckbox.checked ? '1' : '0');
        body.set('waiter_id', waiterHidden ? waiterHidden.value : '0');
        if (ratingRadios.length > 0) {
            const checkedStar = form.querySelector('input[name="rating"]:checked');
            body.set('rating', checkedStar ? checkedStar.value : '0');
            body.set('rating_comment', ratingCommentInput ? ratingCommentInput.value.trim() : '');
        }

        const response = await fetch(form.dataset.calculateUrl, { method: 'POST', body });
        const result = await response.json();
        if (!response.ok) {
            throw new Error(result.error || 'Không thể cập nhật hóa đơn.');
        }

        billTotal = Number(result.total_raw || 0);
        appliedVoucher = result.voucher_code ? String(result.voucher_code).toUpperCase() : '';
        if (voucherInput && voucherOverride === null) {
            voucherInput.value = appliedVoucher;
        }
        if (clearBtn) clearBtn.hidden = appliedVoucher === '';

        document.querySelectorAll('[data-bill-subtotal]').forEach((el) => {
            el.textContent = formatMoney(result.subtotal_raw || 0);
        });
        if (voucherCapEl && typeof result.voucher_cap_amount !== 'undefined') {
            voucherCapEl.textContent = formatMoney(result.voucher_cap_amount);
        }
        if (discountRow) {
            const discRaw = Number(result.discount_amount_raw || 0);
            discountRow.hidden = discRaw <= 0;
            if (discountLabel) {
                discountLabel.textContent = appliedVoucher ? `Voucher ${appliedVoucher}` : 'Giảm giá';
            }
            if (discountAmountEl) {
                discountAmountEl.textContent = `−${formatMoney(discRaw)}`;
            }
        }
        if (vatLabel && result.vat_rate !== undefined) {
            vatLabel.textContent = `VAT (${Math.round(Number(result.vat_rate) * 1000) / 10}%)`;
        }
        if (vatAmountEl) {
            vatAmountEl.textContent = formatMoney(result.vat_raw || 0);
        }

        renderQr(result.qr_payload);
        if (qrContentEl && result.transfer_content) {
            qrContentEl.textContent = result.transfer_content;
        }
        updateTotalsUi();
        return result;
    };

    const applyVoucher = async (codeOverride = null) => {
        const codeToApply = codeOverride !== null ? codeOverride : (voucherInput ? voucherInput.value.trim() : '');
        try {
            const result = await syncStateToServer(codeToApply);
            showError('');
            if (voucherFeedback && voucherFeedbackText) {
                voucherFeedback.classList.remove('is-error');
                if (result.voucher_code) {
                    voucherFeedback.classList.add('is-applied');
                    const capNote = result.capped_by_50 ? ' (trần tối đa 50%)' : '';
                    voucherFeedbackText.textContent = `✓ Đang áp dụng mã ${result.voucher_code} — Giảm −${formatMoney(result.discount_amount_raw || 0)}${capNote}.`;
                } else {
                    voucherFeedback.classList.remove('is-applied');
                    voucherFeedbackText.textContent = `Tối đa 50% tạm tính hóa đơn (tối đa ${formatMoney(result.voucher_cap_amount || 0)}).`;
                }
            }
        } catch (err) {
            if (voucherFeedback && voucherFeedbackText) {
                voucherFeedback.classList.remove('is-applied');
                voucherFeedback.classList.add('is-error');
                voucherFeedbackText.textContent = err.message;
            }
            showError(err.message);
        }
    };

    if (applyBtn) {
        applyBtn.addEventListener('click', () => applyVoucher());
    }
    if (clearBtn) {
        clearBtn.addEventListener('click', () => {
            if (voucherInput) voucherInput.value = '';
            applyVoucher('');
        });
    }
    if (voucherInput) {
        voucherInput.addEventListener('keydown', (e) => {
            if (e.key !== 'Enter') return;
            e.preventDefault();
            applyVoucher();
        });
    }

    // Tip nhân viên
    tipPresetBtns.forEach((btn) => {
        btn.addEventListener('click', () => {
            const val = Math.max(0, Number(btn.dataset.tipPreset || 0));
            tipAmount = tipAmount === val ? 0 : val;
            if (tipInput) tipInput.value = tipAmount > 0 ? String(tipAmount) : '';
            updateTotalsUi();
        });
    });

    if (tipInput) {
        tipInput.addEventListener('input', () => {
            const clean = tipInput.value.replace(/\D+/g, '');
            tipAmount = clean === '' ? 0 : Number(clean);
            updateTotalsUi();
        });
    }

    // Đánh giá sao inline (role staff)
    if (ratingRadios.length > 0 && ratingLabel) {
        ratingRadios.forEach((radio) => {
            radio.addEventListener('change', () => {
                ratingLabel.textContent = radio.dataset.ratingText || '';
            });
        });
    }

    // Đổi nhân viên phục vụ
    if (waiterSelect) {
        waiterSelect.addEventListener('change', () => {
            const opt = waiterSelect.options[waiterSelect.selectedIndex];
            if (waiterHidden) waiterHidden.value = waiterSelect.value;
            if (staffAvatar) staffAvatar.textContent = opt.dataset.initials || 'NV';
            if (staffName) staffName.textContent = opt.dataset.name || 'Chưa chọn nhân viên';
            if (staffRating) {
                const avg = opt.dataset.avg || '';
                clearChildren(staffRating);
                if (avg) {
                    const text1 = document.createTextNode('Điểm đánh giá: ');
                    const star = document.createElement('span');
                    star.className = 'pk-star';
                    star.textContent = '★';
                    const space = document.createTextNode(' ');
                    const b = document.createElement('b');
                    b.textContent = avg;
                    staffRating.appendChild(text1);
                    staffRating.appendChild(star);
                    staffRating.appendChild(space);
                    staffRating.appendChild(b);
                } else {
                    staffRating.textContent = 'Chưa có đánh giá';
                }
            }
        });
    }

    // Chọn tab Tiền mặt / Chuyển khoản QR trong modal
    const setPayTab = (method) => {
        const chosen = method === 'qr' ? 'qr' : 'cash';
        if (payHidden) payHidden.value = chosen;
        payTabs.forEach((tab) => tab.classList.toggle('is-active', tab.dataset.payTab === chosen));
        payPanes.forEach((pane) => pane.classList.toggle('is-hidden', pane.dataset.payPane !== chosen));
    };

    payTabs.forEach((tab) => {
        tab.addEventListener('click', () => {
            setPayTab(tab.dataset.payTab);
            if (tab.dataset.payTab === 'qr') {
                syncStateToServer(appliedVoucher).catch((err) => showError(err.message));
            }
        });
    });

    if (openPayBtn && modal) {
        openPayBtn.addEventListener('click', async () => {
            try {
                await syncStateToServer(appliedVoucher);
                showError('');
            } catch (err) {
                showError(err.message);
            }
            updateTotalsUi();
            modal.hidden = false;
            if (payHidden && payHidden.value === 'cash' && cashInput) {
                cashInput.focus();
            }
        });
    }

    closeModalBtns.forEach((btn) => {
        btn.addEventListener('click', () => {
            if (modal) modal.hidden = true;
        });
    });

    if (modal) {
        modal.addEventListener('click', (event) => {
            if (event.target === modal) modal.hidden = true;
        });
    }

    if (cashInput) {
        cashInput.addEventListener('input', updateChange);
    }

    form.addEventListener('submit', (event) => {
        const chosen = payHidden ? payHidden.value : 'cash';
        if (chosen === 'qr') {
            event.preventDefault();
            showError('Chuyển khoản QR chỉ tự động đóng bàn khi Webhook xác nhận tiền về tài khoản. Chọn Tiền mặt nếu thu tiền mặt.');
            return;
        }
        const paid = cashInput ? Number(cashInput.value || 0) : 0;
        if (paid < payableTotal()) {
            event.preventDefault();
            showError(`Tiền khách đưa chưa đủ. Cần tối thiểu ${formatMoney(payableTotal())}.`);
            if (cashInput) cashInput.focus();
            return;
        }
        // Đồng bộ lại input voucher về mã đã áp dụng để không gửi mã chưa bấm Áp dụng
        if (voucherInput) voucherInput.value = appliedVoucher;
    });

    // Polling trạng thái Webhook thanh toán QR
    const statusUrl = form.dataset.statusUrl || '';
    const orderId = Number(form.dataset.orderId || 0);

    const pollPaymentStatus = async () => {
        if (paymentCompleted || !statusUrl || orderId <= 0 || document.hidden) return;
        try {
            const url = `${statusUrl}?table=${encodeURIComponent(form.dataset.table || '')}&order_id=${orderId}`;
            const response = await fetch(url, { cache: 'no-store' });
            if (!response.ok) return;
            const status = await response.json();
            if (status && status.paid) {
                paymentCompleted = true;
                if (qrStatus) {
                    qrStatus.textContent = 'Đã nhận chuyển khoản thành công! Đang chuyển sang hoàn thành...';
                    qrStatus.classList.remove('is-error');
                    qrStatus.classList.add('is-paid');
                }
                const targetUrl = status.redirect_url
                    || `index.php?page=payment&table=${encodeURIComponent(form.dataset.table || '')}&invoice=${encodeURIComponent(status.invoice_id || 0)}`;
                setTimeout(() => {
                    window.location.href = targetUrl;
                }, 500);
            }
        } catch (e) {
            // Bỏ qua lỗi mạng thoáng qua
        }
    };

    if (statusUrl && orderId > 0) {
        setInterval(pollPaymentStatus, 2500);
        document.addEventListener('visibilitychange', () => {
            if (!document.hidden) pollPaymentStatus();
        });
    }

    setStep(currentStep);
    updateTotalsUi();
})();
