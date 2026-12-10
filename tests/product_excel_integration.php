<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__.'/../model/product_excel_workbook.php';
require_once __DIR__.'/../model/variation_order.php';
$root=dirname(__DIR__);
$name='dot63_product_excel_test_'.bin2hex(random_bytes(5));
$admin=new PDO('mysql:host=localhost;charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$admin->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$temp=sys_get_temp_dir().'/'.$name; mkdir($temp,0700);
$server=null; $workbooks=[]; $stored=[];
function pxCheck(bool $yes,string $message): void { if(!$yes)throw new RuntimeException($message); }
function pxDraft(ProductExcel $m): array { return $m->snapshot(); }
function pxRow(string $entity,string $seed,array $values): array { return array_merge(ProductExcelWorkbook::blank($entity,'n:'.str_pad($seed,32,'x')),$values); }
function pxCell(string $file,int $sheet,string $ref,string $value): void {
    $z=new ZipArchive();$z->open($file);$part='xl/worksheets/sheet'.$sheet.'.xml';$d=new DOMDocument();$d->loadXML($z->getFromName($part));
    $found=false;foreach($d->getElementsByTagName('c')as$c)if($c->getAttribute('r')===$ref){while($c->firstChild)$c->removeChild($c->firstChild);$c->setAttribute('t','inlineStr');$is=$d->createElement('is');$t=$d->createElement('t');$t->appendChild($d->createTextNode($value));$is->appendChild($t);$c->appendChild($is);$found=true;break;}
    pxCheck($found,'Cell missing: '.$ref);$z->addFromString($part,$d->saveXML());$z->close();
}
function pxThrows(callable $fn,string $message,?int $code=null): void {
    try{$fn();}catch(Throwable $e){if($code!==null)pxCheck($e->getCode()===$code,$message.': '.$e->getMessage());return;}
    throw new RuntimeException($message);
}
try {
    $pdo=new PDO("mysql:host=localhost;dbname=$name;charset=utf8mb4",'root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $pdo->exec(file_get_contents($root.'/controller/config/mySQL.sql'));
    foreach(['20261109_add_delivery_price.sql','20261109_add_delivery_time_days.sql','20261110_add_delivery_options.sql','20261205_supplier_excel.sql','20261210_product_excel.sql']as$f)$pdo->exec(file_get_contents($root.'/controller/config/migrations/'.$f));
    $pdo->exec('ALTER TABLE images ADD COLUMN show_on_product_main TINYINT(1) NOT NULL DEFAULT 0');
    $pdo->exec("INSERT INTO suppliers(email,company_name)VALUES('sheet@example.test','Excel test'),('other@example.test','Other');
        INSERT INTO categories(name,approved)VALUES('Textiles',1),('Other category',1);
        INSERT INTO `groups`(name,category_id,approved)VALUES('Lanyards',1,1),('Other group',2,1),('Pending',1,0);
        INSERT INTO type_variations(type_name,category_id)VALUES('Material',1),('Width',1),('Clips',1),('Other type',2);
        INSERT INTO products(SKU,name,description,descriptive_tagline,supplier_id,group_id,status)VALUES('PRODUCT-EXCEL-TEST','Polyester lanyard','Custom printed polyester lanyard','Printed in full colour',1,1,0),('OTHER-TEST','Other product','','',2,1,0);
        INSERT INTO variations(SKU,name,product_id,parent_id,type_id,price_display_mode)VALUES('PX-ROOT','Default',1,NULL,NULL,'prices'),('PX-MATERIAL','Dye sub polyester',1,1,1,'prices'),('PX-20','20 mm',1,2,2,'prices'),('PX-25','25 mm',1,2,2,'prices'),('PX-CLIP','With clip',1,3,3,'variation'),('PX-OTHER','Default',2,NULL,NULL,'prices');
        INSERT INTO items(variation_id,name,description)VALUES(1,'Default item','Belongs to root'),(3,'Dog clip','Metal swivel attachment'),(3,'Safety break','Quick-release connector'),(4,'Wide strap','25 mm printed polyester');
        INSERT INTO images(variation_id,link)VALUES(3,'https://example.test/front.png'),(3,'https://example.test/back.png');
        INSERT INTO prices(variation_id,min_quantity,max_quantity,price)VALUES(3,10,49,2.50),(3,50,99,1.90),(3,100,199,1.60),(4,10,49,3.00),(5,1,NULL,-0.10);
        INSERT INTO promotions(name,discount_type,discount_value)VALUES('SHARED10','percentage',10);INSERT INTO variation_promotions(variation_id,promotion_id)VALUES(3,1),(4,1)");
    $m=new ProductExcel($pdo,1);$s=$m->snapshot();
    pxCheck(count($s['items'])===4&&$s['items'][1]['description']==='Metal swivel attachment','Incomplete snapshot');
    pxCheck(!$m->validate($s)['issues'],'Initial snapshot failed validation: '.json_encode($m->validate($s)['issues']));
    $d=pxDraft($m);$d['product']['name']='Edited product';$d['items'][1]['description']='New item description';$d['quantities'][0]['price']='2.70';$d['variations'][3]['position']='0';
    pxCheck($m->save($d)['success'],'Batch save failed');
    $ordered=VariationOrder::sort($pdo,$pdo->query('SELECT * FROM variations WHERE parent_id=2')->fetchAll());pxCheck($ordered[0]['SKU']==='PX-25','Customer presentation order lost');
    $before=$m->snapshot();$d=$before;$d['product']['name']='Must not save';$d['quantities'][0]['max_quantity']='1';$d['items'][0]['name']='';
    $r=$m->save($d);pxCheck(!$r['success']&&count($r['issues'])>=2,'Invalid batch accepted');pxCheck($m->snapshot()['version']===$before['version'],'Invalid batch partially saved');
    $d=pxDraft($m);$d['variations'][1]['parent_key']='r:5';pxCheck((bool)$m->validate($d)['issues'],'Cycle accepted');
    $d=pxDraft($m);$d['variations'][0]['name']='Root renamed';pxCheck((bool)$m->validate($d)['issues'],'Default changed');
    $d=pxDraft($m);$d['product']['group_id']='3';pxCheck((bool)$m->validate($d)['issues'],'Unapproved group selected');
    $d=pxDraft($m);$d['variations'][2]['type_id']='4';pxCheck((bool)$m->validate($d)['issues'],'Foreign category type accepted');
    $d=pxDraft($m);$d['items'][0]['variation_key']='r:6';pxCheck((bool)$m->validate($d)['issues'],'Foreign owner accepted');
    $d=pxDraft($m);$d['items']=[];pxCheck($m->save($d)['success']&&count($m->snapshot()['items'])===4,'Omission deleted items');
    $d=pxDraft($m);$d['variations'][4]['parent_key']='r:4';pxCheck($m->save($d)['success'],'Reparent failed');pxCheck($m->snapshot()['variations'][4]['parent_key']==='r:4','Parent not changed');
    $d=pxDraft($m);$d['promotions'][0]['discount_value']='15';pxCheck((bool)$m->validate($d)['issues'],'Shared promotion changed without distinct code');$d['promotions'][0]['name']='LOCAL15';pxCheck($m->save($d)['success'],'Local promotion edit failed');
    pxCheck($pdo->query('SELECT discount_value FROM promotions WHERE promotion_id=1')->fetchColumn()==10,'Shared promotion mutated');pxCheck($pdo->query('SELECT promotion_id FROM variation_promotions WHERE variation_id=3')->fetchColumn()!=1,'Promotion not copied locally');
    $d=pxDraft($m);$pdo->exec("UPDATE items SET description='Concurrent edit' WHERE item_id=4");pxThrows(fn()=>$m->save($d),'Concurrent update accepted',409);
    $d=pxDraft($m);$d['product']['status']='2';$r=$m->save($d);pxCheck($r['success']&&$r['notice']!==null,'Approval request missing');pxCheck((int)$pdo->query('SELECT status FROM products WHERE product_id=1')->fetchColumn()===0,'Status bypassed approval');
    // No HTTP save sends approval mail: model-only check above, then reset fixture status.
    $pdo->exec('UPDATE products SET pending_status=NULL,status_request_version=0 WHERE product_id=1');
    $pdo->exec('INSERT INTO prices(variation_id)VALUES(3)');$nullId=$pdo->lastInsertId();$d=pxDraft($m);$d['items'][0]['description']='Root preserved';pxCheck($m->save($d)['success'],'Legacy NULL prices block unrelated edits');pxCheck($pdo->query('SELECT price FROM prices WHERE price_id='.$nullId)->fetchColumn()===null,'NULL price rewritten');$pdo->exec('DELETE FROM prices WHERE price_id='.$nullId);
    $d=pxDraft($m);$parent=pxRow('variations','parent',['name'=>'Nylon','type_id'=>'1','parent_key'=>'r:1']);$child=pxRow('variations','child',['name'=>'15 mm','type_id'=>'2','parent_key'=>$parent['key']]);$d['variations'][]=$child;$d['variations'][]=$parent;$d['items'][]=pxRow('items','item',['variation_key'=>$child['key'],'name'=>'Added item','description'=>'Added in one save']);
    $book=ProductExcelWorkbook::export($m,$d);$workbooks[]=$book;pxCheck($m->save($d)['success'],'New parent and child batch failed');
    $reimport=ProductExcelWorkbook::import($m,$book);pxCheck(!$reimport['issues'],'False repeat-import conflict: '.json_encode($reimport['issues']));pxCheck($m->save($reimport['draft'])['success'],'Repeat import save failed');pxCheck(count($m->snapshot()['items'])===5,'Repeat import duplicated item');
    $newItem=$m->mappedKey('items',$d['items'][4]['key']);$pdo->exec("UPDATE items SET description='Later edit' WHERE item_id=".substr($newItem,2));$reimport=ProductExcelWorkbook::import($m,$book);pxCheck((bool)array_filter($reimport['issues'],fn($i)=>$i['key']===$newItem&&$i['code']==='conflict'),'Repeated new item overwrote later edit');
    $book=ProductExcelWorkbook::export($m,pxDraft($m));$workbooks[]=$book;
    $import=ProductExcelWorkbook::import($m,$book);pxCheck(!$import['issues']&&count($import['draft']['items'])===5,'Unchanged round trip failed');
    pxCell($book,3,'E2','Imported description');$before=$m->snapshot()['version'];$import=ProductExcelWorkbook::import($m,$book);pxCheck($import['draft']['items'][0]['description']==='Imported description','Item description not imported');pxCheck($m->snapshot()['version']===$before,'Import saved without explicit Save');
    $pdo->exec("UPDATE items SET description='Server edit' WHERE item_id=1");$import=ProductExcelWorkbook::import($m,$book);pxCheck((bool)array_filter($import['issues'],fn($i)=>$i['code']==='conflict'),'Stale cell conflict missing');
    pxCell($book,3,'B2','9999');pxThrows(fn()=>ProductExcelWorkbook::import($m,$book),'Protected ID accepted');pxCell($book,3,'B2','1');
    pxCell($book,3,'F2','maybe');pxThrows(fn()=>ProductExcelWorkbook::import($m,$book),'Invalid delete accepted');pxCell($book,3,'F2','No');
    pxThrows(fn()=>ProductExcelWorkbook::import(new ProductExcel($pdo,2),$book),'Foreign product workbook accepted');
    $book=ProductExcelWorkbook::export($m,pxDraft($m));$workbooks[]=$book;
    $img=imagecreatetruecolor(8,8);imagefilledrectangle($img,0,0,7,7,imagecolorallocate($img,22,132,71));$png=$temp.'/replacement.png';imagepng($img,$png);imagedestroy($img);
    $z=new ZipArchive();$z->open($book);$z->addFromString('xl/media/image1.png',file_get_contents($png));$z->close();
    $import=ProductExcelWorkbook::import($m,$book);pxCheck(count($import['attachments'])===1&&$import['attachments'][0]['key']==='r:1','Embedded image owner lost');
    $withPending=ProductExcelWorkbook::export($m,pxDraft($m),['images'=>['r:1'=>['link'=>['tmp_name'=>$png,'name'=>'replacement.png']]]]);$workbooks[]=$withPending;
    pxCheck(count(ProductExcelWorkbook::import($m,$withPending)['attachments'])===1,'Pending image lost during export/import');
    $pdo->exec("UPDATE images SET link='https://example.test/newer.png' WHERE image_id=1");pxThrows(fn()=>ProductExcelWorkbook::import($m,$book),'Stale embedded image overwrote newer image');
    $newBook=ProductExcelWorkbook::export($m,pxDraft($m));$workbooks[]=$newBook;
    pxCell($newBook,3,'C7','20 mm [r:3]');pxCell($newBook,3,'D7','Added from Excel');pxCell($newBook,3,'E7','Full item description');
    $import=ProductExcelWorkbook::import($m,$newBook);pxCheck(count($import['draft']['items'])===6&&!$import['issues'],'Prepared Excel addition failed');
    pxCheck($m->save($import['draft'])['success'],'Excel addition save failed');$import=ProductExcelWorkbook::import($m,$newBook);pxCheck(!$import['issues']&&count($import['draft']['items'])===6,'Excel addition reimport duplicated/conflicted');
    $added=$pdo->query("SELECT item_id FROM items WHERE name='Added from Excel'")->fetchColumn();$d=pxDraft($m);foreach($d['items']as&$row)if($row['id']==$added)$row['_deleted']=true;unset($row);pxCheck($m->save($d)['success'],'Explicit item deletion failed');
    $d=pxDraft($m);$d['variations'][1]['_deleted']=true;pxCheck(!$m->save($d)['success'],'Branch deletion orphaned children');
    $d=pxDraft($m);$d['variations'][0]['_deleted']=true;pxCheck(!$m->save($d)['success'],'Root deletion accepted');
    $pdo->exec("UPDATE prices SET delivery_time_days=5,delivery_price=0,delivery_price_type='amount',delivery_options='[{\"days\":5,\"value\":\"0\",\"type\":\"amount\"},{\"days\":10,\"value\":\"2\",\"type\":\"amount\"}]' WHERE price_id=1");
    $d=pxDraft($m);$d['quantities'][0]['price']='2.80';pxCheck($m->save($d)['success'],'Delivery batch save failed');pxCheck(count(json_decode($m->snapshot()['quantities'][0]['delivery_options'],true))===2,'Secondary delivery option erased');
    $unsafe=ProductExcelWorkbook::export($m,pxDraft($m));$workbooks[]=$unsafe;$z=new ZipArchive();$z->open($unsafe);$xml=$z->getFromName('xl/worksheets/sheet3.xml');$xml=str_replace('<is><t xml:space="preserve">Server edit</t></is>','<f>1+1</f><v>2</v>',$xml);$z->addFromString('xl/worksheets/sheet3.xml',$xml);$z->close();pxThrows(fn()=>ProductExcelWorkbook::import($m,$unsafe),'Formula accepted');
    echo "PASS atomic saves, ownership, root/cycle validation, ordering/reparenting, local promotions, approval workflow, NULL preservation, XLSX round trips/conflicts and embedded images.\n";

    // Authenticated loopback fixture uses only the temporary database and session directory.
    $socket=stream_socket_server('tcp://127.0.0.1:0');$port=(int)substr(strrchr(stream_socket_get_name($socket,false),':'),1);fclose($socket);
    $router=$temp.'/router.php';file_put_contents($router,'<?php if(parse_url($_SERVER["REQUEST_URI"],PHP_URL_PATH)==="/__product_excel_test"){session_start();$_SESSION=["login"=>true,"email"=>"sheet@example.test"];header("Location: /view/product_excel/index.php?sku=PRODUCT-EXCEL-TEST&sku_variation=PX-ROOT");return;}return false;');
    $env=array_merge(getenv(),['DOT63_DB_HOST'=>'localhost','DOT63_DB_NAME'=>$name,'DOT63_DB_USER'=>'root','DOT63_DB_PASSWORD'=>'']);
    $server=proc_open([PHP_BINARY,'-d','session.save_path='.$temp,'-S','127.0.0.1:'.$port,'-t',$root,$router],[0=>['pipe','r'],1=>['file',$temp.'/server.log','a'],2=>['file',$temp.'/server.log','a']],$pipes,$root,$env);
    for($i=0;$i<50;$i++){$c=@fsockopen('127.0.0.1',$port,$errno,$error,.1);if($c){fclose($c);break;}usleep(20000);}
    $jar=$temp.'/cookies';$http=static function(string $endpoint,?array $data=null,?string $csrf=null,bool $auth=true,bool $multipart=false)use($port,$jar):array{
        $c=curl_init('http://127.0.0.1:'.$port.$endpoint);$headers=$multipart?[]:['Content-Type: application/json'];if($csrf!==null)$headers[]='X-Dot63-CSRF-Token: '.$csrf;
        $opts=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>15,CURLOPT_HTTPHEADER=>$headers];if($auth){$opts[CURLOPT_COOKIEJAR]=$jar;$opts[CURLOPT_COOKIEFILE]=$jar;}if($data!==null){$opts[CURLOPT_POST]=true;$opts[CURLOPT_POSTFIELDS]=$multipart?$data:json_encode($data);}curl_setopt_array($c,$opts);$body=curl_exec($c);$status=curl_getinfo($c,CURLINFO_HTTP_CODE);curl_close($c);return [$status,json_decode((string)$body,true),$body];
    };
    $endpoint='/controller/products/product_excel.php';$payload=['action'=>'load','sku'=>'PRODUCT-EXCEL-TEST'];
    pxCheck($http($endpoint,$payload,null,false)[0]===401,'Anonymous API access allowed');$http('/__product_excel_test');$token=$http('/controller/security/csrf.php')[1]['token'];
    pxCheck($http($endpoint,$payload)[0]===419,'CSRF missing accepted');pxCheck($http($endpoint,$payload,$token)[0]===200,'Authenticated load failed');pxCheck($http($endpoint,['action'=>'load','sku'=>'OTHER-TEST'],$token)[0]===403,'Other supplier data exposed');
    $preview=$http('/controller/order/product.php',['action'=>'get_supplier_variation_children','sku'=>'PRODUCT-EXCEL-TEST','variation_id'=>2],$token);
    pxCheck($preview[0]===200&&array_column(array_column($preview[1]['children'],'variation'),'variation_id')==[4,3],'Preview did not use saved sibling order');
    $d=pxDraft($m);$d['items'][0]['description']='HTTP description';$d['_uploads']=[['entity'=>'images','key'=>'r:1','field'=>'link']];
    $result=$http($endpoint,['action'=>'save','sku'=>'PRODUCT-EXCEL-TEST','draft'=>json_encode($d),'asset_0'=>new CURLFile($png,'image/png','replacement.png')],$token,true,true);
    pxCheck($result[0]===200&&$result[1]['success'],'HTTP upload/save failed: '.$result[2]);$stored[]=$result[1]['snapshot']['images'][0]['link'];pxCheck(is_file($root.'/'.$stored[0]),'Uploaded image not stored');
    $d=pxDraft($m);$export=$http($endpoint,['action'=>'export','sku'=>'PRODUCT-EXCEL-TEST','draft'=>json_encode($d)],$token,true,true);pxCheck($export[0]===200&&substr($export[2],0,2)==='PK','HTTP Excel download failed');$httpBook=$temp.'/http.xlsx';file_put_contents($httpBook,$export[2]);
    pxCell($httpBook,3,'E2','HTTP imported description');$before=$m->snapshot()['version'];$import=$http($endpoint,['action'=>'import','sku'=>'PRODUCT-EXCEL-TEST','workbook'=>new CURLFile($httpBook,'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','Product.xlsx')],$token,true,true);
    pxCheck($import[0]===200&&$import[1]['draft']['items'][0]['description']==='HTTP imported description','HTTP import failed: '.$import[2]);pxCheck($m->snapshot()['version']===$before,'HTTP import wrote business data');
    // Saved catalogue images must not make an otherwise small workbook exceed 32 MB.
    $largeRelative='controller/uploads/'.$name.'/large.png';$stored[]=$largeRelative;
    mkdir(dirname($root.'/'.$largeRelative),0700,true);
    $chunk=static fn(string $type,string $data):string=>pack('N',strlen($data)).$type.$data.pack('N',crc32($type.$data));
    $pixels='';for($i=0;$i<1024;$i++)$pixels.="\0".random_bytes(1024*3);
    $largeBytes="\x89PNG\r\n\x1a\n".$chunk('IHDR',pack('NNCCCCC',1024,1024,8,2,0,0,0)).$chunk('IDAT',gzcompress($pixels,1)).$chunk('IEND','');
    unset($pixels);file_put_contents($root.'/'.$largeRelative,$largeBytes);
    pxCheck(strlen($largeBytes)*12>ProductExcelWorkbook::MAX_BYTES,'Large-image fixture is too small');
    $pdo->beginTransaction();
    try {
        $insert=$pdo->prepare('INSERT INTO images(variation_id,link)VALUES(3,?)');$largeIds=[];
        for($i=0;$i<12;$i++){$insert->execute([$largeRelative]);$largeIds[]=$pdo->lastInsertId();}
        $before=$m->snapshot();$largeBook=ProductExcelWorkbook::export($m,$before);$workbooks[]=$largeBook;
        pxCheck(filesize($largeBook)<2*1024*1024,'Saved images were embedded at full size');
        $roundTrip=ProductExcelWorkbook::import($m,$largeBook);
        pxCheck(!$roundTrip['issues']&&!$roundTrip['attachments'],'Unchanged previews replaced original images');
        pxCheck($m->snapshot()['version']===$before['version']&&file_get_contents($root.'/'.$largeRelative)===$largeBytes,'Preview export/import modified saved data');
        $z=new ZipArchive();$z->open($largeBook);$preview=$z->getFromName('xl/media/image3.png');$size=getimagesizefromstring($preview);
        pxCheck($size&&max($size[0],$size[1])<=256&&strlen($preview)<=65536,'Preview is not bounded');
        $z->addFromString('xl/media/image3.png',file_get_contents($png));$z->close();
        $replacement=ProductExcelWorkbook::import($m,$largeBook);
        pxCheck(count($replacement['attachments'])===1&&$replacement['attachments'][0]['key']==='r:'.$largeIds[0],'Replacing a preview lost its owning image');
    } finally { $pdo->rollBack(); }
    $pendingBook=ProductExcelWorkbook::export($m,pxDraft($m),['images'=>['r:1'=>['link'=>['tmp_name'=>$root.'/'.$largeRelative,'name'=>'large.png']]]]);$workbooks[]=$pendingBook;
    $pending=ProductExcelWorkbook::import($m,$pendingBook);
    pxCheck(count($pending['attachments'])===1&&base64_decode($pending['attachments'][0]['data'])===$largeBytes,'Large pending upload was reduced to a preview');
    echo "PASS large saved-image previews, original-file preservation, picture replacement identity and full-size pending uploads.\n";
    file_put_contents($temp.'/snapshot.json',json_encode($m->snapshot()));copy($httpBook,$temp.'/roundtrip.xlsx');
    echo "PASS HTTP authentication, supplier ownership, CSRF, image upload, Excel download/import and explicit-save boundary.\n";
    if(in_array('--serve',$argv,true)){echo 'Browser fixture: http://127.0.0.1:'.$port."/__product_excel_test\n";echo 'Fixture files: '.$temp."\nPress Enter to clean up.\n";fgets(STDIN);}
} finally {
    if(is_resource($server))proc_terminate($server);
    foreach($workbooks as$file)@unlink($file);
    foreach($stored as$file){@unlink($root.'/'.$file);@rmdir(dirname($root.'/'.$file));@rmdir(dirname($root.'/'.$file,2));}
    $admin->exec("DROP DATABASE IF EXISTS `$name`");
    foreach(glob($temp.'/*')?:[]as$file)@unlink($file);@rmdir($temp);
}
