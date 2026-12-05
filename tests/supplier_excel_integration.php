<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
require_once __DIR__.'/../model/supplier_workbook.php';
require_once __DIR__.'/../controller/security/uploads.php';
$root=dirname(__DIR__); $name='dot63_sheet_test_'.bin2hex(random_bytes(5));
$admin=new PDO('mysql:host=localhost;charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$admin->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$temp=sys_get_temp_dir().'/'.$name;mkdir($temp,0700);$server=null;$workbooks=[];
function sheetCheck(bool $yes,string $message): void {if(!$yes)throw new RuntimeException($message);}
function sheetDraft(SupplierSheet $sheet): array {$s=$sheet->snapshot();return ['rows'=>$s['rows'],'mode'=>$s['mode'],'version'=>$s['version'],'selected_key'=>'r:2'];}
function editSheetCell(string $path,string $ref,string $value): void {
    $z=new ZipArchive();$z->open($path);$d=new DOMDocument();$d->loadXML($z->getFromName('xl/worksheets/sheet1.xml'));
    foreach($d->getElementsByTagName('c') as $c)if($c->getAttribute('r')===$ref){while($c->firstChild)$c->removeChild($c->firstChild);$c->setAttribute('t','inlineStr');$is=$d->createElement('is');$t=$d->createElement('t');$t->appendChild($d->createTextNode($value));$is->appendChild($t);$c->appendChild($is);break;}
    $z->addFromString('xl/worksheets/sheet1.xml',$d->saveXML());$z->close();
}
try {
    $pdo=new PDO("mysql:host=localhost;dbname=$name;charset=utf8mb4",'root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $pdo->exec(file_get_contents($root.'/controller/config/mySQL.sql'));
    foreach (['20261109_add_delivery_price.sql','20261109_add_delivery_time_days.sql','20261110_add_delivery_options.sql'] as $migration) $pdo->exec(file_get_contents($root.'/controller/config/migrations/'.$migration));
    $pdo->exec(file_get_contents($root.'/controller/config/migrations/20261205_supplier_excel.sql'));
    $pdo->exec("INSERT INTO suppliers(email,company_name)VALUES('sheet@example.test','Excel test'),('other@example.test','Other');INSERT INTO categories(name,approved)VALUES('Textiles',1);INSERT INTO `groups`(name,category_id,approved)VALUES('Shirts',1,1);INSERT INTO type_variations(type_name,category_id)VALUES('Colour',1),('Size',1);INSERT INTO products(SKU,name,supplier_id,group_id)VALUES('SHEET-TEST','Cotton T-shirt',1,1),('OTHER-TEST','Other product',2,1);INSERT INTO variations(SKU,name,product_id,parent_id,type_id,price_display_mode)VALUES('ROOT','Default',1,NULL,NULL,'prices'),('BLUE','Blue',1,1,1,'prices'),('SMALL','Small',1,2,2,'prices'),('OTHER','Default',2,NULL,NULL,'prices');INSERT INTO prices(variation_id,min_quantity,max_quantity,price)VALUES(2,1,49,3.50),(2,50,100,2.50);INSERT INTO items(variation_id,name)VALUES(3,'Child item')");
    $variations=new SupplierSheet($pdo,1,2,'variations');$prices=new SupplierSheet($pdo,1,2,'prices');
    $d=sheetDraft($prices);$d['rows'][0]['price']='3.75';sheetCheck($prices->save($d)['success'],'Price save failed');
    sheetCheck(array_column($prices->snapshot()['rows'],'id')===['1','2'],'Price IDs changed');
    $d=sheetDraft($prices);$d['rows'][0]['max_quantity']='0';$d['rows'][1]['price']='-2';$before=$prices->snapshot()['version'];$r=$prices->save($d);
    sheetCheck(!$r['success']&&count($r['issues'])>=2,'All errors were not returned');sheetCheck($prices->snapshot()['version']===$before,'Invalid batch wrote data');
    $d=sheetDraft($prices);$d['rows']=[$d['rows'][0]];sheetCheck($prices->save($d)['success']&&count($prices->snapshot()['rows'])===2,'Omission deleted a price');
    $d=sheetDraft($variations);$d['rows'][1]['parent_key']='r:3';sheetCheck(count(array_filter($variations->validate($d)['issues'],fn($i)=>$i['field']==='parent_key'))>0,'Cycle accepted');
    $d=sheetDraft($variations);$d['rows'][1]['type_id']='999';sheetCheck(count($variations->validate($d)['issues'])>0,'Foreign type accepted');
    $d=sheetDraft($variations);$d['rows'][0]['name']='Renamed';sheetCheck(count($variations->validate($d)['issues'])>0,'Default renamed');
    $impact=$variations->deletionImpact(['r:2']);sheetCheck(count($impact['rows'])===2&&$impact['rows'][1]['counts']['items']===1,'Cascade preview incomplete');
    sheetCheck($variations->deletionImpact(['r:1'])['blocked'],'Default deletion permitted');
    $d=sheetDraft($variations);foreach($d['rows']as &$row)if(in_array($row['key'],['r:2','r:3'],true))$row['_deleted']=true;unset($row);
    sheetCheck(!$variations->save($d)['success'],'Unconfirmed delete accepted');
    $d=sheetDraft($variations);$parent=['key'=>'n:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa','id'=>'','sku'=>'','name'=>'Red','type_id'=>'1','parent_key'=>'r:1','image'=>'','pdf_artwork'=>'','name_pdf_artwork'=>'','delivery_time_days'=>'','delivery_price'=>'','delivery_price_type'=>'percentage'];
    $child=$parent;$child['key']='n:bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';$child['name']='Large';$child['type_id']='2';$child['parent_key']=$parent['key'];$d['rows'][]=$child;$d['rows'][]=$parent;
    $parentWorkbook=SupplierWorkbook::export($variations,$d);$workbooks[]=$parentWorkbook;
    sheetCheck($variations->save($d)['success'],'New parent/child save failed');$created=$pdo->query("SELECT c.parent_id,p.variation_id FROM variations c JOIN variations p ON p.name='Red' WHERE c.name='Large'")->fetch();sheetCheck($created['parent_id']===$created['variation_id'],'New parent mapping lost');
    $parentImport=SupplierWorkbook::import($variations,$parentWorkbook);sheetCheck(!$parentImport['issues'],'Reimport of saved new parent/child reported a false conflict');
    $d=sheetDraft($prices);$path=SupplierWorkbook::export($prices,$d);$workbooks[]=$path;$zip=new ZipArchive();$zip->open($path);$xml=$zip->getFromName('xl/worksheets/sheet1.xml');$styles=$zip->getFromName('xl/styles.xml');$zip->close();
    sheetCheck(strpos($xml,'sheetProtection')!==false&&strpos($styles,'locked="0"')!==false,'Worksheet protection missing');
    sheetCheck(count(SupplierWorkbook::import($prices,$path)['rows'])===2,'Unchanged workbook import failed');
    editSheetCell($path,'B4','101');editSheetCell($path,'C4','500');editSheetCell($path,'D4','1.90');
    $import=SupplierWorkbook::import($prices,$path);sheetCheck(count($import['rows'])===3&&!$import['issues'],'New Excel row not detected');$d=sheetDraft($prices);$d['rows']=$import['rows'];sheetCheck($prices->save($d)['success'],'Imported row save failed');
    $import=SupplierWorkbook::import($prices,$path);$d=sheetDraft($prices);$d['rows']=$import['rows'];sheetCheck($prices->save($d)['success']&&count($prices->snapshot()['rows'])===3,'Reimport duplicated a new row');
    $pdo->exec('UPDATE prices SET price=2.50 WHERE price_id=3');$repeat=SupplierWorkbook::import($prices,$path);sheetCheck(count(array_filter($repeat['issues'],fn($i)=>$i['code']==='conflict'&&$i['key']==='r:3'))>0,'Repeated new row silently overwrote a later edit');$pdo->exec('UPDATE prices SET price=1.90 WHERE price_id=3');
    editSheetCell($path,'A2','999');$import=SupplierWorkbook::import($prices,$path);sheetCheck(count(array_filter($import['issues'],fn($i)=>$i['code']==='protected'))===1,'Modified protected ID accepted');
    editSheetCell($path,'A2','1');editSheetCell($path,'D2','4.25');$pdo->exec('UPDATE prices SET price=5 WHERE price_id=1');$import=SupplierWorkbook::import($prices,$path);sheetCheck(count(array_filter($import['issues'],fn($i)=>$i['code']==='conflict'))>0,'Stale workbook overwrite not detected');
    $d=sheetDraft($prices);$pdo->exec('UPDATE prices SET price=6 WHERE price_id=1');try{$prices->save($d);throw new RuntimeException('Concurrent update accepted');}catch(RuntimeException $e){sheetCheck($e->getCode()===409,'Wrong concurrency error');}
    $pdo->exec("UPDATE prices SET delivery_time_days=5,delivery_price=0,delivery_price_type='amount',delivery_options='[{\"days\":5,\"value\":\"0\",\"type\":\"amount\"},{\"days\":10,\"value\":\"2\",\"type\":\"amount\"}]' WHERE price_id=1");
    $d=sheetDraft($prices);$d['rows'][0]['delivery_time_days']='6';sheetCheck(count(array_filter($prices->validate($d)['issues'],fn($i)=>$i['code']==='delivery_review'))===1,'Delivery effects not reviewed');$d['rows'][0]['_delivery_approved']=true;sheetCheck($prices->save($d)['success'],'Approved delivery failed');sheetCheck(count(json_decode($prices->snapshot()['rows'][0]['delivery_options'],true))===2,'Auxiliary delivery option erased');
    echo "PASS batch validation, stable IDs, protected fields, cycles, cascading preview, new parents, XLSX protection/round trip, repeat import, concurrency and delivery preservation.\n";

    // Isolated authenticated HTTP fixture, never the application's configured database.
    $socket=stream_socket_server('tcp://127.0.0.1:0');$port=(int)substr(strrchr(stream_socket_get_name($socket,false),':'),1);fclose($socket);
    $router=$temp.'/router.php';file_put_contents($router,'<?php if(parse_url($_SERVER["REQUEST_URI"],PHP_URL_PATH)==="/__sheet_test"){session_start();$_SESSION=["login"=>true,"email"=>"sheet@example.test"];header("Location: /view/variations/index.php?sku=SHEET-TEST&sku_variation=BLUE");return;}return false;');
    $env=array_merge(getenv(),['DOT63_DB_HOST'=>'localhost','DOT63_DB_NAME'=>$name,'DOT63_DB_USER'=>'root','DOT63_DB_PASSWORD'=>'']);
    $server=proc_open([PHP_BINARY,'-d','session.save_path='.$temp,'-S','127.0.0.1:'.$port,'-t',$root,$router],[0=>['pipe','r'],1=>['file',$temp.'/server.log','a'],2=>['file',$temp.'/server.log','a']],$pipes,$root,$env);
    for($i=0;$i<50;$i++){$conn=@fsockopen('127.0.0.1',$port,$errno,$error,.1);if($conn){fclose($conn);break;}usleep(20000);}
    $jar=$temp.'/cookies';$http=static function(string $endpoint,?array $data=null,?string $csrf=null,bool $auth=true)use($port,$jar):array{$c=curl_init('http://127.0.0.1:'.$port.$endpoint);$h=['Content-Type: application/json'];if($csrf!==null)$h[]='X-Dot63-CSRF-Token: '.$csrf;$opts=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>10,CURLOPT_HTTPHEADER=>$h];if($auth){$opts[CURLOPT_COOKIEJAR]=$jar;$opts[CURLOPT_COOKIEFILE]=$jar;}if($data!==null){$opts[CURLOPT_POST]=true;$opts[CURLOPT_POSTFIELDS]=json_encode($data);}curl_setopt_array($c,$opts);$body=curl_exec($c);$status=curl_getinfo($c,CURLINFO_HTTP_CODE);curl_close($c);return[$status,json_decode((string)$body,true),$body];};
    $endpoint='/controller/products/supplier_sheet.php';$payload=['action'=>'load','kind'=>'prices','sku'=>'SHEET-TEST','sku_variation'=>'BLUE'];
    sheetCheck($http($endpoint,$payload,null,false)[0]===401,'Anonymous access allowed');$http('/__sheet_test');$token=$http('/controller/security/csrf.php')[1]['token'];
    sheetCheck($http($endpoint,$payload)[0]===419,'CSRF missing accepted');sheetCheck($http($endpoint,$payload,$token)[0]===200,'Authenticated sheet failed');
    sheetCheck($http($endpoint,array_merge($payload,['sku'=>'OTHER-TEST','sku_variation'=>'OTHER']),$token)[0]===403,'Other supplier sheet exposed');
    $legacy=['action'=>'create_prices','sku_variation'=>'BLUE','price_display_mode'=>'prices','ids'=>['1'],'min_qty'=>['1'],'max_qty'=>['49'],'prices'=>['3.50'],'delivery_time_days'=>['6'],'delivery_price'=>['0'],'delivery_price_type'=>['amount']];
    sheetCheck($http('/controller/products/price.php',$legacy,$token)[0]===200,'Legacy save failed');sheetCheck(count($prices->snapshot()['rows'])===3,'Legacy form deleted omitted IDs');
    $httpWorkbook=SupplierWorkbook::export($prices,sheetDraft($prices));$workbooks[]=$httpWorkbook;editSheetCell($httpWorkbook,'D2','4.10');
    $c=curl_init('http://127.0.0.1:'.$port.$endpoint);curl_setopt_array($c,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>10,CURLOPT_COOKIEFILE=>$jar,CURLOPT_HTTPHEADER=>['X-Dot63-CSRF-Token: '.$token],CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>array_merge($payload,['action'=>'import','workbook'=>new CURLFile($httpWorkbook,'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','Dot63-Prices.xlsx')])]);
    $uploaded=json_decode(curl_exec($c),true);sheetCheck(curl_getinfo($c,CURLINFO_HTTP_CODE)===200&&!$uploaded['issues']&&$uploaded['rows'][0]['price']==='4.10','Multipart Excel upload failed');curl_close($c);
    sheetCheck($prices->snapshot()['rows'][0]['price']==='3.50','Import saved without explicit Save');
    $pdo->exec('INSERT INTO prices(variation_id)VALUES(2)');$nullId=(int)$pdo->lastInsertId();$d=sheetDraft($prices);$d['rows']=[$d['rows'][0]];$d['rows'][0]['price']='3.60';
    sheetCheck($prices->save($d)['success'],'Omitted legacy blank price prevented save');sheetCheck($pdo->query('SELECT price FROM prices WHERE price_id='.$nullId)->fetchColumn()===null,'Omitted NULL price was rewritten');
    sheetCheck($prices->save(sheetDraft($prices))['success'],'Unchanged legacy blank price prevented save');$pdo->exec('DELETE FROM prices WHERE price_id='.$nullId);
    $d=sheetDraft($prices);$d['selected_key']='r:1';sheetCheck($prices->save($d)['sku_variation']==='BLUE','Price identity changed the selected variation');
    if(!in_array('--serve',$argv,true)) {
        $d=sheetDraft($variations);$impact=$variations->deletionImpact(['r:2']);$d['delete_token']=$impact['token'];foreach($d['rows']as &$row)if(in_array($row['key'],['r:2','r:3'],true))$row['_deleted']=true;unset($row);
        sheetCheck($variations->save($d)['success'],'Confirmed cascade failed');sheetCheck((int)$pdo->query('SELECT COUNT(*) FROM variations WHERE variation_id IN (2,3)')->fetchColumn()===0,'Cascade left variations');sheetCheck((int)$pdo->query('SELECT COUNT(*) FROM items WHERE variation_id=3')->fetchColumn()===0,'Cascade left child items');sheetCheck((int)$pdo->query('SELECT COUNT(*) FROM prices WHERE variation_id=2')->fetchColumn()===0,'Cascade left prices');
    }
    echo "PASS HTTP ownership/CSRF, multipart XLSX upload without saving, stable legacy form save, NULL preservation and selected variation.\n";
    if(in_array('--serve',$argv,true)){echo 'Browser fixture: http://127.0.0.1:'.$port."/__sheet_test\n";echo 'Fixture log: '.$temp."/server.log\nPress Enter to clean up.\n";fgets(STDIN);}
} finally {
    if(is_resource($server))proc_terminate($server);
    foreach($workbooks as $path)@unlink($path);
    $admin->exec("DROP DATABASE IF EXISTS `$name`");
    foreach(glob($temp.'/*')?:[]as $file)@unlink($file);@rmdir($temp);
}
