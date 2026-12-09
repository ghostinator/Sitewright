// XSS regression tests for public/assets/js/app.js (XSS-001, XSS-002, FUNC-018). Run: cd tests/js && npm install && npm test
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { JSDOM } = require('jsdom');

const SRC = fs.readFileSync(path.join(__dirname, '../../public/assets/js/app.js'), 'utf8');
const PAYLOADS = [
  '<img src=x onerror=alert(1)>', '"\';alert(1);//', '</script><script>alert(1)</script>', '<svg onload=alert(1)>',
  '<a href="javascript:alert(1)">x</a>', '"><iframe src=javascript:alert(1)>', "'+alert(1)+'", '<style>*{display:none}</style>', '${alert(1)}', '`${1+1}`',
];

function load(site) {
  const dom = new JSDOM('<!doctype html><body><div id="c"></div></body>', { runScripts: 'outside-only', url: 'http://localhost/' });
  if (site) dom.window.localStorage.setItem('sw-site', String(site));
  dom.window.eval(SRC);
  // Hosting accounts and DNS accounts now draw into their own Settings areas; most tests read them next to the page's own content, so gather them into the test box unless the test supplies the real area.
  const doc = dom.window.document, SW = dom.window.SW, host = SW.renderHosting, cert = SW.renderCertificates;
  SW.renderHosting = (box, a, sites) => { if (doc.getElementById('hosting-accounts')) return host(box, a, sites); const acct = doc.createElement('div'); acct.id = 'hosting-accounts'; doc.body.append(acct); host(box, a, sites); acct.remove(); box.append(...acct.childNodes); };
  SW.renderCertificatesOnly = cert;
  SW.renderCertificates = (box, d) => { const dns = doc.createElement('div'); SW.renderDnsAccounts(dns, d); cert(box, d); box.prepend(...dns.childNodes); };
  return { dom, SW, box: dom.window.document.getElementById('c') };
}

function assertInert(box, payload, where) {
  const bad = [...box.querySelectorAll('img,script,svg,iframe,object,embed,style,link,form,input,base,meta')].filter(n => !(n.tagName === 'INPUT' && (n.classList.contains('photo-pick') || n.classList.contains('photo-pick-all')) && n.getAttribute('type') === 'checkbox'));   // the photo tick-boxes are the one input this renderer makes, always a checkbox
  assert.equal(bad.length, 0, `${where}: injected element <${bad[0] && bad[0].tagName}> for ${payload}`);
  for (const n of box.querySelectorAll('*')) {
    for (const a of n.attributes) {
      assert.ok(!/^on/i.test(a.name), `${where}: event handler attribute ${a.name}`);
      assert.ok(!/^\s*javascript:/i.test(a.value), `${where}: javascript: URL in ${a.name}`);
    }
  }
}

const seoData = p => ({ url: p, score: 77, results: {
  fetch: { status_code: 200, redirect_count: 0, final_url: p },
  basic: { title: p, title_length: 5, title_optimal: true, word_count: 3, canonical: p, lang: p, noindex: false },
  meta: { description: p, description_length: 5, description_optimal: false },
  headings: { h1_count: 1, h1_optimal: true, headings: { h1: [p] } },
  images: { total_images: 1, images_with_alt: 1, alt_ratio: 100 },
  links: { internal_links: 1, external_links: 1, nofollow_links: 0 },
  performance: { load_time: 0.2, note: p }, viewport: { has_viewport: true }, security: { uses_https: true }, structured_data: { has_schema: false } } });

for (const p of PAYLOADS) {
  test(`renderers neutralise payload: ${p.slice(0, 30)}`, () => {
    const { SW, box } = load();
    const doc = box.ownerDocument;
    const cases = {
      seo: () => SW.renderSeoResults(box, seoData(p)),
      content: () => { let copied; SW.renderContentResult(box, { content: p, content_type: p, source: 'gemini', powered_by: p, ai_error: p }, t => { copied = t; }); assert.equal(copied, p, 'copy uses the raw JS string'); },
      contentFallback: () => SW.renderContentResult(box, { content: p, content_type: 'title', source: 'template_fallback', ai_error: p }),
      image: () => SW.renderImageResults(box, { images: [{ src: p, has_alt: false, size: 10, dimensions: p, optimized: null }], found: 1, skipped: 1, truncated: true, limit: p }),
      analytics: () => SW.renderAnalytics(box, { keywords: [{ keyword: p, total_impressions: 1, total_clicks: 1, avg_position: '2.5', is_sample: 1 }], summary: {}, range: { start: p, end: p } }),
      logs: () => SW.render404Logs(box, { logs: [{ id: 1, uri: p, hits: p, last_accessed: p, is_sample: 0 }] }),
      redirects: () => SW.renderRedirections(box, [{ id: p, source_url: p, target_url: p, redirect_type: p, is_sample: 1 }]),
      locations: () => SW.renderLocations(box, [{ id: 1, name: p, address: p, city: p, state: p, postal_code: p, country: p, latitude: p, longitude: p }]),
      users: () => SW.renderUsers(box, [{ id: 1, username: p, email: p, role: 'viewer', disabled: true, mfa: true, created_at: p }, { id: 2, username: 'me', email: 'me@example.test', role: 'admin', disabled: false, mfa: false, created_at: 'x' }], 2),
      sites: () => SW.renderSites(box, [{ id: 1, name: p, base_url: p, last_status: p, last_sync_at: p, plugin_version: p, last_error: p }]),
      ga: () => SW.renderGa(box, { linked: true, property: p, property_id: p, time_zone: p, status: 'error', error: p, last_sync_at: p, totals: { sessions: 5, users: 4, views: 9, engaged: 3 }, last7: { sessions: 5, views: 9 }, prev7: null, days: [], pages: [[p, 1, 2, 3]], channels: [[p, 1, 2, 3]] }, true, 5),   // no days: the chart is an svg, which this shared check bans
      galinks: () => SW.renderGaLinks(box, { accounts: [{ id: 1, label: p, email: p, error: p, properties: [{ id: p, name: p, account: p }] }], missing: [{ id: 2, label: p }], links: [{ site_id: 5, account_id: 1, property_id: p, last_status: p, last_sync_at: p, last_error: p }] }, [{ id: 5, name: p, base_url: p }]),
      gsc: () => SW.renderGsc(box, { configured: true, redirect_uri: p, accounts: [{ id: 1, label: p, status: p, error: p, properties: [{ site_url: p, permission: p }] }], links: [{ connection_id: 2, site_id: 5, account_id: 1, property_url: p, last_sync_at: p, last_status: p, last_error: p, rows_synced: 5 }] }, [{ id: 5, name: p, base_url: p }]),
      audit: () => SW.renderAudit(box, [{ id: 1, created_at: p, username: p, action: p, ip: p, detail: p }]),
      sitemap: () => SW.renderSitemapResult(box, { fetched: p, total_found: p, added: p, stopped_early: true, max_pages: p }, '/api/sitemap/generate-xml'),
    };
    for (const [name, run] of Object.entries(cases)) {
      box.replaceChildren();
      run();
      if (name === 'sites') { assert.deepEqual([...new Set([...box.querySelectorAll('input,select')].map(c => c.className || c.id))].sort(), ['bulk-account', 'bulk-action', 'site-pick', 'site-view', 'sites-pick-all', 'views-sel'], 'only the bulk controls and the list view choices'); box.querySelectorAll('input,select').forEach(c => c.remove()); }   // real controls (the bulk bar and a box per site), not injected markup
      assertInert(box, p, name);
      assert.ok(box.textContent.includes(p) || name === 'sitemap' || name === 'content', `${name}: payload should be visible as plain text`);
    }
    // dashboard writes into fixed ids
    doc.body.insertAdjacentHTML('beforeend', '<p id="recent-activity"></p><p id="stat-seo"></p><p id="stat-keywords"></p><p id="stat-impressions"></p><p id="stat-clicks"></p><p id="dashboard-note"></p>');
    SW.renderDashboard({ seo_score: 1, total_keywords: 1, impressions: 1, clicks: 1, includes_sample_data: true, recent_activity: [{ type: p, url: p, score: p, date: p, is_sample: 1 }] });
    assertInert(doc.getElementById('recent-activity'), p, 'dashboard');
    assert.ok(doc.getElementById('recent-activity').textContent.includes(p));
  });
}

test('Image SEO photos: the header tick-box ticks and unticks every row, and follows the rows', () => {
  const { SW, box } = load(), doc = box.ownerDocument, w = doc.createElement('div'); w.id = 'piwigo-photos'; doc.body.append(w);
  SW.renderPiwigoPhotos(w, { id: 7, name: 'Art', base_url: 'https://art.example' }, { summary: { total: 3, title: 3, description: 0, tags: 0, tags_known: true, scanned_at: 'x' }, items: [1, 2, 3].map(id => ({ id, name: 'P' + id, file: 'p.jpg', issues: 'title' })) });
  const all = w.querySelector('thead .photo-pick-all'), rows = [...w.querySelectorAll('tbody .photo-pick')], fire = c => assert.equal(SW.pickPhotos(c), true);
  assert.ok(all, 'a tick-box in the header'); assert.equal(rows.length, 3);
  all.checked = true; fire(all); assert.deepEqual(rows.map(c => c.checked), [true, true, true]);
  rows[1].checked = false; fire(rows[1]); assert.equal(all.checked, false); assert.equal(all.indeterminate, true);
  rows[1].checked = true; fire(rows[1]); assert.equal(all.checked, true);
  all.checked = false; fire(all); assert.deepEqual(rows.map(c => c.checked), [false, false, false]);
});

test('delete buttons carry ids only in data-* attributes (delegated listeners, no inline handlers)', () => {
  const { SW, box } = load();
  SW.renderRedirections(box, [{ id: 7, source_url: '/a', target_url: '/b', redirect_type: '301' }]);
  const b = box.querySelector('button');
  assert.equal(b.dataset.action, 'delete-redirection'); assert.equal(b.dataset.id, '7'); assert.equal(b.getAttribute('onclick'), null);
});

