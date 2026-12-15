<?php
require_once __DIR__ . '/product_excel.php';

/** Value-only OOXML interchange with scoped manifests and keyed image placeholders. */
final class ProductExcelWorkbook
{
    public const MAX_BYTES=33554432;
    private const NS='http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const REL='http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const PLACEHOLDER='iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aOioAAAAASUVORK5CYII=';
    private const NAMES=['product'=>'Summary','variations'=>'Variations','items'=>'Items','images'=>'Images','quantities'=>'Quantities','promotions'=>'Promotions'];
    public static function col(int $n): string { $s='';do{$s=chr(65+$n%26).$s;$n=intdiv($n,26)-1;}while($n>=0);return $s; }
    private static function x($s): string { return htmlspecialchars((string)$s,ENT_XML1|ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
    private static function cell(int $c,int $r,$value,int $style=0): string { return '<c r="'.self::col($c).$r.'" s="'.$style.'" t="inlineStr"><is><t xml:space="preserve">'.self::x($value).'</t></is></c>'; }
    private static function doc(string $xml): DOMDocument { if(stripos($xml,'<!DOCTYPE')!==false||stripos($xml,'<!ENTITY')!==false)throw new InvalidArgumentException('Unsupported XML in workbook.');$d=new DOMDocument();$prior=libxml_use_internal_errors(true);try{if(!$d->loadXML($xml,LIBXML_NONET|LIBXML_COMPACT))throw new InvalidArgumentException('Invalid workbook XML.');}finally{libxml_clear_errors();libxml_use_internal_errors($prior);}return $d; }
    private static function part(string $source,string $target): string { if(strpos($target,'\\')!==false||preg_match('/^[a-z]+:/i',$target))throw new InvalidArgumentException('External workbook relationships are unsupported.');$path=$target!==''&&$target[0]==='/'?substr($target,1):dirname($source).'/'.$target;$parts=[];foreach(explode('/',$path)as$p){if($p===''||$p==='.')continue;if($p==='..'){if(!$parts)throw new InvalidArgumentException('Invalid workbook path.');array_pop($parts);}else$parts[]=$p;}return implode('/',$parts); }
    private static function relationships(ZipArchive $z,string $source): array { $path=dirname($source).'/_rels/'.basename($source).'.rels';$xml=$z->getFromName($path);if($xml===false)return [];$out=[];foreach(self::doc($xml)->getElementsByTagName('Relationship')as$r)$out[$r->getAttribute('Id')]=['target'=>$r->getAttribute('Target'),'external'=>$r->getAttribute('TargetMode')==='External'];return $out; }
    public static function blank(string $e,string $key): array { $r=['key'=>$key,'id'=>''];foreach(ProductExcel::FIELDS[$e]as$f=>$l)$r[$f]='';if($e==='variations'){$r['sku']='';$r['position']='0';$r['price_display_mode']='prices';}if(in_array($e,['variations','quantities'],true))$r['delivery_price_type']='percentage';if($e==='images')$r['show_on_product_main']='0';if($e==='promotions')$r['discount_type']='percentage';return $r; }
    private static function localImage(string $link): ?array { if(ProductExcel::httpUrl($link))return null;$root=realpath(dirname(__DIR__));$path=realpath($root.'/'.ltrim($link,'/'));if(!$path||strpos($path,$root.'/controller/')!==0||!is_file($path))return null;try{$ext=SafeUpload::inspect($path,basename($path),'image');return ['bytes'=>file_get_contents($path),'extension'=>$ext];}catch(Throwable $e){return null;} }
    /** Preview saved images only; pending uploads must retain their original bytes. */
    private static function imagePreview(?array $image): ?array
    {
        if (!$image) return null;
        $size = @getimagesizefromstring($image['bytes']);
        if (!$size) return null;
        if (max($size[0], $size[1]) <= 256 && strlen($image['bytes']) <= 65536) return $image;
        if (!function_exists('imagecreatefromstring')) return null;
        $source = @imagecreatefromstring($image['bytes']);
        if (!$source) return null;
        try {
            foreach ([256, 128] as $edge) {
                $scale = min(1, $edge / max($size[0], $size[1]));
                $width = max(1, (int)round($size[0] * $scale));
                $height = max(1, (int)round($size[1] * $scale));
                $preview = imagecreatetruecolor($width, $height);
                try {
                    imagealphablending($preview, false);
                    imagesavealpha($preview, true);
                    imagecopyresampled($preview, $source, 0, 0, 0, 0, $width, $height, $size[0], $size[1]);
                    ob_start();
                    try { imagepng($preview, null, 6); $bytes = ob_get_contents(); }
                    finally { ob_end_clean(); }
                } finally { imagedestroy($preview); }
                if (strlen($bytes) <= 65536) return ['bytes'=>$bytes, 'extension'=>'png'];
            }
            return null;
        } finally { imagedestroy($source); }
    }
    public static function export(ProductExcel $model,array $draft,array $files=[]): string
    {
        $s=$model->snapshot();$token=bin2hex(random_bytes(24));$manifest=['schema'=>1,'snapshot'=>$s,'rows'=>[],'image_hashes'=>[],'pending_images'=>[],'pending_assets'=>[],'options'=>[]];
        $all=[];$total=0;
        foreach(ProductExcel::ENTITIES as$e){$all[$e]=$draft[$e]??$s[$e];if(!is_array($all[$e])||($total+=count($all[$e]))>ProductExcel::MAX_ROWS)throw new InvalidArgumentException('Too many records.');$base=array_column($s[$e],null,'key');$seen=[];foreach($all[$e]as$r){$key=$r['key']??'';if(!is_string($key)||!preg_match('/^(?:r:[1-9][0-9]*(?:_[1-9][0-9]*)?|n:[a-zA-Z0-9_-]{1,72})$/D',$key)||isset($seen[strtolower($key)])||(strpos($key,'r:')===0&&!isset($base[$key])))throw new InvalidArgumentException('Invalid record reference.');$seen[strtolower($key)]=true;$manifest['rows'][$e][$key]=$base[$key]??null;}
            for($n=0;$n<50;$n++){$key='n:'.bin2hex(random_bytes(16));$all[$e][]=self::blank($e,$key);$manifest['rows'][$e][$key]=null;}
        }
        $refs=[];foreach($all['variations']as$i=>$v)$refs[$v['key']]=($v['name']?:'New variation '.($i+1)).' ['.$v['key'].']';
        $opts=['Variations'=>$refs,'Types'=>[],'Categories'=>[],'Groups'=>[],'Statuses'=>ProductStatus::LABELS,'PriceTypes'=>PriceType::LABELS,'YesNo'=>['0'=>'No','1'=>'Yes'],'DiscountTypes'=>['percentage'=>'Percentage','fixed'=>'Fixed amount'],'SurchargeTypes'=>['percentage'=>'Percentage','amount'=>'Amount']];
        foreach($s['types']as$t)$opts['Types'][(string)$t['type_id']]=$t['type_name'].' ['.$t['type_id'].']';foreach($s['categories']as$c)if($c['approved']||(string)$c['category_id']===$s['product']['category_id'])$opts['Categories'][(string)$c['category_id']]=$c['name'].' ['.$c['category_id'].']';foreach($s['groups']as$g)if($g['approved']||(string)$g['group_id']===$s['product']['group_id'])$opts['Groups'][(string)$g['group_id']]=$g['name'].' ['.$g['group_id'].']';
        $manifest['options']=$opts;
        $map=['type_id'=>'Types','parent_key'=>'Variations','variation_key'=>'Variations','category_id'=>'Categories','group_id'=>'Groups','status'=>'Statuses','price_display_mode'=>'PriceTypes','show_on_product_main'=>'YesNo','discount_type'=>'DiscountTypes','delivery_price_type'=>'SurchargeTypes'];
        $path=tempnam(sys_get_temp_dir(),'dot63_product_');$open=true;$z=new ZipArchive();if($z->open($path,ZipArchive::OVERWRITE)!==true)throw new RuntimeException('Cannot create workbook.');
        try{
            $sheetIndex=0;$sheets='';$rels='';$overrides='';$drawing='';$drawRels='';$media=0;$previewBudget=8*1024*1024;
            foreach(self::NAMES as$e=>$name){$sheetIndex++;$part='xl/worksheets/sheet'.$sheetIndex.'.xml';$sheets.='<sheet name="'.$name.'" sheetId="'.$sheetIndex.'" r:id="r'.$sheetIndex.'"/>';$rels.='<Relationship Id="r'.$sheetIndex.'" Type="'.self::REL.'/worksheet" Target="worksheets/sheet'.$sheetIndex.'.xml"/>';$overrides.='<Override PartName="/'.$part.'" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
                $rows='';$valid='';$cols='';
                if($e==='product'){
                    $rows.='<row r="1">'.self::cell(0,1,'Product Details',1).self::cell(1,1,$s['product']['sku'],2).'</row>';$n=2;
                    foreach(ProductExcel::FIELDS['product']as$f=>$label){$value=$draft['product'][$f]??$s['product'][$f];if(isset($map[$f]))$value=$opts[$map[$f]][$value]??$value;$rows.='<row r="'.$n.'">'.self::cell(0,$n,$label,1).self::cell(1,$n,$value,0).self::cell(2,$n,$f,2).'</row>';if(isset($map[$f]))$valid.=self::validation('B'.$n,$map[$f]);$n++;}
                    $rows.='<row r="10">'.self::cell(0,10,'How to use this file',1).self::cell(1,10,'Edit Product Details here and records in their own sheets. Import reviews changes; Save applies them.',2).'</row>';
                    $rows.='<row r="11">'.self::cell(0,11,'Images',1).self::cell(1,11,'Saved images use small previews or placeholders; unchanged pictures retain the original files. Use Change Picture in Images, keeping the object name, or enter a URL.',2).'</row>';
                    $rows.='<row r="12">'.self::cell(0,12,'Dates',1).self::cell(1,12,'Use YYYY-MM-DD HH:MM:SS. Rows omitted from a sheet are preserved. Use Delete=Yes to remove a record.',2).'</row>';
                    $help=[
                        'Adding rows'=>'The 50 prepared rows are a starting point. Unprotect the sheet (no password) to append rows. Use a unique Reference such as n:lanyard-51; leave ID and SKU empty. Keep existing references unchanged. Maximum: 5,000 total product records.',
                        'Linking new rows'=>'Use the new variation Reference in Parent or Variation, for example n:lanyard-51. References use n: followed by 1–72 letters, digits, underscores or hyphens. Reuse the same references when importing the file again.',
                        'Express delivery'=>'Delivery options uses JSON: [{"days":10,"value":20,"type":"percentage"},{"days":6,"value":45,"type":"percentage"}]. Use 20 for 20%, not 0.20. Add a standard option with its actual days and value 0 if needed.',
                        '25 days, no surcharge'=>'Use [{"days":25,"value":0,"type":"amount"}] in Delivery options for one standard option. These are working days; the preview keeps the configured days.',
                        'Bulk delivery edits'=>'Copy Delivery options down the required rows in Variations and Quantities. A changed options list replaces that row’s old list. To clear delivery on a row, clear Delivery options, Delivery days and Delivery surcharge.',
                        'Combining delivery'=>'Only days shared by all configured selected rows are offered, and their surcharges add together. Configure express charges once on the print method; leave other delivery rows empty or include the same days at zero surcharge.'
                    ];$n=13;foreach($help as$label=>$message){$rows.='<row r="'.$n.'" ht="75" customHeight="1">'.self::cell(0,$n,$label,1).self::cell(1,$n,$message,3).'</row>';$n++;}
                    $n=20;$rows.='<row r="'.$n.'">'.self::cell(0,$n,'Variation',1).self::cell(1,$n,'Parent',1).self::cell(2,$n,'Items',1).self::cell(3,$n,'Images',1).self::cell(4,$n,'Quantity ranges',1).self::cell(5,$n,'Promotions',1).'</row>';$n++;
                    foreach($all['variations']as$v){if($v['name']===''||($v['_deleted']??false))continue;$rows.='<row r="'.$n.'">'.self::cell(0,$n,$v['name'],2).self::cell(1,$n,$refs[$v['parent_key']]??'',2);foreach(['items','images','quantities','promotions']as$c=>$dep)$rows.=self::cell($c+2,$n,count(array_filter($all[$dep],fn($r)=>($r['variation_key']??'')===$v['key']&&!($r['_deleted']??false))),2);$rows.='</row>';$n++;}
                    $cols='<col min="1" max="1" width="28" customWidth="1"/><col min="2" max="2" width="85" customWidth="1"/><col min="3" max="6" width="20" customWidth="1"/>';$filter='';
                }else{
                    $fields=['key'=>'Reference','id'=>'ID']+($e==='variations'?['sku'=>'SKU']:[])+ProductExcel::FIELDS[$e]+['_deleted'=>'Delete'];if($e==='images')$fields['embedded']='Embedded image (Change Picture)';$manifest['fields'][$e]=$fields;$keys=array_keys($fields);$rows.='<row r="1">';foreach(array_values($fields)as$c=>$label){$rows.=self::cell($c,1,$label,1);$cols.='<col min="'.($c+1).'" max="'.($c+1).'" width="'.(in_array($keys[$c],['name','description','link','variation_key','parent_key','embedded'],true)?34:22).'" customWidth="1"/>';}$rows.='</row>';
                    $base=array_column($s[$e],null,'key');
                    foreach($all[$e]as$i=>$r){$n=$i+2;$old=$base[$r['key']]??null;$rows.='<row r="'.$n.'"'.($e==='images'?' ht="62" customHeight="1"':'').'>';
                        foreach($keys as$c=>$f){$locked=in_array($f,['key','id','sku','image','pdf_artwork','embedded'],true)||(($old['_is_default']??false)&&in_array($f,['name','type_id','parent_key'],true));$value=$f==='key'?$r['key']:($f==='_deleted'?(!empty($r[$f])?'Yes':'No'):($f==='embedded'?'':($locked?($old[$f]??''):($r[$f]??''))));if(isset($map[$f]))$value=$opts[$map[$f]][$value]??$value;$rows.=self::cell($c,$n,$value,$locked?2:0);}
                        $rows.='</row>';
                        if($e==='images'){
                            $img=null;if(isset($files[$e][$r['key']]['link'])){$f=$files[$e][$r['key']]['link'];$ext=SafeUpload::inspect($f['tmp_name'],$f['name'],'image');$img=['bytes'=>file_get_contents($f['tmp_name']),'extension'=>$ext];$manifest['pending_images'][$r['key']]=true;}
                            elseif($old&&($r['link']??'')===$old['link']&&$previewBudget>=65536){$img=self::imagePreview(self::localImage($old['link']));if($img)$previewBudget-=strlen($img['bytes']);}
                            $img=$img??['bytes'=>base64_decode(self::PLACEHOLDER),'extension'=>'png'];$manifest['image_hashes'][$r['key']]=hash('sha256',$img['bytes']);$media++;$mediaName='image'.$media.'.'.$img['extension'];$z->addFromString('xl/media/'.$mediaName,$img['bytes']);$drawRels.='<Relationship Id="img'.$media.'" Type="'.self::REL.'/image" Target="../media/'.$mediaName.'"/>';
                            $col=count($fields)-1;$drawing.='<xdr:twoCellAnchor editAs="oneCell"><xdr:from><xdr:col>'.$col.'</xdr:col><xdr:colOff>40000</xdr:colOff><xdr:row>'.($n-1).'</xdr:row><xdr:rowOff>40000</xdr:rowOff></xdr:from><xdr:to><xdr:col>'.($col+1).'</xdr:col><xdr:colOff>0</xdr:colOff><xdr:row>'.$n.'</xdr:row><xdr:rowOff>0</xdr:rowOff></xdr:to><xdr:pic><xdr:nvPicPr><xdr:cNvPr id="'.$media.'" name="'.self::x('image:'.$r['key']).'" descr="'.self::x('Replace image for '.$r['key']).'"/><xdr:cNvPicPr><a:picLocks noChangeAspect="1"/></xdr:cNvPicPr></xdr:nvPicPr><xdr:blipFill><a:blip r:embed="img'.$media.'"/><a:stretch><a:fillRect/></a:stretch></xdr:blipFill><xdr:spPr><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></xdr:spPr></xdr:pic><xdr:clientData/></xdr:twoCellAnchor>';
                        }
                    }
                    foreach($keys as$c=>$f)if(isset($map[$f]))$valid.=self::validation(self::col($c).'2:'.self::col($c).(count($all[$e])+1),$map[$f]);$valid.=self::validation(self::col(array_search('_deleted',$keys,true)).'2:'.self::col(array_search('_deleted',$keys,true)).(count($all[$e])+1),'YesNo');
                    $filter='<autoFilter ref="A1:'.self::col(count($keys)-1).(count($all[$e])+1).'"/>';
                }
                $xml='<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="'.self::NS.'" xmlns:r="'.self::REL.'"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><cols>'.$cols.'</cols><sheetData>'.$rows.'</sheetData><sheetProtection sheet="1" objects="0" scenarios="1" autoFilter="0" sort="0" selectLockedCells="0" selectUnlockedCells="0"/>'.$filter.($valid?'<dataValidations count="'.substr_count($valid,'<dataValidation ').'">'.$valid.'</dataValidations>':'').($e==='images'?'<drawing r:id="drawing1"/>':'').'</worksheet>';
                $z->addFromString($part,$xml);
                if($e==='images')$z->addFromString('xl/worksheets/_rels/sheet'.$sheetIndex.'.xml.rels',self::rels('<Relationship Id="drawing1" Type="'.self::REL.'/drawing" Target="../drawings/drawing1.xml"/>'));
            }
            if($drawing){$z->addFromString('xl/drawings/drawing1.xml','<?xml version="1.0"?><xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="'.self::REL.'">'.$drawing.'</xdr:wsDr>');$z->addFromString('xl/drawings/_rels/drawing1.xml.rels',self::rels($drawRels));$overrides.='<Override PartName="/xl/drawings/drawing1.xml" ContentType="application/vnd.openxmlformats-officedocument.drawing+xml"/>';}
            $sheetIndex++;$sheets.='<sheet name="Options" sheetId="'.$sheetIndex.'" state="veryHidden" r:id="options"/>';$rels.='<Relationship Id="options" Type="'.self::REL.'/worksheet" Target="worksheets/options.xml"/>';$overrides.='<Override PartName="/xl/worksheets/options.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $defined='';$optionRows='';$max=max(array_map('count',$opts));foreach(array_keys($opts)as$c=>$name)$defined.='<definedName name="'.$name.'">Options!$'.self::col($c).'$1:$'.self::col($c).'$'.max(1,count($opts[$name])).'</definedName>';
            for($i=0;$i<$max;$i++){$optionRows.='<row r="'.($i+1).'">';foreach(array_values($opts)as$c=>$values)$optionRows.=self::cell($c,$i+1,array_values($values)[$i]??'',2);$optionRows.='</row>';}
            $z->addFromString('xl/worksheets/options.xml','<?xml version="1.0"?><worksheet xmlns="'.self::NS.'"><sheetData>'.$optionRows.'</sheetData></worksheet>');
            foreach($files['variations']??[] as$key=>$assets)foreach($assets as$field=>$file){
                if(!in_array($field,['image','pdf_artwork'],true)||!array_key_exists($key,$manifest['rows']['variations']))throw new InvalidArgumentException('Invalid variation attachment.');
                $ext=SafeUpload::inspect($file['tmp_name'],$file['name'],$field==='pdf_artwork'?'pdf':'image');$asset='xl/media/draft_asset_'.count($manifest['pending_assets']).'.'.$ext;
                $bytes=file_get_contents($file['tmp_name']);$z->addFromString($asset,$bytes);$manifest['pending_assets'][]=['key'=>$key,'field'=>$field,'part'=>$asset,'hash'=>hash('sha256',$bytes)];
            }
            $styles='<styleSheet xmlns="'.self::NS.'"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="4"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FFDDF2DF"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FFF0F2F4"/></patternFill></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="4"><xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" applyProtection="1"><protection locked="0"/></xf><xf numFmtId="49" fontId="1" fillId="2" borderId="0" xfId="0"/><xf numFmtId="49" fontId="0" fillId="3" borderId="0" xfId="0" applyProtection="1"><protection locked="1"/></xf><xf numFmtId="49" fontId="0" fillId="3" borderId="0" xfId="0" applyAlignment="1" applyProtection="1"><alignment vertical="top" wrapText="1"/><protection locked="1"/></xf></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
            $z->addFromString('xl/styles.xml',$styles);$rels.='<Relationship Id="styles" Type="'.self::REL.'/styles" Target="styles.xml"/>';
            $z->addFromString('xl/workbook.xml','<?xml version="1.0"?><workbook xmlns="'.self::NS.'" xmlns:r="'.self::REL.'"><sheets>'.$sheets.'</sheets><definedNames>'.$defined.'</definedNames></workbook>');$z->addFromString('xl/_rels/workbook.xml.rels',self::rels($rels));
            $z->addFromString('docProps/custom.xml','<?xml version="1.0"?><Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/custom-properties" xmlns:vt="http://schemas.openxmlformats.org/officeDocument/2006/docPropsVTypes"><property fmtid="{D5CDD505-2E9C-101B-9397-08002B2CF9AE}" pid="2" name="Dot63ProductWorkbook"><vt:lpwstr>'.$token.'</vt:lpwstr></property></Properties>');
            $z->addFromString('_rels/.rels',self::rels('<Relationship Id="book" Type="'.self::REL.'/officeDocument" Target="xl/workbook.xml"/><Relationship Id="custom" Type="'.self::REL.'/custom-properties" Target="docProps/custom.xml"/>'));
            $types='';foreach(['png'=>'image/png','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','gif'=>'image/gif','webp'=>'image/webp','pdf'=>'application/pdf']as$ext=>$mime)$types.='<Default Extension="'.$ext.'" ContentType="'.$mime.'"/>';
            $z->addFromString('[Content_Types].xml','<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'.$types.'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/><Override PartName="/docProps/custom.xml" ContentType="application/vnd.openxmlformats-officedocument.custom-properties+xml"/>'.$overrides.'</Types>');
            $partBytes=0;for($i=0;$i<$z->numFiles;$i++)$partBytes+=$z->statIndex($i)['size'];if($z->numFiles>1500||$partBytes>96*1024*1024)throw new InvalidArgumentException('This workbook has too many embedded images. Use image links or smaller files.');$z->close();$open=false;if(filesize($path)>self::MAX_BYTES)throw new InvalidArgumentException('Workbook exceeds 32 MB. Use image links or smaller image files.');$model->rememberWorkbook($token,$manifest);return $path;
        }catch(Throwable $e){if($open)$z->close();@unlink($path);throw $e;}
    }
    private static function rels(string $rows): string {return '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$rows.'</Relationships>';}
    private static function validation(string $range,string $list): string{return '<dataValidation type="list" allowBlank="1" showErrorMessage="0" sqref="'.$range.'"><formula1>'.$list.'</formula1></dataValidation>';}
    private static function cells(ZipArchive $z,string $part,array $shared): array
    {
        $xml=$z->getFromName($part);if($xml===false)throw new InvalidArgumentException('A required worksheet is missing.');$d=self::doc($xml);$out=[];
        foreach($d->getElementsByTagNameNS(self::NS,'row')as$row){$n=(int)$row->getAttribute('r');if($n<1||$n>ProductExcel::MAX_ROWS+200)throw new InvalidArgumentException('Too many worksheet rows.');foreach($row->getElementsByTagNameNS(self::NS,'c')as$c){if(!preg_match('/^([A-Z]{1,3})([1-9]\d*)$/D',$c->getAttribute('r'),$m)||(int)$m[2]!==$n)throw new InvalidArgumentException('Invalid cell reference.');$col=0;foreach(str_split($m[1])as$letter)$col=$col*26+ord($letter)-64;if($col>64)throw new InvalidArgumentException('Too many worksheet columns.');if($c->getElementsByTagNameNS(self::NS,'f')->length)throw new InvalidArgumentException('Enter values instead of formulas ('.$c->getAttribute('r').').');$t=$c->getAttribute('t');$v=$t==='inlineStr'?($c->getElementsByTagNameNS(self::NS,'is')->item(0)->textContent??''):($c->getElementsByTagNameNS(self::NS,'v')->item(0)->textContent??'');if($t==='s')$v=$shared[(int)$v]??'';if(isset($out[$n][$col-1]))throw new InvalidArgumentException('Duplicate cell.');$out[$n][$col-1]=(string)$v;}}
        ksort($out);return $out;
    }
    public static function import(ProductExcel $model,string $path): array
    {
        if(!is_file($path)||filesize($path)>self::MAX_BYTES)throw new InvalidArgumentException('Upload an .xlsx workbook of up to 32 MB.');$z=new ZipArchive();if($z->open($path)!==true)throw new InvalidArgumentException('Invalid .xlsx workbook.');
        try{
            $total=0;$names=[];if($z->numFiles>1500)throw new InvalidArgumentException('Too many workbook parts.');for($i=0;$i<$z->numFiles;$i++){$st=$z->statIndex($i);$total+=$st['size'];if($total>96*1024*1024||$st['size']>32*1024*1024||preg_match('~vbaProject|activeX|externalLinks|\.\./~i',$st['name'])||isset($names[$st['name']]))throw new InvalidArgumentException('Unsafe or oversized workbook.');$names[$st['name']]=true;}
            $custom=$z->getFromName('docProps/custom.xml');if($custom===false)throw new InvalidArgumentException('Use an Excel file downloaded from this product.');$token='';foreach(self::doc($custom)->getElementsByTagName('property')as$p)if($p->getAttribute('name')==='Dot63ProductWorkbook')$token=trim($p->textContent);if(!preg_match('/^[a-f0-9]{48}$/D',$token))throw new InvalidArgumentException('Workbook reference is missing.');$manifest=$model->workbook($token);
            $shared=[];$strings=$z->getFromName('xl/sharedStrings.xml');if($strings!==false)foreach(self::doc($strings)->getElementsByTagNameNS(self::NS,'si')as$si)$shared[]=$si->textContent;
            $rels=self::relationships($z,'xl/workbook.xml');$book=$z->getFromName('xl/workbook.xml');if($book===false)throw new InvalidArgumentException('Workbook missing.');$parts=[];foreach(self::doc($book)->getElementsByTagNameNS(self::NS,'sheet')as$sh){$r=$rels[$sh->getAttributeNS(self::REL,'id')]??null;if(!$r||$r['external'])throw new InvalidArgumentException('Invalid worksheet relationship.');$parts[$sh->getAttribute('name')]=self::part('xl/workbook.xml',$r['target']);}
            $snap=$model->snapshot();$draft=['product'=>$snap['product'],'version'=>$snap['version']];$issues=[];$attachments=[];$keyMap=[];$options=$manifest['options'];$fieldsMap=['type_id'=>'Types','parent_key'=>'Variations','variation_key'=>'Variations','category_id'=>'Categories','group_id'=>'Groups','status'=>'Statuses','price_display_mode'=>'PriceTypes','show_on_product_main'=>'YesNo','discount_type'=>'DiscountTypes','delivery_price_type'=>'SurchargeTypes'];
            $merge=static function(string $e,string $key,string $f,string $received,?array $old,?array $now)use(&$issues):string{
                // JSON formatting and option order do not constitute a concurrent edit.
                if($f==='delivery_options'&&$received!==''){
                    try{
                        $canonical=static fn($json)=>json_encode(DeliveryOptions::normalize(json_decode($json,true,32,JSON_THROW_ON_ERROR)));
                        $incoming=$canonical($received);
                        if($old&&!empty($old[$f])&&$incoming===$canonical($old[$f]))$received=$old[$f];
                        elseif($now&&!empty($now[$f])&&$incoming===$canonical($now[$f]))$received=$now[$f];
                    }catch(Throwable $error){/* Validation reports invalid delivery options when saving. */}
                }
                if($old&&$now){$before=(string)($old[$f]??'');$current=(string)($now[$f]??'');if($received===$before)return $current;if($current!==$before&&$current!==$received)$issues[]=['entity'=>$e,'key'=>$key,'field'=>$f,'message'=>'This value changed after the workbook was downloaded. Choose the workbook or current value.','incoming'=>$received,'current'=>$current,'code'=>'conflict'];}elseif(!$old&&$now&&$received!==(string)($now[$f]??''))$issues[]=['entity'=>$e,'key'=>$key,'field'=>$f,'message'=>'This previously imported record now has a different value. Choose the workbook or current value.','incoming'=>$received,'current'=>(string)($now[$f]??''),'code'=>'conflict'];return $received;};
            $productCells=self::cells($z,$parts['Summary']??'', $shared);$n=2;foreach(ProductExcel::FIELDS['product']as$f=>$label){if(($productCells[$n][0]??'')!==$label||($productCells[$n][2]??'')!==$f)throw new InvalidArgumentException('Do not alter the Summary labels.');$value=$productCells[$n][1]??'';if(isset($fieldsMap[$f])){$id=array_search($value,$options[$fieldsMap[$f]],true);if($id!==false)$value=(string)$id;}$draft['product'][$f]=$merge('product','',$f,$value,$manifest['snapshot']['product'],$snap['product']);$n++;}
            $recordCount=0;
            foreach(ProductExcel::ENTITIES as$e){$values=self::cells($z,$parts[self::NAMES[$e]]??'', $shared);$fields=$manifest['fields'][$e];$keys=array_keys($fields);foreach(array_values($fields)as$c=>$label)if(($values[1][$c]??'')!==$label)throw new InvalidArgumentException('Keep the column headings in '.self::NAMES[$e].'.');$current=array_column($snap[$e],null,'key');$out=$current;$seen=[];$seenTargets=[];
                foreach($values as$n=>$cells){if($n===1)continue;$r=[];foreach($keys as$c=>$f)$r[$f]=$cells[$c]??'';$key=$r['key'];$old=$manifest['rows'][$e][$key]??null;
                    $hasData=false;foreach(ProductExcel::FIELDS[$e]as$f=>$label)if(!in_array($f,['position','price_display_mode','delivery_price_type','show_on_product_main','discount_type'],true)&&trim($r[$f]??'')!=='')$hasData=true;
                    if(!$hasData&&!$old)continue;
                    // Only existing records require a manifest entry. New references are supplied by the user.
                    if((!array_key_exists($key,$manifest['rows'][$e]??[])&&!preg_match('/^n:[a-zA-Z0-9_-]{1,72}$/D',$key))||isset($seen[strtolower($key)]))throw new InvalidArgumentException('Invalid or duplicate reference in '.self::NAMES[$e].' row '.$n.'. Keep existing references; use a unique n: reference (for example n:option-51) for a new row.');$seen[strtolower($key)]=true;
                    $mapped=$model->mappedKey($e,$key);$target=$mapped??$key;if(isset($seenTargets[$target]))throw new InvalidArgumentException('Duplicate record in '.self::NAMES[$e].' row '.$n.'.');$seenTargets[$target]=true;
                    $now=$current[$target]??null;if(($old||$mapped)&&!$now)throw new InvalidArgumentException('A record in this workbook was deleted. Download a new file.');$keyMap[$e][$key]=$target;$row=$now??self::blank($e,$target);$delete=strtolower(trim($r['_deleted']));if(!in_array($delete,['','yes','no','1','0','true','false'],true))throw new InvalidArgumentException('Choose Yes or No in the Delete column.');$row['_deleted']=in_array($delete,['yes','1','true'],true);if($row['_deleted']&&$old&&$now&&ProductExcel::changed($old,$now,$e))$issues[]=['entity'=>$e,'key'=>$target,'field'=>'_deleted','message'=>'This record changed after download. Confirm deletion or keep it.','incoming'=>true,'current'=>false,'code'=>'conflict'];
                    if($r['id']!==(string)($old['id']??'')||($e==='variations'&&$r['sku']!==(string)($old['sku']??'')))throw new InvalidArgumentException('An ID or SKU was changed in '.self::NAMES[$e].' row '.$n.'.');
                    if(in_array($e,['variations','quantities'],true)&&$r['delivery_options']!==''){
                        try{
                            $delivery=DeliveryOptions::normalize(json_decode($r['delivery_options'],true,32,JSON_THROW_ON_ERROR));
                            $previous=$old&&$old['delivery_options']!==''?DeliveryOptions::normalize(json_decode($old['delivery_options'],true,32,JSON_THROW_ON_ERROR)):null;
                            // A changed list owns its scalar fields, including when reimporting an addition.
                            if($delivery!==$previous){$first=$delivery[0]??[];$r['delivery_time_days']=(string)($first['days']??'');$r['delivery_price']=(string)($first['value']??'');$r['delivery_price_type']=$first['type']??'percentage';}
                        }catch(Throwable $error){/* Keep invalid input for field validation. */}
                    }
                    $defaults=self::blank($e,$target);
                    foreach(ProductExcel::FIELDS[$e]as$f=>$label){$value=$r[$f];if(!$old&&$value===''&&in_array($f,['position','price_display_mode','delivery_price_type','show_on_product_main','discount_type'],true))$value=$defaults[$f];if(isset($fieldsMap[$f])){$id=array_search($value,$options[$fieldsMap[$f]],true);if($id!==false)$value=(string)$id;}
                        if(in_array($f,['parent_key','variation_key'],true)&&preg_match('/\[((?:r:[1-9][0-9]*|n:[a-zA-Z0-9_-]{1,72}))\]$/D',$value,$ref))$value=$ref[1];
                        if(in_array($f,['parent_key','variation_key'],true)){$value=$model->mappedKey('variations',$value)??$value;if($old)$old[$f]=$model->mappedKey('variations',$old[$f])??$old[$f];}
                        if(in_array($f,['image','pdf_artwork'],true)||(($old['_is_default']??false)&&in_array($f,['name','type_id','parent_key'],true))){if($value!==(string)($old[$f]??''))throw new InvalidArgumentException('A protected field was changed in '.self::NAMES[$e].' row '.$n.'.');$value=(string)($now[$f]??'');}
                        if(in_array($f,['start_at','end_at'],true)&&is_numeric($value)){if((float)$value<1||(float)$value>2958465)throw new InvalidArgumentException('Invalid Excel date.');$value=(new DateTimeImmutable('1899-12-30 00:00:00'))->modify('+'.(int)round((float)$value*86400).' seconds')->format('Y-m-d H:i:s');}
                        if(in_array($f,['position','min_quantity','max_quantity','price','delivery_time_days','delivery_price','discount_value'],true)&&$now&&is_numeric($value)&&is_numeric($now[$f])&&(float)$value===(float)$now[$f])$value=(string)$now[$f];
                        $row[$f]=$merge($e,$target,$f,$value,$old,$now);
                    }
                    $out[$target]=$row;
                }
                $recordCount+=count($out);if($recordCount>ProductExcel::MAX_ROWS)throw new InvalidArgumentException('The product worksheet supports up to 5,000 records.');
                $draft[$e]=array_values($out);
            }
            // Drawing names carry row identity; sorting or moving a picture cannot change its owner.
            $imagePart=$parts['Images'];$imageRels=self::relationships($z,$imagePart);$sheetDoc=self::doc($z->getFromName($imagePart));$seenImages=[];
            foreach($sheetDoc->getElementsByTagNameNS(self::NS,'drawing')as$draw){$r=$imageRels[$draw->getAttributeNS(self::REL,'id')]??null;if(!$r||$r['external'])throw new InvalidArgumentException('Invalid image relationship.');$part=self::part($imagePart,$r['target']);$drawingXml=$z->getFromName($part);if($drawingXml===false)throw new InvalidArgumentException('Image drawing missing.');$dr=self::relationships($z,$part);
                foreach(self::doc($drawingXml)->getElementsByTagNameNS('http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing','pic')as$pic){$props=$pic->getElementsByTagNameNS('http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing','cNvPr')->item(0);$name=$props?$props->getAttribute('name'):'';if(strpos($name,'image:')!==0)throw new InvalidArgumentException('Use Change Picture on a template image placeholder. Unlinked pictures cannot be assigned safely.');$key=substr($name,6);if(isset($seenImages[$key])||!isset($manifest['image_hashes'][$key]))throw new InvalidArgumentException('Duplicate or unknown image reference.');$seenImages[$key]=true;$blip=$pic->getElementsByTagNameNS('http://schemas.openxmlformats.org/drawingml/2006/main','blip')->item(0);$rel=$blip?($dr[$blip->getAttributeNS(self::REL,'embed')]??null):null;if(!$rel||$rel['external'])throw new InvalidArgumentException('Only embedded template images are supported.');$asset=self::part($part,$rel['target']);$bytes=$z->getFromName($asset);if($bytes===false||strlen($bytes)>SafeUpload::MAX_BYTES)throw new InvalidArgumentException('An embedded image is missing or too large.');if(hash('sha256',$bytes)===$manifest['image_hashes'][$key]&&empty($manifest['pending_images'][$key]))continue;
                    $target=$keyMap['images'][$key]??($model->mappedKey('images',$key)??$key);$idx=array_search($target,array_column($draft['images'],'key'),true);if($idx===false)throw new InvalidArgumentException('Select a variation for the new image in its template row.');if($draft['images'][$idx]['_deleted']??false)continue;
                    $imageNow=array_column($snap['images'],null,'key')[$target]??null;$imageOld=$manifest['rows']['images'][$key]??null;
                    $currentImage=$imageNow?self::localImage($imageNow['link']):null;
                    if($currentImage&&hash('sha256',$currentImage['bytes'])===hash('sha256',$bytes))continue;
                    if($imageNow&&(!$imageOld||$imageNow['link']!==$imageOld['link']))throw new InvalidArgumentException('An image was replaced after this workbook was downloaded. Download a new workbook before replacing it again.');
                    if($draft['images'][$idx]['link']!==($imageNow['link']??''))throw new InvalidArgumentException('Use either a new image link or Change Picture for each image row.');
                    $temp=tempnam(sys_get_temp_dir(),'dot63_picture_');try{file_put_contents($temp,$bytes);$ext=SafeUpload::inspect($temp,basename($asset),'image');$attachments[]=['entity'=>'images','key'=>$target,'field'=>'link','name'=>'image.'.$ext,'mime'=>mime_content_type($temp),'data'=>base64_encode($bytes)];}finally{@unlink($temp);}
                }
            }
            foreach($manifest['pending_assets']??[] as$a){
                $target=$model->mappedKey('variations',$a['key'])??$a['key'];$row=array_column($draft['variations'],null,'key')[$target]??null;
                if(!$row||($row['_deleted']??false))continue;
                $bytes=$z->getFromName($a['part']);if($bytes===false||!hash_equals($a['hash'],hash('sha256',$bytes)))throw new InvalidArgumentException('A pending variation attachment was altered. Upload it in the worksheet instead.');
                $old=$manifest['rows']['variations'][$a['key']]??null;$current=array_column($snap['variations'],null,'key')[$target]??null;
                if($current&&$current[$a['field']]!==($old[$a['field']]??''))throw new InvalidArgumentException('A variation attachment changed after this workbook was downloaded.');
                $temp=tempnam(sys_get_temp_dir(),'dot63_asset_');try{file_put_contents($temp,$bytes);$ext=SafeUpload::inspect($temp,basename($a['part']),$a['field']==='pdf_artwork'?'pdf':'image');$attachments[]=['entity'=>'variations','key'=>$target,'field'=>$a['field'],'name'=>'attachment.'.$ext,'mime'=>mime_content_type($temp),'data'=>base64_encode($bytes)];}finally{@unlink($temp);}
            }
            return ['draft'=>$draft,'issues'=>$issues,'attachments'=>$attachments];
        }finally{$z->close();}
    }
}
