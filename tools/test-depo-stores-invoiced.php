<?php
// In-memory test: no live accounting data is opened.
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
function db(): PDO { global $pdo; return $pdo; }
function can_process_warehouse_dispatch(): bool { return true; }
function current_user(): array { return ['id'=>7]; }
function now(): string { return '2026-12-04 12:00:00'; }
function audit_action(...$args): void { global $audits, $failAudit; if ($failAudit) throw new RuntimeException('audit failed'); $audits[] = $args; }
function log_action(...$args): void { global $logs; $logs[] = $args; }
require __DIR__.'/../muhasebe/satis-belge-bag-lib.php';
require __DIR__.'/../muhasebe/depo-cikis-magaza-fatura-lib.php';

$audits = $logs = [];
$failAudit = false;
$pdo->exec('CREATE TABLE warehouse_dispatches(id INTEGER PRIMARY KEY,dispatch_no TEXT,processed INTEGER,posted_to_cari INTEGER,cari_movement_id INTEGER,is_cancelled INTEGER,stores_invoiced INTEGER DEFAULT 0,stores_invoiced_at TEXT,stores_invoiced_by INTEGER,updated_at TEXT)');
$pdo->exec('CREATE TABLE movements(id INTEGER PRIMARY KEY,is_cancelled INTEGER DEFAULT 0,amount REAL)');
$pdo->exec("INSERT INTO warehouse_dispatches(id,dispatch_no,processed,posted_to_cari,cari_movement_id,is_cancelled) VALUES
    (1,'00128',1,0,NULL,0),(2,'00129',0,0,NULL,0),(3,'00130',1,1,NULL,0),
    (4,'00131',1,0,NULL,1),(5,'00132',1,0,10,0),(6,'00133',1,0,NULL,0)");
$pdo->exec('INSERT INTO movements(id,amount) VALUES(10,100)');

function expect_failure(callable $action, string $label): void {
    try { $action(); } catch (Throwable $e) { return; }
    throw new RuntimeException('Expected rejection: '.$label);
}
function assert_same($expected, $actual, string $label): void {
    if ($expected !== $actual) throw new RuntimeException($label.': expected '.var_export($expected,true).' got '.var_export($actual,true));
}

expect_failure(fn() => depo_cikis_mark_stores_invoiced(2), 'dispatch not processed');
expect_failure(fn() => depo_cikis_mark_stores_invoiced(3), 'already posted');
expect_failure(fn() => depo_cikis_mark_stores_invoiced(4), 'cancelled');
expect_failure(fn() => depo_cikis_mark_stores_invoiced(5), 'active movement');
$failAudit = true;
expect_failure(fn() => depo_cikis_mark_stores_invoiced(6), 'audit failure');
assert_same(0,(int)$pdo->query('SELECT stores_invoiced FROM warehouse_dispatches WHERE id=6')->fetchColumn(),'audit rollback');
$failAudit = false;
depo_cikis_mark_stores_invoiced(1);
depo_cikis_mark_stores_invoiced(1);
assert_same(1,(int)$pdo->query('SELECT stores_invoiced FROM warehouse_dispatches WHERE id=1')->fetchColumn(),'stores invoiced');
assert_same('2026-12-04 12:00:00',(string)$pdo->query('SELECT stores_invoiced_at FROM warehouse_dispatches WHERE id=1')->fetchColumn(),'timestamp');
assert_same(7,(int)$pdo->query('SELECT stores_invoiced_by FROM warehouse_dispatches WHERE id=1')->fetchColumn(),'user');
assert_same(1,count($audits),'single audit');
assert_same(1,count($logs),'single log');
assert_same(1,(int)$pdo->query('SELECT COUNT(*) FROM movements')->fetchColumn(),'no new cari movement');
echo "PASS: store-invoiced transition is guarded, idempotent and financially inert.\n";
