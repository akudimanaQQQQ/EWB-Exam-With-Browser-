# EWB (Exam With Browser) — Aplikasi Ujian Sekolah Dasar (Kelas 3–6)

Aplikasi ujian berbasis browser (CBT) yang ringan, aman (anti-XSS & anti-SQL Injection), serta dirancang khusus untuk Sekolah Dasar (SD) kelas 3–6. Mendukung soal Pilihan Ganda (1 jawaban atau >1 jawaban), Esai, Praktik Kamera & Mikrofon langsung dari browser, serta **Konverter PDF ↔ `.EWB`** terintegrasi.

---

## Fitur Utama

1. **Ujian Browser Aman & Terjadwal**
   - Mode layar penuh terkunci (auto-submit otomatis jika pelanggaran keluar layar/pindah tab melebihi 3 kali).
   - Jadwal jam custom (sesi ujian dan jam istirahat/pulang) serta PIN Pengawas.
   - Mendukung soal **PG Tunggal**, **PG Kompleks (>1 jawaban)**, **Esai**, dan **Praktik Kamera/Mikrofon**.
2. **Konverter PDF ↔ `.EWB` Terintegrasi (Tab `PDF ↔ EWB`)**
   - **PDF → `.EWB`**: Mengekstrak teks PDF langsung di browser menggunakan `PDF.js`, memetakan metadata (`Judul`, `Mapel`, `Kelas`, `Durasi`) dan soal bernomor (opsi `A–D` & `Kunci`), lalu mengemasnya ke format `.ewb` (`EWB_SD_2026_SECURE`).
   - **`.EWB` → PDF**: Mendekode file `.ewb` menjadi dokumen PDF siap cetak menggunakan `jsPDF` (termasuk opsi, kunci jawaban opsional, dan gambar soal).
   - Tersedia juga tombol **Unduh PDF** langsung pada daftar paket ujian tersimpan di tab **Guru / Admin**.
3. **Tema Otomatis Mengikuti Perangkat**
   - Tampilan antarmuka dan tombol otomatis menyesuaikan tema terang (*light*) atau gelap (*dark*) perangkat pengguna melalui `prefers-color-scheme`.
4. **Tombol Github Source**
   - Tersedia tombol berlogo GitHub dengan teks **Source** di bagian footer yang mengarah langsung ke repositori [`akudimanaQQQQ/EWB-Exam-With-Browser-`](https://github.com/akudimanaQQQQ/EWB-Exam-With-Browser-).

---

## 1. Struktur File Proyek

```text
ewb-sekolah/
├── index.php          # Beranda, Siswa, Konverter PDF ↔ EWB, Guru, Pengawas, Admin & Jadwal
├── config/
│   └── db.php         # Koneksi PDO database & helper keamanan (anti-XSS & CSRF)
├── database.sql       # Skema tabel & akun Admin bawaan
├── storage/
│   ├── ewb/           # Penyimpanan otomatis file paket soal (.ewb) di disk server
│   └── media/         # Penyimpanan otomatis rekaman video/audio praktik siswa (.webm)
└── README.md          # Panduan instalasi & penggunaan
```

---

## 2. Persyaratan Server

- **PHP 8.0+** (disarankan XAMPP, Laragon, atau web hosting PHP)
- Ekstensi PHP aktif: `pdo_mysql`, `fileinfo`, `json`
- **MySQL 5.7+ / MariaDB 10.4+**
- **HTTPS / `localhost`** (wajib agar fitur Kamera & Mikrofon browser dapat berjalan)

---

## 3. Cara Pemasangan (Instalasi)

### Langkah 1 — Salin File ke Server
1. Letakkan seluruh isi proyek ke folder web server Anda:
   - **XAMPP:** `C:\xampp\htdocs\ewb\`
   - **Laragon:** `C:\laragon\www\ewb\`
   - **Linux / Hosting:** `/var/www/html/ewb/`
2. Pastikan folder `storage/ewb/` dan `storage/media/` memiliki izin tulis (*writable*). Di Linux/macOS jalankan:
   ```bash
   chmod -R 755 storage/
   ```

### Langkah 2 — Impor Database (`database.sql`)
1. Buka **phpMyAdmin** (atau terminal MySQL/MariaDB).
2. Buat database baru bernama `ewb_sekolah` (atau langsung impor `database.sql` yang sudah menyertakan `CREATE DATABASE`).
3. Impor file **`database.sql`** ke dalam database tersebut.

### Langkah 3 — Atur Koneksi Database (`config/db.php`)
Sesuaikan kredensial database pada `config/db.php`:
```php
$DB_HOST = getenv('EWB_DB_HOST') ?: '127.0.0.1';
$DB_NAME = getenv('EWB_DB_NAME') ?: 'ewb_sekolah';
$DB_USER = getenv('EWB_DB_USER') ?: 'root';
$DB_PASS = getenv('EWB_DB_PASS') ?: '';
```

### Langkah 4 — Jalankan Aplikasi & Login Pertama
1. Akses di browser:
   ```text
   http://localhost/ewb/index.php
   ```
2. Masuk ke tab **Guru / Admin** menggunakan akun **Admin** bawaan:
   - **Username:** `admin`
   - **Password:** `password`
   - **PIN Pengawas Default:** `1234`
3. Segera buat akun **Guru** dan **Pengawas** melalui tab **Kelola Akun**.

---

## 4. Alur Penggunaan Singkat

1. **Admin / Guru — Buat Soal & Konversi PDF ↔ `.EWB`:**
   - Gunakan tab **PDF ↔ EWB** untuk mengonversi file soal PDF menjadi `.ewb` atau mengekspor file `.ewb` menjadi PDF.
   - Buka tab **Guru / Admin** untuk membuat paket soal, mengedit, mengimpor `.ewb`, mengunduh `.EWB` atau **PDF**, serta mengatur **Jam Custom**.
2. **Siswa — Mengerjakan Ujian:**
   - Buka tab **Siswa**, isi **Nama Lengkap**, pilih **Kelas (3–6 SD)**, dan isi **No. Absen**.
   - Klik **Mulai Ujian Sekarang (Layar Penuh)**. Keluar layar penuh atau pindah tab lebih dari **3 kali** akan mengirim jawaban otomatis.
3. **Guru / Pengawas — Koreksi & Pantau:**
   - Buka tab **Hasil Siswa** untuk melihat nilai otomatis, jumlah pelanggaran, memutar rekaman praktik, dan menetapkan nilai akhir.
