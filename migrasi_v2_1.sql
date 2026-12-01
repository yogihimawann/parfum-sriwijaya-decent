-- migrasi_v2_1.sql – untuk database yang SUDAH berjalan (jalankan sekali).
-- Database baru cukup impor database.sql (sudah memuat nilai ini).
USE sriwijaya_scent;
UPDATE pengaturan SET
  wa_admin = '6282179618320',
  instagram_url = 'https://www.instagram.com/p/DfUhTqwGFZQ/?mdxt=OXh6OTdxNnpjMGI0',
  shopee_url = 'https://id.shp.ee/CwmAKA6N'
WHERE id = 1;
