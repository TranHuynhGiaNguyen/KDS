<?php
/**
 * SmartDine - Thông tin quán dùng cho hóa đơn và thanh toán chuyển khoản QR.
 * Sửa các giá trị dưới đây cho đúng thông tin thật của quán.
 *
 * payment_qr : ảnh QR tĩnh in ở cuối hóa đơn (thay bằng ảnh thật của quán)
 * bank       : tài khoản nhận tiền, dùng để tạo mã VietQR đúng số tiền cho từng hóa đơn
 *   bin          : mã ngân hàng 6 số (MB 970422, Vietcombank 970436, Techcombank 970407,
 *                  BIDV 970418, VietinBank 970415, ACB 970416, VPBank 970432, TPBank 970423,
 *                  Agribank 970405, Sacombank 970403)
 *   name         : tên ngân hàng hiển thị cho nhân viên
 *   account_no   : số tài khoản nhận tiền
 *   account_name : tên chủ tài khoản hiển thị cho nhân viên
 */

return [
    'name'          => 'NTKRestaurant',
    'address'       => '02 Võ Oanh, Thạnh Mỹ Tây, Hồ Chí Minh',
    'phone'         => '0777815075',
    'email'         => 'trangianguyen123@gmail.com',
    'opening_hours' => '10:00 – 22:00',
    'public_url'    => getenv('APP_PUBLIC_URL') ?: '',
    'payment_qr'    => 'assets/images/payment-qr.svg',
    'bank'          => [
        'bin'          => '970415',
        'name'         => 'VietinBank',
        'account_no'   => '109881125028',
        'account_name' => 'TRAN HUYNH GIA NGUYEN',
    ],
];