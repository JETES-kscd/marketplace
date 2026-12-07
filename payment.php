<?php
session_start();
require 'koneksi.php';

// Pastikan user sudah login
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

// Blokir akun ber-role seller dan admin agar tidak bisa melakukan checkout / konfirmasi pembayaran lapangan
$current_role = strtolower(trim((string)($_SESSION['role'] ?? '')));
if (in_array($current_role, ['seller', 'admin'], true)) {
    $redirect_url = ($current_role === 'admin') ? 'admin/admin_venues.php' : 'owner_dashboard.php';
    echo "<script>alert('Akun Seller/Admin tidak diizinkan melakukan checkout lapangan. Gunakan akun pelanggan.'); window.location.href=" . json_encode($redirect_url) . ";</script>";
    exit;
}

if (!isset($_SESSION['pending_booking']) || empty($_SESSION['pending_booking']) || !is_array($_SESSION['pending_booking'])) {
    echo "<script>alert('Tidak ada sesi pembayaran aktif!'); window.location='index.php';</script>";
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
    echo "<script>alert('Sesi jadwal pembayaran tidak valid atau kedaluwarsa. Silakan pilih jadwal ulang.'); window.location='index.php';</script>";
    exit;
}

// Ambil data user secara aman dengan prepared statement
$d_user = [];
$stmt_u = mysqli_prepare($koneksi, "SELECT * FROM users WHERE user_id = ? LIMIT 1");
if ($stmt_u) {
    mysqli_stmt_bind_param($stmt_u, "i", $user_id);
    mysqli_stmt_execute($stmt_u);
    $res_u = mysqli_stmt_get_result($stmt_u);
    if ($res_u && ($row_u = mysqli_fetch_assoc($res_u))) {
        $d_user = $row_u;
    }
    mysqli_stmt_close($stmt_u);
}

$points_col = null;
$user_points = 0;
if (array_key_exists('points', $d_user)) {
    $points_col = 'points';
    $user_points = max(0, (int)$d_user['points']);
} elseif (array_key_exists('point', $d_user)) {
    $points_col = 'point';
    $user_points = max(0, (int)$d_user['point']);
} elseif (array_key_exists('poin', $d_user)) {
    $points_col = 'poin';
    $user_points = max(0, (int)$d_user['poin']);
}

// Ambil data venue secara aman dengan prepared statement
$venue = null;
$stmt_v = mysqli_prepare($koneksi, "SELECT * FROM venues WHERE venue_id = ? LIMIT 1");
if ($stmt_v) {
    mysqli_stmt_bind_param($stmt_v, "i", $venue_id);
    mysqli_stmt_execute($stmt_v);
    $res_v = mysqli_stmt_get_result($stmt_v);
    if ($res_v && ($row_v = mysqli_fetch_assoc($res_v))) {
        $venue = $row_v;
    }
    mysqli_stmt_close($stmt_v);
}

if (!$venue) {
    unset($_SESSION['pending_booking']);
    echo "<script>alert('Data lokasi lapangan tidak ditemukan atau sudah tidak tersedia!'); window.location='index.php';</script>";
    exit;
}

