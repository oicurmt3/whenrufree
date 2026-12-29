-- 021_purchase_reference.sql
-- Stripe Payment Intent id (pi_...) for each purchase, shown in the buyer's purchase history
-- so it can be found in the Stripe dashboard (includes/plans.php).
-- Optional: includes/plans.php adds the same column on first use when the database user may
-- alter tables. NULL for purchases made before this change; those show stripe_session instead.

ALTER TABLE `purchases`
  ADD COLUMN IF NOT EXISTS `payment_ref` VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL;
