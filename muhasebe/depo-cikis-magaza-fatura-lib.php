<?php
// Tek fişin mağazalara ayrı faturalandırıldığını kaydeder; cari hareketi oluşturmaz.
function depo_cikis_mark_stores_invoiced(int $id): void
{
    if (!can_process_warehouse_dispatch()) throw new RuntimeException('Bu işlem için yetkiniz yok.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $row = satis_bag_row('warehouse_dispatches', $id);
        if ((int)($row['is_cancelled'] ?? 0) === 1) throw new RuntimeException('İptal edilmiş fiş işaretlenemez.');
        if ((int)($row['processed'] ?? 0) !== 1) throw new RuntimeException('Önce fişin çıkışını tamamlayın.');
        if ((int)($row['posted_to_cari'] ?? 0) === 1 || satis_bag_active((int)($row['cari_movement_id'] ?? 0))) {
            throw new RuntimeException('Bu fiş zaten cariye işlenmiş. Mağaza faturalarıyla mükerrer kayıt oluşmasın diye işaretlenmedi.');
        }
        if ((int)($row['stores_invoiced'] ?? 0) === 1) {
            $pdo->commit();
            return;
        }
        $now = now();
        $userId = current_user()['id'] ?? null;
        $stmt = $pdo->prepare("UPDATE warehouse_dispatches SET stores_invoiced=1,stores_invoiced_at=?,stores_invoiced_by=?,updated_at=?
            WHERE id=? AND COALESCE(is_cancelled,0)=0 AND processed=1 AND posted_to_cari=0 AND COALESCE(stores_invoiced,0)=0");
        $stmt->execute([$now, $userId, $now, $id]);
        if ($stmt->rowCount() !== 1) throw new RuntimeException('Fişin durumu değişti; sayfayı yenileyin.');
        audit_action('depo_cikis', $id, 'magazalara_fatura_kesildi', $row, [
            'stores_invoiced'=>1, 'stores_invoiced_at'=>$now, 'stores_invoiced_by'=>$userId,
        ], trim((string)($row['dispatch_no'] ?? '')));
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    log_action('Depo çıkışı mağazalara faturalandı', trim((string)($row['dispatch_no'] ?? ('#'.$id))));
}
