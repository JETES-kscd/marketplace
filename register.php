<?php
require 'koneksi.php';
$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $name             = trim($_POST['name']);
    $email            = trim($_POST['email']);
    $password         = $_POST['password'];
    $confirm_password = $_POST['confirm_password'];
    $role             = isset($_POST['role']) ? trim($_POST['role']) : 'customer';

    // Validasi ketat: HANYA boleh 'customer' atau 'seller'. 'admin' dilarang keras didaftar via publik!
    if ($role !== 'seller' && $role !== 'customer') {
        $role = 'customer';
    }

    if (empty($name) || empty($email) || empty($password) || empty($confirm_password)) {
        $error = "Semua kolom wajib diisi!";
    } elseif ($password !== $confirm_password) {
        $error = "Konfirmasi password tidak cocok!";
    } elseif (strlen($password) < 6) {
        $error = "Password minimal harus 6 karakter!";
    } else {
        // Cek apakah email sudah terdaftar di database
        $cek = mysqli_query($koneksi, "SELECT * FROM users WHERE email = '$email'");
        if (mysqli_num_rows($cek) > 0) {
            $error = "Email sudah terdaftar, silakan gunakan email lain.";
        } else {
            $password_hash = password_hash($password, PASSWORD_DEFAULT);

            // Mendaftarkan user baru (role dijamin hanya customer atau seller)
            $query = "INSERT INTO users (name, email, password, role) VALUES ('$name', '$email', '$password_hash', '$role')";
            if (mysqli_query($koneksi, $query)) {
                $success = "Registrasi akun berhasil! Silakan <a href='login.php' style='color:#2563EB; font-weight:700;'>Masuk di sini</a>.";
            } else {
                $error = "Terjadi kesalahan pada sistem database: " . mysqli_error($koneksi);
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Daftar Akun Profesional - SewaSpot</title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --primary: #2563EB;
            --primary-hover: #1D4ED8;
            --success: #059669;
            --bg-body: #F8FAFC;
            --card-bg: #FFFFFF;
            --text-main: #0F172A;
            --text-muted: #64748B;
            --border: #E2E8F0;
            --border-focus: #2563EB;
            --radius-xl: 24px;
            --radius-md: 12px;
            --shadow-lux: 0 25px 50px -12px rgba(15, 23, 42, 0.08);
        }
        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Plus Jakarta Sans', sans-serif; }
        body {
            background-color: var(--bg-body);
            color: var(--text-main);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px;
        }

        .auth-container {
            width: 100%;
            max-width: 960px;
            background: var(--card-bg);
            border: 1px solid var(--border);
            border-radius: var(--radius-xl);
            box-shadow: var(--shadow-lux);
            display: grid;
            grid-template-columns: 420px 1fr;
            overflow: hidden;
        }

        .auth-sidebar {
            background: linear-gradient(135deg, #0F172A 0%, #1E293B 100%);
            color: #FFFFFF;
            padding: 48px 40px;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
        }
        .sidebar-logo {
            font-size: 24px; font-weight: 800; color: #FFFFFF; text-decoration: none; display: inline-flex; align-items: center; gap: 8px; letter-spacing: -0.5px;
        }
        .sidebar-content h2 {
            font-size: 28px; font-weight: 800; line-height: 1.3; margin-bottom: 12px; letter-spacing: -0.5px;
        }
        .sidebar-content p { font-size: 14px; color: #94A3B8; line-height: 1.6; }
        .sidebar-footer { font-size: 12.5px; color: #64748B; }

        .auth-form-wrapper {
            padding: 40px 44px;
            background: #FFFFFF;
            display: flex;
            flex-direction: column;
            justify-content: center;
        }

        .form-header { margin-bottom: 24px; }
        .form-header h1 { font-size: 22px; font-weight: 800; color: var(--text-main); letter-spacing: -0.5px; margin-bottom: 4px; }
        .form-header p { font-size: 13.5px; color: var(--text-muted); }

        .form-group { margin-bottom: 16px; }
        .form-group label { display: block; font-size: 12px; font-weight: 700; color: var(--text-main); margin-bottom: 6px; text-transform: uppercase; letter-spacing: 0.5px; }
        
        .input-container { position: relative; display: flex; align-items: center; }
        .form-group input, .form-group select {
            width: 100%; padding: 12px 16px; border: 1.5px solid var(--border); border-radius: var(--radius-md); font-size: 14px; outline: none; background: #F8FAFC; color: var(--text-main); transition: all 0.2s ease;
        }
        .form-group input:focus, .form-group select:focus { border-color: var(--border-focus); background: #FFFFFF; box-shadow: 0 0 0 4px rgba(37, 99, 235, 0.08); }
        
        .toggle-password {
            position: absolute; right: 14px; background: none; border: none; cursor: pointer; color: var(--text-muted); font-size: 13px; font-weight: 700;
        }
        .toggle-password:hover { color: var(--primary); }

        .password-strength-bar {
            height: 4px; background: #E2E8F0; border-radius: 2px; margin-top: 6px; overflow: hidden; display: flex;
        }
        .strength-fill { width: 0%; height: 100%; transition: width 0.3s, background-color 0.3s; }

        .btn-submit {
            width: 100%; background: var(--primary); color: white; border: none; padding: 14px; border-radius: var(--radius-md); font-weight: 800; font-size: 15px; cursor: pointer; transition: all 0.2s; margin-top: 6px; box-shadow: 0 4px 14px rgba(37, 99, 235, 0.25);
        }
        .btn-submit:hover { background: var(--primary-hover); transform: translateY(-1px); box-shadow: 0 6px 18px rgba(37, 99, 235, 0.35); }
        
        .alert-error { 
            background: #FEF2F2; color: #DC2626; border: 1px solid #FEE2E2; padding: 10px 14px; border-radius: var(--radius-md); font-size: 13px; margin-bottom: 16px; font-weight: 600; display: flex; align-items: center; gap: 8px;
        }
        .alert-success { 
            background: #F0FDF4; color: #16A34A; border: 1px solid #BBF7D0; padding: 10px 14px; border-radius: var(--radius-md); font-size: 13px; margin-bottom: 16px; font-weight: 600;
        }
        
        .auth-footer { text-align: center; margin-top: 20px; font-size: 13.5px; color: var(--text-muted); font-weight: 500; }
        .auth-footer a { color: var(--primary); text-decoration: none; font-weight: 700; }
        .auth-footer a:hover { text-decoration: underline; }

        @media (max-width: 850px) {
            .auth-container { grid-template-columns: 1fr; max-width: 480px; }
            .auth-sidebar { display: none; }
            .auth-form-wrapper { padding: 36px 28px; }
        }
    </style>
</head>
<body>
    <div class="auth-container">
        
        <!-- Sisi Kiri: Panel Visual & Branding -->
        <div class="auth-sidebar">
            <a href="index.php" class="sidebar-logo">
                <span style="color: #F97316;">⚡</span> SewaSpot
            </a>
            <div class="sidebar-content">
                <h2>Mulai Kelola & Booking Arena Tanpa Batas.</h2>
                <p>Bergabunglah dengan ribuan pengelola dan pencinta olahraga untuk pengalaman pemesanan lapangan olahraga terbaik, cepat, dan transparan.</p>
            </div>
            <div class="sidebar-footer">
                &copy; 2026 SewaSpot Enterprise. All rights reserved.
            </div>
        </div>

        <!-- Sisi Kanan: Form Pendaftaran -->
        <div class="auth-form-wrapper">
            <div class="form-header">
                <h1>Buat Akun Baru</h1>
                <p>Silakan lengkapi data diri Anda di bawah ini.</p>
            </div>

            <?php if (!empty($error)) : ?>
                <div class="alert-error">
                    <span>⚠️</span> <?= htmlspecialchars($error); ?>
                </div>
            <?php endif; ?>

            <?php if (!empty($success)) : ?>
                <div class="alert-success">
                    <?= $success; ?>
                </div>
            <?php endif; ?>

            <form action="register.php" method="POST">
                <div class="form-group">
                    <label>Nama Lengkap</label>
                    <input type="text" name="name" placeholder="Contoh: Budi Santoso" required autocomplete="off">
                </div>

                <div class="form-group">
                    <label>Alamat Email</label>
                    <input type="email" name="email" placeholder="nama@email.com" required autocomplete="off">
                </div>

                <div class="form-group">
                    <label>Daftar Sebagai (Role)</label>
                    <select name="role" required>
                        <option value="customer">Customer (Penyewa Lapangan)</option>
                        <option value="seller">Seller / Mitra (Pemilik Venue)</option>
                    </select>
                </div>
                
                <div class="form-group">
                    <label>Password</label>
                    <div class="input-container">
                        <input type="password" name="password" id="passwordField" placeholder="Minimal 6 karakter" required oninput="checkPasswordStrength(this.value)">
                        <button type="button" class="toggle-password" id="toggleBtn" onclick="togglePasswordVisibility('passwordField', 'toggleBtn')">Lihat</button>
                    </div>
                    <div class="password-strength-bar">
                        <div class="strength-fill" id="strengthFill"></div>
                    </div>
                </div>

                <div class="form-group">
                    <label>Konfirmasi Password</label>
                    <div class="input-container">
                        <input type="password" name="confirm_password" id="confirmPasswordField" placeholder="Ulangi password Anda" required>
                        <button type="button" class="toggle-password" id="toggleConfirmBtn" onclick="togglePasswordVisibility('confirmPasswordField', 'toggleConfirmBtn')">Lihat</button>
                    </div>
                </div>

                <button type="submit" class="btn-submit">Daftar Sekarang</button>
            </form>

            <div class="auth-footer">
                Sudah punya akun? <a href="login.php">Masuk di sini</a>
            </div>
        </div>

    </div>

    <script>
        function togglePasswordVisibility(fieldId, btnId) {
            const passwordInput = document.getElementById(fieldId);
            const toggleBtn = document.getElementById(btnId);
            
            if (passwordInput.type === 'password') {
                passwordInput.type = 'text';
                toggleBtn.textContent = 'Sembunyikan';
            } else {
                passwordInput.type = 'password';
                toggleBtn.textContent = 'Lihat';
            }
        }

        function checkPasswordStrength(password) {
            const fill = document.getElementById('strengthFill');
            let strength = 0;

            if (password.length >= 6) strength += 33;
            if (password.match(/[A-Z]/) && password.match(/[0-9]/)) strength += 33;
            if (password.length >= 10 && password.match(/[^a-zA-Z0-9]/)) strength += 34;

            fill.style.width = strength + '%';
            if (strength <= 33) {
                fill.style.backgroundColor = '#EF4444';
            } else if (strength <= 66) {
                fill.style.backgroundColor = '#F59E0B';
            } else {
                fill.style.backgroundColor = '#10B981';
            }
        }
    </script>
</body>
</html>