function resolvePaymentVenueImage($rawImage): string {
    $img = trim((string)$rawImage);
    if ($img === '') {
        return '';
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

    if (strpos($clean, 'uploads/') === 0 || strpos($clean, 'image/') === 0 || strpos($clean, 'img/') === 0 || strpos($clean, 'assets/') === 0) {
        return $clean;
    }

    return '';
}

$resolved_venue_img = resolvePaymentVenueImage($venue['image'] ?? '');
$venue_name_safe    = (string)($venue['venue_name'] ?? 'Lapangan');
$venue_loc_safe     = (string)($venue['location'] ?? '-');
$wilayah_venue      = trim((string)($venue['wilayah'] ?? '')) !== ''
    ? trim((string)$venue['wilayah'])
    : 'Kepulauan Bangka Belitung';
$has_coords = (
    isset($venue['latitude'], $venue['longitude']) &&
    is_numeric($venue['latitude']) &&
    is_numeric($venue['longitude']) &&
    (float)$venue['latitude'] != 0.0 &&
    (float)$venue['longitude'] != 0.0
);
$coord_label = $has_coords
    ? number_format((float)$venue['latitude'], 6) . ', ' . number_format((float)$venue['longitude'], 6)
    : 'Koordinat Babel';

$harga_per_jam  = max(0, (int)($venue['price_per_hour'] ?? 0));
$durasi         = max(1, min(6, (int)($pending['duration'] ?? 1)));
$base_total     = $harga_per_jam * $durasi;
$discount_amt   = max(0, min($base_total, (int)($pending['discount_amount'] ?? 0)));
$points_deduct  = max(0, min($user_points, (int)($pending['points_to_deduct'] ?? 0)));
$total_harga    = max(0, $base_total - $discount_amt);

$allowed_methods = ['qris', 'gopay', 'va_bca', 'va_briva', 'va_lainnya', 'minimarket'];
$raw_method      = strtolower(trim((string)($pending['payment_method'] ?? 'qris')));
$payment_method  = in_array($raw_method, $allowed_methods, true) ? $raw_method : 'qris';

$method_labels = [
    'qris'       => 'QRIS Instan',
    'gopay'      => 'GoPay / GoPay Later',
    'va_bca'     => 'BCA Virtual Account',
    'va_briva'   => 'BRI Virtual Account (BRIVA)',
    'va_lainnya' => 'Mandiri / BNI Virtual Account',
    'minimarket' => 'Minimarket Tunai (Indomaret / Alfamart)',
];
$payment_method_label = $method_labels[$payment_method] ?? 'QRIS Instan';

$start_ts = strtotime($valid_b_date . ' ' . (string)$pending['start_time']);
$end_ts   = strtotime($valid_b_date . ' ' . (string)$pending['end_time']);
if (!$start_ts || !$end_ts || $end_ts <= $start_ts) {
    unset($_SESSION['pending_booking']);
    echo "<script>alert('Rentang jam pemesanan tidak valid. Silakan pilih jadwal ulang.'); window.location='detail.php?id=$venue_id&date=" . urlencode($valid_b_date) . "';</script>";
    exit;
}

$raw_booking_date = $valid_b_date;
$raw_start_time   = date('H:i:s', $start_ts);
$raw_end_time     = date('H:i:s', $end_ts);

$start_time_clean = date('H:i', $start_ts);
$end_time_clean   = date('H:i', $end_ts);
$tanggal_main_fmt = date('d F Y', strtotime($raw_booking_date));
$nama_pemesan     = ucwords(strtolower((string)($_SESSION['name'] ?? ($d_user['name'] ?? 'Pelanggan'))));

$payment_success = false;
$conflict_redirect = false;
$db_error_msg = '';

// PROSES KONFIRMASI PEMBAYARAN AKHIR (DENGAN VALIDASI ANTI-DOUBLE BOOKING)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['confirm_payment'])) {
    if ($raw_booking_date < date('Y-m-d') || strtotime($raw_booking_date . ' ' . $raw_end_time) <= strtotime($raw_booking_date . ' ' . $raw_start_time)) {
        unset($_SESSION['pending_booking']);
        echo "<script>alert('Jadwal pemesanan tidak valid. Silakan pilih ulang jadwal lapangan.'); window.location='detail.php?id=$venue_id';</script>";
        exit;
    }

    $status = 'pending';

    mysqli_begin_transaction($koneksi);

    try {
        $stmt_check = mysqli_prepare(
            $koneksi,
            "SELECT booking_id
             FROM bookings
             WHERE venue_id = ?
               AND booking_date = ?
               AND LOWER(TRIM(status)) NOT IN ('cancelled', 'canceled', 'rejected', 'batal', 'expired')
               AND (? < end_time AND ? > start_time)
             FOR UPDATE"
        );
        if (!$stmt_check) {
            throw new Exception(mysqli_error($koneksi));
        }
        mysqli_stmt_bind_param($stmt_check, "isss", $venue_id, $raw_booking_date, $raw_start_time, $raw_end_time);
        mysqli_stmt_execute($stmt_check);
        $result_check = mysqli_stmt_get_result($stmt_check);
        $has_conflict = ($result_check && mysqli_num_rows($result_check) > 0);
        mysqli_stmt_close($stmt_check);

        if ($has_conflict) {
            mysqli_rollback($koneksi);
            unset($_SESSION['pending_booking']);
            $conflict_redirect = true;
        } else {
            // 1. Insert ke tabel bookings
            $stmt_ins_b = mysqli_prepare(
                $koneksi,
                "INSERT INTO bookings (user_id, venue_id, booking_date, start_time, end_time, total_price, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?)"
            );
            if (!$stmt_ins_b) {
                throw new Exception(mysqli_error($koneksi));
            }
            mysqli_stmt_bind_param($stmt_ins_b, "iisssis", $user_id, $venue_id, $raw_booking_date, $raw_start_time, $raw_end_time, $total_harga, $status);
            if (!mysqli_stmt_execute($stmt_ins_b)) {
                $err_b = mysqli_stmt_error($stmt_ins_b);
                mysqli_stmt_close($stmt_ins_b);
                throw new Exception($err_b);
            }
            $booking_id_baru = (int)mysqli_insert_id($koneksi);
            mysqli_stmt_close($stmt_ins_b);

            // 2. Insert ke tabel payments
            $payment_status = 'pending';
            $stmt_ins_p = mysqli_prepare(
                $koneksi,
                "INSERT INTO payments (booking_id, payment_method, payment_status, payment_date)
                 VALUES (?, ?, ?, NOW())"
            );
            if (!$stmt_ins_p) {
                throw new Exception(mysqli_error($koneksi));
            }
            mysqli_stmt_bind_param($stmt_ins_p, "iss", $booking_id_baru, $payment_method, $payment_status);
            if (!mysqli_stmt_execute($stmt_ins_p)) {
                $err_p = mysqli_stmt_error($stmt_ins_p);
                mysqli_stmt_close($stmt_ins_p);
                throw new Exception($err_p);
            }
            mysqli_stmt_close($stmt_ins_p);

            // 3. Kurangi poin pengguna secara aman jika SewaPoint digunakan
            if ($points_deduct > 0 && $points_col !== null) {
                $sql_pts = "UPDATE users
                            SET `$points_col` = COALESCE(`$points_col`, 0) - ?
                            WHERE user_id = ? AND COALESCE(`$points_col`, 0) >= ?";
                $stmt_pts = mysqli_prepare($koneksi, $sql_pts);
                if (!$stmt_pts) {
                    throw new Exception(mysqli_error($koneksi));
                }
                mysqli_stmt_bind_param($stmt_pts, "iii", $points_deduct, $user_id, $points_deduct);
                if (!mysqli_stmt_execute($stmt_pts)) {
                    $err_u = mysqli_stmt_error($stmt_pts);
                    mysqli_stmt_close($stmt_pts);
                    throw new Exception($err_u);
                }
                if (mysqli_stmt_affected_rows($stmt_pts) <= 0) {
                    mysqli_stmt_close($stmt_pts);
                    throw new Exception("Saldo SewaPoint tidak mencukupi untuk pemotongan poin.");
                }
                mysqli_stmt_close($stmt_pts);
            }

            mysqli_commit($koneksi);
            unset($_SESSION['pending_booking']);
            $payment_success = true;
        }
    } catch (Throwable $e) {
        mysqli_rollback($koneksi);
        $db_error_msg = $e->getMessage();
    }
}

