CREATE TABLE IF NOT EXISTS product_excel_positions (
  variation_id INT NOT NULL PRIMARY KEY,
  position INT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS product_excel_keys (
  product_id INT NOT NULL,
  entity VARCHAR(20) NOT NULL,
  client_key VARCHAR(90) NOT NULL,
  record_key VARCHAR(90) NOT NULL,
  PRIMARY KEY(product_id, entity, client_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS product_excel_workbooks (
  token CHAR(48) NOT NULL PRIMARY KEY,
  product_id INT NOT NULL,
  manifest LONGTEXT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
