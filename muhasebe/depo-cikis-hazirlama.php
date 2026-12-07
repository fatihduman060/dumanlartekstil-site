<?php
require_once __DIR__ . '/depo-cikis-paylas-lib.php';
require_login();
if (!can_access_warehouse_dispatch()) redirect('dashboard.php');
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow, noarchive');

$row = depo_cikis_load((int)($_GET['id'] ?? 0));
if (!$row || !depo_cikis_can_view($row)) {
    http_response_code(404);
    exit('Fiş bulunamadı.');
}

$items = array_values(array_filter($row['items'] ?? [], static function (array $item): bool {
    return trim((string)($item['product_barcode'] ?? '')) !== ''
        || trim((string)($item['product_name'] ?? '')) !== ''
        || trim((string)($item['product_type'] ?? '')) !== ''
        || (float)($item['quantity'] ?? 0) > 0;
}));
$note = trim((string)($row['note'] ?? ''));
$dispatchNo = (string)($row['dispatch_no'] ?? '');
?>
<!doctype html>
<html lang="tr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Fiyatsız Hazırlama Listesi #<?php echo e($dispatchNo); ?></title>
<style>
*{box-sizing:border-box}body{margin:0;background:#e9edf0;color:#102030;font:14px Arial,Helvetica,sans-serif}.toolbar{position:sticky;top:0;z-index:2;display:flex;justify-content:center;gap:12px;padding:12px;background:#071a33}.toolbar button,.toolbar a{border:0;border-radius:8px;padding:10px 16px;background:#fff;color:#071a33;font-weight:800;text-decoration:none;cursor:pointer}.page{width:210mm;min-height:297mm;margin:16px auto;padding:14mm 13mm;background:#fff;box-shadow:0 8px 24px #0002}.header{display:flex;align-items:center;gap:14px;border-bottom:3px solid #c49a4f;padding-bottom:10px}.logo{width:58mm;max-height:20mm;object-fit:contain}.header h1{margin:0;color:#071a33;font-size:23px}.header p{margin:4px 0 0;color:#5b6470;font-size:12px}.meta{display:grid;grid-template-columns:1fr 1fr;gap:10px 20px;margin:18px 0;padding:14px;border:1px solid #d8dee4;border-radius:8px}.meta div{min-width:0}.meta span{display:block;margin-bottom:3px;color:#5b6470;font-size:11px;font-weight:800;text-transform:uppercase}.meta strong{overflow-wrap:anywhere}.note{margin:14px 0;padding:12px 14px;border:2px solid #b42318;border-radius:8px;background:#fff5f3;color:#a01810;font-size:17px;font-weight:900;white-space:pre-wrap;overflow-wrap:anywhere}.note b{display:block;margin-bottom:5px;font-size:12px}table{width:100%;border-collapse:collapse;table-layout:fixed}thead{display:table-header-group}th{padding:10px 6px;background:#071a33;color:#fff;text-align:left;font-size:11px}td{padding:9px 6px;border-bottom:1px solid #d8dee4;vertical-align:top;overflow-wrap:anywhere}tr{break-inside:avoid;page-break-inside:avoid}.number{width:8%;text-align:center}.barcode{width:19%}.name{width:34%}.kind{width:20%}.quantity{width:11%;text-align:center;font-weight:900;font-size:16px}.check{width:8%;text-align:center}.box{display:inline-block;width:16px;height:16px;border:2px solid #344457;border-radius:2px}.empty{padding:18px;text-align:center;color:#667}.footer{margin-top:16px;border-top:1px solid #b9c3cc;padding-top:9px;color:#52606d;font-size:11px}.footer strong{color:#071a33}@page{size:A4;margin:0}@media print{body{background:#fff}.toolbar{display:none}.page{width:auto;min-height:0;margin:0;padding:13mm 12mm;box-shadow:none}th{print-color-adjust:exact;-webkit-print-color-adjust:exact}.note{print-color-adjust:exact;-webkit-print-color-adjust:exact}}
</style>
</head>
<body>
<div class="toolbar"><button type="button" onclick="window.print()">Hazırlama listesini yazdır / PDF al</button><a href="depo-cikis.php?edit=<?php echo (int)$row['id']; ?>">Depo çıkışına dön</a></div>
<main class="page">
  <div class="header"><img class="logo" src="assets/dumanlar-logo-arkaplansiz.png?v=20" alt="Dumanlar"><div><h1>FİYATSIZ HAZIRLAMA LİSTESİ</h1><p>Depo içi ürün toplama ve kontrol çıktısı</p></div></div>
  <div class="meta">
    <div><span>Firma / müşteri</span><strong><?php echo e((string)($row['customer_name'] ?? '')); ?></strong></div>
    <div><span>Sipariş no</span><strong><?php echo e($dispatchNo); ?></strong></div>
    <div><span>Şehir / adres</span><strong><?php echo e(trim((string)($row['customer_city'] ?? '') . ' ' . (string)($row['customer_address'] ?? ''))); ?></strong></div>
    <div><span>Sipariş tarihi</span><strong><?php echo e(tr_date((string)($row['dispatch_date'] ?? date('Y-m-d')))); ?></strong></div>
  </div>
  <?php if ($note !== ''): ?><div class="note"><b>NOT / HAZIRLAMA TALİMATI</b><?php echo e($note); ?></div><?php endif; ?>
  <table aria-label="Fiyatsız ürün hazırlama listesi">
    <thead><tr><th class="number">#</th><th class="barcode">Barkod</th><th class="name">Ürün adı</th><th class="kind">Açıklama</th><th class="quantity">Adet</th><th class="check">Kontrol</th></tr></thead>
    <tbody>
    <?php if (!$items): ?><tr><td class="empty" colspan="6">Bu fişte hazırlanacak ürün bulunmuyor.</td></tr><?php endif; ?>
    <?php foreach ($items as $index => $item): ?>
      <tr><td class="number"><?php echo $index + 1; ?></td><td><?php echo e((string)($item['product_barcode'] ?? '')); ?></td><td><?php echo e((string)($item['product_name'] ?? '')); ?></td><td><?php echo e((string)($item['product_type'] ?? '')); ?></td><td class="quantity"><?php echo e(number_format((float)($item['quantity'] ?? 0), 0, ',', '.')); ?></td><td class="check"><span class="box" aria-label="Kontrol kutusu"></span></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <div class="footer"><strong><?php echo count($items); ?> ürün kalemi</strong> · Bu liste yalnız ürün hazırlamak içindir.</div>
</main>
</body>
</html>
