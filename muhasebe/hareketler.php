<?php
require_once __DIR__ . '/layout.php';
require_login();
ensure_column(db(), 'movements', 'currency', "TEXT NOT NULL DEFAULT 'TL'");

function hareket_currency_options(): array { return ['TL'=>'TL', 'USD'=>'USD', 'EUR'=>'EUR']; }
function hareket_currency_value($value): string
{
    $value = strtoupper(trim((string)$value));
    return array_key_exists($value, hareket_currency_options()) ? $value : 'TL';
}
function hareket_money($amount, ?string $currency = 'TL'): string
{
    $currency = hareket_currency_value($currency ?: 'TL');
    return number_format((float)$amount, 2, ',', '.') . ' ' . $currency;
}

function hareket_cari_adi_anahtari(?int $cariId): string
{
    if (!$cariId) return '';
    $stmt = db()->prepare('SELECT name FROM cariler WHERE id=? LIMIT 1');
    $stmt->execute([$cariId]);
    $name = strtoupper(strtr(trim((string)($stmt->fetchColumn() ?: '')), [
        'Ç'=>'C','Ğ'=>'G','İ'=>'I','Ö'=>'O','Ş'=>'S','Ü'=>'U',
        'ç'=>'C','ğ'=>'G','ı'=>'I','i'=>'I','ö'=>'O','ş'=>'S','ü'=>'U',
    ]));
    $name = preg_replace('/[^A-Z0-9]+/', ' ', $name) ?: $name;
    return trim($name);
}

function hareket_muhtelif_cari_mi(?int $cariId): bool
{
    return strpos(hareket_cari_adi_anahtari($cariId), 'MUHTELIF FATURA GIRISI') !== false;
}

function hareket_resmi_birim_odemeleri_cari_mi(?int $cariId): bool
{
    return resmi_birim_odemeleri_cari_mi(db(), $cariId);
}

function hareket_muhtelif_nakitlerini_duzelt(): void
{
    $migrationKey = 'migration_muhtelif_cash_neutral_v1';
    if (setting_get($migrationKey, '0') === '1') return;
    $rows = db()->query("SELECT m.id, m.cari_id, m.movement_type FROM movements m JOIN cariler c ON c.id=m.cari_id WHERE COALESCE(m.is_cancelled,0)=0 AND m.movement_type IN ('odeme','tahsilat')")->fetchAll();
    $fixed = 0;
    foreach ($rows as $row) {
        $movementId = (int)$row['id'];
        if (!hareket_muhtelif_cari_mi((int)$row['cari_id'])) continue;
        $newType = (string)$row['movement_type'] === 'odeme' ? 'gider' : 'gelir';
        db()->prepare('UPDATE movements SET movement_type=?, due_date=NULL, updated_at=? WHERE id=?')->execute([$newType, now(), $movementId]);
        sync_movement_account_transaction($movementId);
        $fixed++;
    }
    setting_set($migrationKey, '1');
    if ($fixed > 0) log_action('Muhtelif nakit hareketleri cari bakiyesinden çıkarıldı', (string)$fixed . ' kayıt');
}

