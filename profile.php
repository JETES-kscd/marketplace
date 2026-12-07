<?php
session_start();
require 'koneksi.php';

// Pastikan user sudah login
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

$user_id = (int)$_SESSION['user_id'];

// Ambil flash message sekali pakai (PRG pattern)
$flash_success = '';
$flash_error   = '';
if (!empty($_SESSION['profile_flash']) && is_array($_SESSION['profile_flash'])) {
    $pf = $_SESSION['profile_flash'];
    unset($_SESSION['profile_flash']);
    if (($pf['type'] ?? '') === 'success') {
        $flash_success = (string)($pf['message'] ?? '');
    } elseif (($pf['type'] ?? '') === 'error') {
        $flash_error = (string)($pf['message'] ?? '');
    }
}

// Proses pembaruan profil / password pada tab Pengaturan Akun
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_profile'])) {
    $new_name     = trim((string)($_POST['name'] ?? ''));
    $new_email    = trim((string)($_POST['email'] ?? ''));
    $new_password = (string)($_POST['password'] ?? '');

    if ($new_name === '' || $new_email === '' || !filter_var($new_email, FILTER_VALIDATE_EMAIL)) {
        $_SESSION['profile_flash'] = [
            'type'    => 'error',
            'message' => 'Nama lengkap dan alamat email yang valid wajib diisi.'
        ];
    } else {
        $dup_found = false;
        $stmt_dup = mysqli_prepare($koneksi, "SELECT user_id FROM users WHERE email = ? AND user_id != ? LIMIT 1");
        if ($stmt_dup) {
            mysqli_stmt_bind_param($stmt_dup, "si", $new_email, $user_id);
            mysqli_stmt_execute($stmt_dup);
            $res_dup = mysqli_stmt_get_result($stmt_dup);
            if ($res_dup && mysqli_num_rows($res_dup) > 0) {
                $dup_found = true;
            }
            mysqli_stmt_close($stmt_dup);
        }

        if ($dup_found) {
            $_SESSION['profile_flash'] = [
                'type'    => 'error',
                'message' => 'Email tersebut sudah digunakan oleh akun lain.'
            ];
        } else {
            if ($new_password !== '') {
                if (strlen($new_password) < 6) {
                    $_SESSION['profile_flash'] = [
                        'type'    => 'error',
                        'message' => 'Password baru minimal terdiri dari 6 karakter.'
                    ];
                    header("Location: profile.php?tab=pengaturan");
                    exit;
                }
                $hashed_pw = password_hash($new_password, PASSWORD_DEFAULT);
                $stmt_upd = mysqli_prepare($koneksi, "UPDATE users SET name = ?, email = ?, password = ? WHERE user_id = ?");
                $upd_ok = false;
                $upd_err = '';
                if ($stmt_upd) {
                    mysqli_stmt_bind_param($stmt_upd, "sssi", $new_name, $new_email, $hashed_pw, $user_id);
                    $upd_ok = mysqli_stmt_execute($stmt_upd);
                    if (!$upd_ok) {
                        $upd_err = mysqli_stmt_error($stmt_upd);
                    }
                    mysqli_stmt_close($stmt_upd);
                } else {
                    $upd_err = mysqli_error($koneksi);
                }
            } else {
                $stmt_upd = mysqli_prepare($koneksi, "UPDATE users SET name = ?, email = ? WHERE user_id = ?");
                $upd_ok = false;
                $upd_err = '';
                if ($stmt_upd) {
                    mysqli_stmt_bind_param($stmt_upd, "ssi", $new_name, $new_email, $user_id);
                    $upd_ok = mysqli_stmt_execute($stmt_upd);
                    if (!$upd_ok) {
                        $upd_err = mysqli_stmt_error($stmt_upd);
                    }
                    mysqli_stmt_close($stmt_upd);
                } else {
                    $upd_err = mysqli_error($koneksi);
                }
            }

            if ($upd_ok) {
                $_SESSION['name']  = $new_name;
                $_SESSION['email'] = $new_email;
                $_SESSION['profile_flash'] = [
                    'type'    => 'success',
                    'message' => 'Informasi profil Anda berhasil diperbarui.'
                ];
            } else {
                $_SESSION['profile_flash'] = [
                    'type'    => 'error',
                    'message' => 'Gagal memperbarui profil: ' . $upd_err
                ];
            }
        }
    }

    header("Location: profile.php?tab=pengaturan");
    exit;
}