if ($conflict_redirect) {
    echo "<script>alert('Maaf, slot waktu tersebut baru saja terisi oleh pemesanan lain. Silakan pilih jadwal lain.'); window.location='detail.php?id=$venue_id&date=" . urlencode($raw_booking_date) . "';</script>";
    exit;
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Selesaikan Pembayaran - SewaSpot Geo Babel</title>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --primary: #0F172A;
            --primary-light: #1E293B;
            --accent: #2563EB;
            --accent-hover: #1D4ED8;
            --success: #059669;
            --success-light: #ECFDF5;
            --warning-bg: #FFFBEB;
            --warning-border: #FDE68A;
            --warning-text: #B45309;
            --bg-body: #F4F6F9;
            --card-bg: #FFFFFF;
            --text-main: #0F172A;
            --text-muted: #64748B;
            --border: #E2E8F0;
            --radius-lg: 20px;
            --radius-md: 14px;
            --shadow-modern: 0 10px 30px -5px rgba(15, 23, 42, 0.05), 0 4px 12px -2px rgba(15, 23, 42, 0.02);
        }

        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Plus Jakarta Sans', sans-serif; }
        body { background-color: var(--bg-body); color: var(--text-main); min-height: 100vh; padding-bottom: 80px; }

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

        .payment-hero {
            background: linear-gradient(135deg, #0F172A 0%, #1E293B 100%);
            color: white; padding: 30px 8% 45px 8%; position: relative;
        }
        .btn-back-hero {
            display: inline-flex; align-items: center; gap: 8px;
            background: rgba(255, 255, 255, 0.1); border: 1px solid rgba(255, 255, 255, 0.2);
            padding: 9px 18px; border-radius: 30px; font-size: 13.5px; font-weight: 700;
            color: #FFFFFF; text-decoration: none; transition: all 0.2s ease;
            box-shadow: 0 4px 15px rgba(0,0,0,0.1);
        }
        .btn-back-hero:hover { background: var(--accent); border-color: var(--accent); transform: translateY(-2px); }

        .payment-container {
            max-width: 1200px; margin: -30px auto 0 auto; padding: 0 24px;
            display: grid; grid-template-columns: 420px 1fr; gap: 30px; align-items: start;
            position: relative; z-index: 10;
        }

        .fintech-card {
            background: var(--card-bg); border: 1px solid var(--border);
            border-radius: var(--radius-lg); padding: 28px; box-shadow: var(--shadow-modern);
        }

        .sidebar-left { display: flex; flex-direction: column; gap: 20px; }

        .timer-capsule {
            display: flex; align-items: center; justify-content: space-between;
            background: #FEF2F2; border: 1px solid #FEE2E2; color: #DC2626;
            padding: 16px 22px; border-radius: var(--radius-md); font-weight: 700; font-size: 14px;
            box-shadow: 0 4px 12px rgba(220, 38, 38, 0.04);
        }
        .timer-capsule span#countdown { font-weight: 800; font-size: 16px; letter-spacing: 0.5px; }

        .order-summary-card {
            background: #FFFFFF; border: 1px solid var(--border);
            border-radius: var(--radius-lg); padding: 26px; box-shadow: var(--shadow-modern);
            display: flex; flex-direction: column; gap: 18px; position: relative; overflow: hidden;
        }
        .order-summary-card::before {
            content: ''; position: absolute; top: 0; left: 0; width: 5px; height: 100%; background: var(--accent);
        }

        .summary-header { display: flex; align-items: center; gap: 14px; padding-bottom: 16px; border-bottom: 1px solid #F1F5F9; }
        .summary-icon-badge {
            width: 54px; height: 54px; background: #EFF6FF; color: var(--accent); border-radius: 12px;
            display: flex; align-items: center; justify-content: center; overflow: hidden; flex-shrink: 0;
            border: 1px solid #DBEAFE; font-size: 20px;
        }
        .summary-icon-badge img { width: 100%; height: 100%; object-fit: cover; display: block; }

        .venue-name-txt { font-size: 16px; font-weight: 800; color: var(--primary); line-height: 1.35; letter-spacing: -0.3px; }
        .venue-loc-txt { font-size: 12.5px; color: var(--text-muted); margin-top: 3px; display: flex; align-items: center; gap: 4px; }
        .geo-badge-pay {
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

        .summary-detail-grid { display: flex; flex-direction: column; gap: 14px; }
        .summary-row-item { display: flex; justify-content: space-between; align-items: flex-start; }
        .summary-lbl { font-size: 13px; font-weight: 600; color: var(--text-muted); display: flex; align-items: center; gap: 8px; }
        .summary-val { font-size: 13.5px; font-weight: 800; color: var(--primary); text-align: right; }
        .summary-sub { font-size: 12px; color: var(--text-muted); text-align: right; margin-top: 2px; font-weight: 500; }

        .dashed-separator { width: 100%; border-top: 2px dashed #E2E8F0; margin: 4px 0; }

        .total-payment-box {
            background: linear-gradient(135deg, #F8FAFC 0%, #EDF2F7 100%);
            border: 1px solid #CBD5E1; border-radius: var(--radius-md);
            padding: 18px 20px; display: flex; justify-content: space-between; align-items: center;
        }
        .total-payment-title { font-size: 12.5px; font-weight: 700; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.5px; }
        .total-payment-amount { font-size: 20px; font-weight: 800; color: var(--accent); letter-spacing: -0.5px; }

        .gateway-panel { display: flex; flex-direction: column; gap: 20px; }
        .gateway-heading { font-size: 18px; font-weight: 800; color: var(--primary); display: flex; align-items: center; gap: 10px; margin-bottom: 6px; letter-spacing: -0.3px; }
        .gateway-desc { font-size: 13.5px; color: var(--text-muted); line-height: 1.6; margin-bottom: 20px; }

        .qris-box-wrapper { display: flex; align-items: center; gap: 20px; background: #F8FAFC; border: 1px solid var(--border); padding: 20px; border-radius: var(--radius-md); margin-bottom: 20px; }
        .qris-barcode-mock {
            width: 130px; height: 130px; background: #FFFFFF; border: 1px solid var(--border);
            display: flex; align-items: center; justify-content: center; font-weight: 800; color: var(--text-muted);
            border-radius: 12px; flex-shrink: 0; box-shadow: 0 4px 10px rgba(0,0,0,0.03); font-size: 10.5px; text-align: center; padding: 12px;
        }
        .btn-download-qris {
            background: #EFF6FF; color: var(--accent); border: 1px solid #BFDBFE; padding: 10px 16px;
            border-radius: 10px; font-weight: 700; font-size: 13px; cursor: pointer; transition: 0.2s;
            display: inline-flex; align-items: center; gap: 8px; text-decoration: none; justify-content: center; margin-top: 10px;
        }
        .btn-download-qris:hover { background: #DBEAFE; }

        .va-display-row {
            display: flex; align-items: center; justify-content: space-between;
            background: #F8FAFC; border: 2px dashed #94A3B8; padding: 18px 22px;
            border-radius: var(--radius-md); margin: 16px 0;
        }
        .va-number-string { font-size: 20px; font-weight: 800; color: var(--primary); letter-spacing: 1px; }

        .btn-copy-action {
            background: var(--success); color: #FFFFFF; border: none; padding: 10px 18px;
            border-radius: 10px; font-weight: 700; font-size: 13px; cursor: pointer; transition: 0.2s;
            display: flex; align-items: center; gap: 6px; box-shadow: 0 4px 12px rgba(5, 150, 105, 0.2);
        }
        .btn-copy-action:hover { background: #047857; }

        .tutorial-card {
            background: #F8FAFC; border: 1px solid var(--border); border-radius: var(--radius-md); padding: 20px; margin-top: 18px;
        }
        .tutorial-heading { font-size: 13.5px; font-weight: 800; color: var(--primary); margin-bottom: 10px; display: flex; align-items: center; gap: 8px; }
        .tutorial-steps-list { padding-left: 18px; font-size: 13px; color: var(--text-muted); line-height: 1.65; display: flex; flex-direction: column; gap: 6px; }

        .policy-info-box {
            background: var(--warning-bg); border: 1px solid var(--warning-border);
            border-radius: var(--radius-md); padding: 14px 16px; margin: 18px 0;
            display: flex; align-items: flex-start; gap: 10px; font-size: 12.5px; color: var(--warning-text); font-weight: 600; line-height: 1.5;
        }

        .btn-confirm-payment {
            width: 100%; background: var(--success); color: white; border: none; padding: 16px;
            border-radius: var(--radius-md); font-size: 15px; font-weight: 800; cursor: pointer; transition: all 0.2s ease;
            box-shadow: 0 10px 25px -4px rgba(5, 150, 105, 0.3); display: flex; align-items: center; justify-content: center; gap: 10px;
        }
        .btn-confirm-payment:hover:not(:disabled) { background: #047857; transform: translateY(-1px); box-shadow: 0 14px 28px -4px rgba(5, 150, 105, 0.4); }
        .btn-confirm-payment:disabled { opacity: 0.7; cursor: not-allowed; }

        .btn-change-method {
            width: 100%; background: #F1F5F9; color: var(--text-muted); border: 1px solid var(--border); padding: 12px;
            border-radius: var(--radius-md); font-size: 13.5px; font-weight: 700; cursor: pointer; text-decoration: none;
            transition: all 0.2s ease; display: flex; align-items: center; justify-content: center; gap: 8px; margin-top: 12px;
        }
        .btn-change-method:hover { background: #E2E8F0; color: var(--primary); }

        @media (max-width: 992px) { .payment-container { grid-template-columns: 1fr; } }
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
            <span class="user-greeting">Halo, <?= htmlspecialchars($nama_pemesan); ?></span>
            <a href="logout.php" class="btn-logout">Keluar</a>
        </div>
    </nav>

    <div class="payment-hero">
        <a href="checkout.php" class="btn-back-hero">
            &larr; Kembali ke Checkout
        </a>
    </div>

    <div class="payment-container">

        <div class="sidebar-left">
            <div class="timer-capsule">
                <span>⏱️ Selesaikan Pembayaran Dalam</span>
                <span id="countdown">15:00</span>
            </div>

            <div class="order-summary-card">
                <div class="summary-header">
                    <div class="summary-icon-badge">
                        <?php if ($resolved_venue_img !== ''): ?>
                            <img
                                src="<?= htmlspecialchars($resolved_venue_img); ?>"
                                alt="<?= htmlspecialchars($venue_name_safe); ?>"
                                onerror="this.onerror=null;this.style.display='none';this.parentElement.textContent='🏟️';"
                            >
                        <?php else: ?>
                            🏟️
                        <?php endif; ?>
                    </div>
                    <div>
                        <div class="venue-name-txt"><?= htmlspecialchars($venue_name_safe); ?></div>
                        <div class="venue-loc-txt"><span>📍</span> <?= htmlspecialchars($venue_loc_safe); ?></div>
                        <span class="geo-badge-pay"><?= htmlspecialchars($wilayah_venue); ?> • <?= htmlspecialchars($coord_label); ?></span>
                    </div>
                </div>

                <div class="summary-detail-grid">
                    <div class="summary-row-item">
                        <div class="summary-lbl"><span>👤</span> Pemesan Aktif</div>
                        <div class="summary-val"><?= htmlspecialchars($nama_pemesan); ?></div>
                    </div>

                    <div class="summary-row-item">
                        <div class="summary-lbl"><span>📅</span> Tanggal Sesi</div>
                        <div class="summary-val"><?= htmlspecialchars($tanggal_main_fmt); ?></div>
                    </div>

                    <div class="summary-row-item">
                        <div class="summary-lbl"><span>⏰</span> Jam Sewa</div>
                        <div style="text-align: right;">
                            <div class="summary-val"><?= htmlspecialchars($start_time_clean); ?> - <?= htmlspecialchars($end_time_clean); ?> WIB</div>
                            <div class="summary-sub">(Durasi: <?= $durasi; ?> Jam Penuh)</div>
                        </div>
                    </div>

                    <div class="summary-row-item">
                        <div class="summary-lbl"><span>💳</span> Metode Bayar</div>
                        <div class="summary-val"><?= htmlspecialchars($payment_method_label); ?></div>
                    </div>

                    <div class="dashed-separator"></div>

                    <div class="summary-row-item">
                        <div class="summary-lbl"><span>🏷️</span> Tarif Lapangan</div>
                        <div class="summary-val">Rp <?= number_format($base_total, 0, ',', '.'); ?></div>
                    </div>

                    <?php if ($discount_amt > 0) : ?>
                    <div class="summary-row-item" style="color: #D97706;">
                        <div class="summary-lbl"><span>✨</span> Diskon SewaPoint (<?= $points_deduct; ?> Poin)</div>
                        <div class="summary-val" style="color: #D97706;">-Rp <?= number_format($discount_amt, 0, ',', '.'); ?></div>
                    </div>
                    <?php endif; ?>

                    <div class="summary-row-item">
                        <div class="summary-lbl"><span>🛡️</span> Biaya Layanan</div>
                        <div class="summary-val" style="color: var(--success);">GRATIS</div>
                    </div>
                </div>

                <div class="dashed-separator"></div>

                <div class="total-payment-box">
                    <div>
                        <div class="total-payment-title">Total Tagihan</div>
                        <div style="font-size: 11px; color: var(--text-muted); font-weight: 600; margin-top: 2px;">Pembayaran Bersih (Net)</div>
                    </div>
                    <div class="total-payment-amount">Rp <?= number_format($total_harga, 0, ',', '.'); ?></div>
                </div>
            </div>
        </div>

        <div class="fintech-card">
            <div class="gateway-panel">

                <?php if ($payment_method === 'qris') : ?>
                    <div class="gateway-heading"><span>⚡</span> QRIS Instant Universal Payment</div>
                    <div class="gateway-desc">Scan kode QR di bawah ini menggunakan aplikasi m-Banking atau e-Wallet apa saja (BCA, Mandiri, BRI, GoPay, OVO, DANA, LinkAja).</div>

                    <div class="qris-box-wrapper">
                        <div class="qris-barcode-mock">
                            [ ILUSTRASI QRIS BARCODE ]
                        </div>
                        <div style="flex: 1;">
                            <div style="font-size: 13.5px; font-weight: 700; color: var(--primary); line-height: 1.45; margin-bottom: 6px;">Scan langsung atau unduh gambar QRIS ke galeri Anda.</div>
                            <button type="button" class="btn-download-qris" onclick="downloadQrisImage()">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M7 10l5 5 5-5M12 15V3"/></svg>
                                Unduh Gambar QRIS
                            </button>
                        </div>
                    </div>

                    <div class="tutorial-card">
                        <div class="tutorial-heading">💡 Panduan Pembayaran via QRIS:</div>
                        <ol class="tutorial-steps-list">
                            <li>Buka aplikasi m-Banking atau Dompet Digital di ponsel Anda.</li>
                            <li>Pilih menu <b>Scan QR / QRIS</b> pada kamera aplikasi.</li>
                            <li>Arahkan kamera ke kode QR di atas atau unggah gambar QRIS yang telah diunduh.</li>
                            <li>Periksa nominal tagihan, lalu masukkan PIN Anda untuk menyelesaikan transaksi.</li>
                        </ol>
                    </div>

                <?php elseif ($payment_method === 'gopay') : ?>
                    <div class="gateway-heading"><span>🟢</span> GoPay / GoPay Later Instant</div>
                    <div class="gateway-desc">Gunakan nomor virtual akun GoPay berikut untuk melakukan pembayaran cepat melalui aplikasi Gojek:</div>

                    <div class="va-display-row">
                        <span class="va-number-string" id="codeText">0812-9988-7766</span>
                        <button type="button" class="btn-copy-action" onclick="copyToClipboard('081299887766', this)">
                            <span>Salin Kode</span>
                        </button>
                    </div>

                    <div class="tutorial-card">
                        <div class="tutorial-heading">💡 Panduan Pembayaran via GoPay:</div>
                        <ol class="tutorial-steps-list">
                            <li>Buka aplikasi <b>Gojek</b> di ponsel Anda.</li>
                            <li>Pilih menu <b>Bayar / Transfer</b> dan masukkan nomor di atas.</li>
                            <li>Pastikan nama penerima tertera atas nama <b>SewaSpot Official</b>.</li>
                            <li>Masukkan PIN GoPay Anda untuk mengonfirmasi pembayaran.</li>
                        </ol>
                    </div>

                <?php elseif ($payment_method === 'va_briva') : ?>
                    <div class="gateway-heading"><span>🏦</span> BRI Virtual Account (BRIVA)</div>
                    <div class="gateway-desc">Gunakan nomor BRIVA khusus di bawah ini melalui ATM BRI, Internet Banking, atau aplikasi BRImo:</div>

                    <div class="va-display-row">
                        <span class="va-number-string" id="codeText">1278872518843</span>
                        <button type="button" class="btn-copy-action" onclick="copyToClipboard('1278872518843', this)">
                            <span>Salin Kode</span>
                        </button>
                    </div>

                    <div class="tutorial-card">
                        <div class="tutorial-heading">💡 Panduan Pembayaran via BRIVA:</div>
                        <ol class="tutorial-steps-list">
                            <li>Buka aplikasi <b>BRImo</b> atau kunjungi ATM BRI terdekat.</li>
                            <li>Pilih menu <b>BRIVA</b> / Pembayaran Virtual Account.</li>
                            <li>Masukkan nomor virtual akun di atas dan konfirmasikan transaksi.</li>
                        </ol>
                    </div>

                <?php elseif ($payment_method === 'va_bca') : ?>
                    <div class="gateway-heading"><span>🏛️</span> BCA Virtual Account</div>
                    <div class="gateway-desc">Gunakan nomor Virtual Account BCA di bawah ini melalui ATM BCA, KlikBCA, atau m-BCA:</div>

                    <div class="va-display-row">
                        <span class="va-number-string" id="codeText">82888812345678</span>
                        <button type="button" class="btn-copy-action" onclick="copyToClipboard('82888812345678', this)">
                            <span>Salin Kode</span>
                        </button>
                    </div>

                    <div class="tutorial-card">
                        <div class="tutorial-heading">💡 Panduan Pembayaran via BCA VA:</div>
                        <ol class="tutorial-steps-list">
                            <li>Buka aplikasi <b>m-BCA</b> atau <b>myBCA</b>.</li>
                            <li>Pilih menu <b>m-Transfer</b> > <b>BCA Virtual Account</b>.</li>
                            <li>Masukkan nomor Virtual Account BCA di atas lalu masukkan PIN Anda.</li>
                        </ol>
                    </div>

                <?php elseif ($payment_method === 'minimarket') : ?>
                    <div class="gateway-heading"><span>🏪</span> Pembayaran Tunai Minimarket</div>
                    <div class="gateway-desc">Tunjukkan kode pembayaran unik di bawah ini kepada kasir Indomaret atau Alfamart terdekat:</div>

                    <div class="va-display-row">
                        <span class="va-number-string" id="codeText">SS-SPOT-889922</span>
                        <button type="button" class="btn-copy-action" onclick="copyToClipboard('SS-SPOT-889922', this)">
                            <span>Salin Kode</span>
                        </button>
                    </div>

                    <div class="tutorial-card">
                        <div class="tutorial-heading">💡 Panduan Pembayaran di Minimarket:</div>
                        <ol class="tutorial-steps-list">
                            <li>Kunjungi gerai <b>Indomaret</b> atau <b>Alfamart</b> terdekat.</li>
                            <li>Informasikan ke kasir untuk melakukan pembayaran merchant <b>SewaSpot</b>.</li>
                            <li>Tunjukkan kode pembayaran di atas dan simpan struk bukti transaksi.</li>
                        </ol>
                    </div>

                <?php else : ?>
                    <div class="gateway-heading"><span>💳</span> Virtual Account Nasional</div>
                    <div class="gateway-desc">Gunakan nomor pembayaran berikut untuk menyelesaikan transaksi:</div>

                    <div class="va-display-row">
                        <span class="va-number-string" id="codeText">99001122334455</span>
                        <button type="button" class="btn-copy-action" onclick="copyToClipboard('99001122334455', this)">
                            <span>Salin Kode</span>
                        </button>
                    </div>
                <?php endif; ?>

                <div class="policy-info-box">
                    <span>⚠️</span>
                    <div>Slot waktu lapangan baru akan disahkan secara resmi setelah pembayaran Anda diverifikasi dan disetujui (ACC) oleh pengelola lapangan.</div>
                </div>

                <form action="" method="POST" onsubmit="return handleConfirmSubmit(this);">
                    <input type="hidden" name="confirm_payment" value="1">
                    <button type="submit" id="btnConfirmPayment" class="btn-confirm-payment">
                        <span>Saya Sudah Bayar (Konfirmasi Pembayaran)</span>
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M5 12h14M12 5l7 7-7 7"/></svg>
                    </button>
                </form>

                <button type="button" onclick="window.location.href='checkout.php'" class="btn-change-method">
                    &larr; Kembali / Ganti Metode Pembayaran
                </button>

            </div>
        </div>

    </div>

    <script>
        let timeLeft = 15 * 60;
        const countdownElement = document.getElementById('countdown');

        const timerInterval = setInterval(() => {
            let minutes = Math.floor(timeLeft / 60);
            let seconds = timeLeft % 60;

            minutes = minutes < 10 ? '0' + minutes : minutes;
            seconds = seconds < 10 ? '0' + seconds : seconds;

            countdownElement.textContent = minutes + ':' + seconds;

            if (timeLeft <= 0) {
                clearInterval(timerInterval);
                Swal.fire({
                    icon: 'warning',
                    title: 'Waktu Habis!',
                    text: 'Waktu pembayaran Anda telah habis. Sesi dibatalkan.',
                    confirmButtonText: 'OK'
                }).then(() => {
                    window.location.href = 'index.php?expired=1';
                });
            }
            timeLeft--;
        }, 1000);

        const defaultConfirmBtnHtml = `<span>Saya Sudah Bayar (Konfirmasi Pembayaran)</span><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M5 12h14M12 5l7 7-7 7"/></svg>`;

        window.addEventListener('pageshow', function () {
            const btn = document.getElementById('btnConfirmPayment');
            if (btn) {
                btn.dataset.submitting = '0';
                btn.disabled = false;
                btn.innerHTML = defaultConfirmBtnHtml;
            }
        });

        function handleConfirmSubmit(formEl) {
            const btn = document.getElementById('btnConfirmPayment');
            if (btn && btn.dataset.submitting === '1') {
                return false;
            }
            if (btn) {
                btn.dataset.submitting = '1';
                btn.disabled = true;
                btn.innerHTML = '<span>Memproses Pembayaran...</span>';
            }
            return true;
        }

        function fallbackCopy(text) {
            const ta = document.createElement('textarea');
            ta.value = text;
            ta.setAttribute('readonly', '');
            ta.style.position = 'fixed';
            ta.style.left = '-9999px';
            document.body.appendChild(ta);
            ta.select();
            let ok = false;
            try {
                ok = document.execCommand('copy');
            } catch (e) {
                ok = false;
            }
            document.body.removeChild(ta);
            return ok;
        }

        function copyToClipboard(text, buttonElement) {
            const onCopied = () => {
                const originalContent = buttonElement.innerHTML;
                buttonElement.innerHTML = '<span>Tersalin!</span>';
                buttonElement.style.background = '#0284C7';

                setTimeout(() => {
                    buttonElement.innerHTML = originalContent;
                    buttonElement.style.background = '#059669';
                }, 2000);
            };

            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(text).then(onCopied).catch(() => {
                    if (fallbackCopy(text)) onCopied();
                    else alert('Gagal menyalin teks.');
                });
            } else if (fallbackCopy(text)) {
                onCopied();
            } else {
                alert('Gagal menyalin teks.');
            }
        }

        function downloadQrisImage() {
            const svgData = `<svg xmlns="http://www.w3.org/2000/svg" width="320" height="320" viewBox="0 0 320 320">
                <rect width="320" height="320" fill="#ffffff" rx="16"/>
                <rect x="24" y="24" width="272" height="272" fill="none" stroke="#0f172a" stroke-width="4" rx="12"/>
                <text x="160" y="72" font-family="Arial, sans-serif" font-size="20" font-weight="bold" text-anchor="middle" fill="#1d4ed8">QRIS SEWASPOT BABEL</text>
                <rect x="96" y="96" width="128" height="128" fill="#0f172a" rx="8"/>
                <rect x="112" y="112" width="96" height="96" fill="#ffffff" rx="4"/>
                <rect x="128" y="128" width="64" height="64" fill="#1d4ed8" rx="4"/>
                <text x="160" y="256" font-family="Arial, sans-serif" font-size="13" font-weight="bold" text-anchor="middle" fill="#0f172a">${<?= json_encode($venue_name_safe) ?>}</text>
                <text x="160" y="276" font-family="Arial, sans-serif" font-size="13" font-weight="bold" text-anchor="middle" fill="#059669">Rp <?= number_format($total_harga, 0, ',', '.') ?></text>
            </svg>`;
            const blob = new Blob([svgData], { type: 'image/svg+xml;charset=utf-8' });
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = 'qris-sewaspot-<?= $venue_id; ?>.svg';
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
            URL.revokeObjectURL(url);

            Swal.fire({
                icon: 'success',
                title: 'Berhasil Mengunduh!',
                text: 'File QRIS SewaSpot berhasil disimpan ke perangkat Anda.',
                timer: 2000,
                showConfirmButton: false
            });
        }

        <?php if ($db_error_msg !== ''): ?>
        (function() {
            const btn = document.getElementById('btnConfirmPayment');
            if (btn) {
                btn.dataset.submitting = '0';
                btn.disabled = false;
                btn.innerHTML = defaultConfirmBtnHtml;
            }
        })();
        Swal.fire({
            icon: 'error',
            title: 'Gagal Menyimpan Reservasi',
            text: <?= json_encode($db_error_msg) ?>
        });
        <?php endif; ?>

        <?php if ($payment_success): ?>
        const Toast = Swal.mixin({
            toast: true,
            position: 'top-end',
            showConfirmButton: false,
            timer: 4000,
            timerProgressBar: true,
            didOpen: (toast) => {
                toast.addEventListener('mouseenter', Swal.stopTimer);
                toast.addEventListener('mouseleave', Swal.resumeTimer);
            }
        });

        Toast.fire({
            icon: 'info',
            title: 'Pembayaran dilaporkan! Menunggu Konfirmasi Pengelola'
        });

        setTimeout(() => {
            window.location.href = 'profile.php';
        }, 3500);
        <?php endif; ?>
    </script>
</body>
</html>