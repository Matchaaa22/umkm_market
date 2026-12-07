# BRIEF: Fitur Voucher

> Status: **Final, sudah diimplementasikan** (migrasi `002`, `seller_vouchers.php`, `checkout.php`, tab Voucher di `admin.php`). Lihat bagian 13 untuk hasil pengujian.
> Sebelumnya: **Final, siap implementasi**. Ketentuan voucher (bagian 7) lengkap, semua keputusan ada di bagian 12, tidak ada pertanyaan terbuka.
> Brief deploy ada di `BRIEF.md` (tidak diubah).

## 1. Tujuan

Seller dapat membuat voucher diskon untuk tokonya. Pembeli (`customer`) mengklaim voucher di `checkout.php`, melihat rincian potongan, dan membayar total yang sudah terpotong. Potongan tercatat di riwayat pesanan. Admin hanya dapat melihat voucher.

## 2. Kriteria Awal (dari pemilik produk)

| # | Kriteria | Status di brief |
|---|---|---|
| 1 | Tabel `vouchers` dan field sudah ada (boleh dikoreksi/diusulkan) | Bagian 3 |
| 2 | Tampilan konsisten dengan style website | Bagian 5.4 |
| 3 | Hanya seller yang dapat membuat voucher | Bagian 4 |
| 4 | Ketentuan voucher (kuota, batas per pembeli, periode, potongan nominal, minimal subtotal, status) | Bagian 7 |
| 5 | Pembeli klaim voucher di `checkout.php` | Bagian 5.3 |
| 6 | Tampilkan detail besaran potongan; sembunyikan jika tanpa voucher | Bagian 5.3 |
| 7 | Total pembayaran sudah terpotong voucher | Bagian 6 |
| 8 | Besaran potongan tersimpan di riwayat pembelian/transaksi | Bagian 3.3, 5.5 |
| 9 | Admin read-only (lihat voucher seller; tidak bisa buat atau klaim) | Bagian 4 |

## 3. Skema Data

### 3.1 Kondisi saat ini

`vouchers` sudah ada di `db/migrations/001_initial_schema.sql`:

| Kolom | Tipe | Catatan |
|---|---|---|
| `id` | int PK | |
| `code` | varchar(50) UNIQUE | global |
| `discount_type` | enum(`percent`,`fixed`) | |
| `discount_value` | decimal(12,2) | |
| `min_purchase` | decimal(12,2) default 0 | |
| `is_active` | tinyint(1) default 1 | |
| `valid_until` | date NULL | |
| `created_at` | timestamp | |

Kekurangan yang ditemukan:

- **Tidak ada pemilik (`store_id`)**. Voucher global, padahal yang boleh membuat hanya seller.
- Tidak ada kuota, penghitung pemakaian, tanggal mulai, atau plafon diskon persen.
- Tidak ada jejak siapa memakai voucher apa.
- `orders` sudah punya `voucher_code` dan `discount_amount`, tetapi tidak ada `voucher_id`.
- Keranjang bisa berisi produk dari banyak toko, dan `orders` tidak punya `store_id`. Potongan harus dibatasi ke produk toko pemilik voucher.
- `checkout.php` (baris ~249-297) sudah memvalidasi voucher saat submit, tetapi tidak ada klaim/preview sebelum bayar, tidak ada penguncian baris voucher, dan diskon dihitung dari seluruh subtotal keranjang.

### 3.2 Usulan perubahan tabel `vouchers` (migrasi `002_vouchers.sql`)

Potongan hanya **nominal**, jadi `discount_type` tidak diperlukan lagi.

