<?php
session_start();
require 'koneksi.php';

// Pastikan user sudah login
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

// Blokir akun ber-role seller dan admin agar tidak bisa melakukan checkout lapangan
$current_role = strtolower(trim((string)($_SESSION['role'] ?? '')));
if (in_array($current_role, ['seller', 'admin'], true)) {
    $redirect_url = ($current_role === 'admin') ? 'admin/admin_venues.php' : 'owner_dashboard.php';
    echo "<script>alert('Akun Seller/Admin tidak diizinkan melakukan checkout lapangan. Gunakan akun pelanggan.'); window.location.href=" . json_encode($redirect_url) . ";</script>";
    exit;
}

// 1. CEK APAKAH ADA PENDING BOOKING DI SESSION
if (!isset($_SESSION['pending_booking']) || empty($_SESSION['pending_booking']) || !is_array($_SESSION['pending_booking'])) {
    echo "<script>alert('Tidak ada data pesanan aktif! Silakan pilih lokasi lapangan terlebih dahulu.'); window.location='index.php';</script>";
    exit;
}

$user_id  = (int)$_SESSION['user_id'];
$pending  = $_SESSION['pending_booking'];
$venue_id = (int)($pending['venue_id'] ?? 0);

$raw_b_date = trim((string)($pending['booking_date'] ?? ''));
$dt_b_check = DateTime::createFromFormat('Y-m-d', $raw_b_date);
$valid_b_date = ($dt_b_check && $dt_b_check->format('Y-m-d') === $raw_b_date && $raw_b_date >= date('Y-m-d'))
    ? $raw_b_date
    : '';

if ($venue_id <= 0 || $valid_b_date === '' || empty($pending['start_time']) || empty($pending['end_time'])) {
    unset($_SESSION['pending_booking']);
    echo "<script>alert('Data jadwal pemesanan tidak lengkap. Silakan pilih jadwal ulang.'); window.location='index.php';</script>";
    exit;
}

// Ambil data user secara aman dengan prepared statement
$d_user = [];
$stmt_user = mysqli_prepare($koneksi, "SELECT * FROM users WHERE user_id = ? LIMIT 1");
if ($stmt_user) {
    mysqli_stmt_bind_param($stmt_user, "i", $user_id);
    mysqli_stmt_execute($stmt_user);
    $res_user = mysqli_stmt_get_result($stmt_user);
    if ($res_user && ($row_u = mysqli_fetch_assoc($res_user))) {
        $d_user = $row_u;
    }
    mysqli_stmt_close($stmt_user);
}

$user_points = 0;
if (isset($d_user['points'])) {
    $user_points = max(0, (int)$d_user['points']);
} elseif (isset($d_user['point'])) {
    $user_points = max(0, (int)$d_user['point']);
} elseif (isset($d_user['poin'])) {
    $user_points = max(0, (int)$d_user['poin']);
}

// Ambil data venue secara aman dengan prepared statement
$venue = null;
$stmt_venue = mysqli_prepare($koneksi, "SELECT * FROM venues WHERE venue_id = ? LIMIT 1");
if ($stmt_venue) {
    mysqli_stmt_bind_param($stmt_venue, "i", $venue_id);
    mysqli_stmt_execute($stmt_venue);
    $res_venue = mysqli_stmt_get_result($stmt_venue);
    if ($res_venue && ($row_v = mysqli_fetch_assoc($res_venue))) {
        $venue = $row_v;
    }
    mysqli_stmt_close($stmt_venue);
}

if (!$venue) {
    unset($_SESSION['pending_booking']);
    echo "<script>alert('Lokasi lapangan tidak ditemukan!'); window.location='index.php';</script>";
    exit;
}

$venue_status = strtolower(trim((string)($venue['status'] ?? 'active')));
$allowed_venue_statuses = ['active', 'aktif', 'approved', 'verified', 'acc'];
if ($venue_status !== '' && !in_array($venue_status, $allowed_venue_statuses, true)) {
    unset($_SESSION['pending_booking']);
    echo "<script>alert('Lapangan saat ini tidak aktif untuk pemesanan.'); window.location='index.php';</script>";
    exit;
}

