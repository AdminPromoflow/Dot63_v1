<?php
require_once __DIR__ . '/product_status.php';
require_once __DIR__ . '/price_type.php';
require_once __DIR__ . '/delivery_options.php';
require_once __DIR__ . '/../controller/security/uploads.php';

/** A product-wide draft: validate everything before committing any commercial data. */
final class ProductExcel
{
    public const MAX_ROWS = 5000;
    public const ENTITIES = ['variations','items','images','quantities','promotions'];
    public const FIELDS = [
        'product'=>['name'=>'Name','description'=>'Description','descriptive_tagline'=>'Descriptive tagline','category_id'=>'Category','group_id'=>'Group','status'=>'Status'],
        'variations'=>['name'=>'Name','type_id'=>'Type','parent_key'=>'Parent','position'=>'Order','price_display_mode'=>'Price type','image'=>'Variation image','pdf_artwork'=>'Artwork PDF','name_pdf_artwork'=>'PDF name','delivery_time_days'=>'Delivery days','delivery_price'=>'Delivery surcharge','delivery_price_type'=>'Surcharge type','delivery_options'=>'Delivery options'],
        'items'=>['variation_key'=>'Variation','name'=>'Name','description'=>'Description'],
        'images'=>['variation_key'=>'Variation','link'=>'Image link','show_on_product_main'=>'Show on product'],
        'quantities'=>['variation_key'=>'Variation','min_quantity'=>'Minimum quantity','max_quantity'=>'Maximum quantity','price'=>'Price','delivery_time_days'=>'Delivery days','delivery_price'=>'Delivery surcharge','delivery_price_type'=>'Surcharge type','delivery_options'=>'Delivery options'],
        'promotions'=>['variation_key'=>'Variation','name'=>'Code','discount_type'=>'Discount type','discount_value'=>'Discount value','start_at'=>'Starts','end_at'=>'Ends'],
    ];
    private PDO $pdo;
    private int $pid;
    public function __construct(PDO $pdo, int $pid) { $this->pdo=$pdo; $this->pid=$pid; }
    private function rows(string $sql,array $params=[]): array { $s=$this->pdo->prepare($sql);$s->execute($params);return $s->fetchAll(PDO::FETCH_ASSOC); }
    private function exec(string $sql,array $params=[]): void { $s=$this->pdo->prepare($sql);$s->execute($params); }
    private static function hash($value): string { return hash('sha256',json_encode($value,JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION)); }
    public static function changed(array $a,array $b,string $entity): bool { foreach(self::FIELDS[$entity] as $f=>$label)if((string)($a[$f]??'')!==(string)($b[$f]??''))return true;return false; }
    public function snapshot(bool $lock=false): array
    {
        $suffix=$lock?' FOR UPDATE':'';
        $p=$this->rows('SELECT * FROM products WHERE product_id=?'.$suffix,[$this->pid])[0]??null;
        if(!$p)throw new RuntimeException('Product not found.',404);
        $v=$this->rows('SELECT * FROM variations WHERE product_id=? ORDER BY variation_id'.$suffix,[$this->pid]);
        $positions=$this->rows('SELECT o.* FROM product_excel_positions o JOIN variations v ON v.variation_id=o.variation_id WHERE v.product_id=? ORDER BY o.variation_id'.$suffix,[$this->pid]);
        $order=array_column($positions,'position','variation_id');
        $raw=['variations'=>$v];
        foreach(['items'=>'items','images'=>'images','quantities'=>'prices'] as $e=>$table)$raw[$e]=$this->rows("SELECT d.* FROM $table d JOIN variations v ON v.variation_id=d.variation_id WHERE v.product_id=? ORDER BY d.".['items'=>'item_id','images'=>'image_id','quantities'=>'price_id'][$e].$suffix,[$this->pid]);
        $raw['promotions']=$this->rows('SELECT p.*,vp.variation_id FROM promotions p JOIN variation_promotions vp ON vp.promotion_id=p.promotion_id JOIN variations v ON v.variation_id=vp.variation_id WHERE v.product_id=? ORDER BY vp.variation_id,p.promotion_id'.$suffix,[$this->pid]);
        $shares=$this->rows('SELECT promotion_id,COUNT(*) AS n FROM variation_promotions GROUP BY promotion_id');
        $counts=array_column($shares,'n','promotion_id');
        $categories=$this->rows('SELECT category_id,name,approved FROM categories ORDER BY name');
        $groups=$this->rows('SELECT group_id,name,category_id,approved FROM `groups` ORDER BY name');
        $types=$this->rows('SELECT type_id,type_name,category_id FROM type_variations ORDER BY type_name,type_id');
        $status=ProductStatus::describe($p);$group=array_column($groups,null,'group_id')[$p['group_id']]??[];
        $product=['id'=>(string)$p['product_id'],'sku'=>(string)$p['SKU'],'category_id'=>(string)($group['category_id']??''),'status'=>(string)($status['pending_status']??$status['status']),'_status'=>$status,'_revision'=>self::hash($p)];
        foreach(self::FIELDS['product'] as $f=>$label)if(!array_key_exists($f,$product))$product[$f]=(string)($p[$f]??'');
        $out=['product'=>$product,'categories'=>$categories,'groups'=>$groups,'types'=>$types,'fields'=>self::FIELDS,'version'=>self::hash([$p,$raw,$positions,$counts,$categories,$groups,$types]),'max_rows'=>self::MAX_ROWS];
        foreach(self::ENTITIES as $e){$out[$e]=[];foreach($raw[$e] as $r){
            $id=(string)$r[['variations'=>'variation_id','items'=>'item_id','images'=>'image_id','quantities'=>'price_id','promotions'=>'promotion_id'][$e]];
            $row=['key'=>'r:'.($e==='promotions'?$r['variation_id'].'_':'').$id,'id'=>$id,'_revision'=>self::hash($r)];
            foreach(self::FIELDS[$e] as $f=>$label)$row[$f]=(string)($r[$f]??'');
            if($e==='variations'){
                $row['sku']=(string)$r['SKU'];$row['parent_key']=empty($r['parent_id'])||$r['parent_id']==$id?'':'r:'.$r['parent_id'];
                $row['position']=(string)($order[$id]??$id);$row['price_display_mode']=$r['price_display_mode']?:'prices';
                $row['_is_default']=strcasecmp(trim($r['name']??''),'Default')===0;
            }else $row['variation_key']='r:'.$r['variation_id'];
            if(in_array($e,['variations','quantities'],true))$row['delivery_price_type']=$r['delivery_price_type']?:'percentage';
            if($e==='images')$row['show_on_product_main']=(string)($r['show_on_product_main']??'0');
            if($e==='promotions')$row['_shared']=(int)($counts[$id]??1)>1;
            $out[$e][]=$row;
        }}
        return $out;
    }
    public function mappedKey(string $entity,string $key): ?string { return $this->rows('SELECT record_key FROM product_excel_keys WHERE product_id=? AND entity=? AND client_key=?',[$this->pid,$entity,$key])[0]['record_key']??null; }
    private function rememberKey(string $e,string $key,string $record): void { $this->exec('INSERT INTO product_excel_keys(product_id,entity,client_key,record_key) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE record_key=VALUES(record_key)',[$this->pid,$e,$key,$record]); }
    public function rememberWorkbook(string $token,array $manifest): void
    {
        // Large price lists repeat snapshot data; compress before hitting MySQL's packet limit.
        $json=json_encode($manifest,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);
        $compressed=gzencode($json,6);if($compressed===false)throw new RuntimeException('Cannot prepare workbook references.');
        $this->exec('INSERT INTO product_excel_workbooks(token,product_id,manifest)VALUES(?,?,?)',[$token,$this->pid,'gzip:'.base64_encode($compressed)]);
    }
    public function workbook(string $token): array
    {
        $r=$this->rows('SELECT manifest FROM product_excel_workbooks WHERE token=? AND product_id=?',[$token,$this->pid])[0]??null;
        if(!$r)throw new InvalidArgumentException('This workbook does not belong to this product.');
        $json=$r['manifest'];
        // Previously exported workbooks retain their original plain-JSON manifests.
        if(strpos($json,'gzip:')===0){$compressed=base64_decode(substr($json,5),true);$json=$compressed===false?false:gzdecode($compressed);if($json===false)throw new RuntimeException('Workbook references are damaged. Download a new file.');}
        return json_decode($json,true,512,JSON_THROW_ON_ERROR);
    }
    public function validate(array $draft,?array $snap=null,array $attachments=[]): array
    {
        $snap=$snap??$this->snapshot();$clean=[];$issues=[];$total=0;
        $issue=static function($e,$key,$f,$message)use(&$issues){$issues[]=['entity'=>$e,'key'=>$key,'field'=>$f,'message'=>$message];};
        $product=$draft['product']??null;if(!is_array($product))throw new InvalidArgumentException('Product details are missing.');
        foreach(['id','sku']as$f)if(($product[$f]??'')!==$snap['product'][$f])$issue('product','',$f,'This reference is protected.');
        foreach(self::FIELDS['product']as$f=>$label){if(isset($product[$f])&&!is_scalar($product[$f]))throw new InvalidArgumentException('Invalid product field.');$product[$f]=(string)($product[$f]??'');}
        if(trim($product['name'])===''||mb_strlen($product['name'])>150)$issue('product','','name','Enter a name of 1–150 characters.');
        if(strlen($product['description'])>65000||mb_strlen($product['descriptive_tagline'])>160)$issue('product','','description','Description supports 65,000 bytes and tagline 160 characters.');
        if(!in_array($product['status'],['0','1','2','3'],true))$issue('product','','status','Choose a valid status.');
        $groups=array_column($snap['groups'],null,'group_id');$group=$groups[$product['group_id']]??null;
        $cats=array_column($snap['categories'],null,'category_id');$cat=$cats[$product['category_id']]??null;
        $categoryChanged=$product['category_id']!==$snap['product']['category_id'];
        if(!$group||(string)$group['category_id']!==$product['category_id']||!$cat||(($product['group_id']!==$snap['product']['group_id']||$categoryChanged)&&(!$group['approved']||!$cat['approved'])))$issue('product','','group_id','Choose an available group in the selected category.');
        $types=array_column($snap['types'],null,'type_id');
        foreach(self::ENTITIES as $e){
            $incoming=$draft[$e]??[];if(!is_array($incoming)||($total+=count($incoming))>self::MAX_ROWS)throw new InvalidArgumentException('The product worksheet supports up to 5,000 records.');
            $base=array_column($snap[$e],null,'key');$seen=[];$clean[$e]=[];
            foreach($incoming as $r){
                if(!is_array($r))throw new InvalidArgumentException('Invalid record.');$key=$r['key']??'';
                if(!is_string($key)||!preg_match('/^(?:r:[1-9][0-9]*(?:_[1-9][0-9]*)?|n:[a-zA-Z0-9_-]{1,72})$/D',$key)||isset($seen[strtolower($key)]))throw new InvalidArgumentException('Invalid or duplicate record reference.');
                $seen[strtolower($key)]=true;$old=$base[$key]??null;
                if(!$old&&(strpos($key,'r:')===0||$this->mappedKey($e,$key)!==null)){$issue($e,$key,'id','This record changed or was already saved. Reload or import the workbook again.');continue;}
                if((string)($r['id']??'')!==(string)($old['id']??''))$issue($e,$key,'id','This ID is protected.');
                foreach(self::FIELDS[$e]as$f=>$label){if(isset($r[$f])&&!is_scalar($r[$f]))throw new InvalidArgumentException('Invalid cell value.');$r[$f]=(string)($r[$f]??'');if(strlen($r[$f])>65000)$issue($e,$key,$f,'This cell is too long.');}
                $r['id']=(string)($old['id']??'');$r['_deleted']=($r['_deleted']??false)===true;
                if($e==='variations'){
                    $r['sku']=(string)($old['sku']??'');$r['_is_default']=$old['_is_default']??false;
                    foreach(['image','pdf_artwork']as$f)if($r[$f]!==($old[$f]??''))$issue($e,$key,$f,'Replace this file using its upload control.');
                    if($r['_is_default'])foreach(['name','type_id','parent_key']as$f)if($r[$f]!==$old[$f])$issue($e,$key,$f,'Default is the fixed root.');
                }else if($old&&$r['variation_key']!==$old['variation_key'])$issue($e,$key,'variation_key','Existing records keep their owning variation. Add a record to the other variation instead.');
                if($r['_deleted']){if($r['_is_default']??false)$issue($e,$key,'id','Default cannot be deleted.');$clean[$e][]=$r;continue;}
                $changed=!$old||self::changed($r,$old,$e);
                if($e==='variations'){
                    if(trim($r['name'])===''||mb_strlen($r['name'])>150)$issue($e,$key,'name','Enter a name of 1–150 characters.');
                    if(!$r['_is_default']&&strcasecmp(trim($r['name']),'Default')===0)$issue($e,$key,'name','Default is reserved for the root.');
                    if(!$r['_is_default']&&($changed||$categoryChanged)&&(!isset($types[$r['type_id']])||(string)$types[$r['type_id']]['category_id']!==$product['category_id']))$issue($e,$key,'type_id','Choose a variation type from this category.');
                    if(!ctype_digit($r['position'])||(float)$r['position']>2147483647)$issue($e,$key,'position','Order must be a non-negative whole number.');
                    if(!isset(PriceType::LABELS[$r['price_display_mode']]))$issue($e,$key,'price_display_mode','Choose a valid price type.');
                    if(mb_strlen($r['name_pdf_artwork'])>150)$issue($e,$key,'name_pdf_artwork','PDF name supports up to 150 characters.');
                }
                if($e==='items'&&$changed){foreach(['name','description']as$f)if(mb_strlen($r[$f])>50)$issue($e,$key,$f,'This field supports up to 50 characters.');if(trim($r['name'])==='')$issue($e,$key,'name','Enter the item name.');}
                if($e==='images'&&$changed){
                    $hasUpload=isset($attachments[$e][$key]['link']);$url=$r['link'];
                    if(!$hasUpload&&($url===''||(!$old||$url!==$old['link'])&&!self::httpUrl($url)))$issue($e,$key,'link','Upload an image or enter an https:// or http:// image URL.');
                    if(!in_array($r['show_on_product_main'],['0','1'],true))$issue($e,$key,'show_on_product_main','Choose Yes or No.');
                }
                if(in_array($e,['variations','quantities'],true)&&$changed){
                    try{DeliveryPrice::normalizeDays($r['delivery_time_days']);DeliveryPrice::normalize($r['delivery_price'],$r['delivery_price_type']);if(!in_array($r['delivery_price_type'],['percentage','amount'],true))throw new InvalidArgumentException('Choose a surcharge type.');
                        if($r['delivery_options']!==''){
                            $options=json_decode($r['delivery_options'],true,32,JSON_THROW_ON_ERROR);
                            if(!is_array($options)||array_values($options)!==$options||count($options)>30)throw new InvalidArgumentException('Use a JSON list of at most 30 delivery options, for example [{"days":10,"value":20,"type":"percentage"}].');
                            $normalized=DeliveryOptions::normalize($options);
                            if(!$old||$r['delivery_options']!==$old['delivery_options'])$r['delivery_options']=json_encode($normalized);
                        }
                    }catch(Throwable $ex){$issue($e,$key,'delivery_options',$ex->getMessage());}
                }
                if($e==='promotions'&&$changed){
                    if(trim($r['name'])===''||mb_strlen($r['name'])>250)$issue($e,$key,'name','Enter a promotion code of 1–250 characters.');
                    $same=$this->rows('SELECT promotion_id FROM promotions WHERE UPPER(TRIM(name))=UPPER(TRIM(?)) AND promotion_id<>? LIMIT 1',[$r['name'],$r['id']?:0]);
                    $supplierSame=$this->rows('SELECT promotion_id FROM supplier_promotions WHERE UPPER(TRIM(code))=UPPER(TRIM(?)) LIMIT 1',[$r['name']]);
                    if($same||$supplierSame||(($old['_shared']??false)&&strcasecmp(trim($r['name']),trim($old['name']))===0))$issue($e,$key,'name','Use a distinct code for this variation’s promotion.');
                    if(!in_array($r['discount_type'],['percentage','fixed'],true)||!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D',$r['discount_value'])||($r['discount_type']==='percentage'&&(float)$r['discount_value']>100))$issue($e,$key,'discount_value','Enter a valid amount or percentage (0–100).');
                    foreach(['start_at','end_at']as$f)if($r[$f]!==''&&!self::date($r[$f]))$issue($e,$key,$f,'Use YYYY-MM-DD HH:MM:SS.');
                    if($r['start_at']!==''&&$r['end_at']!==''&&$r['start_at']>$r['end_at'])$issue($e,$key,'end_at','End must follow the start.');
                }
                $clean[$e][]=$r;
            }
            foreach($base as$key=>$r)if(!isset($seen[$key]))$clean[$e][]=$r;
        }
        if(array_sum(array_map(fn($e)=>count($clean[$e]),self::ENTITIES))>self::MAX_ROWS)throw new InvalidArgumentException('The product worksheet supports up to 5,000 records.');
        $vs=array_column($clean['variations'],null,'key');$codes=[];
        foreach($clean['variations']as$v){
            if($v['_deleted']??false){if($v['id']!==''&&$this->rows('SELECT job_id FROM job_details WHERE variation_id=? LIMIT 1',[$v['id']]))$issue('variations',$v['key'],'id','This variation is used in orders.');continue;}
            if($v['_is_default']??false)continue;
            $seen=[$v['key']=>true];$parent=$v['parent_key'];
            if(!isset($vs[$parent])||($vs[$parent]['_deleted']??false))$issue('variations',$v['key'],'parent_key','Choose an active parent in this product.');
            while(isset($vs[$parent])){if(isset($seen[$parent])){$issue('variations',$v['key'],'parent_key','A variation cannot be its own ancestor.');break;}$seen[$parent]=true;$parent=$vs[$parent]['parent_key'];}
        }
        foreach(['items','images','quantities','promotions']as$e)foreach($clean[$e]as$r){
            if($r['_deleted']??false)continue;$v=$vs[$r['variation_key']]??null;
            if(!$v||($v['_deleted']??false)){$issue($e,$r['key'],'variation_key','This record needs an active variation.');continue;}
            $old=array_column($snap[$e],null,'key')[$r['key']]??null;
            if($e==='quantities'&&(!$old||self::changed($r,$old,$e)||$v['price_display_mode']!== (array_column($snap['variations'],null,'key')[$v['key']]['price_display_mode']??''))){
                foreach(['min_quantity','max_quantity']as$f)if($r[$f]!==''&&(!ctype_digit($r[$f])||(float)$r[$f]>2147483647))$issue($e,$r['key'],$f,'Enter a whole quantity or leave blank.');
                if($r['min_quantity']!==''&&$r['max_quantity']!==''&&(float)$r['max_quantity']<(float)$r['min_quantity'])$issue($e,$r['key'],'max_quantity','Maximum is below minimum.');
                if(!PriceType::validAmount($r['price'],$v['price_display_mode'])&&!($old&&$old['price']===''&&$r['price']===''))$issue($e,$r['key'],'price','Enter a valid price; negative amounts are allowed only for extras.');
            }
            if($e==='promotions'){$code=strtoupper(trim($r['name']));if(isset($codes[$code])&&($r['id']===''||$codes[$code]!==$r['id']))$issue($e,$r['key'],'name','This code is already used by another promotion.');$codes[$code]=$r['id'];}
        }
        $clean['product']=$product;$clean['version']=$draft['version']??'';
        return ['draft'=>$clean,'issues'=>$issues];
    }
    private static function date(string $s): bool { $d=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$s);return $d&&$d->format('Y-m-d H:i:s')===$s; }
    public static function httpUrl(string $s): bool { return strlen($s)<=4000&&filter_var($s,FILTER_VALIDATE_URL)&&in_array(strtolower(parse_url($s,PHP_URL_SCHEME)??''),['http','https'],true)&&!parse_url($s,PHP_URL_USER); }
    public function save(array $draft,array $files=[]): array
    {
        $stored=[];$notice=null;
        try{
            $this->pdo->beginTransaction();$snap=$this->snapshot(true);
            if(!hash_equals($snap['version'],(string)($draft['version']??'')))throw new RuntimeException('This product changed after the worksheet was opened. Download your draft, then reload and import it to compare changes.',409);
            $check=$this->validate($draft,$snap,$files);if($check['issues']){$this->pdo->rollBack();return ['success'=>false,'issues'=>$check['issues']];}$d=$check['draft'];
            $ids=[];$base=[];foreach(self::ENTITIES as$e)$base[$e]=array_column($snap[$e],null,'key');
            foreach($d['variations']as&$v){if($v['_deleted']??false)continue;if($v['id']===''){$v['sku']='VRT-'.strtoupper(bin2hex(random_bytes(16)));$this->exec('INSERT INTO variations(product_id,SKU,name)VALUES(?,?,?)',[$this->pid,$v['sku'],$v['name']]);$v['id']=(string)$this->pdo->lastInsertId();$this->rememberKey('variations',$v['key'],'r:'.$v['id']);}$ids[$v['key']]=$v['id'];}unset($v);
            foreach(self::ENTITIES as$e)foreach($d[$e]as$r){
                $old=$base[$e][$r['key']]??null;if($r['_deleted']??false)continue;
                if($e==='variations')$vid=$r['id'];else $vid=$ids[$r['variation_key']];
                $upload=$files[$e][$r['key']]??[];
                foreach($upload as$f=>$file){
                    if(!($e==='images'&&$f==='link'||$e==='variations'&&in_array($f,['image','pdf_artwork'],true)))throw new InvalidArgumentException('Invalid attachment target.');
                    $sku=$e==='variations'?$r['sku']:($this->rows('SELECT SKU FROM variations WHERE variation_id=?',[$vid])[0]['SKU']);
                    $r[$f]=SafeUpload::store($file,$f==='pdf_artwork'?'pdf':'image',$snap['product']['sku'],$sku);$stored[]=$r[$f];
                }
                if($old&&!self::changed($r,$old,$e))continue;
                if($e==='variations'){
                    $cols=['name','type_id','parent_id','price_display_mode','image','pdf_artwork','name_pdf_artwork','delivery_time_days','delivery_price','delivery_price_type','delivery_options'];
                    $values=[$r['name'],$r['type_id']===''?null:$r['type_id'],$r['parent_key']===''?null:$ids[$r['parent_key']],$r['price_display_mode'],$r['image'],$r['pdf_artwork'],$r['name_pdf_artwork']];
                    $values=array_merge($values,$this->delivery($r,$old));$this->exec('UPDATE variations SET '.implode(',',array_map(fn($f)=>$f.'=?',$cols)).' WHERE variation_id=? AND product_id=?',array_merge($values,[$vid,$this->pid]));
                    $this->exec('INSERT INTO product_excel_positions(variation_id,position)VALUES(?,?) ON DUPLICATE KEY UPDATE position=VALUES(position)',[$vid,$r['position']]);
                }elseif($e==='promotions'){
                    $values=[$r['name'],$r['discount_type'],$r['discount_value'],$r['start_at']?:null,$r['end_at']?:null];
                    if(!$old||($old['_shared']??false)){
                        $this->exec('INSERT INTO promotions(name,discount_type,discount_value,start_at,end_at)VALUES(?,?,?,?,?)',$values);$newId=(string)$this->pdo->lastInsertId();
                        if($old)$this->exec('DELETE FROM variation_promotions WHERE variation_id=? AND promotion_id=?',[$vid,$old['id']]);
                        $this->exec('INSERT INTO variation_promotions(variation_id,promotion_id)VALUES(?,?)',[$vid,$newId]);$this->rememberKey($e,$r['key'],'r:'.$vid.'_'.$newId);
                    }else $this->exec('UPDATE promotions SET name=?,discount_type=?,discount_value=?,start_at=?,end_at=? WHERE promotion_id=?',array_merge($values,[$old['id']]));
                }else{
                    $table=['items'=>'items','images'=>'images','quantities'=>'prices'][$e];$pk=['items'=>'item_id','images'=>'image_id','quantities'=>'price_id'][$e];
                    if($e==='items'){$cols=['name','description'];$values=[$r['name'],$r['description']];}
                    elseif($e==='images'){$cols=['link','show_on_product_main'];$values=[$r['link'],$r['show_on_product_main']];}
                    else{$cols=['min_quantity','max_quantity','price','delivery_time_days','delivery_price','delivery_price_type','delivery_options'];$values=[$r['min_quantity']===''?null:$r['min_quantity'],$r['max_quantity']===''?null:$r['max_quantity'],$r['price']===''?null:$r['price']];$values=array_merge($values,$this->delivery($r,$old));}
                    if($old)$this->exec("UPDATE $table SET ".implode(',',array_map(fn($f)=>$f.'=?',$cols))." WHERE $pk=? AND variation_id=?",array_merge($values,[$old['id'],$vid]));
                    else{$this->exec("INSERT INTO $table(variation_id,".implode(',',$cols).')VALUES('.implode(',',array_fill(0,count($cols)+1,'?')).')',array_merge([$vid],$values));$this->rememberKey($e,$r['key'],'r:'.$this->pdo->lastInsertId());}
                }
            }
            foreach(['items','images','quantities','promotions']as$e)foreach($d[$e]as$r)if(($r['_deleted']??false)&&isset($base[$e][$r['key']])){
                $old=$base[$e][$r['key']];$vid=substr($old['variation_key'],2);
                if($e==='promotions')$this->exec('DELETE FROM variation_promotions WHERE variation_id=? AND promotion_id=?',[$vid,$old['id']]);
                else{$table=['items'=>'items','images'=>'images','quantities'=>'prices'][$e];$pk=['items'=>'item_id','images'=>'image_id','quantities'=>'price_id'][$e];$this->exec("DELETE FROM $table WHERE $pk=? AND variation_id=?",[$old['id'],$vid]);}
            }
            $deleted=array_values(array_filter($d['variations'],fn($r)=>($r['_deleted']??false)&&$r['id']!==''));
            foreach($deleted as$r)$this->exec('UPDATE variations SET parent_id=NULL WHERE variation_id=? AND product_id=?',[$r['id'],$this->pid]);
            foreach($deleted as$r){$this->exec('DELETE FROM product_excel_positions WHERE variation_id=?',[$r['id']]);$this->exec('DELETE FROM variations WHERE variation_id=? AND product_id=?',[$r['id'],$this->pid]);}
            $p=$d['product'];$old=$snap['product'];$status=$old['_status'];$requested=(int)$p['status'];
            $detailsChanged=false;foreach(['name','description','descriptive_tagline','group_id']as$f)$detailsChanged=$detailsChanged||$p[$f]!==$old[$f];
            $review=$requested!==($status['pending_status']??$status['status'])||($status['pending_status']!==null&&$detailsChanged);
            $this->exec('UPDATE products SET name=?,description=?,descriptive_tagline=?,group_id=?,status=?,pending_status=?,status_request_version=?,status_requested_at=CASE WHEN ?=1 THEN NOW() ELSE status_requested_at END WHERE product_id=?',[$p['name'],$p['description'],$p['descriptive_tagline'],$p['group_id'],$status['status'],$review?$requested:$status['pending_status'],$status['status_request_version']+($review?1:0),(int)$review,$this->pid]);
            if($review)$notice=$this->rows('SELECT p.*,s.email AS supplier_email,COALESCE(NULLIF(s.company_name,\'\'),s.contact_name) AS supplier_name,g.name AS group_name,c.name AS category_name FROM products p JOIN suppliers s ON s.supplier_id=p.supplier_id LEFT JOIN `groups` g ON g.group_id=p.group_id LEFT JOIN categories c ON c.category_id=g.category_id WHERE p.product_id=?',[$this->pid])[0];
            $savedSnapshot=$this->snapshot();$this->pdo->commit();return ['success'=>true,'snapshot'=>$savedSnapshot,'notice'=>$notice,'message'=>$review?'Changes saved. Status change submitted for approval.':'All product changes saved.'];
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();foreach($stored as$path)@unlink(dirname(__DIR__).'/'.$path);throw $e;}
    }
    private function delivery(array $r,?array $old): array
    {
        $days=DeliveryPrice::normalizeDays($r['delivery_time_days']);[$value,$type]=DeliveryPrice::normalize($r['delivery_price'],$r['delivery_price_type']);
        $options=$r['delivery_options']===''?null:$r['delivery_options'];
        if($options!==null&&(!$old||$options!==$old['delivery_options'])){$first=json_decode($options,true)[0]??[];$days=DeliveryPrice::normalizeDays($first['days']??null);[$value,$type]=DeliveryPrice::normalize($first['value']??null,$first['type']??'percentage');}
        elseif($options!==null)$options=DeliveryOptions::updateFirst($options,$days,$value,$type);
        return [$days,$value,$type,$options];
    }
}
