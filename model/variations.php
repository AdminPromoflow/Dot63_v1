<?php
require_once __DIR__ . '/variation_order.php';
require_once __DIR__ . "/delivery_price.php";
require_once __DIR__ . "/delivery_options.php";
class Variation {
  // ===== Atributos =====
  private $delivery_time_days = null;
  public function setDeliveryTimeDays($value): void {
      $this->delivery_time_days = DeliveryPrice::normalizeDays($value);
  }
  private $delivery_price = null;
  private $delivery_price_type = null;
  public function setDeliveryPrice($value, $type): void {
      [$this->delivery_price, $this->delivery_price_type] = DeliveryPrice::normalize($value, $type);
  }
  private $connection;          // PDO wrapper (->getConnection())
  private $product_id;          // FK al producto (padre)
  private $variation_id;          // FK al producto (padre)
  private $name = null;
  private $sku  = null;
  private $sku_variation = null;
  private $sku_parent_variation = null;
  private $image = null;
  private $pdf_artwork = null;
  private $isAttachAnImage;
  private $isAttachAPDF;
  private $group_name;
  private $name_pdf_artwork;
  private ?int $type_id = null;
  private $price_display_mode;



  // ===== Constructor =====
  public function __construct($connection) { $this->connection = $connection; }

  // ===== Setters =====
  public function setId($id)              { $this->product_id = (int)$id; }
  public function setVariationId($variation_id){
    $this->variation_id = (int)$variation_id;
  }

  public function setTypeId(?int $typeId): void{
      $this->type_id = $typeId;
  }
  public function setIsAttachAnImage($isAttachAnImage): void
  {
      // true para: true, 1, "1", "true", "on", "yes" (case-insensitive)
      // false para: false, 0, "0", "false", "off", "no", "", null, valores no reconocidos
      $this->isAttachAnImage = filter_var(
          $isAttachAnImage,
          FILTER_VALIDATE_BOOLEAN,
          FILTER_NULL_ON_FAILURE
      ) === true;
  }

  public function setIsAttachAPDF($isAttachAPDF): void
  {
      $this->isAttachAPDF = filter_var(
          $isAttachAPDF,
          FILTER_VALIDATE_BOOLEAN,
          FILTER_NULL_ON_FAILURE
      ) === true;
  }



  public function setName(?string $v)     { $v = trim((string)$v); $this->name = ($v === '') ? null : $v; }
  public function setGroupName(?string $v)     { $v = trim((string)$v); $this->group_name = ($v === '') ? null : $v; }
  public function setNamePdfArtwork(?string $v)     { $v = trim((string)$v); $this->name_pdf_artwork = ($v === '') ? null : $v; }
  public function setSKU(?string $v)      { $v = trim((string)$v); $this->sku  = ($v === '') ? null : $v; }
  public function setSKUParentVariation(?string $v)      { $v = trim((string)$v); $this->sku_parent_variation  = ($v === '') ? null : $v; }
  public function setSKUVariation(?string $v)      { $v = trim((string)$v); $this->sku_variation  = ($v === '') ? null : $v; }
  public function setImage(?string $v)    { $v = trim((string)$v); $this->image = ($v === '') ? null : $v; }
  public function setPdfArtwork(?string $v){ $v = trim((string)$v); $this->pdf_artwork = ($v === '') ? null : $v; }
  public function setPriceDisplayMode(?string $v): void{
      $v = trim((string)$v);
      $this->price_display_mode = in_array($v, ['prices', 'variation', 'one_off'], true) ? $v : 'prices';
  }

