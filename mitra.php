<?php
session_start();
require 'koneksi.php';

// 1. Cek apakah user sudah login atau belum
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

// 2. Cek role user, batasi hanya untuk 'seller' (pemilik)
$role = strtolower(trim((string)($_SESSION['role'] ?? '')));
if ($role !== 'seller') {
    echo "<script>
            alert('Akses ditolak! Akun Anda terdaftar sebagai Customer.');
            window.location.href = 'index.php';
          </script>";
    exit;
}

$user_id = (int)$_SESSION['user_id'];

// Daftar wilayah & koordinat acuan Kepulauan Bangka Belitung
$wilayah_options = [
    'Kota Pangkalpinang'       => [-2.1316, 106.1169],
    'Kabupaten Bangka'         => [-1.8569, 106.1194],
    'Kabupaten Bangka Barat'   => [-2.0639, 105.1614],
    'Kabupaten Bangka Tengah'  => [-2.4906, 106.4128],
    'Kabupaten Bangka Selatan' => [-3.0056, 106.4536],
    'Kabupaten Belitung'       => [-2.7417, 107.6339],
    'Kabupaten Belitung Timur' => [-2.8833, 108.0667],
];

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

// 3. Proses Form jika tombol submit ditekan
$notification = "";
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_mitra'])) {
    $venue_name        = trim((string)($_POST['name'] ?? ''));
    $category_id       = (int)($_POST['category_id'] ?? 0);
    $price_per_hour    = (float)($_POST['price'] ?? 0);
    $operational_hours = trim((string)($_POST['operational_hours'] ?? '08:00 - 23:00'));
    if ($operational_hours === '') {
        $operational_hours = '08:00 - 23:00';
    }
    $wilayah           = trim((string)($_POST['wilayah'] ?? 'Kota Pangkalpinang'));
    if (!isset($wilayah_options[$wilayah])) {
        $wilayah = 'Kota Pangkalpinang';
    }
    $location          = trim((string)($_POST['address'] ?? ''));
    $lat_raw           = trim((string)($_POST['latitude'] ?? ''));
    $lng_raw           = trim((string)($_POST['longitude'] ?? ''));
    $google_maps_raw   = trim((string)($_POST['google_maps_embed'] ?? ''));
    $description       = trim((string)($_POST['description'] ?? ''));
    $status            = 'pending'; // Menunggu ACC Admin

    // Sanitasi kode embed Google Maps agar hanya mengizinkan iframe embed resmi Google Maps
    $google_maps_embed = '';
    if ($google_maps_raw !== '') {
        if (preg_match('/<iframe\b[^>]*\bsrc=["\'](https:\/\/(?:www\.)?google\.com\/maps\/embed[^"\']*)["\'][^>]*>\s*<\/iframe>/i', $google_maps_raw, $mIframe)) {
            $safe_src = htmlspecialchars($mIframe[1], ENT_QUOTES, 'UTF-8');
            $google_maps_embed = '<iframe src="' . $safe_src . '" width="100%" height="320" style="border:0;" allowfullscreen="" loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe>';
        } else {
            $notification = "Kode Embed Google Maps harus berupa tag <iframe> resmi dari Google Maps (https://www.google.com/maps/embed...).";
        }
    }

    // Pastikan category_id valid di tabel categories
    $category_valid = false;
    if ($category_id > 0) {
        $stmt_cat = mysqli_prepare($koneksi, "SELECT category_id FROM categories WHERE category_id = ? LIMIT 1");
        if ($stmt_cat) {
            mysqli_stmt_bind_param($stmt_cat, "i", $category_id);
            mysqli_stmt_execute($stmt_cat);
            $res_cat = mysqli_stmt_get_result($stmt_cat);
            if ($res_cat && mysqli_num_rows($res_cat) > 0) {
                $category_valid = true;
            }
            mysqli_stmt_close($stmt_cat);
        }
    }

    $lat_input_provided = ($lat_raw !== '' || $lng_raw !== '');
    $has_valid_lat = ($lat_raw !== '' && is_numeric($lat_raw) && (float)$lat_raw >= -3.45 && (float)$lat_raw <= -1.35);
    $has_valid_lng = ($lng_raw !== '' && is_numeric($lng_raw) && (float)$lng_raw >= 104.95 && (float)$lng_raw <= 108.55);

    if ($notification !== "") {
        // Sudah ada pesan error validasi embed
    } elseif ($venue_name === '' || !$category_valid || $price_per_hour <= 0 || $location === '' || $description === '') {
        $notification = "Harap lengkapi nama venue, kategori valid, tarif sewa per jam, alamat lokasi, dan deskripsi.";
    } elseif ($lat_input_provided && (!$has_valid_lat || !$has_valid_lng)) {
        $notification = "Koordinat harus valid dan berada di wilayah Kepulauan Bangka Belitung (Lat: -3.45 s.d. -1.35, Lng: 104.95 s.d. 108.55), atau kosongkan keduanya untuk otomatis memakai titik acuan wilayah.";
    } else {
        // Tentukan koordinat final (pakai input mitra jika valid, jika kosong pakai pusat wilayah terpilih)
        if ($has_valid_lat && $has_valid_lng) {
            $final_lat = round((float)$lat_raw, 6);
            $final_lng = round((float)$lng_raw, 6);
        } else {
            $default_pair = $wilayah_options[$wilayah] ?? [-2.1316, 106.1169];
            $final_lat = round((float)$default_pair[0], 6);
            $final_lng = round((float)$default_pair[1], 6);
        }

        $image_path = "";

        // Opsi A: Upload file fisik ke folder "image" dengan validasi keamanan ekstensi & ukuran
        if (isset($_FILES['image_file']) && $_FILES['image_file']['error'] !== UPLOAD_ERR_NO_FILE) {
            if ($_FILES['image_file']['error'] !== UPLOAD_ERR_OK) {
                $notification = "Terjadi kesalahan saat mengunggah file gambar.";
            } elseif ((int)$_FILES['image_file']['size'] > 5 * 1024 * 1024) {
                $notification = "Ukuran file gambar maksimal 5 MB.";
            } else {
                $file_tmp      = (string)$_FILES['image_file']['tmp_name'];
                $original_name = (string)$_FILES['image_file']['name'];
                $file_ext      = strtolower(pathinfo($original_name, PATHINFO_EXTENSION));
                $allowed_extensions = ['jpg', 'jpeg', 'png', 'webp'];

                $img_info = @getimagesize($file_tmp);
                if ($img_info !== false && in_array($file_ext, $allowed_extensions, true)) {
                    $file_name     = time() . '_' . bin2hex(random_bytes(4)) . '.' . $file_ext;
                    $folder_tujuan = 'image/' . $file_name;

                    if (!is_dir('image') && !@mkdir('image', 0775, true) && !is_dir('image')) {
                        $notification = "Gagal membuat folder tujuan gambar.";
                    } elseif (move_uploaded_file($file_tmp, $folder_tujuan)) {
                        $image_path = $folder_tujuan;
                    } else {
                        $notification = "Gagal memindahkan file gambar ke folder tujuan.";
                    }
                } else {
                    $notification = "Format gambar harus JPG, JPEG, PNG, atau WEBP.";
                }
            }
        }

        // Opsi B: Jika tidak upload file, gunakan link URL teks
        if ($notification === "" && $image_path === "" && !empty($_POST['image_url'])) {
            $clean_url = filter_var(trim((string)$_POST['image_url']), FILTER_SANITIZE_URL);
            if ($clean_url !== '' && preg_match('/^https?:\/\//i', $clean_url)) {
                $image_path = $clean_url;
            }
        }

        if ($notification === "") {
            $columns = [
                'seller_id',
                'category_id',
                'venue_name',
                'description',
                'location',
                'price_per_hour',
                'status',
                'image',
                'operational_hours'
            ];
            $types  = "iisssdsss";
            $params = [
                $user_id,
                $category_id,
                $venue_name,
                $description,
                $location,
                $price_per_hour,
                $status,
                $image_path,
                $operational_hours
            ];

            if (!empty($venue_cols['wilayah'])) {
                $columns[] = 'wilayah';
                $types    .= 's';
                $params[]  = $wilayah;
            }

            if (!empty($venue_cols['latitude'])) {
                $columns[] = 'latitude';
                $types    .= 'd';
                $params[]  = $final_lat;
            }

            if (!empty($venue_cols['longitude'])) {
                $columns[] = 'longitude';
                $types    .= 'd';
                $params[]  = $final_lng;
            }

            if (!empty($venue_cols['google_maps_embed'])) {
                $columns[] = 'google_maps_embed';
                $types    .= 's';
                $params[]  = $google_maps_embed;
            }

            // Sinkronkan kolom spasial geom_point (POINT SRID 4326 -> urutan POINT(lng lat))
            $has_geom_col = !empty($venue_cols['geom_point']);
            if ($has_geom_col) {
                $columns[] = 'geom_point';
                $types    .= 's';
                $params[]  = sprintf("POINT(%.6F %.6F)", $final_lng, $final_lat);
            }

            $placeholders = [];
            foreach ($columns as $col_name) {
                if ($col_name === 'geom_point') {
                    $placeholders[] = "ST_SRID(ST_GeomFromText(?), 4326)";
                } else {
                    $placeholders[] = "?";
                }
            }

            $sql_ins = "INSERT INTO venues (" . implode(', ', $columns) . ") VALUES (" . implode(', ', $placeholders) . ")";
            $stmt_ins = mysqli_prepare($koneksi, $sql_ins);

            $saved_ok = false;
            $db_err   = '';
            if ($stmt_ins) {
                mysqli_stmt_bind_param($stmt_ins, $types, ...$params);
                if (mysqli_stmt_execute($stmt_ins)) {
                    $saved_ok = true;
                } else {
                    $db_err = mysqli_stmt_error($stmt_ins);
                }
                mysqli_stmt_close($stmt_ins);
            } else {
                $db_err = mysqli_error($koneksi);
            }

            if ($saved_ok) {
                $_SESSION['owner_dash_flash'] = [
                    'icon'  => 'success',
                    'title' => 'Venue Berhasil Didaftarkan!',
                    'text'  => "Venue \"$venue_name\" tersimpan dengan status PENDING dan menunggu verifikasi Admin."
                ];
                header("Location: owner_dashboard.php");
                exit;
            } else {
                $notification = "Gagal menyimpan venue ke database: " . $db_err;
            }
        }
    }
}

