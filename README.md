# aplikasi-peminjaman-barang-dan-peralatan-kelas-saranashare

Backend PHP 8 + MySQL.

## Cara menjalankan
1. Salin folder ini ke `htdocs/saranashare` (XAMPP), jalankan Apache dan MySQL.
2. Buka phpMyAdmin, Import `database.sql`.
3. Buka http://localhost/saranashare/login.html (jangan klik dua kali filenya).

Jika database `saranashare` versi lama sudah ada, hapus dulu sebelum import.
Akun demo: `petugas` / `petugas123`; peminjam `3312401001`, password = NIM.

## Endpoint (`api.php?r=...`, body JSON)
| Kebutuhan | Method dan URL |
|---|---|
| CRUD peminjam | GET/POST `r=anggota`, PUT/DELETE `r=anggota&id={nim}` |
| CRUD barang, kategori | GET/POST `r=barang` / `r=kategori`, PUT/DELETE `&id=` |
| CRUD transaksi | GET/POST `r=transaksi`, PUT `&id=`, DELETE `&id=&nim=` (hanya Diajukan) |
| Proses | POST `r=transaksi&id=&aksi=setujui / tolak / batalkan / minta-kembali / kembalikan` |
| Pencarian/filter | GET `r=transaksi&q=&status=&nim=&kode=&dari=&sampai=&terlambat=1` |
| Rekap dan ketersediaan | GET `r=rekap` |
| Akun | POST `r=login` / `daftar` / `logout`, GET `r=sesi` |

Peminjam hanya bisa mengakses data dan pengajuannya sendiri; pengelolaan lain khusus petugas.

## Jika login error
- Import `database.sql` (membuat ulang semua tabel, data lama hilang). Untuk mempertahankan data, jalankan `migrasi.sql` saja.
- Pesan error kini menampilkan penyebabnya (mis. password MySQL salah, database belum ada). Ubah user/password di `api.php` bagian `new PDO(...)`.
- Buka lewat `http://localhost/saranashare/login.html`.

## Daftar petugas
Di halaman login, tab Petugas Barang > **Daftar**. Perlu kode rahasia: ubah `KODE_PETUGAS` di `api.php`, lalu berikan hanya kepada petugas yang berhak.

## Rekap & laporan (view MySQL)
`v_laporan_transaksi`, `v_rekap_barang`, `v_rekap_peminjam`, `v_rekap_bulanan`, `v_barang_terlambat`.
Database lama: import `laporan.sql`. Database baru: sudah ada di `database.sql`.
API (khusus petugas): `api.php?r=laporan&jenis=transaksi|barang|peminjam|bulanan|terlambat`; jenis=transaksi bisa difilter `q, status, nim, kode, dari, sampai, pelanggaran=1`.