  public function getDefaultVariationBySKU(): array
  {
      $productSku = trim((string)($this->sku ?? ''));

      if ($productSku === '') {
          return [
              'success' => false,
              'error' => 'Product SKU required'
          ];
      }

      try {
          $pdo = $this->connection->getConnection();

          $stmt = $pdo->prepare("
              SELECT v.SKU AS sku_variation
              FROM products p
              INNER JOIN variations v
                  ON v.product_id = p.product_id
              WHERE LOWER(p.SKU) = LOWER(:sku)
                AND LOWER(v.name) = 'default'
              ORDER BY v.variation_id ASC
              LIMIT 1
          ");

          $stmt->execute([
              ':sku' => $productSku
          ]);

          $skuVariation = $stmt->fetchColumn();

          if (!$skuVariation) {
              return [
                  'success' => false,
                  'error' => 'Default variation not found'
              ];
          }

          return [
              'success' => true,
              'sku_variation' => $skuVariation
          ];

      } catch (PDOException $e) {
          error_log(
              'getDefaultVariationByIdProduct error: ' .
              $e->getMessage()
          );

          return [
              'success' => false,
              'error' => 'DB error'
          ];
      }
  }

  public function getVariationChildrenById(): array
  {
    // [Supplier 6.2.2.3.1 / Customer 6.2.3.3.1]
    // Este método sigue sus propios subpasos 1-28: carga todos los hijos y, en bloque,
    // sus artworks, imágenes, items, precios y nombres de tipo para evitar una consulta por hijo.
    // 1) Obtener el variation_id actual del objeto y convertirlo a entero.
    //    Si no existe, se usa 0 por defecto.
    $parentVariationId = (int)($this->variation_id ?? 0);

    // 2) Validar que el variation_id sea válido.
    //    Si es 0 o menor, significa que no llegó un id correcto.
    if ($parentVariationId <= 0) {
      return ['success' => false, 'error' => 'variation_id requerido'];
    }

    try {
      // 3) Obtener la conexión PDO a la base de datos.
      $pdo = $this->connection->getConnection();

      // 4) Validar que la variación padre realmente exista en la tabla variations.
      //    Esto evita hacer consultas sobre un parent_id inexistente.
      $stmt = $pdo->prepare("
        SELECT variations.variation_id
        FROM variations
        WHERE variations.variation_id = :id
        LIMIT 1
      ");
      $stmt->execute([':id' => $parentVariationId]);

      // 5) fetchColumn() devuelve el valor de la primera columna encontrada.
      //    Si no existe, devolverá false y al convertirlo a int será 0.
      $exists = (int)$stmt->fetchColumn();

      // 6) Si no existe la variación padre, devolver error.
      if (!$exists) {
        return ['success' => false, 'error' => 'Variación padre no encontrada por variation_id'];
      }

      // 7) Consultar todas las variaciones hijas cuyo parent_id sea igual
      //    al variation_id del padre.
      //    OJO: aquí NO se traen pdf_artwork ni name_pdf_artwork todavía.
      $stmt = $pdo->prepare("
        SELECT
          variations.variation_id,
          variations.name,
          variations.SKU,
          variations.image,
          variations.price_display_mode,
          variations.parent_id,
          variations.product_id,
          variations.type_id,
          EXISTS(SELECT 1 FROM variations child
                 WHERE child.parent_id = variations.variation_id
                   AND child.variation_id <> variations.variation_id
                   AND child.product_id = variations.product_id) AS has_children

        FROM variations
        WHERE variations.parent_id = :parent_id
        ORDER BY variations.variation_id ASC
      ");
      $stmt->execute([':parent_id' => $parentVariationId]);

      // 8) Obtener todas las hijas como arreglo asociativo.
      $children = VariationOrder::sort($pdo, $stmt->fetchAll(PDO::FETCH_ASSOC));

      // 9) Si no hay hijas, devolver un arreglo vacío.
      if (!$children) {
        return ['success' => true, 'data' => []];
      }

      // 10) Sacar todos los variation_id de las hijas.
      //     Esto se usa para hacer consultas en bloque con IN (...).
      $childIds = array_map(fn($r) => (int)$r['variation_id'], $children);

      // 11) Crear placeholders ?,?,?... según la cantidad de IDs.
      //     Ejemplo: si hay 3 ids, queda "?,?,?"
      $placeholders = implode(',', array_fill(0, count($childIds), '?'));

      // =========================================================
      // 12) TRAER ARTWORK EN BLOQUE
      // =========================================================
      // Se consulta pdf_artwork y name_pdf_artwork para todas las hijas
      // en una sola consulta.
      $stmt = $pdo->prepare("
        SELECT
          variations.variation_id,
          variations.pdf_artwork,
          variations.name_pdf_artwork
        FROM variations
        WHERE variations.variation_id IN ($placeholders)
      ");
      $stmt->execute($childIds);
      $artworkRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

      // 13) Organizar el artwork por variation_id para acceder rápido después.
      $artworkByVariation = [];
      foreach ($artworkRows as $row) {
        $vid = (int)$row['variation_id'];

        $artworkByVariation[$vid] = [
          'pdf_artwork' => $row['pdf_artwork'] ?? null,
          'name_pdf_artwork' => $row['name_pdf_artwork'] ?? null,
        ];
      }

      // =========================================================
      // 14) TRAER IMÁGENES EN BLOQUE
      // =========================================================
      // Se consultan todas las imágenes relacionadas con las variaciones hijas.
      $stmt = $pdo->prepare("
        SELECT
          images.image_id,
          images.link,
          images.updated,
          images.variation_id
        FROM images
        WHERE images.variation_id IN ($placeholders)
        ORDER BY images.image_id ASC
      ");
      $stmt->execute($childIds);
      $imagesRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

      // 15) Agrupar imágenes por variation_id.
      $imagesByVariation = [];
      foreach ($imagesRows as $row) {
        $vid = (int)$row['variation_id'];

        if (!isset($imagesByVariation[$vid])) {
          $imagesByVariation[$vid] = [];
        }

        $imagesByVariation[$vid][] = $row;
      }

      // =========================================================
      // 16) TRAER ITEMS EN BLOQUE
      // =========================================================
      // Se consultan todos los items asociados a las variaciones hijas.
      $stmt = $pdo->prepare("
        SELECT
          items.item_id,
          items.name,
          items.description,
          items.variation_id
        FROM items
        WHERE items.variation_id IN ($placeholders)
        ORDER BY items.item_id ASC
      ");
      $stmt->execute($childIds);
      $itemsRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

      // 17) Agrupar items por variation_id.
      $itemsByVariation = [];
      foreach ($itemsRows as $row) {
        $vid = (int)$row['variation_id'];

        if (!isset($itemsByVariation[$vid])) {
          $itemsByVariation[$vid] = [];
        }

        $itemsByVariation[$vid][] = $row;
      }

      // =========================================================
      // 18) TRAER PRECIOS EN BLOQUE
      // =========================================================
      // Se consultan todos los precios asociados a las variaciones hijas.
      $stmt = $pdo->prepare("
        SELECT
          prices.price_id,
          prices.min_quantity,
          prices.max_quantity,
          prices.price,
          prices.variation_id
        FROM prices
        WHERE prices.variation_id IN ($placeholders)
        ORDER BY prices.price_id ASC
      ");
      $stmt->execute($childIds);
      $pricesRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

      // 19) Agrupar precios por variation_id.
      $pricesByVariation = [];
      foreach ($pricesRows as $row) {
        $vid = (int)$row['variation_id'];

        if (!isset($pricesByVariation[$vid])) {
          $pricesByVariation[$vid] = [];
        }

        $pricesByVariation[$vid][] = $row;
      }

      // =========================================================
      // 20) TRAER type_name DESDE type_variations
      // =========================================================
      // Primero sacar todos los type_id únicos de las hijas.
      $typeIds = [];
      foreach ($children as $ch) {
        if (!empty($ch['type_id'])) {
          $typeIds[] = (int)$ch['type_id'];
        }
      }

      // 21) Eliminar duplicados y reindexar.
      $typeIds = array_values(array_unique($typeIds));

      // 22) Crear arreglo para mapear type_id => type_name.
      $typeNameById = [];

      // 23) Solo consultar si realmente hay type_id.
      if (!empty($typeIds)) {
        $typePlaceholders = implode(',', array_fill(0, count($typeIds), '?'));

        $stmt = $pdo->prepare("
          SELECT type_variations.type_id, type_variations.type_name
          FROM type_variations
          WHERE type_variations.type_id IN ($typePlaceholders)
        ");
        $stmt->execute($typeIds);

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // 24) Guardar type_name por cada type_id.
        foreach ($rows as $r) {
          $typeNameById[(int)$r['type_id']] = $r['type_name'];
        }
      }

      // =========================================================
      // 25) ARMAR LA ESTRUCTURA FINAL
      // =========================================================
      $result = [];

      foreach ($children as $child) {
        $vid = (int)$child['variation_id'];

        // 26) Obtener el type_id actual de la hija.
        $tid = !empty($child['type_id']) ? (int)$child['type_id'] : 0;

        // 27) Agregar type_name dentro de la información de la variación.
        //     Si no existe, dejar null.
        $child['type_name'] = $tid ? ($typeNameById[$tid] ?? null) : null;

        // 28) Construir el bloque final para esta variación hija.
        $result[] = [
          'variation' => $child, // Datos principales de la variación hija
          'images'  => $imagesByVariation[$vid] ?? [], // Imágenes relacionadas
          'items'   => $itemsByVariation[$vid] ?? [],  // Items relacionados
          'prices'  => $pricesByVariation[$vid] ?? [], // Precios relacionados
          'artwork' => $artworkByVariation[$vid] ?? [  // Artwork relacionado
            'pdf_artwork' => null,
            'name_pdf_artwork' => null
          ],
        ];
      }

      // 29) Retornar el resultado final.
      return $result;

    } catch (PDOException $e) {
      // 30) Si ocurre un error en base de datos, registrarlo en logs
      //     y devolver un mensaje genérico.
      error_log('getVariationChildrenById: ' . $e->getMessage());
      return ['success' => false, 'error' => 'DB error'];
    }
  }


  public function getPriceDisplayModeBySkuVariation(): array
  {
      $targetSku = trim((string)($this->sku_variation ?? ''));

      if ($targetSku === '') {
          return ['success' => false, 'error' => 'sku_variation required'];
      }

      try {
          $pdo = $this->connection->getConnection();

          $stmt = $pdo->prepare("
              SELECT variation_id, price_display_mode
              FROM variations
              WHERE LOWER(SKU) = LOWER(:sku_variation)
              LIMIT 1
          ");
          $stmt->execute([
              ':sku_variation' => $targetSku
          ]);

          $row = $stmt->fetch(PDO::FETCH_ASSOC);

          if (!$row) {
              return ['success' => false, 'error' => 'Variation not found'];
          }

          return [
              'success'            => true,
              'variation_id'       => (int)$row['variation_id'],
              'price_display_mode' => !empty($row['price_display_mode']) ? $row['price_display_mode'] : 'prices'
          ];

      } catch (PDOException $e) {
          error_log('getPriceDisplayModeBySkuVariation error: ' . $e->getMessage());
          return ['success' => false, 'error' => 'DB error'];
      }
  }



  public function getDetailsCurrentVariationById(): array
  {
    // [Supplier 6.2.2.3.2 / Customer 6.2.3.3.2]
    // Este método sigue los subpasos 1-11 para enriquecer el nodo actualmente seleccionado.

    // 1) Obtener el variation_id actual guardado en el objeto.
    $currentVariationId = (int)($this->variation_id ?? 0);

    // 2) Comprobar que el variation_id sea válido.
    if ($currentVariationId <= 0) {
      return ['success' => false, 'error' => 'variation_id requerido'];
    }

    try {
      // 3) Obtener la conexión PDO.
      $pdo = $this->connection->getConnection();

      // 4) Consultar la variación actual junto con el nombre de su tipo.
      $stmt = $pdo->prepare("
        SELECT
          variations.variation_id,
          variations.name,
          variations.SKU,
          variations.image,
          variations.parent_id,
          variations.product_id,
          variations.type_id,
          variations.pdf_artwork,
          variations.name_pdf_artwork,
          variations.price_display_mode,
          type_variations.type_name
        FROM variations
        LEFT JOIN type_variations
          ON type_variations.type_id = variations.type_id
        WHERE variations.variation_id = :variation_id
        LIMIT 1
      ");
      $stmt->execute([':variation_id' => $currentVariationId]);

      $currentVariation = $stmt->fetch(PDO::FETCH_ASSOC);

      // 5) Si la variación actual no existe, devolver un error.
      if (!$currentVariation) {
        return ['success' => false, 'error' => 'Variación actual no encontrada por variation_id'];
      }

      // 6) Consultar todas las imágenes relacionadas con la variación actual.
      $stmt = $pdo->prepare("
        SELECT
          images.image_id,
          images.link,
          images.updated,
          images.variation_id
        FROM images
        WHERE images.variation_id = :variation_id
        ORDER BY images.image_id ASC
      ");
      $stmt->execute([':variation_id' => $currentVariationId]);
      $images = $stmt->fetchAll(PDO::FETCH_ASSOC);

      // 7) Consultar todos los items relacionados con la variación actual.
      $stmt = $pdo->prepare("
        SELECT
          items.item_id,
          items.name,
          items.description,
          items.variation_id
        FROM items
        WHERE items.variation_id = :variation_id
        ORDER BY items.item_id ASC
      ");
      $stmt->execute([':variation_id' => $currentVariationId]);
      $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

      // 8) Consultar todos los precios relacionados con la variación actual.
      $stmt = $pdo->prepare("
        SELECT
          prices.price_id,
          prices.min_quantity,
          prices.max_quantity,
          prices.price,
          prices.variation_id
        FROM prices
        WHERE prices.variation_id = :variation_id
        ORDER BY prices.price_id ASC
      ");
      $stmt->execute([':variation_id' => $currentVariationId]);
      $prices = $stmt->fetchAll(PDO::FETCH_ASSOC);

      // 9) Construir el bloque artwork desde la fila de la variación actual.
      $artwork = [
        'pdf_artwork' => $currentVariation['pdf_artwork'] ?? null,
        'name_pdf_artwork' => $currentVariation['name_pdf_artwork'] ?? null,
      ];

      // 10) Quitar los campos de artwork del bloque principal para no duplicarlos.
      unset($currentVariation['pdf_artwork'], $currentVariation['name_pdf_artwork']);

      // 11) Devolver la misma forma de datos usada para cada hijo.
      return [
        'variation' => $currentVariation,
        'images'    => $images,
        'items'     => $items,
        'prices'    => $prices,
        'artwork'   => $artwork,
      ];

    } catch (PDOException $e) {
      error_log('getDetailsCurrentVariationById: ' . $e->getMessage());
      return ['success' => false, 'error' => 'DB error'];
    }
  }
  public function updatePriceDisplayMode(): array
  {
      $variationId = (int)($this->variation_id ?? 0);
      $targetSku = trim((string)($this->sku_variation ?? ''));
      $priceDisplayMode = trim((string)($this->price_display_mode ?? ''));

      if (!in_array($priceDisplayMode, ['prices', 'variation', 'one_off'], true)) {
          $priceDisplayMode = 'prices';
      }

      try {
          $pdo = $this->connection->getConnection();

          // 1) If variation_id is missing, resolve it from sku_variation
          if ($variationId <= 0) {
              if ($targetSku === '') {
                  return ['success' => false, 'error' => 'variation_id or sku_variation required'];
              }

              $stmt = $pdo->prepare("
                  SELECT variation_id
                  FROM variations
                  WHERE LOWER(SKU) = LOWER(:sku_variation)
                  LIMIT 1
              ");
              $stmt->execute([
                  ':sku_variation' => $targetSku
              ]);

              $row = $stmt->fetch(PDO::FETCH_ASSOC);
              if (!$row) {
                  return ['success' => false, 'error' => 'Variation not found by sku_variation'];
              }

              $variationId = (int)$row['variation_id'];
          }

          // 2) Update the global mode
          $stmt = $pdo->prepare("
              UPDATE variations
              SET price_display_mode = :price_display_mode
              WHERE variation_id = :variation_id
          ");

          $stmt->execute([
              ':price_display_mode' => $priceDisplayMode,
              ':variation_id'       => $variationId
          ]);

          return [
              'success'            => true,
              'variation_id'       => $variationId,
              'price_display_mode' => $priceDisplayMode
          ];

      } catch (PDOException $e) {
          error_log('updatePriceDisplayMode error: ' . $e->getMessage());
          return ['success' => false, 'error' => 'DB error'];
      }
  }
  public function getTypeVariationsChildByVariationId(): array
  {
    // [Supplier 6.2.2.3.3 / Customer 6.2.3.3.3]
    // Este último método obtiene los tipos distintos de los hijos para crear sus grupos visuales.
    $parentVariationId = (int)($this->variation_id ?? 0);

    if ($parentVariationId <= 0) {
      return ['success' => false, 'error' => 'variation_id required'];
    }

    try {
      // [Variaciones 1] Consultar type_id y type_name solo para hijos directos del nodo actual.
      $pdo = $this->connection->getConnection();

      $stmt = $pdo->prepare("
        SELECT DISTINCT
          variations.type_id,
          type_variations.type_name
        FROM variations
        LEFT JOIN type_variations
          ON type_variations.type_id = variations.type_id
        WHERE variations.parent_id = :parent_variation_id
        ORDER BY variations.type_id ASC
      ");

      $stmt->execute([':parent_variation_id' => $parentVariationId]);
      $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

      // [Variaciones 2] El controlador enviará esta lista junto con current y children.
      return $rows;

    } catch (PDOException $e) {
      error_log('getTypeVariationsChildByVariationId error: ' . $e->getMessage());
      return ['success' => false, 'error' => 'DB error'];
    }
  }


  public function checkProductAndVariationExistenceBySkus(): bool
  {
      if (empty($this->sku) || empty($this->sku_variation)) {
          return false;
      }

      try {
          $pdo = $this->connection->getConnection();

          $stmt = $pdo->prepare("SELECT product_id FROM products WHERE SKU = :sku LIMIT 1");
          $stmt->execute([':sku' => $this->sku]);
          $product = $stmt->fetch(PDO::FETCH_ASSOC);
          if (!$product) {
              return false;
          }
          $productId = (int)$product['product_id'];

          $stmt = $pdo->prepare("SELECT variation_id FROM variations WHERE SKU = :vsku AND product_id = :pid LIMIT 1");
          $stmt->execute([':vsku' => $this->sku_variation, ':pid' => $productId]);
          $variation = $stmt->fetch(PDO::FETCH_ASSOC);

          return (bool)$variation;

      } catch (PDOException $e) {
          error_log('checkProductAndVariationExistenceBySkus error: ' . $e->getMessage());
          return false;
      }
  }

  public function getVariationDetailsBySkus(): array
  {
      // 0) Validaciones mínimas
      if (!$this->sku) {
          return ['success' => false, 'error' => 'Product SKU requerido'];
      }
      if (!$this->sku_variation) {
          return ['success' => false, 'error' => 'Variation SKU (sku_variation) requerido'];
      }

      try {
          $pdo = $this->connection->getConnection();

          // 1) Obtener product_id, name, SKU y group_id desde products por SKU de producto
          $stmt = $pdo->prepare("
              SELECT product_id, name AS product_name, SKU AS product_sku, group_id
              FROM products
              WHERE LOWER(SKU) = LOWER(:sku)
              LIMIT 1
          ");
          $stmt->execute([':sku' => $this->sku]);
          $prod = $stmt->fetch(PDO::FETCH_ASSOC);

          if (!$prod) {
              return ['success' => false, 'error' => 'Producto no encontrado por SKU'];
          }

          $productId   = (int)$prod['product_id'];
          $productName = $prod['product_name'];
          $productSku  = $prod['product_sku'];
          $groupId     = !empty($prod['group_id']) ? (int)$prod['group_id'] : null;

          // 2) Variación actual + datos del padre (name/sku) en una sola consulta
          $stmt = $pdo->prepare("
              SELECT
                v.*,
                v.variation_id,
                v.name,
                v.image,
                v.SKU,
                v.pdf_artwork,
                v.name_pdf_artwork,
                v.parent_id,
                v.type_id,
                vp.name AS parent_name,
                vp.SKU  AS parent_sku
              FROM variations v
              LEFT JOIN variations vp
                ON vp.variation_id = v.parent_id
              WHERE v.product_id = :pid
                AND LOWER(v.SKU) = LOWER(:vsku)
              LIMIT 1
          ");
          $stmt->execute([
              ':pid'  => $productId,
              ':vsku' => $this->sku_variation
          ]);
          $row = $stmt->fetch(PDO::FETCH_ASSOC);

          if (!$row) {
              return ['success' => false, 'error' => 'Variation SKU no pertenece al producto dado o no existe'];
          }

          // 3) Versión jerárquica CORREGIDA: Padre → Hijos → Nietos
          $stmt = $pdo->prepare("
              WITH RECURSIVE vtree AS (
                  -- Nivel 0: Raíz (parent_id IS NULL o = 0 o se referencia a sí misma)
                  SELECT
                      v.variation_id,
                      v.name,
                      v.SKU,
                      v.parent_id,
                      0 AS level,
                      CAST(v.variation_id AS CHAR(1000)) AS sort_path
                  FROM variations v
                  WHERE v.product_id = :pid
                      AND (v.parent_id IS NULL OR v.parent_id = 0 OR v.parent_id = v.variation_id)

                  UNION ALL

                  -- Niveles 1+: Hijos recursivos
                  SELECT
                      c.variation_id,
                      c.name,
                      c.SKU,
                      c.parent_id,
                      p.level + 1 AS level,
                      CONCAT(p.sort_path, '-', c.variation_id) AS sort_path
                  FROM variations c
                  INNER JOIN vtree p ON c.parent_id = p.variation_id
                  WHERE c.product_id = :pid
                      AND c.parent_id != c.variation_id  -- Evitar bucles infinitos
              )
              SELECT variation_id, name, SKU, parent_id, level
              FROM vtree
              ORDER BY sort_path ASC
          ");
          $stmt->execute([':pid' => $productId]);
          $variations = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
          // 4) Con product_id (vía group->category) traer type_variations asociados a la categoría del producto
          //    (si el producto no tiene group_id, devolverá lista vacía)
          $typeVariations = [];
          if ($groupId !== null) {
              $stmt = $pdo->prepare("
                  SELECT
                    tv.type_id,
                    tv.type_name,
                    tv.description,
                    tv.category_id
                  FROM products p
                  INNER JOIN `groups` g
                    ON g.group_id = p.group_id
                  INNER JOIN type_variations tv
                    ON tv.category_id = g.category_id
                  WHERE p.product_id = :pid
                  ORDER BY tv.type_name ASC
              ");
              $stmt->execute([':pid' => $productId]);
              $typeVariations = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
          }

          // 5) Respuesta final (sin json_encode)
          return [
              'success' => true,
              'product' => [
                  'product_id'   => $productId,
                  'product_name' => $productName,
                  'product_sku'  => $productSku,
                  'group_id'     => $groupId,
              ],
              'variations' => $variations,
              'current' => [
                  'variation_id'     => (int)$row['variation_id'],
                  'name'             => $row['name'],
                  'image'            => $row['image'] ?? null,
                  'sku'              => $row['SKU'],
                  'pdf_artwork'      => $row['pdf_artwork'] ?? null,
                  'name_pdf_artwork' => $row['name_pdf_artwork'] ?? null,
                  'delivery_time_days' => $row['delivery_time_days'] ?? null,
                  'delivery_price' => $row['delivery_price'] ?? null,
                  'delivery_price_type' => $row['delivery_price_type'] ?? null,
                  'parent_id'        => !empty($row['parent_id']) ? (int)$row['parent_id'] : null,

                  // ✅ NUEVO: type_id agregado al return
                  'type_id'          => !empty($row['type_id']) ? (int)$row['type_id'] : null,
              ],
              'parent' => [
                  'name' => $row['parent_name'] ?? null,
                  'sku'  => $row['parent_sku']  ?? null,
              ],
              'type_variations' => $typeVariations,
          ];

      } catch (PDOException $e) {
          error_log('getVariationDetailsBySkus: ' . $e->getMessage());
          return ['success' => false, 'error' => 'DB error'];
      }
  }


  public function createDefaultVariation(): array
  {
    if (empty($this->product_id) || $this->product_id <= 0) {
      return ['success' => false, 'error' => 'product_id required'];
    }

    try {
      $pdo = $this->connection->getConnection();

      $name = $this->name ?? 'Default';
      $sku  = $this->sku ?? null;
      $img  = $this->image ?? null;
      $pdf  = $this->pdf_artwork ?? null;

      // 1) Insertar la variación
      $stmt = $pdo->prepare("
        INSERT INTO variations (name, SKU, image, pdf_artwork, product_id)
        VALUES (:name, :sku, :image, :pdf, :pid)
      ");
      $stmt->execute([
        ':name'  => $name,
        ':sku'   => $sku,
        ':image' => $img,
        ':pdf'   => $pdf,
        ':pid'   => $this->product_id,
      ]);

      // 2) Obtener el ID de la variación recién creada
      $variationId = (int)$pdo->lastInsertId();

      // 3) Consultar la variación recién insertada
      $stmt = $pdo->prepare("
        SELECT
          variation_id,
          name,
          SKU,
          image,
          pdf_artwork,
          name_pdf_artwork,
          parent_id,
          product_id,
          type_id
        FROM variations
        WHERE variation_id = :variation_id
        LIMIT 1
      ");
      $stmt->execute([
        ':variation_id' => $variationId
      ]);

      $variation = $stmt->fetch(PDO::FETCH_ASSOC);

      // 4) Validar que sí se haya encontrado
      if (!$variation) {
        return ['success' => false, 'error' => 'Variation created but not found'];
      }

      // 5) Retornar todos los datos de la variación creada
      return [
        'success' => true,
        'variation' => $variation
      ];

    } catch (PDOException $e) {
      error_log('createDefaultVariation error (product_id '.$this->product_id.'): '.$e->getMessage());
      return ['success' => false, 'error' => 'DB error'];
    }
  }


  public function getTypeVariationsChildByVariationIdForDelete(): array
  {
    $parentVariationId = (int)($this->variation_id ?? 0);

    if ($parentVariationId <= 0) {
      return ['success' => false, 'error' => 'variation_id required'];
    }

    try {
      $pdo = $this->connection->getConnection();

      /* ============================================================================
        1) Capturar type_id del variation_id inicial
        - NO permitimos NULL en salida.
      ============================================================================ */
      $stmtType = $pdo->prepare("
        SELECT type_id
        FROM variations
        WHERE variation_id = :variation_id
        LIMIT 1
      ");
      $stmtType->execute([':variation_id' => $parentVariationId]);
      $typeId = $stmtType->fetchColumn(); // puede ser NULL

      // Si no hay type_id, no hay wrappers por type_id que borrar (y NO devolvemos NULL).
      if ($typeId === null || $typeId === '') {
        return [];
      }

      $typeId = (int)$typeId;            // normalizamos numérico
      $typeIdKey = (string)$typeId;      // key estable para el array

      /* ============================================================================
        2) Variations raíz de ese type_id (SIN NULL)
      ============================================================================ */
      $stmtVars = $pdo->prepare("
        SELECT variation_id
        FROM variations
        WHERE type_id = :type_id
      ");
      $stmtVars->execute([':type_id' => $typeId]);
      $variationIds = $stmtVars->fetchAll(PDO::FETCH_COLUMN);

      if (!is_array($variationIds) || count($variationIds) === 0) {
        $variationIds = [$parentVariationId];
      }

      /* ============================================================================
        3) CTE descendientes (SIN NULL en type_id)
        - Aquí armamos la lista de type_id a borrar (incluye el type_id inicial).
      ============================================================================ */
      $unique = []; // key(type_id string) => ['type_id'=>..., 'type_name'=>...]
      $cteSql = "
        WITH RECURSIVE descendants AS (
          SELECT v.variation_id, v.parent_id, v.type_id
          FROM variations v
          WHERE v.variation_id = :parent_id

          UNION ALL

          SELECT child.variation_id, child.parent_id, child.type_id
          FROM variations child
          INNER JOIN descendants d
            ON child.parent_id = d.variation_id
        )
        SELECT DISTINCT
          d.type_id,
          tv.type_name
        FROM descendants d
        LEFT JOIN type_variations tv
          ON tv.type_id = d.type_id
        WHERE d.type_id IS NOT NULL
        ORDER BY d.type_id ASC
      ";

      $stmtCTE = $pdo->prepare($cteSql);

      foreach ($variationIds as $vid) {
        $vid = (int)$vid;
        if ($vid <= 0) continue;

        $stmtCTE->execute([':parent_id' => $vid]);
        $rows = $stmtCTE->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as $r) {
          $tid = $r['type_id'] ?? null;
          if ($tid === null || $tid === '') continue;

          $tidKey = (string)$tid;
          $tname  = isset($r['type_name']) ? (string)$r['type_name'] : '';

          if (!isset($unique[$tidKey])) {
            $unique[$tidKey] = [
              'type_id'   => $tidKey,
              'type_name' => $tname,
            ];
          }
        }
      }

      /* ============================================================================
        4) ORDEN FINAL con REGLA NUEVA:
        ✅ El type_id de la variación inicial SIEMPRE primero en el array.
        - Luego, el resto se ordena ascendente como antes.
      ============================================================================ */

      $out = [];

      // 4.1) Poner primero el type_id inicial (si existe en unique)
      if (isset($unique[$typeIdKey])) {
        $out[] = $unique[$typeIdKey];
        unset($unique[$typeIdKey]); // lo quitamos para no duplicarlo en el resto
      } else {
        // Si por alguna razón no quedó en $unique, lo agregamos manualmente
        // (type_name quedará vacío si no tenemos join)
        $out[] = [
          'type_id' => $typeIdKey,
          'type_name' => '',
        ];
      }

      // 4.2) Ordenar el resto (asc numérico)
      $rest = array_values($unique);
      usort($rest, function ($a, $b) {
        return (int)$a['type_id'] <=> (int)$b['type_id'];
      });

      // 4.3) Unir: primero inicial + resto
      array_push($out, ...$rest);

      return $out;

    } catch (PDOException $e) {
      error_log('getTypeVariationsChildByVariationIdForDelete error: ' . $e->getMessage());
      return ['success' => false, 'error' => 'DB error'];
    }
  }
  // En tu modelo Variation

  public function updateVariationDetails(): bool
  {
      $targetSku = trim((string)($this->sku_variation ?? ''));
      if ($targetSku === '') {
          return false;
      }

      try {
          $pdo = $this->connection->getConnection();
          $pdo->beginTransaction();

          // 1) Resolve parent_id from parent SKU (if provided)
          $stmt = $pdo->prepare("
              SELECT variation_id
              FROM variations
              WHERE SKU = :parentSku
              LIMIT 1
          ");
          $stmt->execute([':parentSku' => (string)($this->sku_parent_variation ?? '')]);
          $parentId = $stmt->fetch(\PDO::FETCH_COLUMN);

          // 2) Fallback: find "default" parent within the same product
          if ($parentId === false) {
              $stmt = $pdo->prepare("
                  SELECT product_id
                  FROM variations
                  WHERE SKU = :sku
                  LIMIT 1
              ");
              $stmt->execute([':sku' => $targetSku]);
              $pid = $stmt->fetch(\PDO::FETCH_COLUMN);

              if ($pid === false) {
                  $pdo->rollBack();
                  return false;
              }

              $stmt = $pdo->prepare("
                  SELECT variation_id
                  FROM variations
                  WHERE product_id = :pid
                    AND LOWER(name) LIKE :like
                  ORDER BY variation_id ASC
                  LIMIT 1
              ");
              $stmt->execute([
                  ':pid'  => (int)$pid,
                  ':like' => '%default%',
              ]);
              $parentId = $stmt->fetch(\PDO::FETCH_COLUMN);

              if ($parentId === false) {
                  $pdo->rollBack();
                  return false;
              }

              $parentId = (int)$parentId;
          } else {
              $parentId = (int)$parentId;
          }

          $currentStatement = $pdo->prepare('SELECT * FROM variations WHERE SKU=? LIMIT 1');
          $currentStatement->execute([$targetSku]);
          $currentDelivery = $currentStatement->fetch(PDO::FETCH_ASSOC);
          $optionsJson = DeliveryOptions::updateFirst($currentDelivery['delivery_options'] ?? null, $this->delivery_time_days, $this->delivery_price, $this->delivery_price_type);
          if ($optionsJson !== null) {
              $first = json_decode($optionsJson, true)[0] ?? [];
              $this->delivery_time_days = $first['days'] ?? null;
              $this->delivery_price = $first['value'] ?? null;
              $this->delivery_price_type = $first['type'] ?? null;
          }
          // 3) Build UPDATE dynamically based on attach flags
          $set = [
              'name = :name',
              'type_id = :type_id',
              'name_pdf_artwork = :name_pdf_artwork',
              'parent_id = :parent_id',
              'delivery_time_days = :delivery_time_days',
              'delivery_price = :delivery_price',
              'delivery_price_type = :delivery_price_type',
          ];

          if ((int)$this->isAttachAnImage === 1) {
              $set[] = 'image = :image';
          }
          if ((int)$this->isAttachAPDF === 1) {
              $set[] = 'pdf_artwork = :pdf_artwork';
          }

          if ($optionsJson !== null) $set[] = 'delivery_options = :delivery_options';
          $sql = "
              UPDATE variations
                 SET " . implode(",\n                   ", $set) . "
               WHERE SKU = :sku
               LIMIT 1
          ";

          $stmt = $pdo->prepare($sql);

          if ($optionsJson !== null) $stmt->bindValue(':delivery_options', $optionsJson, PDO::PARAM_STR);
          $stmt->bindValue(':delivery_time_days', $this->delivery_time_days, $this->delivery_time_days === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
          $stmt->bindValue(':delivery_price', $this->delivery_price, $this->delivery_price === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
          $stmt->bindValue(':delivery_price_type', $this->delivery_price_type, $this->delivery_price_type === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
          // Bind common fields
          $stmt->bindValue(':name', (string)($this->name ?? ''), \PDO::PARAM_STR);

          // type_id can be NULL
          if ($this->type_id === null) {
              $stmt->bindValue(':type_id', null, \PDO::PARAM_NULL);
          } else {
              $stmt->bindValue(':type_id', (int)$this->type_id, \PDO::PARAM_INT);
          }

          $stmt->bindValue(':name_pdf_artwork', (string)($this->name_pdf_artwork ?? ''), \PDO::PARAM_STR);
          $stmt->bindValue(':parent_id', $parentId, \PDO::PARAM_INT);
          $stmt->bindValue(':sku', $targetSku, \PDO::PARAM_STR);

          // Bind optional file paths only if included in SET
          if ((int)$this->isAttachAnImage === 1) {
              $stmt->bindValue(':image', (string)($this->image ?? ''), \PDO::PARAM_STR);
          }
          if ((int)$this->isAttachAPDF === 1) {
              $stmt->bindValue(':pdf_artwork', (string)($this->pdf_artwork ?? ''), \PDO::PARAM_STR);
          }

          $ok = $stmt->execute();
          $pdo->commit();

          return $ok;
      } catch (\Throwable $e) {
          if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
          return false;
      }
  }
  public function updategroupNameBySkuVariation(): bool
  {

      // 1) SKU objetivo (la variación que vamos a actualizar)
      $targetSku = trim((string)($this->sku_variation ?? ''));
      if ($targetSku === '') {
          return false;
      }

  //    echo  json_encode($this->group_name );exit;

      try {
          $pdo = $this->connection->getConnection();
          $pdo->beginTransaction();

          // Ojo: `group` va entre backticks porque es palabra reservada
          $stmt = $pdo->prepare("
              UPDATE variations
                 SET `group` = :group_name
               WHERE SKU = :sku
               LIMIT 1
          ");


          // Usamos exactamente la propiedad que rellena setGroupName()
            $stmt->bindValue(':group_name', (string)($this->group_name ?? ''), \PDO::PARAM_STR);
            $stmt->bindValue(':sku',        $targetSku,                        \PDO::PARAM_STR);

            $ok = $stmt->execute();
            $pdo->commit();

            return $ok; // true aunque no cambie filas

        } catch (\PDOException $e) {
            if (isset($pdo)) {
                $pdo->rollBack();
            }
            // error_log('updategroupNameBySkuVariation error (sku '.$targetSku.'): '.$e->getMessage());
            return false;
        }
  }



  public function createEmptyVariationByProductSku(): array
  {
      // Requiere: $this->sku  (SKU del producto)  y  $this->sku_variation (SKU de la variación)
      $productSku   = isset($this->sku) ? trim((string)$this->sku) : '';
      $variationSku = isset($this->sku_variation) ? trim((string)$this->sku_variation) : '';

      if ($productSku === '') {
          return ['success' => false, 'error' => 'Product SKU requerido'];
      }
      if ($variationSku === '') {
          return ['success' => false, 'error' => 'Variation SKU requerido'];
      }

      try {
          $pdo = $this->connection->getConnection();

          // 1) Obtener product_id por SKU de producto
          $stmt = $pdo->prepare("
              SELECT product_id
              FROM products
              WHERE SKU = :sku
              LIMIT 1
          ");
          $stmt->execute([':sku' => $productSku]);
          $prod = $stmt->fetch(PDO::FETCH_ASSOC);

          if (!$prod) {
              return ['success' => false, 'error' => 'Producto no encontrado por SKU'];
          }

          $productId = (int)$prod['product_id'];

          // 2) Verificar si ya existe una variación con ese SKU (opcional pero recomendado)
          $stmt = $pdo->prepare("
              SELECT variation_id
              FROM variations
              WHERE SKU = :vsku
              LIMIT 1
          ");
          $stmt->execute([':vsku' => $variationSku]);
          if ($stmt->fetch(PDO::FETCH_ASSOC)) {
              return ['success' => false, 'error' => 'Variation SKU ya existe'];
          }

          // 3) Insertar nueva variación con campos vacíos y SKU de variación provisto
          $stmt = $pdo->prepare("
              INSERT INTO variations (name, SKU, image, pdf_artwork, parent_id, product_id)
              VALUES (:name, :sku_variation, :image, :pdf, :parent_id, :pid)
          ");
          $stmt->execute([
              ':name'          => null,              // vacío
              ':sku_variation' => $variationSku,     // SKU de la variación (provisto)
              ':image'         => null,              // vacío
              ':pdf'           => null,              // vacío
              ':parent_id'     => null,              // sin padre por defecto
              ':pid'           => $productId,
          ]);

          $variationId = (int)$pdo->lastInsertId();

          return [
              'success'        => true,
              'product_id'     => $productId,
              'variation_id'   => $variationId,
              'sku_variation'  => $variationSku,
              'name'           => null,
              'image'          => null,
              'pdf_artwork'    => null,
              'parent_id'      => null,
          ];

      } catch (PDOException $e) {
          error_log('createEmptyVariationByProductSku: '.$e->getMessage());
          return ['success' => false, 'error' => 'DB error'];
      }
  }


  public function getVariationsIdBySKUProduct(): array
  {
    if (!$this->sku) {
      return ['success' => false, 'error' => 'Product SKU requerido'];
    }

    try {
      $pdo = $this->connection->getConnection();

      // 1) Obtener product_id por SKU del producto
      $stmt = $pdo->prepare("
        SELECT product_id
        FROM products
        WHERE SKU = :sku
        LIMIT 1
      ");
      $stmt->execute([':sku' => $this->sku]);
      $pid = (int)$stmt->fetchColumn();

      if (!$pid) {
        return ['success' => false, 'error' => 'Producto no encontrado por SKU'];
      }

      // 2) Obtener el variation_id de la variación 'Default'
      $stmt = $pdo->prepare("
        SELECT variation_id
        FROM variations
        WHERE product_id = :pid
          AND name = 'Default'
        LIMIT 1
      ");
      $stmt->execute([':pid' => $pid]);
      $defaultVariationId = (int)$stmt->fetchColumn();

      if (!$defaultVariationId) {
        return ['success' => false, 'error' => "No se encontró la variación 'Default' para este producto"];
      }

      return [
        'success' => true,
        'default_variation_id' => $defaultVariationId
      ];

    } catch (PDOException $e) {
      error_log('getVariationsIdBySKUProduct: ' . $e->getMessage());
      return ['success' => false, 'error' => 'DB error'];
    }
  }

  public function getSKUDefaultVariation(): array
  {
    $productSku = trim((string)($this->sku ?? ''));
    if ($productSku === '') {
      return ['success' => false, 'error' => 'Product SKU requerido'];
    }

    try {
      $pdo = $this->connection->getConnection();

      // 1) Obtener product_id por SKU del producto
      $stmt = $pdo->prepare("
        SELECT product_id
        FROM products
        WHERE SKU IS NOT NULL
          AND LOWER(SKU) = LOWER(:sku)
        LIMIT 1
      ");
      $stmt->execute([':sku' => $productSku]);
      $pid = (int)$stmt->fetchColumn();

      if ($pid <= 0) {
        return ['success' => false, 'error' => 'Producto no encontrado por SKU'];
      }

      // 2) Buscar la variación 'Default' y devolver su SKU
      $stmt = $pdo->prepare("
        SELECT v.SKU
        FROM variations v
        WHERE v.product_id = :pid
          AND v.name IS NOT NULL
          AND LOWER(v.name) = 'default'
        ORDER BY v.variation_id ASC
        LIMIT 1
      ");
      $stmt->execute([':pid' => $pid]);
      $defaultSku = $stmt->fetchColumn();

      $defaultSku = trim((string)($defaultSku ?? ''));
      if ($defaultSku === '') {
        return ['success' => false, 'error' => "No se encontró la variación 'Default' para este producto"];
      }

      return [
        'success' => true,
        'sku_default_variation' => $defaultSku,
        'product_id' => $pid
      ];

    } catch (\PDOException $e) {
      error_log('getSKUDefaultVariation: ' . $e->getMessage());
      return ['success' => false, 'error' => 'DB error'];
    }
  }
  /* =========================================================
     Delete variation
  ========================================================= */

  public function deleteVariation(): array
  {
      $validation = $this->validateVariationSkuForDeletion();

      if (!$validation['success']) {
          return $validation;
      }

      $targetSku = $validation['sku'];
      $pdo = null;

      try {
          $pdo = $this->connection->getConnection();

          $pdo->beginTransaction();

          /*
           * 1. Find the main variation ID using its SKU.
           */
          $variationId = $this->getVariationIdBySku(
              $pdo,
              $targetSku
          );

          if ($variationId <= 0) {
              $pdo->rollBack();

              return [
                  'success' => false,
                  'error' => 'Variation not found'
              ];
          }

          /*
           * 2. Prevent the main Default variation
           * from being deleted.
           */
          $defaultProtection = $this->protectDefaultVariation(
              $pdo,
              $variationId
          );

          if (!$defaultProtection['success']) {
              $pdo->rollBack();

              return $defaultProtection;
          }

          /*
           * Get the product SKU and the Default variation SKU
           * before deleting any information.
           */
          $skuInformation = $this->getProductAndDefaultVariationSkus(
              $pdo,
              $variationId
          );

          if (!$skuInformation['success']) {
              $pdo->rollBack();

              return $skuInformation;
          }

          $skuProduct = $skuInformation['sku_product'];

          $skuDefaultVariation =
              $skuInformation['sku_default_variation'];

          /*
           * 3. Find all child variations and descendants.
           *
           * They are returned from the deepest variation
           * to the closest child.
           */
          $childVariationIds = $this->getChildVariationIds(
              $pdo,
              $variationId
          );

          /*
           * 4. Prevent any child variation named Default
           * from being deleted.
           */
          foreach ($childVariationIds as $childVariationId) {
              $childDefaultProtection = $this->protectDefaultVariation(
                  $pdo,
                  $childVariationId
              );

              if (!$childDefaultProtection['success']) {
                  $pdo->rollBack();

                  return $childDefaultProtection;
              }
          }



          /*
           * 5. Create one array containing the main variation
           * and every child variation.
           */
          $allVariationIds = array_merge(
              [$variationId],
              $childVariationIds
          );

          /*
           * 6. Check whether any variation is being used
           * in job_details.
           *
           * job_details uses ON DELETE RESTRICT.
           */
          $jobDetailsValidation = $this->validateJobDetailsBeforeDeletion(
              $pdo,
              $allVariationIds
          );

          if (!$jobDetailsValidation['success']) {
              $pdo->rollBack();

              return $jobDetailsValidation;
          }

          /*
           * 7. Delete the related information belonging
           * to each child variation.
           */
          foreach ($childVariationIds as $childVariationId) {
              $this->deleteItemsByVariationId(
                  $pdo,
                  $childVariationId
              );

              $this->deletePromotionsByVariationId(
                  $pdo,
                  $childVariationId
              );

              $this->deleteImagesByVariationId(
                  $pdo,
                  $childVariationId
              );

              $this->deletePricesByVariationId(
                  $pdo,
                  $childVariationId
              );
          }

          /*
           * 8. Delete all child variations.
           */
          $deletedChildVariations = $this->deleteChildVariations(
              $pdo,
              $childVariationIds
          );

          /*
           * 9. Delete the related information belonging
           * to the main variation.
           */
          $deletedMainItems = $this->deleteItemsByVariationId(
              $pdo,
              $variationId
          );

          $deletedMainPromotions = $this->deletePromotionsByVariationId(
              $pdo,
              $variationId
          );

          $deletedMainImages = $this->deleteImagesByVariationId(
              $pdo,
              $variationId
          );

          $deletedMainPrices = $this->deletePricesByVariationId(
              $pdo,
              $variationId
          );

          /*
           * 10. Finally, delete the main variation.
           */
          $stmt = $pdo->prepare("
              DELETE FROM variations
              WHERE variation_id = :variation_id
              LIMIT 1
          ");

          $stmt->execute([
              ':variation_id' => $variationId
          ]);

          $deletedMainVariation = $stmt->rowCount();

          if ($deletedMainVariation !== 1) {
              $pdo->rollBack();

              return [
                  'success' => false,
                  'error' => 'The main variation could not be deleted'
              ];
          }

          $pdo->commit();

          return [
              'success' => true,
              'message' => 'The variation was deleted successfully',
              'variation_id' => $variationId,
              'sku_variation_deleted' => $targetSku,
              'sku_product' => $skuProduct,
              'sku_default_variation' => $skuDefaultVariation,
              'deleted' => [
                  'child_variations' => $deletedChildVariations,
                  'main_variation' => $deletedMainVariation,
                  'main_items' => $deletedMainItems,
                  'main_promotions' => $deletedMainPromotions,
                  'main_images' => $deletedMainImages,
                  'main_prices' => $deletedMainPrices
              ]
          ];
      } catch (Throwable $error) {
          if (
              $pdo instanceof PDO &&
              $pdo->inTransaction()
          ) {
              $pdo->rollBack();
          }

          error_log(
              'deleteVariation error for SKU ' .
              $targetSku .
              ': ' .
              $error->getMessage()
          );

          return [
              'success' => false,
              'error' => 'Database error while deleting the variation'
          ];
      }
  }


  /* =========================================================
     Get product SKU and Default variation SKU
  ========================================================= */

  private function getProductAndDefaultVariationSkus(
      PDO $pdo,
      int $variationId
  ): array {
      $stmt = $pdo->prepare("
          SELECT
              products.SKU AS sku_product,
              default_variation.SKU AS sku_default_variation
          FROM variations AS selected_variation

          INNER JOIN products
              ON products.product_id = selected_variation.product_id

          LEFT JOIN variations AS default_variation
              ON default_variation.product_id = selected_variation.product_id
              AND LOWER(TRIM(default_variation.name)) = 'default'

          WHERE selected_variation.variation_id = :variation_id

          LIMIT 1
      ");

      $stmt->execute([
          ':variation_id' => $variationId
      ]);

      $result = $stmt->fetch(
          PDO::FETCH_ASSOC
      );

      if (!$result) {
          return [
              'success' => false,
              'error' => 'Product information could not be found'
          ];
      }

      return [
          'success' => true,
          'sku_product' => trim(
              (string)($result['sku_product'] ?? '')
          ),
          'sku_default_variation' => trim(
              (string)($result['sku_default_variation'] ?? '')
          )
      ];
  }

  /* =========================================================
     Validate variation SKU
  ========================================================= */

  private function validateVariationSkuForDeletion(): array
  {
      $targetSku = trim(
          (string)($this->sku_variation ?? '')
      );

      if ($targetSku === '') {
          return [
              'success' => false,
              'error' => 'Variation SKU required'
          ];
      }

      /*
       * The variations.SKU column is VARCHAR(100).
       */
      if (mb_strlen($targetSku) > 100) {
          return [
              'success' => false,
              'error' => 'Invalid variation SKU'
          ];
      }

      return [
          'success' => true,
          'sku' => $targetSku
      ];
  }

  /* =========================================================
     Find variation ID by SKU
  ========================================================= */

  private function getVariationIdBySku(
      PDO $pdo,
      string $targetSku
  ): int {
      $stmt = $pdo->prepare("
          SELECT variation_id
          FROM variations
          WHERE LOWER(SKU) = LOWER(:sku)
          LIMIT 1
      ");

      $stmt->execute([
          ':sku' => $targetSku
      ]);

      $variationId = $stmt->fetchColumn();

      if ($variationId === false) {
          return 0;
      }

      return (int)$variationId;
  }

  /* =========================================================
     Protect Default variation
  ========================================================= */

  private function protectDefaultVariation(
      PDO $pdo,
      int $variationId
  ): array {
      $stmt = $pdo->prepare("
          SELECT name
          FROM variations
          WHERE variation_id = :variation_id
          LIMIT 1
      ");

      $stmt->execute([
          ':variation_id' => $variationId
      ]);

      $variationName = $stmt->fetchColumn();

      if ($variationName === false) {
          return [
              'success' => false,
              'error' => 'Variation not found'
          ];
      }

      $variationName = trim(
          (string)$variationName
      );

      if (mb_strtolower($variationName) === 'default') {
          return [
              'success' => false,
              'error' => 'The Default variation cannot be deleted'
          ];
      }

      return [
          'success' => true
      ];
  }

  /* =========================================================
     Find child and descendant variation IDs
  ========================================================= */

  private function getChildVariationIds(
      PDO $pdo,
      int $parentVariationId
  ): array {
      $stmt = $pdo->prepare("
          WITH RECURSIVE variation_tree AS (
              SELECT
                  variation_id,
                  parent_id,
                  1 AS variation_level
              FROM variations
              WHERE parent_id = :parent_variation_id

              UNION ALL

              SELECT
                  child.variation_id,
                  child.parent_id,
                  parent.variation_level + 1
              FROM variations AS child

              INNER JOIN variation_tree AS parent
                  ON child.parent_id = parent.variation_id
          )

          SELECT variation_id
          FROM variation_tree
          ORDER BY variation_level DESC
      ");

      $stmt->execute([
          ':parent_variation_id' => $parentVariationId
      ]);

      $variationIds = $stmt->fetchAll(
          PDO::FETCH_COLUMN
      );

      if (!$variationIds) {
          return [];
      }

      return array_map(
          'intval',
          $variationIds
      );
  }

  /* =========================================================
     Validate job details
  ========================================================= */

  private function validateJobDetailsBeforeDeletion(
      PDO $pdo,
      array $variationIds
  ): array {
      if (empty($variationIds)) {
          return [
              'success' => true
          ];
      }

      $placeholders = implode(
          ',',
          array_fill(0, count($variationIds), '?')
      );

      $stmt = $pdo->prepare("
          SELECT
              variation_id,
              COUNT(*) AS total_jobs
          FROM job_details
          WHERE variation_id IN ($placeholders)
          GROUP BY variation_id
      ");

      $stmt->execute(
          array_map('intval', $variationIds)
      );

      $jobDetails = $stmt->fetchAll(
          PDO::FETCH_ASSOC
      );

      if (!empty($jobDetails)) {
          $usedVariationIds = array_map(
              'intval',
              array_column($jobDetails, 'variation_id')
          );

          return [
              'success' => false,
              'error' => 'The variation cannot be deleted because it is being used in one or more jobs',
              'variation_ids_in_use' => $usedVariationIds
          ];
      }

      return [
          'success' => true
      ];
  }

  /* =========================================================
     Delete items by variation ID
  ========================================================= */

  private function deleteItemsByVariationId(
      PDO $pdo,
      int $variationId
  ): int {
      $stmt = $pdo->prepare("
          DELETE FROM items
          WHERE variation_id = :variation_id
      ");

      $stmt->execute([
          ':variation_id' => $variationId
      ]);

      return $stmt->rowCount();
  }

  /* =========================================================
     Delete promotions by variation ID
  ========================================================= */

  private function deletePromotionsByVariationId(
      PDO $pdo,
      int $variationId
  ): int {
      $stmt = $pdo->prepare("
          DELETE FROM variation_promotions
          WHERE variation_id = :variation_id
      ");

      $stmt->execute([
          ':variation_id' => $variationId
      ]);

      return $stmt->rowCount();
  }

  /* =========================================================
     Delete images by variation ID
  ========================================================= */

  private function deleteImagesByVariationId(
      PDO $pdo,
      int $variationId
  ): int {
      $stmt = $pdo->prepare("
          DELETE FROM images
          WHERE variation_id = :variation_id
      ");

      $stmt->execute([
          ':variation_id' => $variationId
      ]);

      return $stmt->rowCount();
  }

  /* =========================================================
     Delete prices by variation ID
  ========================================================= */

  private function deletePricesByVariationId(
      PDO $pdo,
      int $variationId
  ): int {
      $stmt = $pdo->prepare("
          DELETE FROM prices
          WHERE variation_id = :variation_id
      ");

      $stmt->execute([
          ':variation_id' => $variationId
      ]);

      return $stmt->rowCount();
  }

  /* =========================================================
     Delete child variations
  ========================================================= */

  private function deleteChildVariations(
      PDO $pdo,
      array $variationIds
  ): int {
      if (empty($variationIds)) {
          return 0;
      }

      $deletedVariations = 0;

      $stmt = $pdo->prepare("
          DELETE FROM variations
          WHERE variation_id = :variation_id
          LIMIT 1
      ");

      /*
       * The IDs arrive ordered from the deepest descendant
       * to the closest child.
       */
      foreach ($variationIds as $variationId) {
          $stmt->execute([
              ':variation_id' => (int)$variationId
          ]);

          $deletedVariations += $stmt->rowCount();
      }

      return $deletedVariations;
  }

}


?>
