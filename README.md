# Sriwijaya Scent – Unsri Decant Hub (PHP 8 + MySQL) · v2 Boutique

## Kebutuhan
PHP 8.1+ (ekstensi `pdo_mysql`, `fileinfo`, `mbstring`), MySQL 8 / MariaDB 10.4+, Apache (XAMPP/Laragon) atau `php -S`.

## Instalasi (VS Code + XAMPP/Laragon)
1. Salin folder ini ke `htdocs/sriwijaya-scent/` (atau `www/`).
2. Impor `database.sql` lewat phpMyAdmin (membuat database `sriwijaya_scent`, 95 parfum, dan akun awal).
3. Sesuaikan `DB_HOST / DB_NAME / DB_USER / DB_PASS` di `koneksi.php`.
4. Pastikan folder `uploads/` dapat ditulis web server (Linux: `chmod -R 775 uploads`).
5. Buka `http://localhost/sriwijaya-scent/index.php`.
   Alternatif tanpa Apache: jalankan `php -S localhost:8000` di dalam folder ini.

## Akun awal (GANTI SEGERA)
| Peran | URL | Username | Password |
|---|---|---|---|
| Admin | `admin.php` | `admin` | `admin123` |
| Kurir | `kurir.php` | `kurir` | `kurir123` |

Pembeli tidak perlu login.

## Langkah pertama setelah login Admin
1. **Pengaturan**: isi nomor WhatsApp, rekening/QRIS, link Instagram dan Shopee (Shopee kosong = "Segera Hadir").
2. **Produk & Stok**: isi **HPP/ml** dan **HPP Full Bottle** (default 0, sehingga laba bersih belum akurat sebelum diisi).
3. **Kurir**: login di `kurir.php`, isi foto profil, plat nomor, dan WA (tampil ke pembeli saat pesanan diantar).

## Peta file
| File | Fungsi |
|---|---|
| `database.sql` | Skema (users, kategori, produk, pesanan, pesanan_item, review, voucher, keuangan, preloved_chat, pengaturan) + data awal |
| `koneksi.php` | PDO, CSRF, login, jam aktif WIB, haversine/ongkir, harga, upload aman |
| `ai_advisor.php` | AI Scent Advisor strict (pustaka + endpoint JSON). Search bar katalog memakai parser yang sama |
| `checkout.php` | Hitung ulang harga di server, jarak/ongkir, diskon, voucher berkuota atomik, simpan pesanan |
| `index.php` | Katalog, filter, AI, bandingkan, review, keranjang + peta Leaflet, lacak + ETA, chat preloved |
| `admin.php` | Verifikasi (potong stok + catat keuangan), kirim ke kurir, produk/HPP/quick upload, voucher, pengaturan, chat |
| `keuangan.php` | Omzet, diskon, HPP, operasional, **laba bersih**, catatan manual, export CSV |
| `kurir.php` | Pesanan status 3, GPS dan ETA, bukti terima, profil kurir |
| `style.css` | Tema Butik Premium (Royal Blue + Emas) |
| `manifest.json`, `sw.js`, `offline.html`, `icons/` | PWA |
| `migrasi_v2.sql` | `ALTER TABLE` untuk database v1 |

## 8 aturan bisnis dan lokasinya di kode
1. Jam aktif 09:00–16:00 WIB: `jam_status()` di `koneksi.php`; teks disimpan di `pesanan.keterangan_jam` dan `pesanan.jam_aktif`.
2. Pusat toko Pindang Umak (-2.9909, 104.7465); `<= 5 km` gratis, `> 5 km` +Rp 5.000: `hitung_ongkir()`.
3. Leaflet di checkout (`index.php`), Admin (`admin.php`), Kurir (`kurir.php`); ETA dari GPS kurir: `kurir.php` → `hitung_eta()` → halaman Lacak.
4. `users.foto_profil`, `users.plat_nomor`; kartu kurir di "Pesanan Saya" saat status 3.
5. Grup pelanggan dihapus; subtotal decant > Rp 100.000 = potong Rp 5.000; voucher punya `kuota_maks` dan `terpakai` (UPDATE atomik).
6. `produk.modal_per_ml`, `produk.modal_fb`; laba bersih di `keuangan.php` dan di CSV.
7. `pengaturan.instagram_url`, `pengaturan.shopee_url`.
8. Quick upload foto di tiap kartu produk (Admin → Produk & Stok).

