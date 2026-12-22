<?php
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/magaza-kullanici.php';
require_once __DIR__.'/barkod-satis-lib.php';
require_once __DIR__.'/barkod-satis-urun-kaynagi.php';
require_once __DIR__.'/magaza-veresiye-auto-only.php';
require_login();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function offline_json(array $data, int $code=200): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    exit;
}

function offline_secret(): string
{
    static $cached=null;
    if ($cached!==null) return $cached;
    $secret=setting_get('pos_offline_catalog_secret');
    if ($secret && preg_match('/^[a-f0-9]{64}$/D',$secret)) return $cached=$secret;
    $secret=bin2hex(random_bytes(32));
    setting_set('pos_offline_catalog_secret',$secret);
    if(setting_get('pos_offline_catalog_secret')!==$secret) throw new RuntimeException('Çevrimdışı ürün doğrulaması kurulamadı.');
    return $cached=$secret;
}

function offline_signature(int $id, int $priceCents, string $vatRate, string $catalogId, string $name, string $barcode): string
{
    return hash_hmac('sha256',json_encode([$catalogId,$id,$priceCents,$vatRate,$name,$barcode],JSON_UNESCAPED_UNICODE),offline_secret());
}

function offline_product_name(array $product): string
{
    $name=trim((string)$product['name']);
    $variant=trim((string)($product['variant_name']??''));
    return $variant===''?$name:$name.' - '.$variant;
}

