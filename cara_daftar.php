<?php
session_start();
require 'koneksi.php';

$is_logged_in = isset($_SESSION['user_id']);
$nama_user = $is_logged_in ? ucwords(strtolower($_SESSION['name'] ?? 'Pelanggan')) : '';
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Panduan Pendaftaran Mitra & Venue - SewaSpot</title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --primary: #0F172A;
            --accent: #2563EB;
            --accent-hover: #1D4ED8;
            --success: #059669;
            --success-bg: #ECFDF5;
            --bg-body: #F8FAFC;
            --card-bg: #FFFFFF;
            --text-main: #0F172A;
            --text-muted: #64748B;
            --border: #E2E8F0;
            --radius-xl: 24px;
            --radius-md: 16px;
            --shadow-lux: 0 15px 35px -5px rgba(15, 23, 42, 0.06);
            --shadow-card: 0 10px 25px -3px rgba(15, 23, 42, 0.03);
        }
        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Plus Jakarta Sans', sans-serif; }
        body { background-color: var(--bg-body); color: var(--text-main); min-height: 100vh; padding-bottom: 80px; }

        .navbar {
            background: rgba(255, 255, 255, 0.95); backdrop-filter: blur(12px);
            border-bottom: 1px solid var(--border); padding: 16px 8%;
            display: flex; justify-content: space-between; align-items: center;
            position: sticky; top: 0; z-index: 1000; box-shadow: 0 4px 20px rgba(0,0,0,0.02);
        }
        .logo { font-size: 22px; font-weight: 800; text-decoration: none; display: flex; align-items: center; gap: 8px; color: var(--accent); letter-spacing: -0.5px; }
        .nav-menu { display: flex; gap: 32px; align-items: center; list-style: none; }
        .nav-menu a { text-decoration: none; color: var(--text-muted); font-weight: 600; font-size: 14.5px; transition: color 0.2s; }
        .nav-menu a:hover, .nav-menu a.active { color: var(--accent); }
        .user-area { display: flex; align-items: center; gap: 16px; }
        .user-greeting { font-size: 14px; font-weight: 600; color: var(--primary); }
        .btn-auth-nav { background: var(--accent); color: white; padding: 9px 18px; border-radius: 12px; text-decoration: none; font-size: 13.5px; font-weight: 700; transition: 0.2s; box-shadow: 0 4px 12px rgba(37, 99, 235, 0.2); }
        .btn-auth-nav:hover { background: var(--accent-hover); }

        .hero-banner {
            background: linear-gradient(135deg, #0F172A 0%, #1E293B 100%);
            color: white; padding: 48px 8% 64px 8%; text-align: center; position: relative; overflow: hidden;
        }
        .hero-banner::after {
            content: ''; position: absolute; bottom: 0; left: 0; width: 100%; height: 20px;
            background: linear-gradient(to top, var(--bg-body), transparent);
        }
        .breadcrumb { font-size: 13px; color: #94A3B8; font-weight: 600; margin-bottom: 12px; display: inline-flex; align-items: center; gap: 8px; background: rgba(255,255,255,0.08); padding: 6px 14px; border-radius: 20px; border: 1px solid rgba(255,255,255,0.1); }
        .breadcrumb a { color: #60A5FA; text-decoration: none; }
        .hero-title { font-size: 32px; font-weight: 800; letter-spacing: -0.5px; margin-bottom: 10px; }
        .hero-subtitle { font-size: 15px; color: #94A3B8; max-width: 600px; margin: 0 auto; line-height: 1.6; }

        .main-container {
            max-width: 1100px; margin: -30px auto 0 auto; padding: 0 20px; position: relative; z-index: 10;
        }

        .lux-content-card {
            background: var(--card-bg); border: 1px solid var(--border);
            border-radius: var(--radius-xl); padding: 42px; box-shadow: var(--shadow-lux);
            display: flex; flex-direction: column; gap: 40px;
        }

        .section-header-title { font-size: 20px; font-weight: 800; color: var(--primary); display: flex; align-items: center; gap: 10px; letter-spacing: -0.3px; }

        .steps-grid {
            display: grid; grid-template-columns: repeat(2, 1fr); gap: 20px;
        }
        .step-card-item {
            background: #F8FAFC; border: 1px solid var(--border); border-radius: var(--radius-md);
            padding: 24px; display: flex; gap: 18px; align-items: flex-start; transition: all 0.25s ease;
            box-shadow: var(--shadow-card);
        }
        .step-card-item:hover {
            transform: translateY(-4px); border-color: #CBD5E1; background: #FFFFFF; box-shadow: 0 12px 30px -5px rgba(37, 99, 235, 0.08);
        }
        .step-number-badge {
            width: 44px; height: 44px; background: #EFF6FF; color: var(--accent); border: 1px solid #BFDBFE;
            border-radius: 14px; font-size: 18px; font-weight: 800; display: flex; align-items: center; justify-content: center; flex-shrink: 0;
            box-shadow: 0 4px 10px rgba(37,99,235,0.06);
        }
        .step-content-box h3 { font-size: 16px; font-weight: 800; color: var(--primary); margin-bottom: 6px; }
        .step-content-box p { font-size: 13.5px; color: var(--text-muted); line-height: 1.6; }

        .terms-grid {
            display: grid; grid-template-columns: repeat(3, 1fr); gap: 16px;
        }
        .term-item-box {
            background: #F8FAFC; border: 1px solid var(--border); border-radius: 14px; padding: 20px;
            display: flex; flex-direction: column; gap: 8px;
        }
        .term-icon { font-size: 20px; }
        .term-title { font-size: 14px; font-weight: 800; color: var(--primary); }
        .term-desc { font-size: 12.5px; color: var(--text-muted); line-height: 1.5; }

        .info-seller-box {
            background: linear-gradient(135deg, #FEF3C7 100%, #FFFBEB 0%);
            border: 1px solid #FDE68A; border-radius: var(--radius-md); padding: 28px 32px;
            display: flex; align-items: center; gap: 20px; color: #92400E;
        }
        .info-seller-icon { font-size: 32px; flex-shrink: 0; }
        .info-seller-content h4 { font-size: 16px; font-weight: 800; color: #B45309; margin-bottom: 4px; }
        .info-seller-content p { font-size: 13.5px; color: #78350F; line-height: 1.6; }

        .btn-back-home {
            display: inline-flex; align-items: center; gap: 8px; background: #F1F5F9; color: var(--primary);
            padding: 12px 24px; border-radius: 12px; font-weight: 700; font-size: 14px; text-decoration: none;
            transition: 0.2s; border: 1px solid var(--border); width: fit-content; margin-top: 10px;
        }
        .btn-back-home:hover { background: #E2E8F0; }

        @media (max-width: 900px) {
            .steps-grid { grid-template-columns: 1fr; }
            .terms-grid { grid-template-columns: 1fr; }
            .info-seller-box { flex-direction: column; text-align: center; }
        }
    </style>
</head>
<body>

    <nav class="navbar">
        <a href="index.php" class="logo"><span>⚡</span> SewaSpot</a>
        <ul class="nav-menu">
            <li><a href="index.php">Eksplor Arena</a></li>
            <li><a href="cara_daftar.php" class="active">Panduan Mitra</a></li>
        </ul>
        <div class="user-area">
            <?php if ($is_logged_in): ?>
                <span class="user-greeting">Halo, <?= htmlspecialchars($nama_user); ?></span>
                <a href="profile.php" class="btn-auth-nav" style="background: #0F172A;">Akun Saya</a>
            <?php else: ?>
                <a href="login.php" class="btn-auth-nav">Masuk / Daftar</a>
            <?php endif; ?>
        </div>
    </nav>

    <div class="hero-banner">
        <div class="breadcrumb">
            <a href="index.php">Beranda</a> &rsaquo; <span>Panduan & Syarat Mitra</span>
        </div>
        <h1 class="hero-title">Panduan Pendaftaran Mitra & Venue</h1>
        <p class="hero-subtitle">Informasi lengkap mengenai prosedur dan ketentuan bagi pemilik venue olahraga di wilayah Bangka Belitung untuk bergabung dengan SewaSpot.</p>
    </div>

    <div class="main-container">
        <div class="lux-content-card">
            
            <div>
                <div class="section-header-title" style="margin-bottom: 24px;">
                    <span>🚀</span> 4 Langkah Alur Bergabung Menjadi Mitra
                </div>
                
                <div class="steps-grid">
                    <div class="step-card-item">
                        <div class="step-number-badge">1</div>
                        <div class="step-content-box">
                            <h3>Wajib Menggunakan Akun Seller</h3>
                            <p>Untuk dapat menambahkan dan mengelola venue, Anda wajib masuk menggunakan akun yang memiliki <b>role Seller</b> (akun pelanggan murni tidak memiliki hak akses ini).</p>
                        </div>
                    </div>

                    <div class="step-card-item">
                        <div class="step-number-badge">2</div>
                        <div class="step-content-box">
                            <h3>Akses Menu Pendaftaran</h3>
                            <p>Setelah masuk menggunakan akun Seller yang sah, buka menu manajemen venue atau panel mitra untuk mulai mendaftarkan lapangan Anda.</p>
                        </div>
                    </div>

                    <div class="step-card-item">
                        <div class="step-number-badge">3</div>
                        <div class="step-content-box">
                            <h3>Isi Detail Venue Secara Lengkap</h3>
                            <p>Lengkapi nama lapangan, kategori olahraga, wilayah penempatan di Bangka, tarif sewa per jam, serta unggah foto dokumentasi asli venue.</p>
                        </div>
                    </div>

                    <div class="step-card-item">
                        <div class="step-number-badge">4</div>
                        <div class="step-content-box">
                            <h3>Verifikasi & Kelola Pesanan</h3>
                            <p>Setelah disetujui oleh Admin, Anda dapat memantau jadwal masuk, status sewa, dan operasional harian secara <i>real-time</i> dari dashboard.</p>
                        </div>
                    </div>
                </div>
            </div>

            <div>
                <div class="section-header-title" style="margin-bottom: 20px;">
                    <span>📋</span> Syarat & Ketentuan Kelayakan Venue
                </div>
                <p style="font-size: 13.5px; color: var(--text-muted); margin-bottom: 20px;">Agar pendaftaran venue Anda langsung disetujui oleh sistem verifikasi admin, pastikan kriteria berikut terpenuhi:</p>
                
                <div class="terms-grid">
                    <div class="term-item-box">
                        <div class="term-icon">📍</div>
                        <div class="term-title">Lokasi Jelas</div>
                        <div class="term-desc">Venue wajib berlokasi fisik yang jelas di wilayah Bangka Belitung dengan akses kendaraan yang memadai.</div>
                    </div>
                    <div class="term-item-box">
                        <div class="term-icon">📸</div>
                        <div class="term-title">Foto Original</div>
                        <div class="term-desc">Foto lapangan atau fasilitas yang diunggah harus asli, jernih, dan mencerminkan kondisi lapangan saat ini.</div>
                    </div>
                    <div class="term-item-box">
                        <div class="term-icon">⚡</div>
                        <div class="term-title">Komitmen Jadwal</div>
                        <div class="term-desc">Mitra siap menjaga akurasi ketersediaan jam sewa untuk menghindari bentrok jadwal pemesanan pelanggan.</div>
                    </div>
                </div>
            </div>

            <div class="info-seller-box">
                <div class="info-seller-icon">💡</div>
                <div class="info-seller-content">
                    <h4>Catatan Penting Hak Akses Akun</h4>
                    <p>Halaman ini bersifat edukasi dan panduan murni. Akun berstatus <b>Pelanggan (Customer)</b> tidak dapat mendaftarkan venue. Pastikan Anda masuk menggunakan akun dengan <b>role Seller</b> untuk mengelola atau mendaftarkan lapangan.</p>
                </div>
            </div>

            <div>
                <a href="index.php" class="btn-back-home">&larr; Kembali ke Beranda Eksplor Arena</a>
            </div>

        </div>
    </div>

</body>
</html>