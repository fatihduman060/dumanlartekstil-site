<?php
// Isolated SQLite fixture. Production accounting data is never opened.
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
function db(): PDO { global $pdo; return $pdo; }
function ensure_column(PDO $pdo, string $table, string $column, string $definition): void {}
function current_user(): array { return ['id'=>1, 'username'=>'TEST']; }
function now(): string { return '2026-12-17 12:00:00'; }
function client_ip(): string { return '127.0.0.1'; }
require __DIR__.'/../muhasebe/satis-belge-bag-lib.php';

$pdo->exec('CREATE TABLE invoices (id INTEGER PRIMARY KEY, cari_id INTEGER, direction TEXT, invoice_no TEXT, invoice_date TEXT, due_date TEXT, subtotal REAL, vat_amount REAL, total_amount REAL, currency TEXT, is_cancelled INTEGER DEFAULT 0, cari_movement_id INTEGER, updated_at TEXT)');
$pdo->exec('CREATE TABLE warehouse_dispatches (id INTEGER PRIMARY KEY, cari_id INTEGER, dispatch_date TEXT, total REAL, currency TEXT, is_cancelled INTEGER DEFAULT 0, cari_movement_id INTEGER)');
$pdo->exec('CREATE TABLE movements (id INTEGER PRIMARY KEY, cari_id INTEGER, movement_type TEXT, amount REAL, currency TEXT, movement_date TEXT, due_date TEXT, account_id INTEGER, is_cancelled INTEGER DEFAULT 0, updated_at TEXT)');
$pdo->exec('CREATE TABLE audit_logs (user_id INTEGER, username TEXT, entity_type TEXT, entity_id INTEGER, action TEXT, old_value TEXT, new_value TEXT, detail TEXT, ip TEXT, created_at TEXT)');

// A live database has these original guards; the upgrade must replace them.
$pdo->exec("CREATE TRIGGER sale_link_guard_invoices BEFORE UPDATE ON invoices WHEN NEW.due_date IS NOT OLD.due_date BEGIN SELECT RAISE(ABORT,'old invoice guard'); END");
$pdo->exec("CREATE TRIGGER sale_link_guard_movement BEFORE UPDATE ON movements WHEN NEW.due_date IS NOT OLD.due_date BEGIN SELECT RAISE(ABORT,'old movement guard'); END");
satis_bag_ensure();
$oldGuardCount = (int)$pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='trigger' AND name IN ('sale_link_guard_invoices','sale_link_guard_movement')")->fetchColumn();
if ($oldGuardCount !== 0) throw new RuntimeException('Legacy due-date guards were not replaced.');

$pdo->exec("INSERT INTO invoices (id,cari_id,direction,invoice_no,invoice_date,subtotal,vat_amount,total_amount,currency,cari_movement_id) VALUES (1,39,'giden','DMN2026000000342','2026-12-09',86525,8652.5,95177.5,'TL',7)");
$pdo->exec("INSERT INTO warehouse_dispatches (id,cari_id,dispatch_date,total,currency,cari_movement_id) VALUES (2,39,'2026-12-04',95177.5,'TL',7)");
$pdo->exec("INSERT INTO movements (id,cari_id,movement_type,amount,currency,movement_date) VALUES (7,39,'alacak',95177.5,'TL','2026-12-09')");
$pdo->exec("INSERT INTO sale_document_links (invoice_id,dispatch_id,movement_source,created_at) VALUES (1,2,'invoice','2026-12-09 12:00:00')");

function expect_blocked(callable $change, string $label): void {
    try { $change(); } catch (PDOException $e) { return; }
    throw new RuntimeException($label.' was allowed.');
}

$pdo->beginTransaction();
$pdo->exec("UPDATE invoices SET due_date='2027-01-15' WHERE id=1");
satis_bag_sync_invoice_due_date(1);
$pdo->commit();
if ($pdo->query('SELECT due_date FROM movements WHERE id=7')->fetchColumn() !== '2027-01-15') {
    throw new RuntimeException('Invoice due date did not reach the shared movement.');
}
expect_blocked(fn() => $pdo->exec("UPDATE movements SET due_date='2027-02-01' WHERE id=7"), 'Unmatched movement due date');
expect_blocked(fn() => $pdo->exec('UPDATE invoices SET total_amount=1 WHERE id=1'), 'Linked invoice total change');
expect_blocked(fn() => $pdo->exec("UPDATE invoices SET invoice_date='2027-01-01' WHERE id=1"), 'Linked invoice date change');
$pdo->beginTransaction();
$pdo->exec('UPDATE invoices SET due_date=NULL WHERE id=1');
satis_bag_sync_invoice_due_date(1);
$pdo->commit();
if ($pdo->query('SELECT due_date FROM movements WHERE id=7')->fetchColumn() !== null) {
    throw new RuntimeException('Cleared invoice due date did not clear the shared movement.');
}
if ((int)$pdo->query('SELECT COUNT(*) FROM audit_logs WHERE action=\'vade_tarihi_guncellendi\'')->fetchColumn() !== 2) {
    throw new RuntimeException('Due date changes were not audited.');
}
echo "PASS: linked invoice due dates synchronize while financial guards remain active.\n";
