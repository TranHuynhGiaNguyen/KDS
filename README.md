# SmartDine & KDS — Hệ thống Quản lý Nhà hàng, Bếp KDS, QR Order & Kho

Hệ thống quản lý vận hành nhà hàng toàn diện kết hợp **Bếp KDS (Kitchen Display System)**, **POS phân tách theo vai trò**, **QR gọi món tại bàn kèm Trợ lý AI Gemini**, **Thanh toán VietQR đối soát Webhook tự động**, **Đặt bàn trực tuyến** và **Phân hệ Quản lý Kho (`warehouse/`)**.

---

## Mục lục
- [1. Tổng quan & Công nghệ sử dụng](#1-tổng-quan--công-nghệ-sử-dụng)
- [2. Phân quyền RBAC & Tài khoản mẫu](#2-phân-quyền-rbac--tài-khoản-mẫu)
- [3. Các phân hệ & Tính năng chính](#3-các-phân-hệ--tính-năng-chính)
- [4. Luồng nghiệp vụ toàn hệ thống (Workflows)](#4-luồng-nghiệp-vụ-toàn-hệ-thống-workflows)
- [5. Hướng dẫn cách sử dụng chi tiết](#5-hướng-dẫn-cách-sử-dụng-chi-tiết)
- [6. Cấu trúc Cơ sở dữ liệu (MySQL / MariaDB)](#6-cấu-trúc-cơ-sở-dữ-liệu-mysql--mariadb)
- [7. Cấu trúc thư mục dự án](#7-cấu-trúc-thư-mục-dự-án)
- [8. Hướng dẫn cài đặt Local (XAMPP)](#8-hướng-dẫn-cài-đặt-local-xampp)
- [9. Cấu hình Production & Triển khai Hosting](#9-cấu-hình-production--triển-khai-hosting)
- [10. Kiểm thử tự động (Test Suite)](#10-kiểm-thử-tự-động-test-suite)

---

## 1. Tổng quan & Công nghệ sử dụng

- **Backend:** PHP 8+ (PDO với prepared statements cho KDS/POS/QR; MySQLi với prepared statements & transaction cho phân hệ Kho).
- **Database:** MySQL / MariaDB (`utf8mb4_unicode_ci`, múi giờ `Asia/Ho_Chi_Minh` / `+07:00`).
- **Frontend:** HTML5, CSS3 responsive, Vanilla JavaScript ES6+ (`fetch` polling thời gian thực, không phụ thuộc framework nặng).
- **Thư viện & Tích hợp ngoài:**
  - `assets/js/vendor/qrcode.js`: Sinh mã QR tĩnh gắn bàn & mã VietQR chuẩn EMVCo/NAPAS ngay tại client.
  - `phpoffice/phpspreadsheet` (cài trong `warehouse/vendor/`): Xuất báo cáo doanh thu, hiệu suất bếp & đối chiếu kết ca ra Excel `.xlsx` có bảng kẻ viền.
  - **Google Gemini API** (`config/ai.php` + `api/ai-chat.php`): Chatbot AI tư vấn thực đơn và thêm món vào giỏ hàng theo dữ liệu thật từ DB.
  - **SePay / Casso / PayOS Webhook** (`includes/payment-gateway.php` + `api/payment-webhook.php`): Đối soát tiền chuyển khoản VietinBank (`SEVQR HDxxxxxx Ban ...`) và tự động đóng bàn.

---

## 2. Phân quyền RBAC & Tài khoản mẫu

Hệ thống hỗ trợ 4 vai trò nội bộ trong `SMARTDINE_ROLES` (`includes/auth.php`), bảo mật mật khẩu bằng `password_hash()` (tự rehash khi đăng nhập):

| Vai trò (`role`) | Tên hiển thị | Trang mặc định | Quyền hạn chính |
| :--- | :--- | :--- | :--- |
| **`admin`** | Quản trị viên | `index.php?page=admin` | **Toàn quyền**: Tổng quan doanh thu, Báo cáo kết ca & Excel, Nhân sự (`users`), Voucher (`vouchers`), Thực đơn, Bàn/Khu vực, POS 3 cột, Hủy món, Đổi vé Buffet, Bếp KDS, Kho (`warehouse/`). |
| **`shift_manager`** | Quản lý ca | `index.php?page=admin` | Mọi chức năng vận hành (Tổng quan, Sơ đồ bàn, POS 3 cột, Hủy món, Đổi vé Buffet, Bếp KDS, Thực đơn, Đặt bàn, Bàn/Khu vực, Kho `warehouse/`). **Không** truy cập Quản lý tài khoản (`users`) và Mã giảm giá (`vouchers`). |
| **`staff`** | Nhân viên phục vụ | `index.php?page=staff` | Sơ đồ bàn, Gán/Chuyển/Gộp/Trả bàn, Quản lý đặt bàn (`reservations`), POS Tablet 2 màn hình (*Gọi món / Kiểm đồ*), Thêm Vé Buffet cùng gói đang khóa, Thanh toán tiền mặt / theo dõi QR. **Không** được hủy món đã gửi và **không** được đổi vé bàn đã khóa. |
| **`kitchen`** | Đầu bếp KDS | `index.php?page=kitchen` | Màn hình Bếp KDS (tiếp nhận & đánh dấu hoàn thành món 1 bước), Lịch sử bill, Xem thực đơn, Hồ sơ cá nhân. |

---
## 3. Các phân hệ & Tính năng chính

### A. Phía Khách hàng & Đặt bàn (`homepage/`, `qr-order.php`, `rate.php`)
- **Trang chủ & Đặt bàn trực tuyến** (`homepage/index.php`, `homepage/reservation.php`, `homepage/booking-history.php`):
  - Xem thực đơn nổi bật theo danh mục, chọn bàn/khu vực/ngày giờ đặt bàn (kiểm tra trùng lịch), tra cứu lịch sử đặt bàn không cần đăng nhập.
- **QR Gọi món tại bàn** (`qr-order.php` + `api/qr-order.php` + `includes/qr-tables.php`):
  - Mỗi bàn được cấp 1 `qr_token` cố định (`qr_table_codes`).
  - **Khóa cứng menu bàn (`table_menu_locks`):** Khi khách chọn gói Buffet hoặc *Menu Gọi món (Alacarte)*, bàn bị khóa cứng cho đến khi thanh toán xong mới mở khóa lại; nếu khóa `alacarte`, tab *Món buffet* (`0đ`) bị ẩn/chặn để chống gian lận.
  - Tự động thêm **Vé Buffet** vào hóa đơn khi khách chọn gói Buffet (trạng thái `done`, không làm phiền Bếp KDS).
  - Đồng bộ trạng thái món đã gọi theo thời gian thực từ bếp, nút **Gọi nhân viên** (`qr_staff_calls`), và tự hiển thị mã VietQR + trạng thái tự động xác nhận thanh toán.
- **Trợ lý AI Chatbot** (`includes/customer-ai-widget.php` + `api/ai-chat.php`):
  - Tích hợp trên các trang khách hàng và `qr-order.php`, đọc trực tiếp danh mục/món ăn đang bán từ DB để gợi ý và thêm món vào giỏ.
- **Đánh giá nhân viên phục vụ** (`rate.php` + `includes/ratings.php`):
  - Mỗi hóa đơn sinh link/QR đánh giá riêng (`service_ratings.token`), khách chấm 1–5 sao & nhận xét cho nhân viên phụ trách bàn.

### B. Vận hành Bàn & POS Phân tách theo Vai trò (`pages/staff.php`, `pages/table-order.php`)
- **Sơ đồ bàn thời gian thực** (`pages/staff.php`, `api/table-live.php`, `assets/js/table-live.js`):
  - Chế độ **Ô lưới** và **Sơ đồ 2D thực tế** (kéo/lưu vị trí qua `api/save-table-layout.php`).
  - Nghiệp vụ **Gán bàn / Cập nhật khách, Chuyển bàn, Gộp bàn, Trả bàn trống** (`includes/tables.php`, `api/table-action.php`) kèm tiếp nhận thông báo *Gọi NV* từ QR.
  - Xác nhận khách đặt bàn vào bàn (`seatPublicReservation()`) chuyển trạng thái sang `seated` và gán bàn tự động.
- **POS Tablet 2 màn hình cho `staff`** (`includes/table-order-staff-pos.php`, `assets/js/order-items.js`):
  - *Màn 1 (Gọi món):* Giỏ món nháp bên trái | Tab *Buffet / Alacarte / Đồ uống* + *Tìm kiếm* bên phải.
  - *Màn 2 (Kiểm đồ):* Tiến độ ra món theo trạm bếp, danh sách món đã gọi (ẩn/hiện món đã hủy), in phiếu tạm tính (`api/provisional-bill.php`), áp dụng giảm giá NV / Voucher, chuyển sang Thanh toán.
  - Hiển thị thẻ **🎫 Vé Buffet** ngay trên màn hình gọi món (chỉ cho phép thêm vé của đúng gói bàn đang khóa).
- **POS 3 cột cảm ứng cho `admin` & `shift_manager`** (`includes/table-order-classic-pos.php`, `assets/js/order-items-classic.js`):
  - Cột Trái (Chi tiết bill & tổng tiền) | Cột Giữa (**Vé Buffet**, Danh mục & Món ăn chạm thêm liên tiếp) | Cột Phải (Thông tin bàn, Trạng thái khóa menu, Numpad số lượng ảo, Ghi chú, Nút **🎫 Đổi vé / Menu**).
  - Hỗ trợ hủy món linh hoạt theo số lượng (`cancelOrderItem()`).
  - **Đổi vé (`api/table-menu.php`):** Chỉ `admin` và `shift_manager` được quyền đổi gói Buffet, chuyển sang `alacarte` hoặc mở khóa menu bàn; tự động hủy vé Buffet cũ và cập nhật lại `payment_intents`.

### C. Bếp KDS (`pages/kitchen.php`, `includes/kitchen.php`, `api/kitchen-status.php`)
- Hiển thị đơn hàng đang mở theo từng bàn (chỉ gồm các món ở trạng thái `pending`, xếp ưu tiên theo thời gian chờ `warning` >= 10 phút / `urgent` >= 20 phút).
- **Quy trình 1 bước:** Bấm *In phiếu bếp / Hoàn thành* chuyển thẳng món từ `pending` → `done` (`done_at`) và cập nhật ngay lên màn hình Kiểm đồ & QR khách.

### D. Thanh toán, Thuế VAT & Đối soát Webhook VietQR (`pages/payment.php`, `includes/checkout.php`, `includes/vietqr.php`, `includes/payment-gateway.php`)
- **Tính tiền chuẩn hóa (`config/billing.php`, `includes/billing.php`):**
  - Phí phục vụ `5%`, giảm giá `%` / số tiền / mã Voucher (`vouchers`), thuế GTGT (VAT) tự động `8%` đến hết `31/12/2026` và `10%` từ `01/01/2027`.
- **VietQR EMVCo & Khóa đóng bàn thủ công cho QR:**
  - Sinh mã VietQR động chứa chính xác `BIN`, `STK`, `số tiền` và `nội dung chuyển khoản` (`includes/vietqr.php`). Khi dùng **VietinBank (`970415`) + SePay**, tự động chèn tiền tố `SEVQR ` (ví dụ: `SEVQR HD000008 Ban B01`).
  - Nút đóng bàn bị **khóa khi chọn Chuyển khoản QR** (`checkoutTable()` từ chối nếu thiếu `webhook_verified = true`): chỉ Webhook hợp lệ từ `api/payment-webhook.php` (hỗ trợ SePay Apikey, Bearer, Casso `Secure-Token`, PayOS) mới được phép xuất hóa đơn & đóng bàn; màn hình thu ngân và QR khách tự động chuyển trạng thái qua `api/payment-status.php`.
  - Thanh toán **Tiền mặt** xác nhận bình thường, tự tính tiền thừa và in hóa đơn kèm mã QR đánh giá (`includes/receipt.php`).

### E. Quản trị, Báo cáo, Chấm công QR & Kho (`pages/admin.php`, `pages/attendance.php`, `warehouse/`)
- **Admin Dashboard (`pages/admin.php`):** Doanh thu theo ngày / tháng / khoảng ngày, phân tách theo khu vực, phương thức thanh toán, top món ăn, **Hiệu suất Bếp** (`includes/kitchen-metrics.php`), **Báo cáo Kết ca** (`includes/shift-reconciliation.php`), **Xuất Excel `.xlsx` / CSV** (`includes/excel-report.php`) và **In bảng kê** (`includes/print-bill-report.php`).
- **Chấm công QR 30 giây trên máy POS & Quản lý Chấm công (`pages/attendance.php`, `qr-attendance.php`, `pages/attendance-management.php`):** Đã bỏ chấm công thủ công; khi nhân viên bấm vào/ra ca trên **điện thoại**, hệ thống gửi yêu cầu lên máy **POS (`admin` / `shift_manager`)** để hiển thị mã QR động (`30` giây) và **mã 6 chữ số dự phòng** (kèm Popup nổi toàn màn hình POS, **không bị khóa** kể cả khi Quản lý ca tự chấm công cho bản thân). Nhân viên cầm điện thoại quét QR trên màn hình POS (hoặc gõ lại 6 số trên màn hình POS) để hoàn tất; tự động tính giờ công qua đêm, lưu nhật ký điều chỉnh (`attendance_adjustments`) và xuất báo cáo Excel `.xlsx` (`api/attendance-export.php`).
- **Bảo vệ đăng nhập & Mã nhân viên (`includes/login-throttle.php`, `sql/08_employee_codes.sql`):** Tự động cấp mã nhân viên vĩnh viễn (`NV001`, `NV002`, ...) và giới hạn đăng nhập sai theo bảng `login_attempts`.
- **Quản lý danh mục phụ trợ:** Thực đơn & Gói Buffet (`pages/dishes.php`), Bàn, Khu vực & QR bàn (`pages/tables.php`), Mã giảm giá (`pages/vouchers.php`), Nhân sự (`pages/users.php`), Lịch sử Bill (`pages/bills.php`).
- **Quản lý Kho (`warehouse/`):** Tích hợp SSO từ KDS cho `admin` và `shift_manager`, giao diện sử dụng toàn bộ icon SVG đồng bộ; quản lý sản phẩm nguyên vật liệu, nhập kho, xuất kho an toàn chống âm tồn kho, lịch sử giao dịch, chốt tồn cuối ngày (`daily_stock.php`) và import Excel (`inventory_import.php`).

---

## 4. Luồng nghiệp vụ toàn hệ thống (Workflows)

```mermaid
flowchart LR
    A["Khách vào bàn / Đặt bàn"] --> B["Quét QR tại bàn (qr-order.php) hoặc NV mở bàn POS"]
    B --> C["Chọn & Khóa cứng Menu (Buffet / Alacarte) + Thêm Vé Buffet"]
    C --> D["Gọi món (QR / Chatbot AI / POS)"]
    D --> E["Bếp KDS tiếp nhận (pending) -> Hoàn thành 1 bước (done)"]
    E --> F["Kiểm đồ / Áp Voucher / Giảm giá"]
    F --> G{"Phương thức thanh toán"}
    G -->|"Tiền mặt"| H["Thu ngân bấm xác nhận Tiền mặt"]
    G -->|"Chuyển khoản QR"| I["Quét VietQR (SEVQR HDxxxxxx) -> SePay Webhook"]
    H --> J["Xuất hóa đơn + QR Đánh giá (rate.php) + Mở khóa menu & Trả bàn trống"]
    I --> J
```

### Luồng 1: Đặt bàn trực tuyến & Nhận bàn (Reservation → Check-in)
1. Khách truy cập `homepage/reservation.php`, chọn ngày, giờ, số lượng khách và chọn bàn trống (`public_reservations` kiểm tra trùng khung giờ).
2. Đơn đặt bàn được lưu ở trạng thái `pending` kèm mã đặt bàn `SDxxxxxx`; khách có thể tra cứu tại `homepage/booking-history.php`.
3. Nhân viên (`staff`), Quản lý ca (`shift_manager`) hoặc Admin mở **Quản lý đặt bàn** (`index.php?page=reservations`), xác nhận lịch (`confirmed`) và khi khách tới quán bấm nút **Cho vào bàn (`seatPublicReservation()`)**.
4. Hệ thống tự chuyển đặt bàn sang `seated`, đồng thời tạo bản ghi đang phục vụ trong `table_assignments` và hiển thị bàn bận ngay trên Sơ đồ bàn (`index.php?page=staff`).

### Luồng 2: QR Gọi món tại bàn, Khóa cứng Menu & Đồng bộ Bếp KDS
1. Khách dùng điện thoại quét mã QR cố định của bàn (`qr-order.php?qr=<token>`).
2. **Nếu bàn chưa khóa menu:** Khách thấy Màn hình 1 để xem trước menu từng gói Buffet hoặc *MENU GỌI MÓN (Alacarte)*.
   - Khi khách bấm **Chọn menu** → xác nhận khóa menu (`POST api/qr-order.php` với `action=select_menu`):
     - Nếu chọn **Buffet**, khách chọn số lượng vé người; hệ thống tự động ghi dòng `Vé <Tên gói>` (trạng thái `done`, không làm phiền Bếp KDS) vào `order_items` và khóa bàn trong `table_menu_locks`.
     - Nếu chọn **Alacarte**, hệ thống khóa `menu_type = 'alacarte'` và ẩn/chặn toàn bộ món Buffet `0đ`.
3. **Sau khi khóa:** Mọi thiết bị quét QR bàn đó (hoặc khi tải lại trang) đều vào thẳng thực đơn đã khóa cho đến khi thanh toán xong bàn. Khách có thể tự chọn món hoặc dùng **Chatbot AI Gemini** để thêm món vào giỏ và bấm **Gửi xuống bếp** (`action=submit`).
4. Các món ăn được đẩy thẳng vào `orders`/`order_items` (`status = 'pending'`) và xuất hiện ngay trên **Màn hình Bếp KDS** (`index.php?page=kitchen`). Khi đầu bếp bấm **In phiếu bếp / Hoàn thành**, trạng thái chuyển `pending` → `done` và cập nhật theo thời gian thực về màn hình **Món đã gọi** của khách cũng như màn **Kiểm đồ** của nhân viên.
5. Nếu khách cần hỗ trợ, bấm **Gọi NV** (`action=call_staff`) để phát thông báo trên Sơ đồ bàn và trang Chi tiết bàn (`qr_staff_calls`).

### Luồng 3: Vận hành tại quầy POS, Vé Buffet & Phân quyền Đổi vé
- **Nhân viên phục vụ (`staff`):** Sử dụng giao diện Tablet 2 màn hình (*Gọi món* | *Kiểm đồ*). Có thể thêm món ăn, thêm **Vé Buffet** đúng với gói đang khóa của bàn (`add_buffet_ticket`), in QR bàn, in phiếu kiểm đồ, áp dụng giảm giá/voucher hoặc chuyển sang thanh toán. **Không** được hủy món đã gửi xuống bếp và **không** được đổi vé/đổi gói menu của bàn đã khóa.
- **Quản lý ca (`shift_manager`) & Admin (`admin`):** Sử dụng giao diện POS 3 cột + Numpad ảo. Có toàn quyền hủy/giảm số lượng món đã gửi và bấm **🎫 Đổi vé / Menu** (`POST api/table-menu.php`) để chuyển đổi gói Buffet, chuyển sang Alacarte hoặc mở khóa bàn cho khách chọn lại (vé Buffet cũ tự động chuyển `cancelled` để lưu lịch sử đối soát).
- **Chuyển bàn / Gộp bàn (`api/table-action.php`):** Toàn bộ `orders`, `table_assignments` và trạng thái khóa menu `table_menu_locks` được chuyển/hợp nhất đồng bộ theo bàn đích.

### Luồng 4: Thanh toán (Tiền mặt / VietQR Webhook tự động) & Đánh giá
1. Thu ngân mở trang Thanh toán (`index.php?page=payment&table=<mã_bàn>`), hệ thống tạo/cập nhật `payment_intents` với số tiền cần thu đã tính phí phục vụ `5%`, giảm giá/voucher và VAT (`8%` đến `31/12/2026`, `10%` từ `01/01/2027`).
2. **Nếu chọn Tiền mặt:** Nhập số tiền khách đưa → hệ thống tính tiền thừa → bấm **Xác nhận thanh toán tiền mặt** để hoàn tất.
3. **Nếu chọn Chuyển khoản QR:**
   - Nút xác nhận thủ công **bị khóa hoàn toàn** để tránh sai sót đối soát.
   - Khách quét mã VietQR động trên màn hình thu ngân hoặc màn hình `qr-order.php` của khách (chứa sẵn số tiền và nội dung bắt đầu bằng `SEVQR HDxxxxxx Ban ...`).
   - Khi tiền vào VietinBank, **SePay** đẩy Webhook về `api/payment-webhook.php` kèm header xác thực `Authorization: Apikey <secret>`.
   - Server kiểm tra secret, tách mã đơn `HDxxxxxx`, đối chiếu số tiền nhận `>= total`, sau đó tự động gọi `checkoutTable(..., 'qr', ..., ['webhook_verified' => true])` (chống trùng lặp theo `gateway_tx_id`).
   - Polling tại `api/payment-status.php` phát hiện `paid = true` → tự chuyển hướng màn hình thu ngân sang hóa đơn và hiển thị thông báo thành công kèm nút đánh giá trên điện thoại khách.
4. **Sau khi `checkoutTable()` hoàn tất:** Đơn `orders` → `paid`, xuất `invoices` + `payments`, đóng `table_assignments`, đóng `qr_table_sessions`, **đóng khóa menu `table_menu_locks`** (giải phóng bàn về trạng thái trống cho khách mới) và sinh mã QR đánh giá `rate.php?t=<token>`.

### Luồng 5: Quản lý Kho (`warehouse/`) & Đối chiếu kết ca
1. `admin` hoặc `shift_manager` truy cập `/KDS/warehouse/` (tự động đăng nhập qua SSO từ phiên KDS nếu đang đăng nhập).
2. Quản lý danh mục nguyên vật liệu (`products`), nhập kho (`stock_in.php` / `inventory_import.php`), xuất kho an toàn có khóa giao dịch chống âm tồn kho, cảnh báo thiếu hàng (`stock_alerts`) và chốt tồn cuối ngày (`daily_stock.php` → `daily_stock_snapshots`).
3. Cuối ca, Quản lý ca / Admin vào `index.php?page=admin` tab **Đối chiếu kết ca** để so sánh số lượng món thực bán từ bill KDS với biến động tồn kho trong ngày, sau đó xuất báo cáo Excel `.xlsx` hoặc in bảng kê bàn giao ca.

---

## 5. Hướng dẫn cách sử dụng chi tiết

### A. Dành cho Khách hàng (Không cần tài khoản)
1. **Đặt bàn trước:** Vào `http://localhost/KDS/` → chọn **Đặt bàn** (`homepage/reservation.php`) → nhập ngày, giờ, số người, chọn bàn trống trên sơ đồ và gửi yêu cầu → nhận mã `SDxxxxxx` để tra cứu tại `homepage/booking-history.php`.
2. **Quét QR gọi món tại bàn:** Quét mã QR đặt trên bàn (`qr-order.php?qr=...`) → chọn gói **Buffet** (nhập số vé người) hoặc **MENU GỌI MÓN** → xác nhận khóa menu → chạm dấu `+` hoặc mở **Trợ lý AI** góc phải dưới để thêm món vào giỏ → mở giỏ bấm **Xác nhận gọi món · Gửi xuống bếp**.
3. **Theo dõi món, gọi phục vụ & thanh toán:** Mở tab **Món đã gọi** để xem trạng thái bếp (*Chờ bếp tiếp nhận / Đang chế biến / Đã ra món*) và tổng tạm tính; bấm **Gọi NV** ở thanh trên cùng nếu cần hỗ trợ; quét mã **VietQR** ngay dưới hóa đơn tạm tính để chuyển khoản và chờ hệ thống tự xác nhận trong 1–3 giây.
4. **Đánh giá phục vụ:** Sau khi thanh toán thành công, bấm **⭐ Đánh giá phục vụ** trên màn hình QR (hoặc quét mã QR in ở cuối hóa đơn giấy `rate.php?t=...`) để chấm 1–5 sao cho nhân viên.

### B. Dành cho Nhân viên Phục vụ (`staff`)
1. Đăng nhập tại `index.php?page=login` (mặc định vào **Sơ đồ bàn** `index.php?page=staff`).
2. **Đón khách & điều phối bàn:**
   - Nếu khách đặt trước: vào **Khách đặt bàn** (`index.php?page=reservations`) bấm **Cho vào bàn**.
   - Nếu khách vãng lai: bấm **Gán bàn** chọn bàn, số khách và nhân viên phụ trách (hoặc bấm trực tiếp vào ô bàn trống).
   - Khi có yêu cầu đổi chỗ / ghép nhóm: dùng **Chuyển bàn** hoặc **Gộp bàn**; nếu bàn gắn nhầm chưa gọi món có thể bấm **Trả bàn trống**.
3. **Gọi món & Thêm Vé Buffet (`index.php?page=table-order&table=B01`):**
   - Bấm vào các món ở cột phải (tab **Buffet**, **Alacarte**, **Đồ uống**) hoặc chọn thẻ **🎫 VÉ BUFFET** ở đầu tab *Buffet* để đưa vào giỏ nháp cột trái → bấm **GỬI ORDER** để đẩy xuống Bếp KDS.
   - Có thể bấm **In QRCode** để lấy/in mã QR đưa khách tự gọi món; kiểm tra tiến độ bếp tại nút **Ra món** hoặc mở màn **Kiểm đồ** để in phiếu tạm tính, áp dụng **Giảm giá nhân viên** / **Voucher** và sang **Phiếu thanh toán**.

### C. Dành cho Đầu bếp (`kitchen`)
1. Đăng nhập tài khoản `kitchen` → hệ thống mở thẳng **Màn hình bếp** (`index.php?page=kitchen`).
2. Các thẻ bàn hiển thị danh sách món `pending` sắp xếp theo thời gian chờ (tự đổi màu cảnh báo vàng sau 10 phút và đỏ khẩn cấp sau 20 phút).
3. Khi chế biến xong món nào, bấm nút **Hoàn thành / In phiếu bếp** trên món đó (hoặc bàn đó) để đẩy trạng thái `done` báo cho nhân viên phục vụ và khách hàng.

### D. Hướng dẫn sử dụng TOÀN BỘ trang ở role Quản lý ca (`shift_manager`) & Admin (`admin`)

Sau khi đăng nhập tại `index.php?page=login`, cả `admin` và `shift_manager` đều được điều hướng mặc định vào trang **Tổng quan (`index.php?page=admin`)** và dùng chung bộ giao diện vận hành **POS 3 cột**. Điểm khác biệt duy nhất về quyền hạn:

| Nhóm trang | Quản lý ca (`shift_manager`) | Quản trị viên (`admin`) |
| :--- | :---: | :---: |
| Tổng quan & Báo cáo (`admin`), Kho (`warehouse/`) | ✅ | ✅ |
| Sơ đồ bàn (`staff`), Chi tiết bàn POS 3 cột (`table-order`), Thanh toán (`payment`) | ✅ | ✅ |
| Chấm công cá nhân QR (`attendance`) & **Quản lý chấm công** (`attendance-management`) | ✅ | ✅ |
| Bếp KDS (`kitchen`), Lịch sử bill (`bills`), Quản lý đặt bàn (`reservations`) | ✅ | ✅ |
| Quản lý thực đơn (`dishes`), Quản lý bàn & khu vực (`tables`), Hồ sơ cá nhân (`profile`) | ✅ | ✅ |
| **Quản lý nhân viên (`users`)**, **Mã khuyến mãi (`vouchers`)** | ❌ Bị chặn | ✅ Toàn quyền |

---

#### 1. Tổng quan & Báo cáo Doanh thu (`index.php?page=admin`) · *Admin & Quản lý ca*
- **5 chế độ xem trên thanh tab (`mode`):**
  1. **`Theo ngày` (`mode=day`):** Xem doanh thu, số hóa đơn, tiền mặt / chuyển khoản QR, phân bổ khu vực và top món bán chạy theo ngày cụ thể (có chip chọn nhanh *Hôm nay*, *Hôm qua*, *7 ngày trước*).
  2. **`Theo tháng` (`mode=month`):** Chọn tháng (`YYYY-MM`) hoặc bấm chip *Tháng này / Tháng trước* để xem tổng hợp cả tháng và biểu đồ theo ngày.
  3. **`Theo khoảng ngày` (`mode=range`):** Chọn `Từ ngày` → `Đến ngày` (hoặc chip *7 ngày qua*, *30 ngày qua*, *Tháng này*) và bấm **Lọc dữ liệu**.
  4. **`Hiệu suất bếp` (`mode=kitchen`):** Theo dõi **Thời gian chế biến TB**, **Thời gian chờ phục vụ TB**, tỷ lệ đúng giờ / trễ giờ, cảnh báo các món hay bị chậm và tải theo từng quầy bếp.
  5. **`Đối chiếu thực xuất` (`mode=reconcile`):** Bấm trực tiếp tab hoặc nút **Báo cáo thực xuất (Kết ca)** để đối chiếu số lượng món thực bán trong ngày (gom theo nhóm *Bếp nóng*, *Rau/Salad*, *Lẩu/Súp*, *Quầy Bar*) với lượng hàng tồn kho cuối ngày trong `warehouse/`.
- **Công cụ xuất & in:** Bấm **Xuất Excel (Bảng kẻ)** để tải file `.xlsx` có định dạng bảng viền chuẩn (hoặc CSV nếu chọn export CSV), bấm **In báo cáo** để in trực tiếp hoặc lưu PDF.

#### 2. Sơ đồ bàn & Điều phối (`index.php?page=staff`) · *Admin & Quản lý ca*
- **Thanh nút đầu trang:**
  - **Gán bàn:** Chọn bàn trống, nhập số lượng khách, tên/SĐT khách, nhân viên phụ trách và ghi chú phục vụ.
  - **Chuyển bàn:** Chuyển toàn bộ `orders`, món đang phục vụ, thông tin khách và trạng thái **khóa menu bàn** từ bàn đang có khách sang 1 bàn trống khác.
  - **Gộp bàn:** Hợp nhất món ăn, số khách và đơn hàng từ bàn nguồn vào bàn đích đang phục vụ; bàn nguồn trở về trạng thái trống.
  - **Khách đặt bàn / Màn hình bếp / Làm mới:** Mở nhanh trang duyệt đặt bàn, KDS hoặc đồng bộ lại trạng thái bàn.
- **2 chế độ xem:** Chuyển qua lại giữa **Ô lưới** và **Sơ đồ 2D Thực tế**; lọc theo khu vực (`Tất cả khu vực`) hoặc trạng thái (`Bàn chưa có khách` / `Bàn đang có khách`).
- **Tương tác ô bàn:** Bàn trống có viền sáng; bàn đang phục vụ hiện số khách, số món, tổng tiền tạm tính; nếu khách vừa bấm *Gọi NV* trên QR sẽ hiện huy hiệu **🔔 Gọi NV**. Bấm vào bất kỳ ô bàn đang hoạt động nào để mở màn POS chi tiết (`table-order`).

#### 3. Chi tiết bàn POS 3 cột (`index.php?page=table-order&table=<MÃ_BÀN>`) · *Admin & Quản lý ca*
Giao diện POS cổ điển gồm 3 cột thao tác trực tiếp trên máy tính / màn hình cảm ứng thu ngân:
- **Cột Trái (Chi tiết Bill):**
  - Hiển thị tên khách/Khách lẻ, giờ vào bàn, danh sách món đã gọi kèm trạng thái bếp (*Chờ tiếp nhận / Đang nấu / Đã nấu xong*), ghi chú món, thành tiền, *Tạm tính*, *Phí phục vụ (5%)*, *VAT* và *Thanh toán*.
  - Nếu có thông báo **🔔 Khách vừa bấm Gọi nhân viên**, bấm **Đã tiếp nhận** để đóng cảnh báo.
  - Dùng nút `▲` / `▼` để cuộn nhanh danh sách bill dài.
- **Cột Giữa (Thực đơn, Vé Buffet & Món ăn):**
  - **Thanh công cụ:** `Menu` (về danh sách nhóm), `Tìm món` (mở ô gõ tìm không dấu), `KDS Bếp`, `Làm mới`.
  - **🎫 VÉ BUFFET (Thêm vé vào màn hình):** Bấm vào ô vé (ví dụ *🎫 Vé Buffe bình dân*) để cộng số vé tương ứng với số lượng trên Numpad vào hóa đơn (vé ghi nhận trạng thái `done`, tính tiền ngay nhưng **không** đẩy lên Bếp KDS). Nếu bàn đang khóa sang gói khác, bấm vào ô vé sẽ mở ngay hộp thoại **Đổi vé**.
  - **ALACARTE / GỌI MÓN LẺ & MENU BUFFET:** Bấm vào từng ô danh mục để mở các ô món ăn bên trong, chạm liên tiếp nhiều lần để gửi order xuống bếp mà không thoát khỏi danh mục.
- **Cột Phải (Thông tin, Numpad & Chức năng):**
  - Khung thông tin đen hiển thị: *Bàn & khu vực*, **Menu / Vé** (`🔒 Đã khóa: ...` hoặc `🔓 Chưa khóa`), *Mở bàn*, *Đăng nhập*, *Phụ trách*.
  - **Numpad ảo (`0–9`):** Bấm số lượng trước khi chạm vào món/vé để gọi nhiều phần cùng lúc; bấm `Xóa` để xóa số đang gõ.
  - **Ghi chú nhanh:** Nhập ghi chú hoặc bấm chip *Ít cay / Không hành / Mang ra trước / Không đá* trước khi chạm món.
  - **Các nút nghiệp vụ:**
    - **🎫 Đổi vé / Menu** *(Đặc quyền Admin & Quản lý ca)*: Mở modal chọn gói Buffet mới + số lượng vé, chuyển sang *MENU GỌI MÓN (Alacarte)*, hoặc chọn *Mở khóa menu bàn* để khách QR chọn lại. Vé Buffet cũ trên đơn tự động chuyển `cancelled`.
    - **+ Tìm & Thêm món:** Mở hộp thoại tìm món nâng cao kèm chọn số lượng & ghi chú.
    - **Gán / Mở bàn** hoặc **Cập nhật bàn**, **Cập nhật Bill**, **Xem KDS Bếp**.
  - **Hủy / Giảm số lượng món** *(Đặc quyền Admin & Quản lý ca)*: Chạm vào dòng món ở Cột Trái → nút `Xóa` trên Numpad đổi thành **`Xóa món`** → bấm **`Xóa món`** → chọn số lượng muốn hủy (`1`, `2`, `3` hoặc `Tất cả`) rồi xác nhận.
- **Thanh đáy:** Chứa nút **⇄ Chuyển bàn**, **⊞ Gộp bàn**, **Trả bàn trống** (khi chưa có món), **Sơ đồ bàn**, **✓ Thanh toán** (`index.php?page=payment`) và **✕ Thoát**.

#### 4. Thanh toán hóa đơn (`index.php?page=payment&table=<MÃ_BÀN>`) · *Admin & Quản lý ca*
1. **Kiểm tra hóa đơn:** Cột trái liệt kê chi tiết món, *Tạm tính*, *Phí phục vụ (5%)* và *Thuế GTGT (VAT)* (tự áp dụng `8%` đến hết `31/12/2026`, `10%` từ `01/01/2027`).
2. **Áp dụng Khuyến mãi / Voucher:** Nhập hoặc chọn voucher từ dropdown **Chọn voucher**, hoặc chọn **Giảm giá thủ công** (`Không giảm giá` / `Giảm theo %` / `Giảm theo số tiền`) rồi bấm **Áp dụng** — số tiền và mã VietQR cập nhật ngay lập tức mà không tải lại trang.
3. **Chọn Phương thức thanh toán:**
   - **Chuyển khoản QR:** Màn hình hiển thị mã VietQR động của VietinBank (`109881125028`) cùng nội dung `SEVQR HDxxxxxx Ban ...`. Nút xác nhận đóng bàn bị **khóa chủ động**; ngay khi tiền vào và Webhook SePay đối soát thành công, trang tự động chuyển sang màn hình **Thanh toán thành công** sau vài giây.
   - **Tiền mặt:** Nhập số tiền vào ô **Tiền khách đưa (đ)** để xem *Tiền thừa trả khách* (hoặc *Còn thiếu*), chọn nhân viên phụ trách/đánh giá (nếu có) và bấm **Xác nhận thanh toán tiền mặt** để hoàn tất, tự động giải phóng bàn & mở khóa menu bàn.
4. **Sau thanh toán:** Bấm **In hóa đơn** (có kèm mã QR mời khách tự quét đánh giá phục vụ `rate.php?t=...`) hoặc **Về sơ đồ bàn**.

#### 5. Màn hình Bếp KDS (`index.php?page=kitchen`) · *Admin & Quản lý ca*
- Dùng để giám sát tiến độ chế biến theo thời gian thực (tự động polling 3–5 giây).
- Bấm **Bếp Tối** để chuyển nền tối độ tương phản cao, **Toàn màn hình** cho TV/tablet bếp, **Chuông** để bật/tắt âm báo đơn mới, **Làm mới** để đồng bộ ngay.
- Lọc theo **Trạm bếp** (*Tất cả trạm*, *Bếp nóng*, *Bếp súp / Lẩu*, *Bếp lạnh / Salad*, *Quầy Bar / Nước*) và theo dõi thời gian chờ từng thẻ bàn (`pending` → bấm hoàn thành 1 bước chuyển `done`).

#### 6. Lịch sử bill (`index.php?page=bills`) · *Admin & Quản lý ca*
- **Tab `Phiếu món ăn`:** Tra cứu lại các phiếu món đã gửi bếp theo **Mã bàn** và **Ngày**; bấm **In lại** để in lại phiếu bếp cho từng món chưa hủy.
- **Tab `Hóa đơn đã thanh toán`:** Xem danh sách các hóa đơn đã thu tiền (giờ thanh toán, số hóa đơn, bàn, thu ngân, phương thức, tổng tiền); bấm **Xem / In lại** để mở lại trang chi tiết hóa đơn và in lại cho khách.

#### 7. Quản lý đặt bàn (`index.php?page=reservations`) · *Admin & Quản lý ca*
- Xem toàn bộ yêu cầu đặt bàn gửi từ `homepage/reservation.php` kèm mã `SDxxxxxx`, thời gian, số khách, bàn và ghi chú.
- **Thao tác duyệt lịch** *(Chỉ Admin & Quản lý ca — Staff không có các nút này)*:
  - **Xác nhận (`confirm`)**: Chuyển đơn `pending` → `confirmed`.
  - **Từ chối (`reject`)** hoặc **Hủy (`cancel`)**: Đóng lịch đặt không hợp lệ/khách hủy.
- **Cho vào bàn (`seat`):** Khi khách tới nhà hàng, bấm **Cho vào bàn** → hệ thống kiểm tra bàn chưa bị chiếm chỗ, chuyển trạng thái đặt bàn sang `seated` và tự động gán bàn trên Sơ đồ bàn.

#### 8. Quản lý Thực đơn & Gói Buffet (`index.php?page=dishes`) · *Admin & Quản lý ca*
Trang gồm **3 tab**:
1. **Tab `Món ăn`:**
   - Lọc theo *Danh mục*, *Trạng thái*, *Trạm bếp*, *Loại menu (`buffet`/`alacarte`)* và ô tìm kiếm.
   - Bấm **Thêm món** hoặc **Sửa** để cấu hình tên, danh mục, loại menu (`alacarte` hoặc `buffet` gắn với `buffet_package_id`), đơn giá, trạm chế biến (`hot`, `soup`, `cold`, `bar`), upload ảnh hoặc nhập URL ảnh.
   - Dùng nút bật/tắt nhanh trạng thái **Đang bán ↔ Tạm hết** (`out_of_stock` hiển thị mờ và không cho khách chọn trên QR) hoặc **Xóa** (hỗ trợ Soft Delete bảo toàn dữ liệu lịch sử).
2. **Tab `Danh mục`:** Thêm, sửa, sắp xếp `sort_order`, ẩn/hiện hoặc xóa danh mục món (`alacarte`, `buffet` hoặc `both`).
3. **Tab `Gói Buffet`:** Quản lý các gói Buffet (`buffet_packages`) gồm tên gói, **giá/người**, ảnh đại diện, mô tả và thứ tự hiển thị. Dữ liệu gói Buffet ở đây sẽ tự động đồng bộ sang màn chọn gói trên `qr-order.php` và mục **🎫 VÉ BUFFET** trên POS.

#### 9. Quản lý Bàn, Khu vực, Sơ đồ 2D & QR Code (`index.php?page=tables`) · *Admin & Quản lý ca*
- **Các nút đầu trang:**
  - Mở trang **Xem & In toàn bộ mã QR cố định theo bàn** (`api/qr-ordering/qr-codes.php` — mỗi bàn 1 mã QR riêng trỏ tới `qr-order.php?qr=<token>`).
  - Bấm **Thêm khu vực** hoặc **Thêm bàn** trực tiếp.
- **3 tab quản lý:**
  1. **Tab `Danh sách Bàn ăn`:** Tìm kiếm, lọc theo khu vực & trạng thái (`active`, `maintenance`, `hidden`); Thêm / Sửa (mã bàn, tên bàn, khu vực, sức chứa, hình dáng vuông/tròn/chữ nhật), bật **Bảo trì** / **Ẩn** / **Hoạt động**, Xóa bàn, hoặc bấm xem QR riêng của từng bàn.
  2. **Tab `Danh mục Khu vực`:** Thêm, sửa, sắp xếp thứ tự và xóa khu vực (hệ thống chặn xóa khu vực nếu vẫn còn bàn trực thuộc).
  3. **Tab `Thiết kế Sơ đồ Bàn (2D Layout)`:** Kéo thả vị trí từng bàn trên mặt bằng 2D và bấm lưu để đồng bộ ngay ra chế độ *Sơ đồ 2D Thực tế* ở trang Sơ đồ bàn (`staff`).

#### 10. Quản lý Kho hàng (`warehouse/index.php`) · *Admin & Quản lý ca*
Bấm **Quản lý kho** ở Sidebar KDS để vào phân hệ kho (tự động đăng nhập SSO theo tài khoản đang mở KDS):
1. **Tồn theo ngày (`inventory/daily_stock.php`):** Xem danh sách nguyên vật liệu kèm số lượng bán ra từ KDS trong ngày đang chọn (`kds_sold_qty`), nhập số tồn kho cuối ngày thực tế (`closing_qty`), ghi chú kiểm kê, chọn đồng bộ lại số tồn hiện tại nếu cần và bấm **Chốt tồn cuối ngày**.
2. **Tồn kho & Sản phẩm (`inventory/inventory.php`):** Theo dõi tổng mặt hàng còn hàng / hết hàng, lọc & sắp xếp theo `SKU`, tên, số lượng; thêm mới (`products/product_add.php`), sửa (`products/product_edit.php`) hoặc xóa (`products/product_delete.php`) sản phẩm kho.
3. **Nhập kho (`inventory/stock_in.php`):** Chọn sản phẩm, ngày nhập, số lượng (`> 0`) và lý do nhập để cộng tồn kho và lưu lịch sử giao dịch an toàn trong transaction.
4. **Import Excel (`inventory/inventory_import.php`):** Bấm tải file mẫu (`download_template.php`), điền 4 cột `[Mã, Tên SP, Ngày tháng năm nhập (dd/mm/yyyy), Số lượng]`, chọn chế độ nhập và upload file Excel để nhập kho hàng loạt.
5. **Lịch sử nhập kho (`inventory/stock_history.php`):** Tra cứu toàn bộ lịch sử biến động nhập/xuất kèm người thao tác và thời gian.
6. Bấm **Về SmartDine KDS** ở cuối Sidebar Kho để quay lại trang `admin`.

#### 11. Quản lý Mã khuyến mãi (`index.php?page=vouchers`) · *CHỈ Admin*
> 🔒 `shift_manager` không có quyền truy cập trang này.
- Bấm thêm mới hoặc sửa Voucher: nhập **Mã Voucher** (viết hoa, không dấu, ví dụ `WELCOME10`), tên chương trình, loại giảm (`percent` hoặc `amount`), giá trị giảm, **giá trị đơn tối thiểu**, **mức giảm tối đa** (với voucher `%`), **giới hạn lượt sử dụng**, `Ngày bắt đầu` → `Ngày kết thúc` và trạng thái `active` / `inactive`.
- Có thể bật/tắt hoặc xóa voucher không còn áp dụng; số lượt đã dùng (`used_count`) tự tăng mỗi khi hóa đơn thanh toán thành công có áp mã.

#### 12. Quản lý Tài khoản Nhân viên (`index.php?page=users`) · *CHỈ Admin*
> 🔒 `shift_manager` không có quyền truy cập trang này.
- Xem thống kê tổng nhân sự theo vai trò (`Admin`, `Quản lý ca`, `Phục vụ`, `Bếp KDS`), tìm kiếm theo tên/username/SĐT/email và lọc theo vai trò/trạng thái.
- **Các thao tác:**
  - **Thêm nhân viên:** Tạo username, họ tên, mật khẩu (tối thiểu 4 ký tự), chọn 1 trong 4 role (`admin`, `shift_manager`, `staff`, `kitchen`), SĐT, email, trạng thái.
  - **Chỉnh sửa / Đặt lại mật khẩu (`reset_password`):** Cập nhật thông tin, chuyển vai trò hoặc cấp lại mật khẩu mới khi nhân viên quên mật khẩu.
  - **Khóa / Mở khóa tài khoản & Xóa tài khoản:** Tài khoản bị khóa không thể đăng nhập; hệ thống tự bảo vệ **không cho tự khóa/tự hạ quyền Admin đang đăng nhập** và **không cho xóa Admin cuối cùng**.

#### 13. Hồ sơ Cá nhân (`index.php?page=profile`) · *Admin & Quản lý ca*
- Bấm vào tên tài khoản hoặc biểu tượng hồ sơ ở góc dưới Sidebar để mở trang cá nhân:
  - **Cập nhật thông tin liên hệ:** Sửa *Họ và tên*, *Số điện thoại*, *Email* và lưu lại (cập nhật tức thì lên phiên làm việc hiện tại).
  - **Đổi mật khẩu:** Nhập *Mật khẩu hiện tại*, *Mật khẩu mới* (tối thiểu 4 ký tự) và *Xác nhận mật khẩu mới* để đổi mật khẩu an toàn.

#### 14. Chấm công QR 30s trên POS & Quản lý Chấm công (`index.php?page=attendance`) · *Tất cả role / Quản lý ca & Admin*
- **Luồng chấm công cho Nhân viên trên điện thoại (kể cả Quản lý ca tự chấm công):**
  1. Nhân viên đăng nhập tài khoản cá nhân trên **điện thoại** → mở **Chấm công** → bấm **Chấm công vào ca** (hoặc **Chấm công ra ca**).
  2. Máy **POS** đang đăng nhập vai trò `shift_manager` hoặc `admin` sẽ tự động hiển thị thẻ **QR chấm công (hiệu lực `30` giây)** kèm **mã 6 chữ số** của nhân viên đó (hiện trực tiếp ở **Hàng đợi Chấm công QR** hoặc **Popup nổi** trên mọi màn hình POS).
  3. Nhân viên dùng điện thoại quét mã QR trên màn hình POS → bấm xác nhận trên [qr-attendance.php](qr-attendance.php) (không cần đăng nhập lại), hoặc nhập lại **6 chữ số hiển thị trên POS** vào điện thoại nếu không quét được camera.
  4. Ngay sau khi quét xong (hoặc hết 30s), thẻ QR biến mất khỏi POS và máy POS **tiếp tục sẵn sàng hiển thị QR cho nhân viên khác** mà không bao giờ bị khóa dù Quản lý ca đã vào ca.
- **Tab Quản lý chấm công** *(Chỉ `shift_manager` & `admin`)*:
  - Nhận hàng đợi yêu cầu QR từ điện thoại nhân viên (`Hàng đợi Chấm công QR trên POS`), theo dõi trạng thái theo thời gian thực (*Đang làm việc / Đã ra ca / Chưa vào ca*), lọc báo cáo giờ công theo ngày/vai trò/nhân viên (tách chính xác ca làm qua đêm), xem phương thức vào/ra ca (`Quét QR` / `Mã 6 số`), điều chỉnh giờ công kèm lý do bắt buộc + lịch sử kiểm toán (`attendance_adjustments`), và xuất file Excel `.xlsx` (`api/attendance-export.php`).
  - *Lưu ý phân quyền:* `shift_manager` chỉ điều chỉnh được giờ công của `staff` và `kitchen`; không ai được tự điều chỉnh giờ công của chính mình.

---

### 💡 Gợi ý quy trình vận hành chuẩn cho Quản lý ca & Admin mỗi ngày
1. **Đầu ca:** Kiểm tra tồn kho (`warehouse/inventory/daily_stock.php`) → kiểm tra **Quản lý đặt bàn** (`reservations`) xác nhận lịch khách → rà **Thực đơn** (`dishes`) tắt tạm hết cho món thiếu nguyên liệu.
2. **Trong ca:** Theo dõi **Sơ đồ bàn** (`staff`) xử lý khách vào bàn, hỗ trợ nhân viên **Đổi vé Buffet** / **Hủy món** trên POS 3 cột (`table-order`) khi có phát sinh, giám sát tốc độ bếp (`kitchen`) và đối soát thanh toán QR/Tiền mặt (`payment`, `bills`).
3. **Cuối ca:** Vào Kho **Chốt tồn cuối ngày** (`warehouse/inventory/daily_stock.php`) → quay lại `index.php?page=admin&mode=reconcile` xem **Đối chiếu thực xuất** & **Doanh thu trong ngày** → bấm **Xuất Excel (Bảng kẻ)** hoặc **In báo cáo** để bàn giao ca.

---

## 6. Cấu trúc Cơ sở dữ liệu (MySQL / MariaDB)

Database mặc định: `smartdine_kds`:

- **Vận hành nhà hàng & Gọi món:** `dining_tables`, `restaurant_areas`, `table_assignments`, `orders`, `order_items`, `table_menu_locks`, `categories`, `dishes`, `buffet_packages`.
- **Thanh toán, Hóa đơn & Khuyến mãi:** `invoices`, `invoice_items`, `payments`, `payment_intents`, `vouchers`, `service_ratings`.
- **QR Ordering & Đặt bàn:** `qr_table_codes`, `qr_staff_calls`, `qr_table_sessions`, `qr_carts`, `qr_cart_items`, `qr_orders`, `qr_order_items`, `qr_order_requests`, `qr_kitchen_links`, `qr_menu_items`, `qr_menu_details`, `qr_toppings`, `qr_menu_toppings`, `qr_order_item_toppings`, `public_reservations`, `reservations`.
- **Tài khoản, Chấm công QR & Bảo mật:** `users` (kèm `employee_code` `NVxxx`), `employee_code_counter`, `login_attempts`, `employee_attendance`, `attendance_adjustments`, `attendance_qr_challenges`, `attendance_qr_attempts`.
- **Kho (`warehouse/`):** `products`, `stock_transactions`, `stock_alerts`, `daily_stock_snapshots`.

---

## 7. Cấu trúc thư mục dự án

```text
KDS/
├── index.php                     # Bộ định tuyến trung tâm, CSRF token, Guard RBAC & layout
├── qr-order.php                  # Giao diện Khách quét QR chọn gói Buffet / Alacarte & gọi món
├── qr-attendance.php             # Trang xác nhận chấm công trên điện thoại khi quét QR 30s
├── rate.php                      # Trang đánh giá chất lượng phục vụ theo hóa đơn
├── smartdine_kds.sql             # Dump SQL cấu trúc & dữ liệu mẫu ban đầu
├── sql/                          # Các script migration bổ sung (06_login_attempts .. 09_attendance_qr)
├── Daily17.md / Daily18.md       # Báo cáo tiến độ nhóm (Daily Report)
├── .htaccess / .user.ini         # Bảo mật ẩn config/*.local.php, *.sql, tests/, .git/
├── homepage/                     # Trang chủ khách hàng, thực đơn công khai, đặt bàn & tra cứu
├── api/                          # REST/JSON endpoints (order-item, qr-order, table-menu, attendance, payment-webhook...)
│   └── qr-ordering/              # Endpoints & trang in QR toàn bộ bàn (qr-codes.php)
├── includes/                     # Nghiệp vụ lõi PHP (auth, attendance, attendance-qr, orders, table-menu, checkout, vietqr...)
├── pages/                        # Các trang giao diện dashboard & khách hàng qua index.php?page=...
├── config/                       # Cấu hình DB, VAT, AI Gemini, Cổng thanh toán & thông tin nhà hàng
│   ├── database.local.php.example
│   ├── ai.local.php.example
│   └── payment.local.php.example
├── assets/                       # CSS, JS (POS 2 màn, POS 3 cột, chấm công QR, KDS, thanh toán) & vendor/qrcode.js
├── warehouse/                    # Phân hệ Quản lý Kho SSO, SVG icons, PhpSpreadsheet & config.local.php.example
└── tests/                        # 23 script kiểm thử tự động các phân hệ
```

---

## 8. Hướng dẫn cài đặt Local (XAMPP)

1. Đặt thư mục mã nguồn tại `C:\xampp\htdocs\KDS\`.
2. Mở **XAMPP Control Panel**, khởi động **Apache** và **MySQL**.
3. Tạo/Import database:
   - Cách 1: Truy cập `http://localhost/KDS/` để `config/database.php` tự khởi tạo database `smartdine_kds` và bảng mặc định.
   - Cách 2: Import file [`smartdine_kds.sql`](smartdine_kds.sql) qua **phpMyAdmin** (`http://localhost/phpmyadmin/`), sau đó chạy thêm các migration trong thư mục `sql/` (`06_login_attempts.sql`, `07_employee_attendance.sql`, `08_employee_codes.sql`, `09_attendance_qr.sql`).
4. (Tùy chọn) Kích hoạt AI Chatbot và Webhook thanh toán ở local bằng cách sao chép:
   - `config/ai.local.php.example` → `config/ai.local.php` (điền Google Gemini API key).
   - `config/payment.local.php.example` → `config/payment.local.php` (điền `webhook_secret` từ SePay/Casso/PayOS).
5. Cài thư viện Excel cho Kho (nếu chưa có `warehouse/vendor/`): chạy `composer install` trong thư mục `warehouse/`.
6. Truy cập:
   - Trang chủ / Đặt bàn: `http://localhost/KDS/`
   - Đăng nhập nội bộ: `http://localhost/KDS/index.php?page=login`
   - QR gọi món tại bàn (ví dụ bàn `B01`): `http://localhost/KDS/qr-order.php?table=B01`
   - Quản lý Kho: `http://localhost/KDS/warehouse/`

---

## 9. Cấu hình Production & Triển khai Hosting

Không commit các file `*.local.php` (đã nằm trong `.gitignore`). Trên hosting thật cần tạo 4 file cấu hình cục bộ từ các file `.example`:

1. **`config/database.local.php`** & **`warehouse/config.local.php`**: Khai báo `host`, `name`, `user`, `pass` (trên DirectAdmin thường dùng `localhost`).
2. **`config/ai.local.php`**: Trả về chuỗi Gemini API Key thật.
3. **`config/payment.local.php`**:
   ```php
   <?php
   return [
       'provider'       => 'sepay',
       'webhook_secret' => 'API_KEY_TU_SEPAY',
   ];
   ```
4. **Cấu hình ngân hàng & Webhook SePay:**
   - Cập nhật thông tin tài khoản nhận tại `config/restaurant.php` (hiện cấu hình: VietinBank `BIN 970415`, STK `109881125028`).
   - Trên SePay, trỏ Webhook *Tiền vào* (JSON, xác thực API Key) về `https://<domain>/api/payment-webhook.php`.
   - Đối với VietinBank trên SePay, nội dung chuyển khoản tự động mang tiền tố `SEVQR ` (đã tích hợp sẵn trong `includes/vietqr.php`) để API Banking đẩy thông báo biến động số dư ngay lập tức.
5. Đổi toàn bộ mật khẩu tài khoản mặc định (`admin`, `staff`, `kitchen`, `shift_manager`) ngay sau khi đưa lên production.

---

## 10. Kiểm thử tự động (Test Suite)

Thư mục `tests/` gồm 23 script kiểm thử độc lập (chạy trực tiếp bằng PHP CLI; các bài test bảo vệ dữ liệu qua `tests/database-safety.php` yêu cầu trỏ env `DB_NAME=smartdine_kds_auth_test`):

| Tệp kiểm thử | Phạm vi kiểm tra |
| :--- | :--- |
| `tests/attendance_qr_test.php` | Phiên QR 30s theo lượt bấm chấm công, xác nhận điện thoại `qr-attendance.php`, mã 6 số dự phòng, rate-limit 5 lần & render UI |
| `tests/attendance_test.php` | Chấm công vào/ra ca cá nhân, chống vào/ra trùng, tính giây công & tài khoản bị khóa |
| `tests/attendance_business_test.php` | Tính giờ ca làm qua đêm, ca quên ra ca, audit điều chỉnh & tổng hợp Excel |
| `tests/attendance_security_test.php` | Phân quyền HTTP/CSRF chấm công, chặn chấm thủ công (`403`), chống giả mạo `user_id` & giới hạn điều chỉnh giữa các vai trò |
| `tests/login_throttle_test.php` | Chống brute-force đăng nhập (`login_attempts`) theo tài khoản & IP |
| `tests/table_menu_lock_test.php` | Khóa cứng menu bàn khi chọn QR, thêm Vé Buffet trên POS, chặn Staff đổi vé (`403`), cho phép Manager/Admin đổi vé & mở khóa sau `checkoutTable()` |
| `tests/payment_gateway_test.php` | Cấu hình VietinBank, chuỗi VietQR EMVCo (`SEVQR`), xác thực Webhook & idempotent, khóa đóng bàn QR thủ công, nhúng Chatbot QR |
| `tests/qr_staff_pos_test.php` | QR token cố định từng bàn, gửi đơn `qr-order.php` sang KDS Bếp, Gọi NV & UI Tablet POS |
| `tests/shift_manager_role_test.php` | Ma trận phân quyền `shift_manager` và bảo vệ trang bị cấm (`users`, `vouchers`) |
| `tests/checkout_payment_test.php` | Giao dịch `checkoutTable()` và tự động đóng `table_assignments` |
| `tests/order_permissions_test.php` | Phân quyền thêm/hủy món theo role, luồng bếp 1 bước & parse đánh giá |
| `tests/table_assign_transfer_test.php` | Gán bàn, cập nhật khách, chuyển bàn, gộp bàn & trả bàn trống |
| `tests/reservation_checkin_test.php` | Đặt bàn public & xác nhận khách vào bàn (`seated`) |
| `tests/qr_menu_config_test.php` | Đồng bộ gói Buffet & phân loại `buffet`/`alacarte` từ Admin sang QR |
| `tests/billing_test.php` | Công thức tính hóa đơn, giảm giá, phí phục vụ và VAT Việt Nam 8% → 10% |
| `tests/revenue_test.php` | Báo cáo doanh thu theo ngày/tháng/khoảng ngày |
| `tests/export_print_reconcile_test.php` | Báo cáo chốt ca, in bảng kê & xuất Excel `.xlsx` |
| `tests/vouchers_kitchen_test.php` | Quản lý Voucher và thống kê hiệu suất Bếp |
| `tests/tables_test.php` | CRUD khu vực, bàn ăn và trạng thái bàn |
| `tests/admin_audit_test.php` | Kiểm tra bảo mật & tổng quan quản trị Admin |
| `tests/ai_ordering_test.php` | Tích hợp API Chatbot AI và dữ liệu thực đơn thật |
| `tests/warehouse_fix_test.php` | Bảo mật CSRF/XSS, chống âm tồn kho và chốt tồn ngày trong `warehouse/` |
| `tests/render_check.php` | Kiểm tra render giao diện các trang chính không phát sinh lỗi PHP |