| Kolom | Tipe | Alasan / ketentuan |
|---|---|---|
| `store_id` | int NOT NULL, FK `stores(id)` ON DELETE CASCADE | pemilik voucher (seller) |
| `title` | varchar(150) NOT NULL | nama voucher untuk daftar seller |
| `discount_type` | **dihapus** (`DROP COLUMN`) | potongan hanya nominal |
| `discount_value` | decimal(12,2) NOT NULL > 0 | besaran potongan dalam rupiah (nominal) |
| `min_purchase` | decimal(12,2) NOT NULL default 0 | minimal subtotal agar voucher berlaku |
| `quota` | int NOT NULL >= 1 | kuota total pemakaian |
| `used_count` | int NOT NULL default 0 | penghitung pemakaian (dipakai untuk cek kuota) |
| `limit_per_user` | int NOT NULL default 1 >= 1 | batas pakai per pembeli |
| `start_date` | date NOT NULL | awal periode berlaku |
| `valid_until` | date NOT NULL | akhir periode berlaku (nama lama dipertahankan) |
| `is_active` | tinyint(1) default 1 | saklar status oleh seller (berlaku / tidak berlaku) |
| `updated_at` | timestamp NULL ON UPDATE | audit |

Implementasi (`db/migrations/002_vouchers.sql`): `store_id`, `start_date`, dan `valid_until` dibuat nullable di level DB supaya migrasi aman untuk baris voucher lama (global, tanpa pemilik). Baris lama dengan `store_id` NULL tidak pernah cocok dengan toko mana pun, jadi tidak bisa dipakai di checkout. Kewajiban mengisi tanggal dan kepemilikan ditegakkan di aplikasi (`seller_vouchers.php`). Migrasi idempoten (`IF [NOT] EXISTS`, MariaDB).

**Keputusan: kode voucher unik per toko, bukan global.** Banyak toko boleh memakai kode yang sama (misal `RAMADHANSALE`), tetapi satu toko tidak boleh punya dua voucher dengan kode yang sama.

- Migrasi: `DROP INDEX code` (unique global dari 001), lalu `ADD UNIQUE KEY uq_voucher_store_code (store_id, code)`.
- Tambah index biasa pada `code` untuk pencarian saat checkout (`ADD KEY idx_voucher_code (code)`).
- Collation `utf8mb4_general_ci` membuat kode tidak peka huruf besar/kecil; kode tetap dinormalisasi ke huruf besar saat disimpan.
- Konsekuensi: kode saja **tidak** cukup untuk mengidentifikasi voucher. Voucher selalu diidentifikasi oleh pasangan `(store_id, code)` (lihat bagian 5.3).

Aturan migrasi proyek: file baru, jangan edit `001`, satu statement per `;` di akhir baris, tanpa `;` di dalam string. Data voucher lama (jika ada) perlu `store_id`; karena DB deploy tidak punya seed voucher, cukup `ALTER` dengan pengamanan untuk tabel kosong.

### 3.3 Tabel baru `voucher_usages` (jejak klaim/pemakaian)

| Kolom | Tipe |
|---|---|
| `id` | int PK |
| `voucher_id` | int FK `vouchers(id)` |
| `user_id` | int FK `users(id)` |
| `order_id` | int FK `orders(id)` ON DELETE CASCADE |
| `discount_amount` | decimal(12,2) |
| `created_at` | timestamp |

Kegunaan: menghitung batas pakai per pembeli (`COUNT` baris per `voucher_id` + `user_id` dibanding `limit_per_user`), laporan seller/admin, dan sumber `used_count`.

### 3.4 Perubahan `orders`

- Tambah `voucher_id` int NULL (FK `vouchers(id)` ON DELETE SET NULL).
- `voucher_code` dan `discount_amount` **tetap dipakai sebagai snapshot** riwayat. Riwayat tidak berubah walau voucher kemudian diedit atau dihapus.

## 4. Hak Akses

| Aksi | Seller | Customer | Admin |
|---|---|---|---|
| Buat / ubah / nonaktifkan voucher | Ya, hanya milik tokonya | Tidak | **Tidak** |
| Lihat daftar voucher | Milik tokonya | Tidak | **Semua toko (read-only)** |
| Klaim / pakai di checkout | Tidak | Ya | **Tidak** |

Implementasi:

- Seller: `require_role('seller')`; setiap query/aksi ubah wajib memfilter `store_id` toko milik `current_user()` (hindari IDOR).
- Admin: halaman hanya `SELECT`. Tidak ada form, tombol, atau handler POST voucher. Jika ada POST ke voucher dari admin, tolak dengan 403.
- Customer: klaim hanya di `checkout.php` (sudah dibatasi `role === 'customer'`).

## 5. Alur dan Halaman

