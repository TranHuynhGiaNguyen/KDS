<?php

require_once __DIR__ . '/config.php';

warehouse_session_start();

if (warehouse_try_kds_sso($authConn)) {
  redirect_to('index.php');
}

if (!empty($_SESSION['user_id'])) {
  http_response_code(403);
  exit('Bạn không có quyền truy cập Quản lý kho.');
}

$kdsBase = rtrim(dirname(warehouse_base_url()), '/');

header('Location: ' . $kdsBase . '/index.php?page=login');
exit;
