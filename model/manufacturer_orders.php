<?php
declare(strict_types=1);

require_once __DIR__ . '/supplier_orders.php';

final class ManufacturerOrders
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public static function id($id): int
    {
        if (!is_int($id) || $id < 1) {
            throw new InvalidArgumentException('Select a valid record.', 422);
        }
        return $id;
    }

    private function query(string $sql, array $params = []): PDOStatement
    {
        $q = $this->db->prepare($sql);
        $q->execute($params);
        return $q;
    }

    // Only the PromoFlow administrator can call this listing. A mixed order appears
    // once, with a separate supplier choice for each unambiguous group of jobs.
    public function allOrders(int $page, int $supplierId, string $search): array
    {
        $suppliers = $this->query("SELECT supplier_id, COALESCE(NULLIF(TRIM(company_name),''),contact_name,email) AS name
            FROM suppliers ORDER BY name, supplier_id")->fetchAll(PDO::FETCH_ASSOC);
        $match = trim(ltrim(trim($search),'#'));
        if ($page < 1 || $supplierId < 0 || ($match !== '' && !ctype_digit($match))) {
            throw new InvalidArgumentException('Use a numeric order reference.', 422);
        }
        $where = " WHERE (?='' OR o.order_id=?)";
        $params = [$match,$match];
        $join = ' FROM jobs j JOIN products p ON ' . SupplierOrders::JOB_PRODUCT;
        if ($supplierId) {
            $where .= " AND EXISTS (SELECT 1 $join WHERE j.order_id=o.order_id AND p.supplier_id=?)";
            $params[] = $supplierId;
        }
        $count = (int)$this->query("SELECT COUNT(*) FROM orders o $where", $params)->fetchColumn();
        $pages = max(1,(int)ceil($count/15));
        $page = min($page,$pages);
        $rows = $this->query("SELECT o.order_id,o.created_at,o.status FROM orders o $where
            ORDER BY o.created_at DESC,o.order_id DESC LIMIT 15 OFFSET " . (($page-1)*15),$params)->fetchAll(PDO::FETCH_ASSOC);
        $group = [];
        if ($rows) {
            $ids = array_map('intval',array_column($rows,'order_id'));
            foreach ($this->query("SELECT j.order_id,p.supplier_id,COUNT(*) AS jobs $join
                WHERE j.order_id IN (" . implode(',', $ids) . ") AND p.supplier_id IS NOT NULL
                GROUP BY j.order_id,p.supplier_id ORDER BY p.supplier_id") as $row) {
                if (!$supplierId || $supplierId === (int)$row['supplier_id']) {
                    $group[$row['order_id']][] = ['id'=>(int)$row['supplier_id'],'jobs'=>(int)$row['jobs']];
                }
            }
        }
        foreach ($rows as &$order) $order['suppliers'] = $group[$order['order_id']] ?? [];
        return compact('suppliers','rows','count','page','pages');
    }

    public function forSupplier(int $id): SupplierOrders
    {
        $email = $this->query('SELECT email FROM suppliers WHERE supplier_id=?', [$id])->fetchColumn();
        if (!$email) throw new RuntimeException('Supplier unavailable.', 404);
        $scope = new SupplierOrders($this->db,$email);
        if ((int)$scope->supplier()['supplier_id'] !== $id) throw new RuntimeException('Supplier unavailable.', 403);
        return $scope;
    }

    private function permissions(int $supplierId): array
    {
        $rows = $this->query('SELECT m.manufacturer_id,m.name,m.email,m.revision,sm.all_products,sm.allow_delivery,pm.product_id
            FROM supplier_manufacturers sm JOIN manufacturers m ON m.manufacturer_id=sm.manufacturer_id AND m.active=1
            LEFT JOIN product_manufacturers pm ON pm.supplier_id=sm.supplier_id AND pm.manufacturer_id=sm.manufacturer_id
            WHERE sm.supplier_id=? ORDER BY m.name,m.manufacturer_id', [$supplierId]);
        $grants = [];
        foreach ($rows as $r) {
            $id = (int)$r['manufacturer_id'];
            $grants[$id] ??= ['id'=>$id,'name'=>$r['name'],'email'=>$r['email'],'revision'=>(int)$r['revision'],
                'delivery'=>(bool)$r['allow_delivery'],'all'=>(bool)$r['all_products'],'products'=>[]];
            if ($r['product_id']) $grants[$id]['products'][] = (int)$r['product_id'];
        }
        return $grants;
    }

    private function paid(SupplierOrders $scope,int $id): array
    {
        $order = $scope->detail($id);
        if ($order['payment_status'] !== 'paid') throw new RuntimeException('Payment has not been confirmed.',409);
        return $order;
    }

    public function workspace(SupplierOrders $scope,int $id): array
    {
        $order = $this->paid($scope,$id);
        $supplier = $scope->supplier();
        $sid = (int)$supplier['supplier_id'];
        $grants = $this->permissions($sid);
        $jobs = [];
        foreach ($order['jobs'] as $job) {
            $eligible = [];
            foreach ($grants as $g) {
                if ($g['all'] || in_array($job['product_id'],$g['products'],true)) $eligible[] = $g['id'];
            }
            $jobs[] = ['id'=>$job['job_id'],'name'=>$job['product'],'sku'=>$job['sku'],'quantity'=>$job['quantity'],
                'artwork'=>(bool)$job['artwork'],'eligible'=>$eligible];
        }
        $history = $this->query('SELECT manufacturer_name,job_ids,included_fields,status,created_at FROM manufacturer_dispatches
            WHERE order_id=? AND supplier_id=? ORDER BY dispatch_id DESC LIMIT 50', [$id,$sid])->fetchAll(PDO::FETCH_ASSOC);
        $manufacturers = [];
        foreach ($grants as $g) {
            $manufacturers[] = ['id'=>$g['id'],'name'=>$g['name'],'delivery'=>$g['delivery'] && !empty($order['shipping'])];
        }
        return ['supplier'=>$supplier['company_name'] ?: $supplier['contact_name'] ?: $supplier['email'],
            'jobs'=>$jobs,'manufacturers'=>$manufacturers,'history'=>$history];
    }

    // Build both the preview and the actual message from current, authorized database rows.
    // Never serialize the order, options, or customer record into the email.
    public function compose(SupplierOrders $scope,int $id,array $input): array
    {
        $order = $this->paid($scope,$id);
        $supplier = $scope->supplier();
        $sid = (int)$supplier['supplier_id'];
        $mid = self::id($input['manufacturer_id'] ?? null);
        $grant = $this->permissions($sid)[$mid] ?? null;
        if (!$grant) throw new RuntimeException('Manufacturer is no longer available for this supplier.',403);
        $ids = $input['jobs'] ?? null;
        $fields = $input['fields'] ?? null;
        if (!is_array($ids) || !$ids || count($ids)>count($order['jobs']) || !is_array($fields)) {
            throw new InvalidArgumentException('Choose jobs and information to include.',422);
        }
        $ids = array_values(array_map([self::class,'id'],$ids));
        $allowed = ['date','sku','specifications','artwork'];
        if ($grant['delivery'] && $order['shipping']) $allowed[] = 'delivery';
        foreach ($fields as $field) {
            if (!in_array($field,$allowed,true)) throw new RuntimeException('This information cannot be shared.',403);
        }
        $fields = array_values(array_intersect($allowed,$fields));
        $subject = 'Production order #'.$id;
        $lines = [$subject, 'Supplier: '.($supplier['company_name'] ?: 'Supplier #'.$sid)];
        if (in_array('date',$fields,true)) $lines[] = 'Order date: '.substr((string)$order['created_at'],0,10);
        $included = $attachments = [];
        foreach ($order['jobs'] as $job) {
            $jid = $job['job_id'];
            if (!in_array($jid,$ids,true)) continue;
            if (!$grant['all'] && !in_array($job['product_id'],$grant['products'],true)) {
                throw new RuntimeException('The manufacturer is not authorized for every selected product.',403);
            }
            $included[] = $jid;
            $lines[] = '';
            $lines[] = "Job #$jid — ".$job['product'];
            $lines[] = 'Quantity: '.$job['quantity'];
            if (in_array('sku',$fields,true) && $job['sku']) $lines[] = 'SKU: '.$job['sku'];
            if (in_array('specifications',$fields,true)) {
                foreach ($job['options'] as $opt) {
                    $sku = in_array('sku',$fields,true) && $opt['sku'] ? ' · '.$opt['sku'] : '';
                    $lines[] = '• '.$opt['name'].$sku.($opt['quantity'] ? ' × '.$opt['quantity'] : '');
                }
            }
            if (in_array('artwork',$fields,true) && $job['artwork']) {
                $lines[] = "Attachment: order-$id-job-$jid-artwork.pdf";
                $attachments[] = ['job_id'=>$jid,'pdf_artwork_link'=>$job['artwork']];
            }
        }
        if (count($included)!==count($ids)) throw new RuntimeException('Check the jobs for this supplier and order.',403);
        if (in_array('delivery',$fields,true)) {
            $lines[] = '';
            $lines[] = 'Delivery address';
            foreach (['company_name','street_address_1','street_address_2','town_city','postcode','country'] as $key) {
                $value = $order['shipping'][$key] ?? '';
                if (is_string($value) && trim($value)!=='') $lines[] = trim($value);
            }
        }
        return ['subject'=>$subject,'body'=>implode("\n",$lines),'attachments'=>$attachments,'order_id'=>$id,'supplier_id'=>$sid,
            'manufacturer_id'=>$mid,'name'=>$grant['name'],'email'=>$grant['email'],'revision'=>$grant['revision'],
            'jobs'=>$included,'fields'=>$fields];
    }

    public function dispatch(array $message, string $requestId, string $actor, callable $deliver): void
    {
        // Reserve the preview once before SMTP. A client retry must not send it twice.
        try {
            $this->query('INSERT INTO manufacturer_dispatches
                (request_id,order_id,supplier_id,manufacturer_id,manufacturer_name,job_ids,included_fields,sent_by)
                VALUES (?,?,?,?,?,?,?,?)', [$requestId,$message['order_id'],$message['supplier_id'],$message['manufacturer_id'],
                    $message['name'],implode(', ',$message['jobs']),implode(', ',$message['fields']),$actor]);
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? 0)===1062) throw new RuntimeException('This preview has already been used.',409);
            throw $e;
        }
        $sent = false;
        try {
            $sent = (bool)$deliver($message);
        } finally {
            $this->query('UPDATE manufacturer_dispatches SET status=? WHERE request_id=?', [$sent?'sent':'failed',$requestId]);
        }
        if (!$sent) throw new RuntimeException('SMTP did not accept the email. Review the configuration before retrying.',503);
    }
}