Proyek memakai file PHP datar di root, Bootstrap 5.3 (CDN), `assets/style.css`, `header.php`/`footer.php`, `flash()`/`show_flash()`, `csrf_token()`/`verify_csrf()` (field `csrf`).

### 5.1 Seller: `seller_vouchers.php` (baru)

- Menu "Voucher" ditambahkan di `header.php` untuk role seller.
- Satu halaman: kartu form buat voucher + tabel daftar voucher toko (kode, jenis, nilai, min. belanja, periode, pemakaian, status badge, tombol aktif/nonaktif/ubah).
- Field form: kode, judul, potongan (Rp), minimal subtotal (Rp), kuota total, batas pakai per pembeli, tanggal mulai, tanggal berakhir, status (berlaku / tidak berlaku).
- Validasi server: kode (huruf besar, angka, `-`, 3-50 karakter, unik **di dalam tokonya sendiri**; kode yang sama di toko lain diperbolehkan dan tidak boleh memunculkan error), potongan > 0, `min_purchase` >= 0, potongan <= `min_purchase` bila `min_purchase` > 0 (peringatan, bukan blokir), kuota >= 1, batas per pembeli >= 1 dan <= kuota, `valid_until` >= `start_date`.
- Tabel daftar menampilkan kolom: kode, potongan, min. subtotal, periode, terpakai/kuota, status badge.
- Kuota tidak boleh diubah di bawah `used_count`.
- Pola acuan: `campaign.php` (halaman CRUD kecil, form card + flash), `seller.php` (tabel).
- Hapus: gunakan nonaktifkan (`is_active = 0`) supaya riwayat tetap utuh.

### 5.2 Admin: tab Voucher di `admin.php`

Admin saat ini satu file dengan `?tab=`. Tambah tab `vouchers` (read-only): tabel semua voucher dengan kolom toko, filter status/toko, jumlah pemakaian. Tanpa tombol aksi apa pun.

### 5.3 Pembeli: `checkout.php`

- Input kode voucher sudah ada (`name="voucher_code"`). Tambahkan tombol **"Klaim"** yang memvalidasi kode **sebelum** pesanan dibuat (POST/AJAX ringan dengan CSRF, tanpa mengubah stok).
- **Aturan kepemilikan kode (wajib).** Kode yang diinput hanya valid jika voucher itu dibuat oleh toko yang produknya ada di keranjang checkout. Pencarian di server:
  1. Ambil daftar `store_id` dari produk di keranjang (`products.store_id`), bukan dari input klien.
  2. Cari voucher dengan `code = ? AND store_id IN (store_id keranjang)`. Kode yang sama milik toko lain yang tidak ada di keranjang **tidak boleh** cocok.
  3. Tepat satu voucher cocok: pakai voucher itu. Diskon dihitung dari subtotal item toko tersebut saja.
  4. Tidak ada yang cocok: tolak dengan pesan "Kode voucher tidak berlaku untuk toko di keranjang Anda".
  5. Lebih dari satu cocok (keranjang berisi beberapa toko yang punya kode sama): **keputusan, pembeli memilih satu toko.** Dropdown "Voucher untuk toko" muncul hanya pada kasus ini, berisi toko-toko yang cocok. Voucher toko yang dipilih yang dipakai; satu voucher per pesanan. Server memastikan `store_id` pilihan termasuk toko di keranjang dan punya voucher dengan kode tersebut; selain itu ditolak. Selama belum memilih, klaim belum selesai dan total belum terpotong.
  - `store_id` voucher terpilih disimpan ke `orders.voucher_id` (FK), jadi riwayat tahu persis voucher toko mana yang dipakai walau kode sama dengan toko lain.
- Ringkasan pesanan menampilkan **subtotal per item** (`quantity x price`) dan **subtotal** keseluruhan (jumlah subtotal item). Data ini sudah dihitung di `$loadItems` (`subtotal` per item dan total); tinggal ditampilkan konsisten (contoh: `2 x Rp15.000 = Rp30.000`).
- Jika voucher valid, rincian:
  - Subtotal (item quantity x price)
  - Ongkir
  - **Diskon voucher (KODE): -Rp...** (baris ini hanya muncul bila voucher dipakai)
  - **Total bayar** = subtotal + ongkir - diskon
