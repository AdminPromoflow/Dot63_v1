<?php
require_once __DIR__ . '/../../controller/security/bootstrap.php';
Dot63Security::startSession();
if (empty($_SESSION['login']) || empty($_SESSION['email'])) {
    header('Location: ../log_inSupplier/index.php'); exit;
}
header('Cache-Control: no-store');
$promotionAdmin = false;
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Promotions | Dot63 Supplier</title>
  <?php require __DIR__ . '/../global/security/page_head.php'; ?>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="./promotions.css?v=<?= filemtime(__DIR__ . '/promotions.css') ?>">
</head>
<body class="body-promotions">
  <?php require __DIR__ . '/../global/menu_supplier/menu_general.php'; ?>
  <main class="promotions-shell">
    <a class="promotion-back" href="../dashboard_supplier/index.php">← Supplier dashboard</a>
    <?php require __DIR__ . '/workspace.php'; ?>
  </main>
  <script src="./promotions.js?v=<?= filemtime(__DIR__ . '/promotions.js') ?>" defer></script>
</body>
</html>
