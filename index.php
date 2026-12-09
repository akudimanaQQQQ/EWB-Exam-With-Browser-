<?php
require_once __DIR__ . '/config/db.php';
$ewbTzCookie = $_COOKIE['ewb_tz'] ?? '';
$ewbActiveTz = ($ewbTzCookie && in_array($ewbTzCookie, timezone_identifiers_list(), true)) ? $ewbTzCookie : 'Asia/Jakarta';
date_default_timezone_set($ewbActiveTz);

const EWB_SECRET_KEY = 'EWB_SD_2026_SECURE';

$tab    = $_GET['tab'] ?? 'beranda';
$sukses = '';
$error  = '';

$userId    = $_SESSION['guru_id'] ?? null;
$userNama  = $_SESSION['guru_nama'] ?? '';
$userRole  = $_SESSION['guru_role'] ?? '';
$isDefault = !empty($_SESSION['is_default']);
$bolehKelolaAkun = $userId && ($userRole === 'admin' || $isDefault);

// ==================== PROSES AKSI POST ====================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    // 1. Login Admin / Guru / Pengawas
    if ($action === 'login') {
        $username = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';
        $stmt = $pdo->prepare('SELECT id, username, password_hash, nama_lengkap, role, is_default FROM guru WHERE username = ? LIMIT 1');
        $stmt->execute([$username]);
        $akun = $stmt->fetch();
        if ($akun && password_verify($password, $akun['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['guru_id']    = $akun['id'];
            $_SESSION['guru_nama']  = $akun['nama_lengkap'];
            $_SESSION['guru_role']  = $akun['role'];
            $_SESSION['is_default'] = (int)$akun['is_default'];
            header('Location: ?tab=' . ($akun['role'] === 'pengawas' ? 'hasil' : 'guru'));
            exit;
        } else {
            $error = 'Username atau password salah.';
            $tab = 'guru';
        }
    }

    // 2. Logout
    elseif ($action === 'logout') {
        session_destroy();
        header('Location: ?tab=guru');
        exit;
    }

    // 3a. Hapus Paket Ujian (Disk + SQL)
    elseif ($action === 'hapus_paket' && $userId && $userRole !== 'pengawas') {
        $hpId = (int)($_POST['id'] ?? 0);
        $st = $pdo->prepare('SELECT file_path FROM paket_ujian WHERE id = ? LIMIT 1');
        $st->execute([$hpId]);
        $r = $st->fetch();
        if ($r) {
            $full = realpath(__DIR__ . '/' . $r['file_path']);
            $base = realpath(__DIR__ . '/storage/ewb');
            if ($full && $base && str_starts_with($full, $base) && is_file($full)) {
                @unlink($full);
            }
            $pdo->prepare('DELETE FROM paket_ujian WHERE id = ?')->execute([$hpId]);
            $sukses = 'Paket ujian dan file .ewb berhasil dihapus dari server.';
        }
        $tab = 'guru';
    }

    // 3. Simpan / Update Paket Soal .EWB ke Disk Server & SQL
    elseif ($action === 'simpan_ewb' && $userId && $userRole !== 'pengawas') {
        $judul  = trim($_POST['judul_ujian'] ?? 'Ujian Sekolah');
        $mapel  = trim($_POST['mapel'] ?? 'Umum');
        $kelas  = in_array($_POST['kelas'] ?? '5', ['3', '4', '5', '6'], true) ? $_POST['kelas'] : '5';
        $jadwalId = (int)($_POST['jadwal_id'] ?? 0) ?: null;
        $durasi = max(5, min(300, (int)($_POST['durasi'] ?? 60)));

        $pertanyaanList = $_POST['pertanyaan'] ?? [];
        $tipeList       = $_POST['tipe'] ?? [];
        $opsiAList      = $_POST['opsi_a'] ?? [];
        $opsiBList      = $_POST['opsi_b'] ?? [];
        $opsiCList      = $_POST['opsi_c'] ?? [];
        $opsiDList      = $_POST['opsi_d'] ?? [];
        $kunciTunggal   = $_POST['kunci_tunggal'] ?? [];
        $kunciGanda     = $_POST['kunci_ganda'] ?? [];
        $mediaModeList  = $_POST['media_mode'] ?? [];

        $daftarSoal = [];
        for ($i = 0; $i < count($pertanyaanList); $i++) {
            $teks = trim($pertanyaanList[$i]);
            if ($teks === '') continue;
            $tipe = $tipeList[$i] ?? 'pg_tunggal';

            $gambarBase64 = $_POST['gambar_lama'][$i] ?? null;
            if ($gambarBase64 === '') $gambarBase64 = null;
            if (isset($_FILES['gambar']['tmp_name'][$i]) && $_FILES['gambar']['error'][$i] === UPLOAD_ERR_OK) {
                $tmp  = $_FILES['gambar']['tmp_name'][$i];
                $mime = mime_content_type($tmp);
                if (in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
                    $gambarBase64 = 'data:' . $mime . ';base64,' . base64_encode(file_get_contents($tmp));
                }
            }

            $item = ['nomor' => count($daftarSoal) + 1, 'tipe' => $tipe, 'pertanyaan' => $teks, 'gambar' => $gambarBase64];
            if ($tipe === 'pg_tunggal') {
                $item['opsi']  = ['A' => trim($opsiAList[$i] ?? ''), 'B' => trim($opsiBList[$i] ?? ''), 'C' => trim($opsiCList[$i] ?? ''), 'D' => trim($opsiDList[$i] ?? '')];
                $item['kunci'] = $kunciTunggal[$i] ?? 'A';
            } elseif ($tipe === 'pg_kompleks') {
                $item['opsi']        = ['A' => trim($opsiAList[$i] ?? ''), 'B' => trim($opsiBList[$i] ?? ''), 'C' => trim($opsiCList[$i] ?? ''), 'D' => trim($opsiDList[$i] ?? '')];
                $item['kunci_ganda'] = array_values(array_intersect($kunciGanda[$i] ?? ['A'], ['A', 'B', 'C', 'D']));
            } elseif ($tipe === 'praktik_media') {
                $item['media_mode'] = in_array($mediaModeList[$i] ?? 'video_audio', ['video_audio', 'audio_only'], true) ? $mediaModeList[$i] : 'video_audio';
            }
            $daftarSoal[] = $item;
        }

        if (count($daftarSoal) === 0) {
            $error = 'Tambahkan minimal 1 pertanyaan.';
        } else {
            $paket = [
                'app' => 'EWB-Exam-With-Browser', 'versi' => '2.0', 'dibuat_pada' => date('Y-m-d H:i:s'),
                'info_ujian' => ['judul' => $judul, 'mapel' => $mapel, 'kelas' => $kelas, 'durasi' => $durasi],
                'soal' => $daftarSoal,
            ];
            $encoded = base64_encode(EWB_SECRET_KEY . '::' . base64_encode(json_encode($paket, JSON_UNESCAPED_UNICODE)));
            $dir = __DIR__ . '/storage/ewb';
            if (!is_dir($dir)) mkdir($dir, 0755, true);
            $namaFile = preg_replace('/[^a-zA-Z0-9_-]/', '_', strtolower($judul)) . '_kls' . $kelas . '_' . time() . '.ewb';
            $relPath  = 'storage/ewb/' . $namaFile;
            if (file_put_contents($dir . '/' . $namaFile, $encoded) !== false) {
                $editId = (int)($_POST['edit_paket_id'] ?? 0);
                if ($editId > 0) {
                    $oldSt = $pdo->prepare('SELECT file_path FROM paket_ujian WHERE id = ? LIMIT 1');
                    $oldSt->execute([$editId]);
                    $oldRow = $oldSt->fetch();
                    if ($oldRow) {
                        $oldFull = realpath(__DIR__ . '/' . $oldRow['file_path']);
                        $baseDir = realpath(__DIR__ . '/storage/ewb');
                        if ($oldFull && $baseDir && str_starts_with($oldFull, $baseDir) && is_file($oldFull)) {
                            @unlink($oldFull);
                        }
                    }
                    $stmt = $pdo->prepare('UPDATE paket_ujian SET judul = ?, mapel = ?, kelas = ?, jadwal_id = ?, durasi_menit = ?, file_path = ? WHERE id = ?');
                    $stmt->execute([$judul, $mapel, $kelas, $jadwalId, $durasi, $relPath, $editId]);
                } else {
                    $stmt = $pdo->prepare('INSERT INTO paket_ujian (guru_id, judul, mapel, kelas, jadwal_id, durasi_menit, file_path) VALUES (?, ?, ?, ?, ?, ?, ?)');
                    $stmt->execute([$userId, $judul, $mapel, $kelas, $jadwalId, $durasi, $relPath]);
                }
                if (($_POST['mode_simpan'] ?? 'disk') === 'download') {
                    header('Content-Description: File Transfer');
                    header('Content-Type: application/octet-stream');
                    header('Content-Disposition: attachment; filename="' . basename($namaFile) . '"');
                    echo $encoded;
                    exit;
                }
                $sukses = "Paket soal disimpan ke disk ({$relPath}) dan database SQL.";
            } else {
                $error = 'Gagal menulis file .ewb ke disk server.';
            }
        }
        $tab = 'guru';
    }

    // 4. Kelola Akun (Admin & Guru Bawaan)
    elseif ($action === 'tambah_akun' && $bolehKelolaAkun) {
        $nama = trim($_POST['nama_lengkap'] ?? '');
        $user = trim($_POST['username'] ?? '');
        $pass = $_POST['password'] ?? '';
        $role = in_array($_POST['role'] ?? 'guru', ['admin', 'guru', 'pengawas'], true) ? $_POST['role'] : 'guru';
        $pin  = trim($_POST['pin_pengawas'] ?? '1234');
        if ($nama && $user && $pass) {
            try {
                $stmt = $pdo->prepare('INSERT INTO guru (username, password_hash, nama_lengkap, role, pin_pengawas, is_default) VALUES (?, ?, ?, ?, ?, 0)');
                $stmt->execute([$user, password_hash($pass, PASSWORD_DEFAULT), $nama, $role, $pin]);
                $sukses = "Akun {$role} ({$user}) berhasil ditambahkan.";
            } catch (PDOException $ex) {
                $error = 'Username sudah dipakai.';
            }
        }
        $tab = 'akun';
    } elseif ($action === 'hapus_akun' && $bolehKelolaAkun) {
        $hid = (int)($_POST['id'] ?? 0);
        if ($hid !== (int)$userId) {
            $pdo->prepare('DELETE FROM guru WHERE id = ? AND is_default = 0')->execute([$hid]);
            $sukses = 'Akun berhasil dihapus.';
        }
        $tab = 'akun';
    }

    // 5. Kelola Jadwal Jam Custom (Tanpa Mapel)
    elseif ($action === 'tambah_jadwal' && $userId && $userRole !== 'pengawas') {
        $lbl = trim($_POST['label_jam'] ?? '');
        $mul = $_POST['jam_mulai'] ?? '07:30';
        $sel = $_POST['jam_selesai'] ?? '08:30';
        $brk = (int)($_POST['is_istirahat'] ?? 0);
        if ($lbl) {
            $pdo->prepare('INSERT INTO jadwal_pelajaran (label_jam, jam_mulai, jam_selesai, is_istirahat) VALUES (?, ?, ?, ?)')->execute([$lbl, $mul, $sel, $brk]);
            $sukses = "Jadwal {$lbl} ({$mul}–{$sel}) ditambahkan.";
        }
        $tab = 'jadwal';
    } elseif ($action === 'hapus_jadwal' && $userId && $userRole !== 'pengawas') {
        $pdo->prepare('DELETE FROM jadwal_pelajaran WHERE id = ?')->execute([(int)($_POST['id'] ?? 0)]);
        $sukses = 'Slot jadwal dihapus.';
        $tab = 'jadwal';
    }

    // 6. Update Nilai Akhir oleh Guru
    elseif ($action === 'update_nilai' && $userId) {
        $hid   = (int)($_POST['hasil_id'] ?? 0);
        $nilai = max(0, min(100, (float)($_POST['nilai_akhir'] ?? 0)));
        $pdo->prepare('UPDATE hasil_ujian SET nilai_akhir = ?, status_koreksi = "selesai" WHERE id = ?')->execute([$nilai, $hid]);
        $sukses = 'Nilai siswa diperbarui.';
        $tab = 'hasil';
    }
    elseif ($action === 'hapus_hasil' && $userId && $userRole !== 'pengawas') {
        $hid = (int)($_POST['hasil_id'] ?? 0);
        $pdo->prepare('DELETE FROM hasil_ujian WHERE id = ?')->execute([$hid]);
        $sukses = 'Data hasil ujian dihapus (siswa kini diizinkan mengulang jika diperlukan).';
        $tab = 'hasil';
    }

    // 7. Siswa Submit Ujian ke SQL & Disk
    elseif ($action === 'submit_ujian') {
        $paketId     = (int)($_POST['paket_id'] ?? 0);
        $namaSiswa   = trim($_POST['nama_siswa'] ?? 'Siswa SD');
        $kelas       = in_array($_POST['kelas'] ?? '5', ['3', '4', '5', '6'], true) ? $_POST['kelas'] : '5';
        $noAbsen     = trim($_POST['no_absen'] ?? '-');
        $pelanggaran = max(0, (int)($_POST['pelanggaran'] ?? 0));
        $izinKeluar  = trim($_POST['izin_keluar'] ?? 'Selesai Normal');
        $jawabanRaw  = $_POST['jawaban_json'] ?? '{}';

        $stmt = $pdo->prepare('SELECT * FROM paket_ujian WHERE id = ? LIMIT 1');
        $stmt->execute([$paketId]);
        $paketRow = $stmt->fetch();

        $cekDuplikat = $pdo->prepare('SELECT id FROM hasil_ujian WHERE paket_id = ? AND LOWER(nama_siswa) = LOWER(?) AND kelas = ? AND no_absen = ? LIMIT 1');
        $cekDuplikat->execute([$paketId, $namaSiswa, $kelas, $noAbsen]);

        if ($paketRow && $kelas !== $paketRow['kelas']) {
            $error = "Kelas siswa (Kelas {$kelas}) tidak sesuai dengan kelas paket ujian ini (Kelas {$paketRow['kelas']}).";
        } elseif ($cekDuplikat->fetch()) {
            $error = "Kamu sudah pernah mengerjakan ujian ini! Siswa hanya boleh mengerjakan 1 kali.";
        } elseif ($paketRow) {
            $full = realpath(__DIR__ . '/' . $paketRow['file_path']);
            $base = realpath(__DIR__ . '/storage/ewb');
            if ($full && $base && str_starts_with($full, $base) && is_file($full)) {
                $outer = base64_decode(file_get_contents($full));
                $parts = explode('::', $outer, 2);
                $data  = json_decode(base64_decode($parts[1] ?? ''), true);
                $jwb   = json_decode($jawabanRaw, true) ?: [];

                $autoTotal = 0; $autoBenar = 0; $perluKoreksi = false;
                $mediaDir  = __DIR__ . '/storage/media';
                if (!is_dir($mediaDir)) mkdir($mediaDir, 0755, true);

                foreach ($data['soal'] as $s) {
                    $no   = (string)$s['nomor'];
                    $tipe = $s['tipe'] ?? 'pg_tunggal';
                    if ($tipe === 'pg_tunggal') {
                        $autoTotal++;
                        if (($jwb[$no] ?? '') === ($s['kunci'] ?? '')) $autoBenar++;
                    } elseif ($tipe === 'pg_kompleks') {
                        $autoTotal++;
                        $a = is_array($jwb[$no] ?? null) ? $jwb[$no] : [];
                        $k = $s['kunci_ganda'] ?? [];
                        sort($a); sort($k);
                        if ($a === $k) $autoBenar++;
                    } elseif ($tipe === 'esai') {
                        $perluKoreksi = true;
                    } elseif ($tipe === 'praktik_media') {
                        $perluKoreksi = true;
                        if (isset($_FILES['media_' . $no]) && $_FILES['media_' . $no]['error'] === UPLOAD_ERR_OK) {
                            $mName = 'rek_' . $paketId . '_' . $no . '_' . time() . '.webm';
                            move_uploaded_file($_FILES['media_' . $no]['tmp_name'], $mediaDir . '/' . $mName);
                            $jwb[$no] = ['media_file' => 'storage/media/' . $mName];
                        }
                    }
                }

                $nilaiAuto = $autoTotal > 0 ? round(($autoBenar / $autoTotal) * 100, 2) : 0;
                $status    = $perluKoreksi ? 'perlu_koreksi' : 'selesai';
                $ins = $pdo->prepare('INSERT INTO hasil_ujian (paket_id, nama_siswa, kelas, no_absen, nilai_otomatis, nilai_akhir, jawaban_json, pelanggaran, izin_keluar, status_koreksi) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
                $ins->execute([$paketId, $namaSiswa, $kelas, $noAbsen, $nilaiAuto, $nilaiAuto, json_encode($jwb, JSON_UNESCAPED_UNICODE), $pelanggaran, $izinKeluar, $status]);
                $sukses = "Ujian dikumpulkan! Nilai otomatis: {$nilaiAuto} (Pelanggaran: {$pelanggaran}x, Status: {$izinKeluar}).";
            }
        }
        $tab = 'siswa';
    }
}

// ==================== AMBIL DATA UNTUK TAMPILAN ====================
$jadwalList = $pdo->query('SELECT * FROM jadwal_pelajaran ORDER BY jam_mulai ASC')->fetchAll();
$paketList  = $pdo->query('SELECT p.*, j.label_jam FROM paket_ujian p LEFT JOIN jadwal_pelajaran j ON j.id = p.jadwal_id ORDER BY p.id DESC')->fetchAll();
$pinList    = $pdo->query("SELECT pin_pengawas FROM guru WHERE pin_pengawas IS NOT NULL AND pin_pengawas != ''")->fetchAll(PDO::FETCH_COLUMN);
$validPins  = array_values(array_unique($pinList ?: ['1234']));

// Download paket .ewb dari disk
if (!empty($_GET['download_paket']) && $userId) {
    $dpId = (int)$_GET['download_paket'];
    $st = $pdo->prepare('SELECT file_path FROM paket_ujian WHERE id = ? LIMIT 1');
    $st->execute([$dpId]);
    $r = $st->fetch();
    if ($r) {
        $full = realpath(__DIR__ . '/' . $r['file_path']);
        $base = realpath(__DIR__ . '/storage/ewb');
        if ($full && $base && str_starts_with($full, $base) && is_file($full)) {
            header('Content-Description: File Transfer');
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="' . basename($full) . '"');
            readfile($full);
            exit;
        }
    }
}

// Ambil paket untuk diedit di form guru
$editPaket = null;
$editPaketData = null;
if (!empty($_GET['edit_paket']) && $userId && $userRole !== 'pengawas') {
    $epId = (int)$_GET['edit_paket'];
    $st = $pdo->prepare('SELECT * FROM paket_ujian WHERE id = ? LIMIT 1');
    $st->execute([$epId]);
    $editPaket = $st->fetch();
    if ($editPaket) {
        $full = realpath(__DIR__ . '/' . $editPaket['file_path']);
        $base = realpath(__DIR__ . '/storage/ewb');
        if ($full && $base && str_starts_with($full, $base) && is_file($full)) {
            $outer = base64_decode(file_get_contents($full));
            $parts = explode('::', $outer, 2);
            $editPaketData = json_decode(base64_decode($parts[1] ?? ''), true);
        }
    }
    $tab = 'guru';
}

$paketAktif = null;
if (!empty($_GET['kerjakan'])) {
    $pid = (int)$_GET['kerjakan'];
    $st  = $pdo->prepare('SELECT * FROM paket_ujian WHERE id = ? LIMIT 1');
    $st->execute([$pid]);
    $row = $st->fetch();
    if ($row) {
        $cekNama  = trim($_GET['nama_siswa'] ?? '');
        $cekAbsen = trim($_GET['no_absen'] ?? '');
        $cekKelas = $row['kelas'];
        $sudahSt  = $pdo->prepare('SELECT id FROM hasil_ujian WHERE paket_id = ? AND LOWER(nama_siswa) = LOWER(?) AND kelas = ? AND no_absen = ? LIMIT 1');
        $sudahSt->execute([$pid, $cekNama, $cekKelas, $cekAbsen]);
        if ($cekNama !== '' && $sudahSt->fetch()) {
            $error = 'Kamu sudah pernah mengerjakan ujian ini dan tidak dapat mengulanginya.';
            $tab = 'siswa';
        } else {
        $full = realpath(__DIR__ . '/' . $row['file_path']);
        $base = realpath(__DIR__ . '/storage/ewb');
        if ($full && $base && str_starts_with($full, $base) && is_file($full)) {
            $outer = base64_decode(file_get_contents($full));
            $parts = explode('::', $outer, 2);
            $paketAktif = json_decode(base64_decode($parts[1] ?? ''), true);
            $paketAktif['db_id'] = $row['id'];
            $tab = 'siswa';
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
    <link rel="icon" type="image/svg+xml" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 64 64'%3E%3Cdefs%3E%3ClinearGradient id='g' x1='0' y1='0' x2='1' y2='1'%3E%3Cstop offset='0%25' stop-color='%232563eb'/%3E%3Cstop offset='100%25' stop-color='%234f46e5'/%3E%3C/linearGradient%3E%3C/defs%3E%3Crect width='64' height='64' rx='16' fill='url(%23g)'/%3E%3Cpath d='M32 14L10 25l22 11 22-11-22-11zm-13 17v11c0 4 6 8 13 8s13-4 13-8V31l-13 6.5L19 31z' fill='%23fff'/%3E%3C/svg%3E">
    <title>EWB — Exam With Browser (SD Kelas 3–6)</title>
    <script src="https://cdn.tailwindcss.com/3.4.17"></script>
    <script>
        tailwind.config = { darkMode: 'media' };
    </script>
    <style>
        @media (prefers-color-scheme: dark) {
            body { background-color: #0f172a !important; color: #f1f5f9 !important; }
            .bg-white, .bg-white\/95, .bg-white\/80 { background-color: #1e293b !important; }
            .bg-slate-50 { background-color: #0f172a !important; }
            .bg-slate-100 { background-color: #334155 !important; }
            .bg-slate-200 { background-color: #475569 !important; }
            .border, .border-slate-200, .border-b, .border-t, .border-blue-200 { border-color: #334155 !important; }
            .text-slate-900, .text-slate-800, .text-slate-700 { color: #f1f5f9 !important; }
            .text-slate-600 { color: #cbd5e1 !important; }
            .text-slate-500, .text-slate-400 { color: #94a3b8 !important; }
            .text-blue-700 { color: #60a5fa !important; }
            .text-sky-700 { color: #38bdf8 !important; }
            .text-indigo-800 { color: #a5b4fc !important; }
            .text-rose-700 { color: #fda4af !important; }
            .text-amber-900 { color: #fcd34d !important; }
            .bg-blue-50 { background-color: #1e3a8a !important; color: #dbeafe !important; }
            .bg-indigo-50 { background-color: #312e81 !important; color: #e0e7ff !important; }
            .bg-emerald-50 { background-color: #064e3b !important; color: #d1fae5 !important; }
            .bg-rose-50 { background-color: #4c0519 !important; color: #ffe4e6 !important; }
            .bg-amber-100 { background-color: #78350f !important; }
            .bg-blue-100 { background-color: #1e3a8a !important; }
            .bg-indigo-100 { background-color: #312e81 !important; }
            .bg-rose-100 { background-color: #881337 !important; }
            input:not([type="checkbox"]):not([type="radio"]), select, textarea {
                background-color: #0f172a !important;
                color: #f1f5f9 !important;
                border-color: #475569 !important;
            }
            input::placeholder, textarea::placeholder { color: #94a3b8 !important; }
        }
    </style>
</head>
<body class="bg-slate-50 dark:bg-slate-900 text-slate-900 dark:text-slate-100 min-h-screen flex flex-col transition-colors">

    <!-- Header -->
    <header class="sticky top-0 z-40 bg-white/95 dark:bg-slate-900/95 backdrop-blur border-b border-slate-200 dark:border-slate-800">
        <div class="max-w-6xl mx-auto px-4 h-16 flex items-center justify-between gap-3">
            <a href="?tab=beranda" class="flex items-center gap-2.5">
                <div class="w-10 h-10 rounded-xl bg-gradient-to-br from-blue-600 to-indigo-600 flex items-center justify-center shadow">
                    <svg viewBox="0 0 64 64" class="w-6 h-6" fill="none"><path d="M32 12L8 24l24 12 24-12-24-12z" fill="#fff"/><path d="M18 31v12c0 4.5 6.3 9 14 9s14-4.5 14-9V31l-14 7-14-7z" fill="#dbeafe"/></svg>
                </div>
                <div>
                    <span class="font-extrabold text-base block leading-none">EWB</span>
                    <span class="text-[11px] text-slate-500">Exam With Browser • SD Kelas 3–6</span>
                </div>
            </a>
            <nav class="flex items-center gap-1.5 bg-slate-100 dark:bg-slate-800 p-1 rounded-xl text-xs sm:text-sm font-semibold">
                <a href="?tab=beranda" class="px-3 py-2 rounded-lg <?= $tab === 'beranda' ? 'bg-blue-600 text-white' : 'text-slate-600 dark:text-slate-300' ?>">Beranda</a>
                <a href="?tab=siswa" class="px-3 py-2 rounded-lg <?= $tab === 'siswa' ? 'bg-blue-600 text-white' : 'text-slate-600 dark:text-slate-300' ?>">Siswa</a>
                <a href="?tab=konverter" class="px-3 py-2 rounded-lg <?= $tab === 'konverter' ? 'bg-blue-600 text-white' : 'text-slate-600 dark:text-slate-300' ?>">PDF ↔ EWB</a>
                <a href="?tab=guru" class="px-3 py-2 rounded-lg <?= in_array($tab, ['guru', 'hasil', 'akun', 'jadwal'], true) ? 'bg-blue-600 text-white' : 'text-slate-600 dark:text-slate-300' ?>">Guru / Admin</a>
            </nav>
        </div>
    </header>

    <main class="flex-1 max-w-6xl w-full mx-auto px-4 py-6 space-y-6">
        <?php if ($sukses): ?><div class="p-4 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-800 text-sm font-semibold"><?= e($sukses) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="p-4 rounded-xl bg-rose-50 border border-rose-200 text-rose-800 text-sm font-semibold"><?= e($error) ?></div><?php endif; ?>

        <!-- ==================== BERANDA ==================== -->
        <?php if ($tab === 'beranda'): ?>
            <div class="rounded-3xl bg-gradient-to-br from-blue-600 to-indigo-600 text-white p-8 space-y-4">
                <h1 class="text-3xl font-extrabold">Ujian Browser Aman &amp; Terjadwal untuk Kelas 3–6 SD</h1>
                <p class="text-blue-100 text-sm max-w-2xl">Semua fitur terintegrasi dalam satu sistem: mode layar penuh terkunci (auto-submit jika pelanggaran &gt; 3x), jadwal jam custom, soal esai &amp; kamera/mic, serta penyimpanan `.ewb` di disk dan database SQL.</p>
                <div class="flex flex-wrap gap-3">
                    <a href="?tab=siswa" class="px-5 py-2.5 rounded-xl bg-white text-blue-700 font-bold text-sm">Masuk Ruang Siswa</a>
                    <a href="?tab=guru" class="px-5 py-2.5 rounded-xl bg-blue-800/60 border border-white/20 font-semibold text-sm">Login Guru / Pengawas</a>
                </div>
            </div>

            <div class="bg-white rounded-2xl p-6 border border-slate-200 space-y-4">
                <div class="flex justify-between items-center">
                    <h2 class="text-lg font-bold">Jadwal Jam Ujian Sekolah</h2>
                    <span id="ewb-jam-lokal" class="px-3 py-1 rounded-xl bg-blue-50 text-blue-700 text-xs font-bold">Jam: <?= date('H:i') ?> (<?= e($ewbActiveTz) ?>)</span>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3">
                    <?php $nowTime = date('H:i:s'); foreach ($jadwalList as $j): $aktif = ($nowTime >= $j['jam_mulai'] && $nowTime < $j['jam_selesai']); ?>
                        <div class="ewb-jadwal-card p-3.5 rounded-xl border text-xs <?= $aktif ? 'border-blue-600 bg-blue-50' : 'border-slate-200 bg-slate-50' ?>" data-mulai="<?= e($j['jam_mulai']) ?>" data-selesai="<?= e($j['jam_selesai']) ?>">
                            <div class="font-bold <?= $aktif ? 'text-blue-700' : 'text-slate-600' ?>"><?= e($j['label_jam']) ?> <?= $aktif ? '• AKTIF' : '' ?></div>
                            <div class="font-extrabold text-sm text-slate-900 mt-0.5"><?= e(substr($j['jam_mulai'], 0, 5)) ?> – <?= e(substr($j['jam_selesai'], 0, 5)) ?></div>
                            <div class="text-slate-500"><?= $j['is_istirahat'] ? 'Istirahat / Pulang' : 'Sesi Ujian' ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

        <!-- ==================== SISWA ==================== -->
        <?php elseif ($tab === 'siswa'): ?>
            <?php if (!$paketAktif):
                $filterKelas = in_array($_GET['kelas_siswa'] ?? '', ['3', '4', '5', '6'], true) ? $_GET['kelas_siswa'] : '5';
                $namaIdentitas = trim($_GET['nama_siswa'] ?? '');
                $absenIdentitas = trim($_GET['no_absen'] ?? '');
                $identitasLengkap = ($namaIdentitas !== '' && $absenIdentitas !== '');
                $paketSesuaiKelas = array_values(array_filter($paketList, fn($p) => $p['kelas'] === $filterKelas));
            ?>
                <div class="bg-white rounded-2xl p-6 border border-slate-200 space-y-5">
                    <div>
                        <h2 class="text-xl font-bold">Identitas Siswa &amp; Pilih Ujian</h2>
                        <p class="text-xs text-slate-500">Isi nama lengkap, kelas, dan nomor absen terlebih dahulu sebelum memulai ujian.</p>
                    </div>

                    <form method="GET" class="grid grid-cols-1 sm:grid-cols-4 gap-3 p-4 rounded-xl bg-slate-50 border">
                        <input type="hidden" name="tab" value="siswa">
                        <input type="text" name="nama_siswa" required value="<?= e($namaIdentitas) ?>" placeholder="Nama Lengkap Siswa" class="px-3 py-2 border rounded-xl text-sm bg-white">
                        <select name="kelas_siswa" class="px-3 py-2 border rounded-xl text-sm font-bold bg-white">
                            <?php foreach (['3','4','5','6'] as $k): ?>
                                <option value="<?= $k ?>" <?= $filterKelas === $k ? 'selected' : '' ?>>Kelas <?= $k ?> SD</option>
                            <?php endforeach; ?>
                        </select>
                        <input type="text" name="no_absen" required value="<?= e($absenIdentitas) ?>" placeholder="No. Absen" class="px-3 py-2 border rounded-xl text-sm bg-white">
                        <button type="submit" class="px-4 py-2 rounded-xl bg-blue-600 text-white text-sm font-bold">Tampilkan Ujian</button>
                    </form>

                    <?php if (!$identitasLengkap): ?>
                        <div class="p-4 rounded-xl bg-amber-50 border border-amber-200 text-amber-800 text-sm font-semibold">
                            Isi <strong>Nama Lengkap</strong> dan <strong>No. Absen</strong> di atas lalu klik <strong>Tampilkan Ujian</strong> untuk memulai.
                        </div>
                    <?php elseif (empty($paketSesuaiKelas)): ?>
                        <p class="text-sm text-slate-500">Belum ada paket ujian untuk <strong>Kelas <?= e($filterKelas) ?> SD</strong>.</p>
                    <?php else:
                        $sudahMap = [];
                        $stDone = $pdo->prepare('SELECT paket_id, nilai_akhir FROM hasil_ujian WHERE LOWER(nama_siswa) = LOWER(?) AND kelas = ? AND no_absen = ?');
                        $stDone->execute([$namaIdentitas, $filterKelas, $absenIdentitas]);
                        foreach ($stDone->fetchAll() as $d) {
                            $sudahMap[(int)$d['paket_id']] = $d['nilai_akhir'];
                        }
                    ?>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <?php foreach ($paketSesuaiKelas as $p): $sudah = array_key_exists((int)$p['id'], $sudahMap); ?>
                                <?php if ($sudah): ?>
                                    <div class="p-4 rounded-xl border border-slate-200 bg-slate-100 flex justify-between items-center opacity-75">
                                        <div>
                                            <span class="text-xs font-bold text-slate-500"><?= e($p['label_jam'] ?: 'Terjadwal') ?> • Kelas <?= e($p['kelas']) ?> • <?= e($p['mapel']) ?></span>
                                            <div class="font-bold text-slate-700"><?= e($p['judul']) ?></div>
                                        </div>
                                        <span class="px-3 py-1 rounded-lg bg-slate-300 text-slate-700 text-xs font-bold">Sudah Dikerjakan (Nilai: <?= e((string)$sudahMap[(int)$p['id']]) ?>)</span>
                                    </div>
                                <?php else: ?>
                                    <a href="?tab=siswa&kerjakan=<?= (int)$p['id'] ?>&kelas_siswa=<?= e($filterKelas) ?>&nama_siswa=<?= urlencode($namaIdentitas) ?>&no_absen=<?= urlencode($absenIdentitas) ?>" class="p-4 rounded-xl border border-slate-200 hover:border-blue-500 bg-slate-50 flex justify-between items-center">
                                        <div>
                                            <span class="text-xs font-bold text-blue-600"><?= e($p['label_jam'] ?: 'Terjadwal') ?> • Kelas <?= e($p['kelas']) ?> • <?= e($p['mapel']) ?> • <?= (int)$p['durasi_menit'] ?> Menit</span>
                                            <div class="font-bold text-slate-900"><?= e($p['judul']) ?></div>
                                        </div>
                                        <span class="px-3 py-1 rounded-lg bg-emerald-600 text-white text-xs font-bold">Mulai Ujian</span>
                                    </a>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <!-- Lock Overlay -->
                <div id="lock-overlay" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-950/95 p-4">
                    <div class="bg-white max-w-md w-full rounded-2xl p-6 text-center space-y-4 border-2 border-rose-500">
                        <h3 class="text-xl font-extrabold text-rose-600">Layar Ujian Terkunci!</h3>
                        <p class="text-sm text-slate-600">Pelanggaran keluar layar: <strong id="pelanggaran-txt">0</strong> / 3 kali. Jika lebih dari 3 kali, jawaban otomatis terkirim.</p>
                        <button type="button" onclick="kembaliFullscreen()" class="w-full py-2.5 rounded-xl bg-blue-600 text-white font-bold text-sm">Kembali ke Layar Penuh</button>
                        <div class="border-t pt-3 space-y-2 text-left">
                            <p class="text-xs font-bold">Izin Keluar Pengawas (Istirahat / Pulang):</p>
                            <select id="izin-alasan" class="w-full px-3 py-2 border rounded-lg text-sm">
                                <option value="Istirahat">Waktu Istirahat</option>
                                <option value="Pulang">Waktu Pulang Sekolah</option>
                                <option value="Izin Khusus Pengawas">Izin Khusus Pengawas</option>
                            </select>
                            <input id="izin-pin" type="password" placeholder="PIN Pengawas" class="w-full px-3 py-2 border rounded-lg text-sm">
                            <button type="button" onclick="bukaIzinPengawas()" class="w-full py-2 rounded-xl bg-amber-400 font-bold text-sm">Izinkan Keluar &amp; Kumpulkan</button>
                        </div>
                    </div>
                </div>

                <!-- Gerbang Briefing Sebelum Soal Terbuka (Memicu Fullscreen Langsung saat Klik) -->
                <div id="exam-briefing-gate" class="bg-white rounded-3xl p-6 sm:p-10 border-2 border-blue-200 shadow-sm max-w-2xl mx-auto text-center space-y-5">
                    <div class="w-14 h-14 rounded-2xl bg-blue-100 text-blue-600 flex items-center justify-center mx-auto text-2xl font-extrabold">!</div>
                    <div class="space-y-2">
                        <span class="px-3 py-1 rounded-full bg-blue-50 text-blue-700 text-xs font-bold">Persiapan Ujian • Kelas <?= e($paketAktif['info_ujian']['kelas']) ?> SD</span>
                        <h2 class="text-2xl font-extrabold text-slate-900"><?= e($paketAktif['info_ujian']['judul']) ?></h2>
                        <p class="text-sm text-slate-600">
                            Peserta: <strong><?= e(trim($_GET['nama_siswa'] ?? 'Siswa SD')) ?></strong> (Absen <?= e(trim($_GET['no_absen'] ?? '-')) ?>) • Durasi: <strong><?= (int)($paketAktif['info_ujian']['durasi'] ?? 60) ?> Menit</strong>
                        </p>
                    </div>
                    <div class="p-4 rounded-2xl bg-amber-50 border border-amber-200 text-left text-sm text-amber-900 space-y-1.5">
                        <p class="font-bold">Persiapkan mental dan berdoa terlebih dahulu sebelum menekan tombol "Mulai Ujian"!</p>
                        <ul class="list-disc pl-5 text-xs space-y-1">
                            <li>Setelah tombol ditekan, layar otomatis masuk ke <strong>Mode Layar Penuh (Fullscreen)</strong> dan waktu langsung berjalan.</li>
                            <li>Dilarang keluar dari layar penuh atau berpindah tab selama ujian berlangsung.</li>
                            <li>Jika pelanggaran keluar layar lebih dari <strong>3 kali</strong>, jawaban akan otomatis terkirim.</li>
                            <li>Untuk keluar saat jam istirahat atau pulang, minta pengawas memasukkan PIN.</li>
                        </ul>
                    </div>
                    <div class="flex flex-wrap justify-center gap-3">
                        <a href="?tab=siswa&kelas_siswa=<?= e($paketAktif['info_ujian']['kelas']) ?>" class="px-5 py-3 rounded-xl bg-slate-100 text-slate-700 font-bold text-sm">Kembali</a>
                        <button type="button" onclick="mulaiUjianSekarang()" class="px-7 py-3 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold text-sm shadow-lg">
                            Mulai Ujian Sekarang (Layar Penuh)
                        </button>
                    </div>
                </div>

                <form id="exam-form" method="POST" enctype="multipart/form-data" class="hidden bg-white rounded-2xl p-6 border border-slate-200 space-y-5">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="submit_ujian">
                    <input type="hidden" name="paket_id" value="<?= (int)$paketAktif['db_id'] ?>">
                    <input type="hidden" id="inp-pelanggaran" name="pelanggaran" value="0">
                    <input type="hidden" id="inp-izin" name="izin_keluar" value="Selesai Normal">
                    <input type="hidden" id="inp-jawaban-json" name="jawaban_json" value="{}">

                    <?php
                        $pesertaNama  = trim($_GET['nama_siswa'] ?? 'Siswa SD');
                        $pesertaAbsen = trim($_GET['no_absen'] ?? '-');
                        $durasiMenit  = (int)($paketAktif['info_ujian']['durasi'] ?? 60);
                    ?>
                    <div class="flex flex-wrap justify-between items-center gap-3 border-b pb-4">
                        <div>
                            <h2 class="text-lg font-extrabold"><?= e($paketAktif['info_ujian']['judul']) ?></h2>
                            <p class="text-xs text-slate-500"><?= e($paketAktif['info_ujian']['mapel']) ?> • Kelas <?= e($paketAktif['info_ujian']['kelas']) ?> SD • Peserta: <strong><?= e($pesertaNama) ?> (Absen <?= e($pesertaAbsen) ?>)</strong></p>
                        </div>
                        <div class="flex items-center gap-2">
                            <div id="timer-box" class="px-3.5 py-2 rounded-xl bg-slate-100 text-slate-900 font-mono font-extrabold text-sm">
                                Sisa Waktu: <span id="exam-timer"><?= sprintf('%02d:00', $durasiMenit) ?></span>
                            </div>
                            <button type="button" onclick="mulaiFullscreen()" class="px-4 py-2 rounded-xl bg-blue-600 text-white text-xs font-bold">Aktifkan Layar Penuh Terkunci</button>
                        </div>
                    </div>

                    <input type="hidden" name="nama_siswa" value="<?= e($pesertaNama) ?>">
                    <input type="hidden" name="kelas" value="<?= e($paketAktif['info_ujian']['kelas']) ?>">
                    <input type="hidden" name="no_absen" value="<?= e($pesertaAbsen) ?>">

                    <?php foreach ($paketAktif['soal'] as $s): $no = (int)$s['nomor']; $tipe = $s['tipe'] ?? 'pg_tunggal'; ?>
                        <div class="p-4 rounded-xl border bg-slate-50 space-y-2">
                            <div class="font-bold text-sm text-blue-700">Soal #<?= $no ?> (<?= e($tipe) ?>)</div>
                            <p class="font-semibold text-slate-900"><?= e($s['pertanyaan']) ?></p>
                            <?php if (!empty($s['gambar'])): ?><img src="<?= e($s['gambar']) ?>" class="max-h-56 rounded-lg border"><?php endif; ?>
                            <?php if ($tipe === 'pg_tunggal'): foreach (['A','B','C','D'] as $o): ?>
                                <label class="block text-sm"><input type="radio" class="jwb-radio" data-no="<?= $no ?>" name="r_<?= $no ?>" value="<?= $o ?>"> <?= $o ?>. <?= e($s['opsi'][$o] ?? '') ?></label>
                            <?php endforeach; elseif ($tipe === 'pg_kompleks'): foreach (['A','B','C','D'] as $o): ?>
                                <label class="block text-sm"><input type="checkbox" class="jwb-check" data-no="<?= $no ?>" value="<?= $o ?>"> <?= $o ?>. <?= e($s['opsi'][$o] ?? '') ?></label>
                            <?php endforeach; elseif ($tipe === 'esai'): ?>
                                <textarea rows="3" class="jwb-esai w-full p-2 border rounded-lg text-sm" data-no="<?= $no ?>" placeholder="Tulis jawaban esai..."></textarea>
                            <?php else: $mMode = $s['media_mode'] ?? 'video_audio'; ?>
                                <div class="p-4 rounded-xl border-2 border-dashed border-indigo-300 bg-indigo-50/50 space-y-3">
                                    <div class="flex items-center justify-between text-xs">
                                        <span class="font-bold text-indigo-800"><?= $mMode === 'audio_only' ? 'Mode: Mikrofon (Suara Saja)' : 'Mode: Kamera + Mikrofon (Video)' ?></span>
                                        <span id="rec-status-<?= $no ?>" class="px-2.5 py-0.5 rounded-full bg-white border font-semibold text-slate-600">Siap merekam</span>
                                    </div>
                                    <video id="rec-live-<?= $no ?>" autoplay muted playsinline class="hidden w-full max-h-56 rounded-lg bg-black object-cover"></video>
                                    <div id="rec-playback-<?= $no ?>" class="hidden space-y-1"></div>
                                    <div class="flex flex-wrap gap-2">
                                        <button type="button" id="rec-start-<?= $no ?>" onclick="mulaiRekamWeb(<?= $no ?>, '<?= e($mMode) ?>')" class="px-4 py-2 rounded-xl bg-rose-600 hover:bg-rose-700 text-white text-xs font-bold">Mulai Rekam dari Web</button>
                                        <button type="button" id="rec-stop-<?= $no ?>" onclick="hentiRekamWeb(<?= $no ?>)" class="hidden px-4 py-2 rounded-xl bg-slate-900 text-white text-xs font-bold">Selesai Rekam</button>
                                    </div>
                                    <input type="file" id="rec-file-<?= $no ?>" name="media_<?= $no ?>" class="hidden">
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>

                    <button type="submit" onclick="kumpulkanJawabanJson()" class="w-full py-3 rounded-xl bg-emerald-600 text-white font-bold">Kumpulkan Jawaban</button>
                </form>

                <script>
                    const VALID_PINS = <?= json_encode($validPins) ?>;
                    let examLocked = false;
                    let violations = 0;
                    let remainingSeconds = <?= (int)($paketAktif['info_ujian']['durasi'] ?? 60) * 60 ?>;

                    function updateExamTimer() {
                        const m = Math.floor(Math.max(0, remainingSeconds) / 60);
                        const sec = Math.max(0, remainingSeconds) % 60;
                        const el = document.getElementById('exam-timer');
                        const box = document.getElementById('timer-box');
                        if (el) el.textContent = String(m).padStart(2, '0') + ':' + String(sec).padStart(2, '0');
                        if (box && remainingSeconds <= 300) {
                            box.classList.remove('bg-slate-100', 'text-slate-900');
                            box.classList.add('bg-rose-100', 'text-rose-700');
                        }
                        if (remainingSeconds <= 0) {
                            examLocked = false;
                            kumpulkanJawabanJson();
                            document.getElementById('exam-form').submit();
                        }
                        remainingSeconds--;
                    }
                    let timerHandle = null;

                    function mulaiUjianSekarang() {
                        document.getElementById('exam-briefing-gate').classList.add('hidden');
                        document.getElementById('exam-form').classList.remove('hidden');
                        examLocked = true;
                        document.documentElement.requestFullscreen?.().catch(() => {});
                        if (!timerHandle) {
                            timerHandle = setInterval(updateExamTimer, 1000);
                        }
                    }

                    function mulaiFullscreen() {
                        examLocked = true;
                        document.documentElement.requestFullscreen?.().catch(() => {});
                    }
                    function kembaliFullscreen() {
                        document.getElementById('lock-overlay').classList.add('hidden');
                        document.getElementById('lock-overlay').classList.remove('flex');
                        document.documentElement.requestFullscreen?.().catch(() => {});
                    }
                    function triggerLock() {
                        if (!examLocked) return;
                        violations++;
                        document.getElementById('inp-pelanggaran').value = violations;
                        if (violations > 3) {
                            document.getElementById('inp-izin').value = 'Auto-Submit (>3x Pelanggaran)';
                            kumpulkanJawabanJson();
                            document.getElementById('exam-form').submit();
                            return;
                        }
                        document.getElementById('pelanggaran-txt').textContent = violations;
                        document.getElementById('lock-overlay').classList.remove('hidden');
                        document.getElementById('lock-overlay').classList.add('flex');
                    }
                    document.addEventListener('fullscreenchange', () => { if (examLocked && !document.fullscreenElement) triggerLock(); });
                    document.addEventListener('visibilitychange', () => { if (examLocked && document.hidden) triggerLock(); });

                    function bukaIzinPengawas() {
                        const pin = document.getElementById('izin-pin').value.trim();
                        if (!VALID_PINS.includes(pin)) { alert('PIN Pengawas salah!'); return; }
                        examLocked = false;
                        document.getElementById('inp-izin').value = 'Izin Pengawas (' + document.getElementById('izin-alasan').value + ')';
                        kumpulkanJawabanJson();
                        document.getElementById('exam-form').submit();
                    }

                    const activeStreams = {};
                    const activeRecorders = {};

                    async function mulaiRekamWeb(no, mode) {
                        try {
                            if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                                alert('Browser tidak mendukung akses kamera/mikrofon.');
                                return;
                            }
                            const constraints = mode === 'audio_only' ? { audio: true, video: false } : { audio: true, video: true };
                            const stream = await navigator.mediaDevices.getUserMedia(constraints);
                            activeStreams[no] = stream;

                            const liveEl = document.getElementById('rec-live-' + no);
                            if (mode !== 'audio_only' && liveEl) {
                                liveEl.srcObject = stream;
                                liveEl.classList.remove('hidden');
                            }

                            const chunks = [];
                            const rec = new MediaRecorder(stream);
                            activeRecorders[no] = rec;
                            rec.ondataavailable = (ev) => { if (ev.data && ev.data.size > 0) chunks.push(ev.data); };
                            rec.onstop = () => {
                                const mime = mode === 'audio_only' ? 'audio/webm' : 'video/webm';
                                const blob = new Blob(chunks, { type: mime });
                                const file = new File([blob], 'rekaman_soal_' + no + '.webm', { type: mime });
                                const dt = new DataTransfer();
                                dt.items.add(file);
                                document.getElementById('rec-file-' + no).files = dt.files;

                                const url = URL.createObjectURL(blob);
                                const pb = document.getElementById('rec-playback-' + no);
                                pb.innerHTML = '<p class="text-xs font-bold text-emerald-700">Rekaman tersimpan (siap dikirim):</p>' +
                                    (mode === 'audio_only'
                                        ? `<audio controls src="${url}" class="w-full"></audio>`
                                        : `<video controls src="${url}" class="w-full max-h-56 rounded-lg bg-black"></video>`);
                                pb.classList.remove('hidden');
                                if (liveEl) liveEl.classList.add('hidden');
                                stream.getTracks().forEach(t => t.stop());
                                document.getElementById('rec-status-' + no).textContent = 'Tersimpan';
                                document.getElementById('rec-status-' + no).className = 'px-2.5 py-0.5 rounded-full bg-emerald-100 text-emerald-700 font-bold';
                            };

                            rec.start();
                            document.getElementById('rec-start-' + no).classList.add('hidden');
                            document.getElementById('rec-stop-' + no).classList.remove('hidden');
                            document.getElementById('rec-status-' + no).textContent = 'Sedang Merekam...';
                            document.getElementById('rec-status-' + no).className = 'px-2.5 py-0.5 rounded-full bg-rose-100 text-rose-700 font-bold animate-pulse';
                        } catch (err) {
                            alert('Izin kamera/mikrofon ditolak atau perangkat tidak ditemukan.');
                        }
                    }

                    function hentiRekamWeb(no) {
                        const rec = activeRecorders[no];
                        if (rec && rec.state === 'recording') rec.stop();
                        document.getElementById('rec-stop-' + no).classList.add('hidden');
                        document.getElementById('rec-start-' + no).classList.remove('hidden');
                    }

                    function kumpulkanJawabanJson() {
                        const data = {};
                        document.querySelectorAll('.jwb-radio:checked').forEach(el => data[el.dataset.no] = el.value);
                        document.querySelectorAll('.jwb-check:checked').forEach(el => {
                            data[el.dataset.no] = data[el.dataset.no] || [];
                            data[el.dataset.no].push(el.value);
                        });
                        document.querySelectorAll('.jwb-esai').forEach(el => data[el.dataset.no] = el.value);
                        document.getElementById('inp-jawaban-json').value = JSON.stringify(data);
                    }
                </script>
            <?php endif; ?>

        <!-- ==================== KONVERTER PDF <-> EWB ==================== -->
        <?php elseif ($tab === 'konverter'): ?>
            <div class="ewb-card bg-white dark:bg-slate-800 rounded-2xl p-6 border border-slate-200 dark:border-slate-700 space-y-6">
                <div class="border-b border-slate-200 dark:border-slate-700 pb-4">
                    <h1 class="text-2xl font-extrabold">Konverter PDF ↔ .EWB</h1>
                    <p class="text-sm text-slate-600 dark:text-slate-300 mt-1">Ubah file <strong>.PDF</strong> menjadi paket soal <strong>.EWB</strong> atau ubah file <strong>.EWB</strong> menjadi dokumen <strong>.PDF</strong> langsung di browser.</p>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <!-- PDF -> EWB -->
                    <div class="ewb-subcard p-5 rounded-2xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-900 space-y-4">
                        <div>
                            <h2 class="text-lg font-bold">1. PDF → .EWB</h2>
                            <p class="text-xs text-slate-500 dark:text-slate-400 mt-0.5">Ekstrak soal dari PDF (mendukung header Judul/Mapel/Kelas/Durasi, soal bernomor, opsi A–D, &amp; Kunci) menjadi file <code>.ewb</code> siap impor.</p>
                        </div>
                        <input id="conv-pdf-input" type="file" accept=".pdf,application/pdf" class="block w-full text-xs border rounded-xl p-2">
                        <div class="grid grid-cols-2 gap-2 text-xs">
                            <input id="conv-judul" type="text" placeholder="Judul (opsional)" class="px-3 py-2 border rounded-xl">
                            <input id="conv-mapel" type="text" placeholder="Mapel (default: Umum)" class="px-3 py-2 border rounded-xl">
                            <select id="conv-kelas" class="px-3 py-2 border rounded-xl">
                                <option value="3">Kelas 3</option>
                                <option value="4">Kelas 4</option>
                                <option value="5" selected>Kelas 5</option>
                                <option value="6">Kelas 6</option>
                            </select>
                            <input id="conv-durasi" type="number" value="60" min="5" max="300" placeholder="Durasi (menit)" class="px-3 py-2 border rounded-xl">
                        </div>
                        <button type="button" onclick="konversiPdfKeEwb()" class="w-full py-2.5 rounded-xl bg-blue-600 hover:bg-blue-700 text-white font-bold text-sm">Konversi PDF → .EWB</button>
                    </div>

                    <!-- EWB -> PDF -->
                    <div class="ewb-subcard p-5 rounded-2xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-900 space-y-4">
                        <div>
                            <h2 class="text-lg font-bold">2. .EWB → PDF</h2>
                            <p class="text-xs text-slate-500 dark:text-slate-400 mt-0.5">Dekode file paket soal <code>.ewb</code> (kunci <code>EWB_SD_2026_SECURE</code>) menjadi dokumen PDF lengkap dengan opsi, kunci jawaban, dan gambar.</p>
                        </div>
                        <input id="conv-ewb-input" type="file" accept=".ewb,.txt" class="block w-full text-xs border rounded-xl p-2">
                        <label class="flex items-center gap-2 text-xs text-slate-600 dark:text-slate-300">
                            <input id="conv-sertakan-kunci" type="checkbox" checked>
                            Sertakan kunci jawaban di PDF
                        </label>
                        <button type="button" onclick="konversiEwbKePdf()" class="w-full py-2.5 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white font-bold text-sm">Konversi .EWB → PDF</button>
                    </div>
                </div>

                <div id="conv-status" class="hidden p-3.5 rounded-xl text-xs font-semibold border"></div>
            </div>

        <!-- ==================== GURU / ADMIN / PENGAWAS ==================== -->
        <?php elseif (!$userId): ?>
            <div class="max-w-md mx-auto bg-white rounded-2xl p-6 border border-slate-200 space-y-4">
                <h2 class="text-xl font-bold">Login Admin / Guru / Pengawas</h2>
                <form method="POST" class="space-y-3">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="login">
                    <input type="text" name="username" required placeholder="Username (admin / guru / pengawas1)" class="w-full px-3 py-2.5 border rounded-xl text-sm">
                    <input type="password" name="password" required placeholder="Password" class="w-full px-3 py-2.5 border rounded-xl text-sm">
                    <button type="submit" class="w-full py-2.5 rounded-xl bg-blue-600 text-white font-bold text-sm">Masuk</button>
                </form>
            </div>
        <?php else: ?>
            <div class="bg-white rounded-2xl p-4 border border-slate-200 flex flex-wrap justify-between items-center gap-2 text-sm">
                <div class="flex flex-wrap gap-2">
                    <?php if ($userRole !== 'pengawas'): ?><a href="?tab=guru" class="px-3 py-1.5 rounded-lg <?= $tab === 'guru' ? 'bg-blue-600 text-white font-bold' : 'bg-slate-100' ?>">Buat Soal (.EWB)</a><?php endif; ?>
                    <a href="?tab=hasil" class="px-3 py-1.5 rounded-lg <?= $tab === 'hasil' ? 'bg-blue-600 text-white font-bold' : 'bg-slate-100' ?>">Hasil Siswa</a>
                    <?php if ($bolehKelolaAkun): ?><a href="?tab=akun" class="px-3 py-1.5 rounded-lg <?= $tab === 'akun' ? 'bg-blue-600 text-white font-bold' : 'bg-slate-100' ?>">Kelola Akun</a><?php endif; ?>
                    <?php if ($userRole !== 'pengawas'): ?><a href="?tab=jadwal" class="px-3 py-1.5 rounded-lg <?= $tab === 'jadwal' ? 'bg-blue-600 text-white font-bold' : 'bg-slate-100' ?>">Jam Custom</a><?php endif; ?>
                </div>
                <form method="POST" class="flex items-center gap-2">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="logout">
                    <span class="text-xs font-bold text-slate-500"><?= e($userNama) ?> (<?= e($userRole) ?>)</span>
                    <button type="submit" class="px-3 py-1.5 rounded-lg bg-rose-50 text-rose-700 text-xs font-bold">Keluar</button>
                </form>
            </div>

            <?php if ($tab === 'hasil'): ?>
                <?php $hasilRows = $pdo->query('SELECT h.*, p.judul FROM hasil_ujian h JOIN paket_ujian p ON p.id = h.paket_id ORDER BY h.id DESC')->fetchAll(); ?>
                <div class="bg-white rounded-2xl p-6 border space-y-4">
                    <h2 class="text-lg font-bold">Rekap Hasil &amp; Pengawasan Siswa</h2>
                    <?php foreach ($hasilRows as $r): $jwb = json_decode($r['jawaban_json'], true) ?: []; ?>
                        <div class="p-4 rounded-xl border bg-slate-50 space-y-2 text-sm">
                            <div class="flex justify-between font-bold">
                                <span><?= e($r['nama_siswa']) ?> (Kelas <?= e($r['kelas']) ?>) — <?= e($r['judul']) ?></span>
                                <span class="text-blue-700">Nilai: <?= e((string)$r['nilai_akhir']) ?></span>
                            </div>
                            <p class="text-xs text-slate-600">Pelanggaran: <?= (int)$r['pelanggaran'] ?>x • Status: <?= e($r['izin_keluar']) ?></p>
                            <div class="text-xs space-y-1 bg-white p-3 rounded-lg border">
                                <?php foreach ($jwb as $no => $isi): ?>
                                    <div>
                                        <strong>Soal #<?= e((string)$no) ?>:</strong>
                                        <?php if (is_array($isi) && !empty($isi['media_file'])): ?>
                                            <div class="mt-1"><video controls src="<?= e($isi['media_file']) ?>" class="max-h-48 rounded-lg bg-black"></video></div>
                                        <?php elseif (is_array($isi)): ?>
                                            <?= e(implode(', ', $isi)) ?>
                                        <?php else: ?>
                                            <?= e((string)$isi) ?>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                            <form method="POST" class="flex items-center gap-2">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="action" value="update_nilai">
                                <input type="hidden" name="hasil_id" value="<?= (int)$r['id'] ?>">
                                <input type="number" step="0.5" min="0" max="100" name="nilai_akhir" value="<?= e((string)$r['nilai_akhir']) ?>" class="w-24 px-2 py-1 border rounded-lg text-xs">
                                <button type="submit" class="px-3 py-1 rounded-lg bg-emerald-600 text-white text-xs font-bold">Simpan Nilai</button>
                            </form>
                            <?php if ($userRole !== 'pengawas'): ?>
                                <form method="POST" class="inline-block" onsubmit="return confirm('Hapus hasil ini? Siswa akan bisa mengerjakan ujian ini lagi.')">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="action" value="hapus_hasil">
                                    <input type="hidden" name="hasil_id" value="<?= (int)$r['id'] ?>">
                                    <button type="submit" class="px-3 py-1 rounded-lg bg-rose-100 text-rose-700 text-xs font-bold">Hapus / Izinkan Ulang</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php elseif ($tab === 'akun' && $bolehKelolaAkun): ?>
                <?php $akunRows = $pdo->query('SELECT id, username, nama_lengkap, role, pin_pengawas, is_default FROM guru ORDER BY id ASC')->fetchAll(); ?>
                <div class="bg-white rounded-2xl p-6 border space-y-4">
                    <h2 class="text-lg font-bold">Kelola Akun Admin, Guru &amp; Pengawas</h2>
                    <form method="POST" class="grid grid-cols-1 sm:grid-cols-6 gap-2 p-4 rounded-xl bg-slate-50 border">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="tambah_akun">
                        <input type="text" name="nama_lengkap" required placeholder="Nama Lengkap" class="sm:col-span-2 px-3 py-2 border rounded-lg text-sm bg-white">
                        <input type="text" name="username" required placeholder="Username" class="px-3 py-2 border rounded-lg text-sm bg-white">
                        <input type="password" name="password" required placeholder="Password" class="px-3 py-2 border rounded-lg text-sm bg-white">
                        <select name="role" class="px-3 py-2 border rounded-lg text-sm bg-white"><option value="guru">Guru</option><option value="pengawas">Pengawas</option><option value="admin">Admin</option></select>
                        <div class="flex gap-1"><input type="text" name="pin_pengawas" value="1234" class="w-16 px-2 py-2 border rounded-lg text-xs"><button type="submit" class="flex-1 bg-blue-600 text-white rounded-lg text-xs font-bold">Tambah</button></div>
                    </form>
                    <?php foreach ($akunRows as $a): ?>
                        <div class="p-3 rounded-xl border flex justify-between items-center text-sm">
                            <span><strong><?= e($a['nama_lengkap']) ?></strong> (<code><?= e($a['username']) ?></code>) — <?= e(strtoupper($a['role'])) ?> • PIN: <?= e($a['pin_pengawas'] ?? '-') ?></span>
                            <?php if (empty($a['is_default']) && (int)$a['id'] !== (int)$userId): ?>
                                <form method="POST"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="hapus_akun"><input type="hidden" name="id" value="<?= (int)$a['id'] ?>"><button class="px-3 py-1 rounded-lg bg-rose-100 text-rose-700 text-xs font-bold">Hapus</button></form>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php elseif ($tab === 'jadwal' && $userRole !== 'pengawas'): ?>
                <div class="bg-white rounded-2xl p-6 border space-y-4">
                    <h2 class="text-lg font-bold">Pengaturan Jam Custom (Tanpa Mata Pelajaran)</h2>
                    <p class="text-xs text-slate-500">Atur sesi jam ujian dan istirahat. Mata pelajaran dipilih langsung saat membuat paket ujian.</p>
                    <form method="POST" class="grid grid-cols-1 sm:grid-cols-5 gap-2 p-4 rounded-xl bg-slate-50 border">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="tambah_jadwal">
                        <input type="text" name="label_jam" required placeholder="Contoh: Jam ke-4" class="sm:col-span-2 px-3 py-2 border rounded-lg text-sm bg-white">
                        <input type="time" name="jam_mulai" required value="11:00" class="px-2 py-2 border rounded-lg text-sm bg-white">
                        <input type="time" name="jam_selesai" required value="12:00" class="px-2 py-2 border rounded-lg text-sm bg-white">
                        <div class="flex gap-1"><select name="is_istirahat" class="px-2 border rounded-lg text-xs bg-white"><option value="0">Ujian</option><option value="1">Istirahat</option></select><button class="flex-1 bg-blue-600 text-white rounded-lg text-xs font-bold">Tambah</button></div>
                    </form>
                    <?php foreach ($jadwalList as $j): ?>
                        <div class="p-3 rounded-xl border flex justify-between items-center text-sm">
                            <span><strong><?= e($j['label_jam']) ?></strong> (<?= e(substr($j['jam_mulai'], 0, 5)) ?>–<?= e(substr($j['jam_selesai'], 0, 5)) ?>) • <span class="text-xs text-slate-500"><?= $j['is_istirahat'] ? 'Istirahat/Pulang' : 'Sesi Ujian' ?></span></span>
                            <form method="POST"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="hapus_jadwal"><input type="hidden" name="id" value="<?= (int)$j['id'] ?>"><button class="px-3 py-1 rounded-lg bg-rose-100 text-rose-700 text-xs font-bold">Hapus</button></form>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="bg-white rounded-2xl p-6 border space-y-4">
                    <div class="flex flex-wrap justify-between items-center gap-3 border-b pb-3">
                        <h2 class="text-lg font-bold"><?= $editPaket ? 'Edit Paket Soal (.EWB)' : 'Buat Paket Soal (.EWB)' ?></h2>
                        <div class="flex items-center gap-2">
                            <label class="px-3.5 py-2 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-bold cursor-pointer">
                                Impor File .EWB
                                <input type="file" accept=".ewb,.txt" onchange="imporFileEwb(this)" class="hidden">
                            </label>
                            <?php if ($editPaket): ?>
                                <a href="?tab=guru" class="px-3.5 py-2 rounded-xl bg-rose-50 text-rose-700 text-xs font-bold">Batal Edit</a>
                            <?php endif; ?>
                        </div>
                    </div>
                    <form method="POST" enctype="multipart/form-data" class="space-y-4">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="simpan_ewb">
                        <input type="hidden" name="edit_paket_id" value="<?= (int)($editPaket['id'] ?? 0) ?>">
                        <input type="hidden" id="mode-simpan" name="mode_simpan" value="disk">
                        <div class="grid grid-cols-1 sm:grid-cols-6 gap-3">
                            <input id="f-judul" type="text" name="judul_ujian" required value="<?= e($editPaket['judul'] ?? '') ?>" placeholder="Judul Ujian" class="sm:col-span-2 px-3 py-2 border rounded-xl text-sm">
                            <input id="f-mapel" type="text" name="mapel" required value="<?= e($editPaket['mapel'] ?? '') ?>" placeholder="Mata Pelajaran" class="px-3 py-2 border rounded-xl text-sm">
                            <select id="f-kelas" name="kelas" class="px-3 py-2 border rounded-xl text-sm">
                                <?php $kSel = $editPaket['kelas'] ?? '5'; foreach (['3','4','5','6'] as $k): ?>
                                    <option value="<?= $k ?>" <?= $kSel === $k ? 'selected' : '' ?>>Kelas <?= $k ?></option>
                                <?php endforeach; ?>
                            </select>
                            <select id="f-jadwal" name="jadwal_id" class="px-3 py-2 border rounded-xl text-sm">
                                <option value="">-- Pilih Jam --</option>
                                <?php $jSel = (int)($editPaket['jadwal_id'] ?? 0); foreach ($jadwalList as $j): if (!$j['is_istirahat']): ?>
                                    <option value="<?= (int)$j['id'] ?>" <?= $jSel === (int)$j['id'] ? 'selected' : '' ?>><?= e($j['label_jam']) ?> (<?= e(substr($j['jam_mulai'], 0, 5)) ?>–<?= e(substr($j['jam_selesai'], 0, 5)) ?>)</option>
                                <?php endif; endforeach; ?>
                            </select>
                            <input id="f-durasi" type="number" name="durasi" value="<?= (int)($editPaket['durasi_menit'] ?? 60) ?>" min="5" max="300" class="px-3 py-2 border rounded-xl text-sm">
                        </div>
                        <div id="wadah-soal" class="space-y-3"></div>
                        <button type="button" onclick="tambahSoal()" class="w-full py-2.5 rounded-xl border-2 border-dashed border-sky-400 text-sky-700 font-bold text-sm">+ Tambah Pertanyaan</button>
                        <div class="flex gap-3">
                            <button type="submit" onclick="document.getElementById('mode-simpan').value='disk'" class="flex-1 py-3 rounded-xl bg-emerald-600 text-white font-bold text-sm"><?= $editPaket ? 'Simpan Perubahan ke Disk & SQL' : 'Simpan ke Disk Server & SQL' ?></button>
                            <button type="submit" onclick="document.getElementById('mode-simpan').value='download'" class="py-3 px-5 rounded-xl bg-blue-600 text-white font-bold text-sm">Download .EWB</button>
                        </div>
                    </form>
                </div>

                <!-- Daftar Paket Ujian Tersimpan (Edit / Download / Hapus) -->
                <div class="bg-white rounded-2xl p-6 border space-y-3">
                    <h2 class="text-lg font-bold">Daftar Paket Ujian Tersimpan di Server</h2>
                    <?php if (empty($paketList)): ?>
                        <p class="text-sm text-slate-500">Belum ada paket ujian tersimpan.</p>
                    <?php else: foreach ($paketList as $p): ?>
                        <div class="p-3.5 rounded-xl border bg-slate-50 flex flex-wrap justify-between items-center gap-2 text-sm">
                            <div>
                                <strong><?= e($p['judul']) ?></strong>
                                <span class="text-xs text-slate-500 block">Mapel: <?= e($p['mapel']) ?> • Kelas <?= e($p['kelas']) ?> • <?= e($p['label_jam'] ?: 'Belum ada jam') ?> • <?= (int)$p['durasi_menit'] ?> Menit</span>
                            </div>
                            <div class="flex items-center gap-2">
                                <a href="?tab=guru&edit_paket=<?= (int)$p['id'] ?>" class="px-3 py-1.5 rounded-lg bg-amber-100 text-amber-900 text-xs font-bold">Edit</a>
                                <a href="?download_paket=<?= (int)$p['id'] ?>" class="px-3 py-1.5 rounded-lg bg-blue-100 text-blue-700 text-xs font-bold">Unduh .EWB</a>
                                <button type="button" onclick="unduhPaketSebagaiPdf('?download_paket=<?= (int)$p['id'] ?>', <?= json_encode($p['judul']) ?>)" class="px-3 py-1.5 rounded-lg bg-indigo-100 text-indigo-800 text-xs font-bold">Unduh PDF</button>
                                <form method="POST" onsubmit="return confirm('Yakin hapus paket ujian ini beserta file .ewb-nya?')">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="action" value="hapus_paket">
                                    <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                                    <button type="submit" class="px-3 py-1.5 rounded-lg bg-rose-100 text-rose-700 text-xs font-bold">Hapus</button>
                                </form>
                            </div>
                        </div>
                    <?php endforeach; endif; ?>
                </div>
                <script>
                    let idxC = 0;
                    function tambahSoal() {
                        const i = idxC++;
                        const d = document.createElement('div');
                        d.className = 'p-4 rounded-xl border bg-slate-50 space-y-3';
                        d.innerHTML = `
                            <div class="flex justify-between items-center gap-2">
                                <span class="font-bold text-xs text-blue-700">Soal #${i+1}</span>
                                <div class="flex items-center gap-2">
                                    <select name="tipe[${i}]" onchange="ubahTipeSoal(this, ${i})" class="px-2.5 py-1 border rounded-lg text-xs font-semibold bg-white">
                                        <option value="pg_tunggal">PG (1 Jawaban)</option>
                                        <option value="pg_kompleks">PG (&gt;1 Jawaban)</option>
                                        <option value="esai">Esai</option>
                                        <option value="praktik_media">Kamera / Mic</option>
                                    </select>
                                    ${i > 0 ? `<button type="button" onclick="this.closest('.p-4').remove()" class="px-2.5 py-1 rounded-lg bg-rose-100 text-rose-700 text-xs font-bold">Hapus</button>` : ''}
                                </div>
                            </div>
                            <textarea name="pertanyaan[${i}]" rows="2" required placeholder="Tulis pertanyaan atau instruksi praktik..." class="w-full px-3 py-2 border rounded-lg text-sm bg-white"></textarea>
                            <input type="file" name="gambar[${i}]" accept="image/*" class="text-xs">
                            <div id="wrap-pg-${i}" class="space-y-2">
                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                                    <input type="text" name="opsi_a[${i}]" placeholder="Opsi A" class="px-2.5 py-1.5 border rounded-lg text-xs bg-white">
                                    <input type="text" name="opsi_b[${i}]" placeholder="Opsi B" class="px-2.5 py-1.5 border rounded-lg text-xs bg-white">
                                    <input type="text" name="opsi_c[${i}]" placeholder="Opsi C" class="px-2.5 py-1.5 border rounded-lg text-xs bg-white">
                                    <input type="text" name="opsi_d[${i}]" placeholder="Opsi D" class="px-2.5 py-1.5 border rounded-lg text-xs bg-white">
                                </div>
                                <div id="wrap-k1-${i}" class="flex items-center gap-2 text-xs">
                                    <span class="font-semibold">Kunci PG (1 Jawaban):</span>
                                    <select name="kunci_tunggal[${i}]" class="px-2.5 py-1 border rounded-lg bg-white font-semibold"><option>A</option><option>B</option><option>C</option><option>D</option></select>
                                </div>
                                <div id="wrap-k2-${i}" class="hidden flex flex-wrap items-center gap-3 text-xs">
                                    <span class="font-semibold">Kunci PG (&gt;1 Jawaban):</span>
                                    <label><input type="checkbox" name="kunci_ganda[${i}][]" value="A"> A</label>
                                    <label><input type="checkbox" name="kunci_ganda[${i}][]" value="B"> B</label>
                                    <label><input type="checkbox" name="kunci_ganda[${i}][]" value="C"> C</label>
                                    <label><input type="checkbox" name="kunci_ganda[${i}][]" value="D"> D</label>
                                </div>
                            </div>
                            <div id="wrap-esai-${i}" class="hidden text-xs font-semibold text-blue-700 bg-blue-50 px-3 py-2 rounded-lg">
                                Mode Esai: Siswa menjawab dengan mengetik teks panjang dan dikoreksi oleh Guru.
                            </div>
                            <div id="wrap-media-${i}" class="hidden flex flex-wrap items-center gap-2 text-xs bg-indigo-50 px-3 py-2 rounded-lg">
                                <span class="font-semibold text-indigo-800">Mode Rekaman Siswa:</span>
                                <select name="media_mode[${i}]" class="px-2.5 py-1 border rounded-lg bg-white font-semibold">
                                    <option value="video_audio">Kamera + Mikrofon (Video)</option>
                                    <option value="audio_only">Mikrofon Saja (Suara)</option>
                                </select>
                            </div>`;
                        document.getElementById('wadah-soal').appendChild(d);
                    }
                    function ubahTipeSoal(sel, i) {
                        const v = sel.value;
                        document.getElementById('wrap-pg-' + i).classList.toggle('hidden', v === 'esai' || v === 'praktik_media');
                        document.getElementById('wrap-k1-' + i).classList.toggle('hidden', v !== 'pg_tunggal');
                        document.getElementById('wrap-k2-' + i).classList.toggle('hidden', v !== 'pg_kompleks');
                        document.getElementById('wrap-esai-' + i).classList.toggle('hidden', v !== 'esai');
                        document.getElementById('wrap-media-' + i).classList.toggle('hidden', v !== 'praktik_media');
                    }

                    function muatDataKeForm(paket) {
                        if (!paket || !Array.isArray(paket.soal)) return;
                        if (paket.info_ujian) {
                            document.getElementById('f-judul').value = paket.info_ujian.judul || '';
                            document.getElementById('f-mapel').value = paket.info_ujian.mapel || '';
                            if (paket.info_ujian.kelas) document.getElementById('f-kelas').value = String(paket.info_ujian.kelas);
                            if (paket.info_ujian.durasi) document.getElementById('f-durasi').value = paket.info_ujian.durasi;
                        }
                        document.getElementById('wadah-soal').innerHTML = '';
                        idxC = 0;
                        paket.soal.forEach(s => {
                            tambahSoal();
                            const i = idxC - 1;
                            const card = document.getElementById('wadah-soal').lastElementChild;
                            const tipe = s.tipe || 'pg_tunggal';
                            const sel = card.querySelector(`select[name="tipe[${i}]"]`);
                            sel.value = tipe;
                            ubahTipeSoal(sel, i);
                            card.querySelector(`textarea[name="pertanyaan[${i}]"]`).value = s.pertanyaan || '';
                            if (s.gambar) {
                                const hid = document.createElement('input');
                                hid.type = 'hidden';
                                hid.name = `gambar_lama[${i}]`;
                                hid.value = s.gambar;
                                card.appendChild(hid);
                            }
                            if (s.opsi) {
                                card.querySelector(`input[name="opsi_a[${i}]"]`).value = s.opsi.A || '';
                                card.querySelector(`input[name="opsi_b[${i}]"]`).value = s.opsi.B || '';
                                card.querySelector(`input[name="opsi_c[${i}]"]`).value = s.opsi.C || '';
                                card.querySelector(`input[name="opsi_d[${i}]"]`).value = s.opsi.D || '';
                            }
                            if (tipe === 'pg_tunggal' && s.kunci) {
                                card.querySelector(`select[name="kunci_tunggal[${i}]"]`).value = s.kunci;
                            }
                            if (tipe === 'pg_kompleks' && Array.isArray(s.kunci_ganda)) {
                                card.querySelectorAll(`input[name="kunci_ganda[${i}][]"]`).forEach(cb => {
                                    cb.checked = s.kunci_ganda.includes(cb.value);
                                });
                            }
                            if (tipe === 'praktik_media' && s.media_mode) {
                                card.querySelector(`select[name="media_mode[${i}]"]`).value = s.media_mode;
                            }
                        });
                    }

                    function imporFileEwb(input) {
                        const file = input.files[0];
                        if (!file) return;
                        const reader = new FileReader();
                        reader.onload = (ev) => {
                            try {
                                const dec = (b) => new TextDecoder().decode(Uint8Array.from(atob(b.trim()), c => c.charCodeAt(0)));
                                const outer = dec(ev.target.result);
                                const sep = outer.indexOf('::');
                                if (sep === -1 || outer.slice(0, sep) !== 'EWB_SD_2026_SECURE') throw new Error('File .ewb tidak valid.');
                                const data = JSON.parse(dec(outer.slice(sep + 2)));
                                muatDataKeForm(data);
                                alert('File .ewb berhasil diimpor ke editor!');
                            } catch (err) {
                                alert(err.message || 'Gagal membaca file .ewb');
                            }
                        };
                        reader.readAsText(file);
                        input.value = '';
                    }

                    const EDIT_PAKET_DATA = <?= json_encode($editPaketData) ?>;
                    window.onload = () => {
                        if (EDIT_PAKET_DATA) muatDataKeForm(EDIT_PAKET_DATA);
                        else tambahSoal();
                    };
                </script>
            <?php endif; ?>
        <?php endif; ?>
    </main>

    <!-- Footer dengan Tombol Github Source (mengikuti tema perangkat) -->
    <footer class="border-t border-slate-200 dark:border-slate-800 bg-white/80 dark:bg-slate-900/80 backdrop-blur mt-8">
        <div class="max-w-6xl mx-auto px-4 py-4 flex flex-wrap items-center justify-between gap-3 text-xs text-slate-500 dark:text-slate-400">
            <span>&copy; <?= date('Y') ?> EWB — Exam With Browser (SD Kelas 3–6)</span>
            <a href="https://github.com/akudimanaQQQQ/EWB-Exam-With-Browser-"
               target="_blank"
               rel="noopener noreferrer"
               aria-label="Github Source"
               title="Github Source — akudimanaQQQQ/EWB-Exam-With-Browser-"
               class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-200 hover:bg-slate-200 dark:hover:bg-slate-700 font-semibold transition-colors">
                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                    <path d="M12 0C5.37 0 0 5.37 0 12c0 5.31 3.435 9.795 8.205 11.385.6.105.825-.255.825-.57 0-.285-.015-1.23-.015-2.235-3.015.555-3.795-.735-4.035-1.41-.135-.345-.72-1.41-1.23-1.695-.42-.225-1.02-.78-.015-.795.945-.015 1.62.87 1.845 1.23 1.08 1.815 2.805 1.305 3.495.99.105-.78.42-1.305.765-1.605-2.67-.3-5.46-1.335-5.46-5.925 0-1.305.465-2.385 1.23-3.225-.12-.3-.54-1.53.12-3.18 0 0 1.005-.315 3.3 1.23.96-.27 1.98-.405 3-.405s2.04.135 3 .405c2.295-1.56 3.3-1.23 3.3-1.23.66 1.65.24 2.88.12 3.18.765.84 1.23 1.905 1.23 3.225 0 4.605-2.805 5.625-5.475 5.925.435.375.81 1.095.81 2.22 0 1.605-.015 2.895-.015 3.3 0 .315.225.69.825.57A12.02 12.02 0 0 0 24 12c0-6.63-5.37-12-12-12z"/>
                </svg>
                <span>Source</span>
            </a>
        </div>
    </footer>

    <!-- Library Konverter PDF <-> EWB (Client-Side) -->
    <script src="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/jspdf@2.5.2/dist/jspdf.umd.min.js"></script>
    <script>
        const EWB_KEY = 'EWB_SD_2026_SECURE';
        if (window.pdfjsLib) {
            pdfjsLib.GlobalWorkerOptions.workerSrc = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js';
        }

        function setConvStatus(msg, isError = false) {
            const el = document.getElementById('conv-status');
            if (!el) return;
            el.className = 'p-3.5 rounded-xl text-xs font-semibold border ' + (isError
                ? 'bg-rose-50 dark:bg-rose-950/50 border-rose-200 dark:border-rose-800 text-rose-700 dark:text-rose-200'
                : 'bg-emerald-50 dark:bg-emerald-950/50 border-emerald-200 dark:border-emerald-800 text-emerald-700 dark:text-emerald-200');
            el.textContent = msg;
            el.classList.remove('hidden');
        }

        function utf8ToB64(str) {
            const bytes = new TextEncoder().encode(str);
            let bin = '';
            for (let i = 0; i < bytes.length; i++) bin += String.fromCharCode(bytes[i]);
            return btoa(bin);
        }

        function b64ToUtf8(b64) {
            const bin = atob(b64.trim());
            const bytes = new Uint8Array(bin.length);
            for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
            return new TextDecoder().decode(bytes);
        }

        function decodeEwbString(raw) {
            const outer = b64ToUtf8(raw);
            const sep = outer.indexOf('::');
            if (sep === -1 || outer.slice(0, sep) !== EWB_KEY) {
                throw new Error('File .ewb tidak valid atau kunci tidak cocok.');
            }
            return JSON.parse(b64ToUtf8(outer.slice(sep + 2)));
        }

        function encodeEwbObject(paket) {
            return utf8ToB64(EWB_KEY + '::' + utf8ToB64(JSON.stringify(paket)));
        }

        function downloadBlobFile(content, filename, mime) {
            const blob = content instanceof Blob ? content : new Blob([content], { type: mime });
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = filename;
            document.body.appendChild(a);
            a.click();
            a.remove();
            setTimeout(() => URL.revokeObjectURL(url), 1000);
        }

        function parseTeksPdfKePaket(rawText, fileName, overrides = {}) {
            const lines = rawText.replace(/\r\n|\r/g, '\n').split('\n');
            let judul = overrides.judul || fileName.replace(/\.pdf$/i, '').replace(/[_-]+/g, ' ').trim() || 'Ujian Sekolah';
            let mapel = overrides.mapel || 'Umum';
            let kelas = overrides.kelas || '5';
            let durasi = overrides.durasi || 60;

            const bodyLines = [];
            for (const line of lines) {
                const t = line.trim();
                if (/^Judul\s*:/i.test(t) && !overrides.judul) {
                    judul = t.replace(/^Judul\s*:/i, '').trim() || judul;
                } else if (/^(?:Mapel|Mata Pelajaran)\s*:/i.test(t) && !overrides.mapel) {
                    mapel = t.replace(/^(?:Mapel|Mata Pelajaran)\s*:/i, '').trim() || mapel;
                } else if (/^Kelas\s*:/i.test(t) && !overrides.kelas) {
                    const m = t.match(/\b([3-6])\b/);
                    if (m) kelas = m[1];
                } else if (/^Durasi\s*:/i.test(t) && !overrides.durasi) {
                    const m = t.match(/(\d+)/);
                    if (m) durasi = Math.max(5, Math.min(300, parseInt(m[1], 10)));
                } else {
                    bodyLines.push(line);
                }
            }

            const bodyText = bodyLines.join('\n').trim();
            const blocks = bodyText.split(/(?:^|\n)(?=\d{1,3}[.)]\s+)/).map(b => b.trim()).filter(Boolean);
            const soal = [];

            if (blocks.length > 0 && /^\d{1,3}[.)]\s+/.test(blocks[0])) {
                for (const block of blocks) {
                    if (!/^\d{1,3}[.)]\s+/.test(block)) continue;
                    const bl = block.split('\n').map(x => x.trim());
                    let first = bl[0].replace(/^\d{1,3}[.)]\s+/, '').trim();
                    let tipe = null;
                    let mediaMode = 'video_audio';
                    const tagM = first.match(/^\[([^\]]+)\]\s*(.*)$/);
                    if (tagM) {
                        const tag = tagM[1].toLowerCase();
                        first = tagM[2].trim();
                        if (tag.includes('kompleks')) tipe = 'pg_kompleks';
                        else if (tag.includes('esai')) tipe = 'esai';
                        else if (tag.includes('praktik') || tag.includes('kamera') || tag.includes('audio')) {
                            tipe = 'praktik_media';
                            mediaMode = tag.includes('audio_only') ? 'audio_only' : 'video_audio';
                        } else if (tag.includes('pg')) tipe = 'pg_tunggal';
                    }

                    const opsi = {};
                    const qParts = first ? [first] : [];
                    let kunciTunggal = null;
                    let kunciGanda = null;

                    for (let i = 1; i < bl.length; i++) {
                        const l = bl[i];
                        if (!l) continue;
                        const optM = l.match(/^([A-D])[.)]\s*(.+)$/i);
                        const keyM = l.match(/^(?:Kunci(?:\s+Jawaban)?|Jawaban)\s*:\s*(.+)$/i);
                        if (optM) {
                            opsi[optM[1].toUpperCase()] = optM[2].trim();
                        } else if (keyM) {
                            const letters = keyM[1].toUpperCase().split(/[^A-D]+/).filter(c => ['A','B','C','D'].includes(c));
                            if (letters.length > 1) kunciGanda = [...new Set(letters)];
                            else if (letters.length === 1) kunciTunggal = letters[0];
                        } else if (/^\[Ruang Jawaban Esai\]$/i.test(l)) {
                            tipe = 'esai';
                        } else if (/^\[Soal Praktik/i.test(l)) {
                            tipe = 'praktik_media';
                        } else if (Object.keys(opsi).length === 0) {
                            qParts.push(l);
                        }
                    }

                    const pertanyaan = qParts.join(' ').trim();
                    if (!pertanyaan) continue;
                    const finalTipe = tipe || (Object.keys(opsi).length >= 2 ? (kunciGanda ? 'pg_kompleks' : 'pg_tunggal') : 'esai');
                    const item = { nomor: soal.length + 1, tipe: finalTipe, pertanyaan, gambar: null };
                    if (finalTipe === 'pg_tunggal') {
                        item.opsi = { A: opsi.A || '', B: opsi.B || '', C: opsi.C || '', D: opsi.D || '' };
                        item.kunci = kunciTunggal || 'A';
                    } else if (finalTipe === 'pg_kompleks') {
                        item.opsi = { A: opsi.A || '', B: opsi.B || '', C: opsi.C || '', D: opsi.D || '' };
                        item.kunci_ganda = kunciGanda || (kunciTunggal ? [kunciTunggal] : ['A']);
                    } else if (finalTipe === 'praktik_media') {
                        item.media_mode = mediaMode;
                    }
                    soal.push(item);
                }
            }

            if (soal.length === 0) {
                const paras = bodyText.split(/\n{2,}/).map(p => p.replace(/\n+/g, ' ').trim()).filter(Boolean);
                (paras.length ? paras : [judul]).forEach(p => {
                    soal.push({ nomor: soal.length + 1, tipe: 'esai', pertanyaan: p, gambar: null });
                });
            }

            const now = new Date().toISOString().slice(0, 19).replace('T', ' ');
            return {
                app: 'EWB-Exam-With-Browser',
                versi: '2.0',
                dibuat_pada: now,
                info_ujian: { judul, mapel, kelas: String(kelas), durasi: Number(durasi) },
                soal
            };
        }

        async function konversiPdfKeEwb() {
            const fileInput = document.getElementById('conv-pdf-input');
            const file = fileInput?.files?.[0];
            if (!file) return setConvStatus('Pilih file PDF terlebih dahulu.', true);
            if (!window.pdfjsLib) return setConvStatus('Library PDF.js gagal dimuat. Pastikan koneksi internet aktif.', true);

            try {
                setConvStatus('Membaca dan mengonversi PDF...');
                const buf = await file.arrayBuffer();
                const pdf = await pdfjsLib.getDocument({ data: buf }).promise;
                let fullText = '';
                for (let p = 1; p <= pdf.numPages; p++) {
                    const page = await pdf.getPage(p);
                    const tc = await page.getTextContent();
                    fullText += tc.items.map(it => it.str + (it.hasEOL ? '\n' : ' ')).join('') + '\n\n';
                }
                const paket = parseTeksPdfKePaket(fullText, file.name, {
                    judul: document.getElementById('conv-judul')?.value?.trim(),
                    mapel: document.getElementById('conv-mapel')?.value?.trim(),
                    kelas: document.getElementById('conv-kelas')?.value,
                    durasi: parseInt(document.getElementById('conv-durasi')?.value || '60', 10),
                });
                const encoded = encodeEwbObject(paket);
                const outName = file.name.replace(/\.pdf$/i, '') + '.ewb';
                downloadBlobFile(encoded, outName, 'application/octet-stream');
                setConvStatus(`Berhasil! ${paket.soal.length} soal dikonversi ke ${outName}.`);
            } catch (err) {
                setConvStatus(err.message || 'Gagal mengonversi PDF ke .EWB.', true);
            }
        }

        function renderPaketKePdf(paket, outName, sertakanKunci = true) {
            if (!window.jspdf?.jsPDF) throw new Error('Library jsPDF gagal dimuat. Pastikan koneksi internet aktif.');
            const { jsPDF } = window.jspdf;
            const doc = new jsPDF({ unit: 'pt', format: 'a4' });
            const margin = 48;
            const maxW = doc.internal.pageSize.getWidth() - margin * 2;
            const pageH = doc.internal.pageSize.getHeight();
            let y = margin;

            const ensureSpace = (h = 20) => {
                if (y + h > pageH - margin) {
                    doc.addPage();
                    y = margin;
                }
            };
            const writeLines = (text, size = 10, bold = false, color = [31, 41, 55]) => {
                doc.setFont('helvetica', bold ? 'bold' : 'normal');
                doc.setFontSize(size);
                doc.setTextColor(...color);
                const lines = doc.splitTextToSize(String(text || ''), maxW);
                for (const l of lines) {
                    ensureSpace(size + 5);
                    doc.text(l, margin, y);
                    y += size + 4;
                }
            };

            const info = paket.info_ujian || {};
            writeLines(info.judul || 'Ujian Sekolah', 16, true, [17, 24, 39]);
            y += 4;
            writeLines(`Judul: ${info.judul || 'Ujian Sekolah'}`, 10);
            writeLines(`Mapel: ${info.mapel || 'Umum'} | Kelas: ${info.kelas || '5'} | Durasi: ${info.durasi || 60} menit`, 10);
            y += 6;
            doc.setDrawColor(203, 213, 225);
            doc.line(margin, y, margin + maxW, y);
            y += 16;

            const labelMap = { pg_tunggal: 'PG Tunggal', pg_kompleks: 'PG Kompleks', esai: 'Esai', praktik_media: 'Praktik Kamera/Mic' };
            for (const s of paket.soal || []) {
                const tipe = s.tipe || 'pg_tunggal';
                writeLines(`${s.nomor || 1}. [${labelMap[tipe] || tipe}] ${s.pertanyaan || ''}`, 11, true, [17, 24, 39]);
                if (s.gambar && /^data:image\/(png|jpeg|jpg);base64,/i.test(s.gambar)) {
                    try {
                        ensureSpace(130);
                        const fmt = /png/i.test(s.gambar) ? 'PNG' : 'JPEG';
                        doc.addImage(s.gambar, fmt, margin + 12, y, 180, 110);
                        y += 120;
                    } catch {}
                }
                if ((tipe === 'pg_tunggal' || tipe === 'pg_kompleks') && s.opsi) {
                    for (const k of ['A', 'B', 'C', 'D']) {
                        writeLines(`   ${k}. ${s.opsi[k] || ''}`, 10);
                    }
                    if (sertakanKunci) {
                        const kText = tipe === 'pg_tunggal' ? (s.kunci || '') : ((s.kunci_ganda || []).join(', '));
                        if (kText) writeLines(`   Kunci: ${kText}`, 9, false, [75, 85, 99]);
                    }
                } else if (tipe === 'esai') {
                    writeLines('   [Ruang Jawaban Esai]', 9, false, [107, 114, 128]);
                } else if (tipe === 'praktik_media') {
                    writeLines(`   [Soal Praktik: ${s.media_mode || 'video_audio'}]`, 9, false, [107, 114, 128]);
                }
                y += 8;
            }

            doc.save(outName);
        }

        async function konversiEwbKePdf() {
            const fileInput = document.getElementById('conv-ewb-input');
            const file = fileInput?.files?.[0];
            if (!file) return setConvStatus('Pilih file .ewb terlebih dahulu.', true);
            try {
                const raw = await file.text();
                const paket = decodeEwbString(raw);
                const sertakanKunci = !!document.getElementById('conv-sertakan-kunci')?.checked;
                const outName = file.name.replace(/\.(ewb|txt)$/i, '') + '.pdf';
                renderPaketKePdf(paket, outName, sertakanKunci);
                setConvStatus(`Berhasil! File ${outName} (${paket.soal.length} soal) siap diunduh.`);
            } catch (err) {
                setConvStatus(err.message || 'Gagal mengonversi .EWB ke PDF.', true);
            }
        }

        async function unduhPaketSebagaiPdf(url, judul) {
            try {
                const res = await fetch(url);
                if (!res.ok) throw new Error('Gagal mengunduh paket .ewb dari server.');
                const raw = await res.text();
                const paket = decodeEwbString(raw);
                const safeName = (judul || 'ujian').toLowerCase().replace(/[^a-z0-9_-]+/g, '_') + '.pdf';
                renderPaketKePdf(paket, safeName, true);
            } catch (err) {
                alert(err.message || 'Gagal mengekspor ke PDF.');
            }
        }
    </script>
    <script>
        (function initAutoTimezone() {
            try {
                const tz = Intl.DateTimeFormat().resolvedOptions().timeZone;
                if (tz) {
                    const match = document.cookie.match(/(?:^|;\s*)ewb_tz=([^;]+)/);
                    const current = match ? decodeURIComponent(match[1]) : '';
                    if (current !== tz) {
                        document.cookie = 'ewb_tz=' + encodeURIComponent(tz) + '; path=/; max-age=2592000; SameSite=Lax';
                    }
                }
                function updateLocalClock() {
                    const now = new Date();
                    const hhmm = now.toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit', hour12: false }).replace('.', ':');
                    const hhmmss = now.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false });
                    const tzShort = new Intl.DateTimeFormat('id-ID', { timeZoneName: 'short' })
                        .formatToParts(now).find(p => p.type === 'timeZoneName')?.value || tz || '';
                    const badge = document.getElementById('ewb-jam-lokal');
                    if (badge) badge.textContent = `Jam: ${hhmm} (${tzShort})`;
                    document.querySelectorAll('.ewb-jadwal-card').forEach(card => {
                        const m = card.dataset.mulai || '';
                        const sel = card.dataset.selesai || '';
                        const active = m && sel && hhmmss >= m && hhmmss < sel;
                        card.classList.toggle('border-blue-600', active);
                        card.classList.toggle('bg-blue-50', active);
                        card.classList.toggle('border-slate-200', !active);
                        card.classList.toggle('bg-slate-50', !active);
                    });
                }
                updateLocalClock();
                setInterval(updateLocalClock, 15000);
            } catch (e) {}
        })();
    </script>
</body>
</html>
