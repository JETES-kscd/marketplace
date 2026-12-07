<?php
session_start();
require 'koneksi.php';

$radius_init = isset($_GET['radius']) ? (float)$_GET['radius'] : 10;
if (!in_array($radius_init, [0, 3, 5, 10, 15, 25], true)) {
    $radius_init = 10;
}

$babel_regions = [
    'Pangkalpinang'  => ['label' => 'Kota Pangkalpinang', 'lat' => -2.1316, 'lng' => 106.1169, 'island' => 'Bangka'],
    'Sungailiat'     => ['label' => 'Kab. Bangka (Sungailiat / Merawang)', 'lat' => -1.8569, 'lng' => 106.1194, 'island' => 'Bangka'],
    'Bangka Barat'   => ['label' => 'Kab. Bangka Barat', 'lat' => -2.0639, 'lng' => 105.1614, 'island' => 'Bangka'],
    'Bangka Tengah'  => ['label' => 'Kab. Bangka Tengah', 'lat' => -2.4906, 'lng' => 106.4128, 'island' => 'Bangka'],
    'Bangka Selatan' => ['label' => 'Kab. Bangka Selatan', 'lat' => -3.0056, 'lng' => 106.4536, 'island' => 'Bangka'],
    'Belitung'       => ['label' => 'Kab. Belitung', 'lat' => -2.7417, 'lng' => 107.6339, 'island' => 'Belitung'],
    'Belitung Timur' => ['label' => 'Kab. Belitung Timur', 'lat' => -2.8833, 'lng' => 108.0667, 'island' => 'Belitung'],
];

$has_geom_point = false;
$q_cols = mysqli_query($koneksi, "SHOW COLUMNS FROM venues LIKE 'geom_point'");
if ($q_cols && mysqli_num_rows($q_cols) > 0) {
    $has_geom_point = true;
}

$geom_select = $has_geom_point
    ? ", ST_Y(geom_point) AS geom_lat, ST_X(geom_point) AS geom_lng"
    : ", NULL AS geom_lat, NULL AS geom_lng";

$sql = "SELECT venues.*,
               COALESCE(categories.category_name, 'Umum') AS category_name
               $geom_select
        FROM venues
        LEFT JOIN categories ON venues.category_id = categories.category_id
        WHERE venues.status = 'active'
        ORDER BY venues.venue_id DESC";
$venues_query = mysqli_query($koneksi, $sql);

$venues_data = [];
$fallback_coords = [
    'Pangkalpinang'  => [-2.1316, 106.1169],
    'Sungailiat'     => [-1.8569, 106.1194],
    'Bangka Barat'   => [-2.0639, 105.1614],
    'Bangka Tengah'  => [-2.4906, 106.4128],
    'Bangka Selatan' => [-3.0056, 106.4536],
    'Belitung'       => [-2.7417, 107.6339],
    'Belitung Timur' => [-2.8833, 108.0667],
];

