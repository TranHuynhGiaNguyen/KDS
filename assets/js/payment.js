(() => {
    document.addEventListener('click', (event) => {
        if (event.target.closest('[data-print-invoice]')) window.print();
    });

    // Mã QR mời khách đánh giá phục vụ (màn hình thanh toán thành công và hóa đơn in)
    document.querySelectorAll('[data-rate-qr]').forEach((box) => {
        const qr = qrcode(0, 'M');
        qr.addData(box.dataset.rateQr);
        qr.make();
        box.innerHTML = qr.createSvgTag({ cellSize: 4, margin: 1, scalable: true });
    });

    const form = document.querySelector('[data-payment-form]');
    if (!form) return;

    const alerts = document.querySelector('#payment-alerts');
    const summary = document.querySelector('#bill-summary');
    const qrBox = form.querySelector('[data-qr-box]');
    const qrStatus = form.querySelector('[data-qr-status]');
    const qrContentEl = form.querySelector('[data-qr-content]');
    const cashInput = form.querySelector('[name="cash_received"]');
    const changeBox = form.querySelector('[data-cash-change]');
    const changeLabel = form.querySelector('[data-cash-change-label]');
    const changeValue = form.querySelector('[data-cash-change-value]');
    const applyButton = form.querySelector('[data-apply-discount]');
    const clearVoucherButton = form.querySelector('[data-clear-voucher]');
    const voucherFeedback = form.querySelector('[data-voucher-feedback]');
    const voucherFeedbackText = form.querySelector('[data-voucher-feedback-text]');
    const voucherCapAmountEl = document.querySelector('[data-voucher-cap-amount]');
    const payPendingNotice = form.querySelector('[data-pay-pending-apply]');
    const manualTypeSelect = form.querySelector('[name="discount_type"]');
    const manualValueInput = form.querySelector('[name="discount_value"]');
    const discountInputs = form.querySelectorAll('[name="discount_type"], [name="discount_value"], [name="voucher_code"]');
    const voucherSelect = form.querySelector('#select-active-voucher');
    const voucherInput = form.querySelector('#input-payment-voucher');
    const ratingLabel = form.querySelector('[data-pay-rating-label]');
    const ratingRadios = form.querySelectorAll('input[name="rating"]');
    const payRadios = form.querySelectorAll('input[name="pay"]');
    const payButton = form.querySelector('[data-pay-button]');
    const payBtnCashLabel = form.querySelector('[data-pay-btn-cash]');
    const payBtnQrLabel = form.querySelector('[data-pay-btn-qr]');

    let appliedVoucher = (form.dataset.appliedVoucher || '').trim().toUpperCase();
    let appliedDiscountType = form.dataset.appliedDiscountType || 'none';
    let appliedDiscountValue = form.dataset.appliedDiscountValue || '';
    let dirtyDiscount = false;

    const formatMoney = (amount) => `${new Intl.NumberFormat('vi-VN').format(Number(amount || 0))}đ`;

    const showError = (message) => {
        if (!alerts) return;
        alerts.replaceChildren();
        if (!message) return;

        const alert = document.createElement('div');
        alert.className = 'flash-alert flash-error';
        const text = document.createElement('span');
        text.textContent = message;
        alert.append(text);
        alerts.append(alert);
    };

    const syncPayMethodState = () => {
        const selected = form.querySelector('input[name="pay"]:checked')?.value || 'cash';
        const isQr = selected === 'qr';
        if (payButton) payButton.disabled = isQr || dirtyDiscount;
        if (payPendingNotice) payPendingNotice.hidden = !dirtyDiscount || isQr;
        if (payBtnCashLabel) payBtnCashLabel.hidden = isQr;
        if (payBtnQrLabel) payBtnQrLabel.hidden = !isQr;
    };

    const refreshDiscountPendingState = () => {
        const currentVoucher = voucherInput ? voucherInput.value.trim().toUpperCase() : '';
        const currentType = manualTypeSelect ? manualTypeSelect.value : 'none';
        const currentValue = manualValueInput ? manualValueInput.value.trim() : '';

        dirtyDiscount =
            currentVoucher !== appliedVoucher ||
            currentType !== appliedDiscountType ||
            currentValue !== appliedDiscountValue;

        if (clearVoucherButton) {
            clearVoucherButton.hidden = (appliedVoucher === '' && currentVoucher === '');
        }

        if (voucherFeedback && voucherFeedbackText) {
            if (dirtyDiscount) {
                voucherFeedback.classList.remove('is-applied');
                voucherFeedback.classList.add('is-pending');
                voucherFeedbackText.textContent =
                    'Bạn vừa thay đổi mã voucher hoặc mức giảm. Bấm "Áp dụng" để trừ tiền trên hóa đơn trước khi thanh toán.';
            }
        }
        syncPayMethodState();
    };

    payRadios.forEach((radio) => {
        radio.addEventListener('change', syncPayMethodState);
    });
    syncPayMethodState();

    form.addEventListener('submit', (event) => {
        const selected = form.querySelector('input[name="pay"]:checked')?.value || 'cash';
        if (selected === 'qr') {
            event.preventDefault();
            showError('Chuyển khoản QR chỉ tự động đóng bàn khi Webhook xác nhận tiền về tài khoản. Chọn Tiền mặt nếu thu tiền mặt.');
            return;
        }
        if (dirtyDiscount) {
            event.preventDefault();
            showError('Vui lòng bấm "Áp dụng" ở Bước 1 để tính lại tiền giảm trên hóa đơn trước khi xác nhận thanh toán.');
        }
    });

    if (ratingLabel && ratingRadios.length > 0) {
        ratingRadios.forEach((radio) => {
            radio.addEventListener('change', () => {
                ratingLabel.textContent = radio.dataset.ratingText || '';
            });
        });
    }

    const updateChange = () => {
        if (!cashInput || !changeBox || !changeLabel || !changeValue) return;
        if (cashInput.value === '') {
            changeBox.hidden = true;
            return;
        }

        const difference = Number(cashInput.value) - Number(form.dataset.total);
        changeBox.hidden = false;
        changeBox.classList.toggle('is-short', difference < 0);
        changeLabel.textContent = difference < 0 ? 'Còn thiếu' : 'Tiền thừa trả khách';
        changeValue.textContent = formatMoney(Math.abs(difference));
    };

    const renderQr = (payload) => {
        if (!qrBox) return;

        if (!payload) {
            qrBox.hidden = true;
            qrBox.replaceChildren();
            if (qrStatus) qrStatus.hidden = true;
            return;
        }

        qrBox.hidden = false;
        if (qrStatus) qrStatus.hidden = false;
        const qr = qrcode(0, 'M');
        qr.addData(payload);
        qr.make();
        qrBox.innerHTML = qr.createSvgTag({ cellSize: 5, margin: 2, scalable: true });
    };

    renderQr(form.dataset.qrPayload);

    const applyDiscount = async () => {
        const body = new FormData();
        body.set('table', form.dataset.table);
        discountInputs.forEach((input) => body.set(input.name, input.value));

        try {
            const response = await fetch(form.dataset.calculateUrl, { method: 'POST', body });
            const result = await response.json();

            if (!response.ok) {
                showError(result.error || 'Không thể áp dụng ưu đãi.');
                dirtyDiscount = true;
                syncPayMethodState();
                return;
            }

            showError('');
            summary.innerHTML = result.summary;
            form.dataset.total = result.total_raw;

            if (voucherCapAmountEl && typeof result.voucher_cap_amount !== 'undefined') {
                voucherCapAmountEl.textContent = formatMoney(result.voucher_cap_amount);
            }

            if (result.voucher_code) {
                appliedVoucher = String(result.voucher_code).toUpperCase();
                if (voucherInput) voucherInput.value = appliedVoucher;
                if (voucherSelect) voucherSelect.value = appliedVoucher;
                if (manualTypeSelect) manualTypeSelect.value = 'none';
                if (manualValueInput) manualValueInput.value = '';
                appliedDiscountType = 'none';
                appliedDiscountValue = '';

                if (voucherFeedback && voucherFeedbackText) {
                    voucherFeedback.classList.remove('is-pending');
                    voucherFeedback.classList.add('is-applied');
                    const capLabel = result.capped_by_50 ? ' (đã chạm trần tối đa 50% hóa đơn)' : '';
                    voucherFeedbackText.innerHTML =
                        `✓ Đang áp dụng mã <b>${appliedVoucher}</b> — Giảm <b>−${result.discount_amount}</b>${capLabel} · Còn thanh toán <b>${result.total}</b>.`;
                }
            } else {
                appliedVoucher = '';
                if (voucherInput) voucherInput.value = '';
                if (voucherSelect) voucherSelect.value = '';
                appliedDiscountType = result.discount_type || 'none';
                appliedDiscountValue = Number(result.discount_value || 0) > 0 ? String(result.discount_value) : '';

                if (voucherFeedback && voucherFeedbackText) {
                    voucherFeedback.classList.remove('is-pending');
                    if (Number(result.discount_amount_raw || 0) > 0) {
                        voucherFeedback.classList.add('is-applied');
                        voucherFeedbackText.innerHTML =
                            `✓ Đang áp dụng giảm giá thủ công <b>−${result.discount_amount}</b> · Còn thanh toán <b>${result.total}</b>.`;
                    } else {
                        voucherFeedback.classList.remove('is-applied');
                        voucherFeedbackText.textContent =
                            'Chưa áp dụng mã giảm giá. Nhập hoặc chọn voucher rồi bấm "Áp dụng" để giảm tiền trước khi thanh toán (trần tối đa 50% hóa đơn).';
                    }
                }
            }

            dirtyDiscount = false;
            if (clearVoucherButton) clearVoucherButton.hidden = (appliedVoucher === '');
            syncPayMethodState();
            updateChange();
            renderQr(result.qr_payload);
            if (qrContentEl && result.transfer_content) {
                qrContentEl.textContent = result.transfer_content;
            }
            document.querySelectorAll('[data-bill-total]').forEach((element) => {
                element.textContent = result.total;
            });
        } catch (error) {
            showError('Không thể kết nối máy chủ. Vui lòng thử lại.');
        }
    };

    if (voucherSelect && voucherInput) {
        voucherSelect.addEventListener('change', () => {
            voucherInput.value = voucherSelect.value;
            if (voucherSelect.value) {
                if (manualTypeSelect) manualTypeSelect.value = 'none';
                if (manualValueInput) manualValueInput.value = '';
            }
            applyDiscount();
        });
    }

    if (voucherInput) {
        voucherInput.addEventListener('input', () => {
            if (voucherSelect && voucherSelect.value !== voucherInput.value.trim().toUpperCase()) {
                voucherSelect.value = '';
            }
            refreshDiscountPendingState();
        });
    }

    if (manualTypeSelect) {
        manualTypeSelect.addEventListener('change', () => {
            if (manualTypeSelect.value !== 'none') {
                if (voucherInput) voucherInput.value = '';
                if (voucherSelect) voucherSelect.value = '';
            } else if (manualValueInput) {
                manualValueInput.value = '';
            }
            refreshDiscountPendingState();
        });
    }

    if (manualValueInput) {
        manualValueInput.addEventListener('input', () => {
            if (manualValueInput.value.trim() !== '' && manualTypeSelect && manualTypeSelect.value === 'none') {
                manualTypeSelect.value = 'amount';
            }
            if (manualValueInput.value.trim() !== '') {
                if (voucherInput) voucherInput.value = '';
                if (voucherSelect) voucherSelect.value = '';
            }
            refreshDiscountPendingState();
        });
    }

    if (clearVoucherButton) {
        clearVoucherButton.addEventListener('click', () => {
            if (voucherInput) voucherInput.value = '';
            if (voucherSelect) voucherSelect.value = '';
            applyDiscount();
        });
    }

    if (applyButton) {
        applyButton.addEventListener('click', applyDiscount);
    }
    if (cashInput) {
        cashInput.addEventListener('input', updateChange);
        updateChange();
    }

    discountInputs.forEach((input) => {
        input.addEventListener('keydown', (event) => {
            if (event.key !== 'Enter') return;
            event.preventDefault();
            applyDiscount();
        });
    });

    // Tự động kiểm tra trạng thái thanh toán (webhook ngân hàng hoặc xác nhận từ thiết bị khác)
    const statusUrl = form.dataset.statusUrl || '';
    const orderId = Number(form.dataset.orderId || 0);
    let paymentCompleted = false;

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
                    qrStatus.textContent = 'Đã nhận chuyển khoản thành công! Đang chuyển sang hóa đơn...';
                    qrStatus.classList.remove('is-error');
                    qrStatus.classList.add('is-paid');
                }
                const targetUrl = status.redirect_url
                    || `index.php?page=payment&table=${encodeURIComponent(form.dataset.table || '')}&invoice=${encodeURIComponent(status.invoice_id || 0)}`;
                setTimeout(() => {
                    window.location.href = targetUrl;
                }, 600);
            }
        } catch (e) {
            // Bỏ qua lỗi mạng tạm thời khi polling
        }
    };

    if (statusUrl && orderId > 0) {
        setInterval(pollPaymentStatus, 2500);
    }
})();