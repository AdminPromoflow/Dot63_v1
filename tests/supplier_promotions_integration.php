<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
$root = dirname(__DIR__);
$flow = dirname($root) . '/Promoflow_v1';
$suffix = bin2hex(random_bytes(5));
$dbName = 'dot63_promotions_test_' . $suffix;
$flowDb = 'promoflow_promotions_test_' . $suffix;
$temp = sys_get_temp_dir() . '/' . $dbName;
$servers = [];
$adminDb = new PDO('mysql:host=localhost;charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
mkdir($temp, 0700);
function promoCheck(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
function promoReject(callable $run, int $status): void {
    try { $run(); } catch (Throwable $e) { promoCheck($e->getCode() === $status, $e->getMessage()); return; }
    throw new RuntimeException('Expected rejection: ' . $status);
}
try {
    $adminDb->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4; CREATE DATABASE `$flowDb` CHARACTER SET utf8mb4");
    foreach (['DOT63_DB_HOST'=>'localhost','DOT63_DB_NAME'=>$dbName,'DOT63_DB_USER'=>'root','DOT63_DB_PASSWORD'=>'',
        'PROMOFLOW_DB_HOST'=>'localhost','PROMOFLOW_DB_NAME'=>$flowDb,'PROMOFLOW_DB_USER'=>'root','PROMOFLOW_DB_PASSWORD'=>'',
        'DOT63_APP_ROOT'=>$root,'DOT63_ASSET_BASE'=>'/dot63'] as $key=>$value) putenv($key.'='.$value);
    require_once $root . '/controller/config/database.php';
    require_once $root . '/model/supplier_promotions.php';
    require_once $root . '/model/jobs.php';
    require_once $root . '/model/checkout_payments.php';
    $database = new Database(); $pdo = $database->getConnection();
    $pdo->exec(file_get_contents($root . '/controller/config/mySQL.sql'));
    $pdo->exec(file_get_contents($root . '/controller/config/migrations/20261126_supplier_promotions.sql'));
    // Exercise an upgrade from the deployed percentage-only schema.
    $pdo->exec('ALTER TABLE supplier_promotions DROP COLUMN discount_type, DROP COLUMN discount_value');
    $adminDb->exec("CREATE TABLE `$flowDb`.Users (idUser INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(50), email VARCHAR(100), role VARCHAR(50), password TEXT, imageURL TEXT);
        INSERT INTO `$flowDb`.Users (name,email,role) VALUES ('Admin','admin@example.test','Admin'),('Staff','staff@example.test','.63')");
    $pdo->exec("INSERT INTO suppliers (company_name,email) VALUES ('Northwind Studio','supplier@example.test'),('Coastal Print','other@example.test');
        INSERT INTO customers (name,email) VALUES ('Amelia Carter','amelia@example.test'),('Daniel Wilson','daniel@example.test'),('Olivia Bennett','olivia@example.test');
        INSERT INTO products (SKU,name,supplier_id) VALUES ('PROMO-A','Supplier A product',1),('PROMO-B','Supplier B product',2);
        INSERT INTO variations (SKU,product_id,name) VALUES ('V-A',1,'Default'),('V-B',2,'Default'),('V-A2',1,'Extra');
        INSERT INTO jobs (status,notes,quantity,subtotal) VALUES ('cart','Customer session: amelia@example.test.',1,100),('cart','Customer session: amelia@example.test.',1,200);
        INSERT INTO job_details (job_id,variation_id) VALUES (1,1),(1,3),(2,2);
        INSERT INTO addresses (first_name,last_name,customer_id) VALUES ('Amelia','Carter',1)");
    $pdo->exec("INSERT INTO supplier_promotions (supplier_id,customer_id,code,discount_percentage) VALUES (1,1,'EXISTING8',8)");
    for ($i=0; $i<2; $i++) $pdo->exec(file_get_contents($root . '/controller/config/migrations/20261126_supplier_promotion_amounts.sql'));
    $model = new SupplierPromotions($pdo);
    $individual = ['scope'=>'customer','customer_id'=>1,'code'=>'amelia10','discount_percentage'=>'10','is_active'=>true];
    promoReject(fn()=>$model->save(1,$individual),403);
    $model->setAccess(1,1,true,'admin@example.test');
    promoCheck($model->dashboard(1)['customers'][0]['discount_type']==='percentage' && (float)$model->dashboard(1)['customers'][0]['discount_value']===8.0,'Upgrade changed an existing percentage.');
    promoCheck((float)$model->forCart('EXISTING8','amelia@example.test',[1,2])['discount_value']===8.0,'Existing percentage code stopped working.');
    $model->save(1,$individual);
    promoCheck($model->dashboard(1)['customers'][0]['code']==='AMELIA10','Code was not normalized.');
    promoCheck(count($model->dashboard(1)['customers'])===1 && !$model->dashboard(2)['customers'],'Customer authorization leaked.');
    foreach (['0','100.01','1.001','nan','-1'] as $discount) promoReject(fn()=>$model->save(1,array_merge($individual,['discount_percentage'=>$discount])),422);
    promoReject(fn()=>$model->save(1,array_merge($individual,['code'=>'<script>'])),422);
    $model->setAccess(2,1,true,'admin@example.test');
    promoReject(fn()=>$model->save(2,$individual),409);
    promoCheck((float)$model->forCart('AMELIA10','amelia@example.test',[1,2])['discount_value']===10.0,'Mixed-supplier cart discount or duplicated details are wrong.');
    promoReject(fn()=>$model->forCart('AMELIA10','daniel@example.test',[1,2]),422);
    promoReject(fn()=>$model->forCart('AMELIA10','amelia@example.test',[2]),422);
    $all = ['scope'=>'all','code'=>'EVERYONE15','discount_percentage'=>'15','is_active'=>true];
    $model->save(1,$all);
    $model->setAccess(1,2,true,'admin@example.test');
    promoCheck((float)$model->forCart('EVERYONE15','daniel@example.test',[1])['discount_value']===15.0,'All did not include newly approved customers.');
    $model->save(1,array_merge($all,['is_active'=>false]));
    promoReject(fn()=>$model->forCart('EVERYONE15','amelia@example.test',[1]),422);
    $model->save(1,$all);
    $jobs = new Jobs($database);
    promoCheck($jobs->validatePromotion('AMELIA10','amelia@example.test')['discount_value']===10.0,'Cart did not resolve the supplier code.');
    promoCheck(!$jobs->validatePromotion('AMELIA10','daniel@example.test')['success'],'Cart accepted another customer.');
    $stripe = new class {
        public $paymentIntents;
        public function __construct() { $this->paymentIntents = new class {
            public function create($params,$options) { return (object)['id'=>'pi_promo_test','client_secret'=>'test','status'=>'requires_payment_method','amount'=>$params['amount']]; }
            public function retrieve($id,$params) { return (object)['id'=>$id,'client_secret'=>'test','status'=>'requires_payment_method']; }
            public function update($id,$params) { return (object)['id'=>$id,'client_secret'=>'test','status'=>'requires_payment_method']; }
        }; }
    };
    $payments = new CheckoutPayments($database,$stripe);
    $payment = $payments->preparePayment(1,'amelia@example.test',1,'AMELIA10');
    promoCheck($payment['amount']===29000 && (float)$payment['discount']===10.0,'Checkout charged an incorrect amount.');
    $fixed = array_merge($individual, ['discount_type'=>'fixed','discount_value'=>'12.34']);
    foreach (['0','-1','1.001','1e2','100000000',[],true] as $value) promoReject(fn()=>$model->save(1,array_merge($fixed,['discount_value'=>$value])),422);
    promoReject(fn()=>$model->save(1,array_merge($fixed,['discount_type'=>'invalid'])),422);
    promoReject(fn()=>$model->save(1,array_merge($fixed,['discount_type'=>'percentage','discount_value'=>'100.01'])),422);
    $model->save(1,$fixed);
    promoCheck($model->dashboard(1)['customers'][0]['discount_type']==='fixed' && (float)$model->dashboard(1)['customers'][0]['discount_value']===12.34,'Fixed amount did not persist.');
    promoCheck((float)$jobs->validatePromotion('AMELIA10','amelia@example.test')['discount_value']===12.34,'Cart miscalculated fixed discount with duplicate job details.');
    $payment=$payments->preparePayment(1,'amelia@example.test',1,'AMELIA10');
    promoCheck($payment['amount']===28766 && (float)$payment['discount']===12.34,'Fixed discount checkout rounding failed.');
    $model->save(1,array_merge($fixed,['discount_value'=>'125.50']));
    promoCheck((float)$model->forCart('AMELIA10','amelia@example.test',[1,2])['discount_value']===100.0,'Fixed discount spilled into another supplier subtotal.');
    $payment=$payments->preparePayment(1,'amelia@example.test',1,'AMELIA10');
    promoCheck($payment['amount']===20000 && (float)$payment['discount']===100.0,'Checkout did not cap fixed discount to eligible products.');
    promoReject(fn()=>$model->forCart('AMELIA10','daniel@example.test',[1,2]),422);
    promoReject(fn()=>$model->forCart('AMELIA10','amelia@example.test',[2]),422);
    $fixedAll=array_merge($all,['discount_type'=>'fixed','discount_value'=>'25.50']);
    $model->save(1,$fixedAll);
    promoCheck((float)$model->forCart('EVERYONE15','daniel@example.test',[1,2])['discount_value']===25.5,'All fixed offer was not shared.');
    $model->setAccess(1,3,true,'admin@example.test');
    promoCheck((float)$model->forCart('EVERYONE15','olivia@example.test',[1,2])['discount_value']===25.5,'All fixed offer did not include a later approval.');
    $model->setAccess(1,3,false,'admin@example.test');
    $model->save(1,array_merge($fixedAll,['is_active'=>false]));
    promoReject(fn()=>$model->forCart('EVERYONE15','amelia@example.test',[1]),422);
    $model->save(1,$all);
    $model->save(1,$individual);
    promoCheck((float)$model->forCart('AMELIA10','amelia@example.test',[1,2])['discount_value']===10.0,'Switching back to percentage retained the fixed amount.');
    $model->setAccess(1,1,false,'admin@example.test');
    promoCheck(!$model->dashboard(1)['customers'] || count($model->dashboard(1)['customers'])===1,'Revoked customer remained visible.');
    promoReject(fn()=>$model->forCart('EVERYONE15','amelia@example.test',[1]),422);
    try { $payments->preparePayment(1,'amelia@example.test',1,'EVERYONE15'); throw new RuntimeException('Revoked checkout accepted.'); }
    catch (CheckoutPaymentException $e) { promoCheck($e->httpStatus()===422,'Wrong revoked checkout response.'); }
    $model->setAccess(1,1,true,'admin@example.test');
    promoCheck($model->forCart('AMELIA10','amelia@example.test',[1])===null,'Reapproval restored a removed individual code.');
    $model->save(1,$individual);
    $pdo->exec("INSERT INTO promotions (name,discount_type,discount_value) VALUES ('LEGACY5','fixed',5)");
    promoCheck((float)$jobs->validatePromotion('LEGACY5','amelia@example.test')['discount_value']===5.0,'Legacy codes stopped working.');
    promoReject(fn()=>$model->save(1,array_merge($all,['code'=>'LEGACY5'])),409);

    session_save_path($temp); $csrf=bin2hex(random_bytes(32)); $sessions=[];
    foreach (['supplier'=>['login'=>true,'email'=>'supplier@example.test'], 'other'=>['login'=>true,'email'=>'other@example.test'],
        'admin'=>['is_logged'=>true,'user_email'=>'admin@example.test'], 'staff'=>['is_logged'=>true,'user_email'=>'staff@example.test'],
        'customer'=>['customer_login'=>true,'customer_email'=>'amelia@example.test']] as $role=>$values) {
        $sessions[$role]='promo'.$role.$suffix;
        session_id($sessions[$role]); session_start(); $sessions[$role]=session_id(); $_SESSION=$values+['dot63_csrf_token'=>$csrf,'promotion_access_csrf'=>$csrf]; session_write_close();
    }
    echo "PASS model/cart/checkout: schema upgrade, percentage and fixed discounts, rounding, supplier caps, scoped customers, validation, All, future approvals, revocation and legacy codes.\n";
    $router = $temp.'/router.php';
    file_put_contents($router, '<?php
$path=parse_url($_SERVER["REQUEST_URI"],PHP_URL_PATH);
if (strpos($path,"/__test/")===0) {
  $role=substr($path,8); $sessions='.var_export($sessions,true).';
  if (!isset($sessions[$role])) {http_response_code(404);return;}
  session_id($sessions[$role]);session_start();session_write_close();
  setcookie("PHPSESSID",$sessions[$role],["path"=>"/","httponly"=>true,"samesite"=>"Lax"]);
  header("Location: ".($role==="admin"||$role==="staff"?"/view/supplier_promotions/index.php":"/view/promotions_supplier/index.php"));return;
}
if (strpos($path,"/dot63/")===0) {
  $file=realpath(getenv("DOT63_APP_ROOT").substr($path,6));
  if ($file && strpos($file,realpath(getenv("DOT63_APP_ROOT"))."/")===0 && in_array(pathinfo($file,PATHINFO_EXTENSION),["css","js"],true)) {
    header("Content-Type: ".(substr($file,-3)==="css"?"text/css":"text/javascript"));readfile($file);return;
  }
  http_response_code(404);return;
}
return false;');
    $ports=[];
    foreach ([$root,$flow] as $directory) {
        $socket=stream_socket_server('tcp://127.0.0.1:0'); $port=(int)substr(strrchr(stream_socket_get_name($socket,false),':'),1); fclose($socket);
        $ports[]=$port;
        $servers[]=proc_open([PHP_BINARY,'-d','session.save_path='.$temp,'-S','127.0.0.1:'.$port,'-t',$directory,$router],
            [0=>['pipe','r'],1=>['file',$temp.'/'.$port.'.log','a'],2=>['file',$temp.'/'.$port.'.log','a']],$pipes,$directory,getenv());
        for($i=0;$i<50;$i++){ $socket=@fsockopen('127.0.0.1',$port,$no,$error,.1); if($socket){fclose($socket);break;} usleep(20000); }
    }
    $request=static function(bool $flowApi, string $role, array $data, bool $validCsrf=true, ?string $path=null) use ($ports,$sessions,$csrf): array {
        $curl=curl_init('http://127.0.0.1:'.$ports[$flowApi?1:0].($path ?? ($flowApi?'/controller/dot63/promotions.php':'/controller/promotions/supplier.php')));
        $data['_csrf']=$validCsrf?$csrf:'bad';
        curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_HTTPHEADER=>['Content-Type: application/json'],CURLOPT_POSTFIELDS=>json_encode($data),CURLOPT_COOKIE=>'PHPSESSID='.($sessions[$role]??''),CURLOPT_TIMEOUT=>10]);
        $body=curl_exec($curl);$code=curl_getinfo($curl,CURLINFO_HTTP_CODE);curl_close($curl);
        $result=json_decode((string)$body,true);
        promoCheck(is_array($result),'Invalid JSON: '.substr((string)$body,0,250));return [$code,$result];
    };
    foreach (['','customer','staff'] as $role) promoCheck($request(false,$role,['action'=>'list'])[0]===401,'Non-supplier access accepted.');
    foreach (['','supplier','customer','staff'] as $role) promoCheck(in_array($request(true,$role,['action'=>'suppliers'])[0],[401,403],true),'Non-admin access accepted.');
    $result=$request(false,'supplier',['action'=>'list','supplier_id'=>2]);
    promoCheck($result[0]===200 && count($result[1]['customers'])===2,'Supplier list or identity isolation failed: '.json_encode($result));
    promoCheck($request(false,'supplier',['action'=>'save']+$individual,false)[0]===419,'Supplier CSRF bypass.');
    promoCheck($request(true,'admin',['action'=>'set_access','supplier_id'=>1,'customer_id'=>3,'approved'=>true],false)[0]===419,'Admin CSRF bypass.');
    promoCheck($request(false,'supplier',['action'=>'save']+array_merge($individual,['customer_id'=>3]))[0]===403,'Unapproved customer write allowed.');
    promoCheck($request(true,'admin',['action'=>'set_access','supplier_id'=>1,'customer_id'=>3,'approved'=>true])[0]===200,'Admin approval failed.');
    promoCheck(count($request(false,'supplier',['action'=>'list'])[1]['customers'])===3,'Approval not shared between apps.');
    promoCheck($request(true,'admin',['action'=>'save_promotion','supplier_id'=>1]+array_merge($individual,['discount_percentage'=>'12.5']))[0]===200,'Admin promotion editing failed.');
    promoCheck((float)$request(false,'supplier',['action'=>'list'])[1]['customers'][0]['discount_percentage']===12.5,'Admin edits did not appear in Dot63.');
    promoCheck($request(false,'supplier',['action'=>'save','supplier_id'=>2]+array_merge($individual,['discount_percentage'=>'10']))[0]===200,'Supplier save failed.');
    promoCheck($model->dashboard(2)['customers'][0]['code']===null,'Supplier changed another supplier via supplied ID.');
    promoCheck($request(true,'admin',['action'=>'save_promotion','supplier_id'=>1]+$fixed)[0]===200,'Admin fixed promotion editing failed.');
    $shared=$request(false,'supplier',['action'=>'list'])[1]['customers'][0];
    promoCheck($shared['discount_type']==='fixed' && (float)$shared['discount_value']===12.34,'Admin fixed discount did not reach Dot63.');
    promoCheck($request(false,'supplier',['action'=>'save']+$fixedAll)[0]===200,'Supplier All fixed save failed.');
    $shared=$request(true,'admin',['action'=>'list','supplier_id'=>1])[1]['promotions']['all'];
    promoCheck($shared['discount_type']==='fixed' && (float)$shared['discount_value']===25.5,'Supplier All fixed discount did not reach Promo Flow.');
    $adminDb->exec("UPDATE `$flowDb`.Users SET role='.63' WHERE email='admin@example.test'");
    promoCheck($request(true,'admin',['action'=>'suppliers'])[0]===403,'Stale session retained administrator access.');
    $adminDb->exec("UPDATE `$flowDb`.Users SET role='Admin' WHERE email='admin@example.test'");
    promoCheck($request(true,'staff',['action'=>'createUser','name'=>'Intruder','email'=>'intruder@example.test','password'=>'test123456','role'=>'Admin'],true,'/controller/promoflow/user.php')[0]===403,'Staff could self-promote through User Manager.');
    echo "PASS HTTP: supplier ownership, administrator role checks, role revocation, CSRF, customer approval, shared promotion edits and privilege escalation protection.\n";
    $model->setAccess(1,3,false,'admin@example.test');
    if(in_array('--serve',$argv,true)) {
        echo 'DOT63 http://127.0.0.1:'.$ports[0]."/__test/supplier\n";
        echo 'PROMOFLOW http://127.0.0.1:'.$ports[1]."/__test/admin\n";
        echo "Press Enter after browser QA.\n"; fgets(STDIN);
    }
} finally {
    foreach($servers as $server) if(is_resource($server)){proc_terminate($server);proc_close($server);}
    $adminDb->exec("DROP DATABASE IF EXISTS `$dbName`; DROP DATABASE IF EXISTS `$flowDb`");
    foreach(glob($temp.'/*') as $file) unlink($file); rmdir($temp);
}
