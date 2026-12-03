<?php
require_once __DIR__ . '/barkod-satis-lib.php';
require_once __DIR__ . '/magaza-veresiye-auto-only.php';

function pv_return_ensure(): void
{
    pos_db_ensure();
    $pdo = db();
    $pdo->exec("CREATE TABLE IF NOT EXISTS store_credit_returns (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        person_id INTEGER NOT NULL,
        sale_id INTEGER NOT NULL,
        sale_item_id INTEGER NOT NULL,
        credit_entry_id INTEGER NOT NULL,
        quantity REAL NOT NULL,
        amount REAL NOT NULL,
        return_date TEXT NOT NULL,
        reason TEXT NOT NULL,
        source_token TEXT NOT NULL UNIQUE,
        created_by INTEGER,
        created_at TEXT NOT NULL
    )");
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_store_credit_returns_item ON store_credit_returns(sale_item_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_store_credit_returns_person ON store_credit_returns(person_id,return_date)');
}

function pv_return_items(int $personId): array
{
    if ($personId <= 0) return [];
    pv_return_ensure();
    $stmt = db()->prepare("SELECT s.id AS sale_id,s.receipt_no,s.sale_date,s.subtotal,s.grand_total,s.credit_entry_id AS sale_credit_entry_id,
        i.id AS sale_item_id,i.product_id,i.barcode,i.product_name,i.quantity,i.line_total,
        COALESCE(p.track_stock,0) AS track_stock,
        COALESCE(r.returned_quantity,0) AS returned_quantity,
        COALESCE(r.returned_amount,0) AS returned_amount
        FROM pos_sales s
        JOIN store_credit_entries e ON e.id=s.credit_entry_id AND e.person_id=s.credit_person_id AND COALESCE(e.is_cancelled,0)=0
        JOIN pos_sale_items i ON i.sale_id=s.id
        LEFT JOIN pos_products p ON p.id=i.product_id
        LEFT JOIN (SELECT sale_item_id,SUM(quantity) AS returned_quantity,SUM(amount) AS returned_amount
            FROM store_credit_returns GROUP BY sale_item_id) r ON r.sale_item_id=i.id
        WHERE s.credit_person_id=? AND s.payment_method='credit' AND COALESCE(s.sale_type,'sale')='sale'
          AND COALESCE(s.is_cancelled,0)=0
        ORDER BY s.sale_date DESC,s.id DESC,i.id ASC");
    $stmt->execute([$personId]);
    $rows = $stmt->fetchAll() ?: [];
    $groups = [];
    foreach ($rows as $row) $groups[(int)$row['sale_id']][] = $row;
    $result = [];
    foreach ($groups as $saleRows) {
        $subtotalCents = (int)round((float)$saleRows[0]['subtotal'] * 100);
        if ($subtotalCents <= 0) $subtotalCents = (int)round(array_sum(array_column($saleRows, 'line_total')) * 100);
        $totalCents = (int)round((float)$saleRows[0]['grand_total'] * 100);
        $cumulativeGross = 0;
        $cumulativeNet = 0;
        foreach ($saleRows as $row) {
            $cumulativeGross += (int)round((float)$row['line_total'] * 100);
            $nextNet = $subtotalCents > 0 ? (int)round($totalCents * min($cumulativeGross, $subtotalCents) / $subtotalCents) : 0;
            $row['net_line_cents'] = max(0, $nextNet - $cumulativeNet);
            $row['available_quantity'] = max(0, round((float)$row['quantity'] - (float)$row['returned_quantity'], 3));
            $cumulativeNet = $nextNet;
            $result[] = $row;
        }
    }
    return $result;
}

function pv_return_amount_cents(array $item, float $quantity): int
{
    $sold = (float)$item['quantity'];
    $previous = (float)$item['returned_quantity'];
    if ($sold <= 0 || $quantity <= 0 || $quantity > (float)$item['available_quantity'] + 0.0001) {
        throw new RuntimeException('İade adedi satılan kalan adedi geçemez.');
    }
    $lineCents = (int)$item['net_line_cents'];
    return (int)round($lineCents * ($previous + $quantity) / $sold)
        - (int)round($lineCents * $previous / $sold);
}

function pv_return_save(int $personId, int $saleItemId, float $quantity, string $reason, string $sourceToken): array
{
    if (!can_manage_store_sales()) throw new RuntimeException('İade işlemine yetkiniz yok.');
    if ($personId <= 0 || $saleItemId <= 0 || $quantity <= 0 || round($quantity, 3) !== $quantity) {
        throw new RuntimeException('Personel, ürün ve iade adedini kontrol edin.');
    }
    if (!preg_match('/^pv-(?:[a-f0-9]{32}|[a-f0-9]{40})$/D', $sourceToken)) throw new RuntimeException('İade işlem anahtarı geçersiz. Sayfayı yenileyin.');
    $reason = trim($reason);
    if ($reason === '') $reason = 'Personel ürün iadesi';
    if (mb_strlen($reason, 'UTF-8') > 300) throw new RuntimeException('İade açıklaması çok uzun.');
    pv_return_ensure();
    $pdo = db();
    $started = false;
    $pdo->exec('BEGIN IMMEDIATE');
    $started = true;
    try {
        $prior = $pdo->prepare('SELECT id,person_id,sale_item_id,quantity,amount FROM store_credit_returns WHERE source_token=?');
        $prior->execute([$sourceToken]);
        if ($existing = $prior->fetch()) {
            if ((int)$existing['person_id'] !== $personId || (int)$existing['sale_item_id'] !== $saleItemId
                || abs((float)$existing['quantity'] - $quantity) > 0.0001) {
                throw new RuntimeException('Bu işlem anahtarı başka bir iade için kullanılmış. Sayfayı yenileyin.');
            }
            $pdo->exec('COMMIT');
            return ['id'=>(int)$existing['id'],'person_id'=>(int)$existing['person_id'],'amount'=>(float)$existing['amount'],'duplicate'=>true];
        }
        $item = null;
        foreach (pv_return_items($personId) as $candidate) {
            if ((int)$candidate['sale_item_id'] === $saleItemId) { $item = $candidate; break; }
        }
        if (!$item) throw new RuntimeException('İade ürünü bu personelin aktif veresiye fişinde bulunamadı.');
        $amountCents = pv_return_amount_cents($item, $quantity);
        if ($amountCents <= 0) throw new RuntimeException('İade tutarı sıfır olamaz.');
        $balanceStmt = $pdo->prepare("SELECT COALESCE(SUM(CASE
            WHEN entry_type='debt' THEN amount
            WHEN entry_type IN ('payment','return') THEN -amount ELSE 0 END),0)
            FROM store_credit_entries WHERE person_id=? AND COALESCE(is_cancelled,0)=0");
        $balanceStmt->execute([$personId]);
        $balanceCents = (int)round((float)$balanceStmt->fetchColumn() * 100);
        if ($amountCents > $balanceCents) {
            throw new RuntimeException('Açık borç ' . number_format(max(0, $balanceCents) / 100, 2, ',', '.') . ' TL. İade tutarı borcu aşamaz.');
        }
        $date = date('Y-m-d');
        $now = now();
        $userId = current_user()['id'] ?? null;
        $amount = (float)($amountCents / 100);
        $description = 'Ürün iadesi / ' . (string)$item['receipt_no'] . ' / ' . (string)$item['product_name'];
        if ($reason !== 'Personel ürün iadesi') $description .= ' / ' . $reason;
        $pdo->prepare("INSERT INTO store_credit_entries
            (person_id,entry_type,amount,entry_date,payment_method,daily_breakdown_id,source_token,description,is_cancelled,created_by,created_at,updated_at)
            VALUES (?,'return',?,?,NULL,NULL,?,?,0,?,?,?)")
            ->execute([$personId,$amount,$date,$sourceToken,$description,$userId,$now,$now]);
        $entryId = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO store_credit_returns
            (person_id,sale_id,sale_item_id,credit_entry_id,quantity,amount,return_date,reason,source_token,created_by,created_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$personId,(int)$item['sale_id'],$saleItemId,$entryId,$quantity,$amount,$date,$reason,$sourceToken,$userId,$now]);
        $returnId = (int)$pdo->lastInsertId();
        if ((int)$item['track_stock'] === 1) {
            $stock = $pdo->prepare('UPDATE pos_products SET stock_quantity=stock_quantity+?,updated_at=? WHERE id=?');
            $stock->execute([$quantity,$now,(int)$item['product_id']]);
            if ($stock->rowCount() !== 1) throw new RuntimeException('Ürün stoğu güncellenemedi.');
        }
        pos_daily_totals_delta($date,-$amount,0,0,0,$userId);
        $sync = magaza_veresiye_auto_only_sync_date($date, $userId);
        if (!empty($sync['record_id'])) {
            $pdo->prepare('UPDATE store_credit_entries SET daily_breakdown_id=?,updated_at=? WHERE id=?')
                ->execute([(int)$sync['record_id'],$now,$entryId]);
        }
        audit_action('magaza_personel_veresiye_iade',$returnId,'iade',null,[
            'person_id'=>$personId,'sale_id'=>(int)$item['sale_id'],'sale_item_id'=>$saleItemId,
            'quantity'=>$quantity,'amount'=>$amount,'reason'=>$reason,'stock_restored'=>(int)$item['track_stock']===1,
        ],(string)$item['receipt_no']);
        $pdo->exec('COMMIT');
        $started = false;
        log_action('Personel veresiye ürün iadesi', (string)$item['receipt_no'] . ' / ' . (string)$item['product_name']);
        return ['id'=>$returnId,'person_id'=>$personId,'amount'=>$amount,'duplicate'=>false];
    } catch (Throwable $e) {
        if ($started) $pdo->exec('ROLLBACK');
        throw $e;
    }
}
