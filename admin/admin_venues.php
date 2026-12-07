<?php
// Pastikan session path konsisten
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require '../koneksi.php';

// 1. PENGAMAN KETAT: Hanya boleh diakses oleh Admin
if (!isset($_SESSION['user_id']) || !isset($_SESSION['role']) || strtolower(trim((string)$_SESSION['role'])) !== 'admin') {
    echo "<script>
            alert('Akses Ditolak! Halaman ini khusus untuk Administrator.');
            window.location.href = '../index.php';
          </script>";
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = (string)$_SESSION['csrf_token'];

// Deteksi kolom opsional pada tabel venues agar kompatibel dengan schema DB
$venue_cols = [];
$q_cols = mysqli_query($koneksi, "SHOW COLUMNS FROM venues");
if ($q_cols) {
    while ($c = mysqli_fetch_assoc($q_cols)) {
        if (!empty($c['Field'])) {
            $venue_cols[strtolower((string)$c['Field'])] = true;
        }
    }
}
$has_geom_point = !empty($venue_cols['geom_point']);

// Helper aman untuk resolve path gambar dari dalam folder admin/
function resolveAdminVenueImage(?string $rawImage): string {
    $fallback = 'https://images.unsplash.com/photo-1529900748604-07564a13e7d6?auto=format&fit=crop&w=800&q=80';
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

    if ($clean === '' || strpos($clean, '..') !== false) {
        return $fallback;
    }

    $allowed_prefixes = ['image/', 'uploads/', 'img/', 'assets/'];
    $has_prefix = false;
    foreach ($allowed_prefixes as $pfx) {
        if (strpos($clean, $pfx) === 0) {
            $has_prefix = true;
            break;
        }
    }
    if (!$has_prefix) {
        $clean = 'image/' . $clean;
    }

    return '../' . $clean;
}

// Ambil flash message jika ada dari redirect sebelumnya
$flash = null;
if (!empty($_SESSION['admin_venue_flash']) && is_array($_SESSION['admin_venue_flash'])) {
    $flash = $_SESSION['admin_venue_flash'];
    unset($_SESSION['admin_venue_flash']);
}

$allowed_filters = ['all', 'pending', 'active', 'rejected'];
$filter_redirect = isset($_GET['filter']) ? strtolower(trim((string)$_GET['filter'])) : 'all';
if (!in_array($filter_redirect, $allowed_filters, true)) {
    $filter_redirect = 'all';
}

// 2. Proses Aksi (ACC atau Tolak Venue) secara aman
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['venue_action'], $_POST['venue_id'])) {
    $posted_csrf = (string)($_POST['csrf_token'] ?? '');
    if ($posted_csrf === '' || !hash_equals($csrf_token, $posted_csrf)) {
        $_SESSION['admin_venue_flash'] = [
            'icon'  => 'error',
            'title' => 'Token Tidak Valid',
            'text'  => 'Sesi formulir tidak valid. Silakan muat ulang halaman dan coba lagi.'
        ];
        header("Location: admin_venues.php?filter=" . urlencode($filter_redirect));
        exit;
    }

    $venue_id = (int)$_POST['venue_id'];
    $action   = strtolower(trim((string)$_POST['venue_action']));

    if ($venue_id > 0 && ($action === 'approve' || $action === 'reject')) {
        $new_status = ($action === 'approve') ? 'active' : 'rejected';
        $msg = ($action === 'approve')
            ? 'Venue berhasil di-ACC dan dipublikasikan ke beranda!'
            : 'Pengajuan venue berhasil ditolak.';

        $stmt = mysqli_prepare($koneksi, "UPDATE venues SET status = ? WHERE venue_id = ?");
        if ($stmt) {
            mysqli_stmt_bind_param($stmt, "si", $new_status, $venue_id);
            if (mysqli_stmt_execute($stmt)) {
                $_SESSION['admin_venue_flash'] = [
                    'icon'  => ($action === 'approve') ? 'success' : 'warning',
                    'title' => ($action === 'approve') ? 'Disetujui (ACC)' : 'Ditolak',
                    'text'  => $msg
                ];
            } else {
                $_SESSION['admin_venue_flash'] = [
                    'icon'  => 'error',
                    'title' => 'Gagal Memperbarui',
                    'text'  => 'Terjadi kesalahan saat mengubah status venue.'
                ];
            }
            mysqli_stmt_close($stmt);
        }
    }

    header("Location: admin_venues.php?filter=" . urlencode($filter_redirect));
    exit;
}

