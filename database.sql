-- ============================================================
--  Sriwijaya Scent – Unsri Decant Hub : database.sql
--  MySQL 8 / MariaDB 10.4+ (utf8mb4).  Impor lewat phpMyAdmin
--  atau:  mysql -u root -p < database.sql
-- ============================================================
CREATE DATABASE IF NOT EXISTS sriwijaya_scent CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE sriwijaya_scent;
-- v2: Discovery Set, foto review, Flash Sale (pesanan_item.produk_id boleh NULL untuk paket)
SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS preloved_chat, keuangan, voucher, review, pesanan_item, pesanan, produk, kategori, users, pengaturan;
SET FOREIGN_KEY_CHECKS = 1;

-- Pengaturan toko (satu baris, id = 1)
CREATE TABLE pengaturan (
  id TINYINT NOT NULL PRIMARY KEY,
  nama_toko VARCHAR(80) NOT NULL,
  wa_admin VARCHAR(20) NOT NULL DEFAULT '',
  instagram_url VARCHAR(200) NOT NULL DEFAULT '',
  shopee_url VARCHAR(200) NOT NULL DEFAULT '',
  rekening_teks TEXT NULL,
  min_belanja INT NOT NULL DEFAULT 15000,
  min_qty INT NOT NULL DEFAULT 1,
  max_km DECIMAL(5,1) NOT NULL DEFAULT 25.0,
  discovery_harga INT NOT NULL DEFAULT 60000,
  discovery_aktif TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB;

-- Akun Admin dan Kurir (pembeli tidak perlu login)
CREATE TABLE users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(40) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  role ENUM('admin','kurir') NOT NULL,
  nama VARCHAR(80) NOT NULL,
  no_wa VARCHAR(20) NOT NULL DEFAULT '',
  foto_profil VARCHAR(200) NULL,
  plat_nomor VARCHAR(20) NULL,
  aktif TINYINT(1) NOT NULL DEFAULT 1,
  dibuat_pada DATETIME NOT NULL
) ENGINE=InnoDB;

CREATE TABLE kategori (
  kode VARCHAR(8) NOT NULL PRIMARY KEY,
  nama VARCHAR(80) NOT NULL
) ENGINE=InnoDB;

-- Produk: vibe/notes/lingkungan/gender/ukuran/harga_custom disimpan sebagai JSON
CREATE TABLE produk (
  id INT AUTO_INCREMENT PRIMARY KEY,
  tier VARCHAR(8) NOT NULL,
  brand VARCHAR(80) NOT NULL,
  nama VARCHAR(100) NOT NULL,
  dupe VARCHAR(120) NOT NULL DEFAULT '',
  aroma_teks VARCHAR(200) NOT NULL DEFAULT '',
  vibe JSON NOT NULL,
  notes JSON NOT NULL,
  notes_confidence ENUM('verified','estimated','unverified') NOT NULL DEFAULT 'unverified',
  time_slot ENUM('day','night','all') NOT NULL DEFAULT 'all',
  time_est TINYINT(1) NOT NULL DEFAULT 0,
  waktu_label VARCHAR(30) NOT NULL DEFAULT '',
  lingkungan JSON NOT NULL,
  gender JSON NOT NULL,
  versatility ENUM('low','medium','high') NOT NULL DEFAULT 'medium',
  vs_raw VARCHAR(30) NOT NULL DEFAULT '',
  ukuran JSON NOT NULL,
  fb_aktif TINYINT(1) NOT NULL DEFAULT 0,
  harga_fb INT NOT NULL DEFAULT 0,
  stok_ml INT NOT NULL DEFAULT 100,
  sold_out TINYINT(1) NOT NULL DEFAULT 0,
  sealed TINYINT(1) NOT NULL DEFAULT 0,
  preloved TINYINT(1) NOT NULL DEFAULT 0,
  hype DECIMAL(4,2) NOT NULL DEFAULT 1.00,
  harga_custom JSON NULL,
  modal_per_ml INT NOT NULL DEFAULT 0,
  modal_fb INT NOT NULL DEFAULT 0,
  foto VARCHAR(200) NULL,
  deskripsi VARCHAR(400) NOT NULL DEFAULT '',
  harga_flash_sale INT NULL,
  batas_flash_sale DATETIME NULL,
  CONSTRAINT fk_produk_kategori FOREIGN KEY (tier) REFERENCES kategori(kode)
) ENGINE=InnoDB;

