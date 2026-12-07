# UMKM Market - Starter Project

Website e-commerce UMKM multi-vendor sederhana untuk proyek akademik.

## Teknologi
- PHP Native (PDO)
- MySQL / MariaDB
- Bootstrap 5
- XAMPP (lokal) / Docker + Coolify (deploy, lihat `BRIEF.md`)

## Cara menjalankan (XAMPP)
1. Instal dan jalankan Apache serta MySQL dari XAMPP.
2. Salin folder `umkm_market` ke `C:\xampp\htdocs\`.
3. Atur env lalu jalankan migrasi (database dibuat otomatis jika belum ada):
   ```powershell
   $env:ADMIN_EMAIL="admin@example.com"; $env:ADMIN_NAME="Administrator"; $env:ADMIN_PASSWORD="minimal-8-karakter"
   php db/migrate.php
   ```
   Tanpa env `DB_*`, koneksi default XAMPP dipakai (`root`, tanpa password, database `umkm_market`).
4. Buka `http://localhost/umkm_market/` dan login dengan akun admin di atas.

## Migrasi database
- File SQL bernomor di `db/migrations/` (`NNN_nama.sql`), dijalankan berurutan oleh `db/migrate.php`.
- Versi yang sudah jalan dicatat di tabel `schema_migrations`. Jangan ubah file yang sudah diterapkan; tambah file baru.
- Akun admin dibuat dari `ADMIN_EMAIL`, `ADMIN_NAME`, `ADMIN_PASSWORD` hanya jika emailnya belum ada.

## Ganti / reset password
- Ganti password: klik nama pengguna di navbar (`account.php`), isi password lama dan baru.
- Lupa password / admin terkunci (CLI):
  ```powershell
  $env:NEW_PASSWORD="password-baru-8-karakter"; php db/reset_password.php email@contoh.com
  ```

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
- Voucher: seller membuat voucher potongan nominal per toko (`seller_vouchers.php`); pembeli mengklaim kode di checkout; admin hanya melihat (tab Voucher di dashboard admin). Detail: `BRIEF_VOUCHERS.md`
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
- `product_variants`, `marketing_campaigns`: variasi/stok, kampanye pemasaran
- `vouchers`: voucher per toko (kode unik per toko, potongan nominal, kuota, batas per pembeli, periode, status)
- `voucher_usages`: jejak pemakaian voucher per pembeli dan pesanan
- `schema_migrations`: pencatat migrasi
