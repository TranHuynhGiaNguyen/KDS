<?php

require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/../includes/session-logout.php';

warehouse_session_start();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  http_response_code(405);
  header('Allow: POST');
  exit('Phương thức đăng xuất không hợp lệ.');
}

require_csrf();

// Kết thúc phiên đăng nhập chung KDS và Warehouse
smartdineDestroyCurrentSession();

// Xóa cookie Warehouse cũ
setcookie('WAREHOUSE_SESSID', '', [
  'expires'  => time() - 42000,
  'path'     => rtrim(warehouse_base_url(), '/') . '/',
  'domain'   => '',
  'secure'   => warehouse_is_https_request(),
  'httponly' => true,
  'samesite' => 'Lax',
]);

// Quay về trang đăng nhập chính
$kdsBase = rtrim(dirname(warehouse_base_url()), '/');

header('Location: ' . $kdsBase . '/index.php?page=login');
exit;
