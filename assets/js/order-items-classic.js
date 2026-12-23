/**
 * SmartDine - Trang chi tiết bàn: thêm món (admin, phục vụ), hủy món (chỉ admin),
 * và tự cập nhật trạng thái món khi bếp thao tác.
 */
(() => {
    const list = document.querySelector('.order-food-list');
    const addForm = document.querySelector('[data-add-item-form]');

    const apiUrl = 'api/order-item.php';
    const POLL_INTERVAL_MS = 5000;
    let busy = false;

    // "Cơm gà" -> "com ga": tìm món không cần gõ dấu tiếng Việt
    const removeAccents = (text) => text
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .replace(/đ/gi, 'd')
        .toLowerCase();

    const formatMoney = (amount) => `${new Intl.NumberFormat('vi-VN').format(amount)}đ`;

    const showMessage = (message) => {
        if (typeof notify === 'function') {
            notify(message);
        } else {
            alert(message);
        }
    };

    const callApi = async (action, fields) => {
        const body = new FormData();
        body.set('action', action);
        Object.entries(fields).forEach(([name, value]) => body.set(name, value));

        try {
            const response = await fetch(apiUrl, { method: 'POST', body });
            const result = await response.json();

            if (!response.ok) {
                showMessage(result.error);
                return null;
            }
            return result;
        } catch (error) {
            showMessage('Không thể kết nối máy chủ. Vui lòng thử lại.');
            return null;
        }
    };

    const refreshList = async () => {
        const currentPosShell = document.querySelector('[data-pos-shell]');

        try {
            const response = await fetch(window.location.href, { cache: 'no-store' });
            if (!response.ok) return false;

            const doc = new DOMParser().parseFromString(await response.text(), 'text/html');

            if (currentPosShell) {
                const leftBill = currentPosShell.querySelector('.pos-left-bill');
                const freshLeftBill = doc.querySelector('.pos-left-bill');
                const bottomBar = currentPosShell.querySelector('.pos-bottom-bar');
                const freshBottomBar = doc.querySelector('.pos-bottom-bar');
                const rightInfo = currentPosShell.querySelector('.pos-info-dark');
                const freshRightInfo = doc.querySelector('.pos-info-dark');

                const serverLeftHtml = freshLeftBill ? freshLeftBill.innerHTML : null;
                if (leftBill && serverLeftHtml !== null && serverLeftHtml !== currentPosShell.dataset.lastLeftHtml) {
                    const prevScroll = leftBill.querySelector('[data-pos-bill-scroll]')?.scrollTop ?? 0;
                    leftBill.innerHTML = serverLeftHtml;
                    currentPosShell.dataset.lastLeftHtml = serverLeftHtml;
                    const newScrollEl = leftBill.querySelector('[data-pos-bill-scroll]');
                    if (newScrollEl) newScrollEl.scrollTop = prevScroll;
                }
                const serverBottomHtml = freshBottomBar ? freshBottomBar.innerHTML : null;
                if (bottomBar && serverBottomHtml !== null && serverBottomHtml !== currentPosShell.dataset.lastBottomHtml) {
                    bottomBar.innerHTML = serverBottomHtml;
                    currentPosShell.dataset.lastBottomHtml = serverBottomHtml;
                }
                if (rightInfo && freshRightInfo && freshRightInfo.innerHTML !== rightInfo.innerHTML) {
                    rightInfo.innerHTML = freshRightInfo.innerHTML;
                }
                const freshShell = doc.querySelector('[data-pos-shell]');
                if (freshShell) {
                    currentPosShell.dataset.lockedMenuType = freshShell.dataset.lockedMenuType || '';
                    currentPosShell.dataset.lockedPackageId = freshShell.dataset.lockedPackageId || '0';
                    currentPosShell.querySelectorAll('[data-pos-ticket-tile]').forEach((curTile) => {
                        const pkgId = curTile.dataset.packageId;
                        const freshTile = freshShell.querySelector(`[data-pos-ticket-tile][data-package-id="${pkgId}"]`);
                        if (!freshTile) return;
                        curTile.className = freshTile.className;
                        curTile.disabled = freshTile.disabled;
                        if (curTile.innerHTML !== freshTile.innerHTML) {
                            curTile.innerHTML = freshTile.innerHTML;
                        }
                    });
                }
                currentPosShell.dispatchEvent(new CustomEvent('pos:bill-refreshed'));
                return true;
            }

            if (!list) {
                location.reload();
                return true;
            }

            const freshList = doc.querySelector('.order-food-list');
            if (!freshList) {
                location.reload();
                return true;
            }

            if (freshList.innerHTML !== list.innerHTML) {
                list.innerHTML = freshList.innerHTML;
            }
            return true;
        } catch (error) {
            return false;
        }
    };

    if (list) {
        list.addEventListener('click', async (event) => {
            const button = event.target.closest('[data-item-action]');
            if (!button || button.disabled) return;

            const row = button.closest('.order-food');
            const action = button.dataset.itemAction;

            if (action === 'cancel') {
                const confirmed = confirm(`Hủy món "${row.dataset.itemName}"?\nMón sẽ bị loại khỏi hóa đơn và biến mất khỏi màn hình bếp.`);
                if (!confirmed) return;
            }

            busy = true;
            button.disabled = true;
            await callApi(action, { item_id: row.dataset.itemId });
            busy = false;
            button.disabled = false;

            await refreshList();
        });
    }

    const addDialog = document.querySelector('[data-add-item-dialog]');

    if (addForm && addDialog) {
        const dishOptions = [...addForm.querySelectorAll('.dish-option')];
        const dishGroups = [...addForm.querySelectorAll('[data-dish-group]')];
        const emptyNotice = addForm.querySelector('[data-dish-empty]');
        const searchInput = addForm.querySelector('[data-dish-search]');
        const qtyInput = addForm.elements.qty;
        const noteInput = addForm.elements.note;
        const summary = addForm.querySelector('[data-add-summary]');
        const submitButton = addForm.querySelector('[data-add-submit]');
        const chips = [...addForm.querySelectorAll('[data-note-chip]')];
        const maxQty = Number(qtyInput.max) || 20;

        const selectedDish = () => addForm.querySelector('input[name="dish_id"]:checked');
        const clampQty = () => Math.min(maxQty, Math.max(1, Number(qtyInput.value) || 1));

        const updateSummary = () => {
            const dish = selectedDish();
            submitButton.disabled = !dish;

            if (!dish) {
                summary.textContent = 'Chưa chọn món';
                return;
            }

            const qty = clampQty();
            summary.textContent = `${dish.dataset.dishLabel} × ${qty} = ${formatMoney(Number(dish.dataset.dishPrice) * qty)}`;
        };

        const updateChips = () => {
            chips.forEach((chip) => chip.classList.toggle('is-active', noteInput.value.includes(chip.dataset.noteChip)));
        };

        const searchableText = new Map(dishOptions.map((option) => [
            option,
            removeAccents(`${option.dataset.dishName} ${option.closest('[data-dish-group]').querySelector('h4').textContent}`),
        ]));

        const filterDishes = () => {
            const words = removeAccents(searchInput.value).split(/\s+/).filter(Boolean);
            let visible = 0;

            dishOptions.forEach((option) => {
                const text = searchableText.get(option);
                option.hidden = !words.every((word) => text.includes(word));
                if (!option.hidden) visible++;
            });
            dishGroups.forEach((group) => {
                group.hidden = !group.querySelector('.dish-option:not([hidden])');
            });
            emptyNotice.hidden = visible > 0;
        };

        const openAddDialog = () => {
            addForm.reset();
            filterDishes();
            updateSummary();
            updateChips();
            addDialog.showModal();
            searchInput.focus();
        };

        document.addEventListener('click', (event) => {
            if (event.target.closest('[data-open-add-item]')) openAddDialog();
        });

        addDialog.addEventListener('click', (event) => {
            if (event.target === addDialog || event.target.closest('[data-add-close]')) addDialog.close();
        });

        searchInput.addEventListener('input', filterDishes);
        addForm.addEventListener('change', updateSummary);

        addForm.querySelectorAll('[data-qty-step]').forEach((button) => {
            button.addEventListener('click', () => {
                qtyInput.value = Math.min(maxQty, Math.max(1, clampQty() + Number(button.dataset.qtyStep)));
                updateSummary();
            });
        });
        qtyInput.addEventListener('input', updateSummary);

        chips.forEach((chip) => {
            chip.addEventListener('click', () => {
                const text = chip.dataset.noteChip;
                const parts = noteInput.value.split(',').map((part) => part.trim()).filter(Boolean);
                const next = parts.includes(text) ? parts.filter((part) => part !== text) : [...parts, text];

                noteInput.value = next.join(', ');
                updateChips();
            });
        });
        noteInput.addEventListener('input', updateChips);

        addForm.addEventListener('submit', async (event) => {
            event.preventDefault();

            const dish = selectedDish();
            if (!dish) {
                showMessage('Vui lòng chọn món cần thêm.');
                return;
            }

            submitButton.disabled = true;

            const result = await callApi('add', {
                table: addForm.dataset.table,
                dish_id: dish.value,
                qty: clampQty(),
                note: noteInput.value,
            });

            if (result) {
                addDialog.close();
                submitButton.disabled = false;
                await refreshList();
                showMessage(`Đã thêm ${dish.dataset.dishLabel} (×${clampQty()})`);
                return;
            }

            submitButton.disabled = false;
        });
    }

    document.addEventListener('click', async (event) => {
        const button = event.target.closest('[data-refresh-items]');
        if (!button) return;

        const ok = await refreshList();
        showMessage(ok ? 'Đã cập nhật danh sách món' : 'Không cập nhật được, vui lòng thử lại.');
    });

    if (list || document.querySelector('[data-pos-shell]')) {
        setInterval(() => {
            if (document.hidden || busy || document.querySelector('dialog[open]')) return;
            refreshList();
        }, POLL_INTERVAL_MS);
    }

    // ==========================================================
    // TƯƠNG TÁC POS 3 CỘT: CHỌN MÓN BILL + NÚT XÓA NUMPAD & TAP NHIỀU LẦN
    // ==========================================================
    const posShell = document.querySelector('[data-pos-shell]');
    if (posShell) {
        const tableCode = posShell.dataset.table || '';
        const canCancelPage = posShell.dataset.canCancel === '1';
        const leftBillSection = posShell.querySelector('.pos-left-bill');
        const catScreen = posShell.querySelector('[data-pos-screen="categories"]');
        const dishScreen = posShell.querySelector('[data-pos-screen="dishes"]');
        const searchBar = posShell.querySelector('[data-pos-search-bar]');
        const searchInput = posShell.querySelector('[data-pos-search-input]');
        const qtyValueEl = posShell.querySelector('[data-pos-qty-value]');
        const noteInput = posShell.querySelector('[data-pos-note-input]');
        const selectedBanner = posShell.querySelector('[data-pos-selected-banner]');
        const selectedLabel = posShell.querySelector('[data-pos-selected-label]');
        const deleteKeyBtn = posShell.querySelector('[data-pos-delete-key]');
        const maxQty = Number(posShell.dataset.maxQty) || 20;

        // Dialog chọn số lượng cần hủy
        const cancelDialog = document.querySelector('[data-cancel-qty-dialog]');
        const cancelForm = document.querySelector('[data-cancel-qty-form]');
        const cancelHeading = document.querySelector('[data-cancel-dialog-heading]');
        const cancelTitle = document.querySelector('[data-cancel-item-title]');
        const cancelMaxLabel = document.querySelector('[data-cancel-max-label]');
        const cancelQtyInput = document.querySelector('[data-cancel-qty-input]');
        const cancelQuickRow = document.querySelector('[data-cancel-quick-row]');
        const cancelSummary = document.querySelector('[data-cancel-summary]');
        const cancelSubmitBtn = document.querySelector('[data-cancel-submit]');
        const bottomBarSection = posShell.querySelector('.pos-bottom-bar');

        if (leftBillSection && !posShell.dataset.lastLeftHtml) {
            posShell.dataset.lastLeftHtml = leftBillSection.innerHTML;
        }
        if (bottomBarSection && !posShell.dataset.lastBottomHtml) {
            posShell.dataset.lastBottomHtml = bottomBarSection.innerHTML;
        }

        const draftStorageKey = `smartdine_classic_pos_draft_${tableCode}`;
        let draftSeq = 1;
        let submittingDraft = false;

        const loadDraftItems = () => {
            try {
                const raw = sessionStorage.getItem(draftStorageKey);
                if (!raw) return [];
                const parsed = JSON.parse(raw);
                if (!Array.isArray(parsed)) return [];
                return parsed
                    .filter((item) => item && Number(item.dish_id) > 0 && Number(item.qty) >= 1)
                    .map((item) => ({
                        key: `draft_${draftSeq++}`,
                        dish_id: Number(item.dish_id),
                        name: typeof item.name === 'string' && item.name.trim() ? item.name.trim() : 'Món',
                        qty: Math.min(maxQty, Math.max(1, Math.floor(Number(item.qty)))),
                        note: typeof item.note === 'string' ? item.note.trim().slice(0, 255) : '',
                    }));
            } catch (err) {
                return [];
            }
        };

        let draftItems = loadDraftItems();

        const saveDraftItems = () => {
            try {
                if (!draftItems.length) {
                    sessionStorage.removeItem(draftStorageKey);
                    return;
                }
                const payload = draftItems.map(({ dish_id, name, qty, note }) => ({
                    dish_id,
                    name,
                    qty,
                    note,
                }));
                sessionStorage.setItem(draftStorageKey, JSON.stringify(payload));
            } catch (err) {
                // Bỏ qua nếu trình duyệt chặn sessionStorage
            }
        };

        const getDraftTotalQty = () => draftItems.reduce((sum, item) => sum + item.qty, 0);

        let activeCatKey = null;
        let qtyDigits = '';
        let selectedItem = null; // { kind: 'sent' | 'draft', id, name, qty, status, canCancel }
        let tapChain = Promise.resolve();

        const getCurrentQty = () => {
            const parsed = parseInt(qtyDigits || '1', 10);
            return Math.min(maxQty, Math.max(1, Number.isNaN(parsed) ? 1 : parsed));
        };

        const renderQty = () => {
            if (qtyValueEl) {
                qtyValueEl.textContent = String(getCurrentQty());
            }
        };

        const syncSelectedUI = () => {
            posShell.querySelectorAll('.pos-bill-items .order-food').forEach((row) => {
                const isMatch = selectedItem && (
                    selectedItem.kind === 'draft'
                        ? row.dataset.draftKey === selectedItem.id
                        : (!row.dataset.draftKey && row.dataset.itemId === selectedItem.id)
                );
                row.classList.toggle('is-selected', Boolean(isMatch));
            });

            if (selectedBanner && selectedLabel) {
                if (selectedItem) {
                    selectedBanner.hidden = false;
                    const suffix = selectedItem.kind === 'draft' ? ' · Nháp' : '';
                    selectedLabel.textContent = `Đang chọn: ${selectedItem.name} (SL: ${selectedItem.qty}${suffix})`;
                } else {
                    selectedBanner.hidden = true;
                }
            }

            if (deleteKeyBtn) {
                if (selectedItem) {
                    deleteKeyBtn.textContent = 'Xóa món';
                    deleteKeyBtn.classList.add('is-delete-mode');
                } else {
                    deleteKeyBtn.textContent = 'Xóa';
                    deleteKeyBtn.classList.remove('is-delete-mode');
                }
            }
        };

        const clearSelection = () => {
            selectedItem = null;
            syncSelectedUI();
        };

        const buildDraftRowElement = (item) => {
            const row = document.createElement('div');
            row.className = 'order-food order-food-draft';
            row.dataset.draftRow = '1';
            row.dataset.draftKey = item.key;
            row.dataset.itemName = item.name;
            row.dataset.itemQty = String(item.qty);
            row.dataset.itemStatus = 'draft';
            row.dataset.canCancel = '1';

            const main = document.createElement('div');
            main.className = 'pos-bill-row-main';

            const qtyEl = document.createElement('span');
            qtyEl.className = 'pos-bill-qty';
            qtyEl.textContent = `${item.qty} ×`;

            const nameWrap = document.createElement('div');
            nameWrap.className = 'pos-bill-name-wrap';

            const nameEl = document.createElement('b');
            nameEl.textContent = item.name;

            const subEl = document.createElement('div');
            subEl.className = 'pos-bill-sub';

            const badge = document.createElement('span');
            badge.className = 'pos-status-mini status-draft';
            badge.textContent = 'Nháp · Chưa gửi';
            subEl.appendChild(badge);

            if (item.note) {
                const noteSpan = document.createElement('span');
                noteSpan.textContent = `· ${item.note}`;
                subEl.appendChild(noteSpan);
            }

            nameWrap.appendChild(nameEl);
            nameWrap.appendChild(subEl);
            main.appendChild(qtyEl);
            main.appendChild(nameWrap);

            const amountEl = document.createElement('span');
            amountEl.className = 'pos-bill-amount is-draft';
            amountEl.title = 'Chưa tính tiền cho đến khi bấm Xác nhận';
            amountEl.textContent = '—';

            row.appendChild(main);
            row.appendChild(amountEl);
            return row;
        };

        const renderDraftUI = () => {
            const scrollBox = posShell.querySelector('[data-pos-bill-scroll]');
            if (scrollBox) {
                scrollBox.querySelectorAll('[data-pos-draft-divider], [data-draft-row], [data-draft-key], .order-food-draft, [data-draft-list]').forEach((el) => el.remove());
                const emptyBox = scrollBox.querySelector('.pos-bill-empty');

                if (draftItems.length > 0) {
                    if (emptyBox) emptyBox.hidden = true;
                    let listEl = scrollBox.querySelector('.order-food-list');
                    if (!listEl) {
                        listEl = document.createElement('div');
                        listEl.className = 'order-food-list';
                        listEl.dataset.draftList = '1';
                        scrollBox.appendChild(listEl);
                    }

                    const divider = document.createElement('div');
                    divider.className = 'pos-draft-divider';
                    divider.dataset.posDraftDivider = '1';
                    const dividerText = document.createElement('span');
                    dividerText.textContent = `Món nháp chưa gửi bếp (${getDraftTotalQty()} phần)`;
                    divider.appendChild(dividerText);
                    listEl.appendChild(divider);

                    draftItems.forEach((item) => listEl.appendChild(buildDraftRowElement(item)));
                } else if (emptyBox) {
                    emptyBox.hidden = false;
                }
            }

            const totalDraftQty = getDraftTotalQty();
            const draftSummaryRow = posShell.querySelector('[data-pos-draft-summary]');
            const draftCountEl = posShell.querySelector('[data-pos-draft-count]');
            if (draftSummaryRow) {
                draftSummaryRow.hidden = totalDraftQty === 0;
            }
            if (draftCountEl) {
                draftCountEl.textContent = `${totalDraftQty} phần`;
            }

            const confirmBtn = posShell.querySelector('[data-pos-confirm-draft]');
            const confirmLabel = posShell.querySelector('[data-pos-confirm-label]');
            if (confirmBtn) {
                confirmBtn.disabled = submittingDraft || totalDraftQty === 0;
            }
            if (confirmLabel) {
                confirmLabel.textContent = submittingDraft
                    ? 'Đang gửi...'
                    : (totalDraftQty > 0 ? `Xác nhận (${totalDraftQty})` : 'Xác nhận');
            }

            const paymentLink = posShell.querySelector('[data-pos-payment-link]');
            if (paymentLink) {
                paymentLink.classList.toggle('is-draft-blocked', totalDraftQty > 0);
            }

            syncSelectedUI();
        };

        const addDishToDraft = (dishId, dishLabel, qty, note) => {
            const cleanNote = (note || '').trim().slice(0, 255);
            let remaining = Math.max(1, qty);

            for (const item of draftItems) {
                if (remaining <= 0) break;
                if (item.dish_id === dishId && item.note === cleanNote && item.qty < maxQty) {
                    const room = maxQty - item.qty;
                    const take = Math.min(room, remaining);
                    item.qty += take;
                    remaining -= take;
                }
            }

            while (remaining > 0) {
                const take = Math.min(maxQty, remaining);
                draftItems.push({
                    key: `draft_${draftSeq++}`,
                    dish_id: dishId,
                    name: dishLabel,
                    qty: take,
                    note: cleanNote,
                });
                remaining -= take;
            }

            saveDraftItems();
            renderDraftUI();

            const scrollBox = posShell.querySelector('[data-pos-bill-scroll]');
            if (scrollBox) {
                scrollBox.scrollTop = scrollBox.scrollHeight;
            }
        };

        posShell.addEventListener('pos:bill-refreshed', () => {
            if (selectedItem) {
                if (selectedItem.kind === 'draft') {
                    const matchingDraft = draftItems.find((item) => item.key === selectedItem.id);
                    if (matchingDraft) {
                        selectedItem = {
                            kind: 'draft',
                            id: matchingDraft.key,
                            name: matchingDraft.name,
                            qty: matchingDraft.qty,
                            status: 'draft',
                            canCancel: true,
                        };
                    } else {
                        selectedItem = null;
                    }
                } else {
                    const matchingRow = posShell.querySelector(`.pos-bill-items .order-food:not([data-draft-key])[data-item-id="${selectedItem.id}"]`);
                    if (matchingRow) {
                        selectedItem = {
                            kind: 'sent',
                            id: matchingRow.dataset.itemId,
                            name: matchingRow.dataset.itemName,
                            qty: parseInt(matchingRow.dataset.itemQty || '1', 10),
                            status: matchingRow.dataset.itemStatus || 'pending',
                            canCancel: matchingRow.dataset.canCancel === '1',
                        };
                    } else {
                        selectedItem = null;
                    }
                }
            }
            renderDraftUI();
        });

        renderDraftUI();

        const showCategories = () => {
            activeCatKey = null;
            if (catScreen) catScreen.hidden = false;
            if (dishScreen) dishScreen.hidden = true;
            if (searchInput) searchInput.value = '';
        };

        const showCategoryDishes = (catKey) => {
            activeCatKey = catKey;
            if (catScreen) catScreen.hidden = true;
            if (dishScreen) dishScreen.hidden = false;
            posShell.querySelectorAll('[data-pos-dish-tile]').forEach((tile) => {
                tile.hidden = tile.dataset.catKey !== catKey;
            });
        };

        const filterDishesByText = (query) => {
            const words = removeAccents(query).split(/\s+/).filter(Boolean);
            if (!words.length) {
                if (activeCatKey) {
                    showCategoryDishes(activeCatKey);
                } else {
                    showCategories();
                }
                return;
            }
            if (catScreen) catScreen.hidden = true;
            if (dishScreen) dishScreen.hidden = false;
            posShell.querySelectorAll('[data-pos-dish-tile]').forEach((tile) => {
                const nameText = removeAccents(tile.dataset.dishName || '');
                tile.hidden = !words.every((w) => nameText.includes(w));
            });
        };

        // Ủy quyền sự kiện trên cột bill (cuộn lên/xuống & chọn dòng món để xóa)
        leftBillSection?.addEventListener('click', (event) => {
            if (event.target.closest('[data-pos-scroll="up"]')) {
                const box = posShell.querySelector('[data-pos-bill-scroll]');
                if (box) box.scrollBy({ top: -140, behavior: 'smooth' });
                return;
            }
            if (event.target.closest('[data-pos-scroll="down"]')) {
                const box = posShell.querySelector('[data-pos-bill-scroll]');
                if (box) box.scrollBy({ top: 140, behavior: 'smooth' });
                return;
            }

            const row = event.target.closest('.pos-bill-items .order-food');
            if (!row) return;

            const isDraft = Boolean(row.dataset.draftKey);
            const rowKey = isDraft ? row.dataset.draftKey : row.dataset.itemId;
            const rowKind = isDraft ? 'draft' : 'sent';

            if (selectedItem && selectedItem.kind === rowKind && selectedItem.id === rowKey) {
                clearSelection();
            } else {
                selectedItem = {
                    kind: rowKind,
                    id: rowKey,
                    name: row.dataset.itemName,
                    qty: parseInt(row.dataset.itemQty || '1', 10),
                    status: row.dataset.itemStatus || (isDraft ? 'draft' : 'pending'),
                    canCancel: isDraft ? true : (row.dataset.canCancel === '1'),
                };
                syncSelectedUI();
            }
        });

        posShell.querySelector('[data-pos-clear-select]')?.addEventListener('click', clearSelection);
        posShell.querySelector('[data-pos-home]')?.addEventListener('click', showCategories);
        posShell.querySelector('[data-pos-back-cats]')?.addEventListener('click', showCategories);

        posShell.querySelector('[data-pos-toggle-search]')?.addEventListener('click', () => {
            if (!searchBar) return;
            searchBar.classList.toggle('open');
            if (searchBar.classList.contains('open') && searchInput) {
                searchInput.focus();
            } else if (searchInput) {
                searchInput.value = '';
                showCategories();
            }
        });

        searchInput?.addEventListener('input', () => filterDishesByText(searchInput.value));

        posShell.querySelectorAll('[data-pos-cat-tile]').forEach((btn) => {
            btn.addEventListener('click', () => showCategoryDishes(btn.dataset.posCatTile));
        });

        const updateCancelDialogState = () => {
            if (!selectedItem || !cancelQtyInput) return;
            const max = Math.max(1, selectedItem.qty);
            const val = Math.min(max, Math.max(1, parseInt(cancelQtyInput.value || '1', 10)));
            cancelQtyInput.value = String(val);
            if (cancelSummary) {
                if (selectedItem.kind === 'draft') {
                    cancelSummary.textContent = val >= max
                        ? `Sẽ xóa toàn bộ ${max} phần "${selectedItem.name}" khỏi giỏ nháp`
                        : `Sẽ giảm ${val}/${max} phần (còn lại ${max - val} phần trong giỏ nháp)`;
                } else {
                    cancelSummary.textContent = val >= max
                        ? `Sẽ hủy toàn bộ ${max} phần "${selectedItem.name}"`
                        : `Sẽ hủy ${val}/${max} phần (còn lại ${max - val} phần)`;
                }
            }
            if (cancelQuickRow) {
                cancelQuickRow.querySelectorAll('.pos-cancel-quick-btn').forEach((b) => {
                    b.classList.toggle('active', Number(b.dataset.quickCancelQty) === val);
                });
            }
        };

        const openCancelDialogForSelected = () => {
            if (!selectedItem || !cancelDialog) return;

            const isDraft = selectedItem.kind === 'draft';
            if (!isDraft && !canCancelPage) {
                showMessage('Chỉ Quản trị viên mới được hủy món. Cần hủy món, vui lòng báo quản lý.');
                return;
            }
            if (!isDraft && !selectedItem.canCancel) {
                showMessage('Món này đã phục vụ hoặc không thể hủy.');
                return;
            }

            if (cancelHeading) {
                cancelHeading.textContent = isDraft ? 'Giảm / xóa món nháp' : 'Xác nhận hủy / giảm món';
            }
            if (cancelSubmitBtn) {
                cancelSubmitBtn.textContent = isDraft ? 'Xác nhận xóa' : 'Xác nhận hủy';
            }

            const max = Math.max(1, selectedItem.qty);
            const prefill = qtyDigits !== '' ? Math.min(max, Math.max(1, parseInt(qtyDigits, 10))) : 1;

            if (cancelTitle) cancelTitle.textContent = `${selectedItem.name} · Hiện có ${max} phần`;
            if (cancelMaxLabel) cancelMaxLabel.textContent = String(max);
            if (cancelQtyInput) {
                cancelQtyInput.max = String(max);
                cancelQtyInput.value = String(prefill);
            }

            if (cancelQuickRow) {
                const picks = [...new Set([1, 2, 3, max].filter((n) => n >= 1 && n <= max))];
                cancelQuickRow.innerHTML = picks.map((n) => `
                    <button type="button" class="pos-cancel-quick-btn" data-quick-cancel-qty="${n}">
                        ${n === max && max > 1 ? `Tất cả (${n})` : `${n} phần`}
                    </button>
                `).join('');
            }

            updateCancelDialogState();
            cancelDialog.showModal();
        };

        cancelDialog?.addEventListener('click', (event) => {
            if (event.target === cancelDialog || event.target.closest('[data-cancel-close]')) {
                cancelDialog.close();
            }
            const quickBtn = event.target.closest('[data-quick-cancel-qty]');
            if (quickBtn && cancelQtyInput) {
                cancelQtyInput.value = quickBtn.dataset.quickCancelQty;
                updateCancelDialogState();
            }
            const stepBtn = event.target.closest('[data-cancel-step]');
            if (stepBtn && cancelQtyInput && selectedItem) {
                const max = Math.max(1, selectedItem.qty);
                const cur = parseInt(cancelQtyInput.value || '1', 10);
                cancelQtyInput.value = String(Math.min(max, Math.max(1, cur + Number(stepBtn.dataset.cancelStep))));
                updateCancelDialogState();
            }
        });

        cancelQtyInput?.addEventListener('input', updateCancelDialogState);

        cancelForm?.addEventListener('submit', async (event) => {
            event.preventDefault();
            if (!selectedItem || !cancelQtyInput) return;

            const qtyToCancel = Math.min(selectedItem.qty, Math.max(1, parseInt(cancelQtyInput.value || '1', 10)));
            const targetName = selectedItem.name;

            if (selectedItem.kind === 'draft') {
                const idx = draftItems.findIndex((item) => item.key === selectedItem.id);
                if (idx !== -1) {
                    if (qtyToCancel >= draftItems[idx].qty) {
                        draftItems.splice(idx, 1);
                    } else {
                        draftItems[idx].qty -= qtyToCancel;
                    }
                    saveDraftItems();
                }
                cancelDialog.close();
                qtyDigits = '';
                renderQty();
                clearSelection();
                renderDraftUI();
                showMessage(`Đã xóa ${qtyToCancel} phần "${targetName}" khỏi giỏ nháp`);
                return;
            }

            if (cancelSubmitBtn) cancelSubmitBtn.disabled = true;
            busy = true;
            const res = await callApi('cancel', {
                item_id: selectedItem.id,
                qty: qtyToCancel,
            });
            busy = false;
            if (cancelSubmitBtn) cancelSubmitBtn.disabled = false;

            if (res) {
                cancelDialog.close();
                qtyDigits = '';
                renderQty();
                clearSelection();
                await refreshList();
                showMessage(`Đã hủy ${qtyToCancel} phần "${targetName}"`);
            }
        });

        // Bàn phím số: vừa nhập số lượng gọi món, vừa kích hoạt Hủy món khi đang chọn món trên bill
        posShell.querySelectorAll('[data-pos-num]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const val = btn.dataset.posNum;
                if (val === 'clear') {
                    if (selectedItem) {
                        openCancelDialogForSelected();
                        return;
                    }
                    qtyDigits = '';
                } else {
                    const nextStr = (qtyDigits + val).slice(0, 2);
                    const nextNum = parseInt(nextStr, 10);
                    qtyDigits = nextNum > maxQty ? String(maxQty) : (nextNum > 0 ? String(nextNum) : '');
                }
                renderQty();
            });
        });

        posShell.querySelectorAll('[data-pos-note-chip]').forEach((chip) => {
            chip.addEventListener('click', () => {
                if (!noteInput) return;
                const txt = chip.dataset.posNoteChip;
                const parts = noteInput.value.split(',').map((s) => s.trim()).filter(Boolean);
                const exists = parts.includes(txt);
                noteInput.value = (exists ? parts.filter((s) => s !== txt) : [...parts, txt]).join(', ');
                chip.classList.toggle('active', !exists);
            });
        });

        // Tap ô món trên lưới -> thêm vào giỏ nháp (KHÔNG gửi thẳng KDS cho đến khi bấm Xác nhận)
        posShell.querySelectorAll('[data-pos-dish-id]').forEach((btn) => {
            btn.addEventListener('click', () => {
                if (btn.disabled) return;
                const dishId = Number(btn.dataset.posDishId || 0);
                if (!dishId) return;
                const dishLabel = btn.dataset.dishLabel || 'Món';
                const qty = getCurrentQty();
                const note = noteInput ? noteInput.value.trim() : '';

                qtyDigits = '';
                renderQty();

                addDishToDraft(dishId, dishLabel, qty, note);
                showMessage(`Đã thêm ${dishLabel} (×${qty}) vào giỏ nháp`);
            });
        });

        // Xác nhận gửi toàn bộ giỏ nháp lên KDS trong 1 giao dịch nguyên lô
        posShell.addEventListener('click', async (event) => {
            const confirmBtn = event.target.closest('[data-pos-confirm-draft]');
            if (confirmBtn) {
                if (submittingDraft || !draftItems.length) return;

                const sentQty = getDraftTotalQty();
                const payload = draftItems.map(({ dish_id, qty, note }) => ({
                    dish_id,
                    qty,
                    note,
                }));

                submittingDraft = true;
                busy = true;
                renderDraftUI();

                const result = await callApi('add_batch', {
                    table: tableCode,
                    items: JSON.stringify(payload),
                });

                submittingDraft = false;
                busy = false;

                if (result) {
                    draftItems = [];
                    saveDraftItems();
                    if (selectedItem && selectedItem.kind === 'draft') {
                        selectedItem = null;
                    }
                    await refreshList();
                    renderDraftUI();
                    showMessage(`Đã gửi ${result.total_qty ?? sentQty} phần lên KDS`);
                } else {
                    renderDraftUI();
                }
                return;
            }

            const paymentLink = event.target.closest('[data-pos-payment-link]');
            if (paymentLink && getDraftTotalQty() > 0) {
                event.preventDefault();
                showMessage(`Còn ${getDraftTotalQty()} phần nháp chưa gửi bếp. Vui lòng bấm Xác nhận hoặc xóa hết món nháp trước khi thanh toán.`);
                return;
            }

            const navLink = event.target.closest('a[href]');
            if (navLink && !navLink.matches('[data-pos-payment-link]') && getDraftTotalQty() > 0) {
                const href = navLink.getAttribute('href') || '';
                if (href.includes('page=staff') || href.includes('page=kitchen')) {
                    const ok = confirm(`Bàn ${tableCode} còn ${getDraftTotalQty()} phần nháp chưa gửi bếp.\nBạn có chắc muốn rời trang?\n(Món nháp vẫn được giữ tạm trong tab này khi quay lại.)`);
                    if (!ok) event.preventDefault();
                }
            }
        });

        // Quản lý đổi vé / chọn menu & thêm vé Buffet trực tiếp trên POS 3 cột
        const changeTicketDialog = document.querySelector('[data-change-ticket-dialog]');
        const changeTicketForm = document.querySelector('[data-change-ticket-form]');
        const changeTicketQtyInput = document.querySelector('[data-change-ticket-qty]');
        const changeTicketQtyWrap = document.querySelector('[data-change-ticket-qty-wrap]');
        const changeTicketSubmitBtn = document.querySelector('[data-change-ticket-submit]');

        const syncChangeTicketQtyVisibility = () => {
            if (!changeTicketForm || !changeTicketQtyWrap) return;
            const selected = changeTicketForm.querySelector('input[name="ticket_choice"]:checked')?.value || '';
            changeTicketQtyWrap.hidden = !selected.startsWith('buffet:');
        };

        const openChangeTicketDialog = (presetValue) => {
            if (!changeTicketDialog || !changeTicketForm) return;
            if (presetValue) {
                const targetRadio = changeTicketForm.querySelector(`input[name="ticket_choice"][value="${presetValue}"]`);
                if (targetRadio) targetRadio.checked = true;
            }
            syncChangeTicketQtyVisibility();
            changeTicketDialog.showModal();
        };

        document.querySelectorAll('[data-open-change-ticket]').forEach((btn) => {
            btn.addEventListener('click', () => openChangeTicketDialog(null));
        });

        changeTicketForm?.addEventListener('change', syncChangeTicketQtyVisibility);

        changeTicketDialog?.addEventListener('click', (event) => {
            if (event.target === changeTicketDialog || event.target.closest('[data-change-ticket-close]')) {
                changeTicketDialog.close();
                return;
            }
            const stepBtn = event.target.closest('[data-ticket-qty-step]');
            if (stepBtn && changeTicketQtyInput) {
                const cur = parseInt(changeTicketQtyInput.value || '1', 10) || 1;
                changeTicketQtyInput.value = String(Math.min(100, Math.max(1, cur + Number(stepBtn.dataset.ticketQtyStep))));
            }
        });

        changeTicketForm?.addEventListener('submit', async (event) => {
            event.preventDefault();
            const choice = changeTicketForm.querySelector('input[name="ticket_choice"]:checked')?.value || '';
            if (!choice) return;
            const [menuType, pkgIdRaw] = choice.split(':');
            const packageId = parseInt(pkgIdRaw || '0', 10) || 0;
            const ticketQty = Math.min(100, Math.max(1, parseInt(changeTicketQtyInput?.value || '1', 10) || 1));

            if (changeTicketSubmitBtn) changeTicketSubmitBtn.disabled = true;
            busy = true;
            try {
                const response = await fetch('api/table-menu.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        action: menuType === 'unlock' ? 'unlock' : 'change_ticket',
                        table_code: tableCode,
                        menu_type: menuType,
                        buffet_package_id: packageId,
                        ticket_qty: ticketQty,
                    }),
                });
                const result = await response.json();
                if (!response.ok || !result.success) {
                    showMessage(result.message || 'Không đổi được vé.');
                    return;
                }
                changeTicketDialog.close();
                await refreshList();
                showMessage(result.message || 'Đã cập nhật vé bàn.');
            } catch (err) {
                showMessage('Không kết nối được máy chủ.');
            } finally {
                busy = false;
                if (changeTicketSubmitBtn) changeTicketSubmitBtn.disabled = false;
            }
        });

        // Chạm ô Vé Buffet ở màn hình chính -> thêm vé (hoặc mở Đổi vé nếu đang khóa gói khác)
        posShell.querySelectorAll('[data-pos-ticket-tile]').forEach((btn) => {
            btn.addEventListener('click', () => {
                if (btn.disabled) return;
                const packageId = Number(btn.dataset.packageId || 0);
                const ticketLabel = btn.dataset.ticketLabel || 'Vé Buffet';
                const lockedType = posShell.dataset.lockedMenuType || '';
                const lockedPkgId = Number(posShell.dataset.lockedPackageId || 0);

                if (lockedType !== '' && (lockedType !== 'buffet' || lockedPkgId !== packageId)) {
                    openChangeTicketDialog(`buffet:${packageId}`);
                    return;
                }

                const qty = getCurrentQty();
                const note = noteInput ? noteInput.value.trim() : '';
                qtyDigits = '';
                renderQty();

                tapChain = tapChain.then(async () => {
                    busy = true;
                    const result = await callApi('add_buffet_ticket', {
                        table: tableCode,
                        package_id: packageId,
                        qty,
                        note,
                    });
                    busy = false;
                    if (result) {
                        await refreshList();
                        showMessage(`Đã thêm ${ticketLabel} (×${qty})`);
                    }
                });
            });
        });
    }

    document.addEventListener('click', async (event) => {
        const dismissBtn = event.target.closest('[data-dismiss-call]');
        if (!dismissBtn) return;
        const tbl = dismissBtn.dataset.dismissCall || '';
        if (!tbl) return;
        const fd = new FormData();
        fd.set('action', 'resolve_call');
        fd.set('table_code', tbl);
        try {
            const r = await fetch('api/table-action.php', { method: 'POST', body: fd });
            if (r.ok) {
                dismissBtn.closest('[data-pos-call-banner]')?.remove();
                showMessage('Đã xác nhận tiếp nhận yêu cầu Bàn ' + tbl);
            }
        } catch (e) {}
    });
})();
