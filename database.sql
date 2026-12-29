CREATE DATABASE IF NOT EXISTS saranashare CHARACTER SET utf8mb4;
USE saranashare;
DROP TABLE IF EXISTS transaksi, barang, anggota, kategori, petugas;
CREATE TABLE kategori (id VARCHAR(20) PRIMARY KEY, nama VARCHAR(100) NOT NULL UNIQUE, ket VARCHAR(255) NOT NULL DEFAULT '') ENGINE=InnoDB;
CREATE TABLE barang (
  kode VARCHAR(20) PRIMARY KEY, nama VARCHAR(150) NOT NULL, kategori_id VARCHAR(20) NOT NULL,
  kondisi ENUM('Baik','Rusak Ringan','Perlu Perhatian') NOT NULL DEFAULT 'Baik',
  stok INT UNSIGNED NOT NULL DEFAULT 0, lokasi VARCHAR(100) NOT NULL DEFAULT '',
  FOREIGN KEY (kategori_id) REFERENCES kategori(id)) ENGINE=InnoDB;
CREATE TABLE anggota (nim VARCHAR(30) PRIMARY KEY, nama VARCHAR(150) NOT NULL, kelas VARCHAR(100) NOT NULL DEFAULT '', hp VARCHAR(20) NOT NULL DEFAULT '', pass_hash VARCHAR(255) NULL) ENGINE=InnoDB;
-- tanpa FK ke barang/anggota: riwayat tetap ada walau data master dihapus
CREATE TABLE transaksi (
  id VARCHAR(20) PRIMARY KEY, nim VARCHAR(30) NOT NULL, nama VARCHAR(150) NOT NULL,
  kode VARCHAR(20) NOT NULL, nama_barang VARCHAR(150) NOT NULL, jumlah INT UNSIGNED NOT NULL,
  tgl_pinjam DATE NOT NULL, batas_kembali DATE NOT NULL, tgl_kembali DATE NULL,
  kondisi_awal VARCHAR(20) NOT NULL, kondisi_akhir VARCHAR(20) NULL, catatan VARCHAR(500) NOT NULL DEFAULT '',
  status ENUM('Diajukan','Dipinjam','Menunggu Verifikasi','Dikembalikan','Ditolak','Dibatalkan') NOT NULL,
  INDEX (status), INDEX (kode), INDEX (nim)) ENGINE=InnoDB;

INSERT INTO kategori VALUES ('KAT-01','Elektronik','Perangkat elektronik & komputer'),('KAT-02','Alat Tulis','Perlengkapan tulis & presentasi'),('KAT-03','Perabotan','Meja, kursi, dan perabot lain');
INSERT INTO barang VALUES ('A001','Laptop Dell XPS 13','KAT-01','Baik',15,'Gudang A'),('A002','Proyektor Epson EB-X400','KAT-01','Baik',5,'Lab Multimedia'),('A003','Spidol Whiteboard (Box)','KAT-02','Baik',30,'Gudang B'),('A004','Kursi Lipat','KAT-03','Baik',20,'Gudang B'),('A005','Kamera DSLR Canon 200D','KAT-01','Rusak Ringan',3,'Lab Multimedia');
INSERT INTO anggota (nim,nama,kelas,hp) VALUES ('3312401001','Ahmad Dahlan','IF Pagi A','081234567890'),('3312401002','Siti Aminah','IF Pagi A','081234567891'),('3312401003','Budi Santoso','IF Pagi B','081234567892');
CREATE TABLE petugas (username VARCHAR(50) PRIMARY KEY, nama VARCHAR(100) NOT NULL, pass_hash VARCHAR(255) NOT NULL) ENGINE=InnoDB;
INSERT INTO petugas VALUES ('petugas','Petugas Barang','$2y$10$mb6X0dNljEXBSuD..giq6OrBXRdjecc7SRxa7v/k9z5GFi/SWuo9a');

-- ================= VIEW REKAP & LAPORAN =================
-- Tidak menyimpan data sendiri: selalu dihitung dari tabel transaksi, barang, anggota.

-- Laporan audit: tiap transaksi + hari terlambat + penanda pelanggaran
CREATE OR REPLACE VIEW v_laporan_transaksi AS
SELECT x.*, (x.hari_terlambat > 0 OR x.kondisi_memburuk = 1) AS pelanggaran
FROM (
  SELECT t.id, t.nim, t.nama, t.kode, t.nama_barang, t.jumlah, t.tgl_pinjam, t.batas_kembali,
    t.tgl_kembali, t.kondisi_awal, t.kondisi_akhir, t.catatan, t.status,
    CASE WHEN t.status = 'Dikembalikan' THEN GREATEST(DATEDIFF(t.tgl_kembali, t.batas_kembali), 0)
         WHEN t.status IN ('Dipinjam','Menunggu Verifikasi') THEN GREATEST(DATEDIFF(CURDATE(), t.batas_kembali), 0)
         ELSE 0 END AS hari_terlambat,
    CASE WHEN t.kondisi_akhir IS NOT NULL
          AND FIELD(t.kondisi_akhir,'Baik','Rusak Ringan','Perlu Perhatian') > FIELD(t.kondisi_awal,'Baik','Rusak Ringan','Perlu Perhatian')
         THEN 1 ELSE 0 END AS kondisi_memburuk
  FROM transaksi t
) x;

