<?php

$currentRole = currentRole();
$user = currentUser();

$userInitial = mb_substr(
  $user['fullname'] ?? $user['username'] ?? 'U',
  0,
  1,
  'UTF-8'
);

?>
<header class="kds-mobile-bar">
  <a class="kds-mobile-brand" href="index.php?page=<?= htmlspecialchars(getDefaultPageForRole($currentRole)) ?>" aria-label="NTKRestaurant">
    <img src="<?= htmlspecialchars(assetUrl('assets/images/ntk-logo.png'), ENT_QUOTES, 'UTF-8') ?>" alt="NTKRestaurant">
  </a>
  <div class="kds-mobile-bar-actions">
    <span class="kds-mobile-role-pill"><?= htmlspecialchars(getRoleName($currentRole)) ?></span>
    <button type="button" class="kds-mobile-menu-btn" id="kds-drawer-toggle" aria-controls="kds-sidebar-drawer" aria-expanded="false" aria-label="Mở menu điều hướng">
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><line x1="3" y1="6" x2="21" y2="6"></line><line x1="3" y1="12" x2="21" y2="12"></line><line x1="3" y1="18" x2="21" y2="18"></line></svg>
      <span>Menu</span>
    </button>
  </div>
</header>
<div class="kds-drawer-backdrop" id="kds-drawer-backdrop" aria-hidden="true"></div>

