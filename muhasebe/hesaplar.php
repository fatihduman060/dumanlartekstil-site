<?php
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/magaza-odeme-dagilim-lib.php';
require_login();
try {
    magaza_odeme_dagilim_tablosunu_hazirla();
    magaza_odeme_dagilim_vadesi_gelenleri_isle();
} catch (Throwable $e) {
    flash('error', 'Vadesi gelen mağaza kart hareketleri senkronlanamadı: ' . $e->getMessage());
}
ensure_column(db(), 'account_transactions', 'transfer_group', 'TEXT');
ensure_column(db(), 'account_transactions', 'request_token', 'TEXT');
db()->exec("CREATE INDEX IF NOT EXISTS idx_account_transactions_transfer_group ON account_transactions(transfer_group)");
db()->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_account_transactions_request_token ON account_transactions(request_token) WHERE request_token IS NOT NULL AND request_token<>''");

function hesap_request_token($value): string
{
    $token = strtolower(trim((string)$value));
    return preg_match('/^[a-f0-9]{32,64}$/D', $token) ? $token : '';
}

function turkiye_banka_listesi(): array
{
    return [
        'T.C. Ziraat Bankası',
        'Türkiye Halk Bankası',
        'VakıfBank',
        'Türkiye İş Bankası',
        'Garanti BBVA',
        'Akbank',
        'Yapı Kredi Bankası',
        'QNB',
        'Enpara Bank',
        'DenizBank',
        'TEB',
        'ING Bank',
        'Fibabanka',
        'Şekerbank',
        'Anadolubank',
        'Alternatif Bank',
        'Odeabank',
        'HSBC Bank',
        'Burgan Bank',
        'ICBC Turkey Bank',
        'Turkish Bank',
        'Turkland Bank',
        'Arap Türk Bankası',
        'Citibank',
        'Deutsche Bank',
        'Bank of China Turkey',
        'MUFG Bank Turkey',
        'Ziraat Katılım',
        'Vakıf Katılım',
        'Türkiye Emlak Katılım',
        'Kuveyt Türk Katılım Bankası',
        'Albaraka Türk Katılım Bankası',
        'Türkiye Finans Katılım Bankası',
        'Halk Katılım',
        'Hayat Finans Katılım Bankası',
        'T.O.M. Katılım Bankası',
        'Adabank',
        'Aktif Bank',
        'Türk Eximbank',
        'İller Bankası',
        'Takasbank',
        'Diğer'
    ];
}

