<?php

function resmi_birim_odemeleri_cari_adi_mi(string $name): bool
{
    $name = strtoupper(strtr(trim($name), [
        'Ç'=>'C','Ğ'=>'G','İ'=>'I','Ö'=>'O','Ş'=>'S','Ü'=>'U',
        'ç'=>'C','ğ'=>'G','ı'=>'I','i'=>'I','ö'=>'O','ş'=>'S','ü'=>'U',
    ]));
    $name = trim((string)(preg_replace('/[^A-Z0-9]+/', ' ', $name) ?: $name));
    return strpos($name, 'RESMI BIRIM ODEMELERI') !== false;
}

function resmi_birim_odemeleri_cari_mi(PDO $pdo, ?int $cariId): bool
{
    if (!$cariId) return false;
    $stmt = $pdo->prepare('SELECT name FROM cariler WHERE id=? LIMIT 1');
    $stmt->execute([$cariId]);
    return resmi_birim_odemeleri_cari_adi_mi((string)($stmt->fetchColumn() ?: ''));
}

function resmi_birim_odemeleri_banka_dogrula(PDO $pdo, ?int $accountId): void
{
    if (!$accountId) throw new RuntimeException('Resmî birim ödemesi için banka hesabı seçin.');
    $stmt = $pdo->prepare('SELECT account_type,is_active FROM accounts WHERE id=? LIMIT 1');
    $stmt->execute([$accountId]);
    $account = $stmt->fetch();
    if (!$account || (string)$account['account_type'] !== 'banka' || (int)$account['is_active'] !== 1) {
        throw new RuntimeException('Resmî birim ödemesi yalnız aktif bir banka hesabından yapılabilir.');
    }
}
