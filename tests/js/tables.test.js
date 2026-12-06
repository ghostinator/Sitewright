// Sort, filter and CSV for every table (public/assets/js/tables.js).
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { JSDOM } = require('jsdom');
const SRC = fs.readFileSync(path.join(__dirname, '../../public/assets/js/tables.js'), 'utf8');

function load(html) {
  const dom = new JSDOM('<!doctype html><body><div class="view" id="view-demo">' + html + '</div></body>', { runScripts: 'outside-only', url: 'http://localhost/' });
  dom.window.eval(SRC); return { dom, T: dom.window.SWTables, doc: dom.window.document };
}
const TABLE = '<div class="table-wrap"><table class="data-table"><thead><tr><th>Name</th><th>Disk</th><th>Read</th><th>Live</th><th></th></tr></thead><tbody>'
  + '<tr><td>b.example</td><td>1.5 GB</td><td>2026-12-03 10:00:00</td><td>yes</td><td><button>Open</button></td></tr>'
  + '<tr><td>a.example</td><td>900 MB</td><td>2026-12-05 09:00:00</td><td>NO</td><td><button>Open</button></td></tr>'
  + '<tr><td>c.example</td><td>12 KB</td><td></td><td>yes</td><td><button>Open</button></td></tr></tbody></table></div>';
const col = (doc, i) => [...doc.querySelectorAll('tbody tr')].map(r => r.cells[i].textContent);

test('values: sizes, dates, percents, yes/no and empty are read as what they are', () => {
  const { T } = load('');
  assert.ok(T.value('1.5 GB') > T.value('900 MB') && T.value('900 MB') > T.value('12 KB'));
  assert.ok(T.value('2026-12-05 09:00:00') > T.value('2026-12-03'));
  assert.equal(T.value('85%'), 85); assert.equal(T.value('1,200'), 1200); assert.equal(T.value('NO'), 0); assert.equal(T.value('yes'), 1); assert.equal(T.value('  '), null); assert.equal(T.value('-'), null);
  assert.equal(T.value('10'), 10); assert.ok(T.compare(T.value('item 2'), T.value('item 10')) < 0, 'numbers inside text sort naturally');
});
test('a header click sorts by the true value, a second click reverses it, empty cells stay last', () => {
  const { dom, T, doc } = load(TABLE); T.scan(doc);
  const th = doc.querySelectorAll('th'); th[1].click();
  assert.deepEqual(col(doc, 0), ['c.example', 'a.example', 'b.example'], 'sizes sort as sizes (KB < MB < GB), not as text');
  th[1].click(); assert.deepEqual(col(doc, 0), ['b.example', 'a.example', 'c.example']); assert.equal(th[1].getAttribute('aria-sort'), 'descending');
  th[2].click(); assert.equal(col(doc, 0)[2], 'c.example', 'the empty date is last going up'); th[2].click(); assert.equal(col(doc, 0)[2], 'c.example', 'and last going down');
  assert.equal(th[0].getAttribute('aria-sort'), 'none'); assert.equal(th[4].classList.contains('sortable'), false, 'a button column is not sortable');
});
test('data-sort wins over the text', () => {
  const { T, doc } = load('<table><thead><tr><th>Who</th></tr></thead><tbody><tr><td data-sort="2">first</td></tr><tr><td data-sort="1">second</td></tr></tbody></table>'); T.scan(doc);
  doc.querySelector('th').click(); assert.deepEqual(col(doc, 0), ['second', 'first']);
});
test('the filter box hides rows and says how many are left; clearing it brings them back', () => {
  const { dom, T, doc } = load(TABLE); T.scan(doc); const box = doc.querySelector('.tbl-filter');
  box.value = 'a.ex'; box.dispatchEvent(new dom.window.Event('input')); assert.equal([...doc.querySelectorAll('tbody tr')].filter(r => !r.hidden).length, 1); assert.match(doc.querySelector('.tbl-count').textContent, /1 of 3/);
  box.value = ''; box.dispatchEvent(new dom.window.Event('input')); assert.equal([...doc.querySelectorAll('tbody tr')].filter(r => r.hidden).length, 0);
});
test('CSV: shown rows only, the button column is left out, fields are quoted and formulas are neutralised', () => {
  const { dom, T, doc } = load(TABLE.replace('b.example', '=HYPERLINK("x")').replace('c.example', 'say "hi", ok')); T.scan(doc);
  const box = doc.querySelector('.tbl-filter'); box.value = 'hyperlink'; box.dispatchEvent(new dom.window.Event('input'));
  const out = T.csv(T.toRows(doc.querySelector('table'))); assert.equal(out.charCodeAt(0), 0xFEFF);
  const lines = out.slice(1).trim().split('\r\n'); assert.equal(lines.length, 2); assert.equal(lines[0], 'Name,Disk,Read,Live');
  assert.ok(lines[1].startsWith("\"'=HYPERLINK(\"\"x\"\")\"") || lines[1].startsWith("'=HYPERLINK"), lines[1]);
  assert.equal(T.csvField('say "hi", ok'), '"say ""hi"", ok"'); assert.equal(T.csvField('+1 555'), "'+1 555"); assert.equal(T.csvField('-5'), '-5'); assert.equal(T.csvField('@x'), "'@x");
});
test('a table with one row, no header, or only a message row is left alone; a redrawn table keeps its sort and filter', () => {
  const { dom, T, doc } = load('<table><thead><tr><th>A</th></tr></thead><tbody><tr><td>x</td></tr></tbody></table><table><tbody><tr><td>1</td></tr><tr><td>2</td></tr></tbody></table><table><thead><tr><th>A</th></tr></thead><tbody><tr><td colspan="3">Nothing yet</td></tr><tr><td colspan="3">x</td></tr></tbody></table>');
  T.scan(doc); assert.equal(doc.querySelectorAll('.tbl-tools').length, 0);
  const v = doc.getElementById('view-demo'); v.innerHTML = TABLE; T.scan(doc); doc.querySelectorAll('th')[1].click();
  v.innerHTML = TABLE; T.scan(doc); assert.deepEqual(col(doc, 0), ['c.example', 'a.example', 'b.example'], 'same table drawn again keeps its sort');
});
test('hostile cell text stays text', () => {
  const { T, doc } = load(TABLE); const p = '<img src=x onerror=alert(1)>'; doc.querySelector('tbody td').textContent = p; T.scan(doc);
  assert.equal(doc.querySelectorAll('img').length, 0); assert.ok(T.csv(T.toRows(doc.querySelector('table'))).includes(p));
});