- Jika tanpa voucher: baris diskon tidak ditampilkan.
- Pesan gagal jelas: kode tidak ditemukan, status tidak berlaku, belum dimulai, sudah berakhir, kuota habis, batas pakai Anda tercapai, subtotal belum mencapai minimum, voucher bukan untuk toko di keranjang.
- Saat submit, server **memvalidasi ulang** dan menghitung ulang diskon (jangan percaya nilai dari klien).
- Gaya: ikuti kartu ringkasan yang ada (`card border-0 shadow-sm`, `form-control`, `btn`, `alert`).

### 5.4 Konsistensi tampilan

Gunakan komponen yang sudah ada: `card border-0 shadow-sm`, `table-responsive`, `badge bg-*` untuk status (aktif/nonaktif/kedaluwarsa), `alert` via `flash()`, tombol `btn btn-primary`/`btn-sm`, bahasa Indonesia, format uang `rupiah()`. Tidak menambah framework atau CSS baru kecuali minimal di `assets/style.css`. Cek responsif di layar mobile.

### 5.5 Riwayat transaksi

- `discount_amount` dan `voucher_code` sudah ditampilkan di `orders.php` (baris ~848-922) untuk pembeli dan seller. Pastikan tetap tampil dan terisi dari alur baru.
- Admin: `admin.php?tab=orders` ditambah kolom/baris diskon voucher dan kode.
- Rincian pesanan menampilkan: tiap item `quantity x price = subtotal item`, subtotal, ongkir, kode voucher, besaran potongan, total akhir. `order_items` sudah menyimpan `quantity` dan `price`, jadi subtotal item cukup dihitung saat ditampilkan (tidak perlu kolom baru).

## 6. Aturan Perhitungan

```
subtotal_item        = quantity x price
subtotal             = jumlah subtotal_item semua item di keranjang
subtotal_toko_voucher = jumlah subtotal_item milik toko pemilik voucher
diskon               = min(discount_value, subtotal_toko_voucher)
total_bayar          = subtotal + ongkir - diskon
```

- Potongan nominal tetap, tidak pernah melebihi subtotal item toko pemilik voucher (total tidak negatif).
- Diskon tidak mengurangi ongkir.
- `min_purchase` dibandingkan dengan `subtotal_toko_voucher` (bukan seluruh keranjang). Sudah diputuskan.
- Nilai disimpan `decimal(12,2)`, ditampilkan tanpa desimal via `rupiah()`.
- Keranjang multi-toko: voucher hanya berlaku untuk item tokonya. Satu voucher per pesanan.

## 7. Ketentuan Voucher

| # | Ketentuan | Field | Aturan |
|---|---|---|---|
| 1 | Kuota total | `quota`, `used_count` | Voucher tidak bisa dipakai bila `used_count >= quota`. `used_count` naik 1 setiap pesanan memakai voucher. |
| 2 | Batas pakai per pembeli | `limit_per_user` | Jumlah baris `voucher_usages` milik pembeli untuk voucher itu harus < `limit_per_user`. |
| 3 | Periode berlaku | `start_date`, `valid_until` | Berlaku bila `CURDATE()` antara `start_date` dan `valid_until` (inklusif). |
| 4 | Deduksi | `discount_value` | **Nominal rupiah**, bukan persentase. Tidak ada tipe persen. |
| 5 | Minimal subtotal | `min_purchase` | Voucher berlaku hanya bila subtotal (item quantity x price) >= `min_purchase`. |
| 6 | Status berlaku / tidak berlaku | `is_active` + hasil hitung | Lihat di bawah. |

**Status voucher.** Seller mengatur saklar `is_active`. Status yang ditampilkan (seller dan admin) dihitung:

| Tampilan | Kondisi |
|---|---|
| Berlaku | `is_active = 1`, dalam periode, dan `used_count < quota` |
| Tidak berlaku | selain itu; tampilkan alasan: dinonaktifkan, belum dimulai, kedaluwarsa, atau kuota habis |

Di checkout, voucher hanya dapat diklaim jika berstatus **Berlaku** dan seluruh syarat 1, 2, 3, 5 terpenuhi. Semua syarat dicek ulang di server saat pesanan dibuat, di dalam transaksi dengan `FOR UPDATE` pada baris voucher.

