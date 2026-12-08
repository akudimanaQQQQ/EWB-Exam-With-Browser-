-- Skema Database MySQL / MariaDB untuk EWB (Exam With Browser) SD Kelas 3-6
CREATE DATABASE IF NOT EXISTS ewb_sekolah CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE ewb_sekolah;

-- Tabel Akun (Admin, Guru Bawaan, Guru, Pengawas)
CREATE TABLE IF NOT EXISTS guru (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(50) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    nama_lengkap VARCHAR(100) NOT NULL,
    role ENUM('admin', 'guru', 'pengawas') NOT NULL DEFAULT 'guru',
    pin_pengawas VARCHAR(20) DEFAULT '1234',
    is_default TINYINT(1) NOT NULL DEFAULT 0,
    dibuat_pada TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- Akun Bawaan (Password default semua akun demo: 'password' -> ganti segera setelah instalasi)
INSERT INTO guru (username, password_hash, nama_lengkap, role, pin_pengawas, is_default)
VALUES
    ('admin', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'Administrator Sekolah', 'admin', '1234', 1)
ON DUPLICATE KEY UPDATE username = username;

-- Tabel Jadwal Jam Sekolah (Tanpa Mata Pelajaran — Mapel diatur di masing-masing ujian)
CREATE TABLE IF NOT EXISTS jadwal_pelajaran (
    id INT AUTO_INCREMENT PRIMARY KEY,
    label_jam VARCHAR(50) NOT NULL,
    jam_mulai TIME NOT NULL,
    jam_selesai TIME NOT NULL,
    is_istirahat TINYINT(1) NOT NULL DEFAULT 0
);

INSERT INTO jadwal_pelajaran (label_jam, jam_mulai, jam_selesai, is_istirahat) VALUES
    ('Jam ke-1', '07:30:00', '08:30:00', 0),
    ('Istirahat', '08:30:00', '08:45:00', 1),
    ('Jam ke-2', '08:45:00', '09:45:00', 0),
    ('Jam ke-3', '10:00:00', '11:00:00', 0),
    ('Pulang', '11:00:00', '23:59:00', 1);

-- Tabel Paket Ujian (.EWB disimpan di disk server; Mapel & Jam diikat di sini)
CREATE TABLE IF NOT EXISTS paket_ujian (
    id INT AUTO_INCREMENT PRIMARY KEY,
    guru_id INT NOT NULL,
    judul VARCHAR(150) NOT NULL,
    mapel VARCHAR(80) NOT NULL,
    kelas ENUM('3', '4', '5', '6') NOT NULL,
    jadwal_id INT DEFAULT NULL,
    durasi_menit INT NOT NULL DEFAULT 60,
    file_path VARCHAR(255) NOT NULL,
    dibuat_pada TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (guru_id) REFERENCES guru(id) ON DELETE CASCADE
);

-- Tabel Hasil Ujian Siswa
CREATE TABLE IF NOT EXISTS hasil_ujian (
    id INT AUTO_INCREMENT PRIMARY KEY,
    paket_id INT NOT NULL,
    nama_siswa VARCHAR(100) NOT NULL,
    kelas ENUM('3', '4', '5', '6') NOT NULL,
    no_absen VARCHAR(20) DEFAULT '',
    nilai_otomatis DECIMAL(5,2) NOT NULL DEFAULT 0,
    nilai_akhir DECIMAL(5,2) NOT NULL DEFAULT 0,
    jawaban_json LONGTEXT NOT NULL,
    pelanggaran INT NOT NULL DEFAULT 0,
    izin_keluar VARCHAR(120) DEFAULT 'Selesai Normal',
    status_koreksi ENUM('selesai', 'perlu_koreksi') NOT NULL DEFAULT 'selesai',
    dikumpulkan_pada TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (paket_id) REFERENCES paket_ujian(id) ON DELETE CASCADE
);
