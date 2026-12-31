<?php
declare(strict_types=1);

function manufacturerPromoflowRoot(): string
{
    $base = dirname(__DIR__,3);
    $root = getenv('PROMOFLOW_APP_ROOT') ?: (is_file($base.'/controller/promoflow/admin_access.php') ? $base : $base.'/Promoflow_v1');
    if (!is_file($root.'/controller/promoflow/admin_access.php')) {
        throw new RuntimeException('PromoFlow administration is unavailable.',503);
    }
    return $root;
}

// The two apps share the PHP session on the same host. Verify the live PromoFlow
// role, never a role or supplier identity provided by the browser.
function manufacturerAdmin(): array
{
    $root = manufacturerPromoflowRoot();
    require_once $root.'/controller/promoflow/admin_access.php';
    require_once $root.'/controller/dot63/promotion_database.php';
    $admin = PromoflowAdminAccess::current();
    if (!$admin) throw new RuntimeException('Please sign in as a PromoFlow administrator.',403);
    return $admin;
}
