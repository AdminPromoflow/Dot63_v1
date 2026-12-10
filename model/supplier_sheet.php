<?php
require_once __DIR__ . '/delivery_options.php';
require_once __DIR__ . '/price_type.php';

/** One shared draft contract for the form, grid and workbook. No writes during validation. */
final class SupplierSheet
{
    public const MAX_ROWS = 5000;
    private PDO $pdo;
    private int $productId;
    private int $variationId;
    private string $kind;

    public function __construct(PDO $pdo, int $productId, int $variationId, string $kind)
    {
        if (!in_array($kind, ['variations', 'prices'], true)) throw new InvalidArgumentException('Invalid worksheet.');
        $this->pdo = $pdo; $this->productId = $productId; $this->variationId = $variationId; $this->kind = $kind;
        if (!$this->one('SELECT variation_id FROM variations WHERE variation_id=? AND product_id=?', [$variationId, $productId])) {
            throw new InvalidArgumentException('The variation does not belong to this product.');
        }
    }

    private function query(string $sql, array $params = []): array
    {
        $s = $this->pdo->prepare($sql); $s->execute($params); return $s->fetchAll(PDO::FETCH_ASSOC);
    }
    private function one(string $sql, array $params = []): ?array { return $this->query($sql, $params)[0] ?? null; }
    private function execute(string $sql, array $params): void { $s = $this->pdo->prepare($sql); $s->execute($params); }
    public function scope(): int { return $this->kind === 'variations' ? $this->productId : $this->variationId; }
    public static function fingerprint(array $row): string { return hash('sha256', json_encode($row, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION)); }
    private function unchanged(array $row, array $original): bool
    {
        foreach (array_keys($this->fields()) as $field) if ((string)($row[$field] ?? '') !== (string)($original[$field] ?? '')) return false;
        return true;
    }
    public function fields(): array
    {
        return $this->kind === 'variations'
            ? ['id'=>'ID', 'sku'=>'SKU', 'name'=>'Name', 'type_id'=>'Type', 'parent_key'=>'Parent', 'delivery_time_days'=>'Days', 'delivery_price'=>'Surcharge', 'delivery_price_type'=>'Surcharge type', 'name_pdf_artwork'=>'PDF name', 'image'=>'Image', 'pdf_artwork'=>'PDF', 'price_display_mode'=>'Price type']
            : ['id'=>'ID', 'min_quantity'=>'Minimum quantity', 'max_quantity'=>'Maximum quantity', 'price'=>'Price', 'delivery_time_days'=>'Days', 'delivery_price'=>'Surcharge', 'delivery_price_type'=>'Surcharge type'];
    }
    public function snapshot(bool $lock = false): array
    {
        $product = $this->one('SELECT * FROM products WHERE product_id=?' . ($lock ? ' FOR UPDATE' : ''), [$this->productId]);
        if (!$product) throw new RuntimeException('The product no longer exists.');
        $variations = $this->query('SELECT * FROM variations WHERE product_id=? ORDER BY variation_id' . ($lock ? ' FOR UPDATE' : ''), [$this->productId]);
        $selected = null; $all = [];
        foreach ($variations as $v) {
            if ((int)$v['variation_id'] === $this->variationId) $selected = $v;
            $all[] = $this->variationRow($v);
        }
        if (!$selected) throw new RuntimeException('The variation no longer exists.');
        $types = $this->query('SELECT tv.type_id, tv.type_name FROM type_variations tv JOIN `groups` g ON g.category_id=tv.category_id WHERE g.group_id=? ORDER BY tv.type_name', [$product['group_id']]);
        $raw = $this->kind === 'variations' ? $variations : $this->query('SELECT * FROM prices WHERE variation_id=? ORDER BY price_id' . ($lock ? ' FOR UPDATE' : ''), [$this->variationId]);
        $rows = $this->kind === 'variations' ? $all : array_map(fn($r) => $this->priceRow($r), $raw);
        return ['kind'=>$this->kind, 'rows'=>$rows, 'variations'=>$all, 'types'=>$types, 'fields'=>$this->fields(),
            'product'=>['sku'=>$product['SKU'], 'name'=>$product['name']], 'selected'=>['id'=>$this->variationId, 'sku'=>$selected['SKU'], 'name'=>$selected['name']],
            'mode'=>$selected['price_display_mode'] ?: 'prices',
            'version'=>self::fingerprint([$raw, $selected['price_display_mode'], $types]), 'max_rows'=>self::MAX_ROWS];
    }
    private function common(array $r): array
    {
        return ['delivery_time_days'=>(string)($r['delivery_time_days'] ?? ''), 'delivery_price'=>(string)($r['delivery_price'] ?? ''),
            'delivery_price_type'=>($r['delivery_price_type'] ?? '') ?: 'percentage', 'delivery_options'=>$r['delivery_options'] ?? null, '_revision'=>self::fingerprint($r)];
    }
    private function variationRow(array $r): array
    {
        return ['key'=>'r:'.$r['variation_id'], 'id'=>(string)$r['variation_id'], 'sku'=>(string)$r['SKU'], 'name'=>(string)$r['name'],
            'type_id'=>(string)($r['type_id'] ?? ''), 'parent_key'=>empty($r['parent_id']) ? '' : 'r:'.$r['parent_id'],
            'name_pdf_artwork'=>(string)($r['name_pdf_artwork'] ?? ''), 'image'=>(string)($r['image'] ?? ''), 'pdf_artwork'=>(string)($r['pdf_artwork'] ?? ''),
            'price_display_mode'=>($r['price_display_mode'] ?? '') ?: 'prices',
            'is_default'=>strcasecmp(trim($r['name'] ?? ''), 'Default') === 0] + $this->common($r);
    }
    private function priceRow(array $r): array
    {
        return ['key'=>'r:'.$r['price_id'], 'id'=>(string)$r['price_id'], 'min_quantity'=>(string)($r['min_quantity'] ?? ''),
            'max_quantity'=>(string)($r['max_quantity'] ?? ''), 'price'=>$r['price'] === null ? '' : number_format((float)$r['price'], 2, '.', '')] + $this->common($r);
    }
    public function mappedId(string $key): ?string
    {
        $r = $this->one('SELECT record_id FROM supplier_sheet_keys WHERE kind=? AND scope_id=? AND client_key=?', [$this->kind, $this->scope(), $key]);
        return $r ? (string)$r['record_id'] : null;
    }
    public function deletionImpact(array $keys, ?array $snapshot = null): array
    {
        $snapshot = $snapshot ?? $this->snapshot(); $rows = $snapshot['rows']; $map = array_column($rows, null, 'key'); $selected = [];
        foreach ($keys as $key) { if (!is_string($key) || !isset($map[$key])) throw new InvalidArgumentException('A row selected for deletion no longer exists.'); $selected[$key] = true; }
        if ($this->kind === 'variations') {
            do { $changed = false; foreach ($rows as $r) if (!isset($selected[$r['key']]) && isset($selected[$r['parent_key']])) { $selected[$r['key']] = true; $changed = true; } } while ($changed);
        }
        $impact = []; $blocked = false;
        foreach (array_keys($selected) as $key) {
            $row = $map[$key]; $counts = []; $related = []; $reason = '';
            if ($this->kind === 'variations') {
                foreach (['items', 'images', 'prices', 'variation_promotions', 'job_details'] as $table) {
                    $counts[$table] = (int)$this->one("SELECT COUNT(*) AS n FROM $table WHERE variation_id=?", [$row['id']])['n'];
                }
                foreach (['items','images','prices'] as $table) $related[$table] = $this->query("SELECT * FROM $table WHERE variation_id=?", [$row['id']]);
                $related['promotions'] = $this->query('SELECT p.promotion_id,p.name FROM promotions p JOIN variation_promotions vp ON vp.promotion_id=p.promotion_id WHERE vp.variation_id=? ORDER BY p.promotion_id', [$row['id']]);
                if ($row['is_default']) $reason = 'Default cannot be deleted.';
                elseif ($counts['job_details']) $reason = 'This variation is used in orders.';
            }
            $blocked = $blocked || $reason !== '';
            $impact[] = ['key'=>$key, 'id'=>$row['id'], 'name'=>$row['name'] ?? ('Price '.$row['id']), 'sku'=>$row['sku'] ?? '',
                'counts'=>$counts, 'related'=>$related, 'image'=>$row['image'] ?? '', 'pdf'=>$row['pdf_artwork'] ?? '', 'blocked'=>$reason];
        }
        return ['rows'=>$impact, 'blocked'=>$blocked, 'token'=>self::fingerprint($impact)];
    }
    /** Collect every row/cell error; proposals are returned, never silently applied. */
    public function validate(array $draft, ?array $snapshot = null): array
    {
        $snapshot = $snapshot ?? $this->snapshot(); $base = array_column($snapshot['rows'], null, 'key');
        $rows = $draft['rows'] ?? null; $issues = []; $clean = []; $seen = [];
        $issue = static function ($key, $field, $message, $value = '', $proposal = null, $code = 'invalid') use (&$issues): void {
            $issues[] = ['key'=>$key, 'field'=>$field, 'message'=>$message, 'value'=>$value, 'proposal'=>$proposal, 'code'=>$code];
        };
        if (!is_array($rows) || count($rows) > self::MAX_ROWS) throw new InvalidArgumentException('The worksheet supports up to 5,000 rows.');
        $types = array_map('strval', array_column($snapshot['types'], 'type_id'));
        foreach ($rows as $n => $r) {
            if (!is_array($r)) throw new InvalidArgumentException('Invalid row.');
            $key = $r['key'] ?? '';
            if (!is_string($key) || !preg_match('/^(?:r:[1-9]\d*|n:[a-zA-Z0-9_-]{16,72})$/D', $key)) throw new InvalidArgumentException('Invalid row identifier.');
            if (isset($seen[$key])) { $issue($key, 'id', 'This row is duplicated.', '', null, 'duplicate'); continue; } $seen[$key] = true;
            $old = $base[$key] ?? null;
            if ($this->kind === 'variations' && !isset($r['price_display_mode'])) $r['price_display_mode'] = $old['price_display_mode'] ?? 'prices';
            if (strpos($key, 'r:') === 0 && !$old) { $issue($key, 'id', 'This record does not exist in this worksheet.', $r['id'] ?? '', null, 'protected'); continue; }
            if (!$old && $this->mappedId($key) !== null) { $issue($key, 'id', 'This row has already been saved. Upload the Excel file again to recognise its ID.', '', null, 'conflict'); continue; }
            foreach (array_keys($this->fields()) as $field) {
                if (isset($r[$field]) && !is_scalar($r[$field])) throw new InvalidArgumentException('Invalid cell value.');
                $r[$field] = (string)($r[$field] ?? '');
            }
            $protected = $this->kind === 'variations' ? ['id','sku','image','pdf_artwork'] : ['id'];
            if ($old['is_default'] ?? false) $protected = array_merge($protected, ['name','type_id','parent_key']);
            foreach ($protected as $field) {
                $expected = (string)($old[$field] ?? '');
                if ($r[$field] !== $expected) $issue($key, $field, 'This value is protected. Restore its original value.', $r[$field], $expected, 'protected');
            }
            $deleted = ($r['_deleted'] ?? false) === true;
            if ($deleted) { $clean[] = $r; continue; }
            if ($old && $this->unchanged($r, $old) && ($this->kind !== 'prices' || ($draft['mode'] ?? '') === $snapshot['mode'])) { $clean[] = $r; continue; }
            if ($this->kind === 'variations') {
                if (!isset(PriceType::LABELS[$r['price_display_mode']])) $issue($key, 'price_display_mode', 'Select a valid price type.', $r['price_display_mode'], 'prices');
                if ($r['price_display_mode'] === 'prices' && $old && $old['price_display_mode'] !== 'prices'
                    && $this->one('SELECT price_id FROM prices WHERE variation_id=? AND price<0 LIMIT 1', [$old['id']])) {
                    $issue($key, 'price_display_mode', 'This variation has negative option prices. Update them before switching to a base price.', $r['price_display_mode'], $old['price_display_mode']);
                }
                if (trim($r['name']) === '' || mb_strlen($r['name']) > 150) $issue($key, 'name', 'Enter a name between 1 and 150 characters.', $r['name']);
                if (!($old['is_default'] ?? false) && strcasecmp(trim($r['name']), 'Default') === 0) $issue($key, 'name', 'Default is reserved for the main variation.', $r['name']);
                if (!($old['is_default'] ?? false) && !in_array($r['type_id'], $types, true)) $issue($key, 'type_id', 'Select a type from the product category.', $r['type_id'], $types[0] ?? null);
                if (mb_strlen($r['name_pdf_artwork']) > 150) $issue($key, 'name_pdf_artwork', 'The PDF name supports up to 150 characters.', $r['name_pdf_artwork']);
            } else {
                foreach (['min_quantity','max_quantity'] as $field) if ($r[$field] !== '' && (!ctype_digit($r[$field]) || (float)$r[$field] > 2147483647)) $issue($key, $field, 'Enter a whole number between 0 and 2147483647, or leave blank.', $r[$field], $this->numericProposal($r[$field], true));
                if ($r['min_quantity'] !== '' && $r['max_quantity'] !== '' && is_numeric($r['min_quantity']) && is_numeric($r['max_quantity']) && (float)$r['max_quantity'] < (float)$r['min_quantity']) {
                    $issue($key, 'max_quantity', 'The maximum is less than the minimum. Were the values swapped?', $r['max_quantity'], ['min_quantity'=>$r['max_quantity'], 'max_quantity'=>$r['min_quantity']], 'range');
                }
                $mode = (string)($draft['mode'] ?? 'prices');
                if (!PriceType::validAmount($r['price'], $mode) && !($r['price'] === '' && $old && $old['price'] === '')) $issue($key, 'price', PriceType::isExtra($mode) ? 'Enter an option price between -999999.99 and 999999.99, with up to 2 decimal places.' : 'Enter a base price between 0 and 999999.99, with up to 2 decimal places.', $r['price'], $this->numericProposal($r['price'], false, PriceType::isExtra($mode)));
            }
            try { $days = DeliveryPrice::normalizeDays($r['delivery_time_days']); } catch (Throwable $e) { $days = null; $issue($key, 'delivery_time_days', 'Enter whole days between 0 and 65535, or leave blank.', $r['delivery_time_days'], $this->numericProposal($r['delivery_time_days'], true)); }
            try { [$value, $type] = DeliveryPrice::normalize($r['delivery_price'], $r['delivery_price_type']); }
            catch (Throwable $e) { $value = null; $type = null; $issue($key, 'delivery_price', 'Enter a non-negative surcharge with up to 2 decimal places and a valid type.', $r['delivery_price'], $this->numericProposal($r['delivery_price'])); }
            if (!in_array($r['delivery_price_type'], ['amount','percentage'], true)) $issue($key, 'delivery_price_type', 'Select Percentage or Amount.', $r['delivery_price_type'], 'percentage');
            try {
                $deliveryChanged = !$old;
                foreach (['delivery_time_days','delivery_price','delivery_price_type'] as $field) if ((string)($old[$field] ?? '') !== $r[$field]) $deliveryChanged = true;
                $options = $deliveryChanged ? DeliveryOptions::updateFirst($old['delivery_options'] ?? null, $days, $value, $type) : ($old['delivery_options'] ?? null);
                if ($options !== ($old['delivery_options'] ?? null) && $old && $old['delivery_options'] !== null && empty($r['_delivery_approved'])) {
                    $issue($key, 'delivery_options', 'The first delivery option will also be updated. Review the result before saving.', $old['delivery_options'], $options, 'delivery_review');
                }
                $r['_options'] = $options;
            } catch (Throwable $e) { $issue($key, 'delivery_time_days', 'These days match another delivery option. Choose different days.', $r['delivery_time_days']); }
            $clean[] = $r;
        }
        // Omission never deletes: preserve records not included in an imported subset.
        foreach ($base as $key=>$r) if (!isset($seen[$key])) {
            $clean[] = $r;
            if ($this->kind === 'prices' && ($draft['mode'] ?? '') === 'prices' && (float)$r['price'] < 0) $issue($key, 'price', 'A negative option price cannot be used as a base price.', $r['price']);
        }
        $map = array_column($clean, null, 'key');
        if ($this->kind === 'variations') foreach ($clean as $r) {
            if (!empty($r['_deleted']) || ($base[$r['key']]['is_default'] ?? false)) continue;
            $parent = $r['parent_key'];
            if ($parent === '' || !isset($map[$parent]) || !empty($map[$parent]['_deleted'])) { $issue($r['key'], 'parent_key', 'Select an available parent from the same product.', $parent); continue; }
            $visited = [$r['key']=>true];
            while ($parent !== '' && isset($map[$parent])) {
                if (isset($visited[$parent])) { $issue($r['key'], 'parent_key', 'This relationship would create a cycle between variations.', $r['parent_key']); break; }
                $visited[$parent] = true;
                $next = $map[$parent]['parent_key'];
                if ($next === $parent && ($base[$parent]['is_default'] ?? false)) break;
                $parent = $next;
            }
        }
        $deletedKeys = array_column(array_filter($clean, fn($r)=>!empty($r['_deleted']) && isset($base[$r['key']])), 'key');
        $impact = $this->deletionImpact($deletedKeys, $snapshot);
        foreach ($impact['rows'] as $r) {
            if ($r['blocked']) $issue($r['key'], 'id', $r['blocked'], '', null, 'delete_blocked');
            if (empty($map[$r['key']]['_deleted'])) $issue($r['key'], 'id', 'This child variation will also be deleted. Review and confirm the full deletion.', '', null, 'delete_review');
        }
        if ($deletedKeys && !hash_equals($impact['token'], (string)($draft['delete_token'] ?? ''))) $issue('', 'id', 'Review and confirm all data that will be deleted.', '', null, 'delete_review');
        if ($this->kind === 'prices' && !isset(PriceType::LABELS[$draft['mode'] ?? ''])) $issue('', 'mode', 'Select a valid price type.');
        return ['rows'=>$clean, 'issues'=>$issues, 'impact'=>$impact];
    }
    private function numericProposal(string $text, bool $integer = false, bool $signed = false): ?string
    {
        $value = str_replace(',', '.', trim($text));
        if (!is_numeric($value) || !is_finite((float)$value)) return null;
        return $integer ? (string)max(0, round((float)$value)) : number_format($signed ? (float)$value : max(0, (float)$value), 2, '.', '');
    }
    public function save(array $draft, array $uploads = []): array
    {
        $stored = [];
        try {
            $this->pdo->beginTransaction(); $snapshot = $this->snapshot(true);
            if (!hash_equals($snapshot['version'], (string)($draft['version'] ?? ''))) throw new RuntimeException('The data has changed since you opened the worksheet. Download your draft and reload to compare the changes.', 409);
            $validation = $this->validate($draft, $snapshot);
            if ($validation['issues']) { $this->pdo->rollBack(); return ['success'=>false] + $validation; }
            $base = array_column($snapshot['rows'], null, 'key'); $ids = [];
            foreach ($validation['rows'] as $r) if ($r['id'] !== '') $ids[$r['key']] = (int)$r['id'];
            // Allocate all identities before writing parent links, including new parents.
            foreach ($validation['rows'] as &$r) {
                if (!empty($r['_deleted']) || $r['id'] !== '') continue;
                if ($this->kind === 'variations') {
                    $r['sku'] = 'VRT-'.strtoupper(bin2hex(random_bytes(16)));
                    $this->execute('INSERT INTO variations (product_id,SKU,name,price_display_mode) VALUES (?,?,?,?)', [$this->productId,$r['sku'],$r['name'],'prices']);
                } else $this->execute('INSERT INTO prices (variation_id) VALUES (?)', [$this->variationId]);
                $r['id'] = (string)$this->pdo->lastInsertId(); $ids[$r['key']] = (int)$r['id'];
                $this->execute('INSERT INTO supplier_sheet_keys (kind,scope_id,client_key,record_id) VALUES (?,?,?,?)', [$this->kind,$this->scope(),$r['key'],$r['id']]);
            } unset($r);
            foreach ($validation['rows'] as $r) {
                if (!empty($r['_deleted'])) continue;
                $old = $base[$r['key']] ?? [];
                if ($old && $this->unchanged($r, $old) && empty($uploads[$r['key']])) continue;
                // Unchanged rows retain auxiliary delivery options exactly.
                $deliveryChanged = false;
                foreach (['delivery_time_days','delivery_price','delivery_price_type'] as $f) if ((string)($old[$f] ?? '') !== $r[$f]) $deliveryChanged = true;
                $options = $deliveryChanged ? ($r['_options'] ?? null) : ($old['delivery_options'] ?? null);
                $days = DeliveryPrice::normalizeDays($r['delivery_time_days']); [$value,$type] = DeliveryPrice::normalize($r['delivery_price'],$r['delivery_price_type']);
                if ($options !== null && $deliveryChanged) { $first = json_decode($options,true)[0] ?? []; $days=$first['days'] ?? null; $value=$first['value'] ?? null; $type=$first['type'] ?? null; }
                $values = [$days,$value,$type,$options];
                if ($this->kind === 'variations') {
                    $sql = 'UPDATE variations SET delivery_time_days=?,delivery_price=?,delivery_price_type=?,delivery_options=?,name=?,type_id=?,parent_id=?,name_pdf_artwork=?,price_display_mode=?';
                    $values = array_merge($values, [$r['name'], $r['type_id'] === '' ? null : (int)$r['type_id'], $r['parent_key'] === '' ? null : ($ids[$r['parent_key']] ?? null), $r['name_pdf_artwork'], $r['price_display_mode']]);
                    foreach (['image'=>'image','pdf'=>'pdf_artwork'] as $kind=>$column) if (isset($uploads[$r['key']][$kind])) {
                        $path = SafeUpload::store($uploads[$r['key']][$kind], $kind, $snapshot['product']['sku'], $r['sku']); $stored[] = $path; $sql .= ",$column=?"; $values[] = $path;
                    }
                    $sql .= ' WHERE variation_id=? AND product_id=?'; $values[]=$r['id']; $values[]=$this->productId;
                } else {
                    $sql = 'UPDATE prices SET delivery_time_days=?,delivery_price=?,delivery_price_type=?,delivery_options=?,min_quantity=?,max_quantity=?,price=? WHERE price_id=? AND variation_id=?';
                    $values = array_merge($values, [$r['min_quantity'] === '' ? null : $r['min_quantity'], $r['max_quantity'] === '' ? null : $r['max_quantity'], $r['price'], $r['id'], $this->variationId]);
                }
                $this->execute($sql,$values);
            }
            $deleteIds = array_column($validation['impact']['rows'], 'id');
            if ($deleteIds) {
                $in = implode(',',array_fill(0,count($deleteIds),'?'));
                if ($this->kind === 'variations') {
                    foreach (['items','images','prices','variation_promotions'] as $table) $this->execute("DELETE FROM $table WHERE variation_id IN ($in)",$deleteIds);
                    $this->execute("UPDATE variations SET parent_id=NULL WHERE variation_id IN ($in)",$deleteIds);
                    $this->execute("DELETE FROM variations WHERE variation_id IN ($in)",$deleteIds);
                } else $this->execute("DELETE FROM prices WHERE price_id IN ($in) AND variation_id=?",array_merge($deleteIds,[$this->variationId]));
            }
            if ($this->kind === 'prices') $this->execute('UPDATE variations SET price_display_mode=? WHERE variation_id=?',[$draft['mode'],$this->variationId]);
            $selectedKey = (string)($draft['selected_key'] ?? 'r:'.$this->variationId);
            $focusId = $this->kind === 'variations' ? ($ids[$selectedKey] ?? $this->variationId) : $this->variationId;
            $focus = $this->one('SELECT SKU FROM variations WHERE product_id=? AND variation_id=?',[$this->productId,$focusId]);
            if (!$focus) $focus=$this->one("SELECT SKU FROM variations WHERE product_id=? AND LOWER(name)='default' ORDER BY variation_id LIMIT 1",[$this->productId]);
            $this->pdo->commit();
            return ['success'=>true,'sku_variation'=>$focus['SKU'] ?? $snapshot['selected']['sku']];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            foreach ($stored as $path) @unlink(dirname(__DIR__).'/'.$path);
            throw $e;
        }
    }
    public function rememberWorkbook(string $token, array $manifest): void
    {
        $this->execute('INSERT INTO supplier_sheet_workbooks (token,kind,scope_id,manifest) VALUES (?,?,?,?)',[$token,$this->kind,$this->scope(),json_encode($manifest,JSON_UNESCAPED_UNICODE)]);
    }
    public function workbook(string $token): array
    {
        $r=$this->one('SELECT manifest FROM supplier_sheet_workbooks WHERE token=? AND kind=? AND scope_id=?',[$token,$this->kind,$this->scope()]);
        if (!$r) throw new InvalidArgumentException('This file does not belong to this worksheet. Download an Excel file from this screen.');
        return json_decode($r['manifest'],true,512,JSON_THROW_ON_ERROR);
    }
}
