(function(){
  var root=document.querySelector('[data-pos-root]');
  if(!root) return;
  var section=root.querySelector('.pos-history');
  if(!section) return;

  var api=root.dataset.api||'barkod-satis-api.php';
  var csrf=root.dataset.csrf||'';
  var status=root.querySelector('[data-pos-status]');
  var canManage=!!section.querySelector('[data-sale-delete]');
  var active='cash';
  var expanded=false;
  var sales=[];
  var creditCollections={cash:0,card:0,total:0,count:0,entries:[]};
  var canAudit=root.dataset.historyAudit==='1';
  var view='recent';
  var selectedDate=root.dataset.today||new Intl.DateTimeFormat('sv-SE',{timeZone:'Europe/Istanbul'}).format(new Date());
  var requestId=0;
  var loading=false;
  var loadError='';

  var style=document.createElement('style');
  style.textContent=''
    +'.pos-history-cash-grid{grid-column:1/-1;display:grid;grid-template-columns:minmax(0,1fr) 320px;gap:14px;align-items:start}.pos-history-cash-grid>.pos-history{grid-column:auto!important;margin:0}.pos-cash-left-card{display:grid;gap:12px;padding:16px 17px}.pos-cash-left-card h3{margin:0;color:#173c27}.pos-cash-left-card>small{color:#7d6f61;font-size:11px}.pos-cash-left-yesterday{display:grid;gap:3px;padding:12px 13px;border:1px solid #e3d8ca;border-radius:14px;background:#fbf7f1}.pos-cash-left-yesterday span,.pos-cash-left-today label>span{font-size:10px;font-weight:950;letter-spacing:.08em;color:#7d6f61;text-transform:uppercase}.pos-cash-left-yesterday strong{font-size:22px;color:#173c27}.pos-cash-left-yesterday small{color:#8a7b69}.pos-cash-left-today{display:grid;gap:7px}.pos-cash-left-today label{display:grid;gap:5px}.pos-cash-left-entry{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:7px}.pos-cash-left-entry input{min-height:42px;border:1px solid #d9cdbf;border-radius:11px;padding:8px 10px;font-size:16px;font-weight:850}.pos-cash-left-entry button{min-height:42px;border:0;border-radius:11px;padding:8px 13px;background:#16482e;color:#fff;font-weight:900;cursor:pointer}.pos-cash-left-entry button:disabled{opacity:.6;cursor:wait}.pos-cash-left-status{min-height:18px;margin:0;font-size:11px;font-weight:850;color:#167243}'
    +'.pos-history{overflow:hidden}.pos-history-toggle{width:100%;border:0;background:transparent;padding:0;cursor:pointer;text-align:left;color:inherit}.pos-history-toggle-inner{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:16px 18px}.pos-history-toggle-title{display:grid;gap:3px}.pos-history-toggle-title h3{margin:0}.pos-history-toggle-title span{font-size:12px;color:#7d6f61}.pos-history-chevron{font-size:20px;font-weight:950;color:#16482e;transition:transform .2s ease}.pos-history-toggle[aria-expanded="true"] .pos-history-chevron{transform:rotate(180deg)}'
    +'.pos-history-content{border-top:1px solid #eadfd2}.pos-history-content[hidden]{display:none!important}.pos-history-summary{display:flex;gap:7px;flex-wrap:wrap;align-items:center;padding:12px 14px;background:#fbf7f1}.pos-history-summary button,.pos-history-summary .pos-history-total{border:1px solid #e1d6c8;background:#fff;color:#16482e;border-radius:14px;padding:10px 12px;font-size:11px;font-weight:950;cursor:pointer;display:grid;gap:4px;min-width:190px;text-align:left}.pos-history-summary button strong,.pos-history-summary .pos-history-total strong{font-size:13px}.pos-history-summary button small,.pos-history-summary .pos-history-total small{font-size:10px;color:#7d6f61;font-weight:850}.pos-history-summary button.active{background:#16482e;color:#fff;border-color:#16482e}.pos-history-summary button.active small{color:#e8f3ed}.pos-history-collection-line{padding-top:4px;margin-top:2px;border-top:1px dashed #dfd4c7;color:#8b5c12!important}.pos-history-transfer-line{color:#37624c!important;font-weight:900}.pos-history-entry-total{font-size:11px!important;color:#16482e!important}.pos-history-summary button.active .pos-history-collection-line,.pos-history-summary button.active .pos-history-transfer-line,.pos-history-summary button.active .pos-history-entry-total{color:#fff!important;border-top-color:rgba(255,255,255,.35)}.pos-credit-collection-tile{min-width:230px!important}.pos-credit-collection-people{display:grid;gap:2px;margin-top:3px;padding-top:5px;border-top:1px dashed #dfd4c7;font-size:9px;color:#6f6255;font-weight:800}.pos-credit-collection-tile .pos-credit-collection-people{white-space:normal}.pos-credit-collection-more{color:#16482e;font-weight:950}'
    +'.pos-history-item[data-pos-history-hidden="1"]{display:none!important}.pos-history-method{display:inline-flex!important;width:max-content;margin-top:4px!important;padding:3px 7px;border-radius:999px;background:#f7f1e7;color:#725b32!important;font-size:10px!important;font-weight:900}'
    +'.pos-history-actions{display:flex;gap:6px;align-items:center;flex-wrap:wrap;padding-right:6px}.pos-history-actions button{min-height:30px;border-radius:999px;padding:5px 9px;border:1px solid #dfd4c7;background:#fff;color:#16482e;font-size:10px;font-weight:900;cursor:pointer}.pos-history-actions button.danger{color:#b64242}.pos-history-actions button:disabled{opacity:.55;cursor:wait}'
    +'.pos-history-item{display:flex;align-items:center;gap:8px}.pos-history-row{flex:1;min-width:0}'
    +'@media(max-width:980px){.pos-history-cash-grid{grid-template-columns:1fr}}@media(max-width:680px){.pos-history-toggle-inner{padding:14px}.pos-history-summary{display:grid;grid-template-columns:1fr}.pos-history-summary button{width:100%;min-width:0}.pos-history-item{align-items:stretch;flex-direction:column}.pos-history-actions{padding:0 10px 10px}.pos-history-actions button{flex:1}.pos-cash-left-entry{grid-template-columns:1fr}.pos-cash-left-entry button{width:100%}}';
  style.textContent+='.pos-history-views{display:flex;gap:8px;flex-wrap:wrap;padding:14px}.pos-history-views button{padding:10px 14px;border:1px solid #d9cdbf;border-radius:12px;background:#fff;color:#16482e;cursor:pointer;font-weight:800}.pos-history-views button[aria-pressed="true"]{background:#16482e;color:#fff}.pos-history-date{display:flex;align-items:center;gap:10px;flex-wrap:wrap;padding:0 14px 14px}.pos-history-date input{padding:8px;border:1px solid #d9cdbf;border-radius:8px}.pos-history-message{padding:14px}';
  style.textContent+='[data-cash-left-date-wrap][hidden]{display:none!important}';
  style.textContent+='.pos-history-total{display:grid;gap:4px;padding:9px 11px;border:1px solid #e1d6c8;border-radius:14px;background:#fff;color:#16482e;font-size:13px}.pos-history-total small{font-size:10px;color:#7d6f61}';
  style.textContent+='.pos-audit-record{margin:10px 14px;padding:12px;border:1px solid #e1d6c8;border-radius:12px;overflow-wrap:anywhere}.pos-audit-record summary{cursor:pointer}.pos-audit-record small{display:block;margin-top:6px;color:#7d6f61}.pos-audit-record li{margin:8px 0}.pos-audit-record p{line-height:1.6}';
  style.textContent+='.pos-history-list.pos-credit-list{grid-template-columns:1fr}.pos-history-item.pos-credit-sale{display:block}.pos-credit-sale .pos-history-row{display:flex}.pos-credit-sale .pos-history-actions{padding:0 12px 10px}.pos-credit-sale-items{margin:0 12px 12px;padding:10px 12px;border:1px solid #e8ddcf;border-radius:12px;background:#fffaf1}.pos-credit-sale-items>strong{display:block;margin-bottom:7px;color:#16482e;font-size:12px}.pos-credit-sale-items ul{list-style:none;margin:0;padding:0}.pos-credit-sale-items li{display:flex;justify-content:space-between;gap:12px;padding:7px 0;border-top:1px solid #eee4d6;font-size:12px}.pos-credit-sale-items li:first-child{border-top:0}.pos-credit-sale-items li span{min-width:0;overflow-wrap:anywhere}.pos-credit-sale-items li small{display:block;color:#7d6f61}.pos-credit-sale-items li b{text-align:right;white-space:nowrap}.pos-credit-sale-items p{margin:8px 0 0;padding-top:8px;border-top:1px solid #e8ddcf;font-size:11px;font-weight:850}@media(max-width:680px){.pos-credit-sale-items li{display:grid;gap:3px}.pos-credit-sale-items li b{text-align:left;white-space:normal}}';
  style.textContent+='.pos-credit-collection-entry .pos-history-row{padding-right:12px;border-color:#e4d2a7;background:#fffaf0}.pos-credit-collection-entry .pos-history-row>strong{color:#8b5c12;white-space:nowrap}@media(max-width:680px){.pos-credit-collection-entry .pos-history-row>strong{white-space:normal}}';
  document.head.appendChild(style);

  var cashGrid=document.createElement('div');
  cashGrid.className='pos-history-cash-grid';
  section.parentNode.insertBefore(cashGrid,section);
  cashGrid.appendChild(section);

  var cashCard=document.createElement('aside');
  cashCard.className='panel-card pos-cash-left-card';
  cashCard.innerHTML=''
    +'<div><h3>Kasada Bırakılan Para</h3><small data-cash-left-hint>Dünkü tutarı gör, bugün kasada bırakacağın tutarı yaz.</small></div>'
    +'<div class="pos-cash-left-yesterday"><span data-cash-left-previous-label>Dün</span><strong data-cash-left-yesterday>0,00 TL</strong><small data-cash-left-yesterday-date>—</small></div>'
    +'<div class="pos-cash-left-today"><label data-cash-left-date-wrap hidden>Tarih <input type="date" data-cash-left-date></label><label><span data-cash-left-label>Bugün</span><div class="pos-cash-left-entry"><input type="text" inputmode="decimal" autocomplete="off" placeholder="Örn. 2.500" data-cash-left-today><button type="button" data-cash-left-save>Kaydet</button></div></label><p class="pos-cash-left-status" data-cash-left-status></p></div>';
  cashGrid.appendChild(cashCard);

  var cashYesterday=cashCard.querySelector('[data-cash-left-yesterday]');
  var cashYesterdayDate=cashCard.querySelector('[data-cash-left-yesterday-date]');
  var cashToday=cashCard.querySelector('[data-cash-left-today]');
  var cashSave=cashCard.querySelector('[data-cash-left-save]');
  var cashStatus=cashCard.querySelector('[data-cash-left-status]');

  var cashDate=cashCard.querySelector('[data-cash-left-date]');
  var cashDateWrap=cashCard.querySelector('[data-cash-left-date-wrap]');
  var cashLoadedDate='';
  var cashRequestId=0;
  var cashBusy=false;
  cashSave.disabled=true;
  cashDate.addEventListener('change',function(){loadCashLeft();});

  function esc(value){
    return String(value==null?'':value).replace(/[&<>"']/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[c];});
  }
  function money(value){
    return new Intl.NumberFormat('tr-TR',{minimumFractionDigits:2,maximumFractionDigits:2}).format(Number(value||0))+' TL';
  }
  function dateTr(value){
    var p=String(value||'').split('-');
    return p.length===3?p[2]+'.'+p[1]+'.'+p[0]:String(value||'');
  }
  function parseAmount(value){
    var text=String(value||'').trim().replace(/\s+/g,'');
    if(!text) return 0;
    if(text.indexOf(',')!==-1&&text.indexOf('.')!==-1) text=text.replace(/\./g,'').replace(',','.');
    else if(text.indexOf(',')!==-1) text=text.replace(',','.');
    var number=Number(text);
    return Number.isFinite(number)?Math.round(number*100)/100:-1;
  }
  function methodLabel(method){
    if(method==='cash') return 'Nakit';
    if(method==='card') return 'Kredi Kartı';
    if(method==='mixed') return 'Nakit + Kredi Kartı';
    if(method==='credit') return 'Veresiye';
    if(method==='transfer') return 'Havale';
    return method||'-';
  }
  function paymentAmounts(sale){
    var grand=Number(sale&&sale.grand_total||0);
    var cash=Number(sale&&sale.cash_amount||0),card=Number(sale&&sale.card_amount||0),credit=Number(sale&&sale.credit_amount||0);
    if(cash+card+credit<=0.004&&grand>0){
      if(sale.payment_method==='cash'||sale.payment_method==='transfer')cash=grand;
      else if(sale.payment_method==='card')card=grand;
      else if(sale.payment_method==='credit')credit=grand;
    }
    return {cash:cash,card:card,credit:credit};
  }
  function paymentDetail(sale){
    var a=paymentAmounts(sale);
    if(sale.payment_method==='mixed'||(a.cash>0.004&&a.card>0.004)) return 'Nakit '+money(a.cash)+' · Kart '+money(a.card);
    return methodLabel(sale.payment_method);
  }
  function summary(){
    var out={cash:{count:0,total:0,transfer_count:0,transfer_total:0},card:{count:0,total:0},credit:{count:0,total:0}};
    sales.forEach(function(s){
      var a=paymentAmounts(s);
      if(a.cash>0.004){
        out.cash.count++;
        out.cash.total+=a.cash;
        if(s.payment_method==='transfer'){
          out.cash.transfer_count++;
          out.cash.transfer_total+=a.cash;
        }
      }
      if(a.card>0.004){out.card.count++;out.card.total+=a.card;}
      if(a.credit>0.004){out.credit.count++;out.credit.total+=a.credit;}
    });
    return out;
  }
  function ensureActive(){
    var s=summary();
    if((s[active]&&s[active].count)||((active==='cash'||active==='card')&&Number(creditCollections[active]||0)>0.004)) return;
    if(s.cash.count||Number(creditCollections.cash||0)>0.004) active='cash';
    else if(s.card.count||Number(creditCollections.card||0)>0.004) active='card';
    else if(s.credit.count) active='credit';
  }
  function tabHtml(method,icon,label,data){
    var tag=view==='past'?'div':'button';
    var attrs=view==='past'?' class="pos-history-total"':' type="button" data-history-tab="'+method+'" class="'+(active===method?'active':'')+'"';
    var collection=method==='cash'?Number(creditCollections.cash||0):(method==='card'?Number(creditCollections.card||0):0);
    var html='<'+tag+attrs+'>'
      +'<strong>'+icon+' '+label+' · '+money(data.total)+'</strong>'
      +'<small>'+data.count+' satış</small>';
    if(method==='cash'||method==='card'){
      html+='<small class="pos-history-collection-line">Veresiye tahsilat: +'+money(collection)+'</small>';
      if(method==='cash'){
        html+='<small class="pos-history-transfer-line">Havale: +'+money(Number(data.transfer_total||0))+(Number(data.transfer_count||0)>0?' · '+Number(data.transfer_count||0)+' satış':'')+'</small>';
      }
      html+='<small class="pos-history-entry-total">Toplam giriş: '+money(Number(data.total||0)+collection)+'</small>';
    }
    return html+'</'+tag+'>';
  }

  function creditCollectionTile(){
    var cash=Number(creditCollections.cash||0);
    var card=Number(creditCollections.card||0);
    var entries=Array.isArray(creditCollections.entries)?creditCollections.entries:[];
    var people=entries.slice(0,4).map(function(entry){
      var method=entry.payment_method==='card'?'Kart':'Nakit';
      var time=String(entry.created_at||'').slice(11,16);
      return '<span>'+esc(entry.full_name||'Kişi')+' · '+method+' '+money(entry.amount)+(time?' · '+esc(time):'')+'</span>';
    }).join('');
    if(entries.length>4) people+='<span class="pos-credit-collection-more">+'+(entries.length-4)+' tahsilat daha</span>';
    if(!people) people='<span>Bugün henüz tahsilat yok.</span>';
    var tag=view==='recent'?'button':'div';
    var attrs=view==='recent'?' type="button" data-credit-collection-open class="pos-credit-collection-tile"':' class="pos-history-total pos-credit-collection-tile"';
    return '<'+tag+attrs+'>'
      +'<strong>🤝 Veresiye Tahsilat · '+money(cash+card)+'</strong>'
      +'<small>Nakit '+money(cash)+' · Kart '+money(card)+'</small>'
      +'<span class="pos-credit-collection-people">'+people+'</span>'
      +(view==='recent'?'<small>Yeni tahsilat için tıkla</small>':'')
      +'</'+tag+'>';
  }
  function collectionRow(entry){
    var method=entry.payment_method==='card'?'card':'cash';
    var hidden=view==='past'||active===method?'0':'1';
    var recorded=String(entry.created_at||'');
    var recordedDate=recorded.slice(0,10)||String(entry.entry_date||'');
    var recordedTime=recorded.length>=16?recorded.slice(11,16):'Saat kaydı yok';
    var person=String(entry.full_name||'Kişi kaydı yok');
    var detail='Kimden: '+person+' · Kayıt: '+dateTr(recordedDate)+' '+recordedTime;
    if(entry.entry_date&&entry.entry_date!==recordedDate) detail+=' · Tahsilat günü: '+dateTr(entry.entry_date);
    if(entry.collected_by) detail+=' · Tahsil eden: '+entry.collected_by;
    return '<div class="pos-history-item pos-credit-collection-entry" data-history-payment="'+method+'" data-pos-history-hidden="'+hidden+'">'
      +'<div class="pos-history-row"><span><strong>Veresiye Tahsilatı · '+esc(person)+'</strong><small>'+esc(detail)+'</small><small class="pos-history-method">'+(method==='card'?'Kredi Kartı':'Nakit')+'</small></span><strong>+'+money(entry.amount)+'</strong></div>'
      +'</div>';
  }
  function viewTabs(){
    var labels={recent:'Son Satışlar',past:'Geçmiş Günler'};
    if(canAudit){labels.live_carts='Canlı Sepet';labels.abandoned_carts='Terk Edilen Sepetler';labels.cancelled_sales='İptal Edilen Satışlar';labels.removed_cart_items='Sepetten Silinen Ürünler';labels.discounted_sales='İskonto Yapılan Ürünler';}
    return '<div class="pos-history-views" aria-label="Satış geçmişi">'+Object.keys(labels).map(function(key){
      return '<button type="button" data-history-view="'+key+'" aria-pressed="'+(view===key)+'">'+labels[key]+'</button>';
    }).join('')+'</div>';
  }
  function renderAudit(){
    var cancelled=view==='cancelled_sales';
    var rows=sales.map(function(record){
      var items=Array.isArray(record.items)?record.items:[];
      var exchangeRemoved=!cancelled&&String(record.event_source||'').indexOf('exchange_')===0;
      var title=cancelled?(record.receipt_no||'POS #'+record.id):(exchangeRemoved?'Değişimden silinen ürün':(record.action==='sepet_temizlendi'?'Sepet temizlendi':'Ürün sepetten çıkarıldı'));
      var exchangeRole=record.exchange_role==='returned'?'İade edilen ürünler':(record.exchange_role==='issued'?'Yeni alınan ürünler':'');
      var meta=cancelled?'Satış: '+dateTr(record.sale_date)+' '+(record.sale_time||'')+' · İptal: '+(record.cancelled_at||'Kayıt yok')+' · '+(record.cancelled_by||'Kullanıcı kaydı yok'):(record.created_at||'')+' · '+(record.username||'Kullanıcı kaydı yok')+(exchangeRole?' · '+exchangeRole:'');
      var details=items.map(function(item){return '<li><strong>'+esc(item.product_name||item.name||'Ürün')+'</strong> · '+esc(item.quantity)+' × '+money(item.unit_price)+' = '+money(item.line_total)+'</li>';}).join('');
      return '<details class="pos-audit-record"><summary><strong>'+esc(title)+'</strong> · '+money(cancelled?record.grand_total:record.items_total)+'<small>'+esc(meta)+'</small></summary>'
        +(cancelled?'<p><strong>İptal nedeni / Açıklama:</strong> '+esc(record.cancel_reason||'Eski kayıtta açıklama bulunmuyor.')+'</p>':'<p><strong>Silme nedeni / Açıklama:</strong> '+esc(record.removal_reason||'Açıklama kaydı yok.')+'</p>')
        +'<ul>'+(details||'<li>Ürün ayrıntısı kaydı bulunamadı.</li>')+'</ul>'
        +(cancelled?'<p>Müşteri: '+esc(record.customer_name||'Perakende Müşteri')+' · Satışı yapan: '+esc(record.user_name||'Kayıt yok')+'</p><p>Ara toplam: '+money(record.subtotal)+' · İndirim: '+money(record.discount_amount)+' · Ödeme: '+esc(methodLabel(record.payment_method))+' · Toplam: '+money(record.grand_total)+'</p>':'<p>Silinen ürünlerin toplamı: '+money(record.items_total)+'</p>')+'</details>';
    }).join('');
    section.innerHTML=viewTabs()+'<label class="pos-history-date">'+(cancelled?'Satış tarihi':'İşlem tarihi')+' <input type="date" data-history-date value="'+esc(selectedDate)+'"></label>'
      +'<div class="pos-history-message" role="status">'+(loading?'Kayıtlar yükleniyor…':loadError?esc(loadError)+' <button type="button" data-history-retry>Tekrar dene</button>':sales.length+' kayıt')+'</div>'
      +(!loading&&!loadError?(rows||'<p class="pos-history-message">Seçilen gün için kayıt yok.</p>'):'');
  }
  function renderDiscountedSales(){
    var discountTotal=sales.reduce(function(total,sale){return total+Number(sale.discount_amount||0);},0);
    var rows=sales.map(function(sale){
      var items=Array.isArray(sale.items)?sale.items:[];
      var details=items.map(function(item){return '<li><strong>'+esc(item.product_name||'Ürün')+'</strong> · '+esc(item.barcode||'Barkod yok')+' · '+esc(item.quantity)+' × '+money(item.unit_price)+' = '+money(item.line_total)+'</li>';}).join('');
      return '<details class="pos-audit-record"><summary><strong>'+esc(sale.receipt_no||'POS #'+sale.id)+'</strong> · İskonto '+money(sale.discount_amount)
        +'<small>'+esc(sale.sale_time||'')+' · '+esc(sale.user_name||'Kullanıcı kaydı yok')+' · '+esc(sale.customer_name||'Perakende Müşteri')+'</small></summary>'
        +'<ul>'+(details||'<li>Ürün ayrıntısı kaydı bulunamadı.</li>')+'</ul>'
        +'<p>Ara toplam: '+money(sale.subtotal)+' · Fiş iskontosu: '+money(sale.discount_amount)+' · Ödenecek: '+money(sale.grand_total)+'</p>'
        +'<p>Ödeme: '+esc(methodLabel(sale.payment_method))+' · İskonto fiş toplamına uygulanmıştır.</p>'
        +'<a href="barkod-fis.php?id='+encodeURIComponent(sale.id)+'" target="_blank" rel="noopener">Fişi aç</a></details>';
    }).join('');
    section.innerHTML=viewTabs()+'<label class="pos-history-date">Satış tarihi <input type="date" data-history-date value="'+esc(selectedDate)+'"></label>'
      +'<div class="pos-history-message" role="status">'+(loading?'Kayıtlar yükleniyor…':loadError?esc(loadError)+' <button type="button" data-history-retry>Tekrar dene</button>':sales.length+' iskontolu fiş · Toplam iskonto '+money(discountTotal))+'</div>'
      +(!loading&&!loadError?(rows||'<p class="pos-history-message">Seçilen gün için iskontolu satış yok.</p>'):'');
  }
  function renderLive(){
    section.innerHTML=viewTabs()+'<p class="pos-history-message" role="status">'+(loading?'Yükleniyor…':loadError?esc(loadError):'Her 3 saniyede güncellenir. Kapatma denemeleri hemen kaydedilir; mail yalnızca sayfadan çıkılınca veya bağlantı 5 dakika kesilince gönderilir.')+'</p>'
      +(!loading&&!loadError?sales.map(function(cart){return '<article class="pos-audit-record"><strong>'+esc(cart.user_name)+' · Kasa '+esc(cart.terminal)+'</strong><small>'+esc(cart.updated_at)+' · '+(cart.stale?'Bağlantı kesildi — son alınan sepet':cart.state==='completed'?'Satış tamamlandı':cart.items.length?'Aktif sepet':'Sepet boş')+'</small><ul>'+cart.items.map(function(item){return '<li>'+esc(item.name)+' · '+esc(item.quantity)+' × '+money(item.unit_price)+' = '+money(item.line_total)+'</li>';}).join('')+'</ul><p>İndirim: '+money(cart.discount_amount)+' · Toplam: '+money(cart.grand_total)+'</p></article>';}).join('')||'<p class="pos-history-message">Henüz bağlanan kasa yok.</p>':'');
  }
  function renderAbandoned(){
    var rows=sales.map(function(cart){
      var items=Array.isArray(cart.items)?cart.items:[];
      var details=items.map(function(item){return '<li><strong>'+esc(item.name||'Ürün')+'</strong> · '+esc(item.quantity)+' × '+money(item.unit_price)+' = '+money(item.line_total)+'</li>';}).join('');
      var closeAttempt=cart.reason==='close_attempt',pageExit=cart.reason==='page_exit',staleAfterAttempt=cart.reason==='stale_after_attempt';
      var eventTime=(pageExit&&cart.left_at)?' · Gerçek çıkış: '+esc(cart.left_at):'';
      var state=closeAttempt?'Sepet kapatılmaya çalışıldı; sayfada kalındıysa mail gönderilmez.':pageExit?'Sepet açıkken sayfadan çıkıldı.':staleAfterAttempt?'Kapatma denemesinden sonra kasa bağlantısı 5 dakika kesildi.':'Kasa 5 dakika boyunca yeniden bağlanmadığı için sepet kalıcı arşive alındı.';
      return '<details class="pos-audit-record" data-abandoned-id="'+esc(cart.id||'')+'"><summary><strong>Terk edilen sepet · Kasa '+esc(cart.terminal||'-')+'</strong> · '+money(cart.grand_total)+'<small>'+esc(cart.user_name||'Kullanıcı kaydı yok')+' · '+(closeAttempt||pageExit||staleAfterAttempt?'İlk çıkış kaydı: ':'Son bağlantı: '+esc(cart.last_seen_at||'-')+' · Arşiv: ')+esc(cart.abandoned_at||'-')+eventTime+'</small></summary>'
        +'<p><strong>Durum:</strong> '+state+'</p>'
        +(cart.email_status?'<p><strong>Mail:</strong> '+(cart.email_status==='sent'?'Gönderildi':'Gönderim bekliyor')+'</p>':'')
        +'<ul>'+(details||'<li>Ürün ayrıntısı bulunamadı.</li>')+'</ul>'
        +'<p>Ara toplam: '+money(cart.subtotal)+' · İndirim: '+money(cart.discount_amount)+' · Toplam: '+money(cart.grand_total)+'</p></details>';
    }).join('');
    section.innerHTML=viewTabs()+'<p class="pos-history-message"><a href="barkod-terk-bildirim.php">Mail bildirim ayarları</a></p><label class="pos-history-date">Kapatma / arşiv tarihi <input type="date" data-history-date value="'+esc(selectedDate)+'"></label>'
      +'<div class="pos-history-message" role="status">'+(loading?'Kayıtlar yükleniyor…':loadError?esc(loadError)+' <button type="button" data-history-retry>Tekrar dene</button>':sales.length+' kayıt')+'</div>'
      +(!loading&&!loadError?(rows||'<p class="pos-history-message">Seçilen gün için terk edilmiş sepet yok.</p>'):'');
  }
  function render(){
    if(view==='live_carts'){renderLive();return;}
    if(view==='abandoned_carts'){renderAbandoned();return;}
    if(view==='cancelled_sales'||view==='removed_cart_items'){renderAudit();return;}
    if(view==='discounted_sales'){renderDiscountedSales();return;}
    var s=summary();
    var tabs=''
      +tabHtml('cash','💵','Nakit',s.cash)
      +tabHtml('card','💳','Kredi Kartı',s.card)
      +tabHtml('credit','🧾','Veresiye',s.credit)
      +creditCollectionTile();

    var collections=Array.isArray(creditCollections.entries)?creditCollections.entries:[];
    var historyItems=sales.map(function(sale){
      return {kind:'sale',dateTime:String(sale.sale_date||'')+' '+String(sale.sale_time||''),record:sale};
    }).concat(collections.map(function(entry){
      return {kind:'collection',dateTime:String(entry.entry_date||'')+' '+String(entry.created_at||'').slice(11),record:entry};
    }));
    historyItems.sort(function(a,b){return b.dateTime.localeCompare(a.dateTime);});
    var rows=historyItems.map(function(historyItem){
      if(historyItem.kind==='collection') return collectionRow(historyItem.record);
      var sale=historyItem.record;
      var amounts=paymentAmounts(sale);
      var matchesActive=active==='cash'?amounts.cash>0.004:(active==='card'?amounts.card>0.004:amounts.credit>0.004);
      var hidden=view==='past'||matchesActive?'0':'1';
      var receipt=esc(sale.receipt_no||('POS #'+sale.id));
      var customer=esc(sale.customer_name||sale.credit_person_name||'Perakende Müşteri');
      var creditSale=amounts.credit>0.004;
      var creditItems='';
      if(creditSale){
        var items=Array.isArray(sale.items)?sale.items:[];
        creditItems='<div class="pos-credit-sale-items"><strong>'+customer+' kişisine verilen ürünler</strong><ul>'
          +(items.length?items.map(function(item){return '<li><span>'+esc(item.product_name||'Ürün')+'<small>Barkod: '+esc(item.barcode||'-')+'</small></span><b>'+esc(item.quantity)+' × '+money(item.unit_price)+' = '+money(item.line_total)+'</b></li>';}).join(''):'<li>Bu fişin ürün ayrıntısı bulunamadı.</li>')
          +'</ul><p>'+(Number(sale.discount_amount||0)>0.004?'Fiş iskontosu: '+money(sale.discount_amount)+' · ':'')+'Veresiye tutarı: '+money(amounts.credit)+'</p></div>';
      }
      var actions='';
      if(view==='recent'&&canManage&&(sale.payment_method==='cash'||sale.payment_method==='card')){
        var target=sale.payment_method==='cash'?'card':'cash';
        actions+='<button type="button" data-payment-fix="'+esc(sale.id)+'" data-target="'+target+'">'+(target==='card'?'→ Karta çevir':'→ Nakite çevir')+'</button>';
      }
      if(view==='recent'&&canManage){
        actions+='<button type="button" class="danger" data-history-delete="'+esc(sale.id)+'" data-receipt="'+receipt+'">İptal</button>';
      }
      return '<div class="pos-history-item'+(creditSale?' pos-credit-sale':'')+'" data-history-payment="'+esc(sale.payment_method)+'" data-pos-history-hidden="'+hidden+'">'
        +'<a href="barkod-fis.php?id='+encodeURIComponent(sale.id)+'" target="_blank" class="pos-history-row"><span><strong>'+receipt+'</strong><small>'+dateTr(sale.sale_date)+' '+esc(String(sale.sale_time||'').slice(0,5))+' · '+customer+'</small><small class="pos-history-method">'+esc(paymentDetail(sale))+'</small></span><strong>'+money(sale.grand_total)+'</strong></a>'
        +(actions?'<div class="pos-history-actions">'+actions+'</div>':'')
        +creditItems
        +'</div>';
    }).join('');

    var allTotal=s.cash.total+s.card.total+s.credit.total;
    section.innerHTML=''
      +viewTabs()
      +(view==='past'?'<label class="pos-history-date">Satış tarihi <input type="date" data-history-date value="'+esc(selectedDate)+'"></label>':'')
      +'<button type="button" class="pos-history-toggle" data-history-toggle aria-expanded="'+(expanded?'true':'false')+'">'
      +'<span class="pos-history-toggle-inner"><span class="pos-history-toggle-title"><h3>'+(view==='past'?dateTr(selectedDate)+' Satışları':'Son Satışlar')+'</h3><span>'+(loading?'Yükleniyor…':loadError?'Satışlar alınamadı':sales.length+' satış · '+collections.length+' tahsilat · Satış toplamı '+money(allTotal))+' · Tıklayıp aç</span></span><span class="pos-history-chevron">⌄</span></span>'
      +'</button>'
      +'<div class="pos-history-content" data-history-content '+(expanded?'':'hidden')+'>'
      +(loading?'<p class="pos-history-message" role="status">Satışlar yükleniyor…</p>':loadError?'<p class="pos-history-message" role="alert">'+esc(loadError)+' <button type="button" data-history-retry>Tekrar dene</button></p>':'<div class="pos-history-summary">'+tabs+'</div>')
      +'<div class="pos-history-list'+(view==='recent'&&active==='credit'?' pos-credit-list':'')+'">'+(loading||loadError?'':(view==='recent'&&active==='credit'&&!s.credit.count?'<p class="pos-history-message">Bugün veresiye satış yok.</p>':'')+(rows||'<p class="pos-history-message">'+(view==='past'?'Seçilen gün için satış yok.':'Henüz barkodlu satış yok.')+'</p>'))+'</div>'
      +'</div>';
  }

  function renderCashLeft(data){
    cashLoadedDate=data.selected_date||data.today_date;
    cashDate.value=cashLoadedDate;
    cashDate.max=data.today_date;
    if(typeof data.can_edit_past==='boolean') cashDateWrap.hidden=!data.can_edit_past;
    if(data.can_edit_past) cashCard.querySelector('[data-cash-left-hint]').textContent='Tarih seçerek bugün veya önceki günlerin kasada bırakılan tutarını güncelle.';
    cashCard.querySelector('[data-cash-left-label]').textContent=cashLoadedDate===data.today_date?'Bugün':dateTr(cashLoadedDate)+' için tutar';
    cashCard.querySelector('[data-cash-left-previous-label]').textContent=cashLoadedDate===data.today_date?'Dün':'Önceki gün';
    cashYesterday.textContent=money(data.yesterday_amount||0);
    cashYesterdayDate.textContent=dateTr(data.yesterday_date||'');
    cashToday.value=new Intl.NumberFormat('tr-TR',{minimumFractionDigits:2,maximumFractionDigits:2}).format(Number(data.selected_amount??data.today_amount??0));
    if(data.csrf_token) csrf=data.csrf_token;
  }

  function loadCashLeft(){
    var id=++cashRequestId;
    cashLoadedDate='';
    cashSave.disabled=true;
    cashToday.disabled=true;
    cashStatus.textContent='Yükleniyor…';
    fetch('barkod-kasa-parasi.php?'+(cashDate.value?'date='+encodeURIComponent(cashDate.value)+'&':'')+'_='+Date.now(),{credentials:'same-origin',cache:'no-store'})
      .then(function(r){return r.json();})
      .then(function(data){
        if(id!==cashRequestId) return;
        if(!data||!data.ok) throw new Error((data&&data.error)||'Kasa bilgisi alınamadı.');
        renderCashLeft(data);
        cashStatus.textContent='';
        cashToday.disabled=false;
        cashSave.disabled=false;
      })
      .catch(function(error){if(id===cashRequestId) cashStatus.textContent=error.message||'Kasa bilgisi alınamadı.';});
  }

  function saveCashLeft(){
    if(cashBusy||!cashLoadedDate||cashDate.value!==cashLoadedDate) return;
    var amount=parseAmount(cashToday.value);
    if(amount<0){cashStatus.textContent='Geçerli bir tutar yaz.';cashToday.focus();return;}
    cashBusy=true;
    cashSave.disabled=true;
    cashDate.disabled=true;
    cashToday.disabled=true;
    cashSave.textContent='Kaydediliyor…';
    cashStatus.textContent='';
    var body=new FormData();
    body.set('csrf_token',csrf);
    body.set('amount',String(amount));
    body.set('date',cashLoadedDate);
    fetch('barkod-kasa-parasi.php',{method:'POST',body:body,credentials:'same-origin',cache:'no-store'})
      .then(function(r){return r.json();})
      .then(function(data){
        if(!data||!data.ok) throw new Error((data&&data.error)||'Kasa tutarı kaydedilemedi.');
        renderCashLeft(data);
        cashStatus.textContent=data.message||'Kaydedildi.';
      })
      .catch(function(error){cashStatus.textContent=error.message||'Kasa tutarı kaydedilemedi.';})
      .finally(function(){cashBusy=false;cashDate.disabled=false;cashToday.disabled=false;cashSave.disabled=false;cashSave.textContent='Kaydet';});
  }

  function load(){
    var id=++requestId;
    loading=true;
    loadError='';
    sales=[];
    creditCollections={cash:0,card:0,total:0,count:0,entries:[]};
    render();
    var query=view!=='recent'?'&date='+encodeURIComponent(selectedDate):'';
    var action=view==='live_carts'||view==='abandoned_carts'||view==='cancelled_sales'||view==='removed_cart_items'||view==='discounted_sales'?view:'sales';
    fetch(api+'?action='+action+query+'&_='+Date.now(),{credentials:'same-origin',cache:'no-store'})
      .then(function(r){if(!r.ok) throw new Error('Satış geçmişi alınamadı.');return r.json();})
      .then(function(data){
        if(id!==requestId) return;
        if(!data||data.ok===false||!Array.isArray(data.sales)) throw new Error((data&&data.error)||'Satış geçmişi alınamadı.');
        sales=data.sales;
        creditCollections=data.credit_collections&&typeof data.credit_collections==='object'
          ?data.credit_collections
          :{cash:0,card:0,total:0,count:0,entries:[]};
        loading=false;
        if(view==='recent') ensureActive();
        render();
      })
      .catch(function(error){
        if(id!==requestId) return;
        loading=false;
        loadError=error.message||'Satış geçmişi alınamadı.';
        render();
      });
  }

  function refreshAbandoned(){
    if(view!=='abandoned_carts'||loading||document.hidden)return;
    var date=selectedDate,id=requestId;
    fetch(api+'?action=abandoned_carts&date='+encodeURIComponent(date)+'&_='+Date.now(),{credentials:'same-origin',cache:'no-store'})
      .then(function(r){if(!r.ok)throw new Error();return r.json();})
      .then(function(data){
        if(view!=='abandoned_carts'||date!==selectedDate||id!==requestId||!data||!data.ok||!Array.isArray(data.sales))return;
        if(JSON.stringify(data.sales)===JSON.stringify(sales))return;
        var opened=Array.from(section.querySelectorAll('details[data-abandoned-id][open]')).map(function(node){return node.dataset.abandonedId;});
        sales=data.sales;render();
        section.querySelectorAll('details[data-abandoned-id]').forEach(function(node){if(opened.indexOf(node.dataset.abandonedId)!==-1)node.open=true;});
      }).catch(function(){});
  }

  section.addEventListener('change',function(event){
    if(!event.target.matches('[data-history-date]')) return;
    if(!event.target.value) {event.target.value=selectedDate;return;}
    selectedDate=event.target.value;
    load();
  });

  cashSave.addEventListener('click',saveCashLeft);
  cashToday.addEventListener('keydown',function(event){if(event.key==='Enter'){event.preventDefault();saveCashLeft();}});

  section.addEventListener('click',function(event){
    var viewButton=event.target.closest('[data-history-view]');
    if(viewButton){
      var next=viewButton.getAttribute('data-history-view');
      if(next===view) return;
      if(next!=='recent'&&next!=='past'&&(!canAudit||(next!=='live_carts'&&next!=='abandoned_carts'&&next!=='cancelled_sales'&&next!=='removed_cart_items'&&next!=='discounted_sales'))) return;
      view=next;
      expanded=true;
      load();
      return;
    }
    if(event.target.closest('[data-history-retry]')){load();return;}
    var toggle=event.target.closest('[data-history-toggle]');
    if(toggle){
      expanded=!expanded;
      render();
      return;
    }

    var creditCollection=event.target.closest('[data-credit-collection-open]');
    if(creditCollection){
      root.dispatchEvent(new CustomEvent('pos:credit-collection-open'));
      return;
    }

    var tab=event.target.closest('[data-history-tab]');
    if(tab){
      active=tab.getAttribute('data-history-tab')||'cash';
      expanded=true;
      render();
      return;
    }

    var fix=event.target.closest('[data-payment-fix]');
    if(fix){
      var saleId=fix.getAttribute('data-payment-fix');
      var target=fix.getAttribute('data-target');
      var targetText=target==='card'?'Kredi Kartı':'Nakit';
      if(!confirm('Bu satışın ödeme şekli '+targetText+' olarak değiştirilsin mi? Satış tutarı değişmeyecek.')) return;
      fix.disabled=true;
      var body=new FormData();
      body.set('csrf_token',csrf);
      body.set('sale_id',saleId);
      body.set('payment_method',target);
      fetch('barkod-satis-odeme-duzelt.php',{method:'POST',body:body,credentials:'same-origin',cache:'no-store'})
        .then(function(r){return r.json();})
        .then(function(data){if(!data||!data.ok)throw new Error((data&&data.error)||'Ödeme şekli değiştirilemedi.');if(status)status.textContent=data.message;location.reload();})
        .catch(function(error){if(status)status.textContent=error.message;fix.disabled=false;});
      return;
    }

    var del=event.target.closest('[data-history-delete]');
    if(del){
      var id=del.getAttribute('data-history-delete');
      var receipt=del.getAttribute('data-receipt')||'';
      var cancelReason=prompt(receipt+' numaralı satış neden iptal ediliyor? (En az 6 karakter)');
      if(cancelReason===null) return;
      cancelReason=cancelReason.trim();
      if(Array.from(cancelReason).length<6){if(status)status.textContent='Satış iptal nedeni en az 6 karakter olmalıdır.';return;}
      del.disabled=true;
      var deleteBody=new FormData();
      deleteBody.set('action','delete_sale');
      deleteBody.set('csrf_token',csrf);
      deleteBody.set('sale_id',id);
      deleteBody.set('cancel_reason',cancelReason);
      fetch(api,{method:'POST',body:deleteBody,credentials:'same-origin',cache:'no-store'})
        .then(function(r){return r.json();})
        .then(function(data){if(!data||!data.ok)throw new Error((data&&data.error)||'Satış iptal edilemedi.');if(status)status.textContent=data.message;location.reload();})
        .catch(function(error){if(status)status.textContent=error.message;del.disabled=false;});
    }
  });

  load();
  loadCashLeft();
  setInterval(function(){if(view==='live_carts'&&!loading&&!document.hidden)load();else refreshAbandoned();},3000);
})();
/* havale-summary-build-20261216-1 */
