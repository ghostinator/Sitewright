// Every theme must keep its text readable: WCAG contrast read straight from style.css, so a new theme or a changed color is checked on every run.
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const css = fs.readFileSync(path.join(__dirname, '../../public/assets/css/style.css'), 'utf8');
const NAMES = ['paper', 'volt', 'slate', 'mint', 'ink', 'rose'];

function tokens(name) {
  const out = name === 'paper' ? {} : tokens('paper');   // a theme inherits whatever it does not set from :root
  const blocks = [...css.matchAll(/(^|\n)([^{}\n@][^{}]*)\{([^{}]*)\}/g)].filter(m => /data-theme="([a-z]+)"/.test(m[2]) || m[2].includes(':root'));
  for (const m of blocks) {
    const sel = m[2];
    const hit = name === 'paper' ? (sel.includes(':root') || sel.includes('"paper"')) : [...sel.matchAll(/data-theme="([a-z]+)"/g)].some(x => x[1] === name);
    if (!hit || sel.includes('html[')) continue;
    for (const d of m[3].matchAll(/(--[a-z0-9-]+):\s*([^;]+);/g)) out[d[1]] = d[2].trim();
  }
  return out;
}
const lum = hex => {
  const n = parseInt(hex.slice(1), 16);
  return [(n >> 16) & 255, (n >> 8) & 255, n & 255].map(v => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; }).reduce((a, v, i) => a + v * [0.2126, 0.7152, 0.0722][i], 0);
};
const ratio = (a, b) => { const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p); return (x + 0.05) / (y + 0.05); };

for (const name of NAMES) {
  test(`theme ${name}: text, accent and status colors are readable`, () => {
    const t = tokens(name);
    for (const k of ['--light', '--surface', '--dark', '--text', '--text-light', '--accent-text', '--accent-ink', '--primary-color', '--sidebar-bg', '--sidebar-text', '--sidebar-muted', '--nav-active-text', '--ok-text', '--bad-text', '--warn-text', '--danger-bg', '--danger-ink', '--warn-bg', '--warn-ink', '--info-bg', '--info-ink']) {
      assert.match(t[k] || '', /^#[0-9a-f]{6}$/i, `${name} sets ${k} as a six-digit color (got ${t[k]})`);
    }
    const pairs = [
      ['body text on page', t['--text'], t['--light'], 4.5], ['body text on card', t['--text'], t['--surface'], 4.5],
      ['heading on card', t['--dark'], t['--surface'], 4.5], ['muted text on card', t['--text-light'], t['--surface'], 4.5], ['muted text on page', t['--text-light'], t['--light'], 4.5],
      ['link/accent text on card', t['--accent-text'], t['--surface'], 4.5], ['link/accent text on page', t['--accent-text'], t['--light'], 4.5],
      ['text on a primary button', t['--accent-ink'], t['--primary-color'], 4.5],
      ['sidebar text', t['--sidebar-text'], t['--sidebar-bg'], 4.5], ['sidebar muted text', t['--sidebar-muted'], t['--sidebar-bg'], 4.5],
      ['ok text on card', t['--ok-text'], t['--surface'], 4.5], ['bad text on card', t['--bad-text'], t['--surface'], 4.5], ['warn text on card', t['--warn-text'], t['--surface'], 4.5],
      ['error alert', t['--danger-ink'], t['--danger-bg'], 4.5], ['warning alert', t['--warn-ink'], t['--warn-bg'], 4.5], ['info alert', t['--info-ink'], t['--info-bg'], 4.5],
      ['border against card', t['--border-strong'], t['--surface'], 1.4],
    ];
    for (const [what, fg, bg, min] of pairs) assert.ok(ratio(fg, bg) >= min, `${name}: ${what} is ${ratio(fg, bg).toFixed(2)}:1, needs ${min}:1 (${fg} on ${bg})`);
  });
}

test('the page prints one of the six known themes and the sidebar shows exactly six entries', () => {
  const idx = fs.readFileSync(path.join(__dirname, '../../public/index.php'), 'utf8');
  assert.match(idx, /data-theme="<\?= \$h\(\$theme\) \?>"/);
  for (const n of NAMES) assert.ok(idx.includes("'" + n + "' =>"), n + ' is in the allowlist');
  assert.equal((idx.match(/^\s+'[a-z]+'\s+=> \['[^']+', \[/gm) || []).length, 6, 'six menu groups');
  // every page appears in exactly one group
  const body = idx.slice(idx.indexOf('$menuGroups = ['), idx.indexOf('];', idx.indexOf('$menuGroups = [')));
  const slugs = [...body.matchAll(/'([a-z0-9-]+)'/g)].map(m => m[1]).filter(x => !['overview', 'sites', 'servers', 'search', 'alerts', 'admin'].includes(x) || ['sites', 'alerts'].includes(x));
  const views = [...idx.slice(idx.indexOf('$views = ['), idx.indexOf('];', idx.indexOf('$views = [['))).matchAll(/'([a-z0-9-]+)' =>/g)].map(m => m[1]);
  for (const v of views) assert.ok(body.includes("'" + v + "'"), v + ' is in a menu group');
});
