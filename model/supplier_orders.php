<?php
declare(strict_types=1);

final class SupplierOrders
{
    private const PAGE_SIZE = 10;
    private const STAGES = ['ordered', 'pending_proof', 'in_production', 'shipped', 'delivered'];

    // A cart job is built from variations of one product. Resolve it once per job
    // so options cannot inflate totals or give access to an ambiguous legacy job.
    public const JOB_PRODUCT = "p.product_id = (
            SELECT MIN(v.product_id)
            FROM job_details d LEFT JOIN variations v ON v.variation_id = d.variation_id
            WHERE d.job_id = j.job_id
            HAVING COUNT(DISTINCT v.product_id) = 1 AND COUNT(v.product_id) = COUNT(*)
        )";
    private const SCOPE = "
        JOIN orders o ON o.order_id = j.order_id
        JOIN products p ON p.supplier_id = ? AND " . self::JOB_PRODUCT;

    private PDO $pdo;
    private array $supplier;

    public function __construct(PDO $pdo, string $email)
    {
        $this->pdo = $pdo;
        $query = $pdo->prepare('SELECT supplier_id, company_name, contact_name, email, city, country
            FROM suppliers WHERE LOWER(TRIM(email)) = ? LIMIT 2');
        $query->execute([strtolower(trim($email))]);
        $accounts = $query->fetchAll(PDO::FETCH_ASSOC);
        if (count($accounts) !== 1) {
            throw new RuntimeException('Unable to identify a unique supplier account.', 403);
        }
        $this->supplier = $accounts[0];
    }

    public function supplier(): array
    {
        return $this->supplier;
    }

    public function dashboard(string $search, string $filter, int $page): array
    {
        $filters = [
            'all' => '1', 'open' => 'is_open', 'unpaid' => 'is_unpaid',
            'ordered' => 'is_new', 'pending_proof' => 'needs_proof',
            'in_production' => 'in_production', 'shipped' => 'is_shipped', 'delivered' => 'is_delivered',
            'returns' => 'is_returned',
        ];
        if (!isset($filters[$filter]) || strlen($search) > 400 || $page < 1) {
            throw new InvalidArgumentException('Invalid order filters.', 422);
        }

        // A pasted order reference must not match other job IDs or SKUs.
        $search = trim($search);
        if (preg_match('/^#([0-9]+)$/D', $search, $reference)) {
            $match = 'o.order_id = ?';
            $search = $reference[1];
        } else {
            $match = "LOCATE(?, CONCAT_WS(' ', o.order_id, j.job_id, c.name, p.name, p.SKU)) > 0";
        }
        // Display a matching product without removing other jobs from the subtotal.
        $grouped = "
            SELECT o.order_id, o.created_at, o.currency, o.status AS payment_status,
                c.name AS customer, MIN(IF($match, p.name, NULL)) AS product, COUNT(*) AS job_count,
                SUM(CAST(j.subtotal AS DECIMAL(12,2))) AS subtotal,
                GROUP_CONCAT(DISTINCT j.status ORDER BY j.status) AS stages,
                MAX(o.status = 'paid' AND j.status <> 'delivered') AS is_open,
                MAX(o.status = 'paid' AND j.status = 'ordered') AS is_new,
                MAX(o.status = 'paid' AND j.status IN ('ordered', 'pending_proof')) AS needs_proof,
                MAX(o.status = 'paid' AND j.status = 'in_production') AS in_production,
                MAX(o.status = 'paid' AND j.status = 'shipped') AS is_shipped,
                MIN(CASE WHEN o.status = 'paid' AND j.status = 'delivered' THEN 1 ELSE 0 END) AS is_delivered,
                MAX(o.status = 'paid' AND j.status IN ('returned', 'returns', 'return')) AS is_returned,
                MAX(COALESCE(o.status, '') <> 'paid') AS is_unpaid,
                MAX($match) AS found
            FROM jobs j " . self::SCOPE . "
            LEFT JOIN customers c ON c.customer_id = o.customer_id AND o.status = 'paid'
            GROUP BY o.order_id, o.created_at, o.currency, o.status, c.name";
        $params = [$search, $search, $this->supplier['supplier_id']];
        $matches = 'found AND ' . $filters[$filter];
        $counts = $this->pdo->prepare("SELECT COUNT(*) AS total, SUM(is_open) AS open_count,
                SUM(needs_proof) AS pending_proof, SUM(in_production) AS in_production,
                SUM(is_shipped) AS shipped, SUM(is_delivered) AS delivered, SUM(is_returned) AS returns,
                SUM($matches) AS filtered
            FROM ($grouped) AS summary");
        $counts->execute($params);
        $stats = array_map('intval', $counts->fetch(PDO::FETCH_ASSOC));
        $pages = max(1, (int)ceil($stats['filtered'] / self::PAGE_SIZE));
        $page = min($page, $pages);
        $offset = ($page - 1) * self::PAGE_SIZE;
        $orders = [];
        if ($stats['filtered']) {
            $rows = $this->pdo->prepare("SELECT order_id, created_at, currency, payment_status, customer,
                    product, job_count, subtotal, stages
                FROM ($grouped) AS summary WHERE $matches
                ORDER BY created_at DESC, order_id DESC LIMIT " . self::PAGE_SIZE . " OFFSET $offset");
            $rows->execute($params);
            $orders = $rows->fetchAll(PDO::FETCH_ASSOC);
        }
        return [
            'supplier' => $this->supplier, 'orders' => $orders, 'page' => $page, 'pages' => $pages,
            'total' => $stats['filtered'], 'counts' => [
                'all' => $stats['total'], 'open' => $stats['open_count'],
                'pending_proof' => $stats['pending_proof'], 'in_production' => $stats['in_production'],
                'shipped' => $stats['shipped'], 'delivered' => $stats['delivered'], 'returns' => $stats['returns'],
            ],
        ];
    }

    public function detail(int $orderId): array
    {
        $query = $this->pdo->prepare("
            SELECT o.order_id, o.status AS payment_status, o.created_at, o.currency,
                c.name AS customer, c.email AS customer_email,
                IF(o.status = 'paid', o.shipping_address_json, NULL) AS shipping,
                j.job_id, j.status, j.created_at AS job_created_at, j.quantity, j.price_per_unit, j.subtotal,
                IF(o.status = 'paid', SUBSTRING_INDEX(j.notes, 'Customer session:', 1), NULL) AS job_notes,
                IF(o.status = 'paid', j.pdf_artwork_link, NULL) AS artwork,
                p.product_id, p.name AS product, p.SKU AS sku, v.SKU AS option_sku,
                COALESCE(NULLIF(TRIM(jd.name), ''), v.name) AS option_name,
                jd.variation_id, jd.price AS option_price, jd.quantity AS option_quantity
            FROM jobs j " . self::SCOPE . "
            LEFT JOIN customers c ON c.customer_id = o.customer_id AND o.status = 'paid'
            JOIN job_details jd ON jd.job_id = j.job_id
            JOIN variations v ON v.variation_id = jd.variation_id
            WHERE o.order_id = ? ORDER BY j.job_id, jd.variation_id");
        $query->execute([$this->supplier['supplier_id'], $orderId]);
        $jobs = [];
        $order = null;
        while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
            if ($order === null) {
                $address = json_decode((string)$row['shipping'], true);
                $order = [
                    'order_id' => $orderId, 'created_at' => $row['created_at'],
                    'payment_status' => $row['payment_status'], 'currency' => $row['currency'],
                    'customer' => $row['customer'], 'customer_email' => $row['customer_email'],
                    'shipping' => is_array($address) ? array_intersect_key($address, array_flip([
                        'first_name', 'last_name', 'company_name', 'street_address_1', 'street_address_2',
                        'town_city', 'postcode', 'country', 'phone', 'email',
                    ])) : null,
                ];
            }
            $id = (int)$row['job_id'];
            if (!isset($jobs[$id])) {
                $path = ltrim((string)$row['artwork'], '/');
                $jobs[$id] = [
                    'job_id' => $id, 'product_id' => (int)$row['product_id'], 'product' => $row['product'], 'sku' => $row['sku'],
                    'created_at' => $row['job_created_at'], 'notes' => trim((string)$row['job_notes']),
                    'quantity' => (int)$row['quantity'], 'price_per_unit' => $row['price_per_unit'],
                    'subtotal' => $row['subtotal'], 'status' => $row['status'],
                    'artwork' => preg_match("~^controller/uploads/job-artworks/$id/[a-zA-Z0-9_-]+\\.pdf$~D", $path)
                        ? $path : null,
                    'options' => [],
                ];
            }
            $jobs[$id]['options'][] = [
                'id' => (int)$row['variation_id'],
                'name' => $row['option_name'], 'sku' => $row['option_sku'],
                'price' => $row['option_price'], 'quantity' => $row['option_quantity'],
            ];
        }
        if (!$order) {
            throw new RuntimeException('Order not found.', 404);
        }
        $order['jobs'] = array_values($jobs);
        $order['subtotal'] = round(array_sum(array_column($jobs, 'subtotal')), 2);
        return $order;
    }

    public function update(int $orderId, array $changes): void
    {
        $updates = [];
        foreach ($changes as $change) {
            $id = $change['job_id'] ?? null;
            $from = $change['from'] ?? null;
            $to = $change['status'] ?? null;
            if (!is_int($id) || $id < 1 || isset($updates[$id]) || $from === $to
                || !in_array($from, self::STAGES, true) || !in_array($to, self::STAGES, true)) {
                throw new InvalidArgumentException('Choose a valid job and production status.', 422);
            }
            $updates[$id] = [$from, $to];
        }
        if (!$updates) {
            throw new InvalidArgumentException('No status changes to save.', 422);
        }

        // Check ownership, payment and the previously displayed state in the write
        // itself. A stale job rolls back the other changes in this form.
        ksort($updates);
        $query = $this->pdo->prepare("UPDATE jobs j " . self::SCOPE . "
            SET j.status = ? WHERE j.job_id = ? AND j.order_id = ? AND o.status = 'paid' AND j.status = ?");
        $this->pdo->beginTransaction();
        try {
            foreach ($updates as $id => [$from, $to]) {
                $query->execute([$this->supplier['supplier_id'], $to, $id, $orderId, $from]);
                if ($query->rowCount() !== 1) {
                    throw new RuntimeException('Order changed or unavailable. Reopen it to review the latest details.', 409);
                }
            }
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }
}