hareket_muhtelif_nakitlerini_duzelt();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_write();
    require_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'date_only') {
        $id = (int)($_POST['id'] ?? 0);
        $newDate = trim((string)($_POST['movement_date'] ?? ''));
        $stmt = db()->prepare('SELECT * FROM movements WHERE id=?');
        $stmt->execute([$id]);
        $oldMovement = $stmt->fetch();
        if (!$oldMovement || (int)($oldMovement['is_cancelled'] ?? 0) === 1) {
            flash('error', 'Hareket bulunamadı veya iptal edilmiş.');
            redirect('hareketler.php?include_cancelled=1');
        }
        $dateParts = explode('-', $newDate);
        if (count($dateParts) !== 3 || !checkdate((int)$dateParts[1], (int)$dateParts[2], (int)$dateParts[0])) {
            flash('error', 'Geçerli bir işlem tarihi seçmelisin.');
            redirect('hareketler.php?edit=' . $id);
        }
        db()->prepare('UPDATE movements SET movement_date=?, updated_at=? WHERE id=?')
            ->execute([$newDate, now(), $id]);
        sync_movement_account_transaction($id);
        audit_action('hareket', $id, 'tarih_duzeltildi', $oldMovement, ['movement_date'=>$newDate], movement_label((string)$oldMovement['movement_type']));
        log_action('Hareket tarihi düzeltildi', '#' . $id . ' / ' . tr_date((string)$oldMovement['movement_date']) . ' → ' . tr_date($newDate));
        flash('success', 'Yalnızca işlem tarihi düzeltildi; çek, vade, tutar ve bakiye bağlantıları değiştirilmedi.');
        redirect('hareketler.php?edit=' . $id);
    }

    if ($action === 'save') {
        $id = (int)($_POST['id'] ?? 0);
        $type = $_POST['movement_type'] ?? '';
        $postedCariId = ($_POST['cari_id'] ?? '') !== '' ? (int)$_POST['cari_id'] : null;
        $resmiBirimCashExpense = hareket_resmi_birim_odemeleri_cari_mi($postedCariId);
        if ($resmiBirimCashExpense) $type = 'gider';
        // A return category is authoritative even for old/cached forms posting gider.
        try {
            if (!$resmiBirimCashExpense) $type = customer_return_entry_type((string)$type, (int)($_POST['category_id'] ?? 0), $postedCariId);
            if (!$resmiBirimCashExpense && in_array($type, ['iade', RETURN_PAYABLE_REDUCTION_TYPE], true)) {
                if (!$postedCariId) throw new RuntimeException('İade için cari seçilmeli.');
                if ($id > 0) customer_return_assert_unlinked(db(), $id);
                $type = resolve_return_movement_type(db(), $postedCariId, hareket_currency_value($_POST['currency'] ?? 'TL'), (string)($_POST['movement_date'] ?? date('Y-m-d')), $id);
            }
        } catch (Throwable $e) {
            flash('error', $e->getMessage());
            redirect('hareketler.php' . ($id > 0 ? '?edit=' . $id : ''));
        }
        $muhtelifCashExpense = hareket_muhtelif_cari_mi($postedCariId) && $type === 'odeme';
        $neutralCashExpense = $muhtelifCashExpense || $resmiBirimCashExpense;
        if ($neutralCashExpense) $type = 'gider';
        $amount = decimal_from_input($_POST['amount'] ?? '0');
        $currency = hareket_currency_value($_POST['currency'] ?? 'TL');
        $date = $_POST['movement_date'] ?: date('Y-m-d');
        if (!isset(movement_types()[$type]) || $amount <= 0) {
            flash('error', 'Hareket tipi ve tutar kontrol edilmeli.');
            redirect('hareketler.php');
        }
        if (is_private_receivable_movement($type)) {
            if ($currency !== 'TL') {
                flash('error', 'Özel alacak şimdilik yalnızca TL kaydedilir. Dövizli borç/alacak için normal Alacak/Verecek hareketi kullan.');
                redirect('hareketler.php');
            }
            if ($id > 0) {
                flash('error', 'Özel alacak normal hareket düzenleme içinden dönüştürülemez. Yeni kayıt olarak ekleyin.');
                redirect('hareketler.php');
            }
            $cariIdForPrivate = ($_POST['cari_id'] ?? '') !== '' ? (int)$_POST['cari_id'] : 0;
            if ($cariIdForPrivate <= 0) {
                flash('error', 'Özel alacak için mutlaka cari seçilmeli.');
                redirect('hareketler.php');
            }
            try {
                $doc = handle_upload('document');
            } catch (Throwable $e) {
                flash('error', $e->getMessage());
                redirect('hareketler.php');
            }
            $stmt = db()->prepare('INSERT INTO private_receivables (cari_id, status, amount, receivable_date, description, document_type, document_path, document_name, document_mime, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $privatePayload = [
                $cariIdForPrivate,
                'acik',
                $amount,
                $date,
                trim($_POST['description'] ?? ''),
                $_POST['document_type'] ?: null,
                $doc['path'], $doc['name'], $doc['mime'],
                current_user()['id'] ?? null,
                now(), now()
            ];
            $stmt->execute($privatePayload);
            $newPrivateId = (int)db()->lastInsertId();
            log_action('Özel alacak eklendi', '#' . $cariIdForPrivate . ' - ' . money($amount)); audit_action('ozel_alacak', $newPrivateId, 'eklendi', null, ['cari_id'=>$cariIdForPrivate,'amount'=>$amount,'date'=>$date,'description'=>trim($_POST['description'] ?? '')], '#' . $cariIdForPrivate);
            flash('success', 'Özel alacak kaydedildi. Genel cari bakiyeyi, kasa/bankayı ve dashboard toplamlarını etkilemez.');
            redirect('cari-detay.php?id=' . $cariIdForPrivate);
        }
        $oldDoc = null;
        $oldMovement = null;
        if ($id > 0) {
            $stmt = db()->prepare('SELECT * FROM movements WHERE id=?');
            $stmt->execute([$id]);
            $oldMovement = $stmt->fetch() ?: null;
            $oldDoc = $oldMovement ? ['path'=>$oldMovement['document_path'] ?? null, 'name'=>$oldMovement['document_name'] ?? null, 'mime'=>$oldMovement['document_mime'] ?? null] : null;
            if ($resmiBirimCashExpense && $oldMovement && ((int)($oldMovement['check_id'] ?? 0) > 0 || (int)($oldMovement['is_check_adjustment'] ?? 0) === 1)) {
                flash('error', 'Çek bağlantılı eski hareket bu formdan resmî birim giderine dönüştürülemez.');
                redirect('hareketler.php?edit=' . $id);
            }
        }
        try {
            $doc = handle_upload('document', $oldDoc);
        } catch (Throwable $e) {
            flash('error', $e->getMessage());
            redirect('hareketler.php');
        }
        $accountId = ($_POST['account_id'] ?? '') !== '' ? (int)$_POST['account_id'] : null;
        $docTypeInput = $_POST['document_type'] ?: null;
        $paymentMethodInput = trim($_POST['payment_method'] ?? '');
        $isReturn = in_array($type, ['iade', RETURN_PAYABLE_REDUCTION_TYPE], true);
        $dueDateInput = ($neutralCashExpense || $isReturn) ? null : ($_POST['due_date'] ?: null);
        if ($isReturn) { $paymentMethodInput = ''; if ($docTypeInput === 'cek') $docTypeInput = null; }
        $checkLikeInput = ['movement_type' => $type, 'due_date' => $dueDateInput, 'payment_method' => $paymentMethodInput, 'document_type' => $docTypeInput];
        if (!movement_cash_direction($type) || movement_is_check_like($checkLikeInput)) $accountId = null;
        if ($resmiBirimCashExpense) {
            try { resmi_birim_odemeleri_banka_dogrula(db(), $accountId); }
            catch (Throwable $e) { flash('error', $e->getMessage()); redirect('hareketler.php' . ($id > 0 ? '?edit='.$id : '')); }
        }
        $rateInput = trim((string)($_POST['exchange_rate'] ?? ''));
        $exchangeRate = $currency === 'TL' ? null : ($rateInput !== '' ? decimal_from_input($rateInput) : null);
        $accountAmountTl = null;
        if ($currency !== 'TL') {
            if (($exchangeRate !== null && (!is_finite($exchangeRate) || $exchangeRate <= 0)) || ($accountId && $exchangeRate === null)) {
                flash('error', 'Dövizli kasa/banka işlemi için sıfırdan büyük geçerli bir kur girin.');
                redirect('hareketler.php' . ($id > 0 ? '?edit='.$id : ''));
            }
            if ($exchangeRate !== null) {
                $accountAmountTl = round($amount * $exchangeRate, 2);
                if (!is_finite($accountAmountTl) || $accountAmountTl <= 0 || $accountAmountTl > 999999999999.99) {
                    flash('error', 'TL karşılığı geçersiz veya çok yüksek. Tutar ve kuru kontrol edin.');
                    redirect('hareketler.php');
                }
            }
        }

        $payload = [
            $postedCariId,
            ($_POST['category_id'] ?? '') !== '' ? (int)$_POST['category_id'] : null,
            $accountId,
            $type,
            $amount,
            $currency,
            $exchangeRate,
            $accountAmountTl,
            $date,
            $dueDateInput,
            $paymentMethodInput,
            trim($_POST['description'] ?? ''),
            $docTypeInput,
            $doc['path'], $doc['name'], $doc['mime']
        ];
        if ($id > 0) {
            $stmt = db()->prepare('UPDATE movements SET cari_id=?, category_id=?, account_id=?, movement_type=?, amount=?, currency=?, exchange_rate=?, account_amount_tl=?, movement_date=?, due_date=?, payment_method=?, description=?, document_type=?, document_path=?, document_name=?, document_mime=?, updated_at=? WHERE id=?');
            $stmt->execute(array_merge($payload, [now(), $id]));
            delete_replaced_upload($oldDoc, $doc);
            sync_movement_account_transaction($id);
            if ($currency === 'TL') sync_movement_to_check($id);
            log_action('Hareket güncellendi', '#' . $id . ' ' . movement_label($type) . ' ' . hareket_money($amount, $currency)); audit_action('hareket', $id, 'guncellendi', $oldMovement, ['type'=>$type,'amount'=>$amount,'currency'=>$currency,'exchange_rate'=>$exchangeRate,'account_amount_tl'=>$accountAmountTl,'date'=>$date,'cari_id'=>$payload[0],'account_id'=>$accountId], movement_label($type));
            flash('success', $neutralCashExpense ? ($resmiBirimCashExpense ? 'Resmi Birim Ödemeleri hareketi gider olarak güncellendi. Cari bakiyesi etkilenmedi; seçilen banka/kasa hesabından düşüldü.' : 'Muhtelif ödeme gider olarak güncellendi. Cari bakiyesi etkilenmedi; seçilen banka/kasa hesabından düşüldü.') : 'Hareket güncellendi.');
        } else {
            $stmt = db()->prepare('INSERT INTO movements (cari_id, category_id, account_id, movement_type, amount, currency, exchange_rate, account_amount_tl, movement_date, due_date, payment_method, description, document_type, document_path, document_name, document_mime, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute(array_merge($payload, [current_user()['id'], now(), now()]));
            $newId = (int)db()->lastInsertId();
            sync_movement_account_transaction($newId);
            if ($currency === 'TL') sync_movement_to_check($newId);
            log_action('Hareket eklendi', movement_label($type) . ' ' . hareket_money($amount, $currency)); audit_action('hareket', $newId, 'eklendi', null, ['type'=>$type,'amount'=>$amount,'currency'=>$currency,'exchange_rate'=>$exchangeRate,'account_amount_tl'=>$accountAmountTl,'date'=>$date,'cari_id'=>$payload[0],'account_id'=>$accountId], movement_label($type));
            flash('success', $neutralCashExpense ? ($resmiBirimCashExpense ? 'Resmi Birim Ödemeleri hareketi gider olarak kaydedildi. Cari bakiyesi etkilenmedi; seçilen banka/kasa hesabından düşüldü.' : 'Muhtelif ödeme gider olarak kaydedildi. Cari bakiyesi etkilenmedi; seçilen banka/kasa hesabından düşüldü.') : 'Hareket eklendi.');
        }
        redirect('hareketler.php');
    }

    if ($action === 'repair_check_link') {
        $id = (int)($_POST['id'] ?? 0);
        $stmt = db()->prepare('SELECT * FROM movements WHERE id=?');
        $stmt->execute([$id]);
        $m = $stmt->fetch();
        if ($m && (int)($m['is_cancelled'] ?? 0) === 1 && !empty($m['check_id'])) {
            sync_movement_to_check($id, false);
            log_action('Mükerrer çek bağlantısı onarıldı', '#' . $id . ' / Çek #' . (int)$m['check_id']);
            flash('success', 'Asıl çek aktif harekete yeniden bağlandı.');
        }
        redirect('hareketler.php?include_cancelled=1');
    }

    if ($action === 'cancel') {
        $id = (int)($_POST['id'] ?? 0);
        $stmt = db()->prepare('SELECT * FROM movements WHERE id=?');
        $stmt->execute([$id]);
        $m = $stmt->fetch();
        if ($m && (int)($m['is_cancelled'] ?? 0) === 0) {
            $reason = trim((string)($_POST['cancel_reason'] ?? ''));
            $reasonLength = function_exists('mb_strlen') ? mb_strlen($reason, 'UTF-8') : strlen($reason);
            if ($reasonLength < 6) {
                flash('error', 'Hareket iptal nedeni en az 6 karakter olmalıdır.');
                redirect('hareketler.php');
            }
            db()->prepare('UPDATE movements SET is_cancelled=1, cancelled_at=?, cancelled_by=?, cancel_reason=?, updated_at=? WHERE id=?')
                ->execute([now(), current_user()['id'], $reason, now(), $id]);
            sync_movement_account_transaction($id);
            sync_movement_to_check($id, false);
            log_action('Hareket iptal edildi', '#' . $id . ' ' . movement_label($m['movement_type']) . ' ' . hareket_money($m['amount'], $m['currency'] ?? 'TL')); audit_action('hareket', $id, 'iptal', $m, ['is_cancelled'=>1,'cancel_reason'=>$reason], movement_label($m['movement_type']));
            flash('success', 'Hareket iptal edildi. Kayıt silinmedi; işlem geçmişinde korunuyor.');
        }
        redirect('hareketler.php');
    }
}

