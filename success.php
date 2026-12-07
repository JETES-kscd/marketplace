<?php
session_start();
require 'koneksi.php';

if (!isset($_SESSION['user_id']) || !isset($_GET['id'])) {
    header("Location: index.php");
    exit;
}

$booking_id = (int)$_GET['id'];
$user_id    = (int)$_SESSION['user_id'];
$role       = strtolower(trim((string)($_SESSION['role'] ?? 'customer')));
$nama_user  = ucwords(strtolower((string)($_SESSION['name'] ?? 'Pelanggan')));

if ($booking_id <= 0) {
    header("Location: index.php");
    exit;
}

$has_payments_tbl = false;
$chk_pay = mysqli_query($koneksi, "SHOW TABLES LIKE 'payments'");
if ($chk_pay && mysqli_num_rows($chk_pay) > 0) {
    $has_payments_tbl = true;
}

$pay_select = $has_payments_tbl
    ? ", (SELECT p.payment_method FROM payments p WHERE p.booking_id = b.booking_id ORDER BY p.payment_id DESC LIMIT 1) AS payment_method"
    : ", '' AS payment_method";

// Kueri Fleksibel Berdasarkan Role dengan Prepared Statement
if ($role === 'admin') {
    $sql = "
        SELECT b.*, v.venue_name, v.location, v.wilayah, v.latitude, v.longitude, v.image, u.name AS customer_name $pay_select
        FROM bookings b
        JOIN venues v ON b.venue_id = v.venue_id
        LEFT JOIN users u ON b.user_id = u.user_id
        WHERE b.booking_id = ?
        LIMIT 1
    ";
    $stmt = mysqli_prepare($koneksi, $sql);
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, "i", $booking_id);
    }
} elseif ($role === 'seller') {
    $sql = "
        SELECT b.*, v.venue_name, v.location, v.wilayah, v.latitude, v.longitude, v.image, u.name AS customer_name $pay_select
        FROM bookings b
        JOIN venues v ON b.venue_id = v.venue_id
        LEFT JOIN users u ON b.user_id = u.user_id
        WHERE b.booking_id = ? AND v.seller_id = ?
        LIMIT 1
    ";
    $stmt = mysqli_prepare($koneksi, $sql);
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, "ii", $booking_id, $user_id);
    }
} else {
    $sql = "
        SELECT b.*, v.venue_name, v.location, v.wilayah, v.latitude, v.longitude, v.image, u.name AS customer_name $pay_select
        FROM bookings b
        JOIN venues v ON b.venue_id = v.venue_id
        LEFT JOIN users u ON b.user_id = u.user_id
        WHERE b.booking_id = ? AND b.user_id = ?
        LIMIT 1
    ";
    $stmt = mysqli_prepare($koneksi, $sql);
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, "ii", $booking_id, $user_id);
    }
}

$data = null;
if (!empty($stmt)) {
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    if ($res) {
        $data = mysqli_fetch_assoc($res) ?: null;
    }
    mysqli_stmt_close($stmt);
}

if (!$data) {
    echo "<script>alert('Data transaksi tidak ditemukan atau Anda tidak memiliki hak akses!'); window.location='index.php';</script>";
    exit;
}

$display_name = ($role === 'seller' || $role === 'admin')
    ? ucwords(strtolower((string)($data['customer_name'] ?? 'Pelanggan')))
    : $nama_user;

$wilayah_venue = trim((string)($data['wilayah'] ?? '')) !== ''
    ? trim((string)$data['wilayah'])
    : 'Kepulauan Bangka Belitung';
$lokasi_venue  = trim((string)($data['location'] ?? '-'));

$has_coords = (
    isset($data['latitude'], $data['longitude']) &&
    is_numeric($data['latitude']) &&
    is_numeric($data['longitude']) &&
    (float)$data['latitude'] != 0.0 &&
    (float)$data['longitude'] != 0.0
);
$lat_val = $has_coords ? (float)$data['latitude'] : null;
$lng_val = $has_coords ? (float)$data['longitude'] : null;

$b_date_str = trim((string)($data['booking_date'] ?? ''));
$b_date_ts  = $b_date_str !== '' ? strtotime($b_date_str) : false;
$tanggal_fmt = $b_date_ts ? date('d F Y', $b_date_ts) : '-';

$s_time_ts = ($b_date_ts && !empty($data['start_time'])) ? strtotime(date('Y-m-d', $b_date_ts) . ' ' . (string)$data['start_time']) : false;
$e_time_ts = ($b_date_ts && !empty($data['end_time'])) ? strtotime(date('Y-m-d', $b_date_ts) . ' ' . (string)$data['end_time']) : false;

