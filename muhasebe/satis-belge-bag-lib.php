<?php
// One invoice / one dispatch. No financial values are copied or reconciled implicitly.
function satis_bag_ensure(): void
{
    $pdo = db();
    $pdo->exec("CREATE TABLE IF NOT EXISTS sale_document_links (
        invoice_id INTEGER PRIMARY KEY, dispatch_id INTEGER NOT NULL UNIQUE,
        movement_source TEXT NOT NULL DEFAULT '', created_by INTEGER, created_at TEXT NOT NULL
    )");
    $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
    // Bir sevk fişinin birden çok mağaza faturasına ait olması yalnızca belge
    // referansıdır. Bu tablo cari hareketi paylaşmaz veya oluşturmaz.
    $pdo->exec("CREATE TABLE IF NOT EXISTS dispatch_invoice_references (
        invoice_id INTEGER PRIMARY KEY, dispatch_id INTEGER NOT NULL,
        created_by INTEGER, created_at TEXT NOT NULL,
        FOREIGN KEY(invoice_id) REFERENCES invoices(id) ON DELETE RESTRICT,
        FOREIGN KEY(dispatch_id) REFERENCES warehouse_dispatches(id) ON DELETE RESTRICT
    )");
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_dispatch_invoice_refs_dispatch ON dispatch_invoice_references(dispatch_id)');
    if (!in_array('invoices', $tables, true) || !in_array('warehouse_dispatches', $tables, true)) return;
    $pdo->exec("CREATE TRIGGER IF NOT EXISTS dispatch_invoice_ref_guard_invoice BEFORE UPDATE ON invoices
        WHEN EXISTS(SELECT 1 FROM dispatch_invoice_references WHERE invoice_id=OLD.id)
        AND (NEW.cari_id IS NOT OLD.cari_id OR NEW.direction IS NOT OLD.direction
          OR NEW.invoice_no IS NOT OLD.invoice_no OR NEW.total_amount IS NOT OLD.total_amount
          OR NEW.currency IS NOT OLD.currency OR NEW.is_cancelled IS NOT OLD.is_cancelled
          OR NEW.cari_movement_id IS NOT OLD.cari_movement_id)
        BEGIN SELECT RAISE(ABORT, 'Önce sevk fişindeki çoklu fatura bağlantısını kaldırın.'); END");
    $pdo->exec("CREATE TRIGGER IF NOT EXISTS dispatch_invoice_ref_guard_dispatch BEFORE UPDATE ON warehouse_dispatches
        WHEN EXISTS(SELECT 1 FROM dispatch_invoice_references WHERE dispatch_id=OLD.id)
        AND (NEW.cari_id IS NOT OLD.cari_id OR NEW.total IS NOT OLD.total
          OR NEW.currency IS NOT OLD.currency OR NEW.is_cancelled IS NOT OLD.is_cancelled
          OR NEW.posted_to_cari IS NOT OLD.posted_to_cari)
        BEGIN SELECT RAISE(ABORT, 'Önce sevk fişindeki çoklu fatura bağlantısını kaldırın.'); END");
    $pdo->exec("CREATE TRIGGER IF NOT EXISTS dispatch_invoice_ref_guard_movement BEFORE UPDATE ON movements
        WHEN EXISTS(SELECT 1 FROM dispatch_invoice_references r JOIN invoices i ON i.id=r.invoice_id WHERE i.cari_movement_id=OLD.id)
        AND (NEW.cari_id IS NOT OLD.cari_id OR NEW.amount IS NOT OLD.amount
          OR NEW.currency IS NOT OLD.currency OR NEW.movement_type IS NOT OLD.movement_type
          OR NEW.is_cancelled IS NOT OLD.is_cancelled)
        BEGIN SELECT RAISE(ABORT, 'Önce sevk fişindeki çoklu fatura bağlantısını kaldırın.'); END");
    $pdo->exec("CREATE TRIGGER IF NOT EXISTS dispatch_invoice_ref_delete_invoice BEFORE DELETE ON invoices
        WHEN EXISTS(SELECT 1 FROM dispatch_invoice_references WHERE invoice_id=OLD.id)
        BEGIN SELECT RAISE(ABORT, 'Önce sevk fişindeki çoklu fatura bağlantısını kaldırın.'); END");
    $pdo->exec("CREATE TRIGGER IF NOT EXISTS dispatch_invoice_ref_delete_dispatch BEFORE DELETE ON warehouse_dispatches
        WHEN EXISTS(SELECT 1 FROM dispatch_invoice_references WHERE dispatch_id=OLD.id)
        BEGIN SELECT RAISE(ABORT, 'Önce sevk fişindeki çoklu fatura bağlantısını kaldırın.'); END");
    ensure_column($pdo, 'movements', 'currency', "TEXT NOT NULL DEFAULT 'TL'");
    // Guards also cover legacy quick-edit endpoints and concurrent stale requests.
    foreach (['invoices'=>['invoice_id', ['cari_id','direction','invoice_date','subtotal','vat_amount','total_amount','currency']],
              'warehouse_dispatches'=>['dispatch_id', ['cari_id','dispatch_date','total','currency']]] as $table=>$spec) {
        $changes = [];
        foreach ($spec[1] as $column) $changes[] = 'NEW.'.$column.' IS NOT OLD.'.$column;
        $triggerName = 'sale_link_guard_'.$table.($table === 'invoices' ? '_v2' : '');
        $pdo->exec("CREATE TRIGGER IF NOT EXISTS ".$triggerName." BEFORE UPDATE ON ".$table."
            WHEN EXISTS(SELECT 1 FROM sale_document_links WHERE ".$spec[0]."=OLD.id)
            AND (".implode(' OR ', $changes)." OR NEW.is_cancelled IS NOT OLD.is_cancelled)
            BEGIN SELECT RAISE(ABORT, 'Bağlı belgede cari, tarih, tutar, para birimi veya iptal değişikliği için önce bağlantıyı kaldırın.'); END");
        $pdo->exec("CREATE TRIGGER IF NOT EXISTS sale_link_delete_".$table." BEFORE DELETE ON ".$table."
            WHEN EXISTS(SELECT 1 FROM sale_document_links WHERE ".$spec[0]."=OLD.id)
            BEGIN SELECT RAISE(ABORT, 'Bağlı belge silinemez.'); END");
    }
    $pdo->exec("CREATE TRIGGER IF NOT EXISTS sale_link_guard_movement_v2 BEFORE UPDATE ON movements
        WHEN EXISTS(SELECT 1 FROM sale_document_links l JOIN invoices i ON i.id=l.invoice_id WHERE i.cari_movement_id=OLD.id)
        AND (NEW.cari_id IS NOT OLD.cari_id OR NEW.amount IS NOT OLD.amount OR NEW.currency IS NOT OLD.currency
             OR NEW.movement_type IS NOT OLD.movement_type OR NEW.movement_date IS NOT OLD.movement_date
             OR (NEW.due_date IS NOT OLD.due_date AND NEW.due_date IS NOT
                 (SELECT i.due_date FROM sale_document_links l JOIN invoices i ON i.id=l.invoice_id
                  WHERE i.cari_movement_id=OLD.id LIMIT 1))
             OR NEW.account_id IS NOT OLD.account_id)
        BEGIN SELECT RAISE(ABORT, 'Ortak cari hareketinin finansal bilgileri değiştirilemez; önce belge bağlantısını kaldırın.'); END");
    // Versioned guards are installed before the old guards are removed, so an existing
    // database never runs without protection during this schema upgrade.
    $oldGuards = $pdo->query("SELECT name FROM sqlite_master WHERE type='trigger' AND name IN ('sale_link_guard_invoices','sale_link_guard_movement')")
        ->fetchAll(PDO::FETCH_COLUMN);
    foreach ($oldGuards as $oldGuard) $pdo->exec('DROP TRIGGER IF EXISTS '.$oldGuard);
}

function satis_bag_get(string $side, int $id): ?array
{
    $column = $side === 'invoice' ? 'invoice_id' : 'dispatch_id';
    $s = db()->prepare('SELECT * FROM sale_document_links WHERE '.$column.'=?');
    $s->execute([$id]);
    return $s->fetch() ?: null;
}

function satis_toplu_bag_rows(int $dispatchId): array
{
    $stmt = db()->prepare('SELECT i.id,i.invoice_no,i.invoice_date,i.total_amount,i.currency,i.cari_id,i.direction,
        i.is_cancelled,i.cari_movement_id,r.dispatch_id
        FROM dispatch_invoice_references r JOIN invoices i ON i.id=r.invoice_id
        WHERE r.dispatch_id=? ORDER BY i.invoice_date,i.invoice_no,i.id');
    $stmt->execute([$dispatchId]);
    return $stmt->fetchAll();
}

function satis_toplu_bag_invoice_dispatch(int $invoiceId): int
{
    $stmt = db()->prepare('SELECT dispatch_id FROM dispatch_invoice_references WHERE invoice_id=?');
    $stmt->execute([$invoiceId]);
    return (int)($stmt->fetchColumn() ?: 0);
}

function satis_toplu_bag_total_cents(array $rows): int
{
    $total = 0;
    foreach ($rows as $row) $total += (int)round((float)$row['total_amount'] * 100);
    return $total;
}

function satis_toplu_bag_manual_candidates(array $invoice): array
{
    if ($invoice['direction'] !== 'giden' || empty($invoice['cari_id']) || empty($invoice['invoice_no'])
        || !empty($invoice['is_cancelled']) || !empty($invoice['cari_movement_id'])
        || !empty($invoice['posted_to_cari'])) return [];
    $stmt = db()->prepare("SELECT m.id,m.description,m.movement_date,m.amount FROM movements m
        WHERE m.cari_id=? AND m.currency=? AND m.movement_type='alacak'
          AND m.movement_date=? AND ABS(m.amount-?)<0.005
          AND COALESCE(m.is_cancelled,0)=0 AND m.account_id IS NULL
          AND instr(m.description,?)>0
          AND NOT EXISTS(SELECT 1 FROM invoices i WHERE i.cari_movement_id=m.id AND COALESCE(i.is_cancelled,0)=0)
          AND NOT EXISTS(SELECT 1 FROM warehouse_dispatches w WHERE w.cari_movement_id=m.id AND COALESCE(w.is_cancelled,0)=0)
        ORDER BY m.id");
    $stmt->execute([(int)$invoice['cari_id'],$invoice['currency'],$invoice['invoice_date'],
        (float)$invoice['total_amount'],trim((string)$invoice['invoice_no'])]);
    return $stmt->fetchAll();
}

// Önceden elle girilen tek, kesin eşleşen cari hareketini faturaya sahiplenir.
// Hareketin tutarı veya tarihi değişmez; ikinci bir hareket açılmaz.
function satis_toplu_bag_adopt_manual_movement(int $dispatchId, int $invoiceId, int $movementId): void
{
    if (!can_write() || !can_process_warehouse_dispatch()) throw new RuntimeException('Fatura ve depo muhasebe yetkisi gerekir.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        satis_bag_lock();
        $dispatch = satis_bag_row('warehouse_dispatches',$dispatchId);
        $invoice = satis_bag_row('invoices',$invoiceId);
        if (!empty($dispatch['is_cancelled']) || empty($dispatch['processed'])
            || (int)$dispatch['cari_id'] !== (int)$invoice['cari_id']
            || $dispatch['currency'] !== $invoice['currency']
            || (int)$dispatch['posted_to_cari'] === 1 || satis_bag_active((int)$dispatch['cari_movement_id'])) {
            throw new RuntimeException('Fatura ve sevk fişi aynı aktif cariye ve para birimine ait olmalı.');
        }
        if (satis_bag_get('invoice',$invoiceId) || satis_toplu_bag_invoice_dispatch($invoiceId)) {
            throw new RuntimeException('Bu fatura zaten bir depo fişine bağlı.');
        }
        $candidates = satis_toplu_bag_manual_candidates($invoice);
        if (count($candidates) !== 1 || (int)$candidates[0]['id'] !== $movementId) {
            throw new RuntimeException('Mevcut cari hareketi tek ve kesin eşleşmiyor. Elle inceleyin.');
        }
        $stamp = now(); $user = current_user();
        $pdo->prepare('UPDATE invoices SET cari_movement_id=?,posted_to_cari=1,posted_at=?,posted_by=?,updated_at=?
            WHERE id=? AND cari_movement_id IS NULL AND posted_to_cari=0')
            ->execute([$movementId,$stamp,$user['id']??null,$stamp,$invoiceId]);
        if ($pdo->query('SELECT changes()')->fetchColumn() != 1) throw new RuntimeException('Faturanın cari durumu değişti; sayfayı yenileyin.');
        $pdo->prepare('INSERT INTO audit_logs(user_id,username,entity_type,entity_id,action,old_value,new_value,detail,ip,created_at)
            VALUES(?,?,?,?,?,?,?,?,?,?)')->execute([
                $user['id']??null,$user['username']??null,'fatura',$invoiceId,'mevcut_cari_hareketi_baglandi',
                json_encode(['cari_movement_id'=>null]),json_encode(['cari_movement_id'=>$movementId]),
                'Aynı numara, cari, tarih ve tutardaki önceden girilmiş hareket kullanıldı; yeni hareket oluşturulmadı.',client_ip(),$stamp
            ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

// Belge referanslarını atomik değiştirir; faturaya veya fişe finansal kayıt yazmaz.
function satis_toplu_bag_set(int $dispatchId, array $invoiceIds): void
{
    if (!can_write() || !can_process_warehouse_dispatch()) throw new RuntimeException('Fatura ve depo muhasebe yetkisi gerekir.');
    $invoiceIds = array_values(array_unique(array_map('intval', $invoiceIds)));
    if (in_array(0, $invoiceIds, true) || count($invoiceIds) > 200) throw new RuntimeException('Geçersiz fatura seçimi.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        satis_bag_lock();
        $dispatch = satis_bag_row('warehouse_dispatches', $dispatchId);
        if (!empty($dispatch['is_cancelled']) || empty($dispatch['processed'])) throw new RuntimeException('Yalnız çıkışı yapılmış aktif fişe fatura bağlanabilir.');
        if ((int)($dispatch['cari_id'] ?? 0) <= 0) throw new RuntimeException('Fişin carisi bulunamadı.');
        if (satis_bag_get('dispatch', $dispatchId)) throw new RuntimeException('Fiş zaten tek bir faturayla ortak cari hareketine bağlı.');
        if (satis_bag_active((int)($dispatch['cari_movement_id'] ?? 0)) || (int)($dispatch['posted_to_cari'] ?? 0) === 1) {
            throw new RuntimeException('Cariye işlenmiş fişe çoklu fatura bağlanamaz; önce finansal kayıtları inceleyin.');
        }
        $oldRows = satis_toplu_bag_rows($dispatchId);
        $oldIds = array_map(static fn($r) => (int)$r['id'], $oldRows);
        $rows = [];
        $movementIds = [];
        foreach ($invoiceIds as $invoiceId) {
            $invoice = satis_bag_row('invoices', $invoiceId);
            if (!empty($invoice['is_cancelled']) || $invoice['direction'] !== 'giden'
                || (int)$invoice['cari_id'] !== (int)$dispatch['cari_id']
                || $invoice['currency'] !== $dispatch['currency'] || (float)$invoice['total_amount'] <= 0) {
                throw new RuntimeException('Yalnız aynı carinin aktif giden faturaları bağlanabilir.');
            }
            $movementId = satis_bag_active((int)($invoice['cari_movement_id'] ?? 0));
            if (!$movementId) {
                throw new RuntimeException('Önce seçilen faturanın cari hareketini kontrol edin: '.$invoice['invoice_no']);
            }
            $movement = satis_bag_row('movements', $movementId);
            if ((int)$movement['cari_id'] !== (int)$dispatch['cari_id']
                || $movement['movement_type'] !== 'alacak' || $movement['currency'] !== $invoice['currency']
                || (int)round((float)$movement['amount'] * 100) !== (int)round((float)$invoice['total_amount'] * 100)
                || isset($movementIds[$movementId])) {
                throw new RuntimeException('Faturanın cari hareketi, tutarı veya carisi uyuşmuyor: '.$invoice['invoice_no']);
            }
            $movementIds[$movementId] = true;
            if (satis_bag_get('invoice', $invoiceId)) throw new RuntimeException('Fatura zaten bire bir depo fişine bağlı: '.$invoice['invoice_no']);
            $otherDispatch = satis_toplu_bag_invoice_dispatch($invoiceId);
            if ($otherDispatch && $otherDispatch !== $dispatchId) throw new RuntimeException('Fatura başka fişe bağlı: '.$invoice['invoice_no']);
            $rows[] = $invoice;
        }
        if (satis_toplu_bag_total_cents($rows) > (int)round((float)$dispatch['total'] * 100)) {
            throw new RuntimeException('Seçili faturaların toplamı fiş tutarını aşıyor.');
        }
        $pdo->prepare('DELETE FROM dispatch_invoice_references WHERE dispatch_id=?')->execute([$dispatchId]);
        $insert = $pdo->prepare('INSERT INTO dispatch_invoice_references(invoice_id,dispatch_id,created_by,created_at) VALUES(?,?,?,?)');
        foreach ($invoiceIds as $invoiceId) $insert->execute([$invoiceId,$dispatchId,current_user()['id']??null,now()]);
        $user = current_user();
        $pdo->prepare('INSERT INTO audit_logs(user_id,username,entity_type,entity_id,action,old_value,new_value,detail,ip,created_at)
            VALUES(?,?,?,?,?,?,?,?,?,?)')->execute([
                $user['id']??null,$user['username']??null,'depo_cikis',$dispatchId,'faturalar_baglandi',
                json_encode(['invoice_ids'=>$oldIds],JSON_UNESCAPED_UNICODE),
                json_encode(['invoice_ids'=>$invoiceIds],JSON_UNESCAPED_UNICODE),
                'Çoklu fatura referansı; cari hareketi oluşturulmadı veya değiştirilmedi.',client_ip(),now()
            ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function satis_toplu_bag_display(string $side, int $id): void
{
    if ($side === 'invoice') {
        $dispatchId = satis_toplu_bag_invoice_dispatch($id);
        if (!$dispatchId) return;
        $dispatch = satis_bag_row('warehouse_dispatches', $dispatchId);
        echo '<div class="calc-note"><a href="depo-cikis-faturalar.php?id='.e($dispatchId).'">Sevk fişi #'.e($dispatch['dispatch_no']).' · çoklu fatura bağlantısı</a></div>';
        return;
    }
    $rows = satis_toplu_bag_rows($id);
    if (!$rows) return;
    $dispatch = satis_bag_row('warehouse_dispatches', $id);
    $total = satis_toplu_bag_total_cents($rows);
    $difference = (int)round((float)$dispatch['total'] * 100) - $total;
    echo '<div class="calc-note"><a href="depo-cikis-faturalar.php?id='.e($id).'">'.count($rows).' fatura bağlı</a> · '.e(money($total / 100)).' '.e($dispatch['currency']);
    echo $difference === 0 ? ' · Tutar eşleşiyor' : ' · Kalan '.e(money($difference / 100)).' '.e($dispatch['currency']);
    echo '<br>Bu fiş ayrıca cariye işlenmez.</div>';
}

function satis_bag_row(string $table, int $id): array
{
    if (!in_array($table, ['invoices','warehouse_dispatches','movements'], true)) throw new RuntimeException('Geçersiz belge.');
    $s = db()->prepare('SELECT * FROM '.$table.' WHERE id=?'); $s->execute([$id]);
    $row = $s->fetch();
    if (!$row) throw new RuntimeException('Bağlı belge veya cari hareket bulunamadı.');
    return $row;
}

function satis_bag_active(int $id): int
{
    if (!$id) return 0;
    $s = db()->prepare('SELECT id FROM movements WHERE id=? AND COALESCE(is_cancelled,0)=0');
    $s->execute([$id]); return (int)($s->fetchColumn() ?: 0);
}

function satis_bag_validate(array $i, array $d, bool $dateConfirmed = false): void
{
    if (!empty($i['is_cancelled']) || !empty($d['is_cancelled'])) throw new RuntimeException('İptal edilmiş belge bağlanamaz.');
    if ($i['direction'] !== 'giden') throw new RuntimeException('Depo çıkışı yalnız giden satış faturasıyla bağlanabilir.');
    if (!(int)$i['cari_id'] || (int)$i['cari_id'] !== (int)$d['cari_id']) throw new RuntimeException('Cari uyuşmazlığı: iki belgede aynı cari seçilmelidir.');
    if ($i['currency'] !== $d['currency'] || round((float)$i['total_amount'],2) !== round((float)$d['total'],2) || (float)$i['total_amount'] <= 0) {
        throw new RuntimeException('Tutar / para birimi uyuşmazlığı: fatura ve depo çıkışı toplamlarını kontrol edin. Finansal veri değiştirilmedi.');
    }
    // Depo çıkış tarihi operasyon tarihidir ve fatura tarihinden farklı olabilir.
    // Ortak cari hareketinin finansal tarihi her zaman faturanın invoice_date alanıdır.
}

function satis_bag_movement(array $i, array $d): int
{
    $a = satis_bag_active((int)($i['cari_movement_id'] ?? 0));
    $b = satis_bag_active((int)($d['cari_movement_id'] ?? 0));
    if ($a && $b && $a !== $b) throw new RuntimeException('İki ayrı aktif cari hareketi var. Önce mükerrer hareketi mevcut iptal işlemiyle, nedeni kaydedilerek düzeltin. Otomatik birleştirme yapılmadı.');
    $mid = $a ?: $b;
    if ($mid) {
        $m = satis_bag_row('movements', $mid);
        if ((int)$m['cari_id'] !== (int)$i['cari_id'] || $m['currency'] !== $i['currency'] || $m['movement_type'] !== 'alacak'
            || round((float)$m['amount'],2) !== round((float)$i['total_amount'],2) || !empty($m['account_id'])) {
            throw new RuntimeException('Mevcut cari hareketi ile belgelerin cari / tutar / para birimi uyuşmuyor. Hareket değiştirilmedi.');
        }
    }
    return $mid;
}

function satis_bag_share(array $link, int $mid): void
{
    db()->prepare('UPDATE invoices SET cari_movement_id=?,posted_to_cari=1,posted_at=COALESCE(posted_at,?),posted_by=COALESCE(posted_by,?),updated_at=? WHERE id=?')
        ->execute([$mid,now(),current_user()['id']??null,now(),$link['invoice_id']]);
    db()->prepare('UPDATE warehouse_dispatches SET cari_movement_id=?,posted_to_cari=1,updated_at=? WHERE id=?')
        ->execute([$mid,now(),$link['dispatch_id']]);
}

function satis_bag_sync_invoice_due_date(int $invoiceId): void
{
    if (!db()->inTransaction()) throw new RuntimeException('Ortak vade tarihi işlem içinde güncellenmelidir.');
    $link = satis_bag_get('invoice', $invoiceId);
    if (!$link) return;
    $invoice = satis_bag_row('invoices', $invoiceId);
    $dispatch = satis_bag_row('warehouse_dispatches', (int)$link['dispatch_id']);
    $movementId = satis_bag_movement($invoice, $dispatch);
    if (!$movementId) return;
    $movement = satis_bag_row('movements', $movementId);
    $oldDueDate = $movement['due_date'] ?: null;
    $newDueDate = $invoice['due_date'] ?: null;
    if ($oldDueDate === $newDueDate) return;
    db()->prepare('UPDATE movements SET due_date=?, updated_at=? WHERE id=?')
        ->execute([$newDueDate, now(), $movementId]);
    satis_bag_audit('vade_tarihi_guncellendi',
        array_merge($link, ['due_date'=>$oldDueDate]),
        array_merge($link, ['due_date'=>$newDueDate]),
        'Fatura vadesi ortak cari hareketine aktarıldı.');
}

// Caller owns the transaction; acquire SQLite's write lock BEFORE reading either record.
function satis_bag_lock(): void
{
    db()->exec('UPDATE sale_document_links SET invoice_id=invoice_id WHERE 0');
}

function satis_bag_audit(string $action, $old, $new, string $reason): void
{
    // Unlike the legacy best-effort logger, linkage audit must commit or fail with the change.
    $u = current_user();
    db()->prepare('INSERT INTO audit_logs(user_id,username,entity_type,entity_id,action,old_value,new_value,detail,ip,created_at) VALUES(?,?,?,?,?,?,?,?,?,?)')
        ->execute([$u['id']??null,$u['username']??null,'fatura_depo_bagi',($new??$old)['invoice_id'],$action,
            $old===null?null:json_encode($old,JSON_UNESCAPED_UNICODE),$new===null?null:json_encode($new,JSON_UNESCAPED_UNICODE),$reason,client_ip(),now()]);
}

// Depo fişi daha önce cariye işlense bile bağlantı kurulduğunda finansal tarih
// fatura tarihine taşınır. Depo fişinin dispatch_date alanı değişmez.
function satis_bag_align_invoice_date(array $i, array $d, int $mid): void
{
    $mid = satis_bag_active($mid);
    if ($mid <= 0) return;
    $invoiceDate = trim((string)($i['invoice_date'] ?? ''));
    if ($invoiceDate === '') return;
    $movement = satis_bag_row('movements', $mid);
    $oldDate = trim((string)($movement['movement_date'] ?? ''));
    if ($oldDate === $invoiceDate) return;

    db()->prepare('UPDATE movements SET movement_date=?,updated_at=? WHERE id=?')
        ->execute([$invoiceDate, now(), $mid]);
    if (function_exists('sync_movement_account_transaction')) sync_movement_account_transaction($mid);

    $before = [
        'invoice_id'=>(int)$i['id'], 'dispatch_id'=>(int)$d['id'], 'cari_movement_id'=>$mid,
        'movement_date'=>$oldDate, 'invoice_date'=>$invoiceDate, 'dispatch_date'=>(string)($d['dispatch_date'] ?? '')
    ];
    $after = $before;
    $after['movement_date'] = $invoiceDate;
    satis_bag_audit('hareket_tarihi_faturaya_esitlendi',$before,$after,'Cari hareket tarihi fatura tarihi esas alınarak güncellendi.');
}

function satis_bag_set(int $invoiceId, int $dispatchId, bool $dateConfirmed, string $reason): void
{
    if (!db()->inTransaction()) throw new RuntimeException('Belge bağlantısı işlem içinde kaydedilmelidir.');
    if (!can_write() || !can_process_warehouse_dispatch()) throw new RuntimeException('Belge bağlamak için fatura ve depo muhasebe yetkisi gerekir.');
    $old = satis_bag_get('invoice', $invoiceId);
    if ((int)($old['dispatch_id']??0) === $dispatchId) return;
    if ($old && strlen(trim($reason)) < 6) throw new RuntimeException('Bağlantı kaldırma / değiştirme nedeni en az 6 karakter olmalıdır.');
    if ($old) {
        $i = satis_bag_row('invoices',$invoiceId);
        $d = satis_bag_row('warehouse_dispatches',(int)$old['dispatch_id']);
        if (satis_bag_active((int)$i['cari_movement_id']) || satis_bag_active((int)$d['cari_movement_id'])) {
            throw new RuntimeException('Aktif ortak cari hareketi varken bağlantı kaldırılamaz/değiştirilemez. Önce hareketi nedeni ile iptal edin.');
        }
        db()->prepare('DELETE FROM sale_document_links WHERE invoice_id=?')->execute([$invoiceId]);
        // Keep cancelled movement references for history; only clear posted flags.
        db()->prepare('UPDATE invoices SET posted_to_cari=0,updated_at=? WHERE id=?')->execute([now(),$invoiceId]);
        db()->prepare('UPDATE warehouse_dispatches SET posted_to_cari=0,updated_at=? WHERE id=?')->execute([now(),$old['dispatch_id']]);
    }
    $new = null;
    if ($dispatchId) {
        $i = satis_bag_row('invoices',$invoiceId); $d = satis_bag_row('warehouse_dispatches',$dispatchId);
        if (satis_toplu_bag_invoice_dispatch($invoiceId) || satis_toplu_bag_rows($dispatchId)) {
            throw new RuntimeException('Fatura veya fiş çoklu bağlantıda. Önce bu bağlantıyı kaldırın.');
        }
        satis_bag_validate($i,$d,$dateConfirmed);
        if (satis_bag_get('dispatch',$dispatchId)) throw new RuntimeException('Bu depo çıkışı başka bir faturaya bağlı.');
        $mid = satis_bag_movement($i,$d);
        if ($mid) satis_bag_align_invoice_date($i,$d,$mid);
        $source = $mid ? (satis_bag_active((int)$d['cari_movement_id']) ? 'dispatch' : 'invoice') : '';
        db()->prepare('INSERT INTO sale_document_links(invoice_id,dispatch_id,movement_source,created_by,created_at) VALUES(?,?,?,?,?)')
            ->execute([$invoiceId,$dispatchId,$source,current_user()['id']??null,now()]);
        $new = satis_bag_get('invoice',$invoiceId);
        if ($mid) {
            satis_bag_share($new,$mid);
            satis_bag_sync_invoice_due_date($invoiceId);
        }
    }
    satis_bag_audit($old ? ($new?'yeniden_baglandi':'bag_kaldirildi') : 'baglandi',$old,$new,$reason);
}

// Called under write lock by either posting route. Returns the existing shared movement.
function satis_bag_before_post(string $side, int $id): int
{
    $link = satis_bag_get($side,$id);
    if (!$link) return 0;
    $i = satis_bag_row('invoices',(int)$link['invoice_id']); $d = satis_bag_row('warehouse_dispatches',(int)$link['dispatch_id']);
    satis_bag_validate($i,$d,true);
    $mid = satis_bag_movement($i,$d);
    if ($mid) {
        satis_bag_share($link,$mid);
        satis_bag_sync_invoice_due_date((int)$link['invoice_id']);
    }
    return $mid;
}

function satis_bag_after_post(string $side, int $id, int $mid): void
{
    $link = satis_bag_get($side,$id);
    if (!$link) return;
    $before = $link;
    $i = satis_bag_row('invoices',(int)$link['invoice_id']);
    $d = satis_bag_row('warehouse_dispatches',(int)$link['dispatch_id']);
    // Özellikle depo çıkışı önce işlendiğinde oluşturulan hareketi fatura tarihine çek.
    satis_bag_align_invoice_date($i,$d,$mid);
    db()->prepare('UPDATE sale_document_links SET movement_source=? WHERE invoice_id=?')->execute([$side,$link['invoice_id']]);
    satis_bag_share($link,$mid);
    satis_bag_sync_invoice_due_date((int)$link['invoice_id']);
    satis_bag_audit('ortak_cari_hareketi',$before,array_merge($link,['movement_source'=>$side,'cari_movement_id'=>$mid]),'İki belge aynı aktif cari hareketine bağlandı.');
}

function satis_bag_display(string $side, int $id): void
{
    $link = satis_bag_get($side,$id); if (!$link) { satis_toplu_bag_display($side,$id); return; }
    if ($side==='dispatch' && !can_process_warehouse_dispatch()) { echo '<div>Fatura bağlantısı mevcut.</div>'; return; }
    $invoice = satis_bag_row('invoices',(int)$link['invoice_id']);
    $dispatch = satis_bag_row('warehouse_dispatches',(int)$link['dispatch_id']);
    $url = $side==='invoice' ? 'depo-cikis.php?edit='.$link['dispatch_id'] : 'faturalar.php?edit='.$link['invoice_id'];
    $label = $side==='invoice' ? 'Depo çıkışı #'.$dispatch['dispatch_no'] : 'Fatura '.$invoice['invoice_no'];
    echo '<div class="calc-note"><a href="'.e($url).'">'.e($label).'</a><br>';
    $mid = satis_bag_active((int)$invoice['cari_movement_id']);
    echo $mid ? e(($link['movement_source']==='dispatch'?'Depo çıkışı':'Fatura').' üzerinden cariye işlendi · Hareket #'.$mid) : 'Aktif cari hareketi yok.';
    if ($invoice['invoice_date']!==$dispatch['dispatch_date']) echo '<br>'.e('Tarih farkı: fatura '.$invoice['invoice_date'].' / depo '.$dispatch['dispatch_date'].'. Cari hareket tarihinde fatura tarihi esas alınır.');
    echo '</div>';
}
