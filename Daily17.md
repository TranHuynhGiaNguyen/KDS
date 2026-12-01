# DAILY REPORT
**Báo cáo tiến độ công việc nhóm**

- **Tên nhóm:** Nhóm 3
- **Người thực hiện báo cáo:** Trần Huỳnh Gia Nguyễn
- **Ngày báo cáo:** 17 (28/11/2026)

---

## 1. Công việc đã hoàn thành hôm nay

1. **Tích hợp & vá bảo mật phân hệ Kho (`warehouse/`), chuẩn hóa VAT Việt Nam và Báo cáo kết ca (`8cce988`):**
   - Hợp nhất hệ thống quản lý kho `warehouse/` vào chung cơ sở dữ liệu `smartdine_kds` (các bảng `products`, `stock_transactions`, `stock_alerts`, `daily_stock_snapshots`), chuẩn hóa đường dẫn `/KDS/warehouse/`, hỗ trợ SSO từ phiên đăng nhập KDS (`warehouse/includes/auth.php`) cho `admin` và `shift_manager`, và xử lý các lỗ hổng bảo mật đã rà soát (`tests/warehouse_fix_test.php`).
   - Chuẩn hóa cấu hình thuế GTGT (`config/billing.php`): tự động áp dụng VAT `8%` đến hết `31/12/2026` và chuyển sang `10%` từ `01/01/2027`, phí phục vụ `5%`, đồng thời bổ sung báo cáo đối chiếu chốt ca (`includes/shift-reconciliation.php`), xuất Excel bảng kẻ `.xlsx` qua PhpSpreadsheet (`includes/excel-report.php`) và in bảng kê hóa đơn (`includes/print-bill-report.php`).

2. **Hợp nhất QR Ordering, phân tách giao diện POS theo vai trò & tích hợp Chatbot AI Gemini (`ff362dc`, `8ecb114`, `b40c10b`):**
   - Merge nhánh `feature/qr-ordering` (`274a03a`) vào `feature/admin` và cập nhật đầy đủ các bảng `qr_*` vào `smartdine_kds.sql`.
   - Phân tách giao diện chi tiết bàn (`pages/table-order.php`): giao diện Tablet POS 2 màn hình *Gọi món / Kiểm đồ* (`includes/table-order-staff-pos.php`, `assets/js/order-items.js`) cho `staff`; giao diện POS 3 cột cảm ứng (`includes/table-order-classic-pos.php`, `assets/js/order-items-classic.js`) cho `admin` và `shift_manager`.
   - Tích hợp Trợ lý Chatbot AI Google Gemini (`includes/customer-ai-widget.php`, `api/ai-chat.php`) vào `qr-order.php`, cho phép khách tra cứu thực đơn thật và thêm món trực tiếp vào giỏ QR.

3. **Thanh toán VietQR tự động qua Webhook SePay, đổi tài khoản VietinBank & xử lý tiền tố `SEVQR` (`b40c10b`, `2a65ebe`, `97bff1a`):**
   - Triển khai luồng đối soát chuyển khoản tự động (`includes/payment-gateway.php`, `api/payment-webhook.php`, `api/payment-status.php`, bảng `payment_intents`): khóa thao tác đóng bàn thủ công khi thu ngân chọn **Chuyển khoản QR**, chỉ tự động xuất hóa đơn & giải phóng bàn khi Webhook xác nhận đủ tiền (`Tiền mặt` vẫn xác nhận thủ công bình thường).
   - Triển khai mã nguồn, CSDL (`ntk40290_smartdine`) và cấu hình bảo mật (`.htaccess`, `.user.ini`, `*.local.php`) lên hosting `ntkrestaurant.com` kết hợp Cloudflare DNS + SSL `Full (strict)`.
   - Chuyển đổi tài khoản nhận thanh toán VietQR sang **VietinBank (`BIN 970415` · STK `109881125028` · `TRAN HUYNH GIA NGUYEN`)**.
   - Phát hiện nguyên nhân giao dịch VietinBank chưa đẩy sang Webhook SePay do thiếu từ khóa bắt buộc `SEVQR` ở đầu nội dung chuyển khoản; cập nhật `formatTransferContent()` trong `includes/vietqr.php` để tự động thêm tiền tố `SEVQR ` cho VietinBank + SePay.

4. **Khóa cứng thực đơn bàn, bổ sung Vé Buffet lên POS & phân quyền Đổi vé (`e8f9638`):**
   - Tạo `includes/table-menu.php` và bảng `table_menu_locks`: khi khách chọn gói Buffet hoặc Menu Gọi món lẻ trên `qr-order.php`, hệ thống **khóa cứng menu bàn** trên DB cho đến khi thanh toán xong (`checkoutTable()`) mới mở khóa cho lượt khách tiếp theo; chặn gọi món Buffet `0đ` khi bàn đang khóa `alacarte`.
   - Hiển thị mục **Vé Buffet** ngay trên màn hình POS của `staff`, `shift_manager` và `admin` (`add_buffet_ticket` trong `api/order-item.php`), ghi vào `order_items` với trạng thái `done` để tính bill trực tiếp mà không đẩy sang màn hình Bếp KDS.
   - Bổ sung `api/table-menu.php` và hộp thoại **Đổi vé / Menu**, giới hạn **chỉ `shift_manager` hoặc `admin`** được quyền đổi vé hoặc mở khóa menu bàn (`staff` bị chặn HTTP `403`).
   - Chạy kiểm thử đạt 100% các bộ test liên quan (`table_menu_lock_test.php`, `qr_staff_pos_test.php`, `shift_manager_role_test.php`, `payment_gateway_test.php`, `checkout_payment_test.php`, `table_assign_transfer_test.php`) và push lên nhánh `origin/feature/admin`.

---

## 2. Tình hình chuyên cần
- Tham gia đầy đủ các hoạt động và công việc được giao trong ngày.
- **Thành viên vắng mặt hoặc đi trễ:** Không.
- **Lý do:** Không.
- **Hình thức làm việc:** Online.

---

## 3. Kế hoạch ngày tiếp theo
- Đồng bộ các file cập nhật mới nhất (tiền tố `SEVQR` và tính năng Khóa menu bàn / Vé Buffet / Đổi vé ở commit `e8f9638`) lên hosting `ntkrestaurant.com` và kiểm tra luồng chuyển khoản thật qua Webhook SePay.
- Gộp nhánh `feature/admin` về `main` sau khi nghiệm thu toàn bộ luồng vận hành trên cả local và hosting.
- Hoàn thiện tài liệu thuyết minh / hướng dẫn sử dụng tổng thể dự án chuẩn bị cho buổi báo cáo đồ án.

---

## 4. Khó khăn, vướng mắc và ghi chú
- Trong quá trình test Webhook với SePay, VietinBank yêu cầu nội dung chuyển khoản bắt buộc phải bắt đầu bằng `SEVQR` thì API Banking mới đẩy biến động số dư sang SePay; đã khắc phục triệt để trong `includes/vietqr.php` (`97bff1a`).
- Các vấn đề cần Leader hoặc PM hỗ trợ: Không.
