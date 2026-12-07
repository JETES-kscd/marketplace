<?php
session_start();
require 'koneksi.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

$current_role  = strtolower(trim((string)($_SESSION['role'] ?? '')));
$is_staff_role = in_array($current_role, ['admin', 'seller'], true);

if (!isset($_GET['id']) || empty($_GET['id'])) {
    echo "<script>alert('ID Venue tidak valid!'); window.location='index.php';</script>";
    exit;
}

$venue_id = (int)$_GET['id'];
$today    = date('Y-m-d');

$raw_date = isset($_GET['date']) ? trim((string)$_GET['date']) : $today;
$dt_check = DateTime::createFromFormat('Y-m-d', $raw_date);
$selected_date = ($dt_check && $dt_check->format('Y-m-d') === $raw_date && $raw_date >= $today)
    ? $raw_date
    : $today;

$has_geom_point = false;
$q_cols = mysqli_query($koneksi, "SHOW COLUMNS FROM venues LIKE 'geom_point'");
if ($q_cols && mysqli_num_rows($q_cols) > 0) {
    $has_geom_point = true;
}

// POINT(longitude, latitude) pada SRID 4326: ST_Y = latitude, ST_X = longitude
$geom_select = $has_geom_point
    ? ", ST_Y(geom_point) AS geom_lat, ST_X(geom_point) AS geom_lng"
    : ", NULL AS geom_lat, NULL AS geom_lng";

$query = mysqli_query(
    $koneksi,
    "SELECT venues.*,
            COALESCE(categories.category_name, 'Umum') AS category_name
            $geom_select
     FROM venues
     LEFT JOIN categories ON venues.category_id = categories.category_id
     WHERE venues.venue_id = $venue_id
     LIMIT 1"
);
$venue = $query ? mysqli_fetch_assoc($query) : null;

if (!$venue) {
    echo "<script>alert('Venue tidak ditemukan!'); window.location='index.php';</script>";
    exit;
}

$fallback_coords = [
    'pangkalpinang'  => [-2.1316, 106.1169],
    'sungailiat'     => [-1.8569, 106.1194],
    'merawang'       => [-2.0625, 106.0864],
    'balunijuk'      => [-2.0625, 106.0864],
    'bangka barat'   => [-2.0639, 105.1614],
    'muntok'         => [-2.0639, 105.1614],
    'bangka tengah'  => [-2.4906, 106.4128],
    'koba'           => [-2.4906, 106.4128],
    'bangka selatan' => [-3.0056, 106.4536],
    'toboali'        => [-3.0056, 106.4536],
    'belitung'       => [-2.7417, 107.6339],
    'tanjung pandan' => [-2.7417, 107.6339],
    'belitung timur' => [-2.8833, 108.0667],
    'manggar'        => [-2.8833, 108.0667],
];

$raw_lat = (isset($venue['latitude']) && is_numeric($venue['latitude']) && (float)$venue['latitude'] != 0.0)
    ? (float)$venue['latitude']
    : ((isset($venue['geom_lat']) && is_numeric($venue['geom_lat']) && (float)$venue['geom_lat'] != 0.0) ? (float)$venue['geom_lat'] : null);

$raw_lng = (isset($venue['longitude']) && is_numeric($venue['longitude']) && (float)$venue['longitude'] != 0.0)
    ? (float)$venue['longitude']
    : ((isset($venue['geom_lng']) && is_numeric($venue['geom_lng']) && (float)$venue['geom_lng'] != 0.0) ? (float)$venue['geom_lng'] : null);

$lat = $raw_lat;
$lng = $raw_lng;

if ($lat === null || $lng === null) {
    $locLower = strtolower((string)($venue['location'] ?? '') . ' ' . (string)($venue['wilayah'] ?? ''));
    $matched  = [-2.1316, 106.1169];
    foreach ($fallback_coords as $key => $pair) {
        if (strpos($locLower, $key) !== false) {
            $matched = $pair;
            break;
        }
    }
    $lat = $matched[0];
    $lng = $matched[1];
}

if (!($lat >= -3.45 && $lat <= -1.35 && $lng >= 104.95 && $lng <= 108.55)) {
    $lat = -2.1316;
    $lng = 106.1169;
}

$venue_island = ($lng >= 106.85) ? 'Belitung' : 'Bangka';

$wilayah_venue = trim((string)($venue['wilayah'] ?? '')) !== ''
    ? trim((string)$venue['wilayah'])
    : 'Kepulauan Bangka Belitung';

$gambar_venue  = !empty($venue['image']) ? $venue['image'] : 'https://images.unsplash.com/photo-1529900748604-07564a13e7d6?auto=format&fit=crop&w=800&q=80';
$harga_per_jam = (int)$venue['price_per_hour'];

$review_success = isset($_GET['reviewed']) && $_GET['reviewed'] === '1';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_review'])) {
    $rating  = max(1, min(5, (int)($_POST['rating'] ?? 5)));
    $comment = trim((string)($_POST['comment'] ?? ''));
    $user_id = (int)$_SESSION['user_id'];

    if ($comment !== '') {
        $stmt_rev = mysqli_prepare(
            $koneksi,
            "INSERT INTO reviews (user_id, venue_id, rating, comment) VALUES (?, ?, ?, ?)"
        );
        if ($stmt_rev) {
            mysqli_stmt_bind_param($stmt_rev, "iiis", $user_id, $venue_id, $rating, $comment);
            $ok_rev = mysqli_stmt_execute($stmt_rev);
            mysqli_stmt_close($stmt_rev);
            if ($ok_rev) {
                header("Location: detail.php?id=$venue_id&date=" . urlencode($selected_date) . "&reviewed=1");
                exit;
            }
        }
    }
}

