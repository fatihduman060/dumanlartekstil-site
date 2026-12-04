<?php
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/depo-cikis-lib.php';
require_login();
if (!can_write() || !can_process_warehouse_dispatch()) {
    flash('error', 'Bu bağlantı için fatura ve depo muhasebe yetkisi gerekir.');
    redirect('depo-cikis.php');
}
depo_cikis_db_ensure();
if (!db()->query("SELECT name FROM sqlite_master WHERE type='table' AND name='invoices'")->fetchColumn()) {
    flash('error', 'Önce Faturalar bölümünü açarak fatura kayıtlarını hazırlayın.');
    redirect('depo-cikis.php');
}
$id = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
$dispatch = $id > 0 ? depo_cikis_load($id) : null;
if (!$dispatch) {
    flash('error', 'Depo çıkış fişi bulunamadı.');
    redirect('depo-cikis.php');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    try {
        if (($_POST['action'] ?? '') === 'adopt_movement') {
            satis_toplu_bag_adopt_manual_movement($id,(int)($_POST['invoice_id']??0),(int)($_POST['movement_id']??0));
            flash('success', 'Fatura mevcut cari hareketine bağlandı; yeni alacak oluşturulmadı. Şimdi faturayı fişe seçebilirsiniz.');
        } else {
            satis_toplu_bag_set($id, (array)($_POST['invoice_ids'] ?? []));
            flash('success', 'Mağaza faturaları fişe bağlandı. Cari hareketlerinde değişiklik yapılmadı.');
        }
    } catch (Throwable $e) {
        flash('error', $e->getMessage());
    }
    redirect('depo-cikis-faturalar.php?id='.$id);
}
$linked = satis_toplu_bag_rows($id);
$selected = array_fill_keys(array_map(static fn($r) => (int)$r['id'], $linked), true);
$stmt = db()->prepare("SELECT i.id,i.invoice_no,i.invoice_date,i.total_amount,i.currency,i.cari_movement_id,
    i.cari_id,i.direction,i.is_cancelled,i.posted_to_cari,
    r.dispatch_id AS linked_dispatch_id,l.dispatch_id AS single_dispatch_id
    FROM invoices i
    LEFT JOIN dispatch_invoice_references r ON r.invoice_id=i.id
    LEFT JOIN sale_document_links l ON l.invoice_id=i.id
    WHERE i.cari_id=? AND i.direction='giden' AND COALESCE(i.is_cancelled,0)=0
      AND (r.dispatch_id IS NULL OR r.dispatch_id=?)
      AND l.invoice_id IS NULL
    ORDER BY i.invoice_date DESC,i.id DESC LIMIT 200");
$stmt->execute([(int)$dispatch['cari_id'],$id]);
$options = $stmt->fetchAll();
$manualMatches = [];
foreach ($options as $invoice) {
    if (!satis_bag_active((int)($invoice['cari_movement_id']??0))) {
        $matches = satis_toplu_bag_manual_candidates($invoice);
        if (count($matches) === 1) $manualMatches[] = ['invoice'=>$invoice,'movement'=>$matches[0]];
    }
}
$linkedCents = satis_toplu_bag_total_cents($linked);
$dispatchCents = (int)round((float)$dispatch['total'] * 100);
page_header('Fişe bağlı faturalar', 'depo_cikis');
?>
<section class="panel-card" style="max-width:1050px;margin:auto">
  <div class="card-head"><h3>Sevk fişi #<?php echo e($dispatch['dispatch_no']); ?> · mağaza faturaları</h3><a class="btn btn-secondary" href="depo-cikis.php?edit=<?php echo e($id); ?>">Fişe dön</a></div>
  <p>Tek fiş korunur; seçilen faturalar yalnız belge referansı olarak bağlanır. Buradan cari hareketi veya stok hareketi oluşturulmaz.</p>
  <div class="calc-note">Fiş toplamı: <strong><?php echo e(money($dispatchCents/100)); ?> <?php echo e($dispatch['currency']); ?></strong>
    · Bağlı faturalar: <strong><?php echo e(money($linkedCents/100)); ?> <?php echo e($dispatch['currency']); ?></strong>
    · Kalan: <strong><?php echo e(money(($dispatchCents-$linkedCents)/100)); ?> <?php echo e($dispatch['currency']); ?></strong></div>
  <p class="muted">Faturalar ayrı ayrı cariye işlenmiş olmalı. Toplam fişi aşarsa kayıt engellenir. Tutar tam eşleşene kadar eksik fatura bağlantısı görünür.</p>
  <form method="post" onsubmit="return confirm('Seçili faturalar bu fişe bağlansın mı? Cari ve stok kayıtları değişmeyecek.');">
    <?php echo csrf_field(); ?><input type="hidden" name="id" value="<?php echo e($id); ?>">
    <div class="table-wrap"><table><thead><tr><th>Bağla</th><th>Fatura no</th><th>Tarih</th><th class="right">Tutar</th><th>Cari durumu</th></tr></thead><tbody>
      <?php if (!$options): ?><tr><td colspan="5">Bu cari için uygun giden fatura bulunamadı.</td></tr><?php endif; ?>
      <?php foreach ($options as $invoice): $active=satis_bag_active((int)($invoice['cari_movement_id']??0)); ?>
      <tr><td><input type="checkbox" name="invoice_ids[]" value="<?php echo e($invoice['id']); ?>" <?php echo isset($selected[(int)$invoice['id']])?'checked':''; ?> <?php echo !$active?'disabled':''; ?>></td>
        <td><a href="faturalar.php?edit=<?php echo e($invoice['id']); ?>"><?php echo e($invoice['invoice_no'] ?: 'Fatura #'.$invoice['id']); ?></a></td>
        <td><?php echo e(tr_date($invoice['invoice_date'])); ?></td>
        <td class="right"><?php echo e(money((float)$invoice['total_amount'])); ?> <?php echo e($invoice['currency']); ?></td>
        <td><?php echo $active?'Cari hareketi #'.e($active):'Cariye işlenmedi'; ?></td></tr>
      <?php endforeach; ?>
    </tbody></table></div>
    <div style="margin-top:14px"><button class="btn btn-primary">Bağlantıları kaydet</button></div>
  </form>
  <?php if ($manualMatches): ?>
  <div class="calc-note" style="margin-top:16px"><strong>Önceden girilmiş cari hareketi bulundu</strong><br>Fatura numarası, cari, tarih ve tutarı eşleşen hareketleri yeni alacak açmadan faturaya bağlayabilirsiniz.</div>
  <?php foreach ($manualMatches as $match): ?>
    <form method="post" style="margin-top:10px" onsubmit="return confirm('Mevcut cari hareketi bu faturaya bağlansın mı? Yeni alacak oluşturulmayacak.');">
      <?php echo csrf_field(); ?><input type="hidden" name="id" value="<?php echo e($id); ?>">
      <input type="hidden" name="action" value="adopt_movement">
      <input type="hidden" name="invoice_id" value="<?php echo e($match['invoice']['id']); ?>">
      <input type="hidden" name="movement_id" value="<?php echo e($match['movement']['id']); ?>">
      <button class="btn btn-secondary"><?php echo e($match['invoice']['invoice_no']); ?> → mevcut cari hareketi #<?php echo e($match['movement']['id']); ?> ile eşleştir</button>
    </form>
  <?php endforeach; endif; ?>
</section>
<?php page_footer(); ?>