// Ambil data user secara real dari database (Mendukung fleksibilitas nama kolom poin)
$user_data = [];
$stmt_u = mysqli_prepare($koneksi, "SELECT * FROM users WHERE user_id = ? LIMIT 1");
if ($stmt_u) {
    mysqli_stmt_bind_param($stmt_u, "i", $user_id);
    mysqli_stmt_execute($stmt_u);
    $res_u = mysqli_stmt_get_result($stmt_u);
    if ($res_u && ($row_u = mysqli_fetch_assoc($res_u))) {
        $user_data = $row_u;
    }
    mysqli_stmt_close($stmt_u);
}

$nama_user  = (string)($user_data['name'] ?? ($_SESSION['name'] ?? ($_SESSION['user_name'] ?? 'Pengguna')));
$email_user = (string)($user_data['email'] ?? ($_SESSION['email'] ?? 'user@sewaspot.local'));

// Deteksi nama kolom poin di database secara fleksibel (points / point / poin)
$db_points = 0;
if (isset($user_data['points'])) {
    $db_points = max(0, (int)$user_data['points']);
} elseif (isset($user_data['point'])) {
    $db_points = max(0, (int)$user_data['point']);
} elseif (isset($user_data['poin'])) {
    $db_points = max(0, (int)$user_data['poin']);
}

// Ambil riwayat pesanan (bookings) milik user ini beserta informasi venue
$total_pesanan     = 0;
$total_pengeluaran = 0;
$bookings_data     = [];
$excluded_statuses = ['cancelled', 'canceled', 'rejected', 'batal', 'expired'];

