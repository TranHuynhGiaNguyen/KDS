# DAILY REPORT
**Báo cáo tiến độ công việc nhóm**

- **Tên nhóm:** Nhóm 3
- **Người thực hiện báo cáo:** Trần Huỳnh Gia Nguyễn
- **Ngày báo cáo:** 18 (30/11/2026)

---

## 1. Công việc đã hoàn thành hôm nay

1. **Rà soát toàn bộ mã nguồn, kiến trúc phân hệ & CSDL phục vụ tài liệu hóa dự án:**
   - Kiểm tra và đối chiếu đầy đủ các thành phần hiện có trong dự án gồm: `index.php`, `qr-order.php`, `rate.php`, phân hệ `homepage/`, hệ thống API (`api/`), nghiệp vụ lõi (`includes/`), các trang dashboard (`pages/`), cấu hình (`config/`), phân hệ Kho (`warehouse/`), toàn bộ 36 bảng trong CSDL `smartdine_kds` và 18 script kiểm thử trong `tests/`.

2. **Hoàn thiện tài liệu Markdown tổng thể toàn dự án (`README.md`):**
   - Tổng hợp kiến trúc hệ thống, stack công nghệ (`PHP 8+`, `MySQL/MariaDB`, `PhpSpreadsheet`, `qrcode.js`, `Google Gemini API`, `SePay/Casso/PayOS Webhook`), ma trận phân quyền RBAC cho 4 vai trò (`admin`, `shift_manager`, `staff`, `kitchen`) và danh sách tài khoản mẫu.
   - Bổ sung cấu trúc 36 bảng CSDL, sơ đồ cây thư mục dự án, danh mục 18 bài kiểm thử tự động cùng hướng dẫn cài đặt Local (XAMPP) và triển khai Production/Hosting (`.htaccess`, `.user.ini`, các tệp `*.local.php` và tiền tố `SEVQR` cho VietinBank SePay).
   - Bổ sung mục **Luồng nghiệp vụ toàn hệ thống (`Workflows`)** với sơ đồ Mermaid `flowchart` và mô tả 5 luồng nghiệp vụ khép kín: Đặt bàn → Check-in; QR Gọi món, Khóa cứng menu bàn (`table_menu_locks`) & Chatbot AI → Bếp KDS; Vận hành POS phân vai, Vé Buffet & Đổi vé; Thanh toán Tiền mặt / VietQR Webhook tự động & Đánh giá QR (`rate.php`); Quản lý Kho (`warehouse/`) & Đối chiếu kết ca.

3. **Biên soạn hướng dẫn sử dụng chi tiết cho toàn bộ trang ở role Quản lý ca (`shift_manager`) và Quản trị viên (`admin`) trong `README.md`:**
   - Lập bảng phân quyền chi tiết giữa `shift_manager` và `admin` (tách biệt 2 trang đặc quyền của Admin là `users` và `vouchers`).
   - Hướng dẫn từng bước thao tác thực tế cho toàn bộ 13 màn hình/phân hệ: Tổng quan & Báo cáo (`admin` với 5 chế độ `day`, `month`, `range`, `kitchen`, `reconcile` và xuất Excel `.xlsx`), Sơ đồ bàn (`staff` chế độ Ô lưới & Sơ đồ 2D), Chi tiết bàn POS 3 cột (`table-order` với Numpad ảo, Vé Buffet, Hủy món & Đổi vé/Mở khóa menu), Thanh toán (`payment`), Bếp KDS (`kitchen`), Lịch sử bill (`bills`), Quản lý đặt bàn (`reservations`), Thực đơn & Gói Buffet (`dishes`), Bàn/Khu vực/Layout 2D & in QR (`tables`), Phân hệ Kho (`warehouse/` gồm Tồn theo ngày, Sản phẩm, Nhập kho, Import Excel, Lịch sử), Mã khuyến mãi (`vouchers`), Quản lý nhân viên (`users`), Hồ sơ cá nhân (`profile`), kèm quy trình vận hành chuẩn đầu/trong/cuối ca.

4. **Tổng hợp và hoàn thiện báo cáo tiến độ nhóm (`Daily17.md`, `Daily18.md`):**
   - Chuẩn hóa tài liệu theo đúng mẫu báo cáo của nhóm để sẵn sàng nộp báo cáo và thuyết minh đồ án.

---

## 2. Tình hình chuyên cần
- Tham gia đầy đủ các hoạt động và công việc được giao trong ngày.
- **Thành viên vắng mặt hoặc đi trễ:** Không.
- **Lý do:** Không.
- **Hình thức làm việc:** Online.

---

## 3. Kế hoạch ngày tiếp theo
- Commit và đồng bộ `README.md`, `Daily17.md`, `Daily18.md` lên GitHub (`feature/admin`), đồng thời thực hiện đồng bộ bản cập nhật mới nhất lên hosting `ntkrestaurant.com`.
- Rà soát và chạy lại toàn bộ các luồng kiểm thử trên cả môi trường local và production để nghiệm thu trước khi gộp nhánh về `main`.

---

## 4. Khó khăn, vướng mắc và ghi chú
- Các vấn đề cần Leader hoặc PM hỗ trợ: Không.
