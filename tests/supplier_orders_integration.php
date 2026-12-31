<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Clone the local XAMPP schema only. Use --browser to exercise the same fixture in Chrome.
$root = dirname(__DIR__);
require_once $root . '/controller/config/database.php';
require_once $root . '/model/checkout_payments.php';
$name = 'dot63_orders_test_' . bin2hex(random_bytes(8));
$temp = sys_get_temp_dir() . '/' . $name;
$admin = new PDO('mysql:host=127.0.0.1;charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$checks = 0;
$server = null;
function checkOrder(bool $ok, string $message): void {
    global $checks;
    if (!$ok) throw new RuntimeException($message);
    ++$checks;
}

$admin->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4");
try {
    foreach (['suppliers', 'customers', 'orders', 'jobs', 'job_details', 'variations', 'prices', 'products', 'stripe_webhook_events'] as $table) {
        $admin->exec("CREATE TABLE `$name`.`$table` LIKE dot63.`$table`");
    }
    foreach (['HOST' => '127.0.0.1', 'NAME' => $name, 'USER' => 'root', 'PASSWORD' => '', 'PORT' => 3306] as $key => $value) {
        putenv("DOT63_DB_$key=$value");
    }
    $database = new Database();
    $db = $database->getConnection();
    checkOrder($db->query('SELECT DATABASE()')->fetchColumn() === $name, 'Unexpected test database');
    $db->exec("INSERT INTO suppliers (supplier_id, company_name, contact_name, email, country, city) VALUES
        (1, 'West Print', 'Alex Morgan', 'alex@example.test', 'United Kingdom', 'Bristol'),
        (2, 'East Print', 'Ellis', 'ellis@example.test', NULL, NULL),
        (3, 'Empty', 'New', 'new@example.test', NULL, NULL)");
    $db->exec("INSERT INTO products (product_id, supplier_id, name, SKU) VALUES
        (1, 1, 'Printed lanyard', 'PRINT-01'), (2, 1, 'Woven wristband', 'BAND-02'), (3, 2, 'Private item', 'PRIVATE-03')");
    $db->exec("INSERT INTO variations (variation_id, product_id, name, SKU) VALUES
        (1, 1, 'New name', 'LY-15'), (2, 1, 'Steel clip', 'CLIP'), (3, 2, 'Blue', 'WB-B'),
        (4, 3, 'Private detail', 'PRIVATE-V')");
    $db->exec("INSERT INTO customers (customer_id, name, email) VALUES
        (1, 'Emily Harris', 'emily@example.test'), (2, 'David Cole', 'david@example.test'),
        (3, 'Victoria Brooks', 'victoria@example.test')");
    $shipping = json_encode(['first_name' => 'Emily', 'last_name' => 'Harris', 'phone' => '01234 000000',
        'street_address_1' => '12 Test Road', 'town_city' => 'Bath', 'postcode' => 'BA1 1AA', 'customer_id' => 1]);
    $order = $db->prepare("INSERT INTO orders (order_id, status, created_at, customer_id, currency, shipping_address_json)
        VALUES (?, ?, ?, ?, 'GBP', ?)");
    $job = $db->prepare("INSERT INTO jobs (job_id, order_id, status, quantity, price_per_unit, subtotal, pdf_artwork_link)
        VALUES (?, ?, ?, 10, ?, ?, ?)");
    $option = $db->prepare("INSERT INTO job_details (job_id, variation_id, name, quantity, price) VALUES (?, ?, ?, 10, ?)");
    $statuses = ['ordered', 'in_production', 'pending_proof', 'shipped', 'delivered'];
    for ($i = 1; $i <= 12; $i++) {
        $payment = $i === 11 ? 'payment_failed' : ($i === 12 ? 'payment_pending' : 'paid');
        $order->execute([$i, $payment, sprintf('2026-12-%02d 10:00:00', $i), $i % 3 + 1, $shipping]);
        $job->execute([$i, $i, $i >= 11 ? 'cart' : $statuses[$i % 5], 2.5, 25, "controller/uploads/job-artworks/$i/design.pdf"]);
        $option->execute([$i, 1, '15 mm · Navy', 2.5]);
        $option->execute([$i, 2, null, 0]);
    }
    $order->execute([13, 'paid', '2026-12-13 10:00:00', 1, $shipping]);
    $job->execute([20, 12, 'cart', 1, 10, 'controller/uploads/job-artworks/21/invalid.pdf']);
    $option->execute([20, 3, null, 1]);
    foreach ([21 => 12, 22 => 13] as $id => $orderId) {
        $job->execute([$id, $orderId, $orderId === 12 ? 'cart' : 'ordered', 9, 90, null]);
        $option->execute([$id, 4, null, 9]);
    }
    $job->execute([23, null, 'cart', 2, 20, null]);
    $option->execute([23, 1, null, 2]);
    $db->exec("UPDATE orders SET stripe_payment_intent_id='pi_test', total_amount=125 WHERE order_id=12");

    mkdir($temp, 0700);
    session_save_path($temp);
    $token = bin2hex(random_bytes(32));
    $sessions = [];
    foreach (['alex', 'ellis', 'new', 'customer'] as $user) {
        session_id(bin2hex(random_bytes(16)));
        session_start();
        $sessions[$user] = session_id();
        $_SESSION = ['login' => $user !== 'customer', 'customer_login' => $user === 'customer',
            'email' => $user . '@example.test', 'dot63_csrf_token' => $token];
        session_write_close();
    }
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $host = stream_socket_get_name($socket, false);
    fclose($socket);
    $log = ['file', $temp . '/server.log', 'a'];
    $server = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $temp, '-S', $host, '-t', $root],
        [0 => ['pipe', 'r'], 1 => $log, 2 => $log], $pipes, $root);
    for ($i = 0; $i < 50; ++$i) {
        $socket = @stream_socket_client('tcp://' . $host);
        if ($socket) { fclose($socket); break; }
        usleep(50000);
    }
    $call = static function (array $data, int $expected = 200, string $user = 'alex', bool $csrf = true) use ($sessions, $host, $token): array {
        $curl = curl_init("http://$host/controller/order/supplier.php");
        $headers = ['Content-Type: application/json'];
        if ($csrf) $headers[] = 'X-Dot63-CSRF-Token: ' . $token;
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => json_encode($data),
            CURLOPT_HTTPHEADER => $headers, CURLOPT_COOKIE => 'PHPSESSID=' . ($sessions[$user] ?? ''), CURLOPT_TIMEOUT => 10]);
        $body = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $json = json_decode((string)$body, true);
        checkOrder($status === $expected && is_array($json), "Expected $expected, got $status: " . substr((string)$body, 0, 300));
        return $json;
    };
    $list = ['action' => 'list'];
    $detail = ['action' => 'detail', 'order_id' => 12];
    $change = ['job_id' => 12, 'from' => 'ordered', 'status' => 'in_production'];
    $update = ['action' => 'update', 'order_id' => 12];
    $call($list, 401, '');
    $call($list, 401, 'customer');
    $call($list + ['filter' => 'unknown'], 422);
    $call(['action' => 'detail', 'order_id' => 13], 404);
    checkOrder($call($list, 200, 'new')['orders'] === [], 'New account not empty');
    $pending = $call($detail)['order'];
    checkOrder(!$pending['customer_email'] && !$pending['shipping'] && !$pending['jobs'][0]['artwork'], 'Unconfirmed order disclosed private data');
    $call($update + ['changes' => [$change]], 409);
    $intent = ['id' => 'pi_test', 'status' => 'succeeded', 'amount_received' => 12500, 'currency' => 'gbp'];
    $payments = new CheckoutPayments($database);
    $payments->processWebhookEvent('evt_paid', 'payment_intent.succeeded', $intent);
    $first = $call($list + ['supplier_id' => 2]);
    checkOrder($first['counts'] === ['all' => 12, 'open' => 9, 'pending_proof' => 5, 'in_production' => 2,
        'shipped' => 2, 'delivered' => 2, 'returns' => 0], 'Wrong totals');
    checkOrder(array_map('intval', array_column($first['orders'], 'order_id')) === range(12, 3), 'Wrong order or duplicates');
    checkOrder(count($call($list + ['page' => 2])['orders']) === 2, 'Older orders missing');
    $exact = $call($list + ['search' => '#1']);
    checkOrder($exact['total'] === 1 && (int)$exact['orders'][0]['order_id'] === 1, 'Order reference matched other IDs');
    checkOrder($call($list + ['search' => 'private'])['total'] === 0, 'Search leaked another supplier');
    $match = $call($list + ['search' => 'band-02', 'filter' => 'ordered']);
    checkOrder($match['total'] === 1 && (float)$match['orders'][0]['subtotal'] === 35.0, 'Search changed subtotal');
    checkOrder($match['orders'][0]['product'] === 'Woven wristband', 'Search concealed the matching product');
    checkOrder($call($list + ['filter' => 'unpaid'])['total'] === 1, 'Payment filter');
    $paid = $call($detail)['order'];
    checkOrder($paid['subtotal'] == 35 && array_column($paid['jobs'], 'job_id') === [12, 20], 'Wrong jobs or subtotal');
    checkOrder($paid['jobs'][0]['options'][0]['name'] === '15 mm · Navy' && $paid['jobs'][0]['options'][1]['name'] === 'Steel clip', 'Missing options');
    checkOrder($paid['shipping']['town_city'] === 'Bath' && !isset($paid['shipping']['customer_id']), 'Delivery snapshot');
    checkOrder($paid['jobs'][0]['artwork'] && !$paid['jobs'][1]['artwork'], 'Artwork scope');
    checkOrder($call($detail, 200, 'ellis')['order']['subtotal'] == 90, 'Other supplier subtotal');
    $call($update + ['changes' => [$change]], 419, 'alex', false);
    $call($update + ['changes' => [array_replace($change, ['status' => 'cart'])]], 422);
    $call($update + ['changes' => [$change, array_replace($change, ['job_id' => 21])]], 409);
    checkOrder($call($detail)['order']['jobs'][0]['status'] === 'ordered', 'Partial batch was committed');
    $call($update + ['changes' => [$change, ['job_id' => 20, 'from' => 'ordered', 'status' => 'pending_proof']]]);
    $call($update + ['changes' => [$change]], 409);
    $payments->processWebhookEvent('evt_again', 'payment_intent.succeeded', $intent);
    $updated = $call($detail)['order'];
    checkOrder($updated['payment_status'] === 'paid' && array_column($updated['jobs'], 'status') === ['in_production', 'pending_proof'], 'Lost progress after webhook');
    checkOrder($call($detail, 200, 'ellis')['order']['jobs'][0]['status'] === 'ordered', 'Foreign job changed');
    checkOrder($call($list + ['filter' => 'in_production', 'search' => 'BAND-02'])['total'] === 1, 'Lost multi-job order');
    $db->exec("UPDATE jobs SET status='returned' WHERE job_id=4");
    $returns = $call($list + ['filter' => 'returns']);
    checkOrder($returns['total'] === 1 && $returns['counts']['returns'] === 1 && (int)$returns['orders'][0]['order_id'] === 4, 'Return filter');
    checkOrder($call($list + ['filter' => 'returns'], 200, 'ellis')['total'] === 0, 'Foreign return leaked');
    checkOrder(!isset($pending['jobs'][0]['delivery']), 'Unpaid delivery data');
    checkOrder(array_column($paid['jobs'][0]['delivery']['variations'], 'id') === [1,2], 'Wrong delivery variations');
    echo "PASS $checks supplier order checks.\n";

    if (in_array('--browser', $argv, true)) {
        $browser = proc_open(['node', __DIR__ . '/supplier_orders_ui.cjs', "http://$host", $sessions['alex'], $sessions['new']],
            [STDIN, STDOUT, STDERR], $pipes, $root);
        checkOrder(proc_close($browser) === 0, 'Supplier dashboard browser test failed');
    }
} catch (Throwable $error) {
    if (is_file($temp . '/server.log')) fwrite(STDERR, substr(file_get_contents($temp . '/server.log'), -1200));
    throw $error;
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    $admin->exec("DROP DATABASE `$name`");
    foreach (glob($temp . '/*') ?: [] as $file) unlink($file);
    if (is_dir($temp)) rmdir($temp);
}
