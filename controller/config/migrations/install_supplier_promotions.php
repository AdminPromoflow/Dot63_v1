<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../database.php';
$pdo = (new Database())->getConnection();
$pdo->exec(file_get_contents(__DIR__ . '/20261126_supplier_promotions.sql'));
$pdo->exec(file_get_contents(__DIR__ . '/20261126_supplier_promotion_amounts.sql'));
echo "Supplier promotion tables are ready. Existing customers and permissions were not changed.\n";
