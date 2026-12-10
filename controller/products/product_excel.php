<?php
require_once __DIR__ . '/../security/catalog_access.php';
require_once __DIR__ . '/../../model/product_excel_workbook.php';
Dot63Security::post();
$email=Dot63Security::supplierEmail();
$data=strpos($_SERVER['CONTENT_TYPE']??'','application/json')!==false?json_decode(file_get_contents('php://input'),true):$_POST;
if(!is_array($data))Dot63Security::fail(400,'Invalid or oversized request.');
Dot63Security::csrf($data);
session_write_close();
header('Cache-Control: no-store');
try{
    $pdo=(new Database())->getConnection();$sku=$data['sku']??'';
    if(!is_string($sku)||$sku==='')throw new InvalidArgumentException('Select a product first.');
    $pid=CatalogAccess::ownedProductId($pdo,'product',$sku,$email);
    if(!$pid)Dot63Security::fail(403,'You cannot access this product.');
    $model=new ProductExcel($pdo,$pid);$draft=$data['draft']??[];
    if(is_string($draft))$draft=json_decode($draft,true,128,JSON_THROW_ON_ERROR);
    if(!is_array($draft))throw new InvalidArgumentException('Invalid draft.');
    $files=[];
    foreach(($draft['_uploads']??[])as$index=>$target){
        if(!ctype_digit((string)$index)||!is_array($target))throw new InvalidArgumentException('Invalid attachment.');
        [$entity,$key,$field]=[$target['entity']??'',$target['key']??'',$target['field']??''];
        if(!($entity==='images'&&$field==='link'||$entity==='variations'&&in_array($field,['image','pdf_artwork'],true)))throw new InvalidArgumentException('Invalid attachment target.');
        $rows=array_column($draft[$entity]??[],null,'key');
        if(!isset($rows[$key])||($rows[$key]['_deleted']??false)||!isset($_FILES['asset_'.$index]))throw new InvalidArgumentException('An attachment does not belong to an active record.');
        $file=$_FILES['asset_'.$index];SafeUpload::validate($file,$field==='pdf_artwork'?'pdf':'image');$files[$entity][$key][$field]=$file;
    }
    switch($data['action']??''){
        case 'load':$result=['success'=>true,'snapshot'=>$model->snapshot()];break;
        case 'validate':$result=['success'=>true]+$model->validate($draft,null,$files);break;
        case 'save':
            $result=$model->save($draft,$files);
            if(!$result['success'])http_response_code(422);
            if(!empty($result['notice'])){
                try{
                    require_once __DIR__.'/../emails/send_emails.php';$notice=array_merge($result['notice'],ProductStatus::describe($result['notice']));
                    $sender=new EmailsSender();$sender->setRecipientEmail('admin@promoflow.net');$sender->setRecipientName('PromoFlow Admin');$sender->setProductName($notice['name']);$sender->setProductSku($notice['SKU']);$sender->setSupplierName($notice['supplier_name']);$sender->setSupplierEmail($notice['supplier_email']);$sender->setProductStatusChange($notice['status_label'],$notice['pending_status_label']);
                    if(!$sender->sendEmailProductApprovalNotice())throw new RuntimeException('Notification unavailable.');
                }catch(Throwable $ex){error_log('Product Excel approval notification: '.$ex->getMessage());$result['message']='Changes and approval request saved. The notification email could not be sent.';}
            }
            unset($result['notice']);break;
        case 'export':
            $path=ProductExcelWorkbook::export($model,$draft,$files);
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');header('Content-Disposition: attachment; filename="Product-Excel.xlsx"');header('Content-Length: '.filesize($path));readfile($path);unlink($path);exit;
        case 'import':
            $file=$_FILES['workbook']??null;
            if(!$file||($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_uploaded_file($file['tmp_name'])||strtolower(pathinfo($file['name'],PATHINFO_EXTENSION))!=='xlsx')throw new InvalidArgumentException('Upload a valid .xlsx workbook within the server upload limit (maximum 32 MB).');
            $result=['success'=>true]+ProductExcelWorkbook::import($model,$file['tmp_name']);$result['snapshot']=$model->snapshot();break;
        default:throw new InvalidArgumentException('Unsupported worksheet action.');
    }
    header('Content-Type: application/json; charset=utf-8');echo json_encode($result,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
}catch(Throwable $e){
    if($e instanceof PDOException){error_log('Product Excel: '.$e->getMessage());Dot63Security::fail(503,'The product worksheet is unavailable. Check that the Product Excel installation has been run.');}
    Dot63Security::fail($e->getCode()===409?409:422,$e->getMessage());
}
