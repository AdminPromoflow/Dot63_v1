<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
ob_start();
require_once __DIR__.'/../model/supplier_workbook.php';
require_once __DIR__.'/../model/jobs.php';

$root=dirname(__DIR__);
$name='dot63_options_test_'.bin2hex(random_bytes(5));
$admin=new PDO('mysql:host=localhost;charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$files=[];
$server=null;$temp=sys_get_temp_dir().'/'.$name;
function checkOption(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message); }
function optionDraft(SupplierSheet $sheet): array { $s=$sheet->snapshot(); return ['rows'=>$s['rows'],'mode'=>$s['mode'],'version'=>$s['version']]; }
function optionCell(string $path,string $ref,string $value,string $part='sheet1.xml'): void {
    $zip=new ZipArchive();$zip->open($path);$doc=new DOMDocument();$doc->loadXML($zip->getFromName('xl/worksheets/'.$part));
    foreach ($doc->getElementsByTagName('c') as $cell) if ($cell->getAttribute('r')===$ref) {
        while ($cell->firstChild) $cell->removeChild($cell->firstChild);
        $cell->setAttribute('t','inlineStr');$text=$doc->createElement('is');$text->appendChild($doc->createElement('t',$value));$cell->appendChild($text);break;
    }
    $zip->addFromString('xl/worksheets/'.$part,$doc->saveXML());$zip->close();
}
try {
    $admin->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo=new PDO("mysql:host=localhost;dbname=$name;charset=utf8mb4",'root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $pdo->exec(file_get_contents($root.'/controller/config/mySQL.sql'));
    foreach (['20261109_add_delivery_price.sql','20261109_add_delivery_time_days.sql','20261110_add_delivery_options.sql','20261205_supplier_excel.sql'] as $migration) $pdo->exec(file_get_contents($root.'/controller/config/migrations/'.$migration));
    $pdo->exec("INSERT INTO suppliers(email,company_name)VALUES('options@example.test','Options test');
        INSERT INTO categories(name,approved)VALUES('Lanyards',1);
        INSERT INTO `groups`(name,category_id,approved)VALUES('Lanyards',1,1);
        INSERT INTO type_variations(type_name,category_id)VALUES('Material',1),('Safety Break',1),('Colour matching',1);
        INSERT INTO products(SKU,name,supplier_id,group_id,is_approved,status)VALUES('LANYARD-TEST','Lanyard',1,1,1,'2');
        INSERT INTO variations(SKU,name,product_id,parent_id,type_id,price_display_mode)VALUES
        ('ROOT','Default',1,NULL,NULL,'prices'),('RIBBED','Ribbed Polyester',1,1,1,'prices'),
        ('INCLUDED','Safety Break (included)',1,2,2,'variation'),('REMOVAL','Safety Break removal',1,2,2,'variation'),
        ('PANTONE','Pantone matching',1,2,3,'prices');
        INSERT INTO prices(variation_id,min_quantity,max_quantity,price)VALUES(2,1,NULL,6.05),(3,1,NULL,0),(4,1,NULL,0),(5,1,NULL,20)");
    $removal=new SupplierSheet($pdo,1,4,'prices');
    $pantone=new SupplierSheet($pdo,1,5,'prices');
    $variations=new SupplierSheet($pdo,1,2,'variations');

    $path=SupplierWorkbook::export($removal,optionDraft($removal));$files[]=$path;
    optionCell($path,'D2','-0.04');
    $import=SupplierWorkbook::import($removal,$path);
    checkOption($import['mode']==='variation'&&!$import['issues'],'Signed workbook import failed');
    $draft=optionDraft($removal);$draft['rows']=$import['rows'];$draft['mode']=$import['mode'];
    checkOption($removal->save($draft)['success'],'Negative option save failed');
    checkOption($removal->snapshot()['rows'][0]['price']==='-0.04','Negative amount was clamped');
    $draft=optionDraft($removal);$draft['mode']='prices';
    checkOption(!$removal->save($draft)['success'],'Unchanged negative row accepted as a base price');
    $draft['rows']=[];
    checkOption(!$removal->save($draft)['success'],'Omitted negative row accepted as a base price');
    $draft=optionDraft($removal);$draft['rows'][0]['price']='-0,04';
    checkOption($removal->validate($draft)['issues'][0]['proposal']==='-0.04','Signed correction lost its sign');

    $path=SupplierWorkbook::export($pantone,optionDraft($pantone));$files[]=$path;
    optionCell($path,'B2','Extra per design','sheet3.xml');
    $import=SupplierWorkbook::import($pantone,$path);
    checkOption($import['mode']==='one_off'&&!$import['issues'],'Workbook setting was not imported');
    checkOption($pantone->snapshot()['mode']==='prices','Import wrote to the database');
    $draft=optionDraft($pantone);$draft['rows']=$import['rows'];$draft['mode']=$import['mode'];
    checkOption($pantone->save($draft)['success'],'Per-design save failed');
    checkOption($pantone->snapshot()['mode']==='one_off','Per-design mode was not persisted');
    if (getenv('OPTION_TEST_OUTPUT')) { $export=SupplierWorkbook::export($pantone,optionDraft($pantone));$files[]=$export;copy($export,getenv('OPTION_TEST_OUTPUT').'/dot63-pantone-template.xlsx'); }
    $path=SupplierWorkbook::export($variations,optionDraft($variations));$files[]=$path;
    $import=SupplierWorkbook::import($variations,$path);
    checkOption(count($import['rows'])===5&&!$import['issues'],'Empty prepared rows were imported');
    checkOption($import['rows'][4]['price_display_mode']==='one_off','Variation mode lost on round trip');
    // Simulate the exact original Variations template schema (no Price type column).
    $oldPath=SupplierWorkbook::export($variations,optionDraft($variations));$files[]=$oldPath;
    $oldCells=SupplierWorkbook::readCells($oldPath);$token=$oldCells[2][13];
    $manifest=$variations->workbook($token);$manifest['version']=1;unset($manifest['mode'],$manifest['fields']['price_display_mode']);
    foreach ($manifest['rows'] as &$r) if ($r!==null) unset($r['price_display_mode']);unset($r);
    $pdo->prepare('UPDATE supplier_sheet_workbooks SET manifest=? WHERE token=?')->execute([json_encode($manifest),$token]);
    $zip=new ZipArchive();$zip->open($oldPath);$doc=new DOMDocument();$doc->loadXML($zip->getFromName('xl/worksheets/sheet1.xml'));
    foreach (iterator_to_array($doc->getElementsByTagName('c')) as $cell) {
        $ref=$cell->getAttribute('r');
        if (preg_match('/^L\d+$/',$ref)) $cell->parentNode->removeChild($cell);
        elseif (preg_match('/^[MN]\d+$/',$ref)) $cell->setAttribute('r',($ref[0]==='M'?'L':'M').substr($ref,1));
    }
    $zip->addFromString('xl/worksheets/sheet1.xml',$doc->saveXML());$zip->close();
    $oldImport=SupplierWorkbook::import($variations,$oldPath);
    checkOption(count($oldImport['rows'])===5&&!$oldImport['issues']&&$oldImport['rows'][4]['price_display_mode']==='one_off','Old variation template lost existing price types');
    $draft=optionDraft($variations);$draft['rows']=$oldImport['rows'];
    checkOption($variations->save($draft)['success'],'Old variation template cannot be saved');
    optionCell($path,'L5','Base price per unit');
    $draft=optionDraft($variations);$draft['rows']=SupplierWorkbook::import($variations,$path)['rows'];
    checkOption(!$variations->save($draft)['success'],'Variation worksheet allowed a negative base price');

    $path=SupplierWorkbook::export($pantone,optionDraft($pantone));$files[]=$path;
    optionCell($path,'B2','Extra per unit','sheet3.xml');
    $pdo->exec("UPDATE variations SET price_display_mode='prices' WHERE variation_id=5");
    checkOption(count(SupplierWorkbook::import($pantone,$path)['issues'])===1,'Concurrent price type edit was overwritten');
    $pdo->exec("UPDATE variations SET price_display_mode='one_off' WHERE variation_id=5");
    foreach (['-0.001','1000000','-1000000','NaN','=1+1'] as $amount) checkOption(!PriceType::validAmount($amount,'variation'),'Invalid amount accepted: '.$amount);
    echo "PASS signed XLSX import/save, per-design settings, empty rows, old templates, variation modes, negative-base protection and conflicts.\n";

    $jobs=new Jobs(new class($pdo) { private PDO $pdo; public function __construct(PDO $pdo){$this->pdo=$pdo;} public function getConnection(): PDO{return $this->pdo;} });
    $input=['sku'=>'LANYARD-TEST','price_id'=>1,'quantity'=>100,'variation_ids'=>[1,2,4,5,5]];
    $pdo->exec("UPDATE variations SET delivery_time_days=3 WHERE variation_id=2;
        UPDATE prices SET delivery_options=JSON_ARRAY(JSON_OBJECT('days',3,'type','amount','value',0),
            JSON_OBJECT('days',7,'type','amount','value',0)) WHERE price_id=1;
        UPDATE prices SET delivery_time_days=3 WHERE variation_id=5");
    $selected=$jobs->addProductToJobs($input+['delivery_time_days'=>'3'],'delivery@example.test');
    checkOption($selected['success'] && $selected['subtotal']===621.0,'Selected delivery changed job pricing');
    $selectedId=(int)$selected['job_id'];
    checkOption((string)$pdo->query("SELECT delivery_time_days FROM jobs WHERE job_id=$selectedId")->fetchColumn()==='3','Delivery selection not saved');
    foreach (['7','2','-1','1.5'] as $days) {
        $rejected=$jobs->addProductToJobs($input+['delivery_time_days'=>$days],'delivery@example.test');
        checkOption(!$rejected['success'] && $rejected['status']===422,'Invalid delivery accepted');
    }
    $pdo->exec("UPDATE prices SET delivery_time_days=7 WHERE variation_id=5");
    checkOption(!$jobs->updateCartItem($selectedId,200,'delivery@example.test')['success'],'Changed tier silently kept unavailable delivery');
    $pdo->exec("UPDATE prices SET delivery_time_days=NULL WHERE variation_id=5;
        UPDATE variations SET delivery_time_days=NULL WHERE variation_id=2;
        UPDATE prices SET delivery_options=NULL WHERE price_id=1");
    echo "PASS selected delivery time, option intersection, tier validation and unchanged subtotal.\n";
    $job=$jobs->addProductToJobs($input,'buyer@example.test');
    checkOption($job['success']&&$job['subtotal']===621.0&&$job['price_per_unit']===6.01,'100 units: expected (6.05 - .04) * 100 + 20');
    $id=(int)$job['job_id'];
    checkOption($pdo->query("SELECT quantity FROM job_details WHERE job_id=$id AND variation_id=5")->fetchColumn()==='1','Pantone detail should have quantity 1');
    checkOption($pdo->query("SELECT price FROM job_details WHERE job_id=$id AND variation_id=4")->fetchColumn()==='-0.04','Stored discount lost its sign');
    $updated=$jobs->updateCartItem($id,200,'buyer@example.test');
    checkOption($updated['success']&&$updated['subtotal']===1222.0&&$updated['extras_per_design']===20.0,'Quantity change multiplied the Pantone fee');
    $cart=$jobs->getCartItems('buyer@example.test');
    checkOption($cart['success']&&$cart['items'][0]['extras_per_design']===20.0,'Cart reload lost the one-off fee');
    $input['variation_ids']=[1,2,3];
    $included=$jobs->addProductToJobs($input,'included@example.test');
    checkOption($included['success']&&$included['subtotal']===605.0,'Included option changed the base price');
    $input['variation_ids']=[1,2,3,5];
    $design=$jobs->addProductToJobs($input,'another-design@example.test');
    checkOption($design['success']&&$design['subtotal']===625.0,'Separate design did not receive one fee');
    $input['price_id']=4;
    checkOption(!$jobs->addProductToJobs($input,'buyer@example.test')['success'],'Pantone accepted as base price');
    $pdo->exec('UPDATE prices SET max_quantity=150 WHERE variation_id=4');
    checkOption(!$jobs->updateCartItem($id,200,'buyer@example.test')['success'],'Negative option with no matching tier was treated as free');
    $pdo->exec('UPDATE prices SET max_quantity=NULL WHERE variation_id=4');
    $order=$jobs->checkoutCart('buyer@example.test');
    checkOption($order['success']&&$order['subtotal']===1222.0,'Checkout lost the per-design fee');
    echo "PASS 100/200-unit totals, stored discount, one fee per design, reload, unavailable tiers and checkout subtotal.\n";

    mkdir($temp,0700);session_save_path($temp);
    $sessions=[];
    foreach (['supplier'=>['login'=>true,'email'=>'options@example.test'],'review'=>['is_logged'=>true,'user_email'=>'reviewer@example.test']] as $role=>$data) {
        $sessions[$role]='options'.bin2hex(random_bytes(8));session_id($sessions[$role]);session_start();$sessions[$role]=session_id();$_SESSION=$data;session_write_close();
    }
    $socket=stream_socket_server('tcp://127.0.0.1:0');$port=(int)substr(strrchr(stream_socket_get_name($socket,false),':'),1);fclose($socket);
    $env=array_merge(getenv(),['DOT63_DB_HOST'=>'localhost','DOT63_DB_NAME'=>$name,'DOT63_DB_USER'=>'root','DOT63_DB_PASSWORD'=>'']);
    $server=proc_open([PHP_BINARY,'-d','session.save_path='.$temp,'-S','127.0.0.1:'.$port,'-t',$root],[0=>['pipe','r'],1=>['file',$temp.'/server.log','a'],2=>['file',$temp.'/server.log','a']],$pipes,$root,$env);
    for ($i=0;$i<50;$i++) { $socket=@fsockopen('127.0.0.1',$port,$errno,$error,0.1);if($socket){fclose($socket);break;}usleep(20000); }
    $pdo->exec('UPDATE prices SET min_quantity=20 WHERE variation_id=4');
    foreach ([10,100] as $quantity) {
        $responses=[];
        foreach (['supplier','customer','review'] as $role) {
            $curl=curl_init('http://127.0.0.1:'.$port.'/controller/order/product.php');
            curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>10,CURLOPT_POST=>true,CURLOPT_HTTPHEADER=>['Content-Type: application/json'],CURLOPT_COOKIE=>isset($sessions[$role])?'PHPSESSID='.$sessions[$role]:'',CURLOPT_POSTFIELDS=>json_encode(['action'=>'get_'.$role.'_variation_prices','sku'=>'LANYARD-TEST','ids'=>[3,4,5],'quantity'=>$quantity])]);
            $body=curl_exec($curl);$status=curl_getinfo($curl,CURLINFO_HTTP_CODE);curl_close($curl);
            $response=json_decode((string)$body,true);checkOption($status===200&&!empty($response['success']),$role.' extras endpoint failed: '.substr((string)$body,0,200));
            $responses[]=$response;
        }
        checkOption($responses[0]===$responses[1]&&$responses[0]===$responses[2],'Preview APIs disagree on prices');
        $byId=array_column($responses[0]['prices'],null,'variation_id');
        checkOption($byId[5]['price']==20&&$byId[5]['price_display_mode']==='one_off','API lost per-design type');
        checkOption(in_array(4,$responses[0]['priced_variation_ids'],true),'API did not recognise a configured negative price');
        checkOption($quantity===10?!isset($byId[4]):$byId[4]['price']==-0.04,'API lost the discount or its quantity restriction');
    }
    echo "PASS supplier/customer/reviewer HTTP: signed prices, per-design types and quantity availability.\n";
} finally {
    if (is_resource($server)) { proc_terminate($server);proc_close($server); }
    foreach (glob($temp.'/*') ?: [] as $path) @unlink($path);if(is_dir($temp))@rmdir($temp);
    foreach ($files as $path) @unlink($path);
    $admin->exec("DROP DATABASE IF EXISTS `$name`");
}