-- Voucher berkuota
CREATE TABLE voucher (
  id INT AUTO_INCREMENT PRIMARY KEY,
  kode VARCHAR(30) NOT NULL UNIQUE,
  tipe ENUM('nominal','persen') NOT NULL DEFAULT 'nominal',
  nilai INT NOT NULL,
  kuota_maks INT NOT NULL DEFAULT 1,
  terpakai INT NOT NULL DEFAULT 0,
  aktif TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB;

-- Pesanan (status: 1 menunggu verifikasi, 2 diracik, 3 diantar, 4 selesai, 9 ditolak)
CREATE TABLE pesanan (
  kode VARCHAR(20) NOT NULL PRIMARY KEY,
  nama VARCHAR(80) NOT NULL,
  telepon VARCHAR(20) NOT NULL,
  alamat VARCHAR(300) NOT NULL,
  lat DOUBLE NOT NULL,
  lng DOUBLE NOT NULL,
  jarak_km DECIMAL(6,2) NOT NULL,
  ongkir INT NOT NULL DEFAULT 0,
  subtotal INT NOT NULL,
  diskon_kuantitas INT NOT NULL DEFAULT 0,
  diskon_belanja INT NOT NULL DEFAULT 0,
  diskon_voucher INT NOT NULL DEFAULT 0,
  voucher_kode VARCHAR(30) NULL,
  biaya_botol INT NOT NULL DEFAULT 0,
  total INT NOT NULL,
  hpp INT NOT NULL DEFAULT 0,
  metode_bayar VARCHAR(80) NOT NULL,
  bukti_bayar VARCHAR(200) NULL,
  catatan VARCHAR(400) NOT NULL DEFAULT '',
  label_botol VARCHAR(80) NOT NULL DEFAULT '',
  stiker VARCHAR(200) NULL,
  bonus_json TEXT NULL,
  status TINYINT NOT NULL DEFAULT 1,
  jam_aktif TINYINT(1) NOT NULL DEFAULT 1,
  keterangan_jam VARCHAR(200) NOT NULL DEFAULT '',
  kurir_id INT NULL,
  kurir_lat DOUBLE NULL,
  kurir_lng DOUBLE NULL,
  kurir_update DATETIME NULL,
  eta_menit INT NULL,
  bukti_terima VARCHAR(200) NULL,
  dibuat_pada DATETIME NOT NULL,
  diverifikasi_pada DATETIME NULL,
  dikirim_pada DATETIME NULL,
  selesai_pada DATETIME NULL,
  CONSTRAINT fk_pesanan_kurir FOREIGN KEY (kurir_id) REFERENCES users(id),
  CONSTRAINT fk_pesanan_voucher FOREIGN KEY (voucher_kode) REFERENCES voucher(kode)
) ENGINE=InnoDB;
CREATE INDEX idx_pesanan_status ON pesanan(status);
CREATE INDEX idx_pesanan_telepon ON pesanan(telepon);

CREATE TABLE pesanan_item (
  id INT AUTO_INCREMENT PRIMARY KEY,
  pesanan_kode VARCHAR(20) NOT NULL,
  produk_id INT NULL,
  tipe VARCHAR(12) NOT NULL DEFAULT 'produk',
  detail_json TEXT NULL,
  nama_snapshot VARCHAR(200) NOT NULL,
  ukuran_ml INT NOT NULL,
  qty INT NOT NULL,
  harga_satuan INT NOT NULL,
  jenis_botol TINYINT NOT NULL DEFAULT 0,
  biaya_botol INT NOT NULL DEFAULT 0,
  modal_satuan INT NOT NULL DEFAULT 0,
  CONSTRAINT fk_item_pesanan FOREIGN KEY (pesanan_kode) REFERENCES pesanan(kode) ON DELETE CASCADE,
  CONSTRAINT fk_item_produk FOREIGN KEY (produk_id) REFERENCES produk(id)
) ENGINE=InnoDB;

CREATE TABLE review (
  id INT AUTO_INCREMENT PRIMARY KEY,
  produk_id INT NOT NULL,
  nama VARCHAR(60) NOT NULL,
  rating TINYINT NOT NULL,
  komentar VARCHAR(500) NOT NULL,
  foto_review VARCHAR(200) NULL,
  dibuat_pada DATETIME NOT NULL,
  CONSTRAINT fk_review_produk FOREIGN KEY (produk_id) REFERENCES produk(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Buku keuangan: baris penjualan dibuat otomatis saat pembayaran diverifikasi
CREATE TABLE keuangan (
  id INT AUTO_INCREMENT PRIMARY KEY,
  tanggal DATE NOT NULL,
  tipe ENUM('pemasukan','pengeluaran') NOT NULL,
  kategori VARCHAR(30) NOT NULL DEFAULT 'lainnya',
  keterangan VARCHAR(200) NOT NULL,
  nominal INT NOT NULL,
  omzet INT NOT NULL DEFAULT 0,
  diskon INT NOT NULL DEFAULT 0,
  hpp INT NOT NULL DEFAULT 0,
  ongkir INT NOT NULL DEFAULT 0,
  jml_decant INT NOT NULL DEFAULT 0,
  jml_fb INT NOT NULL DEFAULT 0,
  pesanan_kode VARCHAR(20) NULL,
  foto_nota VARCHAR(200) NULL,
  dibuat_pada DATETIME NOT NULL,
  CONSTRAINT fk_keu_pesanan FOREIGN KEY (pesanan_kode) REFERENCES pesanan(kode) ON DELETE SET NULL
) ENGINE=InnoDB;
CREATE INDEX idx_keuangan_tanggal ON keuangan(tanggal);

-- Chat jual parfum preloved / segel (pembeli <-> admin)
CREATE TABLE preloved_chat (
  id INT AUTO_INCREMENT PRIMARY KEY,
  thread VARCHAR(24) NOT NULL,
  pengirim ENUM('pengguna','admin','sistem') NOT NULL,
  pesan TEXT NULL,
  nama_parfum VARCHAR(120) NULL,
  kondisi VARCHAR(80) NULL,
  harga_tawar INT NULL,
  foto VARCHAR(200) NULL,
  status_deal ENUM('nego','deal','batal') NOT NULL DEFAULT 'nego',
  dibuat_pada DATETIME NOT NULL
) ENGINE=InnoDB;
CREATE INDEX idx_chat_thread ON preloved_chat(thread);

-- ============================ DATA AWAL ============================
INSERT INTO pengaturan (id,nama_toko,wa_admin,instagram_url,shopee_url,rekening_teks,min_belanja,min_qty,max_km)
VALUES (1,'Sriwijaya Scent','6282175090674','https://www.instagram.com/p/DfUhTqwGFZQ/?mdxt=OXh6OTdxNnpjMGI0','https://id.shp.ee/CwmAKA6N','BNI 1910200645 a.n. Sriwijaya Scent\nDANA / OVO / GoPay 0821-7509-0674',15000,1,25.0);

INSERT INTO kategori (kode,nama) VALUES
('A','Niche & High-End Designer'),('B','Timur Tengah'),('C','Local Hype / Artisanal'),('D','Local Daily');

INSERT INTO voucher (kode,tipe,nilai,kuota_maks,terpakai,aktif) VALUES
('UNSRIJAYA101','nominal',10000,10,0,1),('SCENT5','persen',5,50,0,1);


-- Akun awal (GANTI PASSWORD setelah login pertama!)  admin / admin123  ·  kurir / kurir123
INSERT INTO users (username,password_hash,role,nama,no_wa,foto_profil,plat_nomor,aktif,dibuat_pada) VALUES
('admin','$2y$10$CzY0jcecfb4KoiZHnEUX2OjxZ3tZsYWFix3sfoYoyAJYXf7SS/F1e','admin','Admin Sriwijaya Scent','6281234567890',NULL,NULL,1,NOW()),
('kurir','$2y$10$owzKKE3EpTTFPw2cTMS/rubSOqTPsLyBAhUWe51VB32n3z6FH4nM6','kurir','Kurir 1','6281234567891',NULL,'BG 0000 XX',1,NOW());

-- 95 parfum (vibe / notes / timeSlot / lingkungan / gender / versatility / notes_confidence sudah terstruktur).
-- HPP (modal_per_ml, modal_fb) = 0 sampai Anda isi di Admin > Produk & Stok. Flash Sale kosong (atur di Admin > Produk & Stok).
INSERT INTO produk (id,tier,brand,nama,dupe,aroma_teks,vibe,notes,notes_confidence,time_slot,time_est,waktu_label,lingkungan,gender,versatility,vs_raw,ukuran,fb_aktif,harga_fb,stok_ml,sold_out,sealed,preloved,hype) VALUES
(1,'A','Louis Vuitton (LV)','Imagination','','Citrus, ginger, tea, clean aromatic','["clean"]','["black tea","ginger","citron","neroli","ambroxan","tea"]','verified','all',0,'Pagi-malam','["indoor","outdoor"]','["masculine","unisex"]','high','Sangat tinggi','[10]',0,0,100,0,0,0,1),
(2,'A','Louis Vuitton (LV)','LV Symphony','','Bright citrus, fresh','["fresh"]','["grapefruit","bergamot","ginger"]','verified','day',0,'Pagi-sore','["indoor","outdoor"]','["unisex"]','high','Tinggi','[15]',0,0,100,0,0,0,1),
(3,'A','Xerjoff','Erba Pura','','Fruity, musky, amber','["fruity","musky"]','["amber"]','estimated','all',0,'Pagi-malam','["indoor","outdoor"]','["unisex"]','medium','Menengah','[10]',0,0,100,0,0,0,1),
(4,'A','Xerjoff','Naxos','','Honey, tobacco, vanilla, lavender','[]','["honey","tobacco","lavender","cinnamon","vanilla"]','verified','night',0,'Sore-malam','["indoor"]','["masculine","unisex"]','medium','Menengah','[3]',0,0,100,0,0,0,1),
(5,'A','Memo Paris','Madurai','','Floral, jasmine, fruity nuances','["floral","fruity"]','["jasmine","turmeric","peach","suede"]','verified','day',0,'Pagi-sore','["indoor","outdoor"]','["unisex"]','medium','Menengah-tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(6,'A','Memo Paris','Marfa','','Tuberose, white floral, vanilla','["floral","creamy"]','["tuberose","orange blossom","ylang-ylang","vanilla"]','verified','night',0,'Sore-malam','["indoor"]','["feminine","unisex"]','medium','Menengah','[1,2,3,5,10]',0,0,100,0,0,0,1),
(7,'A','Ex Nihilo','Blue Talisman','','Fruity citrus, musky, woody','["fruity","musky","woody"]','[]','unverified','all',0,'Pagi-malam','["indoor","outdoor"]','["unisex"]','high','Tinggi','[5]',0,0,100,0,0,0,1),
(8,'A','Byredo','Bal d’Afrique','','Citrus, floral, woody, musk','["floral","woody"]','["musk"]','estimated','day',0,'Pagi-sore','["indoor","outdoor"]','["unisex"]','high','Tinggi','[]',1,350000,100,0,0,1,1),
(9,'A','Stéphane Humbert Lucas (SHL)','God of Fire','','Mango, fruity, spicy','["fruity","spicy","woody"]','["mango","ginger","lemon","berries"]','verified','day',0,'Pagi-sore','["indoor","outdoor"]','["unisex"]','medium','Menengah','[]',1,650000,100,0,0,1,1),
(10,'A','YSL','Libre Intense','','Lavender, orange blossom, vanilla, amber','[]','["lavender","orange blossom","orchid","vanilla","tonka","amber"]','verified','night',0,'Sore-malam','["indoor"]','["feminine"]','medium','Menengah','[1,2,3,5,10]',0,0,100,0,0,0,1),
(11,'A','YSL','MYSLF Le Parfum','','Aromatic woody, warmer than MYSLF EDP','["woody"]','["orange blossom","bergamot","patchouli"]','verified','night',0,'Sore-malam','["indoor","outdoor"]','["masculine"]','medium','Menengah-tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(12,'A','YSL','MYSLF','','Fresh floral woody, orange blossom','["fresh","floral","woody"]','["orange blossom","bergamot","patchouli"]','verified','all',0,'Pagi-malam','["indoor","outdoor"]','["masculine"]','high','Sangat tinggi','[2]',0,0,100,0,0,0,1),
(13,'A','Versace','Eros Flame','','Citrus, spicy, vanilla, woody','["spicy","woody"]','["vanilla"]','estimated','night',0,'Sore-malam','["indoor","outdoor"]','["masculine"]','medium','Menengah','[1,2,3,5,10]',1,1250000,100,0,0,0,1),
(14,'B','Rasasi','Hawas Ice','','Fresh, aquatic, fruity','["fresh","aquatic","fruity"]','["apple","bergamot","plum","pineapple","mint"]','verified','day',0,'Pagi-sore','["indoor","outdoor"]','["masculine"]','high','Sangat tinggi','[1,2,3,5,10]',1,520000,100,0,0,0,1),
(15,'B','Afnan','9PM Rebel','','Fruity, sweet, woody','["fruity","sweet","woody"]','["pineapple","green apple"]','verified','night',0,'Sore-malam','["indoor","outdoor"]','["masculine"]','medium','Menengah','[3]',0,0,100,0,0,0,1),
(16,'B','Khadlaj','Shiyaaka Snow','','Fresh, aromatic','["fresh"]','[]','unverified','day',0,'Pagi-sore','["indoor","outdoor"]','["masculine"]','high','Tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(17,'B','Ahmed Al Maghribi','Kaaf','','Fresh aquatic, aromatic','["fresh","aquatic"]','[]','unverified','day',0,'Pagi-sore','["indoor","outdoor"]','["masculine"]','high','Tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(18,'B','Ahmed Al Maghribi','Opaline Wave','LV Imagination dengan sedikit rose','Citrus aromatic, rose','[]','["rose","black tea","ginger"]','verified','all',0,'Pagi-malam','["indoor","outdoor"]','["masculine"]','high','Tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(19,'B','Fragrance World','One Self Le Parfum','YSL MYSLF Le Parfum','Aromatic woody, warm','["woody","warm"]','["orange blossom","bergamot","patchouli"]','estimated','night',0,'Sore-malam','["indoor","outdoor"]','["masculine"]','medium','Menengah-tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(20,'B','Fragrance World','Venezia','LV Symphony (lebih sweet)','Citrus fresh, lebih sweet','["fresh","sweet"]','["grapefruit","bergamot","ginger"]','estimated','day',0,'Pagi-sore','["indoor","outdoor"]','["unisex"]','high','Tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(21,'B','Fragrance World','Calma','YSL MYSLF Absolute','Fresh floral woody','["fresh","floral","woody"]','["orange blossom","bergamot","patchouli"]','estimated','all',0,'Pagi-malam','["indoor","outdoor"]','["masculine"]','high','Tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(22,'C','Mykonos','California OG','','Fresh citrus tropis','["fresh"]','[]','unverified','day',0,'Pagi-sore','["indoor","outdoor"]','["unisex"]','high','Tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(23,'C','Mykonos','Monaco Royal','','Sweet warm elegan','["sweet","warm"]','[]','unverified','night',0,'Sore-malam','["indoor","outdoor"]','["unisex"]','medium','Menengah','[1,2,3,5,10]',0,0,100,0,0,0,1),
(24,'C','Mykonos','Slow Living','','Clean fresh menenangkan','["clean","fresh"]','[]','unverified','day',0,'Pagi-siang','["indoor","outdoor"]','["unisex"]','high','Tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(25,'C','Mykonos','Sorrento','Nishane Vibrato','Fresh citrus aromatic','["fresh","powdery"]','["grapefruit","ginger","musk"]','verified','day',0,'Pagi-sore','["indoor","outdoor"]','["unisex"]','high','Tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(26,'C','Mykonos','Reflection','LV Symphony (lebih spicy)','Citrus fresh spicy','["fresh","spicy"]','["grapefruit","bergamot","ginger"]','estimated','day',0,'Pagi-sore','["indoor","outdoor"]','["unisex"]','high','Tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(27,'C','Mykonos','Reflection Elixir','LV Symphony (mendekati DNA asli)','Bright citrus ginger fresh','["fresh"]','["grapefruit","bergamot","ginger"]','estimated','all',0,'Pagi-malam','["indoor","outdoor"]','["unisex"]','high','Tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1.15),
(28,'C','Mykonos','Dreamscape','SHL God of Fire (lebih fruity)','Mango, fruity fresh','["fruity","fresh","sweet"]','["mango","orange"]','verified','day',0,'Siang-sore','["indoor","outdoor"]','["unisex"]','medium','Menengah','[1,2,3,5,10]',0,0,100,0,0,0,1.1),
(29,'C','Mykonos','Inferno','Creed Aventus Absolu','Smoky fruity woody masculine','["smoky","fruity","woody"]','["pineapple","bergamot","birch"]','verified','day',0,'Pagi-sore','["indoor","outdoor"]','["masculine"]','high','Tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1.15),
(30,'C','Mykonos','Absolu','','Rich aromatic blend','[]','[]','unverified','all',1,'Belum ditentukan','["indoor","outdoor"]','["unisex"]','medium','Menengah','[1,2,3,5,10]',0,0,100,0,0,0,1),
(31,'C','Mykonos','Marbella','Stronger With You / Power of You','Sweet warm vanilla chestnut','["sweet","warm"]','["vanilla"]','estimated','night',0,'Sore-malam','["indoor","outdoor"]','["unisex"]','medium','Menengah','[1,2,3,5,10]',0,0,100,0,0,0,1),
(32,'C','Mykonos','Silent Whisper','Erba Pura Gold','Fruity, musky, manis','["fruity","musky","sweet"]','[]','unverified','all',0,'Pagi-malam','["indoor","outdoor"]','["unisex"]','medium','Menengah','[1,2,3,5,10]',0,0,100,0,0,0,1),
(33,'C','Saff & Co','SOTB','','Sweet, vanilla, floral/creamy (dupe Memo Marfa)','["sweet","floral","creamy"]','["tuberose","mandarin","vanilla"]','verified','night',0,'Sore-malam','["indoor"]','["unisex"]','medium','Menengah','[1,2,3,5,10]',0,0,100,0,0,0,1),
(34,'C','Saff & Co','Postojna','','Sweet green apple, fruity fresh','["sweet","fruity","fresh"]','["green apple"]','verified','all',0,'Pagi-malam','["indoor","outdoor"]','["masculine"]','high','Sangat tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(35,'C','Velixir','Himeros','LV Lovers','Woody, citrus, creamy, green','["woody","creamy"]','["galbanum","ginger","sandalwood","cedarwood"]','verified','day',0,'Pagi-sore','["indoor","outdoor"]','["masculine"]','high','Tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(36,'C','Velixir','Persephone','LV California Dreams','Musky, fruity, powdery, sweet','["musky","fruity","powdery","sweet"]','[]','unverified','day',0,'Pagi-sore','["indoor","outdoor"]','["unisex"]','medium','Menengah','[1,2,3,5,10]',0,0,100,0,0,0,1),
(37,'C','Velixir','Paladin','Valentino Born in Roma Intense','Lavender, vanilla, herbal, woody','["woody"]','["lavender","sage","vanilla","vetiver"]','verified','night',0,'Sore-malam','["indoor"]','["masculine"]','medium','Menengah','[1,2,3,5,10]',0,0,100,0,0,0,1),
(38,'C','Velixir','Apollo','YSL Y EDP','Fresh aromatic, green apple, ginger, amberwood','["fresh"]','["green apple","ginger","sage","amberwood"]','verified','day',0,'Pagi-sore','["indoor","outdoor"]','["masculine"]','high','Tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(39,'C','Velixir','Ares','Chanel Allure Homme Sport','Citrus, fresh, musky','["fresh","musky"]','[]','unverified','day',0,'Pagi-siang','["indoor","outdoor"]','["masculine"]','high','Tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(40,'C','Velixir','Orion','PdM Althair','Amber, vanilla, woody, cinnamon','["woody"]','["amber","vanilla","cinnamon"]','estimated','night',0,'Sore-malam','["indoor"]','["masculine"]','medium','Menengah','[1,2,3,5,10]',0,0,100,0,0,0,1),
(41,'C','Velixir','Narcissus','YSL MYSLF','Fresh floral woody, bergamot, amber','["fresh","floral","woody"]','["orange blossom","bergamot","patchouli","amber"]','estimated','all',0,'Pagi-malam','["indoor","outdoor"]','["masculine"]','high','Sangat tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(42,'C','Velixir','Uranus','LV Météore','Citrus, bergamot, vetiver, spicy','["spicy"]','["mandarin","neroli","vetiver","black pepper","bergamot"]','verified','day',0,'Pagi-sore','["indoor","outdoor"]','["masculine"]','high','Tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(43,'C','Velixir','Harmonia','LV Rain Tea','Green, tea, woody','["woody"]','["green tea","tea"]','verified','day',0,'Pagi-siang','["indoor","outdoor"]','["unisex"]','high','Tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(44,'C','Velixir','Asteria','LV City of Stars','Citrus, mandarin, powdery','["powdery"]','["lime","mandarin"]','verified','day',0,'Pagi-sore','["indoor","outdoor"]','["feminine","unisex"]','high','Tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(45,'C','Velixir','Selene','LV Moon Tale','Raspberry, jasmine, floral','["floral"]','["jasmine","raspberry"]','verified','night',0,'Sore-malam','["indoor","outdoor"]','["feminine","unisex"]','medium','Menengah','[1,2,3,5,10]',0,0,100,0,0,0,1),
(46,'C','Velixir','Adonis','JPG Le Male Elixir','Sweet vanilla, honey, amber/resinous','["sweet"]','["honey","tobacco","mint","lavender","vanilla","amber"]','estimated','night',0,'Malam','["indoor"]','["masculine"]','low','Rendah-menengah','[1,2,3,5,10]',0,0,100,0,0,0,1),
(47,'C','Velixir','Icarus','','Extrait de Parfum Exclusive','[]','[]','unverified','all',0,'Pagi-malam','["indoor","outdoor"]','["unisex"]','high','Tinggi','[]',1,1800000,100,1,1,0,1),
(48,'C','HMNS','EOS','','Solar floral, jasmine, vanilla, citrus','["floral"]','["jasmine","vanilla","bergamot"]','verified','day',0,'Pagi-sore','["indoor","outdoor"]','["unisex"]','medium','Menengah','[1,2,3,5,10]',0,0,100,0,0,0,1),
(49,'C','HMNS','Farhampton','','Aromatic, lavender, orange blossom, cedarwood, tonka','[]','["lavender","orange blossom","cedarwood","labdanum","tonka"]','verified','all',0,'Pagi-malam','["indoor","outdoor"]','["masculine"]','high','Tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(50,'C','Crusita','Deep Mountain','','Fresh mountain aromatic','["fresh"]','[]','unverified','day',0,'Pagi-sore','["outdoor"]','["unisex"]','high','Tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(51,'C','Octarine','Sanctum Arcanum','JPG Le Beau Paradise Garden','Tropical green, coconut, woody','["woody"]','["coconut","fig","sandalwood","tonka"]','verified','day',0,'Pagi-sore','["indoor","outdoor"]','["masculine","unisex"]','high','Tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(52,'C','Octarine','Elixir One','One Million Lucky','Sweet, fruity, gourmand','["sweet","fruity","gourmand"]','["hazelnut","plum","honey"]','verified','night',0,'Sore-malam','["indoor"]','["masculine"]','medium','Menengah','[1,2,3,5,10]',0,0,100,0,0,0,1),
(53,'C','Octarine','Elixir Homme','JPG Le Male Elixir','Vanilla, honey, amber','[]','["honey","tobacco","mint","lavender","vanilla","amber"]','estimated','night',0,'Malam','["indoor"]','["masculine"]','medium','Menengah','[1,2,3,5,10]',0,0,100,0,0,0,1),
(54,'C','Octarine','Area Liliya','','Floral lily','["floral","clean"]','["lily"]','verified','day',0,'Pagi-sore','["indoor","outdoor"]','["masculine"]','medium','Menengah','[1,2,3,5,10]',0,0,100,0,0,0,1),
(55,'C','Octarine','Numayr','','Spicy lily, floral, spicy','["spicy","floral"]','["lily","clove"]','verified','night',0,'Malam','["indoor"]','["masculine"]','low','Rendah-menengah','[1,2,3,5,10]',0,0,100,0,0,0,1),
(56,'C','Octarine','Puff Jeff','','Sweet, gourmand','["sweet","gourmand"]','[]','unverified','night',0,'Sore-malam','["indoor"]','["feminine"]','medium','Menengah','[1,2,3,5,10]',0,0,100,0,0,0,1),
(57,'C','Astery','Avalon','Afnan 9PM Rebel (lebih fruity, tanpa woody)','Fruity sweet, tanpa woody','["fruity","sweet"]','["pineapple","berries"]','verified','night',0,'Sore-malam','["indoor","outdoor"]','["masculine"]','medium','Menengah','[1,2,3,5,10]',0,0,100,0,0,0,1),
(58,'C','Astery','Exotic Blue','Fruity fresh tanpa ink note','Fruity fresh, tanpa inky nuance','["fruity","fresh"]','[]','unverified','day',0,'Pagi-siang','["indoor","outdoor"]','["masculine","unisex"]','high','Tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(59,'C','Farbash','Petra for Her','','Sweet, vanilla','["sweet"]','["vanilla"]','estimated','all',0,'Pagi-malam','["indoor","outdoor"]','["feminine"]','high','Tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(60,'C','Farbash','Enigma for Him','','Sandalwood, musk, vanilla','[]','["sandalwood","musk","vanilla"]','estimated','night',0,'Sore-malam','["indoor"]','["masculine"]','medium','Menengah','[1,2,3,5,10]',0,0,100,0,0,0,1),
(61,'C','Farbash','No. 19','','Vanilla, sweet, juicy','["sweet"]','["vanilla"]','estimated','all',0,'Pagi-malam','["indoor","outdoor"]','["masculine"]','high','Tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(62,'C','Farbash','Toba','','Fresh, aquatic','["fresh","aquatic"]','[]','unverified','night',0,'Sore-malam','["indoor"]','["masculine"]','medium','Menengah','[5]',0,0,100,0,0,0,1),
(63,'C','Farbash','Verasm','','Sweet, fruity, amber','["sweet","fruity"]','["amber"]','estimated','day',0,'Pagi-sore','["indoor","outdoor"]','["masculine"]','high','Tinggi','[5]',0,0,100,0,0,0,1),
(64,'D','Bjorka','Whisper Night','Supremacy / Night Blend','Sweet / warm','["sweet","warm","woody"]','["pineapple","bergamot"]','verified','night',0,'Malam','["indoor"]','["unisex"]','medium','Menengah','[1,2,3,5,10]',0,0,100,0,0,0,1),
(65,'D','Bjorka','Royal Justice','Supremacy Collector Edition','Woody / aromatic','["woody"]','["pineapple","blackcurrant","oakmoss"]','verified','all',0,'Pagi-malam','["indoor","outdoor"]','["masculine"]','high','Tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(66,'D','Bjorka','Desire Moment','Narciso Rodriguez / Floral','Sweet floral','["sweet","floral"]','[]','unverified','night',0,'Sore-malam','["indoor"]','["feminine"]','medium','Menengah','[1,2,3,5,10]',0,0,100,0,0,0,1),
(67,'D','Bjorka','Sweet Love','Sweet Like Candy','Sweet / fruity','["sweet","fruity"]','[]','unverified','day',0,'Pagi-sore','["indoor","outdoor"]','["feminine"]','high','Tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(68,'D','Bjorka','Indigo','LV Pacific Chill','Fresh / aromatic','["fresh"]','[]','unverified','day',0,'Pagi-sore','["outdoor"]','["unisex"]','high','Tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(69,'D','Bjorka','Red Sage','Gissah Hudson Valley','Spicy / woody','["spicy","woody"]','[]','unverified','night',0,'Sore-malam','["indoor","outdoor"]','["masculine"]','medium','Menengah','[1,2,3,5,10]',0,0,100,0,0,0,1),
(70,'D','Bjorka','Hype Club','Party / Clubbing Blend','Fresh / energetic','["fresh"]','[]','unverified','night',0,'Sore-malam','["outdoor"]','["masculine"]','high','Tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(71,'D','Bjorka','Opulince','La Vie Est Belle / Rich Sweet','Rich / sweet','["sweet"]','[]','unverified','night',0,'Malam','["indoor"]','["unisex"]','medium','Menengah','[1,2,3,5,10]',0,0,100,0,0,0,1),
(72,'D','Bjorka','Folks','Daily Clean Blend','Clean / fresh','["clean","fresh"]','[]','unverified','day',0,'Pagi-siang','["indoor","outdoor"]','["unisex"]','high','Sangat tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(73,'D','Bjorka','7 AM','Morning Fresh Blend','Fresh / clean','["fresh","clean"]','[]','unverified','day',0,'Pagi-siang','["outdoor"]','["unisex"]','high','Sangat tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(74,'D','Bjorka','Valhalla','Woody Spicy Blend','Woody / spicy','["woody","spicy"]','[]','unverified','night',0,'Malam','["indoor","outdoor"]','["masculine"]','medium','Menengah','[1,2,3,5,10]',0,0,100,0,0,0,1),
(75,'D','Bjorka','Monclire','Coco Mademoiselle / Fresh Woody','Fresh / woody','["fresh","woody"]','[]','unverified','day',0,'Pagi-sore','["indoor","outdoor"]','["unisex"]','high','Tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(76,'D','Bjorka','404','YSL Libre / Woody Sweet','Woody / sweet','["woody","sweet"]','[]','unverified','night',0,'Sore-malam','["indoor","outdoor"]','["masculine"]','medium','Menengah','[1,2,3,5,10]',0,0,100,0,0,0,1),
(77,'D','Scarlett','Golden Elixir','','Floral, rose, amber, vanilla','["floral"]','["rose","patchouli","amber","vanilla"]','verified','night',0,'Sore-malam','["indoor"]','["feminine"]','medium','Menengah','[1,2,3,5,10]',0,0,100,0,0,0,1),
(78,'D','Scarlett','Caramel Latte','','Sweet, warm, gourmand','["sweet","warm","gourmand"]','["coffee","caramel","vanilla"]','verified','night',0,'Sore-malam','["indoor"]','["feminine","unisex"]','medium','Menengah','[1,2,3,5,10]',0,0,100,0,0,0,1),
(79,'D','Scarlett','Cotton Hug','','Woody powdery, aldehyde, floral, musk','["woody","powdery","floral"]','["musk"]','estimated','all',0,'Pagi-malam','["indoor","outdoor"]','["unisex"]','high','Sangat tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(80,'D','Scarlett','Purple Kiss','','Fruity, floral, oriental','["fruity","floral"]','[]','unverified','night',0,'Sore-malam','["indoor"]','["feminine"]','medium','Menengah','[1,2,3,5,10]',0,0,100,0,0,0,1),
(81,'D','Scarlett','Velvet Rouge','','Floral, elegant','["floral"]','["rose","jasmine","mandarin"]','verified','all',0,'Pagi-malam','["indoor","outdoor"]','["feminine"]','medium','Menengah-tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(82,'D','Scarlett','Banana Fusion','','Floral, musk, vanilla','["floral","creamy","fruity"]','["banana","vanilla","musk"]','verified','night',0,'Sore-malam','["indoor"]','["feminine","unisex"]','medium','Menengah','[1,2,3,5,10]',0,0,100,0,0,0,1),
(83,'D','Scarlett','Biru Samudra','','Citrus, floral, musk','["floral"]','["musk"]','estimated','day',0,'Pagi-sore','["indoor","outdoor"]','["feminine","unisex"]','high','Tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(84,'D','Scarlett','Garden of Whisper','','Floral, fruity, sweet','["floral","fruity","sweet"]','["jasmine","tuberose"]','verified','day',0,'Pagi-sore','["indoor","outdoor"]','["feminine"]','medium','Menengah','[1,2,3,5,10]',0,0,100,0,0,0,1),
(85,'D','Scarlett','Pistachio Crush','','Creamy, gourmand, pistachio','["creamy","gourmand"]','["pistachio","vanilla"]','verified','night',0,'Sore-malam','["indoor"]','["feminine","unisex"]','medium','Menengah','[1,2,3,5,10]',0,0,100,0,0,0,1),
(86,'D','Braven','Musk Extrait','','Musk','[]','["musk"]','estimated','all',0,'Pagi-malam','["indoor","outdoor"]','["masculine"]','high','Sangat tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(87,'D','Braven','Oud EDP','','Oud, woody','["woody"]','["oud"]','estimated','all',0,'Pagi-malam','["indoor","outdoor"]','["masculine"]','high','Sangat tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(88,'D','Braven','Oud Extrait','','Oud, woody, rich','["woody"]','["oud"]','estimated','all',0,'Pagi-malam','["indoor","outdoor"]','["masculine"]','high','Sangat tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(89,'D','Pods','Blue Gravity','','Fresh daily masculine','["fresh"]','[]','unverified','day',0,'Pagi-siang','["outdoor"]','["masculine"]','high','Tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(90,'D','Pods','Black Suit','','Warm formal masculine','["warm"]','[]','unverified','night',0,'Sore-malam','["indoor"]','["masculine"]','medium','Menengah','[1,2,3,5,10]',0,0,100,0,0,0,1),
(91,'D','Senplus','Pro Player','','Fresh sporty','["fresh","sporty"]','[]','unverified','day',0,'Pagi-siang','["outdoor"]','["masculine"]','high','Tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(92,'D','Senplus','Dominant','','Bold warm masculine','["warm"]','[]','unverified','night',0,'Sore-malam','["indoor","outdoor"]','["masculine"]','high','Tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(93,'D','Senplus','Mr Crush Black','','Sweet dark night','["sweet"]','[]','unverified','night',0,'Malam','["indoor"]','["masculine"]','medium','Menengah','[1,2,3,5,10]',0,0,100,0,0,0,1),
(94,'D','Elvicto','Golden Age','','Aromatic masculine','[]','[]','unverified','all',0,'Pagi-malam','["indoor","outdoor"]','["masculine"]','high','Tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1),
(95,'D','Elvicto','Extrovert','','Bright outgoing fresh','["fresh"]','[]','unverified','day',0,'Pagi-sore','["indoor","outdoor"]','["masculine"]','high','Tinggi','[1,2,3,5,10]',0,0,100,0,0,0,1);