-- Rekap barang dipinjam + ketersediaan stok
CREATE OR REPLACE VIEW v_rekap_barang AS
SELECT b.kode, b.nama, k.nama AS kategori, b.kondisi, b.lokasi, b.stok,
  COALESCE(x.dipinjam, 0) AS dipinjam,
  COALESCE(x.diajukan, 0) AS diajukan,
  GREATEST(CAST(b.stok AS SIGNED) - COALESCE(x.dipinjam, 0) - COALESCE(x.diajukan, 0), 0) AS tersedia,
  COALESCE(x.total_kali, 0) AS total_kali,
  (b.kondisi <> 'Perlu Perhatian'
   AND CAST(b.stok AS SIGNED) - COALESCE(x.dipinjam, 0) - COALESCE(x.diajukan, 0) > 0) AS bisa_dipinjam
FROM barang b
JOIN kategori k ON k.id = b.kategori_id
LEFT JOIN (
  SELECT kode,
    CAST(SUM(CASE WHEN status IN ('Dipinjam','Menunggu Verifikasi') THEN jumlah ELSE 0 END) AS SIGNED) AS dipinjam,
    CAST(SUM(CASE WHEN status = 'Diajukan' THEN jumlah ELSE 0 END) AS SIGNED) AS diajukan,
    CAST(SUM(CASE WHEN status IN ('Dipinjam','Menunggu Verifikasi','Dikembalikan') THEN 1 ELSE 0 END) AS SIGNED) AS total_kali
  FROM transaksi GROUP BY kode
) x ON x.kode = b.kode;

-- Rekap per peminjam
CREATE OR REPLACE VIEW v_rekap_peminjam AS
SELECT a.nim, a.nama, a.kelas, a.hp,
  CAST(COALESCE(SUM(CASE WHEN l.status IN ('Dipinjam','Menunggu Verifikasi','Dikembalikan') THEN 1 ELSE 0 END), 0) AS SIGNED) AS total_pinjam,
  CAST(COALESCE(SUM(CASE WHEN l.status IN ('Dipinjam','Menunggu Verifikasi') THEN 1 ELSE 0 END), 0) AS SIGNED) AS pinjaman_aktif,
  CAST(COALESCE(SUM(CASE WHEN l.status IN ('Dipinjam','Menunggu Verifikasi') THEN l.jumlah ELSE 0 END), 0) AS SIGNED) AS unit_dipinjam,
  CAST(COALESCE(SUM(l.pelanggaran), 0) AS SIGNED) AS total_pelanggaran
FROM anggota a
LEFT JOIN v_laporan_transaksi l ON l.nim = a.nim
GROUP BY a.nim, a.nama, a.kelas, a.hp;

-- Rekap bulanan (berdasarkan tanggal pinjam)
CREATE OR REPLACE VIEW v_rekap_bulanan AS
SELECT DATE_FORMAT(tgl_pinjam, '%Y-%m') AS periode,
  COUNT(*) AS total_transaksi,
  CAST(SUM(CASE WHEN status IN ('Dipinjam','Menunggu Verifikasi','Dikembalikan') THEN jumlah ELSE 0 END) AS SIGNED) AS total_unit,
  CAST(SUM(CASE WHEN status = 'Dikembalikan' THEN 1 ELSE 0 END) AS SIGNED) AS dikembalikan,
  CAST(SUM(CASE WHEN status IN ('Dipinjam','Menunggu Verifikasi') THEN 1 ELSE 0 END) AS SIGNED) AS masih_dipinjam,
  CAST(SUM(CASE WHEN status IN ('Ditolak','Dibatalkan') THEN 1 ELSE 0 END) AS SIGNED) AS ditolak_dibatalkan,
  CAST(SUM(pelanggaran) AS SIGNED) AS pelanggaran
FROM v_laporan_transaksi
GROUP BY DATE_FORMAT(tgl_pinjam, '%Y-%m');

-- Pinjaman yang sedang terlambat
CREATE OR REPLACE VIEW v_barang_terlambat AS
SELECT id, nim, nama, kode, nama_barang, jumlah, tgl_pinjam, batas_kembali, status, hari_terlambat
FROM v_laporan_transaksi
WHERE status IN ('Dipinjam','Menunggu Verifikasi') AND hari_terlambat > 0;
