-- 002: fitur voucher seller (idempotent: aman dijalankan ulang bila gagal di tengah).
-- Aturan file migrasi: SQL polos, satu statement per ";" di akhir baris, tanpa ";" di dalam string.
-- Memakai "IF [NOT] EXISTS" (MariaDB 10.x).
--
-- Voucher lama (global, tanpa pemilik) dibiarkan: store_id NULL membuatnya tidak
-- pernah cocok dengan toko mana pun, jadi tidak bisa dipakai di checkout.

ALTER TABLE `vouchers` ADD COLUMN IF NOT EXISTS `store_id` int(11) DEFAULT NULL AFTER `id`;
ALTER TABLE `vouchers` ADD COLUMN IF NOT EXISTS `title` varchar(150) NOT NULL DEFAULT '' AFTER `code`;
ALTER TABLE `vouchers` DROP COLUMN IF EXISTS `discount_type`;
ALTER TABLE `vouchers` ADD COLUMN IF NOT EXISTS `quota` int(11) NOT NULL DEFAULT 1;
ALTER TABLE `vouchers` ADD COLUMN IF NOT EXISTS `used_count` int(11) NOT NULL DEFAULT 0;
ALTER TABLE `vouchers` ADD COLUMN IF NOT EXISTS `limit_per_user` int(11) NOT NULL DEFAULT 1;
ALTER TABLE `vouchers` ADD COLUMN IF NOT EXISTS `start_date` date DEFAULT NULL;
ALTER TABLE `vouchers` ADD COLUMN IF NOT EXISTS `updated_at` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp();
ALTER TABLE `vouchers` DROP INDEX IF EXISTS `code`;
ALTER TABLE `vouchers` ADD UNIQUE KEY IF NOT EXISTS `uq_voucher_store_code` (`store_id`, `code`);
ALTER TABLE `vouchers` ADD KEY IF NOT EXISTS `idx_voucher_code` (`code`);
ALTER TABLE `vouchers` ADD CONSTRAINT `fk_voucher_store` FOREIGN KEY IF NOT EXISTS (`store_id`) REFERENCES `stores` (`id`) ON DELETE CASCADE;

CREATE TABLE IF NOT EXISTS `voucher_usages` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `voucher_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `order_id` int(11) NOT NULL,
  `discount_amount` decimal(12,2) NOT NULL DEFAULT 0.00,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_usage_order` (`order_id`),
  KEY `idx_usage_voucher_user` (`voucher_id`, `user_id`),
  KEY `fk_usage_user` (`user_id`),
  CONSTRAINT `fk_usage_voucher` FOREIGN KEY (`voucher_id`) REFERENCES `vouchers` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_usage_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_usage_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

ALTER TABLE `orders` ADD COLUMN IF NOT EXISTS `voucher_id` int(11) DEFAULT NULL AFTER `voucher_code`;
ALTER TABLE `orders` ADD KEY IF NOT EXISTS `idx_order_voucher` (`voucher_id`);
ALTER TABLE `orders` ADD CONSTRAINT `fk_order_voucher` FOREIGN KEY IF NOT EXISTS (`voucher_id`) REFERENCES `vouchers` (`id`) ON DELETE SET NULL;
