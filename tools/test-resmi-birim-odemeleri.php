<?php
// Uses an in-memory database; live accounting records are never opened.
require __DIR__.'/../muhasebe/resmi-birim-odemeleri-lib.php';
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdo->exec('CREATE TABLE cariler(id INTEGER PRIMARY KEY,name TEXT)');
$pdo->exec('CREATE TABLE accounts(id INTEGER PRIMARY KEY,account_type TEXT,is_active INTEGER)');
$pdo->exec("INSERT INTO cariler VALUES(1,'RESMİ BİRİM ÖDEMELERİ'),(2,'Tedarikçi A.Ş.')");
$pdo->exec("INSERT INTO accounts VALUES(1,'banka',1),(2,'kasa',1),(3,'banka',0)");

function assert_true(bool $actual, string $label): void { if (!$actual) throw new RuntimeException($label); }
function expect_failure(callable $action, string $label): void {
    try { $action(); } catch (RuntimeException $e) { return; }
    throw new RuntimeException('Expected rejection: '.$label);
}

assert_true(resmi_birim_odemeleri_cari_mi($pdo,1),'official payment cari recognized');
assert_true(!resmi_birim_odemeleri_cari_mi($pdo,2),'ordinary cari unaffected');
resmi_birim_odemeleri_banka_dogrula($pdo,1);
expect_failure(fn()=>resmi_birim_odemeleri_banka_dogrula($pdo,null),'bank required');
expect_failure(fn()=>resmi_birim_odemeleri_banka_dogrula($pdo,2),'cash rejected');
expect_failure(fn()=>resmi_birim_odemeleri_banka_dogrula($pdo,3),'inactive bank rejected');
echo "PASS: official payments require an active bank account.\n";
