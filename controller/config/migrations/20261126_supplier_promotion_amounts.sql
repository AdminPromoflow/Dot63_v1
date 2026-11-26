-- MariaDB (Hostinger and XAMPP). Repeatable; existing codes keep their percentage.
ALTER TABLE supplier_promotions
    ADD COLUMN IF NOT EXISTS discount_type ENUM('percentage', 'fixed') NOT NULL DEFAULT 'percentage' AFTER discount_percentage,
    ADD COLUMN IF NOT EXISTS discount_value DECIMAL(10,2) NULL AFTER discount_type;