$harga_per_jam    = max(0, (int)($venue['price_per_hour'] ?? 0));
$durasi           = max(1, min(6, (int)($pending['duration'] ?? 1)));
$base_total_price = $harga_per_jam * $durasi;

$booking_date_raw = $valid_b_date;
$start_ts         = strtotime($booking_date_raw . ' ' . (string)$pending['start_time']);
$end_ts           = strtotime($booking_date_raw . ' ' . (string)$pending['end_time']);
if (!$start_ts || !$end_ts || $end_ts <= $start_ts) {
    unset($_SESSION['pending_booking']);
    echo "<script>alert('Rentang jam pemesanan tidak valid. Silakan pilih jadwal ulang.'); window.location='detail.php?id=$venue_id&date=" . urlencode($booking_date_raw) . "';</script>";
    exit;
}

$start_time_clean = date('H:i', $start_ts);
$end_time_clean   = date('H:i', $end_ts);
$start_time_full  = $start_time_clean . ':00';
$end_time_full    = $end_time_clean . ':00';

$tanggal_main_formatted = date('d F Y', strtotime($booking_date_raw));
$nama_pemesan_clean = ucwords(strtolower((string)($_SESSION['name'] ?? ($d_user['name'] ?? 'Pelanggan'))));

// Info geospasial lapangan (wilayah & koordinat Babel)
$wilayah_venue = trim((string)($venue['wilayah'] ?? '')) !== ''
    ? trim((string)$venue['wilayah'])
    : 'Kepulauan Bangka Belitung';
$has_coords = (
    isset($venue['latitude'], $venue['longitude']) &&
    is_numeric($venue['latitude']) &&
    is_numeric($venue['longitude']) &&
    (float)$venue['latitude'] != 0.0 &&
    (float)$venue['longitude'] != 0.0
);
$coord_text = $has_coords
    ? number_format((float)$venue['latitude'], 6) . ', ' . number_format((float)$venue['longitude'], 6)
    : 'Titik koordinat Babel tersimpan';

// 2. KETIKA TOMBOL DIKLIK: Cek ulang bentrok jadwal, proses penukaran poin & lanjut ke payment.php
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['proceed_to_payment'])) {
    $has_conflict = false;
    $stmt_conflict = mysqli_prepare(
        $koneksi,
        "SELECT booking_id
         FROM bookings
         WHERE venue_id = ?
           AND booking_date = ?
           AND LOWER(TRIM(status)) NOT IN ('cancelled', 'canceled', 'rejected', 'batal', 'expired')
           AND (? < end_time AND ? > start_time)
         LIMIT 1"
    );
    if ($stmt_conflict) {
        mysqli_stmt_bind_param($stmt_conflict, "isss", $venue_id, $booking_date_raw, $start_time_full, $end_time_full);
        mysqli_stmt_execute($stmt_conflict);
        $res_conflict = mysqli_stmt_get_result($stmt_conflict);
        if ($res_conflict && mysqli_num_rows($res_conflict) > 0) {
            $has_conflict = true;
        }
        mysqli_stmt_close($stmt_conflict);
    }

    if ($has_conflict) {
        unset($_SESSION['pending_booking']);
        echo "<script>alert('Jadwal pada tanggal dan jam tersebut baru saja terisi oleh pemesanan lain. Silakan pilih jadwal lain.'); window.location='detail.php?id=$venue_id&date=" . urlencode($booking_date_raw) . "';</script>";
        exit;
    }

    $discount_amount  = 0;
    $points_to_deduct = 0;

    if (isset($_POST['use_loyalty_points']) && $_POST['use_loyalty_points'] === '1' && $user_points > 0 && $base_total_price > 0) {
        $potential_discount = $user_points * 1000;
        $discount_amount    = min($potential_discount, $base_total_price);
        $points_to_deduct   = (int)ceil($discount_amount / 1000);
    }

    $final_total_price = max(0, $base_total_price - $discount_amount);
    $allowed_methods   = ['qris', 'gopay', 'va_bca', 'va_briva', 'va_lainnya', 'minimarket'];
    $req_method        = strtolower(trim((string)($_POST['payment_method'] ?? 'qris')));
    $clean_method      = in_array($req_method, $allowed_methods, true) ? $req_method : 'qris';

    $_SESSION['pending_booking'] = [
        'venue_id'          => $venue_id,
        'booking_date'      => $booking_date_raw,
        'start_time'        => $start_time_full,
        'end_time'          => $end_time_full,
        'duration'          => $durasi,
        'total_price'       => $base_total_price,
        'payment_method'    => $clean_method,
        'discount_amount'   => $discount_amount,
        'points_to_deduct'  => $points_to_deduct,
        'final_total_price' => $final_total_price,
    ];

    header("Location: payment.php");
    exit;
}

