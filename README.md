# ⚡ SewaSpot Geo Babel (`marketplace`)

**SewaSpot Geo Babel** adalah aplikasi web geospasial untuk pemetaan lokasi, pencarian berbasis radius jarak, dan reservasi lapangan olahraga serta studio latihan di wilayah **Kepulauan Bangka Belitung**.

Aplikasi ini mengintegrasikan basis data spasial **MySQL 8.4.3** (`POINT` SRID 4326, *spatial index*, dan *trigger* koordinat) dengan peta interaktif **Leaflet.js & OpenStreetMap** serta alur pemesanan *end-to-end* mulai dari pencarian venue, pemilihan slot waktu, pembayaran, manajemen poin, penerbitan *e-ticket*, hingga verifikasi venue oleh administrator.

## ✨ Fitur Utama

### 1. Pemetaan & Pencarian Geospasial (Bangka Belitung)

* **Peta Interaktif Wilayah Babel:** Menampilkan persebaran venue berstatus `active` lengkap dengan koordinat spasial (`geom_point` SRID 4326) dan pembatasan area navigasi di sekitar Kepulauan Bangka Belitung.

* **Titik Acuan & Lokasi GPS:** Mendukung pemilihan titik acuan kota/kabupaten di Bangka Belitung maupun deteksi lokasi pengguna secara *real-time* melalui GPS browser.

* **Filter Wilayah, Kategori & Radius Jarak:** Menyaring venue berdasarkan wilayah administratif, kategori olahraga/studio, kata kunci, serta radius jarak (`3 km`, `5 km`, `10 km`, `15 km`, `25 km`, atau semua jarak) dengan visualisasi lingkaran radius pada peta.

* **Kalkulasi Jarak & Deteksi Beda Pulau:** Menghitung jarak dari titik acuan/GPS, mengurutkan venue dari yang terdekat, serta memberi penanda khusus apabila pengguna dan venue berada di pulau berbeda (Pulau Bangka vs Pulau Belitung).

### 2. Reservasi, Pembayaran & E-Ticket

* **Detail Venue & Tautan Rute:** Menampilkan peta lokasi venue, estimasi jarak, ulasan & rating pengguna, aturan lapangan, serta tautan langsung menuju petunjuk arah rute.

* **Pencegahan Bentrok Jadwal (*Anti-Double Booking*):** Validasi ketersediaan slot tanggal, jam mulai, dan durasi bermain sesuai jam operasional lapangan agar tidak terjadi pemesanan ganda.

* **Checkout, Pembayaran & Poin Loyalitas:** Mendukung pencatatan transaksi pada tabel `bookings` dan `payments` (QRIS, Virtual Account, Minimarket) serta pengelolaan saldo `points` pengguna.

* **Riwayat Sewa & E-Ticket:** Halaman profil pengguna untuk memantau riwayat transaksi, memberikan ulasan, dan mencetak/mengunduh *e-ticket* reservasi.

### 3. Manajemen Multi-Peran (*Role-Based Access*)

* **Customer (`customer`):** Mencari venue di peta, memesan jadwal lapangan, melakukan pembayaran, menggunakan poin, mengakses *e-ticket*, dan memberi ulasan.

* **Mitra / Pemilik Venue (`seller`):** Mengajukan dan mengelola data venue, titik koordinat lokasi, tarif sewa per jam, serta memantau pesanan masuk.

* **Administrator (`admin`):** Memeriksa detail pengajuan venue baru dari mitra dan melakukan persetujuan (`ACC` / `active`) maupun penolakan (`rejected`).

## 🛠️ Teknologi yang Digunakan

* **Backend:** PHP 8.3 (Native PHP & MySQLi Prepared Statements)

* **Database:** MySQL 8.4.3 (InnoDB, Spatial `POINT` SRID 4326, `SPATIAL INDEX`, & `TRIGGER`)

* **Frontend & Peta:** HTML5, CSS3, JavaScript, Leaflet.js, OpenStreetMap, Font Awesome, SweetAlert2

* **Local Server & Tools:** Laragon v8.5.0, phpMyAdmin

## 🗄️ Struktur Database (`marketplace`)

Basis data terdiri dari 6 tabel utama ber-engine **InnoDB**:

| Nama Tabel | Deskripsi | Kolom Utama | 
| ----- | ----- | ----- | 
| `users` | Data akun pengguna, hak akses peran, dan saldo poin | `user_id`, `name`, `email`, `password`, `role`, `points` | 
| `categories` | Master kategori lapangan & studio | `category_id`, `category_name` | 
| `venues` | Data venue, koordinat spasial, tarif, dan status verifikasi | `venue_id`, `seller_id`, `category_id`, `venue_name`, `location`, `wilayah`, `latitude`, `longitude`, `geom_point`, `price_per_hour`, `status`, `operational_hours` | 
| `bookings` | Data pemesanan jadwal sewa lapangan | `booking_id`, `user_id`, `venue_id`, `booking_date`, `start_time`, `end_time`, `total_price`, `status` | 
| `payments` | Catatan metode dan status pembayaran reservasi | `payment_id`, `booking_id`, `payment_method`, `payment_status`, `payment_date` | 
| `reviews` | Rating dan ulasan pengguna terhadap venue | `review_id`, `user_id`, `venue_id`, `rating`, `comment` | 

> **Catatan Spasial:** Tabel `venues` dilengkapi indeks spasial `idx_venues_geom_point` pada kolom `geom_point` (`SRID 4326`) serta *trigger* `trg_venues_before_insert_geom` dan `trg_venues_before_update_geom` untuk menjaga konsistensi nilai `latitude`, `longitude`, dan geometri titik di area Kepulauan Bangka Belitung.

## 🚀 Panduan Instalasi & Menjalankan Proyek

1. **Salin Folder Proyek**

   * Letakkan folder proyek ke dalam direktori web server Laragon:

     ```
     C:\laragon\www\marketplace
     ```

2. **Buat & Impor Database**

   * Jalankan layanan **Apache** dan **MySQL** melalui Laragon.

   * Buka **phpMyAdmin** (`http://localhost/phpmyadmin`), buat database baru bernama `marketplace` dengan collation `utf8mb4_0900_ai_ci`.

   * Impor file SQL (`marketplace (8).sql`) ke dalam database `marketplace`.

3. **Sesuaikan Konfigurasi Koneksi**

   * Pastikan file `koneksi.php` mengarah ke database `marketplace`:

     ```php
     $koneksi = mysqli_connect("localhost", "root", "", "marketplace");
     ```

4. **Akses Aplikasi di Browser**

   * Buka aplikasi melalui alamat:

     ```
     http://localhost/marketplace/
     ```

## 🔐 Akun Uji Coba (Demo Credentials)

Gunakan akun berikut untuk menguji masing-masing peran di dalam sistem:

| Peran (*Role*) | Email | Password | Hak Akses Utama | 
| ----- | ----- | ----- | ----- | 
| **Customer (Pengguna)** | `NG@gmail.com` | `1234567` | Pencarian peta & radius, booking lapangan, pembayaran, e-ticket, dan ulasan | 
| **Seller (Mitra Venue)** | `dui@gmail.com` | `123456` | Pengelolaan data venue milik mitra dan pemantauan reservasi | 
| **Admin (Administrator)** | `dev@gmail.com` | `nagata` | Verifikasi pengajuan venue baru (`ACC` / `Tolak`) pada panel admin | 

> ⚠️ **Catatan Keamanan:** Kredensial di atas disediakan khusus untuk keperluan pengujian dan demonstrasi lokal. Segera ubah kata sandi sebelum melakukan publikasi ke lingkungan produksi.
