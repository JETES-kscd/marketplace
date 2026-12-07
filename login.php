<?php
session_start();
require 'koneksi.php';
$error = '';

// Variabel untuk mendeteksi apakah yang login barusan adalah admin
$admin_redirect = false;

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $email        = trim($_POST['email'] ?? '');
    $password     = $_POST['password'] ?? '';
    $robot_check  = $_POST['robot_check'] ?? '';

    // Validasi Captcha "I'm not a robot"
    if ($robot_check !== 'verified') {
        $error = "Mohon verifikasi bahwa Anda bukan robot dengan mencentang kotak reCAPTCHA!";
    } elseif (empty($email) || empty($password)) {
        $error = "Email dan password wajib diisi!";
    } else {
        $query = mysqli_query($koneksi, "SELECT * FROM users WHERE email = '$email'");
        if ($query && mysqli_num_rows($query) === 1) {
            $user = mysqli_fetch_assoc($query);
            
            if (password_verify($password, $user['password'])) {
                $_SESSION['user_id'] = $user['user_id'];
                $_SESSION['name']    = $user['name']; 
                $_SESSION['role']    = $user['role'];

                if ($user['role'] === 'admin') {
                    // Tandai bahwa login sebagai admin berhasil untuk menampilkan halaman transisi
                    $admin_redirect = true;
                } elseif ($user['role'] === 'seller') {
                    header("Location: index.php");
                    exit;
                } else {
                    header("Location: index.php");
                    exit;
                }
            } else {
                $error = "Password yang Anda masukkan salah!";
            }
        } else {
            $error = "Email belum terdaftar!";
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Masuk - SewaSpot</title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --primary: #2563EB;
            --primary-hover: #1D4ED8;
            --bg-body: #090D16;
            --card-bg: #FFFFFF;
            --text-main: #0F172A;
            --text-muted: #64748B;
            --border: #E2E8F0;
            --border-focus: #2563EB;
            --radius-xl: 32px;
            --radius-md: 14px;
            --shadow-lux: 0 30px 60px -15px rgba(0, 0, 0, 0.4);
        }
        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Plus Jakarta Sans', sans-serif; }
        body {
            background: linear-gradient(135deg, #090D16 0%, #1E293B 100%);
            color: var(--text-main);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px;
            position: relative;
            overflow-x: hidden;
        }

        /* Efek Ambient Glow Belakang */
        body::before {
            content: '';
            position: absolute;
            width: 500px;
            height: 500px;
            background: radial-gradient(circle, rgba(37, 99, 235, 0.2) 0%, transparent 70%);
            filter: blur(120px);
            top: -100px;
            right: -100px;
            border-radius: 50%;
            z-index: 0;
        }

        .auth-container {
            width: 100%;
            max-width: 1060px;
            background: var(--card-bg);
            border: 1px solid rgba(255, 255, 255, 0.15);
            border-radius: var(--radius-xl);
            box-shadow: var(--shadow-lux);
            display: grid;
            grid-template-columns: 460px 1fr;
            overflow: hidden;
            position: relative;
            z-index: 1;
            animation: fadeIn 0.7s cubic-bezier(0.16, 1, 0.3, 1);
        }

        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(30px) scale(0.98); }
            to { opacity: 1; transform: translateY(0) scale(1); }
        }

        .auth-sidebar {
            background: linear-gradient(160deg, #0F172A 0%, #1E293B 100%);
            color: #FFFFFF;
            padding: 60px 48px;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            position: relative;
            overflow: hidden;
        }
        .auth-sidebar::before {
            content: '';
            position: absolute;
            top: -50px;
            left: -50px;
            width: 250px;
            height: 250px;
            background: rgba(37, 99, 235, 0.15);
            filter: blur(70px);
            border-radius: 50%;
        }
        .logo { font-size: 26px; font-weight: 800; color: #FFFFFF; text-decoration: none; display: inline-flex; align-items: center; gap: 10px; letter-spacing: -0.5px; }
        .sidebar-content h2 { font-size: 32px; font-weight: 800; line-height: 1.25; margin-bottom: 16px; letter-spacing: -0.5px; }
        .sidebar-content p { font-size: 15px; color: #94A3B8; line-height: 1.7; }
        .sidebar-footer { font-size: 13px; color: #64748B; position: relative; z-index: 2; }

        .auth-form-wrapper {
            padding: 56px 52px;
            background: #FFFFFF;
            display: flex;
            flex-direction: column;
            justify-content: center;
        }

        .form-header { margin-bottom: 28px; }
        .form-header h1 { font-size: 26px; font-weight: 800; color: var(--text-main); margin-bottom: 8px; letter-spacing: -0.5px; }
        .form-header p { font-size: 14px; color: var(--text-muted); }

        .form-group { margin-bottom: 20px; }
        .form-group label { display: block; font-size: 12px; font-weight: 800; color: var(--text-main); margin-bottom: 8px; text-transform: uppercase; letter-spacing: 0.5px; }
        .form-group input[type="email"],
        .form-group input[type="password"] {
            width: 100%; padding: 14px 18px; border: 1.5px solid var(--border); border-radius: var(--radius-md); font-size: 14.5px; outline: none; background: #F8FAFC; color: var(--text-main);
            transition: all 0.25s ease; font-weight: 600;
        }
        .form-group input:focus { border-color: var(--border-focus); background: #FFFFFF; box-shadow: 0 0 0 4px rgba(37, 99, 235, 0.1); }

        /* Styling Kotak "I'm not a robot" ala Google reCAPTCHA */
        .recaptcha-box-container {
            background: #F9FAFB;
            border: 1px solid #D1D5DB;
            border-radius: 8px;
            padding: 14px 18px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 24px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.02);
            transition: all 0.2s;
        }
        .recaptcha-box-container:hover { border-color: #9CA3AF; }
        .recaptcha-left {
            display: flex;
            align-items: center;
            gap: 12px;
            cursor: pointer;
        }
        .recaptcha-checkbox {
            width: 26px;
            height: 26px;
            border: 2px solid #C5C7C9;
            border-radius: 3px;
            background: #FFFFFF;
            display: flex;
            align-items: center;
            justify-content: center;
            transition: all 0.2s;
        }
        .recaptcha-checkbox.checked {
            background: #FFFFFF;
            border-color: #2563EB;
        }
        .recaptcha-checkbox.checked::after {
            content: '✔';
            color: #2563EB;
            font-size: 16px;
            font-weight: 900;
        }
        .recaptcha-label {
            font-size: 13.5px;
            font-weight: 600;
            color: #374151;
            user-select: none;
        }
        .recaptcha-brand {
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
        }
        .recaptcha-logo-text { font-size: 10px; font-weight: 800; color: #555; letter-spacing: 0.5px; }
        .recaptcha-subtext { font-size: 8.5px; color: #777; }

        .btn-submit {
            width: 100%; background: var(--primary); color: white; border: none; padding: 16px; border-radius: var(--radius-md); font-weight: 800; font-size: 15px; cursor: pointer; transition: all 0.25s ease;
            box-shadow: 0 10px 25px -4px rgba(37, 99, 235, 0.4);
        }
        .btn-submit:hover { background: var(--primary-hover); transform: translateY(-2px); box-shadow: 0 14px 30px -4px rgba(37, 99, 235, 0.5); }
        
        .alert-error { 
            background: #FEF2F2; color: #DC2626; border: 1px solid #FEE2E2; padding: 14px 18px; border-radius: var(--radius-md); font-size: 13.5px; margin-bottom: 24px; font-weight: 700;
            display: flex; align-items: center; gap: 10px;
        }

        .admin-success-box {
            text-align: center;
            padding: 20px;
        }
        .btn-admin-tab {
            display: inline-block;
            background: #059669;
            color: white;
            padding: 15px 30px;
            border-radius: var(--radius-md);
            font-weight: 800;
            text-decoration: none;
            margin-top: 22px;
            box-shadow: 0 10px 25px rgba(5, 150, 105, 0.35);
            transition: all 0.25s;
        }
        .btn-admin-tab:hover { background: #047857; transform: translateY(-2px); }

        @media (max-width: 850px) {
            .auth-container { grid-template-columns: 1fr; max-width: 480px; }
            .auth-sidebar { display: none; }
            .auth-form-wrapper { padding: 40px 30px; }
        }
    </style>
</head>
<body>
    <div class="auth-container">
        
        <div class="auth-sidebar">
            <a href="index.php" class="logo">
                <span style="color: #F97316;">⚡</span> SewaSpot
            </a>
            <div class="sidebar-content">
                <h2>Kelola & Sewa Arena Olahraga Jadi Lebih Mudah.</h2>
                <p>Masuk ke akun Anda untuk melanjutkan reservasi lapangan terbaik atau mengelola venue olahraga Anda secara profesional.</p>
            </div>
            <div class="sidebar-footer">
                &copy; 2026 SewaSpot Enterprise. All rights reserved.
            </div>
        </div>

        <div class="auth-form-wrapper">
            <?php if ($admin_redirect): ?>
                <!-- TAMPILAN TRANSISI KETIKA ADMIN BERHASIL LOGIN -->
                <div class="admin-success-box">
                    <div style="font-size: 60px; margin-bottom: 14px;">🎉</div>
                    <h1 style="font-size: 24px; font-weight: 800; color: var(--text-main);">Login Admin Berhasil!</h1>
                    <p style="color: var(--text-muted); font-size: 14.5px; margin-top: 8px; line-height: 1.6;">
                        Silakan klik tombol di bawah ini untuk membuka Panel Verifikasi Admin di tab baru.
                    </p>
                    <a href="admin/admin_venues.php" target="_blank" class="btn-admin-tab">
                        🚀 Buka Panel Admin di Tab Baru
                    </a>
                    <div style="margin-top: 26px;">
                        <a href="index.php" style="color: var(--primary); font-size: 14px; text-decoration: none; font-weight: 700;">Atau kembali ke Beranda Utama</a>
                    </div>
                </div>
            <?php else: ?>
                <!-- FORM LOGIN BIASA -->
                <div class="form-header">
                    <h1>Selamat Datang</h1>
                    <p>Masukkan kredensial Anda untuk masuk ke sistem.</p>
                </div>

                <?php if (!empty($error)) : ?>
                    <div class="alert-error">
                        <span>⚠️</span> <?= htmlspecialchars($error); ?>
                    </div>
                <?php endif; ?>

                <form action="login.php" method="POST" id="loginForm">
                    <div class="form-group">
                        <label>Alamat Email</label>
                        <input type="email" name="email" placeholder="nama@email.com" required autocomplete="off">
                    </div>
                    
                    <div class="form-group">
                        <label>Password</label>
                        <input type="password" name="password" placeholder="Masukkan password Anda" required>
                    </div>

                    <!-- Kotak Verifikasi "I'm not a robot" -->
                    <div class="recaptcha-box-container" onclick="toggleRobot()">
                        <div class="recaptcha-left">
                            <div class="recaptcha-checkbox" id="robotCheckbox"></div>
                            <span class="recaptcha-label">I'm not a robot</span>
                        </div>
                        <div class="recaptcha-brand">
                            <span style="font-size: 16px;">🛡️</span>
                            <span class="recaptcha-logo-text">reCAPTCHA</span>
                            <span class="recaptcha-subtext">Privacy - Terms</span>
                        </div>
                    </div>
                    <!-- Input Tersembunyi Status Robot -->
                    <input type="hidden" name="robot_check" id="robotCheckInput" value="">

                    <button type="submit" class="btn-submit">Masuk ke Akun</button>
                </form>

                <div style="text-align: center; margin-top: 28px; font-size: 14px; color: var(--text-muted);">
                    Belum punya akun? <a href="register.php" style="color: var(--primary); text-decoration: none; font-weight: 700;">Daftar sekarang</a>
                </div>
            <?php endif; ?>
        </div>

    </div>

    <!-- Script Interaktif untuk Kotak "I'm not a robot" -->
    <script>
        function toggleRobot() {
            let checkbox = document.getElementById('robotCheckbox');
            let input = document.getElementById('robotCheckInput');

            if (input.value === 'verified') {
                checkbox.classList.remove('checked');
                input.value = '';
            } else {
                checkbox.classList.add('checked');
                input.value = 'verified';
            }
        }

        // Validasi ekstra sebelum form dikirim
        document.getElementById('loginForm')?.addEventListener('submit', function(e) {
            let robotVal = document.getElementById('robotCheckInput').value;
            if (robotVal !== 'verified') {
                e.preventDefault();
                alert('Silakan centang kotak "I\'m not a robot" terlebih dahulu.');
            }
        });
    </script>
</body>
</html>