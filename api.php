<?php
date_default_timezone_set('Asia/Jakarta');
ob_start();                      // tahan teks liar (warning/spasi/BOM) agar JSON tidak rusak
ini_set('display_errors', '0');
const KODE_PETUGAS = 'petugas-2026'; // kode rahasia pendaftaran petugas, WAJIB diganti
const DEBUG = true;              // tampilkan penyebab error database; ubah ke false saat dipublikasikan
session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict']);
session_start();
header('Content-Type: application/json; charset=utf-8');
const AKTIF = "('Diajukan','Dipinjam','Menunggu Verifikasi')";
const KELUAR = "('Dipinjam','Menunggu Verifikasi')";
const AGT = "SELECT nim,nama,kelas,hp FROM anggota";
const KONDISI = ['Baik','Rusak Ringan','Perlu Perhatian'];
const TRX = "SELECT id,nim,nama,kode,nama_barang namaBarang,jumlah,tgl_pinjam tglPinjam,batas_kembali batasKembali,tgl_kembali tglKembali,kondisi_awal kondisiAwal,kondisi_akhir kondisiAkhir,catatan,status FROM transaksi";
const BRG = "SELECT b.kode,b.nama,k.nama kategori,b.kondisi,b.stok,b.lokasi FROM barang b JOIN kategori k ON k.id=b.kategori_id";

function out($data = null, $msg = null, $code = 200) {
    http_response_code($code);
    if (ob_get_length()) ob_clean();
    echo json_encode(['ok' => $code < 400, 'msg' => $msg, 'data' => $data]);
    exit;
}
function fail($msg, $code = 422) { out(null, $msg, $code); }
function q($sql, $p = []) { global $db; $s = $db->prepare($sql); $s->execute($p); return $s; }
function all($sql, $p = []) { return q($sql, $p)->fetchAll(); }
function one($sql, $p = []) { return q($sql, $p)->fetch() ?: null; }
function val($k, $wajib = false) {
    global $in;
    $v = trim((string)($in[$k] ?? ''));
    if ($wajib && $v === '') fail("Kolom $k wajib diisi.");
    return $v;
}
function tgl($s) {
    $d = DateTime::createFromFormat('!Y-m-d', $s);
    if (!$d || $d->format('Y-m-d') !== $s) fail('Format tanggal harus YYYY-MM-DD.');
    return $s;
}
function held($kode, $except = '') {
    return (int)q("SELECT COALESCE(SUM(jumlah),0) FROM transaksi WHERE kode=? AND id<>? AND status IN " . AKTIF, [$kode, $except])->fetchColumn();
}
function cekStok($b, $jumlah, $except = '') {
    $j = filter_var($jumlah, FILTER_VALIDATE_INT);
    if ($j === false || $j <= 0) fail('Jumlah harus bilangan bulat lebih dari 0.');
    $sisa = max(0, $b['stok'] - held($b['kode'], $except));
    if ($j > $sisa) fail("Jumlah melebihi stok tersedia ($sisa unit).");
    return $j;
}

