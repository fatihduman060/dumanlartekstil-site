<?php

require_once __DIR__ . '/magaza-satis-lib.php';
require_once __DIR__ . '/magaza-odeme-dagilim-lib.php';

function pos_store_credit_ensure(): void
{
    $pdo = db();
    $pdo->exec("CREATE TABLE IF NOT EXISTS store_credit_people (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        full_name TEXT NOT NULL,
        search_name TEXT NOT NULL UNIQUE,
        notes TEXT,
        is_active INTEGER NOT NULL DEFAULT 1,
        created_by INTEGER,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL,
        FOREIGN KEY(created_by) REFERENCES users(id) ON DELETE SET NULL
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS store_credit_entries (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        person_id INTEGER NOT NULL,
        entry_type TEXT NOT NULL,
        amount REAL NOT NULL DEFAULT 0,
        entry_date TEXT NOT NULL,
        payment_method TEXT,
        daily_breakdown_id INTEGER,
        source_token TEXT,
        description TEXT,
        is_cancelled INTEGER NOT NULL DEFAULT 0,
        cancelled_at TEXT,
        cancelled_by INTEGER,
        cancel_reason TEXT,
        created_by INTEGER,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL,
        FOREIGN KEY(person_id) REFERENCES store_credit_people(id) ON DELETE RESTRICT,
        FOREIGN KEY(created_by) REFERENCES users(id) ON DELETE SET NULL
    )");
    ensure_column($pdo, 'store_credit_entries', 'payment_method', 'TEXT');
    ensure_column($pdo, 'store_credit_entries', 'daily_breakdown_id', 'INTEGER');
    ensure_column($pdo, 'store_credit_entries', 'source_token', 'TEXT');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_store_credit_person_date ON store_credit_entries(person_id,entry_date)');
    $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_store_credit_source_token ON store_credit_entries(source_token) WHERE source_token IS NOT NULL AND TRIM(source_token)<>''");
}

function pos_credit_people(): array
{
    pos_store_credit_ensure();
    return db()->query("SELECT id, full_name FROM store_credit_people WHERE is_active=1 ORDER BY full_name ASC")->fetchAll() ?: [];
}

function pos_credit_people_with_balance(): array
{
    pos_store_credit_ensure();
    $sql = "SELECT p.id,p.full_name,
        COALESCE(SUM(CASE
            WHEN COALESCE(e.is_cancelled,0)=0 AND e.entry_type='debt' THEN e.amount
            WHEN COALESCE(e.is_cancelled,0)=0 AND e.entry_type IN ('payment','return') THEN -e.amount
            ELSE 0 END),0) AS balance
        FROM store_credit_people p
        LEFT JOIN store_credit_entries e ON e.person_id=p.id
        WHERE p.is_active=1
        GROUP BY p.id,p.full_name
        HAVING COALESCE(SUM(CASE
            WHEN COALESCE(e.is_cancelled,0)=0 AND e.entry_type='debt' THEN e.amount
            WHEN COALESCE(e.is_cancelled,0)=0 AND e.entry_type IN ('payment','return') THEN -e.amount
            ELSE 0 END),0) > 0.004
        ORDER BY p.full_name ASC";
    return db()->query($sql)->fetchAll() ?: [];
}

function pos_credit_person(int $personId): ?array
{
    if ($personId <= 0) return null;
    pos_store_credit_ensure();
    $stmt = db()->prepare("SELECT id, full_name FROM store_credit_people WHERE id=? AND is_active=1 LIMIT 1");
    $stmt->execute([$personId]);
    return $stmt->fetch() ?: null;
}

function pos_credit_person_with_balance(int $personId): ?array
{
    if ($personId <= 0) return null;
    pos_store_credit_ensure();
    $stmt = db()->prepare("SELECT p.id,p.full_name,
        COALESCE(SUM(CASE
            WHEN COALESCE(e.is_cancelled,0)=0 AND e.entry_type='debt' THEN e.amount
            WHEN COALESCE(e.is_cancelled,0)=0 AND e.entry_type IN ('payment','return') THEN -e.amount
            ELSE 0 END),0) AS balance
        FROM store_credit_people p
        LEFT JOIN store_credit_entries e ON e.person_id=p.id
        WHERE p.id=? AND p.is_active=1
        GROUP BY p.id,p.full_name
        LIMIT 1");
    $stmt->execute([$personId]);
    return $stmt->fetch() ?: null;
}

function pos_credit_collections_on_date(string $date): array
{
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if (!$parsed || $parsed->format('Y-m-d') !== $date) {
        throw new InvalidArgumentException('Geçerli bir tahsilat tarihi seçin.');
    }
    pos_store_credit_ensure();
    $stmt = db()->prepare("SELECT e.id,e.person_id,e.amount,e.payment_method,e.entry_date,e.created_at,p.full_name,
            COALESCE(NULLIF(TRIM(u.display_name),''),u.username) AS collected_by
        FROM store_credit_entries e
        JOIN store_credit_people p ON p.id=e.person_id
        LEFT JOIN users u ON u.id=e.created_by
        WHERE e.entry_type='payment'
          AND e.entry_date=?
          AND COALESCE(e.is_cancelled,0)=0
          AND e.payment_method IN ('cash','card')
        ORDER BY e.created_at DESC,e.id DESC");
    $stmt->execute([$date]);
    $entries = $stmt->fetchAll() ?: [];
    $cash = 0.0;
    $card = 0.0;
    foreach ($entries as &$entry) {
        $entry['id'] = (int)$entry['id'];
        $entry['person_id'] = (int)$entry['person_id'];
        $entry['amount'] = round((float)$entry['amount'], 2);
        if (($entry['payment_method'] ?? '') === 'cash') $cash += $entry['amount'];
        if (($entry['payment_method'] ?? '') === 'card') $card += $entry['amount'];
    }
    unset($entry);
    return [
        'cash'=>round($cash, 2),
        'card'=>round($card, 2),
        'total'=>round($cash + $card, 2),
        'count'=>count($entries),
        'entries'=>$entries,
    ];
}

function pos_mark_old_offer_products(): void
{
    $pdo = db();
    $migrationKey = 'migration_pos_offer_product_source_v1';
    if (setting_get($migrationKey, '0') === '1') return;

    $offerProductsExist = (bool)$pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='offer_products' LIMIT 1")->fetchColumn();
    if ($offerProductsExist) {
        // Eski sistem teklif ürünlerini POS'a otomatik kopyalıyordu. Yalnızca otomatik
        // oluştuğu güvenle anlaşılabilen kayıtları ayır; satış geçmişini silme.
        $pdo->exec("UPDATE pos_products
            SET product_source='offer_import', updated_at=COALESCE(updated_at, datetime('now'))
            WHERE COALESCE(created_by,0)=0
              AND COALESCE(product_source,'pos')='pos'
              AND EXISTS (
                  SELECT 1 FROM offer_products op
                  WHERE TRIM(COALESCE(op.barcode,''))=TRIM(COALESCE(pos_products.barcode,''))
                    AND TRIM(COALESCE(op.name,''))=TRIM(COALESCE(pos_products.name,''))
                    AND ABS(COALESCE(op.default_unit_price,0)-COALESCE(pos_products.sale_price,0))<0.01
              )");
    }
    setting_set($migrationKey, '1');
}

function pos_db_ensure(): void
{
    $pdo = db();
    pos_store_credit_ensure();
    $pdo->exec("CREATE TABLE IF NOT EXISTS pos_products (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        barcode TEXT NOT NULL UNIQUE,
        name TEXT NOT NULL,
        unit TEXT NOT NULL DEFAULT 'Adet',
        sale_price REAL NOT NULL DEFAULT 0,
        vat_rate REAL NOT NULL DEFAULT 10,
        stock_quantity REAL NOT NULL DEFAULT 0,
        track_stock INTEGER NOT NULL DEFAULT 1,
        is_active INTEGER NOT NULL DEFAULT 1,
        created_by INTEGER,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL
    )");
    ensure_column($pdo, 'pos_products', 'variant_name', 'TEXT');
    ensure_column($pdo, 'pos_products', 'product_source', "TEXT NOT NULL DEFAULT 'pos'");
    // barcode eski UNIQUE iç anahtar olarak korunur. Gerçekte okutulan barkod
    // scan_barcode alanındadır ve paket varyantları arasında ortak olabilir.
    ensure_column($pdo, 'pos_products', 'scan_barcode', 'TEXT');
    $pdo->exec("UPDATE pos_products SET scan_barcode=barcode WHERE scan_barcode IS NULL OR TRIM(scan_barcode)=''");
    $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_pos_products_barcode ON pos_products(barcode)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_pos_products_scan_barcode ON pos_products(scan_barcode)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_pos_products_name ON pos_products(name)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_pos_products_source ON pos_products(product_source,is_active)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS pos_product_barcodes (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        product_id INTEGER NOT NULL,
        barcode TEXT NOT NULL UNIQUE,
        created_by INTEGER,
        created_at TEXT NOT NULL,
        FOREIGN KEY(product_id) REFERENCES pos_products(id) ON DELETE CASCADE,
        FOREIGN KEY(created_by) REFERENCES users(id) ON DELETE SET NULL
    )");
    $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_pos_product_barcodes_barcode ON pos_product_barcodes(barcode)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_pos_product_barcodes_product ON pos_product_barcodes(product_id)");

    $pdo->exec("CREATE TABLE IF NOT EXISTS pos_sales (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        receipt_no TEXT UNIQUE,
        sale_date TEXT NOT NULL,
        sale_time TEXT NOT NULL,
        customer_name TEXT,
        cari_id INTEGER,
        credit_person_id INTEGER,
        payment_method TEXT NOT NULL,
        cash_amount REAL NOT NULL DEFAULT 0,
        card_amount REAL NOT NULL DEFAULT 0,
        credit_amount REAL NOT NULL DEFAULT 0,
        subtotal REAL NOT NULL DEFAULT 0,
        discount_amount REAL NOT NULL DEFAULT 0,
        vat_amount REAL NOT NULL DEFAULT 0,
        grand_total REAL NOT NULL DEFAULT 0,
        note TEXT,
        cari_movement_id INTEGER,
        credit_entry_id INTEGER,
        source_token TEXT,
        sale_type TEXT NOT NULL DEFAULT 'sale',
        is_cancelled INTEGER NOT NULL DEFAULT 0,
        cancelled_at TEXT,
        cancelled_by INTEGER,
        cancel_reason TEXT,
        created_by INTEGER,
        created_at TEXT NOT NULL,
        FOREIGN KEY(cari_id) REFERENCES cariler(id) ON DELETE SET NULL,
        FOREIGN KEY(credit_person_id) REFERENCES store_credit_people(id) ON DELETE SET NULL,
        FOREIGN KEY(created_by) REFERENCES users(id) ON DELETE SET NULL
    )");
    ensure_column($pdo, 'pos_sales', 'credit_person_id', 'INTEGER');
    ensure_column($pdo, 'pos_sales', 'credit_entry_id', 'INTEGER');
    ensure_column($pdo, 'pos_sales', 'cash_amount', 'REAL NOT NULL DEFAULT 0');
    ensure_column($pdo, 'pos_sales', 'card_amount', 'REAL NOT NULL DEFAULT 0');
    ensure_column($pdo, 'pos_sales', 'credit_amount', 'REAL NOT NULL DEFAULT 0');
    ensure_column($pdo, 'pos_sales', 'source_token', 'TEXT');
    ensure_column($pdo, 'pos_sales', 'cancelled_at', 'TEXT');
    ensure_column($pdo, 'pos_sales', 'cancelled_by', 'INTEGER');
    ensure_column($pdo, 'pos_sales', 'cancel_reason', 'TEXT');
    ensure_column($pdo, 'pos_sales', 'sale_type', "TEXT NOT NULL DEFAULT 'sale'");
    $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_pos_sales_source_token ON pos_sales(source_token) WHERE source_token IS NOT NULL AND TRIM(source_token)<>''");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_pos_sales_date ON pos_sales(sale_date, id)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_pos_sales_credit_person ON pos_sales(credit_person_id)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_pos_sales_credit_entry ON pos_sales(credit_entry_id)");

    $pdo->exec("CREATE TABLE IF NOT EXISTS pos_sale_items (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        sale_id INTEGER NOT NULL,
        product_id INTEGER NOT NULL,
        barcode TEXT NOT NULL,
        product_name TEXT NOT NULL,
        quantity REAL NOT NULL DEFAULT 0,
        unit_price REAL NOT NULL DEFAULT 0,
        vat_rate REAL NOT NULL DEFAULT 0,
        line_total REAL NOT NULL DEFAULT 0,
        exchange_role TEXT,
        FOREIGN KEY(sale_id) REFERENCES pos_sales(id) ON DELETE CASCADE,
        FOREIGN KEY(product_id) REFERENCES pos_products(id) ON DELETE RESTRICT
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_pos_sale_items_sale ON pos_sale_items(sale_id)");
    ensure_column($pdo, 'pos_sale_items', 'exchange_role', 'TEXT');

    // ÖNEMLİ: offer_products artık pos_products içine aktarılmaz.
    // Barkodlu Satış kendi ürün havuzunu kullanır.
    pos_mark_old_offer_products();
}

function pos_products_with_barcodes(array $products): array
{
    if (!$products) return [];
    $ids = array_map(static function ($product) { return (int)$product['id']; }, $products);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = db()->prepare("SELECT product_id,barcode FROM pos_product_barcodes WHERE product_id IN (" . $placeholders . ") ORDER BY id ASC");
    $stmt->execute($ids);
    $aliases = [];
    foreach ($stmt->fetchAll() ?: [] as $row) {
        $aliases[(int)$row['product_id']][] = (string)$row['barcode'];
    }
    foreach ($products as &$product) {
        $extra = $aliases[(int)$product['id']] ?? [];
        $storageBarcode = (string)($product['barcode'] ?? '');
        $scanBarcode = trim((string)($product['scan_barcode'] ?? ''));
        if ($scanBarcode === '') $scanBarcode = $storageBarcode;
        $product['storage_barcode'] = $storageBarcode;
        $product['barcode'] = $scanBarcode;
        $product['extra_barcodes'] = implode("\n", $extra);
        $product['barcodes'] = array_values(array_unique(array_merge([$scanBarcode], $extra)));
        $product['barcode_count'] = count($product['barcodes']);
    }
    unset($product);
    return $products;
}

function pos_products(string $query = ''): array
{
    pos_db_ensure();
    $query = trim($query);
    if ($query === '') {
        $products = db()->query("SELECT * FROM pos_products WHERE is_active=1 AND COALESCE(product_source,'pos')='pos' ORDER BY name ASC, COALESCE(variant_name,'') ASC LIMIT 300")->fetchAll() ?: [];
        return pos_products_with_barcodes($products);
    }
    $suffix = '%' . $query;
    // EAN barkodlarında en sondaki karakter kontrol hanesidir. Artikel numarası
    // kontrol hanesinin hemen önündeyse kullanıcı yalnız artikeli yazarak da bulabilsin.
    $eanArticle = '%' . $query . '_';
    $stmt = db()->prepare("SELECT * FROM pos_products p WHERE p.is_active=1 AND COALESCE(p.product_source,'pos')='pos' AND (COALESCE(NULLIF(p.scan_barcode,''),p.barcode)=? OR EXISTS (SELECT 1 FROM pos_product_barcodes pb WHERE pb.product_id=p.id AND pb.barcode=?) OR COALESCE(NULLIF(p.scan_barcode,''),p.barcode) LIKE ? OR EXISTS (SELECT 1 FROM pos_product_barcodes pb WHERE pb.product_id=p.id AND pb.barcode LIKE ?) OR COALESCE(NULLIF(p.scan_barcode,''),p.barcode) LIKE ? OR EXISTS (SELECT 1 FROM pos_product_barcodes pb WHERE pb.product_id=p.id AND pb.barcode LIKE ?) OR p.name LIKE ? OR COALESCE(p.variant_name,'') LIKE ?) ORDER BY CASE WHEN COALESCE(NULLIF(p.scan_barcode,''),p.barcode)=? OR EXISTS (SELECT 1 FROM pos_product_barcodes pb2 WHERE pb2.product_id=p.id AND pb2.barcode=?) THEN 0 WHEN COALESCE(NULLIF(p.scan_barcode,''),p.barcode) LIKE ? OR EXISTS (SELECT 1 FROM pos_product_barcodes pb3 WHERE pb3.product_id=p.id AND pb3.barcode LIKE ?) THEN 1 WHEN COALESCE(NULLIF(p.scan_barcode,''),p.barcode) LIKE ? OR EXISTS (SELECT 1 FROM pos_product_barcodes pb4 WHERE pb4.product_id=p.id AND pb4.barcode LIKE ?) THEN 2 ELSE 3 END, p.name ASC, COALESCE(p.variant_name,'') ASC LIMIT 50");
    $stmt->execute([$query, $query, $suffix, $suffix, $eanArticle, $eanArticle, '%' . $query . '%', '%' . $query . '%', $query, $query, $suffix, $suffix, $eanArticle, $eanArticle]);
    $products = pos_products_with_barcodes($stmt->fetchAll() ?: []);
    $queryLength = strlen($query);
    foreach ($products as &$product) {
        $product['matched_barcode'] = (string)$product['barcode'];
        foreach ($product['barcodes'] as $candidate) {
            $isExactOrSuffix = $candidate === $query || substr($candidate, -$queryLength) === $query;
            $isEanArticle = strlen($candidate) > $queryLength
                && substr($candidate, -($queryLength + 1), $queryLength) === $query;
            if ($isExactOrSuffix || $isEanArticle) {
                $product['matched_barcode'] = $candidate;
                break;
            }
        }
    }
    unset($product);
    return $products;
}

function pos_product_by_barcode(string $barcode): ?array
{
    pos_db_ensure();
    $barcode = preg_replace('/\s+/', '', trim($barcode));
    $stmt = db()->prepare("SELECT * FROM pos_products p WHERE p.is_active=1 AND COALESCE(p.product_source,'pos')='pos' AND (COALESCE(NULLIF(p.scan_barcode,''),p.barcode)=? OR EXISTS (SELECT 1 FROM pos_product_barcodes pb WHERE pb.product_id=p.id AND pb.barcode=?)) ORDER BY p.id ASC");
    $stmt->execute([$barcode, $barcode]);
    $products = pos_products_with_barcodes($stmt->fetchAll() ?: []);
    // Aynı barkod birden fazla varyanta aitse tek ürünü rastgele seçme;
    // çağıran taraf products aramasıyla varyant listesini gösterecek.
    return count($products) === 1 ? $products[0] : null;
}

function pos_normalize_extra_barcodes(string $raw, string $primaryBarcode): array
{
    $parts = preg_split('/[\r\n,;]+/', $raw) ?: [];
    $barcodes = [];
    foreach ($parts as $part) {
        $value = preg_replace('/\s+/', '', trim((string)$part));
        if ($value === '' || $value === $primaryBarcode) continue;
        $barcodes[$value] = $value;
    }
    return array_values($barcodes);
}

function pos_primary_barcode_usage(string $barcode, int $productId = 0): array
{
    $stmt = db()->prepare("SELECT id,name,variant_name FROM pos_products
        WHERE id<>? AND is_active=1 AND COALESCE(product_source,'pos')='pos'
          AND COALESCE(NULLIF(scan_barcode,''),barcode)=?
        ORDER BY id ASC");
    $stmt->execute([$productId, $barcode]);
    return $stmt->fetchAll() ?: [];
}

function pos_assert_extra_barcodes_available(array $barcodes, int $productId): void
{
    $pdo = db();
    $primaryStmt = $pdo->prepare("SELECT id,name,variant_name FROM pos_products WHERE id<>? AND is_active=1 AND COALESCE(product_source,'pos')='pos' AND COALESCE(NULLIF(scan_barcode,''),barcode)=? LIMIT 1");
    $aliasStmt = $pdo->prepare("SELECT p.id,p.name,p.variant_name FROM pos_product_barcodes pb JOIN pos_products p ON p.id=pb.product_id WHERE pb.barcode=? AND p.id<>? LIMIT 1");
    foreach ($barcodes as $barcode) {
        $primaryStmt->execute([$productId, $barcode]);
        $conflict = $primaryStmt->fetch();
        $usage = 'ana barkod';
        if (!$conflict) {
            $aliasStmt->execute([$barcode, $productId]);
            $conflict = $aliasStmt->fetch();
            $usage = 'ek barkod';
        }
        if ($conflict) {
            $productName = trim((string)$conflict['name']);
            $variant = trim((string)($conflict['variant_name'] ?? ''));
            if ($variant !== '') $productName .= ' - ' . $variant;
            throw new RuntimeException(
                'Ek barkod daha önce kullanıldı. ' . $barcode
                . ' barkodu “' . $productName . '” ürününde ' . $usage . ' olarak kullanılıyor.'
            );
        }
    }
}

function pos_storage_barcode_for_new(string $scanBarcode, string $name, string $variant): string
{
    $stmt = db()->prepare("SELECT 1 FROM pos_products WHERE barcode=? LIMIT 1");
    $stmt->execute([$scanBarcode]);
    if (!$stmt->fetchColumn()) return $scanBarcode;

    $identity = mb_strtolower(trim((string)(preg_replace('/\s+/u', ' ', $name . '|' . $variant) ?: ($name . '|' . $variant))), 'UTF-8');
    $base = $scanBarcode . '~v~' . substr(hash('sha256', $identity), 0, 12);
    $candidate = $base;
    $suffix = 1;
    while (true) {
        $stmt->execute([$candidate]);
        if (!$stmt->fetchColumn()) return $candidate;
        $candidate = $base . '-' . $suffix++;
    }
}

function pos_inventory_report(): array
{
    pos_db_ensure();
    $stmt = db()->query("SELECT p.*,
        COALESCE(SUM(CASE WHEN s.is_cancelled=0 THEN i.quantity ELSE 0 END),0) AS sold_quantity,
        COALESCE(SUM(CASE WHEN s.is_cancelled=0 AND s.sale_date>=date('now','-29 days') THEN i.quantity ELSE 0 END),0) AS sold_last_30_days
        FROM pos_products p
        LEFT JOIN pos_sale_items i ON i.product_id=p.id
        LEFT JOIN pos_sales s ON s.id=i.sale_id
        WHERE p.is_active=1 AND COALESCE(p.product_source,'pos')='pos'
        GROUP BY p.id
        ORDER BY sold_quantity DESC,p.name ASC,COALESCE(p.variant_name,'') ASC");
    $products = pos_products_with_barcodes($stmt->fetchAll() ?: []);
    foreach ($products as &$product) {
        $currentStock = (float)$product['stock_quantity'];
        $sold = (float)$product['sold_quantity'];
        // Başlangıç ve sonradan elle girilen stoklar ayrı hareket tablosunda tutulmadığı
        // için toplam giriş, mevcut stok + iptal edilmemiş satışlar olarak hesaplanır.
        $product['received_quantity'] = $currentStock + $sold;
    }
    unset($product);
    return $products;
}

function pos_receipt_no(int $saleId, string $saleDate): string
{
    return 'POS-' . str_replace('-', '', $saleDate) . '-' . str_pad((string)$saleId, 6, '0', STR_PAD_LEFT);
}

function pos_daily_totals_delta(string $saleDate, float $grossDelta, float $cashDelta, float $cardDelta, float $creditDelta, ?int $userId): void
{
    magaza_satis_tablosunu_hazirla();
    magaza_odeme_dagilim_tablosunu_hazirla();
    $pdo = db();
    $now = now();

    $stmt = $pdo->prepare("SELECT * FROM store_daily_sales WHERE sale_date=? LIMIT 1");
    $stmt->execute([$saleDate]);
    $daily = $stmt->fetch();
    $vatRate = 10.0;
    if ($daily) {
        $gross = round((float)$daily['gross_amount'] + $grossDelta, 2);
        $vatRate = (float)($daily['vat_rate'] ?? 10);
        $subtotal = round($gross / (1 + ($vatRate / 100)), 2);
        $vat = round($gross - $subtotal, 2);
        $pdo->prepare("UPDATE store_daily_sales SET gross_amount=?, subtotal=?, vat_amount=?, note=?, updated_by=?, updated_at=? WHERE id=?")
            ->execute([$gross, $subtotal, $vat, 'Barkodlu satışlar dahil', $userId, $now, (int)$daily['id']]);
    } else {
        $gross = round($grossDelta, 2);
        $subtotal = round($gross / 1.10, 2);
        $vat = round($gross - $subtotal, 2);
        $pdo->prepare("INSERT INTO store_daily_sales (sale_date,gross_amount,vat_rate,subtotal,vat_amount,note,created_by,created_at,updated_by,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)")
            ->execute([$saleDate, $gross, $vatRate, $subtotal, $vat, 'Barkodlu satış', $userId, $now, $userId, $now]);
    }

    $stmt = $pdo->prepare("SELECT * FROM store_daily_payment_breakdown WHERE sale_date=? LIMIT 1");
    $stmt->execute([$saleDate]);
    $payment = $stmt->fetch();
    if ($payment) {
        $cash = round((float)$payment['cash_amount'] + $cashDelta, 2);
        $card = round((float)$payment['card_amount'] + $cardDelta, 2);
        $manualCredit = round((float)$payment['manual_credit_amount'] + $creditDelta, 2);
        $personnelCredit = magaza_odeme_dagilim_personel_veresiye_toplami($saleDate);
        $credit = round($manualCredit + $personnelCredit, 2);
        $total = magaza_odeme_dagilim_gunluk_toplam($cash, $card, $credit);
        $pdo->prepare("UPDATE store_daily_payment_breakdown SET cash_amount=?,card_amount=?,manual_credit_amount=?,credit_amount=?,daily_total=?,updated_by=?,updated_at=? WHERE id=?")
            ->execute([$cash, $card, $manualCredit, $credit, $total, $userId, $now, (int)$payment['id']]);
        $paymentId = (int)$payment['id'];
    } else {
        $personnelCredit = magaza_odeme_dagilim_personel_veresiye_toplami($saleDate);
        $credit = round($creditDelta + $personnelCredit, 2);
        $total = magaza_odeme_dagilim_gunluk_toplam($cashDelta, $cardDelta, $credit);
        $pdo->prepare("INSERT INTO store_daily_payment_breakdown (sale_date,cash_amount,card_amount,credit_amount,manual_credit_amount,daily_total,created_by,created_at,updated_by,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)")
            ->execute([$saleDate, $cashDelta, $cardDelta, $credit, $creditDelta, $total, $userId, $now, $userId, $now]);
        $paymentId = (int)$pdo->lastInsertId();
    }
    magaza_odeme_dagilim_hareketlerini_senkronla($paymentId);
}

function pos_sale_payment_amounts(array $sale): array
{
    $grandTotal = round(max(0, (float)($sale['grand_total'] ?? 0)), 2);
    $cash = round(max(0, (float)($sale['cash_amount'] ?? 0)), 2);
    $card = round(max(0, (float)($sale['card_amount'] ?? 0)), 2);
    $credit = round(max(0, (float)($sale['credit_amount'] ?? 0)), 2);
    $storedTotal = round($cash + $card + $credit, 2);

    if ($storedTotal <= 0.004 && $grandTotal > 0) {
        $method = (string)($sale['payment_method'] ?? '');
        if ($method === 'cash' || $method === 'transfer') $cash = $grandTotal;
        elseif ($method === 'card') $card = $grandTotal;
        elseif ($method === 'credit') $credit = $grandTotal;
    }

    return ['cash'=>$cash, 'card'=>$card, 'credit'=>$credit];
}

function pos_sale(int $id): ?array
{
    pos_db_ensure();
    $stmt = db()->prepare("SELECT s.*, c.name AS cari_name, p.full_name AS credit_person_name, u.display_name AS user_name
        FROM pos_sales s
        LEFT JOIN cariler c ON c.id=s.cari_id
        LEFT JOIN store_credit_people p ON p.id=s.credit_person_id
        LEFT JOIN users u ON u.id=s.created_by
        WHERE s.id=? LIMIT 1");
    $stmt->execute([$id]);
    $sale = $stmt->fetch();
    if (!$sale) return null;
    $stmt = db()->prepare("SELECT * FROM pos_sale_items WHERE sale_id=? ORDER BY id ASC");
    $stmt->execute([$id]);
    $sale['items'] = $stmt->fetchAll() ?: [];
    $paymentAmounts = pos_sale_payment_amounts($sale);
    $sale['cash_amount'] = $paymentAmounts['cash'];
    $sale['card_amount'] = $paymentAmounts['card'];
    $sale['credit_amount'] = $paymentAmounts['credit'];
    return $sale;
}

function pos_can_delete_sales(): bool
{
    $user = current_user();
    if (!$user) return false;
    $username = mb_strtolower(trim((string)($user['username'] ?? '')), 'UTF-8');
    $displayName = mb_strtolower(preg_replace('/\s+/u', ' ', trim((string)($user['display_name'] ?? ''))), 'UTF-8');
    return $displayName === 'fatih duman'
        || in_array($username, ['fatih', 'fatihduman', 'fatih.duman', 'fatihduman060'], true);
}

function pos_recent_sales(): array
{
    return pos_sales_on_date(date('Y-m-d'));
}

/** All non-cancelled receipts for one calendar day, without the recent-list cap. */
function pos_sales_on_date(string $date): array
{
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if (!$parsed || $parsed->format('Y-m-d') !== $date) {
        throw new InvalidArgumentException('Geçerli bir satış tarihi seçin.');
    }
    pos_db_ensure();
    $stmt = db()->prepare("SELECT s.*, c.name AS cari_name, p.full_name AS credit_person_name
        FROM pos_sales s
        LEFT JOIN cariler c ON c.id=s.cari_id
        LEFT JOIN store_credit_people p ON p.id=s.credit_person_id
        WHERE s.is_cancelled=0 AND s.sale_date=?
        ORDER BY s.sale_time DESC,s.id DESC");
    $stmt->execute([$date]);
    $sales = $stmt->fetchAll() ?: [];
    $creditSaleIds = [];
    foreach ($sales as &$sale) {
        $paymentAmounts = pos_sale_payment_amounts($sale);
        $sale['cash_amount'] = $paymentAmounts['cash'];
        $sale['card_amount'] = $paymentAmounts['card'];
        $sale['credit_amount'] = $paymentAmounts['credit'];
        if ($paymentAmounts['credit'] > 0.004) $creditSaleIds[] = (int)$sale['id'];
    }
    unset($sale);
    if ($creditSaleIds) {
        $itemsBySale = [];
        foreach (array_chunk($creditSaleIds, 500) as $ids) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $itemsStmt = db()->prepare("SELECT sale_id,barcode,product_name,quantity,unit_price,line_total FROM pos_sale_items WHERE sale_id IN ($placeholders) ORDER BY id ASC");
            $itemsStmt->execute($ids);
            foreach ($itemsStmt->fetchAll() ?: [] as $item) $itemsBySale[(int)$item['sale_id']][] = $item;
        }
        foreach ($sales as &$sale) {
            if ((float)$sale['credit_amount'] > 0.004) $sale['items'] = $itemsBySale[(int)$sale['id']] ?? [];
        }
        unset($sale);
    }
    return $sales;
}

/** Restricted history: sale date for receipts, event date for cart removals. */
function pos_history_audit(string $action, string $date): array
{
    if (!pos_can_delete_sales()) throw new RuntimeException('Bu kayıtları yalnızca Fatih kullanıcısı görebilir.');
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if (!$parsed || $parsed->format('Y-m-d') !== $date) throw new InvalidArgumentException('Geçerli bir tarih seçin.');
    pos_db_ensure();
    if ($action === 'cancelled_sales') {
        $stmt = db()->prepare("SELECT s.*, u.display_name AS user_name,
            a.username AS cancelled_by, a.created_at AS cancelled_at
            FROM pos_sales s LEFT JOIN users u ON u.id=s.created_by
            LEFT JOIN audit_logs a ON a.id=(SELECT MAX(al.id) FROM audit_logs al
                WHERE al.entity_type='pos_sale' AND al.entity_id=s.id AND al.action='silindi')
            WHERE s.is_cancelled=1 AND s.sale_date=? ORDER BY s.sale_time DESC,s.id DESC");
        $stmt->execute([$date]);
        $sales = $stmt->fetchAll() ?: [];
        $items = db()->prepare("SELECT i.* FROM pos_sale_items i JOIN pos_sales s ON s.id=i.sale_id
            WHERE s.is_cancelled=1 AND s.sale_date=? ORDER BY i.id ASC");
        $items->execute([$date]);
        $bySale = [];
        foreach ($items->fetchAll() ?: [] as $item) $bySale[(int)$item['sale_id']][] = $item;
        foreach ($sales as &$sale) {
            $sale['items'] = $bySale[(int)$sale['id']] ?? [];
            $paymentAmounts = pos_sale_payment_amounts($sale);
            $sale['cash_amount'] = $paymentAmounts['cash'];
            $sale['card_amount'] = $paymentAmounts['card'];
            $sale['credit_amount'] = $paymentAmounts['credit'];
        }
        unset($sale);
        return $sales;
    }
    if ($action === 'discounted_sales') {
        $stmt = db()->prepare("SELECT s.*, u.display_name AS user_name
            FROM pos_sales s LEFT JOIN users u ON u.id=s.created_by
            WHERE s.is_cancelled=0 AND s.sale_date=? AND s.discount_amount>0.004
                AND COALESCE(s.sale_type,'sale')='sale'
            ORDER BY s.sale_time DESC,s.id DESC");
        $stmt->execute([$date]);
        $sales = $stmt->fetchAll() ?: [];
        if (!$sales) return [];
        $items = db()->prepare("SELECT i.* FROM pos_sale_items i JOIN pos_sales s ON s.id=i.sale_id
            WHERE s.is_cancelled=0 AND s.sale_date=? AND s.discount_amount>0.004
                AND COALESCE(s.sale_type,'sale')='sale' ORDER BY i.id ASC");
        $items->execute([$date]);
        $bySale = [];
        foreach ($items->fetchAll() ?: [] as $item) $bySale[(int)$item['sale_id']][] = $item;
        foreach ($sales as &$sale) $sale['items'] = $bySale[(int)$sale['id']] ?? [];
        unset($sale);
        return $sales;
    }
    if ($action !== 'removed_cart_items') throw new InvalidArgumentException('Geçersiz geçmiş işlemi.');
    $stmt = db()->prepare("SELECT id,username,action,created_at,new_value FROM audit_logs
        WHERE entity_type='pos_cart' AND action IN ('urun_cikarildi','sepet_temizlendi')
        AND created_at>=? AND created_at<? ORDER BY created_at DESC,id DESC");
    $stmt->execute([$date . ' 00:00:00', $parsed->modify('+1 day')->format('Y-m-d') . ' 00:00:00']);
    $events = $stmt->fetchAll() ?: [];
    foreach ($events as &$event) {
        $data = json_decode((string)$event['new_value'], true);
        $event['removal_reason'] = (string)($data['removal_reason'] ?? '');
        $event['event_source'] = (string)($data['event_source'] ?? '');
        $event['exchange_role'] = (string)($data['exchange_role'] ?? '');
        $event['items'] = is_array($data['items'] ?? null) ? $data['items'] : [];
        $event['items_total'] = array_sum(array_map(static function ($item) { return (float)($item['line_total'] ?? 0); }, $event['items']));
        unset($event['new_value']);
    }
    unset($event);
    return $events;
}

function pos_live_ensure(): void
{
    $pdo = db();
    $pdo->exec("CREATE TABLE IF NOT EXISTS pos_live_carts (
        user_id INTEGER NOT NULL, terminal_id TEXT NOT NULL, snapshot TEXT NOT NULL,
        updated_at INTEGER NOT NULL, PRIMARY KEY(user_id,terminal_id))");
    $pdo->exec("CREATE TABLE IF NOT EXISTS pos_abandoned_carts (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        terminal_id TEXT NOT NULL,
        cart_id TEXT,
        snapshot TEXT NOT NULL,
        last_seen_at INTEGER NOT NULL,
        abandoned_at TEXT NOT NULL,
        reason TEXT NOT NULL DEFAULT 'stale',
        email_pending INTEGER NOT NULL DEFAULT 0,
        email_claimed_at INTEGER,
        email_sent_at TEXT,
        UNIQUE(user_id,terminal_id,last_seen_at),
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE RESTRICT
    )");
    ensure_column($pdo, 'pos_abandoned_carts', 'cart_id', 'TEXT');
    ensure_column($pdo, 'pos_abandoned_carts', 'reason', "TEXT NOT NULL DEFAULT 'stale'");
    ensure_column($pdo, 'pos_abandoned_carts', 'email_pending', 'INTEGER NOT NULL DEFAULT 0');
    ensure_column($pdo, 'pos_abandoned_carts', 'email_claimed_at', 'INTEGER');
    ensure_column($pdo, 'pos_abandoned_carts', 'email_sent_at', 'TEXT');
    $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_pos_abandoned_cart_id ON pos_abandoned_carts(user_id,cart_id) WHERE cart_id IS NOT NULL AND cart_id<>''");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_pos_abandoned_carts_date ON pos_abandoned_carts(abandoned_at,id)");
    if (setting_get('pos_exit_mail_on_pagehide_migrated') !== '1') {
        // Önceki sürümün henüz gönderilmemiş deneme mailleri yeni kuralla gönderilmesin.
        $pdo->exec("UPDATE pos_abandoned_carts SET email_pending=0,email_claimed_at=NULL
            WHERE reason='close_attempt' AND email_sent_at IS NULL");
        setting_set('pos_exit_mail_on_pagehide_migrated', '1');
    }
}

function pos_abandoned_alert_recipient(): string
{
    $email = trim((string)setting_get('pos_abandoned_alert_email', ''));
    return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
}

function pos_abandoned_send_mail(string $recipient, string $subject, string $body): bool
{
    if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) return false;
    $sender = 'muhasebe@dumanlartekstil.com.tr';
    $headers = "From: Bitke Muhasebe <{$sender}>\r\nContent-Type: text/plain; charset=UTF-8\r\nMIME-Version: 1.0";
    if (function_exists('mail')) {
        try {
            if (@mail($recipient, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers, '-f' . $sender)) return true;
        } catch (Throwable $e) {
            error_log('Bitke PHP mail çağrısı başarısız: ' . $e->getMessage());
        }
    }

    // Bazı hosting paketleri web PHP'sinde mail() işlevini kapatır; yerel posta sunucusunu kullan.
    $error = '';
    $socket = @stream_socket_client('tcp://127.0.0.1:25', $errno, $error, 5);
    if ($socket === false) throw new RuntimeException('Yerel posta sunucusuna bağlanılamadı: ' . $error);
    stream_set_timeout($socket, 5);
    $expect = static function (array $allowed) use ($socket): void {
        for ($i = 0; $i < 20; $i++) {
            $line = fgets($socket, 2048);
            if ($line === false) throw new RuntimeException('Yerel posta sunucusu yanıt vermedi.');
            if (preg_match('/^(\d{3}) /', $line, $match)) {
                if (!in_array((int)$match[1], $allowed, true)) {
                    throw new RuntimeException('Yerel posta sunucusu işlemi reddetti (SMTP ' . $match[1] . ').');
                }
                return;
            }
        }
        throw new RuntimeException('Yerel posta sunucusunun yanıtı tamamlanmadı.');
    };
    $write = static function (string $data) use ($socket): void {
        while ($data !== '') {
            $written = fwrite($socket, $data);
            if ($written === false || $written === 0) throw new RuntimeException('Yerel posta sunucusuna veri gönderilemedi.');
            $data = substr($data, $written);
        }
    };
    try {
        $expect([220]);
        $write("EHLO bitke.com.tr\r\n"); $expect([250]);
        $write("MAIL FROM:<{$sender}>\r\n"); $expect([250]);
        $write("RCPT TO:<{$recipient}>\r\n"); $expect([250, 251]);
        $write("DATA\r\n"); $expect([354]);
        $message = 'Date: ' . date(DATE_RFC2822) . "\r\n"
            . "From: {$sender}\r\nTo: {$recipient}\r\n"
            . 'Subject: =?UTF-8?B?' . base64_encode($subject) . "?=\r\n"
            . 'Message-ID: <' . bin2hex(random_bytes(16)) . '@dumanlartekstil.com.tr>' . "\r\n"
            . "X-Sender: {$sender}\r\n"
            . "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($body), 76, "\r\n") . ".\r\n";
        $write($message); $expect([250]);
        $write("QUIT\r\n");
        return true;
    } finally {
        fclose($socket);
    }
}

function pos_process_abandoned_alerts(int $limit = 3): void
{
    $recipient = pos_abandoned_alert_recipient();
    if ($recipient === '') return;
    $pdo = db();
    $retryBefore = time() - 300;
    $stmt = $pdo->prepare("SELECT a.id,a.terminal_id,a.snapshot,a.abandoned_at,a.reason,u.display_name,u.username
        FROM pos_abandoned_carts a JOIN users u ON u.id=a.user_id
        WHERE a.email_pending=1 AND a.email_sent_at IS NULL
          AND (a.email_claimed_at IS NULL OR a.email_claimed_at<?)
        ORDER BY a.id ASC LIMIT ?");
    $stmt->bindValue(1, $retryBefore, PDO::PARAM_INT);
    $stmt->bindValue(2, max(1, min($limit, 10)), PDO::PARAM_INT);
    $stmt->execute();
    $claim = $pdo->prepare("UPDATE pos_abandoned_carts SET email_claimed_at=? WHERE id=? AND email_pending=1
        AND email_sent_at IS NULL AND (email_claimed_at IS NULL OR email_claimed_at<?)");
    $sent = $pdo->prepare("UPDATE pos_abandoned_carts SET email_sent_at=? WHERE id=? AND email_sent_at IS NULL");
    foreach ($stmt->fetchAll() ?: [] as $row) {
        $claimedAt = time();
        $claim->execute([$claimedAt,(int)$row['id'],$claimedAt-300]);
        if ($claim->rowCount() !== 1) continue;
        $snapshot = json_decode((string)$row['snapshot'], true);
        $items = is_array($snapshot['items'] ?? null) ? $snapshot['items'] : [];
        $lines = [];
        foreach ($items as $item) {
            $lines[] = '- ' . trim((string)($item['name'] ?? 'Ürün')) . ' | '
                . (float)($item['quantity'] ?? 0) . ' adet | '
                . number_format((float)($item['line_total'] ?? 0), 2, ',', '.') . ' TL';
        }
        $subject = 'Terk edilen sepet #' . (int)$row['id'];
        $body = "Bitke Muhasebe - Terk Edilen Sepet\n\n"
            . 'İlk kayıt: ' . (string)$row['abandoned_at'] . "\n"
            . 'Mağaza kullanıcısı: ' . ((string)$row['display_name'] ?: (string)$row['username']) . "\n"
            . 'Kasa: ' . substr((string)$row['terminal_id'], 0, 8) . "\n"
            . 'Neden: ' . ($row['reason'] === 'page_exit' ? 'Sepet açıkken sayfadan çıkıldı' : 'Bağlantı 5 dakika kesildi') . "\n"
            . (!empty($snapshot['left_at']) ? 'Çıkış: ' . (string)$snapshot['left_at'] . "\n" : '')
            . 'Toplam: ' . number_format((float)($snapshot['grand_total'] ?? 0), 2, ',', '.') . " TL\n\n"
            . "Ürünler:\n" . implode("\n", $lines) . "\n\n"
            . "Kaydı görmek için Bitke Muhasebe > Barkodlu Satış > Terk Edilen Sepetler bölümünü açın.\n"
            . "https://bitke.com.tr/muhasebe/barkod-satis.php\n";
        try {
            if (pos_abandoned_send_mail($recipient, $subject, $body)) {
                $sent->execute([date('Y-m-d H:i:s'),(int)$row['id']]);
            } else {
                error_log('Bitke terk edilen sepet maili gönderilemedi: #' . (int)$row['id']);
            }
        } catch (Throwable $e) {
            error_log('Bitke terk edilen sepet mail hatası: #' . (int)$row['id'] . ' ' . $e->getMessage());
        }
    }
}

function pos_archive_stale_live_carts(int $staleSeconds = 300, ?int $excludeUserId = null, ?string $excludeTerminalId = null): void
{
    pos_live_ensure();
    $pdo = db();
    $cutoff = time() - max(60, $staleSeconds);
    $stmt = $pdo->prepare("SELECT user_id,terminal_id,snapshot,updated_at FROM pos_live_carts WHERE updated_at<? ORDER BY updated_at ASC");
    $stmt->execute([$cutoff]);
    $mailPending = pos_abandoned_alert_recipient() !== '' ? 1 : 0;
    $insert = $pdo->prepare("INSERT OR IGNORE INTO pos_abandoned_carts(user_id,terminal_id,cart_id,snapshot,last_seen_at,abandoned_at,reason,email_pending) VALUES(?,?,?,?,?,?,'stale',?)");
    $promoteAttempt = $pdo->prepare("UPDATE pos_abandoned_carts SET snapshot=?,last_seen_at=?,reason='stale_after_attempt',email_pending=?
        WHERE user_id=? AND cart_id=? AND reason='close_attempt' AND email_sent_at IS NULL");
    $delete = $pdo->prepare("DELETE FROM pos_live_carts WHERE user_id=? AND terminal_id=? AND updated_at=?");
    foreach ($stmt->fetchAll() ?: [] as $row) {
        if ($excludeUserId !== null && $excludeTerminalId !== null
            && (int)$row['user_id'] === $excludeUserId
            && hash_equals((string)$row['terminal_id'], $excludeTerminalId)) {
            continue;
        }
        $snapshot = json_decode((string)$row['snapshot'], true);
        $items = is_array($snapshot['items'] ?? null) ? $snapshot['items'] : [];
        $state = (string)($snapshot['state'] ?? 'open');
        if ($state === 'open' && $items) {
            $insert->execute([
                (int)$row['user_id'],
                (string)$row['terminal_id'],
                (string)($snapshot['cart_id'] ?? '') ?: null,
                (string)$row['snapshot'],
                (int)$row['updated_at'],
                date('Y-m-d H:i:s', (int)$row['updated_at'] + max(60, $staleSeconds)),
                $mailPending,
            ]);
            if (!empty($snapshot['cart_id'])) {
                $promoteAttempt->execute([(string)$row['snapshot'],(int)$row['updated_at'],$mailPending,(int)$row['user_id'],(string)$snapshot['cart_id']]);
            }
        }
        // updated_at eşleşmesi, aynı kasa bu sırada yeniden bağlandıysa yeni kaydın silinmesini engeller.
        $delete->execute([(int)$row['user_id'], (string)$row['terminal_id'], (int)$row['updated_at']]);
    }
    try { pos_process_abandoned_alerts(); }
    catch (Throwable $e) { error_log('Bitke terk edilen sepet mail kuyruğu: ' . $e->getMessage()); }
}

function pos_abandoned_carts(string $date): array
{
    if (!pos_can_delete_sales()) throw new RuntimeException('Terk edilen sepetleri yalnızca Fatih görebilir.');
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if (!$parsed || $parsed->format('Y-m-d') !== $date) throw new InvalidArgumentException('Geçerli bir tarih seçin.');
    pos_archive_stale_live_carts();
    $stmt = db()->prepare("SELECT a.*,u.display_name,u.username
        FROM pos_abandoned_carts a
        JOIN users u ON u.id=a.user_id
        WHERE a.abandoned_at>=? AND a.abandoned_at<?
        ORDER BY a.abandoned_at DESC,a.id DESC");
    $stmt->execute([$date . ' 00:00:00', $parsed->modify('+1 day')->format('Y-m-d') . ' 00:00:00']);
    $rows = [];
    foreach ($stmt->fetchAll() ?: [] as $row) {
        $snapshot = json_decode((string)$row['snapshot'], true);
        if (!is_array($snapshot)) continue;
        $snapshot['id'] = (int)$row['id'];
        $snapshot['user_name'] = $row['display_name'] ?: $row['username'];
        $snapshot['terminal'] = substr((string)$row['terminal_id'], 0, 8);
        $snapshot['last_seen_at'] = date('d.m.Y H:i:s', (int)$row['last_seen_at']);
        $snapshot['abandoned_at'] = (string)$row['abandoned_at'];
        $snapshot['reason'] = (string)($row['reason'] ?? 'stale');
        if ((int)($row['email_pending'] ?? 0) === 1) {
            $snapshot['email_status'] = !empty($row['email_sent_at']) ? 'sent' : 'pending';
        }
        $rows[] = $snapshot;
    }
    return $rows;
}

function pos_live_clear_terminal(string $terminal, ?int $userId = null): void
{
    if (!preg_match('/^[a-f0-9-]{20,64}$/D', $terminal)) return;
    $userId = $userId ?: (int)(current_user()['id'] ?? 0);
    if ($userId <= 0) return;
    try {
        pos_live_ensure();
        db()->prepare("DELETE FROM pos_live_carts WHERE user_id=? AND terminal_id=?")->execute([$userId,$terminal]);
    } catch (Throwable $e) {
        // Canlı sepet temizliği, tamamlanmış satışın sonucunu başarısız göstermemeli.
    }
}

function pos_cart_snapshot(array $input): array
{
    $raw = json_decode((string)($input['items_json'] ?? ''), true);
    if (!is_array($raw) || count($raw) > 500) throw new InvalidArgumentException('Geçersiz sepet.');
    $items = []; $subtotal = 0;
    $stmt = db()->prepare("SELECT id,name,variant_name,COALESCE(NULLIF(scan_barcode,''),barcode) AS barcode,sale_price FROM pos_products WHERE id=?");
    foreach ($raw as $item) {
        $quantity = (float)($item['quantity'] ?? 0);
        if (!is_finite($quantity) || $quantity <= 0 || $quantity > 1000000) throw new InvalidArgumentException('Geçersiz adet.');
        $stmt->execute([(int)($item['product_id'] ?? 0)]);
        $product = $stmt->fetch();
        if (!$product) continue;
        $line = round($quantity * (float)$product['sale_price'], 2);
        $subtotal += $line;
        $items[] = ['name'=>trim($product['name'] . ' ' . ($product['variant_name'] ?? '')),
            'barcode'=>$product['barcode'],'quantity'=>$quantity,'unit_price'=>(float)$product['sale_price'],'line_total'=>$line];
    }
    $discount = min($subtotal, max(0, (float)($input['discount_amount'] ?? 0)));
    $cartId = trim((string)($input['cart_id'] ?? ''));
    if ($cartId !== '' && !preg_match('/^[a-zA-Z0-9-]{20,100}$/D', $cartId)) throw new InvalidArgumentException('Geçersiz sepet kimliği.');
    $snapshot = ['items'=>$items,'subtotal'=>$subtotal,'discount_amount'=>$discount,'grand_total'=>round($subtotal-$discount,2),
        'state'=>!$items && ($input['state'] ?? '') === 'completed' ? 'completed' : 'open','cart_id'=>$cartId];
    return $snapshot;
}

function pos_cart_mark_abandoned(array $input): void
{
    $terminal = (string)($input['terminal_id'] ?? '');
    if (!preg_match('/^[a-f0-9-]{20,64}$/D', $terminal)) throw new InvalidArgumentException('Geçersiz kasa kimliği.');
    $snapshot = pos_cart_snapshot($input);
    if (!$snapshot['items'] || $snapshot['cart_id'] === '') throw new InvalidArgumentException('Terk edilen sepet bilgisi eksik.');
    $attempted = strtotime((string)($input['first_exit_attempt_at'] ?? ''));
    $now = time();
    if ($attempted === false || $attempted < $now - 90 * 86400 || $attempted > $now + 300) $attempted = $now;
    $pdo = db();
    pos_live_ensure();
    $userId = (int)(current_user()['id'] ?? 0);
    $exitEvent = (string)($input['exit_event'] ?? 'attempt');
    if (!in_array($exitEvent, ['attempt','left'], true)) throw new InvalidArgumentException('Geçersiz çıkış olayı.');
    $left = $exitEvent === 'left';
    if ($left) $snapshot['left_at'] = date('Y-m-d H:i:s');
    $encoded = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $mailPending = $left && pos_abandoned_alert_recipient() !== '' ? 1 : 0;
    $reason = $left ? 'page_exit' : 'close_attempt';
    $pdo->prepare("INSERT OR IGNORE INTO pos_abandoned_carts(user_id,terminal_id,cart_id,snapshot,last_seen_at,abandoned_at,reason,email_pending)
        VALUES(?,?,?,?,?,?,?,?)")
        ->execute([$userId,$terminal,$snapshot['cart_id'],$encoded,$attempted,date('Y-m-d H:i:s',$attempted),$reason,$mailPending]);
    // Eski bağlantı kaydı bu sepeti önce arşivlediyse ilk kapatma denemesine çevir.
    $pdo->prepare("UPDATE pos_abandoned_carts SET snapshot=?,abandoned_at=?,reason='close_attempt',email_pending=0,email_claimed_at=NULL
        WHERE user_id=? AND cart_id=? AND reason='stale' AND email_sent_at IS NULL AND ?=0")
        ->execute([$encoded,date('Y-m-d H:i:s',$attempted),$userId,$snapshot['cart_id'],$left ? 1 : 0]);
    // Çevrimdışı kalan ilk sekme daha geç haber verirse daha erken deneme saatini koru.
    $pdo->prepare("UPDATE pos_abandoned_carts SET snapshot=?,abandoned_at=?
        WHERE user_id=? AND cart_id=? AND reason='close_attempt' AND abandoned_at>?")
        ->execute([$encoded,date('Y-m-d H:i:s',$attempted),$userId,$snapshot['cart_id'],date('Y-m-d H:i:s',$attempted)]);
    if ($left) {
        $pdo->prepare("UPDATE pos_abandoned_carts SET snapshot=?,reason='page_exit',email_pending=?
            WHERE user_id=? AND cart_id=? AND reason IN ('close_attempt','stale','stale_after_attempt') AND email_sent_at IS NULL")
            ->execute([$encoded,$mailPending,$userId,$snapshot['cart_id']]);
        try { pos_process_abandoned_alerts(); }
        catch (Throwable $e) { error_log('Bitke terk edilen sepet mail kuyruğu: ' . $e->getMessage()); }
    }
}

function pos_live_save(array $input): void
{
    $terminal = (string)($input['terminal_id'] ?? '');
    if (!preg_match('/^[a-f0-9-]{20,64}$/D', $terminal)) throw new InvalidArgumentException('Geçersiz kasa kimliği.');
    $snapshot = pos_cart_snapshot($input);
    pos_live_ensure();
    $userId = (int)current_user()['id'];
    pos_archive_stale_live_carts(300, $userId, $terminal);
    db()->prepare("INSERT INTO pos_live_carts(user_id,terminal_id,snapshot,updated_at) VALUES(?,?,?,?)
        ON CONFLICT(user_id,terminal_id) DO UPDATE SET snapshot=excluded.snapshot,updated_at=excluded.updated_at")
        ->execute([$userId,$terminal,json_encode($snapshot,JSON_UNESCAPED_UNICODE),time()]);
    db()->prepare('DELETE FROM pos_live_carts WHERE updated_at<?')->execute([time()-86400]);
}

function pos_live_carts(): array
{
    if (!pos_can_delete_sales()) throw new RuntimeException('Canlı sepeti yalnızca Fatih görebilir.');
    pos_live_ensure();
    pos_archive_stale_live_carts();
    $stmt = db()->prepare("SELECT c.*,u.display_name,u.username FROM pos_live_carts c JOIN users u ON u.id=c.user_id
        WHERE c.updated_at>=? ORDER BY c.updated_at DESC");
    $stmt->execute([time()-86400]);
    $rows = [];
    foreach ($stmt->fetchAll() ?: [] as $row) {
        $snapshot = json_decode($row['snapshot'],true);
        if (!is_array($snapshot)) continue;
        $snapshot['user_name'] = $row['display_name'] ?: $row['username'];
        $snapshot['terminal'] = substr($row['terminal_id'],0,8);
        $snapshot['updated_at'] = date('d.m.Y H:i:s',(int)$row['updated_at']);
        $snapshot['stale'] = time()-(int)$row['updated_at'] > 30;
        $rows[] = $snapshot;
    }
    return $rows;
}