$cariler = cariler_for_select();
$movementCategoryDefinitions = [
    ['Fatura', 'gider'],
    ['Fiş', 'genel'],
    ['Tahsilat', 'gelir'],
    ['Ödeme', 'gider'],
    ['İade', 'genel'],
    ['Mal Alımı', 'gider'],
    ['Çek', 'genel'],
    ['Senet', 'genel'],
    ['Vergi', 'gider'],
    ['Nakliye', 'gider'],
    ['Kira', 'gider'],
    ['Genel', 'genel'],
    ['Diğer', 'genel'],
];
$insertMovementCategory = db()->prepare('INSERT OR IGNORE INTO categories (name, type, created_at) VALUES (?, ?, ?)');
foreach ($movementCategoryDefinitions as $categoryDefinition) {
    $insertMovementCategory->execute([$categoryDefinition[0], $categoryDefinition[1], now()]);
}
$categories = categories();
$accounts = accounts_for_select(true);
$edit = null;
if (!empty($_GET['edit'])) {
    $stmt = db()->prepare('SELECT * FROM movements WHERE id=?');
    $stmt->execute([(int)$_GET['edit']]);
    $edit = $stmt->fetch() ?: null;
    if ($edit && (int)($edit['is_cancelled'] ?? 0) === 1) {
        flash('error', 'İptal edilmiş hareket düzenlenemez. Gerekirse yeni düzeltme hareketi girin.');
        redirect('hareketler.php?include_cancelled=1');
    }
}
$categoriesByName = [];
foreach ($categories as $category) {
    $categoriesByName[(string)$category['name']] = $category;
}
$movementFormCategories = [];
foreach ($movementCategoryDefinitions as $categoryDefinition) {
    if (isset($categoriesByName[$categoryDefinition[0]])) {
        $movementFormCategories[] = $categoriesByName[$categoryDefinition[0]];
    }
}
// Eski bir hareket düzenlenirken artık standart listede olmayan mevcut kategoriyi koru.
if ($edit && !empty($edit['category_id'])) {
    $selectedCategoryId = (int)$edit['category_id'];
    $selectedCategoryExists = false;
    foreach ($movementFormCategories as $category) {
        if ((int)$category['id'] === $selectedCategoryId) {
            $selectedCategoryExists = true;
            break;
        }
    }
    if (!$selectedCategoryExists) {
        foreach ($categories as $category) {
            if ((int)$category['id'] === $selectedCategoryId) {
                $movementFormCategories[] = $category;
                break;
            }
        }
    }
}

