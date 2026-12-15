<?php
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/fatura-no-onar.php';
require_once __DIR__ . '/magaza-kullanici.php';

// Önceden kurulmuş veritabanlarında eksik olan Ödeme kategorisini bir kez ekle.
if (setting_get('migration_odeme_category_v1', '0') !== '1') {
    db()->prepare('INSERT OR IGNORE INTO categories (name, type, created_at) VALUES (?, ?, ?)')->execute(['Ödeme', 'gider', now()]);
    setting_set('migration_odeme_category_v1', '1');
}

// Resmi Birim Ödemeleri carisindeki eski "Ödeme" hareketlerini bir kez "Gider"e çevir.
// Böylece banka/kasa çıkışı korunur; cari alacak/verecek bakiyesi etkilenmez.
if (setting_get('migration_resmi_birim_odeme_gider_v1', '0') !== '1') {
    $rows = db()->query("SELECT m.*, c.name AS cari_name
        FROM movements m
        JOIN cariler c ON c.id=m.cari_id
        WHERE COALESCE(m.is_cancelled,0)=0
          AND m.movement_type='odeme'
        ORDER BY m.id ASC")->fetchAll();

    $fixed = 0;
    $skippedChecks = 0;
    foreach ($rows as $row) {
        $name = strtoupper(strtr(trim((string)($row['cari_name'] ?? '')), [
            'Ç'=>'C','Ğ'=>'G','İ'=>'I','Ö'=>'O','Ş'=>'S','Ü'=>'U',
            'ç'=>'C','ğ'=>'G','ı'=>'I','i'=>'I','ö'=>'O','ş'=>'S','ü'=>'U',
        ]));
        $name = trim((string)(preg_replace('/[^A-Z0-9]+/', ' ', $name) ?: $name));
        if (strpos($name, 'RESMI BIRIM ODEMELERI') === false) continue;

        $movementId = (int)($row['id'] ?? 0);
        if ($movementId <= 0) continue;
        if ((int)($row['check_id'] ?? 0) > 0) {
            $skippedChecks++;
            continue;
        }

        db()->prepare("UPDATE movements
            SET movement_type='gider', due_date=NULL, updated_at=?
            WHERE id=? AND COALESCE(is_cancelled,0)=0 AND movement_type='odeme'")
            ->execute([now(), $movementId]);

        sync_movement_account_transaction($movementId);
        audit_action('hareket', $movementId, 'resmi_birim_odeme_gidere_cevrildi', $row, [
            'movement_type'=>'gider',
            'due_date'=>null,
            'cari_bakiye_etkisi'=>'yok',
            'banka_kasa_etkisi'=>'cikis',
        ], (string)($row['cari_name'] ?? 'Resmi Birim Ödemeleri'));
        $fixed++;
    }

    setting_set('migration_resmi_birim_odeme_gider_v1', '1');
    setting_set('migration_resmi_birim_odeme_gider_v1_fixed', (string)$fixed);
    setting_set('migration_resmi_birim_odeme_gider_v1_skipped_checks', (string)$skippedChecks);
    if ($fixed > 0 || $skippedChecks > 0) {
        log_action('Resmi Birim Ödemeleri eski kayıtları düzeltildi', $fixed . ' kayıt Gider yapıldı; ' . $skippedChecks . ' çek bağlantılı kayıt güvenlik için atlandı.');
    }
}

function super_admin_user_ids(): array { $raw=setting_get('super_admin_user_ids','[]')?:'[]'; $decoded=json_decode($raw,true); if(!is_array($decoded)) return []; $ids=[]; foreach($decoded as $id){$id=(int)$id;if($id>0)$ids[]=$id;} return array_values(array_unique($ids)); }
function is_super_admin(?int $userId=null): bool { if($userId===null){$u=current_user();$userId=(int)($u['id']??0);} return $userId>0&&in_array($userId,super_admin_user_ids(),true); }
function can_manage_users(): bool { $ids=super_admin_user_ids(); return empty($ids)?is_admin():is_super_admin(); }
function set_user_super_admin(int $userId,bool $enabled): void { if($userId<=0)return; $stmt=db()->prepare('SELECT id, username, display_name FROM users WHERE id=? LIMIT 1');$stmt->execute([$userId]);$target=$stmt->fetch()?:null;if($enabled&&(!$target||!is_fatih_user($target)))$enabled=false;$ids=super_admin_user_ids();if($enabled)$ids=[$userId];else $ids=array_values(array_filter($ids,fn($id)=>(int)$id!==$userId));$ids=array_values(array_unique(array_map('intval',$ids)));setting_set('super_admin_user_ids',json_encode($ids,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)); }
function require_super_admin(): void { require_login();if(!is_super_admin()){flash('error','Bu alan yalnızca süper yöneticiye açıktır.');redirect('dashboard.php');} }
function require_user_manager(): void { require_login();if(!can_manage_users()){flash('error','Kullanıcı tanımları yalnızca süper yönetici tarafından değiştirilebilir.');redirect('dashboard.php');} }
function can_access_private_finance_modules(): bool { $u=current_user();if(!$u)return false;return is_admin()||is_super_admin((int)($u['id']??0))||is_murat_limited_user($u); }
function require_private_finance_modules(): void { require_login();if(!can_access_private_finance_modules()){flash('error','Bu bölüm yalnızca özel finans yetkisi olan kullanıcılara açıktır.');redirect('dashboard.php');} }
function can_access_tax_payments(): bool { return can_access_private_finance_modules() || is_accounting_user(); }
function require_tax_payments(): void { require_login();if(!can_access_tax_payments()){flash('error','Vergi ödemeleri bölümüne erişim yetkiniz yok.');redirect('dashboard.php');} }
function can_access_receipt_modules(): bool { return can_access_private_finance_modules() || is_accounting_user(); }
function require_receipt_modules(): void { require_login();if(!can_access_receipt_modules()){flash('error','Tahsilat makbuzu bölümüne erişim yetkiniz yok.');redirect('dashboard.php');} }
function can_access_check_offer_modules(): bool { return can_access_private_finance_modules() || is_accounting_user(); }
function require_check_offer_modules(): void { require_login();if(!can_access_check_offer_modules()){flash('error','Bu bölüm için Çekler veya Teklif Ver yetkisi gerekiyor.');redirect('dashboard.php');} }
function check_offer_script_names(): array { return ['cekler.php','cek-senet-arsivi.php','cek-senet-belge-goruntule.php','cek-ek-belge.php','cek-gorsel-ac.php','cek-gorseli-yukle.php','cek-gorseli-goruntule.php','cek-senet-excel.php','teklif-ver.php','teklif-yazdir.php']; }
function private_finance_script_names(): array { return ['hesaplar.php']; }
function tax_payment_script_names(): array { return ['vergi-odemeleri.php','vergi-belge-indir.php']; }
function receipt_script_names(): array { return ['tahsilat-makbuzu.php','tahsilat-yazdir.php']; }
$currentScript=basename((string)($_SERVER['SCRIPT_NAME']??''));
if(is_logged_in()&&in_array($currentScript,check_offer_script_names(),true))require_check_offer_modules();
elseif(is_logged_in()&&in_array($currentScript,receipt_script_names(),true))require_receipt_modules();
elseif(is_logged_in()&&in_array($currentScript,tax_payment_script_names(),true))require_tax_payments();
elseif(is_logged_in()&&in_array($currentScript,private_finance_script_names(),true))require_private_finance_modules();
if(basename($_SERVER['SCRIPT_NAME']??'')==='kullanicilar.php'){if(is_logged_in()&&current_user()&&!can_manage_users()){flash('error','Kullanıcı tanımları yalnızca süper yönetici tarafından yönetilebilir.');redirect('dashboard.php');}if(($_SERVER['REQUEST_METHOD']??'')==='POST'&&($_POST['action']??'')==='update'&&verify_csrf($_POST['csrf_token']??null)&&is_logged_in()&&current_user()&&can_manage_users()){$targetUserId=(int)($_POST['id']??0);if($targetUserId>0){$postedRole=(string)($_POST['role']??'');$makeSuper=$postedRole==='super_admin'||(isset($_POST['is_super_admin'])&&(string)$_POST['is_super_admin']==='1');set_user_super_admin($targetUserId,$makeSuper);if($postedRole==='super_admin')$_POST['role']='admin';}}}

function page_header(string $title,string $active=''): void {
$u=current_user();$storeOnly=is_store_sales_user($u);$warehouseOnly=is_warehouse_user($u);$muratLimited=is_murat_limited_user($u);$fullAdmin=is_admin();
if($warehouseOnly){$nav=[['barkod_satis','barkod-satis.php','Barkodlu Satış','▣'],['magaza','magaza.php','Mağaza','▤'],['depo_cikis','depo-cikis.php','Depo Çıkış','⇥']];}elseif($storeOnly){$nav=[['barkod_satis','barkod-satis.php','Barkodlu Satış','▣'],['magaza','magaza.php','Mağaza','▤'],['depo_cikis','depo-cikis.php','Depo Çıkış','⇥']];}elseif($muratLimited){$nav=[['faturalar','faturalar.php','Faturalar','▤'],['sirket_evraklari','sirket-evraklari.php','Şirket Evrakları','▧'],['vergi_odemeleri','vergi-odemeleri.php','Vergi Ödemeleri','₺']];}else{$nav=[['dashboard','dashboard.php','Genel Bakış','⌂']];$nav[]=['cariler','cariler.php','Cariler','◎'];if($fullAdmin||is_accounting_user())$nav[]=['faturalar','faturalar.php','Faturalar','▤'];if(can_access_private_finance_modules())$nav[]=['hesaplar','hesaplar.php','Kasa / Banka','▣'];if(can_write()){$nav[]=['barkod_satis','barkod-satis.php','Barkodlu Satış','▣'];$nav[]=['uretim_takibi','uretim-takibi.php','Üretim Takibi','⚙'];$nav[]=['fiyat_listeleri','fiyat-listeleri.php','Fiyat Listeleri','₺'];$nav[]=['stok_takibi','stok-takibi.php','Stok Takibi','▦'];}if($fullAdmin||is_accounting_user())$nav[]=['magaza','magaza.php','Mağaza','▥'];if($fullAdmin||is_accounting_user())$nav[]=['depo_cikis','depo-cikis.php','Depo Çıkış','⇥'];if(can_access_tax_payments())$nav[]=['vergi_odemeleri','vergi-odemeleri.php','Vergi Ödemeleri','₺'];if(can_access_private_finance_modules())$nav[]=['kart_ekstre','kart-ekstre-takibi.php','Kart Ekstre Takibi','▧'];if($fullAdmin)$nav[]=['maaslar','maaslar.php','Maaşlar','₺'];if(can_access_check_offer_modules())$nav[]=['cekler','cekler.php','Çekler','◈'];if($fullAdmin)$nav[]=['hesap_dokumleri','hesap-dokumleri.php','Hesap Dökümleri','▥'];if(can_access_check_offer_modules())$nav[]=['teklif_ver','teklif-ver.php','Teklif Ver','✎'];if(can_access_receipt_modules())$nav[]=['tahsilat_makbuzu','tahsilat-makbuzu.php','Tahsilat Makbuzu','₺'];$nav[]=['sirket_evraklari','sirket-evraklari.php','Şirket Evrakları','▧'];$nav[]=['iplik_alisverisi','iplik-alisverisi.php','İplik Alışverişi','↔'];$nav[]=['ozel_alacaklar','ozel-alacaklar.php','Özel Alacak','◆'];$nav[]=['hareketler','hareketler.php','Hareketler','↕'];$nav[]=['belgeler','belgeler.php','Belgeler','▤'];$nav[]=['kategoriler','kategoriler.php','Kategoriler','▦'];$nav[]=['raporlar','raporlar.php','Raporlar','◷'];if(can_manage_users())$nav[]=['kullanicilar','kullanicilar.php','Kullanıcılar','♙'];$nav[]=['hesabim','hesabim.php','Hesabım','⚿'];if($fullAdmin){$nav[]=['yedekler','yedekler.php','Yedekleme','⇩'];$nav[]=['loglar','loglar.php','Loglar','☰'];}}
?>
<!doctype html><html lang="tr"><head><meta charset="utf-8" /><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover" /><meta name="theme-color" content="#17241c" /><meta name="apple-mobile-web-app-capable" content="yes" /><meta name="apple-mobile-web-app-status-bar-style" content="black-translucent" /><meta name="apple-mobile-web-app-title" content="Dumanlar" /><meta name="robots" content="noindex, nofollow" /><title><?php echo e($title); ?> | <?php echo e(APP_NAME); ?></title><link rel="icon" href="../assets/img/favicon.svg" type="image/svg+xml" /><link rel="apple-touch-icon" href="assets/app-icon-512.png" /><link rel="manifest" href="manifest.webmanifest" /><link rel="preconnect" href="https://fonts.googleapis.com" /><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin /><link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet" /><link rel="stylesheet" href="assets/muhasebe.css?v=515" /><link rel="stylesheet" href="assets/cek-renkleri.css?v=1" /><link rel="stylesheet" href="assets/mobil-panel.css?v=<?php echo (int)(@filemtime(__DIR__.'/assets/mobil-panel.css')?:1); ?>" /><style>.sidebar .brand img{width:42px;height:42px;object-fit:contain;background:#fff;border-radius:12px;padding:4px}.sidebar .brand span{line-height:1.05}<?php if(!can_access_private_finance_modules()): ?>a[href^="hesaplar.php"]{display:none!important}<?php endif; ?><?php if(!can_access_tax_payments()): ?>a[href^="vergi-odemeleri.php"]{display:none!important}<?php endif; ?><?php if(!can_access_receipt_modules()): ?>a[href^="tahsilat-makbuzu.php"]{display:none!important}<?php endif; ?><?php if(!can_access_check_offer_modules()): ?>a[href^="cekler.php"],a[href^="teklif-ver.php"]{display:none!important}<?php endif; ?><?php if($storeOnly): ?>body.store-sales-user .main>:not(.topbar):not(.store-sales-shell):not(.magaza-page-shell):not(.pos-shell):not(.exchange):not(.pos-product-page):not(.pv-head):not(.pv-summary):not(.pv-grid):not(.alert){display:none!important}body.store-sales-user .top-actions .ghost-link{display:none!important}<?php endif; ?><?php if($muratLimited): ?>body.murat-limited-user .top-actions .ghost-link{display:none!important}<?php endif; ?></style></head><body class="app-page<?php echo $storeOnly?' store-sales-user':($warehouseOnly?' warehouse-user':($muratLimited?' murat-limited-user':'')); ?>"><div class="app-shell"><aside class="sidebar"><a class="brand" href="<?php echo $warehouseOnly?'depo-cikis.php':($storeOnly?'magaza.php':($muratLimited?'faturalar.php':'dashboard.php')); ?>" aria-label="Dumanlar Muhasebe"><img src="assets/dumanlar-logo-arkaplansiz.png?v=1" alt="Dumanlar" /><span>Muhasebe <small><?php echo e(APP_VERSION); ?></small></span></a><nav class="side-nav" aria-label="Panel menüsü"><?php foreach($nav as $item): ?><a class="<?php echo $active===$item[0]?'active':''; ?>" href="<?php echo e($item[1]); ?>"><span class="nav-ico"><?php echo e($item[3]); ?></span><span><?php echo e($item[2]); ?></span></a><?php endforeach; ?></nav><div class="side-footer"><span><?php echo $warehouseOnly?'Depo Kullanıcısı':($storeOnly?'Mağaza Kullanıcısı':($muratLimited?'Fatura / Evrak / Vergi':(is_super_admin()?'Süper Yönetici':e(role_label($u['role']??'viewer'))))); ?></span><strong><?php echo e($u['display_name']??'Kullanıcı'); ?></strong></div></aside><main class="main"><header class="topbar"><button class="menu-toggle" type="button" data-menu-toggle>☰</button><div><p>Bitke özel alan</p><h1><?php echo e($title); ?></h1></div><div class="top-actions"><?php if(!$storeOnly): ?><a class="ghost-link" href="../" target="_blank" rel="noopener">Siteyi aç</a><?php endif; ?><span class="session-chip" title="İşlem yapılmazsa otomatik çıkış süresi"><?php echo !empty($_SESSION['remember_pwa'])?'30 gün':((int)(SESSION_TIMEOUT_SECONDS/3600).' saat'); ?></span><a class="logout-link" href="logout.php">Çıkış</a></div></header><?php foreach(get_flashes() as $flash): ?><div class="alert alert-<?php echo e($flash['type']); ?>"><?php echo e($flash['message']); ?></div><?php endforeach; ?>
<?php }

function page_footer(): void { $storeOnly=is_store_sales_user(); ?>
</main></div>
<script>window.BITKE_SUPER_ADMIN_IDS=<?php echo json_encode(super_admin_user_ids(),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); ?>;window.BITKE_COMPANY_TAX_NO=<?php echo json_encode(preg_replace('/\D+/','',(string)setting_get('company_tax_no','3140036788'))?:'3140036788',JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); ?>;window.BITKE_PRIVATE_FINANCE_ACCESS=<?php echo can_access_private_finance_modules()?'true':'false'; ?>;window.BITKE_STORE_SALES_ONLY=<?php echo $storeOnly?'true':'false'; ?>;</script>
<script src="assets/money-input.js?v=1"></script>
<script src="assets/muhasebe.js?v=518"></script>
<?php if($storeOnly): ?><script src="assets/magaza-kullanici-ekrani.js?v=2"></script><script src="assets/magaza-gunluk-satis.js?v=9"></script><?php else: ?>
<script src="assets/super-admin-role.js?v=2"></script><script src="assets/muhasebe-polish.js?v=4"></script><script src="assets/cariye-isleme-durumu.js?v=1"></script><script src="assets/cariden-cikar-kompakt.js?v=3"></script><script src="assets/hareket-satis-detay.js?v=2"></script><script src="assets/loglar-sadelestir.js?v=1"></script><script src="assets/teklif-hesap-fix.js?v=3"></script><script src="assets/teklif-barkod-auto.js?v=1"></script><script src="assets/cek-vade-uyari.js?v=5"></script><script src="assets/cari-doviz-bakiye.js?v=<?php echo (int)(@filemtime(__DIR__.'/assets/cari-doviz-bakiye.js')?:1); ?>"></script><script src="assets/dashboard-cari-pozisyon.js?v=6"></script><script src="assets/dashboard-nakit-cek-detay.js?v=1"></script><script src="assets/dashboard-acik-cekler.js?v=2"></script><script src="assets/dashboard-vade-hatirlatmalari.js?v=10"></script><script src="assets/vergi-odemeleri-link.js?v=1"></script><script src="assets/vergi-tahakkuk-v2.js?v=1"></script><script src="assets/fatura-okuma-core.js?v=7"></script><script src="assets/fatura-pdf-oku.js?v=3"></script><script src="assets/fatura-yeni-cari.js?v=2"></script><script src="assets/fatura-kdv-devir.js?v=2"></script><script src="assets/fatura-toplu-link.js?v=9"></script><script src="assets/fatura-toplu-yukle.js?v=5"></script><script src="assets/fatura-no-onar.js?v=2"></script><script src="assets/fatura-tarih-sirala.js?v=4"></script><script src="assets/fatura-cari-sec.js?v=3"></script><script src="assets/fatura-cari-okuma-duzelt.js?v=4"></script><script src="assets/fatura-yon-sec.js?v=1"></script><script src="assets/fatura-turleri.js?v=4"></script><script src="assets/fatura-tur-otomatik.js?v=3"></script><script src="assets/fatura-iade-turu.js?v=11"></script><script src="assets/nakliye-gider-modu.js?v=2"></script><script src="assets/cari-hareket-kaynak.js?v=6"></script><script src="assets/cek-liste-toplam.js?v=2"></script><script src="assets/hareket-cek-senet-tek-kayit.js?v=1"></script><script src="assets/cek-kapali-ayir.js?v=2"></script><script src="assets/maas-excel-aktar.js?v=6"></script><script src="assets/maas-haciz.js?v=2"></script><script src="assets/maas-puantaj-toplu-excel.js?v=2"></script><script src="assets/maas-puantaj-toplu-liste.js?v=2"></script><script src="assets/maas-personel-secim.js?v=1"></script><script src="assets/hesap-banka-detay.js?v=3"></script><?php endif; ?>
<script src="assets/mobil-panel.js?v=<?php echo (int)(@filemtime(__DIR__.'/assets/mobil-panel.js')?:1); ?>"></script></body></html>
<?php }
function badge(string $label,string $tone='neutral'): string { return '<span class="badge badge-'.e($tone).'">'.e($label).'</span>'; }