<aside class="sidebar" id="kds-sidebar-drawer" aria-hidden="true">
  <div class="sidebar-mobile-head">
    <span>Điều hướng</span>
    <button type="button" class="sidebar-drawer-close" id="kds-drawer-close" aria-label="Đóng menu">✕</button>
  </div>

  <!-- LOGO -->
  <a class="brand sidebar-brand sidebar-brand-centered"
    href="index.php?page=<?= htmlspecialchars(getDefaultPageForRole($currentRole)) ?>"
    aria-label="NTKRestaurant">

    <img class="sidebar-logo-img" src="<?= htmlspecialchars(assetUrl('assets/images/ntk-logo.png'), ENT_QUOTES, 'UTF-8') ?>" alt="NTKRestaurant">
  </a>

  <!-- NÚT ĐĂNG XUẤT -->
  <form method="POST" action="index.php"
    style="margin: 0;">

    <input type="hidden" name="action" value="logout">

    <input type="hidden" name="csrf_token"
      value="<?= htmlspecialchars(
                $_SESSION['csrf_token'] ?? '',
                ENT_QUOTES,
                'UTF-8'
              ) ?>">

    <button type="submit"
      class="sidebar-logout-visible"
      title="Đăng xuất khỏi hệ thống"
      style="cursor: pointer; font-family: inherit;">

      <svg width="18" height="18" viewBox="0 0 24 24"
        fill="none" stroke="currentColor" stroke-width="2"
        stroke-linecap="round" stroke-linejoin="round">

        <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path>

        <polyline points="16 17 21 12 16 7"></polyline>

        <line x1="21" y1="12" x2="9" y2="12"></line>

      </svg>

      <span>Đăng xuất</span>

    </button>
  </form>
  <!-- NHÓM MENU: VẬN HÀNH -->
  <div class="side-label">QUẢN LÝ VẬN HÀNH</div>

  <?php if (canRoleAccessPage($currentRole, 'attendance')): ?>

    <a class="<?= active('attendance', $page) ?>"
      href="index.php?page=attendance">

      <svg width="18" height="18" viewBox="0 0 24 24"
        fill="none" stroke="currentColor"
        stroke-width="2"
        stroke-linecap="round"
        stroke-linejoin="round">

        <circle cx="12" cy="12" r="10"></circle>
        <path d="M12 6v6l4 2"></path>

      </svg>

      <span>Chấm công</span>

    </a>

  <?php endif; ?>

  <?php if (canRoleAccessPage($currentRole, 'admin')): ?>

    <a class="<?= active('admin', $page) ?>"
      href="index.php?page=admin">

      <svg width="18" height="18" viewBox="0 0 24 24"
        fill="none" stroke="currentColor" stroke-width="2"
        stroke-linecap="round" stroke-linejoin="round">
        <rect x="3" y="3" width="7" height="7"></rect>
        <rect x="14" y="3" width="7" height="7"></rect>
        <rect x="14" y="14" width="7" height="7"></rect>
        <rect x="3" y="14" width="7" height="7"></rect>
      </svg>

      <span>Tổng quan</span>
    </a>

  <?php endif; ?>

  <?php if (canRoleAccessPage($currentRole, 'staff')): ?>

    <a class="<?= active(
                'staff',
                in_array($page, ['staff', 'table-order', 'payment'], true)
                  ? 'staff'
                  : $page
              ) ?>"
      href="index.php?page=staff">

      <svg width="18" height="18" viewBox="0 0 24 24"
        fill="none" stroke="currentColor" stroke-width="2"
        stroke-linecap="round" stroke-linejoin="round">
        <rect x="3" y="3" width="18" height="18" rx="2"></rect>
        <line x1="3" y1="9" x2="21" y2="9"></line>
        <line x1="9" y1="21" x2="9" y2="9"></line>
      </svg>

      <span>Sơ đồ bàn</span>
    </a>

  <?php endif; ?>

  <?php if (canRoleAccessPage($currentRole, 'kitchen')): ?>

    <?php

    require_once __DIR__ . '/kitchen.php';

    try {

      $kitchenCounts = countKitchenTickets(
        fetchKitchenTickets(getOrdersDb())
      );

      $kitchenOpenCount = $kitchenCounts['pending'];
    } catch (RuntimeException | PDOException $e) {

      error_log('sidebar kitchen counter: ' . $e->getMessage());

      $kitchenOpenCount = 0;
    }

    ?>

    <a class="<?= active('kitchen', $page) ?>"
      href="index.php?page=kitchen">

      <svg width="18" height="18" viewBox="0 0 24 24"
        fill="none" stroke="currentColor" stroke-width="2"
        stroke-linecap="round" stroke-linejoin="round">
        <path d="M6 13.8V4a2 2 0 1 1 4 0v9.8"></path>
        <path d="M14 13.8V4a2 2 0 1 1 4 0v9.8"></path>
        <path d="M3 14h18a2 2 0 0 1 2 2v1a4 4 0 0 1-4 4H5a4 4 0 0 1-4-4v-1a2 2 0 0 1 2-2z"></path>
      </svg>

      <span>Màn hình bếp</span>

      <span class="nav-badge kitchen-counter">
        <?= (int) $kitchenOpenCount ?>
      </span>

    </a>

  <?php endif; ?>

  <?php if (canRoleAccessPage($currentRole, 'bills')): ?>

    <a class="<?= active('bills', $page) ?>"
      href="index.php?page=bills">

      <svg width="18" height="18" viewBox="0 0 24 24"
        fill="none" stroke="currentColor" stroke-width="2"
        stroke-linecap="round" stroke-linejoin="round">
        <circle cx="12" cy="12" r="10"></circle>
        <polyline points="12 6 12 12 16 14"></polyline>
      </svg>

      <span>Lịch sử bill</span>
    </a>

  <?php endif; ?>

  <?php if (canRoleAccessPage($currentRole, 'reservations')): ?>

    <!-- QUẢN LÝ ĐẶT BÀN HOMEPAGE (Admin & Staff) -->
    <a class="<?= active('reservations', $page) ?>"
      href="index.php?page=reservations">

      <svg width="18" height="18" viewBox="0 0 24 24"
        fill="none" stroke="currentColor" stroke-width="2"
        stroke-linecap="round" stroke-linejoin="round">
        <rect x="3" y="4" width="18" height="17" rx="2"></rect>
        <line x1="16" y1="2" x2="16" y2="6"></line>
        <line x1="8" y1="2" x2="8" y2="6"></line>
        <line x1="3" y1="10" x2="21" y2="10"></line>
        <path d="m9 16 2 2 4-4"></path>
      </svg>

      <span>Quản lý đặt bàn</span>
    </a>

  <?php endif; ?>


  <!-- NHÓM MENU: QUẢN TRỊ HỆ THỐNG (Admin & Quản lý ca theo quyền từng mục) -->
  <?php if (
    canRoleAccessPage($currentRole, 'users') ||
    canRoleAccessPage($currentRole, 'dishes') ||
    canRoleAccessPage($currentRole, 'tables') ||
    canRoleAccessPage($currentRole, 'vouchers') ||
    canRoleAccessPage($currentRole, 'ratings')
  ): ?>

    <div class="side-label">QUẢN TRỊ HỆ THỐNG</div>

    <?php if (canRoleAccessPage($currentRole, 'users')): ?>
      <a class="<?= active('users', $page) ?>"
        href="index.php?page=users">

        <svg width="18" height="18" viewBox="0 0 24 24"
          fill="none" stroke="currentColor" stroke-width="2"
          stroke-linecap="round" stroke-linejoin="round">
          <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path>
          <circle cx="9" cy="7" r="4"></circle>
          <path d="M23 21v-2a4 4 0 0 0-3-3.87"></path>
          <path d="M16 3.13a4 4 0 0 1 0 7.75"></path>
        </svg>

        <span>Quản lý nhân viên</span>
        <span class="nav-badge role-badge-count">Admin</span>
      </a>
    <?php endif; ?>

    <?php if (canRoleAccessPage($currentRole, 'ratings')): ?>
      <a class="<?= active('ratings', $page) ?>"
        href="index.php?page=ratings">

        <svg width="18" height="18" viewBox="0 0 24 24"
          fill="none" stroke="currentColor" stroke-width="2"
          stroke-linecap="round" stroke-linejoin="round">
          <polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"></polygon>
        </svg>

        <span>Đánh giá nhân viên</span>
      </a>
    <?php endif; ?>

    <?php if (canRoleAccessPage($currentRole, 'dishes')): ?>
      <a class="<?= active('dishes', $page) ?>"
        href="index.php?page=dishes">

        <svg width="18" height="18" viewBox="0 0 24 24"
          fill="none" stroke="currentColor" stroke-width="2"
          stroke-linecap="round" stroke-linejoin="round">
          <path d="M3 2v7c0 1.1.9 2 2 2h4a2 2 0 0 0 2-2V2"></path>
          <path d="M7 2v20"></path>
          <path d="M21 15V2v0a5 5 0 0 0-5 5v6c0 1.1.9 2 2 2h3Zm0 0v7"></path>
        </svg>

        <span>Quản lý thực đơn</span>
      </a>
    <?php endif; ?>

    <?php if (canRoleAccessPage($currentRole, 'tables')): ?>
      <a class="<?= active('tables', $page) ?>"
        href="index.php?page=tables">

        <svg width="18" height="18" viewBox="0 0 24 24"
          fill="none" stroke="currentColor" stroke-width="2"
          stroke-linecap="round" stroke-linejoin="round">
          <rect x="3" y="3" width="18" height="18" rx="2"></rect>
          <path d="M3 9h18M9 21V9"></path>
        </svg>

        <span>Quản lý bàn & khu vực</span>
      </a>
    <?php endif; ?>

    <?php if (canRoleAccessPage($currentRole, 'vouchers')): ?>
      <a class="<?= active('vouchers', $page) ?>"
        href="index.php?page=vouchers">

        <svg width="18" height="18" viewBox="0 0 24 24"
          fill="none" stroke="currentColor" stroke-width="2"
          stroke-linecap="round" stroke-linejoin="round">
          <path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"></path>
          <line x1="7" y1="7" x2="7.01" y2="7"></line>
        </svg>

        <span>Mã khuyến mãi</span>
        <span class="nav-badge role-badge-count">Admin</span>
      </a>
    <?php endif; ?>

  <?php endif; ?>

  <?php if (isManagerOrAdmin()): ?>
    <a href="warehouse/index.php">
      <svg width="18" height="18" viewBox="0 0 24 24"
        fill="none" stroke="currentColor" stroke-width="2"
        stroke-linecap="round" stroke-linejoin="round">
        <path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"></path>
        <polyline points="3.27 6.96 12 12.01 20.73 6.96"></polyline>
        <line x1="12" y1="22.08" x2="12" y2="12"></line>
      </svg>
      <span>Quản lý kho</span>
    </a>
  <?php endif; ?>


  <!-- NHÓM MENU: KHÁCH HÀNG -->
  <div class="side-label">KHÁCH HÀNG</div>

  <a href="homepage/index.php"
    class="client-view-link">

    <svg width="18" height="18" viewBox="0 0 24 24"
      fill="none" stroke="currentColor" stroke-width="2"
      stroke-linecap="round" stroke-linejoin="round">
      <path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"></path>
      <polyline points="9 22 9 12 15 12 15 22"></polyline>
    </svg>

    <span>Về trang Homepage</span>
  </a>


  <!-- USER FOOTER -->
  <div class="side-bottom">

    <a href="index.php?page=profile"
      style="display:flex;align-items:center;gap:10px;text-decoration:none;color:inherit;flex-grow:1;overflow:hidden;"
      title="Xem hồ sơ & đổi mật khẩu">

      <div class="avatar avatar-role-<?= htmlspecialchars($currentRole ?? '') ?>"
        title="<?= htmlspecialchars($user['fullname'] ?? '') ?>">

        <?= htmlspecialchars($userInitial) ?>

      </div>

      <div class="grow user-info-meta" style="overflow:hidden;">

        <b class="user-fullname"
          style="display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"
          title="<?= htmlspecialchars($user['fullname'] ?? '') ?>">

          <?= htmlspecialchars(
            ($user['fullname'] ?? '') ?: ($user['username'] ?? '')
          ) ?>

        </b>

        <div class="user-role-line">
          <?= getRoleBadgeHtml($currentRole) ?>
        </div>

      </div>

    </a>


    <a href="index.php?page=profile"
      class="btn-sidebar-profile <?= $page === 'profile' ? 'active' : '' ?>"
      title="Hồ sơ cá nhân & Đổi mật khẩu"
      style="display:inline-flex;align-items:center;justify-content:center;width:30px;height:30px;border-radius:6px;color:#64748b;text-decoration:none;">

      <svg width="16" height="16" viewBox="0 0 24 24"
        fill="none" stroke="currentColor" stroke-width="2"
        stroke-linecap="round" stroke-linejoin="round">
        <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
        <circle cx="12" cy="7" r="4"></circle>
      </svg>

    </a>


  </div>

</aside>