const LIST = '<div class="list-area" id="things">' + ['Charlie', 'alpha', 'Bravo'].map(n => '<div class="list-item"><div><strong>' + n + '</strong> <small>on ' + n + '.test</small></div><div class="list-item-actions"><button>Open</button></div></div>').join('') + '</div>';
const names = doc => [...doc.querySelectorAll('.list-item strong')].map(x => x.textContent);
test('lists: sort by name both ways, filter, and CSV of name and details without the buttons; a short list is left alone', () => {
  const { dom, T, doc } = load(LIST); T.scan(doc);
  const sel = doc.querySelector('.tbl-tools select'); sel.value = 'asc'; sel.dispatchEvent(new dom.window.Event('change')); assert.deepEqual(names(doc), ['alpha', 'Bravo', 'Charlie']);
  sel.value = 'desc'; sel.dispatchEvent(new dom.window.Event('change')); assert.deepEqual(names(doc), ['Charlie', 'Bravo', 'alpha']);
  const box = doc.querySelector('.tbl-filter'); box.value = 'brav'; box.dispatchEvent(new dom.window.Event('input')); assert.equal([...doc.querySelectorAll('.list-item')].filter(i => !i.hidden).length, 1); assert.match(doc.querySelector('.tbl-count').textContent, /1 of 3/);
  let saved = null; const a = dom.window.document.createElement.bind(dom.window.document); dom.window.URL.createObjectURL = b => { saved = b; return 'blob:x'; }; dom.window.URL.revokeObjectURL = () => {};
  doc.addEventListener('click', e => { if (e.target.download) e.preventDefault(); }); doc.querySelector('.tbl-tools button').click(); assert.ok(saved, 'a file was offered');
  const { T: T2, doc: d2 } = load(LIST.replace(/<div class="list-item">.*?<\/div><\/div>/, '')); T2.scan(d2); assert.equal(d2.querySelectorAll('.tbl-tools').length, 0);
});
test('lists: drawn again, the saved sort is put back', () => {
  const { dom, T, doc } = load(LIST); T.scan(doc); const sel = doc.querySelector('.tbl-tools select'); sel.value = 'asc'; sel.dispatchEvent(new dom.window.Event('change'));
  const c = doc.getElementById('things'); c.innerHTML = LIST.replace(/^<div[^>]*>|<\/div>$/g, ''); T.scan(doc); assert.deepEqual(names(doc), ['alpha', 'Bravo', 'Charlie']);
});

test('the page settles: enhancing does not keep waking the observer', async () => {
  const dom = new JSDOM('<!doctype html><body><div class="view" id="view-demo">' + TABLE + LIST + '</div></body>', { runScripts: 'outside-only', url: 'http://localhost/' });
  let n = 0; const MO = dom.window.MutationObserver; dom.window.MutationObserver = class extends MO { constructor(cb) { super((...a) => { n++; cb(...a); }); } };
  dom.window.eval(SRC); await new Promise(r => setTimeout(r, 600)); assert.ok(n <= 2, 'observer woke ' + n + ' times'); dom.window.close();
});
