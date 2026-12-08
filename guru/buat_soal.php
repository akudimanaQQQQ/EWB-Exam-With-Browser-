<?php
// Proses jika tombol "Simpan & Download File .EWB" ditekan
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['generate_ewb'])) {
    $judulUjian = trim($_POST['judul_ujian'] ?? 'Ujian Sekolah');
    $mapel      = trim($_POST['mapel'] ?? 'Umum');
    $durasi     = (int)($_POST['durasi'] ?? 60);
    $kunciRahasia = "EWB_SD_2026_SECURE"; // Kunci sederhana untuk mengacak isi file

    $daftarSoal = [];
    $pertanyaanList = $_POST['pertanyaan'] ?? [];
    $opsiAList      = $_POST['opsi_a'] ?? [];
    $opsiBList      = $_POST['opsi_b'] ?? [];
    $opsiCList      = $_POST['opsi_c'] ?? [];
    $opsiDList      = $_POST['opsi_d'] ?? [];
    $kunciList      = $_POST['kunci'] ?? [];

    for ($i = 0; $i < count($pertanyaanList); $i++) {
        if (trim($pertanyaanList[$i]) === '') continue;

        // Proses gambar soal jika guru mengunggah gambar
        $gambarBase64 = null;
        if (isset($_FILES['gambar']['tmp_name'][$i]) && $_FILES['gambar']['error'][$i] === UPLOAD_ERR_OK) {
            $tmpPath  = $_FILES['gambar']['tmp_name'][$i];
            $mimeType = mime_content_type($tmpPath);
            $imgData  = file_get_contents($tmpPath);
            $gambarBase64 = 'data:' . $mimeType . ';base64,' . base64_encode($imgData);
        }

        $daftarSoal[] = [
            'nomor'      => count($daftarSoal) + 1,
            'pertanyaan' => htmlspecialchars($pertanyaanList[$i], ENT_QUOTES, 'UTF-8'),
            'gambar'     => $gambarBase64,
            'opsi'       => [
                'A' => htmlspecialchars($opsiAList[$i] ?? '', ENT_QUOTES, 'UTF-8'),
                'B' => htmlspecialchars($opsiBList[$i] ?? '', ENT_QUOTES, 'UTF-8'),
                'C' => htmlspecialchars($opsiCList[$i] ?? '', ENT_QUOTES, 'UTF-8'),
                'D' => htmlspecialchars($opsiDList[$i] ?? '', ENT_QUOTES, 'UTF-8'),
            ],
            'kunci'      => $kunciList[$i] ?? 'A'
        ];
    }

    // Susun struktur utama paket soal EWB
    $paketEWB = [
        'app'        => 'EWB-Exam-With-Browser',
        'versi'      => '1.0',
        'dibuat_pada'=> date('Y-m-d H:i:s'),
        'info_ujian' => [
            'judul'  => htmlspecialchars($judulUjian, ENT_QUOTES, 'UTF-8'),
            'mapel'  => htmlspecialchars($mapel, ENT_QUOTES, 'UTF-8'),
            'durasi' => $durasi
        ],
        'soal'       => $daftarSoal
    ];

    // Ubah ke JSON, lalu samarkan agar tidak bisa dibaca langsung lewat Notepad
    $jsonString = json_encode($paketEWB, JSON_UNESCAPED_UNICODE);
    $encoded    = base64_encode($kunciRahasia . '::' . base64_encode($jsonString));

    // Buat nama file aman dari judul ujian
    $namaFile = preg_replace('/[^a-zA-Z0-9_-]/', '_', strtolower($judulUjian)) . '.ewb';

    // Paksa browser mengunduh file .ewb
    header('Content-Description: File Transfer');
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $namaFile . '"');
    header('Content-Length: ' . strlen($encoded));
    echo $encoded;
    exit;
}
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pembuat Paket Soal (.EWB) - Guru</title>
    <style>
        * { box-sizing: border-box; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
        body { background-color: #f0f4f8; margin: 0; padding: 20px; color: #1e293b; }
        .container { max-width: 850px; margin: 0 auto; background: #ffffff; padding: 30px; border-radius: 12px; box-shadow: 0 4px 12px rgba(0,0,0,0.08); }
        h1 { margin-top: 0; color: #0f172a; font-size: 24px; border-bottom: 2px solid #e2e8f0; padding-bottom: 12px; }
        .grid-info { display: grid; grid-template-columns: 2fr 1fr 1fr; gap: 15px; margin-bottom: 25px; }
        label { display: block; font-weight: 600; margin-bottom: 6px; font-size: 14px; }
        input[type="text"], input[type="number"], textarea, select {
            width: 100%; padding: 10px 12px; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 15px;
        }
        .soal-card {
            background: #f8fafc; border: 2px solid #e2e8f0; border-radius: 10px; padding: 20px; margin-bottom: 20px; position: relative;
        }
        .soal-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px; }
        .badge-nomor { background: #2563eb; color: white; padding: 4px 12px; border-radius: 20px; font-weight: bold; font-size: 14px; }
        .opsi-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-top: 12px; }
        .btn {
            padding: 12px 20px; border: none; border-radius: 8px; font-size: 15px; font-weight: 600; cursor: pointer; transition: 0.2s;
        }
        .btn-tambah { background: #0ea5e9; color: white; width: 100%; margin-bottom: 20px; }
        .btn-tambah:hover { background: #0284c7; }
        .btn-simpan { background: #16a34a; color: white; width: 100%; font-size: 17px; padding: 15px; }
        .btn-simpan:hover { background: #15803d; }
        .btn-hapus { background: #ef4444; color: white; padding: 6px 12px; font-size: 13px; border-radius: 6px; border: none; cursor: pointer; }
        .file-box { margin: 12px 0; background: #fff; padding: 10px; border: 1px dashed #94a3b8; border-radius: 8px; }
    </style>
</head>
<body>

<div class="container">
    <h1>📝 Buat Paket Soal Ujian (.EWB)</h1>
    
    <form method="POST" enctype="multipart/form-data">
        <!-- Informasi Umum Ujian -->
        <div class="grid-info">
            <div>
                <label>Judul Ujian</label>
                <input type="text" name="judul_ujian" placeholder="Contoh: Ulangan Harian Matematika" required>
            </div>
            <div>
                <label>Mata Pelajaran</label>
                <input type="text" name="mapel" placeholder="Contoh: Matematika" required>
            </div>
            <div>
                <label>Durasi (Menit)</label>
                <input type="number" name="durasi" value="60" min="5" max="300" required>
            </div>
        </div>

        <!-- Wadah Daftar Soal Dinamis -->
        <div id="wadah-soal"></div>

        <button type="button" class="btn btn-tambah" onclick="tambahSoal()">+ Tambah Pertanyaan Baru</button>
        <button type="submit" name="generate_ewb" class="btn btn-simpan">💾 Simpan & Download File (.EWB)</button>
    </form>
</div>

<script>
    let jumlahSoal = 0;

    function tambahSoal() {
        jumlahSoal++;
        const wadah = document.getElementById('wadah-soal');

        const card = document.createElement('div');
        card.className = 'soal-card';
        card.innerHTML = `
            <div class="soal-header">
                <span class="badge-nomor">Soal #${jumlahSoal}</span>
                ${jumlahSoal > 1 ? `<button type="button" class="btn-hapus" onclick="hapusSoal(this)">Hapus Soal</button>` : ''}
            </div>
            
            <label>Pertanyaan:</label>
            <textarea name="pertanyaan[]" rows="3" placeholder="Tulis pertanyaan untuk siswa di sini..." required></textarea>

            <div class="file-box">
                <label>Gambar Pendukung (Opsional - Cocok untuk soal SD):</label>
                <input type="file" name="gambar[]" accept="image/png, image/jpeg, image/webp">
            </div>

            <div class="opsi-grid">
                <div>
                    <label>Pilihan A</label>
                    <input type="text" name="opsi_a[]" placeholder="Jawaban A" required>
                </div>
                <div>
                    <label>Pilihan B</label>
                    <input type="text" name="opsi_b[]" placeholder="Jawaban B" required>
                </div>
                <div>
                    <label>Pilihan C</label>
                    <input type="text" name="opsi_c[]" placeholder="Jawaban C" required>
                </div>
                <div>
                    <label>Pilihan D</label>
                    <input type="text" name="opsi_d[]" placeholder="Jawaban D" required>
                </div>
            </div>

            <div style="margin-top: 12px;">
                <label>Kunci Jawaban Benar:</label>
                <select name="kunci[]">
                    <option value="A">Pilihan A</option>
                    <option value="B">Pilihan B</option>
                    <option value="C">Pilihan C</option>
                    <option value="D">Pilihan D</option>
                </select>
            </div>
        `;

        wadah.appendChild(card);
        perbaruiNomor();
    }

    function hapusSoal(tombol) {
        tombol.closest('.soal-card').remove();
        perbaruiNomor();
    }

    function perbaruiNomor() {
        const semuaBadge = document.querySelectorAll('.badge-nomor');
        semuaBadge.forEach((badge, index) => {
            badge.textContent = `Soal #${index + 1}`;
        });
    }

    // Otomatis tampilkan 1 soal pertama saat halaman dibuka
    window.onload = tambahSoal;
</script>

</body>
</html>
