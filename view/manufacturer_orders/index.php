<?php
declare(strict_types=1);
require_once __DIR__.'/../../controller/security/bootstrap.php';
require_once __DIR__.'/../../controller/order/manufacturer_admin.php';
header('Cache-Control: no-store');
try {
    manufacturerAdmin();
} catch (Throwable $e) {
    http_response_code($e->getCode()===403 ? 403 : 503);
    exit('Sign in to PromoFlow as an administrator to view all orders.');
}
$back = rtrim(getenv('PROMOFLOW_BASE_URL') ?: (strpos(__DIR__,'/Applications/XAMPP/')===0 ? '/Promoflow_v1' : ''),'/');
?>
<!doctype html>
<html lang="en">
<head>
    <?php require __DIR__.'/../global/security/page_head.php'; ?>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Production orders | Dot63</title>
</head>
<body class="production-orders">
<main id="production">
    <a class="back" href="<?= htmlspecialchars($back,ENT_QUOTES) ?>/view/manufacturers/index.php">← PromoFlow · Manufacturers</a>
    <header><div><small>DOT63 / PRODUCTION</small><h1>Orders</h1></div><button id="refresh-production">Refresh</button></header>
    <p>Choose the supplier for an order, then select jobs and an authorized manufacturer.</p>
    <section class="order-list">
        <div class="filters">
            <input type="search" inputmode="numeric" id="production-search" placeholder="Order number" aria-label="Order number" maxlength="12">
            <select id="production-filter" aria-label="Filter by supplier"><option value="0">All suppliers</option></select>
            <span id="production-count" role="status"></span>
        </div>
        <div id="production-rows"></div>
        <footer><button id="production-prev">Previous</button><span id="production-page"></span><button id="production-next">Next</button></footer>
    </section>
</main>
<?php require __DIR__.'/dialog.php'; ?>
</body></html>
