<?php
declare(strict_types=1);
require_once __DIR__.'/../security/bootstrap.php';
require_once __DIR__.'/../../model/manufacturer_orders.php';
Dot63Security::post();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try {
    $input = json_decode((string)file_get_contents('php://input'),true);
    if (!is_array($input)) throw new InvalidArgumentException('Invalid request.',400);
    Dot63Security::csrf($input);
    $action = $input['action'] ?? '';
    if (!in_array($action,['orders','workspace','preview','send'],true)) throw new InvalidArgumentException('Invalid action.',400);
    $admin = ($input['admin'] ?? false) === true;
    if ($admin) {
        require_once __DIR__.'/manufacturer_admin.php';
        $actor = 'admin:'.manufacturerAdmin()['idUser'];
        $service = new ManufacturerOrders(promotionDatabase());
        if ($action==='orders') {
            $result = $service->allOrders((int)($input['page'] ?? 1),(int)($input['supplier_id'] ?? 0),(string)($input['search'] ?? ''));
        } else {
            $scope = $service->forSupplier(ManufacturerOrders::id($input['supplier_id'] ?? null));
        }
    } else {
        $email = Dot63Security::supplierEmail();
        if ($action==='orders' || isset($input['supplier_id'])) throw new RuntimeException('Admin access required.',403);
        require_once __DIR__.'/../config/database.php';
        $db = (new Database())->getConnection();
        $service = new ManufacturerOrders($db);
        $scope = new SupplierOrders($db,$email);
        $actor = 'supplier:'.$scope->supplier()['supplier_id'];
    }
    if ($action!=='orders') {
        $id = ManufacturerOrders::id($input['order_id'] ?? null);
        if ($action==='workspace') {
            $result = $service->workspace($scope,$id);
        } else {
            $message = $service->compose($scope,$id,$input);
            $fingerprint = hash('sha256',json_encode([$actor,$message],JSON_THROW_ON_ERROR));
            if ($action==='preview') {
                $request = bin2hex(random_bytes(16));
                $_SESSION['manufacturer_previews'][$request] = [$fingerprint,time()+900];
                $_SESSION['manufacturer_previews'] = array_slice($_SESSION['manufacturer_previews'],-10,null,true);
                $result = ['request_id'=>$request,'recipient'=>$message['email'],'subject'=>$message['subject'],'body'=>$message['body']];
            } else {
                $request = $input['request_id'] ?? '';
                $preview = is_string($request) ? ($_SESSION['manufacturer_previews'][$request] ?? null) : null;
                if (!$preview || $preview[1]<time() || !hash_equals($preview[0],$fingerprint)) {
                    throw new RuntimeException('The order or permissions changed. Preview the email again.',409);
                }
                unset($_SESSION['manufacturer_previews'][$request]);
                session_write_close();
                require_once __DIR__.'/../emails/send_emails.php';
                $service->dispatch($message,$request,$actor,[new EmailsSender(),'sendManufacturerOrder']);
                $result = ['sent'=>true];
            }
        }
    }
    echo json_encode(['success'=>true]+$result,JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $e) {
    $code = in_array($e->getCode(),[400,401,403,404,409,422,503],true) && !($e instanceof PDOException) ? $e->getCode() : 500;
    if ($code===500) error_log('Manufacturer orders: '.get_class($e).' at '.basename($e->getFile()).':'.$e->getLine());
    Dot63Security::fail($code,$code===500?'Unable to process this request. Check the manufacturer setup and email service.':$e->getMessage());
}
