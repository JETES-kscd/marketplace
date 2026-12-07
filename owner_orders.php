<?php
session_start();
require 'koneksi.php';

// Validasi Keamanan Akses (Harus Login sebagai Seller)
$session_role = strtolower(trim((string)($_SESSION['role'] ?? '')));
if (!isset($_SESSION['user_id']) || $session_role !== 'seller') {
    header("Location: login.php");
    exit;
}

$user_id     = (int)$_SESSION['user_id'];
$success_msg = "";
$error_msg   = "";

// Ambil flash message sekali pakai setelah redirect (PRG pattern)
if (!empty($_SESSION['orders_flash']) && is_array($_SESSION['orders_flash'])) {
    $flash = $_SESSION['orders_flash'];
    unset($_SESSION['orders_flash']);
    if (($flash['type'] ?? '') === 'success') {
        $success_msg = (string)($flash['message'] ?? '');
    } elseif (($flash['type'] ?? '') === 'error') {
        $error_msg = (string)($flash['message'] ?? '');
    }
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

// Cek ketersediaan tabel payments sekali saja
$has_payments_table = false;
$check_pay_tbl = mysqli_query($koneksi, "SHOW TABLES LIKE 'payments'");
if ($check_pay_tbl && mysqli_num_rows($check_pay_tbl) > 0) {
    $has_payments_table = true;
}

// Ambil parameter filter untuk dipertahankan setelah redirect
$raw_search   = isset($_GET['search']) ? trim((string)$_GET['search']) : '';
$raw_venue_id = isset($_GET['venue_id']) ? (int)$_GET['venue_id'] : 0;
$raw_status   = isset($_GET['status']) ? strtolower(trim((string)$_GET['status'])) : '';

$buildRedirectUrl = function () use ($raw_search, $raw_venue_id, $raw_status): string {
    $params = [];
    if ($raw_search !== '') {
        $params['search'] = $raw_search;
    }
    if ($raw_venue_id > 0) {
        $params['venue_id'] = $raw_venue_id;
    }
    if ($raw_status !== '') {
        $params['status'] = $raw_status;
    }
    return 'owner_orders.php' . (!empty($params) ? '?' . http_build_query($params) : '');
};

// PROSES AKSI SELLER (ACC ATAU TOLAK PESANAN VIA POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['order_action']) && isset($_POST['booking_id'])) {
    $action     = strtolower(trim((string)$_POST['order_action']));
    $booking_id = (int)$_POST['booking_id'];

    if ($booking_id > 0 && in_array($action, ['acc', 'tolak'], true)) {
        mysqli_begin_transaction($koneksi);

        try {
            $booking_info = null;
            $stmt_ver = mysqli_prepare($koneksi, "
                SELECT b.*
                FROM bookings b
                JOIN venues v ON b.venue_id = v.venue_id
                WHERE b.booking_id = ? AND v.seller_id = ?
                FOR UPDATE
            ");
            if (!$stmt_ver) {
                throw new Exception(mysqli_error($koneksi));
            }
            mysqli_stmt_bind_param($stmt_ver, "ii", $booking_id, $user_id);
            mysqli_stmt_execute($stmt_ver);
            $res_ver = mysqli_stmt_get_result($stmt_ver);
            if ($res_ver && ($row_v = mysqli_fetch_assoc($res_ver))) {
                $booking_info = $row_v;
            }
            mysqli_stmt_close($stmt_ver);

            if (!$booking_info) {
                throw new Exception("Pesanan tidak ditemukan atau bukan milik venue Anda.");
            }

            $current_st = strtolower(trim((string)($booking_info['status'] ?? '')));

            if ($action === 'acc') {
                if (in_array($current_st, ['confirmed', 'completed'], true)) {
                    throw new Exception("Pesanan ini sudah di-ACC sebelumnya.");
                }
                if (in_array($current_st, ['cancelled', 'canceled', 'rejected', 'batal'], true)) {
                    throw new Exception("Pesanan yang sudah dibatalkan/ditolak tidak dapat di-ACC.");
                }

                $v_id_chk   = (int)$booking_info['venue_id'];
                $b_date_chk = (string)$booking_info['booking_date'];
                $s_time_chk = (string)$booking_info['start_time'];
                $e_time_chk = (string)$booking_info['end_time'];

                $has_conflict = false;
                $stmt_conf = mysqli_prepare($koneksi, "
                    SELECT booking_id
                    FROM bookings
                    WHERE venue_id = ?
                      AND booking_id != ?
                      AND booking_date = ?
                      AND LOWER(TRIM(status)) IN ('confirmed', 'completed')
                      AND (? < end_time AND ? > start_time)
                    LIMIT 1
                ");
                if ($stmt_conf) {
                    mysqli_stmt_bind_param($stmt_conf, "iisss", $v_id_chk, $booking_id, $b_date_chk, $s_time_chk, $e_time_chk);
                    mysqli_stmt_execute($stmt_conf);
                    $res_conf = mysqli_stmt_get_result($stmt_conf);
                    if ($res_conf && mysqli_num_rows($res_conf) > 0) {
                        $has_conflict = true;
                    }
                    mysqli_stmt_close($stmt_conf);
                }

                if ($has_conflict) {
                    throw new Exception("Gagal ACC: slot waktu pada tanggal tersebut sudah terkonfirmasi untuk pesanan lain.");
                }

                $stmt_upd_b = mysqli_prepare($koneksi, "UPDATE bookings SET status = 'confirmed' WHERE booking_id = ?");
                if (!$stmt_upd_b) {
                    throw new Exception(mysqli_error($koneksi));
                }
                mysqli_stmt_bind_param($stmt_upd_b, "i", $booking_id);
                if (!mysqli_stmt_execute($stmt_upd_b)) {
                    $err = mysqli_stmt_error($stmt_upd_b);
                    mysqli_stmt_close($stmt_upd_b);
                    throw new Exception($err);
                }
                mysqli_stmt_close($stmt_upd_b);

                if ($has_payments_table) {
                    $stmt_chk_p = mysqli_prepare($koneksi, "SELECT payment_id FROM payments WHERE booking_id = ? LIMIT 1");
                    $pay_exists = false;
                    if ($stmt_chk_p) {
                        mysqli_stmt_bind_param($stmt_chk_p, "i", $booking_id);
                        mysqli_stmt_execute($stmt_chk_p);
                        $res_cp = mysqli_stmt_get_result($stmt_chk_p);
                        if ($res_cp && mysqli_num_rows($res_cp) > 0) {
                            $pay_exists = true;
                        }
                        mysqli_stmt_close($stmt_chk_p);
                    }

                    if ($pay_exists) {
                        $stmt_upd_p = mysqli_prepare($koneksi, "UPDATE payments SET payment_status = 'paid' WHERE booking_id = ?");
                        if (!$stmt_upd_p) {
                            throw new Exception(mysqli_error($koneksi));
                        }
                        mysqli_stmt_bind_param($stmt_upd_p, "i", $booking_id);
                        if (!mysqli_stmt_execute($stmt_upd_p)) {
                            $err = mysqli_stmt_error($stmt_upd_p);
                            mysqli_stmt_close($stmt_upd_p);
                            throw new Exception($err);
                        }
                        mysqli_stmt_close($stmt_upd_p);
                    } else {
                        $stmt_ins_p = mysqli_prepare($koneksi, "INSERT INTO payments (booking_id, payment_method, payment_status, payment_date) VALUES (?, 'qris', 'paid', NOW())");
                        if (!$stmt_ins_p) {
                            throw new Exception(mysqli_error($koneksi));
                        }
                        mysqli_stmt_bind_param($stmt_ins_p, "i", $booking_id);
                        if (!mysqli_stmt_execute($stmt_ins_p)) {
                            $err = mysqli_stmt_error($stmt_ins_p);
                            mysqli_stmt_close($stmt_ins_p);
                            throw new Exception($err);
                        }
                        mysqli_stmt_close($stmt_ins_p);
                    }
                }

                // Tambahkan poin loyalitas ke customer (1 poin setiap kelipatan Rp 10.000)
                $cust_id       = (int)$booking_info['user_id'];
                $total_bayar   = (int)($booking_info['total_price'] ?? 0);
                $earned_points = $total_bayar > 0 ? (int)floor($total_bayar / 10000) : 0;

                if ($earned_points > 0 && $cust_id > 0) {
                    $d_u = [];
                    $stmt_cu = mysqli_prepare($koneksi, "SELECT * FROM users WHERE user_id = ? LIMIT 1");
                    if ($stmt_cu) {
                        mysqli_stmt_bind_param($stmt_cu, "i", $cust_id);
                        mysqli_stmt_execute($stmt_cu);
                        $res_cu = mysqli_stmt_get_result($stmt_cu);
                        if ($res_cu && ($r_cu = mysqli_fetch_assoc($res_cu))) {
                            $d_u = $r_cu;
                        }
                        mysqli_stmt_close($stmt_cu);
                    }

                    $pts_col = null;
                    if (is_array($d_u)) {
                        if (array_key_exists('points', $d_u)) $pts_col = 'points';
                        elseif (array_key_exists('point', $d_u)) $pts_col = 'point';
                        elseif (array_key_exists('poin', $d_u)) $pts_col = 'poin';
                    }
                    if ($pts_col !== null) {
                        $stmt_pts = mysqli_prepare($koneksi, "UPDATE users SET `$pts_col` = COALESCE(`$pts_col`, 0) + ? WHERE user_id = ?");
                        if (!$stmt_pts) {
                            throw new Exception(mysqli_error($koneksi));
                        }
                        mysqli_stmt_bind_param($stmt_pts, "ii", $earned_points, $cust_id);
                        if (!mysqli_stmt_execute($stmt_pts)) {
                            $err = mysqli_stmt_error($stmt_pts);
                            mysqli_stmt_close($stmt_pts);
                            throw new Exception($err);
                        }
                        mysqli_stmt_close($stmt_pts);
                    }
                }

                mysqli_commit($koneksi);
                $_SESSION['orders_flash'] = [
                    'type'    => 'success',
                    'message' => 'Pesanan berhasil di-ACC! Slot lapangan resmi dikunci dan poin loyalitas telah diproses.'
                ];
            } else {
                if (in_array($current_st, ['confirmed', 'completed'], true)) {
                    throw new Exception("Pesanan yang sudah di-ACC tidak dapat ditolak langsung dari menu ini.");
                }
                if (in_array($current_st, ['cancelled', 'canceled', 'rejected', 'batal'], true)) {
                    throw new Exception("Pesanan ini sudah ditolak sebelumnya.");
                }

                $stmt_rej = mysqli_prepare($koneksi, "UPDATE bookings SET status = 'cancelled' WHERE booking_id = ?");
                if (!$stmt_rej) {
                    throw new Exception(mysqli_error($koneksi));
                }
                mysqli_stmt_bind_param($stmt_rej, "i", $booking_id);
                if (!mysqli_stmt_execute($stmt_rej)) {
                    $err = mysqli_stmt_error($stmt_rej);
                    mysqli_stmt_close($stmt_rej);
                    throw new Exception($err);
                }
                mysqli_stmt_close($stmt_rej);

                if ($has_payments_table) {
                    $stmt_pay_rej = mysqli_prepare($koneksi, "UPDATE payments SET payment_status = 'failed' WHERE booking_id = ?");
                    if ($stmt_pay_rej) {
                        mysqli_stmt_bind_param($stmt_pay_rej, "i", $booking_id);
                        mysqli_stmt_execute($stmt_pay_rej);
                        mysqli_stmt_close($stmt_pay_rej);
                    }
                }

                mysqli_commit($koneksi);
                $_SESSION['orders_flash'] = [
                    'type'    => 'success',
                    'message' => 'Pesanan berhasil ditolak/dibatalkan.'
                ];
            }
        } catch (Throwable $e) {
            mysqli_rollback($koneksi);
            $_SESSION['orders_flash'] = [
                'type'    => 'error',
                'message' => $e->getMessage()
            ];
        }
    }

    header("Location: " . $buildRedirectUrl());
    exit;
}

// Ambil profil seller yang sedang aktif
$owner_profile = [];
$stmt_op = mysqli_prepare($koneksi, "SELECT * FROM users WHERE user_id = ? LIMIT 1");
if ($stmt_op) {
    mysqli_stmt_bind_param($stmt_op, "i", $user_id);
    mysqli_stmt_execute($stmt_op);
    $res_op = mysqli_stmt_get_result($stmt_op);
    if ($res_op && ($r_op = mysqli_fetch_assoc($res_op))) {
        $owner_profile = $r_op;
    }
    mysqli_stmt_close($stmt_op);
}

// Ambil daftar venue milik seller ini untuk filter dropdown
$venues_list = [];
$stmt_vl = mysqli_prepare($koneksi, "SELECT venue_id, venue_name, wilayah FROM venues WHERE seller_id = ? ORDER BY venue_name ASC");
if ($stmt_vl) {
    mysqli_stmt_bind_param($stmt_vl, "i", $user_id);
    mysqli_stmt_execute($stmt_vl);
    $res_vl = mysqli_stmt_get_result($stmt_vl);
    while ($res_vl && ($v = mysqli_fetch_assoc($res_vl))) {
        $venues_list[] = $v;
    }
    mysqli_stmt_close($stmt_vl);
}
$selected_venue_id = $raw_venue_id;
$filter_status     = $raw_status;

// Query SQL Utama dengan prepared statement
$sql_query = "
    SELECT b.*, u.name AS customer_name, u.email AS customer_email, v.venue_name, v.location, v.wilayah
    FROM bookings b
    LEFT JOIN users u ON b.user_id = u.user_id
    JOIN venues v ON b.venue_id = v.venue_id
    WHERE v.seller_id = ?
";
$types_q  = "i";
$params_q = [$user_id];

if ($selected_venue_id > 0) {
    $sql_query .= " AND b.venue_id = ?";
    $types_q   .= "i";
    $params_q[] = $selected_venue_id;
}
if ($raw_search !== '') {
    $like_q = '%' . $raw_search . '%';
    $sql_query .= " AND (u.name LIKE ? OR u.email LIKE ? OR v.venue_name LIKE ? OR CAST(b.booking_id AS CHAR) LIKE ?)";
    $types_q   .= "ssss";
    $params_q[] = $like_q;
    $params_q[] = $like_q;
    $params_q[] = $like_q;
    $params_q[] = $like_q;
}
if ($filter_status === 'confirmed') {
    $sql_query .= " AND LOWER(TRIM(b.status)) IN ('confirmed', 'completed')";
} elseif ($filter_status === 'cancelled') {
    $sql_query .= " AND LOWER(TRIM(b.status)) IN ('cancelled', 'canceled', 'rejected', 'batal')";
} elseif ($filter_status !== '') {
    $sql_query .= " AND LOWER(TRIM(b.status)) = ?";
    $types_q   .= "s";
    $params_q[] = $filter_status;
}

$sql_query .= " ORDER BY b.booking_id DESC";

$bookings_list = [];
$stmt_list = mysqli_prepare($koneksi, $sql_query);
if ($stmt_list) {
    mysqli_stmt_bind_param($stmt_list, $types_q, ...$params_q);
    mysqli_stmt_execute($stmt_list);
    $res_list = mysqli_stmt_get_result($stmt_list);
    while ($res_list && ($row = mysqli_fetch_assoc($res_list))) {
        $bookings_list[] = $row;
    }
    mysqli_stmt_close($stmt_list);
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manajemen Pesanan Masuk - SewaSpot Mitra Babel</title>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --bg-main: #F8FAFC;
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
            --radius-lg: 12px;
            --radius-md: 8px;
            --shadow-card: 0 1px 3px 0 rgba(0, 0, 0, 0.05), 0 1px 2px -1px rgba(0, 0, 0, 0.05);
        }

        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Plus Jakarta Sans', sans-serif; }
        body { background-color: var(--bg-main); color: var(--text-main); display: flex; min-height: 100vh; overflow-x: hidden; }

        .sidebar {
            width: 260px; background: var(--bg-sidebar); border-right: 1px solid rgba(255,255,255,0.05);
            display: flex; flex-direction: column; justify-content: space-between; padding: 24px 16px;
            position: fixed; height: 100vh; z-index: 100; top: 0; left: 0;
        }
        .sidebar-top { display: flex; flex-direction: column; gap: 24px; }
        .logo-area { display: flex; align-items: center; gap: 10px; font-size: 17px; font-weight: 800; color: #FFFFFF; text-decoration: none; padding-left: 6px; }
        .logo-area span { background: rgba(37, 99, 235, 0.2); color: #60A5FA; padding: 6px; border-radius: 8px; }

        .menu-category { font-size: 10px; font-weight: 800; color: #475569; text-transform: uppercase; letter-spacing: 1px; margin-bottom: 6px; padding-left: 10px; }
        .sidebar-menu { display: flex; flex-direction: column; gap: 3px; list-style: none; }
        .menu-link {
            display: flex; align-items: center; gap: 10px; padding: 10px 12px; border-radius: var(--radius-md);
            color: #94A3B8; font-size: 13px; font-weight: 700; text-decoration: none; transition: 0.2s;
        }
        .menu-link:hover, .menu-link.active { background: rgba(37, 99, 235, 0.15); color: #60A5FA; }

        .sidebar-bottom { display: flex; flex-direction: column; gap: 10px; padding-top: 14px; border-top: 1px solid rgba(255,255,255,0.08); }
        .btn-logout-sidebar {
            display: flex; align-items: center; gap: 10px; padding: 10px 12px; border-radius: var(--radius-md);
            background: rgba(239, 68, 68, 0.1); color: #F87171; text-decoration: none; font-size: 13px; font-weight: 700; transition: 0.2s;
        }
        .btn-logout-sidebar:hover { background: rgba(239, 68, 68, 0.2); }

        .main-wrapper { margin-left: 260px; flex: 1; padding: 28px 36px; display: flex; flex-direction: column; gap: 20px; width: calc(100% - 260px); }

        .top-header { display: flex; justify-content: space-between; align-items: center; padding-bottom: 14px; border-bottom: 1px solid var(--border); }
        .header-title h1 { font-size: 20px; font-weight: 800; letter-spacing: -0.4px; color: var(--text-main); }
        .header-title p { font-size: 12.5px; color: var(--text-muted); margin-top: 2px; }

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

        .user-pill { display: flex; align-items: center; gap: 8px; background: var(--card-bg); border: 1px solid var(--border); padding: 5px 12px 5px 5px; border-radius: 30px; box-shadow: var(--shadow-card); }
        .user-avatar-sm { width: 30px; height: 30px; background: var(--accent); color: white; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-weight: 800; font-size: 12px; }

        .filter-toolbar {
            background: var(--card-bg); border: 1px solid var(--border); border-radius: var(--radius-lg);
            padding: 14px 18px; display: flex; justify-content: space-between; align-items: center; box-shadow: var(--shadow-card);
            gap: 14px; flex-wrap: wrap;
        }
        .search-input-group { display: flex; align-items: center; gap: 8px; background: #F8FAFC; border: 1px solid var(--border); border-radius: var(--radius-md); padding: 7px 12px; width: 260px; transition: 0.2s; }
        .search-input-group:focus-within { border-color: var(--accent); background: #FFFFFF; box-shadow: 0 0 0 3px rgba(37,99,235,0.1); }
        .search-input-group input { border: none; background: transparent; outline: none; font-size: 12.5px; width: 100%; font-weight: 600; color: var(--text-main); }

        .filter-select-group select { padding: 8px 12px; border: 1px solid var(--border); border-radius: var(--radius-md); background: #F8FAFC; font-size: 12.5px; font-weight: 700; outline: none; color: var(--text-main); cursor: pointer; transition: 0.2s; }
        .filter-select-group select:focus { border-color: var(--accent); background: #FFFFFF; }

        .table-card { background: var(--card-bg); border: 1px solid var(--border); border-radius: var(--radius-lg); padding: 20px; box-shadow: var(--shadow-card); }
        .table-responsive { width: 100%; overflow-x: auto; margin-top: 12px; }
        table { width: 100%; border-collapse: collapse; text-align: left; }
        th { background: #F8FAFC; color: var(--text-muted); font-size: 10.5px; text-transform: uppercase; font-weight: 800; padding: 10px 14px; border-bottom: 1px solid var(--border); letter-spacing: 0.5px; }
        td { padding: 14px; font-size: 13px; border-bottom: 1px solid var(--border); vertical-align: middle; color: var(--text-main); font-weight: 600; }
        tr:hover td { background: #F8FAFC; }

        .venue-sub-meta { font-size: 11px; color: var(--text-muted); font-weight: 500; margin-top: 2px; }

        .badge-status { padding: 4px 10px; border-radius: 20px; font-size: 11px; font-weight: 800; display: inline-flex; align-items: center; gap: 4px; white-space: nowrap; }
        .badge-pending { background: #FEF3C7; color: #B45309; border: 1px solid #FDE68A; }
        .badge-confirmed { background: #ECFDF5; color: #047857; border: 1px solid #A7F3D0; }
        .badge-cancelled { background: #FEE2E2; color: #B91C1C; border: 1px solid #FECACA; }

        .btn-acc { background: var(--success); color: white; padding: 6px 12px; border-radius: var(--radius-md); font-size: 11.5px; font-weight: 700; border: none; cursor: pointer; transition: 0.2s; box-shadow: 0 1px 2px rgba(5,150,105,0.2); }
        .btn-acc:hover { background: #047857; }
        .btn-tolak { background: var(--danger); color: white; padding: 6px 12px; border-radius: var(--radius-md); font-size: 11.5px; font-weight: 700; border: none; cursor: pointer; transition: 0.2s; box-shadow: 0 1px 2px rgba(220,38,38,0.2); }
        .btn-tolak:hover { background: #B91C1C; }
        .btn-ticket-sm { background: #EFF6FF; color: var(--accent); border: 1px solid #BFDBFE; padding: 6px 10px; border-radius: var(--radius-md); font-size: 11.5px; font-weight: 700; text-decoration: none; display: inline-flex; align-items: center; gap: 4px; transition: 0.2s; }
        .btn-ticket-sm:hover { background: #DBEAFE; }

        @media (max-width: 1100px) {
            .sidebar { width: 70px; padding: 20px 8px; }
            .sidebar .logo-area span:not(:first-child), .sidebar .menu-link span:not(:first-child), .sidebar .sidebar-text { display: none; }
            .main-wrapper { margin-left: 70px; width: calc(100% - 70px); padding: 20px; }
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
                    <li><a href="owner_dashboard.php" class="menu-link"><span>📊</span><span>Store Overview</span></a></li>
                    <li><a href="owner_orders.php" class="menu-link active"><span>📥</span><span>Pesanan Masuk</span></a></li>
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
                <h1>Manajemen Pesanan Masuk</h1>
                <p>Verifikasi pembayaran, setujui (ACC), atau tolak pesanan lapangan wilayah Kepulauan Bangka Belitung.</p>
            </div>
            <div class="header-right">
                <a href="owner_orders.php?status=pending" class="notification-bell-btn" title="Pesanan Menunggu ACC">
                    🔔
                    <?php if ($jumlah_notif_pending > 0): ?>
                        <span class="notification-badge"><?= $jumlah_notif_pending; ?></span>
                    <?php endif; ?>
                </a>

                <div class="user-pill">
                    <div class="user-avatar-sm"><?= strtoupper(substr((string)($owner_profile['name'] ?? 'M'), 0, 1)); ?></div>
                    <span style="font-size: 12.5px; font-weight: 700;"><?= htmlspecialchars((string)($owner_profile['name'] ?? 'Mitra')); ?></span>
                </div>
            </div>
        </header>

        <form method="GET" action="owner_orders.php" class="filter-toolbar">
            <div style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap;">
                <div class="search-input-group">
                    <span>🔍</span>
                    <input type="text" name="search" placeholder="Cari pemesan, venue, atau ID..." value="<?= htmlspecialchars($raw_search); ?>">
                </div>
                <?php if (!empty($venues_list)): ?>
                <div class="filter-select-group">
                    <select name="venue_id" onchange="this.form.submit()">
                        <option value="0">Semua Venue Saya</option>
                        <?php foreach ($venues_list as $vn): ?>
                            <option value="<?= (int)$vn['venue_id']; ?>" <?= ($selected_venue_id === (int)$vn['venue_id']) ? 'selected' : ''; ?>>
                                <?= htmlspecialchars((string)$vn['venue_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
                <div class="filter-select-group">
                    <select name="status" onchange="this.form.submit()">
                        <option value="">Semua Status</option>
                        <option value="pending" <?= ($filter_status === 'pending') ? 'selected' : ''; ?>>Menunggu ACC (Pending)</option>
                        <option value="confirmed" <?= ($filter_status === 'confirmed') ? 'selected' : ''; ?>>Terkonfirmasi (ACC)</option>
                        <option value="cancelled" <?= ($filter_status === 'cancelled') ? 'selected' : ''; ?>>Ditolak</option>
                    </select>
                </div>
            </div>
            <div style="display: flex; gap: 8px; align-items: center;">
                <button type="submit" style="background: var(--accent); color: white; border: none; padding: 8px 16px; border-radius: var(--radius-md); font-weight: 700; font-size: 12.5px; cursor: pointer; transition: 0.2s;">Filter Data</button>
                <?php if ($raw_search !== '' || $filter_status !== '' || $selected_venue_id > 0): ?>
                    <a href="owner_orders.php" style="font-size: 12px; color: var(--danger); font-weight: 700; text-decoration: none; padding: 6px 10px;">Reset</a>
                <?php endif; ?>
            </div>
        </form>

        <form id="orderActionForm" method="POST" action="<?= htmlspecialchars($buildRedirectUrl()); ?>" style="display: none;">
            <input type="hidden" name="order_action" id="orderActionInput" value="">
            <input type="hidden" name="booking_id" id="orderBookingIdInput" value="">
        </form>

        <div class="table-card">
            <div style="display: flex; justify-content: space-between; align-items: center;">
                <div style="font-size: 14px; font-weight: 800; color: var(--text-main); display: flex; align-items: center; gap: 6px;">
                    <span>📋</span> Daftar Verifikasi & Riwayat Pesanan Masuk
                </div>
                <span style="font-size: 12px; color: var(--text-muted); font-weight: 700; background: #F1F5F9; padding: 4px 10px; border-radius: 20px;">Total: <?= count($bookings_list); ?> Sesi</span>
            </div>

            <div class="table-responsive">
                <?php if (!empty($bookings_list)): ?>
                    <table>
                        <thead>
                            <tr>
                                <th>ID Booking</th>
                                <th>Nama Pemesan (User)</th>
                                <th>Lapangan & Wilayah</th>
                                <th>Tanggal Main</th>
                                <th>Jam Sesi</th>
                                <th>Total Bayar</th>
                                <th>Status</th>
                                <th style="text-align: center;">Aksi Seller</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($bookings_list as $row):
                                $wil_txt = trim((string)($row['wilayah'] ?? ''));
                                $loc_txt = trim((string)($row['location'] ?? ''));
                            ?>
                            <tr>
                                <td><b style="color: var(--accent);">#SPOT-<?= str_pad((string)$row['booking_id'], 5, '0', STR_PAD_LEFT); ?></b></td>
                                <td>
                                    <div style="font-weight: 700;"><?= htmlspecialchars((string)($row['customer_name'] ?? 'Pelanggan')); ?></div>
                                    <div style="font-size: 11px; color: var(--text-muted);"><?= htmlspecialchars((string)($row['customer_email'] ?? '-')); ?></div>
                                </td>
                                <td>
                                    <span style="font-weight: 700; color: var(--text-main);"><?= htmlspecialchars((string)$row['venue_name']); ?></span>
                                    <?php if ($wil_txt !== '' || $loc_txt !== ''): ?>
                                        <div class="venue-sub-meta">📍 <?= htmlspecialchars($wil_txt !== '' ? $wil_txt . ' • ' . $loc_txt : $loc_txt); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td style="white-space: nowrap; font-weight: 500;"><?= date('d M Y', strtotime((string)$row['booking_date'])); ?></td>
                                <td style="white-space: nowrap; font-weight: 500;"><?= date('H:i', strtotime((string)$row['start_time'])); ?> - <?= date('H:i', strtotime((string)$row['end_time'])); ?> WIB</td>
                                <td style="white-space: nowrap;"><b style="color: var(--text-main);">Rp <?= number_format((int)($row['total_price'] ?? 0), 0, ',', '.'); ?></b></td>
                                <td>
                                    <?php
                                        $st = strtolower(trim((string)($row['status'] ?? 'pending')));
                                        if ($st === 'pending') {
                                            echo '<span class="badge-status badge-pending">⏳ Menunggu ACC</span>';
                                        } elseif ($st === 'confirmed' || $st === 'completed') {
                                            echo '<span class="badge-status badge-confirmed">✓ Dikonfirmasi (ACC)</span>';
                                        } else {
                                            echo '<span class="badge-status badge-cancelled">✕ Ditolak</span>';
                                        }
                                    ?>
                                </td>
                                <td style="text-align: center;">
                                    <div style="display: flex; justify-content: center; gap: 6px; align-items: center;">
                                        <?php if ($st === 'pending'): ?>
                                            <button type="button" class="btn-acc" onclick="konfirmasiAksi('acc', <?= (int)$row['booking_id']; ?>)">
                                                ✓ ACC
                                            </button>
                                            <button type="button" class="btn-tolak" onclick="konfirmasiAksi('tolak', <?= (int)$row['booking_id']; ?>)">
                                                ✕ Tolak
                                            </button>
                                        <?php elseif ($st === 'confirmed' || $st === 'completed'): ?>
                                            <span style="font-size: 11.5px; color: var(--success); font-weight: 700;">Sudah Di-ACC</span>
                                            <a href="success.php?id=<?= (int)$row['booking_id']; ?>" target="_blank" rel="noopener noreferrer" class="btn-ticket-sm" style="margin-left: 4px;">
                                                🔍 Tiket
                                            </a>
                                        <?php else: ?>
                                            <span style="font-size: 11.5px; color: var(--danger); font-weight: 700;">Ditolak</span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php else: ?>
                    <div style="text-align: center; padding: 40px 20px; color: var(--text-muted);">
                        <div style="font-size: 32px; margin-bottom: 6px;">📂</div>
                        <div style="font-weight: 700; font-size: 13.5px;">Tidak Ada Pesanan Ditemukan</div>
                        <p style="font-size: 12px; margin-top: 2px;">Belum ada pesanan masuk atau hasil pencarian tidak cocok.</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>

    </div>

    <script>
        function konfirmasiAksi(action, bookingId) {
            const isAcc = (action === 'acc');
            Swal.fire({
                title: isAcc ? 'Konfirmasi ACC Pesanan?' : 'Tolak Pesanan Ini?',
                text: isAcc
                    ? 'Slot lapangan akan resmi dikunci dan poin loyalitas akan ditambahkan ke user.'
                    : 'Pesanan ini akan ditandai sebagai ditolak/dibatalkan.',
                icon: isAcc ? 'question' : 'warning',
                showCancelButton: true,
                confirmButtonColor: isAcc ? '#059669' : '#DC2626',
                cancelButtonColor: '#64748B',
                confirmButtonText: isAcc ? 'Ya, ACC Pesanan' : 'Ya, Tolak',
                cancelButtonText: 'Batal',
                reverseButtons: true
            }).then((result) => {
                if (result.isConfirmed) {
                    document.getElementById('orderActionInput').value = action;
                    document.getElementById('orderBookingIdInput').value = bookingId;
                    document.getElementById('orderActionForm').submit();
                }
            });
        }

        <?php if ($success_msg !== ''): ?>
        Swal.fire({
            icon: 'success',
            title: 'Berhasil!',
            text: <?= json_encode($success_msg); ?>,
            timer: 2000,
            timerProgressBar: true,
            showConfirmButton: false
        });
        <?php elseif ($error_msg !== ''): ?>
        Swal.fire({
            icon: 'warning',
            title: 'Tidak Dapat Diproses',
            text: <?= json_encode($error_msg); ?>,
            confirmButtonText: 'OK'
        });
        <?php endif; ?>
    </script>
</body>
</html>