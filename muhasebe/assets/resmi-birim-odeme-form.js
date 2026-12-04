(function(){
  'use strict';
  var form=document.querySelector('form.stack-form');
  if(!form) return;
  var cari=form.querySelector('select[name="cari_id"]');
  var type=form.querySelector('select[name="movement_type"]');
  var account=form.querySelector('select[name="account_id"]');
  var dueDate=form.querySelector('input[name="due_date"]');
  var documentType=form.querySelector('select[name="document_type"]');
  if(!cari||!type||!account) return;

  function update(){
    var official=cari.selectedOptions[0]?.dataset.resmiBirim==='1';
    var instrumentKind=form.querySelector('select[name="instrument_kind"]');
    var instrumentPanel=form.querySelector('.hareket-instrument-panel');
    Array.prototype.forEach.call(type.options,function(option){option.disabled=official&&option.value!=='gider';});
    Array.prototype.forEach.call(account.options,function(option){
      option.disabled=official&&option.value!==''&&option.dataset.accountType!=='banka';
    });
    if(documentType){
      Array.prototype.forEach.call(documentType.options,function(option){option.disabled=official&&['cek_gorseli','senet_gorseli'].indexOf(option.value)!==-1;});
      if(official&&documentType.selectedOptions[0]?.disabled) documentType.value='';
    }
    if(instrumentKind){
      Array.prototype.forEach.call(instrumentKind.options,function(option){option.disabled=official&&option.value!=='';});
      if(official) instrumentKind.value='';
    }
    if(instrumentPanel){
      instrumentPanel.hidden=official;
      instrumentPanel.style.display=official?'none':'';
    }
    if(official){
      if(type.value!=='gider'){
        type.value='gider';
        type.dispatchEvent(new Event('change',{bubbles:true}));
      }
      if(account.selectedOptions[0]?.disabled) account.value='';
    }
    account.required=official;
    if(dueDate){
      if(official) dueDate.value='';
      dueDate.disabled=official;
    }
  }
  cari.addEventListener('change',update);
  form.addEventListener('change',function(){
    if(cari.selectedOptions[0]?.dataset.resmiBirim==='1') update();
  });
  window.addEventListener('load',update);
  update();
})();
