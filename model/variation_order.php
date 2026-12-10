<?php
/** Persisted presentation order. Older installations retain their previous ID order. */
final class VariationOrder
{
    public static function sort(PDO $pdo, array $rows): array
    {
        if (!$rows) return $rows;
        $ids = array_values(array_unique(array_map('intval', array_column($rows, 'variation_id'))));
        if (!$ids) return $rows;
        try {
            $s = $pdo->prepare('SELECT variation_id,position FROM product_excel_positions WHERE variation_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
            $s->execute($ids);
            $positions = $s->fetchAll(PDO::FETCH_KEY_PAIR);
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) === 1146) return $rows;
            throw $e;
        }
        usort($rows, static fn($a, $b) => [(int)($positions[$a['variation_id']] ?? $a['variation_id']), (int)$a['variation_id']] <=> [(int)($positions[$b['variation_id']] ?? $b['variation_id']), (int)$b['variation_id']]);
        return $rows;
    }
}