try {
    // sesuaikan user/password MySQL Anda
    $db = new PDO('mysql:host=localhost;dbname=saranashare;charset=utf8mb4', 'root', '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $m = $_SERVER['REQUEST_METHOD'];
    $r = $_GET['r'] ?? '';
    $id = $_GET['id'] ?? '';
    $aksi = $_GET['aksi'] ?? '';
    $in = json_decode(file_get_contents('php://input'), true) ?: [];

    if ($m !== 'GET') {
        // wajib JSON (mencegah kiriman form dari situs lain)
        if ($m !== 'DELETE' && stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) fail('Gunakan Content-Type: application/json.', 415);
        // penulisan diantrekan supaya stok dan ID tidak bentrok
        if (q("SELECT GET_LOCK('saranashare',10)")->fetchColumn() != 1) fail('Server sibuk, coba lagi.', 503);
        $db->beginTransaction();
    }
    $msg = null;
    $data = null;

    $u = $_SESSION['u'] ?? null;
    $saya = ($u['role'] ?? '') === 'peminjam' ? $u['nim'] : null;
    if (!in_array($r, ['sesi', 'login', 'daftar', 'daftar-petugas', 'logout'], true)) {
        if (!$u) fail('Silakan login dulu.', 401);
        if ($saya !== null) { // batasan peminjam
            $boleh = in_array($r, ['semua', 'rekap'], true) || $r === 'transaksi'
                || ($m === 'GET' && in_array($r, ['barang', 'kategori'], true));
            if (!$boleh) fail('Khusus petugas.', 403);
            if ($r === 'transaksi') {
                if ($m === 'POST' && !in_array($aksi, ['', 'minta-kembali'], true)) fail('Khusus petugas.', 403);
                $_GET['nim'] = $in['nim'] = $saya;
                $in['langsung'] = false;
            }
        }
    }

    switch ($r) {
    case 'sesi':
        $data = $u;
        break;

    case 'login':
        if ($m !== 'POST') fail('Gunakan POST.', 405);
        $pass = (string)($in['password'] ?? '');
        if (($in['role'] ?? '') === 'petugas') {
            $a = one('SELECT * FROM petugas WHERE username=?', [val('username', true)]);
            $ok = $a && password_verify($pass, $a['pass_hash']);
            $sesi = $ok ? ['role' => 'petugas', 'username' => $a['username'], 'nama' => $a['nama']] : null;
        } else {
            $a = one('SELECT * FROM anggota WHERE nim=?', [val('nim', true)]);
            // akun buatan petugas: password awal = NIM
            $ok = $a && ($a['pass_hash'] ? password_verify($pass, $a['pass_hash']) : $pass === $a['nim']);
            $sesi = $ok ? ['role' => 'peminjam', 'nim' => $a['nim'], 'nama' => $a['nama']] : null;
        }
        if (!$sesi) fail('Akun atau password salah.', 401);
        session_regenerate_id(true);
        $data = $_SESSION['u'] = $sesi;
        break;

    case 'daftar':
        if ($m !== 'POST') fail('Gunakan POST.', 405);
        $pass = (string)($in['password'] ?? '');
        if (strlen($pass) < 6) fail('Password minimal 6 karakter.');
        $hp = val('hp');
        if ($hp !== '' && !preg_match('/^\+?[0-9]{8,15}$/', $hp)) fail('No. HP hanya angka (8-15 digit).');
        if (one('SELECT nim FROM anggota WHERE nim=?', [val('nim', true)])) fail('NIM/NIP ini sudah terdaftar. Silakan masuk.', 409);
        q('INSERT INTO anggota (nim,nama,kelas,hp,pass_hash) VALUES (?,?,?,?,?)',
            [val('nim', true), val('nama', true), val('kelas'), $hp, password_hash($pass, PASSWORD_DEFAULT)]);
        break;

    case 'daftar-petugas':
        if ($m !== 'POST') fail('Gunakan POST.', 405);
        if (!hash_equals(KODE_PETUGAS, (string)($in['kode'] ?? ''))) { usleep(700000); fail('Kode pendaftaran petugas salah.', 403); }
        $user = val('username', true);
        if (!preg_match('/^[A-Za-z0-9_.]{3,30}$/', $user)) fail('Username 3-30 karakter: huruf, angka, titik, atau garis bawah.');
        if (strlen((string)($in['password'] ?? '')) < 6) fail('Password minimal 6 karakter.');
        if (one('SELECT username FROM petugas WHERE username=?', [$user])) fail('Username sudah dipakai.', 409);
        q('INSERT INTO petugas (username,nama,pass_hash) VALUES (?,?,?)', [$user, val('nama', true), password_hash($in['password'], PASSWORD_DEFAULT)]);
        break;

    case 'logout':
        if ($m !== 'POST') fail('Gunakan POST.', 405);
        $_SESSION = [];
        session_destroy();
        break;

    case 'semua':
        $data = [
            'kategori' => all('SELECT * FROM kategori ORDER BY id'),
            'barang' => all(BRG . ' ORDER BY b.kode'),
            'anggota' => all(AGT . ' ORDER BY nim'),
            'transaksi' => all(TRX . ' ORDER BY id'),
        ];
        if ($saya !== null) {
            $data['anggota'] = all(AGT . ' WHERE nim=?', [$saya]);
            // pinjaman orang lain disamarkan, hanya untuk hitung stok
            $data['transaksi'] = array_merge(
                all(TRX . ' WHERE nim=? ORDER BY id', [$saya]),
                all("SELECT '' id,'' nim,'' nama,kode,jumlah,status FROM transaksi WHERE nim<>? AND status IN " . AKTIF, [$saya]));
        }
        break;

    case 'kategori':
        if ($m === 'GET') { $data = all('SELECT * FROM kategori ORDER BY id'); break; }
        if ($m !== 'POST' && !one('SELECT id FROM kategori WHERE id=?', [$id])) fail('Kategori tidak ditemukan.', 404);
        if ($m === 'POST') q('INSERT INTO kategori VALUES (?,?,?)', [val('id', true), val('nama', true), val('ket')]);
        elseif ($m === 'PUT') q('UPDATE kategori SET nama=?,ket=? WHERE id=?', [val('nama', true), val('ket'), $id]);
        elseif ($m === 'DELETE') q('DELETE FROM kategori WHERE id=?', [$id]);
        break;

    case 'barang':
        if ($m === 'GET') {
            $cari = '%' . ($_GET['q'] ?? '') . '%';
            $data = all(BRG . ' WHERE CONCAT_WS(" ",b.kode,b.nama,k.nama,b.lokasi) LIKE ? ORDER BY b.kode', [$cari]);
            break;
        }
        if ($m !== 'POST' && !one('SELECT kode FROM barang WHERE kode=?', [$id])) fail('Barang tidak ditemukan.', 404);
        if ($m === 'DELETE') {
            if (held($id)) fail('Barang masih diajukan/dipinjam.');
            q('DELETE FROM barang WHERE kode=?', [$id]);
            break;
        }
        $kat = one('SELECT id FROM kategori WHERE nama=?', [val('kategori', true)]) ?? fail('Kategori tidak ditemukan.');
        $stok = filter_var($in['stok'] ?? null, FILTER_VALIDATE_INT);
        if ($stok === false || $stok < 0) fail('Stok harus bilangan bulat 0 atau lebih.');
        if (!in_array(val('kondisi'), KONDISI, true)) fail('Kondisi tidak valid.');
        $p = [val('nama', true), $kat['id'], val('kondisi'), $stok, val('lokasi')];
        if ($m === 'POST') q('INSERT INTO barang (nama,kategori_id,kondisi,stok,lokasi,kode) VALUES (?,?,?,?,?,?)', [...$p, val('kode', true)]);
        elseif ($m === 'PUT') {
            if ($stok < held($id)) fail('Stok tidak boleh kurang dari yang sedang diajukan/dipinjam.');
            q('UPDATE barang SET nama=?,kategori_id=?,kondisi=?,stok=?,lokasi=? WHERE kode=?', [...$p, $id]);
        }
        break;

    case 'anggota':
        if ($m === 'GET') {
            $cari = '%' . ($_GET['q'] ?? '') . '%';
            $data = $id !== '' ? one(AGT . ' WHERE nim=?', [$id])
                : all(AGT . ' WHERE CONCAT_WS(" ",nim,nama,kelas) LIKE ? ORDER BY nama', [$cari]);
            break;
        }
        if ($m !== 'POST' && !one('SELECT nim FROM anggota WHERE nim=?', [$id])) fail('Peminjam tidak ditemukan.', 404);
        if ($m === 'DELETE') {
            if (one('SELECT id FROM transaksi WHERE nim=? AND status IN ' . AKTIF, [$id])) fail('Peminjam masih punya pinjaman aktif.');
            q('DELETE FROM anggota WHERE nim=?', [$id]);
            break;
        }
        $hp = val('hp');
        if ($hp !== '' && !preg_match('/^\+?[0-9]{8,15}$/', $hp)) fail('No. HP hanya angka (8-15 digit).');
        $p = [val('nama', true), val('kelas'), $hp];
        if ($m === 'POST' && one('SELECT nim FROM anggota WHERE nim=?', [val('nim', true)])) fail('NIM/NIP ini sudah terdaftar.', 409);
        if ($m === 'POST') q('INSERT INTO anggota (nama,kelas,hp,nim) VALUES (?,?,?,?)', [...$p, val('nim', true)]);
        elseif ($m === 'PUT') {
            q('UPDATE anggota SET nama=?,kelas=?,hp=? WHERE nim=?', [...$p, $id]);
            q('UPDATE transaksi SET nama=? WHERE nim=?', [$p[0], $id]);
        }
        break;

    case 'transaksi':
        if ($m === 'GET') {
            // filter: q, status, nim, kode, dari, sampai, terlambat=1
            $w = ['1=1'];
            $p = [];
            if ($id !== '') { $w[] = 'id=?'; $p[] = $id; }
            if (!empty($_GET['q'])) { $w[] = 'CONCAT_WS(" ",id,nim,nama,kode,nama_barang) LIKE ?'; $p[] = '%' . $_GET['q'] . '%'; }
            foreach (['status' => 'status=?', 'nim' => 'nim=?', 'kode' => 'kode=?', 'dari' => 'tgl_pinjam>=?', 'sampai' => 'tgl_pinjam<=?'] as $k => $sql)
                if (!empty($_GET[$k])) { $w[] = $sql; $p[] = $_GET[$k]; }
            if (!empty($_GET['terlambat'])) { $w[] = 'batas_kembali<? AND status IN ' . KELUAR; $p[] = date('Y-m-d'); }
            $data = all(TRX . ' WHERE ' . implode(' AND ', $w) . ' ORDER BY tgl_pinjam DESC,id DESC', $p);
            break;
        }
        if ($m === 'POST' && $aksi === '') {
            $a = one('SELECT * FROM anggota WHERE nim=?', [val('nim', true)]) ?? fail('Peminjam tidak ditemukan.');
            $b = one('SELECT * FROM barang WHERE kode=?', [val('kode', true)]) ?? fail('Barang tidak ditemukan.');
            if ($b['kondisi'] === 'Perlu Perhatian') fail('Barang belum bisa dipinjam.');
            $j = cekStok($b, $in['jumlah'] ?? null);
            $mulai = tgl(val('tglPinjam', true));
            $batas = tgl(val('batasKembali', true));
            $langsung = !empty($in['langsung']);
            if (!$langsung && $mulai < date('Y-m-d')) fail('Tanggal pinjam tidak boleh sebelum hari ini.');
            if ($batas < $mulai) fail('Batas kembali tidak boleh sebelum tanggal pinjam.');
            $pre = 'TRX-' . date('Y') . '-';
            $n = (int)q('SELECT COALESCE(MAX(CAST(SUBSTRING(id,10) AS UNSIGNED)),0) FROM transaksi WHERE id LIKE ?', ["$pre%"])->fetchColumn();
            $id = $pre . str_pad($n + 1, 3, '0', STR_PAD_LEFT);
            q('INSERT INTO transaksi (id,nim,nama,kode,nama_barang,jumlah,tgl_pinjam,batas_kembali,kondisi_awal,status) VALUES (?,?,?,?,?,?,?,?,?,?)',
                [$id, $a['nim'], $a['nama'], $b['kode'], $b['nama'], $j, $mulai, $batas, $b['kondisi'], $langsung ? 'Dipinjam' : 'Diajukan']);
            $data = one(TRX . ' WHERE id=?', [$id]);
            break;
        }
        $t = one('SELECT * FROM transaksi WHERE id=?', [$id]) ?? fail('Transaksi tidak ditemukan.', 404);
        if ($saya !== null && $t['nim'] !== $saya) fail('Ini bukan pinjaman Anda.', 403);
        if ($saya !== null && $m === 'PUT' && $t['status'] !== 'Diajukan') fail('Pengajuan sudah diproses petugas.', 403);
        $b = one('SELECT * FROM barang WHERE kode=?', [$t['kode']]);
        $harus = function (...$s) use ($t) { if (!in_array($t['status'], $s, true)) fail("Tidak bisa diproses, status saat ini: {$t['status']}."); };
        $set = fn($s, $note = null) => q('UPDATE transaksi SET status=?,catatan=COALESCE(?,catatan) WHERE id=?', [$s, $note, $id]);
        if ($m === 'PUT') {
            $harus('Diajukan', 'Dipinjam');
            if (!$b) fail('Barang tidak ditemukan.');
            $j = cekStok($b, $in['jumlah'] ?? null, $id);
            $batas = tgl(val('batasKembali', true));
            if ($batas < $t['tgl_pinjam']) fail('Batas kembali tidak boleh sebelum tanggal pinjam.');
            q('UPDATE transaksi SET jumlah=?,batas_kembali=? WHERE id=?', [$j, $batas, $id]);
        } elseif ($m === 'DELETE') {
            $harus('Diajukan');
            if (($_GET['nim'] ?? '') !== $t['nim']) fail('Ini bukan pengajuan Anda.', 403);
            q('DELETE FROM transaksi WHERE id=?', [$id]);
        } elseif ($aksi === 'setujui') {
            $harus('Diajukan');
            if (!$b || $b['kondisi'] === 'Perlu Perhatian') fail('Barang tidak bisa dipinjamkan.');
            q("UPDATE transaksi SET status='Dipinjam',kondisi_awal=? WHERE id=?", [$b['kondisi'], $id]);
        } elseif ($aksi === 'tolak') {
            $harus('Diajukan'); $set('Ditolak', val('alasan'));
        } elseif ($aksi === 'batalkan') {
            $harus('Diajukan', 'Dipinjam', 'Menunggu Verifikasi'); $set('Dibatalkan');
        } elseif ($aksi === 'minta-kembali') {
            $harus('Dipinjam');
            if (val('nim') !== $t['nim']) fail('Ini bukan pinjaman Anda.', 403);
            $set('Menunggu Verifikasi');
        } elseif ($aksi === 'kembalikan') {
            $harus('Dipinjam', 'Menunggu Verifikasi');
            $akhir = val('kondisiAkhir', true);
            if (!in_array($akhir, KONDISI, true)) fail('Kondisi tidak valid.');
            q("UPDATE transaksi SET status='Dikembalikan',tgl_kembali=?,kondisi_akhir=?,catatan=? WHERE id=?",
                [date('Y-m-d'), $akhir, val('catatan') ?: $t['catatan'], $id]);
            $msg = 'Barang dikembalikan, stok bertambah.';
            if ($b && array_search($akhir, KONDISI) > array_search($b['kondisi'], KONDISI)) {
                q('UPDATE barang SET kondisi=? WHERE kode=?', [$akhir, $b['kode']]);
                $msg .= " Kondisi barang diperbarui menjadi \"$akhir\".";
            }
        } else fail('Aksi tidak dikenal.', 404);
        $data = one(TRX . ' WHERE id=?', [$id]);
        break;

    case 'laporan': // jenis=transaksi|barang|peminjam|bulanan|terlambat
        if ($m !== 'GET') fail('Gunakan GET.', 405);
        $jenis = $_GET['jenis'] ?? 'transaksi';
        if ($jenis === 'transaksi') {
            // filter: q, status, nim, kode, dari, sampai (tgl pinjam), pelanggaran=1
            $w = ['1=1'];
            $p = [];
            if (!empty($_GET['q'])) { $w[] = 'CONCAT_WS(" ",id,nim,nama,kode,nama_barang) LIKE ?'; $p[] = '%' . $_GET['q'] . '%'; }
            foreach (['status' => 'status=?', 'nim' => 'nim=?', 'kode' => 'kode=?', 'dari' => 'tgl_pinjam>=?', 'sampai' => 'tgl_pinjam<=?'] as $k => $sql)
                if (!empty($_GET[$k])) { $w[] = $sql; $p[] = $_GET[$k]; }
            if (!empty($_GET['pelanggaran'])) $w[] = 'pelanggaran=1';
            $data = all('SELECT id,nim,nama,kode,nama_barang namaBarang,jumlah,tgl_pinjam tglPinjam,batas_kembali batasKembali,tgl_kembali tglKembali,kondisi_awal kondisiAwal,kondisi_akhir kondisiAkhir,catatan,status,hari_terlambat hariTerlambat,pelanggaran FROM v_laporan_transaksi WHERE ' . implode(' AND ', $w) . ' ORDER BY tgl_pinjam DESC,id DESC', $p);
        } else {
            $v = ['barang' => ['v_rekap_barang', 'kode'], 'peminjam' => ['v_rekap_peminjam', 'nim'],
                  'bulanan' => ['v_rekap_bulanan', 'periode DESC'], 'terlambat' => ['v_barang_terlambat', 'hari_terlambat DESC']][$jenis]
                ?? fail('Jenis laporan tidak dikenal.');
            $data = all("SELECT * FROM {$v[0]} ORDER BY {$v[1]}");
        }
        break;

    case 'rekap':
        $barang = all("SELECT b.kode,b.nama,b.kondisi,b.stok,
            COALESCE(SUM(IF(t.status IN " . KELUAR . ",t.jumlah,0)),0)+0 dipinjam,
            COALESCE(SUM(IF(t.status='Diajukan',t.jumlah,0)),0)+0 diajukan,
            COALESCE(SUM(t.status IN ('Dipinjam','Menunggu Verifikasi','Dikembalikan')),0)+0 totalKali
            FROM barang b LEFT JOIN transaksi t ON t.kode=b.kode GROUP BY b.kode,b.nama,b.kondisi,b.stok ORDER BY b.kode");
        foreach ($barang as &$x) {
            foreach (['dipinjam','diajukan','totalKali'] as $k) $x[$k] = (int)$x[$k];
            $x['tersedia'] = max(0, $x['stok'] - $x['dipinjam'] - $x['diajukan']);
            $x['bisaDipinjam'] = $x['tersedia'] > 0 && $x['kondisi'] !== 'Perlu Perhatian';
        }
        unset($x);
        $data = [
            'ringkasan' => one("SELECT COUNT(*) totalTransaksi,
                COALESCE(SUM(IF(status IN " . KELUAR . ",jumlah,0)),0)+0 unitDipinjam,
                COALESCE(SUM(status IN " . KELUAR . " AND batas_kembali<?),0)+0 terlambat,
                COALESCE(SUM(kondisi_akhir<>'Baik'),0)+0 kembaliTidakBaik FROM transaksi", [date('Y-m-d')]),
            'barang' => $barang,
            'peminjam' => all("SELECT nim,MAX(nama) nama,COUNT(*) totalTransaksi,SUM(IF(status IN " . KELUAR . ",jumlah,0))+0 unitDipinjam FROM transaksi GROUP BY nim"),
        ];
        if ($saya !== null) $data = ['barang' => $barang];
        break;

    default:
        fail('Endpoint tidak ditemukan.', 404);
    }
    if ($db->inTransaction()) $db->commit();
    out($data, $msg);
} catch (PDOException $e) {
    error_log($e->getMessage());
    if ($e->getCode() === '23000') fail('Data duplikat atau masih dipakai data lain.', 409);
    fail('Kesalahan database' . (DEBUG ? ': ' . $e->getMessage() : '. Cek log server.'), 500);
} catch (Throwable $e) {
    error_log($e->getMessage());
    fail('Kesalahan server' . (DEBUG ? ': ' . $e->getMessage() : '.'), 500);
}
