<?php
$drawerBrandName = $restaurant['name'] ?? ($restaurantName ?? 'NTKRestaurant');
$drawerLogoUrl = isset($mobileDrawerLogoUrl) ? $mobileDrawerLogoUrl : ('../' . assetUrl('assets/images/ntk-logo.png'));
$drawerActivePage = $mobileActivePage ?? basename($_SERVER['PHP_SELF'] ?? 'index.php', '.php');
?>
<div class="mobile-drawer-backdrop" id="site-drawer-backdrop" aria-hidden="true"></div>
<aside class="site-mobile-drawer" id="site-mobile-drawer" aria-label="Menu điều hướng di động" aria-hidden="true">
  <div class="site-drawer-head">
    <a class="site-drawer-brand" href="index.php">
      <img src="<?= htmlspecialchars($drawerLogoUrl, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($drawerBrandName, ENT_QUOTES, 'UTF-8') ?>">
    </a>
    <button type="button" class="site-drawer-close" aria-label="Đóng menu">✕</button>
  </div>
  <nav class="site-drawer-links">
    <a class="<?= $drawerActivePage === 'index' ? 'active' : '' ?>" href="index.php">Trang chủ</a>
    <a href="index.php#gioi-thieu">Giới thiệu</a>
    <a href="index.php#mon-noi-bat">Món nổi bật</a>
    <a class="<?= $drawerActivePage === 'menu' ? 'active' : '' ?>" href="menu.php">Thực đơn</a>
    <a class="<?= $drawerActivePage === 'reservation' ? 'active' : '' ?>" href="reservation.php">Đặt bàn</a>
    <a class="<?= $drawerActivePage === 'booking-history' ? 'active' : '' ?>" href="booking-history.php">Tra cứu đặt bàn</a>
  </nav>
  <div class="site-drawer-footer">
    <a class="site-drawer-cta site-drawer-cta-primary" href="reservation.php">Đặt bàn ngay</a>
    <a class="site-drawer-cta site-drawer-cta-outline" href="../index.php?page=login">Đăng nhập nhân viên</a>
  </div>
</aside>
<script defer src="<?= htmlspecialchars('../' . assetUrl('assets/js/mobile-drawer.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
