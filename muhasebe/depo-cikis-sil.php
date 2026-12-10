<?php
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/depo-cikis-lib.php';
require_login();

if (!can_access_warehouse_dispatch()) {
    http_response_code(403);
    exit('Yetkiniz yok.');
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Geçersiz istek.');
}

require_csrf();
$id = (int)($_POST['id'] ?? 0);
if ($id <= 0) {
    flash('error', 'Silinecek depo çıkış fişi bulunamadı.');
    redirect('depo-cikis.php');
}

$row = depo_cikis_load($id);
if (!$row) {
    flash('error', 'Depo çıkış fişi bulunamadı.');
    redirect('depo-cikis.php');
}
if (!depo_cikis_can_edit($row)) {
    flash('error', 'Bu fişi silme yetkiniz yok.');
    redirect('depo-cikis.php');
}

$reason = trim((string)($_POST['cancel_reason'] ?? 'Hatalı depo çıkış fişi iptal edildi'));
$reasonLength = function_exists('mb_strlen') ? mb_strlen($reason, 'UTF-8') : strlen($reason);
if ($reasonLength < 6) {
    flash('error', 'İptal nedeni en az 6 karakter olmalıdır.');
    redirect('depo-cikis.php?edit=' . $id);
}

$pdo = db();
$pdo->beginTransaction();
try {
    // Eski bir cari hareketi iptal edilmiş olsa bile fişte onun numarası kalabilir.
    // Kararı aynı yazma kilidi altında güncel hareket ve belge bağlantılarıyla ver.
    satis_bag_lock();
    $stmt = $pdo->prepare('SELECT * FROM warehouse_dispatches WHERE id=?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row || !depo_cikis_can_edit($row)) {
        throw new RuntimeException('Fiş bulunamadı veya iptal yetkiniz yok.');
    }
    if (satis_bag_get('dispatch', $id) || satis_toplu_bag_rows($id)) {
        throw new RuntimeException('Bu fiş faturaya bağlı. Önce fatura bağlantısını kontrol edin.');
    }

    $movementId = (int)($row['cari_movement_id'] ?? 0);
    if ($movementId > 0) {
        $stmt = $pdo->prepare('SELECT id FROM invoices WHERE cari_movement_id=? AND COALESCE(is_cancelled,0)=0 LIMIT 1');
        $stmt->execute([$movementId]);
        if ($stmt->fetchColumn()) {
            throw new RuntimeException('Bu cari hareketi aktif bir faturayla da bağlantılı. Önce fatura bağlantısını kontrol edin.');
        }
        $stmt = $pdo->prepare('SELECT is_cancelled FROM movements WHERE id=?');
        $stmt->execute([$movementId]);
        $movement = $stmt->fetch();
        if (!$movement) {
            throw new RuntimeException('Fişin bağlı cari hareketi bulunamadı. Bağlantı incelenmeden fiş iptal edilemez.');
        }
        if ((int)($movement['is_cancelled'] ?? 0) !== 1) {
            throw new RuntimeException('Bu fişin cari hareketi hâlâ aktif. Önce cari bağlantısının güvenli şekilde geri alınması gerekir.');
        }
    } elseif ((int)($row['posted_to_cari'] ?? 0) === 1) {
        throw new RuntimeException('Fiş cariye işlenmiş görünüyor ancak hareket numarası yok. Bağlantı incelenmeden fiş iptal edilemez.');
    }

    // Bağlı hareket zaten iptalse burada cari bakiyeye dokunulmaz.
    $stmt = $pdo->prepare('UPDATE warehouse_dispatches SET is_cancelled=1,cancelled_at=?,cancelled_by=?,cancel_reason=?,updated_at=? WHERE id=? AND COALESCE(is_cancelled,0)=0');
    $stmt->execute([now(), current_user()['id'] ?? null, $reason, now(), $id]);
    if ($stmt->rowCount() !== 1) throw new RuntimeException('Fişin durumu değişti; sayfayı yenileyin.');
    audit_action('depo_cikis', $id, 'iptal', $row, [
        'is_cancelled'=>1,
        'cancel_reason'=>$reason,
        'cancelled_cari_movement_id'=>$movementId > 0 ? $movementId : null,
    ], trim((string)($row['dispatch_no'] ?? ('#' . $id))));
    $pdo->commit();
    log_action('Depo çıkış fişi iptal edildi', trim((string)($row['dispatch_no'] ?? ('#' . $id))) . ' - ' . trim((string)($row['customer_name'] ?? '')));
    flash('success', 'Depo çıkış fişi silinmedi; iptal edilerek geçmişte korundu.');
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    flash('error', 'Fiş iptal edilemedi: ' . $e->getMessage());
}

redirect('depo-cikis.php');
