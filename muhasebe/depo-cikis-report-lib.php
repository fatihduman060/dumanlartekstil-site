<?php
// Active outgoing invoice links count in dispatch amount reports even when the
// separate physical "Çıkış Yapıldı" confirmation has not yet been recorded.
// EXISTS keeps one dispatch with several invoice references from counting twice.
function depo_cikis_report_filter_sql(): string
{
    return "COALESCE(w.is_cancelled,0)=0 AND (
        COALESCE(w.processed,0)=1 OR EXISTS (
            SELECT 1 FROM sale_document_links l
            JOIN invoices i ON i.id=l.invoice_id
            WHERE l.dispatch_id=w.id AND i.direction='giden' AND COALESCE(i.is_cancelled,0)=0
        ) OR EXISTS (
            SELECT 1 FROM dispatch_invoice_references r
            JOIN invoices i ON i.id=r.invoice_id
            WHERE r.dispatch_id=w.id AND i.direction='giden' AND COALESCE(i.is_cancelled,0)=0
        )
    )";
}
