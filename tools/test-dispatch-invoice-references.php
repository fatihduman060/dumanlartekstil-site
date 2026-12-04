<?php
// Uses an in-memory database; it never opens or modifies live accounting data.
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdo->exec('PRAGMA foreign_keys=ON');
function db(): PDO { global $pdo; return $pdo; }
function ensure_column(PDO $pdo, string $table, string $column, string $definition): void {}
function can_write(): bool { return true; }
function can_process_warehouse_dispatch(): bool { return true; }
function current_user(): array { return ['id'=>1,'username'=>'TEST']; }
function now(): string { return '2026-12-04 12:00:00'; }
function client_ip(): string { return '127.0.0.1'; }
require __DIR__.'/../muhasebe/satis-belge-bag-lib.php';

$pdo->exec("CREATE TABLE invoices(id INTEGER PRIMARY KEY,cari_id INTEGER,direction TEXT,invoice_no TEXT,invoice_date TEXT,due_date TEXT,subtotal REAL,vat_amount REAL,total_amount REAL,currency TEXT,cari_movement_id INTEGER,posted_to_cari INTEGER DEFAULT 0,posted_at TEXT,posted_by INTEGER,updated_at TEXT,is_cancelled INTEGER DEFAULT 0)");
$pdo->exec("CREATE TABLE warehouse_dispatches(id INTEGER PRIMARY KEY,dispatch_no TEXT,cari_id INTEGER,dispatch_date TEXT,total REAL,currency TEXT,is_cancelled INTEGER DEFAULT 0,processed INTEGER DEFAULT 1,posted_to_cari INTEGER DEFAULT 0,cari_movement_id INTEGER)");
$pdo->exec("CREATE TABLE movements(id INTEGER PRIMARY KEY,cari_id INTEGER,amount REAL,currency TEXT,movement_type TEXT,movement_date TEXT,due_date TEXT,account_id INTEGER,description TEXT,is_cancelled INTEGER DEFAULT 0)");
$pdo->exec("CREATE TABLE audit_logs(user_id INTEGER,username TEXT,entity_type TEXT,entity_id INTEGER,action TEXT,old_value TEXT,new_value TEXT,detail TEXT,ip TEXT,created_at TEXT)");
satis_bag_ensure();
$pdo->exec("INSERT INTO warehouse_dispatches(id,dispatch_no,cari_id,dispatch_date,total,currency) VALUES(1,'00128',45,'2026-11-29',300,'TL'),(2,'00129',45,'2026-11-29',50,'TL')");
$pdo->exec("INSERT INTO movements(id,cari_id,amount,currency,movement_type,movement_date,description) VALUES(1,45,100,'TL','alacak','2026-12-03','A1'),(2,45,200,'TL','alacak','2026-12-03','A2'),(3,45,201,'TL','alacak','2026-12-03','A3'),(4,46,50,'TL','alacak','2026-12-03','B1'),(5,45,50,'TL','alacak','2026-12-03','A5'),(6,45,50,'TL','alacak','2026-12-03','Giden fatura no: A6 / Ürün satışı')");
$pdo->exec("INSERT INTO invoices(id,cari_id,direction,invoice_no,invoice_date,total_amount,currency,cari_movement_id) VALUES(1,45,'giden','A1','2026-12-03',100,'TL',1),(2,45,'giden','A2','2026-12-03',200,'TL',2),(3,45,'giden','A3','2026-12-03',201,'TL',3),(4,46,'giden','B1','2026-12-03',50,'TL',4),(5,45,'giden','A5','2026-12-03',60,'TL',5),(6,45,'giden','A6','2026-12-03',50,'TL',NULL)");

function expect_failure(callable $action, string $label): void {
    try { $action(); } catch (Throwable $e) { return; }
    throw new RuntimeException('Expected rejection: '.$label);
}
function assert_equals($expected, $actual, string $label): void {
    if ($expected !== $actual) throw new RuntimeException($label.': expected '.var_export($expected,true).' got '.var_export($actual,true));
}

$before = (float)$pdo->query('SELECT SUM(amount) FROM movements')->fetchColumn();
satis_toplu_bag_set(1,[1,2]);
assert_equals(2,count(satis_toplu_bag_rows(1)),'two linked invoices');
assert_equals(30000,satis_toplu_bag_total_cents(satis_toplu_bag_rows(1)),'exact total');
assert_equals($before,(float)$pdo->query('SELECT SUM(amount) FROM movements')->fetchColumn(),'movements unchanged');
expect_failure(fn() => satis_toplu_bag_set(1,[1,3]),'over dispatch total');
expect_failure(fn() => satis_toplu_bag_set(1,[4]),'different customer');
expect_failure(fn() => satis_toplu_bag_set(1,[5]),'movement amount differs');
expect_failure(fn() => satis_toplu_bag_set(2,[1]),'invoice already linked to another dispatch');
assert_equals(2,count(satis_toplu_bag_rows(1)),'rejected change rolls back');
expect_failure(fn() => $pdo->exec('UPDATE invoices SET total_amount=101 WHERE id=1'),'linked invoice edit');
expect_failure(fn() => $pdo->exec('UPDATE warehouse_dispatches SET total=301 WHERE id=1'),'linked dispatch edit');
expect_failure(fn() => $pdo->exec('UPDATE warehouse_dispatches SET posted_to_cari=1 WHERE id=1'),'linked dispatch posting');
expect_failure(fn() => $pdo->exec('UPDATE movements SET amount=101 WHERE id=1'),'linked movement edit');
$pdo->beginTransaction();
expect_failure(fn() => satis_bag_set(1,1,true,'test'), 'one-to-one link cannot overlap');
$pdo->rollBack();
satis_toplu_bag_adopt_manual_movement(2,6,6);
assert_equals(6,(int)$pdo->query('SELECT cari_movement_id FROM invoices WHERE id=6')->fetchColumn(),'existing manual movement adopted');
satis_toplu_bag_set(2,[6]);
assert_equals(5000,satis_toplu_bag_total_cents(satis_toplu_bag_rows(2)),'adopted invoice linked');
satis_toplu_bag_set(1,[]);
assert_equals(0,count(satis_toplu_bag_rows(1)),'links can be cleared');
assert_equals($before,(float)$pdo->query('SELECT SUM(amount) FROM movements')->fetchColumn(),'clearing does not change movements');
echo "PASS: multi-invoice references guard totals, ownership and financial movements.\n";