$q_avg = mysqli_query($koneksi, "SELECT AVG(rating) as avg_rating, COUNT(*) as total_reviews FROM reviews WHERE venue_id = $venue_id");
$d_avg = $q_avg ? mysqli_fetch_assoc($q_avg) : null;
$average_rating = ($d_avg && $d_avg['avg_rating']) ? number_format((float)$d_avg['avg_rating'], 1) : '0.0';
$total_reviews  = (int)($d_avg['total_reviews'] ?? 0);

$q_reviews = mysqli_query(
    $koneksi,
    "SELECT reviews.*, users.name
     FROM reviews
     JOIN users ON reviews.user_id = users.user_id
     WHERE reviews.venue_id = $venue_id
     ORDER BY reviews.review_id DESC"
);

$booked_slots = [];
$booked_ranges = [];
$stmt_booked = mysqli_prepare(
    $koneksi,
    "SELECT start_time, end_time
     FROM bookings
     WHERE venue_id = ?
       AND booking_date = ?
       AND LOWER(status) NOT IN ('cancelled', 'canceled', 'rejected', 'batal')"
);
if ($stmt_booked) {
    mysqli_stmt_bind_param($stmt_booked, "is", $venue_id, $selected_date);
    mysqli_stmt_execute($stmt_booked);
    $res_booked = mysqli_stmt_get_result($stmt_booked);
    while ($res_booked && ($b = mysqli_fetch_assoc($res_booked))) {
        $start_ts = strtotime($selected_date . ' ' . $b['start_time']);
        $end_ts   = strtotime($selected_date . ' ' . $b['end_time']);
        if ($start_ts && $end_ts && $end_ts > $start_ts) {
            $booked_ranges[] = ['start' => $start_ts, 'end' => $end_ts];
            while ($start_ts < $end_ts) {
                $booked_slots[] = date('H:i', $start_ts);
                $start_ts = strtotime('+1 hour', $start_ts);
            }
        }
    }
    mysqli_stmt_close($stmt_booked);
}
$booked_slots = array_values(array_unique($booked_slots));

$operational_hours = [];
$db_hours = isset($venue['operational_hours']) ? trim((string)$venue['operational_hours']) : '08:00-22:00';
$time_parts = explode('-', $db_hours);