Kebijakan pembatalan: bila pesanan berstatus `cancelled`, pemakaian dikembalikan (`used_count` dikurangi 1, baris `voucher_usages` dihapus atau ditandai batal). Sudah diputuskan.

## 8. Keamanan dan Edge Case

- Semua query memakai prepared statement; output di-escape dengan `e()`.
- CSRF (`verify_csrf()`) pada semua POST (buat/ubah voucher, klaim).
- Kunci baris voucher (`SELECT ... FOR UPDATE`) di dalam transaksi checkout agar kuota tidak terlewati saat dua pembeli bersamaan.
- Kode dinormalisasi (`strtoupper`, `trim`).
- Cek kepemilikan `store_id` di setiap aksi seller.
- Cegah penyalahgunaan lintas toko: query klaim dan query final saat submit sama-sama memfilter `store_id IN (toko di keranjang)`. Jangan pernah mencari voucher hanya dengan `code`. Jangan percaya `voucher_id`/`store_id` yang dikirim klien; hitung ulang dari keranjang di server.
- Pelaporan error tidak membocorkan keberadaan kode milik toko lain (pesan sama untuk "tidak ada" dan "milik toko lain").
- Pencarian voucher untuk preview dan submit memakai fungsi yang sama agar hasilnya konsisten.
- Pesanan dibatalkan: pengembalian kuota mengikuti kebijakan di bagian 7.
- Kuota dan batas per pembeli dicek di transaksi yang sama dengan pembuatan pesanan, agar dua pembeli bersamaan tidak melewati kuota.
- Voucher diedit/dinonaktifkan setelah dipakai: riwayat tidak berubah (snapshot di `orders`).
- Seller tanpa toko: ikuti pola yang ada (`exit('Toko tidak ditemukan.')`).

## 9. File yang Akan Disentuh

| File | Perubahan |
|---|---|
| `db/migrations/002_vouchers.sql` | kolom baru `vouchers`, tabel `voucher_usages`, `orders.voucher_id` |
| `seller_vouchers.php` | baru, CRUD voucher seller |
| `checkout.php` | klaim voucher, rincian potongan, hitung ulang per toko, catat pemakaian |
| `header.php` | menu "Voucher" seller |
| `admin.php` | tab Voucher read-only, diskon di tab pesanan |
| `orders.php` | pastikan diskon/kode tampil (sudah ada) |
| `README.md` | tambah fitur dan tabel baru |

## 10. Kriteria Penerimaan

- [ ] Migrasi `002` berjalan idempoten via `php db/migrate.php` tanpa mengubah `001`.
- [ ] Seller membuat voucher; voucher tersimpan dengan `store_id` tokonya. Seller lain tidak bisa melihat/mengubahnya.
- [ ] Toko A dan toko B dapat membuat kode yang sama (`RAMADHANSALE`); toko A tidak bisa membuat kode yang sama dua kali.
- [ ] Kode toko B ditolak bila keranjang hanya berisi produk toko A, dan sebaliknya.
- [ ] Keranjang campuran toko A + B: diskon hanya dari subtotal item toko pemilik voucher yang terpilih.
- [ ] Keranjang toko A + B dengan kode sama di kedua toko: dropdown pilih toko muncul; hanya voucher toko terpilih yang dipakai; `store_id` di luar keranjang ditolak.
- [ ] Keranjang satu toko atau kode hanya cocok satu toko: tidak ada dropdown, voucher langsung dipakai.
- [ ] Customer dan admin tidak bisa membuat voucher (403 / tidak ada UI).
- [ ] Customer mengklaim kode valid di checkout; rincian potongan muncul; tanpa voucher tidak muncul.
- [ ] Checkout menampilkan subtotal per item (`quantity x price`) dan subtotal keseluruhan.
- [ ] Total pembayaran = subtotal + ongkir - diskon, dihitung ulang di server.
- [ ] Potongan nominal tidak melebihi subtotal item toko pemilik voucher.
- [ ] Voucher ditolak bila kuota habis, batas per pembeli tercapai, di luar periode, tidak aktif, atau subtotal di bawah minimum.
- [ ] Status "Berlaku / Tidak berlaku" tampil benar di halaman seller dan admin.
- [ ] `orders.voucher_code`, `voucher_id`, `discount_amount` terisi; tampil di riwayat pembeli, seller, admin.
- [ ] Admin melihat semua voucher seller tanpa tombol aksi; POST dari admin ditolak.
- [ ] Kode salah / kedaluwarsa / kuota habis / di bawah minimum memberi pesan jelas dan tidak membuat pesanan.
- [ ] Tampilan konsisten (desktop dan mobile).

