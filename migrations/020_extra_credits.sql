-- 020_extra_credits.sql
-- One row per unused extra calendar, with the last day it may be used (includes/plans.php).
-- Optional: includes/plans.php creates the same table on first use when the database user may
-- create tables. expires_on NULL = never expires (credits from before this change).
-- accounts.extra_credits stays as the matching total.

CREATE TABLE IF NOT EXISTS `extra_credits` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `account_id` BIGINT UNSIGNED NOT NULL,
  `expires_on` DATE NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_extra_credits_account` (`account_id`, `expires_on`),
  CONSTRAINT `fk_extra_credits_account`
    FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
