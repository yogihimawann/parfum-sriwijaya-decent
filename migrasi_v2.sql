-- ============================================================
--  migrasi_v2.sql – untuk database v1 yang SUDAH berisi data.
--  Jalankan SEKALI (phpMyAdmin > SQL).  Database baru cukup impor database.sql.
-- ============================================================
USE sriwijaya_scent;

-- 1. Discovery Set (harga flat bisa diatur Admin)
ALTER TABLE pengaturan
  ADD COLUMN discovery_harga INT NOT NULL DEFAULT 60000,
  ADD COLUMN discovery_aktif TINYINT(1) NOT NULL DEFAULT 1;
ALTER TABLE pesanan_item
  MODIFY produk_id INT NULL,
  ADD COLUMN tipe VARCHAR(12) NOT NULL DEFAULT 'produk' AFTER produk_id,
  ADD COLUMN detail_json TEXT NULL AFTER tipe;

-- 2. Testimoni bergambar
ALTER TABLE review ADD COLUMN foto_review VARCHAR(200) NULL AFTER komentar;

-- 3. Flash Sale + countdown
ALTER TABLE produk
  ADD COLUMN harga_flash_sale INT NULL,
  ADD COLUMN batas_flash_sale DATETIME NULL;
