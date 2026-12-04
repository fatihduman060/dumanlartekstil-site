(function(){
  'use strict';
  if(!/\/depo-cikis\.php$/i.test(location.pathname)) return;

  function norm(value){
    return String(value||'').trim().replace(/\s+/g,' ').toLocaleUpperCase('tr-TR');
  }

  function findListTable(){
    var tables=document.querySelectorAll('.wd-card .wd-table table');
    for(var i=0;i<tables.length;i++){
      var heads=Array.prototype.map.call(tables[i].querySelectorAll('thead th'),function(th){return (th.textContent||'').trim();});
      if(heads.indexOf('Firma')!==-1 && heads.indexOf('Durum')!==-1 && heads.indexOf('İşlemler')!==-1) return tables[i];
    }
    return null;
  }

  function run(){
    var table=findListTable();
    if(!table || table.dataset.cariGrouped==='1') return;
    var tbody=table.querySelector('tbody');
    if(!tbody) return;

    var rows=Array.prototype.slice.call(tbody.querySelectorAll(':scope > tr'));
    var realRows=rows.filter(function(row){return row.children.length>=6;});
    if(!realRows.length) return;

    var preparationRows=[];
    var pendingRows=[];
    var completedRows=[];
    var storesInvoicedGroups={};
    var storesInvoicedOrder=[];
    var groups={};
    var order=[];

    realRows.forEach(function(row){
      var cells=row.children;
      var status=(cells[3].textContent||'').replace(/\s+/g,' ').trim();
      var customer=(cells[1].textContent||'').replace(/\s+/g,' ').trim()||'Cari seçilmemiş';
      var stage=row.getAttribute('data-dispatch-stage')||'';

      if(stage==='posted'||(!stage&&/Cariye işlendi/i.test(status))){
        var key=norm(customer);
        if(!groups[key]){
          groups[key]={name:customer,rows:[]};
          order.push(key);
        }
        groups[key].rows.push(row);
        return;
      }

      if(stage==='stores-invoiced'||(!stage&&/Mağazalara fatura kesildi/i.test(status))){
        var storeKey=norm(customer);
        if(!storesInvoicedGroups[storeKey]){
          storesInvoicedGroups[storeKey]={name:customer,rows:[]};
          storesInvoicedOrder.push(storeKey);
        }
        storesInvoicedGroups[storeKey].rows.push(row);
        return;
      }

      if(stage==='preparation'||(!stage&&/Hazırlanmayı bekliyor/i.test(status))){
        preparationRows.push(row);
        return;
      }

      if(stage==='completed'||(!stage&&/Çıkışı yapıldı|Çıkış yapıldı|İşlendi/i.test(status))){
        completedRows.push(row);
        return;
      }

      pendingRows.push(row);
    });

    // Türkçe alfabetik sıra; müşterinin kendi fiş sırası korunur.
    order.sort(function(a,b){
      return groups[a].name.localeCompare(groups[b].name,'tr-TR',{sensitivity:'base',numeric:true});
    });
    storesInvoicedOrder.sort(function(a,b){
      return storesInvoicedGroups[a].name.localeCompare(storesInvoicedGroups[b].name,'tr-TR',{sensitivity:'base',numeric:true});
    });

    table.dataset.cariGrouped='1';
    tbody.innerHTML='';

    function sectionTitle(title,count,className,emptyText){
      var head=document.createElement('tr');
      head.className='wd-group-section-title '+(className||'');
      head.innerHTML='<td colspan="6"><strong>'+escapeHtml(title)+'</strong><small>'+(count?count+' kayıt':escapeHtml(emptyText||'Kayıt yok'))+'</small></td>';
      tbody.appendChild(head);
    }

    sectionTitle('Hazırlanmayı Bekleyen Siparişler',preparationRows.length,'wd-group-preparation-title','Hazırlanmayı bekleyen sipariş yok');
    preparationRows.forEach(function(row){tbody.appendChild(row);});

    sectionTitle('Bekleyenler',pendingRows.length,'wd-group-pending-title','Bekleyen fiş yok');
    pendingRows.forEach(function(row){tbody.appendChild(row);});

    sectionTitle('Çıkışı Yapılanlar',completedRows.length,'wd-group-completed-title','Çıkışı tamamlanan fiş yok');
    completedRows.forEach(function(row){tbody.appendChild(row);});

    sectionTitle('Cariye İşlenenler',order.reduce(function(total,key){return total+groups[key].rows.length;},0),'wd-group-archived-title',order.length?'Müşteriye göre aşağıda gruplanıyor':'Henüz cariye işlenen fiş yok');

    function appendGroups(groupMap,keys,prefix,revealDispatchId){
      keys.forEach(function(key,index){
        var group=groupMap[key];
        var groupId=prefix+index;
        var reveal=!!revealDispatchId&&group.rows.some(function(row){return row.getAttribute('data-dispatch-id')===revealDispatchId;});
        var header=document.createElement('tr');
        header.className='wd-cari-group-head';
        header.setAttribute('data-group',groupId);
        header.setAttribute('aria-expanded',reveal?'true':'false');
        header.innerHTML='<td colspan="6"><button type="button" class="wd-cari-group-toggle"><span class="wd-cari-group-arrow">'+(reveal?'▼':'▶')+'</span><strong>'+escapeHtml(group.name)+'</strong><small>'+group.rows.length+' fiş · '+(reveal?'kapatmak':'açmak')+' için tıkla</small></button></td>';
        tbody.appendChild(header);

        group.rows.forEach(function(row){
          row.classList.add('wd-cari-group-row');
          row.setAttribute('data-group-row',groupId);
          row.hidden=!reveal;
          tbody.appendChild(row);
        });
        if(reveal) setTimeout(function(){header.scrollIntoView({block:'center'});},0);
      });
    }

    appendGroups(groups,order,'wd-cari-grup-',null);

    sectionTitle('Mağazalara Fatura Kesilenler',storesInvoicedOrder.reduce(function(total,key){return total+storesInvoicedGroups[key].rows.length;},0),'wd-group-stores-invoiced-title','Henüz mağazalara fatura kesilen fiş yok');
    appendGroups(storesInvoicedGroups,storesInvoicedOrder,'wd-magaza-fatura-grup-',new URLSearchParams(location.search).get('stores_invoiced_id'));

    tbody.addEventListener('click',function(event){
      var button=event.target.closest('.wd-cari-group-toggle');
      if(!button) return;
      var header=button.closest('.wd-cari-group-head');
      var groupId=header?header.getAttribute('data-group'):'';
      if(!groupId) return;
      var expanded=header.getAttribute('aria-expanded')==='true';
      header.setAttribute('aria-expanded',expanded?'false':'true');
      tbody.querySelectorAll('[data-group-row="'+groupId+'"]') .forEach(function(row){row.hidden=expanded;});
      var arrow=button.querySelector('.wd-cari-group-arrow');
      var small=button.querySelector('small');
      if(arrow) arrow.textContent=expanded?'▶':'▼';
      if(small){
        var count=tbody.querySelectorAll('[data-group-row="'+groupId+'"]').length;
        small.textContent=count+' fiş · '+(expanded?'açmak için tıkla':'kapatmak için tıkla');
      }
    });

    addStyles();
  }

  function escapeHtml(value){
    return String(value==null?'':value).replace(/[&<>\"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','\"':'&quot;'}[c];});
  }

  function addStyles(){
    if(document.getElementById('wdCariGroupStyle')) return;
    var style=document.createElement('style');
    style.id='wdCariGroupStyle';
    style.textContent=''
      +'.wd-group-section-title td{background:#f7f1e7!important;padding:10px 12px!important;border-bottom:1px solid #e5dccf!important}.wd-group-section-title strong{color:#173f29}.wd-group-section-title small{display:block;margin-top:2px;color:#776f64;font-size:11px}.wd-group-preparation-title td{background:#fff0d5!important}.wd-group-pending-title td{background:#fff6df!important}.wd-group-completed-title td{background:#edf7f0!important}.wd-group-archived-title td{background:#e8f1f8!important}.wd-group-stores-invoiced-title td{background:#e9f2f1!important}'
      +'.wd-cari-group-head td{padding:0!important;background:#fff!important;border-bottom:1px solid #e5dccf!important}.wd-cari-group-toggle{display:grid;grid-template-columns:auto 1fr auto;gap:9px;align-items:center;width:100%;border:0;background:#fbfaf7;color:#173f29;text-align:left;padding:11px 13px;cursor:pointer}.wd-cari-group-toggle:hover{background:#f4f8f5}.wd-cari-group-toggle strong{font-size:13px}.wd-cari-group-toggle small{color:#776f64;font-size:11px;font-weight:750}.wd-cari-group-arrow{width:18px;color:#216b39;font-size:11px}.wd-cari-group-head[aria-expanded="true"] .wd-cari-group-toggle{background:#edf7f0}.wd-cari-group-row[hidden]{display:none!important}'
      +'@media(max-width:700px){.wd-cari-group-toggle{grid-template-columns:auto 1fr}.wd-cari-group-toggle small{grid-column:2}}';
    document.head.appendChild(style);
  }

  if(document.readyState==='loading') document.addEventListener('DOMContentLoaded',run); else run();
})();
