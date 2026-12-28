<?php
require_once __DIR__ . '/../../controller/security/bootstrap.php';
Dot63Security::startSession();
if (empty($_SESSION['login']) || empty($_SESSION['email'])) {
    header('Location: ../log_inSupplier/index.php');
    exit;
}
header('Cache-Control: no-store');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <?php require __DIR__ . '/../global/security/page_head.php'; ?>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <meta http-equiv="X-UA-Compatible" content="IE=edge"/>
  <meta name="description" content="" />
  <meta name="author" content="Promoflow" />
  <meta name="keywords" content="" />
  <title>Supplier Dashboard | Dot63</title>

  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;600&display=swap" rel="stylesheet" />

  <link rel="icon" type="image/png" href="/assets/img/favicon.png" />

  <link rel="stylesheet" href="../../view/dashboard_supplier/style.css?v=<?php echo filemtime("../../view/dashboard_supplier/style.css"); ?>">
</head>

<body class="body_dashboard_supplier">
  <?php include "../../view/global/menu_supplier/menu_general.php"; ?>
  <?php include "../../view/dashboard_supplier/navigation/navigation.php" ?>
  <?php include "../../view/dashboard_supplier/dashboard_supplier/dashboard_supplier.php";?>
  <?php include "../../view/global/supplier_ui/supplier_ui.php"; ?>
</body>
</html>