// Ambil data kategori untuk pilihan dropdown
$categories_result = mysqli_query($koneksi, "SELECT * FROM categories ORDER BY category_name ASC");
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gabung Jadi Mitra - SewaSpot Geo Babel</title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root { 
            --primary: #2563eb; --primary-dark: #1d4ed8; --primary-light: #eff6ff;
            --accent-glow: rgba(37, 99, 235, 0.15); --bg-body: #f4f6f9; 
            --card-bg: #ffffff; --text-main: #0f172a; --text-muted: #64748b; --border: #e2e8f0; --radius: 20px; 
        }
        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Plus Jakarta Sans', sans-serif; }
        body { background-color: var(--bg-body); color: var(--text-main); line-height: 1.6; }
        .navbar { background: rgba(255, 255, 255, 0.92); backdrop-filter: blur(10px); border-bottom: 1px solid var(--border); padding: 18px 8%; display: flex; justify-content: space-between; align-items: center; position: sticky; top: 0; z-index: 100; gap: 12px; }
        .logo { font-size: 22px; font-weight: 800; color: var(--primary); text-decoration: none; display: flex; align-items: center; gap: 10px; }
        .nav-dash-btn { text-decoration: none; font-size: 13px; font-weight: 700; color: var(--text-main); background: #f8fafc; border: 1px solid var(--border); padding: 8px 14px; border-radius: 10px; }
        .nav-dash-btn:hover { border-color: var(--primary); color: var(--primary); }
        .breadcrumb-bar { background: linear-gradient(135deg, #1e3a8a 0%, #2563eb 100%); color: #ffffff; padding: 24px 8%; display: flex; flex-direction: column; gap: 6px; }
        .breadcrumb-path { font-size: 13px; opacity: 0.85; display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
        .breadcrumb-path a { color: #ffffff; text-decoration: none; }
        .breadcrumb-title { font-size: 24px; font-weight: 800; }
        .main-container { max-width: 900px; margin: -30px auto 60px; padding: 0 20px; position: relative; z-index: 10; }
        .card-wrapper { background: var(--card-bg); border: 1px solid var(--border); border-radius: var(--radius); padding: 45px; box-shadow: 0 20px 25px -5px rgba(15, 23, 42, 0.05); }
        .section-subtitle { font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: var(--primary); margin-bottom: 6px; display: block; }
        .header-title h2 { font-size: 22px; font-weight: 800; color: var(--text-main); margin-bottom: 6px; }
        .header-title p { color: var(--text-muted); font-size: 14px; margin-bottom: 30px; }
        .divider { border: none; height: 1px; background: var(--border); margin: 25px 0; }
        .form-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
        .form-group { margin-bottom: 20px; }
        .form-group.full { grid-column: span 2; }
        .form-label { font-size: 13px; font-weight: 700; display: block; margin-bottom: 8px; color: #334155; }
        .input-icon-wrapper { position: relative; }
        .input-icon-wrapper i { position: absolute; left: 16px; top: 50%; transform: translateY(-50%); color: var(--text-muted); font-size: 15px; }
        .form-control { width: 100%; padding: 13px 16px 13px 46px; border: 1.5px solid var(--border); border-radius: 12px; font-size: 14px; outline: none; background-color: #fafbfc; }
        .form-control.no-icon { padding-left: 16px; }
        .form-control:focus { border-color: var(--primary); background-color: #fff; box-shadow: 0 0 0 4px var(--accent-glow); }
        textarea.form-control { padding-left: 16px; resize: vertical; }
        .image-option-box { background: #f8fafc; border: 2px dashed var(--border); border-radius: 14px; padding: 20px; }
        .hint { font-size: 12px; color: var(--text-muted); margin-top: 6px; }
        .btn-submit { display: flex; justify-content: center; align-items: center; gap: 10px; width: 100%; background: var(--primary); color: white; padding: 16px; border-radius: 12px; font-weight: 700; font-size: 15px; border: none; cursor: pointer; margin-top: 15px; box-shadow: 0 10px 20px -5px rgba(37, 99, 235, 0.4); transition: background 0.2s; }
        .btn-submit:hover { background: var(--primary-dark); }
        .back-links { display: flex; align-items: center; gap: 20px; flex-wrap: wrap; margin-top: 25px; }
        .back-link { display: inline-flex; align-items: center; gap: 8px; color: var(--text-muted); text-decoration: none; font-size: 14px; font-weight: 600; }
        .back-link:hover { color: var(--primary); }
        .alert-error { background: #FEF2F2; color: #DC2626; border: 1px solid #FEE2E2; padding: 12px 16px; border-radius: 12px; font-size: 13.5px; margin-bottom: 24px; font-weight: 600; }
        @media (max-width: 768px) {
            .card-wrapper { padding: 26px 20px; }
            .form-grid { grid-template-columns: 1fr; gap: 0; }
            .form-group.full { grid-column: span 1; }
        }
    </style>
</head>
<body>

    <nav class="navbar">
        <a href="owner_dashboard.php" class="logo"><i class="fa-solid fa-bolt-lightning"></i> SewaSpot Mitra</a>
        <a href="owner_dashboard.php" class="nav-dash-btn"><i class="fa-solid fa-chart-line"></i> Dashboard Mitra</a>
    </nav>

    <div class="breadcrumb-bar">
        <div class="breadcrumb-path">
            <a href="owner_dashboard.php"><i class="fa-solid fa-house"></i> Dashboard Mitra</a>
            <i class="fa-solid fa-chevron-right" style="font-size: 10px;"></i>
            <span>Tambah Venue</span>
        </div>
        <div class="breadcrumb-title">Tambah Venue & Lapangan Baru</div>
    </div>

    <div class="main-container">
        <div class="card-wrapper">
            <div class="header-title" style="margin-bottom: 0;">
                <span class="section-subtitle">Formulir Pendaftaran • Kep. Bangka Belitung</span>
                <h2>Informasi Detail Venue</h2>
                <p>Venue yang didaftarkan akan melalui tahap verifikasi/ACC oleh Admin sebelum ditampilkan ke publik.</p>
            </div>

            <?php if (!empty($notification)): ?>
                <div class="alert-error" style="margin-top: 20px;">
                    <i class="fa-solid fa-triangle-exclamation"></i> <?= htmlspecialchars($notification) ?>
                </div>
            <?php endif; ?>

            <form action="" method="POST" enctype="multipart/form-data">
                <hr class="divider">
                
                <div class="form-grid">
                    <div class="form-group">
                        <label class="form-label">Nama Pengelola / Mitra</label>
                        <div class="input-icon-wrapper"><i class="fa-regular fa-user"></i><input type="text" name="owner_name" class="form-control" value="<?= htmlspecialchars((string)($_SESSION['name'] ?? '')) ?>" required></div>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Nama Venue / Lapangan</label>
                        <div class="input-icon-wrapper"><i class="fa-solid fa-store"></i><input type="text" name="name" class="form-control" placeholder="Contoh: Energy Sport Center" value="<?= htmlspecialchars((string)($_POST['name'] ?? '')) ?>" required></div>
                    </div>
                </div>

                <div class="form-grid">
                    <div class="form-group">
                        <label class="form-label">Kategori Lapangan</label>
                        <div class="input-icon-wrapper"><i class="fa-solid fa-trophy"></i>
                            <select name="category_id" class="form-control" required style="padding-left: 46px;">
                                <option value="">-- Pilih Kategori --</option>
                                <?php if ($categories_result): while($cat = mysqli_fetch_assoc($categories_result)): ?>
                                    <option value="<?= (int)$cat['category_id'] ?>" <?= ((int)($_POST['category_id'] ?? 0) === (int)$cat['category_id']) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars((string)$cat['category_name']) ?>
                                    </option>
                                <?php endwhile; endif; ?>
                            </select>
                        </div>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Tarif Sewa per Jam (Rp)</label>
                        <div class="input-icon-wrapper"><i class="fa-solid fa-tag"></i><input type="number" name="price" class="form-control" placeholder="Contoh: 50000" min="1000" value="<?= htmlspecialchars((string)($_POST['price'] ?? '')) ?>" required></div>
                    </div>
                </div>

                <div class="form-grid">
                    <div class="form-group">
                        <label class="form-label">Jam Operasional</label>
                        <div class="input-icon-wrapper"><i class="fa-solid fa-clock"></i><input type="text" name="operational_hours" class="form-control" value="<?= htmlspecialchars((string)($_POST['operational_hours'] ?? '08:00 - 23:00')) ?>" required></div>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Wilayah (Kep. Bangka Belitung)</label>
                        <div class="input-icon-wrapper"><i class="fa-solid fa-location-dot"></i>
                            <select name="wilayah" class="form-control" required style="padding-left: 46px;">
                                <?php $sel_wil = (string)($_POST['wilayah'] ?? 'Kota Pangkalpinang'); ?>
                                <?php foreach ($wilayah_options as $w_opt => $w_coords): ?>
                                    <option value="<?= htmlspecialchars($w_opt) ?>" <?= ($sel_wil === $w_opt) ? 'selected' : '' ?>><?= htmlspecialchars($w_opt) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                </div>

                <div class="form-grid">
                    <div class="form-group">
                        <label class="form-label">Latitude (Opsional)</label>
                        <div class="input-icon-wrapper"><i class="fa-solid fa-crosshairs"></i><input type="text" name="latitude" class="form-control" placeholder="Contoh: -2.131600" value="<?= htmlspecialchars((string)($_POST['latitude'] ?? '')) ?>"></div>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Longitude (Opsional)</label>
                        <div class="input-icon-wrapper"><i class="fa-solid fa-compass"></i><input type="text" name="longitude" class="form-control" placeholder="Contoh: 106.116900" value="<?= htmlspecialchars((string)($_POST['longitude'] ?? '')) ?>"></div>
                    </div>
                </div>

                <hr class="divider">

                <div class="form-grid">
                    <div class="form-group image-option-box">
                        <label class="form-label"><i class="fa-solid fa-upload"></i> Opsi 1: Upload File Fisik</label>
                        <div class="input-icon-wrapper" style="margin-top: 8px;"><i class="fa-solid fa-image"></i><input type="file" name="image_file" class="form-control" accept="image/*" style="padding-top: 9px;"></div>
                        <div class="hint">Format: JPG, JPEG, PNG, WEBP (Maks. 5 MB).</div>
                    </div>
                    <div class="form-group image-option-box">
                        <label class="form-label"><i class="fa-solid fa-link"></i> Opsi 2: Gunakan Link URL</label>
                        <div class="input-icon-wrapper" style="margin-top: 8px;"><i class="fa-solid fa-globe"></i><input type="text" name="image_url" class="form-control" placeholder="https://..." value="<?= htmlspecialchars((string)($_POST['image_url'] ?? '')) ?>"></div>
                        <div class="hint">Tempel tautan gambar eksternal.</div>
                    </div>
                </div>

                <div class="form-group full">
                    <label class="form-label">Alamat Lengkap Lokasi</label>
                    <textarea name="address" class="form-control no-icon" rows="2" placeholder="Contoh: Jl. Jenderal Sudirman, Pangkalpinang" required><?= htmlspecialchars((string)($_POST['address'] ?? '')) ?></textarea>
                </div>

                <div class="form-group full">
                    <label class="form-label"><i class="fa-solid fa-map-location-dot"></i> Kode Embed Google Maps (Iframe - Opsional)</label>
                    <textarea name="google_maps_embed" class="form-control no-icon" rows="3" placeholder='Tempel kode iframe Google Maps di sini (contoh: <iframe src="https://..."></iframe>)'><?= htmlspecialchars((string)($_POST['google_maps_embed'] ?? '')) ?></textarea>
                    <div class="hint">Cara ambil: Buka Google Maps &rarr; Cari lokasi &rarr; Klik Bagikan &rarr; Sematkan peta (Embed a map) &rarr; Salin HTML.</div>
                </div>

                <div class="form-group full">
                    <label class="form-label">Deskripsi & Fasilitas Venue</label>
                    <textarea name="description" class="form-control no-icon" rows="4" placeholder="Jelaskan fasilitas venue Anda..." required><?= htmlspecialchars((string)($_POST['description'] ?? '')) ?></textarea>
                </div>

                <button type="submit" name="submit_mitra" class="btn-submit"><i class="fa-solid fa-paper-plane"></i> Kirim untuk Diverifikasi Admin</button>
            </form>

            <div class="back-links">
                <a href="owner_dashboard.php" class="back-link"><i class="fa-solid fa-arrow-left"></i> Kembali ke Dashboard Mitra</a>
                <a href="index.php" class="back-link"><i class="fa-solid fa-globe"></i> Beranda Utama</a>
            </div>
        </div>
    </div>

</body>
</html>