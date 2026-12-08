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
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ((string)($_POST['action'] ?? '') !== 'confirm_printed' || !verify_csrf($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        exit('Yazdırma durumu kaydedilemedi. Sayfayı yenileyip tekrar deneyin.');
    }
    depo_cikis_mark_preparation_printed((int)$row['id'], (int)(current_user()['id'] ?? 0));
    redirect('depo-cikis-hazirlama.php?id=' . (int)$row['id']);
}

$items = array_values(array_filter($row['items'] ?? [], static function (array $item): bool {
    return trim((string)($item['product_barcode'] ?? '')) !== ''
        || trim((string)($item['product_name'] ?? '')) !== ''
        || trim((string)($item['product_type'] ?? '')) !== ''
        || (float)($item['quantity'] ?? 0) > 0;
}));
$note = trim((string)($row['note'] ?? ''));
$dispatchNo = (string)($row['dispatch_no'] ?? '');
$customerAddress = trim((string)($row['customer_address'] ?? ''));
$city = trim((string)($row['customer_city'] ?? ''));
$printedAt = depo_cikis_preparation_printed_at((int)$row['id']);
?>
<!doctype html>
<html lang="tr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Hazırlama Listesi #<?php echo e($dispatchNo); ?></title>
<style>
*{box-sizing:border-box}
:root{--navy:#061a33;--gold:#c49a4f;--gold2:#efd28a;--line:#e6dfd2}
body{margin:0;background:#dfe3e7;color:var(--navy);font:14px Arial,Helvetica,sans-serif}
.toolbar{position:sticky;top:0;z-index:2;display:flex;flex-wrap:wrap;justify-content:center;gap:12px;padding:12px;background:var(--navy)}
.toolbar button,.toolbar a{border:0;border-radius:999px;padding:10px 16px;background:#fff;color:var(--navy);font-weight:800;text-decoration:none;cursor:pointer}
.toolbar .printed{background:#d1fae5;color:#065f46}.toolbar .printed-status{align-self:center;color:#d1fae5;font-weight:800}
.print-confirmation{width:100%;display:flex;align-items:center;justify-content:center;gap:10px;color:#fff;font-weight:800}.print-confirmation[hidden]{display:none}.print-confirmation .yes{background:#d1fae5;color:#065f46}
.page{width:210mm;min-height:297mm;margin:14px auto;background:#fff;box-shadow:0 10px 28px #0003}
.header{height:55mm;padding:7mm 10mm 0;border-top:3mm solid var(--navy);background:linear-gradient(180deg,#fff 0,#fff 80%,#fbf7ef 100%);text-align:center}
.logo{display:block;width:118mm;height:34mm;object-fit:contain;margin:0 auto 4mm}
.brand-line{display:flex;align-items:center;justify-content:center;gap:7mm;color:var(--gold);font-size:3.55mm;letter-spacing:.75mm;font-weight:950;white-space:nowrap}
.brand-line:before,.brand-line:after{content:'';width:27mm;height:.35mm;background:linear-gradient(90deg,transparent,var(--gold),transparent)}
.contact{height:11mm;display:grid;grid-template-columns:31mm 43mm 49mm 31mm 1fr;align-items:center;border-top:.45mm solid var(--gold);border-bottom:.45mm solid var(--gold);font-size:2.35mm;font-weight:800}
.contact div{height:100%;display:flex;align-items:center;justify-content:center;gap:1.15mm;border-right:1px solid #d8dee5;padding:0 1.2mm;text-align:center;overflow:hidden;white-space:nowrap}
.contact div:last-child{border-right:0;font-size:1.9mm;white-space:normal;line-height:1.12}
.contact .web-cell{font-size:2.12mm;padding:0 .85mm}
.ico{width:5.1mm;height:5.1mm;border:1px solid var(--gold);border-radius:50%;display:inline-flex;align-items:center;justify-content:center;color:var(--gold);font-size:2.2mm;flex:0 0 auto}
.wa{border-color:#25d366;color:#25d366;font-weight:900}.wa svg{width:3.25mm;height:3.25mm;fill:currentColor}
.contact .address-cell{font-size:2.15mm;line-height:1.22;font-weight:900;text-align:left;justify-content:flex-start;gap:1.2mm;padding-left:1.6mm}
.address-text span,.address-text strong{display:block}.address-text strong{margin-top:.25mm;color:var(--navy);font-weight:950}
.content{padding:8mm 10mm 13mm}
.doc-head{display:grid;grid-template-columns:1fr 70mm;gap:12mm;align-items:start;margin-bottom:5mm}
.customer-name{font-size:6mm;line-height:1.08;font-weight:950;text-transform:uppercase;margin-bottom:2.5mm;overflow-wrap:anywhere}
.customer-info{display:grid;grid-template-columns:18mm 1fr;gap:2mm;max-width:118mm;margin:0 0 3.2mm;padding:2.7mm 3.2mm;border:1px solid var(--line);border-left:1.2mm solid var(--gold);border-radius:2mm;background:#fbf7ef;font-size:2.65mm;line-height:1.22;font-weight:700;overflow-wrap:anywhere}
.customer-info b{font-size:2.45mm;text-transform:uppercase}
.city{font-size:4.7mm;font-weight:950}.city:before{content:' ';display:inline-block;width:4.5mm;height:4.5mm;border-radius:50%;background:var(--gold);margin-right:2.5mm;vertical-align:-.7mm}
.date-box{border:1.25px solid var(--navy);border-radius:2mm;overflow:hidden;margin-top:1.5mm}
.date-row{display:grid;grid-template-columns:28mm 1fr;align-items:center;min-height:11.8mm;border-bottom:1px solid #d8dee5}.date-row:last-child{border-bottom:0}
.date-row b{height:100%;display:flex;align-items:center;padding:0 4mm;border-right:1px solid #aab4c1;font-size:3mm;font-weight:900}.date-row strong{padding:0 5mm;font-size:3.25mm;text-align:right;font-weight:900}
.note{margin:0 0 5mm;padding:3mm 4mm;border:2px solid #b42318;border-radius:2mm;background:#fff5f3;color:#a01810;font-size:4.2mm;font-weight:900;white-space:pre-wrap;overflow-wrap:anywhere}.note b{display:block;margin-bottom:1mm;font-size:3mm}
table{width:100%;border-collapse:collapse;table-layout:fixed;border:1px solid var(--gold)}thead{display:table-header-group}
th{padding:2.5mm 1.5mm;background:var(--navy);color:var(--gold2);text-align:left;font-size:2.7mm}td{padding:2.4mm 1.5mm;border:1px solid var(--line);vertical-align:top;overflow-wrap:anywhere;font-size:3mm}tr{break-inside:avoid;page-break-inside:avoid}
.number{width:8%;text-align:center}.barcode{width:19%}.name{width:34%}.kind{width:20%}.quantity{width:11%;text-align:center;font-weight:900;font-size:4mm}.check{width:8%;text-align:center}.box{display:inline-block;width:4mm;height:4mm;border:2px solid #344457;border-radius:2px}.empty{padding:18px;text-align:center;color:#667}
.footer{margin-top:4mm;border-top:1px solid #b9c3cc;padding-top:2.5mm;color:#52606d;font-size:2.8mm}.footer strong{color:var(--navy)}
@page{size:A4;margin:0}
@media print{body{background:#fff}.toolbar{display:none}.page{width:210mm;min-height:0;margin:0;box-shadow:none}.header{height:49mm;padding-top:5mm;border-top-width:2.4mm}.logo{width:111mm;height:30mm;margin-bottom:2.5mm}.brand-line{font-size:3.05mm}.contact{height:9.5mm;font-size:2.18mm;grid-template-columns:30mm 41mm 49mm 30mm 1fr}.contact div{gap:.9mm;padding:0 1mm}.contact div:last-child{font-size:2mm;line-height:1.18}.contact .web-cell{font-size:2mm;padding:0 .55mm}.ico{width:4.5mm;height:4.5mm}.wa svg{width:2.9mm;height:2.9mm}.content{padding:5mm 9.5mm 5mm}.doc-head{margin-bottom:3mm}.customer-info{padding:2.2mm 2.8mm;margin-bottom:2.6mm}.date-row{min-height:10mm}.note{margin-bottom:3mm;padding:2mm 3mm}td{padding:1.3mm 1.3mm;line-height:1.12}.footer{margin-top:2.5mm}.header,.contact,th,.note{print-color-adjust:exact;-webkit-print-color-adjust:exact}}
</style>
</head>
<body>
<div class="toolbar"><button type="button" class="<?php echo $printedAt!==''?'printed':''; ?>" onclick="window.print()">Hazırlama listesini yazdır / PDF al</button><a href="depo-cikis.php?edit=<?php echo (int)$row['id']; ?>">Depo çıkışına dön</a><?php if ($printedAt !== ''): ?><span class="printed-status">✓ Yazdırıldı: <?php echo e($printedAt); ?></span><?php endif; ?><div class="print-confirmation" id="printConfirmation" hidden><span>Çıktıyı aldınız mı?</span><button type="button" class="yes" id="confirmPrintedYes">Evet, yazdırıldı</button><button type="button" id="confirmPrintedNo">Hayır</button></div></div>
<form method="post" id="confirmPrintedForm" hidden><?php echo csrf_field(); ?><input type="hidden" name="action" value="confirm_printed"></form>
<main class="page">
  <section class="header"><img class="logo" src="assets/dumanlar-logo-arkaplansiz.png?v=20" alt="Dumanlar"><div class="brand-line">HAZIRLAMA LİSTESİ</div></section>
  <section class="contact"><div><span class="ico">T</span>0 (356) 715 82 83</div><div><span class="ico">M</span>dumanlartekstil@yahoo.com</div><div class="web-cell"><span class="ico">W</span>www.dumanlartekstil.com.tr</div><div><span class="ico wa" aria-label="WhatsApp"><svg viewBox="0 0 32 32" aria-hidden="true"><path d="M16.02 3.2A12.73 12.73 0 0 0 5.2 22.65L3.8 28.8l6.29-1.66A12.74 12.74 0 1 0 16.02 3.2Zm0 23.12c-2.05 0-4.06-.6-5.78-1.74l-.41-.27-3.74.99 1-3.64-.27-.42a10.35 10.35 0 1 1 9.2 5.08Zm5.96-7.74c-.33-.16-1.93-.95-2.23-1.06-.3-.11-.52-.16-.74.16-.22.33-.85 1.06-1.04 1.28-.19.22-.38.25-.7.08-.33-.16-1.38-.51-2.63-1.62-.97-.86-1.62-1.92-1.81-2.25-.19-.33-.02-.5.14-.66.15-.15.33-.38.49-.57.16-.19.22-.33.33-.55.11-.22.05-.41-.03-.57-.08-.16-.74-1.78-1.01-2.44-.27-.64-.54-.55-.74-.56h-.63c-.22 0-.57.08-.87.41-.3.33-1.14 1.11-1.14 2.71s1.17 3.15 1.33 3.37c.16.22 2.3 3.51 5.57 4.92.78.34 1.39.54 1.86.69.78.25 1.49.21 2.05.13.63-.09 1.93-.79 2.2-1.55.27-.76.27-1.42.19-1.55-.08-.14-.3-.22-.63-.38Z"/></svg></span>0 (356) 715 82 83</div><div class="address-cell"><span class="ico">A</span><span class="address-text"><span>Kelkit Osb Mah. Beyllikbükü Cad. No:8</span><strong>ERBAA/TOKAT</strong></span></div></section>
  <div class="content">
  <div class="doc-head"><div><div class="customer-name"><?php echo e((string)($row['customer_name'] ?? '')); ?></div><?php if ($customerAddress !== ''): ?><div class="customer-info"><b>Adres</b><span><?php echo e($customerAddress); ?></span></div><?php endif; ?><div class="city"><?php echo e($city ?: '-'); ?></div></div><div class="date-box"><div class="date-row"><b>SİPARİŞ TARİHİ</b><strong><?php echo e(tr_date((string)($row['dispatch_date'] ?? date('Y-m-d')))); ?></strong></div><div class="date-row"><b>SİPARİŞ NO</b><strong><?php echo e($dispatchNo); ?></strong></div></div></div>
  <?php if ($note !== ''): ?><div class="note"><b>NOT / HAZIRLAMA TALİMATI</b><?php echo e($note); ?></div><?php endif; ?>
  <table aria-label="Ürün hazırlama listesi">
    <thead><tr><th class="number">#</th><th class="barcode">Barkod</th><th class="name">Ürün adı</th><th class="kind">Açıklama</th><th class="quantity">Adet</th><th class="check">Kontrol</th></tr></thead>
    <tbody>
    <?php if (!$items): ?><tr><td class="empty" colspan="6">Bu fişte hazırlanacak ürün bulunmuyor.</td></tr><?php endif; ?>
    <?php foreach ($items as $index => $item): ?>
      <tr><td class="number"><?php echo $index + 1; ?></td><td><?php echo e((string)($item['product_barcode'] ?? '')); ?></td><td><?php echo e((string)($item['product_name'] ?? '')); ?></td><td><?php echo e((string)($item['product_type'] ?? '')); ?></td><td class="quantity"><?php echo e(number_format((float)($item['quantity'] ?? 0), 0, ',', '.')); ?></td><td class="check"><span class="box" aria-label="Kontrol kutusu"></span></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <div class="footer"><strong><?php echo count($items); ?> ürün kalemi</strong> · Bu liste yalnız ürün hazırlamak içindir.</div>
  </div>
</main>
<script>
<?php if ($printedAt !== ''): ?>
try {
  localStorage.setItem('depo-hazirlama-yazdirildi', JSON.stringify({
    id: <?php echo (int)$row['id']; ?>,
    printedAt: <?php echo json_encode($printedAt, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT); ?>,
    updated: Date.now()
  }));
} catch (error) {}
<?php endif; ?>
window.addEventListener('afterprint', function () {
  document.getElementById('printConfirmation').hidden = false;
});
document.getElementById('confirmPrintedYes').addEventListener('click', function () {
  document.getElementById('confirmPrintedForm').submit();
});
document.getElementById('confirmPrintedNo').addEventListener('click', function () {
  document.getElementById('printConfirmation').hidden = true;
});
</script>
</body>
</html>