$stmt_b = mysqli_prepare($koneksi, "
    SELECT b.*, v.venue_name, v.location, v.wilayah, v.latitude, v.longitude
    FROM bookings b
    LEFT JOIN venues v ON b.venue_id = v.venue_id
    WHERE b.user_id = ?
    ORDER BY b.booking_id DESC
");
if ($stmt_b) {
    mysqli_stmt_bind_param($stmt_b, "i", $user_id);
    mysqli_stmt_execute($stmt_b);
    $res_b = mysqli_stmt_get_result($stmt_b);
    while ($res_b && ($row = mysqli_fetch_assoc($res_b))) {
        $total_pesanan++;
        $st_lower = strtolower(trim((string)($row['status'] ?? '')));
        if (!in_array($st_lower, $excluded_statuses, true)) {
            $total_pengeluaran += (int)($row['total_price'] ?? 0);
        }
        $bookings_data[] = $row;
    }
    mysqli_stmt_close($stmt_b);
}

$total_poin = $db_points;

// Tab aktif dari query string (?tab=dashboard|pesanan|pengaturan)
$requested_tab = strtolower(trim((string)($_GET['tab'] ?? 'dashboard')));
$active_tab    = in_array($requested_tab, ['dashboard', 'pesanan', 'pengaturan'], true) ? $requested_tab : 'dashboard';

// --- LOGIKA GRAFIK REAL-TIME 7 HARI TERAKHIR ---
$chart_data = [];
$max_spent  = 1;
$indo_days  = ['Mon' => 'Sen', 'Tue' => 'Sel', 'Wed' => 'Rab', 'Thu' => 'Kam', 'Fri' => 'Jum', 'Sat' => 'Sab', 'Sun' => 'Min'];

for ($i = 6; $i >= 0; $i--) {
    $date_key = date('Y-m-d', strtotime("-$i days"));
    $day_name = date('D', strtotime($date_key));
    $day_label = $indo_days[$day_name] ?? $day_name;

    $chart_data[$date_key] = [
        'label' => $day_label,
        'date'  => date('d M Y', strtotime($date_key)),
        'total' => 0,
        'count' => 0
    ];
}

foreach ($bookings_data as $b) {
    $b_date   = (string)($b['booking_date'] ?? '');
    $st_lower = strtolower(trim((string)($b['status'] ?? '')));
    if (isset($chart_data[$b_date]) && !in_array($st_lower, $excluded_statuses, true)) {
        $chart_data[$b_date]['total'] += (int)($b['total_price'] ?? 0);
        $chart_data[$b_date]['count'] += 1;
    }
}

foreach ($chart_data as $cd) {
    if ($cd['total'] > $max_spent) {
        $max_spent = $cd['total'];
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Profil & Riwayat Sewa - SewaSpot Geo Babel</title>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --bg-main: #0B0F19;
            --bg-sidebar: #111827;
            --card-bg: #161E2E;
            --card-hover: #1E293B;
            --accent: #6366F1;
            --accent-hover: #4F46E5;
            --text-main: #F8FAFC;
            --text-muted: #94A3B8;
            --border: rgba(255, 255, 255, 0.08);
            --success: #10B981;
            --warning: #F59E0B;
            --danger: #EF4444;
            --radius-lg: 20px;
            --radius-md: 12px;
            --shadow-glow: 0 10px 30px -10px rgba(99, 102, 241, 0.3);
        }

        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Plus Jakarta Sans', sans-serif; }
        body { background-color: var(--bg-main); color: var(--text-main); min-height: 100vh; display: flex; overflow-x: hidden; }

        .sidebar {
            width: 260px; background: var(--bg-sidebar); border-right: 1px solid var(--border);
            display: flex; flex-direction: column; justify-content: space-between; padding: 28px 20px;
            position: fixed; height: 100vh; z-index: 100;
        }
        .sidebar-top { display: flex; flex-direction: column; gap: 32px; }
        .logo-area { display: flex; align-items: center; gap: 10px; font-size: 20px; font-weight: 800; color: #FFFFFF; text-decoration: none; padding-left: 8px; }
        .geo-tag-side {
            font-size: 11px; color: #93C5FD; background: rgba(37, 99, 235, 0.16);
            border: 1px solid rgba(59, 130, 246, 0.35); padding: 4px 10px; border-radius: 999px;
            font-weight: 700; display: inline-block; margin-left: 8px;
        }

        .sidebar-menu { display: flex; flex-direction: column; gap: 6px; list-style: none; }
        .menu-link {
            display: flex; align-items: center; gap: 12px; padding: 12px 16px; border-radius: var(--radius-md);
            color: var(--text-muted); font-size: 13.5px; font-weight: 700; text-decoration: none; transition: all 0.2s; cursor: pointer;
        }
        .menu-link:hover, .menu-link.active { background: rgba(99, 102, 241, 0.15); color: #818CF8; }
        .menu-link span:first-child { font-size: 16px; }

        .user-mini-profile {
            display: flex; align-items: center; gap: 12px; padding: 12px; background: rgba(255,255,255,0.03);
            border: 1px solid var(--border); border-radius: var(--radius-md);
        }
        .mini-avatar {
            width: 38px; height: 38px; background: var(--accent); color: white; border-radius: 50%;
            display: flex; align-items: center; justify-content: center; font-weight: 800; font-size: 15px; flex-shrink: 0;
        }

        .main-wrapper { margin-left: 260px; flex: 1; padding: 32px 40px; display: flex; flex-direction: column; gap: 28px; }

        .top-header { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; }
        .greeting-text h1 { font-size: 24px; font-weight: 800; letter-spacing: -0.5px; }
        .greeting-text p { font-size: 13.5px; color: var(--text-muted); margin-top: 4px; }
        .top-action-btns { display: flex; align-items: center; gap: 12px; }
        .btn-primary-action {
            background: var(--accent); color: white; padding: 10px 20px; border-radius: var(--radius-md);
            font-size: 13.5px; font-weight: 700; text-decoration: none; box-shadow: var(--shadow-glow); transition: 0.2s;
            cursor: pointer; display: inline-block;
        }
        .btn-primary-action:hover { background: var(--accent-hover); transform: translateY(-1px); }

        .tab-panel { display: none; flex-direction: column; gap: 24px; }
        .tab-panel.active { display: flex; animation: fadeIn 0.3s ease; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(8px); } to { opacity: 1; transform: translateY(0); } }

        .metrics-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 20px; }
        .metric-card {
            background: var(--card-bg); border: 1px solid var(--border); border-radius: var(--radius-lg);
            padding: 22px; display: flex; flex-direction: column; gap: 12px; position: relative; overflow: hidden;
            box-shadow: 0 4px 20px rgba(0,0,0,0.2); transition: 0.2s;
        }
        .metric-card:hover { border-color: rgba(99, 102, 241, 0.4); transform: translateY(-2px); }
        .metric-top { display: flex; justify-content: space-between; align-items: center; }
        .metric-lbl { font-size: 11.5px; font-weight: 800; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.5px; }
        .metric-icon-box { width: 36px; height: 36px; background: rgba(99, 102, 241, 0.1); color: #818CF8; border-radius: 10px; display: flex; align-items: center; justify-content: center; font-size: 16px; }
        .metric-val { font-size: 24px; font-weight: 800; color: #FFFFFF; letter-spacing: -0.5px; }

        .dashboard-grid-main { display: grid; grid-template-columns: 2fr 1fr; gap: 24px; }

        .analytics-card {
            background: var(--card-bg); border: 1px solid var(--border); border-radius: var(--radius-lg);
            padding: 24px; box-shadow: 0 4px 20px rgba(0,0,0,0.2); position: relative;
        }
        .card-header-flex { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; flex-wrap: wrap; gap: 8px; }
        .card-title { font-size: 16px; font-weight: 800; color: #FFFFFF; display: flex; align-items: center; gap: 8px; }

        .chart-bars-container { display: flex; align-items: flex-end; justify-content: space-between; height: 160px; padding-top: 20px; border-bottom: 1px solid var(--border); gap: 12px; }
        .bar-col { flex: 1; display: flex; flex-direction: column; align-items: center; gap: 8px; height: 100%; justify-content: flex-end; position: relative; cursor: pointer; }
        .bar-fill { width: 100%; max-width: 28px; background: linear-gradient(180deg, #818CF8 0%, #4F46E5 100%); border-radius: 6px 6px 0 0; transition: height 0.5s ease; }
        .bar-fill.empty { background: rgba(255,255,255,0.05); min-height: 4px; }
        .bar-label { font-size: 10.5px; color: var(--text-muted); font-weight: 700; }

        .bar-col:hover .bar-tooltip { opacity: 1; visibility: visible; transform: translateY(0); }
        .bar-tooltip {
            position: absolute; bottom: 100%; left: 50%; transform: translateX(-50%) translateY(5px);
            background: #0F172A; border: 1px solid var(--accent); color: white; padding: 6px 10px;
            border-radius: 8px; font-size: 11px; white-space: nowrap; pointer-events: none;
            opacity: 0; visibility: hidden; transition: all 0.2s ease; z-index: 10; box-shadow: 0 4px 12px rgba(0,0,0,0.4);
        }

        .quick-widget-card {
            background: linear-gradient(135deg, #1E1B4B 0%, #111827 100%);
            border: 1px solid rgba(99, 102, 241, 0.3); border-radius: var(--radius-lg); padding: 24px;
            display: flex; flex-direction: column; justify-content: space-between; box-shadow: var(--shadow-glow);
        }

        .table-card {
            background: var(--card-bg); border: 1px solid var(--border); border-radius: var(--radius-lg);
            padding: 24px; box-shadow: 0 4px 20px rgba(0,0,0,0.2);
        }
        .table-responsive { width: 100%; overflow-x: auto; margin-top: 16px; }
        table { width: 100%; border-collapse: collapse; text-align: left; }
        th { background: rgba(255,255,255,0.02); color: var(--text-muted); font-size: 11px; text-transform: uppercase; font-weight: 800; padding: 12px 16px; border-bottom: 1px solid var(--border); letter-spacing: 0.5px; }
        td { padding: 16px; font-size: 13.5px; border-bottom: 1px solid var(--border); vertical-align: middle; color: var(--text-main); font-weight: 600; }
        tr:hover td { background: rgba(255,255,255,0.01); }

        .venue-loc-sub { font-size: 11.5px; color: var(--text-muted); margin-top: 3px; font-weight: 500; }
        .btn-map-link {
            display: inline-block; margin-top: 5px; font-size: 11.5px; color: #93C5FD;
            text-decoration: none; font-weight: 700;
        }
        .btn-map-link:hover { text-decoration: underline; }

        .badge-status { padding: 5px 12px; border-radius: 20px; font-size: 11px; font-weight: 800; display: inline-flex; align-items: center; gap: 4px; white-space: nowrap; }
        .badge-pending { background: rgba(245, 158, 11, 0.15); color: #FBBF24; border: 1px solid rgba(245, 158, 11, 0.3); }
        .badge-confirmed { background: rgba(16, 185, 129, 0.15); color: #34D399; border: 1px solid rgba(16, 185, 129, 0.3); }
        .badge-cancelled { background: rgba(239, 68, 68, 0.15); color: #F87171; border: 1px solid rgba(239, 68, 68, 0.3); }

        .btn-ticket {
            background: rgba(99, 102, 241, 0.15); color: #818CF8; border: 1px solid rgba(99, 102, 241, 0.3);
            padding: 7px 14px; border-radius: 8px; font-size: 12px; font-weight: 800; text-decoration: none;
            display: inline-flex; align-items: center; gap: 5px; transition: 0.2s;
        }
        .btn-ticket:hover { background: var(--accent); color: white; }

        .settings-form-card {
            background: var(--card-bg); border: 1px solid var(--border); border-radius: var(--radius-lg); padding: 32px;
        }
        .form-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-bottom: 20px; }
        .form-group { margin-bottom: 20px; }
        .form-group label { display: block; font-size: 11.5px; font-weight: 800; color: var(--text-muted); margin-bottom: 8px; text-transform: uppercase; letter-spacing: 0.5px; }
        .form-group input {
            width: 100%; padding: 13px 16px; background: rgba(255,255,255,0.03); border: 1px solid var(--border);
            border-radius: var(--radius-md); color: #FFFFFF; font-size: 14px; font-weight: 600; outline: none; transition: 0.2s;
        }
        .form-group input:focus { border-color: var(--accent); background: rgba(99, 102, 241, 0.05); }

        @media (max-width: 1024px) {
            .sidebar { width: 80px; padding: 20px 10px; }
            .sidebar .logo-area span:not(:first-child), .sidebar .geo-tag-side, .sidebar .menu-link span:not(:first-child), .sidebar .user-info { display: none; }
            .main-wrapper { margin-left: 80px; padding: 20px; }
            .metrics-grid { grid-template-columns: repeat(2, 1fr); }
            .dashboard-grid-main { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>

    <aside class="sidebar">
        <div class="sidebar-top">
            <div>
                <a href="index.php" class="logo-area">
                    <span>⚡</span>
                    <span>SewaSpot</span>
                </a>
                <span class="geo-tag-side">Kep. Bangka Belitung</span>
            </div>

            <ul class="sidebar-menu">
                <li><a class="menu-link <?= ($active_tab === 'dashboard') ? 'active' : ''; ?>" data-tab="dashboard" onclick="switchTab('dashboard', this)"><span>📊</span><span>Ringkasan</span></a></li>
                <li><a class="menu-link <?= ($active_tab === 'pesanan') ? 'active' : ''; ?>" data-tab="pesanan" onclick="switchTab('pesanan', this)"><span>🎫</span><span>Riwayat Sewa</span></a></li>
                <li><a class="menu-link <?= ($active_tab === 'pengaturan') ? 'active' : ''; ?>" data-tab="pengaturan" onclick="switchTab('pengaturan', this)"><span>⚙️</span><span>Pengaturan Akun</span></a></li>
                <li><a href="index.php" class="menu-link"><span>🗺️</span><span>Peta & Lapangan</span></a></li>
            </ul>
        </div>

        <div style="display: flex; flex-direction: column; gap: 16px;">
            <div class="user-mini-profile">
                <div class="mini-avatar"><?= strtoupper(substr($nama_user, 0, 1)); ?></div>
                <div class="user-info" style="overflow: hidden;">
                    <div style="font-size: 13px; font-weight: 800; color: white; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;"><?= htmlspecialchars($nama_user); ?></div>
                    <div style="font-size: 11px; color: var(--success); font-weight: 700;">● Akun Aktif</div>
                </div>
            </div>
            <a href="logout.php" class="menu-link" style="color: var(--danger); justify-content: center; background: rgba(239, 68, 68, 0.1);"><span>🚪</span><span>Keluar</span></a>
        </div>
    </aside>

    <div class="main-wrapper">

        <header class="top-header">
            <div class="greeting-text">
                <h1>Halo, <?= htmlspecialchars($nama_user); ?> 👋</h1>
                <p>Pantau riwayat reservasi lapangan di Kepulauan Bangka Belitung, poin reward, dan informasi akun Anda.</p>
            </div>
            <div class="top-action-btns">
                <a href="index.php" class="btn-primary-action">+ Cari & Sewa Lapangan</a>
            </div>
        </header>

        <!-- TAB 1: RINGKASAN -->
        <div id="tab-dashboard" class="tab-panel <?= ($active_tab === 'dashboard') ? 'active' : ''; ?>">

            <div class="metrics-grid">
                <div class="metric-card">
                    <div class="metric-top">
                        <span class="metric-lbl">Total Sesi Booking</span>
                        <div class="metric-icon-box">📅</div>
                    </div>
                    <div class="metric-val"><?= $total_pesanan; ?> Sesi</div>
                </div>
                <div class="metric-card">
                    <div class="metric-top">
                        <span class="metric-lbl">Total Pengeluaran</span>
                        <div class="metric-icon-box">💳</div>
                    </div>
                    <div class="metric-val" style="font-size: 20px; color: #818CF8;">Rp <?= number_format($total_pengeluaran, 0, ',', '.'); ?></div>
                </div>
                <div class="metric-card">
                    <div class="metric-top">
                        <span class="metric-lbl">SewaSpot Points</span>
                        <div class="metric-icon-box">🌟</div>
                    </div>
                    <div class="metric-val" style="color: var(--warning);"><?= number_format($total_poin, 0, ',', '.'); ?></div>
                </div>
                <div class="metric-card">
                    <div class="metric-top">
                        <span class="metric-lbl">Wilayah Layanan</span>
                        <div class="metric-icon-box">📍</div>
                    </div>
                    <div class="metric-val" style="font-size: 16px; color: var(--success);">Bangka Belitung</div>
                </div>
            </div>

            <div class="dashboard-grid-main">

                <div class="analytics-card">
                    <div class="card-header-flex">
                        <div class="card-title"><span>📈</span> Grafik Aktivitas Sewa (7 Hari Terakhir)</div>
                        <span style="font-size: 11.5px; color: var(--text-muted); font-weight: 700;">Arahkan kursor ke batang grafik</span>
                    </div>
                    <div class="chart-bars-container">
                        <?php foreach ($chart_data as $cd):
                            $height_pct = ($cd['total'] > 0) ? max(15, round(($cd['total'] / $max_spent) * 100)) : 0;
                            $is_empty = ($cd['total'] == 0);
                        ?>
                            <div class="bar-col">
                                <div class="bar-tooltip">
                                    <b><?= htmlspecialchars($cd['date']); ?></b><br>
                                    <?php if ($cd['count'] > 0): ?>
                                        <?= (int)$cd['count']; ?> Sesi (Rp <?= number_format((int)$cd['total'], 0, ',', '.'); ?>)
                                    <?php else: ?>
                                        Tidak ada penyewaan
                                    <?php endif; ?>
                                </div>
                                <div class="bar-fill <?= $is_empty ? 'empty' : ''; ?>" style="height: <?= $height_pct; ?>%;"></div>
                                <span class="bar-label"><?= htmlspecialchars($cd['label']); ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="quick-widget-card">
                    <div>
                        <div style="font-size: 11px; font-weight: 800; color: #818CF8; text-transform: uppercase; letter-spacing: 1px;">Loyalty Reward System</div>
                        <div style="font-size: 18px; font-weight: 800; margin-top: 6px;">Tukar Poin Jadi Diskon</div>
                        <p style="font-size: 12.5px; color: var(--text-muted); margin-top: 8px; line-height: 1.5;">Poin yang Anda miliki dapat digunakan saat proses checkout untuk potongan biaya sewa lapangan.</p>
                    </div>
                    <div style="background: rgba(255,255,255,0.05); padding: 14px; border-radius: var(--radius-md); border: 1px solid var(--border); display: flex; justify-content: space-between; align-items: center; margin-top: 16px;">
                        <span style="font-size: 13px; font-weight: 700;">Poin Tersedia</span>
                        <span style="font-size: 18px; font-weight: 800; color: var(--warning);"><?= number_format($total_poin, 0, ',', '.'); ?> Poin</span>
                    </div>
                </div>

            </div>

        </div>

        <!-- TAB 2: RIWAYAT PEMESANAN & E-TICKET -->
        <div id="tab-pesanan" class="tab-panel <?= ($active_tab === 'pesanan') ? 'active' : ''; ?>">
            <div class="table-card">
                <div class="card-header-flex">
                    <div class="card-title"><span>🎫</span> Riwayat Pemesanan Lapangan</div>
                </div>

                <div class="table-responsive">
                    <?php if (!empty($bookings_data)): ?>
                        <table>
                            <thead>
                                <tr>
                                    <th>ID Booking</th>
                                    <th>Lapangan</th>
                                    <th>Tanggal Main</th>
                                    <th>Jam Sesi</th>
                                    <th>Total Biaya</th>
                                    <th>Status</th>
                                    <th style="text-align: center;">Aksi / Tiket</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($bookings_data as $row):
                                    $v_id = (int)($row['venue_id'] ?? 0);
                                    $wil_row = trim((string)($row['wilayah'] ?? ''));
                                    $loc_row = trim((string)($row['location'] ?? ''));
                                ?>
                                <tr>
                                    <td><span style="color: var(--text-muted);">#SPOT-</span><?= str_pad((string)$row['booking_id'], 5, '0', STR_PAD_LEFT); ?></td>
                                    <td>
                                        <b style="color: white;"><?= htmlspecialchars((string)($row['venue_name'] ?? 'Lapangan #' . $v_id)); ?></b>
                                        <?php if ($wil_row !== '' || $loc_row !== ''): ?>
                                            <div class="venue-loc-sub">📍 <?= htmlspecialchars($wil_row !== '' ? $wil_row . ' • ' . $loc_row : $loc_row); ?></div>
                                        <?php endif; ?>
                                        <?php if ($v_id > 0): ?>
                                            <div><a href="detail.php?id=<?= $v_id; ?>" class="btn-map-link">Lihat Peta &amp; Jadwal &rarr;</a></div>
                                        <?php endif; ?>
                                    </td>
                                    <td style="white-space: nowrap;"><?= date('d M Y', strtotime((string)$row['booking_date'])); ?></td>
                                    <td style="white-space: nowrap; color: var(--text-muted);"><?= date('H:i', strtotime((string)$row['start_time'])); ?> - <?= date('H:i', strtotime((string)$row['end_time'])); ?></td>
                                    <td style="white-space: nowrap;"><b style="color: #818CF8;">Rp <?= number_format((int)$row['total_price'], 0, ',', '.'); ?></b></td>
                                    <td>
                                        <?php
                                            $st = strtolower(trim((string)($row['status'] ?? 'pending')));
                                            if ($st === 'pending') {
                                                echo '<span class="badge-status badge-pending">⏳ Menunggu Konfirmasi</span>';
                                            } elseif ($st === 'confirmed' || $st === 'completed') {
                                                echo '<span class="badge-status badge-confirmed">✓ Terkonfirmasi</span>';
                                            } else {
                                                echo '<span class="badge-status badge-cancelled">✕ Dibatalkan</span>';
                                            }
                                        ?>
                                    </td>
                                    <td style="text-align: center;">
                                        <?php if ($st === 'confirmed' || $st === 'completed'): ?>
                                            <a href="success.php?id=<?= (int)$row['booking_id']; ?>" class="btn-ticket">🎫 Lihat Tiket</a>
                                        <?php elseif (in_array($st, $excluded_statuses, true)): ?>
                                            <span style="font-size: 11.5px; color: var(--danger); font-weight: 700;">Tidak Aktif</span>
                                        <?php else: ?>
                                            <span style="font-size: 11.5px; color: var(--text-muted); font-weight: 700;">Menunggu ACC</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php else: ?>
                        <div style="text-align: center; padding: 40px; color: var(--text-muted);">Belum ada riwayat pesanan lapangan yang tercatat.</div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- TAB 3: PENGATURAN & KEAMANAN AKUN -->
        <div id="tab-pengaturan" class="tab-panel <?= ($active_tab === 'pengaturan') ? 'active' : ''; ?>">
            <div class="settings-form-card">
                <div class="card-header-flex" style="margin-bottom: 24px;">
                    <div class="card-title"><span>🛡️</span> Pengaturan Profil & Keamanan Akun</div>
                </div>

                <form action="profile.php?tab=pengaturan" method="POST">
                    <input type="hidden" name="update_profile" value="1">
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Nama Lengkap</label>
                            <input type="text" name="name" value="<?= htmlspecialchars($nama_user); ?>" required>
                        </div>
                        <div class="form-group">
                            <label>Alamat Email Terdaftar</label>
                            <input type="email" name="email" value="<?= htmlspecialchars($email_user); ?>" required>
                        </div>
                    </div>

                    <div class="form-group">
                        <label>Password Baru (Opsional, min. 6 karakter)</label>
                        <input type="password" name="password" placeholder="Kosongkan jika tidak ingin mengubah password">
                    </div>

                    <button type="submit" class="btn-primary-action" style="border: none; margin-top: 10px;">Simpan Perubahan</button>
                </form>
            </div>
        </div>

    </div>

    <script>
        function switchTab(tabName, element) {
            document.querySelectorAll('.tab-panel').forEach(panel => panel.classList.remove('active'));
            document.querySelectorAll('.sidebar-menu .menu-link[data-tab]').forEach(link => link.classList.remove('active'));

            const targetPanel = document.getElementById('tab-' + tabName);
            if (targetPanel) {
                targetPanel.classList.add('active');
            }
            if (element) {
                element.classList.add('active');
            }
            if (window.history && typeof window.history.replaceState === 'function') {
                const url = new URL(window.location.href);
                url.searchParams.set('tab', tabName);
                window.history.replaceState({}, '', url.toString());
            }
        }

        <?php if ($flash_success !== ''): ?>
        Swal.fire({
            icon: 'success',
            title: 'Berhasil Disimpan!',
            text: <?= json_encode($flash_success); ?>,
            timer: 2000,
            showConfirmButton: false,
            background: '#161E2E',
            color: '#FFFFFF'
        });
        <?php elseif ($flash_error !== ''): ?>
        Swal.fire({
            icon: 'warning',
            title: 'Perhatian',
            text: <?= json_encode($flash_error); ?>,
            confirmButtonText: 'OK',
            background: '#161E2E',
            color: '#FFFFFF'
        });
        <?php endif; ?>
    </script>
</body>
</html>