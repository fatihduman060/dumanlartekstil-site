<?php
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/magaza-odeme-dagilim-lib.php';
require_once __DIR__ . '/personel-veresiye-iade-lib.php';
require_login();

function pv_normalize_name($name)
{
    $name = preg_replace('/\s+/u', ' ', trim((string)$name));
    return mb_strtolower($name, 'UTF-8');
}

function pv_entry_token(): string
{
    try {
        return 'pv-' . bin2hex(random_bytes(16));
    } catch (Throwable $e) {
        return 'pv-' . sha1(uniqid('', true) . microtime(true));
    }
}

function pv_db_ensure()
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
    $columns = $pdo->query('PRAGMA table_info(store_credit_entries)')->fetchAll() ?: [];
    $hasPaymentMethod = $hasDailyBreakdown = $hasSourceToken = false;
    foreach ($columns as $column) {
        if (($column['name'] ?? '') === 'payment_method') $hasPaymentMethod = true;
        if (($column['name'] ?? '') === 'daily_breakdown_id') $hasDailyBreakdown = true;
        if (($column['name'] ?? '') === 'source_token') $hasSourceToken = true;
    }
    if (!$hasPaymentMethod) $pdo->exec('ALTER TABLE store_credit_entries ADD COLUMN payment_method TEXT');
    if (!$hasDailyBreakdown) $pdo->exec('ALTER TABLE store_credit_entries ADD COLUMN daily_breakdown_id INTEGER');
    if (!$hasSourceToken) $pdo->exec('ALTER TABLE store_credit_entries ADD COLUMN source_token TEXT');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_store_credit_person_date ON store_credit_entries(person_id,entry_date)');
    $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_store_credit_source_token ON store_credit_entries(source_token) WHERE source_token IS NOT NULL AND TRIM(source_token)<>''");
}