$jam_fmt = ($s_time_ts && $e_time_ts)
    ? date('H:i', $s_time_ts) . ' - ' . date('H:i', $e_time_ts) . ' WIB'
    : '-';

$duration_hours = ($s_time_ts && $e_time_ts && $e_time_ts > $s_time_ts)
    ? max(1, (int)round(($e_time_ts - $s_time_ts) / 3600))
    : 1;

$method_map = [
    'qris'       => 'QRIS Instan',
    'gopay'      => 'GoPay / GoPay Later',
    'va_bca'     => 'BCA Virtual Account',
    'va_briva'   => 'BRI Virtual Account (BRIVA)',
    'va_lainnya' => 'Mandiri / BNI Virtual Account',
    'minimarket' => 'Minimarket Tunai',
];
$raw_pm = strtolower(trim((string)($data['payment_method'] ?? '')));
$payment_label = $raw_pm !== '' ? ($method_map[$raw_pm] ?? strtoupper($raw_pm)) : 'Transfer / Pembayaran Terdaftar';

$st_raw = strtolower(trim((string)($data['status'] ?? 'pending')));
$is_verified_ticket  = in_array($st_raw, ['confirmed', 'completed', 'approved'], true);
$is_cancelled_ticket = in_array($st_raw, ['cancelled', 'canceled', 'rejected', 'batal', 'expired'], true);

if ($is_verified_ticket) {
    $badge_class   = 'status-badge-paid';
    $badge_label   = '✓ TERVERIFIKASI';
    $hero_class    = '';
    $hero_icon     = '✓';
    $hero_title    = 'Tiket Valid & Terverifikasi!';
    $hero_desc     = 'Sesi lapangan di wilayah Kepulauan Bangka Belitung tercatat resmi pada sistem.';
    $pay_sub_label = 'Status: Pembayaran Terkonfirmasi';
} elseif ($is_cancelled_ticket) {
    $badge_class   = 'status-badge-cancelled';
    $badge_label   = '✕ DIBATALKAN';
    $hero_class    = 'is-cancelled';
    $hero_icon     = '✕';
    $hero_title    = 'Reservasi Dibatalkan';
    $hero_desc     = 'Sesi lapangan ini tidak aktif karena status reservasi dibatalkan atau ditolak.';
    $pay_sub_label = 'Status: Dibatalkan';
} else {
    $badge_class   = 'status-badge-pending';
    $badge_label   = '⏳ MENUNGGU KONFIRMASI';
    $hero_class    = 'is-pending';
    $hero_icon     = '⏳';
    $hero_title    = 'Reservasi Sedang Diverifikasi';
    $hero_desc     = 'Menunggu konfirmasi pengelola lapangan sebelum sesi dianggap sah.';
    $pay_sub_label = 'Status: Menunggu Verifikasi';
}

