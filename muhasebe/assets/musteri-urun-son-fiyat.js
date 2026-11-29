(function(){
  'use strict';
  var cariSelect=document.querySelector('#cariSelect, #wdCari');
  var body=document.querySelector('#offerRows tbody, #wdRows tbody');
  if(!cariSelect||!body) return;
  var form=body.closest('form');
  var currencySelect=form.querySelector('[name="currency"]');
  var products=window.dispatchPriceProducts||[];
  var editing=Number(form.querySelector('input[name="id"]')?.value||0)>0;
  var states=new WeakMap(); // Cloning a row must never clone manual/preserved price flags.
  var defining=new WeakMap();
  var definePending=0;
  var items=[];
  var requestSeq=0;
  var settingPrice=false;
  var pending=null;
  var loadedKey='';
  var status=document.createElement('small');
  status.setAttribute('role','status');
  status.style.cssText='display:block;margin:8px 0;color:#885f0b';
  body.closest('table').parentNode.insertAdjacentElement('afterend',status);

  function norm(v){return String(v||'').trim().replace(/\s+/g,' ').toLocaleUpperCase('tr-TR');}
  function currency(){return currencySelect?currencySelect.value:'TL';}
  function context(){return String(cariSelect.value||0)+'|'+currency();}
  function state(row){if(!states.has(row))states.set(row,{});return states.get(row);}
  function textPrice(v){return String(Number(v)).replace('.',',');}
  function recalc(row){
    settingPrice=true;
    row.querySelector('.price').dispatchEvent(new Event('input',{bubbles:true}));
    settingPrice=false;
  }
  function article(v){
    var value=String(v||''),m=value.match(/86992348([0-9]{4})[0-9]/);
    if(m)return m[1];
    m=value.match(/(?:^|[^0-9])([0-9]{2})\s*[-/.]\s*([0-9]{2})(?:[^0-9]|$)/);
    if(m)return m[1]+m[2];
    m=value.match(/^\s*([0-9]{4})(?:[^0-9]|$)/);return m?m[1]:'';
  }
  function productArticle(p){return article(p.name)||article(p.barcode)||article(p.product_type);}
  function unique(list){return list.length===1?list[0]:null;}
  function match(list,row){
    var selectedId=Number(row.dataset.productId||0);
    if(selectedId>0){
      var selected=list.filter(function(p){return Number(p.id||0)===selectedId;});
      if(selected.length===1)return selected[0];
    }
    var barcode=String(row.querySelector('.product-barcode')?.value||'').trim();
    var rawName=String(row.querySelector('.product-name')?.value||'').trim();
    var name=norm(rawName);
    var type=norm(row.querySelector('.product-type')?.value);

    // Kullanıcı yeni bir varyantı açık isimle yazdıysa (örn. 6004-2'li ...),
    // sırf aynı artikel/barkod mevcut diye eski varyanta bağlama.
    if(barcode){
      var exacts=list.filter(function(p){return String(p.barcode||'').trim()===barcode;});
      if(exacts.length===1){
        if(!name||norm(exacts[0].name)===name)return exacts[0];
        return null;
      }
      if(exacts.length>1){
        var narrowed=exacts.filter(function(p){
          if(name&&norm(p.name)!==name)return false;
          return !type||!norm(p.product_type)||norm(p.product_type)===type;
        });
        if(narrowed.length===1)return narrowed[0];
        return null;
      }
      if(!/^86992348[0-9]{5}$/.test(barcode)&&!/^\d{4}$/.test(barcode))return null;
    }

    if(name){
      var named=list.filter(function(p){return norm(p.name)===name;});
      var typed=unique(named.filter(function(p){return norm(p.product_type)===type;}));
      if(typed)return typed;
      var exactNamed=unique(named.filter(function(p){return !type||!norm(p.product_type);}));
      if(exactNamed)return exactNamed;

      // "6004" gibi yalnız artikel yazılmışsa eski kolay eşleştirme devam etsin.
      // "6004-2'li ..." gibi açıklamalı yeni isimlerde artikel eşleştirmesi yapma.
      if(!/^\d{4}$/.test(rawName))return null;
    }

    var code=article(rawName)||article(barcode)||article(type);
    if(code){
      var coded=list.filter(function(p){return productArticle(p)===code;});
      if(coded.length)return unique(coded);
    }
    return null;
  }
  function customerMatch(row,product){
    var productId=Number(product&&product.id||0);
    if(productId>0){
      return items.find(function(item){return Number(item.product_id||0)===productId;})||null;
    }
    // Serbest/ürün listesinde bulunmayan satırlarda eski davranışı koru.
    return match(items,row);
  }
  function apply(row){
    var price=row.querySelector('.price'),s=state(row);
    if(!price||s.manual||s.preserve)return;
    var product=match(products,row);
    var customer=loadedKey===context()?customerMatch(row,product):null;
    var amount=customer?Number(customer.unit_price):null;
    var source=customer&&customer.source_type==='base'?'Ana fiyat':'Bu müşteriye en son kullanılan fiyat';
    if(amount===null&&currency()==='TL'&&product&&product.list_unit_price!==null&&product.list_unit_price!==undefined){
      amount=Number(product.list_unit_price);source='Ana fiyat';
    }
    price.value=amount!==null&&Number.isFinite(amount)&&amount>0?textPrice(amount):'';
    price.title=price.value!==''?source+': '+price.value+' '+currency():'Bu ürün için fiyat tanımlanmamış.';
    recalc(row);
  }
  function applyAll(){body.querySelectorAll('tr').forEach(apply);}
  function load(){
    var key=context(),seq=++requestSeq,cari=Number(cariSelect.value||0);
    items=[];loadedKey='';status.textContent='';
    if(cari<=0){loadedKey=key;applyAll();pending=null;return Promise.resolve();}

    applyAll();
    status.textContent='Müşteriye özel fiyatlar kontrol ediliyor…';
    pending=fetch('musteri-urun-son-fiyat.php?cari_id='+encodeURIComponent(cari)+'&currency='+encodeURIComponent(currency()),{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'}})
      .then(function(r){if(!r.ok)throw new Error('HTTP '+r.status);return r.json();})
      .then(function(data){
        if(seq!==requestSeq||key!==context())return;
        if(!data||!data.ok)throw new Error('Fiyat geçmişi okunamadı');
        items=Array.isArray(data.items)?data.items:[];loadedKey=key;status.textContent='';applyAll();
      }).catch(function(){if(seq===requestSeq){status.textContent='Müşteriye özel fiyatlar alınamadı. Fiyatları kontrol edin; müşteri seçimini yenileyerek tekrar deneyebilirsiniz.';}})
      .finally(function(){if(seq===requestSeq)pending=null;});
    return pending;
  }
  function chooseProduct(row,source,allowPartial){
    var name=row.querySelector('.product-name'),barcode=row.querySelector('.product-barcode'),type=row.querySelector('.product-type');
    var value=source==='barcode'?String(barcode.value||'').trim():norm(name.value);
    var code=article(value);
    var candidates=products.filter(function(p){return source==='barcode'?String(p.barcode||'').trim()===value:norm(p.name)===value;});
    var product=unique(candidates);
    if(!product&&source==='barcode'&&candidates.length>1){
      name.value='';
      row.dataset.productChoiceRequired='1';
      row.dispatchEvent(new CustomEvent('document:barcode-ambiguous',{bubbles:true,detail:{barcode:value}}));
      return null;
    }
    // Ürün adı alanında kullanıcı yalnız "6004" yazdıysa artikelden eşleştir;
    // "6004-2'li ..." gibi yeni varyant adını eski 6004 kaydına zorla bağlama.
    if(!product&&code&&(source==='barcode'||/^\d{4}$/.test(String(name.value||'').trim()))){
      product=unique(products.filter(function(p){return productArticle(p)===code;}));
    }
    if(!product&&allowPartial&&source==='name'&&value.length>=3){
      var words=value.split(' ');
      var matches=products.filter(function(p){var label=norm(p.name);return words.every(function(w){return label.includes(w);});});
      if(matches.length===1)product=matches[0];
    }
    if(product){
      name.value=product.name||'';
      barcode.value=product.barcode||'';
      if(type&&product.product_type)type.value=product.product_type||'';
      row.dataset.productId=String(Number(product.id||0));
      delete row.dataset.productChoiceRequired;
    }else if(source==='name'){
      barcode.value='';
      delete row.dataset.productId;
      delete row.dataset.productChoiceRequired;
    }else if(source==='barcode'){
      name.value='';
      delete row.dataset.productId;
      row.dataset.productChoiceRequired='1';
      row.dispatchEvent(new CustomEvent('document:barcode-not-found',{bubbles:true,detail:{barcode:value}}));
    }
    return product;
  }
  function defineProduct(row){
    var name=row.querySelector('.product-name'),barcode=row.querySelector('.product-barcode'),type=row.querySelector('.product-type');
    if(!name.value.trim()||match(products,row))return;
    var signature=[name.value,barcode.value,type.value].join('|');
    if(defining.get(row)===signature)return;
    defining.set(row,signature);definePending++;
    var data=new URLSearchParams({name:name.value,barcode:barcode.value,product_type:type.value,csrf_token:form.querySelector('[name="csrf_token"]').value});
    fetch('urun-tanimla.php',{method:'POST',credentials:'same-origin',body:data})
      .then(function(r){return r.json();}).then(function(result){
        if(!result.ok)throw new Error(result.error||'Ürün tanımlanamadı.');
        var p=result.product;
        if(!products.some(function(x){return Number(x.id)===Number(p.id);}))products.push(p);
        if(signature===[name.value,barcode.value,type.value].join('|')){
          name.value=p.name;barcode.value=p.barcode||'';type.value=p.product_type||'';
          load();
        }
      }).catch(function(error){status.textContent=error.message;})
      .finally(function(){definePending--;defining.delete(row);});
  }
  if(editing)body.querySelectorAll('tr').forEach(function(row){state(row).preserve=true;});
  body.addEventListener('input',function(e){
    var row=e.target.closest('tr');if(!row)return;
    if(e.target.classList.contains('price')&&!settingPrice){state(row).manual=true;state(row).preserve=false;}
  },true);
  body.addEventListener('change',function(e){
    var source=e.target.classList.contains('product-name')?'name':e.target.classList.contains('product-barcode')?'barcode':e.target.classList.contains('product-type')?'type':'';
    if(!source)return;
    var row=e.target.closest('tr');state(row).manual=false;state(row).preserve=false;

    // Aynı barkoddan birden fazla ürün olduğunda kullanıcı seçim yaptıysa,
    // barkod alanının blur/change olayı bu seçimi tekrar belirsiz hale getirmesin.
    var selectedId=Number(row.dataset.productId||0);
    if(source==='barcode'&&selectedId>0){
      var selectedProduct=products.find(function(p){return Number(p.id||0)===selectedId;});
      var currentBarcode=String(row.querySelector('.product-barcode')?.value||'').trim();
      var currentName=norm(row.querySelector('.product-name')?.value);
      if(selectedProduct&&String(selectedProduct.barcode||'').trim()===currentBarcode&&norm(selectedProduct.name)===currentName){
        delete row.dataset.productChoiceRequired;
        setTimeout(function(){apply(row);if(loadedKey!==context()&&!pending)load();},0);
        return;
      }
    }

    delete row.dataset.productId;
    if(source!=='type')chooseProduct(row,source,true);
    // Run after the existing article/barcode normalization listener.
    setTimeout(function(){apply(row);defineProduct(row);if(loadedKey!==context()&&!pending)load();},0);
  });
  body.addEventListener('document:product-selected',function(e){
    var row=e.target.closest('tr');if(!row)return;
    var productId=Number(e.detail&&e.detail.product_id||row.dataset.productId||0);
    if(productId>0)row.dataset.productId=String(productId);
    delete row.dataset.productChoiceRequired;
    state(row).manual=false;state(row).preserve=false;
    apply(row);
    if(loadedKey!==context()&&!pending)load();
  });
  function changeCustomerContext(){
    // Cari değişince kullanıcının elle girdiği mevcut fiyatları koru.
    // Otomatik/listeden gelen fiyatlar ise yeni müşterinin geçmiş fiyatına göre güncellenebilir.
    load();
  }
  function changeCurrencyContext(){
    // Para birimi değiştiğinde eski para birimine ait fiyat bayraklarını sıfırla.
    body.querySelectorAll('tr').forEach(function(row){state(row).manual=false;state(row).preserve=false;});
    load();
  }
  cariSelect.addEventListener('change',changeCustomerContext);
  if(currencySelect)currencySelect.addEventListener('change',changeCurrencyContext);
  form.addEventListener('submit',function(e){
    applyAll();
    var unresolved=Array.prototype.find.call(body.querySelectorAll('tr'),function(row){
      return row.dataset.productChoiceRequired==='1'&&String(row.querySelector('.product-barcode')?.value||'').trim()!=='';
    });
    if(unresolved){
      e.preventDefault();
      status.textContent='Aynı barkodla birden fazla ürün var veya barkod tanımsız. Ürün seçimini tamamlayın.';
      var target=unresolved.querySelector('.product-barcode');if(target)target.focus();
      return;
    }
    if(pending||definePending){e.preventDefault();status.textContent='Müşteri fiyatları yükleniyor. Tamamlanınca tekrar Kaydet’e basın.';}
  });
  load();
})();