function offline_snapshot(): void
{
    $pdo=db();
    $products=$pdo->query("SELECT id,barcode,scan_barcode,name,variant_name,sale_price,vat_rate,stock_quantity,track_stock
        FROM pos_products WHERE is_active=1 AND COALESCE(product_source,'pos')='pos' ORDER BY id")->fetchAll();
    $aliases=[];
    foreach($pdo->query('SELECT product_id,barcode FROM pos_product_barcodes ORDER BY id') as $row){
        $aliases[(int)$row['product_id']][]=(string)$row['barcode'];
    }
    // Refreshing the catalog must not invalidate products already in a cart.
    $catalogId=substr(hash('sha256',offline_secret().'catalog-v1'),0,32);
    $result=[];
    foreach($products as $p){
        $id=(int)$p['id'];
        $priceCents=(int)round((float)$p['sale_price']*100);
        $vatRate=number_format((float)$p['vat_rate'],4,'.','');
        $barcode=trim((string)$p['scan_barcode'])?:trim((string)$p['barcode']);
        $name=offline_product_name($p);
        $result[]=[
            'id'=>$id,'name'=>$name,'barcode'=>$barcode,
            'barcodes'=>array_values(array_unique(array_filter(array_merge([$barcode],$aliases[$id]??[])))),
            'price_cents'=>$priceCents,'vat_rate'=>$vatRate,
            'stock_quantity'=>(float)$p['stock_quantity'],'track_stock'=>(int)$p['track_stock'],
            'signature'=>offline_signature($id,$priceCents,$vatRate,$catalogId,$name,$barcode),
        ];
    }
    $people=[];
    foreach(pos_credit_people() as $person){
        $people[]=['id'=>(int)$person['id'],'name'=>(string)$person['full_name']];
    }
    offline_json(['ok'=>true,'catalog_id'=>$catalogId,'downloaded_at'=>date('c'),
        'user_id'=>(int)(current_user()['id']??0),'csrf_token'=>csrf_token(),
        'products'=>$result,'people'=>$people]);
}

function offline_sync(): void
{
    if(!verify_csrf($_POST['csrf_token']??null)) throw new RuntimeException('Oturum yenilenmeli. Çevrimiçi giriş yapıp tekrar aktarın.');
    $payload=json_decode((string)($_POST['sale_json']??''),true);
    if(!is_array($payload)) throw new RuntimeException('Satış verisi okunamadı.');
    $token=(string)($payload['token']??'');
    if(!preg_match('/^[a-zA-Z0-9-]{20,100}$/D',$token)) throw new RuntimeException('Satış kimliği geçersiz.');
    $userId=(int)(current_user()['id']??0);
    if($userId<=0 || (int)($payload['user_id']??0)!==$userId) throw new RuntimeException('Bu satış farklı kullanıcıya ait. Kasadaki kullanıcıyla giriş yapın.');
    $method=(string)($payload['payment_method']??'');
    if(!in_array($method,['cash','card','mixed','credit','transfer'],true)) throw new RuntimeException('Ödeme şekli geçersiz.');
    $rawDate=(string)($payload['created_at']??'');
    if(!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D',$rawDate)) throw new RuntimeException('Çevrimdışı satış tarihi geçersiz.');
    try{$at=new DateTimeImmutable($rawDate);}catch(Throwable $e){throw new RuntimeException('Çevrimdışı satış tarihi geçersiz.');}
    $now=new DateTimeImmutable('now');
    if($at>$now->modify('+5 minutes') || $at<$now->modify('-30 days')) throw new RuntimeException('Çevrimdışı satış tarihi 30 günlük sınırın dışında. Elle inceleyin.');
    $at=$at->setTimezone(new DateTimeZone('Europe/Istanbul'));
    $saleDate=$at->format('Y-m-d');$saleTime=$at->format('H:i:s');
    $catalogId=(string)($payload['catalog_id']??'');
    if(!preg_match('/^[a-f0-9]{32}$/D',$catalogId)) throw new RuntimeException('Ürün listesi kimliği geçersiz.');
    $rawItems=$payload['items']??null;
    if(!is_array($rawItems)||!$rawItems||count($rawItems)>100) throw new RuntimeException('Sepetteki ürünleri kontrol edin.');
    $pdo=db();
    $pdo->exec('BEGIN IMMEDIATE');
    try{
        $stmt=$pdo->prepare('SELECT id,receipt_no,created_by,is_cancelled FROM pos_sales WHERE source_token=? LIMIT 1');
        $stmt->execute([$token]);
        $existing=$stmt->fetch();
        if($existing){
            if((int)$existing['created_by']!==$userId || (int)$existing['is_cancelled']===1) throw new RuntimeException('Satış kimliği daha önce kullanılmış. Elle inceleyin.');
            $pdo->commit();
            offline_json(['ok'=>true,'sale_id'=>(int)$existing['id'],'receipt_no'=>(string)$existing['receipt_no'],'duplicate_prevented'=>true]);
        }
        $items=[];$subtotal=0.0;$vatAmount=0.0;
        $productStmt=$pdo->prepare("SELECT * FROM pos_products WHERE id=? AND COALESCE(product_source,'pos')='pos' LIMIT 1");
        foreach($rawItems as $raw){
            if(!is_array($raw)) throw new RuntimeException('Ürün satırı geçersiz.');
            $id=(int)($raw['id']??0);$quantity=(float)($raw['quantity']??0);
            $priceCents=$raw['price_cents']??null;$vatRate=(string)($raw['vat_rate']??'');
            $name=(string)($raw['name']??'');$barcode=(string)($raw['barcode']??'');
            if($id<=0||!is_finite($quantity)||$quantity<=0||$quantity>100000||!is_int($priceCents)||$priceCents<0||$priceCents>100000000
                ||!preg_match('/^\d{1,3}\.\d{4}$/D',$vatRate)||(float)$vatRate>100||$name===''||strlen($name)>500||strlen($barcode)>100) throw new RuntimeException('Ürün miktarı, fiyatı veya vergisi geçersiz.');
            $signature=(string)($raw['signature']??'');
            if(!hash_equals(offline_signature($id,$priceCents,$vatRate,$catalogId,$name,$barcode),$signature)) throw new RuntimeException('Çevrimdışı ürün bilgisi doğrulanamadı.');
            $productStmt->execute([$id]);$p=$productStmt->fetch();
            if(!$p) throw new RuntimeException('Ürün artık bulunamadı. Satışı elle inceleyin.');
            $lineTotal=round($quantity*$priceCents/100,2);
            $rate=(float)$vatRate;
            $subtotal+=$lineTotal;
            $vatAmount+=round($lineTotal-($lineTotal/(1+$rate/100)),2);
            $items[]=['product'=>$p,'quantity'=>$quantity,'unit_price'=>$priceCents/100,'vat_rate'=>$rate,'line_total'=>$lineTotal,'name'=>$name,'barcode'=>$barcode];
        }
        $discountCents=$payload['discount_cents']??null;
        if(!is_int($discountCents)||$discountCents<0||$discountCents>(int)round($subtotal*100)) throw new RuntimeException('İskonto tutarı geçersiz.');
        $discount=$discountCents/100;$grandTotal=round($subtotal-$discount,2);
        if($grandTotal<=0) throw new RuntimeException('Satış toplamı sıfır olamaz.');
        if($discount>0)$vatAmount=round($vatAmount*$grandTotal/$subtotal,2);
        $cash=0.0;$card=0.0;$credit=0.0;$personId=0;$person=null;
        if($method==='cash'||$method==='transfer')$cash=$grandTotal;
        elseif($method==='card')$card=$grandTotal;
        elseif($method==='credit'){
            $personId=(int)($payload['person_id']??0);
            $person=pos_credit_person($personId);
            if(!$person) throw new RuntimeException('Veresiye kişisi artık aktif değil. Satışı elle inceleyin.');
            $credit=$grandTotal;
        }elseif($method==='mixed'){
            $cashCents=$payload['cash_cents']??null;
            if(!is_int($cashCents)||$cashCents<=0||$cashCents>=(int)round($grandTotal*100)) throw new RuntimeException('Nakit ve kart tutarlarını kontrol edin.');
            $cash=$cashCents/100;$card=round($grandTotal-$cash,2);
        }
        $stamp=now();$customer=$person?(string)$person['full_name']:'Perakende Müşteri';
        $note=mb_substr(trim((string)($payload['note']??'')),0,160,'UTF-8');
        $pdo->prepare("INSERT INTO pos_sales(sale_date,sale_time,customer_name,cari_id,credit_person_id,payment_method,cash_amount,card_amount,credit_amount,subtotal,discount_amount,vat_amount,grand_total,note,source_token,created_by,created_at)
            VALUES(?,?,?,NULL,?,?,?,?,?,?,?,?,?,?,?,?,?)")
            ->execute([$saleDate,$saleTime,$customer,$personId?:null,$method,$cash,$card,$credit,round($subtotal,2),$discount,round($vatAmount,2),$grandTotal,$note,$token,$userId,$stamp]);
        $saleId=(int)$pdo->lastInsertId();
        $receiptNo=pos_receipt_no($saleId,$saleDate);
        $pdo->prepare('UPDATE pos_sales SET receipt_no=? WHERE id=?')->execute([$receiptNo,$saleId]);
        $lineStmt=$pdo->prepare('INSERT INTO pos_sale_items(sale_id,product_id,barcode,product_name,quantity,unit_price,vat_rate,line_total) VALUES(?,?,?,?,?,?,?,?)');
        $stockStmt=$pdo->prepare('UPDATE pos_products SET stock_quantity=stock_quantity-?,updated_at=? WHERE id=?');
        foreach($items as $item){
            $p=$item['product'];
            $lineStmt->execute([$saleId,(int)$p['id'],$item['barcode'],$item['name'],$item['quantity'],$item['unit_price'],$item['vat_rate'],$item['line_total']]);
            if((int)$p['track_stock']===1)$stockStmt->execute([$item['quantity'],$stamp,(int)$p['id']]);
        }
        $creditEntryId=0;
        if($method==='credit'){
            $pdo->prepare("INSERT INTO store_credit_entries(person_id,entry_type,amount,entry_date,payment_method,daily_breakdown_id,description,is_cancelled,created_by,created_at,updated_at)
                VALUES(?,'debt',?,?,NULL,NULL,?,0,?,?,?)")
                ->execute([$personId,$grandTotal,$saleDate,'Çevrimdışı barkodlu satış / '.$receiptNo,$userId,$stamp,$stamp]);
            $creditEntryId=(int)$pdo->lastInsertId();
            $pdo->prepare('UPDATE pos_sales SET credit_entry_id=? WHERE id=?')->execute([$creditEntryId,$saleId]);
        }
        pos_daily_totals_delta($saleDate,$grandTotal,$cash,$card,0,$userId);
        magaza_veresiye_auto_only_sync_date($saleDate,$userId);
        if($creditEntryId){
            $q=$pdo->prepare('SELECT id FROM store_daily_payment_breakdown WHERE sale_date=? LIMIT 1');$q->execute([$saleDate]);
            $breakdownId=(int)($q->fetchColumn()?:0);
            if($breakdownId)$pdo->prepare('UPDATE store_credit_entries SET daily_breakdown_id=?,updated_at=? WHERE id=?')->execute([$breakdownId,$stamp,$creditEntryId]);
        }
        audit_action('pos_sale',$saleId,'cevrimdisi_satis_aktarildi',null,['receipt_no'=>$receiptNo,'offline_at'=>$rawDate,'source_token'=>$token,'grand_total'=>$grandTotal,'payment_method'=>$method],$receiptNo);
        $pdo->commit();
        offline_json(['ok'=>true,'sale_id'=>$saleId,'receipt_no'=>$receiptNo,'receipt_url'=>'barkod-fis.php?id='.$saleId]);
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

try{
    if(!can_manage_store_sales()) throw new RuntimeException('Barkodlu satış yetkisi gerekiyor.');
    pos_db_ensure();
    pos_product_source_harden();
    if($_SERVER['REQUEST_METHOD']==='GET'&&($_GET['action']??'')==='snapshot') offline_snapshot();
    if($_SERVER['REQUEST_METHOD']==='POST'&&($_POST['action']??'')==='sync') offline_sync();
    throw new RuntimeException('Geçersiz işlem.');
}catch(Throwable $e){offline_json(['ok'=>false,'error'=>$e->getMessage()],422);}
