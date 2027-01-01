/*
 * OxyFit operations modules: inventory and retail, equipment and maintenance, the data
 * export centre, the messaging consent register and the member's message preferences.
 * Registers sections through window.oxyfitEnterpriseApi (assets/enterprise.js).
 */
(function () {
  'use strict';

  var API = null;
  var H = null;
  var CURRENCY = 'INR';
  var pendingActions = [], pendingForms = [];
  function ACTION(name, fn) { pendingActions.push([name, fn]); }
  function FORM(name, fn) { pendingForms.push([name, fn]); }

  var CATEGORIES = [['supplement', 'Supplement'], ['merchandise', 'Merchandise'], ['accessory', 'Accessory'], ['beverage', 'Beverage'], ['equipment_part', 'Equipment part'], ['other', 'Other']];
  var UNITS = ['pcs', 'box', 'pack', 'bottle', 'kg', 'g', 'l', 'ml', 'set', 'pair'];
  var PAY_METHODS = ['Cash', 'UPI', 'Card', 'Bank Transfer'];
  var CONDITIONS = [['excellent', 'Excellent'], ['good', 'Good'], ['fair', 'Fair'], ['needs_repair', 'Needs repair'], ['out_of_service', 'Out of service']];
  var ITEM_ROWS = 6;

  function opts(pairs, withBlank) {
    var list = pairs.map(function (p) { return Array.isArray(p) ? { value: p[0], label: p[1] } : { value: p, label: p }; });
    return withBlank ? [{ value: '', label: withBlank }].concat(list) : list;
  }
  function btn(label, action, data, cls, icon) {
    var attrs = Object.keys(data || {}).map(function (k) { return ' data-' + k + '="' + H.esc(data[k]) + '"'; }).join('');
    return '<button type="button" class="oxy-btn ' + (cls || 'oxy-btn-secondary') + ' oxy-btn-sm" data-ent-action="' + action + '"' + attrs + '>' + (icon ? '<span class="material-symbols-outlined">' + icon + '</span>' : '') + H.esc(label) + '</button>';
  }
  function tabs(active, list, action) {
    return '<div class="oxy-row-actions flex-wrap mb-3" role="tablist">' + list.map(function (t) {
      return '<button type="button" role="tab" aria-selected="' + (t[0] === active) + '" class="oxy-btn oxy-btn-sm ' + (t[0] === active ? 'oxy-btn-primary' : 'oxy-btn-secondary') + '" data-ent-action="' + action + '" data-tab="' + t[0] + '">' + H.esc(t[1]) + '</button>';
    }).join('') + '</div>';
  }
  function pager(total, page, limit, action) {
    var pages = Math.max(1, Math.ceil(total / (limit || 25)));
    return '<div class="oxy-pager"><span>' + total + ' records</span><span class="oxy-row-actions">' +
      '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="' + action + '" data-page="' + (page - 1) + '"' + (page <= 1 ? ' disabled' : '') + '>Previous</button>' +
      '<span>Page ' + page + ' / ' + pages + '</span>' +
      '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="' + action + '" data-page="' + (page + 1) + '"' + (page >= pages ? ' disabled' : '') + '>Next</button></span></div>';
  }
  function defaultBranch() { return H.activeBranchFilter() || ''; }
  function branchSelect(name, value, label) {
    return H.field(label || 'Branch', H.selectHtml(name, H.branchOptions('', { all: false }), value || defaultBranch()));
  }

  /* =====================================================================
   * Inventory & retail
   * ===================================================================== */
  var INV = { tab: 'products', q: '', category: '', lowStock: '', page: 1, products: [] };
  function invCan(action) { return API.isRoot() || API.isAdmin() || API.can('inventory', action); }

  async function loadProducts() {
    var res = await API.api('/inventory/products' + H.qs({ branchId: defaultBranch(), status: 'active' }));
    INV.products = res.products || [];
    return res;
  }
  function productOptions(blank) {
    return [{ value: '', label: blank || 'Choose product' }].concat(INV.products.map(function (p) {
      return { value: p.id, label: p.name + ' (' + p.sku + ') · ' + H.fmtMoney(p.salePrice, CURRENCY) + ' · stock ' + p.stockQty };
    }));
  }
  function itemRowsHtml(withCost) {
    var rows = '';
    for (var i = 0; i < ITEM_ROWS; i++) {
      rows += '<div class="oxy-form-grid">' +
        H.field(i === 0 ? 'Product' : '', H.selectHtml('productId_' + i, productOptions(i === 0 ? 'Choose product' : 'Add another product (optional)'), '')) +
        H.field(i === 0 ? 'Quantity' : '', H.inputHtml('quantity_' + i, '', { type: 'number', min: 0, step: '0.001' })) +
        (withCost ? H.field(i === 0 ? 'Unit cost' : '', H.inputHtml('unitCost_' + i, '', { type: 'number', min: 0, step: '0.01' })) + H.field(i === 0 ? 'GST %' : '', H.inputHtml('taxRate_' + i, '', { type: 'number', min: 0, max: 28, step: '0.01' })) : '') +
        '</div>';
    }
    return '<h4 class="oxy-card-title mt-3">Items</h4>' + rows;
  }
  function collectItems(vals, withCost) {
    var items = [];
    for (var i = 0; i < ITEM_ROWS; i++) {
      if (!vals['productId_' + i]) continue;
      var it = { productId: vals['productId_' + i], quantity: vals['quantity_' + i] };
      if (withCost) { it.unitCost = vals['unitCost_' + i]; if (vals['taxRate_' + i] !== '') it.taxRate = vals['taxRate_' + i]; }
      items.push(it);
    }
    if (!items.length) throw new Error('Add at least one product.');
    return items;
  }

  async function renderInventory() {
    var sum = (await API.api('/inventory/summary' + H.qs({ branchId: defaultBranch() }))).summary || {};
    var html = H.pageHeader('Inventory & Retail', 'Products, supplements and merchandise with per-branch stock. Every stock change is recorded as a movement; sales and purchases are voided or cancelled, never deleted.',
      (invCan('create') ? btn('New Sale', 'invSale', {}, 'oxy-btn-primary', 'point_of_sale') : '') +
      (invCan('create') ? btn('New Product', 'invProductNew', {}, '', 'add') : '') +
      (invCan('edit') ? btn('Record Purchase', 'invPurchase', {}, '', 'local_shipping') + btn('Transfer Stock', 'invTransfer', {}, '', 'swap_horiz') : '') +
      btn('Refresh', 'refresh', {}, '', 'refresh'));
    html += H.card('', H.metricGrid([
      { label: 'Active Products', value: sum.activeProducts },
      { label: 'Stock Value (cost)', value: H.fmtMoney(sum.stockValue, CURRENCY) },
      { label: 'Low Stock Items', value: sum.lowStockCount },
      { label: 'Sales This Month', value: sum.salesThisMonth },
      { label: 'Retail Revenue This Month', value: H.fmtMoney(sum.salesRevenueThisMonth, CURRENCY) },
      { label: 'Gross Margin This Month', value: H.fmtMoney(sum.grossMarginThisMonth, CURRENCY) }
    ]));
    html += tabs(INV.tab, [['products', 'Products & Stock'], ['sales', 'Sales'], ['purchases', 'Purchases'], ['transfers', 'Transfers'], ['movements', 'Stock Movements']], 'invTab');
    if (INV.tab === 'products') html += await invProductsHtml();
    else if (INV.tab === 'movements') html += await invMovementsHtml();
    else html += await invDocsHtml(INV.tab);
    return html;
  }

  async function invProductsHtml() {
    var res = await API.api('/inventory/products' + H.qs({ branchId: defaultBranch(), q: INV.q, category: INV.category, lowStock: INV.lowStock }));
    var rows = res.products || [];
    var limit = 25, start = (INV.page - 1) * limit;
    var html = H.card('', '<form data-ent-form="invFilter" class="oxy-form-grid">' +
      H.field('Search', H.inputHtml('q', INV.q, { placeholder: 'Name, SKU or HSN' })) +
      H.field('Category', H.selectHtml('category', opts(CATEGORIES, 'All categories'), INV.category)) +
      '<div class="flex items-end">' + H.checkboxHtml('lowStock', !!INV.lowStock, 'Low stock only') + '</div>' +
      '<div class="oxy-row-actions"><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Apply</button></div></form>');
    var body = H.tableHtml(['Product', 'Category', 'Sale Price', 'Cost', 'GST', 'In Stock', 'Reorder At', 'Stock Value', ''], rows.slice(start, start + limit).map(function (p) {
      return [
        '<div class="font-semibold">' + H.esc(p.name) + '</div><div class="text-[10px] text-slate-500 font-mono">' + H.esc(p.sku) + (p.hsnCode ? ' · HSN ' + H.esc(p.hsnCode) : '') + '</div>',
        H.esc(H.prettyLabel(p.category)),
        H.esc(H.fmtMoney(p.salePrice, CURRENCY)),
        H.esc(H.fmtMoney(p.costPrice, CURRENCY)),
        H.esc(Number(p.taxRate) + '%'),
        '<span class="font-mono">' + H.esc(p.stockQty + ' ' + p.unit) + '</span>' + (p.isLow ? ' ' + H.badge('Low', 'red') : ''),
        H.esc(p.reorderLevel),
        H.esc(H.fmtMoney(p.stockValue, CURRENCY)),
        '<div class="oxy-row-actions">' + btn('Stock', 'invStock', { id: p.id }) + (invCan('edit') ? btn('Edit', 'invProductEdit', { id: p.id }) + btn('Adjust', 'invAdjust', { id: p.id }) : '') + '</div>'
      ];
    }), { empty: 'No products yet. Add your first product to start tracking stock.' });
    return html + H.card('Products (' + rows.length + ')', body + pager(rows.length, INV.page, limit, 'invPage'));
  }

  async function invDocsHtml(kind) {
    var res = await API.api('/inventory/' + kind + H.qs({ branchId: defaultBranch(), page: INV.page, limit: 25 }));
    var rows = res[kind] || [];
    var cols, map;
    if (kind === 'sales') {
      cols = ['Sale', 'Date', 'Customer', 'Payment', 'Total', 'Status', ''];
      map = function (s) {
        return [H.esc(s.saleNo), H.esc(H.fmtDate(s.createdAt)), H.esc(s.customerName || 'Walk-in'), H.esc(s.paymentMethod), H.esc(H.fmtMoney(s.total, CURRENCY)), H.statusBadge(s.status),
          '<div class="oxy-row-actions">' + btn('View', 'invSaleView', { id: s.id }) + (s.status === 'completed' && invCan('manage') ? btn('Void', 'invSaleVoid', { id: s.id }, 'oxy-btn-danger') : '') + '</div>'];
      };
    } else if (kind === 'purchases') {
      cols = ['Purchase', 'Date', 'Supplier', 'Invoice Ref', 'Total', 'Status', ''];
      map = function (p) {
        return [H.esc(p.purchaseNo), H.esc(H.fmtDate(p.purchaseDate, false)), H.esc(p.vendorName || '—'), H.esc(p.supplierInvoiceRef || '—'), H.esc(H.fmtMoney(p.total, CURRENCY)), H.statusBadge(p.status),
          '<div class="oxy-row-actions">' + btn('View', 'invPurchaseView', { id: p.id }) + (p.status === 'received' && invCan('manage') ? btn('Cancel', 'invPurchaseCancel', { id: p.id }, 'oxy-btn-danger') : '') + '</div>'];
      };
    } else {
      cols = ['Transfer', 'Date', 'From', 'To', 'Items', 'Status'];
      map = function (t) {
        var items = []; try { items = JSON.parse(t.itemsJson || '[]'); } catch (e) {}
        return [H.esc(t.transferNo), H.esc(H.fmtDate(t.createdAt)), H.esc(t.fromBranchId), H.esc(t.toBranchId), H.esc(items.map(function (i) { return (i.name || i.productId) + ' × ' + i.quantity; }).join(', ')), H.statusBadge(t.status)];
      };
    }
    return H.card(H.prettyLabel(kind) + ' (' + (res.total || 0) + ')', H.tableHtml(cols, rows.map(map), { empty: 'Nothing recorded yet.' }) + pager(res.total || 0, INV.page, 25, 'invPage'));
  }

  async function invMovementsHtml() {
    var res = await API.api('/inventory/movements' + H.qs({ branchId: defaultBranch(), page: INV.page, limit: 50 }));
    return H.card('Stock movements (' + (res.total || 0) + ')', H.tableHtml(['When', 'Product', 'Branch', 'Type', 'Change', 'Balance', 'Reference', 'By', 'Note'], (res.movements || []).map(function (m) {
      var q = Number(m.quantity);
      return [H.esc(H.fmtDate(m.createdAt)), H.esc(m.productName || m.productId) + '<div class="text-[10px] text-slate-500 font-mono">' + H.esc(m.sku || '') + '</div>', H.esc(m.branchId), H.esc(H.prettyLabel(m.movementType)),
        '<span class="font-mono ' + (q < 0 ? 'text-red-700' : 'text-green-700') + '">' + (q > 0 ? '+' : '') + H.esc(q) + '</span>', '<span class="font-mono">' + H.esc(m.balanceAfter) + '</span>',
        H.esc((m.referenceType || '') + (m.referenceId ? ' ' + m.referenceId.slice(0, 12) : '')), H.esc(m.actorName || ''), H.esc(m.note || '')];
    }), { empty: 'No stock movements yet.' }) + pager(res.total || 0, INV.page, 50, 'invPage'));
  }

  function productForm(p) {
    var isNew = !p;
    p = p || {};
    return '<div class="oxy-form-grid">' +
      H.field('Name', H.inputHtml('name', p.name || '', { required: true, maxlength: 190 })) +
      H.field('SKU', H.inputHtml('sku', p.sku || '', { placeholder: 'Leave blank to generate' })) +
      H.field('Category', H.selectHtml('category', opts(CATEGORIES), p.category || 'supplement')) +
      H.field('Unit', H.selectHtml('unit', opts(UNITS), p.unit || 'pcs')) +
      H.field('Sale price (before GST)', H.inputHtml('salePrice', p.salePrice != null ? p.salePrice : '', { type: 'number', min: 0, step: '0.01', required: true })) +
      H.field('Cost price', H.inputHtml('costPrice', p.costPrice != null ? p.costPrice : '', { type: 'number', min: 0, step: '0.01' })) +
      H.field('GST %', H.inputHtml('taxRate', p.taxRate != null ? p.taxRate : 18, { type: 'number', min: 0, max: 28, step: '0.01' })) +
      H.field('HSN code', H.inputHtml('hsnCode', p.hsnCode || '', { maxlength: 12 })) +
      H.field('Reorder level', H.inputHtml('reorderLevel', p.reorderLevel != null ? p.reorderLevel : 5, { type: 'number', min: 0, step: '0.001' })) +
      (isNew ? H.field('Opening stock', H.inputHtml('openingStock', 0, { type: 'number', min: 0, step: '0.001' })) + branchSelect('branchId', '', 'Opening stock branch')
        : H.field('Status', H.selectHtml('status', opts([['active', 'Active'], ['inactive', 'Inactive']]), p.status || 'active'))) +
      H.field('Description', H.textareaHtml('description', p.description || '', { rows: 2 })) +
      '</div>';
  }

  ACTION('invTab', function (ds) { INV.tab = ds.tab; INV.page = 1; return API.loadSection('inventory'); });
  ACTION('invPage', function (ds) { INV.page = Math.max(1, parseInt(ds.page, 10) || 1); return API.loadSection('inventory'); });
  FORM('invFilter', function (form) {
    var v = H.formValues(form);
    INV.q = v.q || ''; INV.category = v.category || ''; INV.lowStock = v.lowStock ? '1' : ''; INV.page = 1;
    return API.loadSection('inventory');
  });
  ACTION('invProductNew', function () {
    API.openModal({ title: 'New product', wide: true, html: productForm(null), submitText: 'Create product', onSubmit: function (vals) {
      return API.api('/inventory/products', { method: 'POST', body: vals }).then(function (r) { API.notify('Product ' + r.product.sku + ' created.'); return API.loadSection('inventory'); });
    } });
  });
  ACTION('invProductEdit', async function (ds) {
    var res = await API.api('/inventory/products/' + encodeURIComponent(ds.id));
    API.openModal({ title: 'Edit ' + res.product.name, wide: true, html: productForm(res.product), submitText: 'Save', onSubmit: function (vals) {
      return API.api('/inventory/products/' + encodeURIComponent(ds.id), { method: 'PUT', body: vals }).then(function () { API.notify('Product updated.'); return API.loadSection('inventory'); });
    } });
  });
  ACTION('invStock', async function (ds) {
    var res = await API.api('/inventory/products/' + encodeURIComponent(ds.id));
    var mv = await API.api('/inventory/movements' + H.qs({ productId: ds.id, limit: 20 }));
    API.openModal({ title: res.product.name + ' · stock', wide: true, hideSubmit: true, cancelText: 'Close',
      html: H.tableHtml(['Branch', 'In stock'], (res.stock || []).map(function (s) { return [H.esc(s.branchId), '<span class="font-mono">' + H.esc(s.quantity + ' ' + res.product.unit) + '</span>']; }), { empty: 'No stock held at any branch.' }) +
        '<h4 class="oxy-card-title mt-3">Recent movements</h4>' + H.tableHtml(['When', 'Branch', 'Type', 'Change', 'Balance', 'Note'], (mv.movements || []).map(function (m) {
          return [H.esc(H.fmtDate(m.createdAt)), H.esc(m.branchId), H.esc(H.prettyLabel(m.movementType)), H.esc(m.quantity), H.esc(m.balanceAfter), H.esc(m.note || '')];
        }), { empty: 'No movements.' }) });
  });
  ACTION('invAdjust', async function (ds) {
    var res = await API.api('/inventory/products/' + encodeURIComponent(ds.id));
    API.openModal({ title: 'Adjust stock · ' + res.product.name, subtitle: 'Use a stock count to set the exact quantity you counted. Every adjustment needs a reason and is logged.',
      html: '<div class="oxy-form-grid">' + branchSelect('branchId') +
        H.field('Type', H.selectHtml('type', opts([['count', 'Stock count (set exact quantity)'], ['adjustment', 'Adjustment (+ or −)'], ['damage', 'Damaged / expired (removes stock)'], ['opening', 'Opening stock (adds stock)']]), 'count')) +
        H.field('Counted quantity (stock count)', H.inputHtml('countedQty', '', { type: 'number', min: 0, step: '0.001' })) +
        H.field('Quantity (other types)', H.inputHtml('quantity', '', { type: 'number', step: '0.001' })) +
        H.field('Reason', H.inputHtml('reason', '', { required: true, maxlength: 300 })) + '</div>',
      submitText: 'Record adjustment', onSubmit: function (vals) {
        vals.productId = ds.id;
        return API.api('/inventory/adjustments', { method: 'POST', body: vals }).then(function (r) { API.notify('Stock is now ' + r.balance + '.'); return API.loadSection('inventory'); });
      } });
  });
  ACTION('invSale', async function () {
    await loadProducts();
    API.openModal({ title: 'New retail sale', subtitle: 'Prices come from the product catalogue. GST is added per product.', wide: true,
      html: '<div class="oxy-form-grid">' + branchSelect('branchId') +
        H.field('Payment method', H.selectHtml('paymentMethod', opts(PAY_METHODS), 'Cash')) +
        H.field('Customer name', H.inputHtml('customerName', '', { placeholder: 'Walk-in customer' })) +
        H.field('Member ID (optional)', H.inputHtml('studentId', '')) +
        H.field('Coupon code', H.inputHtml('couponCode', '', { placeholder: 'Optional' })) +
        H.field('Discount (when no coupon)', H.inputHtml('discount', '', { type: 'number', min: 0, step: '0.01' })) + '</div>' + itemRowsHtml(false),
      submitText: 'Complete sale', onSubmit: function (vals) {
        var body = { branchId: vals.branchId, paymentMethod: vals.paymentMethod, customerName: vals.customerName, studentId: vals.studentId, couponCode: (vals.couponCode || '').toUpperCase(), discount: vals.couponCode ? 0 : vals.discount, items: collectItems(vals, false) };
        return API.api('/inventory/sales', { method: 'POST', body: body }).then(function (r) { API.notify('Sale ' + r.sale.saleNo + ' recorded · ' + H.fmtMoney(r.sale.total, CURRENCY)); INV.tab = 'sales'; return API.loadSection('inventory'); });
      } });
  });
  ACTION('invPurchase', async function () {
    await loadProducts();
    API.openModal({ title: 'Record stock purchase', subtitle: 'Adds stock and, unless unticked, records the supplier bill as an expense.', wide: true,
      html: '<div class="oxy-form-grid">' + branchSelect('branchId') +
        H.field('Supplier name', H.inputHtml('vendorName', '', { required: true })) +
        H.field('Purchase date', H.inputHtml('purchaseDate', new Date().toISOString().slice(0, 10), { type: 'date' })) +
        H.field('Supplier invoice ref', H.inputHtml('supplierInvoiceRef', '')) +
        '<div class="flex items-end">' + H.checkboxHtml('recordExpense', true, 'Record as an expense') + '</div></div>' + itemRowsHtml(true),
      submitText: 'Record purchase', onSubmit: function (vals) {
        var body = { branchId: vals.branchId, vendorName: vals.vendorName, purchaseDate: vals.purchaseDate, supplierInvoiceRef: vals.supplierInvoiceRef, recordExpense: !!vals.recordExpense, items: collectItems(vals, true) };
        return API.api('/inventory/purchases', { method: 'POST', body: body }).then(function (r) { API.notify('Purchase ' + r.purchase.purchaseNo + ' recorded.'); INV.tab = 'purchases'; return API.loadSection('inventory'); });
      } });
  });
  ACTION('invTransfer', async function () {
    await loadProducts();
    API.openModal({ title: 'Transfer stock between branches', wide: true,
      html: '<div class="oxy-form-grid">' + branchSelect('fromBranchId', '', 'From branch') + H.field('To branch', H.selectHtml('toBranchId', H.branchOptions('', { all: false }), '')) +
        H.field('Note', H.inputHtml('note', '')) + '</div>' + itemRowsHtml(false),
      submitText: 'Transfer', onSubmit: function (vals) {
        return API.api('/inventory/transfers', { method: 'POST', body: { fromBranchId: vals.fromBranchId, toBranchId: vals.toBranchId, note: vals.note, items: collectItems(vals, false) } })
          .then(function (r) { API.notify('Transfer ' + r.transfer.transferNo + ' completed.'); INV.tab = 'transfers'; return API.loadSection('inventory'); });
      } });
  });
  function docItemsTable(items) {
    return H.tableHtml(['Product', 'Qty', 'Unit price', 'GST %', 'Line total (incl. GST)'], (items || []).map(function (i) {
      return [H.esc(i.productName || i.productId), H.esc(i.quantity), H.esc(H.fmtMoney(i.unitPrice != null ? i.unitPrice : i.unitCost, CURRENCY)), H.esc(Number(i.taxRate) + '%'), H.esc(H.fmtMoney(i.lineTotal, CURRENCY))];
    }));
  }
  ACTION('invSaleView', async function (ds) {
    var s = (await API.api('/inventory/sales/' + encodeURIComponent(ds.id))).sale;
    API.openModal({ title: 'Sale ' + s.saleNo, wide: true, hideSubmit: true, cancelText: 'Close',
      html: H.detailList([['Date', H.fmtDate(s.createdAt)], ['Branch', s.branchId], ['Customer', s.customerName || 'Walk-in'], ['Payment', s.paymentMethod], ['Subtotal', H.fmtMoney(s.subtotal, CURRENCY)], ['Discount', H.fmtMoney(s.discount, CURRENCY)], ['GST', H.fmtMoney(s.taxAmount, CURRENCY)], ['Total', H.fmtMoney(s.total, CURRENCY)], ['Status', H.prettyLabel(s.status) + (s.voidReason ? ' · ' + s.voidReason : '')], ['Sold by', s.createdByName || '']]) + docItemsTable(s.items) });
  });
  ACTION('invPurchaseView', async function (ds) {
    var p = (await API.api('/inventory/purchases/' + encodeURIComponent(ds.id))).purchase;
    API.openModal({ title: 'Purchase ' + p.purchaseNo, wide: true, hideSubmit: true, cancelText: 'Close',
      html: H.detailList([['Date', H.fmtDate(p.purchaseDate, false)], ['Branch', p.branchId], ['Supplier', p.vendorName || '—'], ['Supplier invoice', p.supplierInvoiceRef || '—'], ['Subtotal', H.fmtMoney(p.subtotal, CURRENCY)], ['GST', H.fmtMoney(p.taxAmount, CURRENCY)], ['Total', H.fmtMoney(p.total, CURRENCY)], ['Status', H.prettyLabel(p.status)]]) + docItemsTable(p.items) });
  });
  function reasonModal(title, message, url, done) {
    API.openModal({ title: title, subtitle: message, html: H.field('Reason', H.inputHtml('reason', '', { required: true, maxlength: 300 })), submitText: title, onSubmit: function (vals) {
      return API.api(url, { method: 'POST', body: { reason: vals.reason } }).then(function () { API.notify(done); return API.loadSection(API.state.currentSection); });
    } });
  }
  ACTION('invSaleVoid', function (ds) { reasonModal('Void sale', 'Stock is returned and the revenue is reversed in the ledger. The sale record is kept.', '/inventory/sales/' + encodeURIComponent(ds.id) + '/void', 'Sale voided.'); });
  ACTION('invPurchaseCancel', function (ds) { reasonModal('Cancel purchase', 'Removes the purchased stock. Not possible if that stock has already been sold or moved.', '/inventory/purchases/' + encodeURIComponent(ds.id) + '/cancel', 'Purchase cancelled.'); });

  /* =====================================================================
   * Equipment & maintenance
   * ===================================================================== */
  var EQ = { due: '', category: '', status: 'active' };
  function eqCan(action) { return API.isRoot() || API.isAdmin() || API.can('equipment', action); }
  var MAINT_TONE = { overdue: 'red', due_soon: 'amber', scheduled: 'green', none: 'slate' };

  async function renderEquipment() {
    var res = await API.api('/equipment' + H.qs({ branchId: defaultBranch(), due: EQ.due, status: EQ.status }));
    var rows = res.equipment || [];
    var html = H.pageHeader('Equipment & Maintenance', 'Gym equipment register with maintenance schedules, service history and branch allocation. Retired equipment is kept for the record.',
      (eqCan('create') ? btn('Add Equipment', 'eqNew', {}, 'oxy-btn-primary', 'add') : '') + btn('Refresh', 'refresh', {}, '', 'refresh'));
    html += H.card('', '<form data-ent-form="eqFilter" class="oxy-form-grid">' +
      H.field('Status', H.selectHtml('status', opts([['active', 'In use'], ['retired', 'Retired'], ['', 'All']]), EQ.status)) +
      '<div class="flex items-end">' + H.checkboxHtml('due', !!EQ.due, 'Maintenance due within 7 days or overdue') + '</div>' +
      '<div class="oxy-row-actions"><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Apply</button></div></form>');
    html += H.card('Equipment (' + rows.length + ')', H.tableHtml(['Asset', 'Category', 'Branch / Location', 'Condition', 'Next Maintenance', 'Warranty', ''], rows.map(function (e) {
      return [
        '<div class="font-semibold">' + H.esc(e.name) + '</div><div class="text-[10px] text-slate-500 font-mono">' + H.esc(e.assetCode || '') + (e.serialNo ? ' · S/N ' + H.esc(e.serialNo) : '') + '</div>',
        H.esc(e.category || '—'),
        H.esc(e.branchId || '') + (e.location ? '<div class="text-[10px] text-slate-500">' + H.esc(e.location) + '</div>' : ''),
        H.statusBadge(e.conditionStatus || 'good'),
        e.nextMaintenanceAt ? H.esc(H.fmtDate(e.nextMaintenanceAt, false)) + ' ' + H.badge(H.prettyLabel(e.maintenanceState), MAINT_TONE[e.maintenanceState] || 'slate') : H.esc('Not scheduled'),
        H.esc(e.warrantyUntil ? H.fmtDate(e.warrantyUntil, false) : '—'),
        '<div class="oxy-row-actions">' + btn('History', 'eqHistory', { id: e.id }) +
          (e.status !== 'retired' && eqCan('edit') ? btn('Edit', 'eqEdit', { id: e.id }) + btn('Schedule Service', 'eqMaint', { id: e.id }) + btn('Move', 'eqAllocate', { id: e.id }) : '') +
          (e.status !== 'retired' && eqCan('manage') ? btn('Retire', 'eqRetire', { id: e.id }, 'oxy-btn-danger') : '') + '</div>'
      ];
    }), { empty: 'No equipment registered yet.' }));
    return html;
  }
  function equipmentForm(e) {
    e = e || {};
    return '<div class="oxy-form-grid">' +
      H.field('Name', H.inputHtml('name', e.name || '', { required: true })) +
      H.field('Category', H.inputHtml('category', e.category || '', { placeholder: 'e.g. Cardio, Strength' })) +
      (e.id ? '' : branchSelect('branchId', e.branchId)) +
      H.field('Location in branch', H.inputHtml('location', e.location || '')) +
      H.field('Serial number', H.inputHtml('serialNo', e.serialNo || '')) +
      H.field('Condition', H.selectHtml('conditionStatus', opts(CONDITIONS), e.conditionStatus || 'good')) +
      H.field('Purchase date', H.inputHtml('purchaseDate', e.purchaseDate || '', { type: 'date' })) +
      H.field('Purchase cost', H.inputHtml('purchaseCost', e.purchaseCost || '', { type: 'number', min: 0, step: '0.01' })) +
      H.field('Warranty until', H.inputHtml('warrantyUntil', e.warrantyUntil || '', { type: 'date' })) +
      H.field('Service every (days)', H.inputHtml('maintenanceIntervalDays', e.maintenanceIntervalDays || '', { type: 'number', min: 0, max: 3650 })) +
      H.field('Notes', H.textareaHtml('notes', e.notes || '', { rows: 2 })) + '</div>';
  }
  ACTION('eqNew', function () {
    API.openModal({ title: 'Add equipment', wide: true, html: equipmentForm(null), submitText: 'Add', onSubmit: function (vals) {
      return API.api('/equipment', { method: 'POST', body: vals }).then(function (r) { API.notify('Equipment ' + r.equipment.assetCode + ' added.'); return API.loadSection('equipment'); });
    } });
  });
  ACTION('eqEdit', async function (ds) {
    var e = (await API.api('/equipment/' + encodeURIComponent(ds.id))).equipment;
    API.openModal({ title: 'Edit ' + e.name, wide: true, html: equipmentForm(e), submitText: 'Save', onSubmit: function (vals) {
      return API.api('/equipment/' + encodeURIComponent(ds.id), { method: 'PUT', body: vals }).then(function () { API.notify('Equipment updated.'); return API.loadSection('equipment'); });
    } });
  });
  ACTION('eqMaint', function (ds) {
    API.openModal({ title: 'Schedule maintenance', html: '<div class="oxy-form-grid">' +
      H.field('Type', H.selectHtml('maintenanceType', opts([['preventive', 'Preventive service'], ['repair', 'Repair'], ['inspection', 'Inspection']]), 'preventive')) +
      H.field('Date', H.inputHtml('scheduledFor', new Date().toISOString().slice(0, 10), { type: 'date', required: true })) +
      H.field('Notes', H.inputHtml('notes', '')) + '</div>', submitText: 'Schedule', onSubmit: function (vals) {
      return API.api('/equipment/' + encodeURIComponent(ds.id) + '/maintenance', { method: 'POST', body: vals }).then(function () { API.notify('Maintenance scheduled.'); return API.loadSection('equipment'); });
    } });
  });
  ACTION('eqAllocate', function (ds) {
    API.openModal({ title: 'Move equipment', subtitle: 'Moves are kept in the allocation history.', html: '<div class="oxy-form-grid">' +
      H.field('To branch', H.selectHtml('toBranchId', H.branchOptions('', { all: false }), defaultBranch())) +
      H.field('Location', H.inputHtml('toLocation', '')) + H.field('Reason', H.inputHtml('note', '')) + '</div>', submitText: 'Move', onSubmit: function (vals) {
      return API.api('/equipment/' + encodeURIComponent(ds.id) + '/allocate', { method: 'POST', body: vals }).then(function () { API.notify('Equipment moved.'); return API.loadSection('equipment'); });
    } });
  });
  ACTION('eqRetire', function (ds) { reasonModal('Retire equipment', 'The asset stays in the register with its history but leaves active use.', '/equipment/' + encodeURIComponent(ds.id) + '/retire', 'Equipment retired.'); });
  ACTION('eqHistory', async function (ds) {
    var res = await API.api('/equipment/' + encodeURIComponent(ds.id));
    var e = res.equipment;
    var wrap = API.openModal({ title: e.name + ' · history', wide: true, hideSubmit: true, cancelText: 'Close',
      html: H.detailList([['Asset code', e.assetCode], ['Branch', e.branchId], ['Condition', H.prettyLabel(e.conditionStatus || '')], ['Last service', e.lastMaintenanceAt ? H.fmtDate(e.lastMaintenanceAt, false) : '—'], ['Next service', e.nextMaintenanceAt ? H.fmtDate(e.nextMaintenanceAt, false) : '—']]) +
        '<h4 class="oxy-card-title mt-3">Maintenance</h4>' + H.tableHtml(['Scheduled', 'Type', 'Status', 'Completed', 'Cost', 'By', ''], (res.maintenance || []).map(function (m) {
          return [H.esc(H.fmtDate(m.scheduledFor, false)), H.esc(H.prettyLabel(m.maintenanceType)), H.statusBadge(m.status), H.esc(m.completedAt ? H.fmtDate(m.completedAt, false) : '—'), H.esc(m.cost ? H.fmtMoney(m.cost, CURRENCY) : '—'), H.esc(m.performedBy || ''),
            m.status === 'scheduled' && eqCan('edit') ? '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-complete="' + H.esc(m.id) + '">Complete</button>' : ''];
        }), { empty: 'No maintenance recorded.' }) +
        '<h4 class="oxy-card-title mt-3">Moves</h4>' + H.tableHtml(['When', 'From', 'To', 'Reason'], (res.allocations || []).map(function (a) {
          return [H.esc(H.fmtDate(a.createdAt)), H.esc((a.fromBranchId || '') + (a.fromLocation ? ' · ' + a.fromLocation : '')), H.esc((a.toBranchId || '') + (a.toLocation ? ' · ' + a.toLocation : '')), H.esc(a.note || '')];
        }), { empty: 'Never moved.' }) });
    wrap.addEventListener('click', function (ev) {
      var b = ev.target.closest('[data-complete]');
      if (!b) return;
      var mid = b.getAttribute('data-complete');
      API.closeModal();
      API.openModal({ title: 'Complete maintenance', html: '<div class="oxy-form-grid">' +
        H.field('Performed by', H.inputHtml('performedBy', '')) + H.field('Cost', H.inputHtml('cost', '', { type: 'number', min: 0, step: '0.01' })) +
        H.field('Condition after service', H.selectHtml('conditionStatus', opts(CONDITIONS), 'good')) +
        '<div class="flex items-end">' + H.checkboxHtml('recordExpense', true, 'Record the cost as an expense') + '</div>' +
        H.field('Notes', H.inputHtml('notes', '')) + '</div>', submitText: 'Mark complete', onSubmit: function (vals) {
        vals.recordExpense = !!vals.recordExpense;
        return API.api('/equipment/maintenance/' + encodeURIComponent(mid) + '/complete', { method: 'POST', body: vals }).then(function () { API.notify('Maintenance completed.'); return API.loadSection('equipment'); });
      } });
    });
  });
  FORM('eqFilter', function (form) {
    var v = H.formValues(form);
    EQ.status = v.status || ''; EQ.due = v.due ? '1' : '';
    return API.loadSection('equipment');
  });

  /* =====================================================================
   * Data export centre
   * ===================================================================== */
  var EX = { datasets: null, formats: [], limits: {}, dataset: '' };

  async function renderExportCentre() {
    if (!EX.datasets) {
      var meta = await API.api('/export-centre/datasets');
      EX.datasets = meta.datasets || []; EX.formats = meta.formats || []; EX.limits = meta.limits || {};
    }
    if (!EX.dataset && EX.datasets.length) EX.dataset = EX.datasets[0].key;
    var ds = EX.datasets.filter(function (d) { return d.key === EX.dataset; })[0];
    var jobs = (await API.api('/export-centre/jobs')).jobs || [];
    var html = H.pageHeader('Data Export Centre', 'Export the records you are allowed to see. Large exports run in the background; files are available to you for ' + (EX.limits.ttlDays || 7) + ' days. Passwords, tokens and secrets are never included.',
      btn('Refresh', 'refresh', {}, '', 'refresh'));
    if (!ds) return html + H.card('', H.emptyHtml('Your role has no datasets available for export.'));
    var fieldBoxes = '<div class="grid gap-1 sm:grid-cols-2 lg:grid-cols-3">' + ds.fields.map(function (f) {
      return H.checkboxHtml('field__' + f.key, ds['default'].indexOf(f.key) >= 0, f.label);
    }).join('') + '</div>';
    html += H.card('New export', '<form data-ent-form="exportRun" class="space-y-3"><div class="oxy-form-grid">' +
      H.field('Dataset', H.selectHtml('dataset', EX.datasets.map(function (d) { return { value: d.key, label: d.label }; }), EX.dataset, { attrs: ' data-export-dataset="1"' })) +
      H.field('Format', H.selectHtml('format', EX.formats.map(function (f) { return { value: f, label: f.toUpperCase() }; }), 'csv')) +
      H.field('Branch', H.selectHtml('branchId', [{ value: '', label: 'All branches I can access' }].concat(H.branchOptions('', { all: false })), defaultBranch())) +
      (ds.statuses && ds.statuses.length ? H.field('Status', H.selectHtml('status', [{ value: '', label: 'Any status' }].concat(ds.statuses.map(function (s) { return { value: s, label: H.prettyLabel(s) }; })), '')) : '') +
      (ds.hasDate ? H.field('From', H.inputHtml('from', '', { type: 'date' })) + H.field('To', H.inputHtml('to', '', { type: 'date' })) : '') +
      '</div><div><div class="text-[12px] font-semibold text-slate-700 mb-1">Fields</div>' + fieldBoxes + '</div>' +
      '<div class="text-[11px] text-slate-500">Up to ' + Number(EX.limits.maxRows || 0).toLocaleString() + ' rows. PDF is limited to ' + Number(EX.limits.pdfMaxRows || 0).toLocaleString() + ' rows and 8 fields.</div>' +
      '<div class="oxy-row-actions"><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Start export</button></div></form>');
    html += H.card('Export history', H.tableHtml(['Requested', 'Dataset', 'Format', 'Filters', 'Rows', 'Status', 'Expires', ''], jobs.map(function (j) {
      var f = j.filters || {};
      var fl = [f.branchId ? 'Branch ' + f.branchId : '', f.status ? 'Status ' + f.status : '', f.from || f.to ? (f.from || '…') + ' to ' + (f.to || '…') : ''].filter(Boolean).join(' · ');
      var dsMeta = EX.datasets.filter(function (d) { return d.key === j.dataset; })[0];
      return [H.esc(H.fmtDate(j.createdAt)) + (j.userName ? '<div class="text-[10px] text-slate-500">' + H.esc(j.userName) + '</div>' : ''), H.esc(dsMeta ? dsMeta.label : j.dataset), H.esc(String(j.format || '').toUpperCase()), H.esc(fl || 'None'), H.esc(j.rowCount != null ? j.rowCount : '—'),
        H.statusBadge(j.status) + (j.error ? '<div class="text-[10px] text-red-700">' + H.esc(j.error) + '</div>' : ''), H.esc(j.expiresAt ? H.fmtDate(j.expiresAt, false) : '—'),
        j.downloadable ? btn('Download', 'exportDownload', { id: j.id, name: j.fileName || ('export.' + j.format) }, 'oxy-btn-primary') : (j.status === 'queued' || j.status === 'running' ? btn('Check', 'refresh') : '')];
    }), { empty: 'No exports yet.' }));
    return html;
  }
  function afterExportCentre(root) {
    var sel = root && root.querySelector('[data-export-dataset]');
    if (sel) sel.addEventListener('change', function () { EX.dataset = sel.value; API.loadSection('export-centre'); });
  }
  FORM('exportRun', function (form) {
    var v = H.formValues(form);
    var fields = Object.keys(v).filter(function (k) { return k.indexOf('field__') === 0 && v[k]; }).map(function (k) { return k.slice(7); });
    if (!fields.length) throw new Error('Choose at least one field.');
    var body = { dataset: v.dataset, format: v.format, branchId: v.branchId, status: v.status || '', from: v.from || '', to: v.to || '', fields: fields };
    return API.api('/export-centre/jobs', { method: 'POST', body: body }).then(function (r) {
      API.notify(r.job.status === 'completed' ? 'Export ready: ' + r.job.rowCount + ' rows.' : 'Export queued. It will appear in the history when ready.');
      return API.loadSection('export-centre');
    });
  });
  ACTION('exportDownload', function (ds) {
    return API.download('/export-centre/jobs/' + encodeURIComponent(ds.id) + '/download', ds.name).then(function (name) { API.notify('Downloaded ' + name); });
  });

  /* =====================================================================
   * Messaging consent register
   * ===================================================================== */
  var CS = { channel: '', purpose: '', status: '', q: '', page: 1 };
  function commsCan(action) { return API.isRoot() || API.isAdmin() || API.can('communications', action); }

  async function renderConsents() {
    var res = await API.api('/communications/consents' + H.qs({ channel: CS.channel, purpose: CS.purpose, status: CS.status, q: CS.q, page: CS.page, limit: 25 }));
    var rows = res.consents || [];
    var html = H.pageHeader('Messaging Consent', 'Who has agreed to receive WhatsApp and email messages. Promotions need marketing opt-in; anyone who replies STOP or unsubscribes is excluded automatically. Security messages (password reset, sign-in codes) are always sent.',
      (commsCan('manage') ? btn('Record Consent', 'consentNew', {}, 'oxy-btn-primary', 'how_to_reg') + btn('Bulk Record', 'consentBulk', {}, '', 'group_add') : '') +
      (API.isRoot() || API.isAdmin() || API.can('workflows', 'manage') ? btn('Run Automations Now', 'automationsRun', {}, '', 'bolt') : ''));
    html += H.card('', '<form data-ent-form="consentFilter" class="oxy-form-grid">' +
      H.field('Search', H.inputHtml('q', CS.q, { placeholder: 'Name, member ID, phone or email' })) +
      H.field('Channel', H.selectHtml('channel', opts([['whatsapp', 'WhatsApp'], ['email', 'Email'], ['sms', 'SMS']], 'All channels'), CS.channel)) +
      H.field('Purpose', H.selectHtml('purpose', opts([['service', 'Service updates'], ['marketing', 'Promotions']], 'All purposes'), CS.purpose)) +
      H.field('Status', H.selectHtml('status', opts([['granted', 'Granted'], ['revoked', 'Opted out']], 'Any status'), CS.status)) +
      '<div class="oxy-row-actions"><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Apply</button></div></form>');
    html += H.card('Consent records (' + (res.total || 0) + ')', H.tableHtml(['Person', 'Channel', 'Address', 'Purpose', 'Status', 'Source', 'Evidence', 'Updated'], rows.map(function (c) {
      return [H.esc(c.subjectName || '—') + (c.subjectId ? '<div class="text-[10px] text-slate-500">' + H.esc(c.subjectId) + '</div>' : ''), H.esc(H.prettyLabel(c.channel)), '<span class="font-mono text-[11px]">' + H.esc(c.address || '') + '</span>',
        H.esc(c.purpose === 'marketing' ? 'Promotions' : 'Service updates'), c.status === 'granted' ? H.badge('Granted', 'green') : H.badge('Opted out', 'red'), H.esc(H.prettyLabel(c.source || '')), H.esc(c.evidence || '—'), H.esc(H.fmtDate(c.updatedAt || c.createdAt)) + (c.recordedByName ? '<div class="text-[10px] text-slate-500">' + H.esc(c.recordedByName) + '</div>' : '')];
    }), { empty: 'No consent recorded yet. Consent is captured from member and enquiry forms, or record it here.' }) + pager(res.total || 0, CS.page, 25, 'consentPage'));
    return html;
  }
  function consentForm(bulk) {
    return '<div class="oxy-form-grid">' +
      (bulk ? H.field('Member IDs (one per line or comma-separated, up to 1000)', H.textareaHtml('memberIds', '', { rows: 4, required: true }))
        : H.field('Member ID', H.inputHtml('memberId', '', { placeholder: 'Leave blank to enter an address' })) + H.field('Phone or email', H.inputHtml('address', '', { placeholder: 'Used when no member ID is given' }))) +
      (bulk ? '<div class="flex flex-col gap-1">' + H.checkboxHtml('ch_whatsapp', true, 'WhatsApp') + H.checkboxHtml('ch_email', false, 'Email') + '</div>'
        : H.field('Channel', H.selectHtml('channel', opts([['whatsapp', 'WhatsApp'], ['email', 'Email'], ['sms', 'SMS']]), 'whatsapp'))) +
      H.field('Purpose', H.selectHtml('purpose', opts([['service', 'Service updates (reminders, payments, sessions)'], ['marketing', 'Promotions and offers']]), 'service')) +
      H.field('Status', H.selectHtml('status', opts([['granted', 'Granted'], ['revoked', 'Opted out']]), 'granted')) +
      (bulk ? '' : H.field('How it was obtained', H.selectHtml('source', opts([['written_form', 'Signed form'], ['verbal', 'Verbal at front desk'], ['staff', 'Other (describe below)']]), 'written_form'))) +
      H.field('Evidence', H.inputHtml('evidence', '', { placeholder: 'e.g. Membership form signed 12 Jan, file ref 334', maxlength: 500 })) + '</div>';
  }
  ACTION('consentNew', function () {
    API.openModal({ title: 'Record consent', subtitle: 'Only record consent the person actually gave. Granting consent needs evidence.', wide: true, html: consentForm(false), submitText: 'Save', onSubmit: function (vals) {
      return API.api('/communications/consents', { method: 'POST', body: vals }).then(function () { API.notify('Consent recorded.'); return API.loadSection('consents'); });
    } });
  });
  ACTION('consentBulk', function () {
    API.openModal({ title: 'Bulk record consent', subtitle: 'For consent collected on paper forms. Members you cannot access are skipped.', wide: true, html: consentForm(true), submitText: 'Record', onSubmit: function (vals) {
      var ids = String(vals.memberIds || '').split(/[\s,]+/).filter(Boolean);
      var channels = []; if (vals.ch_whatsapp) channels.push('whatsapp'); if (vals.ch_email) channels.push('email');
      return API.api('/communications/consents/bulk', { method: 'POST', body: { memberIds: ids, channels: channels, purpose: vals.purpose, status: vals.status, evidence: vals.evidence } })
        .then(function (r) { API.notify(r.recorded + ' recorded' + (r.skipped && r.skipped.length ? ', ' + r.skipped.length + ' skipped' : '') + '.'); return API.loadSection('consents'); });
    } });
  });
  ACTION('consentPage', function (ds) { CS.page = Math.max(1, parseInt(ds.page, 10) || 1); return API.loadSection('consents'); });
  FORM('consentFilter', function (form) {
    var v = H.formValues(form);
    CS.q = v.q || ''; CS.channel = v.channel || ''; CS.purpose = v.purpose || ''; CS.status = v.status || ''; CS.page = 1;
    return API.loadSection('consents');
  });
  ACTION('automationsRun', function () {
    return API.confirm('Run the active message automations now? Only active workflows run, and only recipients with the required consent are messaged.').then(function (ok) {
      if (!ok) return;
      return API.api('/communications/automations/run', { method: 'POST' }).then(function (r) {
        API.notify('Automations ran: ' + (r.scheduledExecuted || 0) + ' messages sent or queued, ' + (r.renewalTasksCreated || 0) + ' renewal tasks created.');
      });
    });
  });

  /* =====================================================================
   * Member: message preferences
   * ===================================================================== */
  async function renderMyPreferences() {
    var res = await API.api('/member/communication-preferences');
    var p = res.preferences || {};
    var row = function (ch, label) {
      var c = p[ch] || {};
      if (!c.address) return '';
      return '<div class="border border-slate-200 rounded-xl p-3 space-y-2"><div class="font-semibold">' + H.esc(label) + ' <span class="font-mono text-[11px] text-slate-500">' + H.esc(c.address) + '</span></div>' +
        H.checkboxHtml(ch + '__service', c.service !== 'revoked', 'Service updates: membership, payments, sessions and reminders') +
        H.checkboxHtml(ch + '__marketing', c.marketing === 'granted', 'Offers and promotions') + '</div>';
    };
    var body = row('whatsapp', 'WhatsApp') + row('email', 'Email');
    return H.pageHeader('Message Preferences', 'Choose which messages you receive. Security messages such as password resets are always sent.') +
      H.card('', body ? '<form data-ent-form="myPrefsSave" class="space-y-3">' + body + '<div class="oxy-row-actions"><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Save preferences</button></div></form>' : H.emptyHtml('No phone number or email is on your member record yet.'));
  }
  FORM('myPrefsSave', function (form) {
    var v = H.formValues(form);
    var body = {};
    ['whatsapp', 'email'].forEach(function (ch) {
      if (!form.querySelector('[name="' + ch + '__service"]')) return;
      body[ch] = { service: !!v[ch + '__service'], marketing: !!v[ch + '__marketing'] };
    });
    return API.api('/member/communication-preferences', { method: 'PUT', body: body }).then(function () { API.notify('Preferences saved.'); return API.loadSection('my-communication'); });
  });

  /* =====================================================================
   * Legacy entry points open the consolidated sections
   * ===================================================================== */
  function redirectLegacyLinks() {
    var map = { 'nav-admin-logs-link': 'audit', 'nav-admin-exports-link': 'export-centre' };
    Object.keys(map).forEach(function (id) {
      var el = document.getElementById(id);
      if (!el || el.getAttribute('data-ops-redirect')) return;
      el.setAttribute('data-ops-redirect', '1');
      el.addEventListener('click', function (ev) {
        ev.preventDefault();
        ev.stopImmediatePropagation();
        API.open(map[id]);
      }, true);
    });
    if (typeof window.oxyfitApplySidebarGroups === 'function') window.oxyfitApplySidebarGroups();
  }

  function boot() {
    if (API) return true;
    if (!window.oxyfitEnterpriseApi) return false;
    API = window.oxyfitEnterpriseApi;
    H = API.h;
    pendingActions.forEach(function (a) { API.actions[a[0]] = a[1]; });
    pendingForms.forEach(function (f) { API.forms[f[0]] = f[1]; });
    API.registerSection({ key: 'inventory', label: 'Inventory & Retail', icon: 'inventory', group: 'Operations', allowed: function () { return !API.isMember() && invCan('view'); }, render: renderInventory });
    API.registerSection({ key: 'equipment', label: 'Equipment & Maintenance', icon: 'handyman', group: 'Operations', after: 'inventory', allowed: function () { return !API.isMember() && eqCan('view'); }, render: renderEquipment });
    API.registerSection({ key: 'export-centre', label: 'Data Export Centre', icon: 'download', group: 'Operations', after: 'equipment', allowed: function () { return !API.isMember(); }, render: renderExportCentre, afterRender: afterExportCentre });
    API.registerSection({ key: 'consents', label: 'Messaging Consent', icon: 'mark_email_read', group: 'Access & Security', before: 'audit', allowed: function () { return !API.isMember() && commsCan('view'); }, render: renderConsents });
    API.registerSection({ key: 'my-communication', label: 'Message Preferences', icon: 'notifications_active', group: 'Overview', allowed: function () { return API.isMember(); }, render: renderMyPreferences });
    redirectLegacyLinks();
    setTimeout(redirectLegacyLinks, 2000);
    return true;
  }

  if (!boot()) {
    var tries = 0;
    var t = setInterval(function () { if (boot() || ++tries > 40) clearInterval(t); }, 250);
  }
})();