function banka_kart_adi(array $account): string
{
    $bank = trim((string)($account['bank_name'] ?? ''));
    if ($bank !== '') return $bank;
    return trim((string)($account['name'] ?? '')) ?: 'Banka adı girilmemiş';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_write();
    require_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'repair_sync') {
        require_admin();
        try {
            $sync = repair_account_sync(true);
            flash('success', 'Kasa/banka senkron kontrolü tamamlandı. Hareket: ' . $sync['movement_synced'] . ', çek: ' . $sync['check_synced'] . ', temizlenen eski kaynak kayıt: ' . $sync['deleted'] . '.');
        } catch (Throwable $e) {
            flash('error', 'Senkron kontrolü yapılamadı: ' . $e->getMessage());
        }
        redirect('hesaplar.php');
    }

    if ($action === 'zero_accounts') {
        require_admin();
        $date = $_POST['transaction_date'] ?: date('Y-m-d');
        $desc = trim($_POST['description'] ?? '');
        if ($desc === '') $desc = 'Maaş ve çek ödemeleri sonrası kasa/banka sıfırlama';
        $done = 0;
        $totalOut = 0.0;
        $totalIn = 0.0;
        db()->beginTransaction();
        try {
            foreach (accounts_for_select(true) as $account) {
                $accountId = (int)$account['id'];
                $balance = account_balance($accountId);
                if (abs($balance) < 0.005) continue;
                $direction = $balance > 0 ? 'out' : 'in';
                $amount = abs($balance);
                $lineDesc = $desc . ' / Sıfırlama öncesi bakiye: ' . money($balance);
                db()->prepare('INSERT INTO account_transactions (account_id, direction, amount, transaction_date, source_type, source_id, description, created_by, created_at) VALUES (?, ?, ?, ?, ?, NULL, ?, ?, ?)')
                    ->execute([$accountId, $direction, $amount, $date, 'zero', $lineDesc, current_user()['id'], now()]);
                $done++;
                if ($direction === 'out') $totalOut += $amount; else $totalIn += $amount;
            }
            db()->commit();
            log_action('Kasa/Banka sıfırlama', 'Hesap: ' . $done . ' / Çıkış: ' . money($totalOut) . ' / Giriş: ' . money($totalIn));
            audit_action('hesap_hareketi', null, 'sifirlama', null, ['accounts'=>$done,'out'=>$totalOut,'in'=>$totalIn,'date'=>$date,'description'=>$desc], 'kasa banka sıfırlama');
            flash('success', $done > 0 ? 'Kasa/banka hesapları sıfırlandı. İşlenen hesap: ' . $done . '.' : 'Sıfırlanacak bakiye yok; hesaplar zaten 0 görünüyor.');
        } catch (Throwable $e) {
            db()->rollBack();
            flash('error', 'Kasa/banka sıfırlama yapılamadı: ' . $e->getMessage());
        }
        redirect('hesaplar.php');
    }

    if ($action === 'save_account') {
        $id = (int)($_POST['id'] ?? 0);
        $type = $_POST['account_type'] ?? 'kasa';
        if (!isset(account_types()[$type])) $type = 'diger';
        $name = trim($_POST['name'] ?? '');
        $opening = decimal_from_input($_POST['opening_balance'] ?? '0');
        if ($name === '') {
            flash('error', 'Hesap adı boş olamaz.');
            redirect('hesaplar.php');
        }
        $bankName = trim($_POST['bank_name'] ?? '');
        if ($type === 'kasa') $bankName = '';
        $payload = [$type, $name, trim($_POST['iban'] ?? ''), $bankName, $opening, isset($_POST['is_active']) ? 1 : 0, trim($_POST['notes'] ?? '')];
        if ($id > 0) {
            $oldStmt = db()->prepare('SELECT * FROM accounts WHERE id=?');
            $oldStmt->execute([$id]);
            $oldAccount = $oldStmt->fetch() ?: null;
            db()->prepare('UPDATE accounts SET account_type=?, name=?, iban=?, bank_name=?, opening_balance=?, is_active=?, notes=?, updated_at=? WHERE id=?')
                ->execute(array_merge($payload, [now(), $id]));
            log_action('Kasa/Banka hesabı güncellendi', $name); audit_action('hesap', $id, 'guncellendi', $oldAccount, ['type'=>$type,'name'=>$name,'bank_name'=>$bankName,'opening_balance'=>$opening,'is_active'=>isset($_POST['is_active']) ? 1 : 0], $name);
            flash('success', 'Hesap güncellendi.');
        } else {
            db()->prepare('INSERT INTO accounts (account_type, name, iban, bank_name, opening_balance, is_active, notes, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute(array_merge($payload, [now(), now()]));
            $newAccountId = (int)db()->lastInsertId();
            log_action('Kasa/Banka hesabı eklendi', $name); audit_action('hesap', $newAccountId, 'eklendi', null, ['type'=>$type,'name'=>$name,'bank_name'=>$bankName,'opening_balance'=>$opening,'is_active'=>isset($_POST['is_active']) ? 1 : 0], $name);
            flash('success', 'Hesap eklendi.');
        }
        redirect('hesaplar.php');
    }

    if ($action === 'external_funding') {
        $accountId = (int)($_POST['account_id'] ?? 0);
        $amount = decimal_from_input($_POST['amount'] ?? '0');
        $date = trim((string)($_POST['transaction_date'] ?? date('Y-m-d')));
        $sourceKind = trim((string)($_POST['source_kind'] ?? 'diger'));
        $description = trim((string)($_POST['description'] ?? ''));
        $sourceLabels = [
            'ortak_sermaye' => 'Ortak / sermaye girişi',
            'dis_borc' => 'Dışarıdan alınan borç',
            'kasa_tamamlama' => 'Kasa eksiği tamamlama',
            'banka_tamamlama' => 'Banka eksiği tamamlama',
            'diger' => 'Diğer dış kaynak',
        ];
        if (!isset($sourceLabels[$sourceKind])) $sourceKind = 'diger';
        $accountStmt = db()->prepare('SELECT id, name FROM accounts WHERE id=? AND is_active=1 LIMIT 1');
        $accountStmt->execute([$accountId]);
        $fundingAccount = $accountStmt->fetch() ?: null;
        if (!$fundingAccount || $amount <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $description === '') {
            flash('error', 'Dışarıdan para girişi için aktif hesap, tarih, tutar ve açıklama zorunludur.');
            redirect('hesaplar.php#disaridan-para-girisi');
        }
        $fullDescription = $sourceLabels[$sourceKind] . ' / ' . $description;
        db()->prepare("INSERT INTO account_transactions
            (account_id, direction, amount, transaction_date, source_type, source_id, description, created_by, created_at)
            VALUES (?, 'in', ?, ?, 'external_funding', NULL, ?, ?, ?)")
            ->execute([$accountId, $amount, $date, $fullDescription, current_user()['id'], now()]);
        $newTransactionId = (int)db()->lastInsertId();
        log_action('Dışarıdan kasa/banka para girişi', ($fundingAccount['name'] ?? '') . ' / ' . money($amount));
        audit_action('hesap_hareketi', $newTransactionId, 'dis_kaynak_girisi', null, [
            'account_id'=>$accountId, 'amount'=>$amount, 'date'=>$date,
            'source_kind'=>$sourceKind, 'description'=>$description
        ], $fullDescription);
        flash('success', money($amount) . ' dış kaynak girişi ' . ($fundingAccount['name'] ?? 'hesap') . ' hesabına eklendi.');
        redirect('hesaplar.php#disaridan-para-girisi');
    }

    if ($action === 'cancel_external_funding') {
        $id = (int)($_POST['id'] ?? 0);
        $stmt = db()->prepare("SELECT at.*, a.name AS account_name FROM account_transactions at JOIN accounts a ON a.id=at.account_id WHERE at.id=? AND at.source_type='external_funding' AND at.direction='in' LIMIT 1");
        $stmt->execute([$id]);
        $funding = $stmt->fetch() ?: null;
        if (!$funding) {
            flash('error', 'Dış kaynak para girişi bulunamadı.');
            redirect('hesaplar.php#disaridan-para-girisi');
        }
        $reverseCheck = db()->prepare("SELECT id FROM account_transactions WHERE source_type='external_funding_reversal' AND source_id=? LIMIT 1");
        $reverseCheck->execute([$id]);
        if ($reverseCheck->fetchColumn()) {
            flash('warning', 'Bu dış kaynak girişi daha önce iptal edilmiş.');
            redirect('hesaplar.php#disaridan-para-girisi');
        }
        $reason = trim((string)($_POST['cancel_reason'] ?? ''));
        $reasonLength = function_exists('mb_strlen') ? mb_strlen($reason, 'UTF-8') : strlen($reason);
        if ($reasonLength < 6) {
            flash('error', 'Dış kaynak iptal nedeni en az 6 karakter olmalıdır.');
            redirect('hesaplar.php#disaridan-para-girisi');
        }
        db()->prepare("INSERT INTO account_transactions
            (account_id, direction, amount, transaction_date, source_type, source_id, description, created_by, created_at)
            VALUES (?, 'out', ?, ?, 'external_funding_reversal', ?, ?, ?, ?)")
            ->execute([(int)$funding['account_id'], (float)$funding['amount'], date('Y-m-d'), $id, 'İptal karşılığı: ' . ($funding['description'] ?? 'Dış kaynak para girişi') . ' / ' . $reason, current_user()['id'], now()]);
        $reversalId = (int)db()->lastInsertId();
        audit_action('hesap_hareketi', $id, 'dis_kaynak_iptal', $funding, ['reversal_transaction_id'=>$reversalId, 'reason'=>$reason], $funding['account_name'] ?? '');
        flash('success', 'Dış kaynak girişi iptal edildi; geçmiş kayıt korunarak karşı para çıkışı oluşturuldu.');
        redirect('hesaplar.php#disaridan-para-girisi');
    }


    if ($action === 'owner_salary_payment') {
        $accountId = (int)($_POST['account_id'] ?? 0);
        $amount = decimal_from_input($_POST['amount'] ?? '0');
        $date = trim((string)($_POST['transaction_date'] ?? date('Y-m-d')));
        $note = trim((string)($_POST['description'] ?? ''));
        $accountStmt = db()->prepare('SELECT id, name FROM accounts WHERE id=? AND is_active=1 LIMIT 1');
        $accountStmt->execute([$accountId]);
        $salaryAccount = $accountStmt->fetch() ?: null;
        if (!$salaryAccount || $amount <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            flash('error', 'Fatih Duman maaş çıkışı için aktif hesap, tarih ve sıfırdan büyük tutar zorunludur.');
            redirect('hesaplar.php#fatih-duman-maas');
        }
        $fullDescription = 'Maaş ödemesi: Fatih Duman' . ($note !== '' ? ' / ' . $note : '');
        db()->prepare("INSERT INTO account_transactions
            (account_id, direction, amount, transaction_date, source_type, source_id, description, created_by, created_at)
            VALUES (?, 'out', ?, ?, 'salary', NULL, ?, ?, ?)")
            ->execute([$accountId, $amount, $date, $fullDescription, current_user()['id'], now()]);
        $newTransactionId = (int)db()->lastInsertId();
        log_action('Fatih Duman maaş çıkışı', ($salaryAccount['name'] ?? '') . ' / ' . money($amount));
        audit_action('hesap_hareketi', $newTransactionId, 'fatih_duman_maas_cikisi', null, [
            'account_id'=>$accountId, 'amount'=>$amount, 'date'=>$date, 'description'=>$note
        ], $fullDescription);
        flash('success', money($amount) . ' Fatih Duman maaş ödemesi olarak ' . ($salaryAccount['name'] ?? 'hesap') . ' hesabından düşüldü.');
        redirect('hesaplar.php#fatih-duman-maas');
    }

    if ($action === 'cancel_owner_salary_payment') {
        $id = (int)($_POST['id'] ?? 0);
        $stmt = db()->prepare("SELECT at.*, a.name AS account_name FROM account_transactions at JOIN accounts a ON a.id=at.account_id WHERE at.id=? AND at.source_type='salary' AND at.source_id IS NULL AND at.direction='out' AND at.description LIKE 'Maaş ödemesi: Fatih Duman%' LIMIT 1");
        $stmt->execute([$id]);
        $salaryPayment = $stmt->fetch() ?: null;
        if (!$salaryPayment) {
            flash('error', 'Fatih Duman maaş çıkışı bulunamadı.');
            redirect('hesaplar.php#fatih-duman-maas');
        }
        $reverseCheck = db()->prepare("SELECT id FROM account_transactions WHERE source_type='salary_reversal' AND source_id=? LIMIT 1");
        $reverseCheck->execute([$id]);
        if ($reverseCheck->fetchColumn()) {
            flash('warning', 'Bu maaş çıkışı daha önce iptal edilmiş.');
            redirect('hesaplar.php#fatih-duman-maas');
        }
        $reason = trim((string)($_POST['cancel_reason'] ?? ''));
        $reasonLength = function_exists('mb_strlen') ? mb_strlen($reason, 'UTF-8') : strlen($reason);
        if ($reasonLength < 6) {
            flash('error', 'Maaş çıkışı iptal nedeni en az 6 karakter olmalıdır.');
            redirect('hesaplar.php#fatih-duman-maas');
        }
        db()->prepare("INSERT INTO account_transactions
            (account_id, direction, amount, transaction_date, source_type, source_id, description, created_by, created_at)
            VALUES (?, 'in', ?, ?, 'salary_reversal', ?, ?, ?, ?)")
            ->execute([(int)$salaryPayment['account_id'], (float)$salaryPayment['amount'], date('Y-m-d'), $id, 'İptal karşılığı: ' . ($salaryPayment['description'] ?? 'Fatih Duman maaş ödemesi') . ' / ' . $reason, current_user()['id'], now()]);
        $reversalId = (int)db()->lastInsertId();
        audit_action('hesap_hareketi', $id, 'fatih_duman_maas_iptal', $salaryPayment, ['reversal_transaction_id'=>$reversalId, 'reason'=>$reason], $salaryPayment['account_name'] ?? '');
        flash('success', 'Maaş çıkışı iptal edildi; geçmiş kayıt korunarak tutar hesaba geri eklendi.');
        redirect('hesaplar.php#fatih-duman-maas');
    }

    if ($action === 'manual_transaction') {
        $accountId = (int)($_POST['account_id'] ?? 0);
        $direction = $_POST['direction'] ?? '';
        $amount = decimal_from_input($_POST['amount'] ?? '0');
        $date = $_POST['transaction_date'] ?: date('Y-m-d');
        $requestToken = hesap_request_token($_POST['request_token'] ?? '');
        if ($accountId <= 0 || !in_array($direction, ['in','out'], true) || $amount <= 0 || $requestToken === '') {
            flash('error', 'Hesap, yön, tutar veya işlem anahtarı kontrol edilmeli.');
            redirect('hesaplar.php');
        }
        $tokenStmt = db()->prepare("SELECT id FROM account_transactions WHERE request_token=? LIMIT 1");
        $tokenStmt->execute([$requestToken]);
        $existingId = (int)($tokenStmt->fetchColumn() ?: 0);
        if ($existingId > 0) {
            flash('warning', 'Bu manuel hareket zaten kaydedilmişti; ikinci kayıt oluşturulmadı.');
            redirect('hesaplar.php');
        }
        try {
            db()->prepare('INSERT INTO account_transactions (account_id, direction, amount, transaction_date, source_type, source_id, request_token, description, created_by, created_at) VALUES (?, ?, ?, ?, ?, NULL, ?, ?, ?, ?)')
                ->execute([$accountId, $direction, $amount, $date, 'manual', $requestToken, trim($_POST['description'] ?? ''), current_user()['id'], now()]);
            $newTransactionId = (int)db()->lastInsertId();
            log_action('Kasa/Banka manuel hareket eklendi', ($direction === 'in' ? 'Giriş ' : 'Çıkış ') . money($amount));
            audit_action('hesap_hareketi', $newTransactionId, 'eklendi', null, ['account_id'=>$accountId,'direction'=>$direction,'amount'=>$amount,'date'=>$date,'request_token'=>$requestToken], 'manuel');
            flash('success', 'Manuel hesap hareketi eklendi.');
        } catch (Throwable $e) {
            $tokenStmt->execute([$requestToken]);
            if ($tokenStmt->fetchColumn()) flash('warning', 'Bu manuel hareket zaten kaydedilmişti; ikinci kayıt oluşturulmadı.');
            else flash('error', 'Manuel hesap hareketi kaydedilemedi: ' . $e->getMessage());
        }
        redirect('hesaplar.php');
    }

    if ($action === 'transfer') {
        $from = (int)($_POST['from_account_id'] ?? 0);
        $to = (int)($_POST['to_account_id'] ?? 0);
        $amount = decimal_from_input($_POST['amount'] ?? '0');
        $date = $_POST['transaction_date'] ?: date('Y-m-d');
        if ($from <= 0 || $to <= 0 || $from === $to || $amount <= 0) {
            flash('error', 'Virman için iki farklı hesap ve geçerli tutar seçilmeli.');
            redirect('hesaplar.php');
        }
        $desc = trim($_POST['description'] ?? 'Hesaplar arası virman');
        $requestToken = hesap_request_token($_POST['request_token'] ?? '');
        if ($requestToken === '') {
            flash('error', 'Virman işlem anahtarı geçersiz. Sayfayı yenileyip tekrar deneyin.');
            redirect('hesaplar.php');
        }
        $tokenStmt = db()->prepare("SELECT id FROM account_transactions WHERE request_token=? LIMIT 1");
        $tokenStmt->execute([$requestToken]);
        if ($tokenStmt->fetchColumn()) {
            flash('warning', 'Bu virman zaten kaydedilmişti; ikinci kez oluşturulmadı.');
            redirect('hesaplar.php');
        }
        $stamp = 'Virman #' . date('YmdHis');
        $transferGroup = $requestToken;
        db()->beginTransaction();
        try {
            db()->prepare('INSERT INTO account_transactions (account_id, direction, amount, transaction_date, source_type, source_id, transfer_group, request_token, description, created_by, created_at) VALUES (?, ?, ?, ?, ?, NULL, ?, ?, ?, ?, ?)')
                ->execute([$from, 'out', $amount, $date, 'transfer', $transferGroup, $requestToken, $stamp . ' - ' . $desc, current_user()['id'], now()]);
            $outId = (int)db()->lastInsertId();
            db()->prepare('INSERT INTO account_transactions (account_id, direction, amount, transaction_date, source_type, source_id, transfer_group, description, created_by, created_at) VALUES (?, ?, ?, ?, ?, NULL, ?, ?, ?, ?)')
                ->execute([$to, 'in', $amount, $date, 'transfer', $transferGroup, $stamp . ' - ' . $desc, current_user()['id'], now()]);
            $inId = (int)db()->lastInsertId();
            db()->commit();
            log_action('Kasa/Banka virman', money($amount));
            audit_action('hesap_hareketi', null, 'virman', null, [
                'from'=>$from,'to'=>$to,'amount'=>$amount,'date'=>$date,
                'transfer_group'=>$transferGroup,'out_id'=>$outId,'in_id'=>$inId
            ], $stamp);
            flash('success', 'Virman kaydı oluşturuldu.');
        } catch (Throwable $e) {
            if (db()->inTransaction()) db()->rollBack();
            $tokenStmt->execute([$requestToken]);
            if ($tokenStmt->fetchColumn()) flash('warning', 'Bu virman zaten kaydedilmişti; ikinci kez oluşturulmadı.');
            else flash('error', 'Virman kaydedilemedi: ' . $e->getMessage());
        }
        redirect('hesaplar.php');
    }

    if ($action === 'retire_inactive_cash_account') {
        require_admin();
        $from = (int)($_POST['from_account_id'] ?? 0);
        $to = (int)($_POST['to_account_id'] ?? 0);
        $expectedBalance = (float)($_POST['expected_balance'] ?? 0);
        $requestToken = hesap_request_token($_POST['request_token'] ?? '');
        if ($from <= 0 || $to <= 0 || $from === $to || $requestToken === '') {
            flash('error', 'Kasa devri için geçerli hesaplar ve işlem anahtarı seçilmeli.');
            redirect('hesaplar.php#hesap-listesi');
        }
        try {
            db()->beginTransaction();
            $accountStmt = db()->prepare('SELECT id, name, account_type, is_active FROM accounts WHERE id=?');
            $accountStmt->execute([$from]);
            $source = $accountStmt->fetch();
            $accountStmt->execute([$to]);
            $destination = $accountStmt->fetch();
            if (!$source || !$destination
                || $source['account_type'] !== 'kasa' || $destination['account_type'] !== 'kasa'
                || (int)$source['is_active'] !== 0 || (int)$destination['is_active'] !== 1) {
                throw new RuntimeException('Yalnızca pasif bir kasa aktif bir kasaya devredilebilir.');
            }
            $balance = round(account_balance($from), 2);
            if (abs($balance) < 0.005 || abs($balance - $expectedBalance) > 0.005) {
                throw new RuntimeException('Kasa bakiyesi değişmiş veya sıfırlanmış. Sayfayı yenileyip tekrar kontrol edin.');
            }
            $destinationBefore = round(account_balance($to), 2);
            $amount = abs($balance);
            $sourceDirection = $balance < 0 ? 'in' : 'out';
            $destinationDirection = $balance < 0 ? 'out' : 'in';
            $description = 'Pasif kasa bakiye devri: ' . $source['name'] . ' → ' . $destination['name']
                . ' / Önceki bakiye: ' . money($balance);
            $insert = db()->prepare('INSERT INTO account_transactions
                (account_id, direction, amount, transaction_date, source_type, source_id, transfer_group, request_token, description, created_by, created_at)
                VALUES (?, ?, ?, ?, ?, NULL, ?, ?, ?, ?, ?)');
            $date = date('Y-m-d');
            $createdAt = now();
            $insert->execute([$from, $sourceDirection, $amount, $date, 'transfer', $requestToken, $requestToken, $description, current_user()['id'], $createdAt]);
            $sourceTransactionId = (int)db()->lastInsertId();
            $insert->execute([$to, $destinationDirection, $amount, $date, 'transfer', $requestToken, null, $description, current_user()['id'], $createdAt]);
            $destinationTransactionId = (int)db()->lastInsertId();
            if (abs(account_balance($from)) > 0.005
                || abs(account_balance($to) - ($destinationBefore + $balance)) > 0.005) {
                throw new RuntimeException('Devir bakiyeleri doğrulanamadı.');
            }
            db()->commit();
            log_action('Pasif kasa bakiyesi devredildi', $description);
            audit_action('hesap_hareketi', null, 'pasif_kasa_devri', null, [
                'from' => $from, 'to' => $to, 'signed_balance' => $balance,
                'source_transaction_id' => $sourceTransactionId,
                'destination_transaction_id' => $destinationTransactionId,
                'transfer_group' => $requestToken,
            ], $description);
            flash('success', $source['name'] . ' bakiyesi ' . $destination['name'] . ' hesabına devredildi. Toplam kasa bakiyesi değişmedi.');
        } catch (Throwable $e) {
            if (db()->inTransaction()) db()->rollBack();
            flash('error', 'Pasif kasa devri yapılamadı: ' . $e->getMessage());
        }
        redirect('hesaplar.php#hesap-listesi');
    }

    if ($action === 'delete_transaction') {
        $id = (int)($_POST['id'] ?? 0);
        $reason = trim((string)($_POST['cancel_reason'] ?? ''));
        if (function_exists('mb_strlen') ? mb_strlen($reason, 'UTF-8') < 6 : strlen($reason) < 6) {
            flash('error', 'İptal nedeni en az 6 karakter olmalıdır.');
            redirect('hesaplar.php');
        }

        $stmt = db()->prepare("SELECT * FROM account_transactions WHERE id=? AND source_type IN ('manual','transfer','zero')");
        $stmt->execute([$id]);
        $tr = $stmt->fetch();
        if (!$tr) {
            flash('error', 'İptal edilecek hesap hareketi bulunamadı.');
            redirect('hesaplar.php');
        }

        $rows = [$tr];
        $transferGroup = trim((string)($tr['transfer_group'] ?? ''));
        if ((string)$tr['source_type'] === 'transfer') {
            if ($transferGroup !== '') {
                $pairStmt = db()->prepare("SELECT * FROM account_transactions WHERE source_type='transfer' AND transfer_group=? ORDER BY id");
                $pairStmt->execute([$transferGroup]);
                $rows = $pairStmt->fetchAll() ?: [];
            } else {
                // Eski virmanlarda grup alanı yoktu. Yalnız birebir güvenli eşleşme varsa iki tarafı birlikte bağla.
                $pairStmt = db()->prepare("SELECT * FROM account_transactions
                    WHERE source_type='transfer' AND transaction_date=? AND ABS(amount-?)<0.005 AND description=?
                    ORDER BY id");
                $pairStmt->execute([(string)$tr['transaction_date'], (float)$tr['amount'], (string)$tr['description']]);
                $rows = $pairStmt->fetchAll() ?: [];
                if (count($rows) === 2) {
                    $dirs = array_count_values(array_map(static function ($row) { return (string)$row['direction']; }, $rows));
                    if (($dirs['in'] ?? 0) !== 1 || ($dirs['out'] ?? 0) !== 1) $rows = [];
                }
                if (count($rows) === 2) {
                    $ids = array_map(static function ($row) { return (int)$row['id']; }, $rows);
                    sort($ids);
                    $transferGroup = 'legacy-' . substr(hash('sha256', implode('-', $ids)), 0, 24);
                    db()->prepare("UPDATE account_transactions SET transfer_group=? WHERE id IN (?,?)")
                        ->execute([$transferGroup, $ids[0], $ids[1]]);
                    foreach ($rows as &$legacyRow) $legacyRow['transfer_group'] = $transferGroup;
                    unset($legacyRow);
                }
            }
            if (count($rows) !== 2) {
                flash('error', 'Bu eski virmanın iki tarafı güvenle eşleştirilemedi. Tek tarafı iptal edilmedi.');
                redirect('hesaplar.php');
            }
        }

        foreach ($rows as $row) {
            $reverseType = (string)$row['source_type'] . '_reversal';
            $reverseCheck = db()->prepare("SELECT id FROM account_transactions WHERE source_type=? AND source_id=? LIMIT 1");
            $reverseCheck->execute([$reverseType, (int)$row['id']]);
            if ($reverseCheck->fetchColumn()) {
                flash('warning', 'Bu hesap hareketi daha önce iptal edilmiş.');
                redirect('hesaplar.php');
            }
        }

        $pdo = db();
        $pdo->beginTransaction();
        try {
            $reversalIds = [];
            foreach ($rows as $row) {
                $reverseDirection = (string)$row['direction'] === 'in' ? 'out' : 'in';
                $reverseType = (string)$row['source_type'] . '_reversal';
                $pdo->prepare("INSERT INTO account_transactions
                    (account_id,direction,amount,transaction_date,source_type,source_id,transfer_group,description,created_by,created_at)
                    VALUES (?,?,?,?,?,?,?,?,?,?)")
                    ->execute([
                        (int)$row['account_id'],
                        $reverseDirection,
                        (float)$row['amount'],
                        (string)$row['transaction_date'],
                        $reverseType,
                        (int)$row['id'],
                        $transferGroup !== '' ? $transferGroup : null,
                        'İptal karşılığı: ' . trim((string)($row['description'] ?? '')) . ' / ' . $reason,
                        current_user()['id'] ?? null,
                        now(),
                    ]);
                $reversalIds[] = (int)$pdo->lastInsertId();
            }
            audit_action('hesap_hareketi', $id, 'iptal', $tr, [
                'reason'=>$reason,
                'reversal_ids'=>$reversalIds,
                'transfer_group'=>$transferGroup !== '' ? $transferGroup : null,
                'affected_original_ids'=>array_map(static function ($row) { return (int)$row['id']; }, $rows),
            ], money((float)$tr['amount']));
            $pdo->commit();
            log_action('Kasa/Banka hareketi iptal edildi', '#' . $id . ' ' . money((float)$tr['amount']));
            flash('success', (string)$tr['source_type'] === 'transfer'
                ? 'Virmanın iki tarafı birlikte iptal edildi; eski kayıtlar korundu.'
                : 'Hesap hareketi iptal edildi; eski kayıt korunarak ters kayıt oluşturuldu.');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            flash('error', 'Hesap hareketi iptal edilemedi: ' . $e->getMessage());
        }
        redirect('hesaplar.php');
    }
}

$edit = null;
if (!empty($_GET['edit'])) {
    $stmt = db()->prepare('SELECT * FROM accounts WHERE id=?');
    $stmt->execute([(int)$_GET['edit']]);
    $edit = $stmt->fetch() ?: null;
}

$accounts = accounts_for_select(false);
$summary = account_summary();
$listedAccounts = array_values(array_filter($accounts, fn($a) =>
    (int)$a['is_active'] === 1 || abs(account_balance((int)$a['id'])) >= 0.005
));
$closedAccounts = array_values(array_filter($accounts, fn($a) =>
    (int)$a['is_active'] === 0 && abs(account_balance((int)$a['id'])) < 0.005
));
$activeCashAccounts = array_values(array_filter($accounts, fn($a) =>
    (int)$a['is_active'] === 1 && $a['account_type'] === 'kasa'
));
$bankList = turkiye_banka_listesi();
$bankCards = [];
foreach ($accounts as $account) {
    $balance = account_balance((int)$account['id']);
    if (($account['account_type'] ?? '') === 'banka') {
        $bankName = banka_kart_adi($account);
        if (!isset($bankCards[$bankName])) {
            $bankCards[$bankName] = ['name' => $bankName, 'balance' => 0.0, 'accounts' => 0, 'active' => 0, 'items' => []];
        }
        $bankCards[$bankName]['balance'] += $balance;
        $bankCards[$bankName]['accounts']++;
        if ((int)($account['is_active'] ?? 0) === 1) $bankCards[$bankName]['active']++;
        $bankCards[$bankName]['items'][] = [
            'id' => (int)$account['id'],
            'name' => (string)$account['name'],
            'iban' => (string)($account['iban'] ?? ''),
            'balance' => $balance,
            'active' => (int)($account['is_active'] ?? 0),
        ];
    }
}
usort($bankCards, fn($a, $b) => abs($b['balance']) <=> abs($a['balance']));
$selectedAccountId = max(0, (int)($_GET['account_id'] ?? 0));
$selectedAccount = null;
if ($selectedAccountId > 0) {
    $selectedStmt = db()->prepare('SELECT * FROM accounts WHERE id=? LIMIT 1');
    $selectedStmt->execute([$selectedAccountId]);
    $selectedAccount = $selectedStmt->fetch() ?: null;
    if (!$selectedAccount) $selectedAccountId = 0;
}
$transactionSql = "SELECT at.*, a.name AS account_name, a.account_type, a.bank_name, u.display_name AS user_name
    FROM account_transactions at
    JOIN accounts a ON a.id=at.account_id
    LEFT JOIN users u ON u.id=at.created_by";
if ($selectedAccountId > 0) {
    $stmt = db()->prepare($transactionSql . ' WHERE at.account_id=? ORDER BY at.transaction_date DESC, at.id DESC LIMIT 250');
    $stmt->execute([$selectedAccountId]);
} else {
    $stmt = db()->query($transactionSql . ' ORDER BY at.transaction_date DESC, at.id DESC LIMIT 80');
}
$transactions = $stmt->fetchAll();

$externalFundingStmt = db()->query("SELECT at.*, a.name AS account_name, a.account_type, a.bank_name, u.display_name AS user_name,
    EXISTS(SELECT 1 FROM account_transactions rev WHERE rev.source_type='external_funding_reversal' AND rev.source_id=at.id) AS is_cancelled
    FROM account_transactions at
    JOIN accounts a ON a.id=at.account_id
    LEFT JOIN users u ON u.id=at.created_by
    WHERE at.source_type='external_funding' AND at.direction='in'
    ORDER BY at.transaction_date DESC, at.id DESC LIMIT 40");
$externalFundings = $externalFundingStmt->fetchAll() ?: [];

$ownerSalaryStmt = db()->query("SELECT at.*, a.name AS account_name, a.account_type, a.bank_name, u.display_name AS user_name,
    EXISTS(SELECT 1 FROM account_transactions rev WHERE rev.source_type='salary_reversal' AND rev.source_id=at.id) AS is_cancelled
    FROM account_transactions at
    JOIN accounts a ON a.id=at.account_id
    LEFT JOIN users u ON u.id=at.created_by
    WHERE at.source_type='salary' AND at.source_id IS NULL AND at.direction='out'
      AND at.description LIKE 'Maaş ödemesi: Fatih Duman%'
    ORDER BY at.transaction_date DESC, at.id DESC LIMIT 40");
$ownerSalaryPayments = $ownerSalaryStmt->fetchAll() ?: [];

page_header('Kasa / Banka', 'hesaplar');
?>
<style>
.account-summary-link{display:block;text-decoration:none;color:inherit;cursor:pointer;position:relative;transition:transform .16s ease,box-shadow .16s ease}
.account-summary-link:after{content:'›';position:absolute;right:18px;top:50%;transform:translateY(-50%);font-size:28px;color:#758078}
.account-summary-link:hover,.account-summary-link:focus{transform:translateY(-2px);box-shadow:0 10px 24px rgba(23,63,41,.12);outline:2px solid #b8d4c2;outline-offset:2px}
.bank-account-card{padding:0;overflow:hidden}
.bank-account-card>summary{list-style:none;cursor:pointer;padding:18px;position:relative}
.bank-account-card>summary::-webkit-details-marker{display:none}
.bank-account-card>summary:after{content:'Hesapları göster ›';display:block;margin-top:8px;color:#28734b;font-weight:700;font-size:13px}
.bank-account-card[open]>summary:after{content:'Hesapları gizle ⌃'}
.bank-account-list{display:grid;gap:8px;padding:0 12px 12px;border-top:1px solid #e4e8e4}
.bank-account-link{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:13px 10px;border:1px solid #e5dccf;border-radius:12px;color:inherit;text-decoration:none;background:#fff}
.bank-account-link:hover,.bank-account-link:focus{background:#edf7f0;outline:2px solid #b8d4c2}
.bank-account-link small{display:block;margin-top:3px}
.bank-account-link strong:last-child{white-space:nowrap}
.account-filter-note{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:12px 16px;margin:0 16px 16px;border-radius:14px;background:#edf7f0}
@media(max-width:700px){.bank-account-list{gap:8px;padding:8px}.bank-account-link{align-items:stretch;flex-direction:column;gap:7px;padding:12px}.bank-account-link>span{display:block;min-width:0;line-height:1.2}.bank-account-link>span>strong{display:block;margin:0!important;font-size:16px!important;line-height:1.25!important;overflow-wrap:anywhere}.bank-account-link>span>small{margin:3px 0 0!important;font-size:12px;line-height:1.2}.bank-account-link>strong:last-child{display:block;width:100%;margin:0!important;padding:8px 0 0!important;border-top:1px solid #eee5d9;font-size:20px!important;line-height:1.15!important;text-align:left;opacity:1}.account-filter-note{align-items:flex-start;flex-direction:column}}
</style>
<section class="stats-grid four">
  <a class="stat-card account-summary-link" href="#hesap-listesi" aria-label="Tüm kasa ve banka hesaplarını göster"><span>Toplam bakiye</span><strong class="<?php echo $summary['total'] >= 0 ? 'text-success' : 'text-danger'; ?>"><?php echo e(money($summary['total'])); ?></strong><small>Kasa + banka toplamı</small></a>
  <a class="stat-card soft account-summary-link" href="#hesap-listesi" aria-label="Kasa hesaplarını göster"><span>Kasa</span><strong><?php echo e(money($summary['kasa'])); ?></strong><small>Nakit hesapları</small></a>
  <a class="stat-card soft account-summary-link" href="#banka-bakiyeleri" aria-label="Banka bakiyelerini göster"><span>Banka</span><strong><?php echo e(money($summary['banka'])); ?></strong><small>Banka hesapları toplamı</small></a>
  <a class="stat-card soft account-summary-link" href="#hesap-listesi" aria-label="Aktif hesapları göster"><span>Aktif hesap</span><strong><?php echo e($summary['active']); ?></strong><small>Kullanımdaki hesap</small></a>
</section>

<section class="panel-card" id="banka-bakiyeleri">
  <div class="card-head">
    <div><h3>Banka bakiyeleri</h3><span>Hangi bankada toplam ne kadar para olduğunu hızlı gör.</span></div>
    <strong><?php echo e(count($bankCards)); ?> banka</strong>
  </div>
  <?php if (!$bankCards): ?>
    <p class="empty">Henüz banka hesabı tanımlı değil. Yeni hesap eklerken hesap tipini Banka seçip banka adını listeden seçebilirsin.</p>
  <?php else: ?>
    <section class="stats-grid four">
      <?php foreach ($bankCards as $bank): ?>
        <details class="stat-card soft bank-account-card">
          <summary>
            <span><?php echo e($bank['name']); ?></span>
            <strong class="<?php echo $bank['balance'] >= 0 ? 'text-success' : 'text-danger'; ?>"><?php echo e(money($bank['balance'])); ?></strong>
            <small><?php echo e($bank['accounts']); ?> hesap · <?php echo e($bank['active']); ?> aktif</small>
          </summary>
          <div class="bank-account-list">
            <?php foreach ($bank['items'] as $bankAccount): ?>
              <a class="bank-account-link" href="hesaplar.php?account_id=<?php echo e($bankAccount['id']); ?>#hesap-hareketleri">
                <span><strong><?php echo e($bankAccount['name']); ?></strong><small><?php echo e($bankAccount['iban'] ?: ($bankAccount['active'] ? 'Aktif hesap' : 'Pasif hesap')); ?></small></span>
                <strong class="<?php echo $bankAccount['balance'] >= 0 ? 'text-success' : 'text-danger'; ?>"><?php echo e(money($bankAccount['balance'])); ?></strong>
              </a>
            <?php endforeach; ?>
          </div>
        </details>
      <?php endforeach; ?>
    </section>
  <?php endif; ?>
</section>

<?php if (is_admin()): ?>
<section class="panel-card soft-alert">
  <div class="card-head">
    <div>
      <h3>Kasa/Banka senkron kontrolü</h3>
      <span>Hareket veya çek düzenlemelerinden sonra kaynak kasa/banka hareketlerini yeniden eşler. Manuel ve virman kayıtlarına dokunmaz.</span>
    </div>
    <form method="post" onsubmit="return confirm('Kasa/banka kaynak hareketleri kontrol edilip yeniden eşlensin mi?');">
      <?php echo csrf_field(); ?>
      <input type="hidden" name="action" value="repair_sync">
      <button class="btn btn-secondary" type="submit">Senkron kontrol et</button>
    </form>
  </div>
</section>

<section class="panel-card soft-alert" style="border-color:#f0c36d;background:#fff8e8">
  <div class="card-head" style="align-items:flex-start">
    <div>
      <h3>Kasa/Banka bakiyelerini sıfırla</h3>
      <span>Aktif kasa ve banka hesaplarının mevcut bakiyesini 0,00 TL yapar. Açılış bakiyesine dokunmaz; her hesaba düzeltme hareketi atar.</span>
    </div>
    <form method="post" class="inline-form" onsubmit="return confirm('Tüm aktif kasa/banka hesaplarının bakiyesi 0,00 TL yapılacak. Bu işlem düzeltme hareketi oluşturur. Onaylıyor musunuz?');">
      <?php echo csrf_field(); ?>
      <input type="hidden" name="action" value="zero_accounts">
      <input type="date" name="transaction_date" value="<?php echo e(date('Y-m-d')); ?>" required>
      <input type="text" name="description" value="Maaş ve çek ödemeleri sonrası kasa/banka sıfırlama" style="min-width:300px">
      <button class="btn btn-danger" type="submit">Tüm hesapları sıfırla</button>
    </form>
  </div>
</section>
<?php endif; ?>

<section class="form-grid">
  <article class="panel-card form-card">
    <div class="card-head"><h3><?php echo $edit ? 'Hesap düzenle' : 'Yeni kasa/banka hesabı'; ?></h3></div>
    <?php if (can_write()): ?>
    <form method="post" class="stack-form">
      <?php echo csrf_field(); ?>
      <input type="hidden" name="action" value="save_account"><input type="hidden" name="id" value="<?php echo e($edit['id'] ?? 0); ?>">
      <div class="two-col">
        <label>Hesap tipi<select name="account_type"><?php foreach(account_types() as $key=>$meta): ?><option value="<?php echo e($key); ?>" <?php echo (($edit['account_type'] ?? 'kasa')===$key)?'selected':''; ?>><?php echo e($meta['label']); ?></option><?php endforeach; ?></select></label>
        <label>Hesap adı<input name="name" required value="<?php echo e($edit['name'] ?? ''); ?>" placeholder="Garanti TL / Ana Kasa"></label>
      </div>
      <div class="two-col">
        <label>Banka adı<select name="bank_name">
          <option value="">Kasa / banka seçilmedi</option>
          <?php $currentBank = trim((string)($edit['bank_name'] ?? '')); if ($currentBank !== '' && !in_array($currentBank, $bankList, true)): ?><option value="<?php echo e($currentBank); ?>" selected><?php echo e($currentBank); ?></option><?php endif; ?>
          <?php foreach($bankList as $bankName): ?><option value="<?php echo e($bankName); ?>" <?php echo $currentBank===$bankName?'selected':''; ?>><?php echo e($bankName); ?></option><?php endforeach; ?>
        </select><small>Banka hesabı için listeden seç; kasa hesabında boş bırakabilirsin.</small></label>
        <label>Açılış bakiyesi<input data-money-input name="opening_balance" type="text" inputmode="decimal" value="<?php echo e($edit['opening_balance'] ?? '0'); ?>"></label>
      </div>
      <label>IBAN<input name="iban" value="<?php echo e($edit['iban'] ?? ''); ?>" placeholder="TR__ ____ ____ ____ ____ ____ __"></label>
      <label>Not<textarea name="notes" rows="2"><?php echo e($edit['notes'] ?? ''); ?></textarea></label>
      <label class="check"><input type="checkbox" name="is_active" <?php echo ((int)($edit['is_active'] ?? 1)===1)?'checked':''; ?>> Aktif hesap</label>
      <div class="form-actions"><button class="btn btn-primary" type="submit"><?php echo $edit ? 'Güncelle' : 'Hesap ekle'; ?></button><?php if ($edit): ?><a class="btn btn-secondary" href="hesaplar.php">Vazgeç</a><?php endif; ?></div>
    </form>
    <?php else: ?><p class="muted">Görüntüleme yetkisindesiniz. Hesap ekleme/düzenleme kapalı.</p><?php endif; ?>
  </article>

  <article class="panel-card" id="hesap-listesi">
    <div class="card-head"><h3>Hesap listesi</h3><a href="export.php?type=account_transactions">Hareket CSV</a></div>
    <div class="table-wrap">
      <table>
        <thead><tr><th>Hesap</th><th>Tip</th><th>Banka / IBAN</th><th>Durum</th><th class="right">Bakiye</th><th></th></tr></thead>
        <tbody>
          <?php if(!$listedAccounts): ?><tr><td colspan="6" class="empty">Gösterilecek aktif veya bakiyeli hesap yok.</td></tr><?php endif; ?>
          <?php foreach($listedAccounts as $a): $bal=account_balance((int)$a['id']); ?>
          <tr>
            <td><strong><?php echo e($a['name']); ?></strong><small>Açılış: <?php echo e(money($a['opening_balance'])); ?></small></td>
            <td><?php echo badge(account_type_label($a['account_type']), account_type_tone($a['account_type'])); ?></td>
            <td><strong><?php echo e($a['bank_name'] ?: (($a['account_type'] ?? '') === 'kasa' ? 'Kasa' : '-')); ?></strong><small><?php echo e($a['iban'] ?: 'IBAN girilmedi'); ?></small></td>
            <td><?php echo ((int)$a['is_active']===1) ? badge('Aktif','success') : badge('Pasif','neutral'); ?></td>
            <td class="right"><strong class="<?php echo $bal>=0?'text-success':'text-danger'; ?>"><?php echo e(money($bal)); ?></strong></td>
            <td class="row-actions">
              <a href="hesaplar.php?account_id=<?php echo e($a['id']); ?>#hesap-hareketleri">Hareketler</a>
              <a href="hesaplar.php?edit=<?php echo e($a['id']); ?>">Düzenle</a>
              <?php if (is_admin() && (int)$a['is_active'] === 0 && $a['account_type'] === 'kasa'
                  && abs($bal) >= 0.005 && $activeCashAccounts): ?>
              <form method="post" onsubmit="return confirm('Pasif kasanın <?php echo e(money($bal)); ?> bakiyesi seçilen aktif kasaya devredilecek. Geçmiş hareketler korunacak. Devam edilsin mi?');">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="retire_inactive_cash_account">
                <input type="hidden" name="from_account_id" value="<?php echo e($a['id']); ?>">
                <input type="hidden" name="expected_balance" value="<?php echo e(round($bal, 2)); ?>">
                <input type="hidden" name="request_token" value="<?php echo e(bin2hex(random_bytes(16))); ?>">
                <select name="to_account_id" aria-label="Bakiye devredilecek kasa">
                  <?php foreach($activeCashAccounts as $cash): ?>
                  <option value="<?php echo e($cash['id']); ?>" <?php echo strcasecmp($cash['name'], 'Ana Kasa') === 0 ? 'selected' : ''; ?>><?php echo e($cash['name']); ?></option>
                  <?php endforeach; ?>
                </select>
                <button type="submit">Bakiyeyi devret</button>
              </form>
              <?php endif; ?>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php if ($closedAccounts): ?>
    <details style="margin-top:12px">
      <summary>Bakiyesi sıfır olan pasif hesaplar (<?php echo count($closedAccounts); ?>)</summary>
      <div class="table-wrap">
        <table>
          <thead><tr><th>Hesap</th><th>Tip</th><th>Durum</th><th class="right">Bakiye</th><th></th></tr></thead>
          <tbody>
            <?php foreach($closedAccounts as $a): ?>
            <tr>
              <td><strong><?php echo e($a['name']); ?></strong></td>
              <td><?php echo badge(account_type_label($a['account_type']), account_type_tone($a['account_type'])); ?></td>
              <td><?php echo badge('Pasif','neutral'); ?></td>
              <td class="right"><?php echo e(money(0)); ?></td>
              <td class="row-actions"><a href="hesaplar.php?account_id=<?php echo e($a['id']); ?>#hesap-hareketleri">Hareketler</a><a href="hesaplar.php?edit=<?php echo e($a['id']); ?>">Düzenle</a></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </details>
    <?php endif; ?>
  </article>
</section>

<section class="panel-card" id="fatih-duman-maas" style="border-color:#d5b879;background:linear-gradient(135deg,#fff,#fff9ed)">
  <div class="card-head">
    <div><h3>Fatih Duman maaş çıkışı</h3><span>Fatih Duman kasadan veya bankadan para aldığında maaş ödemesi olarak kaydet.</span></div>
    <strong>Maaş ödemesi</strong>
  </div>
  <?php if (can_write()): ?>
  <form method="post" class="stack-form" style="padding:16px" onsubmit="return confirm('Girilen tutar seçilen hesaptan Fatih Duman maaş ödemesi olarak düşülecek. Onaylıyor musunuz?');">
    <?php echo csrf_field(); ?><input type="hidden" name="action" value="owner_salary_payment">
    <div class="two-col">
      <label>Çıkış yapılacak hesap<select name="account_id" required><option value="">Hesap seç</option><?php foreach(accounts_for_select(true) as $a): ?><option value="<?php echo e($a['id']); ?>"><?php echo e($a['name']); ?> — <?php echo e($a['bank_name'] ?: account_type_label($a['account_type'])); ?></option><?php endforeach; ?></select></label>
      <label>Maaş tutarı<input data-money-input name="amount" type="text" inputmode="decimal" placeholder="0,00" required></label>
    </div>
    <div class="two-col">
      <label>Ödeme tarihi<input type="date" name="transaction_date" value="<?php echo e(date('Y-m-d')); ?>" required></label>
      <label>Açıklama<input name="description" placeholder="Örn. Ağustos maaş ödemesi / kasadan alındı"></label>
    </div>
    <button class="btn btn-primary" type="submit">Maaş olarak hesaptan düş</button>
  </form>
  <?php else: ?><p class="muted" style="padding:16px">Görüntüleme yetkisindesiniz. Maaş çıkışı ekleme kapalı.</p><?php endif; ?>

  <div class="table-wrap">
    <table>
      <thead><tr><th>Tarih</th><th>Hesap</th><th>Açıklama</th><th>Kaydeden</th><th class="right">Maaş çıkışı</th><th>Durum / İşlem</th></tr></thead>
      <tbody>
        <?php if(!$ownerSalaryPayments): ?><tr><td colspan="6" class="empty">Henüz Fatih Duman maaş çıkışı yok.</td></tr><?php endif; ?>
        <?php foreach($ownerSalaryPayments as $payment): $paymentCancelled=(int)$payment['is_cancelled']===1; ?><tr style="<?php echo $paymentCancelled?'opacity:.6;background:#faf8f4':''; ?>">
          <td><?php echo e(tr_date($payment['transaction_date'])); ?></td>
          <td><strong><?php echo e($payment['account_name']); ?></strong><small><?php echo e($payment['bank_name'] ?: account_type_label($payment['account_type'])); ?></small></td>
          <td><?php echo e($payment['description']); ?></td>
          <td><?php echo e($payment['user_name'] ?: '-'); ?></td>
          <td class="right"><strong class="text-danger"><?php echo e(money($payment['amount'])); ?></strong></td>
          <td><?php if($paymentCancelled): ?><?php echo badge('İptal edildi','neutral'); ?><?php elseif(can_write()): ?><form method="post" onsubmit="var r=window.prompt('Maaş çıkışı iptal nedeni (en az 6 karakter):','');if(!r||r.trim().length<6){window.alert('İptal nedeni en az 6 karakter olmalıdır.');return false;}this.querySelector('[name=cancel_reason]').value=r.trim();return confirm('Bu maaş çıkışı iptal edilsin mi? Tutar seçilen hesaba geri eklenecek.');"><?php echo csrf_field(); ?><input type="hidden" name="action" value="cancel_owner_salary_payment"><input type="hidden" name="id" value="<?php echo e($payment['id']); ?>"><input type="hidden" name="cancel_reason" value=""><button>İptal et</button></form><?php else: ?><?php echo badge('Aktif','success'); ?><?php endif; ?></td>
        </tr><?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>

<section class="panel-card" id="disaridan-para-girisi" style="border-color:#a9d7b8;background:linear-gradient(135deg,#fff,#f2fbf5)">
  <div class="card-head">
    <div><h3>Dışarıdan kasa/banka para girişi</h3><span>Kasa veya banka eksiğinin hangi kaynakla tamamlandığını açıklamasıyla kaydet.</span></div>
    <strong>Kaynak takibi</strong>
  </div>
  <?php if (can_write()): ?>
  <form method="post" class="stack-form" style="padding:16px">
    <?php echo csrf_field(); ?><input type="hidden" name="action" value="external_funding">
    <div class="two-col">
      <label>Para girilecek hesap<select name="account_id" required><option value="">Hesap seç</option><?php foreach(accounts_for_select(true) as $a): ?><option value="<?php echo e($a['id']); ?>"><?php echo e($a['name']); ?> — <?php echo e($a['bank_name'] ?: account_type_label($a['account_type'])); ?></option><?php endforeach; ?></select></label>
      <label>Giriş kaynağı<select name="source_kind" required><option value="ortak_sermaye">Ortak / sermaye girişi</option><option value="dis_borc">Dışarıdan alınan borç</option><option value="kasa_tamamlama">Kasa eksiği tamamlama</option><option value="banka_tamamlama">Banka eksiği tamamlama</option><option value="diger">Diğer dış kaynak</option></select></label>
    </div>
    <div class="two-col"><label>Tutar<input data-money-input name="amount" type="text" inputmode="decimal" placeholder="0,00" required></label><label>Giriş tarihi<input type="date" name="transaction_date" value="<?php echo e(date('Y-m-d')); ?>" required></label></div>
    <label>Açıklama<textarea name="description" rows="2" placeholder="Örn. Ortak Fatih Duman tarafından kasa eksiği tamamlandı / borç alınan kişi ve geri ödeme bilgisi" required></textarea><small>Paranın nereden geldiğini ve neden eklendiğini açıkça yaz.</small></label>
    <button class="btn btn-primary" type="submit">Parayı hesaba ekle</button>
  </form>
  <?php else: ?><p class="muted" style="padding:16px">Görüntüleme yetkisindesiniz. Para girişi ekleme kapalı.</p><?php endif; ?>

  <div class="table-wrap">
    <table>
      <thead><tr><th>Tarih</th><th>Hesap</th><th>Kaynak / Açıklama</th><th>Kaydeden</th><th class="right">Giriş</th><th>Durum / İşlem</th></tr></thead>
      <tbody>
        <?php if(!$externalFundings): ?><tr><td colspan="6" class="empty">Henüz dışarıdan para girişi kaydı yok.</td></tr><?php endif; ?>
        <?php foreach($externalFundings as $funding): $fundingCancelled=(int)$funding['is_cancelled']===1; ?><tr style="<?php echo $fundingCancelled?'opacity:.6;background:#faf8f4':''; ?>">
          <td><?php echo e(tr_date($funding['transaction_date'])); ?></td>
          <td><strong><?php echo e($funding['account_name']); ?></strong><small><?php echo e($funding['bank_name'] ?: account_type_label($funding['account_type'])); ?></small></td>
          <td><?php echo e($funding['description']); ?></td>
          <td><?php echo e($funding['user_name'] ?: '-'); ?></td>
          <td class="right"><strong class="text-success"><?php echo e(money($funding['amount'])); ?></strong></td>
          <td><?php if($fundingCancelled): ?><?php echo badge('İptal edildi','neutral'); ?><?php elseif(can_write()): ?><form method="post" onsubmit="var r=window.prompt('Dış kaynak iptal nedeni (en az 6 karakter):','');if(!r||r.trim().length<6){window.alert('İptal nedeni en az 6 karakter olmalıdır.');return false;}this.querySelector('[name=cancel_reason]').value=r.trim();return confirm('Bu dış kaynak para girişi iptal edilsin mi? Kayıt silinmez, karşı para çıkışı oluşturulur.');"><?php echo csrf_field(); ?><input type="hidden" name="action" value="cancel_external_funding"><input type="hidden" name="id" value="<?php echo e($funding['id']); ?>"><input type="hidden" name="cancel_reason" value=""><button>İptal et</button></form><?php else: ?><?php echo badge('Aktif','success'); ?><?php endif; ?></td>
        </tr><?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>

<?php if (can_write()): ?>
<section class="content-grid compact">
  <article class="panel-card">
    <div class="card-head"><h3>Manuel kasa/banka hareketi</h3><span>Cari dışı giriş/çıkış</span></div>
    <form method="post" class="stack-form">
      <?php echo csrf_field(); ?><input type="hidden" name="action" value="manual_transaction"><input type="hidden" name="request_token" value="<?php echo e(bin2hex(random_bytes(16))); ?>">
      <label>Hesap<select name="account_id" required><?php foreach(accounts_for_select(true) as $a): ?><option value="<?php echo e($a['id']); ?>"><?php echo e($a['name']); ?> — <?php echo e($a['bank_name'] ?: account_type_label($a['account_type'])); ?></option><?php endforeach; ?></select></label>
      <div class="two-col"><label>Yön<select name="direction"><option value="in">Giriş</option><option value="out">Çıkış</option></select></label><label>Tutar<input data-money-input name="amount" type="text" inputmode="decimal" required></label></div>
      <label>Tarih<input type="date" name="transaction_date" value="<?php echo e(date('Y-m-d')); ?>" required></label>
      <label>Açıklama<textarea name="description" rows="2" placeholder="Kasa düzeltme, banka masrafı..."></textarea></label>
      <button class="btn btn-primary" type="submit">Hareket ekle</button>
    </form>
  </article>
  <article class="panel-card">
    <div class="card-head"><h3>Hesaplar arası virman</h3><span>Kasa → banka / banka → kasa</span></div>
    <form method="post" class="stack-form">
      <?php echo csrf_field(); ?><input type="hidden" name="action" value="transfer"><input type="hidden" name="request_token" value="<?php echo e(bin2hex(random_bytes(16))); ?>">
      <div class="two-col"><label>Çıkış hesabı<select name="from_account_id" required><?php foreach(accounts_for_select(true) as $a): ?><option value="<?php echo e($a['id']); ?>"><?php echo e($a['name']); ?><?php echo $a['bank_name'] ? ' — '.e($a['bank_name']) : ''; ?></option><?php endforeach; ?></select></label><label>Giriş hesabı<select name="to_account_id" required><?php foreach(accounts_for_select(true) as $a): ?><option value="<?php echo e($a['id']); ?>"><?php echo e($a['name']); ?><?php echo $a['bank_name'] ? ' — '.e($a['bank_name']) : ''; ?></option><?php endforeach; ?></select></label></div>
      <div class="two-col"><label>Tutar<input data-money-input name="amount" type="text" inputmode="decimal" required></label><label>Tarih<input type="date" name="transaction_date" value="<?php echo e(date('Y-m-d')); ?>" required></label></div>
      <label>Açıklama<input name="description" value="Hesaplar arası virman"></label>
      <button class="btn btn-secondary" type="submit">Virman yap</button>
    </form>
  </article>
</section>
<?php endif; ?>

<section class="panel-card" id="hesap-hareketleri">
  <div class="card-head"><h3><?php echo $selectedAccount ? e($selectedAccount['name']) . ' hareketleri' : 'Son kasa/banka hareketleri'; ?></h3><span><?php echo $selectedAccount ? e($selectedAccount['bank_name'] ?: account_type_label($selectedAccount['account_type'])) : 'Hareket, çek ve manuel kayıtlar'; ?></span></div>
  <?php if ($selectedAccount): ?><div class="account-filter-note"><span><strong>Yalnızca bu hesap gösteriliyor:</strong> <?php echo e($selectedAccount['name']); ?> · <?php echo e(money(account_balance($selectedAccountId))); ?></span><a class="btn btn-secondary" href="hesaplar.php#hesap-hareketleri">Tüm hareketleri göster</a></div><?php endif; ?>
  <div class="table-wrap">
    <table>
      <thead><tr><th>Tarih</th><th>Hesap</th><th>Kaynak</th><th>Açıklama</th><th class="right">Giriş</th><th class="right">Çıkış</th><th></th></tr></thead>
      <tbody>
      <?php if(!$transactions): ?><tr><td colspan="7" class="empty">Hesap hareketi yok.</td></tr><?php endif; ?>
      <?php foreach($transactions as $tr): ?>
        <tr>
          <td><?php echo e(tr_date($tr['transaction_date'])); ?></td>
          <td><strong><?php echo e($tr['account_name']); ?></strong><small><?php echo e($tr['bank_name'] ?: account_type_label($tr['account_type'])); ?></small></td>
          <td><?php echo badge($tr['source_type'], $tr['source_type']==='manual'?'neutral':($tr['source_type']==='movement'?'success':'info')); ?></td>
          <td><?php echo e($tr['description'] ?: '-'); ?><small><?php echo e($tr['user_name'] ?: ''); ?></small></td>
          <td class="right"><?php echo $tr['direction']==='in' ? '<strong class="text-success">'.e(money($tr['amount'])).'</strong>' : '-'; ?></td>
          <td class="right"><?php echo $tr['direction']==='out' ? '<strong class="text-danger">'.e(money($tr['amount'])).'</strong>' : '-'; ?></td>
          <td class="row-actions"><?php if(can_write() && in_array($tr['source_type'], ['manual','transfer','zero'], true)): ?><form method="post" onsubmit="var r=window.prompt('Hesap hareketi iptal nedeni (en az 6 karakter):','');if(!r||r.trim().length<6){window.alert('İptal nedeni en az 6 karakter olmalıdır.');return false;}this.querySelector('[name=cancel_reason]').value=r.trim();return confirm('Bu hareket silinmeyecek; ters kayıt oluşturularak iptal edilecek. Virman ise iki taraf birlikte iptal edilir. Devam edilsin mi?');"><?php echo csrf_field(); ?><input type="hidden" name="action" value="delete_transaction"><input type="hidden" name="id" value="<?php echo e($tr['id']); ?>"><input type="hidden" name="cancel_reason" value=""><button>İptal</button></form><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>
<?php page_footer(); ?>
