CREATE TABLE IF NOT EXISTS supplier_customer_access (
    supplier_id INT NOT NULL,
    customer_id INT NOT NULL,
    approved_by VARCHAR(254) NOT NULL,
    approved_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (supplier_id, customer_id),
    CONSTRAINT fk_promo_access_supplier FOREIGN KEY (supplier_id) REFERENCES suppliers(supplier_id) ON DELETE CASCADE,
    CONSTRAINT fk_promo_access_customer FOREIGN KEY (customer_id) REFERENCES customers(customer_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS supplier_promotions (
    promotion_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    supplier_id INT NOT NULL,
    customer_id INT NULL COMMENT 'NULL means all currently approved customers',
    audience_key INT GENERATED ALWAYS AS (IFNULL(customer_id, 0)) STORED,
    code VARCHAR(50) NOT NULL,
    discount_percentage DECIMAL(5,2) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_supplier_promotion_audience (supplier_id, audience_key),
    UNIQUE KEY uq_supplier_promotion_code (code),
    CONSTRAINT fk_customer_promotion_supplier FOREIGN KEY (supplier_id) REFERENCES suppliers(supplier_id) ON DELETE CASCADE,
    CONSTRAINT fk_customer_promotion_customer FOREIGN KEY (customer_id) REFERENCES customers(customer_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
