<?php
declare(strict_types=1);

final class SupplierPromotions
{
    private PDO $pdo;
    public function __construct(PDO $pdo) { $this->pdo = $pdo; }

    public static function id($value): int
    {
        if (!is_int($value) && !is_string($value)) throw new InvalidArgumentException('Choose a valid supplier or customer.', 422);
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) throw new InvalidArgumentException('Choose a valid supplier or customer.', 422);
        return $id;
    }

    public function supplierForEmail(string $email): array
    {
        $q = $this->pdo->prepare('SELECT supplier_id, company_name, contact_name FROM suppliers WHERE LOWER(TRIM(email)) = ? LIMIT 1');
        $q->execute([strtolower(trim($email))]);
        $supplier = $q->fetch(PDO::FETCH_ASSOC);
        if (!$supplier) throw new RuntimeException('Supplier account not found.', 403);
        return $supplier;
    }

    public function dashboard(int $supplierId): array
    {
        $q = $this->pdo->prepare('SELECT c.customer_id, c.name, c.email, p.code, p.discount_percentage,
            p.discount_type, COALESCE(p.discount_value, p.discount_percentage) AS discount_value, p.is_active
            FROM supplier_customer_access a JOIN customers c ON c.customer_id = a.customer_id
            LEFT JOIN supplier_promotions p ON p.supplier_id = a.supplier_id AND p.customer_id = c.customer_id
            WHERE a.supplier_id = ? ORDER BY c.name, c.customer_id');
        $q->execute([$supplierId]);
        $customers = $q->fetchAll(PDO::FETCH_ASSOC);
        $q = $this->pdo->prepare('SELECT code, discount_percentage, discount_type,
            COALESCE(discount_value, discount_percentage) AS discount_value, is_active
            FROM supplier_promotions WHERE supplier_id = ? AND customer_id IS NULL');
        $q->execute([$supplierId]);
        return ['customers' => $customers, 'all' => $q->fetch(PDO::FETCH_ASSOC) ?: null];
    }

    public function accessList(int $supplierId): array
    {
        $this->supplierExists($supplierId);
        $q = $this->pdo->prepare('SELECT c.customer_id, c.name, c.email, (a.customer_id IS NOT NULL) AS approved
            FROM customers c LEFT JOIN supplier_customer_access a ON a.customer_id = c.customer_id AND a.supplier_id = ?
            ORDER BY c.name, c.customer_id');
        $q->execute([$supplierId]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    private function supplierExists(int $supplierId, bool $lock = false): void
    {
        $q = $this->pdo->prepare('SELECT supplier_id FROM suppliers WHERE supplier_id = ?' . ($lock ? ' FOR UPDATE' : ''));
        $q->execute([$supplierId]);
        if (!$q->fetchColumn()) throw new RuntimeException('Supplier not found.', 404);
    }

    public function setAccess(int $supplierId, int $customerId, bool $approved, string $actor): void
    {
        $this->pdo->beginTransaction();
        try {
            // Serialize access changes and promotion writes for this supplier.
            $this->supplierExists($supplierId, true);
            $q = $this->pdo->prepare('SELECT customer_id FROM customers WHERE customer_id = ?');
            $q->execute([$customerId]);
            if (!$q->fetchColumn()) throw new RuntimeException('Customer not found.', 404);
            if ($approved) {
                $q = $this->pdo->prepare('INSERT INTO supplier_customer_access (supplier_id, customer_id, approved_by) VALUES (?, ?, ?)
                    ON DUPLICATE KEY UPDATE approved_by = VALUES(approved_by), approved_at = CURRENT_TIMESTAMP');
                $q->execute([$supplierId, $customerId, $actor]);
            } else {
                $q = $this->pdo->prepare('DELETE FROM supplier_promotions WHERE supplier_id = ? AND customer_id = ?');
                $q->execute([$supplierId, $customerId]);
                $q = $this->pdo->prepare('DELETE FROM supplier_customer_access WHERE supplier_id = ? AND customer_id = ?');
                $q->execute([$supplierId, $customerId]);
            }
            $this->pdo->commit();
        } catch (Throwable $e) { $this->pdo->rollBack(); throw $e; }
    }

    public function save(int $supplierId, array $input): void
    {
        if (!in_array($input['scope'] ?? '', ['customer', 'all'], true)) throw new InvalidArgumentException('Choose a promotion tab.', 422);
        $customerId = $input['scope'] === 'all' ? null : self::id($input['customer_id'] ?? null);
        $code = is_string($input['code'] ?? null) ? strtoupper(trim($input['code'])) : '';
        if (!preg_match('/^[A-Z0-9][A-Z0-9_-]{2,49}$/D', $code)) throw new InvalidArgumentException('Use 3–50 letters, numbers, hyphens or underscores for the code.', 422);
        $type = $input['discount_type'] ?? 'percentage';
        if (!in_array($type, ['percentage', 'fixed'], true)) throw new InvalidArgumentException('Choose a percentage or fixed amount discount.', 422);
        // Accept older percentage-only clients while the shared assets refresh.
        $discount = $input['discount_value'] ?? ($type === 'percentage' ? ($input['discount_percentage'] ?? null) : null);
        $maximum = $type === 'percentage' ? 100 : 99999999.99;
        if ((!is_string($discount) && !is_int($discount) && !is_float($discount)) || !preg_match('/^\d{1,8}(\.\d{1,2})?$/D', (string)$discount)
            || (float)$discount <= 0 || (float)$discount > $maximum) throw new InvalidArgumentException($type === 'percentage'
                ? 'Enter a discount greater than 0 and up to 100%, with at most two decimal places.'
                : 'Enter a fixed discount from £0.01 to £99,999,999.99, with at most two decimal places.', 422);
        $percentage = $type === 'percentage' ? $discount : 0;
        if (!is_bool($input['is_active'] ?? null)) throw new InvalidArgumentException('Choose an active status.', 422);
        $this->pdo->beginTransaction();
        try {
            $this->supplierExists($supplierId, true);
            $q = $this->pdo->prepare('SELECT customer_id FROM supplier_customer_access WHERE supplier_id = ?' . ($customerId === null ? ' LIMIT 1' : ' AND customer_id = ?'));
            $q->execute($customerId === null ? [$supplierId] : [$supplierId, $customerId]);
            if (!$q->fetchColumn()) throw new RuntimeException('This customer access is no longer approved. Refresh the list.', 403);
            $q = $this->pdo->prepare('SELECT promotion_id FROM promotions WHERE UPPER(TRIM(name)) = ? LIMIT 1');
            $q->execute([$code]);
            if ($q->fetchColumn()) throw new RuntimeException('This promotional code is already in use. Choose another code.', 409);
            $q = $this->pdo->prepare('SELECT promotion_id FROM supplier_promotions WHERE supplier_id = ? AND customer_id <=> ?');
            $q->execute([$supplierId, $customerId]);
            $id = $q->fetchColumn();
            if ($id) {
                $q = $this->pdo->prepare('UPDATE supplier_promotions SET code = ?, discount_percentage = ?, discount_type = ?, discount_value = ?, is_active = ? WHERE promotion_id = ? AND supplier_id = ?');
                $q->execute([$code, $percentage, $type, $discount, (int)$input['is_active'], $id, $supplierId]);
            } else {
                $q = $this->pdo->prepare('INSERT INTO supplier_promotions (supplier_id, customer_id, code, discount_percentage, discount_type, discount_value, is_active) VALUES (?, ?, ?, ?, ?, ?, ?)');
                $q->execute([$supplierId, $customerId, $code, $percentage, $type, $discount, (int)$input['is_active']]);
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            if ($e instanceof PDOException && (int)($e->errorInfo[1] ?? 0) === 1062) throw new RuntimeException('This promotional code is already in use. Choose another code.', 409);
            throw $e;
        }
    }

    /** Null delegates to legacy codes. A recognized but ineligible code must never fall through. */
    public function forCart(string $code, string $customerEmail, array $jobIds): ?array
    {
        try {
            $q = $this->pdo->prepare('SELECT * FROM supplier_promotions WHERE code = ?');
            $q->execute([strtoupper(trim($code))]);
        } catch (PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) === 1146) return null; // Installations before this migration.
            throw $e;
        }
        $promotion = $q->fetch(PDO::FETCH_ASSOC);
        if (!$promotion) return null;
        $invalid = static function (): void { throw new RuntimeException('This promotional code is not available for your customer account or cart.', 422); };
        if (!(int)$promotion['is_active'] || !$jobIds) $invalid();
        $q = $this->pdo->prepare('SELECT c.customer_id FROM customers c JOIN supplier_customer_access a ON a.customer_id = c.customer_id
            WHERE LOWER(TRIM(c.email)) = ? AND a.supplier_id = ? AND (? IS NULL OR c.customer_id = ?)');
        $q->execute([strtolower(trim($customerEmail)), $promotion['supplier_id'], $promotion['customer_id'], $promotion['customer_id']]);
        if (!$q->fetchColumn()) $invalid();
        $marks = implode(',', array_fill(0, count($jobIds), '?'));
        $q = $this->pdo->prepare("SELECT j.subtotal FROM jobs j WHERE j.job_id IN ($marks)
            AND j.status = 'cart'
            AND EXISTS (SELECT 1 FROM job_details d JOIN variations v ON v.variation_id = d.variation_id
                JOIN products p ON p.product_id = v.product_id WHERE d.job_id = j.job_id AND p.supplier_id = ?)
            AND NOT EXISTS (SELECT 1 FROM job_details d LEFT JOIN variations v ON v.variation_id = d.variation_id
                LEFT JOIN products p ON p.product_id = v.product_id WHERE d.job_id = j.job_id AND (p.supplier_id IS NULL OR p.supplier_id <> ?))");
        $q->execute(array_merge($jobIds, [$promotion['supplier_id'], $promotion['supplier_id']]));
        $pence = 0;
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $amount) $pence += max(0, (int)round((float)$amount * 100));
        if ($pence <= 0) $invalid();
        $type = $promotion['discount_type'] ?? 'percentage';
        $value = (float)($promotion['discount_value'] ?? $promotion['discount_percentage']);
        if (!in_array($type, ['percentage', 'fixed'], true) || !is_finite($value) || $value <= 0 || ($type === 'percentage' && $value > 100)) $invalid();
        // A fixed offer is applied once, capped at this supplier's eligible subtotal.
        $discountPence = min($pence, (int)round($type === 'fixed' ? $value * 100 : $pence * $value / 100));
        return ['discount_type' => 'fixed', 'discount_value' => $discountPence / 100.0,
            'message' => ($type === 'fixed' ? '£' . number_format($discountPence / 100, 2) : $value . '%') . ' applied to this supplier’s products.'];
    }
}
