<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../database.php';
$pdo=(new Database())->getConnection();
// Add only missing prerequisites; existing commercial data and delivery choices remain intact.
foreach (['variations','prices'] as $table) {
    $columns=$pdo->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_COLUMN);
    $definitions=['delivery_price'=>'DECIMAL(12,2) UNSIGNED NULL DEFAULT NULL','delivery_price_type'=>"ENUM('percentage','amount') NULL DEFAULT NULL",'delivery_time_days'=>'SMALLINT UNSIGNED NULL DEFAULT NULL','delivery_options'=>'JSON NULL'];
    foreach ($definitions as $name=>$definition) if (!in_array($name,$columns,true)) $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$name` $definition");
}
$pdo->exec(file_get_contents(__DIR__.'/20261205_supplier_excel.sql'));
echo "Supplier Excel schema ready.\n";
