<?php
/*
|--------------------------------------------------------------------------
| PUBLIC MENU - SMARTDINE
|--------------------------------------------------------------------------
| Trang thực đơn công khai dành cho khách hàng.
| Không yêu cầu đăng nhập.
| Không chọn bàn, không lấy B05.
| Không tạo đơn hàng, không sử dụng giỏ hàng KDS.
|--------------------------------------------------------------------------
*/

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/restaurant.php';

/*
|--------------------------------------------------------------------------
| LẤY DỮ LIỆU
|--------------------------------------------------------------------------
*/

$restaurant = getRestaurantInfo();

$menuCategories = getAllCategories(true);

$menuDishes = getAllDishes('', 'visible', '');

$buffetPackages = getAllBuffetPackages(true);

/*
|--------------------------------------------------------------------------
| XỬ LÝ ĐƯỜNG DẪN ẢNH
|--------------------------------------------------------------------------
*/

function getPublicMenuImageUrl($imagePath)
{
    $imagePath = trim((string)($imagePath ?? ''));

    if ($imagePath === '') {
        return '../assets/images/dish-placeholder.svg';
    }

    // Ảnh từ website bên ngoài
    if (preg_match('~^(https?:)?//~i', $imagePath)) {
        return $imagePath;
    }

    // Đường dẫn tuyệt đối
    if (strpos($imagePath, '/') === 0) {
        return $imagePath;
    }

    // Ảnh nằm trong thư mục gốc KDS
    return '../' . ltrim($imagePath, '/');
}

/*
|--------------------------------------------------------------------------
| CHUYỂN CHỮ THÀNH CHỮ THƯỜNG
|--------------------------------------------------------------------------
*/

function publicMenuLower($value)
{
    $value = (string)($value ?? '');

    if (function_exists('mb_strtolower')) {
        return mb_strtolower($value, 'UTF-8');
    }

    return strtolower($value);
}

$restaurantName = $restaurant['name'] ?? 'NTKRestaurant';
$restaurantAddress = $restaurant['address'] ?? '02 Võ Oanh, Thạnh Mỹ Tây, Hồ Chí Minh';
$restaurantPhone = $restaurant['phone'] ?? '0777815075';
$restaurantEmail = $restaurant['email'] ?? 'trangianguyen123@gmail.com';

?>