// Tentukan URL tombol kembali berdasarkan role
if ($role === 'admin') {
    $back_url = 'admin/admin_venues.php';
} elseif ($role === 'seller') {
    $back_url = 'owner_dashboard.php';
} else {
    $back_url = 'profile.php?tab=pesanan';
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>E-Ticket Lapangan - SewaSpot Geo Babel</title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --primary: #0F172A;
            --accent: #2563EB;
            --success: #059669;
            --success-bg: #ECFDF5;
            --pending-bg: #FFFBEB;
            --pending-txt: #B45309;
            --cancel-bg: #FEF2F2;
            --cancel-txt: #B91C1C;
            --bg-body: #F1F5F9;
            --card-bg: #FFFFFF;
            --border: #E2E8F0;
            --text-muted: #64748B;
        }

        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Plus Jakarta Sans', sans-serif; }
        body { background-color: var(--bg-body); color: var(--primary); padding: 30px 16px; min-height: 100vh; display: flex; flex-direction: column; align-items: center; justify-content: center; }

        .ticket-wrapper { max-width: 620px; width: 100%; background: var(--card-bg); border: 1px solid var(--border); border-radius: 24px; box-shadow: 0 20px 40px -10px rgba(15,23,42,0.08); overflow: hidden; position: relative; }

        .ticket-header { background: linear-gradient(135deg, #0F172A 0%, #1E293B 100%); color: white; padding: 28px 36px; display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; }
        .brand-logo { font-size: 20px; font-weight: 800; color: #60A5FA; display: flex; align-items: center; gap: 8px; text-decoration: none; }
        .status-badge-paid { background: rgba(5, 150, 105, 0.2); border: 1px solid #34D399; color: #34D399; padding: 6px 14px; border-radius: 30px; font-size: 12px; font-weight: 700; display: inline-flex; align-items: center; gap: 6px; }
        .status-badge-pending { background: rgba(245, 158, 11, 0.2); border: 1px solid #FBBF24; color: #FCD34D; padding: 6px 14px; border-radius: 30px; font-size: 12px; font-weight: 700; display: inline-flex; align-items: center; gap: 6px; }
        .status-badge-cancelled { background: rgba(239, 68, 68, 0.2); border: 1px solid #F87171; color: #FCA5A5; padding: 6px 14px; border-radius: 30px; font-size: 12px; font-weight: 700; display: inline-flex; align-items: center; gap: 6px; }

        .ticket-body { padding: 36px; }

        .success-hero { display: flex; align-items: center; gap: 16px; margin-bottom: 28px; background: var(--success-bg); border: 1px solid #A7F3D0; padding: 18px 22px; border-radius: 16px; }
        .success-hero.is-pending { background: var(--pending-bg); border-color: #FDE68A; }
        .success-hero.is-cancelled { background: var(--cancel-bg); border-color: #FECACA; }
        .success-icon { width: 44px; height: 44px; background: var(--success); color: white; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 20px; font-weight: 800; flex-shrink: 0; }
        .success-hero.is-pending .success-icon { background: #D97706; }
        .success-hero.is-cancelled .success-icon { background: #DC2626; }
        .success-text h2 { font-size: 16.5px; font-weight: 800; color: #065F46; }
        .success-hero.is-pending .success-text h2 { color: var(--pending-txt); }
        .success-hero.is-cancelled .success-text h2 { color: var(--cancel-txt); }
        .success-text p { font-size: 13px; color: #047857; margin-top: 2px; }
        .success-hero.is-pending .success-text p { color: #92400E; }
        .success-hero.is-cancelled .success-text p { color: #991B1B; }

        .booking-number-box { background: #F8FAFC; border: 2px dashed #CBD5E1; border-radius: 14px; padding: 16px; text-align: center; margin-bottom: 28px; }
        .code-title { font-size: 11.5px; text-transform: uppercase; font-weight: 700; color: var(--text-muted); letter-spacing: 0.5px; }
        .code-val { font-size: 22px; font-weight: 800; color: var(--accent); letter-spacing: 1px; margin-top: 4px; }

        .grid-details { display: flex; flex-direction: column; gap: 16px; margin-bottom: 30px; }
        .row-detail { display: flex; justify-content: space-between; align-items: flex-start; font-size: 14px; padding-bottom: 12px; border-bottom: 1px solid #F1F5F9; gap: 12px; }
        .label-detail { color: var(--text-muted); font-weight: 600; display: flex; align-items: center; gap: 8px; }
        .val-detail { font-weight: 800; color: var(--primary); text-align: right; }
        .coord-pill-ticket {
            display: inline-block; margin-top: 4px; font-size: 11px; color: #0f766e;
            background: #f0fdfa; border: 1px solid #ccfbf1; padding: 2px 8px; border-radius: 999px; font-weight: 700;
        }
        .route-link-ticket {
            display: inline-block; margin-top: 6px; font-size: 12px; color: var(--accent);
            font-weight: 700; text-decoration: none;
        }
        .route-link-ticket:hover { text-decoration: underline; }

        .total-payment-box { background: #F8FAFC; border: 1px solid var(--border); border-radius: 14px; padding: 20px; display: flex; justify-content: space-between; align-items: center; margin-bottom: 30px; }
        .total-label { font-size: 13px; font-weight: 700; color: var(--text-muted); text-transform: uppercase; }
        .total-val { font-size: 22px; font-weight: 800; color: var(--success); }

        .action-container { display: flex; gap: 14px; flex-wrap: wrap; }
        .btn-custom { flex: 1; min-width: 180px; padding: 15px; border-radius: 14px; font-weight: 700; font-size: 14px; text-align: center; text-decoration: none; cursor: pointer; transition: 0.2s; display: inline-flex; align-items: center; justify-content: center; gap: 8px; }
        .btn-home { background: var(--accent); color: white; border: none; box-shadow: 0 4px 12px rgba(37,99,235,0.25); }
        .btn-home:hover { background: #1D4ED8; }
        .btn-print { background: #FFFFFF; color: var(--primary); border: 1px solid var(--border); }
        .btn-print:hover { background: #F8FAFC; }

        .footer-note { text-align: center; font-size: 12.5px; color: var(--text-muted); margin-top: 24px; }

        @media print {
            body { background-color: #FFFFFF; padding: 0; }
            .ticket-wrapper { border: none; box-shadow: none; max-width: 100%; width: 100%; }
            .action-container, .footer-note, .route-link-ticket { display: none !important; }
            .ticket-header { background: #0F172A !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        }
    </style>
</head>
<body>

    <div class="ticket-wrapper">
        <div class="ticket-header">
            <a href="index.php" class="brand-logo"><span>⚡</span> SewaSpot Geo Babel</a>
            <div class="<?= htmlspecialchars($badge_class); ?>">
                <span><?= htmlspecialchars($badge_label); ?></span>
            </div>
        </div>

        <div class="ticket-body">
            <div class="success-hero <?= htmlspecialchars($hero_class); ?>">
                <div class="success-icon"><?= htmlspecialchars($hero_icon); ?></div>
                <div class="success-text">
                    <h2><?= htmlspecialchars($hero_title); ?></h2>
                    <p><?= htmlspecialchars($hero_desc); ?></p>
                </div>
            </div>

            <div class="booking-number-box">
                <div class="code-title">KODE BOOKING / TIKET LAPANGAN</div>
                <div class="code-val">SPOT-2026-<?= str_pad((string)$data['booking_id'], 5, '0', STR_PAD_LEFT); ?></div>
            </div>

            <div class="grid-details">
                <div class="row-detail">
                    <span class="label-detail"><span>👤</span> Pemesan</span>
                    <span class="val-detail"><?= htmlspecialchars($display_name); ?></span>
                </div>
                <div class="row-detail">
                    <span class="label-detail"><span>🏟️</span> Nama Lapangan</span>
                    <span class="val-detail"><?= htmlspecialchars((string)($data['venue_name'] ?? '-')); ?></span>
                </div>
                <div class="row-detail">
                    <span class="label-detail"><span>📍</span> Lokasi & Wilayah</span>
                    <div class="val-detail" style="font-size: 13px; max-width: 300px; font-weight: 600;">
                        <div><?= htmlspecialchars($lokasi_venue); ?></div>
                        <div style="font-size: 12px; color: var(--text-muted); margin-top: 2px;"><?= htmlspecialchars($wilayah_venue); ?></div>
                        <?php if ($has_coords): ?>
                            <span class="coord-pill-ticket"><?= number_format((float)$lat_val, 6); ?>, <?= number_format((float)$lng_val, 6); ?></span>
                            <div>
                                <a href="https://www.google.com/maps/dir/?api=1&destination=<?= $lat_val; ?>,<?= $lng_val; ?>" target="_blank" rel="noopener noreferrer" class="route-link-ticket">
                                    🧭 Buka Rute ke Lokasi &nearr;
                                </a>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="row-detail">
                    <span class="label-detail"><span>📅</span> Tanggal Sesi</span>
                    <span class="val-detail"><?= htmlspecialchars($tanggal_fmt); ?></span>
                </div>
                <div class="row-detail">
                    <span class="label-detail"><span>⏰</span> Jam Bermain</span>
                    <div class="val-detail">
                        <div><?= htmlspecialchars($jam_fmt); ?></div>
                        <div style="font-size: 11.5px; color: var(--text-muted); font-weight: 600;">Durasi: <?= $duration_hours; ?> Jam</div>
                    </div>
                </div>
                <div class="row-detail" style="border: none;">
                    <span class="label-detail"><span>💳</span> Metode Bayar</span>
                    <span class="val-detail"><?= htmlspecialchars($payment_label); ?></span>
                </div>
            </div>

            <div class="total-payment-box">
                <div>
                    <div class="total-label">Total Pembayaran</div>
                    <div style="font-size: 11.5px; color: var(--text-muted); margin-top: 2px;"><?= htmlspecialchars($pay_sub_label); ?></div>
                </div>
                <div class="total-val">Rp <?= number_format((int)($data['total_price'] ?? 0), 0, ',', '.'); ?></div>
            </div>

            <div class="action-container">
                <button type="button" onclick="window.print()" class="btn-custom btn-print">🖨️ Cetak Tiket</button>
                <a href="<?= htmlspecialchars($back_url); ?>" class="btn-custom btn-home">🏠 Kembali ke Dashboard</a>
            </div>

            <div class="footer-note">
                Sistem Informasi Geospasial & Reservasi Lapangan Kepulauan Bangka Belitung.
            </div>
        </div>
    </div>

</body>
</html>