// Dukungan fallback GET action lama (hanya jika disertai token valid agar aman)
if (isset($_GET['action'], $_GET['id'], $_GET['csrf_token'])) {
    $get_csrf = (string)$_GET['csrf_token'];
    if (hash_equals($csrf_token, $get_csrf)) {
        $venue_id = (int)$_GET['id'];
        $action   = strtolower(trim((string)$_GET['action']));
        if ($venue_id > 0 && ($action === 'approve' || $action === 'reject')) {
            $new_status = ($action === 'approve') ? 'active' : 'rejected';
            $stmt = mysqli_prepare($koneksi, "UPDATE venues SET status = ? WHERE venue_id = ?");
            if ($stmt) {
                mysqli_stmt_bind_param($stmt, "si", $new_status, $venue_id);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);
            }
            $_SESSION['admin_venue_flash'] = [
                'icon'  => ($action === 'approve') ? 'success' : 'warning',
                'title' => ($action === 'approve') ? 'Status Diperbarui' : 'Status Ditolak',
                'text'  => ($action === 'approve') ? 'Venue berhasil di-ACC dan tampil di beranda.' : 'Venue ditandai ditolak.'
            ];
        }
    }
    header("Location: admin_venues.php");
    exit;
}

// 3. Ambil daftar semua venue beserta nama seller dan kategorinya
$geom_select = $has_geom_point
    ? ", ST_Y(venues.geom_point) AS geom_lat, ST_X(venues.geom_point) AS geom_lng"
    : ", NULL AS geom_lat, NULL AS geom_lng";

$query_venues = "SELECT venues.*,
                        users.name AS seller_name,
                        users.email AS seller_email,
                        COALESCE(categories.category_name, 'Umum') AS category_name
                        $geom_select
                 FROM venues
                 LEFT JOIN users ON venues.seller_id = users.user_id
                 LEFT JOIN categories ON venues.category_id = categories.category_id
                 ORDER BY CASE WHEN LOWER(COALESCE(venues.status, 'pending')) = 'pending' THEN 0 ELSE 1 END, venues.venue_id DESC";

$all_venues = [];
$count_total = 0;
$count_pending = 0;
$count_active = 0;
$count_rejected = 0;

$stmt_list = mysqli_prepare($koneksi, $query_venues);
if ($stmt_list) {
    mysqli_stmt_execute($stmt_list);
    $result_venues = mysqli_stmt_get_result($stmt_list);
    while ($result_venues && ($row = mysqli_fetch_assoc($result_venues))) {
        $st = strtolower(trim((string)($row['status'] ?? 'pending')));
        if (!in_array($st, ['pending', 'active', 'rejected'], true)) {
            $st = 'pending';
        }
        $row['normalized_status'] = $st;
        $row['resolved_image']    = resolveAdminVenueImage($row['image'] ?? '');
        $all_venues[] = $row;

        $count_total++;
        if ($st === 'pending') $count_pending++;
        elseif ($st === 'active') $count_active++;
        elseif ($st === 'rejected') $count_rejected++;
    }
    mysqli_stmt_close($stmt_list);
}

