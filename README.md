# EWB (Exam With Browser) — Aplikasi Ujian Sekolah Dasar (Kelas 3–6)

Aplikasi ujian berbasis browser (CBT) yang ringan, aman (anti-XSS & anti-SQL Injection), serta dirancang khusus untuk Sekolah Dasar (SD) kelas 3–6. Mendukung soal Pilihan Ganda (1 jawaban atau >1 jawaban), Esai, serta Praktik Kamera & Mikrofon langsung dari browser.

## 1. Struktur File Proyek

Pastikan semua file tersusun langsung di folder root proyek (tanpa folder `guru/` atau `siswa/`):

```
ewb-sekolah/
├── index.php          # Seluruh fitur Beranda, Siswa, Guru, Pengawas, Admin & Jadwal
├── config/
│   └── db.php         # Koneksi PDO database & helper keamanan (anti-XSS & CSRF)
├── database.sql       # Skema tabel & akun Admin bawaan
├── storage/
│   ├── ewb/           # Penyimpanan otomatis file paket soal (.ewb) di disk server
│   └── media/         # Penyimpanan otomatis rekaman video/audio praktik siswa (.webm)
└── README.md          # Panduan instalasi & penggunaan

```

## 2. Persyaratan Server

* **PHP 8.0+** (disarankan XAMPP, Laragon, atau web hosting PHP)

* Ekstensi PHP aktif: `pdo_mysql`, `fileinfo`, `json`

* **MySQL 5.7+ / MariaDB 10.4+**

* **HTTPS / `localhost`** (wajib agar fitur Kamera & Mikrofon browser dapat berjalan)

## 3. Cara Pemasangan (Instalasi)

### Langkah 1 — Salin File ke Server

1. Letakkan seluruh isi proyek ke folder web server Anda:

   * **XAMPP:** `C:\xampp\htdocs\ewb\`

   * **Laragon:** `C:\laragon\www\ewb\`

   * **Linux / Hosting:** `/var/www/html/ewb/`

2. Pastikan folder `storage/ewb/` dan `storage/media/` memiliki izin tulis (*writable*). Di Linux/macOS jalankan:

   ```
   chmod -R 755 storage/
   
   ```

### Langkah 2 — Impor Database (`database.sql`)

1. Buka **phpMyAdmin** (atau terminal MySQL/MariaDB).

2. Buat database baru bernama `ewb_sekolah` (atau langsung impor file `database.sql` yang sudah menyertakan perintah `CREATE DATABASE`).

3. Impor file **`database.sql`** ke dalam database tersebut.

### Langkah 3 — Atur Koneksi Database (`config/db.php`)

Buka file `config/db.php` dan sesuaikan dengan kredensial database server Anda:

```
$DB_HOST = getenv('EWB_DB_HOST') ?: '127.0.0.1';
$DB_NAME = getenv('EWB_DB_NAME') ?: 'ewb_sekolah';
$DB_USER = getenv('EWB_DB_USER') ?: 'root';
$DB_PASS = getenv('EWB_DB_PASS') ?: '';

```

*(Jika memakai XAMPP/Laragon standar, username default adalah `root` dengan password kosong `''`.)*

### Langkah 4 — Jalankan Aplikasi & Login Pertama

1. Buka browser dan akses:

   ```
   http://localhost/ewb/index.php
   
   ```

2. Masuk ke tab **Guru / Admin** menggunakan akun **Admin** bawaan dari `database.sql`:

   * **Username:** `admin`

   * **Password:** `password` *(atau sesuai password yang Anda atur di `database.sql`)*

   * **PIN Pengawas Default:** `1234`

3. **Segera buat akun Guru dan Pengawas** melalui tab **Kelola Akun**, dan ganti/tambahkan akun Admin baru bila diperlukan.

## 4. Alur Penggunaan Singkat

1. **Admin / Guru — Atur Jam & Buat Soal:**

   * Buka tab **Jam Custom** untuk mengatur sesi jam ujian dan jam istirahat/pulang (tanpa mata pelajaran).

   * Buka tab **Buat Soal (.EWB)** untuk membuat ujian (pilih Kelas 3–6, Mata Pelajaran, Jam Ujian, Durasi, dan tipe soal), lalu klik **Simpan ke Disk Server & SQL**. Anda juga bisa mengedit, mengunduh, mengimpor file `.ewb`, atau menghapus paket ujian yang salah.

2. **Siswa — Mengerjakan Ujian:**

   * Buka tab **Siswa**, isi **Nama Lengkap**, pilih **Kelas (3–6 SD)**, dan isi **No. Absen**.

   * Pilih ujian yang sesuai kelas (setiap siswa hanya dapat mengerjakan **1 kali** per paket ujian), baca layar persiapan mental & doa, lalu klik **Mulai Ujian Sekarang (Layar Penuh)**.

   * Untuk soal praktik, siswa dapat merekam kamera & mikrofon langsung dari browser (**Mulai Rekam dari Web**).

   * Ujian terkunci dalam mode layar penuh: jika siswa keluar layar penuh atau pindah tab lebih dari **3 kali**, jawaban otomatis terkirim. Untuk keluar saat jam istirahat atau pulang, pengawas cukup memasukkan **PIN Pengawas**.

3. **Guru / Pengawas — Koreksi & Pantau:**

   * Buka tab **Hasil Siswa** untuk melihat nilai otomatis, jumlah pelanggaran keluar layar, memutar rekaman kamera/mikrofon siswa, menetapkan nilai akhir esai/praktik, atau menekan **Hapus / Izinkan Ulang** jika ada siswa yang perlu mengulang karena kendala teknis.