<!DOCTYPE html>
<html lang="vi">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>
        Thực đơn | <?= htmlspecialchars($restaurantName, ENT_QUOTES, 'UTF-8') ?>
    </title>

    <link rel="icon" type="image/png" href="<?= htmlspecialchars('../' . assetUrl('assets/images/ntk-favicon.png'), ENT_QUOTES, 'UTF-8') ?>">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Be+Vietnam+Pro:ital,wght@0,300;0,400;0,500;0,600;0,700;0,800;1,400&display=swap">
    <link rel="stylesheet" href="<?= htmlspecialchars('../' . assetUrl('assets/css/mobile-nav.css'), ENT_QUOTES, 'UTF-8') ?>">

    <!-- Không nạp CSS của KDS hoặc Homepage tại đây -->

    <style>
        /* =========================================
           RESET
        ========================================= */

        * {
            box-sizing: border-box;
        }

        html {
            scroll-behavior: smooth;
        }

        body.public-menu-page {
            margin: 0;
            min-height: 100vh;
            background: #fff7ef;
            color: #181c26;
            font-family: 'Be Vietnam Pro', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            -webkit-font-smoothing: antialiased;
        }

        .public-menu-page a {
            text-decoration: none;
        }

        /* =========================================
           HEADER
        ========================================= */

        .public-menu-header {
            position: sticky;
            top: 0;
            z-index: 1000;
            width: 100%;
            background: linear-gradient(180deg, rgba(19, 23, 38, .98) 0%, rgba(19, 23, 38, .92) 100%);
            border-bottom: 1px solid rgba(255, 255, 255, .12);
            box-shadow: 0 6px 24px rgba(19, 23, 38, .18);
            backdrop-filter: blur(12px);
        }

        .public-menu-header-inner {
            max-width: 1280px;
            min-height: 78px;
            margin: 0 auto;
            padding: 8px 24px;

            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
        }

        .public-brand {
            display: inline-flex;
            align-items: center;
            justify-content: flex-start;
            flex-shrink: 0;
        }

        .public-brand-logo-img {
            height: 52px;
            width: auto;
            max-width: 145px;
            display: block;
            object-fit: contain;
        }

        .public-menu-nav {
            display: flex;
            align-items: center;
            gap: 25px;
        }

        .public-menu-nav a {
            color: rgba(255, 255, 255, .92);
            font-size: 14px;
            font-weight: 600;
            transition: color .2s ease;
        }

        .public-menu-nav a:hover {
            color: #ff9838;
        }

        .public-reservation-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;

            padding: 12px 22px;
            border-radius: 999px;

            background: #f47b08;
            color: #fff !important;

            font-weight: 700;
            transition: background .2s ease;
        }

        .public-reservation-btn:hover {
            background: #e06d04;
        }

        /* =========================================
           HERO
        ========================================= */

        .public-menu-hero {
            max-width: 1280px;
            margin: 0 auto;
            padding: 75px 24px 40px;
            text-align: center;
        }

        .public-menu-hero .eyebrow {
            display: inline-block;
            margin-bottom: 14px;

            color: #f47b08;
            font-size: 13px;
            font-weight: 800;
            letter-spacing: 1.5px;
        }

        .public-menu-hero h1 {
            margin: 0;
            color: #181c26;
            font-size: clamp(34px, 5vw, 58px);
            line-height: 1.15;
        }

        .public-menu-hero p {
            max-width: 680px;
            margin: 18px auto 0;

            color: #667085;
            font-size: 15px;
            line-height: 1.8;
        }

        /* =========================================
           SEARCH
        ========================================= */

        .public-search-wrapper {
            max-width: 600px;
            margin: 30px auto 0;
        }

        .public-search {
            display: block;
            width: 100%;
            padding: 16px 22px;

            border: 1px solid #e4e7ed;
            border-radius: 999px;
            outline: none;

            background: #fff;
            color: #181c26;
            font-size: 15px;

            box-shadow: 0 10px 30px rgba(24, 28, 38, .06);
        }

        .public-search:focus {
            border-color: #f47b08;
            box-shadow: 0 0 0 4px rgba(244, 123, 8, .10);
        }

        /* =========================================
           CATEGORY
        ========================================= */

        .public-category-wrapper {
            max-width: 1280px;
            margin: 0 auto;
            padding: 0 24px 35px;
        }

        .public-buffet-strip {
            max-width: 1280px;
            margin: 0 auto 28px;
            padding: 0 24px;
        }

        .public-buffet-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 18px;
        }

        .public-buffet-card {
            display: flex;
            align-items: center;
            gap: 14px;
            padding: 12px;
            border-radius: 16px;
            border: 1px solid #fed7aa;
            background: #ffffff;
            box-shadow: 0 8px 22px rgba(24, 28, 38, .05);
        }

        .public-buffet-card img {
            width: 84px;
            height: 84px;
            border-radius: 12px;
            object-fit: cover;
            flex-shrink: 0;
            background: #f1f5f9;
        }

        .public-buffet-card img[src$="dish-placeholder.svg"] {
            object-fit: contain;
            padding: 8px;
        }

        .public-buffet-meta {
            min-width: 0;
            flex: 1;
        }

        .public-buffet-meta span {
            display: inline-block;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: 0.8px;
            text-transform: uppercase;
            color: #c2410c;
            background: #fff7ed;
            border: 1px solid #fed7aa;
            padding: 3px 8px;
            border-radius: 999px;
            margin-bottom: 5px;
        }

        .public-buffet-meta h3 {
            margin: 0 0 4px;
            font-size: 16px;
            font-weight: 800;
            color: #181c26;
        }

        .public-buffet-meta p {
            margin: 0 0 6px;
            font-size: 12.5px;
            color: #667085;
            line-height: 1.45;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }

        .public-buffet-price {
            font-size: 15px;
            font-weight: 900;
            color: #ea580c;
        }

        .public-category-list {
            display: flex;
            align-items: center;
            justify-content: center;
            flex-wrap: wrap;
            gap: 10px;
            padding: 8px 0;
        }

        .public-food-image img[src$="dish-placeholder.svg"] {
            object-fit: contain;
            padding: 18px;
        }

        .public-category {
            flex: 0 0 auto;

            padding: 11px 19px;
            border: 1px solid #e4e7ed;
            border-radius: 999px;

            background: #fff;
            color: #181c26;

            cursor: pointer;
            font-size: 14px;
            font-weight: 700;

            transition: all .2s ease;
        }

        .public-category:hover {
            border-color: #f47b08;
            color: #f47b08;
        }

        .public-category.active {
            border-color: #f47b08;
            background: #f47b08;
            color: #fff;
        }

        /* =========================================
           FOOD GRID
        ========================================= */

        .public-food-wrapper {
            max-width: 1280px;
            margin: 0 auto;
            padding: 0 24px 85px;
        }

        .public-food-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 24px;
        }

        .public-food-card {
            overflow: hidden;

            border: 1px solid #e9ebef;
            border-radius: 20px;

            background: #fff;
            box-shadow: 0 10px 30px rgba(24, 28, 38, .06);

            transition: transform .2s ease, box-shadow .2s ease;
        }

        .public-food-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 18px 45px rgba(24, 28, 38, .10);
        }

        .public-food-image {
            position: relative;
            height: 250px;
            overflow: hidden;
            background: #f3f4f6;
        }

        .public-food-image img {
            display: block;
            width: 100%;
            height: 100%;
            object-fit: cover;
            transition: transform .3s ease;
        }

        .public-food-card:hover .public-food-image img {
            transform: scale(1.04);
        }

        .public-food-tag {
            position: absolute;
            top: 15px;
            left: 15px;

            padding: 7px 12px;
            border-radius: 999px;

            background: #f47b08;
            color: #fff;

            font-size: 12px;
            font-weight: 800;
        }

        .public-food-info {
            padding: 21px;
        }

        .public-food-category {
            display: block;
            margin-bottom: 8px;

            color: #f47b08;
            font-size: 12px;
            font-weight: 800;
            letter-spacing: .5px;
            text-transform: uppercase;
        }

        .public-food-name {
            margin: 0;
            color: #181c26;
            font-size: 20px;
            line-height: 1.4;
        }

        .public-food-description {
            min-height: 48px;
            margin: 10px 0 18px;

            color: #667085;
            font-size: 14px;
            line-height: 1.65;
        }

        .public-food-bottom {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
        }

        .public-food-price {
            color: #f47b08;
            font-size: 18px;
            font-weight: 900;
        }

        .public-food-status {
            color: #667085;
            font-size: 12px;
            font-weight: 700;
        }

        /* =========================================
           EMPTY MESSAGE
        ========================================= */

        .public-empty {
            grid-column: 1 / -1;

            padding: 60px 20px;
            border-radius: 20px;

            background: #fff;
            color: #667085;
            text-align: center;
        }

        .public-no-result {
            display: none;
            grid-column: 1 / -1;

            padding: 45px 20px;
            border-radius: 20px;

            background: #fff;
            color: #667085;
            text-align: center;
        }

        /* =========================================
           FOOTER
        ========================================= */

        .public-menu-footer {
            padding: 38px 24px;
            background: #181c26;
            color: #fff;
            text-align: center;
        }

        .public-menu-footer p {
            margin: 7px 0;
            color: #cfd3dc;
            line-height: 1.6;
        }

        .public-menu-footer .footer-name {
            color: #fff;
            font-size: 19px;
            font-weight: 800;
        }

        /* =========================================
           RESPONSIVE
        ========================================= */

        @media (max-width: 980px) {
            .public-buffet-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
            .public-food-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .public-menu-nav {
                gap: 10px;
            }

            .public-menu-nav a:not(.public-reservation-btn) {
                display: none;
            }
        }

        @media (max-width: 640px) {
            .public-menu-header-inner {
                min-height: 68px;
                padding: 0 14px;
            }

            .public-brand-logo-img {
                height: 42px;
                max-width: 125px;
            }

            .public-menu-nav {
                gap: 8px;
            }

            .public-reservation-btn {
                padding: 10px 14px;
                font-size: 12.5px;
                min-height: 42px;
                display: inline-flex;
                align-items: center;
            }

            .public-menu-hero {
                padding: 40px 16px 24px;
            }

            .public-menu-hero h1 {
                font-size: clamp(28px, 8.5vw, 36px);
            }

            .public-buffet-strip,
            .public-category-wrapper,
            .public-food-wrapper {
                padding-right: 16px;
                padding-left: 16px;
            }

            .public-buffet-grid,
            .public-food-grid {
                grid-template-columns: 1fr;
                gap: 16px;
            }

            .public-category-list {
                justify-content: flex-start;
                gap: 8px;
            }

            .public-category {
                padding: 9px 14px;
                font-size: 13px;
            }

            .public-food-image {
                height: 220px;
            }
        }
    </style>