if ($venues_query) {
    while ($venue = mysqli_fetch_assoc($venues_query)) {
        $lat = (isset($venue['latitude']) && is_numeric($venue['latitude']) && (float)$venue['latitude'] != 0.0)
            ? (float)$venue['latitude']
            : ((isset($venue['geom_lat']) && is_numeric($venue['geom_lat']) && (float)$venue['geom_lat'] != 0.0) ? (float)$venue['geom_lat'] : null);

        $lng = (isset($venue['longitude']) && is_numeric($venue['longitude']) && (float)$venue['longitude'] != 0.0)
            ? (float)$venue['longitude']
            : ((isset($venue['geom_lng']) && is_numeric($venue['geom_lng']) && (float)$venue['geom_lng'] != 0.0) ? (float)$venue['geom_lng'] : null);

        $raw_wilayah = trim((string)($venue['wilayah'] ?? ''));
        $detected_region = 'Pangkalpinang';

        if ($raw_wilayah !== '') {
            foreach ($babel_regions as $regKey => $regInfo) {
                if (strcasecmp($raw_wilayah, $regKey) === 0 || stripos($raw_wilayah, $regKey) !== false) {
                    $detected_region = $regKey;
                    break;
                }
            }
        }

        if ($raw_wilayah === '' || !isset($babel_regions[$detected_region])) {
            $locText = strtolower((string)($venue['location'] ?? '') . ' ' . $raw_wilayah);
            $matchedKey = null;
            foreach ($babel_regions as $regKey => $regInfo) {
                if (strpos($locText, strtolower($regKey)) !== false) {
                    $matchedKey = $regKey;
                    break;
                }
            }
            if ($matchedKey !== null) {
                $detected_region = $matchedKey;
            } elseif (strpos($locText, 'merawang') !== false || strpos($locText, 'sungailiat') !== false) {
                $detected_region = 'Sungailiat';
            } elseif (strpos($locText, 'tanjung pandan') !== false || strpos($locText, 'belitung') !== false) {
                $detected_region = 'Belitung';
            } elseif (strpos($locText, 'manggar') !== false) {
                $detected_region = 'Belitung Timur';
            }
        }

        if ($lat === null || $lng === null) {
            $matched = $fallback_coords[$detected_region] ?? [-2.1316, 106.1169];
            $lat = $matched[0];
            $lng = $matched[1];
        }

        $in_babel = ($lat >= -3.45 && $lat <= -1.35 && $lng >= 104.95 && $lng <= 108.55);
        if (!$in_babel) {
            $lat = -2.1316;
            $lng = 106.1169;
        }

        $venue['lat_num'] = $lat;
        $venue['lng_num'] = $lng;
        $venue['region_key'] = $detected_region;
        $venue['island_name'] = $babel_regions[$detected_region]['island'] ?? 'Bangka';
        $venue['wilayah_clean'] = $raw_wilayah !== ''
            ? $raw_wilayah
            : ($babel_regions[$detected_region]['label'] ?? 'Bangka Belitung');
        $venues_data[] = $venue;
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>SewaSpot Geo - Pemetaan & Reservasi Lapangan Bangka Belitung</title>
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" crossorigin="">
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap');

        :root {
            --primary: #1d4ed8;
            --primary-hover: #1e40af;
            --bg-main: #f8fafc;
            --card-bg: #ffffff;
            --text-main: #0f172a;
            --text-muted: #64748b;
            --border-color: #e2e8f0;
            --shadow-sm: 0 1px 3px rgba(0,0,0,0.05);
            --radius: 16px;
        }

        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Plus Jakarta Sans', sans-serif; }
        body { background-color: var(--bg-main); color: var(--text-main); line-height: 1.5; }

        .navbar {
            background: rgba(255, 255, 255, 0.94);
            backdrop-filter: blur(10px);
            border-bottom: 1px solid var(--border-color);
            padding: 15px 7%;
            display: flex;
            justify-content: space-between;
            align-items: center;
            position: sticky;
            top: 0;
            z-index: 1000;
        }

        .nav-left { display: flex; align-items: center; gap: 24px; }
        .logo { font-size: 22px; font-weight: 800; color: var(--primary); text-decoration: none; }
        .geo-badge-nav {
            font-size: 11px;
            font-weight: 700;
            background: #eff6ff;
            color: var(--primary);
            padding: 4px 10px;
            border-radius: 999px;
            border: 1px solid #bfdbfe;
        }

        .nav-links { display: flex; gap: 22px; list-style: none; align-items: center; }
        .nav-links a {
            text-decoration: none;
            color: var(--text-muted);
            font-size: 14px;
            font-weight: 600;
            transition: color 0.2s;
        }
        .nav-links a:hover, .nav-links a.active { color: var(--primary); font-weight: 700; }

        .nav-right { display: flex; align-items: center; gap: 12px; }
        .btn-masuk {
            text-decoration: none;
            color: var(--text-main);
            font-weight: 600;
            font-size: 14px;
            padding: 8px 16px;
        }
        .btn-daftar {
            text-decoration: none;
            background: var(--primary);
            color: white;
            font-weight: 700;
            font-size: 14px;
            padding: 9px 20px;
            border-radius: 10px;
        }
        .btn-daftar:hover { background: var(--primary-hover); }

        .user-greeting {
            font-size: 13.5px;
            font-weight: 600;
            color: var(--text-main);
            text-decoration: none;
            background: #f1f5f9;
            padding: 6px 14px;
            border-radius: 20px;
        }
        .btn-logout {
            text-decoration: none;
            background: #dc2626;
            color: white;
            font-weight: 600;
            font-size: 13px;
            padding: 8px 14px;
            border-radius: 8px;
        }

        .hero-banner {
            position: relative;
            overflow: hidden;
            background:
                radial-gradient(circle at 18% 20%, rgba(59, 130, 246, 0.34), transparent 42%),
                radial-gradient(circle at 82% 75%, rgba(14, 165, 233, 0.24), transparent 45%),
                linear-gradient(135deg, #070d1f 0%, #111f47 55%, #1d4ed8 100%);
            color: white;
            padding: 54px 20px 68px 20px;
            text-align: center;
            border-bottom: 1px solid rgba(255, 255, 255, 0.08);
        }
        .hero-banner::before {
            content: "";
            position: absolute;
            inset: 0;
            background-image: linear-gradient(rgba(255,255,255,0.04) 1px, transparent 1px),
                              linear-gradient(90deg, rgba(255,255,255,0.04) 1px, transparent 1px);
            background-size: 28px 28px;
            pointer-events: none;
        }
        .hero-inner {
            position: relative;
            z-index: 1;
            max-width: 780px;
            margin: 0 auto;
        }
        .hero-kicker {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 11.5px;
            font-weight: 700;
            letter-spacing: 0.4px;
            color: #dbeafe;
            background: rgba(255, 255, 255, 0.1);
            border: 1px solid rgba(191, 219, 254, 0.25);
            padding: 5px 14px;
            border-radius: 999px;
            margin-bottom: 14px;
        }
        .hero-banner h1 {
            font-size: 32px;
            font-weight: 800;
            margin-bottom: 10px;
            letter-spacing: -0.4px;
            background: linear-gradient(180deg, #ffffff 0%, #dbeafe 100%);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
        }
        .hero-banner p {
            color: #cbd5e1;
            font-size: 14.5px;
            max-width: 660px;
            margin: 0 auto 18px auto;
        }
        .hero-chips {
            display: flex;
            justify-content: center;
            flex-wrap: wrap;
            gap: 8px;
        }
        .hero-chip {
            font-size: 12px;
            font-weight: 600;
            color: #e2e8f0;
            background: rgba(15, 23, 42, 0.45);
            border: 1px solid rgba(255, 255, 255, 0.14);
            padding: 5px 12px;
            border-radius: 999px;
        }

        .container {
            padding: 26px 7%;
            max-width: 1320px;
            margin: 0 auto;
        }

        .geo-panel {
            background: var(--card-bg);
            border: 1px solid var(--border-color);
            border-radius: 20px;
            box-shadow: 0 12px 30px -12px rgba(15, 23, 42, 0.08);
            padding: 24px 22px 22px 22px;
            margin-bottom: 20px;
        }
        .geo-toolbar {
            display: flex;
            flex-direction: column;
            align-items: center;
            text-align: center;
            gap: 10px;
            margin-bottom: 18px;
        }
        .geo-title { font-size: 19px; font-weight: 800; color: var(--text-main); text-align: center; }
        .geo-sub {
            font-size: 12.5px;
            font-weight: 600;
            color: #1e40af;
            background: #eff6ff;
            border: 1px solid #dbeafe;
            padding: 5px 14px;
            border-radius: 999px;
            text-align: center;
        }
        .geo-controls {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
            align-items: center;
            justify-content: center;
            margin-top: 4px;
            background: #f8fafc;
            padding: 10px 14px;
            border-radius: 14px;
            border: 1px solid var(--border-color);
        }
        .geo-select, .geo-input {
            padding: 9px 14px;
            border-radius: 10px;
            border: 1px solid #cbd5e1;
            font-size: 13px;
            font-weight: 600;
            background: #ffffff;
            color: var(--text-main);
            box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
            outline: none;
        }
        .geo-select { text-align: center; }
        .geo-input { min-width: 210px; }
        .geo-input:focus, .geo-select:focus { border-color: var(--primary); }

        .btn-geo {
            padding: 9px 16px;
            border-radius: 10px;
            border: 1px solid #bfdbfe;
            background: #eff6ff;
            color: var(--primary);
            font-size: 13px;
            font-weight: 700;
            cursor: pointer;
            text-align: center;
            transition: all 0.2s ease;
        }
        .btn-geo:hover {
            background: var(--primary);
            border-color: var(--primary);
            color: #ffffff;
            box-shadow: 0 6px 14px -4px rgba(29, 78, 216, 0.45);
        }
        .btn-geo-ghost {
            padding: 9px 14px;
            border-radius: 10px;
            border: 1px solid #e2e8f0;
            background: #ffffff;
            color: var(--text-muted);
            font-size: 12.5px;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.2s ease;
        }
        .btn-geo-ghost:hover {
            color: var(--text-main);
            border-color: #cbd5e1;
        }

        #babelMap {
            width: 100%;
            height: 410px;
            border-radius: 14px;
            border: 1px solid var(--border-color);
            z-index: 1;
        }

        .radius-summary-bar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
            margin-bottom: 16px;
            padding: 10px 14px;
            background: #ffffff;
            border: 1px solid var(--border-color);
            border-radius: 12px;
            font-size: 13px;
            color: var(--text-muted);
        }
        .radius-summary-bar strong { color: var(--text-main); }

        .grid-container {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
            gap: 20px;
        }
        .venue-card {
            background: var(--card-bg);
            border-radius: var(--radius);
            border: 1px solid var(--border-color);
            overflow: hidden;
            box-shadow: var(--shadow-sm);
            display: flex;
            flex-direction: column;
        }
        .venue-image {
            height: 175px;
            background: #dbeafe;
            overflow: hidden;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .venue-image img { width: 100%; height: 100%; object-fit: cover; }

        .venue-body { padding: 16px; flex-grow: 1; display: flex; flex-direction: column; }
        .badge-row { display: flex; justify-content: space-between; align-items: center; gap: 6px; flex-wrap: wrap; margin-bottom: 8px; }
        .badge { font-size: 11px; font-weight: 700; color: var(--primary); background: #eff6ff; padding: 4px 10px; border-radius: 20px; }
        .distance-tag { font-size: 11.5px; font-weight: 700; color: #0f766e; background: #f0fdfa; padding: 3px 9px; border-radius: 20px; }
        .sea-tag { font-size: 10.5px; font-weight: 700; color: #9a3412; background: #fff7ed; border: 1px solid #fed7aa; padding: 2px 8px; border-radius: 20px; }
        .venue-title { font-size: 16px; font-weight: 700; margin-bottom: 4px; }
        .venue-location { font-size: 12.5px; color: var(--text-muted); margin-bottom: 4px; }
        .venue-coord { font-size: 11px; color: #475569; font-weight: 600; margin-bottom: 12px; }
        .venue-footer { margin-top: auto; display: flex; justify-content: space-between; align-items: center; padding-top: 12px; border-top: 1px solid #f1f5f9; }
        .venue-price { font-size: 15px; font-weight: 800; color: var(--primary); }
        .btn-detail {
            padding: 8px 15px;
            background: var(--primary);
            color: white;
            border-radius: 8px;
            text-decoration: none;
            font-size: 12px;
            font-weight: 700;
        }

        .site-footer {
            background: #0f172a;
            color: #94a3b8;
            padding: 44px 7% 20px 7%;
            margin-top: 56px;
        }
        .footer-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 28px;
            margin-bottom: 32px;
        }
        .footer-col h4 { color: #ffffff; font-size: 15px; font-weight: 700; margin-bottom: 12px; }
        .footer-col p { font-size: 13.5px; line-height: 1.6; }
        .footer-links { list-style: none; }
        .footer-links li { margin-bottom: 8px; }
        .footer-links a { color: #94a3b8; text-decoration: none; font-size: 13.5px; }
        .footer-links a:hover { color: #ffffff; }
        .footer-bottom {
            text-align: center;
            padding-top: 18px;
            border-top: 1px solid #1e293b;
            font-size: 12.5px;
            color: #64748b;
        }

        @media (max-width: 850px) {
            .nav-links { display: none; }
            .hero-banner h1 { font-size: 26px; }
            .geo-input { min-width: 100%; }
        }
    </style>
</head>
<body>

    <nav class="navbar">
        <div class="nav-left">
            <a href="index.php" class="logo">⚡ SewaSpot</a>
            <span class="geo-badge-nav">Kep. Bangka Belitung</span>
            <ul class="nav-links">
                <li><a href="index.php" class="active">Peta & Venue</a></li>
                <?php if (isset($_SESSION['role']) && $_SESSION['role'] === 'seller'): ?>
                    <li><a href="owner_dashboard.php">Dashboard Mitra</a></li>
                <?php endif; ?>
                <?php if (isset($_SESSION['role']) && strtolower((string)$_SESSION['role']) === 'admin'): ?>
                    <li><a href="admin/admin_venues.php">Admin</a></li>
                <?php endif; ?>
            </ul>
        </div>

        <div class="nav-right">
            <?php if (isset($_SESSION['user_id'])) : ?>
                <a href="profile.php" class="user-greeting">
                    👤 <?= htmlspecialchars((string)($_SESSION['name'] ?? 'User')); ?>
                </a>
                <a href="logout.php" class="btn-logout">Keluar</a>
            <?php else : ?>
                <a href="login.php" class="btn-masuk">Masuk</a>
                <a href="register.php" class="btn-daftar">Daftar</a>
            <?php endif; ?>
        </div>
    </nav>

    <header class="hero-banner">
        <div class="hero-inner">
            <div class="hero-kicker">🗺️ Geospasial & Reservasi • Kepulauan Bangka Belitung</div>
            <h1>SISTEM GEOSPASIAL LAPANGAN BANGKA BELITUNG</h1>
            <p>Pencarian arena berbasis titik acuan atau lokasi saat ini, penyaringan wilayah & radius jarak, serta reservasi jadwal lapangan di Kepulauan Bangka Belitung.</p>
            <div class="hero-chips">
                <span class="hero-chip">📍 Titik Acuan & GPS Otomatis</span>
                <span class="hero-chip">🏙️ Filter Wilayah & Radius 3 – 25 km</span>
                <span class="hero-chip">⚡ Urutan Jarak Terdekat</span>
            </div>
        </div>
    </header>

    <main class="container">
        <section class="geo-panel">
            <div class="geo-toolbar">
                <div class="geo-title">Peta Persebaran, Radius Jarak & Terdekat (Bangka Belitung)</div>
                <div class="geo-sub" id="geoStatusText">Titik acuan awal: Pusat Kota Pangkalpinang (-2.1316, 106.1169)</div>
                <div class="geo-controls">
                    <select id="refPointSelect" class="geo-select" aria-label="Pilih Titik Acuan Wilayah">
                        <option value="-2.1316,106.1169" data-island="Bangka" selected>Acuan: Pangkalpinang</option>
                        <option value="-1.8569,106.1194" data-island="Bangka">Acuan: Sungailiat (Kab. Bangka)</option>
                        <option value="-2.0639,105.1614" data-island="Bangka">Acuan: Muntok (Bangka Barat)</option>
                        <option value="-2.4906,106.4128" data-island="Bangka">Acuan: Koba (Bangka Tengah)</option>
                        <option value="-3.0056,106.4536" data-island="Bangka">Acuan: Toboali (Bangka Selatan)</option>
                        <option value="-2.7417,107.6339" data-island="Belitung">Acuan: Tanjung Pandan (Belitung)</option>
                        <option value="-2.8833,108.0667" data-island="Belitung">Acuan: Manggar (Belitung Timur)</option>
                    </select>
                    <select id="regionFilterSelect" class="geo-select" aria-label="Filter Wilayah Kabupaten/Kota">
                        <option value="">Wilayah: Semua Babel</option>
                        <?php foreach ($babel_regions as $regKey => $regInfo) : ?>
                            <option value="<?= htmlspecialchars($regKey) ?>"><?= htmlspecialchars($regInfo['label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <select id="radiusSelect" class="geo-select" aria-label="Pilih Radius Jarak Kilometer">
                        <option value="0" <?= $radius_init == 0 ? 'selected' : '' ?>>Radius: Semua Jarak</option>
                        <option value="3" <?= $radius_init == 3 ? 'selected' : '' ?>>Dalam Radius 3 km</option>
                        <option value="5" <?= $radius_init == 5 ? 'selected' : '' ?>>Dalam Radius 5 km</option>
                        <option value="10" <?= $radius_init == 10 ? 'selected' : '' ?>>Dalam Radius 10 km</option>
                        <option value="15" <?= $radius_init == 15 ? 'selected' : '' ?>>Dalam Radius 15 km</option>
                        <option value="25" <?= $radius_init == 25 ? 'selected' : '' ?>>Dalam Radius 25 km</option>
                    </select>
                    <input type="text" id="searchVenueInput" class="geo-input" placeholder="Cari nama lapangan / lokasi..." aria-label="Cari nama lapangan atau lokasi">
                    <button type="button" id="btnUseMyLocation" class="btn-geo">📍 Gunakan Lokasi Saya</button>
                    <button type="button" id="btnResetGeo" class="btn-geo-ghost">Reset</button>
                </div>
            </div>
            <div id="babelMap"></div>
        </section>

        <div class="radius-summary-bar">
            <span id="radiusResultText">Memuat jarak lapangan...</span>
            <span>Jarak garis lurus (Haversine) • Terurut dari terdekat</span>
        </div>

        <div class="grid-container" id="venueGrid">
            <?php if (!empty($venues_data)) : ?>
                <?php foreach ($venues_data as $venue) :
                    $search_haystack = strtolower(
                        (string)($venue['venue_name'] ?? '') . ' ' .
                        (string)($venue['location'] ?? '') . ' ' .
                        (string)($venue['wilayah_clean'] ?? '') . ' ' .
                        (string)($venue['category_name'] ?? '')
                    );
                ?>
                    <article
                        class="venue-card"
                        data-venue-id="<?= (int)$venue['venue_id'] ?>"
                        data-lat="<?= htmlspecialchars((string)$venue['lat_num']) ?>"
                        data-lng="<?= htmlspecialchars((string)$venue['lng_num']) ?>"
                        data-region="<?= htmlspecialchars((string)$venue['region_key']) ?>"
                        data-island="<?= htmlspecialchars((string)$venue['island_name']) ?>"
                        data-search="<?= htmlspecialchars($search_haystack) ?>"
                    >
                        <div class="venue-image">
                            <?php if (!empty($venue['image'])) : ?>
                                <img src="<?= htmlspecialchars((string)$venue['image']) ?>" alt="<?= htmlspecialchars((string)$venue['venue_name']) ?>">
                            <?php else : ?>
                                <span style="font-size: 48px;">🏟️</span>
                            <?php endif; ?>
                        </div>

                        <div class="venue-body">
                            <div class="badge-row">
                                <span class="badge"><?= htmlspecialchars((string)$venue['category_name']) ?></span>
                                <span class="distance-tag" data-distance-label>-- km</span>
                            </div>
                            <h3 class="venue-title"><?= htmlspecialchars((string)$venue['venue_name']) ?></h3>
                            <p class="venue-location">📍 <?= htmlspecialchars((string)$venue['location']) ?></p>
                            <p class="venue-coord">🌐 <?= number_format((float)$venue['lat_num'], 6) ?>, <?= number_format((float)$venue['lng_num'], 6) ?> <span class="sea-tag" data-sea-badge style="display:none;">🚢 Beda Pulau</span></p>

                            <div class="venue-footer">
                                <div class="venue-price">
                                    Rp <?= number_format((float)$venue['price_per_hour'], 0, ',', '.') ?> <span style="font-size:11px; color:#64748b; font-weight:400;">/ jam</span>
                                </div>
                                <a href="detail.php?id=<?= (int)$venue['venue_id'] ?>" class="btn-detail">Detail & Jadwal</a>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>
            <?php else : ?>
                <p style="grid-column: 1/-1; text-align: center; color: var(--text-muted); padding: 40px; background: white; border-radius: 12px;">
                    Belum ada lapangan aktif yang ditemukan di wilayah Bangka Belitung.
                </p>
            <?php endif; ?>
        </div>

        <div id="emptyRadiusBox" style="display: none; grid-column: 1/-1; text-align: center; color: var(--text-muted); padding: 36px; background: white; border-radius: 12px; border: 1px solid var(--border-color); margin-top: 14px;">
            Tidak ada lapangan yang cocok dengan kombinasi titik acuan, wilayah, radius jarak, atau kata kunci saat ini. Coba longgarkan radius atau klik <strong>Reset</strong>.
        </div>
    </main>

    <footer class="site-footer">
        <div class="container" style="padding: 0; max-width: 1320px;">
            <div class="footer-grid">
                <div class="footer-col">
                    <h4>⚡ SewaSpot Geo Babel</h4>
                    <p>Aplikasi web geospasial pemetaan lokasi, pencarian radius jarak, dan reservasi jadwal lapangan olahraga khusus wilayah Kepulauan Bangka Belitung.</p>
                </div>
                <div class="footer-col">
                    <h4>Navigasi</h4>
                    <ul class="footer-links">
                        <li><a href="index.php">Peta & Venue</a></li>
                        <?php if (isset($_SESSION['role']) && $_SESSION['role'] === 'seller'): ?>
                            <li><a href="owner_dashboard.php">Dashboard Mitra</a></li>
                        <?php endif; ?>
                    </ul>
                </div>
                <div class="footer-col">
                    <h4>Wilayah Bangka Belitung</h4>
                    <ul class="footer-links">
                        <?php foreach ($babel_regions as $key => $reg) : ?>
                            <li><a href="index.php"><?= htmlspecialchars($reg['label']) ?></a></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
            <div class="footer-bottom">
                &copy; 2026 SewaSpot — Cakupan Geospasial Kepulauan Bangka Belitung.
            </div>
        </div>
    </footer>

    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" crossorigin=""></script>
    <script>
        (function () {
            const venues = <?= json_encode(array_map(function ($v) {
                return [
                    'id'       => (int)$v['venue_id'],
                    'name'     => (string)$v['venue_name'],
                    'category' => (string)$v['category_name'],
                    'location' => (string)$v['location'],
                    'price'    => (float)$v['price_per_hour'],
                    'lat'      => (float)$v['lat_num'],
                    'lng'      => (float)$v['lng_num'],
                    'island'   => (string)$v['island_name'],
                ];
            }, $venues_data), JSON_UNESCAPED_UNICODE) ?>;

            const babelBounds = L.latLngBounds(
                [-3.45, 104.95],
                [-1.35, 108.55]
            );

            const map = L.map('babelMap', {
                center: [-2.1316, 106.1169],
                zoom: 8,
                minZoom: 7,
                maxZoom: 17,
                maxBounds: babelBounds,
                maxBoundsViscosity: 0.85
            });

            L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                attribution: '&copy; OpenStreetMap contributors'
            }).addTo(map);

            let refLat = -2.1316;
            let refLng = 106.1169;
            let refIsland = 'Bangka';
            let refMarker = null;
            let radiusCircle = null;
            const venueMarkers = {};

            function escapeHtml(str) {
                const div = document.createElement('div');
                div.textContent = String(str || '');
                return div.innerHTML;
            }

            function haversineKm(lat1, lon1, lat2, lon2) {
                const R = 6371;
                const toRad = (deg) => deg * Math.PI / 180;
                const dLat = toRad(lat2 - lat1);
                const dLon = toRad(lon2 - lon1);
                const a =
                    Math.sin(dLat / 2) * Math.sin(dLat / 2) +
                    Math.cos(toRad(lat1)) * Math.cos(toRad(lat2)) *
                    Math.sin(dLon / 2) * Math.sin(dLon / 2);
                const c = 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
                return R * c;
            }

            function formatRp(num) {
                return 'Rp ' + Number(num || 0).toLocaleString('id-ID');
            }

            function formatDist(distKm) {
                return distKm < 1 ? Math.round(distKm * 1000) + ' m' : distKm.toFixed(1) + ' km';
            }

            venues.forEach((v) => {
                const marker = L.marker([v.lat, v.lng]).addTo(map);
                marker.bindPopup(
                    `<b>${escapeHtml(v.name)}</b><br>` +
                    `<small>${escapeHtml(v.category)} • ${formatRp(v.price)}/jam</small><br>` +
                    `<small>${escapeHtml(v.location)}</small><br>` +
                    `<small style="color:#475569;">Koordinat: ${v.lat.toFixed(6)}, ${v.lng.toFixed(6)}</small><br>` +
                    `<a href="detail.php?id=${v.id}" style="display:inline-block;margin-top:6px;font-weight:700;color:#1d4ed8;">Buka Detail & Jadwal &rarr;</a>`
                );
                venueMarkers[v.id] = marker;
            });

            function getSelectedRadiusKm() {
                const sel = document.getElementById('radiusSelect');
                return sel ? (parseFloat(sel.value) || 0) : 0;
            }

            function getSelectedRegion() {
                const sel = document.getElementById('regionFilterSelect');
                return sel ? sel.value.trim() : '';
            }

            function getSearchKeyword() {
                const inp = document.getElementById('searchVenueInput');
                return inp ? inp.value.trim().toLowerCase() : '';
            }

            function updateGeoView(labelText, shouldZoomToCircle = false) {
                const grid = document.getElementById('venueGrid');
                const statusEl = document.getElementById('geoStatusText');
                const summaryEl = document.getElementById('radiusResultText');
                const emptyRadiusBox = document.getElementById('emptyRadiusBox');
                const maxKm = getSelectedRadiusKm();
                const selectedRegion = getSelectedRegion();
                const keyword = getSearchKeyword();

                if (statusEl && labelText) {
                    statusEl.textContent = labelText;
                }

                if (refMarker) {
                    map.removeLayer(refMarker);
                }
                refMarker = L.circleMarker([refLat, refLng], {
                    radius: 8,
                    color: '#0f172a',
                    weight: 2,
                    fillColor: '#f59e0b',
                    fillOpacity: 0.95
                }).addTo(map).bindPopup('Titik Acuan / Lokasi Aktif');

                if (radiusCircle) {
                    map.removeLayer(radiusCircle);
                    radiusCircle = null;
                }

                if (maxKm > 0) {
                    radiusCircle = L.circle([refLat, refLng], {
                        radius: maxKm * 1000,
                        color: '#2563eb',
                        weight: 2,
                        fillColor: '#3b82f6',
                        fillOpacity: 0.12
                    }).addTo(map);

                    if (shouldZoomToCircle) {
                        map.fitBounds(radiusCircle.getBounds(), { padding: [24, 24] });
                    }
                }

                const cards = Array.from(document.querySelectorAll('#venueGrid .venue-card'));
                if (!cards.length) {
                    if (summaryEl) summaryEl.textContent = '0 lapangan ditemukan';
                    return;
                }

                cards.forEach((card) => {
                    const vLat = parseFloat(card.dataset.lat);
                    const vLng = parseFloat(card.dataset.lng);
                    const vIsland = card.dataset.island || 'Bangka';
                    const dist = haversineKm(refLat, refLng, vLat, vLng);
                    card.dataset.dist = dist.toFixed(4);

                    const badge = card.querySelector('[data-distance-label]');
                    if (badge) {
                        badge.textContent = formatDist(dist);
                    }

                    const seaBadge = card.querySelector('[data-sea-badge]');
                    if (seaBadge) {
                        seaBadge.style.display = (vIsland !== refIsland) ? 'inline-block' : 'none';
                    }
                });

                cards.sort((a, b) => parseFloat(a.dataset.dist) - parseFloat(b.dataset.dist));

                let visibleCount = 0;
                cards.forEach((card) => {
                    grid.appendChild(card);
                    const dist = parseFloat(card.dataset.dist || '999999');
                    const vId = card.dataset.venueId;
                    const vRegion = card.dataset.region || '';
                    const vSearch = card.dataset.search || '';
                    const marker = venueMarkers[vId];

                    const matchRadius = (maxKm <= 0) || (dist <= maxKm);
                    const matchRegion = (selectedRegion === '') || (vRegion === selectedRegion);
                    const matchSearch = (keyword === '') || (vSearch.indexOf(keyword) !== -1);
                    const isVisible = matchRadius && matchRegion && matchSearch;

                    card.style.display = isVisible ? '' : 'none';
                    if (isVisible) visibleCount++;

                    if (marker) {
                        if (isVisible && !map.hasLayer(marker)) {
                            marker.addTo(map);
                        } else if (!isVisible && map.hasLayer(marker)) {
                            map.removeLayer(marker);
                        }
                    }
                });

                if (emptyRadiusBox) {
                    emptyRadiusBox.style.display = (visibleCount === 0) ? 'block' : 'none';
                }

                if (summaryEl) {
                    const partsSummary = [`Menampilkan <strong>${visibleCount}</strong> lapangan`];
                    if (selectedRegion !== '') partsSummary.push(`wilayah <strong>${escapeHtml(selectedRegion)}</strong>`);
                    if (maxKm > 0) partsSummary.push(`radius <strong>${maxKm} km</strong>`);
                    if (keyword !== '') partsSummary.push(`kata kunci "<strong>${escapeHtml(keyword)}</strong>"`);
                    summaryEl.innerHTML = partsSummary.join(' • ');
                }
            }

            const refSelect = document.getElementById('refPointSelect');
            if (refSelect) {
                refSelect.addEventListener('change', function () {
                    const parts = this.value.split(',');
                    if (parts.length === 2) {
                        refLat = parseFloat(parts[0]);
                        refLng = parseFloat(parts[1]);
                        const opt = this.options[this.selectedIndex];
                        refIsland = (opt && opt.dataset && opt.dataset.island) ? opt.dataset.island : 'Bangka';
                        const selectedLabel = opt ? opt.text.replace('Acuan: ', '') : 'Acuan';
                        map.setView([refLat, refLng], getSelectedRadiusKm() > 0 ? 11 : 10);
                        updateGeoView(
                            `Titik acuan: ${selectedLabel} (${refLat.toFixed(4)}, ${refLng.toFixed(4)})`,
                            getSelectedRadiusKm() > 0
                        );
                    }
                });
            }

            const regionSelect = document.getElementById('regionFilterSelect');
            if (regionSelect) {
                regionSelect.addEventListener('change', function () {
                    updateGeoView(null, false);
                });
            }

            const radiusSelect = document.getElementById('radiusSelect');
            if (radiusSelect) {
                radiusSelect.addEventListener('change', function () {
                    const km = parseFloat(this.value) || 0;
                    updateGeoView(null, km > 0);
                });
            }

            const searchInput = document.getElementById('searchVenueInput');
            if (searchInput) {
                searchInput.addEventListener('input', function () {
                    updateGeoView(null, false);
                });
            }

            const btnReset = document.getElementById('btnResetGeo');
            if (btnReset) {
                btnReset.addEventListener('click', function () {
                    refLat = -2.1316;
                    refLng = 106.1169;
                    refIsland = 'Bangka';
                    if (refSelect) refSelect.value = '-2.1316,106.1169';
                    if (regionSelect) regionSelect.value = '';
                    if (radiusSelect) radiusSelect.value = '10';
                    if (searchInput) searchInput.value = '';
                    map.setView([refLat, refLng], 8);
                    updateGeoView(
                        'Titik acuan awal: Pusat Kota Pangkalpinang (-2.1316, 106.1169)',
                        false
                    );
                });
            }

            const btnLoc = document.getElementById('btnUseMyLocation');
            if (btnLoc && navigator.geolocation) {
                btnLoc.addEventListener('click', function () {
                    btnLoc.textContent = 'Mencari lokasi...';
                    navigator.geolocation.getCurrentPosition(
                        function (pos) {
                            btnLoc.textContent = '📍 Gunakan Lokasi Saya';
                            const userLat = pos.coords.latitude;
                            const userLng = pos.coords.longitude;

                            if (babelBounds.contains([userLat, userLng])) {
                                refLat = userLat;
                                refLng = userLng;
                                // Perkiraan kasar batas bujur selat Bangka-Belitung sekitar 106.85
                                refIsland = (userLng >= 106.85) ? 'Belitung' : 'Bangka';

                                let closestOption = null;
                                let minRegionDist = Infinity;

                                if (refSelect) {
                                    Array.from(refSelect.options).forEach((opt) => {
                                        const parts = opt.value.split(',');
                                        if (parts.length === 2) {
                                            const rLat = parseFloat(parts[0]);
                                            const rLng = parseFloat(parts[1]);
                                            const d = haversineKm(userLat, userLng, rLat, rLng);
                                            if (d < minRegionDist) {
                                                minRegionDist = d;
                                                closestOption = opt;
                                            }
                                        }
                                    });
                                }

                                let regionLabel = 'Kep. Bangka Belitung';
                                if (closestOption) {
                                    refSelect.value = closestOption.value;
                                    regionLabel = closestOption.text.replace('Acuan: ', '');
                                }

                                map.setView([refLat, refLng], getSelectedRadiusKm() > 0 ? 11 : 10);
                                updateGeoView(
                                    `Lokasi GPS Anda: (${refLat.toFixed(6)}, ${refLng.toFixed(6)}) • Terdekat ke ${regionLabel}`,
                                    getSelectedRadiusKm() > 0
                                );
                            } else {
                                refLat = -2.1316;
                                refLng = 106.1169;
                                refIsland = 'Bangka';
                                if (refSelect) {
                                    refSelect.value = '-2.1316,106.1169';
                                }
                                map.setView([refLat, refLng], 9);
                                updateGeoView(
                                    'Lokasi GPS di luar Babel — acuan diset ke Pangkalpinang (-2.1316, 106.1169)',
                                    getSelectedRadiusKm() > 0
                                );
                            }
                        },
                        function () {
                            btnLoc.textContent = '📍 Gunakan Lokasi Saya';
                            updateGeoView(
                                'Akses GPS ditolak/tidak aktif — memakai acuan Pangkalpinang (-2.1316, 106.1169)',
                                getSelectedRadiusKm() > 0
                            );
                        },
                        { enableHighAccuracy: true, timeout: 10000, maximumAge: 0 }
                    );
                });
            }

            updateGeoView(
                'Titik acuan awal: Pusat Kota Pangkalpinang (-2.1316, 106.1169)',
                getSelectedRadiusKm() > 0
            );
        })();
    </script>
</body>
</html>