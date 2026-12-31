<?php
declare(strict_types=1);

final class Manufacturers
{
    public function __construct(private PDO $db) {}

    private function query(string $sql, array $params = []): PDOStatement
    {
        $q = $this->db->prepare($sql);
        $q->execute($params);
        return $q;
    }

    public static function id($id): int
    {
        if (!is_int($id) || $id < 1) {
            throw new InvalidArgumentException('Select a valid record.', 422);
        }
        return $id;
    }

    public function directory(): array
    {
        return $this->query('SELECT m.manufacturer_id, m.name, m.email, m.country, m.active,
                (SELECT COUNT(*) FROM supplier_manufacturers s WHERE s.manufacturer_id=m.manufacturer_id) AS suppliers
            FROM manufacturers m ORDER BY m.name, m.manufacturer_id')->fetchAll(PDO::FETCH_ASSOC);
    }

    public function profile(int $id): array
    {
        $row = $this->query('SELECT manufacturer_id,name,email,contact_name,phone,country,city,address,active,
                revision, password_hash IS NOT NULL AS has_login
            FROM manufacturers WHERE manufacturer_id=?', [$id])->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new RuntimeException('Manufacturer not found.', 404);
        return $row;
    }

    public function editor(?int $id): array
    {
        $profile = $id ? $this->profile($id) : null;
        $suppliers = $this->query("SELECT s.supplier_id, COALESCE(NULLIF(TRIM(s.company_name),''),s.contact_name,s.email) AS name,
                s.email, sm.manufacturer_id IS NOT NULL AS assigned, sm.all_products, sm.allow_delivery
            FROM suppliers s LEFT JOIN supplier_manufacturers sm ON sm.supplier_id=s.supplier_id AND sm.manufacturer_id=?
            ORDER BY name,s.supplier_id", [$id])->fetchAll(PDO::FETCH_ASSOC);
        $assigned = [];
        if ($id) {
            foreach ($this->query('SELECT pm.supplier_id,pm.product_id FROM product_manufacturers pm
                JOIN products p ON p.product_id=pm.product_id AND p.supplier_id=pm.supplier_id
                WHERE pm.manufacturer_id=?', [$id]) as $row) {
                $assigned[$row['supplier_id']][] = (int)$row['product_id'];
            }
        }
        foreach ($suppliers as &$s) $s['products'] = $assigned[$s['supplier_id']] ?? [];
        return compact('profile', 'suppliers');
    }

    public function products(int $supplier): array
    {
        return $this->query('SELECT product_id,name,SKU AS sku FROM products WHERE supplier_id=? ORDER BY name,product_id',
            [$supplier])->fetchAll(PDO::FETCH_ASSOC);
    }

    private function lock(int $id, int $revision): void
    {
        $current = $this->query('SELECT revision FROM manufacturers WHERE manufacturer_id=? FOR UPDATE', [$id])->fetchColumn();
        if ((int)$current !== $revision) {
            throw new RuntimeException('This record changed. Reload it before continuing.', 409);
        }
    }

    public function delete(int $id, int $revision): void
    {
        $this->db->beginTransaction();
        try {
            $this->lock($id, $revision);
            $this->query('DELETE FROM manufacturers WHERE manufacturer_id=?', [$id]);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function save(array $data): int
    {
        $id = isset($data['manufacturer_id']) ? self::id($data['manufacturer_id']) : null;
        $values = [];
        foreach (['name'=>150,'email'=>190,'contact_name'=>150,'phone'=>50,'country'=>100,'city'=>100,'address'=>255] as $key=>$max) {
            $value = $data[$key] ?? '';
            if (!is_string($value) || mb_strlen($value)>$max || preg_match('/[\x00-\x1f]/', $value)) {
                throw new InvalidArgumentException('Invalid manufacturer details.', 422);
            }
            $values[$key] = trim($value);
        }
        $values['email'] = strtolower($values['email']);
        if ($values['name']==='' || !filter_var($values['email'], FILTER_VALIDATE_EMAIL)
            || !is_bool($data['active'] ?? null) || !is_array($data['permissions'] ?? null)) {
            throw new InvalidArgumentException('Enter a manufacturer name, valid production email and permissions.', 422);
        }
        $values['active'] = (int)$data['active'];
        $password = $data['password'] ?? '';
        if (!is_string($password) || ($password !== '' && (strlen($password)<12 || strlen($password)>72 || str_contains($password, "\0")))) {
            throw new InvalidArgumentException('Use a password between 12 and 72 bytes.', 422);
        }
        if (($data['disable_login'] ?? false) === true) $values['password_hash'] = null;
        elseif ($password !== '') $values['password_hash'] = password_hash($password, PASSWORD_DEFAULT);

        $this->db->beginTransaction();
        try {
            $set = implode('=?, ', array_keys($values)) . '=?';
            if ($id) {
                $this->lock($id, self::id($data['revision'] ?? null));
                $this->query("UPDATE manufacturers SET $set, revision=revision+1 WHERE manufacturer_id=?", [...array_values($values), $id]);
                $this->query('DELETE FROM supplier_manufacturers WHERE manufacturer_id=?', [$id]);
            } else {
                $this->query("INSERT INTO manufacturers SET $set", array_values($values));
                $id = (int)$this->db->lastInsertId();
            }
            $seen = [];
            foreach ($data['permissions'] as $grant) {
                $supplier = self::id($grant['supplier_id'] ?? null);
                if (isset($seen[$supplier]) || !is_bool($grant['all_products'] ?? null)
                    || !is_bool($grant['allow_delivery'] ?? null) || !is_array($grant['products'] ?? null)
                    || !$this->query('SELECT 1 FROM suppliers WHERE supplier_id=?', [$supplier])->fetchColumn()) {
                    throw new InvalidArgumentException('Invalid supplier permission.', 422);
                }
                $seen[$supplier] = true;
                $this->query('INSERT INTO supplier_manufacturers (supplier_id,manufacturer_id,all_products,allow_delivery)
                    VALUES (?,?,?,?)', [$supplier,$id,(int)$grant['all_products'],(int)$grant['allow_delivery']]);
                if ($grant['all_products']) continue;
                $items = array_unique(array_map([self::class, 'id'], $grant['products']));
                if (!$items) throw new InvalidArgumentException('Select at least one product for each linked supplier.', 422);
                $insert = $this->db->prepare('INSERT INTO product_manufacturers (supplier_id,manufacturer_id,product_id)
                    SELECT supplier_id,?,product_id FROM products WHERE supplier_id=? AND product_id=?');
                foreach ($items as $item) {
                    $insert->execute([$id,$supplier,$item]);
                    if (!$insert->rowCount()) throw new InvalidArgumentException('A product does not belong to that supplier.', 422);
                }
            }
            $this->db->commit();
            return $id;
        } catch (Throwable $e) {
            $this->db->rollBack();
            if ($e instanceof PDOException && ($e->errorInfo[1] ?? 0) === 1062) {
                throw new RuntimeException('This production email is already in use.', 409);
            }
            throw $e;
        }
    }

    public function authenticate(string $email, string $password, string $ip): ?array
    {
        $email = strtolower(trim($email));
        $now = time();
        $this->query('DELETE FROM manufacturer_login_limits WHERE started_at < ?', [$now-900]);
        foreach (['ip:'.$ip=>40, 'email:'.$email=>8] as $key=>$max) {
            $bucket = hash('sha256', $key);
            $this->query('INSERT INTO manufacturer_login_limits (bucket,started_at,attempts) VALUES (?,?,1)
                ON DUPLICATE KEY UPDATE attempts=attempts+1', [$bucket,$now]);
            if ((int)$this->query('SELECT attempts FROM manufacturer_login_limits WHERE bucket=?', [$bucket])->fetchColumn()>$max) {
                throw new RuntimeException('Please try again in 15 minutes.', 429);
            }
        }
        $row = $this->query('SELECT manufacturer_id,revision,password_hash FROM manufacturers
            WHERE active=1 AND email=? AND password_hash IS NOT NULL', [$email])->fetch(PDO::FETCH_ASSOC);
        if (!$row || !password_verify($password,$row['password_hash'])) return null;
        $this->query('DELETE FROM manufacturer_login_limits WHERE bucket=?', [hash('sha256','email:'.$email)]);
        return ['id'=>(int)$row['manufacturer_id'], 'revision'=>(int)$row['revision']];
    }
}
