CREATE TABLE IF NOT EXISTS supplier_sheet_keys (
  kind VARCHAR(12) NOT NULL,
  scope_id INT NOT NULL,
  client_key VARCHAR(80) NOT NULL,
  record_id INT NOT NULL,
  PRIMARY KEY (kind, scope_id, client_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS supplier_sheet_workbooks (
  token CHAR(48) NOT NULL PRIMARY KEY,
  kind VARCHAR(12) NOT NULL,
  scope_id INT NOT NULL,
  manifest LONGTEXT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
