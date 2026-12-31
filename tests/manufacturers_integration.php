<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
require_once __DIR__.'/../model/manufacturer_orders.php';
require_once __DIR__.'/../controller/emails/send_emails.php';
use PHPMailer\PHPMailer\PHPMailer;

final class ManufacturerTestMail extends EmailsSender
{
    public array $captured = [];
    protected function deliver(PHPMailer $mail): bool
    {
        if (!$mail->preSend()) return false;
        $this->captured[] = [$mail->getToAddresses(),$mail->Body,$mail->getAttachments(),$mail->getCcAddresses(),$mail->getBccAddresses()];
        return true;
    }
}
function checkFactory(bool $ok, string $reason): void {
    if (!$ok) throw new RuntimeException($reason);
}
function deniedFactory(callable $fn, int $status): void {
    try { $fn(); } catch (Throwable $e) { if ($e->getCode()===$status) return; throw $e; }
    throw new RuntimeException("Expected failure $status");
}
$root = dirname(__DIR__);
$promo = realpath($root.'/../Promoflow_v1');
if (!$promo) throw new RuntimeException('Expected sibling Promoflow_v1 for integration tests.');
checkFactory(!class_exists('Manufacturers',false),'Dot63 must not load the directory or administrative write methods');
require_once $promo.'/model/promoflow/manufacturers.php';
$admin = new PDO('mysql:host=127.0.0.1;charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$name = 'dot63_manufacturers_test_'.bin2hex(random_bytes(6));
$temp = sys_get_temp_dir().'/'.$name;
$server = null;
$j = random_int(1800000000,1850000000);
$upload = $root.'/controller/uploads/job-artworks/'.$j;
$fixture = false;
$admin->exec("CREATE DATABASE $name CHARACTER SET utf8mb4");
try {
    $admin->exec("USE $name");
    foreach (['suppliers','products','orders','jobs','job_details','customers','variations','type_variations','prices'] as $table) {
        $admin->exec("CREATE TABLE $table LIKE dot63.$table");
    }
    $migration = file_get_contents($root.'/controller/config/migrations/20261230_manufacturers.sql');
    $admin->exec($migration);
    $admin->exec($migration);
    $admin->exec("CREATE TABLE Users (idUser INT PRIMARY KEY, email VARCHAR(100), role VARCHAR(40));
        INSERT INTO Users VALUES(1,'admin@example.test','admin'),(2,'viewer@example.test','staff');
        INSERT INTO suppliers (supplier_id,company_name,contact_name,email) VALUES
        (1,'West Print','Alex','west@example.test'),(2,'East Print','Ellis','east@example.test');
        INSERT INTO products (product_id,supplier_id,name,SKU) VALUES
        (1,1,'Printed lanyard','PRINT-01'),(2,1,'Woven wristband','BAND-02'),(3,2,'Private product','PRIVATE-03');
        INSERT INTO variations (variation_id,product_id,name,SKU) VALUES (1,1,'Ribbon','LY-15'),(2,2,'Blue','WR-01'),(3,3,'Private','PR-03');
        INSERT INTO customers (customer_id,name,email) VALUES (1,'Private Customer','private@example.test')");
    $address = json_encode(['country'=>'UK','town_city'=>'Bath','street_address_1'=>'10 Cedar Road','first_name'=>'Private','email'=>'private@example.test','phone'=>'08001234567']);
    $q=$admin->prepare("INSERT INTO orders (order_id,status,created_at,customer_id,currency,shipping_address_json)
        VALUES (?, ?,NOW(),1,'GBP',?)");
    $q->execute([12,'paid',$address]);
    $q->execute([11,'payment_pending',$address]);
    $admin->exec("UPDATE orders SET shipping_total = 0 WHERE order_id=12;
        UPDATE variations SET delivery_time_days=5, delivery_price=2, delivery_price_type='amount' WHERE variation_id=1;
        INSERT INTO prices (variation_id,min_quantity,max_quantity,price,delivery_time_days,delivery_price,delivery_price_type)
        VALUES (1,25,99,432.10,5,3,'amount')");
    $admin->exec("INSERT INTO jobs (job_id,order_id,status,quantity,price_per_unit,subtotal,pdf_artwork_link) VALUES
        ($j,12,'ordered',50,432.10,21605,'controller/uploads/job-artworks/$j/design.pdf'),
        (2,12,'ordered',30,80,2400,NULL),(3,12,'ordered',20,1,20,NULL),(4,11,'cart',10,5,50,NULL);
        INSERT INTO job_details (job_id,variation_id,name,quantity,price) VALUES
        ($j,1,'Navy 15 mm',50,432.10),(2,2,NULL,30,80),(3,3,NULL,20,1),(4,1,NULL,10,5)");
    checkFactory(!file_exists($upload) && mkdir($upload,0700),'Artwork fixture collision');
    $fixture = true;
    // Use a real one-page proof so the browser can check that the PDF is rendered.
    $stream = "0.11 0.22 0.38 rg 20 40 360 80 re f 1 1 1 rg BT /F1 24 Tf 140 72 Td (PRINT-01) Tj ET";
    $pdf = "%PDF-1.4\n";
    $xref = "xref\n0 6\n0000000000 65535 f \n";
    foreach ([
        '<< /Type /Catalog /Pages 2 0 R >>',
        '<< /Type /Pages /Count 1 /Kids [3 0 R] >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 400 160] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
        '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        '<< /Length '.strlen($stream)." >>\nstream\n$stream\nendstream",
    ] as $index => $object) {
        $xref .= sprintf("%010d 00000 n \n",strlen($pdf));
        $pdf .= ($index+1)." 0 obj\n$object\nendobj\n";
    }
    file_put_contents($upload.'/design.pdf',$pdf.$xref."trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n".strlen($pdf)."\n%%EOF\n");
    foreach (['DOT63','PROMOFLOW'] as $app) {
        foreach (['HOST'=>'127.0.0.1','NAME'=>$name,'USER'=>'root','PASSWORD'=>'','PORT'=>3306] as $key=>$value) putenv($app.'_DB_'.$key.'='.$value);
    }
    putenv('DOT63_SMTP_HOST=127.0.0.1');
    putenv('DOT63_SMTP_PORT=1');
    putenv('DOT63_SMTP_PASSWORD=mock');
    putenv('DOT63_SMTP_USERNAME=test@example.test');
    putenv('DOT63_SMTP_FROM_EMAIL=test@example.test');
    $directory = new Manufacturers($admin);
    $service = new ManufacturerOrders($admin);
    $scope = $service->forSupplier(1);
    $grant = ['supplier_id'=>1,'all_products'=>false,'allow_delivery'=>false,'products'=>[1]];
    $data = ['name'=>'Alpha Works','email'=>'alpha@example.test','active'=>true,'permissions'=>[$grant],'password'=>'FixturePass1234'];
    $id = $directory->save($data);
    $update = $data+['manufacturer_id'=>$id,'revision'=>1];
    deniedFactory(fn()=>$directory->save(array_replace($update,['permissions'=>[array_replace($grant,['products'=>[3]])]])),422);
    checkFactory($directory->profile($id)['revision']==1,'Partial permission update');
    $second = $directory->save(['name'=>'Beta Works','email'=>'beta@example.test','active'=>true,'permissions'=>[
        array_replace($grant,['all_products'=>true,'allow_delivery'=>true]),array_replace($grant,['supplier_id'=>2,'products'=>[3]])]]);
    $all = $service->allOrders(1,0,'#12');
    checkFactory($all['count']===1 && count($all['rows'][0]['suppliers'])===2,'Mixed order split or missing');
    checkFactory($service->allOrders(1,2,'')['count']===1,'Incorrect supplier filter');
    checkFactory(count($service->workspace($scope,12)['jobs'])===2,'Foreign job exposed');
    $input = ['jobs'=>[$j],'manufacturer_id'=>$id,'fields'=>['sku','specifications','artwork']];
    deniedFactory(fn()=>$service->workspace($scope,11),409);
    foreach ([['jobs'=>[3]],['jobs'=>[$j,2]],['fields'=>['price']],['fields'=>['delivery']]] as $bad) {
        deniedFactory(fn()=>$service->compose($scope,12,array_replace($input,$bad)),403);
    }
    $mail = new ManufacturerTestMail();
    $message = $service->compose($scope,12,$input);
    $key = bin2hex(random_bytes(16));
    $send = fn()=>$service->dispatch($message,$key,'supplier:1',[$mail,'sendManufacturerOrder']);
    $send();
    deniedFactory($send,409);
    [$to,$body,$files,$cc,$bcc] = $mail->captured[0];
    checkFactory(count($to)===1 && $to[0][0]==='alpha@example.test' && !$cc && !$bcc && count($files)===1,'Recipient or artwork scope');
    checkFactory(str_contains($body,'Navy 15 mm') && str_contains($body,'PRINT-01')
        && !preg_match('/Woven|Private|Cedar|\b432\b|\b21605\b|GBP|price|subtotal|payment|discount|@/i',$body),'Email data scope');
    $group = $service->compose($scope,12,['jobs'=>[$j,2],'manufacturer_id'=>$second,'fields'=>['delivery']]);
    checkFactory(str_contains($group['body'],'Cedar') && str_contains($group['body'],'Woven') && !preg_match('/08001234567|PRINT-01|private|@/i',$group['body']),'Optional fields');
    deniedFactory(fn()=>$service->dispatch($group,bin2hex(random_bytes(16)),'supplier:1',fn()=>false),503);
    checkFactory(array_column($service->workspace($scope,12)['history'],'status')===['failed','sent'],'History');
    $third = $directory->save(array_replace($data,['email'=>'remove@example.test','active'=>false]));
    checkFactory(!$directory->authenticate('remove@example.test',$data['password'],'127.0.0.1'),'Inactive manufacturer logged in');
    $login = $directory->authenticate($data['email'],$data['password'],'127.0.0.1');
    checkFactory($login['id']===$id && $login['revision']===1,'Invalid profile identity');
    deniedFactory(fn()=>$service->compose($scope,12,array_replace($input,['manufacturer_id'=>$third])),403);
    $directory->delete($third,1);
    checkFactory(count($directory->directory())===2,'Delete failed');
    echo "PASS migration, CRUD, isolation, permissions, grouped jobs, safe mail, artwork, history and duplicate protection\n";

    mkdir($temp,0700);
    mkdir($temp.'/web',0700);
    symlink($root,$temp.'/web/Dot63_v1');
    symlink($promo,$temp.'/web/Promoflow_v1');
    putenv('DOT63_APP_ROOT='.$root);
    putenv('PROMOFLOW_APP_ROOT='.$promo);
    putenv('DOT63_ASSET_BASE=/Dot63_v1');
    session_save_path($temp);
    $token = bin2hex(random_bytes(32));
    $sessions=[];
    foreach (['west','admin','viewer','east'] as $user) {
        session_id(bin2hex(random_bytes(16)));
        session_start();
        $sessions[$user]=session_id();
        $_SESSION=['login'=>in_array($user,['west','east']),'email'=>$user.'@example.test','is_logged'=>in_array($user,['admin','viewer']),
            'user_email'=>$user.'@example.test','dot63_csrf_token'=>$token,'promotion_access_csrf'=>$token];
        session_write_close();
    }
    $socket=stream_socket_server('tcp://127.0.0.1:0');
    $host=stream_socket_get_name($socket,false);
    fclose($socket);
    $log=['file',$temp.'/server.log','a'];
    $server=proc_open([PHP_BINARY,'-d','session.save_path='.$temp,'-S',$host,'-t',$temp.'/web'],[0=>['pipe','r'],1=>$log,2=>$log],$pipes,$temp);
    for ($i=0;$i<50;$i++) {
        if ($probe=@fsockopen('127.0.0.1',(int)explode(':',$host)[1])) {fclose($probe);break;}
        usleep(50000);
    }
    $call=static function (string $user,array $payload,int $expected=200,bool $promo=false,bool $csrf=true) use ($host,$sessions,$token) {
        $path = $promo?'/Promoflow_v1/controller/promoflow/manufacturers.php':'/Dot63_v1/controller/order/manufacturers.php';
        $curl=curl_init('http://'.$host.$path);
        if ($csrf) $payload['_csrf']=$token;
        curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_COOKIE=>'PHPSESSID='.$sessions[$user],
            CURLOPT_HTTPHEADER=>['Content-Type: application/json'],CURLOPT_POSTFIELDS=>json_encode($payload)]);
        $body=curl_exec($curl);
        $code=curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
        checkFactory($code===$expected && is_array(json_decode($body,true)),"$user $path expected $expected, got $code ".substr($body,0,200));
        return json_decode($body,true);
    };
    $call('viewer',['action'=>'directory'],403,true);
    $call('admin',['action'=>'directory'],419,true,false);
    $call('admin',['action'=>'directory'],200,true);
    foreach (['directory','editor','products','save','delete'] as $action) {
        $call('admin',['action'=>$action,'admin'=>true],400);
        $call('west',['action'=>$action],403,true);
    }
    $call('west',['action'=>'orders','admin'=>true],403);
    $call('admin',['action'=>'orders','admin'=>true]);
    $call('west',['action'=>'workspace','order_id'=>12,'supplier_id'=>2],403);
    $call('west',['action'=>'workspace','order_id'=>12],419,false,false);
    $payload=$input+['order_id'=>12];
    $call('east',['action'=>'preview']+$payload,403);
    $preview=$call('west',['action'=>'preview']+$payload);
    $send=['action'=>'send','request_id'=>$preview['request_id']]+$payload;
    $call('west',array_replace($send,['fields'=>[]]),409);
    $call('admin',['action'=>'save']+array_replace($update,['permissions'=>[]]),200,true);
    $call('west',$send,403);
    $directory->save(array_replace($update,['revision'=>2]));
    $call('west',$send,409);
    // The test server only connects to port 1 on loopback. It must never report a false success.
    $send['request_id']=$call('west',['action'=>'preview']+$payload)['request_id'];
    $call('west',$send,503);
    $call('west',$send,409);
    checkFactory($service->workspace($scope,12)['history'][0]['status']==='failed','SMTP failure was not recorded');
    echo "PASS HTTP roles, CSRF, altered requests, revocation after preview and SMTP failure handling\n";
    if (in_array('--browser',$argv,true)) {
        $browser=proc_open(['node',__DIR__.'/manufacturers_ui.cjs','http://'.$host,$sessions['admin'],$sessions['west']],
            [STDIN,STDOUT,STDERR],$pipes,$root);
        checkFactory(proc_close($browser)===0,'Browser checks failed');
    }
} finally {
    if (is_resource($server)) {proc_terminate($server);proc_close($server);}
    $admin->exec("DROP DATABASE $name");
    if ($fixture) {unlink($upload.'/design.pdf');rmdir($upload);}
    if (is_dir($temp)) {
        foreach (glob($temp.'/web/*')?:[] as $path) if (is_link($path)) unlink($path);
        if (is_dir($temp.'/web')) rmdir($temp.'/web');
        foreach (glob($temp.'/*')?:[] as $path) if (is_file($path)) unlink($path);
        rmdir($temp);
    }
}
