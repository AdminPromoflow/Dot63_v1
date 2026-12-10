<?php
require_once __DIR__ . '/supplier_sheet.php';

/** Restricted .xlsx interchange: values, protected identities and validation lists; no formulas/macros. */
final class SupplierWorkbook
{
    private const NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const MAX_BYTES = 8388608;
    private static function xml(string $s): string { return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
    private static function col(int $n): string { $s=''; do { $s=chr(65+$n%26).$s; $n=intdiv($n,26)-1; } while ($n>=0); return $s; }
    private static function cell(string $ref, string $value, int $style = 0): string
    {
        return '<c r="'.$ref.'" s="'.$style.'" t="inlineStr"><is><t xml:space="preserve">'.self::xml($value).'</t></is></c>';
    }
    public static function export(SupplierSheet $sheet, array $draft): string
    {
        $snap=$sheet->snapshot(); $base=array_column($snap['rows'],null,'key'); $rows=$draft['rows'] ?? $snap['rows'];
        if (!is_array($rows) || count($rows)>SupplierSheet::MAX_ROWS) throw new InvalidArgumentException('Too many rows.');
        $fields=$sheet->fields(); $keys=array_keys($fields); $count=count($keys); $token=bin2hex(random_bytes(24));
        $manifest=['version'=>2,'mode'=>$snap['mode'],'kind'=>$snap['kind'],'fields'=>$fields,'rows'=>[],'types'=>[],'parents'=>[]];
        foreach ($snap['types'] as $t) $manifest['types'][(string)$t['type_id']]=$t['type_name'].' ['.$t['type_id'].']';
        foreach ($rows as $r) if (empty($r['_deleted']) && isset($r['key'])) $manifest['parents'][$r['key']]=($r['name'] ?? '').' ['.$r['key'].']';
        $data='<row r="1">'; foreach (array_values($fields) as $i=>$label) $data.=self::cell(self::col($i).'1',$label,1);
        $data.=self::cell(self::col($count).'1','_row_key',1).self::cell(self::col($count+1).'1','_workbook',1).'</row>';
        $outRows=[]; foreach ($rows as $r) if (empty($r['_deleted'])) $outRows[]=$r;
        // Prepared blank rows keep identities locked while allowing new records in Excel.
        for ($i=0;$i<min(200,SupplierSheet::MAX_ROWS-count($outRows));$i++) $outRows[]=['key'=>'n:'.bin2hex(random_bytes(16))];
        foreach ($outRows as $i=>$r) {
            $key=$r['key'] ?? ''; if (!is_string($key) || !preg_match('/^(?:r:[1-9]\d*|n:[a-zA-Z0-9_-]{16,72})$/D',$key)) throw new InvalidArgumentException('Invalid row.');
            if (isset($manifest['rows'][$key])) throw new InvalidArgumentException('Duplicate row.');
            $old=$base[$key] ?? null;
            if (strpos($key,'r:')===0 && !$old) throw new InvalidArgumentException('A record no longer exists.');
            $manifest['rows'][$key]=$old;
            $number=$i+2; $data.='<row r="'.$number.'">';
            foreach ($keys as $c=>$field) {
                $locked=in_array($field,['id','sku','image','pdf_artwork'],true) || (($old['is_default'] ?? false) && in_array($field,['name','type_id','parent_key'],true));
                $value=(string)($locked ? ($old[$field] ?? '') : ($r[$field] ?? ''));
                if ($field==='price_display_mode' && ($value !== '' || isset($r['name']))) $value=PriceType::LABELS[$value ?: 'prices'] ?? $value;
                if ($field==='type_id') $value=$manifest['types'][$value] ?? $value;
                if ($field==='parent_key') $value=$manifest['parents'][$value] ?? $value;
                if ($field==='delivery_price_type') $value=$value==='amount' ? 'Amount (GBP)' : ($value==='percentage' ? 'Percentage (%)' : '');
                $data.=self::cell(self::col($c).$number,$value,$locked ? 2 : 3);
            }
            $data.=self::cell(self::col($count).$number,$key,2).self::cell(self::col($count+1).$number,$token,2).'</row>';
        }
        $end=count($outRows)+1; $lists=['Types'=>array_values($manifest['types']),'Parents'=>array_values($manifest['parents']),'Surcharges'=>['Percentage (%)','Amount (GBP)'],'PriceTypes'=>array_values(PriceType::LABELS)];
        $listRows=''; $named=''; $lc=0;
        foreach ($lists as $name=>$values) { $column=self::col($lc++); $named.='<definedName name="'.$name.'">\'Options\'!$'.$column.'$1:$'.$column.'$'.max(1,count($values)).'</definedName>'; }
        for ($i=0;$i<max(1,count($lists['Types']),count($lists['Parents']),3);$i++) { $listRows.='<row r="'.($i+1).'">'; $c=0; foreach ($lists as $values) $listRows.=self::cell(self::col($c++).($i+1),(string)($values[$i] ?? '')); $listRows.='</row>'; }
        $validations='';
        foreach (['type_id'=>'Types','parent_key'=>'Parents','delivery_price_type'=>'Surcharges','price_display_mode'=>'PriceTypes'] as $field=>$list) {
            $c=array_search($field,$keys,true); if ($c===false || !$lists[$list]) continue;
            $validations.='<dataValidation type="list" allowBlank="1" showErrorMessage="1" errorTitle="Invalid option" error="Select an option from the list." sqref="'.self::col($c).'2:'.self::col($c).$end.'"><formula1>'.$list.'</formula1></dataValidation>';
        }
        $cols=''; foreach ($keys as $i=>$f) $cols.='<col min="'.($i+1).'" max="'.($i+1).'" width="'.(in_array($f,['parent_key','name','image','pdf_artwork'],true)?32:22).'" customWidth="1"/>';
        $cols.='<col min="'.($count+1).'" max="'.($count+2).'" hidden="1" width="0"/>';
        $sheetXml='<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="'.self::NS.'"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><cols>'.$cols.'</cols><sheetData>'.$data.'</sheetData><sheetProtection password="DAA7" sheet="1" objects="1" scenarios="1" selectLockedCells="0" selectUnlockedCells="0"/><autoFilter ref="A1:'.self::col($count-1).$end.'"/>'.($validations ? '<dataValidations count="'.substr_count($validations,'<dataValidation ').'">'.$validations.'</dataValidations>' : '').'</worksheet>';
        $styles='<?xml version="1.0"?><styleSheet xmlns="'.self::NS.'"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="4"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FFF0F2F3"/><bgColor indexed="64"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FFFFF5E8"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="4"><xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="49" fontId="1" fillId="3" borderId="0" xfId="0"/><xf numFmtId="49" fontId="0" fillId="2" borderId="0" xfId="0" applyProtection="1"><protection locked="1"/></xf><xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" applyProtection="1"><protection locked="0"/></xf></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
        $settings = $snap['kind'] === 'prices';
        $settingsXml = '<?xml version="1.0"?><worksheet xmlns="'.self::NS.'"><cols><col min="1" max="1" width="24" customWidth="1"/><col min="2" max="2" width="105" customWidth="1"/></cols><sheetData>'
            .'<row r="1">'.self::cell('A1','Variation',1).self::cell('B1',$snap['selected']['name'],2).'</row>'
            .'<row r="2">'.self::cell('A2','Price type',1).self::cell('B2',PriceType::LABELS[$draft['mode'] ?? $snap['mode']] ?? '',3).'</row>'
            .'<row r="3">'.self::cell('A3','How it is charged',1).self::cell('B3','Base price and Extra per unit multiply by quantity. Extra per design applies once per order line.',2).'</row>'
            .'<row r="4">'.self::cell('A4','Option prices',1).self::cell('B4','Extras accept negative values, for example -0.04. Use 20 with Extra per design for Pantone.',2).'</row>'
            .'</sheetData><sheetProtection password="DAA7" sheet="1" objects="1" scenarios="1"/><dataValidations count="1"><dataValidation type="list" allowBlank="0" showErrorMessage="1" sqref="B2"><formula1>PriceTypes</formula1></dataValidation></dataValidations></worksheet>';
        $path=tempnam(sys_get_temp_dir(),'dot63_xlsx_'); $zip=new ZipArchive();
        try {
            if ($zip->open($path,ZipArchive::OVERWRITE)!==true) throw new RuntimeException('The Excel file could not be created.');
            $zip->addFromString('[Content_Types].xml','<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'.($settings ? '<Override PartName="/xl/worksheets/sheet3.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>' : '').'</Types>');
            $zip->addFromString('_rels/.rels','<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
            $zip->addFromString('xl/workbook.xml','<?xml version="1.0"?><workbook xmlns="'.self::NS.'" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><workbookProtection lockStructure="1" workbookPassword="DAA7"/><sheets><sheet name="'.($snap['kind']==='variations'?'Variations':'Prices').'" sheetId="1" r:id="rId1"/><sheet name="Options" sheetId="2" state="veryHidden" r:id="rId2"/>'.($settings ? '<sheet name="Settings" sheetId="3" r:id="rId4"/>' : '').'</sheets><definedNames>'.$named.'</definedNames></workbook>');
            $zip->addFromString('xl/_rels/workbook.xml.rels','<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/><Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'.($settings ? '<Relationship Id="rId4" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet3.xml"/>' : '').'</Relationships>');
            $zip->addFromString('xl/styles.xml',$styles); $zip->addFromString('xl/worksheets/sheet1.xml',$sheetXml);
            $zip->addFromString('xl/worksheets/sheet2.xml','<?xml version="1.0"?><worksheet xmlns="'.self::NS.'"><sheetData>'.$listRows.'</sheetData><sheetProtection sheet="1"/></worksheet>');
            if ($settings) $zip->addFromString('xl/worksheets/sheet3.xml',$settingsXml);
            $zip->close(); $sheet->rememberWorkbook($token,$manifest); return $path;
        } catch (Throwable $e) { @unlink($path); throw $e; }
    }
    private static function document(string $xml): DOMDocument
    {
        if (stripos($xml,'<!DOCTYPE')!==false || stripos($xml,'<!ENTITY')!==false) throw new InvalidArgumentException('The Excel file contains unsupported XML.');
        $dom=new DOMDocument(); $prior=libxml_use_internal_errors(true);
        try { if (!$dom->loadXML($xml,LIBXML_NONET|LIBXML_COMPACT)) throw new InvalidArgumentException('The Excel file contains invalid XML.'); }
        finally { libxml_clear_errors(); libxml_use_internal_errors($prior); }
        return $dom;
    }
    public static function readCells(string $path, string $part = 'xl/worksheets/sheet1.xml'): array
    {
        if (!is_file($path) || filesize($path)>self::MAX_BYTES) throw new InvalidArgumentException('Upload an Excel .xlsx file of up to 8 MB.');
        $zip=new ZipArchive(); if ($zip->open($path)!==true) throw new InvalidArgumentException('The file is not a valid Excel .xlsx workbook.');
        try {
            $total=0; if ($zip->numFiles>200) throw new InvalidArgumentException('The file contains too many parts.');
            for ($i=0;$i<$zip->numFiles;$i++) { $entry=$zip->statIndex($i); $total+=$entry['size']; if ($total>32*1024*1024 || $entry['size']>20*1024*1024 || stripos($entry['name'],'vbaProject')!==false) throw new InvalidArgumentException('The Excel file is too large or contains macros.'); }
            $shared=[]; $strings=$zip->getFromName('xl/sharedStrings.xml');
            if ($strings!==false) { $doc=self::document($strings); foreach ($doc->getElementsByTagNameNS(self::NS,'si') as $si) $shared[]=$si->textContent; }
            $xml=$zip->getFromName($part); if ($xml===false) throw new InvalidArgumentException('The data worksheet could not be found.');
            $doc=self::document($xml); $out=[];
            foreach ($doc->getElementsByTagNameNS(self::NS,'row') as $row) {
                $number=(int)$row->getAttribute('r'); if ($number<1 || $number>SupplierSheet::MAX_ROWS+1) throw new InvalidArgumentException('The worksheet supports up to 5,000 rows.');
                foreach ($row->getElementsByTagNameNS(self::NS,'c') as $cell) {
                    if (!preg_match('/^([A-Z]{1,2})\d+$/D',$cell->getAttribute('r'),$m)) throw new InvalidArgumentException('Invalid cell reference.');
                    $col=0; foreach (str_split($m[1]) as $ch) $col=$col*26+ord($ch)-64; $col--;
                    if ($col>30) throw new InvalidArgumentException('The template contains unsupported columns.');
                    $type=$cell->getAttribute('t'); $v=$cell->getElementsByTagNameNS(self::NS,'v')->item(0);
                    $text=$type==='inlineStr' ? ($cell->getElementsByTagNameNS(self::NS,'is')->item(0)->textContent ?? '') : ($v->textContent ?? '');
                    if ($type==='s') $text=$shared[(int)$text] ?? '';
                    if ($cell->getElementsByTagNameNS(self::NS,'f')->length) $text='='.($cell->getElementsByTagNameNS(self::NS,'f')->item(0)->textContent ?? '');
                    $out[$number][$col]=(string)$text;
                }
            }
            ksort($out); return $out;
        } finally { $zip->close(); }
    }
    public static function import(SupplierSheet $sheet, string $path): array
    {
        $cells=self::readCells($path); $token='';
        $tokenColumn=array_search('_workbook',$cells[1] ?? [],true);
        if ($tokenColumn === false) throw new InvalidArgumentException('The protected template columns are missing.');
        foreach ($cells as $n=>$r) if ($n>1 && !empty($r[$tokenColumn])) { $token=$r[$tokenColumn]; break; }
        if (!preg_match('/^[a-f0-9]{48}$/D',$token)) throw new InvalidArgumentException('Use an Excel file downloaded from this screen.');
        $manifest=$sheet->workbook($token);
        // Read the original schema so previously downloaded templates remain importable.
        $fields=$manifest['fields']; $keys=array_keys($fields); $count=count($keys);
        foreach (array_values($fields) as $i=>$label) if (($cells[1][$i] ?? '')!==$label) throw new InvalidArgumentException('Do not change the template column headings.');
        if (($cells[1][$count] ?? '')!=='_row_key' || ($cells[1][$count+1] ?? '')!=='_workbook') throw new InvalidArgumentException('The protected template columns are missing.');
        $snap=$sheet->snapshot(); $current=array_column($snap['rows'],null,'key'); $rows=[]; $issues=[]; $seen=[];
        foreach ($cells as $number=>$values) {
            if ($number===1) continue;
            $key=$values[$count] ?? ''; $hasData=false;
            foreach ($keys as $i=>$f) if (trim($values[$i] ?? '')!=='') $hasData=true;
            if (!$hasData) continue;
            if (($values[$count+1] ?? '')!==$token || !array_key_exists($key,$manifest['rows'])) throw new InvalidArgumentException('A protected reference was changed in row '.$number.'. Use the prepared empty rows in the file.');
            if (isset($seen[$key])) throw new InvalidArgumentException('Row '.$number.' repeats a reference. Do not duplicate protected columns.'); $seen[$key]=true;
            $original=$manifest['rows'][$key]; $mapped=$original===null ? $sheet->mappedId($key) : null;
            $target=$mapped!==null ? 'r:'.$mapped : $key; $now=$current[$target] ?? null;
            if (($original!==null || $mapped!==null) && !$now) throw new InvalidArgumentException('Row '.$number.' belongs to a deleted record. It will not be recreated automatically.');
            $r=$now ?? ['key'=>$target,'id'=>'']; $r['key']=$target; $r['_source_row']=$number;
            foreach ($keys as $i=>$field) {
                $value=$values[$i] ?? '';
                if ($field==='price_display_mode') $value=array_search($value,PriceType::LABELS,true) ?: ($value ?: ($now['price_display_mode'] ?? 'prices'));
                if ($field==='type_id') $value=(string)(array_search($value,$manifest['types'],true) !== false ? array_search($value,$manifest['types'],true) : $value);
                if ($field==='parent_key') {
                    $value=(string)(array_search($value,$manifest['parents'],true) !== false ? array_search($value,$manifest['parents'],true) : $value);
                    if (strpos($value,'n:')===0) { $parentId=$sheet->mappedId($value); if ($parentId!==null) $value='r:'.$parentId; }
                }
                if ($field==='delivery_price_type') $value=['Percentage (%)'=>'percentage','Amount (GBP)'=>'amount',''=>'percentage'][$value] ?? $value;
                $protected=in_array($field,['id','sku','image','pdf_artwork'],true) || (($original['is_default'] ?? false) && in_array($field,['name','type_id','parent_key'],true));
                if ($protected && $value!==(string)($original[$field] ?? '')) $issues[]=['key'=>$target,'field'=>$field,'value'=>$value,'proposal'=>(string)($now[$field] ?? ''),'message'=>'A protected value was changed in row '.$number.'. Restore the original.','code'=>'protected'];
                $r[$field]=$protected && $mapped!==null ? (string)($now[$field] ?? '') : $value;
                if (strpos($value,'=')===0) $issues[]=['key'=>$target,'field'=>$field,'value'=>$value,'proposal'=>null,'message'=>'Row '.$number.' contains a formula. Enter its value directly.','code'=>'formula'];
            }
            if ($mapped !== null && $now) {
                foreach ($keys as $f) if (!in_array($f,['id','sku','image','pdf_artwork'],true) && (string)($r[$f] ?? '') !== (string)($now[$f] ?? '')) {
                    $issues[]=['key'=>$target,'field'=>$f,'value'=>$r[$f],'proposal'=>$now[$f] ?? '', 'message'=>'This new row was saved previously and now has a different value. Confirm which value to keep.','code'=>'conflict'];
                }
            }
            if ($original && $now && $original['_revision']!==$now['_revision']) {
                foreach ($keys as $f) {
                    if ((string)($r[$f] ?? '')===(string)($original[$f] ?? '')) $r[$f]=$now[$f] ?? '';
                    elseif ((string)($now[$f] ?? '')!==(string)($original[$f] ?? '') && (string)$r[$f] !== (string)($now[$f] ?? '')) $issues[]=['key'=>$target,'field'=>$f,'value'=>$r[$f],'proposal'=>$now[$f] ?? '', 'message'=>'This value changed in the system after the file was downloaded. Compare it with the proposed current value.','code'=>'conflict'];
                }
            }
            $rows[]=$r;
        }
        // Resolve parents that were new when this workbook was downloaded, but now have stable IDs.
        foreach ($rows as &$r) if (isset($r['parent_key']) && strpos($r['parent_key'],'n:')===0) { $id=$sheet->mappedId($r['parent_key']); if ($id!==null) $r['parent_key']='r:'.$id; } unset($r);
        $result=['rows'=>$rows,'issues'=>$issues];
        if ($snap['kind'] === 'prices' && ($manifest['version'] ?? 1) >= 2) {
            $settings=self::readCells($path,'xl/worksheets/sheet3.xml');
            $value=$settings[2][1] ?? '';
            $mode=array_search($value,PriceType::LABELS,true);
            if ($mode === false) throw new InvalidArgumentException('Select a valid Price type in Settings!B2.');
            $originalMode=$manifest['mode'];
            if ($mode === $originalMode) $mode=$snap['mode'];
            elseif ($snap['mode'] !== $originalMode && $mode !== $snap['mode']) $result['issues'][]=['key'=>'','field'=>'mode','value'=>$mode,'proposal'=>$snap['mode'],'message'=>'The price type changed after this workbook was downloaded. Review the current value.','code'=>'conflict'];
            $result['mode']=$mode;
        }
        return $result;
    }
}
