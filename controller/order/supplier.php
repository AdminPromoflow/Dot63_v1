<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../../model/supplier_orders.php';

Dot63Security::post();
$email = Dot63Security::supplierEmail();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

try {
    $input = json_decode((string)file_get_contents('php://input'), true);
    $action = $input['action'] ?? null;
    if (!in_array($action, ['list', 'detail', 'update'], true)) {
        throw new InvalidArgumentException('Unsupported order action.', 400);
    }
    if ($action === 'update') Dot63Security::csrf($input);
    session_write_close();
    $db = (new Database())->getConnection();
    $orders = new SupplierOrders($db, $email);
    if ($action === 'list') {
        $search = $input['search'] ?? '';
        $filter = $input['filter'] ?? 'all';
        $page = $input['page'] ?? 1;
        if (!is_string($search) || !is_string($filter) || !is_int($page)) {
            throw new InvalidArgumentException('Invalid order filters.', 422);
        }
        $result = $orders->dashboard($search, $filter, $page);
    } else {
        $id = $input['order_id'] ?? null;
        if (!is_int($id) || $id < 1) throw new InvalidArgumentException('Invalid order number.', 422);
        if ($action === 'update') {
            if (!is_array($input['changes'] ?? null)) throw new InvalidArgumentException('Invalid changes.', 422);
            $orders->update($id, $input['changes']);
            $result = [];
        } else {
            $order = $orders->detail($id);
            if ($order['payment_status'] === 'paid') {
                require_once __DIR__ . '/../../model/delivery_options.php';
                $order['jobs'] = DeliveryOptions::forJobs($db, $order['jobs']);
            }
            $result = ['order' => $order];
        }
    }
    echo json_encode(['success' => true] + $result, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $error) {
    $status = in_array($error->getCode(), [400, 403, 404, 409, 422], true) ? $error->getCode() : 500;
    if ($status === 500) error_log('Supplier orders: ' . $error->getMessage());
    Dot63Security::fail($status, $status === 500 ? 'Unable to process orders. Please try again.' : $error->getMessage());
}