function pv_daily_sync($date, $type, $paymentMethod, $delta)
{
    magaza_odeme_dagilim_tablosunu_hazirla();
    $pdo = db();
    $stmt = $pdo->prepare('SELECT * FROM store_daily_payment_breakdown WHERE sale_date=? LIMIT 1');
    $stmt->execute([$date]);
    $row = $stmt->fetch() ?: null;
    $userId = current_user()['id'] ?? null;

    if (!$row) {
        if ($delta < 0) throw new RuntimeException('Bağlı günlük mağaza kaydı bulunamadı.');
        $pdo->prepare('INSERT INTO store_daily_payment_breakdown (sale_date,cash_amount,card_amount,manual_credit_amount,credit_amount,credit_collection_amount,cash_credit_collection_amount,card_credit_collection_amount,cash_change_left_amount,daily_total,created_by,created_at,updated_by,updated_at) VALUES (?,0,0,0,0,0,0,0,0,0,?,?,?,?)')
            ->execute([$date,$userId,now(),$userId,now()]);
        $id = (int)$pdo->lastInsertId();
        $stmt = $pdo->prepare('SELECT * FROM store_daily_payment_breakdown WHERE id=?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
    }

    $manualCredit = max(0, (float)($row['manual_credit_amount'] ?? 0));
    $personnelCredit = magaza_odeme_dagilim_personel_veresiye_toplami((string)$date);
    if ($type === 'debt') $personnelCredit = max(0, round($personnelCredit + (float)$delta, 2));
    $credit = round($manualCredit + $personnelCredit, 2);

    $cashCollection = (float)($row['cash_credit_collection_amount'] ?? 0);
    $cardCollection = (float)($row['card_credit_collection_amount'] ?? 0);
    if ($type !== 'debt') {
        if ($paymentMethod === 'cash') $cashCollection = max(0, round($cashCollection + $delta, 2));
        else $cardCollection = max(0, round($cardCollection + $delta, 2));
    }

    $dailyTotal = magaza_odeme_dagilim_gunluk_toplam((float)$row['cash_amount'], (float)$row['card_amount'], $credit);
    $pdo->prepare('UPDATE store_daily_payment_breakdown SET credit_amount=?,credit_collection_amount=?,cash_credit_collection_amount=?,card_credit_collection_amount=?,daily_total=?,updated_by=?,updated_at=? WHERE id=?')
        ->execute([$credit,round($cashCollection+$cardCollection,2),$cashCollection,$cardCollection,$dailyTotal,$userId,now(),$row['id']]);
    magaza_odeme_dagilim_hareketlerini_senkronla((int)$row['id']);
    return (int)$row['id'];
}

function pv_person($id)
{
    $stmt = db()->prepare("SELECT p.*, COALESCE(SUM(CASE WHEN e.is_cancelled=0 AND e.entry_type='debt' THEN e.amount WHEN e.is_cancelled=0 AND e.entry_type IN ('payment','return') THEN -e.amount ELSE 0 END),0) AS balance
        FROM store_credit_people p LEFT JOIN store_credit_entries e ON e.person_id=p.id WHERE p.id=? AND p.is_active=1 GROUP BY p.id LIMIT 1");
    $stmt->execute([(int)$id]);
    return $stmt->fetch() ?: null;
}

function pv_balance_cents(int $personId): int
{
    $stmt = db()->prepare("SELECT COALESCE(SUM(CASE
        WHEN COALESCE(is_cancelled,0)=0 AND entry_type='debt' THEN amount
        WHEN COALESCE(is_cancelled,0)=0 AND entry_type IN ('payment','return') THEN -amount
        ELSE 0 END),0)
        FROM store_credit_entries WHERE person_id=?");
    $stmt->execute([$personId]);
    return (int)round(((float)$stmt->fetchColumn()) * 100);
}

function pv_guarded_payment_insert(int $personId, float $amount, string $date, string $paymentMethod, string $sourceToken, string $description): int
{
    $amount = round($amount, 2);
    $userId = current_user()['id'] ?? null;
    $now = now();
    $sql = "INSERT INTO store_credit_entries
        (person_id,entry_type,amount,entry_date,payment_method,daily_breakdown_id,source_token,description,is_cancelled,created_by,created_at,updated_at)
        SELECT ?,'payment',?,?,?,NULL,?,?,0,?,?,?
        WHERE CAST(ROUND(? * 100, 0) AS INTEGER) <= (
            SELECT CAST(ROUND(COALESCE(SUM(CASE
                WHEN COALESCE(is_cancelled,0)=0 AND entry_type='debt' THEN amount
                WHEN COALESCE(is_cancelled,0)=0 AND entry_type IN ('payment','return') THEN -amount
                ELSE 0 END),0) * 100, 0) AS INTEGER)
            FROM store_credit_entries WHERE person_id=?
        )
        AND (
            SELECT CAST(ROUND(COALESCE(SUM(CASE
                WHEN COALESCE(is_cancelled,0)=0 AND entry_type='debt' THEN amount
                WHEN COALESCE(is_cancelled,0)=0 AND entry_type IN ('payment','return') THEN -amount
                ELSE 0 END),0) * 100, 0) AS INTEGER)
            FROM store_credit_entries WHERE person_id=?
        ) > 0";
    $stmt = db()->prepare($sql);
    $stmt->execute([$personId,$amount,$date,$paymentMethod,$sourceToken,$description,$userId,$now,$now,$amount,$personId,$personId]);
    if ($stmt->rowCount() < 1) {
        $balanceCents = max(0, pv_balance_cents($personId));
        throw new RuntimeException('Kalan borç ' . number_format($balanceCents / 100, 2, ',', '.') . ' TL. Daha fazla ödeme yapılamaz.');
    }
    return (int)db()->lastInsertId();
}

function pv_private_collection_save(int $personId, int $expectedBalanceCents, int $amountCents, string $description, string $sourceToken): array
{
    if (!pv_account_admin()) throw new RuntimeException('Özel tahsilatı yalnızca Fatih kaydedebilir.');
    $description = trim($description);
    if (mb_strlen($description, 'UTF-8') < 5 || mb_strlen($description, 'UTF-8') > 500) {
        throw new RuntimeException('Özel tahsilat açıklaması 5–500 karakter olmalıdır.');
    }
    if (strlen($sourceToken) < 20 || strlen($sourceToken) > 100 || !preg_match('/^[A-Za-z0-9_.:-]+$/D', $sourceToken)) {
        throw new RuntimeException('Tahsilat güvenlik anahtarı geçersiz. Sayfayı yenileyip tekrar deneyin.');
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $existingStmt = $pdo->prepare('SELECT id,person_id,payment_method,amount FROM store_credit_entries WHERE source_token=? LIMIT 1');
        $existingStmt->execute([$sourceToken]);
        $existing = $existingStmt->fetch() ?: null;
        if ($existing) {
            if ((int)$existing['person_id'] !== $personId || (string)$existing['payment_method'] !== 'owner_private') {
                throw new RuntimeException('Tahsilat güvenlik anahtarı başka bir işleme ait. Sayfayı yenileyin.');
            }
            $pdo->commit();
            return ['id'=>(int)$existing['id'], 'amount'=>(float)$existing['amount'], 'duplicate'=>true];
        }

        $person = pv_person($personId);
        if (!$person) throw new RuntimeException('Aktif personel kartı bulunamadı.');
        $balanceCents = pv_balance_cents($personId);
        if ($balanceCents <= 0) throw new RuntimeException('Bu personelin kapatılacak açık borcu yok.');
        if ($balanceCents !== $expectedBalanceCents) {
            throw new RuntimeException('Personelin açık borcu değişmiş. Güncel tutarı görmek için sayfayı yenileyin.');
        }
        if ($amountCents <= 0 || $amountCents > $balanceCents) {
            throw new RuntimeException('Tahsilat tutarı sıfırdan büyük ve açık borç olan ' . money($balanceCents / 100) . ' tutarından fazla olmamalıdır.');
        }

        $amount = $amountCents / 100;
        $entryDate = date('Y-m-d');
        $entryId = pv_guarded_payment_insert($personId, $amount, $entryDate, 'owner_private', $sourceToken, $description);
        audit_action('magaza_personel_veresiye_hareketi', $entryId, 'fatih_ozel_tahsilat', null, [
            'person_id'=>$personId,
            'amount'=>$amount,
            'date'=>$entryDate,
            'description'=>$description,
            'daily_breakdown_id'=>null,
        ], (string)$person['full_name']);
        $pdo->commit();
        return ['id'=>$entryId, 'amount'=>$amount, 'remaining'=>($balanceCents - $amountCents) / 100, 'duplicate'=>false];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function pv_pos_sales_credit_entry_supported(): bool
{
    static $supported = null;
    if ($supported !== null) return $supported;
    $table = db()->query("SELECT name FROM sqlite_master WHERE type='table' AND name='pos_sales' LIMIT 1")->fetchColumn();
    if (!$table) return $supported = false;
    $columns = db()->query('PRAGMA table_info(pos_sales)')->fetchAll() ?: [];
    foreach ($columns as $column) {
        if (($column['name'] ?? '') === 'credit_entry_id') return $supported = true;
    }
    return $supported = false;
}

function pv_pos_sale_id_for_credit_entry(int $entryId): int
{
    if ($entryId <= 0 || !pv_pos_sales_credit_entry_supported()) return 0;
    $stmt = db()->prepare('SELECT id FROM pos_sales WHERE credit_entry_id=? LIMIT 1');
    $stmt->execute([$entryId]);
    return (int)($stmt->fetchColumn() ?: 0);
}

function pv_pos_sale_entry_map(array $entryIds): array
{
    if (!pv_pos_sales_credit_entry_supported()) return [];
    $ids = array_values(array_unique(array_filter(array_map('intval', $entryIds), static function ($id) { return $id > 0; })));
    if (!$ids) return [];
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = db()->prepare('SELECT id,credit_entry_id FROM pos_sales WHERE credit_entry_id IN (' . $placeholders . ')');
    $stmt->execute($ids);
    $map = [];
    foreach ($stmt->fetchAll() ?: [] as $row) {
        $map[(int)$row['credit_entry_id']] = (int)$row['id'];
    }
    return $map;
}

function pv_account_admin(): bool
{
    $user = current_user();
    if (!$user || !can_manage_store_sales()) return false;
    return in_array(magaza_kullanici_anahtari($user['username'] ?? ''), ['fatih','fatihduman','fatihduman060'], true);
}

function pv_account_search_key($name): string
{
    return str_replace(["ı", "\u{0307}"], ["i", ""], pv_normalize_name($name));
}

function pv_account_snapshot(PDO $pdo, int $personId): array
{
    $stmt = $pdo->prepare('SELECT id,entry_type,amount,entry_date,is_cancelled FROM store_credit_entries WHERE person_id=? ORDER BY id');
    $stmt->execute([$personId]);
    $entries = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $stmt = $pdo->prepare("SELECT s.id,s.receipt_no,s.customer_name,s.credit_person_id,s.credit_entry_id,e.person_id AS entry_person_id
        FROM pos_sales s LEFT JOIN store_credit_entries e ON e.id=s.credit_entry_id
        WHERE s.credit_person_id=? OR e.person_id=? ORDER BY s.id");
    $stmt->execute([$personId,$personId]);
    $sales = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $stmt = $pdo->prepare("SELECT r.id,r.person_id,r.sale_id,r.credit_entry_id,e.person_id AS entry_person_id,s.credit_person_id AS sale_person_id
        FROM store_credit_returns r
        LEFT JOIN store_credit_entries e ON e.id=r.credit_entry_id
        LEFT JOIN pos_sales s ON s.id=r.sale_id
        LEFT JOIN store_credit_entries se ON se.id=s.credit_entry_id
        WHERE r.person_id=? OR e.person_id=? OR s.credit_person_id=? OR se.person_id=? ORDER BY r.id");
    $stmt->execute([$personId,$personId,$personId,$personId]);
    return ['entries'=>$entries,'sales'=>$sales,'returns'=>$stmt->fetchAll(PDO::FETCH_ASSOC) ?: []];
}

function pv_account_archive_ensure(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS store_credit_person_archives (
        source_person_id INTEGER PRIMARY KEY, target_person_id INTEGER, reason TEXT NOT NULL,
        snapshot_json TEXT NOT NULL, archived_by INTEGER, archived_at TEXT NOT NULL,
        FOREIGN KEY(source_person_id) REFERENCES store_credit_people(id) ON DELETE RESTRICT,
        FOREIGN KEY(target_person_id) REFERENCES store_credit_people(id) ON DELETE RESTRICT
    )");
    foreach (['store_credit_entries'=>'person_id','pos_sales'=>'credit_person_id','store_credit_returns'=>'person_id'] as $table=>$column) {
        foreach (['insert'=>'INSERT','update'=>'UPDATE OF ' . $column] as $suffix=>$event) {
            $pdo->exec("CREATE TRIGGER IF NOT EXISTS pv_archived_" . $table . "_" . $suffix . "
                BEFORE " . $event . " ON " . $table . "
                WHEN EXISTS (SELECT 1 FROM store_credit_person_archives a WHERE a.source_person_id=NEW." . $column . ")
                BEGIN SELECT RAISE(ABORT, 'Personel karti arsivlendi. Sayfayi yenileyip aktif kisiyi secin.'); END");
        }
    }
    $pdo->exec("CREATE TRIGGER IF NOT EXISTS pv_archived_person_reactivate
        BEFORE UPDATE OF is_active ON store_credit_people
        WHEN NEW.is_active=1 AND EXISTS (SELECT 1 FROM store_credit_person_archives a WHERE a.source_person_id=OLD.id)
        BEGIN SELECT RAISE(ABORT, 'Bu personel karti Fatih tarafindan arsivlendi. Aktif karti secin.'); END");
}

function pv_account_archive(int $sourceId, int $targetId, string $reason, bool $transfer): array
{
    if (!pv_account_admin()) throw new RuntimeException('Bu işlem yalnızca Fatih kullanıcısına aittir.');
    if ($sourceId <= 0 || ($transfer && ($targetId <= 0 || $targetId === $sourceId))) throw new RuntimeException('Kaynak ve hedef personel farklı olmalıdır.');
    $reason = trim($reason);
    if (mb_strlen($reason,'UTF-8') < 6 || mb_strlen($reason,'UTF-8') > 300) throw new RuntimeException('Açıklama 6-300 karakter arasında olmalıdır.');
    $pdo = db();
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        pv_account_archive_ensure($pdo);
        $source = pv_person($sourceId);
        if (!$source) throw new RuntimeException('Kaynak kart bulunamadı veya daha önce kaldırılmış.');
        $target = $transfer ? pv_person($targetId) : null;
        if ($transfer && !$target) throw new RuntimeException('Hedef personel aktif olmalıdır.');
        $snapshot = pv_account_snapshot($pdo,$sourceId);
        $counts = array_map('count',$snapshot);
        if (!$transfer && array_sum($counts) > 0) throw new RuntimeException('Bu kartta geçmiş hareket veya fiş var. Önce Hesabı Aktar işlemini kullanın.');
        $sourceCents = pv_balance_cents($sourceId);
        $targetCents = $transfer ? pv_balance_cents($targetId) : 0;
        if ($transfer) {
            foreach ($snapshot['sales'] as $sale) {
                if (((int)$sale['credit_person_id'] !== 0 && (int)$sale['credit_person_id'] !== $sourceId)
                    || ((int)$sale['credit_entry_id'] > 0 && (int)$sale['entry_person_id'] !== $sourceId)) throw new RuntimeException('Fiş bağlantılarında tutarsızlık var; işlem durduruldu.');
            }
            foreach ($snapshot['returns'] as $return) {
                if ((int)$return['person_id'] !== $sourceId || (int)$return['entry_person_id'] !== $sourceId
                    || (int)$return['sale_person_id'] !== $sourceId) throw new RuntimeException('İade bağlantılarında tutarsızlık var; işlem durduruldu.');
            }
            $update = $pdo->prepare('UPDATE pos_sales SET credit_person_id=?,customer_name=? WHERE id=?');
            foreach ($snapshot['sales'] as $sale) {
                $update->execute([$targetId,(string)$target['full_name'],(int)$sale['id']]);
                if ($update->rowCount() !== 1) throw new RuntimeException('Fiş aktarımı tamamlanamadı.');
            }
            $stmt = $pdo->prepare('UPDATE store_credit_returns SET person_id=? WHERE person_id=?');
            $stmt->execute([$targetId,$sourceId]);
            if ($stmt->rowCount() !== $counts['returns']) throw new RuntimeException('İade aktarımı tamamlanamadı.');
            $stmt = $pdo->prepare('UPDATE store_credit_entries SET person_id=? WHERE person_id=?');
            $stmt->execute([$targetId,$sourceId]);
            if ($stmt->rowCount() !== $counts['entries']) throw new RuntimeException('Hareket aktarımı tamamlanamadı.');
            if (array_sum(array_map('count',pv_account_snapshot($pdo,$sourceId))) !== 0
                || pv_balance_cents($sourceId) !== 0 || pv_balance_cents($targetId) !== $targetCents+$sourceCents) throw new RuntimeException('Aktarım sonrası bakiye kontrolü başarısız; işlem geri alındı.');
        }
        $snapshot['source'] = $source;
        $snapshot['target_before'] = $target;
        $snapshot['source_balance_cents'] = $sourceCents;
        $snapshot['target_balance_before_cents'] = $targetCents;
        $snapshot['target_balance_after_cents'] = $transfer ? pv_balance_cents($targetId) : null;
        $json = json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        $pdo->prepare('INSERT INTO store_credit_person_archives (source_person_id,target_person_id,reason,snapshot_json,archived_by,archived_at) VALUES (?,?,?,?,?,?)')
            ->execute([$sourceId,$transfer?$targetId:null,$reason,$json,current_user()['id']??null,now()]);
        $stmt = $pdo->prepare('UPDATE store_credit_people SET is_active=0,updated_at=? WHERE id=? AND is_active=1');
        $stmt->execute([now(),$sourceId]);
        if ($stmt->rowCount() !== 1) throw new RuntimeException('Kaynak kart kaldırılamadı.');
        audit_action('magaza_personel_veresiye',$sourceId,$transfer?'hesap_aktarildi':'personel_arsivlendi',
            ['full_name'=>$source['full_name'],'balance_cents'=>$sourceCents,'is_active'=>1],
            ['target_person_id'=>$transfer?$targetId:null,'target_name'=>$target['full_name']??null,'counts'=>$counts,'reason'=>$reason,'is_active'=>0],
            (string)$source['full_name']);
        $pdo->exec('COMMIT');
        return $counts;
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK');
        throw $e;
    }
}

function pv_due_date(string $entryDate): string
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $entryDate);
    if (!$date || $date->format('Y-m-d') !== $entryDate) return '';
    return $date->modify('first day of next month')->setDate(
        (int)$date->modify('first day of next month')->format('Y'),
        (int)$date->modify('first day of next month')->format('m'),
        6
    )->format('Y-m-d');
}

function pv_credit_schedules(array $personIds, bool $withSaleDetails = false): array
{
    $personIds = array_values(array_unique(array_filter(array_map('intval', $personIds), static function ($id) { return $id > 0; })));
    if (!$personIds) return [];

    $placeholders = implode(',', array_fill(0, count($personIds), '?'));
    $returnStmt = db()->prepare("SELECT s.credit_entry_id,COALESCE(SUM(r.amount),0) AS amount
        FROM store_credit_returns r JOIN pos_sales s ON s.id=r.sale_id
        WHERE r.person_id IN (" . $placeholders . ") GROUP BY s.credit_entry_id");
    $returnStmt->execute($personIds);
    $returnedByEntry = [];
    foreach ($returnStmt->fetchAll() ?: [] as $returnRow) {
        $returnedByEntry[(int)$returnRow['credit_entry_id']] = round((float)$returnRow['amount'], 2);
    }
    $stmt = db()->prepare("SELECT id,person_id,entry_type,amount,entry_date,payment_method,description
        FROM store_credit_entries
        WHERE person_id IN (" . $placeholders . ")
          AND COALESCE(is_cancelled,0)=0
          AND entry_type IN ('debt','payment')
        ORDER BY person_id ASC,entry_date ASC,id ASC");
    $stmt->execute($personIds);

    $schedules = [];
    $pointers = [];
    foreach ($stmt->fetchAll() ?: [] as $entry) {
        $personId = (int)$entry['person_id'];
        if (!isset($schedules[$personId])) {
            $schedules[$personId] = [];
            $pointers[$personId] = 0;
        }

        $amount = round(max(0, (float)$entry['amount']), 2);
        if (($entry['entry_type'] ?? '') === 'debt') {
            $returned = min($amount, (float)($returnedByEntry[(int)$entry['id']] ?? 0));
            $schedules[$personId][] = [
                'entry_id'=>(int)$entry['id'],
                'entry_date'=>(string)$entry['entry_date'],
                'description'=>(string)($entry['description'] ?? ''),
                'amount'=>$amount,
                'returned'=>$returned,
                'paid'=>0.0,
                'remaining'=>round($amount - $returned, 2),
                'sale_id'=>0,
                'receipt_no'=>'',
                'items'=>[],
            ];
            continue;
        }

        $paymentLeft = $amount;
        while ($paymentLeft > 0.004 && $pointers[$personId] < count($schedules[$personId])) {
            $index = $pointers[$personId];
            $remaining = (float)$schedules[$personId][$index]['remaining'];
            if ($remaining <= 0.004) {
                $pointers[$personId]++;
                continue;
            }
            $applied = min($remaining, $paymentLeft);
            $schedules[$personId][$index]['paid'] = round((float)$schedules[$personId][$index]['paid'] + $applied, 2);
            $schedules[$personId][$index]['remaining'] = round(max(0, $remaining - $applied), 2);
            $paymentLeft = round(max(0, $paymentLeft - $applied), 2);
            if ((float)$schedules[$personId][$index]['remaining'] <= 0.004) $pointers[$personId]++;
        }
    }

    $today = date('Y-m-d');
    $debtEntryIds = [];
    foreach ($schedules as $personId => &$rows) {
        foreach ($rows as &$row) {
            $row['due_date'] = pv_due_date((string)$row['entry_date']);
            $row['is_overdue'] = (float)$row['remaining'] > 0.004
                && $row['due_date'] !== ''
                && $today >= $row['due_date'];
            if ($withSaleDetails) $debtEntryIds[] = (int)$row['entry_id'];
        }
        unset($row);
    }
    unset($rows);

    if (!$withSaleDetails || !$debtEntryIds || !pv_pos_sales_credit_entry_supported()) return $schedules;

    $debtEntryIds = array_values(array_unique($debtEntryIds));
    $salePlaceholders = implode(',', array_fill(0, count($debtEntryIds), '?'));
    $saleStmt = db()->prepare("SELECT id,credit_entry_id,receipt_no,sale_date,sale_time,grand_total
        FROM pos_sales
        WHERE credit_entry_id IN (" . $salePlaceholders . ")
          AND COALESCE(is_cancelled,0)=0");
    $saleStmt->execute($debtEntryIds);
    $salesByEntry = [];
    $saleIds = [];
    foreach ($saleStmt->fetchAll() ?: [] as $sale) {
        $salesByEntry[(int)$sale['credit_entry_id']] = $sale;
        $saleIds[] = (int)$sale['id'];
    }

    $itemsBySale = [];
    if ($saleIds) {
        $itemPlaceholders = implode(',', array_fill(0, count($saleIds), '?'));
        $itemStmt = db()->prepare("SELECT sale_id,product_name,barcode,quantity,unit_price,line_total
            FROM pos_sale_items
            WHERE sale_id IN (" . $itemPlaceholders . ")
            ORDER BY id ASC");
        $itemStmt->execute($saleIds);
        foreach ($itemStmt->fetchAll() ?: [] as $item) {
            $itemsBySale[(int)$item['sale_id']][] = $item;
        }
    }

    foreach ($schedules as &$rows) {
        foreach ($rows as &$row) {
            $sale = $salesByEntry[(int)$row['entry_id']] ?? null;
            if (!$sale) continue;
            $row['sale_id'] = (int)$sale['id'];
            $row['receipt_no'] = (string)($sale['receipt_no'] ?? '');
            $row['sale_date'] = (string)($sale['sale_date'] ?? $row['entry_date']);
            $row['sale_time'] = (string)($sale['sale_time'] ?? '');
            $row['items'] = $itemsBySale[(int)$sale['id']] ?? [];
            if (!empty($row['sale_date'])) {
                $row['due_date'] = pv_due_date((string)$row['sale_date']);
                $row['is_overdue'] = (float)$row['remaining'] > 0.004
                    && $row['due_date'] !== ''
                    && $today >= $row['due_date'];
            }
        }
        unset($row);
    }
    unset($rows);

    return $schedules;
}

pv_db_ensure();
pv_return_ensure();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    require_store_sales_write();
    require_csrf();
    $action = trim((string)($_POST['action'] ?? ''));

    if ($action === 'private_collection') {
        $personId = (int)($_POST['person_id'] ?? 0);
        try {
            $rawAmount = trim((string)($_POST['amount'] ?? ''));
            if (!preg_match('/^(?:\d+(?:[,.]\d{1,2})?|\d{1,3}(?:\.\d{3})+(?:,\d{1,2})?|\d{1,3}(?:,\d{3})+\.\d{1,2})$/D', $rawAmount)) {
                throw new RuntimeException('Tahsilat tutarını en fazla iki ondalık basamakla yazın.');
            }
            $amount = decimal_from_input($rawAmount);
            if (!is_finite($amount) || $amount <= 0 || $amount > PHP_INT_MAX / 100) {
                throw new RuntimeException('Geçerli bir tahsilat tutarı yazın.');
            }
            $amountCents = (int)round($amount * 100);
            $result = pv_private_collection_save($personId, (int)($_POST['expected_balance_cents'] ?? 0), $amountCents, (string)($_POST['description'] ?? ''), (string)($_POST['source_token'] ?? ''));
            flash('success', !empty($result['duplicate'])
                ? 'Bu özel tahsilat zaten kaydedilmişti; ikinci kayıt oluşturulmadı.'
                : money((float)$result['amount']) . ' özel tahsilat olarak kaydedildi. Kalan borç: ' . money((float)$result['remaining']) . '. Günlük mağaza ve Barkodlu Satış toplamları değişmedi.');
        } catch (Throwable $e) {
            flash('error', $e->getMessage());
        }
        redirect('magaza-veresiye.php?person=' . $personId . '&focus=person');
    }

    if ($action === 'transfer_person_account' || $action === 'archive_person_account') {
        $sourceId = (int)($_POST['person_id'] ?? 0);
        $targetId = (int)($_POST['target_person_id'] ?? 0);
        $transfer = $action === 'transfer_person_account';
        try {
            $counts = pv_account_archive($sourceId,$targetId,(string)($_POST['reason'] ?? ''),$transfer);
            flash('success',$transfer
                ? 'Hesap aktarıldı; ' . $counts['sales'] . ' fiş, ' . $counts['entries'] . ' hareket ve ' . $counts['returns'] . ' iade korundu. Eski kart listeden kaldırıldı.'
                : 'Hareketsiz personel kartı listeden kaldırıldı; arşiv kaydı korundu.');
        } catch (Throwable $e) {
            flash('error',$e->getMessage());
            redirect('magaza-veresiye.php?person=' . $sourceId . '&focus=person');
        }
        redirect('magaza-veresiye.php' . ($transfer?'?person=' . $targetId . '&focus=person':''));
    }

    if ($action === 'return_item') {
        $personId = (int)($_POST['person_id'] ?? 0);
        try {
            $result = pv_return_save(
                $personId,
                (int)($_POST['sale_item_id'] ?? 0),
                decimal_from_input($_POST['quantity'] ?? 0),
                (string)($_POST['reason'] ?? ''),
                (string)($_POST['source_token'] ?? '')
            );
            flash('success', !empty($result['duplicate']) ? 'Bu iade zaten kaydedilmişti.' : 'Ürün iadesi kaydedildi; veresiye borcu ve stok güncellendi.');
        } catch (Throwable $e) {
            flash('error', $e->getMessage());
        }
        redirect('magaza-veresiye.php?person=' . $personId . '&focus=person');
    }

    if ($action === 'add_person') {
        $name = preg_replace('/\s+/u', ' ', trim((string)($_POST['full_name'] ?? '')));
        $notes = trim((string)($_POST['notes'] ?? ''));
        if (mb_strlen($name, 'UTF-8') < 3) {
            flash('error', 'Personelin adı ve soyadı zorunludur.');
            redirect('magaza-veresiye.php');
        }

        $searchName = pv_normalize_name($name);
        $existingStmt = db()->prepare('SELECT id,full_name,is_active FROM store_credit_people WHERE search_name=? LIMIT 1');
        $existingStmt->execute([$searchName]);
        $existing = $existingStmt->fetch() ?: null;
        if ($existing) {
            flash('error', 'Bu kişi zaten kayıtlı: ' . (string)$existing['full_name'] . '. İkinci personel kartı açılmadı.');
            redirect('magaza-veresiye.php?person=' . (int)$existing['id'] . '&focus=person');
        }

        try {
            db()->prepare('INSERT INTO store_credit_people (full_name,search_name,notes,is_active,created_by,created_at,updated_at) VALUES (?,?,?,1,?,?,?)')
                ->execute([$name, $searchName, $notes ?: null, current_user()['id'] ?? null, now(), now()]);
            $id = (int)db()->lastInsertId();
            audit_action('magaza_personel_veresiye', $id, 'personel_eklendi', null, ['full_name'=>$name,'notes'=>$notes], $name);
            flash('success', 'Personel eklendi: ' . $name);
            redirect('magaza-veresiye.php?person=' . $id . '&focus=person');
        } catch (Throwable $e) {
            $existingStmt = db()->prepare('SELECT id,full_name FROM store_credit_people WHERE search_name=? LIMIT 1');
            $existingStmt->execute([$searchName]);
            $existing = $existingStmt->fetch() ?: null;
            if ($existing) {
                flash('error', 'Bu kişi zaten kayıtlı: ' . (string)$existing['full_name'] . '. İkinci personel kartı açılmadı.');
                redirect('magaza-veresiye.php?person=' . (int)$existing['id'] . '&focus=person');
            }
            throw $e;
        }
    }

    if ($action === 'add_entry') {
        $personId = (int)($_POST['person_id'] ?? 0);
        $type = (string)($_POST['entry_type'] ?? 'payment');
        if ($type !== 'payment') {
            flash('error', 'Manuel veresiye satışı kapalıdır. Veresiye satış yalnızca Barkodlu Satış ekranından oluşturulabilir.');
            redirect('magaza-veresiye.php' . ($personId ? '?person=' . $personId : ''));
        }
        $amount = round(max(0, decimal_from_input($_POST['amount'] ?? 0)), 2);
        $paymentMethod = trim((string)($_POST['payment_method'] ?? ''));
        $date = trim((string)($_POST['entry_date'] ?? date('Y-m-d')));
        $description = trim((string)($_POST['description'] ?? ''));
        $sourceToken = preg_replace('/[^A-Za-z0-9_.:-]/', '', trim((string)($_POST['source_token'] ?? ''))) ?? '';
        if ($sourceToken === '' || strlen($sourceToken) < 20 || strlen($sourceToken) > 100) {
            flash('error', 'Tahsilat güvenlik anahtarı geçersiz. Sayfayı yenileyip tekrar deneyin.');
            redirect('magaza-veresiye.php' . ($personId ? '?person=' . $personId : ''));
        }
        $duplicateStmt = db()->prepare('SELECT id,person_id FROM store_credit_entries WHERE source_token=? LIMIT 1');
        $duplicateStmt->execute([$sourceToken]);
        $duplicateEntry = $duplicateStmt->fetch() ?: null;
        if ($duplicateEntry) {
            flash('success', 'Bu tahsilat zaten kaydedilmişti; ikinci kayıt oluşturulmadı.');
            redirect('magaza-veresiye.php?person=' . (int)$duplicateEntry['person_id']);
        }
        if (!in_array($paymentMethod, ['cash','card'], true)) {
            flash('error', 'Tahsilat için Nakit veya Kart seçmelisiniz.');
            redirect('magaza-veresiye.php?person=' . $personId);
        }
        $person = pv_person($personId);
        if (!$person || $amount <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            flash('error', 'Personel, tarih ve tutarı kontrol edin.');
            redirect('magaza-veresiye.php' . ($personId ? '?person='.$personId : ''));
        }
        $balanceCents = (int)round(((float)$person['balance']) * 100);
        $amountCents = (int)round($amount * 100);
        if ($balanceCents <= 0) {
            flash('error', 'Bu personelin açık borcu bulunmuyor. Tahsilat yapılamaz.');
            redirect('magaza-veresiye.php?person=' . $personId);
        }
        if ($amountCents > $balanceCents) {
            flash('error', 'Kalan borç ' . number_format($balanceCents / 100, 2, ',', '.') . ' TL. Daha fazla ödeme yapılamaz.');
            redirect('magaza-veresiye.php?person=' . $personId);
        }
        db()->beginTransaction();
        try {
            $entryDescription = $description ?: 'Personelden ' . ($paymentMethod === 'cash' ? 'nakit' : 'kart') . ' tahsilat';
            $entryId = pv_guarded_payment_insert($personId, $amount, $date, $paymentMethod, $sourceToken, $entryDescription);
            $dailyBreakdownId = pv_daily_sync($date, $type, $paymentMethod, $amount);
            db()->prepare('UPDATE store_credit_entries SET daily_breakdown_id=?,updated_at=? WHERE id=?')
                ->execute([$dailyBreakdownId, now(), $entryId]);
            db()->commit();
        } catch (Throwable $e) {
            if (db()->inTransaction()) db()->rollBack();
            $duplicateStmt = db()->prepare('SELECT id,person_id FROM store_credit_entries WHERE source_token=? LIMIT 1');
            $duplicateStmt->execute([$sourceToken]);
            $duplicateEntry = $duplicateStmt->fetch() ?: null;
            if ($duplicateEntry) {
                flash('success', 'Bu tahsilat zaten kaydedilmişti; ikinci kayıt oluşturulmadı.');
                redirect('magaza-veresiye.php?person=' . (int)$duplicateEntry['person_id']);
            }
            flash('error', $e->getMessage());
            redirect('magaza-veresiye.php?person=' . $personId);
        }
        audit_action('magaza_personel_veresiye_hareketi', $entryId, 'eklendi', null, ['person_id'=>$personId,'type'=>$type,'amount'=>$amount,'payment_method'=>$paymentMethod,'date'=>$date,'description'=>$description], $person['full_name']);
        flash('success', 'Tahsilat kaydedildi.');
        redirect('magaza-veresiye.php?person=' . $personId);
    }

    if ($action === 'cancel_entry') {
        $id = (int)($_POST['id'] ?? 0);
        $stmt = db()->prepare('SELECT e.*,p.full_name FROM store_credit_entries e JOIN store_credit_people p ON p.id=e.person_id WHERE e.id=? AND e.is_cancelled=0 LIMIT 1');
        $stmt->execute([$id]);
        $entry = $stmt->fetch() ?: null;
        if ($entry) {
            if ((string)($entry['payment_method'] ?? '') === 'owner_private' && !pv_account_admin()) {
                flash('error', 'Özel tahsilatı yalnızca Fatih iptal edebilir.');
                redirect('magaza-veresiye.php?person=' . (int)$entry['person_id']);
            }
            if ((string)$entry['entry_type'] === 'return') {
                flash('error', 'Ürün iadesi bu listeden iptal edilemez; stok ve satış toplamı korunuyor.');
                redirect('magaza-veresiye.php?person=' . (int)$entry['person_id']);
            }
            $linkedSaleId = pv_pos_sale_id_for_credit_entry($id);
            if ($linkedSaleId > 0) {
                flash('error', 'Barkodlu Satıştan oluşan veresiye kaydı buradan iptal edilemez. Satış iptali Barkodlu Satış fişi üzerinden yapılmalıdır.');
                redirect('magaza-veresiye.php?person=' . (int)$entry['person_id']);
            }
            db()->beginTransaction();
            try {
                if ((string)($entry['payment_method'] ?? '') !== 'owner_private') {
                    pv_daily_sync((string)$entry['entry_date'], (string)$entry['entry_type'], (string)($entry['payment_method'] ?? ''), -(float)$entry['amount']);
                }
                db()->prepare('UPDATE store_credit_entries SET is_cancelled=1,cancelled_at=?,cancelled_by=?,cancel_reason=?,updated_at=? WHERE id=?')
                    ->execute([now(), current_user()['id'] ?? null, 'Liste üzerinden iptal edildi', now(), $id]);
                db()->commit();
            } catch (Throwable $e) {
                if (db()->inTransaction()) db()->rollBack();
                throw $e;
            }
            audit_action('magaza_personel_veresiye_hareketi', $id, 'iptal', $entry, ['is_cancelled'=>1], $entry['full_name']);
            flash('success', 'Hareket iptal edildi; kayıt geçmişte korundu.');
            redirect('magaza-veresiye.php?person=' . (int)$entry['person_id']);
        }
        redirect('magaza-veresiye.php');
    }
}

$q = trim((string)($_GET['q'] ?? ''));
$allPeople = db()->query("SELECT p.*, COALESCE(SUM(CASE WHEN e.is_cancelled=0 AND e.entry_type='debt' THEN e.amount WHEN e.is_cancelled=0 AND e.entry_type IN ('payment','return') THEN -e.amount ELSE 0 END),0) AS balance
    FROM store_credit_people p LEFT JOIN store_credit_entries e ON e.person_id=p.id
    WHERE p.is_active=1 GROUP BY p.id ORDER BY p.full_name,p.id")->fetchAll() ?: [];
$people = $allPeople;
if ($q !== '') {
    $key = pv_account_search_key($q);
    $people = array_values(array_filter($allPeople, static function ($person) use ($key) {
        return mb_strpos(pv_account_search_key($person['full_name']),$key,0,'UTF-8') !== false;
    }));
    usort($people,static function ($a,$b) use ($key) {
        $aExact = pv_account_search_key($a['full_name']) === $key ? 0 : 1;
        $bExact = pv_account_search_key($b['full_name']) === $key ? 0 : 1;
        return ($aExact <=> $bExact) ?: strcmp((string)$a['full_name'],(string)$b['full_name']) ?: ((int)$a['id'] <=> (int)$b['id']);
    });
}
$canManagePersonAccounts = pv_account_admin();

$selectedId = (int)($_GET['person'] ?? 0);
if ($selectedId <= 0 && $q !== '' && count($people) === 1) $selectedId = (int)$people[0]['id'];
$selected = $selectedId ? pv_person($selectedId) : null;
if (!$selected) $selectedId = 0;
$accountSnapshot = ($selected && $canManagePersonAccounts) ? pv_account_snapshot(db(),$selectedId) : null;
$accountHasHistory = $accountSnapshot !== null && array_sum(array_map('count',$accountSnapshot)) > 0;
$entrySourceToken = $selected ? pv_entry_token() : '';
$privateCollectionToken = ($selected && $canManagePersonAccounts) ? pv_entry_token() : '';

$peopleIds = array_map(static function ($person) { return (int)$person['id']; }, $people);
$peopleSchedules = pv_credit_schedules($peopleIds, false);
$overdueByPerson = [];
foreach ($peopleSchedules as $personId => $scheduleRows) {
    $overdue = 0.0;
    foreach ($scheduleRows as $scheduleRow) {
        if (!empty($scheduleRow['is_overdue'])) $overdue += (float)$scheduleRow['remaining'];
    }
    $overdueByPerson[(int)$personId] = round($overdue, 2);
}

$selectedSchedule = [];
$selectedOpenDebts = [];
$selectedOverdue = 0.0;
$selectedReturnItems = [];
if ($selected) {
    $selectedReturnItems = array_values(array_filter(pv_return_items($selectedId), static function ($item) {
        return (float)$item['available_quantity'] > 0.0001;
    }));
    $selectedSchedules = pv_credit_schedules([$selectedId], true);
    $selectedSchedule = $selectedSchedules[$selectedId] ?? [];
    foreach ($selectedSchedule as $scheduleRow) {
        if ((float)$scheduleRow['remaining'] <= 0.004) continue;
        $selectedOpenDebts[] = $scheduleRow;
        if (!empty($scheduleRow['is_overdue'])) $selectedOverdue += (float)$scheduleRow['remaining'];
    }
    $selectedOverdue = round($selectedOverdue, 2);
}

$entries = [];
if ($selected) {
    $stmt = db()->prepare('SELECT e.*,u.display_name AS user_name FROM store_credit_entries e LEFT JOIN users u ON u.id=e.created_by WHERE e.person_id=? ORDER BY e.entry_date DESC,e.id DESC');
    $stmt->execute([$selectedId]);
    $entries = $stmt->fetchAll() ?: [];
}
$posSaleEntryMap = pv_pos_sale_entry_map(array_column($entries, 'id'));

$dailySql = "SELECT e.*, p.full_name, u.display_name AS user_name
    FROM store_credit_entries e
    JOIN store_credit_people p ON p.id=e.person_id
    LEFT JOIN users u ON u.id=e.created_by
    WHERE e.is_cancelled=0
      AND NOT (e.entry_type='payment' AND e.payment_method='owner_private')";
$dailyParams = [];
if ($selectedId > 0) {
    $dailySql .= ' AND e.person_id=?';
    $dailyParams[] = $selectedId;
}
$dailySql .= ' ORDER BY e.entry_date DESC, e.id DESC LIMIT 200';
$stmt = db()->prepare($dailySql);
$stmt->execute($dailyParams);
$dailyRows = $stmt->fetchAll() ?: [];
$dailyGroups = [];
foreach ($dailyRows as $dailyRow) {
    $day = (string)$dailyRow['entry_date'];
    if (!isset($dailyGroups[$day])) {
        $dailyGroups[$day] = ['debt'=>0.0, 'payment'=>0.0, 'return'=>0.0, 'items'=>[]];
    }
    if (($dailyRow['entry_type'] ?? '') === 'debt') $dailyGroups[$day]['debt'] += (float)$dailyRow['amount'];
    elseif (($dailyRow['entry_type'] ?? '') === 'payment') $dailyGroups[$day]['payment'] += (float)$dailyRow['amount'];
    elseif (($dailyRow['entry_type'] ?? '') === 'return') $dailyGroups[$day]['return'] += (float)$dailyRow['amount'];
    $dailyGroups[$day]['items'][] = $dailyRow;
}

$totals = db()->query("SELECT COUNT(DISTINCT p.id) AS people,
    COALESCE(SUM(CASE WHEN e.is_cancelled=0 AND e.entry_type='debt' THEN e.amount WHEN e.is_cancelled=0 AND e.entry_type IN ('payment','return') THEN -e.amount ELSE 0 END),0) AS balance
    FROM store_credit_people p LEFT JOIN store_credit_entries e ON e.person_id=p.id WHERE p.is_active=1")->fetch() ?: ['people'=>0,'balance'=>0];

page_header('Personel Veresiye', 'magaza');
?>
<style>
body.store-sales-user .main>.pv-head{display:flex!important}
body.store-sales-user .main>.pv-summary{display:grid!important}
body.store-sales-user .main>.pv-grid{display:grid!important}
body.store-sales-user .main>.pv-daily{display:grid!important}
body.store-sales-user .main>.alert{display:block!important}
.pv-head{display:flex;align-items:center;justify-content:space-between;gap:14px;margin-bottom:16px}.pv-head h2{margin:0}.pv-head p{margin:5px 0 0;color:#67736b}.pv-summary{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;margin-bottom:16px}.pv-summary article{padding:15px;border:1px solid #dbe5de;border-radius:15px;background:#fff}.pv-summary span{font-size:12px;font-weight:850;color:#68756d}.pv-summary strong{display:block;margin-top:6px;font-size:24px}.pv-grid{display:grid;grid-template-columns:minmax(290px,.72fr) minmax(460px,1.28fr);gap:16px}.pv-form{display:grid;gap:10px;padding:16px}.pv-form label{display:grid;gap:5px;font-size:12px;font-weight:850}.pv-form input,.pv-form select,.pv-form textarea{width:100%;min-height:42px;border:1px solid #d8e1da;border-radius:11px;padding:8px 10px;box-sizing:border-box}.pv-search{display:grid;grid-template-columns:1fr auto;gap:8px;padding:14px}.pv-person-list{display:grid;gap:8px;padding:0 14px 14px}.pv-person{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:12px;border:1px solid #e0e7e2;border-radius:12px;text-decoration:none;color:inherit}.pv-person:hover{background:#f4faf6}#person-detail{scroll-margin-top:10px}.pv-person.is-selected{border-color:#a8c9b2;background:#f7fbf8}.pv-inline-detail{margin:2px 0 8px;border-color:#cfe0d4;box-shadow:none}.pv-person strong,.pv-person span{display:block}.pv-person small{color:#6a766e}.pv-person-meta{display:grid;gap:4px}.pv-overdue-note{color:#a33f35!important;font-weight:900}.pv-debt{color:#a33f35}.pv-paid{color:#176536}.pv-cancelled{opacity:.55;background:#faf8f4}.pv-open-debts{display:grid;gap:10px;padding:0 16px 16px}.pv-open-note{margin:0;padding:10px 12px;border:1px solid #ead7b0;border-radius:11px;background:#fffaf0;color:#765b2e;font-size:11px;line-height:1.45}.pv-receipt-card{display:grid;gap:10px;padding:13px;border:1px solid #dfe7e1;border-radius:14px;background:#fbfdfb}.pv-receipt-card.is-overdue{border-color:#e4b3ad;background:#fff8f7}.pv-receipt-head{display:flex;justify-content:space-between;gap:12px;align-items:flex-start}.pv-receipt-head>div{display:grid;gap:3px}.pv-receipt-head strong{font-size:14px}.pv-receipt-head small{color:#718078;font-size:10px}.pv-status{display:inline-flex;align-items:center;padding:5px 8px;border-radius:999px;background:#edf5ef;color:#24623b;font-size:9px;font-weight:900;white-space:nowrap}.pv-status.is-overdue{background:#fde5e2;color:#9a3028}.pv-receipt-items{display:grid;gap:6px}.pv-receipt-item{display:grid;grid-template-columns:1fr auto;gap:10px;padding:7px 9px;border-radius:9px;background:#f3f7f4;font-size:10px}.pv-receipt-item span{min-width:0}.pv-receipt-item small{display:block;color:#78837c;margin-top:2px}.pv-receipt-totals{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:7px}.pv-receipt-totals span{display:grid;gap:3px;padding:8px;border-radius:9px;background:#f5f3ee;font-size:9px;color:#6d665c}.pv-receipt-totals strong{font-size:11px;color:#26362c}.pv-receipt-actions{display:flex;justify-content:flex-end}.pv-receipt-actions .btn{min-height:34px;padding:7px 11px}.pv-daily{display:grid;gap:12px;margin-top:16px}.pv-daily-head{display:flex;justify-content:space-between;align-items:flex-end;gap:12px}.pv-daily-head h3{margin:0}.pv-daily-head p{margin:4px 0 0;color:#6a766e}.pv-day{border:1px solid #dce5df;border-radius:14px;background:#fff;overflow:hidden}.pv-day-head{display:grid;grid-template-columns:1fr auto auto auto;gap:10px;align-items:center;padding:12px 14px;background:#f5f9f6}.pv-day-head strong{font-size:14px}.pv-day-head span{font-size:11px;font-weight:850}.pv-day-net{color:#704c26}.pv-day-items{display:grid}.pv-day-item{display:grid;grid-template-columns:minmax(150px,1fr) 120px minmax(180px,1.4fr) 110px;gap:10px;align-items:center;padding:10px 14px;border-top:1px solid #edf1ee}.pv-day-item small{display:block;color:#78837c;margin-top:2px}.pv-day-item .right{text-align:right;font-weight:900}.pv-type-debt{color:#a33f35}.pv-type-payment{color:#176536}@media(max-width:760px){body.store-sales-user .main>.pv-grid,.pv-grid,.pv-summary{grid-template-columns:1fr}.pv-head{align-items:flex-start;flex-direction:column}.pv-search{grid-template-columns:1fr}.pv-search .btn{width:100%}.pv-receipt-head{display:grid}.pv-receipt-totals{grid-template-columns:1fr 1fr}.pv-receipt-actions .btn{width:100%}.pv-day-head{grid-template-columns:1fr 1fr}.pv-day-item{grid-template-columns:1fr auto}.pv-day-item .pv-day-desc{grid-column:1/-1}.pv-day-item .right{grid-column:2;grid-row:1}.pv-daily-head{align-items:flex-start;flex-direction:column}}
</style>
<style>
.pv-returns{display:grid;gap:10px;padding:0 16px 16px}.pv-returns h4{margin:0;color:#173f29}.pv-return-row{display:grid;gap:9px;padding:12px;border:1px solid #d9e5dc;border-radius:12px;background:#f8fcf9}.pv-return-row>div{display:grid;gap:3px}.pv-return-row small{color:#66736b}.pv-return-row form{display:grid;grid-template-columns:110px minmax(160px,1fr) auto;gap:8px;align-items:end}.pv-return-row label{display:grid;gap:4px;font-size:11px;font-weight:800}.pv-return-row input{width:100%;min-height:36px;border:1px solid #d8e1da;border-radius:9px;padding:6px 8px}.pv-return-row button{min-height:36px}.pv-return-row button:disabled{opacity:.55;cursor:not-allowed}@media(max-width:760px){.pv-return-row form{grid-template-columns:1fr}.pv-return-row button{width:100%}}
.pv-receipt-totals{grid-template-columns:repeat(5,minmax(0,1fr))}.pv-day-head{grid-template-columns:1fr repeat(4,auto)}@media(max-width:760px){.pv-receipt-totals{grid-template-columns:1fr 1fr}.pv-day-head{grid-template-columns:1fr 1fr}}
</style>
<section class="pv-head"><div><h2>Personel Veresiye</h2><p>Fabrika çalışanlarının veresiye alışverişlerini, ürün iadelerini ve ödemelerini kişi bazında takip et.</p></div><a class="btn btn-secondary" href="magaza.php">Mağazaya dön</a></section>
<section class="pv-summary">
  <article><span>Kayıtlı personel</span><strong><?php echo e((int)$totals['people']); ?></strong></article>
  <article><span>Toplam açık veresiye</span><strong class="<?php echo (float)$totals['balance']>0?'pv-debt':'pv-paid'; ?>"><?php echo e(money((float)$totals['balance'])); ?></strong></article>
</section>
<section class="pv-grid">
  <div>
    <article class="panel-card">
      <div class="card-head"><h3>Personel ara</h3></div>
      <form class="pv-search" method="get"><input name="q" value="<?php echo e($q); ?>" placeholder="Ad veya soyad yaz"><button class="btn btn-secondary">Ara</button></form>
      <div class="pv-person-list">
        <?php if(!$people): ?><p class="empty"><?php echo $q!==''?'Aramaya uygun personel bulunamadı.':'Henüz personel eklenmedi.'; ?></p><?php endif; ?>
        <?php foreach($people as $person): $personOverdue=(float)($overdueByPerson[(int)$person['id']]??0); $personBalance=(float)$person['balance']; $personIsSelected=(int)$person['id']===$selectedId; ?><a class="pv-person<?php echo $personIsSelected?' is-selected':''; ?>" data-pv-person-link data-pv-person-id="<?php echo e((int)$person['id']); ?>" <?php if($personIsSelected): ?>data-pv-selected="1" aria-expanded="true"<?php endif; ?> href="magaza-veresiye.php?person=<?php echo e($person['id']); ?>&focus=person"><span class="pv-person-meta"><strong><?php echo e($person['full_name']); ?></strong><small><?php echo e($person['notes'] ?: 'Personel veresiye kartı'); ?><?php if($canManagePersonAccounts): ?> · Kart #<?php echo e((int)$person['id']); ?><?php endif; ?></small><?php if($personOverdue>0.004): ?><small class="pv-overdue-note">Gecikmiş: <?php echo e(money($personOverdue)); ?></small><?php endif; ?><?php if($personBalance < -0.004): ?><small class="pv-overdue-note">Fazla tahsilat: <?php echo e(money(abs($personBalance))); ?> · Kontrol gerekli</small><?php endif; ?></span><strong class="<?php echo $personBalance>0?'pv-debt':'pv-paid'; ?>"><?php echo e(money($personBalance)); ?></strong></a><?php endforeach; ?>
      </div>
    </article>
    <article class="panel-card" style="margin-top:16px">
      <div class="card-head"><h3>Yeni personel</h3></div>
      <form method="post" class="pv-form"><?php echo csrf_field(); ?><input type="hidden" name="action" value="add_person">
        <label>Adı ve soyadı<input name="full_name" required placeholder="Personelin adı soyadı"></label>
        <label>Not<input name="notes" placeholder="Bölüm veya kısa açıklama"></label>
        <button class="btn btn-primary" type="submit">Personeli ekle</button>
      </form>
    </article>
  </div>
  <article class="panel-card" id="person-detail" data-pv-person-detail>
    <?php if(!$selected): ?>
      <div class="card-head"><h3>Veresiye hareketleri</h3></div><p class="empty">İsim aramasından bir personel seç veya yeni personel ekle.</p>
    <?php else: ?>
      <div class="card-head"><div><h3><?php echo e($selected['full_name']); ?></h3><span>Kişi bazında veresiye, fiş, iade ve ödeme geçmişi</span></div><div><strong class="<?php echo (float)$selected['balance']>0?'pv-debt':'pv-paid'; ?>"><?php echo e(money((float)$selected['balance'])); ?> kalan</strong><?php if($selectedOverdue>0.004): ?><small class="pv-overdue-note">Gecikmiş: <?php echo e(money($selectedOverdue)); ?></small><?php endif; ?><?php if((float)$selected['balance'] < -0.004): ?><small class="pv-overdue-note">Fazla tahsilat <?php echo e(money(abs((float)$selected['balance']))); ?> · Yeni tahsilat kapalı</small><?php endif; ?></div></div>
      <?php if($canManagePersonAccounts && (float)$selected['balance']>0.004): ?>
      <div style="padding:0 16px 16px">
        <details style="border:1px solid #d9c994;border-radius:12px;padding:10px;background:#fffdf5">
          <summary style="cursor:pointer;font-weight:850;color:#6a4c16">Fatih özel tahsilatı · borçtan düş</summary>
          <form method="post" class="pv-form" onsubmit="return confirm('Girilen tutar personelin açık borcundan özel tahsilat olarak düşülecek. Günlük mağaza ve Barkodlu Satış toplamları değişmeyecek. Onaylıyor musunuz?');">
            <?php echo csrf_field(); ?><input type="hidden" name="action" value="private_collection"><input type="hidden" name="person_id" value="<?php echo e($selectedId); ?>"><input type="hidden" name="expected_balance_cents" value="<?php echo e((int)round((float)$selected['balance'] * 100)); ?>"><input type="hidden" name="source_token" value="<?php echo e($privateCollectionToken); ?>">
            <p class="pv-open-note">Açık borç: <strong><?php echo e(money((float)$selected['balance'])); ?></strong>. Bu tutarın istediğiniz kadarını tahsil edebilirsiniz; kalan borç korunur. İşlem personel geçmişinde görünür; günlük mağaza, barkodlu satış ve kasa/banka toplamlarına eklenmez.</p>
            <label>Tahsil edilen tutar<input data-money-input name="amount" type="text" inputmode="decimal" required placeholder="0,00"></label>
            <label>Tahsilat açıklaması<textarea name="description" rows="2" required minlength="5" maxlength="500" placeholder="Tahsilatın kimden, nasıl ve nerede alındığını yazın"></textarea></label>
            <button class="btn btn-primary" type="submit">Tutarı borçtan düş</button>
          </form>
        </details>
      </div>
      <?php endif; ?>
      <?php if($canManagePersonAccounts): ?>
      <div style="display:grid;gap:8px;padding:0 16px 16px">
        <small class="muted">Kart #<?php echo e($selectedId); ?> · <?php echo e(count($accountSnapshot['sales'])); ?> fiş · <?php echo e(count($accountSnapshot['entries'])); ?> hareket</small>
        <details style="border:1px solid #dbe5de;border-radius:12px;padding:10px">
          <summary style="cursor:pointer;font-weight:850;color:#16482e">⇄ Hesabı Aktar</summary>
          <form method="post" class="pv-form" onsubmit="return confirm('Seçili kartın tüm fişleri, borçları, tahsilatları ve iadeleri hedef karta aktarılacak. Eski kart arşivlenip listeden kaldırılacak. Onaylıyor musunuz?');">
            <?php echo csrf_field(); ?><input type="hidden" name="action" value="transfer_person_account"><input type="hidden" name="person_id" value="<?php echo e($selectedId); ?>">
            <p class="pv-open-note">Kaynak: <?php echo e($selected['full_name']); ?> (#<?php echo e($selectedId); ?>) · Kalan <?php echo e(money((float)$selected['balance'])); ?>. Tüm geçmiş hedef karta taşınır; kasa, stok ve gün sonu toplamları değişmez.</p>
            <label>Aktarılacak doğru personel<select name="target_person_id" required><option value="">Hedef personeli seçin</option><?php foreach($allPeople as $targetPerson): if((int)$targetPerson['id']===$selectedId) continue; ?><option value="<?php echo e((int)$targetPerson['id']); ?>"><?php echo e($targetPerson['full_name']); ?> (#<?php echo e((int)$targetPerson['id']); ?>) — <?php echo e(money((float)$targetPerson['balance'])); ?></option><?php endforeach; ?></select></label>
            <label>Aktarım nedeni<input name="reason" required minlength="6" maxlength="300" placeholder="Örn. Mükerrer açılan personel kartı"></label>
            <button class="btn btn-primary" type="submit">Hesabı Aktar ve Eski Kartı Kaldır</button>
          </form>
        </details>
        <details style="border:1px solid #e4b3ad;border-radius:12px;padding:10px">
          <summary style="cursor:pointer;font-weight:850;color:#a33f35">İsmi Sil</summary>
          <?php if($accountHasHistory): ?><p class="pv-open-note">Bu kartta hareket veya fiş var. Geçmişi korumak için önce Hesabı Aktar seçeneğini kullanın.</p>
          <?php else: ?><form method="post" class="pv-form" onsubmit="return confirm('Bu hareketsiz personel kartı arşivlenip listeden kaldırılacak. Onaylıyor musunuz?');">
            <?php echo csrf_field(); ?><input type="hidden" name="action" value="archive_person_account"><input type="hidden" name="person_id" value="<?php echo e($selectedId); ?>">
            <label>Silme nedeni<input name="reason" required minlength="6" maxlength="300" placeholder="Örn. Yanlış açılan isim"></label>
            <button class="btn btn-secondary" style="color:#a33f35" type="submit">İsmi Sil (Arşivle)</button>
          </form><?php endif; ?>
        </details>
      </div>
      <?php endif; ?>
      <div class="pv-returns">
        <h4>Ürün iadesi</h4>
        <p class="pv-open-note">Yalnız bu personelin veresiye fişinde aldığı ürünler iade edilir. İade tutarı açık borcu aşamaz; nakit veya karttan para çıkışı oluşmaz.</p>
        <?php if(!$selectedReturnItems): ?><p class="empty">İadeye uygun fiş ürünü bulunmuyor.</p><?php endif; ?>
        <?php foreach($selectedReturnItems as $returnItem): ?>
          <article class="pv-return-row">
            <div><strong><?php echo e($returnItem['product_name']); ?></strong><small><?php echo e($returnItem['receipt_no']); ?> · <?php echo e(tr_date($returnItem['sale_date'])); ?> · Alınan: <?php echo e((string)(float)$returnItem['quantity']); ?> · Önce iade: <?php echo e((string)(float)$returnItem['returned_quantity']); ?> · Kalan: <?php echo e((string)(float)$returnItem['available_quantity']); ?></small><small>Fişteki indirim sonrası ürün tutarı: <?php echo e(money((float)$returnItem['net_line_cents']/100)); ?> TL</small></div>
            <form method="post" onsubmit="return confirm('Bu ürün iade edilip bedeli personelin veresiye borcundan düşülsün mü?');">
              <?php echo csrf_field(); ?><input type="hidden" name="action" value="return_item"><input type="hidden" name="person_id" value="<?php echo e($selectedId); ?>"><input type="hidden" name="sale_item_id" value="<?php echo e((int)$returnItem['sale_item_id']); ?>"><input type="hidden" name="source_token" value="<?php echo e(pv_entry_token()); ?>">
              <label>İade adedi<input type="number" name="quantity" min="0.001" max="<?php echo e((string)(float)$returnItem['available_quantity']); ?>" step="0.001" value="<?php echo e((string)min(1,(float)$returnItem['available_quantity'])); ?>" required></label>
              <label>İade açıklaması<input name="reason" maxlength="300" placeholder="Ürün iadesi"></label>
              <button class="btn btn-secondary" type="submit" <?php echo (float)$selected['balance']<=0.004?'disabled':''; ?>>İade et</button>
            </form>
          </article>
        <?php endforeach; ?>
      </div>
      <div class="pv-open-debts">
        <p class="pv-open-note">Veresiye fişinin gecikme tarihi, alışveriş tarihini takip eden ayın 6'sıdır. Tahsilatlar en eski açık fişten başlayarak düşülür.</p>
        <?php if(!$selectedOpenDebts): ?><p class="empty">Bu personelin açık veresiye fişi bulunmuyor.</p><?php endif; ?>
        <?php foreach($selectedOpenDebts as $debt): ?>
          <article class="pv-receipt-card <?php echo !empty($debt['is_overdue'])?'is-overdue':''; ?>">
            <div class="pv-receipt-head">
              <div>
                <strong><?php echo e($debt['receipt_no'] ?: 'Eski veresiye kaydı'); ?></strong>
                <small>Alışveriş: <?php echo e(tr_date((string)($debt['sale_date'] ?? $debt['entry_date']))); ?><?php if(!empty($debt['sale_time'])): ?> · <?php echo e(substr((string)$debt['sale_time'],0,5)); ?><?php endif; ?></small>
                <small>Vade / gecikme başlangıcı: <?php echo e($debt['due_date'] ? tr_date($debt['due_date']) : '-'); ?></small>
              </div>
              <span class="pv-status <?php echo !empty($debt['is_overdue'])?'is-overdue':''; ?>"><?php echo !empty($debt['is_overdue'])?'Gecikmiş':'Vade bekliyor'; ?></span>
            </div>
            <div class="pv-receipt-items">
              <?php if(!empty($debt['items'])): ?>
                <?php foreach($debt['items'] as $item): ?>
                  <div class="pv-receipt-item"><span><strong><?php echo e($item['product_name']); ?></strong><small><?php echo e(number_format((float)$item['quantity'], ((float)$item['quantity'] == floor((float)$item['quantity'])) ? 0 : 2, ',', '.')); ?> × <?php echo e(money((float)$item['unit_price'])); ?><?php if(!empty($item['barcode'])): ?> · <?php echo e($item['barcode']); ?><?php endif; ?></small></span><strong><?php echo e(money((float)$item['line_total'])); ?></strong></div>
                <?php endforeach; ?>
              <?php else: ?>
                <div class="pv-receipt-item"><span><strong><?php echo e($debt['description'] ?: 'Ürün ayrıntısı bulunmuyor'); ?></strong><small>Bu kayıt eski sistemden gelmiş olabilir.</small></span></div>
              <?php endif; ?>
            </div>
            <div class="pv-receipt-totals">
              <span>Fiş toplamı<strong><?php echo e(money((float)$debt['amount'])); ?></strong></span>
              <span>İade<strong><?php echo e(money((float)$debt['returned'])); ?></strong></span>
              <span>Bu fişe düşen ödeme<strong><?php echo e(money((float)$debt['paid'])); ?></strong></span>
              <span>Kalan<strong class="<?php echo !empty($debt['is_overdue'])?'pv-debt':''; ?>"><?php echo e(money((float)$debt['remaining'])); ?></strong></span>
              <span>Durum<strong><?php echo !empty($debt['is_overdue'])?'Gecikmiş':'Açık'; ?></strong></span>
            </div>
            <?php if((int)$debt['sale_id']>0): ?><div class="pv-receipt-actions"><a class="btn btn-secondary" href="barkod-fis.php?id=<?php echo e((int)$debt['sale_id']); ?>" target="_blank" rel="noopener">Fişi Aç · Ne Aldığını Gör</a></div><?php endif; ?>
          </article>
        <?php endforeach; ?>
      </div>
      <form method="post" class="pv-form" data-pv-entry-form<?php echo (float)$selected['balance']<=0.004?' data-pv-payment-disabled="1"':''; ?>><?php echo csrf_field(); ?><input type="hidden" name="action" value="add_entry"><input type="hidden" name="person_id" value="<?php echo e($selected['id']); ?>"><input type="hidden" name="entry_type" value="payment"><input type="hidden" name="source_token" value="<?php echo e($entrySourceToken); ?>">
        <div class="two-col"><label>İşlem<input value="Ödeme / tahsilat" readonly></label><label>Tutar<input data-money-input name="amount" inputmode="decimal" required placeholder="0,00"></label></div>
        <label id="pv-payment-method">Tahsilat şekli<select name="payment_method" required><option value="">Nakit veya kart seç</option><option value="cash">Nakit</option><option value="card">Kart / POS</option></select><small>Veresiye satışları yalnızca Barkodlu Satış ekranından oluşur.</small></label>
        <div class="two-col"><label>Tarih<input type="date" name="entry_date" value="<?php echo e(date('Y-m-d')); ?>" required></label><label>Açıklama<input name="description" placeholder="Ödeme açıklaması"></label></div>
        <button class="btn btn-primary" type="submit" data-pv-submit <?php echo (float)$selected['balance']<=0.004?'disabled':''; ?>><?php echo (float)$selected['balance']<=0.004?'Açık borç yok':'Tahsilatı kaydet'; ?></button>
      </form>
      <div class="table-wrap"><table><thead><tr><th>Tarih</th><th>İşlem</th><th>Açıklama</th><th class="right">Borç</th><th class="right">Ödeme / İade</th><th></th></tr></thead><tbody>
        <?php if(!$entries): ?><tr><td colspan="6" class="empty">Bu personelin henüz hareketi yok.</td></tr><?php endif; ?>
        <?php foreach($entries as $entry):
          $cancelled = (int)$entry['is_cancelled'] === 1;
          $privateCollection = (string)($entry['payment_method'] ?? '') === 'owner_private';
          $linkedPosSaleId = (int)($posSaleEntryMap[(int)$entry['id']] ?? 0);
          $entryLabel = $entry['entry_type'] === 'debt' ? 'Veresiye' : ($entry['entry_type'] === 'return' ? 'Ürün iadesi' : ($privateCollection ? 'Özel tahsilat' : 'Tahsilat'));
        ?>
        <tr class="<?php echo $cancelled?'pv-cancelled':''; ?>">
          <td><?php echo e(tr_date($entry['entry_date'])); ?></td>
          <td><?php echo $cancelled ? badge('İptal','neutral') : badge($entryLabel,$entry['entry_type']==='debt'?'warning':'success'); ?></td>
          <td><?php echo e($entry['description'] ?: '-'); ?><small><?php echo e($entry['user_name'] ?: '-'); ?><?php if($privateCollection): ?> · Gün sonuna yansımaz<?php endif; ?></small></td>
          <td class="right"><?php echo !$cancelled&&$entry['entry_type']==='debt'?e(money((float)$entry['amount'])):'-'; ?></td>
          <td class="right"><?php echo !$cancelled&&in_array($entry['entry_type'],['payment','return'],true)?e(money((float)$entry['amount'])):'-'; ?></td>
          <td><?php if(!$cancelled&&$linkedPosSaleId>0): ?><?php echo badge('Satışa bağlı','neutral'); ?><?php elseif(!$cancelled&&$entry['entry_type']==='return'): ?><?php echo badge('İadeye bağlı','neutral'); ?><?php elseif(!$cancelled&&can_manage_store_sales()&&(!$privateCollection||$canManagePersonAccounts)): ?><form method="post" onsubmit="return confirm('Bu hareket iptal edilsin mi? Kayıt silinmez.');"><?php echo csrf_field(); ?><input type="hidden" name="action" value="cancel_entry"><input type="hidden" name="id" value="<?php echo e($entry['id']); ?>"><button>İptal</button></form><?php endif; ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody></table></div>
    <?php endif; ?>
  </article>
</section>

<section class="panel-card pv-daily">
  <div class="pv-daily-head">
    <div><h3>Günlük Personel Veresiye Hareketleri</h3><p><?php echo $selected ? e($selected['full_name']) . ' için günlük alışveriş, ürün iadesi ve tahsilat hareketleri.' : 'Tüm personelin günlük alışveriş, ürün iadesi ve tahsilat hareketleri.'; ?></p></div>
    <?php if($selected): ?><a class="btn btn-secondary" href="magaza-veresiye.php">Tüm personeli göster</a><?php endif; ?>
  </div>
  <?php if(!$dailyGroups): ?><p class="empty">Gösterilecek günlük hareket yok.</p><?php endif; ?>
  <?php foreach($dailyGroups as $day=>$group): $net=(float)$group['debt']-(float)$group['payment']-(float)$group['return']; ?>
    <article class="pv-day">
      <div class="pv-day-head">
        <strong><?php echo e(tr_date($day)); ?></strong>
        <span class="pv-debt">Veresiye: <?php echo e(money((float)$group['debt'])); ?></span>
        <span class="pv-paid">Tahsilat: <?php echo e(money((float)$group['payment'])); ?></span>
        <span class="pv-paid">İade: <?php echo e(money((float)$group['return'])); ?></span>
        <span class="pv-day-net">Net: <?php echo e(money($net)); ?></span>
      </div>
      <div class="pv-day-items">
        <?php foreach($group['items'] as $item): ?>
          <div class="pv-day-item">
            <div><strong><?php echo e($item['full_name']); ?></strong><small><?php echo e($item['user_name'] ?: '-'); ?></small></div>
            <div class="<?php echo $item['entry_type']==='debt'?'pv-type-debt':'pv-type-payment'; ?>"><strong><?php echo $item['entry_type']==='debt'?'Veresiye alışveriş':($item['entry_type']==='return'?'Ürün iadesi':'Tahsilat'); ?></strong><?php if($item['entry_type']==='payment'): ?><small><?php echo ($item['payment_method'] ?? '')==='cash'?'Nakit':'Kart / POS'; ?></small><?php endif; ?></div>
            <div class="pv-day-desc"><?php echo e($item['description'] ?: '-'); ?></div>
            <div class="right <?php echo $item['entry_type']==='debt'?'pv-type-debt':'pv-type-payment'; ?>"><?php echo e(money((float)$item['amount'])); ?></div>
          </div>
        <?php endforeach; ?>
      </div>
    </article>
  <?php endforeach; ?>
</section>

<script>
(function(){
  var params = new URLSearchParams(window.location.search);
  var detail = document.querySelector('[data-pv-person-detail]');
  var isMobile = window.matchMedia('(max-width: 760px)').matches;
  var selectedLink = document.querySelector('[data-pv-person-link][data-pv-selected="1"]');

  if (isMobile && detail && selectedLink) {
    detail.classList.add('pv-inline-detail');
    selectedLink.insertAdjacentElement('afterend', detail);
    detail.hidden = false;
    selectedLink.setAttribute('aria-expanded', 'true');

    if (params.get('focus') === 'person') {
      window.setTimeout(function(){
        selectedLink.scrollIntoView({behavior:'auto', block:'start'});
      }, 30);
    }

    selectedLink.addEventListener('click', function(event){
      event.preventDefault();
      var willOpen = detail.hidden;
      detail.hidden = !willOpen;
      selectedLink.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
      selectedLink.classList.toggle('is-selected', willOpen);
      if (willOpen) {
        window.setTimeout(function(){
          selectedLink.scrollIntoView({behavior:'auto', block:'start'});
        }, 0);
      }
    });
  }

  document.querySelectorAll('[data-pv-entry-form]').forEach(function(form){
    form.addEventListener('submit', function(){
      var button = form.querySelector('[data-pv-submit]');
      if (!button || button.disabled) return;
      button.disabled = true;
      button.textContent = 'Kaydediliyor…';
    });
  });
})();
</script>
<?php page_footer(); ?>
