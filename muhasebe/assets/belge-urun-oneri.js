(function () {
  'use strict';

  var table = document.querySelector('#offerRows, #wdRows');
  var products = Array.isArray(window.dispatchPriceProducts) ? window.dispatchPriceProducts : [];
  if (!table || !products.length) return;

  function normalize(value) {
    return String(value || '').toLocaleLowerCase('tr-TR').normalize('NFD')
      .replace(/[\u0300-\u036f]/g, '').replace(/ı/g, 'i')
      .replace(/[^a-z0-9]+/g, ' ').replace(/\b(\d+)\s+(lu|li)\b/g, '$1$2')
      .trim().replace(/\s+/g, ' ');
  }

  function articleFromValue(value) {
    var text = String(value || '').trim();
    var fromBarcode = text.match(/^86992348(\d{4})\d$/);
    if (fromBarcode) return fromBarcode[1];
    var direct = text.match(/^\s*(\d{4})(?=\D|$)/);
    return direct ? direct[1] : '';
  }

  function article(product) {
    return articleFromValue(product.article) || articleFromValue(product.name) || articleFromValue(product.barcode);
  }

  var catalog = products.map(function (product) {
    return {product: product, name: normalize(product.name), barcode: String(product.barcode || '').trim(), article: article(product)};
  });
  var style = document.createElement('style');
  style.textContent = '.document-product-options{position:fixed;z-index:10000;max-height:300px;overflow:auto;padding:5px;border:1px solid #cbd9cf;border-radius:12px;background:#fff;box-shadow:0 12px 30px rgba(7,27,30,.18)}' +
    '.document-product-options[hidden]{display:none!important}.document-product-option{display:block;width:100%;padding:9px 11px;border:0;border-radius:8px;background:#fff;color:#173f29;text-align:left;cursor:pointer}' +
    '.document-product-option:hover,.document-product-option[aria-selected="true"]{background:#eaf5ed}.document-product-option strong{display:block;font-size:13px;line-height:1.3}' +
    '.document-product-option small{display:block;margin-top:3px;color:#657367;font-size:11px}.document-product-warning{display:block;margin:7px 0;color:#9a5b13;font-size:11px;font-weight:800}';
  document.head.appendChild(style);

  var popup = document.createElement('div');
  popup.id = 'document-product-options';
  popup.className = 'document-product-options';
  popup.setAttribute('role', 'listbox');
  popup.hidden = true;
  document.body.appendChild(popup);
  var warning = document.createElement('small');
  warning.className = 'document-product-warning';
  warning.hidden = true;
  table.insertAdjacentElement('afterend', warning);
  var current = null;
  var matches = [];
  var selected = -1;

  function close() {
    popup.hidden = true;
    popup.replaceChildren();
    if (current) {
      current.setAttribute('aria-expanded', 'false');
      current.removeAttribute('aria-activedescendant');
    }
    current = null;
    matches = [];
    selected = -1;
  }

  function position() {
    if (!current || popup.hidden) return;
    var rect = current.getBoundingClientRect();
    if (rect.bottom < 0 || rect.top > innerHeight) { close(); return; }
    var width = Math.min(440, Math.max(280, rect.width), innerWidth - 16);
    popup.style.width = width + 'px';
    popup.style.left = Math.max(8, Math.min(rect.left, innerWidth - width - 8)) + 'px';
    var above = innerHeight - rect.bottom < 180 && rect.top > innerHeight - rect.bottom;
    popup.style.maxHeight = Math.min(300, Math.max(120, above ? rect.top - 12 : innerHeight - rect.bottom - 12)) + 'px';
    popup.style.top = above ? Math.max(8, rect.top - popup.offsetHeight - 4) + 'px' : rect.bottom + 4 + 'px';
  }

  function rank(entry, query, words) {
    if (entry.barcode === query || entry.article === query) return 1000;
    if (entry.name === query) return 900;
    var haystack = entry.name + ' ' + entry.barcode + ' ' + entry.article;
    var found = words.filter(function (word) { return haystack.includes(word); }).length;
    if (!found || (words.length > 2 && found < words.length - 1)) return 0;
    var score = found === words.length ? 500 : 100;
    if (entry.name.startsWith(query)) score += 90;
    words.forEach(function (word) {
      if (entry.name.split(' ').includes(word)) score += 12;
      else if (entry.name.includes(word)) score += 5;
    });
    return score;
  }

  function highlight() {
    Array.prototype.forEach.call(popup.children, function (option, index) {
      var active = index === selected;
      option.setAttribute('aria-selected', active ? 'true' : 'false');
      if (active) option.scrollIntoView({block: 'nearest'});
    });
    if (current) {
      if (selected >= 0) current.setAttribute('aria-activedescendant', 'document-product-option-' + selected);
      else current.removeAttribute('aria-activedescendant');
    }
  }

  function choose(index) {
    var entry = matches[index];
    if (!entry || !current) return;
    var input = current;
    var row = input.closest('tr');
    var name = row && row.querySelector('.product-name');
    var barcode = row && row.querySelector('.product-barcode');
    var type = row && row.querySelector('.product-type');
    if (!row || !name || !barcode) return;
    name.value = String(entry.product.name || '');
    barcode.value = entry.barcode;
    if (type && entry.product.product_type) type.value = String(entry.product.product_type || '');
    row.dataset.productId = String(Number(entry.product.id || 0));
    delete row.dataset.productChoiceRequired;
    warning.hidden = true;
    warning.textContent = '';
    name.dispatchEvent(new Event('input', {bubbles: true}));
    name.dispatchEvent(new CustomEvent('document:product-selected', {bubbles: true, detail: {product_id: Number(entry.product.id || 0)}}));
    input.focus();
    close();
  }

  function show(input) {
    var isBarcode = input.classList.contains('product-barcode');
    if (isBarcode) {
      var raw = String(input.value || '').trim();
      var row = input.closest('tr');
      var code = articleFromValue(raw);
      var exact = catalog.filter(function (entry) { return entry.barcode === raw; });
      matches = (exact.length ? exact : catalog.filter(function (entry) {
        return code !== '' && entry.article === code;
      })).slice(0, 12);
      if (!matches.length) {
        close();
        if (row) {
          row.dataset.productChoiceRequired = '1';
          delete row.dataset.productId;
          var nameInput = row.querySelector('.product-name');
          if (nameInput && nameInput.value === raw) nameInput.value = '';
        }
        warning.textContent = raw ? 'Bu barkod tanımlı ürün listesinde bulunamadı. Ürün adını seçin veya yazın.' : '';
        warning.hidden = !raw;
        return;
      }
      if (matches.length === 1) {
        current = input;
        warning.hidden = true;
        warning.textContent = '';
        choose(0);
        return;
      }
      if (row) {
        var selectedId = Number(row.dataset.productId || 0);
        var selectedEntry = selectedId > 0 ? matches.find(function (entry) {
          return Number(entry.product.id || 0) === selectedId;
        }) : null;
        var selectedName = String(row.querySelector('.product-name')?.value || '').trim();
        if (selectedEntry && String(selectedEntry.product.name || '').trim() === selectedName) {
          delete row.dataset.productChoiceRequired;
          warning.hidden = true;
          warning.textContent = '';
          close();
          return;
        }
        row.dataset.productChoiceRequired = '1';
        delete row.dataset.productId;
        var ambiguousName = row.querySelector('.product-name');
        if (ambiguousName && ambiguousName.value === raw) ambiguousName.value = '';
      }
      warning.textContent = 'Bu barkod ' + matches.length + ' üründe kayıtlı. 5\'li / 6\'lı gibi doğru ürünü seçin.';
      warning.hidden = false;
    } else {
      var query = normalize(input.value);
      if (query.length < 2) { close(); return; }
      var words = query.split(' ');
      matches = catalog.map(function (entry) { return {entry: entry, score: rank(entry, query, words)}; })
        .filter(function (item) { return item.score > 0; })
        .sort(function (a, b) { return b.score - a.score || a.entry.name.localeCompare(b.entry.name, 'tr'); })
        .slice(0, 8).map(function (item) { return item.entry; });
      if (!matches.length) { close(); return; }
    }
    if (current && current !== input) current.setAttribute('aria-expanded', 'false');
    current = input;
    current.setAttribute('role', 'combobox');
    current.setAttribute('aria-autocomplete', 'list');
    current.setAttribute('aria-controls', popup.id);
    current.setAttribute('aria-expanded', 'true');
    popup.replaceChildren();
    selected = -1;
    matches.forEach(function (entry, index) {
      var option = document.createElement('button');
      option.type = 'button';
      option.className = 'document-product-option';
      option.id = 'document-product-option-' + index;
      option.setAttribute('role', 'option');
      option.setAttribute('aria-selected', 'false');
      var title = document.createElement('strong');
      title.textContent = entry.product.name;
      var detail = document.createElement('small');
      detail.textContent = [entry.article ? 'Artikel: ' + entry.article : '', entry.barcode ? 'Barkod: ' + entry.barcode : '', entry.product.product_type ? String(entry.product.product_type) : ''].filter(Boolean).join(' · ');
      option.appendChild(title);
      if (detail.textContent) option.appendChild(detail);
      option.addEventListener('pointerdown', function (event) { event.preventDefault(); choose(index); });
      popup.appendChild(option);
    });
    popup.hidden = false;
    position();
  }

  table.querySelectorAll('.product-name').forEach(function (input) { input.removeAttribute('list'); });
  table.addEventListener('focusin', function (event) {
    if (event.target.classList.contains('product-name')) {
      event.target.removeAttribute('list');
      show(event.target);
    }
  });
  table.addEventListener('input', function (event) {
    if (event.target.classList.contains('product-name')) show(event.target);
    if (event.target.classList.contains('product-barcode')) {
      var raw = String(event.target.value || '').trim();
      if (raw.length >= 4) show(event.target);
    }
  });
  table.addEventListener('change', function (event) {
    if (event.target.classList.contains('product-barcode')) show(event.target);
  });
  table.addEventListener('document:barcode-ambiguous', function (event) {
    var row = event.target.closest('tr');
    var input = row && row.querySelector('.product-barcode');
    if (input) show(input);
  });
  table.addEventListener('document:barcode-not-found', function (event) {
    var row = event.target.closest('tr');
    var input = row && row.querySelector('.product-barcode');
    if (input) show(input);
  });
  table.addEventListener('keydown', function (event) {
    if (event.target.classList.contains('product-barcode') && event.key === 'Enter' && (event.target !== current || popup.hidden)) {
      event.preventDefault();
      event.stopPropagation();
      var barcodeRow = event.target.closest('tr');
      if (barcodeRow && barcodeRow.dataset.productChoiceRequired === '1') {
        show(event.target);
      } else if (barcodeRow) {
        var quantityInput = barcodeRow.querySelector('.qty');
        if (quantityInput) quantityInput.focus();
      }
      return;
    }
    if (event.target !== current || popup.hidden) return;
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      event.preventDefault();
      selected = (selected + (event.key === 'ArrowDown' ? 1 : matches.length - 1)) % matches.length;
      highlight();
    } else if (event.key === 'Enter') {
      event.preventDefault();
      event.stopPropagation();
      if (selected >= 0) {
        choose(selected);
      } else if (matches.length > 1) {
        selected = 0;
        highlight();
        warning.textContent = 'Aynı barkodda birden fazla ürün var. Doğru ürünü seç; ok tuşlarıyla değiştirip Enter ile onaylayabilirsin.';
        warning.hidden = false;
      }
    } else if (event.key === 'Escape') {
      event.preventDefault();
      close();
    }
  });
  document.addEventListener('pointerdown', function (event) {
    if (current && event.target !== current && !popup.contains(event.target)) close();
  });
  table.addEventListener('focusout', function (event) {
    if (event.target === current) setTimeout(function () {
      if (current && document.activeElement !== current && !popup.contains(document.activeElement)) close();
    }, 0);
  });
  window.addEventListener('scroll', position, true);
  window.addEventListener('resize', position);
})();