test('no HTML-string sinks exist anywhere in app.js', () => {
  for (const sink of [/\.innerHTML\b/, /\.outerHTML\b/, /insertAdjacentHTML/, /document\.write/, /\beval\s*\(/, /new Function\b/, /\bsetTimeout\s*\(\s*['"`]/, /\bon(click|error|load)\s*=/i, /createContextualFragment/, /srcdoc/]) {
    assert.ok(!sink.test(SRC), `forbidden sink ${sink}`);
  }
});

// ---- two-step login (MFA) -------------------------------------------------------------------------------------------------
function loginPage(responses) {
  const calls = [];
  const html = '<!doctype html><body><script type="application/json" id="app-config">{"basePath":"","csrfToken":"tok"}</script>'
    + '<form id="login-form"><div id="login-error" class="hidden"></div>'
    + '<div class="form-group"><input name="username" value="admin"></div><div class="form-group"><input name="password" type="password" value="pw"></div>'
    + '<div id="login-mfa" class="form-group hidden"><input id="login-code" name="code"></div><button type="submit">Sign in</button></form></body>';
  const { VirtualConsole } = require('jsdom');
  const vc = new VirtualConsole();   // jsdom does not implement location.reload(); the error is expected
  const dom = new JSDOM(html, { runScripts: 'outside-only', url: 'http://localhost/', virtualConsole: vc });
  dom.window.fetch = async (url, opts) => {
    calls.push({ url, body: JSON.parse(opts.body), csrf: opts.headers['X-CSRF-Token'] });
    const r = responses.shift();
    return { ok: r.status < 400, status: r.status, json: async () => r.json };
  };
  dom.window.eval(SRC);
  return { dom, calls, doc: dom.window.document };
}
const submit = async (dom, doc) => { doc.getElementById('login-form').dispatchEvent(new dom.window.Event('submit', { cancelable: true })); await new Promise(r => setTimeout(r, 20)); };

test('login: server asks for a code => credentials hidden, code field shown, password cleared; code goes to /api/auth/mfa', async () => {
  const { dom, calls, doc } = loginPage([
    { status: 200, json: { success: true, message: 'Verification code required', data: { mfa_required: true } } },
    { status: 401, json: { success: false, message: 'Invalid verification code' } },
  ]);
  await submit(dom, doc);
  assert.equal(calls[0].url, '/api/auth/login'); assert.deepEqual(calls[0].body, { username: 'admin', password: 'pw', remember: false }, 'no checkbox on the page means no request to be remembered');
  assert.ok(doc.getElementById('login-mfa').className.indexOf('hidden') === -1, 'code field visible');
  assert.ok(doc.querySelector('[name=username]').closest('.form-group').classList.contains('hidden'));
  assert.ok(doc.querySelector('[name=password]').closest('.form-group').classList.contains('hidden'));
  assert.equal(doc.querySelector('[name=password]').value, '', 'password not kept in the DOM');
  doc.querySelector('[name=code]').value = '123456';
  await submit(dom, doc);
  assert.equal(calls[1].url, '/api/auth/mfa'); assert.deepEqual(calls[1].body, { code: '123456' }); assert.equal(calls[1].csrf, 'tok');
  assert.equal(doc.getElementById('login-error').textContent, 'Invalid verification code');
  assert.ok(!doc.getElementById('login-error').classList.contains('hidden'));
});

test('login: server error text is shown as text, never parsed as HTML', async () => {
  const { dom, calls, doc } = loginPage([{ status: 401, json: { success: false, message: '<img src=x onerror=alert(1)>' } }]);
  await submit(dom, doc);
  assert.equal(doc.querySelectorAll('#login-error img').length, 0);
  assert.equal(doc.getElementById('login-error').textContent, '<img src=x onerror=alert(1)>');
  assert.equal(calls.length, 1);
});

// ---- background job polling -----------------------------------------------------------------------------------------------
test('crawl form: submits a job, polls its status, then renders the result (and a failed job shows its error as text)', async () => {
  for (const [final, expect] of [[{ status: 200, json: { success: true, data: { status: 'done', result: { data: { total_found: 3, added: 3, fetched: 3, stopped_early: false, max_pages: 100 } } } } }, '3'],
                                  [{ status: 200, json: { success: true, data: { status: 'failed', error: '<img src=x onerror=alert(1)>', error_status: 502 } } }, '<img src=x onerror=alert(1)>']]) {
    const calls = []; const polls = [{ status: 200, json: { success: true, data: { status: 'running' } } }, final];
    const html = '<!doctype html><body><script type="application/json" id="app-config">{"basePath":"","csrfToken":"tok"}</script>'
      + '<aside></aside><main><h1 id="page-title"></h1><section class="view" id="view-sitemaps"></section><form id="sitemap-crawl-form"><input id="sitemap-url" value="https://example.com"><button type="submit">Go</button></form><div id="sitemap-results"></div><div id="sitemap-list"></div></main></body>';
    const { VirtualConsole } = require('jsdom');
    const dom = new JSDOM(html, { runScripts: 'outside-only', url: 'http://localhost/', virtualConsole: new VirtualConsole(), pretendToBeVisual: true });
    dom.window.fetch = async (url, opts) => {
      const key = opts.method + ' ' + url; if (/sitemap\/crawl|jobs\//.test(url)) calls.push(key);
      const r = key === 'POST /api/sitemap/crawl' ? { status: 202, json: { success: true, data: { job_id: 7 } } }
        : /jobs\/7/.test(url) ? (polls.length > 1 ? polls.shift() : polls[0]) : { status: 200, json: { success: true, data: [] } };
      return { ok: r.status < 400, status: r.status, json: async () => r.json };
    };
    dom.window.eval(SRC);
    dom.window.document.getElementById('sitemap-crawl-form').dispatchEvent(new dom.window.Event('submit', { cancelable: true, bubbles: true }));
    await new Promise(r => setTimeout(r, 3500));
    assert.equal(calls[0], 'POST /api/sitemap/crawl'); assert.equal(calls[1], 'GET /api/jobs/7');
    const box = dom.window.document.getElementById('sitemap-results');
    assert.ok(box.textContent.includes(expect), 'result/error shown: ' + box.textContent.slice(0, 80));
    assert.equal(box.querySelectorAll('img').length, 0);
  }
});

test('users list: own row has no delete/disable and a locked role selector; others get actions with ids only in data-*', () => {
  const { SW, box } = load();
  SW.renderUsers(box, [{ id: 1, username: 'a', email: 'a@x', role: 'editor', disabled: false, mfa: true, created_at: 'd' }, { id: 2, username: 'me', email: 'm@x', role: 'admin', disabled: false, mfa: true, created_at: 'd' }], 2);
  const rows = box.querySelectorAll('.list-item');
  const acts = r => [...r.querySelectorAll('button')].map(b => b.dataset.action);
  assert.deepEqual(acts(rows[0]), ['user-toggle', 'user-reset-mfa', 'user-send-reset', 'delete-user']);
  assert.deepEqual(acts(rows[1]), []);
  assert.equal(rows[1].querySelector('select').disabled, true); assert.equal(rows[0].querySelector('select').value, 'editor');
  for (const b of box.querySelectorAll('button')) assert.equal(b.getAttribute('onclick'), null);
});

// ---- location form: opening hours --------------------------------------------------------------------------------------------
function locationForm() {
  const days = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
  const fields = ['loc_id', 'name', 'phone', 'address', 'city', 'state', 'postal_code', 'country', 'email', 'website', 'latitude', 'longitude']
    .map(n => `<input name="${n}">`).join('') + days.map(d => `<input type="time" name="open_${d}"><input type="time" name="close_${d}"><input type="checkbox" name="closed_${d}">`).join('');
  const dom = new JSDOM(`<!doctype html><body><h4 id="loc-form-title"></h4><button id="loc-cancel" class="hidden"></button><form id="location-form" class="hidden">${fields}</form></body>`, { runScripts: 'outside-only', url: 'http://localhost/' });
  dom.window.eval(SRC);
  return { SW: dom.window.SW, form: dom.window.document.getElementById('location-form'), doc: dom.window.document };
}
test('hours: only days with both times and not marked closed are sent; none => null', () => {
  const { SW, form } = locationForm();
  assert.equal(SW.hoursFromForm(form), null);
  form.elements.open_monday.value = '09:00'; form.elements.close_monday.value = '17:30';
  form.elements.open_tuesday.value = '09:00';                                   // half-filled: ignored
  form.elements.open_wednesday.value = '08:00'; form.elements.close_wednesday.value = '12:00'; form.elements.closed_wednesday.checked = true;
  assert.equal(JSON.stringify(SW.hoursFromForm(form)), JSON.stringify({ monday: { open: '09:00', close: '17:30' } }));
});
test('editing a location fills the form from data without parsing HTML, shows hours and "closed" days', () => {
  const { SW, form, doc } = locationForm();
  const p = '<img src=x onerror=alert(1)>';
  SW.editLocation({ id: 7, name: p, phone: null, address: p, city: 'X', state: null, postal_code: '1', country: 'US', email: null, website: null, latitude: '1.5', longitude: '2.5', business_hours: { friday: { open: '10:00', close: '18:00' } } });
  assert.equal(form.elements.loc_id.value, '7'); assert.equal(form.elements.name.value, p); assert.equal(form.elements.phone.value, '');
  assert.equal(form.elements.open_friday.value, '10:00'); assert.equal(form.elements.closed_friday.checked, false); assert.equal(form.elements.closed_monday.checked, true);
  assert.equal(doc.getElementById('loc-form-title').textContent, 'Edit ' + p); assert.equal(doc.querySelectorAll('img').length, 0);
  assert.ok(!form.classList.contains('hidden'));
});

// ---- settings page ---------------------------------------------------------------------------------------------------------
function settingsData(p) {
  const row = (o) => Object.assign({ key: 'limits.crawl_seconds', label: 'Longest crawl', help: 'A crawl stops after this long.', unit: 'seconds', type: 'int', enum: null, min: 10, max: 900, value: 120, default: 120, source: 'default', locked: false, env: null, fallback: 'built-in default 120', secret: false, danger: false, danger_effects: [], apply: 'live', changed_by: null, changed_at: null }, o);
  return { encryption_ready: true,
    readonly: [{ key: 'db.pass', value: '(hidden)', source: 'file' }, { key: 'base_url', value: 'https://x.example', source: 'file' }],
    groups: [
      { id: 'mail', label: 'Mail & alerts', description: 'How mail works.', changed_count: 1, settings: [
        row({ key: 'mail.postal_url', label: p || 'Postal address', help: p || 'Where mail goes', type: 'url', unit: '', value: 'https://app.example.test', default: '', source: 'saved', danger: true, danger_effects: ['Clears the stored Postal API key; enter it again.'], changed_by: 'root', changed_at: '2026-11-15 10:00:00', fallback: 'built-in default ""' }),
        row({ key: 'mail.postal_key', label: 'Postal API key', type: 'secret', unit: '', value: { set: true }, default: null, secret: true, source: 'saved', fallback: 'built-in default (none)' }),
        row({ key: 'mail.from', label: 'From address', type: 'email', unit: '', value: 'a@example.test', default: '', source: 'env', locked: true, env: 'SW_MAIL_FROM' }) ] },
      { id: 'crawl', label: 'Crawling & jobs', description: '', changed_count: 0, settings: [ row({}), row({ key: 'enable_geocoding', label: 'Look up coordinates', type: 'bool', unit: '', value: false, default: false, min: null, max: null }) ] },
    ] };
}
function settingsPage(data) {
  const { SW, dom, box, doc } = (() => { const l = load(); return { SW: l.SW, dom: l.dom, box: l.box, doc: l.dom.window.document }; })();
  const st = SW.newSettingsState(); SW.renderSettings(box, data, st);
  return { SW, st, box, doc, data, redraw: () => SW.renderSettings(box, data, st) };
}
test('settings: hostile text in label/help/value/unit renders as text only', () => {
  const p = '<img src=x onerror=alert(1)>';
  const d = settingsData(p); d.groups[0].settings[0].unit = p; d.groups[0].settings[0].fallback = p; d.groups[0].settings[0].changed_by = p;
  const { box } = settingsPage(d);
  assert.equal(box.querySelectorAll('img,script,svg,iframe,style').length, 0);
  assert.ok(box.textContent.includes(p));
});
test('settings: secret rows show set/not set and never an input holding the value; Replace reveals an EMPTY password field', () => {
  const { box, redraw, st, SW } = settingsPage(settingsData());
  const row = box.querySelector('[data-setting-row="mail.postal_key"]');
  assert.ok(/set/i.test(row.textContent)); assert.equal(row.querySelector('input'), null);
  st.replacing['mail.postal_key'] = true; redraw();
  const inp = box.querySelector('[data-setting-row="mail.postal_key"] input'); assert.equal(inp.type, 'password'); assert.equal(inp.value, ''); assert.equal(inp.getAttribute('autocomplete'), 'new-password');
});
test('settings: locked rows are disabled and name their environment variable; saved rows offer Reset and say what it falls back to', () => {
  const { box } = settingsPage(settingsData());
  const locked = box.querySelector('[data-setting-row="mail.from"]');
  assert.ok(locked.querySelector('input').disabled); assert.ok(locked.textContent.includes('SW_MAIL_FROM'));
  const saved = box.querySelector('[data-setting-row="mail.postal_url"]');
  assert.ok(saved.querySelector('[data-action="settings-reset"]')); assert.ok(saved.textContent.includes('built-in default'));
  assert.equal(locked.querySelector('[data-action="settings-reset"]'), null);
});
test('settings: every group is a fieldset with a legend and every control has a label', () => {
  const { box } = settingsPage(settingsData());
  const fs = box.querySelectorAll('fieldset.settings-group'); assert.ok(fs.length >= 1); for (const f of fs) assert.ok(f.querySelector('legend'));
  for (const c of box.querySelectorAll('input:not([type=hidden]), select, textarea')) { assert.ok(c.getAttribute('aria-label') || (c.id && box.querySelector(`label[for="${c.id}"]`)), 'unlabelled control ' + (c.name || c.id)); }
});
test('settings: diffSettings lists only real changes, masks secrets, attaches danger effects', () => {
  const { SW, data } = settingsPage(settingsData());
  const d = SW.diffSettings(data, { 'limits.crawl_seconds': 120, 'mail.postal_url': 'https://other.example.test', 'mail.postal_key': 'NEW-SECRET-VALUE', 'enable_geocoding': true });
  const keys = d.changes.map(c => c.key).sort(); assert.equal(JSON.stringify(keys), JSON.stringify(['enable_geocoding', 'mail.postal_key', 'mail.postal_url']));
  const sec = d.changes.find(c => c.key === 'mail.postal_key'); assert.equal(sec.to, '(new value)'); assert.ok(!JSON.stringify(d).includes('NEW-SECRET-VALUE'));
  assert.equal(d.changes.find(c => c.key === 'mail.postal_url').effects.length, 1); assert.equal(d.changes.find(c => c.key === 'mail.postal_url').from, 'https://app.example.test');
});
test('settings: search matches label, key and env name; "only changed" hides defaults; group counts shown', () => {
  const { box, st, redraw } = settingsPage(settingsData());
  st.q = 'SW_MAIL_FROM'; redraw(); assert.ok(box.querySelector('[data-setting-row="mail.from"]')); assert.equal(box.querySelector('[data-setting-row="mail.postal_url"]'), null);
  st.q = 'crawl'; redraw(); assert.ok(box.querySelector('[data-setting-row="limits.crawl_seconds"]'));
  st.q = 'zzzz-nothing'; redraw(); assert.ok(/No setting matches/.test(box.textContent));
  st.q = ''; st.only = true; st.group = 'crawl'; redraw(); assert.ok(/Nothing here differs|No setting/.test(box.textContent));
  st.only = false; redraw(); assert.ok(box.querySelector('.settings-nav').textContent.includes('Mail & alerts'));
});
test('settings: the save bar names unsaved settings and clears after discard', () => {
  const { SW, st, data, doc } = settingsPage(settingsData());
  const bar = doc.createElement('div'); doc.body.append(bar);
  st.edits['limits.crawl_seconds'] = 60; SW.renderSettingsBar(bar, data, st);
  assert.ok(bar.textContent.includes('Longest crawl')); assert.ok(!bar.classList.contains('hidden'));
  st.edits = {}; SW.renderSettingsBar(bar, data, st); assert.ok(bar.classList.contains('hidden'));
});

test('dashboard: window text, card titles, order and hidden cards follow the stats response', () => {
  const dom = new JSDOM('<!doctype html><body><div id="view-dashboard"><div class="stats-grid" id="site-stats">'
    + ['seo', 'keywords', 'impressions', 'clicks'].map(c => `<div class="stat-card" data-card="${c}"><h3>${c}</h3><p id="stat-${c === 'seo' ? 'seo' : c}"></p></div>`).join('')
    + '</div><p id="dashboard-note"></p></div></body>', { runScripts: 'outside-only', url: 'http://localhost/' });
  dom.window.eval(SRC);
  dom.window.SW.renderDashboard({ seo_score: 80, total_keywords: 1, impressions: 2, clicks: 3, includes_sample_data: false, recent_activity: [], window_days: 7, cards: ['clicks', 'seo'] });
  const d = dom.window.document;
  assert.equal(d.getElementById('dashboard-note').textContent, 'Showing the last 7 days.');
  assert.equal(d.querySelector('[data-card=clicks] h3').textContent, 'Clicks (7d)');
  const order = [...d.querySelectorAll('.stat-card')].filter(c => !c.classList.contains('hidden')).map(c => c.dataset.card);
  assert.equal(JSON.stringify(order), JSON.stringify(['clicks', 'seo']));
  assert.ok(d.querySelector('[data-card=keywords]').classList.contains('hidden'));
});

test('settings: a non-secret value from the config file offers "Save this value here"; only secrets say "encrypted storage"', () => {
  const d = settingsData(); d.groups[0].settings.push({ key: 'contact', label: 'Contact', help: 'h', unit: '', type: 'string', enum: null, min: null, max: null, value: 'x', default: '', source: 'file', locked: false, env: null, fallback: 'config file value "x"', secret: false, danger: false, danger_effects: [], apply: 'live', changed_by: null, changed_at: null });
  d.groups[0].settings.push({ key: 'gemini.api_key', label: 'Gemini', help: 'h', unit: '', type: 'secret', enum: null, min: null, max: null, value: { set: true }, default: null, source: 'file', locked: false, env: null, fallback: 'config file value (set)', secret: true, danger: false, danger_effects: [], apply: 'live', changed_by: null, changed_at: null });
  const { box } = settingsPage(d);
  assert.ok(box.querySelector('[data-setting-row="contact"] [data-action="settings-promote"]').textContent.includes('Save this value here'));
  assert.ok(box.querySelector('[data-setting-row="gemini.api_key"] [data-action="settings-promote"]').textContent.includes('encrypted storage'));
});

test('settings: SMTP fields are hidden while Postal is chosen (and the other way round); searching still finds them', () => {
  const d = settingsData();
  const drv = { key: 'mail.driver', label: 'Mail method', help: '', unit: '', type: 'enum', enum: ['smtp', 'postal'], min: null, max: null, value: 'postal', default: 'smtp', source: 'saved', locked: false, secret: false, danger: false, danger_effects: [], show_when: null, env: 'SW_MAIL_DRIVER' };
  const host = Object.assign({}, d.groups[0].settings[0], { key: 'mail.host', label: 'SMTP server', value: 'smtp.example.test', type: 'string', show_when: ['mail.driver', 'smtp'] });
  d.groups[0].settings[0].show_when = ['mail.driver', 'postal']; d.groups[0].settings.unshift(drv, host);
  const { box, st, redraw } = settingsPage(d);
  assert.ok(box.querySelector('[data-setting-row="mail.postal_url"]')); assert.equal(box.querySelector('[data-setting-row="mail.host"]'), null);
  st.edits['mail.driver'] = 'smtp'; redraw();
  assert.ok(box.querySelector('[data-setting-row="mail.host"]')); assert.equal(box.querySelector('[data-setting-row="mail.postal_url"]'), null);
  st.edits = {}; st.q = 'SMTP server'; redraw(); assert.ok(box.querySelector('[data-setting-row="mail.host"]'));
});

test('result checks are labelled in words (Pass / Fix), not emoji, and the label is text a screen reader can read', () => {
  const { SW, box } = load();
  SW.renderSeoResults(box, seoData('x'));
  assert.ok(!/[✅⚠❌]/u.test(box.textContent), 'no emoji status marks');
  const tags = [...box.querySelectorAll('.check')].map(n => n.textContent + ':' + n.className);
  assert.ok(tags.some(t => t.startsWith('Pass:') && t.includes('check-ok')), 'a passing check says Pass');
  assert.ok(tags.some(t => t.startsWith('Fix:') && t.includes('check-warn')), 'a failing check says Fix (description_optimal is false in the fixture)');
  assert.ok(/HTTPS \(final URL\)Yes/.test(box.textContent) && /Structured data \(JSON-LD\)No/.test(box.textContent), 'Yes/No answers are plain words');
  box.replaceChildren();
  SW.renderImageResults(box, { images: [{ src: 'a', has_alt: false, size: 10, dimensions: '1x1', optimized: null }, { src: 'b', has_alt: true, size: 10, dimensions: '1x1', optimized: true }], found: 2, skipped: 0, truncated: false, limit: 5 });
  assert.ok(!/[✅⚠❌]/u.test(box.textContent));
  assert.ok(box.querySelector('.check-warn') && box.querySelector('.check-ok'));
});

test('overview: one row per site with score, search numbers and 404s; "no data" is a dash, not 0; the site name picks that site', () => {
  const { SW, box } = load();
  SW.renderOverview(box, { sites: [
    { id: 4, name: 'Blog', base_url: 'https://blog.example', plugin: true, last_score: 70, last_analyzed_at: '2026-11-17 01:00:00', impressions: 1500, clicks: 20, not_found: 3, watched: 4, down: 1 },
    { id: 5, name: 'Shop', base_url: 'https://shop.example', plugin: false, last_score: null, last_analyzed_at: null, impressions: null, clicks: null, not_found: 0 }] });
  const rows = [...box.querySelectorAll('tbody tr')];
  assert.equal(rows.length, 2);
  assert.match(rows[0].textContent, /Blog/); assert.match(rows[0].textContent, /70/); assert.match(rows[0].textContent, /1,500/);
  assert.match(rows[1].textContent, /Shop/); assert.doesNotMatch(rows[1].textContent, /\b0\b.*\b0\b.*\b0\b/);
  assert.equal(rows[1].querySelectorAll('td')[1].textContent, '–', 'no score yet is a dash');
  assert.match(rows[0].textContent, /4.*1 down/); assert.equal(rows[1].querySelectorAll('td')[2].textContent, '–', 'nothing watched is a dash');
  const pick = rows[0].querySelector('[data-pick-site]'); assert.equal(pick.dataset.pickSite, '4');
  box.replaceChildren(); SW.renderOverview(box, { sites: [] });
  assert.match(box.textContent, /No sites yet/);
});
test('overview: sites that need you come first; the fine ones fold under "N sites are fine"', () => {
  const { dom, SW, box } = load(); const doc = dom.window.document;
  doc.body.insertAdjacentHTML('beforeend', '<div id="network-stats"></div><div id="forum-list"></div><div id="gallery-list"></div><span id="fg-note"></span>');
  const mk = (id, down) => ({ id, name: 'S' + id, base_url: 'https://s' + id + '.example', plugin: true, down, updates: [], watched: 0 });
  SW.renderOverview(box, { sites: [mk(1, 0), mk(2, 2), mk(3, 0)] }, 'table');
  const d = box.querySelector('details.fine-sites'); assert.match(d.querySelector('summary').textContent, /^2 sites are fine$/); assert.ok(!d.hasAttribute('open'));
  assert.equal(box.querySelector('.table-wrap tbody tr').textContent.includes('S2'), true); assert.equal(d.querySelectorAll('tbody tr').length, 2);
  box.replaceChildren(); SW.renderOverview(box, { sites: [mk(1, 0)] }, 'table');
  assert.ok(box.querySelector('details.fine-sites').hasAttribute('open')); assert.match(box.textContent, /1 site is fine/);
});
test('overview: the second view is one card per site with the same numbers; a site that needs you is marked; the totals and forum and gallery cards fill in', () => {
  const { dom, SW, box } = load(); const doc = dom.window.document;
  doc.body.insertAdjacentHTML('beforeend', '<div id="network-stats"></div><div id="forum-list"></div><div id="gallery-list"></div>');
  const sites = [
    { id: 4, name: 'Blog', base_url: 'https://blog.example', plugin: true, last_score: 70, impressions: 1500, clicks: 20, not_found: 3, watched: 4, down: 1, updates: [], sessions: 120, sessions_prev: 100, visits: 900, visits_prev: 1000, forum: null, gallery: null },
    { id: 5, name: 'Forum', base_url: 'https://f.example', plugin: false, last_score: null, impressions: null, clicks: null, not_found: 0, watched: 0, down: 0, updates: ['Discourse 3.5.0'], sessions: null, sessions_prev: null, visits: null, visits_prev: null, forum: { version: '3.4.0', behind: 1, problems: 2, members: 50, topics: 9, new_topics: 3, new_posts: 8, active: 5 }, gallery: null },
    { id: 6, name: 'Photos', base_url: 'https://p.example', plugin: false, last_score: 80, impressions: 5, clicks: 1, not_found: 0, watched: 0, down: 0, updates: [], sessions: 30, sessions_prev: 0, visits: null, visits_prev: null, forum: null, gallery: { version: '15.0', update: false, photos: 400, albums: 12, scanned: true, no_title: 300, no_description: 350, no_tags: 10 } }];
  SW.renderOverview(box, { sites }, 'cards');
  const cards = [...box.querySelectorAll('.site-card')];
  assert.equal(cards.length, 3);
  assert.ok(cards[0].classList.contains('site-card-attn') && cards[1].classList.contains('site-card-attn') && !cards[2].classList.contains('site-card-attn'));
  assert.match(cards[0].textContent, /120/); assert.match(cards[0].textContent, /\+20% vs the week before/); assert.match(cards[2].textContent, /new/);
  assert.equal(cards[0].querySelector('[data-pick-site]').dataset.pickSite, '4');
  assert.ok(box.querySelector('[data-action="overview-view"][data-mode="table"]'));
  const tiles = doc.getElementById('network-stats').textContent;
  assert.match(tiles, /150/, 'Google Analytics total adds the sites that have it'); assert.match(tiles, /2 of 3 sites/); assert.match(tiles, /Sites that need you/); assert.match(tiles, /300/);
  assert.match(doc.getElementById('forum-list').textContent, /Forum.*1 version behind.*2 problems/s);
  assert.match(doc.getElementById('gallery-list').textContent, /Photos.*300 without a title/s);
  box.replaceChildren(); SW.renderOverview(box, { sites }, 'table');
  assert.equal(box.querySelectorAll('tbody tr').length, 3); assert.equal(SW.weekChange(5, 0), 'new'); assert.equal(SW.weekChange(null, 4), '');
});
test('page views counted on the site: each state says what to do; counts show the week, the trend and the pages as text', () => {
  const { SW, box } = load();
  SW.renderVisits(box, {}, 0); assert.match(box.textContent, /Choose a site/);
  SW.renderVisits(box, { state: 'not_allowed' }, 4); assert.match(box.textContent, /tick "Visit counts"/);
  SW.renderVisits(box, { state: 'unsupported' }, 4); assert.match(box.textContent, /older than 1\.4/);
  SW.renderVisits(box, { state: 'ok', days: [] }, 4); assert.match(box.textContent, /no page views have been counted yet/);
  const hostile = '<img src=x onerror=alert(1)>';
  SW.renderVisits(box, { state: 'ok', fetched_at: '2026-11-29 10:00:00', week: { cur: 30, prev: 20 }, days: [['2026-11-27', 10], ['2026-11-28', 20]], pages: [['/hello/', 25], [hostile, 5]] }, 4);
  assert.match(box.textContent, /Page views, last 7 days: 30/); assert.match(box.textContent, /\+50%/); assert.match(box.textContent, /\/hello\//); assert.ok(box.textContent.includes(hostile));
  assert.equal(box.querySelectorAll('img,script').length, 0);
  assert.match(box.textContent, /signed-in users, bots and visitors who send Do Not Track are left out/);
});
test('overview text is inert even for hostile site names', () => {
  const { SW, box } = load();
  for (const p of PAYLOADS) {
    box.replaceChildren(); SW.renderOverview(box, { sites: [{ id: 1, name: p, base_url: p, plugin: true, last_score: 1, last_analyzed_at: p, impressions: 1, clicks: 1, not_found: 1 }] });
    assertInert(box, p, 'overview'); assert.ok(box.textContent.includes(p));
  }
});
test('sites list: a site without the plugin says so and offers no Sync or New secret', () => {
  const { SW, box } = load();
  SW.renderSites(box, [{ id: 1, name: 'Blog', base_url: 'https://b.example', last_status: 'ok', last_sync_at: null, plugin_version: '1.0', last_error: null, sync_enabled: 1 },
    { id: 2, name: 'Shop', base_url: 'https://s.example', last_status: 'never', last_sync_at: null, plugin_version: null, last_error: null, sync_enabled: 0 }]);
  const items = [...box.querySelectorAll('.list-item')];
  assert.ok(items[0].querySelector('[data-action="site-sync"]') && items[0].querySelector('[data-action="site-rotate"]'));
  assert.ok(!items[0].querySelector('details.row-more [data-action="site-sync"]') && !items[0].querySelector('details.row-more [data-action="site-profile"]'), 'Setup guide and Sync now stay in view');
  assert.ok(items[0].querySelector('details.row-more [data-action="site-rotate"]') && items[0].querySelector('details.row-more [data-action="delete-site"]'), 'the rest is behind More');
  assert.ok(!items[1].querySelector('[data-action="site-sync"]') && !items[1].querySelector('[data-action="site-rotate"]'));
  assert.ok(items[1].querySelector('[data-action="delete-site"]'), 'it can still be removed');
  assert.match(items[1].textContent, /no plugin/i);
  assert.ok(!items[1].querySelector('[data-action="discourse-open"]') && !items[1].querySelector('[data-action="piwigo-open"]'), 'no connector buttons for a site that is neither');
});
test('sites list: a Discourse or Piwigo button appears only on a site detected as running it (or already connected), never both by default; the platform is shown as text', () => {
  const { SW, box } = load();
  const base = { base_url: 'https://x.example', last_status: 'never', last_sync_at: null, plugin_version: null, last_error: null, sync_enabled: 0 };
  SW.renderSites(box, [{ ...base, id: 1, name: 'Forum', platform: 'Discourse', discourse: true, piwigo: false }, { ...base, id: 2, name: 'Gallery', platform: 'Piwigo', discourse: false, piwigo: true },
    { ...base, id: 3, name: 'Old', platform: null, discourse: true, piwigo: false }, { ...base, id: 4, name: 'Other', platform: 'Ghost', discourse: false, piwigo: false }, { ...base, id: 5, name: 'WP', platform: 'WordPress', sync_enabled: 1, discourse: false, piwigo: false }]);
  const acts = [...box.querySelectorAll('.list-item')].map(i => [...i.querySelectorAll('[data-action]')].map(b => b.dataset.action).filter(a => /^(discourse|piwigo)-open$/.test(a)));
  assert.deepEqual(acts, [['discourse-open'], ['piwigo-open'], ['discourse-open'], [], []]);
  assert.match(box.querySelectorAll('.list-item')[1].textContent, /built with Piwigo/); assert.ok(!/built with/.test(box.querySelectorAll('.list-item')[2].textContent));
  const plug = [...box.querySelectorAll('.list-item')].map(i => !!i.querySelector('[data-action="site-enable-plugin"]')); assert.deepEqual(plug, [false, false, false, false, false], 'only a WordPress site WITHOUT the plugin is offered Connect plugin');
  box.replaceChildren(); SW.renderSites(box, [{ ...base, id: 1, name: 'A', platform: 'WordPress', discourse: false, piwigo: false }, { ...base, id: 2, name: 'B', platform: 'WordPress', sync_enabled: 1, discourse: false, piwigo: false }]); assert.deepEqual([...box.querySelectorAll('.list-item')].map(i => !!i.querySelector('[data-action="site-enable-plugin"]')), [true, false]); 
  box.replaceChildren(); SW.renderSites(box, [{ ...base, id: 1, name: 'Tied', platform: 'WordPress', host_account: 'Main', discourse: false, piwigo: false }, { ...base, id: 2, name: 'Loose', platform: 'WordPress', host_account: null, discourse: false, piwigo: false }]); assert.deepEqual([...box.querySelectorAll('.list-item')].map(x => !!x.querySelector('[data-action="host-plugin"]')), [false, true], 'the plugin-on-host (sorted by name: Loose, Tied) button is only for a site tied to a host');
  const p = '<img src=x onerror=alert(1)>'; box.replaceChildren(); SW.renderSites(box, [{ ...base, id: 1, name: p, platform: p, discourse: true, piwigo: true }]); assert.equal(box.querySelectorAll('img').length, 0); assert.ok(box.textContent.includes(p));
});
test('sites list: Mark as alias / Not an alias under More, an alias badge, and no host facts line for an alias', () => {
  const { SW, box } = load();
  const base = { base_url: 'https://x.example', last_status: 'never', last_sync_at: null, plugin_version: null, last_error: null, sync_enabled: 0 };
  SW.renderSites(box, [{ ...base, id: 1, name: 'Plain' }, { ...base, id: 2, name: 'Alias', is_alias: 1 }]);
  const it = [...box.querySelectorAll('.list-item')].reverse(), btn = i => i.querySelector('[data-action="site-alias"]');   // listed by name: Alias, then Plain
  assert.equal(btn(it[0]).textContent, 'Mark as alias'); assert.equal(btn(it[1]).textContent, 'Not an alias');
  SW.setSiteView('alias', 'yes'); assert.deepEqual([...box.querySelectorAll('.list-item strong')].map(x => x.textContent), ['Alias']);
  SW.setSiteView('alias', 'no'); assert.deepEqual([...box.querySelectorAll('.list-item strong')].map(x => x.textContent), ['Plain']);
  SW.setSiteView('alias', ''); SW.setSiteView('sort', 'alias'); assert.deepEqual([...box.querySelectorAll('.list-item strong')].map(x => x.textContent), ['Alias', 'Plain']); SW.setSiteView('sort', 'name');
  assert.ok(!/alias/.test(it[0].textContent.replace('Mark as alias', ''))); assert.match(it[1].textContent, /only its domain expiry is watched/);
});
test('Search Console: every account is listed with how many properties it sees; each site has a row whose list holds the properties of ALL accounts, grouped by account; the current link is selected; Save and Import now act on the site', () => {
  const { SW, box } = load();
  const state = { configured: true, redirect_uri: 'x', accounts: [{ id: 1, label: 'Personal', status: 'ok', error: null, properties: [{ site_url: 'sc-domain:blog.example', permission: 'siteOwner' }, { site_url: 'https://shop.example/', permission: 'siteFullUser' }] },
    { id: 2, label: 'Work', status: 'ok', error: null, properties: [{ site_url: 'sc-domain:other.example', permission: 'siteOwner' }] }],
    links: [{ connection_id: 9, site_id: 5, account_id: 2, property_url: 'sc-domain:other.example', last_sync_at: '2026-11-28 10:00:00', last_status: 'ok', last_error: null, rows_synced: 3 }] };
  SW.renderGsc(box, state, [{ id: 4, name: 'Blog', base_url: 'https://blog.example' }, { id: 5, name: 'Shop', base_url: 'https://shop.example' }, { id: 6, name: 'Nothing', base_url: 'https://nothing.example' }]);
  assert.match(box.textContent, /Personal.*2 properties visible/s); assert.match(box.textContent, /Work.*1 property visible/s);
  assert.deepEqual([...box.querySelectorAll('[data-action="gsc-disconnect"]')].map(b => b.dataset.id), ['1', '2']); assert.ok(box.querySelector('[data-action="gsc-connect"]'));
  const sel = id => box.querySelector('#gsc-link-' + id);
  assert.deepEqual([...sel(4).options].map(o => o.value), ['', '1|sc-domain:blog.example', '1|https://shop.example/', '2|sc-domain:other.example']); assert.deepEqual([...sel(4).querySelectorAll('optgroup')].map(g => g.label), ['Personal', 'Work']);
  assert.equal(sel(5).value, '2|sc-domain:other.example', 'the saved link wins over the address match'); assert.match(box.querySelectorAll('tbody tr')[1].textContent, /ok.*2026-11-28 10:00:00 UTC/s);
  assert.equal(sel(4).value, '1|sc-domain:blog.example', 'an unlinked site is preselected with the property that matches its address'); assert.match(box.querySelectorAll('tbody tr')[0].textContent, /Suggested: it matches this site's address/);
  assert.equal(sel(6).value, '', 'nothing matches: not linked'); assert.match(box.querySelectorAll('tbody tr')[2].textContent, /Not linked/);
  assert.deepEqual([...box.querySelectorAll('tbody [data-action]')].map(b => [b.dataset.action, b.dataset.id]), [['gsc-link-save', '4'], ['gsc-link-save', '5'], ['gsc-sync', '9'], ['gsc-link-save', '6']]);
  box.replaceChildren(); SW.renderGsc(box, { ...state, accounts: [state.accounts[0], { id: 3, label: 'Personal again', status: 'ok', error: null, same_as: 'Personal', properties: state.accounts[0].properties }], links: [] }, [{ id: 4, name: 'Blog', base_url: 'https://blog.example' }]);
  assert.match(box.querySelector('.alert-warn').textContent, /same properties as "Personal".*same Google account signed in twice.*Merge/s); assert.equal(box.querySelectorAll('.alert-warn').length, 1, 'only the duplicate is flagged');
  box.replaceChildren(); SW.renderGsc(box, { ...state, accounts: [{ id: 1, label: 'Old', status: 'reauth', error: 'Google access was revoked or expired; connect again.', properties: [] }], links: [] }, [{ id: 4, name: 'Blog', base_url: 'https://blog.example' }]);
  assert.match(box.textContent, /needs sign-in again/); assert.match(box.querySelector('.alert-error').textContent, /revoked or expired/); assert.equal(box.querySelector('#gsc-link-4').options.length, 1, 'only "Not linked" while the account cannot be read');
  box.replaceChildren(); SW.renderGsc(box, { configured: true, redirect_uri: 'x', accounts: [], links: [] }, [{ id: 4, name: 'Blog', base_url: 'https://blog.example' }]); assert.match(box.textContent, /No Google account connected yet/); assert.equal(box.querySelector('table'), null, 'no table without an account'); assert.match(box.querySelector('[data-action="gsc-connect"]').textContent, /Connect Google Search Console/);
  box.replaceChildren(); SW.renderGsc(box, { configured: false, redirect_uri: 'https://h/api/gsc/callback', accounts: [], links: [] }, []); assert.match(box.textContent, /Not configured yet/); assert.equal(box.querySelector('[data-action="gsc-connect"]'), null);
});
test('Search Console: the property that matches the site is preselected (domain property first; www and non-www are one site)', () => {
  const { SW, box } = load();
  const mk = props => ({ configured: true, redirect_uri: 'x', accounts: [{ id: 1, label: 'A', status: 'ok', error: null, properties: props }], links: [] });
  const props = [{ site_url: 'https://other.example/', permission: 'owner' }, { site_url: 'https://www.shop.example/', permission: 'owner' }, { site_url: 'sc-domain:shop.example', permission: 'owner' }];
  SW.renderGsc(box, mk(props), [{ id: 5, name: 'Shop', base_url: 'https://www.shop.example' }]); assert.equal(box.querySelector('#gsc-link-5').value, '1|sc-domain:shop.example');
  box.replaceChildren(); SW.renderGsc(box, mk(props.slice(0, 2)), [{ id: 5, name: 'Shop', base_url: 'https://shop.example' }]); assert.equal(box.querySelector('#gsc-link-5').value, '1|https://www.shop.example/');
  box.replaceChildren(); SW.renderGsc(box, mk(props.slice(0, 1)), [{ id: 5, name: 'Shop', base_url: 'https://shop.example' }]); assert.equal(box.querySelector('#gsc-link-5').value, ''); assert.doesNotMatch(box.textContent, /Suggested/);
});

const watchItem = (o = {}) => Object.assign({ id: 3, site: 'Corner', url: 'https://w.example/', label: 'Home', interval_hours: 24, enabled: true, last_run_at: '2026-11-17 02:00:00',
  next_run_at: '2026-11-18 02:00:00', last_score: 72, last_status: 'ok', last_error: null, fail_count: 0, trend: [60, 65, 72] }, o);
test('watchlist: status, score with a trend line, and actions only for people who can edit', () => {
  const { SW, box } = load();
  SW.renderWatchlist(box, { items: [watchItem(), watchItem({ id: 4, url: 'https://d.example/', label: '', last_status: 'down', last_error: 'The site answered with HTTP 503', last_score: 80, fail_count: 3 }),
    watchItem({ id: 5, url: 'https://n.example/', last_status: 'new', last_score: null, trend: [], last_run_at: null }), watchItem({ id: 6, url: 'https://p.example/', enabled: false })] }, true);
  const rows = [...box.querySelectorAll('tbody tr')];
  assert.equal(rows.length, 4);
  assert.match(rows[0].textContent, /OK/); assert.match(rows[0].textContent, /72/); assert.match(rows[0].textContent, /Home/);
  assert.match(rows[1].textContent, /Down/); assert.match(rows[1].textContent, /HTTP 503/);
  assert.match(rows[2].textContent, /waiting for the first check/i); assert.doesNotMatch(rows[2].textContent, /\b0\b/);
  assert.match(rows[3].textContent, /Paused/);
  const spark = rows[0].querySelector('svg.spark'); assert.ok(spark); assert.equal(spark.getAttribute('role'), 'img'); assert.match(spark.getAttribute('aria-label'), /60, 65, 72/);
  assert.equal(spark.querySelector('polyline').getAttribute('points').trim().split(/\s+/).length, 3);
  assert.equal(rows[2].querySelector('svg'), null, 'no trend yet, no chart');
  for (const a of ['watch-run', 'watch-toggle', 'delete-watch', 'watch-history']) assert.ok(rows[0].querySelector('[data-action="' + a + '"]'), a);
  assert.equal(rows[0].querySelector('[data-action="watch-toggle"]').textContent, 'Pause'); assert.equal(rows[3].querySelector('[data-action="watch-toggle"]').textContent, 'Resume');
  box.replaceChildren(); SW.renderWatchlist(box, { items: [watchItem()] }, false);
  assert.ok(box.querySelector('[data-action="watch-history"]')); for (const a of ['watch-run', 'watch-toggle', 'delete-watch']) assert.equal(box.querySelector('[data-action="' + a + '"]'), null, a);
  box.replaceChildren(); SW.renderWatchlist(box, { items: [] }, true); assert.match(box.textContent, /Nothing is watched yet/);
});
test('watchlist: hostile text is shown as text only', () => {
  const { SW, box } = load();
  for (const p of PAYLOADS) {
    box.replaceChildren(); SW.renderWatchlist(box, { items: [watchItem({ url: p, label: p, site: p, last_error: p, last_status: 'down' })] }, true);
    const bad = box.querySelectorAll('img,script,iframe,object,embed,style,link,form,input,base,meta');
    assert.equal(bad.length, 0, 'injected element for ' + p);
    for (const n of box.querySelectorAll('*')) for (const a of n.attributes) assert.ok(!/^on/i.test(a.name) && !/^\s*javascript:/i.test(a.value), 'attribute ' + a.name);
    assert.ok(box.textContent.includes(p));
  }
});
test('watch history: a table of dates, scores and fetch times; empty says so', () => {
  const { SW, box } = load();
  SW.renderWatchHistory(box, { points: [{ at: '2026-11-16 02:00:00', score: 60, load_time: 0.4, word_count: 700, noindex: false, title_length: 45 }, { at: '2026-11-17 02:00:00', score: 72, load_time: 0.3, word_count: 710, noindex: true, title_length: 45 }] });
  const rows = [...box.querySelectorAll('tbody tr')]; assert.equal(rows.length, 2);
  assert.match(rows[0].textContent, /2026-11-17/, 'newest first'); assert.match(rows[0].textContent, /noindex/i);
  box.replaceChildren(); SW.renderWatchHistory(box, { points: [] }); assert.match(box.textContent, /No checks yet/);
});
test('analysis result offers "Watch this page" to people who can edit, with the analysed address in a data attribute', () => {
  const { SW, box } = load();
  SW.renderSeoResults(box, seoData('x'), { canWatch: true });
  const b = box.querySelector('[data-action="watch-add"]'); assert.ok(b); assert.equal(b.dataset.url, 'x');
  box.replaceChildren(); SW.renderSeoResults(box, seoData('x'));
  assert.equal(box.querySelector('[data-action="watch-add"]'), null);
});

const auditRow = (o = {}) => Object.assign({ id: 8, project_id: 2, site: 'Corner', base_url: 'https://c.example', status: 'done', pages: 41, error: null, created_at: '2026-11-17 02:00:00',
  finished_at: '2026-11-17 02:03:00', by_severity: { high: 2, medium: 5, low: 9 }, new: 3, fixed: 1, avg_score: 74 }, o);
test('audit list: counts by severity, what changed since last time, state of a running or failed audit, and actions by role', () => {
  const { SW, box } = load();
  SW.renderSiteAudits(box, { audits: [auditRow(), auditRow({ id: 9, status: 'running', by_severity: null, new: null, fixed: null, pages: 0 }), auditRow({ id: 10, status: 'failed', error: 'No page of the site could be read.', by_severity: null }),
    auditRow({ id: 11, by_severity: { high: 0, medium: 0, low: 0 }, new: null, fixed: null })] }, true);
  const rows = [...box.querySelectorAll('tbody tr')]; assert.equal(rows.length, 4);
  assert.match(rows[0].textContent, /Corner/); assert.match(rows[0].textContent, /41/); assert.match(rows[0].textContent, /2 high/); assert.match(rows[0].textContent, /3 new.*1 fixed/);
  assert.match(rows[1].textContent, /Running/i); assert.match(rows[2].textContent, /Failed/); assert.match(rows[2].textContent, /No page of the site could be read/);
  assert.match(rows[3].textContent, /No issues/); assert.doesNotMatch(rows[3].textContent, /new/);
  for (const a of ['audit-view', 'delete-audit']) assert.ok(rows[0].querySelector('[data-action="' + a + '"]'), a);
  assert.equal(rows[1].querySelector('[data-action="audit-view"]'), null, 'nothing to view yet while it runs');
  box.replaceChildren(); SW.renderSiteAudits(box, { audits: [auditRow()] }, false); assert.ok(box.querySelector('[data-action="audit-view"]')); assert.equal(box.querySelector('[data-action="delete-audit"]'), null);
  box.replaceChildren(); SW.renderSiteAudits(box, { audits: [] }, true); assert.match(box.textContent, /No audits yet/);
});
test('audit report: summary, issue types worst first with advice and a button to list them, note when it stopped early', () => {
  const { SW, box } = load();
  const data = { audit: { id: 8, base_url: 'https://c.example', status: 'done', pages: 41, stopped_early: 1, summary: { pages: 41, avg_score: 74, new: 3, fixed: 1, by_severity: { high: 2, medium: 5, low: 9 } } },
    types: [{ code: 'broken_link', severity: 'high', title: 'Broken internal link', advice: 'Fix or remove the link.', count: 2 }, { code: 'thin_content', severity: 'medium', title: 'Very little content', advice: 'Add content.', count: 5 }] };
  SW.renderSiteAuditReport(box, data);
  assert.match(box.textContent, /41 pages/); assert.match(box.textContent, /74/); assert.match(box.textContent, /stopped early/i); assert.match(box.textContent, /3 new/);
  const rows = [...box.querySelectorAll('tbody tr')]; assert.equal(rows.length, 2); assert.match(rows[0].textContent, /High/); assert.match(rows[0].textContent, /Broken internal link/); assert.match(rows[0].textContent, /Fix or remove the link/);
  const b = rows[0].querySelector('[data-action="audit-issues"]'); assert.ok(b); assert.equal(b.dataset.code, 'broken_link'); assert.equal(b.dataset.id, '8');
  box.replaceChildren(); SW.renderSiteAuditReport(box, { audit: { id: 1, status: 'done', pages: 3, stopped_early: 0, summary: { pages: 3, avg_score: 90, new: null, fixed: null, by_severity: { high: 0, medium: 0, low: 0 } } }, types: [] });
  assert.match(box.textContent, /No issues found/); assert.doesNotMatch(box.textContent, /stopped early/i);
});
test('audit issues and worst pages render as tables; hostile text stays text', () => {
  const { SW, box } = load();
  for (const p of PAYLOADS) {
    box.replaceChildren(); SW.renderSiteAuditIssues(box, { issues: [{ code: 'broken_link', severity: 'high', url: p, detail: p }] });
    assert.equal(box.querySelectorAll('img,script,iframe,object,embed,style,link,form,input,base,meta,svg').length, 0, p); assert.ok(box.textContent.includes(p));
    box.replaceChildren(); SW.renderSiteAuditPages(box, { pages: [{ url: p, title: p, title_len: 1, desc_len: 1, h1_count: 1, word_count: 1000, noindex: 1, score: 55, load_ms: 300, inbound: 0 }] });
    assert.equal(box.querySelectorAll('img,script,iframe,object,embed,style,link,form,input,base,meta,svg').length, 0, p); assert.ok(box.textContent.includes(p));
  }
  box.replaceChildren(); SW.renderSiteAuditPages(box, { pages: [{ url: 'https://c.example/', title: 'T', title_len: 1, desc_len: 1, h1_count: 1, word_count: 1000, noindex: 1, score: 55, load_ms: 300, inbound: 4 }] });
  assert.match(box.textContent, /55/); assert.match(box.textContent, /1,000/); assert.match(box.textContent, /noindex/i);
  box.replaceChildren(); SW.renderSiteAuditIssues(box, { issues: [] }); assert.match(box.textContent, /Nothing to list/);
});

test('redirect suggestions: one button per suggested page with its match strength, the data an Accept needs, and clear messages when there is nothing to show', () => {
  const { SW, box } = load();
  const data = { has_inventory: true, source: 'audit', unmatched: 4, items: [{ id: 1, project_id: 2, uri: '/old/blue-widget', hits: 9,
    suggestions: [{ target: '/products/blue-widget', score: 85, reason: 'Same page name in a different folder' }, { target: '/products', score: 40, reason: 'Closest section page (low confidence)' }] }] };
  SW.renderRedirectSuggestions(box, data, true);
  const rows = [...box.querySelectorAll('tbody tr')]; assert.equal(rows.length, 1);
  assert.match(rows[0].textContent, /\/old\/blue-widget/); assert.match(rows[0].textContent, /9/);
  const btns = [...rows[0].querySelectorAll('[data-action="redirect-accept"]')]; assert.equal(btns.length, 2);
  assert.equal(btns[0].dataset.uri, '/old/blue-widget'); assert.equal(btns[0].dataset.target, '/products/blue-widget'); assert.equal(btns[0].dataset.project, '2');
  assert.match(rows[0].textContent, /85%/); assert.match(rows[0].textContent, /low confidence/i); assert.match(box.textContent, /4 more.*no good match/i);
  box.replaceChildren(); SW.renderRedirectSuggestions(box, data, false); assert.equal(box.querySelectorAll('[data-action="redirect-accept"]').length, 0, 'viewers see the suggestion but cannot accept'); assert.match(box.textContent, /\/products\/blue-widget/);
  box.replaceChildren(); SW.renderRedirectSuggestions(box, { has_inventory: false, source: 'none', unmatched: 0, items: [] }, true);
  assert.match(box.textContent, /run a site audit/i); assert.ok(box.querySelector('[data-goto="site-audit"]'));
  box.replaceChildren(); SW.renderRedirectSuggestions(box, { has_inventory: true, source: 'sitemap', unmatched: 0, items: [] }, true); assert.match(box.textContent, /Nothing to suggest/);
});
test('redirect suggestions: hostile paths stay text', () => {
  const { SW, box } = load();
  for (const p of PAYLOADS) {
    box.replaceChildren(); SW.renderRedirectSuggestions(box, { has_inventory: true, source: 'audit', unmatched: 0, items: [{ id: 1, project_id: 0, uri: p, hits: 1, suggestions: [{ target: p, score: 70, reason: p }] }] }, true);
    assert.equal(box.querySelectorAll('img,script,iframe,object,embed,style,link,form,input,base,meta,svg').length, 0, p); assert.ok(box.textContent.includes(p));
  }
});

const opp = (o = {}) => Object.assign({ type: 'ctr_gap', project_id: 1, site: 'Shop', query: 'blue widgets', page: 'https://s.example/blue', impressions: 1000, clicks: 30, ctr: 3, position: 3, potential_clicks: 80, advice: 'Rewrite the title.' }, o);
test('opportunities: a plain-words label per type, what could be gained, the numbers, advice; the note says it is an estimate', () => {
  const { SW, box } = load();
  SW.renderOpportunities(box, { has_data: true, summary: { ctr_gap: 1, striking_distance: 1, cannibalisation: 1, falling: 1, potential_clicks: 190 }, note: 'Potential clicks are a rough estimate.', last_sync_at: '2026-11-17 02:00:00',
    items: [opp(), opp({ type: 'striking_distance', query: 'green widgets', position: 12, potential_clicks: 60 }),
      opp({ type: 'cannibalisation', query: 'red widgets', other_pages: ['https://s.example/r2'], potential_clicks: 0 }), opp({ type: 'falling', query: 'old kw', page: '', previous_clicks: 100, clicks: 30, ctr: 0, position: 0, potential_clicks: 70 })] });
  const rows = [...box.querySelectorAll('tbody tr')]; assert.equal(rows.length, 4);
  assert.match(box.textContent, /4 opportunities/); assert.match(box.textContent, /190 more clicks/);
  assert.match(rows[0].textContent, /Low click-through/); assert.match(rows[0].textContent, /blue widgets/); assert.match(rows[0].textContent, /1,000/); assert.match(rows[0].textContent, /\+80/); assert.match(rows[0].textContent, /Rewrite the title/);
  assert.match(rows[1].textContent, /Within reach of page one/); assert.match(rows[2].textContent, /Pages competing/); assert.match(rows[2].textContent, /s\.example\/r2/);
  assert.match(rows[3].textContent, /Losing clicks/); assert.match(rows[3].textContent, /100.*30/); assert.doesNotMatch(rows[3].textContent, /\+0/);
  assert.match(box.textContent, /rough estimate/);
});
test('opportunities: no data explains how to get some; no findings says so; hostile text stays text', () => {
  const { SW, box } = load();
  SW.renderOpportunities(box, { has_data: false, items: [], summary: {}, note: '' }); assert.match(box.textContent, /Search Console/); assert.ok(box.querySelector('[data-goto="settings"]'));
  box.replaceChildren(); SW.renderOpportunities(box, { has_data: true, items: [], summary: { potential_clicks: 0 }, note: '' }); assert.match(box.textContent, /Nothing stands out/);
  for (const p of PAYLOADS) {
    box.replaceChildren(); SW.renderOpportunities(box, { has_data: true, summary: { ctr_gap: 1, potential_clicks: 1 }, note: p, items: [opp({ query: p, page: p, site: p, advice: p, other_pages: [p], type: 'cannibalisation' })] });
    assert.equal(box.querySelectorAll('img,script,iframe,object,embed,style,link,form,input,base,meta,svg').length, 0, p); assert.ok(box.textContent.includes(p));
  }
});

const psiRun = (o = {}) => Object.assign({ status: 'ok', error: null, strategy: 'mobile', perf_score: 87, lcp_ms: 2412, cls: 0.045, tbt_ms: 130, fcp_ms: 1210, ttfb_ms: 311, field_category: 'AVERAGE', field_lcp_ms: 4500, field_cls: 0.12, field_inp_ms: 190, fetched_at: '2026-11-17 03:00:00' }, o);
test('Web Vitals card: score, each metric in plain units with Good / Needs work / Poor in words, real-user data when Google has it', () => {
  const { SW, box } = load();
  SW.renderPageSpeed(box, psiRun());
  assert.match(box.textContent, /87/); assert.match(box.textContent, /mobile/i);
  const row = label => [...box.querySelectorAll('tbody tr')].find(r => r.textContent.includes(label));
  assert.match(row('Largest Contentful Paint').textContent, /2\.4 s/); assert.match(row('Largest Contentful Paint').textContent, /Good/);
  assert.match(row('Layout shift').textContent, /0\.045/); assert.match(row('Layout shift').textContent, /Good/);
  assert.match(row('Total blocking time').textContent, /130 ms/); assert.match(row('Server response').textContent, /311 ms/);
  assert.match(box.textContent, /real users/i); assert.match(row('Largest Contentful Paint (real users)').textContent, /Poor/); assert.match(row('Layout shift (real users)').textContent, /Needs work/); assert.match(row('Interaction to Next Paint').textContent, /Good/);
  box.replaceChildren(); SW.renderPageSpeed(box, psiRun({ field_category: null, field_lcp_ms: null, field_cls: null, field_inp_ms: null })); assert.doesNotMatch(box.textContent, /real users/i);
});
test('Web Vitals card: a refused or failed measurement shows the reason, not zeros', () => {
  const { SW, box } = load();
  SW.renderPageSpeed(box, psiRun({ status: 'rate_limited', error: 'Google quota used up. Create a free key.', perf_score: null, lcp_ms: null }));
  assert.match(box.textContent, /quota used up/); assert.equal(box.querySelectorAll('table').length, 0);
  for (const p of PAYLOADS) { box.replaceChildren(); SW.renderPageSpeed(box, psiRun({ status: 'error', error: p })); assert.equal(box.querySelectorAll('img,script,iframe,object,embed,style,link,form,input,base,meta,svg').length, 0, p); assert.ok(box.textContent.includes(p)); }
});
test('analysis result offers Web Vitals only when it is switched on and the person can edit; the watchlist shows the newest measurement and a switch', () => {
  const { SW, box } = load();
  SW.renderSeoResults(box, seoData('x'), { canWatch: true, canPsi: true }); const b = box.querySelector('[data-action="psi-run"]'); assert.ok(b); assert.equal(b.dataset.url, 'x'); assert.match(b.parentElement.textContent, /sent to Google/i, 'the disclosure sits right next to the button');
  box.replaceChildren(); SW.renderSeoResults(box, seoData('x'), { canWatch: true }); assert.equal(box.querySelector('[data-action="psi-run"]'), null);
  box.replaceChildren(); SW.renderWatchlist(box, { items: [watchItem({ pagespeed: true, psi: { perf_score: 82, lcp_ms: 2100, cls: 0.04, at: '2026-11-17' } }), watchItem({ id: 9, url: 'https://n.example/', pagespeed: false, psi: null })] }, true, true);
  const rows = [...box.querySelectorAll('tbody tr')]; assert.match(rows[0].textContent, /82/); assert.match(rows[0].textContent, /2\.1 s/);
  assert.equal(rows[0].querySelector('[data-action="watch-psi"]').textContent, 'Web Vitals: on'); assert.equal(rows[1].querySelector('[data-action="watch-psi"]').textContent, 'Web Vitals: off');
  box.replaceChildren(); SW.renderWatchlist(box, { items: [watchItem()] }, true, false); assert.equal(box.querySelector('[data-action="watch-psi"]'), null, 'not offered while Settings has it off');
});

const exportsOf = box => [...box.querySelectorAll('a.export-link')].map(a => a.dataset.export + (a.dataset.scoped === '1' ? ' [site]' : ''));
test('export and print: reports offer CSV downloads and a "Print or save as PDF" button; the link carries only a path, never user text', () => {
  const { SW, box } = load();
  SW.renderSiteAuditReport(box, { audit: { id: 8, base_url: 'https://c.example', status: 'done', pages: 3, stopped_early: 0, summary: { pages: 3, avg_score: 80, new: null, fixed: null, by_severity: { high: 0, medium: 0, low: 0 } } }, types: [] });
  assert.deepEqual(exportsOf(box), ['/audit/8?part=issues', '/audit/8?part=pages']); const pr = box.querySelector('[data-action="print-report"]'); assert.ok(pr); assert.match(pr.dataset.title, /c\.example/); assert.match(pr.textContent, /PDF/);
  box.replaceChildren(); SW.renderOpportunities(box, { has_data: true, summary: { potential_clicks: 5 }, note: '', items: [opp()] }); assert.deepEqual(exportsOf(box), ['/opportunities [site]']); assert.ok(box.querySelector('[data-action="print-report"]'));
  box.replaceChildren(); SW.renderWatchlist(box, { items: [watchItem()] }, true, false); assert.deepEqual(exportsOf(box), ['/watch [site]']);
  box.replaceChildren(); SW.renderWatchHistory(box, { points: [{ at: 'x', score: 1, load_time: 1, word_count: 1, noindex: false }] }, 3); assert.deepEqual(exportsOf(box), ['/watch/3/history']);
  box.replaceChildren(); SW.renderWatchHistory(box, { points: [{ at: 'x', score: 1, load_time: 1, word_count: 1, noindex: false }] }); assert.deepEqual(exportsOf(box), [], 'without an id there is nothing to link to');
  box.replaceChildren(); SW.renderOverview(box, { sites: [{ id: 1, name: 'A', base_url: 'u', plugin: true, last_score: 1, last_analyzed_at: null, impressions: 1, clicks: 1, not_found: 0, watched: 0, down: 0 }] }); assert.deepEqual(exportsOf(box), ['/overview']);
  box.replaceChildren(); SW.renderRedirectSuggestions(box, { has_inventory: true, source: 'audit', unmatched: 0, items: [{ id: 1, project_id: 0, uri: '/a', hits: 1, suggestions: [{ target: '/b', score: 90, reason: 'r' }] }] }, true); assert.deepEqual(exportsOf(box), ['/redirect-suggestions [site]']);
  box.replaceChildren(); SW.renderSeoResults(box, seoData('https://c.example/x')); const p2 = box.querySelector('[data-action="print-report"]'); assert.ok(p2); assert.match(p2.dataset.title, /c\.example\/x/);
  for (const p of PAYLOADS) { box.replaceChildren(); SW.renderSiteAuditReport(box, { audit: { id: 1, base_url: p, status: 'done', pages: 1, stopped_early: 0, summary: { pages: 1, avg_score: 1, new: null, fixed: null, by_severity: { high: 0, medium: 0, low: 0 } } }, types: [] });
    for (const a of box.querySelectorAll('a')) assert.ok(!/^\s*javascript:/i.test(a.getAttribute('href') || ''), 'no javascript: link for ' + p); }
});

test('signed-in devices: browser, when it was added and last used, which one is this browser, and remove buttons; empty says so', () => {
  const { SW, box } = load();
  SW.renderDevices(box, { devices: [{ id: 5, browser: 'Mozilla/5.0 (Macintosh) Safari/605', created_at: '2026-11-01 08:00:00', last_used_at: '2026-11-17 09:00:00', expires_at: '2026-12-17 09:00:00', current: true },
    { id: 6, browser: 'Firefox on Linux', created_at: '2026-10-01 08:00:00', last_used_at: '2026-11-10 09:00:00', expires_at: '2026-12-10 09:00:00', current: false }] });
  const rows = [...box.querySelectorAll('tbody tr')]; assert.equal(rows.length, 2);
  assert.match(rows[0].textContent, /This browser/); assert.match(rows[0].textContent, /2026-11-17/); assert.doesNotMatch(rows[1].textContent, /This browser/);
  assert.equal(rows[1].querySelector('[data-action="device-forget"]').dataset.id, '6'); assert.ok(box.querySelector('[data-action="devices-forget-all"]'));
  box.replaceChildren(); SW.renderDevices(box, { devices: [] }); assert.match(box.textContent, /No remembered devices/); assert.equal(box.querySelector('[data-action="devices-forget-all"]'), null);
  for (const p of PAYLOADS) { box.replaceChildren(); SW.renderDevices(box, { devices: [{ id: 1, browser: p, created_at: p, last_used_at: p, expires_at: p, current: false }] });
    assert.equal(box.querySelectorAll('img,script,iframe,object,embed,style,link,form,input,base,meta,svg').length, 0, p); assert.ok(box.textContent.includes(p)); }
});
test('sign-in form sends the "keep me signed in" choice with the credentials', async () => {
  const sent = [];
  const html = '<!doctype html><body><script type="application/json" id="app-config">{"basePath":"","csrfToken":"tok"}</script>'
    + '<form id="login-form"><div class="form-group"><input name="username" value="u"></div><div class="form-group"><input name="password" value="p"></div><div id="login-mfa" class="hidden"><input name="code"></div>'
    + '<label><input type="checkbox" name="remember" id="login-remember" checked> Keep me signed in</label><div id="login-error" class="hidden"></div><button type="submit">Go</button></form></body>';
  const { VirtualConsole } = require('jsdom');
  const dom = new JSDOM(html, { runScripts: 'outside-only', url: 'http://localhost/', virtualConsole: new VirtualConsole() });
  dom.window.fetch = async (url, opts) => { sent.push(JSON.parse(opts.body)); return { ok: true, status: 200, json: async () => ({ success: true, data: { mfa_required: true } }) }; };
  dom.window.eval(SRC);
  dom.window.document.getElementById('login-form').dispatchEvent(new dom.window.Event('submit', { cancelable: true, bubbles: true }));
  await new Promise(r => setTimeout(r, 100));
  assert.equal(sent[0].remember, true); assert.equal(sent[0].username, 'u');
});

test('SEO and competitor results: the score and each topic are their own small card in a grid, not one long sheet', () => {
  const { SW, box } = load();
  SW.renderSeoResults(box, seoData('x'), { canWatch: true });
  const grid = box.querySelector('.result-grid'); assert.ok(grid, 'a grid');
  const heads = [...grid.children].map(c => c.querySelector('h3,h4').textContent);
  assert.deepEqual(heads.slice(0, 8), ['SEO Score', 'Title', 'Meta Description', 'Headings', 'Images', 'Links', 'Fetch time', 'Basics']);
  assert.ok([...grid.children].every(c => c.classList.contains('result-card')), 'every part is a card');
  assert.ok(grid.children[0].querySelector('[data-action="watch-add"]'), 'the actions stay with the score');
});
const alertData = (o = {}) => Object.assign({ summary: { sent: 4, suppressed: 30, batched: 6, digest: 2, muted: 1 }, waiting: { batch: 3, digest: 2 }, channels: ['email', 'teams'],
  mutes: [{ id: 9, project_id: 2, site: 'Corner', until: '2026-11-17 20:00:00', reason: 'deploying' }], settings: { max_per_hour: 30, batch_minutes: 15, digest_time: '08:00', quiet_start: '22:00', quiet_end: '07:00', timezone: 'America/Denver', cooldown: 86400 } }, o);
test('alerts page: plain-words summary of the last 24 hours, what is waiting, active pauses with Resume, pause buttons and the two presets', () => {
  const { SW, box } = load();
  SW.renderAlertSummary(box, alertData(), [{ id: 2, name: 'Corner' }]);
  assert.match(box.textContent, /4 sent/); assert.match(box.textContent, /30 held back/); assert.match(box.textContent, /6 batched/);
  assert.match(box.textContent, /3 alerts are waiting for the next batch/); assert.match(box.textContent, /2.*daily digest.*08:00.*America\/Denver/s);
  assert.match(box.textContent, /Quiet hours 22:00.*07:00/s); assert.match(box.textContent, /e-mail.*teams/i);
  assert.equal(box.querySelector('[data-action="alerts-resume"]').dataset.id, '9'); assert.match(box.textContent, /Corner.*deploying/s);
  assert.deepEqual([...box.querySelectorAll('[data-action="alerts-pause"]')].map(b => b.dataset.hours), ['1', '4', '24']);
  assert.deepEqual([...box.querySelectorAll('#alerts-pause-site option')].map(o => o.textContent), ['Everything', 'Corner']);
  assert.deepEqual([...box.querySelectorAll('[data-action="alerts-preset"]')].map(b => b.dataset.name), ['calm', 'everything']);
  box.replaceChildren(); SW.renderAlertSummary(box, alertData({ mutes: [], waiting: { batch: 0, digest: 0 }, settings: { max_per_hour: 0, batch_minutes: 15, digest_time: '08:00', quiet_start: '', quiet_end: '', timezone: 'UTC', cooldown: 300 } }), []);
  assert.equal(box.querySelector('[data-action="alerts-resume"]'), null); assert.doesNotMatch(box.textContent, /Quiet hours/); assert.doesNotMatch(box.textContent, /waiting/);
});
test('alerts page: Rules in effect and Presets are folds; an open one stays open when the list is drawn again with new counts', () => {
  const { SW, box } = load();
  SW.renderAlertSummary(box, alertData(), []);
  const names = [...box.querySelectorAll('details > summary')].map(x => x.firstChild.textContent.trim());
  assert.deepEqual(names, ['Rules in effect', 'Presets']);
  assert.ok(box.querySelector('[data-action="alerts-pause"]').closest('details') === null, 'the pause buttons are not inside a fold');
  assert.ok(box.querySelector('[data-action="alerts-resume"]').closest('details') === null, 'an active pause is not inside a fold');
  assert.match(box.querySelector('details summary').textContent, /5 waiting/);
  box.querySelector('details').open = true;
  SW.renderAlertSummary(box, alertData({ waiting: { batch: 1, digest: 0 } }), []);
  assert.equal(box.querySelector('details').open, true); assert.match(box.querySelector('details summary').textContent, /1 waiting/); assert.equal(box.querySelectorAll('details')[1].open, false);
});
test('alert history: each row says what was decided and why, in words', () => {
  const { SW, box } = load();
  SW.renderAlertLog(box, { rows: [
    { id: 1, created_at: '2026-11-17 14:00:00', event: 'job_failed', level: 'warning', project_id: 0, site: null, message: 'Job #1 failed', outcome: 'sent', channels: 'email,teams', reason: '' },
    { id: 2, created_at: '2026-11-17 13:59:00', event: 'job_failed', level: 'warning', project_id: 0, site: null, message: 'Job #2 failed', outcome: 'suppressed', channels: '', reason: 'cooldown: the same alert was sent less than 24 h ago' },
    { id: 3, created_at: '2026-11-17 13:58:00', event: 'watch_down', level: 'error', project_id: 2, site: 'Corner', message: 'Home is down', outcome: 'muted', channels: '', reason: 'muted: paused until 2026-11-17 20:00:00 UTC (deploying)' },
    { id: 4, created_at: '2026-11-17 13:57:00', event: 'user_created', level: 'info', project_id: 0, site: null, message: 'bob', outcome: 'digest', channels: 'teams', reason: 'daily digest' },
    { id: 5, created_at: '2026-11-17 13:56:00', event: 'a', level: 'info', project_id: 0, site: null, message: 'x', outcome: 'batched', channels: 'teams', reason: 'held for quiet hours' }] });
  const rows = [...box.querySelectorAll('tbody tr')]; assert.equal(rows.length, 5);
  assert.match(rows[0].textContent, /Sent/); assert.match(rows[0].textContent, /email, teams/); assert.match(rows[1].textContent, /Held back/); assert.match(rows[1].textContent, /cooldown/);
  assert.match(rows[2].textContent, /Paused/); assert.match(rows[2].textContent, /Corner/); assert.match(rows[3].textContent, /Daily digest/); assert.match(rows[4].textContent, /Batched/); assert.match(rows[4].textContent, /quiet hours/);
  box.replaceChildren(); SW.renderAlertLog(box, { rows: [] }); assert.match(box.textContent, /No alerts recorded/);
  for (const p of PAYLOADS) { box.replaceChildren(); SW.renderAlertLog(box, { rows: [{ id: 1, created_at: p, event: p, level: 'warning', project_id: 0, site: p, message: p, outcome: 'sent', channels: p, reason: p }] });
    assert.equal(box.querySelectorAll('img,script,iframe,object,embed,style,link,form,input,base,meta,svg').length, 0, p); assert.ok(box.textContent.includes(p)); }
});

// ---- setup guide (site profile) -------------------------------------------------------------------------------------------
const profileData = (over = {}) => ({ site: { id: 3, name: 'Corner', base_url: 'https://corner.example', wordpress: false, profile_at: '2026-11-17 10:00:00', profile_error: null }, fields: [
  { field: 'site_title', label: 'Home page title', group: 'site', max: 200, info: false, found: 'Corner Bakery', value: null, state: 'pending' },
  { field: 'phone', label: 'Phone', group: 'business', max: 30, info: false, found: '+1 505 555 0100', value: '+1 505 555 0199', state: 'manual' },
  { field: 'city', label: 'City', group: 'business', max: 100, info: false, found: 'Santa Fe', value: 'Santa Fe', state: 'used' },
  { field: 'country', label: 'Country', group: 'business', max: 100, info: false, found: null, value: null, state: 'empty' },
  { field: 'https', label: 'Secure connection (HTTPS)', group: 'check', max: 60, info: true, found: 'Yes', value: null, state: 'info' },
  { field: 'robots', label: 'Search engines allowed in', group: 'check', max: 100, info: true, found: 'Blocked: robots.txt tells every search engine to stay away (Disallow: /)', value: null, state: 'info' },
], ...over });
test('setup guide: each item offers only the choices that make sense, and every button carries the site and item', () => {
  const { SW, box } = load();
  SW.renderSiteProfile(box, profileData());
  const row = f => [...box.querySelectorAll('.profile-row')].find(r => r.querySelector('th').textContent === f);
  const actions = f => [...row(f).querySelectorAll('[data-action]')].map(b => b.dataset.action).sort();   // order on the page is not what is being tested
  assert.deepEqual(actions('Home page title'), ['profile-save', 'profile-skip', 'profile-type', 'profile-use']);
  assert.deepEqual(actions('Phone'), ['profile-reset', 'profile-save', 'profile-skip', 'profile-type', 'profile-use'], 'a typed value can still be replaced by what the site says');
  assert.deepEqual(actions('City'), ['profile-reset', 'profile-save', 'profile-skip', 'profile-type'], 'already using the site: no second "Use this"');
  assert.deepEqual(actions('Country'), ['profile-save', 'profile-skip', 'profile-type'], 'nothing found: only typing or skipping');
  assert.deepEqual(actions('Secure connection (HTTPS)'), [], 'checks are not choices');
  assert.match(row('Phone').textContent, /\+1 505 555 0199/); assert.match(row('Phone').textContent, /The site now says: \+1 505 555 0100/);
  for (const b of box.querySelectorAll('.profile-row [data-action]')) { assert.equal(b.dataset.id, '3'); assert.ok(b.dataset.field, 'field set on ' + b.dataset.action); }
  assert.ok(row('Phone').querySelector('.profile-edit.hidden input'), 'the typing box starts hidden'); assert.equal(row('Phone').querySelector('.profile-edit input').value, '+1 505 555 0199');
  assert.equal(row('Secure connection (HTTPS)').querySelector('.badge-ok').textContent, 'Good'); assert.equal(row('Search engines allowed in').querySelector('.badge-bad').textContent, 'Look at this');
  assert.ok(box.querySelector('[data-action="profile-refresh"]') && box.querySelector('[data-action="profile-watch"]') && box.querySelector('[data-action="profile-audit"]'));
});
test('setup guide: before the first read it says so; a failed read shows the reason', () => {
  const { SW, box } = load();
  SW.renderSiteProfile(box, profileData({ site: { id: 3, name: 'Corner', base_url: 'https://corner.example', profile_at: null, profile_error: null } }));
  assert.match(box.textContent, /Reading https:\/\/corner\.example now/);
  SW.renderSiteProfile(box, profileData({ site: { id: 3, name: 'Corner', base_url: 'https://corner.example', profile_at: '2026-11-17 10:00:00', profile_error: 'The site answered HTTP 503 for its home page' } }));
  assert.match(box.querySelector('.alert-warn').textContent, /HTTP 503/);
});
test('setup guide: everything a site said is shown as text, never as markup', () => {
  const { SW, box } = load();
  for (const p of PAYLOADS) {
    const d = profileData(); d.site.name = p; d.site.base_url = p; d.fields[0].found = p; d.fields[1].value = p; d.fields[1].found = p + '2'; d.fields[2].value = p;
    box.replaceChildren(); SW.renderSiteProfile(box, d);
    const inputs = [...box.querySelectorAll('input')]; assert.equal(inputs.length, 4, 'one typing box per choosable item and nothing injected'); inputs.forEach(i => i.remove());
    assertInert(box, p, 'profile'); assert.ok(box.textContent.includes(p));
  }
});
const remoteRows = (over = {}) => [
  { kind: 'site', label: 'Site details', state: 'ok', items: 3, fetched_at: '2026-11-17 10:00:00', error: null, summary: '3 details read' },
  { kind: 'content', label: 'Page list', state: 'not_allowed', items: 0, fetched_at: null, error: null, summary: null },
  { kind: 'seo', label: 'Search titles and descriptions', state: 'error', items: 0, fetched_at: null, error: 'The site answered HTTP 500', summary: null },
  { kind: 'media', label: 'Media library counts', state: 'unsupported', items: 0, fetched_at: null, error: null, summary: null },
  { kind: 'versions', label: 'Version and update counts', state: 'unknown', items: 0, fetched_at: null, error: null, summary: null },
].map(r => ({ ...r, ...(over[r.kind] || {}) }));
test('setup guide: what the WordPress owner has approved is shown per kind, in words, with the next step when it is not approved', () => {
  const { SW, box } = load();
  SW.renderSiteProfile(box, profileData({ remote: remoteRows() }));
  const row = t => [...box.querySelectorAll('h5')].find(h => h.textContent === 'Shared by the WordPress plugin').nextElementSibling.nextElementSibling.querySelectorAll('tbody tr').length && [...box.querySelectorAll('tbody tr')].find(r => r.querySelector('th').textContent === t);
  assert.match(row('Site details').textContent, /Approved.*3 details read.*2026-11-17 10:00:00 UTC/);
  assert.match(row('Page list').textContent, /Not approved.*ticked this in WordPress/);
  assert.match(row('Search titles and descriptions').textContent, /Problem.*HTTP 500/); assert.ok(row('Search titles and descriptions').querySelector('.badge-bad'));
  assert.match(row('Media library counts').textContent, /Plugin too old.*version 1\.1/);
  assert.match(row('Version and update counts').textContent, /Not checked yet/);
  box.replaceChildren(); SW.renderSiteProfile(box, profileData()); assert.doesNotMatch(box.textContent, /Shared by the WordPress plugin/, 'sites without the plugin show no such section');
});
test('setup guide: whatever the plugin sent (summary, error) is shown as text, never as markup', () => {
  const { SW, box } = load();
  for (const p of PAYLOADS) {
    box.replaceChildren(); SW.renderSiteProfile(box, profileData({ remote: remoteRows({ site: { summary: p }, seo: { error: p }, content: { label: p } }) }));
    for (const i of [...box.querySelectorAll('input')]) i.remove();
    assertInert(box, p, 'remote'); assert.ok(box.textContent.includes(p));
  }
});
test('setup guide: the checklist counts what is done and offers a button only where Sitewright can do the step', () => {
  const { SW, box } = load();
  const checklist = { done: 1, total: 3, items: [
    { key: 'read', label: 'Site details read', done: true, detail: 'Read on 2026-11-17.', action: null },
    { key: 'watch', label: 'The home page is watched', done: false, detail: 'Not watched yet.', action: 'profile-watch' },
    { key: 'gsc', label: 'Search Console is connected', done: false, detail: 'Not connected (Search Console page).', action: null }] };
  SW.renderSiteProfile(box, profileData({ checklist }));
  assert.match(box.textContent, /Setup checklist: 1 of 3 done/);
  const rows = [...box.querySelectorAll('h5')].find(h => /Setup checklist/.test(h.textContent)).nextElementSibling.querySelectorAll('tbody tr');
  assert.deepEqual([...rows].map(r => r.querySelector('.badge').textContent), ['Done', 'To do', 'To do']);
  assert.deepEqual([...rows].map(r => [...r.querySelectorAll('[data-action]')].map(b => b.dataset.action)), [[], ['profile-watch'], []]);
  assert.equal(rows[1].querySelector('[data-action]').dataset.id, '3');
  box.replaceChildren(); SW.renderSiteProfile(box, profileData()); assert.doesNotMatch(box.textContent, /Setup checklist/);
});
test('setup guide: certificate and domain show the date, the days left and a clear state; text from a certificate is never markup', () => {
  const { SW, box } = load();
  const expiry = [
    { kind: 'cert', label: 'Certificate (HTTPS)', state: 'ok', expires_at: '2027-01-01 00:00:00', days_left: 5, detail: 'Issued by Let\'s Encrypt', error: null, checked_at: 'x' },
    { kind: 'domain', label: 'Domain registration', state: 'error', expires_at: '2027-03-01 00:00:00', days_left: -2, detail: null, error: 'The registry answered HTTP 500', checked_at: 'x' }];
  SW.renderSiteProfile(box, profileData({ expiry }));
  const t = [...box.querySelectorAll('h5')].find(h => h.textContent === 'Certificate and domain').nextElementSibling.nextElementSibling;
  const rows = [...t.querySelectorAll('tbody tr')];
  assert.match(rows[0].textContent, /Valid.*2027-01-01 00:00:00 UTC \(5 days left\)/); assert.ok(rows[0].querySelector('.badge-bad'), 'five days left is flagged');
  assert.match(rows[1].textContent, /Could not check.*expired 2 days ago.*HTTP 500/);
  for (const p of PAYLOADS) {
    box.replaceChildren(); SW.renderSiteProfile(box, profileData({ expiry: [{ ...expiry[0], detail: p, error: null }], checklist: { done: 0, total: 1, items: [{ key: 'x', label: p, done: false, detail: p, action: null }] } }));
    for (const i of [...box.querySelectorAll('input')]) i.remove(); assertInert(box, p, 'expiry'); assert.ok(box.textContent.includes(p));
  }
});
// ---- certificates -----------------------------------------------------------------------------------------------------------------
const certData = (over = {}) => ({ encryption_ready: true, environment: 'staging', custom_service: false,
  provider_types: { cloudflare: 'Cloudflare', spaceship: 'Spaceship' }, provider_fields: { cloudflare: { token: 'API token' }, spaceship: { api_key: 'API key', api_secret: 'API secret' } },
  dns_accounts: [{ id: 4, name: 'Main Cloudflare', type: 'cloudflare', type_label: 'Cloudflare', checked_at: '2026-11-17 10:00:00', check_ok: true, check_msg: 'The token works and can see 2 zones: a.example, b.example.' },
    { id: 5, name: 'Spaceship', type: 'spaceship', type_label: 'Spaceship', checked_at: null, check_ok: null, check_msg: null }],
  certificates: [
    { id: 9, name: 'Web', names: ['example.com', '*.example.com'], provider: 'Main Cloudflare', state: 'issued', test: true, not_after: '2027-02-15 00:00:00', days_left: 90, last_error: null, next_attempt_at: null, targets: [
      { id: 21, name: 'web1', allow_cidrs: '10.0.0.0/8', last_pull_at: '2026-11-17 09:00:00', last_pull_ip: '10.1.2.3', installed_at: '2026-11-17 09:00:01', install_status: 'ok', install_error: null, up_to_date: true },
      { id: 22, name: 'web2', allow_cidrs: '', last_pull_at: null, last_pull_ip: null, installed_at: null, install_status: null, install_error: null, up_to_date: false },
      { id: 23, name: 'web3', allow_cidrs: '', last_pull_at: '2026-11-16 09:00:00', last_pull_ip: '1.2.3.4', installed_at: '2026-11-16 09:00:01', install_status: 'failed', install_error: 'the reload command failed', up_to_date: false },
      { id: 24, name: 'web4', allow_cidrs: '', last_pull_at: '2026-11-16 09:00:00', last_pull_ip: '1.2.3.4', installed_at: '2026-11-15 09:00:01', install_status: 'ok', install_error: null, up_to_date: false }] },
    { id: 10, name: 'Mail', names: ['mail.example.com'], provider: 'Main Cloudflare', state: 'failed', test: false, not_after: null, days_left: null, last_error: 'The ACME service rejected it: No TXT records found', next_attempt_at: '2026-11-17 12:00:00', targets: [] },
    { id: 11, name: 'Old', names: ['old.example.com'], provider: 'Main Cloudflare', state: 'issued', test: false, not_after: '2026-11-20 00:00:00', days_left: 3, last_error: null, next_attempt_at: null, targets: [] }],
  ...over });
test('certificates: every certificate shows its state, names, expiry and servers in words, and only offers what makes sense', () => {
  const { SW, box } = load(); SW.renderCertificates(box, certData());
  const items = [...box.querySelectorAll('.list-item')].filter(i => i.querySelector('.cert-where'));
  assert.equal(items.length, 3); const [web, mail, old] = items;
  assert.match(web.textContent, /Web.*Issued.*test certificate/); assert.match(web.textContent, /example\.com, \*\.example\.com \| DNS: Main Cloudflare/); assert.match(web.textContent, /90 days left.*valid until 2027-02-15/);
  assert.match(mail.textContent, /Failed/); assert.match(mail.textContent, /No TXT records found.*Next try: 2026-11-17 12:00:00 UTC/); assert.match(mail.textContent, /No certificate yet/); assert.match(mail.textContent, /No server yet/);
  assert.ok(old.querySelector('.badge-bad'), 'three days left is flagged');
  const servers = [...web.querySelectorAll('.list-item')];
  assert.deepEqual(servers.map(s => s.querySelector('.badge').textContent), ['up to date', 'never fetched', 'failed', 'behind']);
  assert.match(servers[0].textContent, /only from 10\.0\.0\.0\/8/); assert.match(servers[2].textContent, /the reload command failed/);
  assert.deepEqual([...web.querySelectorAll('.cert-where > .list-item [data-action]')].map(b => b.dataset.action), ['cert-target-delete', 'cert-target-delete', 'cert-target-delete', 'cert-target-delete']);
  const acts = c => [...c.querySelectorAll('[data-action]')].map(b => b.dataset.action).filter(a => !a.startsWith('cert-target'));
  assert.deepEqual(acts(web), ['cert-renew', 'cert-delete']); for (const b of web.querySelectorAll('[data-action="cert-renew"],[data-action="cert-delete"],[data-action="cert-target-add"]')) assert.equal(b.dataset.id, '9');
  assert.ok(web.querySelector('.cert-target-add [data-role="name"]') && web.querySelector('.cert-target-add [data-role="cidrs"]'));
});
test('certificates: the DNS account form lives only in the Settings half, and the certificate half still offers the accounts', () => {
  const { dom, SW } = load(); const doc = dom.window.document, dns = doc.createElement('div'), cert = doc.createElement('div'); doc.body.append(dns, cert);
  const d = certData(); SW.renderDnsAccounts(dns, d); SW.renderCertificatesOnly(cert, d);
  assert.ok(dns.querySelector('#dns-create-form')); assert.equal(cert.querySelector('#dns-create-form'), null);
  assert.ok(cert.querySelector('#cert-dns').options.length > 0, 'the certificate form can still pick an account');
});
test('certificates: DNS accounts say whether they were tested; the forms exist, start hidden, and the secret fields are password boxes', () => {
  const { SW, box } = load(); SW.renderCertificates(box, certData());
  const dns = [...box.querySelectorAll('.list-item')].filter(i => i.querySelector('[data-action="dns-test"]'));
  assert.equal(dns.length, 2); assert.match(dns[0].textContent, /works.*can see 2 zones/); assert.match(dns[1].textContent, /not tested yet/);
  assert.deepEqual([...dns[0].querySelectorAll('[data-action]')].map(b => b.dataset.action), ['dns-test', 'dns-delete']); assert.ok(dns[0].querySelector('.cert-test-domain'));
  for (const id of ['dns-create-form', 'cert-create-form']) assert.ok(box.querySelector('#' + id).classList.contains('hidden'), id + ' starts hidden');
  const secrets = [...box.querySelectorAll('#dns-create-form input[data-type]')]; assert.deepEqual(secrets.map(i => i.dataset.type + '.' + i.dataset.key), ['cloudflare.token', 'spaceship.api_key', 'spaceship.api_secret']); assert.ok(secrets.every(i => i.type === 'password' && i.autocomplete === 'off'));
  assert.deepEqual([...box.querySelectorAll('#cert-dns option')].map(o => o.textContent), ['Main Cloudflare (Cloudflare)', 'Spaceship (Spaceship)']);
  assert.ok(box.querySelector('#cert-names').required && box.querySelector('#cert-name').required);
  const shown = [...box.querySelectorAll('#dns-create-form [data-type-group]')].filter(g => !g.classList.contains('hidden')).map(g => g.dataset.typeGroup);
  assert.deepEqual(shown, ['cloudflare'], 'only the first provider\'s fields show until another is chosen');
  assert.equal(box.querySelector('#dns-type').dataset.change, 'dns-type', 'the select drives which fields show');
});
test('certificates: a registrar-only account (Namecheap) is labelled, never offered for a certificate, and does not count as a DNS account', () => {
  const { SW, box } = load();
  const d = certData(); d.dns_accounts.push({ id: 8, name: 'Namecheap', type: 'namecheap', type_label: 'Namecheap (registrar)', dns: false, checked_at: null, check_ok: null, check_msg: null });
  SW.renderCertificates(box, d);
  assert.deepEqual([...box.querySelectorAll('#cert-dns option')].map(o => o.textContent), ['Main Cloudflare (Cloudflare)', 'Spaceship (Spaceship)']);
  const nc = [...box.querySelectorAll('.list-item')].find(i => /Namecheap/.test(i.textContent) && i.querySelector('[data-action="dns-test"]')); assert.match(nc.textContent, /domain lists and expiry only/);
  const only = certData({ dns_accounts: [d.dns_accounts[2]] }); box.replaceChildren(); SW.renderCertificates(box, only); assert.match(box.querySelector('#cert-create-form').textContent, /Add a DNS account first.*registrar-only/);
});
test('certificates: test mode, a custom service, a missing app key and an empty page are each explained', () => {
  const { SW, box } = load();
  SW.renderCertificates(box, certData()); assert.match(box.querySelector('.alert-info').textContent, /Test mode.*do not trust them/);
  box.replaceChildren(); SW.renderCertificates(box, certData({ environment: 'production' })); assert.equal(box.querySelector('.alert-info'), null, 'production: no test banner');
  box.replaceChildren(); SW.renderCertificates(box, certData({ custom_service: true })); assert.match(box.querySelector('.alert-info').textContent, /custom certificate service/);
  box.replaceChildren(); SW.renderCertificates(box, certData({ encryption_ready: false })); assert.match(box.querySelector('.alert-error').textContent, /app_key/);
  box.replaceChildren(); SW.renderCertificates(box, certData({ dns_accounts: [], certificates: [] })); assert.match(box.textContent, /No DNS account yet/); assert.match(box.textContent, /No certificate yet/); assert.match(box.querySelector('#cert-create-form').textContent, /Add a DNS account first/);
});
test('certificates: whatever the API returned (names, errors, messages) is shown as text, never as markup', () => {
  const { SW, box } = load();
  for (const p of PAYLOADS) {
    const d = certData(); d.dns_accounts[0].name = p; d.dns_accounts[0].check_msg = p; d.certificates[0].name = p; d.certificates[0].names = [p]; d.certificates[0].provider = p; d.certificates[0].targets[0].name = p; d.certificates[0].targets[0].allow_cidrs = p;
    d.certificates[0].targets[2].install_error = p; d.certificates[1].last_error = p; d.provider_types.cloudflare = p;
    box.replaceChildren(); SW.renderCertificates(box, d);
    for (const f of box.querySelectorAll('form')) assert.equal(f.querySelectorAll('img,script,iframe,object,embed,style,link,base,meta,svg').length, 0, 'nothing injected inside a form: ' + p);   // the page's own forms are allowed; markup inside them is not
    for (const i of [...box.querySelectorAll('form,input,textarea,select')]) i.remove();
    assertInert(box, p, 'certificates'); assert.ok(box.textContent.includes(p));
  }
});
test('audit report: repeated link problems are listed once with how many pages, what to do, and a one-click redirect only where a good match exists and the user may edit', () => {
  const { SW, box } = load();
  const audit = { id: 7, project_id: 3, base_url: 'https://corner.example', pages: 80, stopped_early: 0, summary: { avg_score: 80, new: null, fixed: null, actions_skipped: 312, fix_once: [
    { code: 'redirected_link', target: 'https://corner.example/checkout/', destination: 'https://corner.example/cart/', pages: 87, sample: ['https://corner.example/a/', 'https://corner.example/b/', 'https://corner.example/c/'] },
    { code: 'broken_link', target: 'https://corner.example/old-shop/?x=1', status: 404, pages: 5, sample: ['https://corner.example/a/'], suggestion: { target: '/shop/', score: 85, reason: 'same page name' } },
    { code: 'broken_link', target: 'https://corner.example/dead/', status: 404, pages: 3, sample: [] }] } };
  SW.renderSiteAuditReport(box, { audit, types: [] }, true);
  assert.match(box.textContent, /Fix once, fixes many/); assert.match(box.textContent, /312 links that trigger an action/);
  const rows = [...box.querySelectorAll('h4 + p + .table-wrap tbody tr, h4 ~ .table-wrap tbody tr')].slice(0, 3);
  assert.match(rows[0].textContent, /\/checkout\/.*redirects to https:\/\/corner\.example\/cart\/.*87.*Change the link to https:\/\/corner\.example\/cart\//);
  const btn = rows[1].querySelector('[data-action="redirect-accept"]'); assert.ok(btn, 'a good match offers the redirect');
  assert.deepEqual([btn.dataset.uri, btn.dataset.target, btn.dataset.project], ['/old-shop/?x=1', '/shop/', '3']); assert.match(rows[1].textContent, /85% match/);
  assert.equal(rows[2].querySelector('[data-action]'), null, 'no match, no button'); assert.match(rows[2].textContent, /Restore the page/);
  box.replaceChildren(); SW.renderSiteAuditReport(box, { audit, types: [] }, false); assert.equal(box.querySelector('[data-action="redirect-accept"]'), null, 'viewers cannot create rules');
  for (const p of PAYLOADS) { box.replaceChildren(); const a2 = JSON.parse(JSON.stringify(audit)); a2.summary.fix_once[0].target = 'https://x.example/' + p; a2.summary.fix_once[0].destination = p; a2.summary.fix_once[1].suggestion.target = p; a2.summary.fix_once[0].sample = [p];
    SW.renderSiteAuditReport(box, { audit: a2, types: [] }, true); assertInert(box, p, 'audit fix-once'); }
});
test('add sites from a DNS account: the picker marks what is already a site, the result says what was added and why the rest was skipped, everything as text', () => {
  const { SW, box } = load();
  SW.renderSiteImport(box, []); assert.match(box.textContent, /Add a DNS account under Certificates first/);
  SW.renderSiteImport(box, [{ id: 4, name: 'Main CF', type_label: 'Cloudflare' }, { id: 5, name: 'Other', type_label: 'Spaceship' }]);
  assert.deepEqual([...box.querySelectorAll('#import-account option')].map(o => o.textContent), ['Main CF (Cloudflare)', 'Other (Spaceship)']); assert.equal(box.querySelector('[data-action="import-find"]').textContent, 'Find domains');
  const list = box.ownerDocument.createElement('div'); SW.renderImportPicker(list, { domains: [{ name: 'new.example', added: false }, { name: 'old.example', added: true }, { name: 'two.example', added: false }] });
  const cb = [...list.querySelectorAll('.import-domain')]; assert.deepEqual(cb.map(c => [c.value, c.checked, c.disabled]), [['new.example', true, false], ['old.example', false, true], ['two.example', true, false]]);
  assert.match(list.textContent, /2 of 3 domains are not sites yet/); assert.match(list.textContent, /already a site/); assert.deepEqual([...list.querySelectorAll('[data-action]')].map(b => b.dataset.action), ['import-run', 'import-none', 'import-all']);
  const res = box.ownerDocument.createElement('div'); SW.renderImportResult(res, { added: [{ domain: 'new.example', url: 'https://new.example', id: 1 }], skipped: [{ domain: 'park.example', reason: 'Answered with HTTP 500' }, { domain: 'r.example', reason: 'Redirects to shop.example' }] });
  assert.match(res.textContent, /Added 1 site, skipped 2/); assert.match(res.textContent, /Added: https:\/\/new\.example/); assert.match(res.textContent, /park\.example.*Answered with HTTP 500/);
  SW.renderImportPicker(list, { domains: [] }); assert.match(list.textContent, /manages no domains/);
  for (const p of PAYLOADS) {
    const l = box.ownerDocument.createElement('div'); SW.renderImportPicker(l, { domains: [{ name: p, added: false }] }); for (const i of [...l.querySelectorAll('input')]) i.remove(); assertInert(l, p, 'import picker'); assert.ok(l.textContent.includes(p));
    const r = box.ownerDocument.createElement('div'); SW.renderImportResult(r, { added: [{ url: p }], skipped: [{ domain: p, reason: p }] }); assertInert(r, p, 'import result'); assert.ok(r.textContent.includes(p));
    const a = box.ownerDocument.createElement('div'); SW.renderSiteImport(a, [{ id: 1, name: p, type_label: p }]); for (const i of [...a.querySelectorAll('select')]) i.remove(); assertInert(a, p, 'import head');
  }
});
test('image results: with a site chosen each image has alt text and title boxes, Suggest, Save and Apply; without one, no Apply; viewers and old results get no editing', () => {
  const { SW, box } = load();
  const data = (over = {}) => ({ images: [{ id: 5, src: 'https://s.example/a.png', alt: 'Existing alt', title: 'T', has_alt: true, size: 1000, dimensions: '1x1', optimized: true }, { id: 6, src: 'https://s.example/b.png', alt: '', title: '', has_alt: false, size: 1000, dimensions: '1x1', optimized: false }], found: 2, skipped: 0, truncated: false, limit: 50, project_id: 3, ...over });
  SW.renderImageResults(box, data(), true);
  const items = [...box.querySelectorAll('.img-result')]; assert.equal(items.length, 2); assert.equal(items[0].querySelector('img').getAttribute('src'), '/api/image-proxy?u=' + encodeURIComponent('https://s.example/a.png'), 'the picture is shown (through Sitewright, which the page\'s image policy needs)'); assert.ok(items[0].querySelector('[data-action="image-preview"]'), 'and can be looked at larger');
  assert.deepEqual([items[0].querySelector('.image-alt').value, items[0].querySelector('.image-title').value, items[1].querySelector('.image-alt').value], ['Existing alt', 'T', '']);
  assert.deepEqual([...items[0].querySelectorAll('[data-action]')].map(b => b.dataset.action), ['image-preview', 'image-suggest', 'image-save', 'image-apply']);
  const apply = items[1].querySelector('[data-action="image-apply"]'); assert.deepEqual([apply.dataset.id, apply.dataset.project, apply.dataset.src], ['6', '3', 'https://s.example/b.png']);
  assert.ok(box.querySelector('[data-action="image-apply-all"]') && box.querySelector('#image-changes')); assert.match(box.textContent, /owner to have ticked "Change image text"/);
  box.replaceChildren(); SW.renderImageResults(box, data({ project_id: 0 }), true); assert.equal(box.querySelector('[data-action="image-apply"]'), null); assert.equal(box.querySelector('[data-action="image-apply-all"]'), null); assert.ok(box.querySelector('[data-action="image-save"]')); assert.match(box.textContent, /Choose a site in the header/);
  box.replaceChildren(); SW.renderImageResults(box, data(), false); assert.equal(box.querySelector('input'), null, 'a viewer sees no boxes'); assert.deepEqual([...box.querySelectorAll('[data-action]')].map(b => b.dataset.action), ['image-preview', 'image-preview'], 'a viewer can only look at the pictures');
  box.replaceChildren(); SW.renderImageResults(box, { images: [{ src: 'a', has_alt: false, size: 10, dimensions: '1x1', optimized: null }], found: 1, skipped: 0, truncated: false, limit: 50 }, true); assert.equal(box.querySelector('input'), null, 'results without ids cannot be edited');
  for (const p of PAYLOADS) { box.replaceChildren(); SW.renderImageResults(box, data({ images: [{ id: 1, src: p, alt: p, title: p, has_alt: true, size: 1, dimensions: p, optimized: null }] }), true);
    const inputs = [...box.querySelectorAll('input')]; assert.equal(inputs[0].value, p, 'the text is in the box as text'); inputs.forEach(i => i.remove()); assertInert(box, p, 'image text'); }
});
test('audit page: how many audits are running and waiting, each waiting audit\'s place in line, and nothing extra when the queue is empty', () => {
  const { SW, box } = load();
  const row = (id, status, position) => ({ id, site: 'S' + id, base_url: 'https://s' + id + '.example', status, pages: 0, error: null, created_at: '2026-11-28 10:00:00', by_severity: null, new: null, fixed: null, avg_score: null, position });
  SW.renderSiteAudits(box, { audits: [row(4, 'queued', 2), row(3, 'queued', 1), row(2, 'running', null), row(1, 'running', null)], queue: { running: 2, waiting: 2, limit: 5 } }, true);
  assert.match(box.textContent, /2 audits running \(up to 5 at once\), 2 waiting for a free slot/); assert.match(box.textContent, /goes to the back of the line/);
  const rows = [...box.querySelectorAll('tbody tr')].map(r => r.textContent); assert.match(rows[0], /Waiting: number 2 in line/); assert.match(rows[1], /Waiting: number 1 in line/); assert.match(rows[2], /Running/);
  box.replaceChildren(); SW.renderSiteAudits(box, { audits: [row(1, 'running', null)], queue: { running: 1, waiting: 0, limit: 5 } }, true); assert.match(box.textContent, /1 audit running \(up to 5 at once\)\./); assert.ok(!/waiting for a free slot/.test(box.textContent));
  box.replaceChildren(); SW.renderSiteAudits(box, { audits: [row(1, 'queued', null)], queue: { running: 0, waiting: 1, limit: 5 } }, true); assert.match(box.textContent, /Waiting for a worker/);
  box.replaceChildren(); SW.renderSiteAudits(box, { audits: [{ ...row(1, 'done', null), by_severity: { high: 0, medium: 0, low: 0 }, pages: 10 }], queue: { running: 0, waiting: 0, limit: 5 } }, true); assert.ok(!/running|waiting/i.test(box.querySelector('.alert') ? box.querySelector('.alert').textContent : ''), 'no banner when idle');
  box.replaceChildren(); SW.renderSiteAudits(box, { audits: [{ ...row(1, 'done', null), by_severity: { high: 0, medium: 0, low: 0 } }] }, true); assert.ok(box.querySelector('table'), 'an older answer without a queue still renders');
});
test('analytics with All sites: a row per site (with a way to open that site), every keyword tagged with its site, an unattached keyword says so; with one site chosen nothing changes', () => {
  const { SW, box } = load();
  const kw = (site, project_id, keyword, imp) => ({ project_id, site, keyword, total_impressions: imp, total_clicks: 1, avg_position: '3.2', is_sample: 0 });
  SW.renderAnalytics(box, { keywords: [kw('LLP', 1, 'chile', 900), kw('Lise', 4, 'chile', 50), kw(null, 0, 'loose', 5)], summary: { total_keywords: 3, total_impressions: 955, total_clicks: 3 }, range: { start: 'a', end: 'b' },
    sites: [{ project_id: 1, site: 'LLP', keywords: 54, impressions: 900, clicks: 9, avg_position: '4.5' }, { project_id: 4, site: 'Lise', keywords: 1, impressions: 50, clicks: 1, avg_position: null }, { project_id: 0, site: null, keywords: 1, impressions: 5, clicks: 0, avg_position: '9' }] });
  assert.match(box.textContent, /By site/); const rows = [...box.querySelectorAll('tbody tr')]; assert.equal(rows.length, 3);
  assert.equal(rows[0].querySelector('[data-pick-site]').dataset.pickSite, '1'); assert.match(rows[0].textContent, /LLP.*54.*900.*9.*4\.5/); assert.match(rows[1].textContent, /Lise.*50.*-/); assert.match(rows[2].textContent, /Not tied to a site/); assert.equal(rows[2].querySelector('[data-pick-site]'), null);
  assert.match(box.textContent, /Top keywords across all sites/); const items = [...box.querySelectorAll('.list-item')]; assert.equal(items.length, 3); assert.match(items[0].textContent, /chile.*LLP/); assert.match(items[1].textContent, /chile.*Lise/); assert.match(items[2].textContent, /loose.*No site/);
  assert.ok(!/\[object /.test(box.textContent), 'no unrendered objects');
  box.replaceChildren(); SW.renderAnalytics(box, { keywords: [kw('LLP', 1, 'chile', 900)], summary: {}, range: { start: 'a', end: 'b' }, sites: [] }); assert.ok(!/By site/.test(box.textContent)); assert.match(box.textContent, /Top Keywords/); assert.ok(!/LLP/.test(box.textContent), 'no site tag when one site is chosen');
  const p = '<img src=x onerror=alert(1)>'; box.replaceChildren(); SW.renderAnalytics(box, { keywords: [kw(p, 1, p, 1)], summary: {}, range: { start: p, end: p }, sites: [{ project_id: 1, site: p, keywords: 1, impressions: 1, clicks: 1, avg_position: p }] }); assert.equal(box.querySelectorAll('img').length, 0); assert.ok(box.textContent.includes(p));
});
test('traffic, all sites: a row per site with this week against the last (a dash when there is nothing to compare), unlinked sites say so, a failing read is shown, and with no account the page says how to add one', () => {
  const { SW, box } = load();
  const row = (o) => ({ id: 1, name: 'A', linked: true, status: 'ok', last_sync_at: '2026-11-28 12:00:00', requests: 1400, visits: 350, prev_requests: 700, prev_visits: 280, ...o });
  SW.renderTraffic(box, { has_sources: true, sites: [row({}), row({ id: 2, name: 'Young', prev_requests: null, prev_visits: null }), row({ id: 3, name: 'Flat', prev_requests: 1400, prev_visits: 350 }), row({ id: 4, name: 'Bad', status: 'error' }), row({ id: 5, name: 'Fresh', last_sync_at: null, requests: null, visits: null, prev_requests: null, prev_visits: null }), row({ id: 6, name: 'None', linked: false })] }, true);
  const rows = [...box.querySelectorAll('tbody tr')]; assert.equal(rows.length, 6); const cells = i => [...rows[i].querySelectorAll('td')].map(c => c.textContent);
  assert.deepEqual(cells(0).slice(1, 5), ['350', '+25%', '1,400', '+100%']); assert.equal(rows[0].querySelector('[data-pick-site]').dataset.pickSite, '1'); assert.match(cells(1)[2], /no comparison yet/); assert.match(cells(2)[2], /no change/);
  assert.ok(rows[3].querySelector('.badge-bad')); assert.match(rows[4].textContent, /waiting for the first read/); assert.deepEqual(cells(4).slice(1, 2), ['–']); assert.match(rows[5].textContent, /Not linked to a Cloudflare zone/); assert.equal(rows[5].querySelector('td[colspan]').getAttribute('colspan'), '5');
  assert.match(box.textContent, /include bots and are sampled estimates/);
  box.replaceChildren(); SW.renderTraffic(box, { has_sources: false, sites: [] }, true); assert.match(box.textContent, /No traffic source is connected yet.*under Traffic sources below/s); assert.equal(box.querySelector('table'), null);
  box.replaceChildren(); SW.renderTraffic(box, { has_sources: false, sites: [] }, false); assert.match(box.textContent, /Ask an administrator/);
});
test('traffic, one site: the weeks compared, a chart, top pages and referrers, the source named with what it counts, errors and notes shown, empty and unlinked states explained; text only', () => {
  const { SW, box } = load();
  const src = (o = {}) => ({ label: 'Cloudflare', account: 'Main', zone: 'example.com', host: 'art.example.com', last_sync_at: '2026-11-28 12:00:00', status: 'ok', error: null, note: null, since: '2026-11-01', days: [['2026-11-26', 100, 30], ['2026-11-27', 150, 40], ['2026-11-28', 120, 35]],
    last7: { requests: 1400, visits: 350 }, prev7: { requests: 700, visits: 280 }, paths: [['/best', 90], ['/other', 10]], referrers: [['google.com', 40]], ...o });
  SW.renderTraffic(box, { site_id: 4, sources: [src()] }, true);
  assert.match(box.textContent, /Cloudflare: art\.example\.com/); assert.match(box.textContent, /Account "Main", zone example\.com\. Cloudflare edge requests, bots included/); assert.match(box.textContent, /Visits, last 7 days: 350\s*\+25% \(the 7 days before\)/); assert.match(box.textContent, /Requests, last 7 days: 1,400\s*\+100%/);
  const svg = box.querySelector('svg.trend'); assert.ok(svg && svg.querySelector('polyline').getAttribute('points').split(' ').length === 3); assert.match(svg.getAttribute('aria-label'), /Requests per day from 2026-11-26 to 2026-11-28: 100, 150, 120/);
  { const svg = box.querySelector('svg.trend'); const labels = [...svg.querySelectorAll('text.trend-axis')].map(x => x.textContent); assert.deepEqual(labels, ['0', '50', '100', '150', '200', '11-26', '11-27', '11-28'], 'a value scale up to a round top and the dates'); assert.deepEqual([...svg.querySelectorAll('circle title')].map(x => x.textContent), ['2026-11-26: 100 requests, 30 visits', '2026-11-27: 150 requests, 40 visits', '2026-11-28: 120 requests, 35 visits'], 'every day says its value'); }
  assert.ok(!/\[object /.test(box.textContent));
  assert.deepEqual([...box.querySelectorAll('tbody tr')].map(r => r.textContent), ['/best90', '/other10', 'google.com40']); assert.match(box.textContent, /Last read 2026-11-28 12:00:00 UTC\. Kept by Sitewright since 2026-11-01/);
  const rn = box.querySelector('[data-action="traffic-sync"]'); assert.ok(rn && rn.dataset.id === '4' && /Read now/.test(rn.textContent), 'an administrator can read this site now'); box.replaceChildren(); SW.renderTraffic(box, { site_id: 4, sources: [src()] }, false); assert.equal(box.querySelector('[data-action="traffic-sync"]'), null, 'not offered to others'); box.replaceChildren(); SW.renderTraffic(box, { site_id: 4, sources: [src()] }, true);
  box.replaceChildren(); SW.renderTraffic(box, { site_id: 4, sources: [src({ prev7: null, status: 'error', error: 'Cloudflare did not accept the token.', note: 'Top pages are not available.' })] }, true); assert.match(box.textContent, /no comparison yet/); assert.match(box.querySelector('.alert-error').textContent, /did not accept the token/); assert.match(box.querySelector('.alert-warn').textContent, /Top pages are not available/);
  box.replaceChildren(); SW.renderTraffic(box, { site_id: 4, sources: [src({ days: [], last_sync_at: null })] }, true); assert.match(box.textContent, /Reading the first numbers now/); assert.equal(box.querySelector('svg'), null);
  box.replaceChildren(); SW.renderTraffic(box, { site_id: 4, sources: [src({ days: [['2026-11-28', 5, 1]], paths: [], referrers: [] })] }, true); assert.equal(box.querySelector('svg'), null, 'one day is not a line'); assert.equal(box.querySelector('table'), null);
  box.replaceChildren(); SW.renderTraffic(box, { site_id: 4, sources: [] }, true); assert.match(box.textContent, /not linked to a Cloudflare zone yet.*Traffic sources below/s); box.replaceChildren(); SW.renderTraffic(box, { site_id: 4, sources: [] }, false); assert.ok(!/Traffic sources below/.test(box.textContent));
  const p = '<img src=x onerror=alert(1)>'; box.replaceChildren(); SW.renderTraffic(box, { site_id: 4, sources: [src({ label: p, account: p, zone: p, host: p, error: p, status: 'error', note: p, since: p, last_sync_at: p, paths: [[p, 1]], referrers: [[p, 1]], days: [[p, 1, 1], [p, 2, 2]] })] }, true); assert.equal(box.querySelectorAll('svg').length, 1, 'only our own chart'); assert.deepEqual([...new Set([...box.querySelector('svg').querySelectorAll('*')].map(n => n.tagName.toLowerCase()))].sort(), ['circle', 'line', 'polygon', 'polyline', 'text', 'title'], 'which holds only drawing parts, never markup from the data'); box.querySelector('svg').remove(); assertInert(box, p, 'traffic'); assert.ok(box.textContent.includes(p));
});
test('traffic, one site: countries, device types and response codes are shown when there are some; when Cloudflare\'s plan has no referrer data that is said plainly (not as a fault), and only then', () => {
  const { SW, box } = load();
  const src = (o = {}) => ({ label: 'Cloudflare', account: 'A', zone: 'z.com', host: 'z.com', last_sync_at: 'x', status: 'ok', error: null, note: null, since: '2026-11-01', days: [['2026-11-27', 1, 1], ['2026-11-28', 2, 1]], last7: { requests: 3, visits: 2 }, prev7: null, paths: [], referrers: [],
    countries: [['US', 900], ['DE', 100]], devices: [['desktop', 600], ['mobile', 400]], statuses: [['200', 950], ['404', 40], ['503', 2]], unavailable: ['referrers'], ...o });
  SW.renderTraffic(box, { site_id: 1, sources: [src()] }, true);
  const heads = [...box.querySelectorAll('h5')].map(h => h.textContent); assert.deepEqual(heads, ['Countries (28 days)', 'Device types (28 days)', 'Response codes (28 days): 404 means a page was not found, 5xx a server error']);
  assert.deepEqual([...box.querySelectorAll('tbody tr')].map(r => r.textContent), ['US900', 'DE100', 'desktop600', 'mobile400', '200950', '40440', '5032']);
  assert.match(box.textContent, /does not include referrer data for this zone's plan/); assert.equal(box.querySelector('.alert-warn'), null, 'a plan limit is not a warning'); assert.equal(box.querySelector('.alert-error'), null);
  box.replaceChildren(); SW.renderTraffic(box, { site_id: 1, sources: [src({ referrers: [['google.com', 5]], unavailable: [] })] }, true); assert.ok(box.querySelector('h5') && /Where visitors came from/.test(box.textContent)); assert.ok(!/does not include referrer data/.test(box.textContent));
  box.replaceChildren(); SW.renderTraffic(box, { site_id: 1, sources: [src({ countries: [], devices: [], statuses: [], unavailable: [] })] }, true); assert.equal([...box.querySelectorAll('h5')].length, 0, 'nothing to list, nothing shown');
  box.replaceChildren(); SW.renderTraffic(box, { site_id: 1, sources: [src({ countries: undefined, devices: undefined, statuses: undefined, unavailable: undefined })] }, true); assert.ok(box.querySelector('svg.trend'), 'an older answer without these still renders');
  const p = '<img src=x onerror=alert(1)>'; box.replaceChildren(); SW.renderTraffic(box, { site_id: 1, sources: [src({ countries: [[p, 1]], devices: [[p, 1]], statuses: [[p, 1]] })] }, true); box.querySelector('svg').remove(); assertInert(box, p, 'traffic facets'); assert.ok(box.textContent.includes(p));
});
test('traffic sources: each account with its state and a link table of zones; the token goes in a password box; an account that cannot be read says why; with none the page explains the token', () => {
  const { SW, box } = load();
  const state = { sources: [{ id: 1, name: 'Main', check_ok: true, check_msg: 'Sees 2 zones', zones: [{ id: 'a'.repeat(32), name: 'example.com' }, { id: 'b'.repeat(32), name: 'other.org' }], zones_error: null }, { id: 2, name: 'Broken', check_ok: false, check_msg: 'Cloudflare did not accept the token.', zones: [], zones_error: 'Cloudflare did not accept the token.' }],
    links: [{ site_id: 5, source_id: 1, zone_id: 'b'.repeat(32), zone_name: 'other.org', last_status: 'ok', last_sync_at: null, last_error: null, note: null }] };
  SW.renderTrafficSources(box, state, [{ id: 4, name: 'Blog' }, { id: 5, name: 'Shop' }]);
  assert.match(box.textContent, /Main.*working.*Sees 2 zones/s); assert.match(box.textContent, /Broken.*problem/s); assert.match(box.querySelector('.alert-error').textContent, /did not accept the token/);
  const sel = id => box.querySelector('#traffic-zone-1-' + id); assert.deepEqual([...sel(5).options].map(o => o.textContent), ['Not linked', 'example.com', 'other.org']); assert.equal(sel(5).value, 'b'.repeat(32)); assert.equal(sel(4).value, '', 'unlinked'); assert.equal(box.querySelector('#traffic-zone-2-4'), null, 'no zone table for an account that cannot be read');
  const saves = [...box.querySelectorAll('[data-action="traffic-link-save"]')]; assert.deepEqual(saves.map(b => [b.dataset.id, b.dataset.source]), [['4', '1'], ['5', '1']]);
  assert.deepEqual([...box.querySelectorAll('[data-action]')].map(b => b.dataset.action).filter(a => a !== 'traffic-link-save'), ['traffic-test', 'traffic-remove', 'traffic-test', 'traffic-remove', 'traffic-sync']);
  assert.ok(!/\[object /.test(box.textContent), 'no unrendered objects (an array passed as a child shows as [object HTMLSpanElement])'); assert.match(box.querySelectorAll('tbody tr')[1].textContent, /ok/); assert.equal(box.querySelector('#traffic-token').type, 'password'); assert.equal(box.querySelector('#traffic-token').value, ''); assert.equal(box.querySelector('details').hasAttribute('open'), false);
  box.replaceChildren(); SW.renderTrafficSources(box, { sources: [], links: [] }, []); assert.match(box.textContent, /Zone: Zone: Read and Zone: Analytics: Read/); assert.equal(box.querySelector('details').hasAttribute('open'), true); assert.equal(box.querySelector('[data-action="traffic-sync"]'), null);
  const p = '<img src=x onerror=alert(1)>'; box.replaceChildren(); SW.renderTrafficSources(box, { sources: [{ id: 1, name: p, check_ok: false, check_msg: p, zones: [{ id: 'a'.repeat(32), name: p }], zones_error: null }], links: [{ site_id: 5, source_id: 1, zone_id: 'a'.repeat(32), last_status: p, last_error: p }] }, [{ id: 5, name: p }]);
  [...box.querySelectorAll('input,select,form')].forEach(i => i.remove()); assertInert(box, p, 'traffic sources');
});
test('all-sites summary: a row per site with its numbers, a dash for no data, the site name picks that site; text only', () => {
  const { SW, box } = load();
  SW.renderSiteSummary(box, { title: 'Watchlist, by site', columns: ['Pages watched', 'Down now'], rows: [{ id: 4, name: 'Blog', cells: ['3', '1'] }, { id: 5, name: 'Shop', cells: [null, null] }, { id: 6, name: 'Zero', cells: ['0', ''] }] });
  assert.equal(box.querySelector('h4').textContent, 'Watchlist, by site'); assert.deepEqual([...box.querySelectorAll('th')].map(h => h.textContent), ['Site', 'Pages watched', 'Down now']);
  const rows = [...box.querySelectorAll('tbody tr')]; assert.equal(rows.length, 3); assert.equal(rows[0].querySelector('[data-pick-site]').dataset.pickSite, '4');
  assert.deepEqual([...rows[0].querySelectorAll('td')].slice(1).map(c => c.textContent), ['3', '1']); assert.deepEqual([...rows[1].querySelectorAll('td')].slice(1).map(c => c.textContent), ['–', '–'], 'no data is a dash'); assert.deepEqual([...rows[2].querySelectorAll('td')].slice(1).map(c => c.textContent), ['0', '–'], 'a real zero stays 0');
  box.replaceChildren(); SW.renderSiteSummary(box, { title: 'T', columns: ['A'], rows: [] }); assert.match(box.textContent, /No sites yet/); assert.equal(box.querySelector('table'), null);
  const p = '<img src=x onerror=alert(1)>'; box.replaceChildren(); SW.renderSiteSummary(box, { title: p, columns: [p], rows: [{ id: 1, name: p, cells: [p] }] }); assert.equal(box.querySelectorAll('img').length, 0); assert.ok(box.textContent.includes(p));
});
test('audit history: the audit being viewed is marked (and says Viewing instead of offering View again); the rest still offer View', () => {
  const { SW, box } = load();
  const done = (id, site) => ({ id, site, base_url: 'https://' + site + '.example', status: 'done', pages: 5, error: null, created_at: '2026-11-28 10:00:00', by_severity: { high: 1, medium: 0, low: 0 }, new: null, fixed: null, avg_score: 80, position: null });
  SW.renderSiteAudits(box, { audits: [done(2, 'b'), done(1, 'a')], queue: { running: 0, waiting: 0, limit: 5 } }, true, 2);
  const rows = [...box.querySelectorAll('tbody tr')]; assert.ok(rows[0].classList.contains('row-selected')); assert.ok(!rows[1].classList.contains('row-selected'));
  assert.match(rows[0].textContent, /Viewing/); assert.ok(!rows[0].querySelector('[data-action="audit-view"]')); assert.ok(rows[1].querySelector('[data-action="audit-view"]'));
  box.replaceChildren(); SW.renderSiteAudits(box, { audits: [done(2, 'b')], queue: { running: 0, waiting: 0, limit: 5 } }, true); assert.ok(box.querySelector('[data-action="audit-view"]'), 'nothing selected: View is offered');
});
test('bulk result for audits: says how many run now and how many wait, so a long line never looks like "done"', () => {
  const { SW, box } = load();
  SW.renderBulkResult(box, { label: 'Site audit', queued: 14, skipped: [], unknown: 0, queue: { running: 5, waiting: 9, limit: 5 } });
  assert.match(box.textContent, /Site audit: 14 queued/); assert.match(box.textContent, /5 audits running now \(up to 5 at once\); 9 waiting in line, and each starts as one finishes/);
  box.replaceChildren(); SW.renderBulkResult(box, { label: 'Site audit', queued: 1, skipped: [], unknown: 0, queue: { running: 1, waiting: 0, limit: 5 } }); assert.match(box.textContent, /1 audit running now \(up to 5 at once\); 0 waiting/);
  box.replaceChildren(); SW.renderBulkResult(box, { label: 'Sync', queued: 1, skipped: [], unknown: 0, queue: null }); assert.ok(!/running now/.test(box.textContent));
});
test('sites page: a box per site, select all, one action chosen from a list, run on selected or on all; a bulk result lists what was skipped and why; all text is text', () => {
  const { SW, box } = load();
  SW.renderSites(box, [{ id: 1, name: 'A', base_url: 'https://a.example', last_status: 'ok', last_sync_at: null, plugin_version: '1.3.1', last_error: null, sync_enabled: 1 }, { id: 2, name: 'B', base_url: 'https://b.example', last_status: 'never', last_sync_at: null, plugin_version: null, last_error: null, sync_enabled: 0 }]);
  assert.deepEqual([...box.querySelectorAll('.site-pick')].map(c => c.value), ['1', '2']); assert.equal(box.querySelector('#sites-pick-all').dataset.change, 'sites-pick-all');
  assert.deepEqual([...box.querySelectorAll('#bulk-action option')].map(o => o.value), ['audit', 'seo', 'profile', 'expiry', 'sync', 'watch', 'connectors', 'cloudflare', 'alias_on', 'alias_off', 'tie_host', 'untie_host']);
  assert.deepEqual([...box.querySelectorAll('[data-action="sites-bulk"], [data-action="sites-bulk-all"]')].map(b => b.dataset.action), ['sites-bulk', 'sites-bulk-all']);
  assert.equal(box.querySelectorAll('.list-item').length, 2, 'the bar is not a site');
  const r = box.querySelector('#bulk-result'); SW.renderBulkResult(r, { label: 'Site audit', queued: 3, skipped: [{ site: 'B', reason: 'an audit of this site is already waiting or running' }], unknown: 0 });
  assert.match(r.textContent, /Site audit: 3 queued, 1 skipped\./); assert.match(r.textContent, /B: an audit of this site is already waiting/); assert.match(r.textContent, /follow them under Site audit/);
  SW.renderBulkResult(r, { label: 'Watch the home page', queued: 0, skipped: [], unknown: 2 }); assert.match(r.textContent, /nothing queued/); assert.match(r.textContent, /2 chosen sites were not found/); assert.ok(r.querySelector('.alert-warn'));
  SW.renderBulkResult(r, { label: 'Sync', queued: 1, skipped: [], unknown: 1 }); assert.match(r.textContent, /They run in the background/); assert.match(r.textContent, /1 chosen site was not found/);
  const p = '<img src=x onerror=alert(1)>'; SW.renderBulkResult(r, { label: p, queued: 1, skipped: [{ site: p, reason: p }], unknown: 0 }); assert.equal(r.querySelectorAll('img').length, 0); assert.ok(r.textContent.includes(p));
  box.replaceChildren(); SW.renderSites(box, [{ id: 1, name: p, base_url: p, last_status: p, last_sync_at: p, plugin_version: p, last_error: p, sync_enabled: 0 }]); assert.equal(box.querySelectorAll('img').length, 0);
});

test('watch from an analysis: the page is filed under the site that owns its address (www ignored, case ignored), never just the site chosen at the top; an address that is nobody\'s asks first', () => {
  const { SW } = load();
  const sites = [{ id: 1, name: 'LLP', base_url: 'https://livelaughpueblo.co' }, { id: 2, name: 'Lise', base_url: 'https://www.lisecook.art' }, { id: 3, name: 'Broken', base_url: 'not a url' }];
  assert.equal(SW.siteForUrl('https://LiveLaughPueblo.co/shop/x/', sites).id, 1); assert.equal(SW.siteForUrl('https://www.livelaughpueblo.co/', sites).id, 1); assert.equal(SW.siteForUrl('https://lisecook.art/about', sites).id, 2);
  assert.equal(SW.siteForUrl('https://livelaughpueblo.co.evil.example/', sites), null, 'a look-alike host is not the site'); assert.equal(SW.siteForUrl('https://evil.example/livelaughpueblo.co', sites), null);
  assert.equal(SW.siteForUrl('nonsense', sites), null); assert.equal(SW.siteForUrl('https://x.example', []), null); assert.equal(SW.siteForUrl('https://x.example', undefined), null);
  // the reported accident: LLP chosen at the top, the analysis on screen is for lisecook.art
  const a = SW.watchTarget('https://lisecook.art/', sites, 1); assert.equal(a.project, 2); assert.match(a.note, /under Lise, the site that address belongs to/); assert.equal(a.ask, null);
  const b = SW.watchTarget('https://livelaughpueblo.co/', sites, 1); assert.deepEqual([b.project, b.note, b.ask], [1, '', null], 'its own site: unchanged');
  const c = SW.watchTarget('https://livelaughpueblo.co/', sites, 0); assert.equal(c.project, 1, 'with All sites chosen it is still filed under the site that owns it');
  const d = SW.watchTarget('https://stranger.example/', sites, 1); assert.equal(d.project, 0); assert.match(d.ask, /not on LLP or on any other site you have added/); assert.match(d.note, /not under any site/);
  const e = SW.watchTarget('https://stranger.example/', sites, 0); assert.deepEqual([e.project, e.note, e.ask], [0, '', null], 'no site chosen and no owner: nothing to ask');
});

test('piwigo photos: before the first read it explains it only reads; afterwards counts, a filter, one row per photo with what is missing and a link to edit it; unknown tags are not "no tags"; text only', () => {
  const { SW, box } = load();
  const site = { id: 7, name: 'Art', base_url: 'https://art.example/' };
  SW.renderPiwigoPhotos(box, site, { summary: { total: 0, title: 0, description: 0, tags: null, tags_known: false, scanned_at: null }, items: [] });
  assert.match(box.textContent, /Not read yet.*nothing in the gallery is changed/s); assert.ok(box.querySelector('[data-action="piwigo-scan"]'));
  const data = { summary: { total: 624, title: 600, description: 610, tags: 20, tags_known: true, scanned_at: '2026-11-28 12:00:00' }, items: [
    { id: 5, name: 'DSC_0005', file: 'DSC_0005.jpg', issues: 'title,description,tags', page_url: 'https://art.example/picture.php?/5' }, { id: 6, name: 'Sunset', file: 'sunset.jpg', issues: 'description', page_url: null }] };
  box.replaceChildren(); SW.renderPiwigoPhotos(box, site, data);
  assert.match(box.textContent, /624 photos read on 2026-11-28 12:00:00 UTC: 600 with the file name as the title, 610 without a description, 20 without tags\./);
  const rows = [...box.querySelectorAll('tbody tr')]; assert.equal(rows.length, 2); assert.match(rows[0].textContent, /DSC_0005/); assert.match(rows[0].textContent, /title is the file name.*no description.*no tags/s); assert.match(rows[1].textContent, /Sunset.*sunset\.jpg.*no description/s);
  const edit = rows[0].querySelector('a'); assert.equal(edit.getAttribute('href'), 'https://art.example/admin.php?page=photo-5'); assert.equal(edit.getAttribute('rel'), 'noopener noreferrer'); assert.equal(rows[1].querySelectorAll('a').length, 1, 'no View link without a page address');
  assert.equal(box.querySelector('#piwigo-issue').dataset.change, 'piwigo-issue'); assert.deepEqual([...box.querySelectorAll('#piwigo-issue option')].map(o => o.value), ['any', 'title', 'description', 'tags']);
  box.replaceChildren(); SW.renderPiwigoPhotos(box, site, { ...data, summary: { ...data.summary, tags: null, tags_known: false } }); assert.match(box.textContent, /tags could not be read, so photos without tags are not listed/); assert.ok(!/without tags\./.test(box.textContent));
  box.replaceChildren(); SW.renderPiwigoPhotos(box, site, { summary: { ...data.summary, title: 0, description: 0, tags: 0 }, items: [] }); assert.match(box.textContent, /Every photo has a title, a description and tags/);
  box.replaceChildren(); SW.renderPiwigoPhotos(box, site, { summary: data.summary, items: [] }, { issue: 'tags', offset: 0, limit: 50 }); assert.match(box.textContent, /Nothing to show here/); assert.equal(box.querySelector('#piwigo-issue').value, 'tags');
  box.replaceChildren(); SW.renderPiwigoPhotos(box, site, { ...data, matched: 10 }, { issue: 'any', offset: 4, limit: 2 }); assert.deepEqual([...new Set([...box.querySelectorAll('[data-action^="piwigo-photos-"]')].map(b => b.dataset.action))], ['piwigo-photos-first', 'piwigo-photos-prev', 'piwigo-photos-next', 'piwigo-photos-last']);
  for (const p of PAYLOADS) { box.replaceChildren(); SW.renderPiwigoPhotos(box, { id: 7, name: p, base_url: 'https://art.example' }, { summary: { ...data.summary, scanned_at: p }, items: [{ id: 9, name: p, file: p, issues: p, page_url: null }] });
    [...box.querySelectorAll('select')].forEach(i => i.remove()); assertInert(box, p, 'piwigo photos'); }
});

test('clarity: before connecting it explains what Clarity is and what it can miss, with only a password token box; connected, it shows each kept answer as small tables of what Clarity returned; errors, empty answers and non-admins are handled; text only', () => {
  const { SW, box } = load();
  const site = { id: 8, name: 'Shop' };
  SW.renderClarity(box, site, { connected: false, status: null, error: null, last_pull_at: null, day: null, pulls: {} }, true);
  assert.match(box.textContent, /ad blocker can hide some visitors.*behaviour, not to count visitors.*Settings, Data Export.*three requests.*10 a day/s); assert.equal(box.querySelector('#clarity-token').type, 'password'); assert.equal(box.querySelector('details').hasAttribute('open'), true); assert.equal(box.querySelectorAll('[data-action]').length, 0); assert.equal(box.querySelector('#clarity-form').dataset.id, '8');
  const d = { connected: true, status: 'ok', error: null, last_pull_at: '2026-11-29 10:00:00', day: '2026-11-29', pulls: {
    all: [{ metricName: 'Traffic', information: [{ totalSessionCount: '9554', totalBotSessionCount: '8369', PagesPerSessionPercentage: 1.0931 }] }, { metricName: 'Empty', information: [] }],
    URL: [{ metricName: 'PopularPages', information: [{ Url: 'https://s.example/a', visitsCount: '40' }, { Url: 'https://s.example/b', visitsCount: null }] }], Source: [] } };
  box.replaceChildren(); SW.renderClarity(box, site, d, true);
  assert.ok(!/\[object /.test(box.textContent)); assert.match(box.textContent, /Last kept: 2026-11-29 \(UTC\).*read 2026-11-29 10:00:00 UTC/s); assert.deepEqual([...box.querySelectorAll('h5')].map(h => h.textContent), ['Totals for the last 24 hours', 'By page', 'By source']);
  const heads = [...box.querySelectorAll('th')].map(h => h.textContent); assert.deepEqual(heads, ['totalSessionCount', 'totalBotSessionCount', 'PagesPerSessionPercentage', 'Url', 'visitsCount']); const cells = [...box.querySelectorAll('tbody td')].map(c => c.textContent); assert.deepEqual(cells, ['9554', '8369', '1.0931', 'https://s.example/a', '40', 'https://s.example/b', '–']);
  assert.match(box.textContent, /No rows\./); assert.match(box.textContent, /Clarity returned nothing for this\./); assert.deepEqual([...box.querySelectorAll('[data-action]')].map(b => b.dataset.action), ['clarity-pull', 'clarity-disconnect']); assert.equal(box.querySelector('details').hasAttribute('open'), false);
  box.replaceChildren(); SW.renderClarity(box, site, d, false); assert.equal(box.querySelector('#clarity-token'), null); assert.equal(box.querySelectorAll('[data-action]').length, 0, 'read-only for others');
  box.replaceChildren(); SW.renderClarity(box, site, { ...d, status: 'error', error: 'Clarity did not accept the token.', day: null, last_pull_at: null, pulls: {} }, true); assert.match(box.querySelector('.alert-error').textContent, /did not accept the token/); assert.match(box.textContent, /Nothing kept yet.*waiting for the first read/s);
  const many = { metricName: 'M', information: Array.from({ length: 30 }, (_, i) => ({ a: i })) }; box.replaceChildren(); SW.renderClarity(box, site, { ...d, pulls: { all: [many] } }, true); assert.equal(box.querySelectorAll('tbody tr').length, 10, 'only the first rows');
  const p = '<img src=x onerror=alert(1)>'; box.replaceChildren(); SW.renderClarity(box, { id: 8, name: p }, { ...d, error: p, status: 'error', day: p, last_pull_at: p, pulls: { all: [{ metricName: p, information: [{ [p]: p, k: p }] }] } }, true); [...box.querySelectorAll('input,form')].forEach(i => i.remove()); assertInert(box, p, 'clarity'); assert.ok(box.textContent.includes(p));
});
test('sites list: every site has a Clarity button, with or without the plugin and whether or not its home page shows the tag (the tag is not always visible)', () => {
  const { SW, box } = load(); const base = { base_url: 'https://x.example', last_status: 'never', last_sync_at: null, plugin_version: null, last_error: null, sync_enabled: 0, discourse: false, piwigo: false };
  SW.renderSites(box, [{ ...base, id: 1, name: 'A', clarity: true }, { ...base, id: 2, name: 'B', clarity: false }, { ...base, id: 3, name: 'C' }, { ...base, id: 4, name: 'D', sync_enabled: 1 }]);
  assert.deepEqual([...box.querySelectorAll('.list-item')].map(i => !!i.querySelector('[data-action="clarity-open"]')), [true, true, true, true]);
});
test('piwigo: before connecting it explains what is needed and shows only the key form; when connected it shows version, update flags, counts and plugins; unknown is not "up to date"; everything is text', () => {
  const { SW, box } = load();
  const site = { id: 7, name: 'Art' };
  SW.renderPiwigo(box, site, { connected: false, state: null, error: null, fetched_at: null, data: null });
  assert.match(box.textContent, /no plugin to install.*GET requests only.*Piwigo 14 or newer/s); assert.equal(box.querySelector('#piwigo-key').type, 'password'); assert.equal(box.querySelector('#piwigo-key-id').type, 'text'); assert.match(box.textContent, /Piwigo shows an ID and a secret; enter both/); assert.match(box.textContent, /does not accept the secret alone/); assert.equal(box.querySelector('#piwigo-form').dataset.id, '7');
  assert.equal(box.querySelector('details').hasAttribute('open'), true); assert.equal(box.querySelectorAll('[data-action]').length, 0); assert.equal(box.querySelector('#piwigo-user'), null); assert.equal(box.querySelector('#piwigo-photos'), null, 'no photos section before connecting');
  const data = { version: '16.5.0', need_update: false, extensions_need_update: true, plugins: [{ name: 'GThumb+', version: '2.0', state: 'active' }, { name: 'Off', version: null, state: 'inactive' }], counts: { photos: 3200, albums: 41, comments_waiting: 2, bogus: 9 }, first_date: '2019-05-04' };
  box.replaceChildren(); SW.renderPiwigo(box, site, { connected: true, state: 'ok', error: null, fetched_at: '2026-11-28 10:00:00', data });
  assert.match(box.textContent, /Piwigo 16\.5\.0.*Up to date.*read 2026-11-28 10:00:00 UTC/s); assert.match(box.textContent, /updates waiting: Yes/); assert.ok(box.querySelectorAll('.badge-bad').length >= 1);
  assert.match(box.textContent, /Photos3,200/); assert.match(box.textContent, /Comments waiting for approval2/); assert.ok(!/bogus/i.test(box.textContent)); assert.match(box.textContent, /First photo added 2019-05-04/); assert.match(box.textContent, /1 of 2 plugins active: GThumb\+ 2\.0/);
  assert.deepEqual([...box.querySelectorAll('[data-action]')].map(b => b.dataset.action), ['piwigo-check', 'piwigo-disconnect', 'piwigo-workspace'], 'the photos and suggestions moved to the Image SEO page: here is a button to open them'); assert.equal(box.querySelector('#piwigo-photos'), null); assert.equal(box.querySelector('details').hasAttribute('open'), false); assert.equal(box.querySelector('#piwigo-key').value, ''); assert.equal(box.querySelector('#piwigo-key-id').value, '');
  box.replaceChildren(); SW.renderPiwigo(box, site, { connected: true, state: 'ok', error: null, fetched_at: 'x', data: { ...data, need_update: null, extensions_need_update: null } }); assert.match(box.textContent, /Update status unknown/); assert.match(box.textContent, /updates waiting: Unknown/); assert.ok(!/Up to date/.test(box.textContent));
  box.replaceChildren(); SW.renderPiwigo(box, site, { connected: true, state: 'ok', error: null, fetched_at: 'x', data: { ...data, need_update: true } }); assert.match(box.textContent, /An update is available/);
  box.replaceChildren(); SW.renderPiwigo(box, site, { connected: true, state: 'error', error: 'The gallery did not accept the key.', fetched_at: null, data: null }); assert.match(box.querySelector('.alert-error').textContent, /did not accept the key/); assert.match(box.textContent, /Nothing read yet/);
  for (const p of PAYLOADS) { box.replaceChildren(); SW.renderPiwigo(box, { id: 7, name: p }, { connected: true, state: 'ok', error: p, fetched_at: p, data: { ...data, version: p, first_date: p, plugins: [{ name: p, version: p, state: 'active' }] } });
    [...box.querySelectorAll('input,form')].forEach(i => i.remove()); assertInert(box, p, 'piwigo'); }
});

test('overview: an "Updates waiting" column says what is waiting, "none" when a site reports and nothing is, and a dash when nothing reports; text only', () => {
  const { SW, box } = load();
  const site = (id, name, updates) => ({ id, name, base_url: 'https://' + name + '.example', plugin: false, last_score: null, last_analyzed_at: null, impressions: null, clicks: null, not_found: 0, watched: 0, down: 0, updates });
  SW.renderOverview(box, { sites: [site(1, 'a', ['WordPress', '2 plugins']), site(2, 'b', []), site(3, 'c', null), site(4, 'd', undefined)] });
  assert.ok([...box.querySelectorAll('th')].some(h => h.textContent === 'Updates waiting'));
  const cell = i => box.querySelectorAll('tbody tr')[i].querySelectorAll('td')[3];
  assert.equal(cell(0).textContent, 'WordPress, 2 plugins'); assert.ok(cell(0).querySelector('.badge-bad')); assert.equal(cell(1).textContent, 'none'); assert.ok(cell(1).querySelector('.badge-ok')); assert.equal(cell(2).textContent, '–'); assert.equal(cell(3).textContent, '–');
  const p = '<img src=x onerror=alert(1)>'; box.replaceChildren(); SW.renderOverview(box, { sites: [site(1, 'a', [p])] }); assert.equal(box.querySelectorAll('img').length, 0); assert.ok(box.textContent.includes(p));
});

test('discourse: before connecting it explains what is needed and shows only the form; when connected it shows version, what is behind, problems and counts; the key is a password box; everything from the forum is text', () => {
  const { SW, box } = load();
  const site = { id: 5, name: 'Forum' };
  SW.renderDiscourse(box, site, { connected: false, api_user: null, state: null, error: null, fetched_at: null, data: null });
  assert.match(box.textContent, /no plugin to install.*Sitewright reads.*Read-only.*SEO tools/s); assert.equal(box.querySelector('#discourse-key').type, 'password'); assert.equal(box.querySelector('#discourse-form').dataset.id, '5');
  assert.equal(box.querySelector('details').hasAttribute('open'), true); assert.equal(box.querySelectorAll('[data-action]').length, 0);
  const data = { installed: '3.4.1', latest: '3.5.0', behind: 2, plugins: [{ name: 'solved', version: '0.1', enabled: true }, { name: 'poll', version: null, enabled: false }], themes_total: 3,
    themes_behind: [{ name: 'Tag Icons', component: true, commits_behind: 1 }], problems: [{ priority: 'high', message: 'Email is not working' }, { priority: 'low', message: 'Slow' }], stats: { topics_count: 1200, users_count: 340, bogus: 5 }, title: 'T' };
  box.replaceChildren(); SW.renderDiscourse(box, site, { connected: true, api_user: 'adm', state: 'ok', error: null, fetched_at: '2026-11-28 10:00:00', data });
  assert.match(box.textContent, /Discourse 3\.4\.1.*3\.5\.0 is available \(2 versions behind\).*read 2026-11-28 10:00:00 UTC/s); assert.match(box.textContent, /Tag Icons \(component\), 1 commit/);
  assert.match(box.textContent, /Email is not working/); assert.ok(box.querySelector('.badge-bad')); assert.match(box.textContent, /Topics1,200/); assert.match(box.textContent, /Members340/); assert.ok(!/bogus/i.test(box.textContent));
  assert.match(box.textContent, /1 of 2 plugins enabled: solved 0\.1/); assert.equal(box.querySelector('#discourse-user').value, 'adm'); assert.equal(box.querySelector('#discourse-key').value, '');
  assert.deepEqual([...box.querySelectorAll('[data-action]')].map(b => b.dataset.action), ['discourse-check', 'discourse-disconnect', 'discourse-plugin-pair']); assert.equal(box.querySelector('details').hasAttribute('open'), false);
  box.replaceChildren(); SW.renderDiscourse(box, site, { connected: true, api_user: 'adm', state: 'error', error: 'The forum refused the key.', fetched_at: null, data: null }); assert.match(box.querySelector('.alert-error').textContent, /refused the key/); assert.match(box.textContent, /Nothing read yet/);
  box.replaceChildren(); SW.renderDiscourse(box, site, { connected: true, api_user: 'adm', state: 'ok', error: null, fetched_at: 'x', data: { ...data, behind: 0, latest: '3.4.1', themes_behind: [], problems: [] } }); assert.match(box.textContent, /Up to date/); assert.match(box.textContent, /None\./);
  for (const p of PAYLOADS) { box.replaceChildren(); SW.renderDiscourse(box, { id: 5, name: p }, { connected: true, api_user: 'a', state: 'ok', error: p, fetched_at: p, data: { ...data, installed: p, themes_behind: [{ name: p, component: false, commits_behind: 1 }], problems: [{ priority: 'high', message: p }], plugins: [{ name: p, version: p, enabled: true }] } });
    [...box.querySelectorAll('input,form')].forEach(i => i.remove()); assertInert(box, p, 'discourse'); }
});

test('media worklist: counts by how good the suggestion is, one editable box per image, bulk actions, paging; before the first read it explains what is needed; everything is text', () => {
  const { SW, box } = load();
  const data = (over = {}) => ({ summary: { open: 120, good: 10, fair: 60, none: 50, applied: 5, skipped: 2, scanned_at: '2026-11-18 14:00:00' }, items: [
    { id: 11, url: 'https://s.example/wp-content/uploads/a.png', title: 'A', parent_title: 'Chili Tote Bag', parent_url: 'https://s.example/shop/x/', suggestion: 'Chili Tote Bag (front view)', confidence: 'good' },
    { id: 12, url: 'https://s.example/wp-content/uploads/Spicy-clothing.jpg', title: '', parent_title: '', parent_url: null, suggestion: 'Spicy clothing', confidence: 'fair' },
    { id: 13, url: 'https://s.example/wp-content/uploads/g.jpg', title: '', parent_title: '', parent_url: null, suggestion: null, confidence: 'none' }], ...over });
  SW.renderMediaFill(box, data());
  assert.match(box.textContent, /120 images still without alt text: 10 with a suggestion from their page or product, 60 from the file name to check, 50 that need a person\. 5 done\. 2 left as they are/); assert.match(box.textContent, /Read on 2026-11-18 14:00:00 UTC/);
  const rows = [...box.querySelectorAll('tbody tr')]; assert.equal(rows.length, 3);
  assert.deepEqual(rows.map(r => r.querySelector('.media-alt').value), ['Chili Tote Bag (front view)', 'Spicy clothing', '']); assert.deepEqual(rows.map(r => r.querySelector('.media-pick').dataset.conf), ['good', 'fair', 'none']);
  assert.match(rows[0].textContent, /a\.png.*on: Chili Tote Bag.*from the page or product/); assert.ok(rows[0].querySelector('.badge-ok')); assert.match(rows[2].textContent, /needs a person/);
  assert.deepEqual([...box.querySelectorAll('[data-action]')].map(b => b.dataset.action), ['media-scan', 'media-tick-good', 'media-apply', 'media-skip', 'media-skip-none', 'media-page-next']);
  assert.equal(box.querySelector('#media-conf').dataset.change, 'media-conf'); assert.match(box.querySelector('[data-action="media-skip-none"]').textContent, /Leave all 50 that need a person/);
  box.replaceChildren(); SW.renderMediaFill(box, data({ summary: { open: 103, good: 10, fair: 43, none: 50, applied: 0, skipped: 0, scanned_at: 'x' } }), { conf: 'all', offset: 100, limit: 50 }); assert.deepEqual([...box.querySelectorAll('[data-action]')].map(b => b.dataset.action).filter(a => a.startsWith('media-page')), ['media-page-prev'], 'last page: Previous only');
  box.replaceChildren(); SW.renderMediaFill(box, { summary: { open: 0, good: 0, fair: 0, none: 0, applied: 0, skipped: 0, scanned_at: null }, items: [] }); assert.match(box.textContent, /Not read yet.*"Image list"/); assert.ok(box.querySelector('[data-action="media-scan"]'));
  for (const p of PAYLOADS) { box.replaceChildren(); SW.renderMediaFill(box, data({ items: [{ id: 1, url: 'https://s.example/' + p, title: p, parent_title: p, parent_url: p, suggestion: p, confidence: 'good' }] }));
    const inputs = [...box.querySelectorAll('input,select')]; assert.equal(inputs.find(i => i.classList.contains('media-alt')).value, p); inputs.forEach(i => i.remove()); assertInert(box, p, 'media worklist'); assert.ok(box.textContent.includes(p) || p.length > 200); }
});
test('image changes: what changed on the site is listed with Undo only while it can still be undone; all text is plain text', () => {
  const { SW, box } = load();
  SW.renderMediaChanges(box, { changes: [{ id: 1, image_url: 'https://s.example/a.png', old_alt: 'old', new_alt: 'new', old_title: 'Old', new_title: null, applied_at: '2026-11-18 10:00:00', undone_at: null },
    { id: 2, image_url: 'https://s.example/b.png', old_alt: '', new_alt: 'b', old_title: '', new_title: 'B', applied_at: '2026-11-18 09:00:00', undone_at: '2026-11-18 11:00:00' }] });
  const rows = [...box.querySelectorAll('tbody tr')]; assert.equal(rows.length, 2);
  assert.match(rows[0].textContent, /alt text: "old" → "new"/); assert.doesNotMatch(rows[0].textContent, /title:/, 'an unchanged title is not listed');
  assert.deepEqual([...rows[0].querySelectorAll('[data-action]')].map(b => [b.dataset.action, b.dataset.id]), [['media-undo', '1']]); assert.equal(rows[1].querySelector('[data-action]'), null); assert.match(rows[1].textContent, /undone/);
  box.replaceChildren(); SW.renderMediaChanges(box, { changes: [] }); assert.equal(box.textContent, '');
  for (const p of PAYLOADS) { box.replaceChildren(); SW.renderMediaChanges(box, { changes: [{ id: 1, image_url: p, old_alt: p, new_alt: p, old_title: p, new_title: p, applied_at: p, undone_at: null }] }); assertInert(box, p, 'media changes'); assert.ok(box.textContent.includes(p)); }
});

test('google accounts: each says whether Analytics is allowed; one that is not has an "Allow Google Analytics" button naming the account; one that is does not', () => {
  const { SW, box } = load();
  SW.renderGsc(box, { configured: true, redirect_uri: 'x', accounts: [{ id: 1, label: 'A', status: 'ok', error: null, analytics: false, properties: [] }, { id: 2, label: 'B', status: 'ok', error: null, analytics: true, properties: [] }], links: [] }, []);
  assert.match(box.textContent, /Analytics not allowed yet/); assert.match(box.textContent, /Analytics allowed/);
  const b = [...box.querySelectorAll('[data-action="gsc-connect"]')].filter(x => /Allow Google Analytics/.test(x.textContent)); assert.equal(b.length, 1); assert.equal(b[0].dataset.id, '1');
});

test('google accounts: the email is shown (or says it is unknown); every account can be renamed; a duplicate offers Merge into the earlier one and warns against Remove', () => {
  const { SW, box } = load();
  SW.renderGsc(box, { configured: true, redirect_uri: 'x', accounts: [{ id: 1, label: 'A', email: 'a@example.com', status: 'ok', error: null, analytics: true, properties: [{ site_url: 's', permission: 'o' }] }, { id: 2, label: 'B', email: '', status: 'ok', error: null, analytics: false, properties: [{ site_url: 's', permission: 'o' }], same_as: 'A', same_as_id: 1 }], links: [] }, []);
  assert.match(box.textContent, /\(a@example\.com\)/); assert.match(box.textContent, /email not known/);
  assert.equal(box.querySelectorAll('[data-action="gsc-rename"]').length, 2);
  const m = box.querySelectorAll('[data-action="gsc-merge"]'); assert.equal(m.length, 1); assert.equal(m[0].dataset.id, '2'); assert.equal(m[0].dataset.into, '1'); assert.match(box.textContent, /Do not use Remove here/);
});

test('google analytics: all sites compare this week with the one before (a dash when there is nothing to compare); one site shows sessions, page views, the 28-day people figure with its caveat, pages, channels and the time zone; unlinked and empty states say what to do', () => {
  const { SW, box } = load();
  SW.renderGa(box, { sites: [{ id: 1, name: 'Linked', linked: true, status: 'ok', last_sync_at: '2026-11-29 04:00:00', last7: { sessions: 120, views: 300 }, prev7: { sessions: 100, views: 300 } }, { id: 2, name: 'Young', linked: true, status: 'ok', last_sync_at: null, last7: { sessions: 3, views: 4 }, prev7: null }, { id: 3, name: 'Bad', linked: true, status: 'error', last_sync_at: null, last7: null, prev7: null }, { id: 4, name: 'None', linked: false }] }, true, 0);
  const rows = [...box.querySelectorAll('tbody tr')].map(r => r.textContent);
  assert.match(rows[0], /Linked120\+20%300no change2026-11-29/); assert.match(rows[1], /Young3no comparison yet4no comparison yetwaiting for the first read/); assert.match(rows[2], /could not read/); assert.match(rows[3], /Not linked to a Google Analytics property/);
  assert.equal(box.querySelectorAll('[data-pick-site]').length + box.querySelectorAll('button.btn-link').length >= 4, true);
  box.replaceChildren(); SW.renderGa(box, { sites: [{ id: 4, name: 'None', linked: false }] }, true, 0); assert.match(box.textContent, /No site is linked.*Google Analytics properties below/s); assert.equal(box.querySelector('table'), null);
  box.replaceChildren(); SW.renderGa(box, { sites: [{ id: 4, name: 'None', linked: false }] }, false, 0); assert.ok(!/below/.test(box.textContent));
  const one = { linked: true, property: 'School Website', property_id: 'properties/1', time_zone: 'America/Denver', status: 'ok', error: null, last_sync_at: '2026-11-29 04:00:00', totals: { sessions: 280, users: 150, views: 560, engaged: 232 }, last7: { sessions: 100, views: 200 }, prev7: { sessions: 80, views: 200 }, days: [['2026-08-01', 10], ['2026-08-02', 12]], pages: [['/', 200, 120, 300]], channels: [['Organic Search', 150, 100, 320]] };
  box.replaceChildren(); SW.renderGa(box, one, true, 7);
  assert.match(box.textContent, /School Website/); assert.match(box.textContent, /Sessions, last 7 days: 100.*\+25%/s); assert.match(box.textContent, /280 sessions, 150 people, 560 page views, 232 engaged sessions/); assert.match(box.textContent, /cannot be added up from the days/);
  assert.match(box.textContent, /2026-08-01 to 2026-08-02.*America\/Denver.*newest days can still change/s); assert.match(box.textContent, /Top pages.*\/300120/s); assert.match(box.textContent, /Organic Search150100/); assert.equal(box.querySelector('[data-action="ga-sync"]').dataset.id, '7');
  box.replaceChildren(); SW.renderGa(box, one, false, 7); assert.equal(box.querySelector('[data-action="ga-sync"]'), null, 'only admins read now');
  box.replaceChildren(); SW.renderGa(box, { linked: false }, true, 7); assert.match(box.textContent, /not linked.*properties below/s);
  box.replaceChildren(); SW.renderGa(box, { ...one, last_sync_at: null, days: [], status: 'new' }, true, 7); assert.match(box.textContent, /Reading the first numbers now/);
  box.replaceChildren(); SW.renderGa(box, { ...one, days: [], totals: null }, true, 7); assert.match(box.textContent, /no visits recorded/);
  box.replaceChildren(); SW.renderGa(box, { ...one, status: 'error', error: 'Google Analytics Data API is not switched on' }, true, 7); assert.match(box.querySelector('.alert-error').textContent, /not switched on/);
});
test('google analytics links: a row per site with every readable property grouped by account, the current one selected; accounts that have not allowed Analytics are named with what to do; none allowed says so; everything is text', () => {
  const { SW, box } = load();
  const state = { accounts: [{ id: 1, label: 'Main', email: 'me@example.com', error: null, properties: [{ id: 'properties/1', name: 'School Website', account: 'Canvas' }, { id: 'properties/2', name: 'Other', account: 'Canvas' }] }], missing: [{ id: 2, label: 'Old (old@example.com)' }], links: [{ site_id: 5, account_id: 1, property_id: 'properties/2', last_status: 'ok', last_sync_at: '2026-11-29 04:00:00', last_error: null }] };
  SW.renderGaLinks(box, state, [{ id: 5, name: 'School', base_url: 'https://s.example' }, { id: 6, name: 'Bare', base_url: 'https://b.example' }]);
  assert.match(box.querySelector('.alert-warn').textContent, /Old \(old@example\.com\).*Allow Google Analytics/s);
  assert.equal(box.querySelector('#ga-link-5').value, '1|properties/2'); assert.equal(box.querySelector('#ga-link-6').value, ''); assert.equal(box.querySelector('optgroup').label, 'Main (me@example.com)'); assert.equal(box.querySelectorAll('#ga-link-5 option').length, 3);
  assert.equal(box.querySelector('[data-action="ga-link-save"][data-id="5"]') !== null, true); assert.match(box.textContent, /ok.*2026-11-29 04:00:00 UTC/s);
  box.replaceChildren(); SW.renderGaLinks(box, { accounts: [], missing: [{ id: 2, label: 'Old' }], links: [] }, [{ id: 5, name: 'School' }]); assert.match(box.textContent, /No Google account has allowed Google Analytics yet/); assert.equal(box.querySelector('select'), null);
  box.replaceChildren(); SW.renderGaLinks(box, { accounts: [{ id: 1, label: 'Main', email: '', error: 'Google Analytics Admin API is not switched on', properties: [] }], missing: [], links: [] }, [{ id: 5, name: 'School' }]); assert.match(box.querySelector('.alert-error').textContent, /Admin API is not switched on/);
});

test('service accounts: a button to add one is always there (even before a Google sign-in is set up); an added one is named as a service account and offers no Allow Analytics / Merge', () => {
  const { SW, box } = load();
  SW.renderGsc(box, { configured: false, redirect_uri: 'x', accounts: [], links: [] }, []);
  assert.equal(box.querySelectorAll('[data-action="gsc-service"]').length, 1);
  box.replaceChildren();
  SW.renderGsc(box, { configured: true, redirect_uri: 'x', accounts: [{ id: 3, label: 'Service account', email: 'robot@example.iam.gserviceaccount.com', service: true, status: 'ok', error: null, analytics: true, properties: [{ site_url: 's', permission: 'o' }] }], links: [] }, []);
  assert.match(box.textContent, /service account robot@example\.iam\.gserviceaccount\.com/);
  assert.equal(box.querySelectorAll('[data-action="gsc-merge"]').length, 0); assert.equal([...box.querySelectorAll('[data-action="gsc-connect"]')].filter(x => /Allow Google Analytics/.test(x.textContent)).length, 0);
});

test('piwigo suggestions: waiting ones can be applied, edited or skipped; applied ones can be undone; nothing is offered without Azure; everything is text', () => {
  const { dom, SW, box } = load();
  const site = { id: 9, base_url: 'https://gallery.example/' };
  const evil = '<img src=x onerror=alert(1)>';
  const item = (id, state, extra = {}) => Object.assign({ id, photo_id: 100 + id, name: 'IMG_' + id, file: 'IMG_' + id + '.jpg', issues: 'title', title: 'Morning light', description: 'I took this at dawn.', tags: ['sunrise', 'ridge'], state }, extra);
  SW.renderPiwigoSuggestions(box, site, { azure: false, counts: { pending: 0 }, left: 5, state: 'pending', items: [] });
  assert.match(box.textContent, /set up Azure OpenAI/); assert.equal(box.querySelector('[data-action="piwigo-suggest"]').disabled, true);
  SW.renderPiwigoSuggestions(box, site, { azure: true, counts: { pending: 2, applied: 1, dismissed: 0, failed: 1 }, left: 3, state: 'pending', items: [item(1, 'pending'), item(2, 'pending', { title: evil, tags: [evil] })] });
  assert.equal(box.querySelector('[data-action="piwigo-suggest"]').disabled, false); assert.match(box.textContent, /3 photos that need attention have no suggestion yet/);
  assert.equal(box.querySelectorAll('[data-action="piwigo-sg-apply"]').length, 2); assert.equal(box.querySelectorAll('[data-action="piwigo-sg-edit"]').length, 2); assert.equal(box.querySelectorAll('[data-action="piwigo-sg-skip"]').length, 2);
  assert.ok(box.querySelector('[data-action="piwigo-sg-apply-all"]')); assert.match(box.textContent, /Morning light/); assert.ok(box.textContent.includes(evil)); assert.equal(box.querySelectorAll('img,script').length, 0);
  assert.equal(box.querySelector('a').href, 'https://gallery.example/admin.php?page=photo-101');
  SW.renderPiwigoSuggestions(box, site, { azure: true, counts: {}, left: 0, state: 'pending', items: [{ ...item(1, 'pending'), thumb: 'https://gallery.example/_data/i/1-sm.jpg', page_url: 'https://gallery.example/picture.php?/1' }, { ...item(2, 'pending'), thumb: 'javascript:alert(1)' }] });
  assert.equal(box.querySelectorAll('img.sg-thumb').length, 1, 'a picture only for an http(s) address'); assert.equal(box.querySelector('img.sg-thumb').getAttribute('src'), '/api/image-proxy?u=' + encodeURIComponent('https://gallery.example/_data/i/1-sm.jpg')); assert.equal(box.querySelectorAll('.sg-card').length, 2); assert.equal(box.querySelector('[data-sg-form]'), null, 'editing happens in the big editor, not inline');
  SW.renderPiwigoSuggestions(box, site, { azure: true, counts: { applied: 1 }, left: 0, state: 'applied', items: [item(3, 'applied')] });
  assert.ok(box.querySelector('[data-action="piwigo-sg-undo"]')); assert.equal(box.querySelector('[data-action="piwigo-sg-apply"]'), null);
  SW.renderPiwigoSuggestions(box, site, { azure: true, counts: { failed: 1 }, left: 0, state: 'failed', items: [item(4, 'failed', { error: 'Azure\'s content filter declined this photo.' })] });
  assert.match(box.textContent, /content filter declined/); assert.equal(box.querySelector('[data-action="piwigo-sg-apply"]'), null);
});

const auditWith = (types, extra = {}) => ({ audit: { id: 5, base_url: 'https://h.example', status: 'done', pages: 4, stopped_early: 0, summary: { pages: 4, avg_score: 80, new: 1, fixed: 2, by_severity: { high: 0, medium: 0, low: 0 }, ...extra } }, types });
const typeRow = (remedy, code = 'redirect_chain') => ({ code, severity: 'medium', title: 'T', advice: 'A', count: 2, remedy });
test('audit report: how-to steps are a list of text; a script in a step stays text', () => {
  const { SW, box } = load();
  SW.renderSiteAuditReport(box, auditWith([typeRow({ steps: ['One', 'Two <b>x</b>', '<script>alert(1)</script>'], fix: null })]), true);
  const d = box.querySelector('details.how-to'); assert.ok(d); assert.match(d.querySelector('summary').textContent, /How to fix/);
  const li = [...d.querySelectorAll('ol > li')]; assert.equal(li.length, 3); assert.equal(li[2].textContent, '<script>alert(1)</script>');
  assert.equal(box.querySelector('[data-action="audit-fix"]'), null); assertInert(box, 'steps', 'how-to');
});
test('audit report: fix button when available (with its data), reason text when not, note only for viewers', () => {
  const { SW, box } = load();
  const fix = (o = {}) => ({ steps: ['s'], fix: { action: 'redirect', label: 'Create a redirect', available: true, why_not: null, ...o } });
  SW.renderSiteAuditReport(box, auditWith([typeRow(fix())]), true);
  const b = box.querySelector('[data-action="audit-fix"]'); assert.ok(b); assert.equal(b.disabled, false); assert.equal(b.textContent, 'Create a redirect');
  assert.equal(b.dataset.audit, '5'); assert.equal(b.dataset.fix, 'redirect'); assert.equal(b.dataset.code, 'redirect_chain'); assert.equal(b.dataset.confirm, undefined);
  box.replaceChildren(); SW.renderSiteAuditReport(box, auditWith([typeRow(fix({ action: 'plugin_headers', confirm: true }), 'hdr_hsts')]), true);
  assert.equal(box.querySelector('[data-action="audit-fix"]').dataset.confirm, '1');
  box.replaceChildren(); SW.renderSiteAuditReport(box, auditWith([typeRow(fix({ available: false, why_not: 'Connect the WordPress plugin first <i>' }))]), true);
  assert.equal(box.querySelector('[data-action="audit-fix"]'), null); assert.match(box.textContent, /Connect the WordPress plugin first <i>/); assert.equal(box.querySelector('i'), null);
  box.replaceChildren(); SW.renderSiteAuditReport(box, auditWith([typeRow(fix())]), false);
  assert.equal(box.querySelector('[data-action="audit-fix"]'), null); assert.ok(box.querySelector('details.how-to')); assert.match(box.textContent, /editors can press/);
  assertInert(box, 'fix', 'fix row');
});
test('audit report: a 0-page audit shows the note, no score line and no comparison', () => {
  const { SW, box } = load();
  const d = auditWith([], { note: 'robots.txt blocked the whole site, so no page could be read.' }); d.audit.pages = 0; d.audit.summary.avg_score = 0;
  SW.renderSiteAuditReport(box, d, true);
  assert.match(box.querySelector('.alert').textContent, /robots\.txt blocked/); assert.doesNotMatch(box.textContent, /pages checked|average score|fixed\./);
});
test('single-page analysis lists more findings with how-to steps and no fix button', () => {
  const { SW, box } = load();
  const data = { ...seoData('https://x.example/'), findings: [{ code: 'heading_skip', severity: 'low', title: 'Skipped heading level', detail: 'H1 then H3', remedy: { steps: ['Fix <b>it</b>'], fix: { action: 'redirect', label: 'x', available: true, why_not: null } } }] };
  SW.renderSeoResults(box, data); assert.match(box.textContent, /More findings/); assert.match(box.textContent, /Skipped heading level/); assert.match(box.textContent, /H1 then H3/);
  assert.equal(box.querySelectorAll('details.how-to li').length, 1); assert.equal(box.querySelector('[data-action="audit-fix"]'), null); assert.equal(box.querySelector('b'), null);
  box.replaceChildren(); SW.renderSeoResults(box, seoData('https://x.example/')); assert.doesNotMatch(box.textContent, /More findings/);
});

// ---- the audit-fix click handler, driven for real with a stubbed fetch and confirm
async function fixPage({ fixReply, issues = [], confirmAnswer = true, fixData } = {}) {
  const html = '<!doctype html><body><script type="application/json" id="app-config">{"basePath":"","csrfToken":"tok","user":{"role":"admin"}}</script><h2 id="page-title"></h2><div id="c"></div></body>';
  const dom = new JSDOM(html, { runScripts: 'outside-only', url: 'http://localhost/' });
  const calls = [], dialogs = []; let release = null;
  dom.window.confirm = msg => { dialogs.push(msg); return confirmAnswer; };
  dom.window.fetch = async (url, opts) => {
    const method = opts.method, call = { url, method, body: opts.body ? JSON.parse(opts.body) : null };
    const json = d => ({ ok: true, status: 200, json: async () => ({ success: true, message: 'ok', data: d }) });
    if (/\/site-audits\/\d+\/issues/.test(url)) { calls.push(call); return json({ issues }); }
    if (/\/site-audits\/\d+\/fix$/.test(url)) {
      calls.push(call);
      if (fixReply === 'hold') await new Promise(r => { release = r; });
      if (fixReply && fixReply.error) return { ok: false, status: 409, json: async () => ({ success: false, message: fixReply.error }) };
      return json(fixData || { done: 1, skipped: 0, message: 'The site now sends the headers.' });
    }
    return json([]);   // site options and whatever the page loads at start
  };
  dom.window.eval(SRC);
  await new Promise(r => setTimeout(r, 20)); calls.length = 0;
  const SW = dom.window.SW, box = dom.window.document.getElementById('c');
  const run = async (remedy, code = 'hdr_nosniff') => {
    SW.renderSiteAuditReport(box, auditWith([typeRow(remedy, code)]), true);
    const b = box.querySelector('[data-action="audit-fix"]'); b.click(); await new Promise(r => setTimeout(r, 20)); return b;
  };
  return { box, calls, dialogs, run, release: () => release && release() };
}
const hdrFix = (o = {}) => ({ steps: ['s'], fix: { action: 'plugin_headers', label: 'Add headers', available: true, why_not: null, ...o } });
const fixPosts = calls => calls.filter(c => c.method === 'POST');

test('audit-fix: HSTS with the dialog cancelled sends nothing and leaves the button enabled', async () => {
  const t = await fixPage({ confirmAnswer: false }); const b = await t.run(hdrFix({ confirm: true }), 'hdr_hsts');
  assert.equal(t.dialogs.length, 1); assert.match(t.dialogs[0], /insist on https/); assert.equal(t.calls.length, 0); assert.equal(b.disabled, false);
});
test('audit-fix: HSTS accepted sends exactly one POST with hsts and confirm_hsts together', async () => {
  const t = await fixPage(); await t.run(hdrFix({ confirm: true }), 'hdr_hsts');
  const p = fixPosts(t.calls); assert.equal(p.length, 1); assert.equal(p[0].url, '/api/site-audits/5/fix');
  assert.deepEqual(p[0].body, { action: 'plugin_headers', params: { code: 'hdr_hsts', hsts: true, confirm_hsts: true } });
});
test('audit-fix: a header fix without confirm asks nothing and sends neither hsts nor confirm_hsts', async () => {
  const t = await fixPage(); await t.run(hdrFix(), 'hdr_nosniff');
  assert.equal(t.dialogs.length, 0); const p = fixPosts(t.calls); assert.equal(p.length, 1);
  assert.deepEqual(p[0].body, { action: 'plugin_headers', params: { code: 'hdr_nosniff' } });
});
test('audit-fix: a redirect fix sends no urls (the server picks them) and, when findings remain, shows the count and lets the button be pressed again', async () => {
  const t = await fixPage({ fixData: { done: 50, skipped: 0, remaining: 70, message: '50 redirects created. They reach the site at its next sync. 70 more: press again.' } });
  const b = await t.run({ steps: ['s'], fix: { action: 'redirect', label: 'Create a redirect', available: true, why_not: null } }, 'redirect_chain');
  assert.equal(t.calls.filter(c => c.method === 'GET').length, 0, 'no issue list is fetched');
  const p = fixPosts(t.calls); assert.equal(p.length, 1); assert.deepEqual(p[0].body, { action: 'redirect', params: { code: 'redirect_chain' } });
  assert.match(b.closest('.fix-row').querySelector('.fix-msg').textContent, /70 more: press again/); assert.equal(b.disabled, false);
});
test('audit-fix: while pending the button is disabled and a second click sends nothing', async () => {
  const t = await fixPage({ fixReply: 'hold' }); const b = await t.run(hdrFix());
  assert.equal(b.disabled, true); b.click(); await new Promise(r => setTimeout(r, 20)); assert.equal(fixPosts(t.calls).length, 1);
  t.release(); await new Promise(r => setTimeout(r, 20));
});
test('audit-fix: a server error is shown as text in the row and the button works again', async () => {
  const t = await fixPage({ fixReply: { error: 'The site did not accept <b>it</b>' } }); const b = await t.run(hdrFix());
  const row = b.closest('.fix-row'); assert.equal(row.querySelector('.alert').textContent, 'The site did not accept <b>it</b>'); assert.equal(row.querySelector('b'), null); assert.equal(b.disabled, false);
});
test('audit-fix: success shows the server message plus the re-run note and keeps the button disabled', async () => {
  const t = await fixPage(); const b = await t.run(hdrFix());
  assert.equal(b.closest('.fix-row').querySelector('.fix-msg').textContent, 'The site now sends the headers. Run the audit again to confirm.'); assert.equal(b.disabled, true);
});

test('renderPiwigoPlugin: not paired, paired and ok, too old, error; the secret is never in the page; hostile text from the plugin stays inert', () => {
  const { SW, box } = load();
  const site = { id: 3, name: 'Gallery', base_url: 'https://g.example' };
  const off = { read: false, sitemap: false, seo_tags: false };
  SW.renderPiwigoPlugin(box, site, { paired: false, version: null, features: off, inventory: null, sitemap_url: null, last_status: null, last_error: null, fetched_at: null });
  assert.match(box.textContent, /Sitewright plugin/); assert.match(box.textContent, /Pair/); assert.equal(box.querySelectorAll('#piwigo-plugin-form').length, 1);
  box.replaceChildren(); SW.renderPiwigoPlugin(box, site, { paired: true, version: '1.0.0', features: { read: true, sitemap: true, seo_tags: false }, inventory: { photos: 4000, photos_public: 3900, photos_private: 100, albums: 5, photos_without_comment: 20 }, sitemap_url: 'https://g.example/plugins/sitewright/sitemap.php', last_status: 'ok', last_error: null, fetched_at: '2026-11-30 10:00:00' });
  assert.match(box.textContent, /1\.0\.0/); assert.match(box.textContent, /3,900|3900/); assert.match(box.textContent, /turned on in Piwigo/); assert.ok(box.querySelector('a[href="https://g.example/plugins/sitewright/sitemap.php"]'));
  box.replaceChildren(); SW.renderPiwigoPlugin(box, site, { paired: true, version: '0.9.0', features: off, inventory: null, sitemap_url: null, last_status: 'error', last_error: 'Update the Sitewright plugin on the gallery to 1.0.0 or newer first.', fetched_at: null });
  assert.match(box.textContent, /Update the Sitewright plugin/);
  for (const p of PAYLOADS) {
    box.replaceChildren(); SW.renderPiwigoPlugin(box, site, { paired: true, version: p, features: off, inventory: null, sitemap_url: p, last_status: 'error', last_error: p, fetched_at: p });
    box.querySelectorAll('form').forEach(f => f.remove()); assertInert(box, p, 'renderPiwigoPlugin');   // the pairing form is a legitimate control
  }
});

test('renderCloudflare: a to-do fix shows the exact change, its risk and an Apply button; done and covered ones do not; changes list with Undo; hostile text stays inert', () => {
  const { SW, box } = load(); const site = { id: 3, name: 'Shop' };
  const d = { zone: { id: 'a'.repeat(32), name: 'shop.example' }, platform: 'wordpress', error: null, changes: [{ id: 7, label: 'Refuse old TLS', zone: 'shop.example', by: 'adm', at: '2026-11-30 10:00:00', undone_at: null }, { id: 6, label: 'Brotli', zone: 'shop.example', by: 'adm', at: '2026-11-29 10:00:00', undone_at: '2026-11-30 09:00:00' }],
    fixes: [{ id: 'min_tls', label: 'Refuse old TLS', why: 'w', risk: 'old devices', status: 'todo', note: '', change: { setting: 'min_tls_version', from: '1.0', to: '1.2' } },
      { id: 'shield', label: 'Challenge', why: 'w', risk: 'r', status: 'todo', note: '', change: { phase: 'p', rules: [{ action: 'managed_challenge', expression: '(http.request.uri.path contains "/wp-login.php")' }] } },
      { id: 'brotli', label: 'Brotli', why: 'w', risk: 'r', status: 'done', note: 'Already set at Cloudflare.', change: {} }, { id: 'cache', label: 'Cache', why: 'w', risk: 'r', status: 'covered', note: 'Already protected by the rule "X".', change: {} }] };
  SW.renderCloudflare(box, site, d);
  assert.equal(box.querySelectorAll('[data-action="cloudflare-apply"]').length, 2); assert.match(box.textContent, /min_tls_version/); assert.match(box.textContent, /1\.0/); assert.match(box.textContent, /old devices/); assert.match(box.textContent, /wp-login\.php/);
  assert.equal(box.querySelectorAll('[data-action="cloudflare-undo"]').length, 1); assert.match(box.textContent, /undone/); assert.match(box.textContent, /Already protected/);
  for (const p of PAYLOADS) {
    box.replaceChildren(); SW.renderCloudflare(box, site, { zone: { id: p, name: p }, platform: p, error: p, changes: [{ id: 1, label: p, zone: p, by: p, at: p, undone_at: null }], fixes: [{ id: 'x', label: p, why: p, risk: p, status: 'todo', note: p, change: { setting: p, from: p, to: p } }] });
    assertInert(box, p, 'renderCloudflare');
  }
});

test('album and wording card, photos and suggestions cards: the picker lists the albums with their size and whether wording is set, the wording form shows the chosen album and what it inherits, the location lookup only appears for a real album, the other cards say which album they follow; hostile album text stays inert', () => {
  const { SW, box } = load(); const site = { id: 3, name: 'Gallery', base_url: 'https://g.example' };
  const albums = [{ id: 8, name: 'Museums / Vehicles', count: 80, set: true }, { id: 20, name: 'Parks', count: 12, set: false }];
  const presets = [{ label: 'Objects', text: 'Focus on the main object.' }];
  SW.renderPiwigoWording(box, site, { album: 8, albums, style: { style: 'Name the object.', location: 'Dubois, Wyoming', from: { style: null, location: null }, presets } });
  const sel = box.querySelector('select[data-change="piwigo-album"]'); assert.ok(sel); assert.equal(sel.value, '8'); assert.equal(sel.options.length, 3); assert.match(sel.options[1].textContent, /Museums \/ Vehicles \(80\).*wording set/); assert.doesNotMatch(sel.options[2].textContent, /wording set/);
  assert.equal(box.querySelector('#sg-style').value, 'Name the object.'); assert.equal(box.querySelector('#sg-location').value, 'Dubois, Wyoming'); assert.match(box.textContent, /written for Museums \/ Vehicles/); assert.ok(box.querySelector('[data-action="piwigo-sg-locate"]')); assert.ok(box.querySelector('[data-action="piwigo-sg-style"]'));
  box.replaceChildren(); SW.renderPiwigoWording(box, site, { album: 0, albums, style: { style: '', location: '', from: { style: 'Museums / Vehicles', location: null }, presets } });
  assert.equal(box.querySelector('[data-action="piwigo-sg-locate"]'), null, 'no lookup for all albums'); assert.match(box.textContent, /inherited/); assert.match(box.textContent, /Now using the wording of "Museums \/ Vehicles"/);
  box.replaceChildren(); SW.renderPiwigoPhotos(box, site, { summary: { total: 3, title: 1, description: 1, tags: 1, tags_known: true, scanned_at: '2026-11-30 10:00:00' }, items: [], albums, album: 20, scan_hours: 24, scan_choices: [0, 6, 12, 24, 72, 168] }, { issue: 'any', offset: 0, limit: 50 });
  assert.equal(box.querySelector('select[data-change="piwigo-scan-timer"]').value, '24'); assert.equal(box.querySelector('select[data-change="piwigo-scan-timer"]').options.length, 6); assert.match(box.textContent, /Refresh on its own/);
  assert.match(box.textContent, /Album: Parks/); assert.equal(box.querySelector('select[data-change="piwigo-album"]'), null, 'the picker is only in the wording card');
  box.replaceChildren(); SW.renderPiwigoSuggestions(box, site, { azure: true, counts: { pending: 3 }, left: 2, state: 'pending', items: [], album: 8, albums, style: { style: '', location: '', from: {}, presets } });
  assert.match(box.textContent, /Album: Museums \/ Vehicles/); assert.ok(box.querySelector('[data-action="piwigo-sg-clear"]'), 'waiting ones can be cleared'); assert.equal(box.querySelector('[data-action="piwigo-sg-undo-all"]'), null);
  box.replaceChildren(); SW.renderPiwigoSuggestions(box, site, { azure: true, counts: { applied: 2 }, left: 0, state: 'applied', items: [], album: 0, albums, style: {} }); assert.ok(box.querySelector('[data-action="piwigo-sg-undo-all"]')); assert.equal(box.querySelector('[data-action="piwigo-sg-clear"]'), null, 'applied ones are undone first');
  for (const p of PAYLOADS) {
    box.replaceChildren(); SW.renderPiwigoWording(box, site, { album: 1, albums: [{ id: 1, name: p, count: 1, set: true }], style: { style: p, location: p, from: { style: p, location: p }, presets: [{ label: p, text: p }] } });
    box.querySelectorAll('textarea,input,select').forEach(f => f.remove()); assertInert(box, p, 'renderPiwigoWording');   // the wording form is a legitimate control
  }
});

test('renderPageRules: two boxes with the saved rules, what the plugin will do is said plainly for each case, the global list is shown; hostile text stays inert', () => {
  const { SW, box } = load(); const site = { id: 3, name: 'Gallery' };
  SW.renderPageRules(box, site, { audit: '/tags', noindex: '*lang=*', global: ['/secret/*'], plugin: { paired: true, noindex: true, version: '1.3.0' } });
  assert.equal(box.querySelector('#rules-audit').value, '/tags'); assert.equal(box.querySelector('#rules-noindex').value, '*lang=*'); assert.match(box.textContent, /told these pages are "noindex"/); assert.match(box.textContent, /\/secret\/\*/); assert.ok(box.querySelector('[data-action="page-rules-save"]'));
  box.replaceChildren(); SW.renderPageRules(box, site, { audit: '', noindex: '', global: [], plugin: { paired: true, noindex: false, version: '1.2.0' } }); assert.match(box.textContent, /does not have "noindex" switched on/);
  box.replaceChildren(); SW.renderPageRules(box, site, { audit: '', noindex: '', global: [], plugin: { paired: false, noindex: false, version: null } }); assert.match(box.textContent, /no Sitewright plugin for Piwigo paired/);
  for (const p of PAYLOADS) { box.replaceChildren(); SW.renderPageRules(box, { id: 1, name: p }, { audit: p, noindex: p, global: [p], plugin: { paired: true, noindex: true, version: p } }); box.querySelectorAll('textarea').forEach(f => f.remove()); assertInert(box, p, 'renderPageRules'); }
});

test('discourse SEO tools: settings with save buttons (bool as a choice), permalinks with add and remove, reports as kept tables with a timer, changes with undo; hostile text from the forum stays inert', () => {
  const { SW, box } = load(); const site = { id: 4, name: 'Forum' };
  SW.renderDiscourseSettings(box, site, { settings: [{ name: 'title', value: 'My forum', default: 'Discourse', description: 'The name', type: 'string', changed: true }, { name: 'allow_index_in_robots_txt', value: 'true', default: 'true', description: '', type: 'bool', changed: false }] });
  assert.equal(box.querySelector('#dts-title').value, 'My forum'); assert.equal(box.querySelector('select#dts-allow_index_in_robots_txt').value, 'true'); assert.equal(box.querySelectorAll('[data-action="discourse-setting-save"]').length, 2); assert.match(box.textContent, /changed from default/); assert.match(box.textContent, /Default: Discourse/); assert.match(box.textContent, /stay away from the whole forum/);
  box.replaceChildren(); SW.renderDiscourseSettings(box, site, { settings: [] }); assert.match(box.textContent, /none of the settings/);
  box.replaceChildren(); SW.renderDiscoursePermalinks(box, site, { permalinks: [{ id: 3, url: '/old', kind: 'topic', target: '42' }], types: ['topic_id', 'external_url'] }); assert.equal(box.querySelector('[data-action="discourse-permalink-remove"]').dataset.id, '3'); assert.equal(box.querySelector('#dtp-type').options.length, 2); assert.ok(box.querySelector('[data-action="discourse-permalink-add"]'));
  box.replaceChildren(); SW.renderDiscourseReports(box, site, { refresh_hours: 24, choices: [0, 6, 12, 24, 72, 168], reports: { trending_search: { label: 'What members search for', fetched_at: '2026-12-01 10:00:00', error: null, columns: ['Term', 'Searches'], rows: [['sacred plants', 12]] }, web_crawlers: { label: 'Crawlers', fetched_at: null, error: null, columns: [], rows: [] }, top_referred_topics: { label: 'Topics', fetched_at: '2026-12-01', error: 'This forum does not have the report', columns: [], rows: [] } } });
  assert.equal(box.querySelector('select[data-change="discourse-timer"]').value, '24'); assert.match(box.textContent, /sacred plants/); assert.match(box.textContent, /Not read yet/); assert.match(box.textContent, /does not have the report/);
  box.replaceChildren(); SW.renderDiscourseChanges(box, site, { changes: [{ id: 1, kind: 'setting', target: 'title', by: 'adm', at: '2026-12-01 10:00:00', undone_at: null }, { id: 2, kind: 'robots', target: 'robots.txt', by: 'adm', at: 'x', undone_at: 'y' }] }); assert.equal(box.querySelectorAll('[data-action="discourse-change-undo"]').length, 1); assert.match(box.textContent, /undone/);
  for (const p of PAYLOADS) {
    const strip = () => box.querySelectorAll('textarea,input,select').forEach(f => f.remove());   // the forms are legitimate controls
    box.replaceChildren(); SW.renderDiscourseSettings(box, site, { settings: [{ name: p, value: p, default: p, description: p, type: 'string', changed: true }] }); strip(); assertInert(box, p, 'discourse settings');
    box.replaceChildren(); SW.renderDiscoursePermalinks(box, site, { permalinks: [{ id: 1, url: p, kind: p, target: p }], types: [p] }); strip(); assertInert(box, p, 'discourse permalinks');
    box.replaceChildren(); SW.renderDiscourseReports(box, site, { refresh_hours: 6, choices: [6], reports: { x: { label: p, fetched_at: p, error: p, columns: [p], rows: [[p, null, 3]] } } }); strip(); assertInert(box, p, 'discourse reports');
    box.replaceChildren(); SW.renderDiscourseChanges(box, site, { changes: [{ id: 1, kind: p, target: p, by: p, at: p, undone_at: null }] }); assertInert(box, p, 'discourse changes');
  }
});

test('robots.txt manager: the choices as boxes, the file Sitewright would write beside the live one, whether they match, copy and download for every site and Apply only for a forum; text only', () => {
  const { SW, box } = load(); const site = { id: 4, name: 'Shop' };
  const d = (over = {}) => ({ platform: 'wordpress', options: { mode: 'full', platform_rules: true, block_paths: ['/a/'], allow_paths: [], ai: 'block', ai_agents: ['GPTBot', 'CCBot'], block_agents: ['AhrefsBot'], crawl_delay: 5, sitemaps: ['https://s.example/m.xml'], auto_sitemaps: true, extra: '' }, platform_defaults: { block: ['/wp-admin/'], allow: [] }, sitemaps: ['https://s.example/m.xml'], result: 'User-agent: *\nDisallow: /a/\n', live: 'User-agent: *\nDisallow: /a/\n', live_status: 200, live_at: '2026-12-01 10:00:00', in_sync: true, can_apply: [], blocks_everything: false, ...over });
  SW.renderRobots(box, site, d());
  assert.equal(box.querySelector('#rb-block').value, '/a/'); assert.equal(box.querySelector('input[name="rb-ai"]:checked').value, 'block'); assert.equal(box.querySelector('input[name="rb-mode"]:checked').value, 'full'); assert.equal(box.querySelector('#rb-delay').value, '5'); assert.equal(box.querySelector('#rb-agents').value, 'GPTBot, CCBot'); assert.equal(box.querySelector('#rb-bots').value, 'AhrefsBot');
  assert.equal(box.querySelector('#rb-result').value, 'User-agent: *\nDisallow: /a/\n'); assert.match(box.textContent, /Matches what Sitewright would write/); assert.match(box.textContent, /\/wp-admin\//); assert.ok(box.querySelector('[data-action="robots-copy"]') && box.querySelector('[data-action="robots-download"]') && box.querySelector('[data-action="robots-read"]') && box.querySelector('[data-action="robots-save"]'));
  assert.equal(box.querySelector('[data-action="robots-apply"]'), null, 'a site Sitewright cannot change gets download instructions'); assert.match(box.textContent, /put it in the site's root folder/);
  box.replaceChildren(); SW.renderRobots(box, site, d({ platform: 'discourse', can_apply: ['discourse'], in_sync: false, blocks_everything: true, options: { ...d().options, mode: 'block' } }));
  assert.ok(box.querySelector('[data-action="robots-apply"]')); assert.match(box.textContent, /Different from what Sitewright would write/); assert.match(box.textContent, /stay away from the whole site/); assert.equal(box.querySelector('input[name="rb-mode"]:checked').value, 'block');
  box.replaceChildren(); SW.renderRobots(box, site, d({ platform: 'wordpress', can_apply: ['wordpress'], applied: { method: 'wordpress', at: '2026-12-01 10:00:00' } }));
  assert.equal(box.querySelector('[data-action="robots-apply"]').dataset.field, 'wordpress'); assert.match(box.querySelector('[data-action="robots-apply"]').textContent, /Apply to the site/); assert.ok(box.querySelector('[data-action="robots-revert"]')); assert.match(box.textContent, /through the Sitewright plugin/);
  box.replaceChildren(); SW.renderRobots(box, site, d({ platform: 'wordpress', can_apply: [], apply_hint: 'Update the Sitewright plugin on this site to version 1.6.0 or newer' }));
  assert.equal(box.querySelector('[data-action="robots-apply"]'), null); assert.match(box.textContent, /Update the Sitewright plugin on this site to version 1\.6\.0/); assert.equal(box.querySelector('[data-action="robots-revert"]'), null);
  box.replaceChildren(); SW.renderRobots(box, site, d({ live: null, live_status: 404 })); assert.match(box.textContent, /answered HTTP 404/);
  box.replaceChildren(); SW.renderRobots(box, site, d({ live: null, live_at: null })); assert.match(box.textContent, /Not read yet/);
  for (const p of PAYLOADS) { box.replaceChildren(); SW.renderRobots(box, { id: 1, name: p }, d({ platform: p, platform_defaults: { block: [p], allow: [p] }, sitemaps: [p], result: p, live: p, live_at: p, options: { ...d().options, block_paths: [p], extra: p, sitemaps: [p] } })); box.querySelectorAll('textarea,input,select').forEach(f => f.remove()); assertInert(box, p, 'renderRobots'); }
});

// The Cloudflare page: the Email card must carry the containers its buttons write into (a missing id once made "Edit DMARC and SPF" do nothing), and hostile text in records stays inert.
test('Cloudflare page: the Email card has the editor container and the editor has its two result containers; record text is inert', () => {
  const { dom, SW, box } = load(); const bad = '<img src=x onerror=alert(1)>';
  const d = { configured: true, zone: { name: 'x.example' }, fetched_at: '2026-12-01 10:00:00', review: { findings: [], silenced: [] }, areas: { zone: { data: { name: 'x.example', status: 'active', plan: 'Free', name_servers: [] } }, dns: { data: { total: 2, records: [{ type: 'TXT', name: '_dmarc.x.example', content: 'v=DMARC1; p=none; rua=mailto:r@x.example' }, { type: 'TXT', name: 'x.example', content: bad }] } }, email: { data: { dmarc: { enabled: true, status: 'missing-dmarc-rua' } } } } };
  SW.renderCloudflareConsole(box, { id: 3, name: 'X' }, d);
  const doc = dom.window.document; assert.ok(doc.getElementById('email-editor'), 'editor container'); assert.ok(box.querySelector('[data-action="email-edit"]'), 'button');
  assert.match(box.textContent, /DMARC is active: policy none, reports go to r@x.example/); assert.match(box.textContent, /Cloudflare's own DMARC dashboard is not receiving reports/);
  assertInert(box, bad, 'cloudflare console');
  const holder = doc.getElementById('email-editor'); const f = { p: 'none', sp: '', pct: 100, rua: ['r@x.example'], ruf: [], fo: '', adkim: '', aspf: '', cloudflare: false };
  SW.renderEmailEditor(holder, { id: 3 }, { dmarc: { record: '_dmarc.x.example', content: 'v=DMARC1; p=none', fields: f, editable: true, note: '', cloudflare_address: 'abc@dmarc-reports.cloudflare.net' }, spf: { record: 'x.example', content: null, fields: { includes: [], ip4: [], ip6: [], a: false, mx: false, all: '-all', lookups: 0 }, editable: true, note: '' } });
  assert.ok(doc.getElementById('em-out-dmarc') && doc.getElementById('em-out-spf'), 'result containers'); assert.equal(holder.querySelectorAll('[data-action="email-save"]').length, 2); assert.ok(doc.getElementById('em-cf'));
});

// DNS editing on the Cloudflare page: the card must carry the editor container, edit and delete buttons only for types Sitewright changes, and hostile record text stays inert.
test('Cloudflare page: DNS card has the editor container, Add, and Edit/Delete only for supported types; the form fills from the record', () => {
  const { dom, SW, box } = load(); const bad = '<img src=x onerror=alert(1)>';
  const recs = [{ id: 'a'.repeat(32), type: 'A', name: 'x.example', content: '192.0.2.1', proxied: true, ttl: 1, priority: null, comment: '' }, { id: 'b'.repeat(32), type: 'MX', name: 'x.example', content: bad, proxied: null, ttl: 300, priority: 10, comment: bad }, { id: 'c'.repeat(32), type: 'NS', name: 'sub.x.example', content: 'ns.example', proxied: null, ttl: 1, priority: null, comment: '' }];
  const d = { configured: true, zone: { name: 'x.example' }, fetched_at: '2026-12-01 10:00:00', review: { findings: [], silenced: [] }, areas: { dns: { data: { records: recs, total: 3, truncated: false, dnssec: null } } } };
  SW.renderCloudflareConsole(box, { id: 3, name: 'X' }, d); const doc = dom.window.document;
  assert.ok(doc.getElementById('cfd-editor'), 'editor container'); assert.ok(box.querySelector('[data-action="cfdns-add"]'));
  assert.equal(box.querySelectorAll('[data-action="cfdns-edit"]').length, 2, 'not for NS'); assert.equal(box.querySelectorAll('[data-action="cfdns-delete"]').length, 2);
  assertInert(box, bad, 'dns card'); assert.match(box.textContent, /10 /);
});

test('Cloudflare page: the rules moved to the Redirect Rules page', () => {
  const { dom, SW, box } = load();
  const d = { configured: true, zone: { name: 'x.example' }, fetched_at: '2026-12-01 10:00:00', review: { findings: [], silenced: [] }, areas: { rules: { data: { phases: {}, page_rules: [] } } } };
  SW.renderCloudflareConsole(box, { id: 3, name: 'X' }, d); assert.equal(dom.window.document.getElementById('cfr-box'), null);
});

test('Cloudflare page: SSL card shows Change only for listed settings and not for HSTS', () => {
  const { dom, SW, box } = load();
  const d = { configured: true, zone: { name: 'x.example' }, fetched_at: '2026-12-01 10:00:00', review: { findings: [], silenced: [] }, settings_catalog: { min_tls_version: { label: 'Minimum TLS version', why: 'x', options: [['1.0', '1.0'], ['1.2', '1.2']] } },
    areas: { settings: { data: { min_tls_version: { value: '1.0', editable: true }, security_header: { value: { strict_transport_security: { enabled: false } }, editable: true } } }, security: { data: { certificates: [], healthchecks: [] } } } };
  SW.renderCloudflareConsole(box, { id: 3, name: 'X' }, d);
  assert.ok(dom.window.document.getElementById('cfs-box'), 'editor container'); assert.equal(box.querySelectorAll('[data-action="cfs-edit"]').length, 1); assert.equal(box.querySelector('[data-action="cfs-edit"]').dataset.id, 'min_tls_version');
});

test('Cloudflare page: AI card shows Change for the four editable bot settings only, with its own container', () => {
  const { dom, SW, box } = load();
  const o = (l) => [l, l]; const cat = {}; ['bot:is_robots_txt_managed', 'bot:ai_bots_protection', 'bot:fight_mode', 'bot:crawler_protection'].forEach(k => { cat[k] = { label: k, why: 'x', options: [o('a')] }; });
  const d = { configured: true, zone: { name: 'x.example' }, fetched_at: '2026-12-01 10:00:00', review: { findings: [], silenced: [] }, settings_catalog: cat,
    areas: { security: { data: { certificates: [], healthchecks: [], bot: { is_robots_txt_managed: true, ai_bots_protection: 'disabled', ai_training: 'disabled', fight_mode: false, crawler_protection: 'enabled' } } } } };
  SW.renderCloudflareConsole(box, { id: 3, name: 'X' }, d);
  assert.equal(dom.window.document.getElementById('cfa-box'), null, 'the AI-crawler settings live on the Robots.txt page now');
  box.replaceChildren(...SW.aiSettings({ id: 3, name: 'X' }, d)); assert.ok(dom.window.document.getElementById('cfa-box')); assert.equal(box.querySelectorAll('[data-action="cfs-edit"]').length, 4);
});

test('Hosting page: no Site files card (llms.txt and security.txt moved to Robots.txt); host facts only for a tied site', () => {
  const { dom, SW, box } = load(7);
  SW.renderHosting(box, [{ id: 1, name: 'A', kind: 'cpanel', host: 'h.example', sites: [{ id: 7, name: 'Shop' }] }], [{ id: 7, name: 'Shop' }]);
  assert.equal(box.querySelectorAll('[data-action="hf-open"]').length, 0); assert.equal(dom.window.document.getElementById('hfx-site').tagName, 'INPUT');
  assert.equal(box.querySelectorAll('[data-action="hfx-read"]').length, 5);
  SW.renderHosting(box, [{ id: 1, name: 'A', kind: 'cpanel', host: 'h.example', sites: [] }], []); assert.equal(box.querySelectorAll('[data-action="hfx-read"]').length, 0);
});

test('Robots.txt page: llms.txt and security.txt buttons when the site can publish through hosting; Cloudflare AI settings when read', () => {
  const { dom, SW, box } = load(7); const site = { id: 7, name: 'Shop', base_url: 'https://shop.example' };
  const robotsData = (over = {}) => ({ platform: 'wordpress', options: { mode: 'full', platform_rules: true, block_paths: ['/a/'], allow_paths: [], ai: 'block', ai_agents: ['GPTBot', 'CCBot'], block_agents: ['AhrefsBot'], crawl_delay: 5, sitemaps: ['https://s.example/m.xml'], auto_sitemaps: true, extra: '' }, platform_defaults: { block: ['/wp-admin/'], allow: [] }, sitemaps: ['https://s.example/m.xml'], result: 'User-agent: *\nDisallow: /a/\n', live: 'User-agent: *\nDisallow: /a/\n', live_status: 200, live_at: '2026-12-01 10:00:00', in_sync: true, can_apply: [], blocks_everything: false, ...over });
  const cf = { configured: true, fetched_at: 'x', settings_catalog: { 'bot:fight_mode': { label: 'F', why: 'w', options: [[false, 'off']] } }, areas: { security: { data: { bot: { fight_mode: false } } } } };
  SW.renderRobots(box, site, robotsData({ can_apply: ['hosting'] }), cf);
  assert.equal(box.querySelectorAll('[data-action="hf-open"]').length, 2); assert.ok(dom.window.document.getElementById('hf-edit')); assert.equal(box.querySelectorAll('[data-action="cfs-edit"]').length, 1);
  box.replaceChildren(); SW.renderRobots(box, site, robotsData({ can_apply: [] }), null); assert.equal(box.querySelectorAll('[data-action="hf-open"]').length, 0); assert.equal(dom.window.document.getElementById('cfa-box'), null);
});

test('Hosting page: certificate box offers a new certificate for a bad one, and shows the one Sitewright keeps', () => {
  const { dom, SW, box } = load(); const ssl = { serves: 'yes', verdict: { level: 'warn', text: 'x' } };
  SW.renderHostCert(box, { names: ['a.example', 'www.a.example'], certificate: null, providers: [{ id: 3, name: 'CF', type: 'cloudflare' }] }, ssl);
  assert.equal(box.querySelectorAll('[data-action="hfc-import"]').length, 1); assert.deepEqual([...box.querySelector('select').options].map(o => o.text), ['CF (cloudflare)']);
  SW.renderHostCert(box, { names: ['a.example'], certificate: null, providers: [] }, ssl); assert.equal(box.querySelectorAll('[data-action="hfc-import"]').length, 0); assert.match(box.textContent, /No DNS account/);
  SW.renderHostCert(box, { names: [], certificate: null, providers: [{ id: 3, name: 'CF', type: 'x' }] }, { serves: 'no', verdict: { level: 'info' } }); assert.equal(box.textContent, '', 'not served here: nothing offered');
  SW.renderHostCert(box, { names: [], certificate: { name: 'a.example', state: 'issued', not_after: '2027-03-01 00:00:00', auto: true, on_host: false, host_error: '<img src=x onerror=alert(1)>' }, providers: [] }, ssl);
  assert.equal(box.querySelectorAll('[data-action="hfc-push"]').length, 1); assert.equal(box.querySelectorAll('img').length, 0, 'error text stays inert');
  SW.renderHostCert(box, { names: [], certificate: { name: 'a.example', state: 'issuing', auto: true, on_host: false }, providers: [] }, ssl); assert.ok(box.querySelector('.hfc-busy'), 'a prominent banner while it is being issued'); assert.match(box.querySelector('.hfc-busy').textContent, /Getting the certificate now/); assert.equal(box.querySelectorAll('[data-action="hfc-push"]').length, 0);
  const good = { serves: 'yes', has_cert: true, self_signed: false, days_left: 60, verdict: { level: 'warn' }, cloudflare: { mode: 'full', proxied: true } };
  SW.renderHostCert(box, { names: [], certificate: null, providers: [] }, good); assert.equal(box.querySelectorAll('[data-action="hfc-strict"]').length, 1, 'strict offered when full and the host cert is good');
  SW.renderHostCert(box, { names: [], certificate: null, providers: [] }, { ...good, days_left: 5 }); assert.equal(box.querySelectorAll('[data-action="hfc-strict"]').length, 0);
  SW.renderHostCert(box, { names: [], certificate: null, providers: [] }, { ...good, cloudflare: { mode: 'strict', proxied: true } }); assert.equal(box.querySelectorAll('[data-action="hfc-strict"]').length, 0);
  SW.renderHostCert(box, { names: [], certificate: { name: 'a.example', state: 'issued', not_after: '2027-03-01 00:00:00', auto: true, on_host: true }, providers: [] }, ssl); assert.equal(box.querySelectorAll('.hfc-busy').length, 0, 'banner gone when done');
});

test('Hosting page: accounts show their tied sites, an untied-sites selector, never a token, and hostile text stays inert', () => {
  const { dom, SW, box } = load(); const bad = '<img src=x onerror=alert(1)>';
  const accounts = [{ id: 1, name: bad, host: 'server.example', port: 2083, username: 'bob', has_token: true, last_test_at: '2026-12-02 10:00:00', last_test_ok: 1, last_test_note: bad, sites: [{ id: 7, name: 'Shop' }] }, { id: 2, name: 'Second', host: 'b.example', port: 2083, username: 'amy', has_token: true, last_test_at: null, last_test_ok: null, last_test_note: '', sites: [] }];
  SW.renderHosting(box, accounts, [{ id: 7, name: 'Shop' }, { id: 8, name: 'Blog' }]);
  assert.equal(box.querySelectorAll('[data-action="hosting-test"]').length, 2); assert.equal(box.querySelectorAll('[data-action="hosting-where"]').length, 1); assert.equal(box.querySelectorAll('[data-action="hosting-untie"]').length, 1);
  const sel = dom.window.document.getElementById('hst-tie-1'); assert.deepEqual([...sel.options].map(o => o.text), ['Tie a site to this account…', 'Blog'], 'a site already tied is not offered again');
  assertInert(box, bad, 'hosting'); assert.ok(!/secret/i.test(box.textContent), 'no secret text');
});

test('Hosting page: a Spaceship (MCP) account lists the tools the host offers, has no Where-is-it button, and the add form switches fields', () => {
  const { dom, SW, box } = load();
  const a = [{ id: 3, name: 'Space', kind: 'mcp', host: 'mcp.host.example', port: 443, username: 'x', endpoint: 'https://mcp.host.example/a', has_token: true, last_test_at: '2026-12-02 10:00:00', last_test_ok: 1, last_test_note: 'ok', tools: [{ name: 'file_read', description: '<b>Read</b>' }], sites: [{ id: 7, name: 'Shop' }] }];
  SW.renderHosting(box, a, [{ id: 7, name: 'Shop' }]);
  assert.equal(box.querySelectorAll('[data-action="hosting-where"]').length, 0); assert.match(box.textContent, /file_read/); assert.equal(box.querySelectorAll('b').length, 0, 'tool text stays inert');
  assert.equal(box.querySelectorAll('[data-action="hosting-add"]').length, 3);
});

test('Hosting form: the token field accepts a long signed token (about 800 characters) without cutting it', () => {
  const { dom, SW, box } = load(); SW.renderHostForm(box, null, 'spaceship');
  const t = dom.window.document.getElementById('hst-token'); assert.ok(t && Number(t.getAttribute('maxlength')) >= 2000, 'maxlength ' + (t && t.getAttribute('maxlength')));
});

test('host usage: account disk, flags, bandwidth table, and a partial folder walk is called partial', () => {
  const { SW } = load();
  const u = SW.renderHostUsage('usage', { read_at: 'x', data: { disk: { used: 1073741824, limit: 2147483648, percent: 50, files: 10, files_limit: 100 }, flags: ['Shop used 75% of this month\'s bandwidth.'], bandwidth: { month: '2026-12', total: 1000, rows: [{ domain: '<b>x</b>', site: 'Shop', web: 700, mail: 50, total: 750, share: 75 }] } } });
  assert.match(u.textContent, /1\.0 GB of 2\.0 GB \(50%\)/); assert.match(u.textContent, /used 75%/); assert.match(u.querySelector('td').textContent, /<b>x<\/b>/); assert.equal(u.querySelectorAll('b').length, 0, 'a domain is text, not markup');
  const f = SW.renderHostUsage('folders', { read_at: 'x', data: { total: 5000, partial: true, calls: 300, not_walked: 12, rows: [{ folder: 'uploads', bytes: 4096 }] } });
  assert.match(f.textContent, /Partial/); assert.match(f.textContent, /uploads/); assert.match(f.textContent, /4\.0 KB/);
  assert.match(SW.renderHostUsage('usage', null).textContent, /Nothing read yet/);
});

test('Hosting cards follow the top Site menu: none chosen or an untied one says so and offers no buttons', () => {
  const accts = [{ id: 1, name: 'A', kind: 'cpanel', host: 'h.example', sites: [{ id: 7, name: 'Shop' }] }];
  let c = load(); c.SW.renderHosting(c.box, accts, [{ id: 7, name: 'Shop' }]); assert.match(c.box.textContent, /Choose a site in the Site menu/);
  c = load(9); c.SW.renderHosting(c.box, accts, [{ id: 7, name: 'Shop' }]); assert.match(c.box.textContent, /not tied to a hosting account/); assert.equal(c.box.querySelectorAll('[data-action="hfx-read"]').length, 0);
});

test('Hosting page: the site tools stay on the page and the account forms are drawn into Settings, Connections', () => {
  const { dom, SW, box } = load(7); const doc = dom.window.document; doc.body.insertAdjacentHTML('beforeend', '<div id="hosting-accounts"></div>'); const acct = doc.getElementById('hosting-accounts');
  SW.renderHosting(box, [{ id: 1, name: 'A', kind: 'cpanel', host: 'h.example', sites: [{ id: 7, name: 'Shop' }] }], [{ id: 7, name: 'Shop' }]);
  assert.equal(box.querySelectorAll('.tabs').length, 0); assert.equal(box.querySelectorAll('.hst-tools > .card').length, 1, 'only the host facts card');
  assert.equal(box.querySelector('[data-action="hosting-add"]'), null, 'adding accounts is not on the tools page'); assert.ok(acct.querySelector('[data-action="hosting-add"]') && acct.querySelector('#hst-form'));
  SW.renderHosting(box, [], []); assert.match(box.textContent, /Settings, Connections/); assert.match(acct.textContent, /No hosting accounts yet/);
});

test('PHP error log card: summary, none-found note, and the readable log is text only', () => {
  const { dom, SW } = load();
  const e = SW.renderHostUsage('errors', { read_at: 'x', data: { found: true, entries: 3, first: '2026-12-02 10:00:00', last: '2026-12-02 11:00:00', levels: { Warning: 2, 'Fatal error': 1 }, top: [{ level: 'Warning', message: '<img src=x onerror=alert(1)>', file: 'a.php', line: 3, count: 2, last: '2026-12-02 11:00:00' }] } });
  assert.match(e.textContent, /3 in the log/); assert.match(e.textContent, /Warning 2, Fatal error 1/); assert.equal(e.querySelectorAll('img').length, 0); assert.ok(e.querySelector('[data-action="hfx-log"]'));
  assert.match(SW.renderHostUsage('errors', { read_at: 'x', data: { found: false, note: 'There is no PHP error log' } }).textContent, /no PHP error log/);
  const box = dom.window.document.createElement('div'); SW.renderHostLog(box, { total: 1, taken_at: 'x', level: 'Warning', q: '', rows: [{ time: '2026-12-02 10:00:00', level: 'Warning', file: '/h/a.php', line: 4, message: '<script>alert(1)</script>', detail: 'a\nb' }] });
  assert.equal(box.querySelectorAll('script').length, 0); assert.match(box.textContent, /\+ 2 more lines/); assert.equal(box.querySelector('#hfx-lv').value, 'Warning');
});

test('Traffic: the host access log shows requests per day, busiest pages and crawlers as text; not read yet and no log say so; the update button only for those who can read', () => {
  const { SW } = load(7); const box = SW.el('div'); const f = { read_at: 'x', data: { found: true, month: '2026-12', requests: 50, ai_hits: 2, days: { '2026-12-01': 20, '2026-12-02': 30 }, top_paths: [{ path: '<img src=x onerror=alert(1)>', count: 9 }], bots: [{ name: 'GPTBot', count: 2 }] } };
  SW.renderHostTraffic(box, f, true); assert.match(box.textContent, /50 requests[\s\S]*GPTBot 2/); assert.equal(box.querySelectorAll('img').length, 0); assert.equal(box.querySelectorAll('[data-action="htr-read"]').length, 1);
  SW.renderHostTraffic(box, null, false); assert.match(box.textContent, /Not read from the host yet/); assert.equal(box.querySelectorAll('[data-action="htr-read"]').length, 0);
  SW.renderHostTraffic(box, { read_at: 'x', data: { found: false, note: 'No access log archives' } }, true); assert.match(box.textContent, /No access log archives/);
});
test('access log card: summary tables, missing pages, bots; the readable log shows text only', () => {
  const { dom, SW } = load();
  const a = SW.renderHostUsage('logs', { read_at: 'x', data: { found: true, month: '2026-12', requests: 5, first: '2026-12-02 10:00:00', last: '2026-12-03 12:00:00', cut: false, skipped_big: 0, kept_bytes: 2048, status: { '2xx': 1, '3xx': 1, '4xx': 2, '5xx': 1 }, ai_hits: 1, days: { '2026-12-02': 3 }, top_paths: [{ path: '<img src=x onerror=alert(1)>', count: 2 }], top_404: [{ path: '/missing', count: 2 }], bots: [{ name: 'GPTBot', count: 1 }] } });
  assert.match(a.textContent, /5 requests/); assert.match(a.textContent, /404s/); assert.match(a.textContent, /GPTBot/); assert.equal(a.querySelectorAll('img').length, 0); assert.ok(a.querySelector('[data-action="hfx-log"]'));
  const ac = SW.renderHostUsage('account', { read_at: 'x', data: { backups: { full: 0, folders: [{ name: 'softaculous_backups', files: 2, bytes: 2048, newest_days: 3 }] }, cron: { offered: true, jobs: [{ when: '*/5 * * * *', runs: '/usr/bin/php' }] }, email: { offered: true, total: 3, domains: { 'shop.example': 3 } } } });
  assert.match(ac.textContent, /softaculous_backups[\s\S]*newest 3 days old[\s\S]*shop\.example 3[\s\S]*\/usr\/bin\/php/);
  const pr = SW.renderHostUsage('logs', { read_at: 'x', data: { found: true, month: '2026-12', requests: 3, kept_bytes: 10, status: {}, ai_hits: 0, days: {}, top_paths: [], top_404: [], bots: [], probes: [{ kind: 'Secrets and settings files', count: 2, examples: ['/.env'] }], probe_answered: [{ path: '/.env', count: 1 }] } });
  assert.match(pr.textContent, /success code[\s\S]*\/\.env[\s\S]*Scanner looking for: secrets and settings files/);
  assert.match(SW.renderHostUsage('logs', { read_at: 'x', data: { found: false, note: 'No access log archives' } }).textContent, /No access log archives/);
  const box = dom.window.document.createElement('div'); SW.renderHostAccessLog(box, { total: 1, taken_at: 'x', status: '4', rows: [{ time: 't', ip: '1.2.3.4', method: 'GET', path: '<script>alert(1)</script>', status: 404, bytes: 2048, bot: 'GPTBot', ua: 'ua' }] });
  assert.equal(box.querySelectorAll('script').length, 0); assert.match(box.textContent, /2\.0 KB/); assert.equal(box.querySelector('#hfx-st').value, '4');
});

test('Redirect Rules page: redirects on every Cloudflare domain, with the ones that are not sites here, as text', () => {
  const { SW, box } = load();
  SW.renderRedirectAll(box, { rows: [{ zone: 'old.example', site: null, kind: 'rule', what: 'to art', when: '(http.host eq "old.example")', to: 'https://art.example/', enabled: true }, { zone: 'x<img src=x>.example', site: 'Shop', kind: 'page rule', what: 'Page rule', when: 'a/*', to: 'https://b.example', enabled: false }, { zone: 'quiet.example', site: null, kind: 'none', what: '', when: '', to: '', enabled: true }, { zone: 'bad.example', site: null, kind: 'error', what: 'Not read: no access', when: '', to: '', enabled: false }] });
  assert.equal(box.querySelectorAll('tbody tr').length, 2); assert.match(box.textContent, /not a site here/); assert.match(box.textContent, /No redirects on: quiet.example/); assert.match(box.textContent, /bad.example \(no access\)/); assert.equal(box.querySelector('img'), null);
});

test('Hosting: websites found on an account are listed as text with ready ones ticked; nothing found shows nothing', () => {
  const { SW, box } = load();
  SW.renderFoundSites(box, 3, { capped: true, unlisted: [{ domain: 'new.example', kind: 'WordPress', ready: true, sub: false, zone: true, note: 'ok' }, { domain: 'api.new.example', kind: 'PHP site', ready: true, sub: true, zone: false, note: 'x' }, { domain: '<img src=x>.example', kind: 'Unknown', ready: false, sub: false, zone: null, note: '<b>y</b>' }] });
  assert.deepEqual([...box.querySelectorAll('input')].map(i => i.checked), [true, false, false]); assert.equal(box.querySelectorAll('[data-action="hosting-add-found"]').length, 1); assert.match(box.textContent, /first 40/); assert.equal(box.querySelector('img'), null); assert.equal(box.querySelector('b'), null);
  SW.renderFoundSites(box, 3, { unlisted: [] }); assert.equal(box.textContent, '');
});

test('Sites list: sort and filters draw only the matching rows, Select all reaches only those, an empty match keeps the toolbar with a way back, the choices survive a reload of the list', () => {
  const { dom, SW, box } = load(); const d = dom.window.document;
  const base = { base_url: 'https://x.example', last_sync_at: null, plugin_version: null, last_error: null, last_status: 'ok', created_at: '2026-01-01 00:00:00', discourse: false, piwigo: false, piwigo_plugin: null, host_account: null, on_cloudflare: false };
  const sites = [{ ...base, id: 1, name: 'B Blog', platform: 'WordPress 6.5', sync_enabled: 1, host_account: 'Main' }, { ...base, id: 2, name: 'A Gallery', platform: 'Piwigo', piwigo: true, sync_enabled: 0, piwigo_plugin: { status: 'ok', version: '1.4.0' }, on_cloudflare: true }, { ...base, id: 3, name: 'C Plain', platform: null, sync_enabled: 0, last_error: 'boom' }];
  SW.renderSites(box, sites, false); const names = () => [...box.querySelectorAll('.site-pick')].map(c => c.getAttribute('aria-label'));
  assert.deepEqual(names(), ['Select A Gallery', 'Select B Blog', 'Select C Plain']);
  const pick = (key, v) => SW.setSiteView(key, v);
  pick('sort', 'attention'); assert.equal(names()[0], 'Select C Plain');
  assert.deepEqual([...box.querySelectorAll('select[data-key="built"] option')].map(o => o.value), ['', 'Not read yet', 'Piwigo', 'WordPress'], 'families, not raw platform strings');
  pick('built', 'WordPress'); assert.deepEqual(names(), ['Select B Blog']); assert.equal(box.querySelectorAll('.site-pick').length, 1, 'hidden sites are not in the page at all, so Select all and ticks cannot reach them');
  pick('plugin', 'Piwigo plugin'); assert.match(box.textContent, /No site matches/); assert.ok(box.querySelector('[data-action="sites-view-clear"]'), 'a way back is drawn'); assert.equal(box.querySelector('#bulk-action'), null);
  ['built', 'plugin', 'status', 'host', 'cf'].forEach(k => SW.setSiteView(k, '')); assert.equal(names().length, 3);
  pick('cf', 'yes'); assert.deepEqual(names(), ['Select A Gallery']); pick('cf', ''); pick('host', 'Main'); assert.deepEqual(names(), ['Select B Blog']); pick('host', '');
  pick('status', 'attention'); SW.renderSites(box, sites, false); assert.deepEqual(names(), ['Select C Plain'], 'a reload of the list keeps the view');
});

test('Add site form: the choice shows the plugin download from the server, no hardcoded version is left', () => {
  const src = require('node:fs').readFileSync(require('node:path').join(__dirname, '../../public/assets/js/app.js'), 'utf8');
  assert.equal(/releases\/download\/piwigo-plugin-v/.test(src), false); assert.equal(/id: 'site-wordpress'|#site-wordpress/.test(src), false);
});

test('Cloudflare Workers: the zone card lists each Worker with where it answers, what it is bound to and each D1 database; nothing for a zone without one; hostile text stays text', () => {
  const { SW } = load();
  assert.equal(SW.workersInfo(null), null); assert.equal(SW.workersInfo({ scripts: [] }), null);
  const p = '<img src=x onerror=alert(1)>'; const n = SW.workersInfo({ scripts: [{ name: 'site-worker', serves: ['example.org/*'], modified_on: '2026-11-02T10:00:00Z', bindings: [{ type: 'd1', name: 'DB' }, { type: 'plain_text', name: p }] }], databases: [{ name: 'site-db', tables: 4, bytes: 2048, created_on: '2026-01-05T00:00:00Z' }] });
  const t = n.textContent; assert.match(t, /site-worker/); assert.match(t, /example\.org\/\*/); assert.match(t, /2026-11-02/); assert.match(t, /DB \(d1\)/); assert.match(t, /site-db/); assert.match(t, /2\.0 KB/); assert.equal(n.querySelectorAll('img').length, 0);
});

test('Cloudflare page: a zone that runs Workers shows "Runs at Cloudflare" inside the Zone card', () => {
  const { SW, box } = load();
  const d = { configured: true, zone: { name: 'x.example' }, fetched_at: '2026-12-01 10:00:00', review: { findings: [], silenced: [] }, areas: { zone: { data: { name: 'x.example', status: 'active', plan: 'Free', name_servers: [] } }, workers: { data: { scripts: [{ name: 'api', serves: [], modified_on: '2026-03-01T00:00:00Z', bindings: [{ type: 'd1', name: 'DB' }] }], databases: [{ name: 'main-db', tables: 3, bytes: 1024 }] } } } };
  SW.renderCloudflareConsole(box, { id: 3, name: 'X' }, d);
  const card = [...box.querySelectorAll('.card')].find(c => c.querySelector('summary,h4') && c.querySelector('summary,h4').textContent === 'Zone'); assert.ok(card, 'Zone card'); assert.match(card.textContent, /Runs at Cloudflare/); assert.match(card.textContent, /main-db/);
});

test('Dashboard: Needs attention lists problems worst first with an Open button each, says so when there are none, and falls back to Quick Actions without health data; hostile text stays text', () => {
  const { dom, SW } = load(); const doc = dom.window.document;
  doc.body.insertAdjacentHTML('beforeend', '<h3 id="attention-title">Quick Actions</h3><div id="attention-list" class="hidden"></div><div id="site-runs" class="card hidden"></div>');
  SW.healthState.data = null; SW.renderAttention(); assert.equal(doc.getElementById('attention-title').textContent, 'Quick Actions'); assert.ok(doc.getElementById('attention-list').classList.contains('hidden'));
  const bad = '<img src=x onerror=alert(1)>';
  SW.healthState.data = { items: [{ site_id: 4, name: 'Shop', level: 'bad', kind: 'down', text: '2 watched pages are down', go: 'watchlist' }, { site_id: 7, name: bad, level: 'warn', kind: 'disk', text: 'The hosting account is 90% full', go: 'hosting' }], sites: {} };
  SW.renderAttention(); const box = doc.getElementById('attention-list'); assert.equal(doc.getElementById('attention-title').textContent, 'Needs attention'); assert.equal(box.querySelectorAll('li').length, 2);
  assert.match(box.querySelector('li').textContent, /urgent.*Shop: 2 watched pages are down/); assert.equal(box.querySelectorAll('img').length, 0);
  const b = box.querySelector('[data-action="attention-go"]'); assert.equal(b.dataset.id, '4'); assert.equal(b.dataset.go, 'watchlist');
  SW.healthState.data = { items: [], sites: {} }; SW.renderAttention(); assert.match(box.textContent, /Nothing needs attention/);
  SW.healthState.data = { items: [{ site_id: 4, name: 'Shop', level: 'warn', kind: 'containers', text: 'Server Mail: 2 containers not running', go: 'hosting', account_id: 9, quiet: ['container:a', 'container:b'] }, { site_id: 4, name: 'Shop', level: 'warn', kind: 'disk', text: 'full', go: 'hosting', account_id: 0, quiet: [] }], sites: {}, silenced: [{ account_id: 9, name: 'Mail', names: ['unit:postgresql'] }] };
  SW.renderAttention(); const sil = box.querySelectorAll('[data-action="health-silence"]'); assert.equal(sil.length, 1, 'only an item with names to silence has the button'); assert.deepEqual(JSON.parse(sil[0].dataset.names), ['container:a', 'container:b']); assert.equal(sil[0].dataset.id, '9');
  assert.match(box.textContent, /Silenced \(1\)/); const un = box.querySelector('[data-action="health-unsilence"]'); assert.deepEqual(JSON.parse(un.dataset.names), ['unit:postgresql']); assert.match(box.textContent, /postgresql on Mail/);
});
test('Dashboard: one site shows where it runs and when that was read; a site with no health data shows nothing', () => {
  const { dom, SW } = load(); const doc = dom.window.document; doc.body.insertAdjacentHTML('beforeend', '<div id="site-runs" class="card hidden"></div>');
  SW.renderSiteRuns(); assert.ok(doc.getElementById('site-runs').classList.contains('hidden'));
});

test('Hosting: an SSH server card shows the key line until the host key is pinned, then the facts; no secret in the card', () => {
  const { SW } = load(); const a = { id: 3, name: 'Mail', kind: 'ssh', host: '100.64.1.2', port: 22, username: 'sitewright', ssh_pinned: false, ssh_line: 'restrict,from="100.100.0.9",command="/usr/local/bin/sitewright-ro" ssh-ed25519 AAAA sitewright', ssh_facts: null };
  let n = SW.sshCard(a); assert.ok(n.querySelector('textarea').value.includes(a.ssh_line)); assert.ok(n.querySelector('[data-action="ssh-scan"]'));
  const bad = '<img src=x onerror=alert(1)>';
  n = SW.sshCard({ ...a, ssh_pinned: true, ssh_line: null, ssh_facts_at: '2026-12-04 10:00:00', ssh_facts: { os: bad, uptime_days: 10, load: [0.1, 0.2, 0.3], memory: { used_percent: 25, total_mb: 2000 }, reboot: true, disks: [{ mount: '/', percent: 90 }], containers: [{ name: 'web', image: 'discourse', state: 'running', status: 'Up 3 days' }] } });
  assert.ok(!n.querySelector('textarea')); assert.match(n.textContent, /Host key pinned/); assert.match(n.textContent, /up 10 days/); assert.match(n.textContent, /restart needed/); assert.match(n.textContent, /90%/); assert.match(n.textContent, /Up 3 days/); assert.equal(n.querySelectorAll('img').length, 0);
});

test('SSH server card: the certificate key section installs the script with a checked sudo rule, then shows the key command only once a key exists', () => {
  const { SW } = load(); const a = { id: 3, name: 'Web', kind: 'ssh', host: '100.64.1.2', port: 22, username: 'sitewright', ssh_pinned: true, ssh_line: null, cert_line: null };
  let n = SW.certKeyCard(a); assert.equal(n.querySelectorAll('textarea').length, 1, 'only the install command before a key exists'); const inst = n.querySelector('textarea').value;
  assert.match(inst, /visudo -cf/); assert.match(inst, /sitewright-cert\.sudoers/); assert.match(inst, /\/usr\/local\/sbin\/sitewright-cert/); assert.match(inst, /\/etc\/sitewright-cert\/targets/);
  assert.ok(inst.indexOf('visudo -cf') < inst.indexOf('install -m 440'), 'the rule is checked before it is installed'); assert.match(n.querySelector('[data-action="ssh-cert-key"]').textContent, /Make the certificate key/); assert.equal(n.querySelector('[data-action="ssh-cert-key"]').dataset.id, '3');
  const line = 'restrict,from="100.100.0.9",command="/usr/bin/sudo -n /usr/local/sbin/sitewright-cert" ssh-ed25519 AAAA sitewright'; n = SW.certKeyCard({ ...a, cert_line: line });
  assert.equal(n.querySelectorAll('textarea').length, 2); assert.ok([...n.querySelectorAll('textarea')][1].value.includes(line)); assert.match([...n.querySelectorAll('textarea')][1].value, /sitewright-cert/); assert.match(n.querySelector('[data-action="ssh-cert-key"]').textContent, /Make a new certificate key/); assert.match(n.querySelector('summary').textContent, /key made/);
});
test('certificates: a certificate can be pushed to an SSH server; push rows say so, can be installed again, and the add form lists only servers that have a certificate key', () => {
  const { SW, box } = load(); const d = certData({ ssh_servers: [{ id: 3, name: 'LLP web', has_cert_key: true }, { id: 4, name: '<img src=x onerror=alert(1)>', has_cert_key: true }, { id: 5, name: 'No key yet', has_cert_key: false }] });
  d.certificates[0].targets.push({ id: 30, name: 'LLP web: art', push: true, push_name: 'art', allow_cidrs: '', last_pull_at: null, last_pull_ip: null, installed_at: null, install_status: null, install_error: null, up_to_date: false },
    { id: 31, name: 'LLP web: forum', push: true, push_name: 'forum', allow_cidrs: '', last_pull_at: null, last_pull_ip: null, installed_at: '2026-12-08 09:00:00', install_status: 'failed', install_error: 'the reload command failed', up_to_date: false });
  SW.renderCertificates(box, d); const web = [...box.querySelectorAll('.list-item')].find(i => /Web/.test(i.textContent) && i.querySelector('.cert-push-add'));
  const rows = [...web.querySelectorAll('.list-item')]; const art = rows.find(r => /LLP web: art/.test(r.textContent)), forum = rows.find(r => /LLP web: forum/.test(r.textContent));
  assert.match(art.textContent, /not installed yet/); assert.match(art.textContent, /pushed over SSH to the target "art"/); assert.doesNotMatch(art.textContent, /never fetched|last contact/); assert.equal(art.querySelector('[data-action="cert-target-push"]').dataset.id, '30');
  assert.match(forum.textContent, /failed/); assert.match(forum.textContent, /the reload command failed/); assert.equal(rows.find(r => /web1/.test(r.textContent)).querySelector('[data-action="cert-target-push"]'), null, 'a pull row has no Install now');
  const opts = [...web.querySelectorAll('.cert-push-add select option')].map(o => o.textContent); assert.deepEqual(opts, ['LLP web', '<img src=x onerror=alert(1)>']); assert.equal(web.querySelectorAll('.cert-push-add img').length, 0);
  assert.ok(web.querySelector('.cert-push-add [data-role="target"]')); assert.equal(web.querySelector('[data-action="cert-push-add"]').dataset.id, '9');
  const mail = [...box.querySelectorAll('.list-item')].find(i => /Mail/.test(i.textContent) && /ACME service/.test(i.textContent)); assert.ok(mail.querySelector('.cert-push-add'));
  box.replaceChildren(); SW.renderCertificates(box, certData({ ssh_servers: [{ id: 5, name: 'No key yet', has_cert_key: false }] })); assert.equal(box.querySelectorAll('.cert-push-add').length, 0); assert.match(box.textContent, /make its certificate key first/);
});

test('SSH card gives a paste-ready command with a Copy button, and copy-box copies plain text', () => {
  const { SW } = load();
  const a = { id: 3, kind: 'ssh', username: 'sitewright', host: '100.1.1.1', port: 22, ssh_pinned: false, ssh_line: 'restrict,from="100.2.2.2",command="/usr/local/bin/sitewright-ro" ssh-ed25519 AAAA sitewright' };
  const card = SW.sshCard(a);
  const boxes = [...card.querySelectorAll('.copy-box textarea')];
  assert.equal(boxes.length, 1);
  assert.ok(boxes[0].value.startsWith('id -u sitewright') && boxes[0].value.includes('sudo adduser --disabled-password') && boxes[0].value.includes('sudo install -d -m 700'));
  assert.ok(boxes[0].value.includes('#sitewright-ro#d') && boxes[0].value.endsWith('ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub'));
  assert.ok(card.querySelector('[data-action="ssh-pin-paste"]'));
  assert.ok(boxes[0].value.includes("echo 'restrict,from=\"100.2.2.2\""));
  assert.equal(card.querySelectorAll('[data-action="copy-text"]').length, 1);
});

test('Site tools: a site on an SSH server gets a Server card, and no cPanel tools card', () => {
  const { SW, box } = load();
  const a = { id: 3, name: 'Mail', kind: 'ssh', host: '100.64.1.2', port: 22, username: 'sitewright', ssh_pinned: true, ssh_line: null, ssh_facts: { os: 'Debian', uptime_days: 3, load: [0.1, 0.2, 0.3], memory: null, disks: [], containers: [{ name: 'app', image: 'x', state: 'running', status: 'Up' }], reboot: false }, ssh_facts_at: '2026-12-04 10:00:00', sites: [{ id: 1, name: 'Forum' }] };
  SW.renderHosting(box, [a], [{ id: 1, name: 'Forum' }]);
  assert.ok(box.textContent.includes('Server: Mail') && box.textContent.includes('Forum'));
  assert.ok(box.querySelector('[data-action="hosting-test"]'));
  assert.ok(!box.textContent.includes('Read disk and bandwidth'));
});

test('Hosting: each account is a folded section with its state; one that is not working opens by itself', () => {
  const { dom, SW, box } = load(); dom.window.document.body.insertAdjacentHTML('beforeend', '<div id="hosting-accounts"></div>');
  SW.renderHosting(box, [{ id: 1, name: 'Good', kind: 'cpanel', host: 'h.example', last_test_at: '2026-01-01', last_test_ok: 1, sites: [] }, { id: 2, name: 'Bad', kind: 'cpanel', host: 'g.example', last_test_at: '2026-01-01', last_test_ok: 0, sites: [] }, { id: 3, name: 'New', kind: 'cpanel', host: 'n.example', sites: [] }], []);
  const d = [...dom.window.document.querySelectorAll('#hosting-accounts details.fold')].filter(x => /Good|Bad|New/.test(x.querySelector('summary').textContent));
  assert.deepEqual(d.map(x => x.open), [false, true, false]); assert.match(d[0].querySelector('summary').textContent, /Good.*Connected/); assert.match(d[1].querySelector('summary').textContent, /Bad.*Not working/); assert.match(d[2].querySelector('summary').textContent, /not tested/);
});
test('a folded section that was open stays open when its area is drawn again', () => {
  const { dom, SW, box } = load(); dom.window.document.body.insertAdjacentHTML('beforeend', '<div id="hosting-accounts"></div>');
  SW.renderHosting(box, [{ id: 1, name: 'Good', kind: 'cpanel', host: 'h.example', last_test_at: '2026-01-01', last_test_ok: 1, sites: [] }], []);
  const d = () => [...dom.window.document.querySelectorAll('#hosting-accounts details.fold')].find(x => x.querySelector('summary').textContent.startsWith('Good'));
  assert.equal(d().open, false); d().open = true;
  SW.renderHosting(box, [{ id: 1, name: 'Good', kind: 'cpanel', host: 'h.example', last_test_at: '2026-01-02', last_test_ok: 1, sites: [] }], []);
  assert.equal(d().open, true);
});
test('Server card: each site picks its container, shows an old-wrapper notice, and log text stays text', async () => {
  const { SW, box } = load();
  const a = { id: 3, name: 'Mail', kind: 'ssh', host: '100.64.1.2', port: 22, username: 'sitewright', ssh_pinned: true, ssh_line: null, ssh_facts: { wrapper: 1, os: 'Debian', uptime_days: 3, load: [0.1], memory: null, disks: [], containers: [{ name: 'forum1', image: 'x', state: 'running', status: 'Up' }, { name: '<img src=x onerror=alert(1)>', image: 'y', state: 'exited', status: 'Exited' }], reboot: false }, ssh_facts_at: '2026-12-04 10:00:00', sites: [{ id: 1, name: 'Forum', ssh_container: 'forum1' }] };
  a.ssh_facts.containers.push({ name: 'brandon-web-1', image: 'z', state: 'running', status: 'Up' }, { name: 'brandon-smtp-1', image: 'z', state: 'running', status: 'Up' });
  SW.renderHosting(box, [a], [{ id: 1, name: 'Forum' }]);
  const cbs = [...box.querySelectorAll('input[data-ctr-site="1"]')]; assert.equal(cbs.length, 4); assert.deepEqual(cbs.filter(c => c.checked).map(c => c.value), ['forum1']);
  assert.ok(box.querySelector('#ssh-lg-3') && box.querySelector('[data-action="ssh-log"]') && box.querySelector('[data-action="ssh-run-save"]'));
  const pre = box.querySelector('[data-action="ssh-ctr-prefix"]'); assert.ok(pre && pre.dataset.prefix === 'brandon');
  assert.ok(box.textContent.includes('Update this server (needed for the scan'));
  assert.equal(box.querySelectorAll('img').length, 0);
  const upd = [...box.querySelectorAll('.copy-box textarea')].map(t => t.value).find(v => v.includes('mktemp'));
  assert.ok(upd && !upd.includes('| sudo tee /usr/local/bin') && upd.includes('install -m 755') && upd.includes('#!/bin/sh'));
});

test('Server card: a scan panel with six checks, no container picker without containers, and results stay text', () => {
  const { SW, box } = load();
  const a = { id: 4, name: 'Web', kind: 'ssh', host: '100.64.1.3', port: 22, username: 'sitewright', ssh_pinned: true, ssh_line: null, ssh_facts: { wrapper: 3, os: 'Debian', uptime_days: 1, load: [0.1], memory: null, disks: [], containers: [] }, sites: [{ id: 7, name: 'Art', ssh_container: null }] };
  SW.renderHosting(box, [a], []);
  assert.equal(box.querySelectorAll('input[data-scan-server="4"]').length, 6); assert.ok(box.querySelector('[data-action="ssh-scan-run"]'));
  assert.equal(box.querySelectorAll('input[data-ctr-site]').length, 0); assert.ok(!box.textContent.includes('Update this server (needed'));
  const out = SW.el('div');
  SW.renderScan(out, { checks: { web: [{ file: '/etc/nginx/sites-enabled/a', names: ['art.example.test'], listen: ['80'], root: '/var/www/art', proxy: '', matches: [{ name: 'art.example.test', site: null }] }], services: ['<img src=x onerror=1>', 'nginx'], ports: ['0.0.0.0:80'] }, changes: { web: { first: true }, services: { since: '2026-12-01 10:00:00', added: ['redis'], removed: ['sshd'] }, ports: { since: '2026-12-01 10:00:00', added: [], removed: [] } } });
  assert.ok(out.textContent.includes('First saved scan') && out.textContent.includes('+ redis') && out.textContent.includes('sshd') && out.textContent.includes('No change since'));
  assert.ok(out.textContent.includes('art.example.test: not in Sitewright') && out.textContent.includes('nginx')); assert.equal(out.querySelectorAll('img').length, 0);
});

test('Server card: a site picks services from the saved scans, with a hint before any scan', () => {
  const { SW, box } = load();
  const mk = (list, on) => ({ id: 4, name: 'Web', kind: 'ssh', host: '100.64.1.3', port: 22, username: 'sitewright', ssh_pinned: true, ssh_line: null, scan_services: list, ssh_facts: { wrapper: 3, os: 'Debian', uptime_days: 1, load: [0.1], memory: null, disks: [], containers: [] }, sites: [{ id: 7, name: 'Art', ssh_container: null, ssh_service: on }] });
  SW.renderHosting(box, [mk([], null)], []); assert.ok(box.textContent.includes('Scan this server with Running services ticked to choose')); assert.equal(box.querySelectorAll('input[data-svc-site]').length, 0);
  SW.renderHosting(box, [mk(['nginx', 'php8.3-fpm'], 'nginx,gone-one')], []);
  const cbs = [...box.querySelectorAll('input[data-svc-site="7"]')]; assert.deepEqual(cbs.map(c => c.value), ['gone-one', 'nginx', 'php8.3-fpm']); assert.deepEqual(cbs.filter(c => c.checked).map(c => c.value), ['gone-one', 'nginx']);
  assert.ok(box.querySelector('[data-action="ssh-run-save"]'));
});

test('Discourse: the Sitewright plugin card offers Connect until paired, then shows version, switches and Check', () => {
  const { SW, box } = load(); const site = { id: 7, name: 'Forum', base_url: 'https://forum.example' };
  SW.renderDiscourse(box, site, { connected: true, api_user: 'adm', state: 'unknown', error: null, fetched_at: null, data: null, plugin: { paired: false, features: {} } });
  assert.ok(box.textContent.includes('Sitewright plugin in the forum') && box.querySelector('[data-action="discourse-plugin-pair"]') && !box.querySelector('[data-action="discourse-plugin-check"]') && box.querySelector('#dp-secret'));
  box.replaceChildren(); SW.renderDiscourse(box, site, { connected: true, api_user: 'adm', state: 'unknown', error: null, fetched_at: null, data: null, plugin: { paired: true, version: '1.0.0', discourse_version: '2026.12.0-latest', features: { read: true, noindex: false }, last_status: 'error', last_error: 'Bad <b>secret</b>', fetched_at: '2026-12-05 10:00:00' } });
  assert.ok(box.textContent.includes('Plugin 1.0.0') && box.textContent.includes('404 log: on') && box.textContent.includes('do-not-index: off') && box.textContent.includes('Bad <b>secret</b>'));
  assert.equal(box.querySelectorAll('b').length, 0); assert.ok(box.querySelector('[data-action="discourse-plugin-check"]') && box.querySelector('[data-action="discourse-plugin-unpair"]'));
});

test('Image SEO photos: a per-page choice and a pager (first, previous, page x of y, next, last)', () => {
    const { SW, box } = load();
    const site = { id: 1, base_url: 'https://g.example' };
    const items = Array.from({ length: 25 }, (_, i) => ({ id: i + 1, name: 'P' + i, file: 'p' + i + '.jpg', issues: 'title' }));
    SW.renderPiwigoPhotos(box, site, { summary: { scanned_at: 'now', total: 75, title: 75, description: 0, tags: 0, tags_known: true }, items, matched: 75, albums: [] }, { issue: 'any', offset: 25, limit: 25 });
    const sel = box.querySelector('#piwigo-limit');
    assert.equal(sel.value, '25');
    assert.deepEqual([...sel.options].map(o => o.value), ['10', '25', '50', '100', '200']);
    assert.match(box.textContent, /Page 2 of 3 \(75 photos\)/);
    assert.equal(box.querySelector('[data-action="piwigo-photos-first"]').disabled, false);
    SW.renderPiwigoPhotos(box, site, { summary: { scanned_at: 'now', total: 75, title: 75, description: 0, tags: 0, tags_known: true }, items, matched: 75, albums: [] }, { issue: 'any', offset: 0, limit: 25 });
    assert.equal(box.querySelector('[data-action="piwigo-photos-prev"]').disabled, true);
});

test('Google accounts: one that needs a new sign-in has a Sign in again button that reconnects that account', () => {
  const { SW, box } = load();
  SW.renderGsc(box, { configured: true, accounts: [{ id: 4, label: 'Main', email: 'a@b.c', status: 'reauth', error: 'Google access was revoked or expired; connect again.', analytics: true, properties: [] }, { id: 5, label: 'Fine', email: 'd@e.f', status: 'ok', analytics: true, properties: [] }], links: [] }, [], true);
  const b = [...box.querySelectorAll('button')].filter(x => x.textContent === 'Sign in again');
  assert.equal(b.length, 1); assert.equal(b[0].dataset.action, 'gsc-connect'); assert.equal(b[0].dataset.id, '4');
});

test('Certificates: a server\'s list of where a certificate could go: nginx ticked, Docker not, reasons shown, nothing injected', () => {
  const { SW, box } = load();
  const items = [
    { kind: 'nginx', ref: 'art.example.test', key: 'nginx:art.example.test', names: ['art.example.test', 'www.art.example.test'], dest: '/etc/ssl/art', usable: true, covered: true, has_target: false, why: '' },
    { kind: 'docker', ref: 'web1', key: 'docker:web1', names: ['art.example.test'], dest: '/srv/c', usable: true, covered: true, has_target: false, why: '' },
    { kind: 'nginx', ref: 'lets.example.test', key: 'nginx:lets.example.test', names: ['lets.example.test'], dest: '/etc/le', usable: false, covered: true, has_target: false, why: 'managed by certbot or another tool' },
    { kind: 'nginx', ref: 'other.example.test', key: 'nginx:other.example.test', names: ['other.example.test'], dest: '/etc/o', usable: true, covered: false, has_target: false, why: '' },
    { kind: 'docker', ref: 'discourse', key: 'docker:discourse', names: [], dest: '-', usable: false, covered: false, has_target: false, takeover: null, why: 'it serves HTTPS but no certificate and key pair is in a folder it mounts, so it most likely gets its own certificate inside' },
    { kind: 'nginx', ref: 'cb.example.test', key: 'nginx:cb.example.test', names: ['cb.example.test'], dest: '/etc/letsencrypt/live/cb', usable: true, covered: true, has_target: false, takeover: 'cb', why: 'certbot renews this today (cb)' },
    { kind: 'nginx', ref: 'done.example.test', key: 'nginx:done.example.test', names: ['done.example.test'], dest: '/etc/d', usable: true, covered: true, has_target: true, why: '' }];
  SW.renderCertFound(box, 3, 9, items, ['<img src=x onerror=alert(1)>']);
  const picks = [...box.querySelectorAll('.cert-pick')];
  assert.deepEqual(picks.map(p => [p.value, p.checked]), [['nginx:art.example.test', true], ['docker:web1', false], ['nginx:cb.example.test', false]]); assert.match(box.textContent, /certbot renews this today\. Take it over/); assert.match(box.textContent, /Docker container discourse.*gets its own certificate inside/s); assert.ok(!/Docker container discourse \(/.test(box.textContent));
  assert.match(box.textContent, /managed by certbot/); assert.match(box.textContent, /does not cover every name/); assert.match(box.textContent, /already set up/); assert.match(box.textContent, /HUP signal/);
  const b = box.querySelector('[data-action="cert-set-up"]'); assert.equal(b.dataset.id, '3'); assert.equal(box.dataset.account, '9');
  assert.equal(box.querySelectorAll('img').length, 0);
  SW.renderCertFound(box, 3, 9, [], []); assert.match(box.textContent, /lists no nginx sites or Docker containers/); assert.equal(box.querySelector('[data-action="cert-set-up"]'), null);
  SW.renderCertFound(box, 3, 9, [{ kind: 'info', ref: 'summary', names: [], dest: '-', usable: false, takeover: null, why: 'nginx is not installed; Docker is installed, running containers: web db', covered: false, has_target: false, key: 'info:summary' }], []);
  assert.match(box.textContent, /lists no nginx sites/); assert.match(box.textContent, /What the server has: nginx is not installed; Docker is installed, running containers: web db/); assert.equal(box.querySelector('[data-action="cert-set-up"]'), null);
  {
  const base = { certificates: [], dns_accounts: [], ssh_servers: [], environment: 'production', encryption_ready: true };
  SW.renderCertificates(box, { ...base, shared_hosting: [
    { site_id: 1, site: 'Alpha', account: 'Plan A', kind: 'cpanel', names: ['alpha.test', 'www.alpha.test'], certificate: null, providers: [{ id: 5, name: 'CF', type: 'cloudflare' }] },
    { site_id: 2, site: 'Beta', account: 'Plan B', kind: 'spaceship', names: ['beta.test'], certificate: { id: 9, state: 'issued', not_after: '2027-01-01 00:00:00', on_host: false, host_error: null }, providers: [] },
    { site_id: 3, site: 'Gamma', account: 'Plan A', kind: 'cpanel', names: ['gamma.test'], certificate: { id: 10, state: 'issued', not_after: '2027-01-01 00:00:00', on_host: true, host_error: null }, providers: [] }] });
  assert.match(box.textContent, /Shared hosting \(cPanel, Spaceship\)/); assert.match(box.textContent, /2 of 3 sites need attention/); assert.match(box.textContent, /no certificate/); assert.match(box.textContent, /not installed yet/); assert.match(box.textContent, /Already on the host \(1\)/);
  assert.ok(box.querySelector('details.cert-where') === null, 'no certificates here, so no Where it goes folds');
  assert.equal(box.querySelectorAll('[data-action="shared-cert-setup"]').length, 1); assert.equal(box.querySelectorAll('[data-action="shared-cert-push"]').length, 1);
  SW.renderCertificates(box, { ...base, certificates: [{ id: 9, name: 'Beta', state: 'issued', names: ['beta.test'], days_left: 80, not_after: '2027-01-01 00:00:00', targets: [], provider: 'CF' }], shared_hosting: [{ site_id: 2, site: 'Beta', account: 'Plan B', kind: 'spaceship', names: ['beta.test'], certificate: { id: 9, state: 'issued', not_after: '2027-01-01 00:00:00', on_host: true, host_error: null }, providers: [] }] });
  assert.match(box.textContent, /Where it goes: 1 place, 1 up to date/); assert.match(box.textContent, /Beta on Plan B/);
  SW.renderCertificates(box, { ...base, shared_hosting: [] }); assert.doesNotMatch(box.textContent, /Shared hosting/);
  }
});

test('SSH server card: the certificate key section says whether the key works and has a Check button', () => {
  const { SW } = load();
  const state = a => { const n = SW.certKeyCard(a); return { text: n.textContent, btn: n.querySelector('[data-action="ssh-cert-check"]') }; };
  let r = state({ id: 4, ssh_pinned: true, cert_line: null }); assert.match(r.text, /no key yet/); assert.ok(r.btn);
  r = state({ id: 4, ssh_pinned: true, cert_line: 'restrict ssh-ed25519 AAAA x' }); assert.match(r.text, /key made, not checked/); assert.match(r.text, /not checked yet/); assert.match(r.text, /does not use this key/);
  r = state({ id: 4, ssh_pinned: true, cert_line: 'x', cert_check_at: '2026-12-09 10:00:00', cert_check_ok: true, cert_check_note: 'Working. The server lists 2 nginx sites and 0 Docker containers that keep a certificate.' }); assert.match(r.text, /\(working\)/); assert.match(r.text, /2 nginx sites/);
  r = state({ id: 4, ssh_pinned: true, cert_line: 'x', cert_check_at: '2026-12-09 10:00:00', cert_check_ok: false, cert_check_note: 'The server did not answer discover' }); assert.match(r.text, /not working/); assert.match(r.text, /did not answer discover/);
});

