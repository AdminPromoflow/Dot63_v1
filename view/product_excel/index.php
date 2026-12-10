<?php require_once __DIR__.'/../../controller/security/bootstrap.php'; ?>
<!doctype html>
<html lang="en-GB">
<head>
  <?php require __DIR__.'/../global/security/page_head.php'; ?>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Product Excel</title>
  <link rel="stylesheet" href="../product_details/style.css?v=<?=filemtime(__DIR__.'/../product_details/style.css')?>">
  <link rel="stylesheet" href="product_excel.css?v=<?=filemtime(__DIR__.'/product_excel.css')?>">
</head>
<body class="body_product_details">
<script src="../global/security/security_helper.js"></script>
<?php include __DIR__.'/../global/menu_supplier/menu_general.php'; ?>
<main class="product-excel-page">
  <?php include __DIR__.'/../global/header_add_product/header_add_product.php'; ?>
  <section id="product-excel" aria-label="Product Excel worksheet" aria-busy="true"><p class="px-loading">Loading product worksheet…</p></section>
</main>
<?php include __DIR__.'/../global/supplier_ui/supplier_ui.php'; ?>
<script src="product_excel.js?v=<?=filemtime(__DIR__.'/product_excel.js')?>"></script>
</body>
</html>
