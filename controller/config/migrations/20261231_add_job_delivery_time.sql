-- Run once on existing Dot63 databases. NULL preserves unknown historical selections.
ALTER TABLE `jobs` ADD COLUMN `delivery_time_days` SMALLINT UNSIGNED NULL DEFAULT NULL;