## 11. Rencana Verifikasi

1. Jalankan migrasi pada DB lokal (XAMPP), cek struktur tabel.
2. Login seller A: buat voucher nominal `RAMADHANSALE`. Login seller B: pastikan voucher A tidak terlihat, lalu buat `RAMADHANSALE` miliknya (harus berhasil). Coba buat duplikat di toko yang sama (harus gagal).
3. Login customer: keranjang produk toko A (+ toko B), klaim voucher A, cek rincian dan total, selesaikan pesanan.
4. Cek riwayat: `orders.php` (customer dan seller), `admin.php?tab=orders`, dan baris DB (`orders`, `voucher_usages`, `vouchers.used_count`).
5. Uji gagal: kode salah, belum dimulai, kedaluwarsa, non-aktif, subtotal di bawah minimum, kuota habis, pembeli yang sama memakai melebihi batas per pembeli.
6. Login admin: lihat daftar voucher, pastikan tidak ada aksi; coba POST langsung (harus 403).

## 12. Keputusan

Tidak ada pertanyaan terbuka. Semua keputusan sudah ditetapkan:

| # | Topik | Keputusan |
|---|---|---|
| 1 | Keunikan kode | Unik per toko `(store_id, code)`; toko berbeda boleh memakai kode sama |
| 2 | Kode sama di beberapa toko dalam keranjang | Pembeli memilih satu toko lewat dropdown |
| 3 | Jumlah voucher per pesanan | Satu |
| 4 | Cara klaim | Input kode saat checkout (tanpa dompet voucher) |
| 5 | Pembatalan pesanan (`cancelled`) | Kuota dikembalikan |
| 6 | Tampilan admin | Tab Voucher di `admin.php` (read-only) |
| 7 | Dasar `min_purchase` | Subtotal item toko pemilik voucher |

## 13. Hasil Implementasi dan Pengujian

Diuji pada database sementara (`umkm_vtest`, MariaDB 10.4, sudah dihapus); database `umkm_market` lokal tidak disentuh dan belum dimigrasi. Jalankan `php db/migrate.php` untuk menerapkan `002_vouchers`.

| Area | Hasil |
|---|---|
| Migrasi `001` + `002`, dijalankan ulang | Lolos, idempoten |
| Logika voucher (18 kasus: kode sama beda toko, kode toko lain ditolak, pilih toko, `store_id` palsu, minimum per toko, potongan dibatasi subtotal toko, kedaluwarsa/belum mulai/nonaktif, kuota, batas per pembeli, pembatalan mengembalikan kuota) | Lolos semua |
| Alur HTTP (23 kasus: seller buat/duplikat/validasi, seller B tidak melihat voucher A, klaim di checkout, rincian diskon hanya saat dipakai, total terpotong, pesanan menyimpan kode/diskon/total, batas per pembeli, pembatalan, `403` untuk customer dan admin di halaman seller, admin read-only, POST voucher dari admin `403`) | Lolos semua |
| Dropdown pilih toko untuk kode sama di dua toko | Lolos (diuji manual lewat HTTP) |

Catatan perilaku:
- Potongan nominal dibatasi subtotal item toko pemilik voucher. Contoh: voucher Rp20.000 dengan subtotal toko Rp15.000 menghasilkan potongan Rp15.000.
- Pengembalian kuota saat `cancelled` dipanggil dari `orders.php`, `seller_orders.php`, dan `admin.php`. Jika status dikembalikan dari `cancelled` ke status lain, pemakaian tidak dicatat ulang.
- Belum diuji di browser secara visual (tampilan mobile/desktop).