if (count($time_parts) === 2) {
    $open_hour  = max(0, min(23, (int)substr(trim($time_parts[0]), 0, 2)));
    $close_hour = max(1, min(24, (int)substr(trim($time_parts[1]), 0, 2)));

    if ($close_hour <= $open_hour) {
        $close_hour = 23;
    }

    for ($h = $open_hour; $h < $close_hour; $h++) {
        $operational_hours[] = str_pad((string)$h, 2, '0', STR_PAD_LEFT) . ':00';
    }
} else {
    $operational_hours = ['08:00', '09:00', '10:00', '11:00', '12:00', '13:00', '14:00', '15:00', '16:00', '17:00', '18:00', '19:00', '20:00', '21:00'];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['book_slot'])) {
    if ($is_staff_role) {
        $redirect_url = ($current_role === 'admin') ? 'admin/admin_venues.php' : 'owner_dashboard.php';
        header("Location: " . $redirect_url);
        exit;
    }

    $user_id      = (int)$_SESSION['user_id'];
    $raw_b_date   = trim((string)($_POST['booking_date'] ?? $selected_date));
    $dt_b         = DateTime::createFromFormat('Y-m-d', $raw_b_date);
    $booking_date = ($dt_b && $dt_b->format('Y-m-d') === $raw_b_date && $raw_b_date >= $today)
        ? $raw_b_date
        : '';

    $start_time_raw = trim((string)($_POST['start_time'] ?? ''));
    $duration       = (int)($_POST['duration'] ?? 0);

    if ($booking_date === '' || !in_array($start_time_raw, $operational_hours, true) || $duration < 1 || $duration > 6) {
        $fallback_d = ($booking_date !== '') ? $booking_date : $selected_date;
        echo "<script>alert('Silakan pilih tanggal, jam mulai operasional, dan durasi yang valid!'); window.location='detail.php?id=$venue_id&date=$fallback_d';</script>";
        exit;
    }

    $start_idx = array_search($start_time_raw, $operational_hours, true);
    $slot_valid = true;
    for ($k = 0; $k < $duration; $k++) {
        $check_slot = $operational_hours[$start_idx + $k] ?? null;
        if ($check_slot === null || in_array($check_slot, $booked_slots, true)) {
            $slot_valid = false;
            break;
        }
    }

    if (!$slot_valid) {
        echo "<script>alert('Durasi yang dipilih melewati jam tutup atau menabrak jadwal yang sudah terisi.'); window.location='detail.php?id=$venue_id&date=$booking_date';</script>";
        exit;
    }

    $start_time_full = $start_time_raw . ':00';
    $start_timestamp = strtotime($booking_date . ' ' . $start_time_full);
    $end_timestamp   = $start_timestamp + ($duration * 3600);
    $end_time_full   = date('H:i:s', $end_timestamp);
    $total_price     = $harga_per_jam * $duration;

    $has_conflict = false;
    $stmt_chk = mysqli_prepare(
        $koneksi,
        "SELECT booking_id
         FROM bookings
         WHERE venue_id = ?
           AND booking_date = ?
           AND LOWER(status) NOT IN ('cancelled', 'canceled', 'rejected', 'batal')
           AND (? < end_time AND ? > start_time)
         LIMIT 1"
    );
    if ($stmt_chk) {
        mysqli_stmt_bind_param($stmt_chk, "isss", $venue_id, $booking_date, $start_time_full, $end_time_full);
        mysqli_stmt_execute($stmt_chk);
        $res_chk = mysqli_stmt_get_result($stmt_chk);
        if ($res_chk && mysqli_num_rows($res_chk) > 0) {
            $has_conflict = true;
        }
        mysqli_stmt_close($stmt_chk);
    }

    if ($has_conflict) {
        echo "<script>alert('Maaf, sebagian atau seluruh slot waktu tersebut sudah terisi. Silakan pilih jam atau tanggal lain.'); window.location='detail.php?id=$venue_id&date=$booking_date';</script>";
        exit;
    }

    $_SESSION['pending_booking'] = [
        'venue_id'     => $venue_id,
        'booking_date' => $booking_date,
        'start_time'   => $start_time_full,
        'end_time'     => $end_time_full,
        'total_price'  => $total_price,
        'duration'     => $duration
    ];

    header("Location: checkout.php");
    exit;
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars((string)$venue['venue_name']); ?> - SewaSpot Geo Babel</title>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" crossorigin="">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --primary: #2563EB;
            --primary-dark: #1D4ED8;
            --bg-main: #F8FAFC;
            --card-bg: #FFFFFF;
            --text-main: #0F172A;
            --text-muted: #64748B;
            --border-color: #E2E8F0;
            --radius-xl: 24px;
            --radius-md: 14px;
            --shadow-lux: 0 15px 35px -5px rgba(15, 23, 42, 0.06);
            --shadow-card: 0 8px 20px -3px rgba(15, 23, 42, 0.03);
        }
        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Plus Jakarta Sans', sans-serif; }
        body { background-color: var(--bg-main); color: var(--text-main); line-height: 1.6; padding-bottom: 60px; }

        .navbar {
            background: rgba(255, 255, 255, 0.95); backdrop-filter: blur(12px);
            border-bottom: 1px solid var(--border-color); padding: 16px 8%;
            display: flex; justify-content: space-between; align-items: center;
            position: sticky; top: 0; z-index: 1000; box-shadow: 0 4px 20px rgba(0,0,0,0.02);
        }
        .logo { font-size: 22px; font-weight: 800; color: var(--primary); text-decoration: none; display: flex; align-items: center; gap: 8px; letter-spacing: -0.5px; }
        .nav-menu { display: flex; gap: 32px; align-items: center; list-style: none; }
        .nav-menu a { text-decoration: none; color: var(--text-muted); font-weight: 600; font-size: 14.5px; transition: color 0.2s; }
        .nav-menu a:hover, .nav-menu a.active { color: var(--primary); }
        .btn-auth-nav { background: var(--primary); color: white; padding: 9px 18px; border-radius: 12px; text-decoration: none; font-size: 13.5px; font-weight: 700; transition: 0.2s; box-shadow: 0 4px 12px rgba(37, 99, 235, 0.2); }
        .btn-auth-nav:hover { background: var(--primary-dark); }

        .hero-banner {
            background: linear-gradient(135deg, #0F172A 0%, #1E293B 100%);
            color: white; padding: 35px 8% 45px 8%; position: relative; overflow: hidden;
            display: flex; justify-content: space-between; align-items: center;
        }
        .hero-banner::after {
            content: ''; position: absolute; bottom: 0; left: 0; width: 100%; height: 20px;
            background: linear-gradient(to top, var(--bg-main), transparent);
        }

        .btn-back-home {
            display: inline-flex; align-items: center; gap: 8px;
            background: rgba(255, 255, 255, 0.1); border: 1px solid rgba(255, 255, 255, 0.2);
            padding: 10px 20px; border-radius: 30px; font-size: 14px; font-weight: 700;
            color: #FFFFFF; text-decoration: none; transition: all 0.2s ease;
            box-shadow: 0 4px 15px rgba(0,0,0,0.1);
        }
        .btn-back-home:hover { background: var(--primary); border-color: var(--primary); transform: translateY(-2px); }

        .container { max-width: 1200px; margin: -25px auto 0 auto; padding: 0 20px; display: grid; grid-template-columns: 1fr 440px; gap: 32px; align-items: start; position: relative; z-index: 10; }

        .card {
            background: var(--card-bg); border: 1px solid var(--border-color);
            border-radius: var(--radius-xl); padding: 36px; margin-bottom: 24px;
            box-shadow: var(--shadow-lux);
        }
        .card-title { font-size: 18px; font-weight: 800; margin-bottom: 20px; color: var(--text-main); display: flex; align-items: center; gap: 10px; letter-spacing: -0.3px; }

        .image-banner { width: 100%; height: 380px; border-radius: var(--radius-md); object-fit: cover; margin-bottom: 24px; box-shadow: 0 8px 25px rgba(0,0,0,0.06); }
        .location-box { background: #F8FAFC; border: 1px solid var(--border-color); padding: 22px; border-radius: var(--radius-md); margin-top: 24px; }

        .geo-bar-mini {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            align-items: center;
            justify-content: space-between;
            margin-top: 10px;
            background: #FFFFFF;
            border: 1px solid var(--border-color);
            padding: 10px 12px;
            border-radius: 10px;
        }
        .geo-select-sm {
            padding: 6px 10px;
            border-radius: 8px;
            border: 1px solid #CBD5E1;
            font-size: 12px;
            font-weight: 700;
            background: #F8FAFC;
            color: var(--text-main);
        }
        .btn-gps-sm {
            padding: 6px 10px;
            border-radius: 8px;
            border: 1px solid #BFDBFE;
            background: #EFF6FF;
            color: var(--primary);
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
        }
        .btn-gps-sm:hover { background: var(--primary); color: #FFFFFF; }
        .dist-badge-detail {
            font-size: 12px;
            font-weight: 800;
            color: #0F766E;
            background: #F0FDFA;
            border: 1px solid #CCFBF1;
            padding: 4px 10px;
            border-radius: 999px;
        }
        .island-note {
            margin-top: 8px;
            font-size: 12px;
            font-weight: 700;
            color: #9a3412;
            background: #fff7ed;
            border: 1px solid #fed7aa;
            padding: 6px 12px;
            border-radius: 8px;
            display: none;
        }

        #detailVenueMap {
            width: 100%;
            height: 260px;
            border-radius: 12px;
            border: 1px solid var(--border-color);
            margin-top: 12px;
            z-index: 1;
        }
        .coord-meta {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
            font-size: 12.5px;
            color: var(--text-muted);
            margin-top: 10px;
        }
        .btn-route {
            display: inline-block;
            text-decoration: none;
            background: #eff6ff;
            color: var(--primary);
            border: 1px solid #bfdbfe;
            padding: 6px 12px;
            border-radius: 8px;
            font-weight: 700;
            font-size: 12px;
        }
        .btn-route:hover { background: var(--primary); color: #ffffff; }

        .facility-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 12px; margin-top: 12px; }
        .facility-item {
            background: #F8FAFC; border: 1px solid var(--border-color); padding: 14px 18px;
            border-radius: var(--radius-md); font-size: 13.5px; font-weight: 700;
            display: flex; align-items: center; gap: 12px; color: #334155;
            transition: all 0.2s; box-shadow: var(--shadow-card);
        }
        .facility-item:hover { border-color: #CBD5E1; background: #FFFFFF; transform: translateY(-2px); }

        .booking-sidebar {
            background: #FFFFFF;
            border: 1px solid var(--border-color);
            border-radius: var(--radius-xl);
            padding: 30px;
            box-shadow: var(--shadow-lux);
            margin-bottom: 24px;
        }

        .price-badge-box {
            background: linear-gradient(135deg, #EFF6FF 0%, #DBEAFE 100%);
            border: 1px solid #BFDBFE;
            border-radius: var(--radius-md);
            padding: 16px 20px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 12px;
        }
        .price-val { font-size: 20px; font-weight: 800; color: var(--primary); }
        .price-lbl { font-size: 11.5px; font-weight: 800; color: #1E40AF; text-transform: uppercase; letter-spacing: 0.5px; }

        .loyalty-badge {
            background: linear-gradient(135deg, #FFFBEB 0%, #FEF3C7 100%);
            border: 1px solid #FDE68A;
            color: #B45309;
            padding: 8px 14px;
            border-radius: 10px;
            font-size: 12.5px;
            font-weight: 700;
            display: flex;
            align-items: center;
            gap: 6px;
            margin-bottom: 24px;
            box-shadow: 0 2px 8px rgba(245, 158, 11, 0.08);
        }

        .section-label-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 10px;
        }
        .section-label-clean {
            font-size: 11.5px;
            font-weight: 800;
            color: var(--text-muted);
            text-transform: uppercase;
            letter-spacing: 0.5px;
            margin-bottom: 10px;
            display: block;
        }
        .btn-clear-slot {
            background: transparent;
            border: none;
            color: var(--primary);
            font-size: 11.5px;
            font-weight: 700;
            cursor: pointer;
            text-decoration: underline;
            display: none;
        }

        .slot-legend {
            display: flex;
            gap: 12px;
            flex-wrap: wrap;
            font-size: 11px;
            color: var(--text-muted);
            font-weight: 600;
            margin-bottom: 10px;
        }
        .legend-dot {
            display: inline-block;
            width: 9px;
            height: 9px;
            border-radius: 50%;
            margin-right: 4px;
        }

        .date-slider {
            display: flex;
            gap: 8px;
            overflow-x: auto;
            margin-bottom: 20px;
            padding-bottom: 8px;
            scrollbar-width: thin;
            scrollbar-color: #CBD5E1 #F1F5F9;
        }
        .date-slider::-webkit-scrollbar { height: 6px; }
        .date-slider::-webkit-scrollbar-track { background: #F1F5F9; border-radius: 4px; }
        .date-slider::-webkit-scrollbar-thumb { background: #CBD5E1; border-radius: 4px; }

        .date-item {
            min-width: 76px; text-align: center; padding: 12px 4px;
            border: 1px solid var(--border-color); border-radius: var(--radius-md);
            text-decoration: none; color: var(--text-main); background: #F8FAFC;
            font-size: 12px; transition: all 0.2s; box-shadow: var(--shadow-card);
            flex-shrink: 0;
        }
        .date-item:hover { border-color: var(--primary); background: #EFF6FF; }
        .date-item.active { background: var(--primary); color: white; border-color: var(--primary); box-shadow: 0 6px 16px rgba(37, 99, 235, 0.3); }

        .form-control-clean {
            width: 100%; padding: 12px 16px; border: 1px solid var(--border-color);
            border-radius: var(--radius-md); font-size: 13.5px; outline: none;
            margin-bottom: 22px; background: #F8FAFC; transition: all 0.2s; color: var(--text-main);
            font-weight: 600;
        }
        .form-control-clean:focus { border-color: var(--primary); background: #FFFFFF; box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.1); }

        .slots-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px; margin-bottom: 22px; }
        .slot-card {
            border: 1px solid var(--border-color); border-radius: 12px;
            padding: 10px 4px; text-align: center; background: #F8FAFC;
            font-size: 12.5px; font-weight: 800; cursor: pointer; transition: all 0.2s;
            box-shadow: var(--shadow-card); color: var(--text-main);
        }
        .slot-card.available:hover { border-color: var(--primary); background: #EFF6FF; transform: translateY(-2px); }
        .slot-card.booked { background: #F1F5F9; color: var(--text-muted); text-decoration: line-through; cursor: not-allowed; opacity: 0.45; }
        .slot-card.selected { background: var(--primary); color: white; border-color: var(--primary); box-shadow: 0 6px 16px rgba(37, 99, 235, 0.3); }
        .slot-card.in-range { background: #DBEAFE; color: #1E40AF; border-color: #93C5FD; }

        .summary-box-clean {
            background: #F8FAFC; border: 1px solid var(--border-color);
            border-radius: var(--radius-md); padding: 18px; margin-bottom: 20px; display: none;
        }
        .summary-row-clean { display: flex; justify-content: space-between; font-size: 13.5px; margin-bottom: 8px; color: var(--text-muted); }
        .summary-row-clean.total { font-weight: 800; color: var(--text-main); font-size: 16px; border-top: 1px dashed var(--border-color); padding-top: 10px; margin-top: 10px; }

        .btn-pesan-lux {
            width: 100%; background: var(--primary); color: white; padding: 16px;
            border-radius: var(--radius-md); font-weight: 800; font-size: 14.5px;
            border: none; cursor: pointer; transition: all 0.2s;
            box-shadow: 0 10px 25px -4px rgba(37, 99, 235, 0.3);
        }
        .btn-pesan-lux:hover:not(:disabled) { background: var(--primary-dark); transform: translateY(-2px); }
        .btn-pesan-lux:disabled { background: #E2E8F0; color: #94A3B8; cursor: not-allowed; box-shadow: none; }

        .btn-pesan-staff-locked {
            width: 100%;
            background: #CBD5E1;
            color: #64748B;
            border: 1px solid #CBD5E1;
            padding: 16px;
            border-radius: var(--radius-md);
            font-weight: 800;
            font-size: 13.5px;
            cursor: not-allowed;
            opacity: 0.65;
            box-shadow: none;
            pointer-events: none;
            user-select: none;
        }
        .staff-lock-note {
            margin-top: 10px;
            font-size: 12px;
            color: #64748B;
            text-align: center;
            font-weight: 600;
        }

        .sidebar-review-card {
            background: #FFFFFF;
            border: 1px solid var(--border-color);
            border-radius: var(--radius-xl);
            padding: 26px;
            box-shadow: var(--shadow-lux);
        }
        .reviews-header-compact { display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px; border-bottom: 1px solid var(--border-color); padding-bottom: 12px; }
        .review-item-mini { background: #F8FAFC; border: 1px solid var(--border-color); border-radius: var(--radius-md); padding: 14px; margin-bottom: 12px; font-size: 13px; }

        @media(max-width: 900px) {
            .container { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>

    <nav class="navbar">
        <a href="index.php" class="logo"><span>⚡</span> SewaSpot</a>
        <ul class="nav-menu">
            <li><a href="index.php">Peta & Venue</a></li>
            <?php if ($current_role === 'seller'): ?>
                <li><a href="owner_dashboard.php">Dashboard Mitra</a></li>
            <?php endif; ?>
        </ul>
        <div>
            <a href="profile.php" class="btn-auth-nav">Akun Saya</a>
        </div>
    </nav>

    <div class="hero-banner">
        <a href="index.php" class="btn-back-home">
            &larr; Kembali ke Peta Bangka Belitung
        </a>
    </div>

    <div class="container">
        <div>
            <div class="card">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 14px; flex-wrap: wrap; gap: 10px;">
                    <span style="display:inline-block; font-size:12px; font-weight:800; color:var(--primary); background:#EFF6FF; padding:6px 14px; border-radius:20px; border: 1px solid #BFDBFE;"><?= htmlspecialchars((string)$venue['category_name']); ?></span>
                    <span style="display:inline-block; font-size:12px; font-weight:700; color:#0f766e; background:#F0FDFA; padding:6px 12px; border-radius:20px; border:1px solid #CCFBF1;"><?= htmlspecialchars($wilayah_venue); ?> (Pulau <?= htmlspecialchars($venue_island); ?>)</span>
                </div>

                <h1 style="font-size: 26px; font-weight: 800; color: var(--text-main); margin-bottom: 20px; letter-spacing: -0.5px;"><?= htmlspecialchars((string)$venue['venue_name']); ?></h1>

                <img src="<?= htmlspecialchars((string)$gambar_venue); ?>" class="image-banner" alt="Venue">

                <h3 class="card-title">📖 Deskripsi Venue</h3>
                <p style="color: var(--text-muted); font-size: 15px; line-height: 1.75;"><?= nl2br(htmlspecialchars((string)$venue['description'])); ?></p>

                <div class="location-box">
                    <h3 class="card-title" style="margin-bottom: 8px; font-size: 16px;">📍 Lokasi & Titik Koordinat (Kep. Bangka Belitung)</h3>
                    <p style="color: var(--text-muted); font-size: 14.5px; margin-bottom: 8px;"><?= htmlspecialchars((string)$venue['location']); ?></p>
                    <p style="color: var(--primary); font-size: 14px; font-weight: 800; margin-bottom: 8px;">⏰ Jam Operasional: <?= htmlspecialchars($db_hours); ?></p>

                    <div class="geo-bar-mini">
                        <div style="display: flex; gap: 6px; flex-wrap: wrap; align-items: center;">
                            <select id="detailRefSelect" class="geo-select-sm" aria-label="Titik Acuan Jarak">
                                <option value="-2.1316,106.1169" data-island="Bangka" selected>Dari: Pangkalpinang</option>
                                <option value="-1.8569,106.1194" data-island="Bangka">Dari: Sungailiat</option>
                                <option value="-2.0639,105.1614" data-island="Bangka">Dari: Muntok</option>
                                <option value="-2.4906,106.4128" data-island="Bangka">Dari: Koba</option>
                                <option value="-3.0056,106.4536" data-island="Bangka">Dari: Toboali</option>
                                <option value="-2.7417,107.6339" data-island="Belitung">Dari: Tanjung Pandan</option>
                                <option value="-2.8833,108.0667" data-island="Belitung">Dari: Manggar</option>
                            </select>
                            <button type="button" id="btnDetailGps" class="btn-gps-sm">📍 Lokasi Saya</button>
                        </div>
                        <span class="dist-badge-detail" id="detailDistanceBadge">Jarak: menghitung...</span>
                    </div>

                    <div class="island-note" id="detailIslandNote">
                        🚢 Lokasi ini berada di pulau berbeda dengan titik acuan/GPS Anda (jarak tertera adalah jarak garis lurus antar koordinat).
                    </div>

                    <div id="detailVenueMap"></div>

                    <div class="coord-meta">
                        <span>Koordinat: <b><?= number_format($lat, 7); ?>, <?= number_format($lng, 7); ?></b></span>
                        <a
                            href="https://www.google.com/maps/dir/?api=1&destination=<?= $lat; ?>,<?= $lng; ?>"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="btn-route"
                        >
                            🧭 Arah Rute Peta
                        </a>
                    </div>
                </div>
            </div>

            <div class="card">
                <h3 class="card-title">✨ Fasilitas Utama</h3>
                <div class="facility-grid">
                    <div class="facility-item">🅿️ Area Parkir Luas</div>
                    <div class="facility-item">🚿 Ruang Ganti & Toilet</div>
                    <div class="facility-item">💡 Lampu Penerangan LED</div>
                    <div class="facility-item">🪑 Tribun / Kantin</div>
                </div>
            </div>
        </div>

        <div>
            <div class="booking-sidebar">
                <div style="font-size: 17px; font-weight: 800; margin-bottom: 18px; color: var(--text-main); display: flex; align-items: center; gap: 8px;">
                    <span>📅</span> Pilih Jadwal & Durasi
                </div>

                <div class="price-badge-box">
                    <span class="price-val">Rp <?= number_format($harga_per_jam, 0, ',', '.'); ?></span>
                    <span class="price-lbl">Tarif / Jam</span>
                </div>

                <div class="loyalty-badge">
                    <span>🛡️</span> Sistem otomatis mencegah bentrok jadwal / <em>double booking</em>.
                </div>

                <span class="section-label-clean">Pilih Tanggal Cepat (7 Hari)</span>
                <div class="date-slider">
                    <?php for ($i = 0; $i < 7; $i++) {
                        $d = date('Y-m-d', strtotime("+$i days"));
                        $active = ($d === $selected_date) ? 'active' : '';
                        $day_name = date('D', strtotime($d));
                        $day_indo = ['Sun' => 'MIN', 'Mon' => 'SEN', 'Tue' => 'SEL', 'Wed' => 'RAB', 'Thu' => 'KAM', 'Fri' => 'JUM', 'Sat' => 'SAB'][$day_name];
                        $date_fmt = date('d M', strtotime($d));

                        echo "<a href='detail.php?id=$venue_id&date=$d' class='date-item $active'>
                               <div style='font-size:10px; font-weight:800;'>$day_indo</div>
                               <div style='font-size:13.5px; font-weight:800; margin-top:2px;'>$date_fmt</div>
                              </a>";
                    } ?>
                </div>

                <span class="section-label-clean">Atau Pilih dari Kalender</span>
                <input type="date" id="calendarPicker" min="<?= $today; ?>" value="<?= htmlspecialchars($selected_date); ?>" class="form-control-clean" onchange="changeDate(this.value)">

                <form action="" method="POST">
                    <input type="hidden" name="booking_date" value="<?= htmlspecialchars($selected_date); ?>">
                    <input type="hidden" name="start_time" id="selectedStartTime">

                    <div class="section-label-row">
                        <span class="section-label-clean" style="margin-bottom:0;">Pilih Jam Mulai (<?= date('d M Y', strtotime($selected_date)); ?>)</span>
                        <button type="button" id="btnClearSlot" class="btn-clear-slot" onclick="clearSlotSelection()">Reset Jam</button>
                    </div>

                    <div class="slot-legend">
                        <span><i class="legend-dot" style="background:#2563EB;"></i>Tersedia</span>
                        <span><i class="legend-dot" style="background:#93C5FD;"></i>Rentang Durasi</span>
                        <span><i class="legend-dot" style="background:#94A3B8;"></i>Booked</span>
                    </div>

                    <div class="slots-grid">
                        <?php foreach ($operational_hours as $h) {
                            $is_booked = in_array($h, $booked_slots, true);
                            $cls = $is_booked ? 'booked' : 'available';
                            $onclick = $is_booked ? '' : "onclick=\"selectSlot(this, '$h')\"";
                            echo "<div class='slot-card $cls' $onclick data-time='$h'>$h<br><span style='font-size:9.5px; font-weight:600;'>".($is_booked?'Booked':'Tersedia')."</span></div>";
                        } ?>
                    </div>

                    <span class="section-label-clean">Durasi Main</span>
                    <select name="duration" id="durationSelect" class="form-control-clean" onchange="updateDurationAndSlots()" disabled>
                        <option value="1">1 Jam</option>
                        <option value="2">2 Jam</option>
                        <option value="3">3 Jam</option>
                        <option value="4">4 Jam</option>
                        <option value="5">5 Jam</option>
                    </select>

                    <div id="summaryBox" class="summary-box-clean">
                        <div style="font-size: 13px; font-weight: 800; color: var(--text-main); margin-bottom: 8px;">Ringkasan Sewa</div>
                        <div class="summary-row-clean">
                            <span>Durasi Main:</span>
                            <span id="summaryDuration" style="font-weight: 700; color: var(--text-main);">1 Jam</span>
                        </div>
                        <div class="summary-row-clean">
                            <span>Jadwal:</span>
                            <span id="summaryTime" style="font-weight: 700; color: var(--text-main);">-</span>
                        </div>
                        <div class="summary-row-clean total">
                            <span>Total Pembayaran:</span>
                            <span id="summaryTotal" style="color: var(--primary); font-size: 17px;">Rp 0</span>
                        </div>
                    </div>

                    <?php if ($is_staff_role): ?>
                        <button type="button" disabled aria-disabled="true" class="btn-pesan-staff-locked">
                            Checkout Khusus Akun Pelanggan
                        </button>
                        <div class="staff-lock-note">
                            Role <?= htmlspecialchars(strtoupper($current_role)); ?> tidak dapat melakukan pemesanan lapangan.
                        </div>
                    <?php else: ?>
                        <button type="submit" name="book_slot" id="btnSubmit" class="btn-pesan-lux" disabled>Pilih Jam Dulu</button>
                    <?php endif; ?>
                </form>
            </div>

            <div class="sidebar-review-card">
                <div class="reviews-header-compact">
                    <h3 style="font-size: 16px; font-weight: 800; color: var(--text-main); display: flex; align-items: center; gap: 8px;">⭐ Ulasan</h3>
                    <div style="text-align: right;">
                        <span style="font-size: 20px; font-weight: 800; color: var(--text-main);"><?= $average_rating; ?></span>
                        <span style="font-size: 12px; color: var(--text-muted);">/5 (<?= $total_reviews; ?>)</span>
                    </div>
                </div>

                <form action="" method="POST" style="background: #F8FAFC; padding: 14px; border-radius: var(--radius-md); border: 1px solid var(--border-color); margin-bottom: 16px;">
                    <h4 style="font-size: 13.5px; font-weight: 800; margin-bottom: 8px;">Tulis Ulasan</h4>
                    <div style="display: flex; gap: 8px; margin-bottom: 8px;">
                        <select name="rating" class="form-control-clean" style="margin-bottom:0; font-size:12px; padding:8px;" required>
                            <option value="5">⭐⭐⭐⭐⭐ (5)</option>
                            <option value="4">⭐⭐⭐⭐ (4)</option>
                            <option value="3">⭐⭐⭐ (3)</option>
                            <option value="2">⭐⭐ (2)</option>
                            <option value="1">⭐ (1)</option>
                        </select>
                        <button type="submit" name="submit_review" style="background: var(--primary); color: white; border: none; padding: 8px 12px; border-radius: var(--radius-md); font-weight: 800; font-size: 12.5px; cursor: pointer; white-space: nowrap;">Kirim</button>
                    </div>
                    <textarea name="comment" class="form-control-clean" rows="2" placeholder="Bagaimana pengalaman Anda?" style="margin-bottom:0; font-size:12.5px;" required></textarea>
                </form>

                <div>
                    <?php if ($q_reviews && mysqli_num_rows($q_reviews) > 0) : ?>
                        <?php while ($rev = mysqli_fetch_assoc($q_reviews)) : ?>
                            <div class="review-item-mini">
                                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 4px;">
                                    <b style="color: var(--text-main); font-size: 12.5px;"><?= htmlspecialchars((string)$rev['name']); ?></b>
                                    <span style="color: #D97706; font-weight: 800; font-size: 12px;">⭐ <?= (int)$rev['rating']; ?>.0</span>
                                </div>
                                <p style="color: var(--text-muted); font-size: 12px;"><?= nl2br(htmlspecialchars((string)$rev['comment'])); ?></p>
                            </div>
                        <?php endwhile; ?>
                    <?php else : ?>
                        <p style="font-size: 12.5px; color: var(--text-muted); text-align: center; padding: 15px;">Belum ada ulasan.</p>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" crossorigin=""></script>
    <script>
        const hargaPerJam = <?= $harga_per_jam; ?>;
        const bookedSlots = <?= json_encode(array_values($booked_slots)); ?>;
        const operationalHours = <?= json_encode($operational_hours); ?>;
        const isStaffRole = <?= $is_staff_role ? 'true' : 'false'; ?>;
        const venueLat = <?= json_encode($lat); ?>;
        const venueLng = <?= json_encode($lng); ?>;
        const venueIsland = <?= json_encode($venue_island); ?>;
        const venueName = <?= json_encode((string)$venue['venue_name']); ?>;

        let selectedTime = null;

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

        function updateDetailDistance(refLat, refLng, refLabel, refIsland) {
            const badge = document.getElementById('detailDistanceBadge');
            const note = document.getElementById('detailIslandNote');
            if (!badge) return;
            const km = haversineKm(refLat, refLng, venueLat, venueLng);
            const txt = km < 1 ? Math.round(km * 1000) + ' m' : km.toFixed(1) + ' km';
            badge.textContent = `Jarak dari ${refLabel}: ${txt}`;

            if (note) {
                note.style.display = (refIsland && refIsland !== venueIsland) ? 'block' : 'none';
            }
        }

        (function initDetailMap() {
            const mapEl = document.getElementById('detailVenueMap');
            if (!mapEl || typeof L === 'undefined') return;

            const babelBounds = L.latLngBounds([-3.45, 104.95], [-1.35, 108.55]);
            const dMap = L.map('detailVenueMap', {
                center: [venueLat, venueLng],
                zoom: 14,
                minZoom: 7,
                maxZoom: 18,
                maxBounds: babelBounds,
                maxBoundsViscosity: 0.85
            });

            L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                attribution: '&copy; OpenStreetMap contributors'
            }).addTo(dMap);

            L.marker([venueLat, venueLng]).addTo(dMap)
                .bindPopup(`<b>${escapeHtml(venueName)}</b><br><small>${venueLat.toFixed(7)}, ${venueLng.toFixed(7)}</small>`)
                .openPopup();

            const refSelect = document.getElementById('detailRefSelect');
            if (refSelect) {
                const initParts = refSelect.value.split(',');
                const initOpt = refSelect.options[refSelect.selectedIndex];
                const initIsland = (initOpt && initOpt.dataset && initOpt.dataset.island) ? initOpt.dataset.island : 'Bangka';
                updateDetailDistance(parseFloat(initParts[0]), parseFloat(initParts[1]), 'Pangkalpinang', initIsland);

                refSelect.addEventListener('change', function () {
                    const parts = this.value.split(',');
                    if (parts.length === 2) {
                        const opt = this.options[this.selectedIndex];
                        const label = opt ? opt.text.replace('Dari: ', '') : 'Acuan';
                        const isl = (opt && opt.dataset && opt.dataset.island) ? opt.dataset.island : 'Bangka';
                        updateDetailDistance(parseFloat(parts[0]), parseFloat(parts[1]), label, isl);
                    }
                });
            }

            const btnGps = document.getElementById('btnDetailGps');
            if (btnGps && navigator.geolocation) {
                btnGps.addEventListener('click', function () {
                    btnGps.textContent = 'Mencari...';
                    navigator.geolocation.getCurrentPosition(
                        function (pos) {
                            btnGps.textContent = '📍 Lokasi Saya';
                            const uLat = pos.coords.latitude;
                            const uLng = pos.coords.longitude;
                            const uIsl = (uLng >= 106.85) ? 'Belitung' : 'Bangka';
                            updateDetailDistance(uLat, uLng, 'Lokasi Anda', uIsl);
                        },
                        function () {
                            btnGps.textContent = '📍 Lokasi Saya';
                            Swal.fire({
                                icon: 'info',
                                title: 'GPS Tidak Aktif',
                                text: 'Menggunakan titik acuan wilayah yang dipilih.',
                                timer: 1600,
                                showConfirmButton: false
                            });
                        },
                        { enableHighAccuracy: true, timeout: 10000, maximumAge: 0 }
                    );
                });
            }
        })();

        function clearSlotSelection() {
            selectedTime = null;
            document.getElementById('selectedStartTime').value = '';
            document.querySelectorAll('.slot-card').forEach(c => {
                if (!c.classList.contains('booked')) {
                    c.classList.remove('selected');
                    c.classList.remove('in-range');
                }
            });
            const durationSelect = document.getElementById('durationSelect');
            durationSelect.value = '1';
            durationSelect.disabled = true;
            document.getElementById('summaryBox').style.display = 'none';
            document.getElementById('btnClearSlot').style.display = 'none';

            if (!isStaffRole) {
                const btn = document.getElementById('btnSubmit');
                if (btn) {
                    btn.disabled = true;
                    btn.innerText = 'Pilih Jam Dulu';
                }
            }
        }

        function selectSlot(el, time) {
            if (el.classList.contains('booked')) return;

            document.querySelectorAll('.slot-card').forEach(c => {
                if (!c.classList.contains('booked')) {
                    c.classList.remove('selected');
                    c.classList.remove('in-range');
                }
            });

            el.classList.add('selected');
            selectedTime = time;
            document.getElementById('selectedStartTime').value = time;
            document.getElementById('btnClearSlot').style.display = 'inline-block';

            const durationSelect = document.getElementById('durationSelect');
            durationSelect.disabled = false;
            durationSelect.value = "1";

            updateDurationAndSlots();
        }

        function updateDurationAndSlots() {
            if (!selectedTime) return;

            let duration = parseInt(document.getElementById('durationSelect').value, 10);
            const startIndex = operationalHours.indexOf(selectedTime);

            document.querySelectorAll('.slot-card').forEach(c => {
                if (!c.classList.contains('booked') && !c.classList.contains('selected')) {
                    c.classList.remove('in-range');
                }
            });

            const options = document.getElementById('durationSelect').options;

            for (let i = 0; i < options.length; i++) {
                const dur = parseInt(options[i].value, 10);
                let isValid = true;

                for (let j = 0; j < dur; j++) {
                    const checkIndex = startIndex + j;
                    const checkTime = operationalHours[checkIndex];
                    if (!checkTime || bookedSlots.includes(checkTime)) {
                        isValid = false;
                        break;
                    }
                }

                options[i].disabled = !isValid;
            }

            const durationSelectEl = document.getElementById('durationSelect');
            if (options[durationSelectEl.selectedIndex] && options[durationSelectEl.selectedIndex].disabled) {
                durationSelectEl.value = "1";
                duration = 1;
            }

            for (let i = 1; i < duration; i++) {
                const nextTime = operationalHours[startIndex + i];
                if (nextTime) {
                    const cardEl = document.querySelector(`.slot-card[data-time="${nextTime}"]`);
                    if (cardEl && !cardEl.classList.contains('booked')) {
                        cardEl.classList.add('in-range');
                    }
                }
            }

            const startHourNum = parseInt(selectedTime.split(':')[0], 10);
            const endHourStr = String(startHourNum + duration).padStart(2, '0') + ':00';
            const totalPrice = hargaPerJam * duration;

            const summaryBox = document.getElementById('summaryBox');
            summaryBox.style.display = 'block';

            document.getElementById('summaryDuration').innerText = duration + ' Jam';
            document.getElementById('summaryTime').innerText = selectedTime + ' - ' + endHourStr;
            document.getElementById('summaryTotal').innerText = 'Rp ' + totalPrice.toLocaleString('id-ID');

            if (!isStaffRole) {
                const btn = document.getElementById('btnSubmit');
                if (btn) {
                    btn.disabled = false;
                    btn.innerText = "Lanjut ke Pembayaran →";
                }
            }
        }

        function changeDate(selectedDate) {
            if (selectedDate) {
                window.location.href = 'detail.php?id=<?= $venue_id; ?>&date=' + encodeURIComponent(selectedDate);
            }
        }

        <?php if ($review_success): ?>
        Swal.fire({
            icon: 'success',
            title: 'Berhasil!',
            text: 'Ulasan Anda berhasil dikirim.',
            showConfirmButton: false,
            timer: 1500
        });
        <?php endif; ?>
    </script>
</body>
</html>