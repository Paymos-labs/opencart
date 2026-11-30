const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const path = require('node:path');

const pluginDir = path.join(__dirname, '..');
const adminTemplate = fs.readFileSync(path.join(pluginDir, 'admin/view/template/payment/paymos.twig'), 'utf8');
const catalogTemplate = fs.readFileSync(path.join(pluginDir, 'catalog/view/template/payment/paymos.twig'), 'utf8');
const rawAdminScripts = [...adminTemplate.matchAll(/<script\b[^>]*>(.*?)<\/script>/gs)].map(match => match[1]).join('\n');
const rawCatalogScripts = [...catalogTemplate.matchAll(/<script\b[^>]*>(.*?)<\/script>/gs)].map(match => match[1]).join('\n');
const locales = ['en-gb', 'ru-ru', 'de-de', 'es-es', 'tr-tr', 'zh-cn'];
const adminUrlKeys = new Set(['refund_panel', 'refund_submit', 'reconcile', 'connect_start', 'connect_poll']);
const catalogUrlKeys = new Set(['action']);

function loadLocaleLabels(area, locale) {
  const filePath = path.join(pluginDir, area, 'language', locale, 'payment/paymos.php');
  const source = fs.readFileSync(filePath, 'utf8');
  const labels = {};
  for (const match of source.matchAll(/\$_\['(\w+)'\]\s*=\s*'((?:\\'|[^'])*)';/g)) {
    labels[match[1]] = match[2].replace(/\\'/g, "'").replace(/\\\\/g, '\\');
  }
  return labels;
}

function escapeTwigJs(value) {
  return JSON.stringify(value)
    .slice(1, -1)
    .replace(/</g, '\\u003C')
    .replace(/>/g, '\\u003E')
    .replace(/&/g, '\\u0026')
    .replace(/'/g, '\\u0027')
    .replace(/"/g, '\\u0022');
}

function assertAllScriptVariablesJsEscaped(scriptSource, templateName) {
  const matches = [...scriptSource.matchAll(/{{\s*([^}]+?)\s*}}/g)];
  assert.ok(matches.length > 0, templateName + ' must contain Twig variables in script.');
  for (const match of matches) {
    const expr = match[1].trim();
    assert.match(
      expr,
      /^\w+\|escape\('js'\)$/,
      templateName + ' script variable must strictly use |escape(\'js\'): {{ ' + expr + ' }}'
    );
  }
}

function renderScriptStrict(scriptSource, labels, urlKeys, urlBuilder) {
  assertAllScriptVariablesJsEscaped(scriptSource, 'script');
  return scriptSource.replace(/{{\s*(\w+)\|escape\('js'\)\s*}}/g, (_, key) => {
    if (urlKeys.has(key)) {
      return escapeTwigJs(urlBuilder(key));
    }
    if (!labels[key]) {
      throw new Error('Missing template translation: ' + key);
    }
    return escapeTwigJs(labels[key]);
  });
}

function createElementMock(templateSource, id) {
  const tag = id ? templateSource.match(new RegExp('<[^>]+\\bid="' + id + '"[^>]*>')) : null;
  let _text = '';
  const el = {
    hidden: !!tag && /\bhidden\b/.test(tag[0]),
    disabled: false,
    dataset: {},
    listeners: {},
    children: [],
    value: '42',
    get textContent() { return _text; },
    set textContent(val) {
      _text = String(val);
      if (_text === '') {
        this.children = [];
      }
    },
    addEventListener(type, handler) { this.listeners[type] = handler; },
    appendChild(child) { this.children.push(child); }
  };
  return el;
}

async function runAdminLocaleChecks(locale) {
  assertAllScriptVariablesJsEscaped(rawAdminScripts, 'admin/view/template/payment/paymos.twig');
  const labels = loadLocaleLabels('admin', locale);
  const script = renderScriptStrict(
    rawAdminScripts,
    labels,
    adminUrlKeys,
    key => 'https://store.example/admin/index.php?route=extension/paymos/payment/paymos.' + key + '&user_token=tok123'
  );
  new vm.Script(script);

  const elements = {};
  const get = id => elements[id] || (elements[id] = createElementMock(adminTemplate, id));
  const buttons = ['full', 'overpayment'].map(mode => {
    const button = createElementMock(adminTemplate, '');
    button.dataset.refundMode = mode;
    button.disabled = true;
    return button;
  });
  const showButton = createElementMock(adminTemplate, '');
  const form = get('form-paymos-refund-order');
  form.querySelector = () => showButton;
  const error = get('paymos-refund-error');
  assert.match(adminTemplate, /<div[^>]+id="paymos-refund-error"[^>]+class="[^"]*alert-danger[^"]*"[^>]+role="alert"[^>]+hidden/);
  assert.equal(error.hidden, true);

  const replies = [];
  const fetchedUrls = [];
  const alerts = [];
  const timers = [];
  const storage = new Map();
  let storageUnavailable = false;
  let reloaded = false;

  vm.runInNewContext(script, {
    document: {
      getElementById: get,
      querySelectorAll: () => buttons,
      createElement: () => createElementMock(adminTemplate, ''),
      createTextNode: text => ({text})
    },
    URLSearchParams,
    alert(message) { alerts.push(message); },
    window: {
      location: {
        href: 'https://store.example/admin/index.php?route=extension/paymos/payment/paymos&user_token=tok123',
        reload() { reloaded = true; }
      },
      open() { return {closed: false, opener: {}, location: '', close() { this.closed = true; }}; },
      setTimeout(fn, ms) { timers.push({fn, ms}); return timers.length; },
      localStorage: {
        getItem(key) { if (storageUnavailable) throw new Error('storage unavailable'); return storage.get(key) || null; },
        setItem(key, value) { storage.set(key, value); },
        removeItem(key) { storage.delete(key); }
      },
      crypto: {getRandomValues(bytes) { bytes.fill(1); }}
    },
    fetch(url, options) {
      assert.equal(url.includes('&amp;'), false, 'AJAX URL must never contain HTML-encoded &amp;: ' + url);
      assert.equal(url.includes('&user_token=tok123'), true, 'AJAX URL must preserve &user_token= query parameter: ' + url);
      fetchedUrls.push(url);
      const reply = replies.shift();
      assert.ok(reply, 'Unexpected request: ' + url);
      assert.equal(options ? options.method : 'GET', reply.method);
      if (reply.reject) return Promise.reject(new Error('network unavailable'));
      const status = reply.status || 200;
      return Promise.resolve({
        status,
        ok: status >= 200 && status < 300,
        json: () => reply.badJson ? Promise.reject(new SyntaxError('Unexpected token <')) : Promise.resolve(reply.json)
      });
    }
  });

  const tick = () => new Promise(setImmediate);
  const available = {summary: {}, operations: [], can_full: true, can_overpayment: true, unavailable_reason: null};
  const refusal = 'Refund through Paymos is unavailable; the reason is in the OpenCart error log. If it is refund_reconnect_required, click Connect Paymos and approve the same project.';
  const queue = (method, json, status, extra = {}) => replies.push({method, json, status, ...extra});
  const click = () => { assert.equal(buttons[0].disabled, false); buttons[0].listeners.click(); };
  async function show(data) {
    queue('GET', {success: data});
    form.listeners.submit({preventDefault() {}});
    await tick();
  }
  function visibleError(message) {
    assert.equal(error.hidden, false);
    assert.equal(error.textContent, message);
    assert.equal(get('paymos-refund-state').textContent, '');
    assert.equal(get('paymos-refund-order').disabled, false);
    assert.equal(showButton.disabled, false);
  }

  replies.push({method: 'GET', reject: true});
  form.listeners.submit({preventDefault() {}}); await tick();
  visibleError(labels.text_paymos_refund_load_failed);

  queue('GET', {error: refusal});
  form.listeners.submit({preventDefault() {}}); await tick();
  visibleError(refusal);
  assert.ok(buttons.every(button => button.disabled));

  await show(available);
  assert.equal(error.hidden, true);
  assert.equal(error.textContent, '');
  assert.equal(get('paymos-refund-state').textContent, labels.text_paymos_refund_loaded);
  assert.ok(buttons.every(button => !button.disabled));

  queue('POST', {error: refusal}); queue('GET', {success: available});
  click(); await tick();
  visibleError(refusal);
  assert.ok(buttons.every(button => !button.disabled));

  const escapedRefusal = '<b>Server refusal</b>';
  queue('POST', {error: escapedRefusal}, 403); queue('GET', {error: refusal});
  click(); assert.equal(error.hidden, true); await tick();
  visibleError(escapedRefusal);
  assert.equal(error.children.length, 0);
  assert.ok(buttons.every(button => button.disabled));

  await show(available);
  queue('POST', {error: refusal}); replies.push({method: 'GET', reject: true});
  click(); await tick();
  visibleError(refusal);
  assert.ok(buttons.every(button => button.disabled));

  await show(available);
  replies.push({method: 'POST', reject: true}); queue('GET', {success: available});
  click(); await tick();
  visibleError(labels.text_paymos_refund_request_failed);
  assert.ok(buttons.every(button => !button.disabled));

  queue('POST', {success: {cash_state: 'created'}}); queue('GET', {success: available});
  click(); await tick();
  assert.equal(error.hidden, true);
  assert.equal(get('paymos-refund-state').textContent, labels.text_paymos_refund_loaded);

  storageUnavailable = true;
  queue('GET', {success: available}); click(); await tick();
  visibleError(labels.text_paymos_refund_not_sent);
  assert.ok(buttons.every(button => !button.disabled));
  storageUnavailable = false;

  const pending = {operation_id: 'op-1', mode: 'full', cash_state: 'unknown', request_token: 'pending-request-token'};
  await show({...available, can_full: false, can_overpayment: false, operations: [pending],
    unavailable_reason: 'refund_reconnect_required'});
  assert.equal(get('paymos-refund-unavailable').hidden, false);
  assert.equal(get('paymos-refund-unavailable').textContent, 'refund_reconnect_required');
  assert.ok(buttons.every(button => button.disabled));
  assert.equal(error.hidden, true);

  const recoverable = {...available, can_full: false, can_overpayment: false, operations: [pending],
    unavailable_reason: 'refund_payment_unresolved_or_refunded'};
  await show(recoverable);
  assert.equal(buttons[0].disabled, false);
  assert.equal(buttons[1].disabled, true);
  queue('POST', {error: refusal}); queue('GET', {success: recoverable});
  click(); await tick();
  visibleError(refusal);
  assert.equal(buttons[0].disabled, false);

  await show(available);
  assert.equal(get('paymos-refund-unavailable').hidden, true);
  assert.equal(get('paymos-refund-unavailable').textContent, '');
  assert.equal(error.hidden, true);
  assert.ok(get('paymos-refund-summary').textContent.startsWith('— / —'), 'Missing summary keys display placeholder instead of 0.');

  await show({
    ...available,
    summary: {
      full_refund_amount: null,
      overpayment_refund_amount: null,
      refund_asset: {currency: 'USDT', network: 'TRC20'}
    }
  });
  assert.equal(get('paymos-refund-summary').textContent, '— / — USDT ');

  // Bug #20: switching from a loaded order (summary + history + unavailable banner)
  // to a failing order (JSON error OR non-2xx HTML 500) must clear all stale UI!
  await show({
    ...available,
    summary: {
      full_refund_amount: '100',
      overpayment_refund_amount: '0',
      refund_asset: {currency: 'USDT', network: 'TRC20'}
    },
    operations: [pending],
    unavailable_reason: 'refund_payment_unresolved_or_refunded'
  });
  assert.equal(get('paymos-refund-summary').textContent, '100 / 0 USDT ');
  assert.equal(get('paymos-refund-history').children.length, 1);
  assert.equal(get('paymos-refund-unavailable').hidden, false);

  get('paymos-refund-order').value = '999';
  queue('GET', {error: refusal});
  form.listeners.submit({preventDefault() {}}); await tick();
  visibleError(refusal);
  assert.equal(get('paymos-refund-summary').textContent, '', 'Stale summary must clear on lookup error.');
  assert.equal(get('paymos-refund-history').children.length, 0, 'Stale history rows must clear on lookup error.');
  assert.equal(get('paymos-refund-unavailable').hidden, true, 'Stale unavailable banner must hide on lookup error.');
  assert.equal(get('paymos-refund-unavailable').textContent, '', 'Stale unavailable text must clear on lookup error.');
  assert.ok(buttons.every(button => button.disabled));

  // Reload order 42, then hit HTTP 500 HTML (non-2xx) for order 998.
  get('paymos-refund-order').value = '42';
  await show({
    ...available,
    summary: {full_refund_amount: '55', overpayment_refund_amount: '0', refund_asset: {currency: 'USDC'}},
    operations: [pending],
    unavailable_reason: 'refund_reconnect_required'
  });
  get('paymos-refund-order').value = '998';
  queue('GET', null, 500, {badJson: true});
  form.listeners.submit({preventDefault() {}}); await tick();
  visibleError(labels.text_paymos_refund_load_failed);
  assert.equal(get('paymos-refund-summary').textContent, '', 'Stale summary must clear on HTTP 500.');
  assert.equal(get('paymos-refund-history').children.length, 0, 'Stale history must clear on HTTP 500.');
  assert.equal(get('paymos-refund-unavailable').hidden, true, 'Stale warning must hide on HTTP 500.');

  // Non-2xx with a bogus success body must still be rejected as an error.
  queue('GET', {success: available}, 502);
  form.listeners.submit({preventDefault() {}}); await tick();
  visibleError(labels.text_paymos_refund_load_failed);

  // Bug #1 & #22: Reconcile button uses uncorrupted &user_token= URL and handles JSON error.
  queue('POST', {error: 'Missing credentials'});
  get('button-paymos-reconcile').listeners.click(); await tick();
  assert.equal(alerts.pop(), 'Missing credentials');

  // Bug #26: RFC 8628 slow_down backoff must persist cumulatively (5000 -> 10000 -> 10000 -> 15000).
  queue('POST', {success: {verification_url: 'https://app.paymos.io/connect', user_code: 'ABCD-1234', interval: 5}});
  queue('POST', {success: {status: 'slow_down'}});
  queue('POST', {success: {status: 'authorization_pending'}});
  queue('POST', {success: {status: 'slow_down'}});
  queue('POST', {success: {status: 'connected'}});
  get('button-paymos-connect').listeners.click.call(get('button-paymos-connect'));
  await tick();
  assert.equal(timers.length, 1);
  assert.equal(timers[0].ms, 5000, 'Initial poll interval must be 5000ms.');

  timers.shift().fn(); await tick();
  assert.equal(timers[0].ms, 10000, 'First slow_down must raise interval to 10000ms.');

  timers.shift().fn(); await tick();
  assert.equal(timers[0].ms, 10000, 'Subsequent authorization_pending must keep persisted 10000ms interval.');

  timers.shift().fn(); await tick();
  assert.equal(timers[0].ms, 15000, 'Second slow_down must raise interval cumulatively to 15000ms.');

  timers.shift().fn(); await tick();
  assert.equal(reloaded, true, 'Connected status must reload settings page.');

  assert.equal(replies.length, 0);
  process.stdout.write('PASS refund_panel_javascript_' + locale + '\n');
}

async function runCatalogLocaleChecks(locale) {
  assertAllScriptVariablesJsEscaped(rawCatalogScripts, 'catalog/view/template/payment/paymos.twig');
  const labels = loadLocaleLabels('catalog', locale);
  const script = renderScriptStrict(
    rawCatalogScripts,
    labels,
    catalogUrlKeys,
    () => 'https://store.example/index.php?route=extension/paymos/payment/paymos.confirm&language=' + locale
  );
  new vm.Script(script);

  const elements = {};
  const get = id => elements[id] || (elements[id] = createElementMock(catalogTemplate, id));
  const replies = [];
  const win = {location: {href: ''}};
  vm.runInNewContext(script, {
    document: {getElementById: get},
    window: win,
    alert() {},
    fetch(url, options) {
      assert.equal(url.includes('&amp;'), false, 'Catalog confirm URL must not contain &amp;.');
      assert.equal(options.method, 'POST');
      const reply = replies.shift();
      if (reply.reject) return Promise.reject(new Error('offline'));
      const status = reply.status || 200;
      return Promise.resolve({
        status,
        ok: status >= 200 && status < 300,
        json: () => reply.badJson ? Promise.reject(new SyntaxError('bad json')) : Promise.resolve(reply.json)
      });
    }
  });
  const tick = () => new Promise(setImmediate);
  const btn = get('button-paymos');
  const errBox = get('paymos-checkout-error');

  // Missing redirect must show fallback error and re-enable button.
  replies.push({json: {}});
  btn.listeners.click(); await tick();
  assert.equal(btn.disabled, false, 'Button must re-enable when redirect is missing.');
  assert.equal(errBox.hidden, false, 'Error box must show when redirect is missing.');
  assert.equal(errBox.textContent, labels.error_checkout);

  // Network failure must show error and re-enable button.
  replies.push({reject: true});
  btn.listeners.click(); await tick();
  assert.equal(btn.disabled, false, 'Button must re-enable on network error.');
  assert.equal(errBox.hidden, false);

  // Non-2xx response must show error and re-enable button.
  replies.push({status: 500, badJson: true});
  btn.listeners.click(); await tick();
  assert.equal(btn.disabled, false, 'Button must re-enable on HTTP 500.');
  assert.equal(errBox.hidden, false);
  assert.equal(errBox.textContent, labels.error_checkout);

  // Valid redirect navigates.
  replies.push({json: {redirect: 'https://checkout.paymos.io/inv_123'}});
  btn.listeners.click(); await tick();
  assert.equal(win.location.href, 'https://checkout.paymos.io/inv_123');
  assert.equal(replies.length, 0);
}

(async () => {
  for (const locale of locales) {
    await runAdminLocaleChecks(locale);
    await runCatalogLocaleChecks(locale);
  }
  process.stdout.write('PASS refund_panel_javascript\n');
})().catch(error => { console.error(error); process.exitCode = 1; });
