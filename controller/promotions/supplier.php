<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../../model/supplier_promotions.php';
Dot63Security::post();
$email = Dot63Security::supplierEmail();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) throw new InvalidArgumentException('A JSON request is required.', 400);
    $model = new SupplierPromotions((new Database())->getConnection());
    $supplier = $model->supplierForEmail($email);
    $supplierId = (int)$supplier['supplier_id'];
    if (($input['action'] ?? '') === 'save') {
        Dot63Security::csrf($input);
        $model->save($supplierId, $input);
    } elseif (($input['action'] ?? '') !== 'list') {
        throw new InvalidArgumentException('Unsupported action.', 400);
    }
    echo json_encode(array_merge(['success' => true, 'supplier' => $supplier], $model->dashboard($supplierId)));
} catch (Throwable $e) {
    $status = in_array($e->getCode(), [400, 403, 404, 409, 422], true) ? $e->getCode() : 500;
    if ($status === 500) error_log('Supplier promotions: ' . $e->getMessage());
    Dot63Security::fail($status, $status === 500 ? 'Promotions could not be loaded. Please try again.' : $e->getMessage());
}
