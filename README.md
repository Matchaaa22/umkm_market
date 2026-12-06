# UMKM Market - Starter Project

Website e-commerce UMKM multi-vendor sederhana untuk proyek akademik.

## Teknologi
- PHP Native (PDO)
- MySQL / MariaDB
- Bootstrap 5
- XAMPP

## Cara menjalankan
1. Instal dan jalankan Apache serta MySQL dari XAMPP.
2. Salin folder `umkm_market` ke `C:\xampp\htdocs\`.
3. Buka `http://localhost/phpmyadmin`.
4. Buat/import database dengan memilih menu Import dan file `database.sql`.
5. Pastikan pengaturan database di `config.php` sesuai dengan XAMPP lokal.
6. Buka `http://localhost/umkm_market/`.

## Akun admin demo
- Email: `admin@ummarket.test`
- Password: `password`

Jika akun demo tidak bisa masuk, buat ulang hash password dengan PHP:
`php -r "echo password_hash('password', PASSWORD_DEFAULT);"`
Lalu ganti nilai password admin di tabel `users` dengan hash yang dihasilkan.

## Akun penjual dan pembeli
Buat melalui tombol Daftar. Saat mendaftar, pilih Pembeli atau Penjual UMKM.
Penjual wajib mengisi nama toko.

## Fitur yang sudah tersedia
- Registrasi/login dengan role admin, seller, customer
- Katalog, pencarian, detail produk
- Dashboard penjual dan tambah/nonaktifkan produk
- Keranjang berbasis session dan checkout demo
- Riwayat pesanan pembeli
- Ulasan produk
- Dashboard admin dengan ringkasan pengguna, toko, produk, pesanan, pendapatan, produk terlaris

## Catatan batasan starter
- Pembayaran online, ongkir otomatis, notifikasi email/WhatsApp, dan integrasi iklan belum disambungkan.
- Checkout adalah simulasi pesanan; jangan gunakan untuk transaksi sungguhan.
- Dashboard analitik saat ini berisi metrik dasar. CTR, CPA, ROAS, dan ROI memerlukan data tayangan/klik/biaya kampanye yang belum dicatat oleh starter ini.
- Form tambah produk menerima URL gambar; gunakan URL gambar yang sah.
- Sebelum dipublikasikan, tambahkan validasi lebih lanjut, pembatasan akses yang lebih lengkap, kebijakan privasi, HTTPS, dan pengujian keamanan.

## Struktur database
- `users`: akun dan role
- `stores`: profil toko penjual
- `products`: katalog produk
- `orders`: transaksi/pesanan
- `order_items`: detail item pesanan
- `reviews`: ulasan pelanggan
- `promotions`: data promosi (tabel dasar untuk pengembangan berikutnya)
