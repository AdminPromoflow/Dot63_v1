-- Run on the Dot63 database. Both applications use the same permissions.
CREATE TABLE IF NOT EXISTS manufacturers (
    manufacturer_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(150) NOT NULL,
    email VARCHAR(190) NOT NULL UNIQUE,
    contact_name VARCHAR(150) NOT NULL DEFAULT '',
    phone VARCHAR(50) NOT NULL DEFAULT '',
    country VARCHAR(100) NOT NULL DEFAULT '',
    city VARCHAR(100) NOT NULL DEFAULT '',
    address VARCHAR(255) NOT NULL DEFAULT '',
    active TINYINT(1) NOT NULL DEFAULT 1,
    password_hash VARCHAR(255) NULL,
    revision INT NOT NULL DEFAULT 1,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS supplier_manufacturers (
    supplier_id INT NOT NULL,
    manufacturer_id INT NOT NULL,
    all_products TINYINT(1) NOT NULL DEFAULT 0,
    allow_delivery TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (supplier_id,manufacturer_id),
    FOREIGN KEY (supplier_id) REFERENCES suppliers(supplier_id) ON DELETE CASCADE,
    FOREIGN KEY (manufacturer_id) REFERENCES manufacturers(manufacturer_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS product_manufacturers (
    supplier_id INT NOT NULL,
    manufacturer_id INT NOT NULL,
    product_id INT NOT NULL,
    PRIMARY KEY (supplier_id,manufacturer_id,product_id),
    FOREIGN KEY (supplier_id,manufacturer_id) REFERENCES supplier_manufacturers(supplier_id,manufacturer_id) ON DELETE CASCADE,
    FOREIGN KEY (product_id) REFERENCES products(product_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Keep the production record even if a manufacturer is later removed.
CREATE TABLE IF NOT EXISTS manufacturer_dispatches (
    dispatch_id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    request_id CHAR(32) NOT NULL UNIQUE,
    order_id INT NOT NULL,
    supplier_id INT NOT NULL,
    manufacturer_id INT NOT NULL,
    manufacturer_name VARCHAR(150) NOT NULL,
    job_ids TEXT NOT NULL,
    included_fields VARCHAR(150) NOT NULL,
    sent_by VARCHAR(190) NOT NULL,
    status ENUM('sending','sent','failed') NOT NULL DEFAULT 'sending',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX order_history (order_id, supplier_id, dispatch_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS manufacturer_login_limits (
    bucket CHAR(64) PRIMARY KEY,
    started_at INT UNSIGNED NOT NULL,
    attempts INT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