</head>

<body class="public-menu-page">

    <!-- HEADER -->

    <header class="public-menu-header">
        <div class="public-menu-header-inner">

            <a class="public-brand" href="index.php" aria-label="<?= htmlspecialchars($restaurantName, ENT_QUOTES, 'UTF-8') ?>">
                <img class="public-brand-logo-img" src="<?= htmlspecialchars('../' . assetUrl('assets/images/ntk-logo.png'), ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($restaurantName, ENT_QUOTES, 'UTF-8') ?>">
            </a>

            <nav class="public-menu-nav">
                <a href="index.php#gioi-thieu">Giới thiệu</a>
                <a href="index.php#mon-noi-bat">Món nổi bật</a>
                <a href="menu.php">Thực đơn</a>
                <a href="booking-history.php">Tra cứu đặt bàn</a>

                <a
                    class="public-reservation-btn"
                    href="reservation.php"
                >
                    Đặt bàn
                </a>
                <button type="button" class="mobile-nav-toggle" aria-controls="site-mobile-drawer" aria-expanded="false" aria-label="Mở menu điều hướng">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><line x1="3" y1="6" x2="21" y2="6"></line><line x1="3" y1="12" x2="21" y2="12"></line><line x1="3" y1="18" x2="21" y2="18"></line></svg>
                </button>
            </nav>

        </div>
    </header>
    <?php $mobileActivePage = 'menu'; include __DIR__ . '/partials/mobile-drawer.php'; ?>

    <!-- HERO -->

    <section class="public-menu-hero">

        <span class="eyebrow">THỰC ĐƠN <?= htmlspecialchars(mb_strtoupper($restaurantName, 'UTF-8'), ENT_QUOTES, 'UTF-8') ?></span>

        <h1>Khám phá món ngon</h1>

        <p>
            Thưởng thức những món ăn được lựa chọn
            và chế biến từ nguyên liệu tươi ngon mỗi ngày.
        </p>

        <div class="public-search-wrapper">
            <input
                type="search"
                id="publicMenuSearch"
                class="public-search"
                placeholder="Tìm món ăn, đồ uống..."
                autocomplete="off"
            >
        </div>

    </section>

    <?php if (!empty($buffetPackages)): ?>
    <section class="public-buffet-strip" aria-label="Gói vé Buffet">
        <div class="public-buffet-grid">
            <?php foreach ($buffetPackages as $pkg):
                $pkgImg = getPublicMenuImageUrl($pkg['image'] ?? '');
            ?>
            <div class="public-buffet-card">
                <img src="<?= htmlspecialchars($pkgImg, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($pkg['name'] ?? 'Gói Buffet', ENT_QUOTES, 'UTF-8') ?>" onerror="this.onerror=null;this.src='../assets/images/dish-placeholder.svg';">
                <div class="public-buffet-meta">
                    <span>Vé Buffet</span>
                    <h3><?= htmlspecialchars($pkg['name'] ?? '', ENT_QUOTES, 'UTF-8') ?></h3>
                    <?php if (!empty($pkg['description'])): ?>
                        <p><?= htmlspecialchars($pkg['description'], ENT_QUOTES, 'UTF-8') ?></p>
                    <?php endif; ?>
                    <div class="public-buffet-price"><?= formatPrice($pkg['price_per_person'] ?? 0) ?> / người</div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>

    <!-- CATEGORY -->

    <div class="public-category-wrapper">

        <nav class="public-category-list" id="category-bar">

            <button
                type="button"
                class="public-category active"
                data-category="all"
            >
                Tất cả món
            </button>

            <?php foreach ($menuCategories as $cat): ?>

                <button
                    type="button"
                    class="public-category"
                    data-category="<?= htmlspecialchars($cat['slug'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                >
                    <?= htmlspecialchars($cat['icon'] ?? '', ENT_QUOTES, 'UTF-8') ?>
                    <?= htmlspecialchars($cat['name'] ?? '', ENT_QUOTES, 'UTF-8') ?>
                </button>

            <?php endforeach; ?>

        </nav>

    </div>

    <!-- FOOD -->

    <main class="public-food-wrapper">

        <div class="public-food-grid" id="publicFoodGrid">

            <?php if (empty($menuDishes)): ?>

                <div class="public-empty">
                    <h3>Hiện chưa có món ăn nào</h3>
                    <p>Vui lòng quay lại sau!</p>
                </div>

            <?php else: ?>

                <?php foreach ($menuDishes as $dish): ?>

                    <?php
                        $dishName = $dish['name'] ?? 'Món ăn';

                        $dishImage = getPublicMenuImageUrl(
                            $dish['image'] ?? ''
                        );

                        $dishCategory = $dish['category_slug'] ?? '';

                        $dishCategoryName = $dish['category_name'] ?? '';

                        $dishDescription = $dish['description'] ?? '';

                        if ($dishDescription === '') {
                            $dishDescription =
                                'Món ngon được chế biến từ nguyên liệu tươi sạch mỗi ngày.';
                        }

                        $isOutOfStock =
                            (($dish['status'] ?? '') === 'out_of_stock');
                    ?>

                    <article
                        class="public-food-card"
                        data-food
                        data-category="<?= htmlspecialchars($dishCategory, ENT_QUOTES, 'UTF-8') ?>"
                        data-name="<?= htmlspecialchars(publicMenuLower($dishName), ENT_QUOTES, 'UTF-8') ?>"
                    >

                        <div class="public-food-image">

                            <img
                                src="<?= htmlspecialchars($dishImage, ENT_QUOTES, 'UTF-8') ?>"
                                alt="<?= htmlspecialchars($dishName, ENT_QUOTES, 'UTF-8') ?>"
                                loading="lazy"
                                onerror="this.onerror=null;this.src='../assets/images/dish-placeholder.svg';"
                            >

                            <?php if (!empty($dish['tag'])): ?>
                                <span class="public-food-tag">
                                    <?= htmlspecialchars($dish['tag'], ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            <?php endif; ?>

                        </div>

                        <div class="public-food-info">

                            <span class="public-food-category">
                                <?= htmlspecialchars($dishCategoryName, ENT_QUOTES, 'UTF-8') ?>
                            </span>

                            <h2 class="public-food-name">
                                <?= htmlspecialchars($dishName, ENT_QUOTES, 'UTF-8') ?>
                            </h2>

                            <p class="public-food-description">
                                <?= htmlspecialchars($dishDescription, ENT_QUOTES, 'UTF-8') ?>
                            </p>

                            <div class="public-food-bottom">

                                <span class="public-food-price">
                                    <?php $isFreeBuffet = (($dish['menu_type'] ?? '') === 'buffet' && (float) ($dish['price'] ?? 0) == 0); ?>
                                    <?= $isFreeBuffet ? 'Theo gói Buffet' : formatPrice($dish['price'] ?? 0) ?>
                                </span>

                                <?php if ($isOutOfStock): ?>
                                    <span class="public-food-status">
                                        Tạm hết
                                    </span>
                                <?php else: ?>
                                    <span class="public-food-status">
                                        Đang phục vụ
                                    </span>
                                <?php endif; ?>

                            </div>

                        </div>

                    </article>

                <?php endforeach; ?>

                <div class="public-no-result" id="publicNoResult">
                    <h3>Không tìm thấy món ăn phù hợp</h3>
                    <p>Hãy thử từ khóa hoặc danh mục khác.</p>
                </div>

            <?php endif; ?>

        </div>

    </main>

    <!-- FOOTER -->

    <footer class="public-menu-footer">

        <p class="footer-name">
            <?= htmlspecialchars($restaurantName, ENT_QUOTES, 'UTF-8') ?>
        </p>

        <?php if ($restaurantAddress !== ''): ?>
            <p>Địa chỉ: <?= htmlspecialchars($restaurantAddress, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>

        <?php if ($restaurantPhone !== ''): ?>
            <p>Điện thoại: <?= htmlspecialchars($restaurantPhone, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>

        <?php if ($restaurantEmail !== ''): ?>
            <p>Email: <?= htmlspecialchars($restaurantEmail, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>

        <p>Giờ mở cửa: <?= htmlspecialchars($restaurant['opening_hours'] ?? '10:00 – 22:00', ENT_QUOTES, 'UTF-8') ?></p>

    </footer>

    <!-- SEARCH AND CATEGORY FILTER -->

    <script>
    document.addEventListener('DOMContentLoaded', function () {

        const searchInput = document.getElementById('publicMenuSearch');

        const cards = Array.from(
            document.querySelectorAll('.public-food-card')
        );

        const categoryButtons = Array.from(
            document.querySelectorAll('.public-category')
        );

        const noResult = document.getElementById('publicNoResult');

        let currentCategory = 'all';

        function filterMenu() {

            const keyword = searchInput
                ? searchInput.value.trim().toLocaleLowerCase('vi')
                : '';

            let visibleCount = 0;

            cards.forEach(function (card) {

                const category = card.dataset.category || '';

                const name = (card.dataset.name || '')
                    .toLocaleLowerCase('vi');

                const matchCategory =
                    currentCategory === 'all' ||
                    category === currentCategory;

                const matchSearch =
                    keyword === '' ||
                    name.includes(keyword);

                const isVisible = matchCategory && matchSearch;

                card.style.display = isVisible ? '' : 'none';

                if (isVisible) {
                    visibleCount++;
                }

            });

            if (noResult) {
                noResult.style.display =
                    visibleCount === 0 ? 'block' : 'none';
            }
        }

        // Tìm kiếm món ăn

        if (searchInput) {
            searchInput.addEventListener('input', filterMenu);
        }

        // Lọc theo danh mục

        categoryButtons.forEach(function (button) {

            button.addEventListener('click', function () {

                categoryButtons.forEach(function (item) {
                    item.classList.remove('active');
                });

                this.classList.add('active');

                currentCategory =
                    this.dataset.category || 'all';

                filterMenu();

            });

        });

    });
    </script>

</body>
</html>