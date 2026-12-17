<?php
// Isolated report test; it never opens the live accounting database.
require __DIR__.'/../muhasebe/depo-cikis-report-lib.php';

$pdo=new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
$pdo->exec('CREATE TABLE warehouse_dispatches(id INTEGER PRIMARY KEY,dispatch_date TEXT,total REAL,processed INTEGER,is_cancelled INTEGER)');
$pdo->exec('CREATE TABLE invoices(id INTEGER PRIMARY KEY,direction TEXT,is_cancelled INTEGER)');
$pdo->exec('CREATE TABLE sale_document_links(invoice_id INTEGER,dispatch_id INTEGER)');
$pdo->exec('CREATE TABLE dispatch_invoice_references(invoice_id INTEGER,dispatch_id INTEGER)');
$pdo->exec("INSERT INTO warehouse_dispatches VALUES
    (1,'2026-12-01',100,1,0),
    (2,'2026-12-17',200,0,0),
    (3,'2026-12-17',300,1,0),
    (4,'2026-12-17',400,0,0),
    (5,'2026-12-17',500,0,1),
    (6,'2026-12-17',600,0,0),
    (7,'2026-12-17',700,0,0),
    (8,'2026-12-17',800,0,0)");
$pdo->exec("INSERT INTO invoices VALUES
    (1,'giden',0),(2,'giden',0),(3,'giden',0),(4,'giden',1),
    (5,'giden',0),(6,'giden',0),(7,'gelen',0)");
$pdo->exec('INSERT INTO sale_document_links VALUES(1,2),(2,3),(3,5),(4,6),(7,8)');
$pdo->exec('INSERT INTO dispatch_invoice_references VALUES(5,7),(6,7)');

$filter=depo_cikis_report_filter_sql();
$ids=array_map('intval',$pdo->query("SELECT w.id FROM warehouse_dispatches w WHERE $filter ORDER BY w.id")->fetchAll(PDO::FETCH_COLUMN));
if($ids!==[1,2,3,7]) throw new RuntimeException('Wrong report dispatch IDs: '.json_encode($ids));
$monthly=$pdo->query("SELECT substr(w.dispatch_date,1,7) AS month,COUNT(*) AS count,SUM(w.total) AS total
    FROM warehouse_dispatches w WHERE $filter GROUP BY substr(w.dispatch_date,1,7)")->fetchAll();
if(count($monthly)!==1 || (int)$monthly[0]['count']!==4 || (float)$monthly[0]['total']!==1300.0){
    throw new RuntimeException('Monthly report double counted or omitted a dispatch: '.json_encode($monthly));
}
echo "PASS: linked invoices enter the report once; pending, cancelled and incoming invoices do not.\n";