function resolveCheckoutVenueImage($rawImage): string {
    $fallback = 'https://images.unsplash.com/photo-1529900748604-07564a13e7d6?auto=format&fit=crop&w=600&q=80';
    $img = trim((string)$rawImage);
    if ($img === '') {
        return $fallback;
    }
    if (preg_match('#^(https?://|data:image/)#i', $img)) {
        return $img;
    }
    $clean = ltrim(str_replace('\\', '/', $img), '/');
    while (strpos($clean, '../') === 0) {
        $clean = substr($clean, 3);
    }

    $candidates = [
        $clean,
        'uploads/' . $clean,
        'uploads/venues/' . $clean,
        'image/' . $clean,
        'img/' . $clean,
    ];
    foreach ($candidates as $cand) {
        if ($cand !== '' && file_exists(__DIR__ . '/' . $cand)) {
            return $cand;
        }
    }
    return $fallback;
}

$img          = resolveCheckoutVenueImage($venue['image'] ?? '');
$fallback_img = 'https://images.unsplash.com/photo-1529900748604-07564a13e7d6?auto=format&fit=crop&w=600&q=80';
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Checkout Jadwal - SewaSpot Geo Babel</title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --primary: #0F172A;
            --primary-light: #1E293B;
            --accent: #2563EB;
            --accent-hover: #1D4ED8;
            --success: #059669;
            --bg-body: #F8FAFC;
            --card-bg: #FFFFFF;
            --text-main: #0F172A;
            --text-muted: #64748B;
            --border: #E2E8F0;
            --radius-lg: 20px;
            --radius-md: 14px;
            --shadow-enterprise: 0 15px 35px -5px rgba(15, 23, 42, 0.06), 0 5px 15px -5px rgba(15, 23, 42, 0.03);
        }

        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Plus Jakarta Sans', sans-serif; }
        body { background-color: var(--bg-body); color: var(--text-main); line-height: 1.6; padding-bottom: 80px; }

        .navbar {
            background: rgba(255, 255, 255, 0.95); backdrop-filter: blur(12px);
            border-bottom: 1px solid var(--border); padding: 16px 8%;
            display: flex; justify-content: space-between; align-items: center;
            position: sticky; top: 0; z-index: 1000; box-shadow: 0 4px 20px rgba(0,0,0,0.02);
        }
        .logo { font-size: 22px; font-weight: 800; color: var(--accent); text-decoration: none; display: flex; align-items: center; gap: 8px; letter-spacing: -0.5px; }
        .nav-menu { display: flex; gap: 32px; align-items: center; list-style: none; }
        .nav-menu a { text-decoration: none; color: var(--text-muted); font-weight: 600; font-size: 14.5px; transition: color 0.2s; }
        .nav-menu a:hover { color: var(--accent); }
        .user-area { display: flex; align-items: center; gap: 16px; }
        .user-greeting { font-size: 14px; font-weight: 700; color: var(--primary); }
        .btn-logout { background: #FEF2F2; color: #DC2626; border: 1px solid #FEE2E2; padding: 8px 16px; border-radius: 10px; text-decoration: none; font-size: 13.5px; font-weight: 700; transition: all 0.2s; }
        .btn-logout:hover { background: #DC2626; color: #FFFFFF; }

        .checkout-hero {
            background: linear-gradient(135deg, #0F172A 0%, #1E293B 100%);
            color: white; padding: 28px 8% 35px 8%; position: relative;
        }
        .btn-back-hero {
            display: inline-flex; align-items: center; gap: 8px;
            background: rgba(255, 255, 255, 0.1); border: 1px solid rgba(255, 255, 255, 0.2);
            padding: 9px 18px; border-radius: 30px; font-size: 13.5px; font-weight: 700;
            color: #FFFFFF; text-decoration: none; transition: all 0.2s ease;
            box-shadow: 0 4px 15px rgba(0,0,0,0.1);
        }
        .btn-back-hero:hover { background: var(--accent); border-color: var(--accent); transform: translateY(-2px); }

        .checkout-container {
            max-width: 1200px; margin: -25px auto 0 auto; padding: 0 24px; position: relative; z-index: 10;
        }

        .checkout-form-grid {
            display: grid; grid-template-columns: 1fr 440px; gap: 32px; align-items: start;
        }

        .enterprise-card {
            background: var(--card-bg); border: 1px solid var(--border);
            border-radius: var(--radius-lg); padding: 30px; margin-bottom: 24px;
            box-shadow: var(--shadow-enterprise);
        }
        .card-header-title {
            font-size: 17px; font-weight: 800; color: var(--primary);
            margin-bottom: 20px; display: flex; align-items: center; gap: 10px;
            letter-spacing: -0.3px;
        }

        .schedule-detail-container { display: flex; flex-direction: column; gap: 12px; }
        .schedule-row-item {
            display: flex; align-items: center; justify-content: space-between;
            background: #F8FAFC; border: 1px solid var(--border);
            padding: 14px 18px; border-radius: var(--radius-md); transition: 0.2s;
        }
        .schedule-row-item:hover { border-color: #CBD5E1; background: #F1F5F9; }
        .schedule-label-group { display: flex; align-items: center; gap: 14px; }
        .schedule-icon-badge {
            width: 40px; height: 40px; background: #EFF6FF; color: var(--accent);
            border-radius: 12px; display: flex; align-items: center; justify-content: center;
            font-size: 18px; flex-shrink: 0; box-shadow: 0 2px 6px rgba(37,99,235,0.08);
        }
        .schedule-lbl { font-size: 11.5px; font-weight: 800; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.5px; }
        .schedule-val { font-size: 15px; font-weight: 800; color: var(--primary); margin-top: 2px; }

        .points-box {
            background: linear-gradient(135deg, #FFFBEB 0%, #FEF3C7 100%);
            border: 1px solid #FDE68A; border-radius: var(--radius-md);
            padding: 20px; margin-bottom: 4px; box-shadow: 0 4px 12px rgba(245, 158, 11, 0.05);
        }
        .points-checkbox { display: flex; align-items: flex-start; gap: 14px; cursor: pointer; }
        .points-checkbox input { width: 20px; height: 20px; accent-color: #D97706; margin-top: 2px; cursor: pointer; }

        .payment-accordion {
            border: 1px solid var(--border); border-radius: var(--radius-md);
            margin-bottom: 12px; background: #FFFFFF; overflow: hidden; transition: 0.2s;
        }
        .payment-accordion[open] { border-color: var(--accent); box-shadow: 0 0 0 2px rgba(37,99,235,0.1); }

        .payment-summary-header {
            padding: 16px 20px; display: flex; align-items: center; justify-content: space-between;
            cursor: pointer; list-style: none; font-weight: 800; font-size: 14.5px; color: var(--primary);
            background: #FFFFFF;
        }
        .payment-summary-header::-webkit-details-marker { display: none; }

        .payment-summary-left { display: flex; align-items: center; gap: 12px; }
        .payment-icon-box {
            width: 38px; height: 38px; background: #F1F5F9; border-radius: 10px;
            display: flex; align-items: center; justify-content: center; font-size: 18px;
        }
        .payment-accordion[open] .payment-icon-box { background: #DBEAFE; }

        .arrow-icon { font-size: 12px; transition: transform 0.2s; color: var(--text-muted); }
        .payment-accordion[open] .arrow-icon { transform: rotate(180deg); color: var(--accent); }

        .payment-dropdown-body { padding: 0 20px 20px 20px; border-top: 1px solid var(--border); background: #FAFAFA; }
        .payment-option-item {
            display: flex; align-items: center; justify-content: space-between;
            padding: 14px 18px; margin-top: 12px; border: 1px solid var(--border);
            border-radius: 12px; background: #FFFFFF; cursor: pointer; transition: 0.2s;
        }
        .payment-option-item:hover { border-color: #94A3B8; background: #FFFFFF; }
        .payment-option-item.active { border-color: var(--accent); background: #F0F6FF; box-shadow: 0 0 0 1px var(--accent); }
        .payment-option-item input { accent-color: var(--accent); width: 18px; height: 18px; cursor: pointer; }

        .sidebar-sticky { position: sticky; top: 96px; }

        .venue-summary-box {
            display: flex; gap: 16px; padding-bottom: 20px;
            border-bottom: 1px solid var(--border); margin-bottom: 20px; align-items: center;
        }
        .venue-img-thumb {
            width: 75px; height: 75px; border-radius: 14px; object-fit: cover; background: #E2E8F0; flex-shrink: 0; box-shadow: 0 4px 10px rgba(0,0,0,0.05);
        }
        .venue-info-txt h4 { font-size: 16px; font-weight: 800; color: var(--primary); margin-bottom: 4px; line-height: 1.3; }
        .venue-info-txt p { font-size: 12.5px; color: var(--text-muted); line-height: 1.45; }
        .geo-pill-mini {
            display: inline-block;
            margin-top: 6px;
            font-size: 11px;
            font-weight: 700;
            color: #0f766e;
            background: #f0fdfa;
            border: 1px solid #ccfbf1;
            padding: 2px 8px;
            border-radius: 999px;
        }

        .price-calculation-list { display: flex; flex-direction: column; gap: 12px; margin-bottom: 24px; }
        .price-calc-row { display: flex; justify-content: space-between; font-size: 14px; color: var(--text-muted); }
        .price-calc-row span:last-child { font-weight: 700; color: var(--primary); }
        .price-calc-row.grand-total {
            font-size: 17px; font-weight: 800; color: var(--primary);
            border-top: 2px dashed var(--border); padding-top: 16px; margin-top: 4px;
        }
        .price-calc-row.grand-total span:last-child { color: var(--accent); font-size: 22px; }

        .enterprise-security-box {
            display: flex; align-items: flex-start; gap: 10px; background: #F0FDF4; border: 1px solid #BBF7D0;
            padding: 14px 16px; border-radius: 12px; font-size: 12.5px; color: #166534; font-weight: 600; margin-bottom: 20px; line-height: 1.5;
        }

        .btn-enterprise-pay {
            width: 100%; background: var(--accent); color: white; border: none; padding: 16px;
            border-radius: var(--radius-md); font-size: 16px; font-weight: 800; cursor: pointer;
            transition: all 0.2s ease; box-shadow: 0 10px 25px -4px rgba(37, 99, 235, 0.4);
            display: flex; align-items: center; justify-content: center; gap: 8px; text-decoration: none;
        }
        .btn-enterprise-pay:hover { background: var(--accent-hover); transform: translateY(-1px); box-shadow: 0 14px 28px -4px rgba(37, 99, 235, 0.5); }

        .btn-enterprise-back {
            width: 100%; background: #F1F5F9; color: var(--text-muted); border: 1px solid var(--border); padding: 12px;
            border-radius: var(--radius-md); font-size: 14px; font-weight: 700; cursor: pointer; text-decoration: none;
            transition: all 0.2s ease; display: flex; align-items: center; justify-content: center; gap: 6px; margin-top: 10px;
        }
        .btn-enterprise-back:hover { background: #E2E8F0; color: var(--primary); }

        @media (max-width: 992px) {
            .checkout-form-grid { grid-template-columns: 1fr; }
            .sidebar-sticky { position: static; }
        }
    </style>
</head>
<body>

    <nav class="navbar">
        <a href="index.php" class="logo">
            <span>⚡</span> SewaSpot
        </a>
        <ul class="nav-menu">
            <li><a href="index.php">Peta & Venue</a></li>
            <li><a href="profile.php">Riwayat Sewa</a></li>
        </ul>
        <div class="user-area">
            <span class="user-greeting">Halo, <?= htmlspecialchars($nama_pemesan_clean); ?></span>
            <a href="logout.php" class="btn-logout">Keluar</a>
        </div>
    </nav>

    <div class="checkout-hero">
        <a href="detail.php?id=<?= $venue_id; ?>&date=<?= urlencode($booking_date_raw); ?>" class="btn-back-hero">
            &larr; Kembali ke Detail Lokasi & Jadwal
        </a>
    </div>

    <div class="checkout-container">
        <form action="" method="POST" class="checkout-form-grid" id="checkoutForm">
            <input type="hidden" name="proceed_to_payment" value="1">

            <!-- Kolom Kiri: Detail Jadwal, Poin & Pembayaran -->
            <div>
                <div class="enterprise-card">
                    <div class="card-header-title">
                        <span>📅</span> Detail Jadwal Reservasi Lapangan
                    </div>

                    <div class="schedule-detail-container">
                        <div class="schedule-row-item">
                            <div class="schedule-label-group">
                                <div class="schedule-icon-badge">👤</div>
                                <div>
                                    <div class="schedule-lbl">Nama Pemesan</div>
                                    <div class="schedule-val"><?= htmlspecialchars($nama_pemesan_clean); ?></div>
                                </div>
                            </div>
                        </div>

                        <div class="schedule-row-item">
                            <div class="schedule-label-group">
                                <div class="schedule-icon-badge">🗓️</div>
                                <div>
                                    <div class="schedule-lbl">Tanggal Main</div>
                                    <div class="schedule-val"><?= htmlspecialchars($tanggal_main_formatted); ?></div>
                                </div>
                            </div>
                        </div>

                        <div class="schedule-row-item">
                            <div class="schedule-label-group">
                                <div class="schedule-icon-badge">⏰</div>
                                <div>
                                    <div class="schedule-lbl">Waktu Sesi</div>
                                    <div class="schedule-val"><?= htmlspecialchars($start_time_clean); ?> - <?= htmlspecialchars($end_time_clean); ?> WIB</div>
                                </div>
                            </div>
                        </div>

                        <div class="schedule-row-item">
                            <div class="schedule-label-group">
                                <div class="schedule-icon-badge">⏳</div>
                                <div>
                                    <div class="schedule-lbl">Durasi Sewa</div>
                                    <div class="schedule-val"><?= $durasi; ?> Jam Penuh</div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- KOTAK PENUKARAN SEWAPOINT -->
                <div class="enterprise-card" style="padding: 24px;">
                    <div class="card-header-title" style="margin-bottom: 12px;">✨ Penukaran SewaPoint</div>
                    <div class="points-box">
                        <label class="points-checkbox">
                            <input type="checkbox" name="use_loyalty_points" value="1" id="pointsCheckbox" onchange="togglePoints()" <?= ($user_points <= 0 || $base_total_price <= 0) ? 'disabled' : ''; ?>>
                            <div>
                                <b style="font-size: 14.5px; color: #92400E; display: block; margin-bottom: 3px;">Gunakan SewaPoint Anda (<?= number_format($user_points, 0, ',', '.'); ?> Poin)</b>
                                <span style="font-size: 13px; color: #B45309; line-height: 1.5;">Tukar poin Anda untuk memotong biaya sewa secara instan. (1 Poin = Rp 1.000 diskon). Potongan maksimal hingga Rp <?= number_format(min($user_points * 1000, $base_total_price), 0, ',', '.'); ?>.</span>
                            </div>
                        </label>
                    </div>
                </div>

                <!-- METODE PEMBAYARAN AKORDEON -->
                <div class="enterprise-card">
                    <div class="card-header-title">
                        <span>💳</span> Pilih Metode Pembayaran
                    </div>

                    <details class="payment-accordion" open>
                        <summary class="payment-summary-header">
                            <div class="payment-summary-left">
                                <div class="payment-icon-box">⚡</div>
                                <span>QRIS & Dompet Digital Instan</span>
                            </div>
                            <span class="arrow-icon">▼</span>
                        </summary>
                        <div class="payment-dropdown-body">
                            <label class="payment-option-item active" data-method-label="QRIS Instan" onclick="selectPaymentOption(this)">
                                <div>
                                    <div style="font-size: 14.5px; font-weight: 700; color: var(--primary);">QRIS (Semua E-Wallet & Mobile Banking)</div>
                                    <div style="font-size: 12.5px; color: var(--text-muted); margin-top: 2px;">Scan pakai GoPay, OVO, DANA, BCA, Mandiri, BRI, dll.</div>
                                </div>
                                <input type="radio" name="payment_method" value="qris" checked>
                            </label>
                            <label class="payment-option-item" data-method-label="GoPay" onclick="selectPaymentOption(this)">
                                <div>
                                    <div style="font-size: 14.5px; font-weight: 700; color: var(--primary);">GoPay / GoPay Later</div>
                                    <div style="font-size: 12.5px; color: var(--text-muted); margin-top: 2px;">Otomatis membuka aplikasi Gojek Anda</div>
                                </div>
                                <input type="radio" name="payment_method" value="gopay">
                            </label>
                        </div>
                    </details>

                    <details class="payment-accordion">
                        <summary class="payment-summary-header">
                            <div class="payment-summary-left">
                                <div class="payment-icon-box">🏦</div>
                                <span>Transfer Bank Virtual Account</span>
                            </div>
                            <span class="arrow-icon">▼</span>
                        </summary>
                        <div class="payment-dropdown-body">
                            <label class="payment-option-item" data-method-label="BCA Virtual Account" onclick="selectPaymentOption(this)">
                                <div>
                                    <div style="font-size: 14.5px; font-weight: 700; color: var(--primary);">BCA Virtual Account</div>
                                    <div style="font-size: 12.5px; color: var(--text-muted); margin-top: 2px;">Bayar via m-BCA, KlikBCA, atau ATM BCA</div>
                                </div>
                                <input type="radio" name="payment_method" value="va_bca">
                            </label>
                            <label class="payment-option-item" data-method-label="BRI Virtual Account" onclick="selectPaymentOption(this)">
                                <div>
                                    <div style="font-size: 14.5px; font-weight: 700; color: var(--primary);">BRI Virtual Account (BRIVA)</div>
                                    <div style="font-size: 12.5px; color: var(--text-muted); margin-top: 2px;">Bayar via BRImo atau ATM BRI</div>
                                </div>
                                <input type="radio" name="payment_method" value="va_briva">
                            </label>
                            <label class="payment-option-item" data-method-label="Bank VA Lainnya" onclick="selectPaymentOption(this)">
                                <div>
                                    <div style="font-size: 14.5px; font-weight: 700; color: var(--primary);">Mandiri / BNI Virtual Account</div>
                                    <div style="font-size: 12.5px; color: var(--text-muted); margin-top: 2px;">Tersedia untuk seluruh nasabah bank nasional</div>
                                </div>
                                <input type="radio" name="payment_method" value="va_lainnya">
                            </label>
                        </div>
                    </details>

                    <details class="payment-accordion">
                        <summary class="payment-summary-header">
                            <div class="payment-summary-left">
                                <div class="payment-icon-box">🏪</div>
                                <span>Minimarket Tunai</span>
                            </div>
                            <span class="arrow-icon">▼</span>
                        </summary>
                        <div class="payment-dropdown-body">
                            <label class="payment-option-item" data-method-label="Minimarket Tunai" onclick="selectPaymentOption(this)">
                                <div>
                                    <div style="font-size: 14.5px; font-weight: 700; color: var(--primary);">Indomaret / Alfamart</div>
                                    <div style="font-size: 12.5px; color: var(--text-muted); margin-top: 2px;">Tunjukkan kode pembayaran ke kasir terdekat</div>
                                </div>
                                <input type="radio" name="payment_method" value="minimarket">
                            </label>
                        </div>
                    </details>
                </div>
            </div>

            <!-- Kolom Kanan: Ringkasan Lokasi & Pembayaran -->
            <div class="sidebar-sticky">
                <div class="enterprise-card">
                    <div class="card-header-title" style="margin-bottom: 16px;">Ringkasan Lokasi & Biaya</div>

                    <div class="venue-summary-box">
                        <img
                            src="<?= htmlspecialchars($img); ?>"
                            class="venue-img-thumb"
                            alt="Venue Thumbnail"
                            onerror="this.onerror=null;this.src=<?= json_encode($fallback_img); ?>;"
                        >
                        <div class="venue-info-txt">
                            <h4><?= htmlspecialchars((string)$venue['venue_name']); ?></h4>
                            <p>📍 <?= htmlspecialchars((string)$venue['location']); ?></p>
                            <span class="geo-pill-mini"><?= htmlspecialchars($wilayah_venue); ?> • <?= htmlspecialchars($coord_text); ?></span>
                        </div>
                    </div>

                    <div class="price-calculation-list">
                        <div class="price-calc-row">
                            <span>Tarif Lapangan (<?= $durasi; ?> Jam)</span>
                            <span>Rp <?= number_format($base_total_price, 0, ',', '.'); ?></span>
                        </div>
                        <div class="price-calc-row">
                            <span>Metode Pembayaran</span>
                            <span id="selectedMethodLabel">QRIS Instan</span>
                        </div>
                        <div class="price-calc-row">
                            <span>Biaya Layanan Sistem</span>
                            <span style="color: var(--success); font-weight: 800;">GRATIS</span>
                        </div>
                        <div class="price-calc-row" id="discountRow" style="display: none; color: #D97706;">
                            <span>Diskon SewaPoint</span>
                            <span id="discountText" style="font-weight: 700;">-Rp 0</span>
                        </div>
                        <div class="price-calc-row grand-total">
                            <span>Total Tagihan</span>
                            <span id="finalTotalDisplay">Rp <?= number_format($base_total_price, 0, ',', '.'); ?></span>
                        </div>
                    </div>

                    <div class="enterprise-security-box">
                        <span>🛡️</span>
                        <div><strong>Slot Terkunci Sementara.</strong> Sistem mengecek ulang ketersediaan jadwal agar tidak terjadi bentrok / <em>double booking</em>.</div>
                    </div>

                    <button type="submit" id="btnSubmitCheckout" class="btn-enterprise-pay">
                        Lanjut ke Pembayaran
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M5 12h14M12 5l7 7-7 7"/></svg>
                    </button>

                    <a href="detail.php?id=<?= $venue_id; ?>&date=<?= urlencode($booking_date_raw); ?>" class="btn-enterprise-back">
                        &larr; Kembali / Ubah Jadwal
                    </a>
                </div>
            </div>
        </form>
    </div>

    <script>
        const basePrice = <?= $base_total_price; ?>;
        const userPoints = <?= $user_points; ?>;

        window.addEventListener('pageshow', function () {
            const btn = document.getElementById('btnSubmitCheckout');
            if (btn) {
                btn.disabled = false;
                btn.style.opacity = '1';
            }
        });

        function selectPaymentOption(element) {
            document.querySelectorAll('.payment-option-item').forEach(item => item.classList.remove('active'));
            element.classList.add('active');
            const radio = element.querySelector('input[type="radio"]');
            if (radio) radio.checked = true;

            const labelEl = document.getElementById('selectedMethodLabel');
            if (labelEl) {
                labelEl.textContent = element.getAttribute('data-method-label') || 'QRIS Instan';
            }
        }

        function togglePoints() {
            const checkbox = document.getElementById('pointsCheckbox');
            const discountRow = document.getElementById('discountRow');
            const discountText = document.getElementById('discountText');
            const finalTotalDisplay = document.getElementById('finalTotalDisplay');

            let discount = 0;
            if (checkbox && checkbox.checked) {
                const potentialDiscount = userPoints * 1000;
                discount = Math.min(potentialDiscount, basePrice);
                discountRow.style.display = 'flex';
                discountText.innerText = '-Rp ' + discount.toLocaleString('id-ID');
            } else {
                discountRow.style.display = 'none';
            }

            const finalTotal = Math.max(0, basePrice - discount);
            finalTotalDisplay.innerText = 'Rp ' + finalTotal.toLocaleString('id-ID');
        }

        document.getElementById('checkoutForm').addEventListener('submit', function () {
            const btn = document.getElementById('btnSubmitCheckout');
            if (btn) {
                btn.disabled = true;
                btn.style.opacity = '0.75';
            }
        });
    </script>
</body>
</html>