function hareket_search_normalize($value): string
{
    $value = (string)$value;
    $map = [
        'Ç'=>'c','Ğ'=>'g','İ'=>'i','I'=>'i','Ö'=>'o','Ş'=>'s','Ü'=>'u',
        'Â'=>'a','Î'=>'i','Û'=>'u','Ä'=>'a','Ë'=>'e','Ï'=>'i','Ô'=>'o','È'=>'e','É'=>'e','Ê'=>'e',
        'ç'=>'c','ğ'=>'g','ı'=>'i','i'=>'i','ö'=>'o','ş'=>'s','ü'=>'u',
        'â'=>'a','î'=>'i','û'=>'u','ä'=>'a','ë'=>'e','ï'=>'i','ô'=>'o','è'=>'e','é'=>'e','ê'=>'e',
    ];
    $value = strtr($value, $map);
    $value = strtolower($value);
    $value = preg_replace('/[^a-z0-9]+/', ' ', $value) ?? $value;
    return trim(preg_replace('/\s+/', ' ', $value) ?? $value);
}

function hareket_search_matches(array $movement, string $query): bool
{
    $query = hareket_search_normalize($query);
    if ($query === '') return true;

    $fields = [
        $movement['id'] ?? '',
        $movement['description'] ?? '',
        $movement['cari_name'] ?? '',
        $movement['category_name'] ?? '',
        $movement['account_name'] ?? '',
        $movement['document_name'] ?? '',
        $movement['linked_check_no'] ?? '',
        $movement['linked_check_bank'] ?? '',
        $movement['payment_method'] ?? '',
        movement_label((string)($movement['movement_type'] ?? '')),
        document_type_label($movement['document_type'] ?? null),
        hareket_money((float)($movement['amount'] ?? 0), $movement['currency'] ?? 'TL'),
        tr_date($movement['movement_date'] ?? null),
        tr_date($movement['due_date'] ?? null),
    ];

    $haystack = hareket_search_normalize(implode(' ', $fields));
    $compactHaystack = str_replace(' ', '', $haystack);
    $compactQuery = str_replace(' ', '', $query);
    if ($query !== '' && strpos($haystack, $query) !== false) return true;
    if ($compactQuery !== '' && strpos($compactHaystack, $compactQuery) !== false) return true;

    $tokens = preg_split('/\s+/', $query, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    foreach ($tokens as $token) {
        if ($token !== '' && strpos($haystack, $token) === false && strpos($compactHaystack, $token) === false) return false;
    }
    return !empty($tokens);
}

$q = trim($_GET['q'] ?? '');
$cariId = trim($_GET['cari_id'] ?? '');
$type = trim($_GET['movement_type'] ?? '');
$accountId = trim($_GET['account_id'] ?? '');
$docType = trim($_GET['document_type'] ?? '');
$currencyFilter = hareket_currency_value($_GET['currency'] ?? '');
$currencyFilter = isset($_GET['currency']) && $_GET['currency'] !== '' ? $currencyFilter : '';
$start = trim($_GET['start'] ?? '');
$end = trim($_GET['end'] ?? '');
$includeCancelled = isset($_GET['include_cancelled']);
$where=[]; $params=[];
if (!$includeCancelled) { $where[]='COALESCE(m.is_cancelled,0)=0'; }
if ($cariId !== '') { $where[]='m.cari_id=?'; $params[]=(int)$cariId; }
if ($type !== '') { $where[]='m.movement_type=?'; $params[]=$type; }
if ($accountId !== '') { $where[]='m.account_id=?'; $params[]=(int)$accountId; }
if ($docType !== '') { $where[]='m.document_type=?'; $params[]=$docType; }
if ($currencyFilter !== '') { $where[]='COALESCE(m.currency,\'TL\')=?'; $params[]=$currencyFilter; }
if ($start !== '') { $where[]='m.movement_date>=?'; $params[]=$start; }
if ($end !== '') { $where[]='m.movement_date<=?'; $params[]=$end; }
$sql="SELECT m.*, c.name AS cari_name, cat.name AS category_name, a.name AS account_name, ch.id AS linked_check_id, ch.check_no AS linked_check_no, ch.bank_name AS linked_check_bank FROM movements m LEFT JOIN cariler c ON c.id=m.cari_id LEFT JOIN categories cat ON cat.id=m.category_id LEFT JOIN accounts a ON a.id=m.account_id LEFT JOIN checks ch ON ch.id=m.check_id";
if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
$sql .= ' ORDER BY m.movement_date DESC, m.id DESC';
if ($q === '') $sql .= ' LIMIT 500';
$stmt = db()->prepare($sql);
$stmt->execute($params);
$movements=$stmt->fetchAll();
if ($q !== '') {
    $movements = array_values(array_filter($movements, fn($movement) => hareket_search_matches($movement, $q)));
    $movements = array_slice($movements, 0, 500);
}
page_header('Hareketler', 'hareketler');
?>
<style>
.movement-top-row {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 16px;
}
.movement-cari-wide {
  grid-column: 1 / -1;
}
@media (max-width: 720px) {
  .movement-top-row { grid-template-columns: 1fr; }
  .movement-cari-wide { grid-column: auto; }
}
</style>
<section class="form-grid">
  <article class="panel-card form-card">
    <div class="card-head"><h3><?php echo $edit ? 'Hareket düzenle' : 'Yeni hareket'; ?></h3></div>
    <?php if (can_write()): ?>
    <form method="post" enctype="multipart/form-data" class="stack-form">
      <?php echo csrf_field(); ?>
      <input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?php echo e($edit['id'] ?? 0); ?>">
      <div class="movement-top-row">
        <label class="movement-cari-wide">Cari<select name="cari_id"><option value="">Cari seçilmedi</option><?php foreach($cariler as $c): $selected=(string)($edit['cari_id'] ?? ($_GET['cari_id'] ?? ''))===(string)$c['id']; ?><option value="<?php echo e($c['id']); ?>" <?php echo resmi_birim_odemeleri_cari_adi_mi((string)$c['name'])?'data-resmi-birim="1"':''; ?> <?php echo $selected?'selected':''; ?>><?php echo e($c['name']); ?> — <?php echo e($c['cari_type']); ?></option><?php endforeach; ?></select></label>
      <label>Tip<select name="movement_type" required data-cash-type><?php $entryTypes = $edit ? movement_types() : movement_entry_types(); foreach ($entryTypes as $key=>$meta): if ($key===RETURN_PAYABLE_REDUCTION_TYPE) continue; ?><option value="<?php echo e($key); ?>" <?php echo (in_array(($edit['movement_type'] ?? ''), ['iade',RETURN_PAYABLE_REDUCTION_TYPE],true)?$key==='iade':(($edit['movement_type'] ?? ($_GET['movement_type'] ?? ''))===$key))?'selected':''; ?>><?php echo e($meta['label']); ?></option><?php endforeach; ?></select><small>İade, karşı tarafa geri gönderilen ürün için kaydedilir; kasa/bankayı etkilemez. Özel Alacak genel bakiyeye işlemez.</small></label>
        <label>Kategori<select name="category_id"><option value="">Kategori yok</option><?php foreach($movementFormCategories as $cat): ?><option value="<?php echo e($cat['id']); ?>" <?php echo ((string)($edit['category_id'] ?? '')===(string)$cat['id'])?'selected':''; ?>><?php echo e($cat['name']); ?></option><?php endforeach; ?></select></label>
      </div>
      <div class="two-col">
        <label>Tutar<input data-money-input name="amount" type="text" inputmode="decimal" required value="<?php echo e($edit['amount'] ?? ''); ?>"></label>
        <label>Para birimi<select name="currency"><?php $currentCurrency = hareket_currency_value($edit['currency'] ?? 'TL'); foreach(hareket_currency_options() as $cur=>$label): ?><option value="<?php echo e($cur); ?>" <?php echo $currentCurrency===$cur?'selected':''; ?>><?php echo e($label); ?></option><?php endforeach; ?></select><small>Cari tutarı seçilen para biriminde kalır. Kasa/banka girişi veya çıkışı girilen kurla TL’ye çevrilir.</small></label>
      </div>
      <label data-fx-rate-wrap>Kur (1 <span data-fx-currency>USD</span> = kaç TL?)<input name="exchange_rate" type="text" inputmode="decimal" value="<?php echo e($edit['exchange_rate'] ?? ''); ?>" placeholder="Örn. 42,50"><small data-fx-preview aria-live="polite"></small></label>
      <div class="two-col">
        <label>İşlem tarihi<input name="movement_date" type="date" required value="<?php echo e($edit['movement_date'] ?? date('Y-m-d')); ?>"></label>
        <label>Vade tarihi<input name="due_date" type="date" value="<?php echo e($edit['due_date'] ?? ''); ?>"></label>
      </div>
      <div class="two-col">
        <label>Ödeme/Kasa hesabı<select name="account_id"><option value="">Kasa/banka seçilmedi</option><?php foreach($accounts as $a): ?><option value="<?php echo e($a['id']); ?>" data-account-type="<?php echo e($a['account_type']); ?>" <?php echo ((string)($edit['account_id'] ?? '')===(string)$a['id'])?'selected':''; ?>><?php echo e($a['name']); ?> — <?php echo e(account_type_label($a['account_type'])); ?></option><?php endforeach; ?></select><small>Tahsilat/gelir hesaba eklenir; ödeme/gider hesaptan düşer. Dövizli işlemlerde TL karşılığı kullanılır.</small></label>
        <label>Ödeme yöntemi<input name="payment_method" placeholder="Nakit, EFT, kart..." value="<?php echo e($edit['payment_method'] ?? ''); ?>"></label>
      </div>
      <div class="two-col">
        <label>Belge türü<select name="document_type"><option value="">Belge türü yok</option><?php foreach(document_types() as $key=>$label): ?><option value="<?php echo e($key); ?>" <?php echo (($edit['document_type'] ?? '')===$key)?'selected':''; ?>><?php echo e($label); ?></option><?php endforeach; ?></select></label>
      </div>
      <label>Açıklama<textarea name="description" rows="3"><?php echo e($edit['description'] ?? ''); ?></textarea></label>
      <label>Belge / fatura görseli <small>JPG, PNG, WEBP, HEIC veya PDF; max 10 MB</small><input name="document" type="file" accept="image/*,application/pdf"></label>
      <?php if (!empty($edit['document_path'])): ?><p class="muted">Mevcut belge: <a href="belge-indir.php?id=<?php echo e($edit['id']); ?>" target="_blank"><?php echo e($edit['document_name'] ?: 'Belge'); ?></a></p><?php endif; ?>
      <div class="form-actions"><button class="btn btn-primary" type="submit"><?php echo $edit ? 'Güncelle' : 'Hareket ekle'; ?></button><?php if ($edit): ?><a class="btn btn-secondary" href="hareketler.php">Vazgeç</a><?php endif; ?></div>
    </form>
    <?php if ($edit && !empty($edit['check_id'])): ?>
    <form method="post" class="date-only-correction">
      <?php echo csrf_field(); ?>
      <input type="hidden" name="action" value="date_only">
      <input type="hidden" name="id" value="<?php echo e($edit['id']); ?>">
      <label>Yalnızca işlem tarihini düzelt
        <input type="date" name="movement_date" required value="<?php echo e($edit['movement_date']); ?>">
        <small>Çek kaydını, vadeyi, tutarı ve bakiye bağlantılarını değiştirmez.</small>
      </label>
      <button class="btn btn-secondary" type="submit">İşlem tarihini düzelt</button>
    </form>
    <?php endif; ?>
    <?php else: ?><p class="muted">Görüntüleme yetkisindesiniz. Hareket ekleme/düzenleme kapalı.</p><?php endif; ?>
  </article>

  <article class="panel-card">
    <div class="card-head"><h3>Hareket listesi</h3><a href="export.php?type=movements&<?php echo e(http_build_query($_GET)); ?>">Excel CSV indir</a></div>
    <form class="filterbar multi ultra" method="get">
      <input name="q" placeholder="Açıklama/cari/hesap/belge ara" value="<?php echo e($q); ?>">
      <select name="cari_id"><option value="">Tüm cariler</option><?php foreach($cariler as $c): ?><option value="<?php echo e($c['id']); ?>" <?php echo $cariId!=='' && (int)$cariId===(int)$c['id']?'selected':''; ?>><?php echo e($c['name']); ?></option><?php endforeach; ?></select>
      <select name="movement_type"><option value="">Tüm tipler</option><?php foreach(movement_types() as $key=>$meta): ?><option value="<?php echo e($key); ?>" <?php echo $type===$key?'selected':''; ?>><?php echo e($meta['label']); ?></option><?php endforeach; ?></select>
      <select name="currency"><option value="">Tüm para birimleri</option><?php foreach(hareket_currency_options() as $cur=>$label): ?><option value="<?php echo e($cur); ?>" <?php echo $currencyFilter===$cur?'selected':''; ?>><?php echo e($label); ?></option><?php endforeach; ?></select>
      <select name="account_id"><option value="">Tüm hesaplar</option><?php foreach($accounts as $a): ?><option value="<?php echo e($a['id']); ?>" <?php echo $accountId!=='' && (int)$accountId===(int)$a['id']?'selected':''; ?>><?php echo e($a['name']); ?></option><?php endforeach; ?></select>
      <select name="document_type"><option value="">Tüm belgeler</option><?php foreach(document_types() as $key=>$label): ?><option value="<?php echo e($key); ?>" <?php echo $docType===$key?'selected':''; ?>><?php echo e($label); ?></option><?php endforeach; ?></select>
      <input type="date" name="start" value="<?php echo e($start); ?>"><input type="date" name="end" value="<?php echo e($end); ?>">
      <label class="check tiny"><input type="checkbox" name="include_cancelled" value="1" <?php echo $includeCancelled?'checked':''; ?>> İptalleri göster</label>
      <button class="btn btn-secondary" type="submit">Filtrele</button>
    </form>
    <div class="table-wrap">
      <table>
        <thead><tr><th>Tarih</th><th>Tip</th><th>Cari</th><th>Kategori/Hesap</th><th>Açıklama</th><th>Belge</th><th class="right">Tutar</th><th></th></tr></thead>
        <tbody>
          <?php if (!$movements): ?><tr><td colspan="8" class="empty">Hareket bulunamadı.</td></tr><?php endif; ?>
          <?php foreach($movements as $m): $cancelled=(int)($m['is_cancelled'] ?? 0)===1; ?>
          <tr class="<?php echo $cancelled ? 'row-cancelled' : ''; ?>">
            <td><?php echo e(tr_date($m['movement_date'])); ?><small><?php echo $m['due_date'] ? 'Vade: '.e(tr_date($m['due_date'])) : ''; ?></small></td>
            <td><?php echo $cancelled ? badge('İptal','neutral') : badge(movement_label($m['movement_type']), movement_tone($m['movement_type'])); ?></td>
            <td><?php echo $m['cari_id'] ? '<a href="cari-detay.php?id='.e($m['cari_id']).'">'.e($m['cari_name']).'</a>' : '-'; ?></td>
            <td><?php echo e($m['category_name'] ?: '-'); ?><small><?php echo e($m['account_name'] ?: ''); ?></small></td>
            <td><?php echo e($m['description'] ?: '-'); ?><small><?php echo e($m['payment_method'] ?: ''); ?><?php echo !empty($m['linked_check_id']) ? ' · <a href="cekler.php?q=' . e($m['linked_check_no'] ?: $m['linked_check_id']) . '">Çek #' . e($m['linked_check_id']) . '</a>' : ''; ?> <?php echo $cancelled ? ' · İptal: '.e($m['cancel_reason'] ?: '') : ''; ?></small></td>
            <td><?php echo $m['document_path'] ? '<a href="belge-indir.php?id='.e($m['id']).'" target="_blank">'.e(document_type_label($m['document_type'])).'</a>' : '-'; ?></td>
            <td class="right"><strong><?php echo e(hareket_money($m['amount'], $m['currency'] ?? 'TL')); ?></strong><?php if (!empty($m['exchange_rate']) && !empty($m['account_amount_tl'])): ?><small>Kur: <?php echo e($m['exchange_rate']); ?> · TL karşılığı: <?php echo e(money($m['account_amount_tl'])); ?></small><?php endif; ?></td>
            <td class="row-actions"><?php if(!$cancelled): ?><a href="hareketler.php?edit=<?php echo e($m['id']); ?>">Düzenle</a><?php if(can_write()): ?><form method="post" onsubmit="var r=window.prompt('Hareket iptal nedeni (en az 6 karakter):','');if(!r||r.trim().length<6){window.alert('İptal nedeni en az 6 karakter olmalıdır.');return false;}this.querySelector('[name=cancel_reason]').value=r.trim();return confirm('Hareket silinmeyecek, iptal edildi olarak işaretlenecek. Devam edilsin mi?');"><?php echo csrf_field(); ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?php echo e($m['id']); ?>"><input type="hidden" name="cancel_reason" value=""><button>İptal</button></form><?php endif; ?><?php else: ?><span class="muted">Kayıt korundu</span><?php if(can_write() && !empty($m['linked_check_id'])): ?><form method="post"><?php echo csrf_field(); ?><input type="hidden" name="action" value="repair_check_link"><input type="hidden" name="id" value="<?php echo e($m['id']); ?>"><button type="submit">Çek bağlantısını düzelt</button></form><?php endif; ?><?php endif; ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </article>
</section>
<script src="assets/resmi-birim-odeme-form.js?v=1"></script>
<script src="assets/hareket-doviz-kur.js?v=2"></script>
<?php page_footer(); ?>
