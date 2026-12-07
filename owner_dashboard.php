<?php
session_start();
require 'koneksi.php';

// Validasi Keamanan Akses Seller
$session_role = strtolower(trim((string)($_SESSION['role'] ?? '')));
if (!isset($_SESSION['user_id']) || $session_role !== 'seller') {
    header("Location: login.php");
    exit;
}

$user_id = (int)$_SESSION['user_id'];

// Ambil data profil owner
$owner_profile = [];
$stmt_owner = mysqli_prepare($koneksi, "SELECT * FROM users WHERE user_id = ? LIMIT 1");
if ($stmt_owner) {
    mysqli_stmt_bind_param($stmt_owner, "i", $user_id);
    mysqli_stmt_execute($stmt_owner);
    $res_owner = mysqli_stmt_get_result($stmt_owner);
    if ($res_owner && ($row_o = mysqli_fetch_assoc($res_owner))) {
        $owner_profile = $row_o;
    }
    mysqli_stmt_close($stmt_owner);
}

// Ambil daftar SEMUA venue milik mitra ini
$venues_list = [];
$stmt_venues = mysqli_prepare($koneksi, "
    SELECT venues.*, COALESCE(categories.category_name, 'Umum') AS category_name
    FROM venues
    LEFT JOIN categories ON venues.category_id = categories.category_id
    WHERE venues.seller_id = ?
    ORDER BY venues.venue_id DESC
");
if ($stmt_venues) {
    mysqli_stmt_bind_param($stmt_venues, "i", $user_id);
    mysqli_stmt_execute($stmt_venues);
    $res_venues = mysqli_stmt_get_result($stmt_venues);
    while ($res_venues && ($v_row = mysqli_fetch_assoc($res_venues))) {
        $venues_list[] = $v_row;
    }
    mysqli_stmt_close($stmt_venues);
}

// Tentukan venue aktif yang sedang dipilih oleh seller
$selected_venue_id = isset($_GET['venue_id']) ? (int)$_GET['venue_id'] : (!empty($venues_list) ? (int)$venues_list[0]['venue_id'] : 0);

$active_venue = null;
foreach ($venues_list as $vn) {
    if ((int)$vn['venue_id'] === $selected_venue_id) {
        $active_venue = $vn;
        break;
    }
}
if (!$active_venue && !empty($venues_list)) {
    $active_venue = $venues_list[0];
    $selected_venue_id = (int)$active_venue['venue_id'];
}

$venue_id_aktif   = (int)($active_venue['venue_id'] ?? 0);
$venue_name_aktif = (string)($active_venue['venue_name'] ?? 'Belum Ada Venue');
$venue_status     = (string)($active_venue['status'] ?? 'none');
$venue_price      = (int)($active_venue['price_per_hour'] ?? 0);
$venue_category   = (string)($active_venue['category_name'] ?? '-');
$venue_location   = (string)($active_venue['location'] ?? '-');
$venue_wilayah    = trim((string)($active_venue['wilayah'] ?? '')) !== ''
    ? trim((string)$active_venue['wilayah'])
    : 'Kepulauan Bangka Belitung';

// Koordinat venue aktif khusus Kepulauan Bangka Belitung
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

$venue_lat = (isset($active_venue['latitude']) && is_numeric($active_venue['latitude']) && (float)$active_venue['latitude'] != 0.0)
    ? (float)$active_venue['latitude']
    : null;
$venue_lng = (isset($active_venue['longitude']) && is_numeric($active_venue['longitude']) && (float)$active_venue['longitude'] != 0.0)
    ? (float)$active_venue['longitude']
    : null;

if ($venue_lat === null || $venue_lng === null) {
    $locLower = strtolower($venue_location . ' ' . $venue_wilayah);
    $matched  = [-2.1316, 106.1169];
    foreach ($fallback_coords as $key => $pair) {
        if (strpos($locLower, $key) !== false) {
            $matched = $pair;
            break;
        }
    }
    $venue_lat = $matched[0];
    $venue_lng = $matched[1];
}

if (!($venue_lat >= -3.45 && $venue_lat <= -1.35 && $venue_lng >= 104.95 && $venue_lng <= 108.55)) {
    $venue_lat = -2.1316;
    $venue_lng = 106.1169;
}

// Cek apakah venue aktif sudah di-ACC / aktif
$venue_status_clean = strtolower(trim($venue_status));
$is_venue_verified  = ($venue_id_aktif > 0) && in_array($venue_status_clean, ['approved', 'active', 'aktif', 'verified', 'acc'], true);

$raw_date_get = trim((string)($_GET['date'] ?? ''));
$dt_get_check = DateTime::createFromFormat('Y-m-d', $raw_date_get);
$selected_date = ($dt_get_check && $dt_get_check->format('Y-m-d') === $raw_date_get)
    ? $raw_date_get
    : date('Y-m-d');

// Ambil flash alert jika ada dari redirect PRG
$flash_alert = null;
if (!empty($_SESSION['owner_dash_flash']) && is_array($_SESSION['owner_dash_flash'])) {
    $flash_alert = $_SESSION['owner_dash_flash'];
    unset($_SESSION['owner_dash_flash']);
}

// --- AKSI TOGGLE SLOT OFFLINE (Tersedia <-> Booked) TERKONEKSI KE DETAIL.PHP ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_offline_slot'])) {
    $post_venue_id = (int)($_POST['venue_id'] ?? 0);
    $raw_post_date = trim((string)($_POST['date'] ?? ''));
    $dt_post_check = DateTime::createFromFormat('Y-m-d', $raw_post_date);
    $post_date     = ($dt_post_check && $dt_post_check->format('Y-m-d') === $raw_post_date)
        ? $raw_post_date
        : $selected_date;
    $post_slot     = trim((string)($_POST['slot_time'] ?? ''));

    $d_check_venue = null;
    $stmt_chk_v = mysqli_prepare($koneksi, "SELECT venue_id, status FROM venues WHERE venue_id = ? AND seller_id = ? LIMIT 1");
    if ($stmt_chk_v) {
        mysqli_stmt_bind_param($stmt_chk_v, "ii", $post_venue_id, $user_id);
        mysqli_stmt_execute($stmt_chk_v);
        $res_chk_v = mysqli_stmt_get_result($stmt_chk_v);
        if ($res_chk_v && ($r_cv = mysqli_fetch_assoc($res_chk_v))) {
            $d_check_venue = $r_cv;
        }
        mysqli_stmt_close($stmt_chk_v);
    }

    $post_venue_verified = $d_check_venue && in_array(strtolower(trim((string)($d_check_venue['status'] ?? ''))), ['approved', 'active', 'aktif', 'verified', 'acc'], true);

    if ($d_check_venue && !$post_venue_verified) {
        $_SESSION['owner_dash_flash'] = [
            'icon'  => 'warning',
            'title' => 'Monitor Slot Terkunci',
            'text'  => 'Status venue masih PENDING. Monitor slot lapangan baru dapat digunakan setelah di-ACC oleh Admin.'
        ];
    } elseif ($d_check_venue && $post_venue_verified && preg_match('/^(?:[01]\d|2[0-3]):00$/', $post_slot)) {
        $start_dt  = strtotime($post_date . ' ' . $post_slot . ':00');
        $end_dt    = $start_dt + 3600;
        $start_sql = date('H:i:s', $start_dt);
        $end_sql   = date('H:i:s', $end_dt);

        $offline_ids_to_clear = [];
        $has_web_booking      = false;

        $stmt_ex = mysqli_prepare($koneksi, "
            SELECT booking_id, user_id, total_price, start_time, end_time
            FROM bookings
            WHERE venue_id = ?
              AND booking_date = ?
              AND LOWER(TRIM(status)) NOT IN ('cancelled', 'canceled', 'rejected', 'batal')
              AND (? < end_time AND ? > start_time)
        ");
        if ($stmt_ex) {
            mysqli_stmt_bind_param($stmt_ex, "isss", $post_venue_id, $post_date, $start_sql, $end_sql);
            mysqli_stmt_execute($stmt_ex);
            $res_ex = mysqli_stmt_get_result($stmt_ex);
            while ($res_ex && ($ex = mysqli_fetch_assoc($res_ex))) {
                if ((int)$ex['user_id'] === $user_id && (float)$ex['total_price'] == 0.0) {
                    $offline_ids_to_clear[] = (int)$ex['booking_id'];
                } else {
                    $has_web_booking = true;
                }
            }
            mysqli_stmt_close($stmt_ex);
        }

        if ($has_web_booking) {
            $_SESSION['owner_dash_flash'] = [
                'icon'  => 'info',
                'title' => 'Terkunci (Pesanan Web)',
                'text'  => 'Slot ini berasal dari pesanan web dan tidak bisa diubah statusnya dari monitor slot. Kelola lewat Pesanan Masuk.'
            ];
        } elseif (!empty($offline_ids_to_clear)) {
            $placeholders = implode(',', array_fill(0, count($offline_ids_to_clear), '?'));
            $types = str_repeat('i', count($offline_ids_to_clear)) . 'ii';
            $params = array_merge($offline_ids_to_clear, [$post_venue_id, $user_id]);
            $stmt_del = mysqli_prepare($koneksi, "DELETE FROM bookings WHERE booking_id IN ($placeholders) AND venue_id = ? AND user_id = ?");
            if ($stmt_del) {
                mysqli_stmt_bind_param($stmt_del, $types, ...$params);
                mysqli_stmt_execute($stmt_del);
                mysqli_stmt_close($stmt_del);
            }
            $_SESSION['owner_dash_flash'] = [
                'icon'  => 'success',
                'title' => 'Slot Dibuka',
                'text'  => "Jam $post_slot kembali Tersedia di dashboard & halaman detail."
            ];
        } else {
            $stmt_ins = mysqli_prepare($koneksi, "
                INSERT INTO bookings (user_id, venue_id, booking_date, start_time, end_time, total_price, status)
                VALUES (?, ?, ?, ?, ?, 0, 'confirmed')
            ");
            if ($stmt_ins) {
                mysqli_stmt_bind_param($stmt_ins, "iisss", $user_id, $post_venue_id, $post_date, $start_sql, $end_sql);
                if (mysqli_stmt_execute($stmt_ins)) {
                    $_SESSION['owner_dash_flash'] = [
                        'icon'  => 'success',
                        'title' => 'Ditandai Booked (Offline)',
                        'text'  => "Jam $post_slot ditandai Booked dan otomatis terkunci di halaman detail."
                    ];
                }
                mysqli_stmt_close($stmt_ins);
            }
        }
    }

    header("Location: owner_dashboard.php?venue_id=$post_venue_id&date=" . urlencode($post_date));
    exit;
}

// --- FITUR NOTIFIKASI LONCENG: Hitung total pesanan pending khusus seller ini ---
$jumlah_notif_pending = 0;
$stmt_notif = mysqli_prepare($koneksi, "
    SELECT COUNT(b.booking_id) AS total_pending
    FROM bookings b
    JOIN venues v ON b.venue_id = v.venue_id
    WHERE v.seller_id = ? AND LOWER(TRIM(b.status)) = 'pending'
");
if ($stmt_notif) {
    mysqli_stmt_bind_param($stmt_notif, "i", $user_id);
    mysqli_stmt_execute($stmt_notif);
    $res_notif = mysqli_stmt_get_result($stmt_notif);
    if ($res_notif && ($notif_data = mysqli_fetch_assoc($res_notif))) {
        $jumlah_notif_pending = (int)($notif_data['total_pending'] ?? 0);
    }
    mysqli_stmt_close($stmt_notif);
}

// Jam operasional dinamis venue aktif
$operational_hours = [];
$db_hours_raw = isset($active_venue['operational_hours']) ? trim((string)$active_venue['operational_hours']) : '';

if ($db_hours_raw !== '' && strpos($db_hours_raw, '-') !== false) {
    $time_parts = explode('-', $db_hours_raw);
    if (count($time_parts) == 2) {
        $open_hour  = (int)substr(trim($time_parts[0]), 0, 2);
        $close_hour = (int)substr(trim($time_parts[1]), 0, 2);

        if ($close_hour < $open_hour) {
            $close_hour = 23;
        }

        for ($h = $open_hour; $h < $close_hour; $h++) {
            $operational_hours[] = str_pad($h, 2, '0', STR_PAD_LEFT) . ':00';
        }
    }
}

if (empty($operational_hours)) {
    $db_open_time  = isset($active_venue['open_time']) && trim((string)$active_venue['open_time']) !== '' ? strtotime($selected_date . ' ' . trim((string)$active_venue['open_time'])) : strtotime($selected_date . ' 06:00:00');
    $db_close_time = isset($active_venue['close_time']) && trim((string)$active_venue['close_time']) !== '' ? strtotime($selected_date . ' ' . trim((string)$active_venue['close_time'])) : strtotime($selected_date . ' 23:00:00');

    if (!$db_open_time) $db_open_time = strtotime($selected_date . ' 06:00:00');
    if (!$db_close_time) $db_close_time = strtotime($selected_date . ' 23:00:00');

    for ($time = $db_open_time; $time < $db_close_time; $time += 3600) {
        $operational_hours[] = date('H:00', $time);
    }
}

// AMBIL DATA BOOKING KHUSUS VENUE YANG SEDANG AKTIF (Monitor Slot Real-Time)
$booked_slots_on_date = [];
$offline_slots_on_date = [];
if ($venue_id_aktif > 0) {
    $stmt_slot = mysqli_prepare($koneksi, "SELECT * FROM bookings WHERE venue_id = ? AND booking_date = ?");
    if ($stmt_slot) {
        mysqli_stmt_bind_param($stmt_slot, "is", $venue_id_aktif, $selected_date);
        mysqli_stmt_execute($stmt_slot);
        $res_slot = mysqli_stmt_get_result($stmt_slot);
        while ($res_slot && ($row = mysqli_fetch_assoc($res_slot))) {
            $st_lower = strtolower(trim((string)$row['status']));
            $is_offline = ((int)$row['user_id'] === $user_id && (float)$row['total_price'] == 0.0);

            if (!in_array($st_lower, ['cancelled', 'canceled', 'rejected', 'batal'], true)) {
                $start_ts = strtotime($selected_date . ' ' . (string)$row['start_time']);
                $end_ts   = strtotime($selected_date . ' ' . (string)$row['end_time']);

                if ($start_ts && $end_ts && $end_ts > $start_ts) {
                    for ($t = $start_ts; $t < $end_ts; $t += 3600) {
                        $slot_key = date('H:00', $t);
                        $booked_slots_on_date[$slot_key] = $st_lower;
                        if ($is_offline) {
                            $offline_slots_on_date[$slot_key] = true;
                        }
                    }
                } elseif ($start_ts) {
                    $start_h = date('H:00', $start_ts);
                    $booked_slots_on_date[$start_h] = $st_lower;
                    if ($is_offline) {
                        $offline_slots_on_date[$start_h] = true;
                    }
                }
            }
        }
        mysqli_stmt_close($stmt_slot);
    }
}

// --- HITUNG STATISTIK & KEUANGAN (Global & Spesifik Venue Aktif) ---
$global_total_omzet = 0;
$global_total_sesi = 0;
$venue_aktif_omzet = 0;
$venue_aktif_sesi = 0;

$chart_data = [];
for ($i = 13; $i >= 0; $i--) {
    $date_key = date('Y-m-d', strtotime("-$i days"));
    $day_name = date('D', strtotime($date_key));
    $indo_days = ['Mon' => 'Sen', 'Tue' => 'Sel', 'Wed' => 'Rab', 'Thu' => 'Kam', 'Fri' => 'Jum', 'Sat' => 'Sab', 'Sun' => 'Min'];
    $day_label = $indo_days[$day_name] ?? $day_name;

    $chart_data[$date_key] = [
        'label' => $day_label . ' ' . date('d/m', strtotime($date_key)),
        'date'  => date('d M', strtotime($date_key)),
        'total' => 0
    ];
}
$max_chart_val = 1;

$stmt_rev = mysqli_prepare($koneksi, "
    SELECT b.booking_date, b.total_price, b.status, b.venue_id, v.venue_name
    FROM bookings b
    JOIN venues v ON b.venue_id = v.venue_id
    WHERE v.seller_id = ?
");
if ($stmt_rev) {
    mysqli_stmt_bind_param($stmt_rev, "i", $user_id);
    mysqli_stmt_execute($stmt_rev);
    $res_rev = mysqli_stmt_get_result($stmt_rev);
    while ($res_rev && ($rev = mysqli_fetch_assoc($res_rev))) {
        $st_rev = strtolower(trim((string)$rev['status']));
        $price_val = (float)$rev['total_price'];

        if (($st_rev === 'confirmed' || $st_rev === 'completed') && $price_val > 0) {
            $global_total_omzet += $price_val;
            $global_total_sesi++;

            if ((int)$rev['venue_id'] === $venue_id_aktif) {
                $venue_aktif_omzet += $price_val;
                $venue_aktif_sesi++;

                $b_date = date('Y-m-d', strtotime((string)$rev['booking_date']));
                if (isset($chart_data[$b_date])) {
                    $chart_data[$b_date]['total'] += $price_val;
                }
            }
        }
    }
    mysqli_stmt_close($stmt_rev);
}

foreach ($chart_data as $cd) {
    if ($cd['total'] > $max_chart_val) {
        $max_chart_val = $cd['total'];
    }
}

$komisi_rate = 0.10;
$global_net = $global_total_omzet - ($global_total_omzet * $komisi_rate);
$venue_net  = $venue_aktif_omzet - ($venue_aktif_omzet * $komisi_rate);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Store Overview & Analytics - SewaSpot Mitra</title>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" crossorigin="">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --bg-main: #F4F6F9;
            --bg-sidebar: #0F172A;
            --card-bg: #FFFFFF;
            --accent: #2563EB;
            --accent-hover: #1D4ED8;
            --text-main: #0F172A;
            --text-muted: #64748B;
            --border: #E2E8F0;
            --success: #059669;
            --warning: #D97706;
            --danger: #DC2626;
            --radius-lg: 16px;
            --radius-md: 10px;
            --shadow-card: 0 4px 20px -2px rgba(15, 23, 42, 0.05);
        }

        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Plus Jakarta Sans', sans-serif; }
        body { background-color: var(--bg-main); color: var(--text-main); display: flex; min-height: 100vh; overflow-x: hidden; }

        .sidebar {
            width: 260px; background: var(--bg-sidebar); border-right: 1px solid rgba(255,255,255,0.05);
            display: flex; flex-direction: column; justify-content: space-between; padding: 24px 18px;
            position: fixed; height: 100vh; z-index: 100; top: 0; left: 0;
        }
        .sidebar-top { display: flex; flex-direction: column; gap: 28px; }
        .logo-area { display: flex; align-items: center; gap: 10px; font-size: 18px; font-weight: 800; color: #FFFFFF; text-decoration: none; padding-left: 6px; }
        .logo-area span { background: rgba(37, 99, 235, 0.2); color: #60A5FA; padding: 6px; border-radius: 10px; }

        .menu-category { font-size: 10.5px; font-weight: 800; color: #64748B; text-transform: uppercase; letter-spacing: 0.8px; margin-bottom: 8px; padding-left: 10px; }
        .sidebar-menu { display: flex; flex-direction: column; gap: 4px; list-style: none; }
        .menu-link {
            display: flex; align-items: center; gap: 12px; padding: 11px 14px; border-radius: var(--radius-md);
            color: #94A3B8; font-size: 13.5px; font-weight: 700; text-decoration: none; transition: 0.2s;
        }
        .menu-link:hover, .menu-link.active { background: rgba(37, 99, 235, 0.15); color: #60A5FA; }

        .sidebar-bottom { display: flex; flex-direction: column; gap: 12px; padding-top: 16px; border-top: 1px solid rgba(255,255,255,0.08); }
        .btn-logout-sidebar {
            display: flex; align-items: center; gap: 10px; padding: 11px 14px; border-radius: var(--radius-md);
            background: rgba(239, 68, 68, 0.1); color: #F87171; text-decoration: none; font-size: 13px; font-weight: 700; transition: 0.2s;
        }
        .btn-logout-sidebar:hover { background: rgba(239, 68, 68, 0.2); }

        .main-wrapper { margin-left: 260px; flex: 1; padding: 32px 40px; display: flex; flex-direction: column; gap: 24px; width: calc(100% - 260px); }

        .top-header { display: flex; justify-content: space-between; align-items: center; padding-bottom: 16px; border-bottom: 1px solid var(--border); }
        .header-title h1 { font-size: 22px; font-weight: 800; letter-spacing: -0.5px; }
        .header-title p { font-size: 13px; color: var(--text-muted); margin-top: 2px; }

        .header-right { display: flex; align-items: center; gap: 14px; }

        .notification-bell-btn {
            position: relative;
            background: var(--card-bg);
            border: 1px solid var(--border);
            width: 40px;
            height: 40px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 16px;
            text-decoration: none;
            box-shadow: 0 2px 5px rgba(0,0,0,0.02);
            transition: 0.2s;
        }
        .notification-bell-btn:hover { background: #F8FAFC; border-color: var(--accent); }
        .notification-badge {
            position: absolute;
            top: -2px;
            right: -2px;
            background: var(--danger);
            color: white;
            font-size: 10px;
            font-weight: 800;
            padding: 2px 6px;
            border-radius: 10px;
            border: 2px solid var(--card-bg);
            animation: pulseBadge 1.5s infinite;
        }
        @keyframes pulseBadge {
            0% { transform: scale(1); }
            50% { transform: scale(1.1); }
            100% { transform: scale(1); }
        }

        .btn-website-main {
            background: var(--card-bg); border: 1px solid var(--border); color: var(--text-main);
            padding: 9px 16px; border-radius: 10px; font-size: 13px; font-weight: 700; text-decoration: none;
            box-shadow: 0 2px 5px rgba(0,0,0,0.02); transition: 0.2s; display: inline-flex; align-items: center; gap: 6px;
        }
        .btn-website-main:hover { background: #F8FAFC; border-color: var(--accent); color: var(--accent); }

        .user-pill { display: flex; align-items: center; gap: 10px; background: var(--card-bg); border: 1px solid var(--border); padding: 6px 14px 6px 6px; border-radius: 30px; }
        .user-avatar-sm { width: 32px; height: 32px; background: var(--accent); color: white; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-weight: 800; font-size: 13px; }

        .venue-selector-bar {
            background: var(--card-bg); border: 1px solid var(--border); border-radius: var(--radius-lg);
            padding: 16px 20px; display: flex; justify-content: space-between; align-items: center; box-shadow: var(--shadow-card);
        }
        .venue-tabs { display: flex; gap: 8px; overflow-x: auto; flex-wrap: wrap; }
        .venue-tab-btn {
            padding: 8px 16px; border-radius: 10px; font-size: 13px; font-weight: 700; text-decoration: none;
            border: 1px solid var(--border); background: #F8FAFC; color: var(--text-muted); transition: 0.2s;
            display: inline-flex; align-items: center; gap: 6px;
        }
        .venue-tab-btn.active { background: var(--accent); color: white; border-color: var(--accent); }
        .venue-tab-btn:hover:not(.active) { background: #EDF2F7; color: var(--text-main); }

        .metrics-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 20px; }
        .metric-card {
            background: var(--card-bg); border: 1px solid var(--border); border-radius: var(--radius-lg);
            padding: 22px; box-shadow: var(--shadow-card); display: flex; flex-direction: column; justify-content: space-between;
        }
        .metric-card-top { display: flex; justify-content: space-between; align-items: flex-start; }
        .metric-title { font-size: 11px; font-weight: 800; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.5px; }
        .metric-icon-box { width: 36px; height: 36px; background: #F1F5F9; border-radius: 10px; display: flex; align-items: center; justify-content: center; font-size: 16px; color: var(--accent); }
        .metric-value { font-size: 22px; font-weight: 800; color: var(--text-main); margin-top: 10px; letter-spacing: -0.5px; }
        .metric-desc { font-size: 11.5px; color: var(--text-muted); margin-top: 6px; display: flex; align-items: center; gap: 4px; font-weight: 600; }

        .analytics-main-grid { display: grid; grid-template-columns: 1fr 420px; gap: 20px; align-items: start; }
        .card-box {
            background: var(--card-bg); border: 1px solid var(--border); border-radius: var(--radius-lg);
            padding: 24px; box-shadow: var(--shadow-card); display: flex; flex-direction: column; gap: 16px;
        }
        .card-header-flex { display: flex; justify-content: space-between; align-items: center; }
        .card-title { font-size: 15px; font-weight: 800; color: var(--text-main); display: flex; align-items: center; gap: 8px; }

        #ownerVenueMap {
            width: 100%;
            height: 220px;
            border-radius: 12px;
            border: 1px solid var(--border);
            margin-top: 10px;
            z-index: 1;
        }
        .venue-map-footer {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;
            font-size: 11.5px;
            color: var(--text-muted);
            margin-top: 8px;
        }
        .btn-route-owner {
            display: inline-block;
            text-decoration: none;
            background: #eff6ff;
            color: var(--accent);
            border: 1px solid #bfdbfe;
            padding: 5px 11px;
            border-radius: 8px;
            font-weight: 700;
            font-size: 11.5px;
        }
        .btn-route-owner:hover { background: var(--accent); color: #ffffff; }

        .slot-lock-banner {
            background: #FFFBEB; border: 1px solid #FDE68A; color: #B45309;
            padding: 10px 12px; border-radius: 10px; font-size: 12px; font-weight: 700; line-height: 1.45;
        }
        .slot-grid-container { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; margin-top: 10px; max-height: 380px; overflow-y: auto; padding-right: 4px; }
        .slot-grid-container.monitor-locked { opacity: 0.55; pointer-events: none; user-select: none; }
        .slot-btn {
            width: 100%; background: #F8FAFC; border: 1px solid var(--border); border-radius: 10px; padding: 12px 10px;
            text-align: center; display: flex; flex-direction: column; gap: 4px; transition: 0.2s; cursor: pointer;
        }
        .slot-btn:hover:not(:disabled) { transform: translateY(-1px); filter: brightness(0.98); }
        .slot-btn:disabled { cursor: not-allowed; opacity: 0.85; }
        .slot-time { font-size: 13.5px; font-weight: 800; color: var(--text-main); }
        .slot-status { font-size: 11px; font-weight: 700; }
        .slot-sub { font-size: 9.5px; font-weight: 600; color: var(--text-muted); }

        .slot-btn.available { background: #ECFDF5; border-color: #A7F3D0; }
        .slot-btn.available .slot-status { color: #059669; }

        .slot-btn.booked { background: #FEF2F2; border-color: #FECACA; }
        .slot-btn.booked .slot-status { color: #DC2626; }

        .slot-btn.pending { background: #FEF3C7; border-color: #FDE68A; }
        .slot-btn.pending .slot-status { color: #D97706; }

        .analytics-section {
            background: var(--card-bg); border: 1px solid var(--border); border-radius: var(--radius-lg);
            padding: 24px; box-shadow: var(--shadow-card); display: flex; flex-direction: column; gap: 16px; height: 100%; justify-content: space-between;
        }
        .chart-container { display: flex; align-items: flex-end; justify-content: space-between; height: 180px; padding-top: 10px; border-bottom: 1px solid var(--border); gap: 6px; overflow-x: auto; }
        .chart-col { flex: 1; min-width: 32px; display: flex; flex-direction: column; align-items: center; gap: 6px; height: 100%; justify-content: flex-end; position: relative; }
        .chart-bar { width: 100%; max-width: 22px; background: linear-gradient(180deg, #3B82F6 0%, #1D4ED8 100%); border-radius: 6px 6px 0 0; transition: height 0.4s; }
        .chart-bar.empty { background: #E2E8F0; min-height: 4px; }
        .chart-lbl { font-size: 9.5px; color: var(--text-muted); font-weight: 700; white-space: nowrap; }

        @media (max-width: 1100px) {
            .sidebar { width: 70px; padding: 20px 8px; }
            .sidebar .logo-area span:not(:first-child), .sidebar .menu-link span:not(:first-child), .sidebar .sidebar-text { display: none; }
            .main-wrapper { margin-left: 70px; width: calc(100% - 70px); padding: 20px; }
            .analytics-main-grid { grid-template-columns: 1fr; }
            .metrics-grid { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>

    <aside class="sidebar">
        <div class="sidebar-top">
            <a href="owner_dashboard.php" class="logo-area">
                <span>🏟️</span>
                <span class="sidebar-text">SewaSpot Mitra</span>
            </a>
            <div>
                <div class="menu-category">Menu Utama</div>
                <ul class="sidebar-menu">
                    <li><a href="owner_dashboard.php" class="menu-link active"><span>📊</span><span>Store Overview</span></a></li>
                    <li><a href="owner_orders.php" class="menu-link"><span>📥</span><span>Pesanan Masuk</span></a></li>
                    <li><a href="mitra.php" class="menu-link"><span>➕</span><span>Tambah Venue</span></a></li>
                </ul>
            </div>
        </div>
        <div class="sidebar-bottom">
            <a href="logout.php" class="btn-logout-sidebar">
                <span>🚪</span><span class="sidebar-text">Keluar</span>
            </a>
        </div>
    </aside>

    <div class="main-wrapper">

        <header class="top-header">
            <div class="header-title">
                <h1>Store Overview & Slot Monitor</h1>
                <p>Kelola dan pantau performa lapangan secara mandiri dan real-time per venue.</p>
            </div>
            <div class="header-right">
                <a href="owner_orders.php?status=pending" class="notification-bell-btn" title="Pesanan Menunggu ACC">
                    🔔
                    <?php if ($jumlah_notif_pending > 0): ?>
                        <span class="notification-badge"><?= $jumlah_notif_pending; ?></span>
                    <?php endif; ?>
                </a>

                <a href="index.php" target="_blank" rel="noopener noreferrer" class="btn-website-main">
                    Lihat Website Utama &nearr;
                </a>
                <div class="user-pill">
                    <div class="user-avatar-sm"><?= strtoupper(substr((string)($owner_profile['name'] ?? 'M'), 0, 1)); ?></div>
                    <span style="font-size: 13px; font-weight: 700;"><?= htmlspecialchars((string)($owner_profile['name'] ?? 'Mitra')); ?></span>
                </div>
            </div>
        </header>

        <?php if (!empty($venues_list)): ?>
        <div class="venue-selector-bar">
            <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
                <span style="font-size: 13px; font-weight: 800; color: var(--text-muted);">Pilih Venue Aktif:</span>
                <div class="venue-tabs">
                    <?php foreach ($venues_list as $vn): ?>
                        <a href="owner_dashboard.php?venue_id=<?= (int)$vn['venue_id']; ?>&date=<?= urlencode($selected_date); ?>" class="venue-tab-btn <?= ((int)$vn['venue_id'] === $venue_id_aktif) ? 'active' : ''; ?>">
                            🏟️ <?= htmlspecialchars((string)$vn['venue_name']); ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- Kartu Statistik -->
        <div class="metrics-grid">
            <div class="metric-card">
                <div class="metric-card-top">
                    <div>
                        <div class="metric-title">Pendapatan Bersih (<?= htmlspecialchars($venue_name_aktif); ?>)</div>
                        <div class="metric-value" style="color: var(--success);">Rp <?= number_format($venue_net, 0, ',', '.'); ?></div>
                    </div>
                    <div class="metric-icon-box">💰</div>
                </div>
                <div class="metric-desc">
                    <span style="color: var(--success);">● Omzet terkonfirmasi</span> (Rp <?= number_format($venue_aktif_omzet, 0, ',', '.'); ?>)
                </div>
            </div>

            <div class="metric-card">
                <div class="metric-card-top">
                    <div>
                        <div class="metric-title">Total Sesi Venue Ini</div>
                        <div class="metric-value"><?= $venue_aktif_sesi; ?> Sesi</div>
                    </div>
                    <div class="metric-icon-box">📅</div>
                </div>
                <div class="metric-desc">
                    <span>Terhitung dari pesanan ter-ACC</span>
                </div>
            </div>

            <div class="metric-card">
                <div class="metric-card-top">
                    <div>
                        <div class="metric-title">Akumulasi Global Semua Venue</div>
                        <div class="metric-value" style="color: var(--accent);">Rp <?= number_format($global_net, 0, ',', '.'); ?></div>
                    </div>
                    <div class="metric-icon-box" style="color: var(--accent);">📈</div>
                </div>
                <div class="metric-desc">
                    <span>Total bersih seluruh lapangan ter-ACC</span>
                </div>
            </div>
        </div>

        <!-- Baris 1: Informasi Operasional, Peta Lapangan & Monitor Slot Berdasarkan Venue Aktif -->
        <div class="analytics-main-grid">

            <div class="card-box" style="justify-content: space-between; height: 100%;">
                <div>
                    <div class="card-header-flex" style="margin-bottom: 16px;">
                        <div class="card-title"><span>📋</span> Informasi & Peta Lapangan</div>
                        <span style="font-size: 12px; color: var(--accent); font-weight: 800;"><?= htmlspecialchars($venue_name_aktif); ?></span>
                    </div>
                    <div style="display: flex; flex-direction: column; gap: 10px; font-size: 13.5px; color: var(--text-muted); border-bottom: 1px solid var(--border); padding-bottom: 14px; margin-bottom: 14px;">
                        <div>📍 <b>Lokasi:</b> <?= htmlspecialchars($venue_location); ?> (<?= htmlspecialchars($venue_wilayah); ?>)</div>
                        <div>🏷️ <b>Kategori:</b> <?= htmlspecialchars($venue_category); ?></div>
                        <div>💳 <b>Tarif Dasar:</b> <b style="color: var(--accent);">Rp <?= number_format($venue_price, 0, ',', '.'); ?> / jam</b></div>
                        <div>📌 <b>Status Verifikasi:</b> <span style="color: <?= $is_venue_verified ? 'var(--success)' : 'var(--warning)'; ?>; font-weight: 700; text-transform: uppercase;"><?= htmlspecialchars($venue_status); ?></span></div>
                    </div>

                    <?php if ($venue_id_aktif > 0): ?>
                        <div style="font-size: 12.5px; font-weight: 800; color: var(--text-main);">🗺️ Peta Titik Lapangan (Kep. Bangka Belitung)</div>
                        <div id="ownerVenueMap"></div>
                        <div class="venue-map-footer">
                            <span>Koordinat: <b><?= number_format($venue_lat, 6); ?>, <?= number_format($venue_lng, 6); ?></b></span>
                            <div style="display: flex; gap: 8px; align-items: center;">
                                <a href="detail.php?id=<?= $venue_id_aktif; ?>" target="_blank" rel="noopener noreferrer" class="btn-route-owner">Buka Detail</a>
                                <a href="https://www.google.com/maps/dir/?api=1&destination=<?= rawurlencode($venue_lat . ',' . $venue_lng); ?>" target="_blank" rel="noopener noreferrer" class="btn-route-owner">🧭 Arah Rute</a>
                            </div>
                        </div>
                    <?php else: ?>
                        <div style="display: flex; flex-direction: column; gap: 8px; font-size: 13px; color: var(--text-muted);">
                            <div>🏟️ <b>Total Lapangan Anda:</b> <span style="color: var(--text-main); font-weight: 700;"><?= count($venues_list); ?> Unit</span></div>
                            <div>📊 <b>Sistem Isolasi Data:</b> <span style="color: var(--success); font-weight: 700;">Aktif (Terpisah per Venue)</span></div>
                        </div>
                    <?php endif; ?>
                </div>
                <div style="background: #F8FAFC; padding: 12px; border-radius: 8px; border: 1px solid var(--border); font-size: 11.5px; line-height: 1.5; margin-top: 14px;">
                    Klik slot <b>Tersedia</b> untuk mengunci jam sebagai <b>Booked (Offline)</b> agar otomatis terkunci di halaman detail; klik lagi blokir offline untuk membukanya. Pesanan dari web tidak bisa diubah lewat monitor slot dan otomatis masuk ke pendapatan saat di-ACC.
                </div>
            </div>

            <div class="card-box">
                <div class="card-header-flex">
                    <div class="card-title"><span>⏰</span> Monitor Slot Lapangan</div>
                </div>

                <?php if (!$is_venue_verified): ?>
                <div class="slot-lock-banner">
                    🔒 Monitor slot dikunci karena venue masih berstatus <b><?= htmlspecialchars(strtoupper($venue_status)); ?></b>. Akan otomatis bisa diklik setelah di-ACC oleh Admin.
                </div>
                <?php endif; ?>

                <form method="GET" action="owner_dashboard.php" style="display: flex; gap: 8px; align-items: center;">
                    <input type="hidden" name="venue_id" value="<?= $selected_venue_id; ?>">
                    <input type="date" name="date" value="<?= htmlspecialchars($selected_date); ?>" <?= !$is_venue_verified ? 'disabled' : ''; ?> style="flex: 1; padding: 9px 12px; border: 1px solid var(--border); border-radius: 8px; font-size: 13px; font-weight: 600; outline: none; <?= !$is_venue_verified ? 'opacity: 0.55; cursor: not-allowed;' : ''; ?>" onchange="this.form.submit()">
                </form>

                <div class="slot-grid-container <?= !$is_venue_verified ? 'monitor-locked' : ''; ?>">
                    <?php foreach ($operational_hours as $time_slot):
                        $status_slot = $booked_slots_on_date[$time_slot] ?? null;
                        $is_offline  = !empty($offline_slots_on_date[$time_slot]);

                        if (!$is_venue_verified) {
                            $box_class     = 'available';
                            $status_text   = 'Terkunci (Pending)';
                            $sub_text      = 'Menunggu ACC Admin';
                            $disabled_attr = 'disabled';
                        } elseif (in_array($status_slot, ['confirmed', 'completed'], true)) {
                            $box_class     = 'booked';
                            $status_text   = $is_offline ? 'Booked (Offline)' : 'Sudah Booked';
                            $sub_text      = $is_offline ? 'Klik utk buka' : 'Pesanan web';
                            $disabled_attr = $is_offline ? '' : 'disabled';
                        } elseif ($status_slot === 'pending') {
                            $box_class     = 'pending';
                            $status_text   = 'Menunggu ACC';
                            $sub_text      = 'Pesanan web';
                            $disabled_attr = 'disabled';
                        } else {
                            $box_class     = 'available';
                            $status_text   = 'Tersedia';
                            $sub_text      = 'Klik utk Booked';
                            $disabled_attr = '';
                        }
                    ?>
                        <form method="POST" action="owner_dashboard.php?venue_id=<?= $venue_id_aktif; ?>&date=<?= urlencode($selected_date); ?>">
                            <input type="hidden" name="toggle_offline_slot" value="1">
                            <input type="hidden" name="venue_id" value="<?= $venue_id_aktif; ?>">
                            <input type="hidden" name="date" value="<?= htmlspecialchars($selected_date); ?>">
                            <input type="hidden" name="slot_time" value="<?= htmlspecialchars($time_slot); ?>">
                            <button type="submit" class="slot-btn <?= $box_class; ?>" <?= $disabled_attr; ?> title="<?= htmlspecialchars($status_text . ' - ' . $sub_text); ?>">
                                <span class="slot-time"><?= htmlspecialchars($time_slot); ?></span>
                                <span class="slot-status"><?= htmlspecialchars($status_text); ?></span>
                                <span class="slot-sub"><?= htmlspecialchars($sub_text); ?></span>
                            </button>
                        </form>
                    <?php endforeach; ?>
                </div>
            </div>

        </div>

        <!-- Baris 2: Grafik Pendapatan Diperpanjang 14 Hari & Tombol Kelola Pesanan -->
        <div class="analytics-main-grid">
            <div class="analytics-section">
                <div class="card-header-flex">
                    <div class="card-title"><span>📈</span> Grafik Pendapatan (<?= htmlspecialchars($venue_name_aktif); ?>)</div>
                    <span style="font-size: 12px; color: var(--text-muted); font-weight: 700;">14 Hari Terakhir</span>
                </div>
                <div class="chart-container">
                    <?php foreach ($chart_data as $cd):
                        $h_pct = ($cd['total'] > 0) ? max(15, round(($cd['total'] / $max_chart_val) * 100)) : 0;
                        $is_empty = ($cd['total'] == 0);
                    ?>
                        <div class="chart-col" title="<?= htmlspecialchars($cd['date']); ?>: Rp <?= number_format($cd['total'], 0, ',', '.'); ?>">
                            <div class="chart-bar <?= $is_empty ? 'empty' : ''; ?>" style="height: <?= $h_pct; ?>%;"></div>
                            <span class="chart-lbl"><?= htmlspecialchars($cd['label']); ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div style="display: flex; justify-content: space-between; align-items: center; font-size: 12px; color: var(--text-muted);">
                    <span>* Riwayat grafik diperpanjang hingga 2 minggu ke belakang.</span>
                    <span>Omzet Venue Ini: <b style="color: var(--success);">Rp <?= number_format($venue_aktif_omzet, 0, ',', '.'); ?></b></span>
                </div>
            </div>

            <div class="card-box" style="justify-content: center; align-items: center; text-align: center; height: 100%; gap: 18px; background: linear-gradient(135deg, #EFF6FF 0%, #DBEAFE 100%); border-color: #BFDBFE;">
                <div style="font-size: 36px;">📥</div>
                <div>
                    <div style="font-size: 16px; font-weight: 800; color: var(--text-main); margin-bottom: 4px;">Punya Pesanan Baru Masuk?</div>
                    <div style="font-size: 12.5px; color: var(--text-muted);">Segera periksa dan setujui pesanan pelanggan agar pendapatan sah masuk ke laporan Anda.</div>
                </div>
                <a href="owner_orders.php" style="background: var(--accent); color: white; padding: 12px 24px; border-radius: 10px; font-size: 13.5px; font-weight: 700; text-decoration: none; transition: 0.2s; box-shadow: 0 4px 12px rgba(37,99,235,0.2);">
                    Kelola Pesanan Masuk &rarr;
                </a>
            </div>
        </div>

    </div>

    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" crossorigin=""></script>
    <script>
        (function initOwnerVenueMap() {
            const mapEl = document.getElementById('ownerVenueMap');
            if (!mapEl || typeof L === 'undefined') return;

            try {
                const vLat = <?= json_encode($venue_lat); ?>;
                const vLng = <?= json_encode($venue_lng); ?>;
                const vName = <?= json_encode($venue_name_aktif); ?>;
                const vWilayah = <?= json_encode($venue_wilayah); ?>;

                const babelBounds = L.latLngBounds([-3.45, 104.95], [-1.35, 108.55]);
                const oMap = L.map('ownerVenueMap', {
                    center: [vLat, vLng],
                    zoom: 14,
                    minZoom: 7,
                    maxZoom: 18,
                    maxBounds: babelBounds,
                    maxBoundsViscosity: 0.85
                });

                L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                    attribution: '&copy; OpenStreetMap contributors'
                }).addTo(oMap);

                L.marker([vLat, vLng]).addTo(oMap)
                    .bindPopup(`<b>${vName}</b><br><small>${vWilayah}</small><br><small>${vLat.toFixed(6)}, ${vLng.toFixed(6)}</small>`)
                    .openPopup();
            } catch (err) {
                console.error('Owner map init error:', err);
            }
        })();
    </script>

    <?php if ($flash_alert): ?>
    <script>
        Swal.fire({
            icon: <?= json_encode($flash_alert['icon']); ?>,
            title: <?= json_encode($flash_alert['title']); ?>,
            text: <?= json_encode($flash_alert['text']); ?>,
            timer: 1800,
            showConfirmButton: false
        });
    </script>
    <?php endif; ?>
</body>
</html>