-- NTKRestaurant: Bổ sung 2 gói vé Buffet & 11 món ăn trọng tâm kèm ảnh thực tế (giữ nguyên 4 danh mục & dữ liệu món cũ)
-- Idempotent seed: có thể chạy lại an toàn mà không tạo bản ghi trùng tên.

INSERT INTO `buffet_packages` (`name`, `price_per_person`, `image`, `description`, `sort_order`, `status`)
SELECT 'Buffet Tiêu Chuẩn', 299000, 'uploads/dishes/menu_buffet_tieuchuan.jpg',
       'Thỏa sức thưởng thức các món thịt heo nướng BBQ, lẩu kim chi và món nóng truyền thống.', 0, 'active'
WHERE NOT EXISTS (SELECT 1 FROM `buffet_packages` WHERE `name` = 'Buffet Tiêu Chuẩn');

INSERT INTO `buffet_packages` (`name`, `price_per_person`, `image`, `description`, `sort_order`, `status`)
SELECT 'Buffet Thượng Hạng', 799000, 'uploads/dishes/menu_buffet_thuonghang.jpg',
       'Trải nghiệm bò Wagyu thượng hạng, sườn non bò Mỹ và toàn bộ thực đơn Buffet không giới hạn.', 3, 'active'
WHERE NOT EXISTS (SELECT 1 FROM `buffet_packages` WHERE `name` = 'Buffet Thượng Hạng');

INSERT INTO `categories` (`name`, `slug`, `icon`, `description`, `sort_order`, `status`)
SELECT 'Nước uống', 'nuoc-uong', '✦', '', 4, 'active'
WHERE NOT EXISTS (SELECT 1 FROM `categories` WHERE `slug` = 'nuoc-uong' OR `name` = 'Nước uống');

SET @cat_thit = (SELECT `id` FROM `categories` WHERE `slug` = 'bep-thit' OR `name` = 'Thịt' ORDER BY `id` ASC LIMIT 1);
SET @cat_nong = (SELECT `id` FROM `categories` WHERE `slug` = 'bep-nong' OR `name` = 'Món nóng' ORDER BY `id` ASC LIMIT 1);
SET @cat_nuoc = (SELECT `id` FROM `categories` WHERE `slug` = 'nuoc-uong' OR `name` = 'Nước uống' ORDER BY `id` ASC LIMIT 1);

SET @pkg_binhdan = (SELECT `id` FROM `buffet_packages` WHERE `name` = 'Buffe bình dân' ORDER BY `id` ASC LIMIT 1);
SET @pkg_vip     = (SELECT `id` FROM `buffet_packages` WHERE `name` = 'Buffet Thượng Hạng' ORDER BY `id` ASC LIMIT 1);

-- 1. Nhóm Thịt (5 món)
INSERT INTO `dishes` (`category_id`, `menu_type`, `buffet_package_id`, `product_id`, `name`, `price`, `image`, `description`, `tag`, `station`, `status`, `rating`)
SELECT @cat_thit, 'buffet', NULL, NULL, 'Ba chỉ heo sốt cay Hàn Quốc', 0, 'uploads/dishes/menu_ba_chi_heo_cay.jpg',
       'Ba chỉ heo thái lát vừa tẩm sốt Gochujang cay nhẹ, nướng thơm béo trên bếp than.', 'Best Seller', 'hot', 'active', 4.9
WHERE @cat_thit IS NOT NULL AND NOT EXISTS (SELECT 1 FROM `dishes` WHERE `name` = 'Ba chỉ heo sốt cay Hàn Quốc');

INSERT INTO `dishes` (`category_id`, `menu_type`, `buffet_package_id`, `product_id`, `name`, `price`, `image`, `description`, `tag`, `station`, `status`, `rating`)
SELECT @cat_thit, 'buffet', NULL, NULL, 'Nạc vai heo nướng thảo mộc', 0, 'uploads/dishes/menu_nac_vai_heo.jpg',
       'Thịt nạc vai heo mềm ngọt xen mỡ tẩm tỏi, sả và gia vị nướng đậm đà.', 'Phổ biến', 'hot', 'active', 4.8
WHERE @cat_thit IS NOT NULL AND NOT EXISTS (SELECT 1 FROM `dishes` WHERE `name` = 'Nạc vai heo nướng thảo mộc');

INSERT INTO `dishes` (`category_id`, `menu_type`, `buffet_package_id`, `product_id`, `name`, `price`, `image`, `description`, `tag`, `station`, `status`, `rating`)
SELECT @cat_thit, 'buffet', @pkg_binhdan, NULL, 'Sườn non bò Mỹ sốt BBQ', 0, 'uploads/dishes/menu_suon_non_bo.jpg',
       'Sườn non bò Mỹ ướp sốt BBQ mật ong kiểu Hàn mềm mọng thơm nức.', 'Đặc biệt', 'hot', 'active', 5.0
WHERE @cat_thit IS NOT NULL AND NOT EXISTS (SELECT 1 FROM `dishes` WHERE `name` = 'Sườn non bò Mỹ sốt BBQ');

INSERT INTO `dishes` (`category_id`, `menu_type`, `buffet_package_id`, `product_id`, `name`, `price`, `image`, `description`, `tag`, `station`, `status`, `rating`)
SELECT @cat_thit, 'buffet', @pkg_vip, NULL, 'Thăn ngoại bò Wagyu nướng', 0, 'uploads/dishes/menu_wagyu_nuong.jpg',
       'Thăn ngoại bò vân mỡ cẩm thạch mềm tan trong miệng dành riêng cho thực đơn Thượng Hạng.', 'Thượng Hạng', 'hot', 'active', 5.0
