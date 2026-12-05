<?php
require_once __DIR__ . '/../security/catalog_access.php';
require_once __DIR__ . '/../security/uploads.php';
require_once __DIR__ . '/../../model/supplier_workbook.php';

Dot63Security::post();
$email=Dot63Security::supplierEmail();
$data=strpos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')!==false ? json_decode(file_get_contents('php://input'),true) : $_POST;
if (!is_array($data)) Dot63Security::fail(400,'Invalid request.');
Dot63Security::csrf($data);
header('Cache-Control: no-store');
try {
    $pdo=(new Database())->getConnection();
    $sku=$data['sku'] ?? ''; $vsku=$data['sku_variation'] ?? '';
    if (!is_string($sku) || !is_string($vsku)) Dot63Security::fail(422,'Invalid reference.');
    $pid=CatalogAccess::ownedProductId($pdo,'product',$sku,$email);
    $vpid=CatalogAccess::ownedProductId($pdo,'variation',$vsku,$email);
    if (!$pid || $pid!==$vpid) Dot63Security::fail(403,'You cannot access this product or variation.');
    $s=$pdo->prepare('SELECT variation_id FROM variations WHERE product_id=? AND SKU=? LIMIT 1'); $s->execute([$pid,$vsku]); $vid=(int)$s->fetchColumn();
    $sheet=new SupplierSheet($pdo,$pid,$vid,(string)($data['kind'] ?? ''));
    $draft=$data['draft'] ?? []; if (is_string($draft)) $draft=json_decode($draft,true,512,JSON_THROW_ON_ERROR);
    if (!is_array($draft)) throw new InvalidArgumentException('Invalid draft.');
    switch ($data['action'] ?? '') {
        case 'load': $result=['success'=>true,'snapshot'=>$sheet->snapshot()]; break;
        case 'validate': $result=['success'=>true]+$sheet->validate($draft); break;
        case 'delete_preview': $result=['success'=>true,'impact'=>$sheet->deletionImpact($data['keys'] ?? [])]; break;
        case 'export':
            $path=SupplierWorkbook::export($sheet,$draft);
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="Dot63-'.($data['kind']==='variations'?'Variations':'Prices').'.xlsx"');
            header('Content-Length: '.filesize($path)); readfile($path); unlink($path); exit;
        case 'import':
            $file=$_FILES['workbook'] ?? null;
            if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name']) || strtolower(pathinfo($file['name'],PATHINFO_EXTENSION))!=='xlsx') throw new InvalidArgumentException('Upload a valid .xlsx file of up to 8 MB.');
            $result=['success'=>true]+SupplierWorkbook::import($sheet,$file['tmp_name']); break;
        case 'save':
            $uploads=[];
            foreach ($_FILES as $field=>$file) {
                if (!preg_match('/^(image|pdf)_(\d+)$/D',$field,$m)) continue;
                $row=$draft['rows'][(int)$m[2]] ?? null; if (!$row || !empty($row['_deleted'])) throw new InvalidArgumentException('The attachment does not belong to an active row.');
                SafeUpload::validate($file,$m[1]); $uploads[$row['key']][$m[1]]=$file;
            }
            $result=$sheet->save($draft,$uploads); if (!$result['success']) http_response_code(422); break;
        default: throw new InvalidArgumentException('Invalid action.');
    }
    header('Content-Type: application/json; charset=utf-8'); echo json_encode($result,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $e) {
    if ($e instanceof PDOException) { error_log('Supplier sheet: '.$e->getMessage()); Dot63Security::fail(503,'The worksheet is unavailable. Please contact support.'); }
    Dot63Security::fail($e->getCode()===409 ? 409 : 422,$e->getMessage());
}
