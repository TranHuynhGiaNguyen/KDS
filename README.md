# SmartDine & KDS

Hệ thống quản lý vận hành nhà hàng tích hợp **đặt bàn trực tuyến**, **QR gọi món tại bàn kèm Trợ lý AI**, **POS phân tách theo vai trò**, **Bếp KDS**, **Thanh toán VietQR đối soát tự động**, **Chấm công QR** và **Quản lý Kho (`warehouse/`)**.

- **Mã nguồn:** `https://github.com/TranHuynhGiaNguyen/KDS`
- **Bản chạy thử:** `https://ntkrestaurant.com`

---

## Mục lục

- [1. Công nghệ sử dụng](#1-công-nghệ-sử-dụng)
- [2. Tính năng chính](#2-tính-năng-chính)
- [3. Phân quyền hệ thống (RBAC)](#3-phân-quyền-hệ-thống-rbac)
- [4. Luồng nghiệp vụ tổng quát](#4-luồng-nghiệp-vụ-tổng-quát)
- [5. Cấu trúc thư mục](#5-cấu-trúc-thư-mục)
- [6. Cài đặt chạy Local (XAMPP)](#6-cài-đặt-chạy-local-xampp)
- [7. Cấu hình Hosting / Production](#7-cấu-hình-hosting--production)
- [8. Kiểm thử tự động](#8-kiểm-thử-tự-động)

---

## 1. Công nghệ sử dụng

- **Backend:** PHP 8.0+ (`PDO` cho KDS/POS/QR; `MySQLi` + Transaction cho module Kho `warehouse/`).
- **Cơ sở dữ liệu:** MySQL / MariaDB (`utf8mb4`, múi giờ `Asia/Ho_Chi_Minh`).
- **Frontend:** HTML5, CSS3 responsive, Vanilla JavaScript ES6+ (`fetch` polling thời gian thực).
- **Thư viện & Dịch vụ tích hợp:**
  - `assets/js/vendor/qrcode.js`: Tạo mã QR cố định từng bàn & mã VietQR chuẩn EMVCo/NAPAS.
  - `phpoffice/phpspreadsheet` (trong `warehouse/vendor/`): Xuất báo cáo doanh thu, đối chiếu kết ca & chấm công ra `.xlsx`.
  - **Google Gemini API** (`config/ai.php`, `api/ai-chat.php`): Trợ lý gợi ý món ăn cho khách & phân tích báo cáo ngày (`api/ai-report.php`).
  - **SePay / Webhook chuyển khoản** (`api/payment-webhook.php`): Tự động đối soát tiền vào và hoàn tất hóa đơn VietQR.

---

## 2. Tính năng chính

### Khách hàng & Đặt bàn (`homepage/`, `qr-order.php`, `rate.php`)
- **Đặt bàn online (`homepage/reservation.php`):** Tự động gán bàn trống nhỏ nhất đủ sức chứa trong khu vực (`capacity ASC`), tra cứu lịch sử tại `homepage/booking-history.php`, bảo vệ bằng cơ chế chống spam 3 lớp (honeypot + thời gian điền ≥ 3s, chuẩn hóa SĐT VN & chống trùng ±120 phút, rate limit nguyên tử trên MySQL).
- **QR gọi món tại bàn (`qr-order.php`):** Mỗi bàn có `qr_token` cố định (`qr_table_codes`), tự khóa loại menu (*Buffet* / *Alacarte*) theo bàn, nút gọi nhân viên (`qr_staff_calls`), đồng bộ trạng thái món từ bếp và chặn gọi thêm khi quản lý đóng bàn.
- **Trợ lý AI SmartDine (`qr-order.php`):** Luân phiên 3 model Gemini (`gemini-3.5-flash-lite`, `gemini-3.1-flash-lite-preview`, `gemini-3-flash-preview`), gợi ý từ thực đơn thật trong DB, kèm rate limit đa tầng theo phiên / IP Wi-Fi dùng chung / toàn hệ thống.
- **Đánh giá nhân viên (`rate.php`):** Tạo link/QR đánh giá 1–5 sao theo hóa đơn và tổng hợp tại trang `ratings`.

### Vận hành Bàn, POS & Bếp KDS
- **Sơ đồ bàn (`staff`):** Xem dạng ô lưới hoặc sơ đồ 2D kéo-thả (`tables`), hỗ trợ gán bàn, chuyển bàn, gộp bàn, trả bàn trống và nhận đặt bàn vào bàn (`seat`).
- **POS theo vai trò (`table-order`):**
  - *POS 3 cột (`admin`, `shift_manager`):* Chọn món từ lưới vào **giỏ nháp ở cột trái** (chưa tính tiền), cho phép giảm/xóa món nháp qua bàn phím số, chặn `Thanh toán` khi còn món nháp và chỉ gửi nguyên lô lên KDS khi bấm **`Xác nhận`** (`action=add_batch`); hỗ trợ đổi vé Buffet & hủy món.
  - *POS Tablet 2 màn hình (`staff`):* Tách 2 màn *Gọi món* (giỏ nháp + `GỬI ORDER`) và *Kiểm đồ*, ẩn nút hủy món đã gửi và đổi gói Buffet.
- **Bếp KDS (`kitchen`):** Nhận món mới (`pending`), cảnh báo quá thời gian chờ, lọc theo trạm bếp và đánh dấu hoàn thành 1 bước (`done`).

### Thanh toán, Quản trị, Chấm công & Kho
- **Thanh toán (`payment`):** Hỗ trợ Tiền mặt và Chuyển khoản **VietQR** (tự động chèn tiền tố `SEVQR`, khóa nút đóng bàn thủ công khi chọn QR và chờ webhook `api/payment-webhook.php` xác nhận); áp dụng Voucher (`vouchers`), tách tiền Tip riêng khỏi doanh thu, tính thuế **VAT tự động** (`8%` đến hết `31/12/2026`, `10%` từ `01/01/2027`).
- **Quản trị (`admin`):** Thống kê doanh thu ngày/tháng/khoảng ngày, hiệu suất bếp, đối chiếu thực xuất cuối ca, xuất Excel `.xlsx`/CSV, in bảng kê và tóm tắt nhanh bằng AI.
- **Chấm công QR (`attendance`, `attendance-management`, `qr-attendance.php`):** Mã QR động 30 giây trên POS kèm mã PIN 6 số dự phòng, phân ca & xuất Excel.
- **Quản lý Kho (`warehouse/`):** Đăng nhập SSO từ KDS (`admin`, `shift_manager`), nhập/xuất kho có transaction chống âm tồn, cảnh báo tồn, import Excel và chốt tồn cuối ngày.

---

## 3. Phân quyền hệ thống (RBAC)

Quản lý tại `includes/auth.php`:

| Vai trò | Tên hiển thị | Trang mặc định | Quyền chính |
| :--- | :--- | :--- | :--- |
| `admin` | Quản trị viên | `index.php?page=admin` | Toàn quyền hệ thống (gồm Tài khoản `users`, Voucher `vouchers`, POS 3 cột, KDS, Kho). |
| `shift_manager` | Quản lý ca | `index.php?page=admin` | Điều hành toàn bộ nghiệp vụ, POS 3 cột, hủy món, đổi vé, KDS, Báo cáo, Kho. Không vào `users` & `vouchers`. |
| `staff` | Nhân viên phục vụ | `index.php?page=staff` | Sơ đồ bàn, POS Tablet 2 màn hình, in tạm tính, thanh toán tiền mặt / theo dõi QR. Không hủy món đã gửi, không đổi vé. |
| `kitchen` | Đầu bếp KDS | `index.php?page=kitchen` | Màn hình KDS, lịch sử bill, xem thực đơn, chấm công & hồ sơ cá nhân. |

---

## 4. Luồng nghiệp vụ tổng quát

```mermaid
flowchart LR
    A["Đặt bàn / Mở bàn"] --> B["Quét QR (qr-order.php) hoặc Gọi món POS"]
    B --> C["Khóa Menu bàn & Xác nhận gửi KDS"]
    C --> D["Bếp KDS chế biến (pending -> done)"]
    D --> E{"Thanh toán"}
    E -->|"Tiền mặt"| F["Thu ngân xác nhận"]
    E -->|"VietQR"| G["SePay Webhook đối soát"]
    F --> H["Xuất hóa đơn + Đánh giá + Đóng bàn"]
    G --> H
```

1. **Đón khách:** Khách đặt bàn qua `homepage/reservation.php` (hệ thống tự động gán bàn trống phù hợp) hoặc nhân viên gán/mở bàn tại `staff`.
2. **Gọi món & khóa menu:** Khách quét QR bàn hoặc nhân viên dùng POS để chọn gói Buffet / Alacarte, thêm món vào giỏ nháp rồi xác nhận gửi xuống KDS.
3. **Chế biến:** Bếp xử lý đơn theo trạm trên `kitchen` và bấm hoàn thành 1 bước.
4. **Thanh toán:** Thu ngân kiểm đồ, áp dụng voucher/tip và thu tiền mặt hoặc chờ Webhook SePay cho VietQR.
5. **Kết thúc:** Đóng đơn, mở khóa menu bàn, sinh link đánh giá `rate.php` và cập nhật báo cáo doanh thu / đối chiếu kho cuối ngày.

---

## 5. Cấu trúc thư mục

```text
KDS/
├── index.php                  # Router trung tâm, session, CSRF & guard phân quyền
├── qr-order.php               # Giao diện khách quét QR gọi món & Chatbot AI
├── qr-attendance.php          # Xác nhận chấm công bằng QR 30s trên điện thoại
├── rate.php                   # Trang khách đánh giá nhân viên theo hóa đơn
├── vat-invoice.php            # Phiếu thông tin hóa đơn VAT
├── smartdine_kds.sql          # Cơ sở dữ liệu khởi tạo mẫu
├── homepage/                  # Trang chủ công khai, thực đơn, đặt bàn & tra cứu
├── pages/                     # Các màn hình nội bộ (admin, staff, table-order, kitchen, payment...)
├── includes/                  # Xử lý nghiệp vụ PHP (auth, orders, tables, checkout, billing, guards...)
├── api/                       # Endpoints JSON (order-item, qr-order, ai-chat, payment-webhook...)
│   └── qr-ordering/           # Module QR ordering bổ trợ & in mã QR bàn
├── assets/                    # CSS, JS, hình ảnh & vendor/qrcode.js
├── config/                    # Cấu hình DB, VAT, AI Gemini, thanh toán & *.local.php.example
├── sql/                       # Các file SQL migration bổ sung (06..11)
├── warehouse/                 # Phân hệ Quản lý Kho độc lập (SSO với KDS + PhpSpreadsheet)
└── tests/                     # Bộ kịch bản kiểm thử CLI PHP (`*_test.php`)
```

---

## 6. Cài đặt chạy Local (XAMPP)

1. Đưa mã nguồn vào `C:\xampp\htdocs\KDS\`.
2. Khởi động **Apache** và **MySQL** trong XAMPP Control Panel (tương thích PHP 8.0+).
3. Khởi tạo cơ sở dữ liệu:
   - Mở `http://localhost/KDS/` để `config/database.php` tự tạo database `smartdine_kds` (khi chạy localhost), **hoặc** tạo DB `smartdine_kds` trong phpMyAdmin, import [`smartdine_kds.sql`](smartdine_kds.sql) rồi chạy các file trong `sql/` (`06_login_attempts.sql` → `11_seed_buffet_and_menu.sql`).
4. *(Tùy chọn)* Tạo file cấu hình local từ các mẫu trong `config/` (và `warehouse/config.local.php` nếu cần cấu hình riêng):
   - `config/ai.local.php` (từ `config/ai.local.php.example`) — thêm Google Gemini API key.
   - `config/payment.local.php` (từ `config/payment.local.php.example`) — thêm `webhook_secret` SePay.
5. Nếu chưa có `warehouse/vendor/`, chạy `composer install` bên trong thư mục `warehouse/`.
6. Truy cập nhanh:
   - Trang chủ & Đặt bàn: `http://localhost/KDS/` (hoặc `http://localhost/KDS/homepage/`)
   - Đăng nhập nội bộ: `http://localhost/KDS/index.php?page=login`
   - QR gọi món mẫu: `http://localhost/KDS/qr-order.php?table=B01`
   - Quản lý Kho: `http://localhost/KDS/warehouse/`

---

## 7. Cấu hình Hosting / Production

Không commit các tệp `*.local.php` (đã loại trừ trong `.gitignore` và chặn truy cập trực tiếp qua `.htaccess`). Khi triển khai lên hosting thật cần tạo từ các tệp `.example`:

- `config/database.local.php` & `warehouse/config.local.php`: thông tin kết nối MySQL production (`DB_HOST`, `DB_USER`, `DB_PASS`, `DB_NAME`).
- `config/ai.local.php`: khóa API Gemini thực tế.
- `config/payment.local.php`: cấu hình `provider` (mặc định `sepay`) và `webhook_secret`.
- Cập nhật thông tin quán & tài khoản ngân hàng nhận VietQR trong `config/restaurant.php`, sau đó trỏ Webhook biến động số dư từ SePay về `https://<ten-mien>/api/payment-webhook.php`.
- Đổi toàn bộ mật khẩu mặc định ngay sau khi đưa hệ thống vào vận hành.

---

## 8. Kiểm thử tự động

Thư mục `tests/` gồm **23** kịch bản kiểm thử (`*_test.php`).

- Các bài test không cần DB chạy trực tiếp bằng PHP CLI:
  ```bash
  php tests/billing_test.php
  php tests/order_permissions_test.php
  ```
- Các bài test DB có lớp bảo vệ `tests/database-safety.php` bắt buộc trỏ biến môi trường sang DB test (ví dụ `smartdine_kds_auth_test` hoặc `smartdine_kds_revenue_test`) để tránh đụng dữ liệu thật:
  ```powershell
  $env:DB_NAME='smartdine_kds_auth_test'
  $env:WAREHOUSE_DB_NAME='smartdine_kds_auth_test'
  $env:WAREHOUSE_AUTH_DB_NAME='smartdine_kds_auth_test'
  php -d zend.assertions=1 -d assert.exception=1 tests/attendance_qr_test.php
  ```