WHERE @cat_thit IS NOT NULL AND NOT EXISTS (SELECT 1 FROM `dishes` WHERE `name` = 'Thăn ngoại bò Wagyu nướng');

INSERT INTO `dishes` (`category_id`, `menu_type`, `buffet_package_id`, `product_id`, `name`, `price`, `image`, `description`, `tag`, `station`, `status`, `rating`)
SELECT @cat_thit, 'alacarte', NULL, NULL, 'Bò lúc lắc tiêu đen', 189000, 'uploads/dishes/menu_bo_luc_lac.jpg',
       'Thăn bò cắt khối xào lửa lớn cùng tiêu đen thơm nồng, hành tây và rau xà lách tươi.', 'Gọi lẻ', 'hot', 'active', 4.9
WHERE @cat_thit IS NOT NULL AND NOT EXISTS (SELECT 1 FROM `dishes` WHERE `name` = 'Bò lúc lắc tiêu đen');

-- 2. Nhóm Món nóng (4 món)
INSERT INTO `dishes` (`category_id`, `menu_type`, `buffet_package_id`, `product_id`, `name`, `price`, `image`, `description`, `tag`, `station`, `status`, `rating`)
SELECT @cat_nong, 'buffet', NULL, NULL, 'Lẩu Kim Chi hải sản cay nồng', 0, 'uploads/dishes/menu_lau_kimchi.jpg',
       'Nước dùng kim chi hầm xương chua cay đậm vị ăn kèm đậu hũ non, nấm và hải sản.', 'Nổi bật', 'soup', 'active', 4.9
WHERE @cat_nong IS NOT NULL AND NOT EXISTS (SELECT 1 FROM `dishes` WHERE `name` = 'Lẩu Kim Chi hải sản cay nồng');

INSERT INTO `dishes` (`category_id`, `menu_type`, `buffet_package_id`, `product_id`, `name`, `price`, `image`, `description`, `tag`, `station`, `status`, `rating`)
SELECT @cat_nong, 'buffet', NULL, NULL, 'Cơm trộn Bibimbap thố đá', 0, 'uploads/dishes/menu_bibimbap.jpg',
       'Cơm trộn thố đá nóng giòn rụm kèm thịt bò băm, trứng ốp, rau củ và tương ớt Hàn.', NULL, 'hot', 'active', 4.8
WHERE @cat_nong IS NOT NULL AND NOT EXISTS (SELECT 1 FROM `dishes` WHERE `name` = 'Cơm trộn Bibimbap thố đá');

INSERT INTO `dishes` (`category_id`, `menu_type`, `buffet_package_id`, `product_id`, `name`, `price`, `image`, `description`, `tag`, `station`, `status`, `rating`)
SELECT @cat_nong, 'buffet', NULL, NULL, 'Tokbokki phô mai cay', 0, 'uploads/dishes/menu_tokbokki_phomai.jpg',
       'Bánh gạo Hàn Quốc dẻo dai hòa quyện sốt cay ngọt và lớp phô mai Mozzarella kéo sợi.', 'Yêu thích', 'hot', 'active', 4.8
WHERE @cat_nong IS NOT NULL AND NOT EXISTS (SELECT 1 FROM `dishes` WHERE `name` = 'Tokbokki phô mai cay');

INSERT INTO `dishes` (`category_id`, `menu_type`, `buffet_package_id`, `product_id`, `name`, `price`, `image`, `description`, `tag`, `station`, `status`, `rating`)
SELECT @cat_nong, 'alacarte', NULL, NULL, 'Mì Ý sốt bò bằm', 119000, 'uploads/dishes/menu_mi_y_bo_bam.jpg',
       'Sợi mì spaghetti dai ngon phủ sốt thịt bò bằm cà chua hầm chậm và phô mai bào.', 'Gọi lẻ', 'hot', 'active', 4.9
WHERE @cat_nong IS NOT NULL AND NOT EXISTS (SELECT 1 FROM `dishes` WHERE `name` = 'Mì Ý sốt bò bằm');

-- 3. Nhóm Nước uống (2 món)
INSERT INTO `dishes` (`category_id`, `menu_type`, `buffet_package_id`, `product_id`, `name`, `price`, `image`, `description`, `tag`, `station`, `status`, `rating`)
SELECT @cat_nuoc, 'alacarte', NULL, NULL, 'Trà đào cam sả', 45000, 'uploads/dishes/menu_tra_dao.jpg',
       'Trà đen ủ lạnh thanh mát hòa cùng đào ngâm giòn ngọt và hương cam sả dịu nhẹ.', 'Thanh mát', 'bar', 'active', 4.9
WHERE @cat_nuoc IS NOT NULL AND NOT EXISTS (SELECT 1 FROM `dishes` WHERE `name` = 'Trà đào cam sả');

INSERT INTO `dishes` (`category_id`, `menu_type`, `buffet_package_id`, `product_id`, `name`, `price`, `image`, `description`, `tag`, `station`, `status`, `rating`)
SELECT @cat_nuoc, 'alacarte', NULL, NULL, 'Sinh tố xoài nhiệt đới', 55000, 'uploads/dishes/menu_sinh_to_xoai.jpg',
       'Xoài cát chín vàng xay mịn béo ngậy, giải nhiệt hoàn hảo cho bữa tiệc nướng.', NULL, 'bar', 'active', 4.8
WHERE @cat_nuoc IS NOT NULL AND NOT EXISTS (SELECT 1 FROM `dishes` WHERE `name` = 'Sinh tố xoài nhiệt đới');
