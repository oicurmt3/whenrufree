-- 019_paid_plans.sql
-- Club Hub pass, extra calendars and the record of Stripe payments (includes/plans.php).
-- Run once in phpMyAdmin. Safe to re-run on MariaDB. Changes nothing for users until
-- config.php has paid.enabled = true.

ALTER TABLE `accounts`
  ADD COLUMN IF NOT EXISTS `pass_until` DATE NULL DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `extra_credits` INT UNSIGNED NOT NULL DEFAULT 0;

-- 1 = made (or extended) with an extra calendar credit, so it never uses a free place
ALTER TABLE `calendars`
  ADD COLUMN IF NOT EXISTS `paid_extra` TINYINT(1) NOT NULL DEFAULT 0;

-- One row per paid Stripe checkout. No buyer name, email or card details.
-- account_id is NULL for tips, and after the account is deleted.
CREATE TABLE IF NOT EXISTS `purchases` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `stripe_session` VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `account_id` BIGINT UNSIGNED NULL,
  `product` VARCHAR(10) NOT NULL,
  `amount_cents` INT UNSIGNED NOT NULL,
  `currency` CHAR(3) NOT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_purchases_session` (`stripe_session`),
  KEY `idx_purchases_account` (`account_id`),
  CONSTRAINT `fk_purchases_account`
    FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
