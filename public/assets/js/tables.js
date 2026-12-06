/* Sitewright: every table with a header row can be sorted (click a header), filtered (box above it) and saved as CSV (what is shown).
 * No libraries. Works on whatever tables the pages draw: a MutationObserver enhances each new one once. A cell can carry data-sort to give
 * its true value; otherwise the text is read (numbers, sizes like 1.2 MB, percents, dates, yes/no). Sort and filter survive a redraw. */
(function (root) {
    'use strict';
    const UNITS = { b: 1, kb: 1024, mb: 1048576, gb: 1073741824, tb: 1099511627776 };
    const state = {};   // table key -> { col, dir, q }

    /** The value a cell sorts by: a number, a string (lowercase), or null when empty. */
    function value(text) {
        const t = String(text == null ? '' : text).replace(/\s+/g, ' ').trim();
        if (t === '' || t === '-' || t === '—' || t === 'n/a') return null;
        let m;
        if ((m = /^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?/.exec(t))) return Date.UTC(+m[1], +m[2] - 1, +m[3], +(m[4] || 0), +(m[5] || 0), +(m[6] || 0));
        if ((m = /^(-?[\d,]*\.?\d+)\s*(b|kb|mb|gb|tb)$/i.exec(t))) return parseFloat(m[1].replace(/,/g, '')) * UNITS[m[2].toLowerCase()];
        if ((m = /^(-?[\d,]*\.?\d+)\s*(%|ms|s|days?|hours?|requests?|records?|visits?|pages?)?$/i.exec(t))) return parseFloat(m[1].replace(/,/g, ''));
        if (/^(yes|true|on)$/i.test(t)) return 1;
        if (/^(no|false|off)$/i.test(t)) return 0;
        return t.toLowerCase();
    }
    function compare(a, b) {
        if (a === null && b === null) return 0;
        if (a === null) return 1;   // empty cells go last, whichever way it sorts
        if (b === null) return -1;
        if (typeof a === 'number' && typeof b === 'number') return a - b;
        if (typeof a === 'number') return -1;
        if (typeof b === 'number') return 1;
        return a.localeCompare(b, undefined, { numeric: true });
    }
    /** One CSV field: quoted, doubled quotes, and a leading = + - @ tab or CR neutralised so a spreadsheet never runs it as a formula. */
    function csvField(v) {
        let s = String(v == null ? '' : v);
        if (/^[=+\-@\t\r]/.test(s) && !/^-?\d+([.,]\d+)?$/.test(s)) s = "'" + s;
        return /[",\r\n]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s;
    }
    const csv = rows => '﻿' + rows.map(r => r.map(csvField).join(',')).join('\r\n') + '\r\n';

    const cellText = c => (c.dataset && c.dataset.csv !== undefined ? c.dataset.csv : c.textContent).replace(/\s+/g, ' ').trim();
    const cellValue = c => (c.dataset && c.dataset.sort !== undefined ? (c.dataset.sort === '' ? null : (isNaN(+c.dataset.sort) ? c.dataset.sort.toLowerCase() : +c.dataset.sort)) : value(c.textContent));
    const headRow = t => { const rows = t.tHead ? [...t.tHead.rows] : []; return rows.length ? rows[rows.length - 1] : null; };
    const bodyRows = t => [...t.tBodies].flatMap(b => [...b.rows]);

    /** Rows and header as arrays of text, for the rows that are shown. Columns with no header text (buttons) are left out. */
    function toRows(table) {
        const hr = headRow(table); const keep = [...hr.cells].map((c, i) => cellText(c) !== '' ? i : -1).filter(i => i >= 0);
        return [keep.map(i => cellText(hr.cells[i]))].concat(bodyRows(table).filter(r => !r.hidden).map(r => keep.map(i => r.cells[i] ? cellText(r.cells[i]) : '')));
    }
    function keyOf(table) {
        const v = table.closest('.view'), hr = headRow(table);
        const same = [...(v || document).querySelectorAll('table')].filter(x => headRow(x) && cellText(headRow(x)) === cellText(hr));
        return (v ? v.id : '') + '|' + cellText(hr) + '|' + same.indexOf(table);
    }
    function apply(table) {
        const st = state[table.dataset.tkey] || {}, hr = headRow(table), rows = bodyRows(table), q = (st.q || '').toLowerCase();
        if (st.col !== undefined && st.col !== null) {
            const keyed = rows.map((r, i) => ({ r, i, v: r.cells[st.col] ? cellValue(r.cells[st.col]) : null }));
            keyed.sort((a, b) => { const c = (a.v === null || b.v === null) ? compare(a.v, b.v) : compare(a.v, b.v) * (st.dir === 'desc' ? -1 : 1); return c || a.i - b.i; });
            const body = rows[0].parentNode; keyed.forEach(k => body.appendChild(k.r));
        }
        rows.forEach(r => { r.hidden = q !== '' && !r.textContent.toLowerCase().includes(q); });
        [...hr.cells].forEach((c, i) => c.setAttribute('aria-sort', st.col === i ? (st.dir === 'desc' ? 'descending' : 'ascending') : 'none'));
        const n = rows.filter(r => !r.hidden).length, cnt = table._tools && table._tools.querySelector('.tbl-count');
        if (cnt) cnt.textContent = q === '' ? rows.length + ' rows' : n + ' of ' + rows.length + ' rows';
    }
    function download(name, text) {
        const a = document.createElement('a');
        a.href = URL.createObjectURL(new Blob([text], { type: 'text/csv;charset=utf-8' })); a.download = name; document.body.appendChild(a); a.click(); a.remove();
        setTimeout(() => URL.revokeObjectURL(a.href), 4000);
    }
    function enhance(table, opts) {
        opts = opts || {};
        if (table.dataset.tkey !== undefined || table.classList.contains('no-enhance') || !headRow(table)) return false;
        const rows = bodyRows(table); if (rows.length < (opts.minRows || 2)) return false;
        if (rows.some(r => r.cells.length === 1 && r.cells[0].colSpan > 1)) return false;   // a message row, not data
        table.dataset.tkey = keyOf(table); const key = table.dataset.tkey; state[key] = state[key] || {};
        const hr = headRow(table);
        [...hr.cells].forEach((c, i) => {
            if (cellText(c) === '') return;
            c.classList.add('sortable'); c.tabIndex = 0; c.setAttribute('role', 'columnheader'); c.setAttribute('aria-sort', 'none');
            const go = () => { const st = state[key]; if (st.col === i) { st.dir = st.dir === 'asc' ? 'desc' : 'asc'; } else { st.col = i; st.dir = 'asc'; } apply(table); };
            c.addEventListener('click', go); c.addEventListener('keydown', e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); go(); } });
        });
        const box = el('input', { type: 'search', placeholder: 'Filter rows', 'aria-label': 'Filter rows in this table', class: 'tbl-filter' }), count = el('small', { class: 'tbl-count text-muted' }), btn = el('button', { type: 'button', class: 'btn btn-sm btn-secondary', title: 'Save the rows shown as a CSV file' }, 'Export CSV');
        box.value = state[key].q || ''; box.addEventListener('input', () => { state[key].q = box.value; apply(table); });
        btn.addEventListener('click', () => { const v = table.closest('.view'); download(((v ? v.id.replace(/^view-/, '') : 'table') + '-' + new Date().toISOString().slice(0, 10)) + '.csv', csv(toRows(table))); });
        const tools = el('div', { class: 'tbl-tools no-print' }, box, ' ', count, ' ', btn); table._tools = tools;
        const anchor = table.parentNode && table.parentNode.classList.contains('table-wrap') ? table.parentNode : table; anchor.parentNode.insertBefore(tools, anchor);
        apply(table); return true;
    }
    function el(tag, attrs, ...kids) { const e = document.createElement(tag); Object.entries(attrs || {}).forEach(([k, v]) => e.setAttribute(k, v)); kids.forEach(k => e.append(k)); return e; }
    function scan(rootEl) { (rootEl || document).querySelectorAll('table').forEach(t => { try { enhance(t); } catch (e) { /* a table that cannot be enhanced stays as it is */ } }); }

    root.SWTables = { value, compare, csvField, csv, enhance, scan, state, toRows };
    if (typeof MutationObserver !== 'undefined' && root.document) {
        let timer = null; const start = () => { new MutationObserver(() => { clearTimeout(timer); timer = setTimeout(() => scan(document), 50); }).observe(document.body, { childList: true, subtree: true }); scan(document); };
        if (document.body) start(); else document.addEventListener('DOMContentLoaded', start);
    }
})(typeof window !== 'undefined' ? window : globalThis);
