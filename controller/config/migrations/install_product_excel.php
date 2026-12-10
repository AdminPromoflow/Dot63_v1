<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/install_supplier_excel.php';
$pdo->exec(file_get_contents(__DIR__ . '/20261210_product_excel.sql'));
$columns = $pdo->query('SHOW COLUMNS FROM images')->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('show_on_product_main', $columns, true)) {
    $pdo->exec('ALTER TABLE images ADD COLUMN show_on_product_main TINYINT(1) NOT NULL DEFAULT 0');
}
echo "Product Excel schema ready.\n";
