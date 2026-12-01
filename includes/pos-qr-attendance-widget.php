<?php
if (!defined('BASE_URL') && !function_exists('isManagerOrAdmin')) {
    return;
}
if (!isManagerOrAdmin()) {
    return;
}
?>
<aside id="pos-qr-widget" class="pos-qr-widget" aria-live="polite" hidden>
    <div id="pos-qr-expanded" class="pos-qr-drawer">
        <div class="pos-qr-drawer-head">
            <div class="pos-qr-drawer-title">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <rect x="3" y="3" width="7" height="7"></rect>
                    <rect x="14" y="3" width="7" height="7"></rect>
                    <rect x="3" y="14" width="7" height="7"></rect>
                    <path d="M14 14h3v3h-3z"></path>
                    <path d="M17 17h4v4h-4z"></path>
                </svg>
                <span>QR Chấm công POS</span>
                <span id="pos-qr-widget-count" class="pos-qr-count">0</span>
            </div>
            <button type="button" id="pos-qr-minimize-btn" class="pos-qr-min-btn">Thu gọn</button>
        </div>
        <div id="pos-qr-widget-grid" class="pos-qr-drawer-grid"></div>
    </div>

    <button type="button" id="pos-qr-pill" class="pos-qr-pill" hidden>
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <rect x="3" y="3" width="7" height="7"></rect>
            <rect x="14" y="3" width="7" height="7"></rect>
            <rect x="3" y="14" width="7" height="7"></rect>
            <path d="M14 14h3v3h-3z"></path>
            <path d="M17 17h4v4h-4z"></path>
        </svg>
        <span id="pos-qr-pill-text">Có yêu cầu QR chấm công</span>
    </button>
</aside>