## Upgrade dari v1 ke v2
- **Database baru:** impor `database.sql` (sudah v2).
- **Database v1 yang sudah berisi data:** jalankan `migrasi_v2.sql` SEKALI (berisi `ALTER TABLE`), lalu timpa semua file PHP + `style.css`.
- Revisi v2.1: jalankan `migrasi_v2_1.sql` (default WhatsApp, Shopee, Instagram) pada database yang sudah berjalan.
- File baru: `style.css`, `manifest.json`, `sw.js`, `offline.html`, folder `icons/`, folder `uploads/review/`.

## 5 fitur v2 dan lokasinya
| Fitur | Kode |
|---|---|
| Paket Discovery Set (3 parfum 2 ml, harga flat) | `index.php` (pemilih), `checkout.php` (validasi + hitung 1 paket), `admin.php` > Pengaturan (harga & tampil/sembunyi), `pesanan_item.tipe/detail_json` |
| Testimoni bergambar | `review.foto_review`, form upload di modal review (`index.php`), moderasi di `admin.php` > Review |
| UI Butik + slide-over cart + hero | `style.css`, `index.php` |
| Flash Sale + countdown | `produk.harga_flash_sale/batas_flash_sale`, input di `admin.php` > Produk & Stok, `harga_efektif()` di `koneksi.php`, countdown JS di `index.php` |
| PWA | `manifest.json`, `sw.js`, `offline.html`, `icons/`, tag di `<head>` `index.php` |

### Aturan khusus v2
- **Discovery Set:** wajib tepat 3 parfum BERBEDA dari **Tier C dan D (lokal)** yang punya ukuran 2 ml dan stok (`DISCOVERY_TIER` di `koneksi.php`; divalidasi di dropdown `index.php` dan di server `checkout.php`). Dihitung 1 paket (harga flat dari `pengaturan.discovery_harga`) dan **tidak ikut** diskon kuantitas maupun diskon belanja > Rp 100.000 (diskon itu hanya dari item decant reguler). Saat Admin memverifikasi, stok masing-masing parfum berkurang 2 ml x jumlah paket dan HPP ikut tercatat.
- **Flash Sale:** harga promo = harga untuk ukuran acuan (5 ml, atau ukuran terkecil bila tidak ada 5 ml). Ukuran decant lain mendapat potongan persentase yang sama; Full Bottle tidak ikut promo. Server selalu memeriksa waktu (WIB) saat checkout, jadi promo yang sudah berakhir otomatis kembali ke harga normal.
- **PWA:** butuh HTTPS (kecuali `localhost`). Service Worker hanya meng-cache aset statis; halaman PHP, API, checkout, admin, dan kurir tidak pernah di-cache. Naikkan `VERSI` di `sw.js` setiap `style.css` atau ikon diubah.
- **Foto review:** JPG/PNG/WEBP maks 2 MB, tampil langsung. Pantau lewat tab Review di Admin.

## Catatan penting
- Jarak = garis lurus (haversine) dari pusat toko. ETA = jarak × 1,3 ÷ 25 km/jam + 2 menit.
- Peta memakai tile OpenStreetMap (pemakaian wajar). GPS browser butuh **HTTPS** (kecuali `localhost`).
- Stok cairan baru berkurang saat Admin memverifikasi pembayaran, bukan saat checkout.
- Ongkir tidak dihitung sebagai omzet (dianggap diteruskan ke kurir).
- Rumus laba bersih: Omzet − Diskon + Pendapatan lain − HPP − Pengeluaran operasional.
- Produksi: pakai HTTPS, ganti password awal, matikan `display_errors`, backup database berkala.
