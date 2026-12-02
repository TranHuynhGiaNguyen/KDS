<?php
$showDemoAccounts =
  getenv('SMARTDINE_DEMO_LOGIN') === '1' &&
  in_array(
    $_SERVER['REMOTE_ADDR'] ?? '',
    ['127.0.0.1', '::1'],
    true
  );
?>
<!--
From Uiverse.io by vinodjangid07 - https://uiverse.io/vinodjangid07/splendid-bat-9
MIT License, Copyright (c) vinodjangid07 (Vinod Jangid)
-->
<div class="login-page-wrapper">
  <div class="ntk-login-shell">

    <a class="ntk-login-brand" href="homepage/index.php" aria-label="NTKRestaurant">
      <img src="<?= htmlspecialchars(assetUrl('assets/images/ntk-logo.png'), ENT_QUOTES, 'UTF-8') ?>" alt="NTKRestaurant">
    </a>

    <form class="ntk-login-card" method="POST" action="index.php?page=login" id="login-form">

      <input type="hidden"
        name="csrf_token"
        value="<?= htmlspecialchars(
                  $_SESSION['csrf_token'] ?? '',
                  ENT_QUOTES,
                  'UTF-8'
                ) ?>">

      <p class="ntk-login-heading">Đăng nhập</p>

      <!-- THÔNG BÁO ĐĂNG XUẤT -->
      <?php if (isset($_GET['logged_out'])): ?>
        <div class="ntk-login-alert ntk-login-alert-success">
          <span>Bạn đã đăng xuất an toàn khỏi hệ thống!</span>
        </div>
      <?php endif; ?>

      <!-- THÔNG BÁO LỖI -->
      <?php if (!empty($loginError)): ?>
        <div class="ntk-login-alert ntk-login-alert-error">
          <span>
            <?= htmlspecialchars($loginError, ENT_QUOTES, 'UTF-8') ?>
          </span>
        </div>
      <?php endif; ?>

      <div class="ntk-input-container">
        <svg viewBox="0 0 16 16" fill="#2e2e2e" height="16" width="16" xmlns="http://www.w3.org/2000/svg" class="ntk-input-icon" aria-hidden="true">
          <path d="M13.106 7.222c0-2.967-2.249-5.032-5.482-5.032-3.35 0-5.646 2.318-5.646 5.702 0 3.493 2.235 5.708 5.762 5.708.862 0 1.689-.123 2.304-.335v-.862c-.43.199-1.354.328-2.29.328-2.926 0-4.813-1.88-4.813-4.798 0-2.844 1.921-4.881 4.594-4.881 2.735 0 4.608 1.688 4.608 4.156 0 1.682-.554 2.769-1.416 2.769-.492 0-.772-.28-.772-.76V5.206H8.923v.834h-.11c-.266-.595-.881-.964-1.6-.964-1.4 0-2.378 1.162-2.378 2.823 0 1.737.957 2.906 2.379 2.906.8 0 1.415-.39 1.709-1.087h.11c.081.67.703 1.148 1.503 1.148 1.572 0 2.57-1.415 2.57-3.643zm-7.177.704c0-1.197.54-1.907 1.456-1.907.93 0 1.524.738 1.524 1.907S8.308 9.84 7.371 9.84c-.895 0-1.442-.725-1.442-1.914z"></path>
        </svg>
        <input
          type="text"
          id="username"
          name="username"
          class="ntk-input-field"
          value="<?= htmlspecialchars(is_string($_POST['username'] ?? null) ? $_POST['username'] : '', ENT_QUOTES, 'UTF-8') ?>"
          placeholder="Tên đăng nhập"
          required
          autofocus
          autocomplete="username">
      </div>

      <div class="ntk-input-container">
        <svg viewBox="0 0 16 16" fill="#2e2e2e" height="16" width="16" xmlns="http://www.w3.org/2000/svg" class="ntk-input-icon" aria-hidden="true">
          <path d="M8 1a2 2 0 0 1 2 2v4H6V3a2 2 0 0 1 2-2zm3 6V3a3 3 0 0 0-6 0v4a2 2 0 0 0-2 2v5a2 2 0 0 0 2 2h6a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2z"></path>
        </svg>
        <input
          type="password"
          id="password"
          name="password"
          class="ntk-input-field ntk-input-field-password"
          placeholder="Mật khẩu"
          required
          autocomplete="current-password">
        <button type="button"
          class="ntk-toggle-eye"
          id="btn-toggle-pw"
          title="Ẩn / Hiện mật khẩu"
          aria-label="Ẩn hoặc hiện mật khẩu">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
            <circle cx="12" cy="12" r="3"></circle>
          </svg>
        </button>
      </div>

      <button type="submit"
        name="login_submit"
        value="1"
        class="ntk-login-btn"
        id="btn-submit-login">
        Đăng nhập
      </button>

      <div class="ntk-signup-container">
        <p>Quay lại trang chủ nhà hàng?</p>
        <a href="homepage/index.php" class="ntk-back-home-link">← Về trang chủ</a>
      </div>

    </form>

    <!-- TÀI KHOẢN MẪU (CHỈ HIỂN THỊ KHI BẬT DEMO LOCALHOST) -->
    <?php if ($showDemoAccounts): ?>
      <div class="login-roles-guide ntk-demo-guide">

        <div class="roles-guide-header">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <circle cx="12" cy="12" r="10"></circle>
            <line x1="12" y1="16" x2="12" y2="12"></line>
            <line x1="12" y1="8" x2="12.01" y2="8"></line>
          </svg>
          <span>Chọn nhanh tài khoản mẫu:</span>
        </div>

        <div class="roles-preset-grid">

          <button type="button" class="role-preset-btn"
            data-user="admin" data-pass="admin123"
            title="Tài khoản Quản lý toàn quyền">
            <span class="preset-role-badge role-admin">Admin</span>
            <span class="preset-name">Quản trị viên</span>
            <small class="preset-cred">admin / admin123</small>
          </button>

          <button type="button" class="role-preset-btn"
            data-user="shift_manager" data-pass="shift123"
            title="Tài khoản Quản lý ca">
            <span class="preset-role-badge role-shift-manager">Quản lý ca</span>
            <span class="preset-name">Quản lý ca</span>
            <small class="preset-cred">shift_manager / shift123</small>
          </button>

          <button type="button" class="role-preset-btn"
            data-user="staff" data-pass="staff123"
            title="Tài khoản Nhân viên phục vụ bàn">
            <span class="preset-role-badge role-staff">Staff</span>
            <span class="preset-name">Phục vụ</span>
            <small class="preset-cred">staff / staff123</small>
          </button>

          <button type="button" class="role-preset-btn"
            data-user="kitchen" data-pass="kitchen123"
            title="Tài khoản Nhân viên bếp KDS">
            <span class="preset-role-badge role-kitchen">Kitchen</span>
            <span class="preset-name">Đầu bếp</span>
            <small class="preset-cred">kitchen / kitchen123</small>
          </button>

        </div>
      </div>
    <?php endif; ?>

  </div>
</div>

<script>
  document.addEventListener('DOMContentLoaded', function() {

    const userInp = document.getElementById('username');
    const passInp = document.getElementById('password');
    const presetBtns = document.querySelectorAll('.role-preset-btn');

    // Chọn nhanh tài khoản demo
    presetBtns.forEach(function(btn) {

      btn.addEventListener('click', function() {

        presetBtns.forEach(function(item) {
          item.classList.remove('active');
        });

        this.classList.add('active');

        const username = this.getAttribute('data-user');
        const password = this.getAttribute('data-pass');

        if (userInp) {
          userInp.value = username;
        }

        if (passInp) {
          passInp.value = password;
        }

      });

    });

  });
</script>