$active_filter = $filter_redirect;
$filtered_venues = array_values(array_filter($all_venues, function ($item) use ($active_filter) {
    if ($active_filter === 'all') return true;
    return $item['normalized_status'] === $active_filter;
}));
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Console - Verifikasi Venue | SewaSpot</title>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root { 
            --primary: #0F172A; 
            --primary-soft: #1E293B;
            --accent: #2563EB;
            --accent-dark: #1D4ED8;
            --success: #059669; 
            --success-bg: #ECFDF5;
            --danger: #DC2626; 
            --danger-bg: #FEF2F2;
            --warning: #D97706;
            --warning-bg: #FEF3C7;
            --warning-text: #B45309;
            --bg-body: #F1F5F9; 
            --card-bg: #FFFFFF; 
            --text-main: #0F172A; 
            --text-muted: #64748B; 
            --border: #E2E8F0; 
            --radius-xl: 20px;
            --radius-md: 12px;
            --shadow-lux: 0 10px 25px -5px rgba(15, 23, 42, 0.05), 0 8px 10px -6px rgba(15, 23, 42, 0.03);
            --transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
        }

        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Plus Jakarta Sans', sans-serif; }
        body { background-color: var(--bg-body); color: var(--text-main); line-height: 1.5; padding-bottom: 60px; min-height: 100vh; }
        
        .navbar {
            background: var(--primary);
            border-bottom: 1px solid rgba(255, 255, 255, 0.08);
            padding: 14px 6%;
            display: flex;
            justify-content: space-between;
            align-items: center;
            position: sticky;
            top: 0;
            z-index: 1000;
            box-shadow: 0 8px 24px rgba(15, 23, 42, 0.14);
        }
        .brand-group { display: flex; align-items: center; gap: 12px; }
        .logo {
            font-size: 21px;
            font-weight: 800;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            color: #FFFFFF;
            letter-spacing: -0.4px;
        }
        .logo span {
            background: rgba(37, 99, 235, 0.25);
            border: 1px solid rgba(96, 165, 250, 0.35);
            padding: 6px 9px;
            border-radius: 10px;
            display: inline-flex;
            font-size: 16px;
            color: #60A5FA;
        }
        .console-tag {
            background: rgba(37, 99, 235, 0.22);
            color: #93C5FD;
            border: 1px solid rgba(147, 197, 253, 0.3);
            padding: 4px 10px;
            border-radius: 999px;
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 0.4px;
            text-transform: uppercase;
        }

        .nav-right { display: flex; align-items: center; gap: 12px; }
        .btn-top-link {
            color: #E2E8F0;
            text-decoration: none;
            font-size: 13px;
            font-weight: 700;
            padding: 8px 14px;
            border-radius: 10px;
            border: 1px solid rgba(255, 255, 255, 0.14);
            background: rgba(255, 255, 255, 0.05);
            display: inline-flex;
            align-items: center;
            gap: 7px;
            transition: var(--transition);
        }
        .btn-top-link:hover {
            background: rgba(255, 255, 255, 0.14);
            color: #FFFFFF;
        }

        .notif-trigger {
            position: relative;
            width: 38px;
            height: 38px;
            border-radius: 10px;
            border: 1px solid rgba(255, 255, 255, 0.15);
            background: rgba(255, 255, 255, 0.06);
            color: #FFFFFF;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            text-decoration: none;
            font-size: 15px;
            transition: var(--transition);
        }
        .notif-trigger:hover { background: rgba(37, 99, 235, 0.35); border-color: #60A5FA; }
        .notif-pill {
            position: absolute;
            top: -6px;
            right: -6px;
            min-width: 19px;
            height: 19px;
            padding: 0 5px;
            border-radius: 999px;
            background: var(--danger);
            color: #FFFFFF;
            font-size: 10.5px;
            font-weight: 800;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border: 2px solid var(--primary);
        }

        .admin-profile-pill {
            display: flex;
            align-items: center;
            gap: 8px;
            background: rgba(255, 255, 255, 0.08);
            border: 1px solid rgba(255, 255, 255, 0.14);
            color: #FFFFFF;
            padding: 6px 13px;
            border-radius: 999px;
            font-size: 12.5px;
            font-weight: 700;
        }
        .admin-role-chip {
            background: var(--accent);
            color: #FFFFFF;
            padding: 2px 8px;
            border-radius: 999px;
            font-size: 10px;
            font-weight: 800;
            text-transform: uppercase;
        }
        
        .container { max-width: 1220px; margin: 28px auto; padding: 0 20px; display: flex; flex-direction: column; gap: 22px; }

        .page-header {
            background: linear-gradient(135deg, #0F172A 0%, #1E293B 100%);
            color: #FFFFFF;
            border-radius: var(--radius-xl);
            padding: 26px 30px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 16px;
            box-shadow: var(--shadow-lux);
            border: 1px solid rgba(148, 163, 184, 0.2);
        }
        .page-header h1 { font-size: 22px; font-weight: 800; letter-spacing: -0.3px; }
        .page-header p { color: #CBD5E1; font-size: 13px; margin-top: 4px; }

        .pending-alert-banner {
            background: #FFFBEB;
            border: 1px solid #F59E0B;
            color: #92400E;
            border-radius: var(--radius-md);
            padding: 14px 18px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
            font-size: 13px;
            font-weight: 600;
        }
        .pending-alert-banner a {
            background: #D97706;
            color: #FFFFFF;
            text-decoration: none;
            padding: 7px 14px;
            border-radius: 9px;
            font-size: 12px;
            font-weight: 800;
        }
        .pending-alert-banner a:hover { background: #B45309; }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 16px;
        }
        .stat-card {
            background: var(--card-bg);
            border: 1px solid var(--border);
            border-radius: 16px;
            padding: 18px 20px;
            box-shadow: var(--shadow-lux);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .stat-label { font-size: 11px; font-weight: 800; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.4px; }
        .stat-val { font-size: 22px; font-weight: 800; color: var(--text-main); margin-top: 4px; }
        .stat-icon {
            width: 42px; height: 42px; border-radius: 12px;
            display: flex; align-items: center; justify-content: center; font-size: 17px;
        }

        .filter-bar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
        }
        .filter-tabs { display: flex; gap: 8px; flex-wrap: wrap; }
        .filter-tab {
            text-decoration: none;
            padding: 8px 15px;
            border-radius: 10px;
            font-size: 12.5px;
            font-weight: 700;
            color: var(--text-muted);
            background: var(--card-bg);
            border: 1px solid var(--border);
            transition: var(--transition);
        }
        .filter-tab:hover { color: var(--text-main); border-color: #CBD5E1; }
        .filter-tab.active {
            background: var(--accent);
            color: #FFFFFF;
            border-color: var(--accent);
        }
        
        .card { background: var(--card-bg); border: 1px solid var(--border); border-radius: var(--radius-xl); box-shadow: var(--shadow-lux); overflow: hidden; }
        .table-responsive { width: 100%; overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; text-align: left; }
        th { background: #F8FAFC; color: var(--text-muted); font-weight: 800; text-transform: uppercase; font-size: 11px; letter-spacing: 0.5px; padding: 14px 18px; border-bottom: 2px solid var(--border); }
        td { padding: 16px 18px; border-bottom: 1px solid var(--border); vertical-align: middle; font-size: 13.5px; }
        tr:hover td { background: #F8FAFC; }
        tr:last-child td { border-bottom: none; }
        
        .badge { display: inline-flex; align-items: center; gap: 6px; padding: 5px 12px; font-size: 11px; font-weight: 800; border-radius: 999px; text-transform: uppercase; }
        .badge.pending { background: var(--warning-bg); color: var(--warning-text); border: 1px solid #FDE68A; }
        .badge.active { background: var(--success-bg); color: var(--success); border: 1px solid #A7F3D0; }
        .badge.rejected { background: var(--danger-bg); color: var(--danger); border: 1px solid #FECACA; }
        
        .btn { display: inline-flex; align-items: center; gap: 6px; padding: 7px 12px; font-size: 12px; font-weight: 700; border-radius: 10px; border: 1px solid transparent; cursor: pointer; text-decoration: none; transition: var(--transition); }
        .btn-detail { background: #EFF6FF; color: var(--accent); border-color: #BFDBFE; }
        .btn-detail:hover { background: var(--accent); color: #FFFFFF; }
        .btn-success { background: #ECFDF5; color: var(--success); border-color: #A7F3D0; }
        .btn-success:hover { background: var(--success); color: #FFFFFF; }
        .btn-danger { background: #FEF2F2; color: var(--danger); border-color: #FECACA; }
        .btn-danger:hover { background: var(--danger); color: #FFFFFF; }
        
        .venue-img { width: 84px; height: 58px; object-fit: cover; border-radius: 10px; border: 1px solid var(--border); background: #F1F5F9; display: block; }

        @media (max-width: 960px) {
            .stats-grid { grid-template-columns: repeat(2, 1fr); }
            .nav-right .btn-top-link span { display: none; }
        }
        @media (max-width: 600px) {
            .stats-grid { grid-template-columns: 1fr; }
            .console-tag { display: none; }
        }
    </style>
</head>
<body>

    <nav class="navbar">
        <div class="brand-group">
            <a href="../index.php" class="logo">
                <span>⚡</span> SewaSpot
            </a>
            <span class="console-tag"><i class="fa-solid fa-shield-halved"></i> Admin Console</span>
        </div>
        <div class="nav-right">
            <a href="../index.php" class="btn-top-link" title="Kembali ke Beranda Utama">
                <i class="fa-solid fa-house"></i> <span>Beranda</span>
            </a>
            <a href="admin_venues.php?filter=pending" class="notif-trigger" title="Notifikasi Lapangan Menunggu ACC (<?= $count_pending; ?>)">
                <i class="fa-solid fa-bell"></i>
                <?php if ($count_pending > 0): ?>
                    <span class="notif-pill"><?= $count_pending; ?></span>
                <?php endif; ?>
            </a>
            <div class="admin-profile-pill">
                <span class="admin-role-chip">Admin</span>
                <span><?= htmlspecialchars((string)($_SESSION['name'] ?? 'Administrator')); ?></span>
            </div>
        </div>
    </nav>

    <div class="container">
        <div class="page-header">
            <div>
                <h1>Pusat Kontrol & Verifikasi Venue</h1>
                <p>Kelola persetujuan lapangan baru, tinjau kelengkapan data mitra, dan atur publikasi venue di beranda.</p>
            </div>
            <div style="font-size: 12px; color: #93C5FD; font-weight: 700;">
                <i class="fa-solid fa-user-check"></i> Akses Eksklusif Administrator
            </div>
        </div>

        <?php if ($count_pending > 0): ?>
        <div class="pending-alert-banner">
            <div>
                <i class="fa-solid fa-circle-exclamation"></i>
                <b>Notifikasi Pengajuan Baru:</b> Terdapat <b><?= $count_pending; ?></b> venue lapangan yang sedang menunggu verifikasi ACC dari admin.
            </div>
            <a href="admin_venues.php?filter=pending">Lihat Antrean Pending &rarr;</a>
        </div>
        <?php endif; ?>

        <div class="stats-grid">
            <div class="stat-card">
                <div>
                    <div class="stat-label">Total Terdaftar</div>
                    <div class="stat-val"><?= $count_total; ?></div>
                </div>
                <div class="stat-icon" style="background: #EFF6FF; color: var(--accent);">
                    <i class="fa-solid fa-layer-group"></i>
                </div>
            </div>
            <div class="stat-card">
                <div>
                    <div class="stat-label">Menunggu ACC</div>
                    <div class="stat-val" style="color: var(--warning);"><?= $count_pending; ?></div>
                </div>
                <div class="stat-icon" style="background: var(--warning-bg); color: var(--warning);">
                    <i class="fa-solid fa-clock"></i>
                </div>
            </div>
            <div class="stat-card">
                <div>
                    <div class="stat-label">Aktif (Tayang)</div>
                    <div class="stat-val" style="color: var(--success);"><?= $count_active; ?></div>
                </div>
                <div class="stat-icon" style="background: var(--success-bg); color: var(--success);">
                    <i class="fa-solid fa-circle-check"></i>
                </div>
            </div>
            <div class="stat-card">
                <div>
                    <div class="stat-label">Ditolak</div>
                    <div class="stat-val" style="color: var(--danger);"><?= $count_rejected; ?></div>
                </div>
                <div class="stat-icon" style="background: var(--danger-bg); color: var(--danger);">
                    <i class="fa-solid fa-circle-xmark"></i>
                </div>
            </div>
        </div>

        <div class="filter-bar">
            <div class="filter-tabs">
                <a href="admin_venues.php?filter=all" class="filter-tab <?= $active_filter === 'all' ? 'active' : ''; ?>">Semua (<?= $count_total; ?>)</a>
                <a href="admin_venues.php?filter=pending" class="filter-tab <?= $active_filter === 'pending' ? 'active' : ''; ?>">Menunggu ACC (<?= $count_pending; ?>)</a>
                <a href="admin_venues.php?filter=active" class="filter-tab <?= $active_filter === 'active' ? 'active' : ''; ?>">Aktif (<?= $count_active; ?>)</a>
                <a href="admin_venues.php?filter=rejected" class="filter-tab <?= $active_filter === 'rejected' ? 'active' : ''; ?>">Ditolak (<?= $count_rejected; ?>)</a>
            </div>
            <div style="font-size: 12px; color: var(--text-muted); font-weight: 600;">
                Menampilkan <b><?= count($filtered_venues); ?></b> data venue
            </div>
        </div>

        <div class="card">
            <div class="table-responsive">
                <table>
                    <thead>
                        <tr>
                            <th>Foto</th>
                            <th>Nama Venue & Lokasi</th>
                            <th>Mitra (Seller)</th>
                            <th>Kategori & Harga</th>
                            <th>Status</th>
                            <th style="text-align: center;">Aksi Admin</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!empty($filtered_venues)): ?>
                            <?php foreach ($filtered_venues as $row): 
                                $st = $row['normalized_status'];
                                $imgSrc = htmlspecialchars($row['resolved_image'], ENT_QUOTES);
                                $venueName = htmlspecialchars((string)($row['venue_name'] ?? 'Tanpa Nama'), ENT_QUOTES);
                                $venueLoc = htmlspecialchars((string)($row['location'] ?? '-'), ENT_QUOTES);
                                $wilayahVal = (!empty($venue_cols['wilayah']) && trim((string)($row['wilayah'] ?? '')) !== '')
                                    ? trim((string)$row['wilayah'])
                                    : 'Kepulauan Bangka Belitung';
                                $wilayahSafe = htmlspecialchars($wilayahVal, ENT_QUOTES);

                                $latRaw = (isset($row['latitude']) && is_numeric($row['latitude']) && (float)$row['latitude'] != 0.0)
                                    ? (float)$row['latitude']
                                    : ((isset($row['geom_lat']) && is_numeric($row['geom_lat']) && (float)$row['geom_lat'] != 0.0) ? (float)$row['geom_lat'] : null);
                                $lngRaw = (isset($row['longitude']) && is_numeric($row['longitude']) && (float)$row['longitude'] != 0.0)
                                    ? (float)$row['longitude']
                                    : ((isset($row['geom_lng']) && is_numeric($row['geom_lng']) && (float)$row['geom_lng'] != 0.0) ? (float)$row['geom_lng'] : null);

                                $coordStr = ($latRaw !== null && $lngRaw !== null)
                                    ? number_format($latRaw, 6) . ', ' . number_format($lngRaw, 6)
                                    : 'Belum diatur';
                                $coordSafe = htmlspecialchars($coordStr, ENT_QUOTES);

                                $sellerName = htmlspecialchars((string)($row['seller_name'] ?? 'Tidak Diketahui'), ENT_QUOTES);
                                $catName = htmlspecialchars((string)($row['category_name'] ?? 'Umum'), ENT_QUOTES);
                                $priceFmt = number_format((float)($row['price_per_hour'] ?? 0), 0, ',', '.');
                                $descSafe = nl2br(htmlspecialchars((string)($row['description'] ?? 'Belum ada deskripsi.'), ENT_QUOTES));
                                $hoursSafe = htmlspecialchars((string)($row['operational_hours'] ?? ((string)($row['open_time'] ?? '06:00') . ' - ' . (string)($row['close_time'] ?? '23:00'))), ENT_QUOTES);
                            ?>
                                <tr>
                                    <td>
                                        <img
                                            src="<?= $imgSrc; ?>"
                                            alt="<?= $venueName; ?>"
                                            class="venue-img"
                                            onerror="this.onerror=null;this.src='https://images.unsplash.com/photo-1529900748604-07564a13e7d6?auto=format&fit=crop&w=800&q=80';"
                                        >
                                    </td>
                                    <td>
                                        <strong style="font-size: 14.5px; color: var(--primary);"><?= $venueName; ?></strong><br>
                                        <small style="color: var(--text-muted);"><i class="fa-solid fa-location-dot"></i> <?= $venueLoc; ?></small><br>
                                        <small style="color: #0F766E; font-weight: 700; font-size: 11px;"><?= $wilayahSafe; ?></small>
                                    </td>
                                    <td>
                                        <span style="font-weight: 700; color: var(--primary);"><?= $sellerName; ?></span>
                                        <?php if (!empty($row['seller_email'])): ?>
                                            <br><small style="color: var(--text-muted); font-size: 11.5px;"><?= htmlspecialchars((string)$row['seller_email'], ENT_QUOTES); ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div style="font-size: 11.5px; color: var(--text-muted); font-weight: 700;"><?= $catName; ?></div>
                                        <strong style="color: var(--primary);">Rp <?= $priceFmt; ?> <span style="font-size:11px; font-weight:normal; color: var(--text-muted);">/jam</span></strong>
                                    </td>
                                    <td>
                                        <span class="badge <?= $st; ?>">
                                            <?php if ($st === 'active') echo '🟢 Active'; ?>
                                            <?php if ($st === 'pending') echo '⏳ Pending'; ?>
                                            <?php if ($st === 'rejected') echo '❌ Rejected'; ?>
                                        </span>
                                    </td>
                                    <td style="text-align: center;">
                                        <div style="display: flex; gap: 6px; justify-content: center; flex-wrap: wrap;">
                                            <button
                                                type="button"
                                                class="btn btn-detail"
                                                onclick="inspectVenue(this)"
                                                data-name="<?= $venueName; ?>"
                                                data-img="<?= $imgSrc; ?>"
                                                data-loc="<?= $venueLoc; ?>"
                                                data-wilayah="<?= $wilayahSafe; ?>"
                                                data-coord="<?= $coordSafe; ?>"
                                                data-cat="<?= $catName; ?>"
                                                data-price="Rp <?= $priceFmt; ?> / jam"
                                                data-hours="<?= $hoursSafe; ?>"
                                                data-seller="<?= $sellerName; ?>"
                                                data-desc="<?= $descSafe; ?>"
                                            >
                                                <i class="fa-solid fa-eye"></i> Detail
                                            </button>

                                            <?php if ($st !== 'active'): ?>
                                                <form method="POST" action="admin_venues.php?filter=<?= urlencode($active_filter); ?>" data-venue-name="<?= $venueName; ?>" style="display:inline;" onsubmit="return confirmAdminAction(this, 'approve');">
                                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES); ?>">
                                                    <input type="hidden" name="venue_id" value="<?= (int)$row['venue_id']; ?>">
                                                    <input type="hidden" name="venue_action" value="approve">
                                                    <button type="submit" class="btn btn-success">
                                                        <i class="fa-solid fa-check"></i> ACC
                                                    </button>
                                                </form>
                                            <?php endif; ?>

                                            <?php if ($st !== 'rejected'): ?>
                                                <form method="POST" action="admin_venues.php?filter=<?= urlencode($active_filter); ?>" data-venue-name="<?= $venueName; ?>" style="display:inline;" onsubmit="return confirmAdminAction(this, 'reject');">
                                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES); ?>">
                                                    <input type="hidden" name="venue_id" value="<?= (int)$row['venue_id']; ?>">
                                                    <input type="hidden" name="venue_action" value="reject">
                                                    <button type="submit" class="btn btn-danger">
                                                        <i class="fa-solid fa-xmark"></i> Tolak
                                                    </button>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="6" style="text-align: center; padding: 42px; color: var(--text-muted);">
                                    Tidak ada data venue untuk filter status ini.
                                </td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <script>
        function escapeHtmlText(str) {
            const div = document.createElement('div');
            div.textContent = String(str || '');
            return div.innerHTML;
        }

        function confirmAdminAction(formEl, actionType) {
            if (formEl.dataset.confirmed === '1') {
                return true;
            }
            const venueName = formEl.dataset.venueName || 'Venue';
            const safeName = escapeHtmlText(venueName);
            const isApprove = actionType === 'approve';
            Swal.fire({
                icon: isApprove ? 'question' : 'warning',
                title: isApprove ? 'ACC & Publikasikan Venue?' : 'Tolak Pengajuan Venue?',
                html: isApprove
                    ? `Venue <b>${safeName}</b> akan berstatus <b>ACTIVE</b> dan tampil di halaman utama.`
                    : `Venue <b>${safeName}</b> akan ditandai <b>REJECTED</b>.`,
                showCancelButton: true,
                confirmButtonText: isApprove ? 'Ya, ACC Venue' : 'Ya, Tolak',
                cancelButtonText: 'Batal',
                confirmButtonColor: isApprove ? '#059669' : '#DC2626'
            }).then((result) => {
                if (result.isConfirmed) {
                    formEl.dataset.confirmed = '1';
                    formEl.submit();
                }
            });
            return false;
        }

        function inspectVenue(btn) {
            const d = btn.dataset;
            Swal.fire({
                title: d.name,
                width: 560,
                confirmButtonText: 'Tutup',
                confirmButtonColor: '#2563EB',
                html: `
                    <div style="text-align:left; font-size:13px; color:#334155;">
                        <img src="${d.img}" alt="${d.name}" style="width:100%; height:190px; object-fit:cover; border-radius:12px; margin-bottom:12px; border:1px solid #E2E8F0;" onerror="this.onerror=null;this.src='https://images.unsplash.com/photo-1529900748604-07564a13e7d6?auto=format&fit=crop&w=800&q=80';">
                        <p style="margin-bottom:6px;"><b>Mitra:</b> ${d.seller}</p>
                        <p style="margin-bottom:6px;"><b>Kategori & Tarif:</b> ${d.cat} — <b>${d.price}</b></p>
                        <p style="margin-bottom:6px;"><b>Jam Operasional:</b> ${d.hours}</p>
                        <p style="margin-bottom:6px;"><b>Wilayah & Koordinat:</b> ${d.wilayah} (${d.coord})</p>
                        <p style="margin-bottom:10px;"><b>Lokasi:</b> ${d.loc}</p>
                        <div style="background:#F8FAFC; border:1px solid #E2E8F0; border-radius:10px; padding:10px 12px; color:#475569;">
                            <b>Deskripsi:</b><br>${d.desc}
                        </div>
                    </div>
                `
            });
        }

        <?php if ($flash): ?>
        Swal.fire({
            icon: <?= json_encode($flash['icon']); ?>,
            title: <?= json_encode($flash['title']); ?>,
            text: <?= json_encode($flash['text']); ?>,
            timer: 2000,
            showConfirmButton: false
        });
        <?php endif; ?>

        <?php if ($count_pending > 0 && !$flash && $active_filter === 'all'): ?>
        Swal.fire({
            toast: true,
            position: 'top-end',
            icon: 'info',
            title: '<?= (int)$count_pending; ?> lapangan baru menunggu ACC',
            showConfirmButton: false,
            timer: 3200
        });
        <?php endif; ?>
    </script>
</body>
</html>