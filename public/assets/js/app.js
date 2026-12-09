/**
 * Sitewright - front end.
 *
 * Security rules for this file (CSP: script-src 'self', no inline handlers):
 *  - Data from the server (which includes data from third-party sites) is NEVER parsed as HTML.
 *    Every node is built with createElement + textContent; no HTML-string APIs are used (a test greps for them).
 *  - Actions use data-action / data-id attributes and one delegated listener; no inline onclick.
 *  - All requests go through apiRequest(): CSRF header, same-origin credentials, error handling, 401 -> login.
 */
(function () {
    'use strict';

    // ------------------------------------------------------------------ DOM helpers

    /** el('div', {class:'x', text:'safe text', data:{id:1}, attrs:{href:'/x'}}, child1, 'text child') */
    function el(tag, props, ...children) {
        const node = document.createElement(tag);
        const p = props || {};
        if (p.class) node.className = p.class;
        if (p.text !== undefined && p.text !== null) node.textContent = String(p.text);
        if (p.data) for (const k of Object.keys(p.data)) node.dataset[k] = String(p.data[k]);
        if (p.attrs) for (const k of Object.keys(p.attrs)) node.setAttribute(k, String(p.attrs[k]));
        for (const c of children) {
            if (c === null || c === undefined || c === false) continue;
            node.append(c instanceof Node ? c : document.createTextNode(String(c)));
        }
        return node;
    }

    /** Puts each "h5 heading and what follows it" of a rendered panel into its own box and the boxes side by side. What comes before the first heading stays on top. */
    function groupSections(container, tag = 'H5') {
        const kids = [...container.children], first = kids.findIndex(k => k.tagName === tag);
        if (first < 0) return;
        const groups = []; let cur = null;
        for (const k of kids.slice(first)) { if (k.tagName === tag) { cur = el('div', { class: 'sub-card' }); groups.push(cur); } cur.append(k); }
        if (groups.length < 2) { groups.forEach(g => { while (g.firstChild) container.append(g.firstChild); g.remove(); }); return; }
        container.append(el('div', { class: 'sub-grid' }, ...groups));
    }

    /** A panel on the Sites page (setup guide, forum, gallery, Clarity) is its own card and can be closed. */
    function addClose(container) {
        if (container.classList && container.classList.contains('site-panel') && container.id) container.append(el('button', { class: 'btn btn-secondary btn-sm panel-close no-print', text: 'Close', attrs: { type: 'button' }, data: { action: 'panel-close', target: container.id } }));
    }

    function setContent(container, ...nodes) {
        // Folded sections the person had open stay open when the area is drawn again (matched by the first words of the summary).
        const key = d => { const s = d.querySelector(':scope > summary'); return s && s.firstChild ? s.firstChild.textContent.trim() : ''; };
        const was = new Set([...container.querySelectorAll('details[open]')].map(key).filter(Boolean));
        container.replaceChildren(...nodes.filter(n => n !== null && n !== undefined && n !== false));
        if (was.size) container.querySelectorAll('details').forEach(d => { if (was.has(key(d))) d.open = true; });
    }

    // The Site menu (top right) scopes the whole app to one connected site; 0 = everything / not tied to a site. Declared here because the hosting cards read it.
    let siteId = 0;
    try { siteId = Number(window.localStorage.getItem('sw-site')) || 0; } catch (e) { /* storage blocked: start on All sites */ }
    const muted = text => el('p', { class: 'text-muted', text });
    /** Link to a Cloudflare dashboard page, for lists Sitewright shows but does not change. Cloudflare asks which account and zone when it needs one. */
    const cfLink = (path, label) => el('p', { class: 'cf-link' }, el('a', { text: (label || 'Open in Cloudflare') + ' (new tab)', attrs: { href: 'https://dash.cloudflare.com/?to=/:account/' + path, target: '_blank', rel: 'noopener noreferrer' } }));
    /** A check result labelled in words ("Pass" / "Fix"), so it never relies on colour or emoji alone. */
    const checkTag = ok => el('span', { class: 'check ' + (ok ? 'check-ok' : 'check-warn'), text: ok ? 'Pass' : 'Fix' });
    const check = (ok, textIfOk, textIfNot) => el('p', { class: 'text-muted' }, checkTag(ok), ' ' + (ok ? textIfOk : textIfNot));
    const fmtInt = n => (Number(n) || 0).toLocaleString();
    const hostOf = u => { try { return new URL(u).hostname.replace(/^www\./i, '').toLowerCase(); } catch (e) { return null; } };
    /** The connected site that owns an address (same host, "www." ignored), or null. */
    function siteForUrl(url, sites) { const h = hostOf(url); return h === null ? null : (sites || []).find(s => hostOf(s.base_url) === h) || null; }
    /** Where a page added to the watchlist from an analysis belongs: the site that owns its address, never just whichever site is chosen at the top. {project, note, ask} */
    function watchTarget(url, sites, currentId) {
        const owner = siteForUrl(url, sites), cur = (sites || []).find(s => s.id === currentId);
        if (owner) return { project: owner.id, note: owner.id === currentId ? '' : ' under ' + owner.name + ', the site that address belongs to', ask: null };
        if (cur) return { project: 0, note: ', not under any site', ask: 'This address is not on ' + cur.name + ' or on any other site you have added. Watch it anyway, not under any site?' };
        return { project: 0, note: '', ask: null };
    }
    const fmtKB = bytes => (bytes === null || bytes === undefined) ? 'unknown' : (Number(bytes) / 1024).toFixed(1) + ' KB';
    const sampleBadge = row => (row && Number(row.is_sample) === 1) ? el('span', { class: 'badge', text: 'sample data' }) : null;

    function listItem(mainNodes, actionNodes) {
        return el('div', { class: 'list-item' }, el('div', {}, ...mainNodes),
            actionNodes ? el('div', { class: 'list-item-actions' }, ...actionNodes) : null);
    }

    function deleteButton(action, id) {
        return el('button', { class: 'btn btn-danger btn-sm', text: 'Delete', attrs: { type: 'button' }, data: { action, id } });
    }

    // ------------------------------------------------------------------ renderers (exported for tests)

    function resultRow(label, value) {
        return el('div', { class: 'result-item' + (String(label).length > 30 || String(value).length > 24 ? ' stack' : '') }, el('span', { text: label }), el('span', { text: value }));
    }

    function section(title, ...nodes) {
        return el('div', { class: 'result-section' }, el('h4', { text: title }), ...nodes);
    }

    function renderSeoResults(container, data, opts) {
        const r = data.results;
        const score = Number(data.score);
        const cls = score >= 80 ? 'good' : score >= 50 ? 'average' : 'poor';
        const yn = v => v ? 'Yes' : 'No';
        // One small card per topic, side by side, instead of one long full-width sheet.
        const tile = (title, ...nodes) => el('div', { class: 'result-card result-tile' }, el('h4', { text: title }), ...nodes);
        const head = el('div', { class: 'result-card result-tile result-head' },
            el('h3', { text: 'SEO Score' }),
            el('div', { class: 'result-score ' + cls, text: score + '/100' }),
            el('p', { class: 'text-muted break-all', text: 'Analyzed: ' + data.url + ' (HTTP ' + r.fetch.status_code + ', ' + r.fetch.redirect_count + ' redirect(s))' }),
            muted('Heuristic checks based on one server-side fetch.'),
            el('p', { class: 'no-print' }, printButton('SEO analysis: ' + data.url)),
            opts && opts.canWatch ? el('p', {}, el('button', { class: 'btn btn-secondary', text: 'Watch this page', attrs: { type: 'button' }, data: { action: 'watch-add', url: data.url } }),
                el('br'), el('small', { class: 'text-muted', text: 'Re-checks it on a schedule and alerts you if it gets worse or goes down.' })) : null,
            opts && opts.canPsi ? el('p', {}, el('button', { class: 'btn btn-secondary', text: 'Measure Core Web Vitals', attrs: { type: 'button' }, data: { action: 'psi-run', url: data.url } }),
                el('br'), el('small', { class: 'text-muted', text: 'The address is sent to Google, which loads the page itself (about a minute).' })) : null,
            opts && opts.canPsi ? el('div', { attrs: { id: 'psi-result' } }) : null);
        setContent(container, el('div', { class: 'result-grid' }, head,
            tile('Title', resultRow(r.basic.title || 'No title found', r.basic.title_length + ' chars'),
                check(r.basic.title_optimal, 'Title length is optimal', 'Title should be 30-60 characters')),
            tile('Meta Description', resultRow(r.meta.description || 'No description found', r.meta.description_length + ' chars'),
                check(r.meta.description_optimal, 'Description length is optimal', 'Description should be 120-160 characters')),
            tile('Headings', resultRow('H1 tags', r.headings.h1_count),
                ...(r.headings.headings.h1 || []).slice(0, 5).map(h => resultRow('H1', h)),
                check(r.headings.h1_optimal, 'Exactly one H1 tag', 'Should have exactly one H1 tag')),
            tile('Images', resultRow('Total images', r.images.total_images),
                resultRow('With alt text', r.images.images_with_alt + ' (' + r.images.alt_ratio + '%)'),
                check(r.images.alt_ratio >= 90, 'Great alt text coverage', 'Add alt text to all images')),
            tile('Links', resultRow('Internal', r.links.internal_links), resultRow('External', r.links.external_links), resultRow('nofollow', r.links.nofollow_links)),
            tile('Fetch time', resultRow('HTML document fetched in', r.performance.load_time + 's'), muted(r.performance.note)),
            tile('Basics', resultRow('HTTPS (final URL)', yn(r.security.uses_https)), resultRow('Viewport meta tag present', yn(r.viewport.has_viewport)),
                resultRow('Structured data (JSON-LD)', yn(r.structured_data.has_schema)), resultRow('Word count', r.basic.word_count),
                resultRow('Canonical', r.basic.canonical || 'none'), resultRow('Language', r.basic.lang || 'not set'), resultRow('noindex', yn(r.basic.noindex))),
            data.findings && data.findings.length ? el('div', { class: 'result-card result-tile result-wide' }, el('h4', { text: 'More findings' }), ...data.findings.map(f => el('div', { class: 'finding' }, sevBadge(f.severity), ' ', el('strong', { text: f.title }), f.detail ? el('div', {}, el('small', { class: 'text-muted break-all', text: f.detail })) : null, howTo(f.remedy)))) : null));
    }

    function renderContentResult(container, data, onCopy) {
        const notes = [];
        if (data.source === 'gemini') notes.push(el('div', { class: 'alert alert-info', text: 'Generated by ' + data.powered_by }));
        else if (data.source === 'template_fallback') notes.push(el('div', { class: 'alert alert-warn', text: 'AI was configured but the request failed (' + (data.ai_error || 'unknown error') + '). Showing template text instead.' }));
        else notes.push(el('div', { class: 'alert', text: 'Template text - no AI is configured. This is not AI-generated.' }));
        setContent(container, el('div', { class: 'result-card' },
            el('h4', { text: 'Generated ' + String(data.content_type).replace('_', ' ') }), ...notes,
            el('p', { class: 'pre-wrap', text: data.content }),
            el('button', { class: 'btn btn-secondary mt-20', text: 'Copy to Clipboard', attrs: { type: 'button' }, data: { action: 'copy' } })));
        if (onCopy) onCopy(String(data.content));
    }

    /** Image analysis results. With a site chosen, each image has boxes for its alt text and title (kept in Sitewright with Save; sent to the site with Apply, if its owner allowed that). */
    /** A picture the person can look at: a larger copy in a dialog, with a link to open it in a new tab. Only http(s) addresses. */
    function openImagePreview(src, caption) {
        if (typeof src !== 'string' || !/^https?:\/\//i.test(src)) return;
        if (typeof document.createElement('dialog').showModal !== 'function') { window.open(src, '_blank', 'noopener'); return; }
        const dlg = el('dialog', { class: 'sg-editor img-preview' }, el('p', { class: 'break-all' }, el('strong', { text: caption || src })),
            el('img', { class: 'img-preview-big', attrs: { src: proxied(src), alt: caption || '' } }),
            el('p', {}, el('a', { text: 'Open the image in a new tab', attrs: { href: src, target: '_blank', rel: 'noopener noreferrer' } }), ' ', el('button', { class: 'btn btn-secondary', text: 'Close', attrs: { type: 'button' }, data: { action: 'preview-close' } })));
        dlg.addEventListener('click', e => { if (e.target === dlg || (e.target.dataset && e.target.dataset.action === 'preview-close')) { dlg.close(); dlg.remove(); } });
        dlg.addEventListener('cancel', () => dlg.remove()); document.body.append(dlg); dlg.showModal();
    }
    let imageSiteIsPiwigo = false;
    function renderImageResults(container, data, canEdit = false) {
        const project = Number(data.project_id) || 0;
        const items = data.images.map(img => {
            const editable = canEdit && img.id && !imageSiteIsPiwigo;
            const pic = typeof img.src === 'string' && /^https?:\/\//i.test(img.src) ? el('button', { class: 'img-result-pic', attrs: { type: 'button', title: 'Look at this image', 'aria-label': 'Look at ' + img.src }, data: { action: 'image-preview', src: img.src } }, el('img', { attrs: { src: proxied(img.src), alt: '', loading: 'lazy' } })) : el('div', { class: 'img-result-pic' });
            const main = [el('a', { class: 'break-all img-result-url', text: img.src, attrs: { href: /^https?:\/\//i.test(String(img.src)) ? img.src : '#', target: '_blank', rel: 'noopener noreferrer' } }),
                el('div', {}, el('small', { class: 'text-muted' }, checkTag(img.has_alt), ' ' + (img.has_alt ? 'Has alt text' : 'Missing alt text') + ' | Size: ' + fmtKB(img.size) + ' | ' + (img.dimensions || 'unknown dimensions')
                    + ' | Optimized: ' + (img.optimized === null ? 'unknown' : (img.optimized ? 'yes' : 'no'))))];
            if (!editable) return el('div', { class: 'img-result' }, pic, el('div', { class: 'img-result-body' }, ...main));
            const alt = el('input', { class: 'image-alt', attrs: { type: 'text', maxlength: '500', placeholder: 'Alt text: what the picture shows', 'aria-label': 'Alt text for ' + img.src } });
            const title = el('input', { class: 'image-title', attrs: { type: 'text', maxlength: '200', placeholder: 'Title (optional)', 'aria-label': 'Title for ' + img.src } });
            alt.value = img.alt || ''; title.value = img.title || '';
            main.push(el('div', { class: 'image-text' }, el('label', { text: 'Alt text' }, alt), el('label', { text: 'Title (optional)' }, title)));
            const btn = (label, action, cls) => el('button', { class: 'btn btn-sm ' + (cls || 'btn-secondary'), text: label, attrs: { type: 'button' }, data: { action, id: img.id, src: img.src, project } });
            return el('div', { class: 'img-result', data: { imageRow: '1' } }, pic, el('div', { class: 'img-result-body' }, ...main, el('div', { class: 'img-result-actions' }, btn('Suggest', 'image-suggest'), ' ', btn('Save', 'image-save'), ' ', project ? btn('Apply to the site', 'image-apply', 'btn-primary') : null)));
        });
        const notes = [];
        if (data.truncated) notes.push(muted('Only the first ' + data.limit + ' of ' + data.found + ' images were analyzed.'));
        if (data.skipped) notes.push(muted(data.skipped + ' image(s) skipped (unreachable, not an image, or not allowed).'));
        if (canEdit && data.images.some(i => i.id)) notes.push(muted(project
            ? 'Type the alt text (and title) you want, then Apply to the site. Save keeps it in Sitewright only. Applying needs the site\'s owner to have ticked "Change image text" in the Sitewright plugin, and every change can be undone below.'
            : 'Choose a site in the header and analyse again to send alt text to it. Save keeps your text in Sitewright.'));
        if (canEdit && project && data.images.some(i => i.id)) notes.push(el('p', {}, el('button', { class: 'btn btn-primary btn-sm', text: 'Apply all text above to the site', attrs: { type: 'button' }, data: { action: 'image-apply-all', project } })));
        if (imageSiteIsPiwigo) notes.push(muted('This site is a Piwigo gallery: it has no alt text. Titles, descriptions and tags are written in the photo cards below. Click a picture to look at it.'));
        setContent(container, el('h4', { text: 'Image Analysis Results' }), ...notes, el('div', { class: 'img-results' }, ...(items.length ? items : [muted('No images found.')])), el('div', { attrs: { id: 'image-changes' } }));
    }

    /** A site's page rules: pages its audits leave out, and pages search engines are asked not to index (the latter through the Sitewright plugin where there is one). d = SiteRulesController::show. */
    function renderPageRules(container, site, d) {
        const a = el('textarea', { attrs: { id: 'rules-audit', rows: '5', maxlength: '30000', placeholder: '*lang=*\n/index.php?/categories&lang=*' } }), n = el('textarea', { attrs: { id: 'rules-noindex', rows: '5', maxlength: '30000', placeholder: '*lang=*' } });
        a.value = d.audit || ''; n.value = d.noindex || '';
        const pl = d.plugin || {};
        const nodes = [el('h4', { text: 'Pages to leave out: ' + site.name }),
            muted('One rule per line: a path with its query, starting with / (or * for anything first), where * stands for anything. For example *lang=* matches every language variant of a page; a rule with no ? also matches the path alone.'),
            el('div', { class: 'rules-grid' }, el('div', { class: 'rules-field' }, el('label', { text: 'Leave these pages out of this site\'s audits (not crawled, not reported)', attrs: { for: 'rules-audit' } }), a, (d.global || []).length ? muted('Also left out for every site (Settings, Crawl): ' + d.global.join(', ')) : null),
                el('div', { class: 'rules-field' }, el('label', { text: 'Ask search engines not to index these pages (they are left out of audits too)', attrs: { for: 'rules-noindex' } }), n)),
            muted(pl.paired ? (pl.noindex ? 'The gallery\'s Sitewright plugin is told these pages are "noindex" within a few minutes of saving.' : 'The gallery\'s plugin does not have "noindex" switched on yet (Piwigo, Administration, Plugins, Sitewright; plugin 1.3.0 or newer), so search engines are not asked yet. Audits already leave the pages out.') : 'This site has no Sitewright plugin for Piwigo paired, so search engines are not asked from here (use your SEO plugin or robots.txt); audits still leave the pages out.'),
            el('p', {}, smallButton('Save', 'page-rules-save', site.id, 'btn-primary'))];
        setContent(container, ...nodes);
    }
    const loadPageRules = async () => {
        const box = document.getElementById('page-rules'), card = document.getElementById('page-rules-card'); if (!box) return;
        if (!siteId || !isAdmin()) { if (card) card.classList.add('hidden'); return; }
        const site = siteList.find(s => s.id === Number(siteId)); if (!site) return;   // the site list is still on its way: loadSiteOptions asks again
        try { renderPageRules(box, site, await apiRequest('GET', '/sites/' + encodeURIComponent(siteId) + '/page-rules')); if (card) card.classList.remove('hidden'); } catch (e) { if (card) card.classList.remove('hidden'); setContent(box, el('div', { class: 'alert alert-error', text: e.message })); }
    };

    const CONF_WORDS = { good: 'from the page or product', fair: 'from the file name: check it', none: 'needs a person' };
    /**
     * The worklist of a site's images that have no alt text. data = {summary:{open,good,fair,none,applied,skipped,scanned_at}, items:[{id,url,title,parent_title,parent_url,suggestion,confidence}]};
     * state = {conf, offset, limit}. Suggestions are boxes a person can correct before applying.
     */
    function renderMediaFill(container, data, state = { conf: 'all', offset: 0, limit: 50 }) {
        const s = data.summary, items = data.items || [], head = [el('h4', { text: 'Images without alt text in the media library' })];
        if (!s.scanned_at && !s.open && !s.applied) return setContent(container, ...head, muted('Not read yet. Sitewright can list the images in this site\'s media library that have no alt text, suggest text for each, and apply it in bulk. It needs the site owner to have ticked "Image list" in the Sitewright plugin (Settings, Sitewright).'), el('p', {}, smallButton('Read the media library', 'media-scan', '', 'btn-primary')));
        const sel = el('select', { attrs: { id: 'media-conf', 'aria-label': 'Show' }, data: { change: 'media-conf' } }, ...[['all', 'All'], ['good', 'Good suggestions'], ['fair', 'Check these'], ['none', 'Need a person']].map(([v, l]) => el('option', { text: l, attrs: { value: v } })));
        sel.value = state.conf;
        const rows = items.map(i => {
            const box = el('input', { class: 'media-pick', attrs: { type: 'checkbox', value: String(i.id), 'aria-label': 'Select ' + i.url }, data: { conf: i.confidence } });
            const alt = el('input', { class: 'media-alt', attrs: { type: 'text', maxlength: '300', placeholder: 'Alt text', 'aria-label': 'Alt text for ' + i.url } }); alt.value = i.suggestion || '';
            const file = i.url.split('/').pop();
            return el('tr', {}, el('td', {}, box), el('td', { class: 'break-all' }, el('strong', { text: file }), i.parent_title ? el('br') : null, i.parent_title ? el('small', { class: 'text-muted', text: 'on: ' + i.parent_title }) : null),
                el('td', {}, alt), el('td', {}, el('span', { class: 'badge' + (i.confidence === 'good' ? ' badge-ok' : ''), text: CONF_WORDS[i.confidence] || i.confidence })));
        });
        const more = s.open > state.offset + items.length;
        setContent(container, ...head, el('p', { text: fmtInt(s.open) + ' image' + (s.open === 1 ? '' : 's') + ' still without alt text: ' + fmtInt(s.good) + ' with a suggestion from their page or product, ' + fmtInt(s.fair) + ' from the file name to check, ' + fmtInt(s.none) + ' that need a person.'
            + (s.applied ? ' ' + fmtInt(s.applied) + ' done.' : '') + (s.skipped ? ' ' + fmtInt(s.skipped) + ' left as they are.' : '') }),
            muted((s.scanned_at ? 'Read on ' + s.scanned_at + ' UTC. ' : '') + 'Correct the text where needed, tick the images, then Apply. Applying needs the owner to have ticked "Change image text"; every change is listed under Image SEO and can be undone.'),
            el('p', {}, smallButton('Read the media library again', 'media-scan', ''), ' ', sel),
            rows.length ? tableOf(['', 'Image', 'Suggested alt text (edit it)', 'Where it came from'], rows) : muted('Nothing to show here.'),
            el('p', {}, smallButton('Tick all good suggestions', 'media-tick-good', ''), ' ', smallButton('Apply ticked', 'media-apply', '', 'btn-primary'), ' ', smallButton('Leave ticked as they are', 'media-skip', ''), ' ', s.none ? smallButton('Leave all ' + fmtInt(s.none) + ' that need a person as they are', 'media-skip-none', '') : null,
                ' ', state.offset > 0 ? smallButton('Previous ' + state.limit, 'media-page-prev', '') : null, ' ', more ? smallButton('Next ' + state.limit, 'media-page-next', '') : null));
    }

    /** What Sitewright has changed on a site's images, newest first, each with Undo while it can still be undone. */
    function renderMediaChanges(container, data) {
        const rows = (data.changes || []).map(c => {
            const what = [];
            if (c.new_alt !== null && c.new_alt !== undefined) what.push('alt text: "' + (c.old_alt || '') + '" → "' + c.new_alt + '"');
            if (c.new_title !== null && c.new_title !== undefined) what.push('title: "' + (c.old_title || '') + '" → "' + c.new_title + '"');
            return el('tr', {}, el('td', { class: 'break-all', text: c.image_url }), el('td', { text: what.join('; ') }), el('td', { text: c.applied_at + ' UTC' }),
                el('td', {}, c.undone_at ? el('span', { class: 'badge', text: 'undone' }) : el('button', { class: 'btn btn-secondary btn-sm', text: 'Undo', attrs: { type: 'button' }, data: { action: 'media-undo', id: c.id } })));
        });
        setContent(container, ...(rows.length ? [el('h4', { text: 'Changes made to the site' }), tableOf(['Image', 'What changed', 'When', ''], rows)] : []));
    }

    function renderAnalytics(container, data) {
        const s = data.summary || {};
        const rows = data.keywords.map(k => listItem([
            el('strong', { text: k.keyword }), sampleBadge(k), ...(data.sites && data.sites.length ? [' ', el('span', { class: 'badge', text: k.site || 'No site' })] : []), el('br'),
            el('small', { class: 'text-muted', text: 'Impressions: ' + fmtInt(k.total_impressions) + ' | Clicks: ' + fmtInt(k.total_clicks) })],
            [el('span', { text: 'Pos: ' + (k.avg_position === null ? '-' : Number(k.avg_position).toFixed(1)) })]));
        setContent(container,
            el('p', { class: 'text-muted', text: 'Range ' + data.range.start + ' to ' + data.range.end + ' | ' + fmtInt(s.total_keywords) + ' keywords | ' + fmtInt(s.total_impressions) + ' impressions | ' + fmtInt(s.total_clicks) + ' clicks' }),
            ...(data.sites && data.sites.length ? [el('h4', { text: 'By site' }), tableOf(['Site', 'Keywords', 'Impressions', 'Clicks', 'Avg position'], data.sites.map(r => el('tr', {},
                el('td', {}, Number(r.project_id) > 0 ? el('button', { class: 'btn-link', text: r.site || ('Site ' + r.project_id), attrs: { type: 'button' }, data: { pickSite: r.project_id } }) : el('span', { class: 'text-muted', text: 'Not tied to a site' })),
                el('td', { text: fmtInt(r.keywords) }), el('td', { text: fmtInt(r.impressions) }), el('td', { text: fmtInt(r.clicks) }), el('td', { text: r.avg_position === null || r.avg_position === undefined ? '-' : Number(r.avg_position).toFixed(1) }))))] : []),
            el('h4', { text: data.sites && data.sites.length ? 'Top keywords across all sites' : 'Top Keywords' }),
            el('div', { class: 'list-area' }, ...(rows.length ? rows : [muted('No keyword data yet. Add or import data through the API.')])));
    }

    function render404Logs(container, data, append) {
        if (!data.logs.length && !append) return setContent(container, muted('No entries in the 404 log.'));
        const rows = data.logs.map(l => listItem([
            el('strong', { class: 'break-all', text: l.uri }), sampleBadge(l), el('br'),
            el('small', { class: 'text-muted', text: 'Hits: ' + l.hits + ' | Last: ' + l.last_accessed })], [deleteButton('delete-404', l.id)]));
        if (append) container.append(...rows); else setContent(container, ...rows);
    }

    function renderRedirections(container, rules) {
        if (!rules.length) return setContent(container, el('p', { text: 'No rules yet. A rule sends visitors (and search engines) from an old address to a new one, for example /old-page to /new-page, so a moved or deleted page does not become a dead end.' }), el('p', { class: 'text-muted', text: 'Add one with the form on the left. Pages that visitors could not find show up in the 404 Log, which is a good place to look for rules to add.' }));
        setContent(container, ...rules.map(r => listItem([
            el('strong', { class: 'break-all', text: r.source_url }), ' → ', el('span', { class: 'break-all', text: r.target_url || '(none)' }), sampleBadge(r), el('br'),
            el('small', { class: 'text-muted', text: 'Type: ' + r.redirect_type })], [deleteButton('delete-redirection', r.id)])));
    }

    const smallButton = (label, action, id, cls, off) => el('button', { class: 'btn btn-sm ' + (cls || 'btn-secondary'), text: label, attrs: off ? { type: 'button', disabled: '' } : { type: 'button' }, data: { action, id } });
    // ---- saved views: a person's named sort and filter choices, kept on the server for them (any table or list; the Sites list uses it too)
    const viewCache = {}, viewPicked = {};   // the views a person has fetched, and the one chosen last (the toolbar is redrawn when a view is applied)
    function viewsControl(key, getState, applyState) {
        const wrap = el('span', { class: 'views-ctl' }), sel = el('select', { class: 'views-sel', attrs: { 'aria-label': 'Saved views' } }, el('option', { text: 'Saved views', attrs: { value: '' } })), save = smallButton('Save this view', 'noop', '', 'btn-secondary'), del = smallButton('Delete view', 'noop', '', 'btn-secondary'); del.hidden = true;
        let views = viewCache[key] || [];
        const fill = () => { sel.replaceChildren(el('option', { text: views.length ? 'Saved views' : 'No saved views', attrs: { value: '' } }), ...views.map(v => el('option', { text: v.name, attrs: { value: v.name } }))); const keep = views.find(v => v.name === viewPicked[key]); if (keep) sel.value = keep.name; del.hidden = !keep; };
        const load = async () => { try { views = (await apiRequest('GET', '/views?key=' + encodeURIComponent(key))).views || []; } catch (e) { views = []; } viewCache[key] = views; fill(); };
        sel.addEventListener('change', () => { const v = views.find(x => x.name === sel.value); viewPicked[key] = v ? v.name : ''; del.hidden = !v; if (v) applyState(v.state); });
        save.dataset.action = ''; save.addEventListener('click', async () => { const name = (prompt('Name this view (the sort and filter choices now on screen):') || '').trim(); if (!name) return; try { await apiRequest('POST', '/views', { key, name, state: getState() }); showToast('View saved'); viewPicked[key] = name; await load(); } catch (e) { showToast(e.message, 'error'); } });
        del.dataset.action = ''; del.addEventListener('click', async () => { if (!sel.value || !confirm('Delete the view "' + sel.value + '"?')) return; try { await apiRequest('POST', '/views/delete', { key, name: sel.value }); showToast('View deleted'); viewPicked[key] = ''; await load(); } catch (e) { showToast(e.message, 'error'); } });
        wrap.append(sel, ' ', save, ' ', del); fill(); if (!viewCache[key]) load(); return wrap;
    }


    function renderUsers(container, users, meId) {
        if (!users.length) return setContent(container, muted('No users.'));
        setContent(container, ...users.map(u => {
            const me = u.id === meId;
            const roleSel = el('select', { attrs: { 'aria-label': 'Role of ' + u.username }, data: { change: 'user-role', id: u.id } },
                ...['viewer', 'editor', 'admin'].map(r => { const o = el('option', { text: r, attrs: { value: r } }); if (r === u.role) o.selected = true; return o; }));
            if (me) roleSel.disabled = true;
            return listItem([
                el('strong', { text: u.username }), me ? ' (you) ' : ' ', el('span', { class: 'badge', text: u.role }),
                u.disabled ? el('span', { class: 'badge', text: 'disabled' }) : null, u.mfa ? el('span', { class: 'badge', text: '2-step on' }) : null,
                el('br'), el('small', { class: 'text-muted', text: u.email + ' | created ' + u.created_at })],
                [roleSel, me ? null : smallButton(u.disabled ? 'Enable' : 'Disable', 'user-toggle', u.id),
                 u.mfa && !me ? smallButton('Reset 2-step', 'user-reset-mfa', u.id) : null,
                 me ? null : smallButton('Send reset link', 'user-send-reset', u.id),
                 me ? null : deleteButton('delete-user', u.id)]);
        }));
    }

    // what the person chose to see in the list; kept across reloads, and per browser in localStorage (when it lets us)
    const siteView = (() => { let v = {}; try { v = JSON.parse(localStorage.getItem('sw-site-view') || '{}') || {}; } catch (e) { v = {}; } return Object.assign({ sort: 'name', built: '', plugin: '', status: '', host: '', cf: '', alias: '' }, v); })();
    const siteCache = { sites: [], cf: false };
    const healthState = { data: null };   // /dashboard/health (administrators): what needs attention and what each site runs on
    const healthSite = id => (healthState.data && healthState.data.sites && healthState.data.sites[id]) || null;
    const runsOn = h => h ? [h.host, (h.container && h.container.length) ? (h.container.length === 1 ? h.container[0].name + ' (' + (h.container[0].state || '?') + ')' : h.container.length + ' containers, ' + h.container.filter(c => c.state === 'running').length + ' running') : null, h.on_cloudflare ? 'Cloudflare' + (h.cf_plan ? ' ' + h.cf_plan : '') : null].concat(h.runs || []).filter(Boolean).join(', ') : '';
    /** The Needs attention list (replaces what Quick Actions was for administrators): one line per problem, worst first, for the chosen site or all of them. */
    function renderAttention() {
        const box = document.getElementById('attention-list'), title = document.getElementById('attention-title'); if (!box) return;
        if (!healthState.data) { box.classList.add('hidden'); if (title) title.textContent = 'Quick Actions'; return; }
        const items = (healthState.data.items || []).filter(i => !siteId || i.site_id === siteId); box.classList.remove('hidden'); if (title) title.textContent = 'Needs attention';
        const quiet = healthState.data.silenced || [];
        setContent(box, attentionList(items, !siteId), quiet.length && !siteId ? el('details', { class: 'fold' }, el('summary', { text: 'Silenced (' + quiet.reduce((n, q) => n + q.names.length, 0) + ')' }), ...quiet.flatMap(q => q.names.map(k => el('div', { class: 'list-item' }, el('div', {}, el('strong', { text: k.replace(/^[a-z]+:/, '') }), el('small', { class: 'text-muted', text: ' on ' + q.name })), el('div', { class: 'list-item-actions' }, el('button', { class: 'btn btn-sm btn-secondary', text: 'Alert again', attrs: { type: 'button' }, data: { action: 'health-unsilence', id: q.account_id, names: JSON.stringify([k]) } })))))) : null);
    }
    /** The open problems as a list: a badge, the site (when more than one site is shown), the text and an Open button to the page that fixes it. */
    function attentionList(items, showSite) {
        return items.length ? el('ul', { class: 'attn-list' }, ...items.map(i => el('li', {}, el('span', { class: 'badge ' + (i.level === 'bad' ? 'badge-bad' : ''), text: i.level === 'bad' ? 'urgent' : 'look' }),
            el('span', { class: 'attn-text' }, showSite ? el('strong', { text: i.name + ': ' }) : null, i.text), (i.quiet || []).length ? el('button', { class: 'btn btn-sm btn-secondary', text: 'Silence', attrs: { type: 'button', title: 'Stop listing and alerting about ' + i.quiet.map(k => k.replace(/^[a-z]+:/, '')).join(', ') + '. Something new still shows.' }, data: { action: 'health-silence', id: i.account_id, names: JSON.stringify(i.quiet) } }) : null, el('button', { class: 'btn btn-sm btn-secondary', text: 'Open', attrs: { type: 'button' }, data: { action: 'attention-go', id: i.site_id, go: i.go } })))) : muted('Nothing needs attention in what Sitewright has read. A site with no readings yet is not listed.');
    }
    /** One site's header on the dashboard: where it runs (host, Cloudflare, Workers, Pages, databases) and when that was read. */
    function renderSiteRuns() {
        const box = document.getElementById('site-runs'); if (!box) return; const h = siteId ? healthSite(siteId) : null;
        if (!h) { box.classList.add('hidden'); return; }
        const line = (k, v) => el('p', {}, el('strong', { text: k + ': ' }), v);
        box.classList.remove('hidden'); setContent(box, line('Host', h.host || 'not tied to a hosting account'), line('Cloudflare', h.on_cloudflare ? 'on Cloudflare' + (h.cf_plan ? ' (' + h.cf_plan + ')' : '') : 'not read, or not on Cloudflare'),
            (h.runs || []).length ? line('Runs at Cloudflare', h.runs.join(', ') + ((h.databases || []).length ? ' | databases: ' + h.databases.join(', ') : '')) : null,
            el('small', { class: 'text-muted', text: 'Host read ' + (h.read.host || 'never') + ' | Cloudflare read ' + (h.read.cloudflare || 'never') }));
    }
    const siteBuilt = s => /WordPress/i.test(s.platform || '') ? 'WordPress' : (s.piwigo || /Piwigo/i.test(s.platform || '')) ? 'Piwigo' : (s.discourse || /Discourse/i.test(s.platform || '')) ? 'Discourse' : s.platform ? 'Other' : 'Not read yet';
    const sitePlugin = s => Number(s.sync_enabled) === 1 ? 'WordPress plugin' : s.piwigo_plugin ? 'Piwigo plugin' : 'No plugin';
    const siteAttention = s => !!(s.last_error || s.last_status === 'error');
    const SITE_SORTS = { name: (a, b) => a.name.localeCompare(b.name), newest: (a, b) => String(b.created_at || '').localeCompare(String(a.created_at || '')), sync: (a, b) => String(b.last_sync_at || '').localeCompare(String(a.last_sync_at || '')), alias: (a, b) => Number(b.is_alias || 0) - Number(a.is_alias || 0) || a.name.localeCompare(b.name), attention: (a, b) => Number(siteAttention(b)) - Number(siteAttention(a)) || a.name.localeCompare(b.name) };
    const siteFiltersOn = () => !!(siteView.built || siteView.plugin || siteView.status || siteView.host || siteView.cf || siteView.alias);
    const sitesShown = () => siteCache.sites.filter(s => (!siteView.built || siteBuilt(s) === siteView.built) && (!siteView.plugin || sitePlugin(s) === siteView.plugin) && (!siteView.status || (siteView.status === 'attention') === siteAttention(s)) && (!siteView.host || (s.host_account || '(not tied)') === siteView.host) && (!siteView.cf || (siteView.cf === 'yes') === !!s.on_cloudflare) && (!siteView.alias || (siteView.alias === 'yes') === !!Number(s.is_alias || 0))).sort(SITE_SORTS[siteView.sort] || SITE_SORTS.name);
    function sitesToolbar(shown) {
        const pick = (key, label, opts) => el('label', {}, label + ' ', el('select', { class: 'site-view', attrs: { 'aria-label': label }, data: { change: 'sites-view', key } }, ...(siteView[key] && !opts.some(([v]) => v === String(siteView[key])) ? opts.concat([[String(siteView[key]), String(siteView[key]) + ' (none now)']]) : opts).map(([v, t]) => el('option', { text: t, attrs: Object.assign({ value: v }, String(siteView[key]) === v ? { selected: 'selected' } : {}) }))));
        const uniq = f => [...new Set(siteCache.sites.map(f))].sort();
        return el('div', { class: 'bulk-bar' }, pick('sort', 'Sort', [['name', 'Name'], ['newest', 'Newest first'], ['sync', 'Last sync'], ['attention', 'Needs attention first'], ['alias', 'Aliases first']]), ' ',
            pick('built', 'Built with', [['', 'Any']].concat(uniq(siteBuilt).map(v => [v, v]))), ' ', pick('plugin', 'Plugin', [['', 'Any'], ['WordPress plugin', 'WordPress plugin'], ['Piwigo plugin', 'Piwigo plugin'], ['No plugin', 'No plugin']]), ' ',
            pick('status', 'Status', [['', 'Any'], ['attention', 'Needs attention'], ['ok', 'No problem']]), ' ', pick('host', 'Host', [['', 'Any']].concat(uniq(s => s.host_account || '(not tied)').map(v => [v, v]))), ' ', pick('cf', 'Cloudflare', [['', 'Any'], ['yes', 'On Cloudflare'], ['no', 'Not on Cloudflare']]), ' ', pick('alias', 'Alias', [['', 'Any'], ['yes', 'Aliases only'], ['no', 'Not aliases']]), ' ',
            siteFiltersOn() ? smallButton('Clear filters', 'sites-view-clear', '') : null, ' ', typeof viewsControl === 'function' && siteViews.ctl ? siteViews.ctl() : null, ' ', exportLink('/sites', 'Export all sites (CSV)'), ' ', el('small', { class: 'text-muted', text: shown.length + ' of ' + siteCache.sites.length + ' shown' }));
    }
    const siteViews = { ctl: () => viewsControl('sites', () => Object.assign({}, siteView), v => { Object.assign(siteView, { sort: 'name', built: '', plugin: '', status: '', host: '', cf: '', alias: '' }, v); setSiteView('sort', siteView.sort); }) };
    const setSiteView = (key, value) => { siteView[key] = value; try { localStorage.setItem('sw-site-view', JSON.stringify(siteView)); } catch (x) { /* private window: the choice lasts until the page reloads */ } rerenderSites(); };
    const rerenderSites = () => { const box = siteCache.box || document.getElementById('sites-list'); if (box) { renderSites(box, siteCache.sites, siteCache.cf); try { syncExportLinks(); } catch (e) { /* the page is not set up yet (only in the tests) */ } } };
    /** A site row keeps Setup guide and Sync now in view; the rest (connectors, secrets, Delete) sit behind "More". */
    function rowActions(btns) {
        const keep = b => ['site-profile', 'site-sync'].includes(b.dataset.action), rest = btns.filter(b => !keep(b));
        return btns.filter(keep).concat(rest.length ? [el('details', { class: 'row-more' }, el('summary', { text: 'More' }), el('div', { class: 'row-more-body' }, ...rest))] : []);
    }
    /** One quiet line under a site: the hosting account it is tied to, Cloudflare and its DNS records, scheduled jobs and mailboxes (what Sitewright last read; only what is known is shown). */
    function siteFacts(id) {
        const h = healthSite(id); if (!h) return null;
        const bits = [h.host ? 'Host: ' + h.host : 'Not tied to a hosting account', h.on_cloudflare ? 'Cloudflare' + (h.cf_plan ? ' ' + h.cf_plan : '') + (h.dns_records !== null && h.dns_records !== undefined ? ', ' + h.dns_records + ' DNS records' : '') : null,
            h.cron !== null && h.cron !== undefined ? h.cron + ' scheduled job' + (h.cron === 1 ? '' : 's') : null, h.mailboxes !== null && h.mailboxes !== undefined ? h.mailboxes + ' mailbox' + (h.mailboxes === 1 ? '' : 'es') : null].filter(Boolean);
        return el('div', {}, el('small', { class: 'text-muted', text: bits.join(' | ') }));
    }
    function renderSites(container, sites, cloudflareReady) {
        siteCache.sites = sites; siteCache.cf = cloudflareReady; siteCache.box = container;
        if (!sites.length) return setContent(container, muted('No sites connected yet.'));
        const shown = sitesShown();   // only the matching rows are drawn, so a tick or Select all can never reach a hidden site
        setContent(container, sitesToolbar(shown), shown.length ? bulkBar() : muted('No site matches these choices.'), ...shown.map(s => listItem([
            el('input', { class: 'site-pick', attrs: { type: 'checkbox', value: String(s.id), 'aria-label': 'Select ' + s.name } }), ' ', el('strong', { text: s.name }), ' ', Number(s.is_alias) ? el('span', { class: 'badge', text: 'alias' }) : null, ' ', el('span', { class: 'badge', text: Number(s.sync_enabled) === 0 ? (s.piwigo_plugin ? 'Piwigo plugin: ' + (s.piwigo_plugin.status === 'ok' ? 'working' : s.piwigo_plugin.status || 'waiting') : 'no plugin') : s.last_status }), el('br'),
            el('small', { class: 'text-muted break-all', text: Number(s.sync_enabled) === 0 ? s.base_url + (s.piwigo_plugin ? ' | Sitewright plugin for Piwigo' + (s.piwigo_plugin.version ? ' ' + s.piwigo_plugin.version : '') : ' | analysed and monitored from here, no plugin') + (s.platform ? ' | built with ' + s.platform : '')
                : s.base_url + ' | last sync: ' + (s.last_sync_at || 'never') + (s.plugin_version ? ' | plugin ' + s.plugin_version : '') }),
            Number(s.is_alias) ? el('div', {}, el('small', { class: 'text-muted', text: 'Alias: it only redirects to another site, so only its domain expiry is watched.' })) : siteFacts(s.id),
            s.last_error ? el('div', { class: 'alert alert-error', text: s.last_error }) : null],
            rowActions([smallButton('Setup guide', 'site-profile', s.id, 'btn-primary')].concat(Number(s.sync_enabled) === 0 ? [].concat(s.discourse ? [smallButton('Discourse', 'discourse-open', s.id)] : [], s.piwigo ? [smallButton('Piwigo', 'piwigo-open', s.id)] : [], /WordPress/i.test(s.platform || '') ? [smallButton('Connect plugin', 'site-enable-plugin', s.id)] : []) : [smallButton('Sync now', 'site-sync', s.id), smallButton('New secret', 'site-rotate', s.id)]).concat(s.host_account && s.host_kind !== 'ssh' ? [smallButton('Plugin on host', 'host-plugin', s.id)] : []).concat(cloudflareReady ? [smallButton('Cloudflare', 'cloudflare-open', s.id)] : []).concat([smallButton('Clarity', 'clarity-open', s.id)]).concat([smallButton(Number(s.is_alias) ? 'Not an alias' : 'Mark as alias', 'site-alias', s.id), smallButton('History', 'site-history', s.id), deleteButton('delete-site', s.id)])))));
    }

    const DISCOURSE_STATS = [['topics_count', 'Topics'], ['posts_count', 'Posts'], ['users_count', 'Members'], ['active_users_30_days', 'Active in 30 days'], ['topics_7_days', 'New topics in 7 days'], ['posts_7_days', 'New posts in 7 days'], ['likes_count', 'Likes']];
    /**
     * A site's Discourse forum connection. d = {connected, api_user, state, error, fetched_at, data} from /sites/{id}/discourse; data = {installed, latest, behind, plugins:[{name,version,enabled}],
     * themes_behind:[{name,component,commits_behind}], themes_total, problems:[{priority,message}], stats:{}, title}. The key is never shown; the form only ever sends it.
     */
    /** The Sitewright plugin inside the forum (github.com/ghostinator/sitewright-discourse): optional, and it only answers signed questions. p = DiscoursePlugin::status. */
    function discoursePluginNodes(site, p) {
        const nodes = [el('h5', { text: 'Sitewright plugin in the forum (optional)' })];
        if (!p.paired) nodes.push(muted('Adds what the admin API cannot give: the forum\'s not-found pages on the 404 Log, and "do not index" pages from Site Audit. It is installed in the forum\'s app.yml (see the plugin\'s README on GitHub) and answers only Sitewright\'s signed questions; every feature is a switch in the forum\'s settings, off after install.'));
        else {
            nodes.push(el('p', {}, el('strong', { text: 'Plugin ' + (p.version || 'not read yet') }), p.discourse_version ? el('small', { class: 'text-muted', text: ' in Discourse ' + p.discourse_version }) : null, ' ', el('span', { class: 'badge' + (p.last_status === 'ok' ? ' badge-ok' : p.last_status === 'error' ? ' badge-bad' : ''), text: p.last_status === 'ok' ? 'Working' : p.last_status === 'error' ? 'Problem' : 'Waiting' }),
                p.fetched_at ? el('small', { class: 'text-muted', text: ' checked ' + p.fetched_at + ' UTC' }) : null));
            if (p.last_status === 'error' && p.last_error) nodes.push(el('div', { class: 'alert alert-error', text: p.last_error }));
            nodes.push(el('p', {}, ...[['read', '404 log'], ['noindex', 'do-not-index']].flatMap(([k, l], n) => [n ? ' ' : null, el('span', { class: 'badge' + (p.features && p.features[k] ? ' badge-ok' : ''), text: l + ': ' + (p.features && p.features[k] ? 'on' : 'off') })])));
            nodes.push(muted('These switches are turned on in the forum (Admin, Settings, search "sitewright"), never from here.'));
        }
        nodes.push(el('div', { attrs: { id: 'dp-secret' } }));
        nodes.push(el('p', {}, smallButton(p.paired ? 'New secret' : 'Connect the plugin', 'discourse-plugin-pair', site.id, p.paired ? 'btn-secondary' : 'btn-primary'), ...(p.paired ? [' ', smallButton('Check the plugin now', 'discourse-plugin-check', site.id, 'btn-primary'), ' ', smallButton('Disconnect', 'discourse-plugin-unpair', site.id)] : [])));
        return nodes;
    }
    function renderDiscourse(container, site, d) {
        const nodes = [el('h4', { text: 'Discourse forum: ' + site.name })];
        if (!d.connected) nodes.push(muted('Connect the forum\'s admin API (no plugin to install) and Sitewright reads (a key that may also write unlocks the SEO tools, and nothing is changed unless an administrator presses its button): the Discourse version and whether a newer one exists, plugins, themes and components that are behind, the problems Discourse lists on its admin dashboard, and the public community counts. In Discourse: Admin, API, New API Key, User level "Single User" (an administrator). Scope "Read-only" is enough for reading; to use the SEO tools (settings, robots.txt, permalinks) make the key "Global" or give it write access to those, and connect it again.'));
        else {
            if (d.state === 'error' && d.error) nodes.push(el('div', { class: 'alert alert-error', text: d.error }));
            if (d.data) {
                const x = d.data, behind = Number(x.behind) > 0;
                nodes.push(el('p', {}, el('strong', { text: 'Discourse ' + x.installed }), ' ', el('span', { class: 'badge' + (behind ? ' badge-bad' : ' badge-ok'), text: behind ? x.latest + ' is available (' + x.behind + ' version' + (Number(x.behind) === 1 ? '' : 's') + ' behind)' : x.latest ? 'Up to date' : 'Version check not done yet' }),
                    d.fetched_at ? el('small', { class: 'text-muted', text: ' read ' + d.fetched_at + ' UTC' }) : null));
                if ((x.themes_behind || []).length) nodes.push(el('p', {}, el('strong', { text: 'Behind their source: ' }), (x.themes_behind || []).map(t => t.name + (t.component ? ' (component)' : '') + ', ' + t.commits_behind + ' commit' + (Number(t.commits_behind) === 1 ? '' : 's')).join('; ')));
                const prs = x.problems || [];
                nodes.push(el('h5', { text: 'Problems Discourse reports' }), prs.length ? el('ul', {}, ...prs.map(p => el('li', {}, el('span', { class: 'badge' + (p.priority === 'high' ? ' badge-bad' : ''), text: p.priority === 'high' ? 'high' : 'low' }), ' ', p.message))) : muted('None.'));
                const rows = DISCOURSE_STATS.filter(([k]) => x.stats && x.stats[k] !== undefined).map(([k, l]) => el('tr', {}, el('th', { text: l, attrs: { scope: 'row' } }), el('td', { text: fmtInt(x.stats[k]) })));
                if (rows.length) nodes.push(el('h5', { text: 'Community' }), el('div', { class: 'table-wrap' }, el('table', { class: 'data-table' }, el('tbody', {}, ...rows))));
                const on = (x.plugins || []).filter(p => p.enabled).length;
                if ((x.plugins || []).length) nodes.push(muted(on + ' of ' + x.plugins.length + ' plugins enabled: ' + x.plugins.filter(p => p.enabled).map(p => p.name + (p.version ? ' ' + p.version : '')).join(', ')));
            } else nodes.push(muted(d.state === 'unknown' ? 'Reading the forum…' : 'Nothing read yet.'));
            nodes.push(el('p', {}, smallButton('Check now', 'discourse-check', site.id, 'btn-primary'), ' ', smallButton('Disconnect', 'discourse-disconnect', site.id)));
        }
        const form = el('form', { class: 'form', attrs: { id: 'discourse-form', autocomplete: 'off' }, data: { id: site.id } },
            el('div', { class: 'form-row' }, el('label', { text: 'Discourse user name ', attrs: { for: 'discourse-user' } }, el('input', { attrs: { id: 'discourse-user', required: 'required', maxlength: '60' } })),
                el('label', { text: 'API key ', attrs: { for: 'discourse-key' } }, el('input', { attrs: { id: 'discourse-key', type: 'password', required: 'required', maxlength: '128', autocomplete: 'new-password' } }))),
            muted('The key is stored encrypted and never shown again. Saving it replaces any key stored before.'), el('button', { class: 'btn btn-primary', text: d.connected ? 'Replace the key' : 'Connect', attrs: { type: 'submit' } }));
        if (d.connected && d.api_user) form.querySelector('#discourse-user').value = d.api_user;
        if (d.connected) nodes.push(...discoursePluginNodes(site, d.plugin || { paired: false, features: {} }));
        if (d.connected) nodes.push(el('div', { attrs: { id: 'dt-settings' } }), el('div', { attrs: { id: 'dt-changes' } }), muted('Permalinks are on Redirect Rules, what members search for is on Search Opportunities, and robots.txt has its own page for every site.'));
        nodes.push(el('details', {}, el('summary', { text: d.connected ? 'Change the key' : 'Connect' }), form));
        if (!d.connected) form.parentNode.setAttribute('open', 'open');
        setContent(container, ...nodes); addClose(container);
    }

    // ------------------------------------------------------------------ Robots.txt manager (every site)
    /** d = RobotsManager::view. The choices on one side; the file Sitewright would write beside the site's live file on the other. */
    function renderRobots(container, site, d, cf) {
        const o = d.options || {}, lines = v => (v || []).join('\n');
        const ta = (id, rows, value, ph) => { const t = el('textarea', { attrs: { id, rows: String(rows), maxlength: '10000', spellcheck: 'false', placeholder: ph || '' } }); t.value = value; return t; };
        const radio = (name, value, label, on) => { const r = el('input', { attrs: { type: 'radio', name, value } }); if (on) r.checked = true; return el('label', { class: 'rb-opt' }, r, ' ' + label); };
        const check = (id, label, on) => { const c = el('input', { attrs: { type: 'checkbox', id } }); c.checked = !!on; return el('label', { class: 'rb-opt' }, c, ' ' + label); };
        const delay = el('input', { attrs: { id: 'rb-delay', type: 'number', min: '0', max: '30', 'aria-label': 'Crawl delay in seconds' } }); delay.value = String(o.crawl_delay || 0);
        const pd = d.platform_defaults || { block: [], allow: [] };
        const settingCards = [
            el('div', { class: 'card' }, el('h4', { text: 'Basics' + (d.platform ? ' (' + d.platform + ')' : '') }), el('div', { class: 'rb-field' }, el('strong', { text: 'How the file is made' }), radio('rb-mode', 'full', 'Write the whole file', o.mode !== 'block'), radio('rb-mode', 'block', 'Keep the site\'s file and manage one block in it (a forum keeps Discourse\'s own rules)', o.mode === 'block')), el('div', { class: 'rb-field' }, check('rb-platform', 'Keep crawlers out of the ' + (d.platform || 'site') + '\'s admin and system areas' + ((pd.block || []).length ? ' (' + pd.block.join(', ') + ')' : ''), o.platform_rules))),
            el('div', { class: 'card' }, el('h4', { text: 'Pages to keep out or let in' }), el('div', { class: 'rb-field' }, el('label', { text: 'Also keep crawlers out of (one path per line; * is anything)', attrs: { for: 'rb-block' } }), ta('rb-block', 4, lines(o.block_paths), '/*?lang=*\n/search/')), el('div', { class: 'rb-field' }, el('label', { text: 'But let them into (one path per line)', attrs: { for: 'rb-allow' } }), ta('rb-allow', 3, lines(o.allow_paths), '/wp-admin/admin-ajax.php'))),
            el('div', { class: 'card' }, el('h4', { text: 'AI crawlers and other bots' }), el('div', { class: 'rb-field' }, el('strong', { text: 'AI crawlers' }), radio('rb-ai', 'allow', 'Let them read the site', o.ai !== 'block'), radio('rb-ai', 'block', 'Turn them away', o.ai === 'block'), el('label', { text: 'The AI crawlers to turn away', attrs: { for: 'rb-agents' } }), ta('rb-agents', 3, (o.ai_agents || []).join(', '))), el('div', { class: 'rb-field' }, el('label', { text: 'Other crawlers to turn away completely (names, separated by commas)', attrs: { for: 'rb-bots' } }), ta('rb-bots', 2, (o.block_agents || []).join(', '), 'AhrefsBot, SemrushBot, MJ12bot'))),
            el('div', { class: 'card' }, el('h4', { text: 'Sitemaps' }), el('div', { class: 'rb-field' }, check('rb-auto-sm', 'Name the sitemaps Sitewright knows about', o.auto_sitemaps), el('label', { text: 'More sitemap addresses (one per line)', attrs: { for: 'rb-sitemaps' } }), ta('rb-sitemaps', 2, lines(o.sitemaps), 'https://example.com/sitemap.xml'), (d.sitemaps || []).length ? muted('Named now: ' + d.sitemaps.join(', ')) : null, (d.sitemap_advice || []).length ? el('ul', { class: 'rb-advice' }, ...d.sitemap_advice.map(a => el('li', {}, el('strong', { text: ({ add: 'Add ', remove: 'Remove ', check: 'Check ' })[a.action] }), a.url ? el('code', { text: a.url }) : null, ' ', a.why, ' ', a.url && a.action !== 'check' ? el('button', { class: 'btn btn-sm btn-secondary', text: a.action === 'add' ? 'Add this' : 'Remove from my list', attrs: { type: 'button' }, data: { action: 'robots-sm', id: site.id, op: a.action, url: a.url } }) : null))) : null)),
            el('div', { class: 'card' }, el('h4', { text: 'Crawl speed and extra lines' }), el('div', { class: 'rb-field' }, el('label', { text: 'Ask crawlers to wait this many seconds between requests (0 = no request; Google ignores it)', attrs: { for: 'rb-delay' } }), delay), el('div', { class: 'rb-field' }, el('label', { text: 'Extra lines, added as they are', attrs: { for: 'rb-extra' } }), ta('rb-extra', 3, o.extra || '')))];
        const gen = el('textarea', { class: 'rb-pre', attrs: { id: 'rb-result', rows: '16', readonly: 'readonly', spellcheck: 'false' } }); gen.value = d.result || '';
        const live = el('textarea', { class: 'rb-pre', attrs: { id: 'rb-live', rows: '12', readonly: 'readonly', spellcheck: 'false' } }); live.value = d.live === null || d.live === undefined ? '' : d.live;
        const state = d.live_at ? (d.live === null ? el('span', { class: 'badge badge-bad', text: 'The site answered HTTP ' + (d.live_status || 'nothing') }) : el('span', { class: 'badge' + (d.in_sync ? ' badge-ok' : ''), text: d.in_sync ? 'Matches what Sitewright would write' : 'Different from what Sitewright would write' })) : el('span', { class: 'badge', text: 'Not read yet' });
        const preview = el('div', { class: 'card' }, el('h4', { text: 'The file Sitewright would write' }), d.blocks_everything ? el('div', { class: 'alert alert-error', text: 'This tells every crawler to stay away from the whole site, which removes it from search.' }) : null, gen,
            el('p', {}, smallButton('Copy', 'robots-copy', site.id), ' ', smallButton('Download robots.txt', 'robots-download', site.id), ' ', ...(d.can_apply || []).flatMap((m, i) => [profileButton(m === 'hosting' ? 'Publish through hosting' : 'Apply to the ' + (m === 'discourse' ? 'forum' : 'site'), 'robots-apply', site.id, m, i === 0 ? 'btn-primary' : 'btn-secondary'), ' ']), d.applied ? smallButton('Remove Sitewright\'s robots.txt', 'robots-revert', site.id) : null),
            (d.can_apply || []).includes('hosting') ? muted('Publishing through hosting writes robots.txt into the site\'s folder on its host (through the account on the Hosting page); the old file is kept in the log and "Remove" puts it back.') : (d.can_apply || []).length ? muted(d.can_apply[0] === 'discourse' ? 'Applying changes the forum through its admin API (needs a key that may write); it is logged and can be undone from the forum\'s settings panel on the Sites page.' : 'Applying sends the text to the site through the Sitewright plugin (the site owner ticked this in the plugin settings); it is logged, and "Remove" brings the site\'s own robots.txt back.') : muted(d.apply_hint || 'Sitewright cannot change this site\'s file yet: download it and put it in the site\'s root folder as robots.txt (or paste it where the site keeps it).'),
            );
        const liveCard = el('div', { class: 'card' }, el('h4', { text: 'The site\'s live robots.txt' }), el('p', {}, state, ' ', d.live_at ? el('small', { class: 'text-muted', text: 'Read ' + d.live_at + ' UTC' }) : null), live, el('p', {}, smallButton('Read it now', 'robots-read', site.id)));
        const filesCard = (d.can_apply || []).includes('hosting') ? el('div', { class: 'card' }, el('h4', { text: 'Other files on the host' }), el('p', {}, 'In the site\'s folder: ', smallButton('llms.txt (a short guide for AI assistants)', 'hf-open', 'llms'), ' ', smallButton('security.txt (who to contact about a security problem)', 'hf-open', 'security')), el('div', { attrs: { id: 'hf-edit' } })) : el('div', { class: 'hidden', attrs: { id: 'hf-edit' } });
        const cfCard2 = cf ? foldCard(el('div', { class: 'card' }, el('h4', { text: 'AI crawlers at Cloudflare' }), ...(cf.fetched_at ? aiSettings(site, cf) : [muted('Nothing has been read from Cloudflare for this site yet.'), el('p', {}, smallButton('Read Cloudflare now', 'cloudflare-refresh', site.id, 'btn-primary'))])), false) : null;
        window.__rbCf = d.cloudflare || {}; const cfn = (d.cloudflare && d.cloudflare.notes) || [];
        setContent(container, el('div', {}, ...cfn.map(n => el('div', { class: 'alert alert-warn' }, n.text, ' ', n.fix ? smallButton(n.label, 'robots-cf', site.id, 'btn-primary') : null)), d.cloudflare && d.cloudflare.error ? muted('Cloudflare settings not read: ' + d.cloudflare.error) : null,
            el('div', { class: 'rb-cards' }, ...settingCards, el('div', { class: 'card' }, el('h4', { text: 'Save' }), muted('Saving updates the file below. Nothing is written to the site until you press Publish or Apply on it.'), el('p', {}, smallButton('Save the choices', 'robots-save', site.id, 'btn-primary')))),
            el('div', { class: 'rb-cards rb-out' }, preview, liveCard, filesCard), cfCard2));
    }
    // ---- the central Cloudflare page: the saved copy of everything read from the site's zone
    const cfVal = v => v === null || v === undefined ? '-' : (typeof v === 'object' ? JSON.stringify(v) : String(v)).slice(0, 160);
    const cfTable = (head, rows) => el('div', { class: 'table-wrap cf-wrap' }, el('table', { class: 'table' }, el('thead', {}, el('tr', {}, ...head.map(h => el('th', { text: h })))), el('tbody', {}, ...rows.map(r => el('tr', {}, ...r.map(c => (c instanceof Node ? el('td', {}, c) : el('td', { text: cfVal(c) }))))))));
    const cfCard = (title, area, ...body) => el('div', { class: 'card' + (title === 'Zone' || title.startsWith('DNS') || title.startsWith('Rules') ? ' cf-full' : '') }, el('h4', { text: title }), area && area.error ? el('div', { class: 'alert alert-warn', text: 'Not read: ' + area.error }) : null, ...body);
    /** A card whose first child is its h4 becomes a folded section: the h4 text (plus an optional status badge) is the summary. Anything else is left alone. */
    function foldCard(c, open, badge) {
        const h = c.firstElementChild; if (!h || h.tagName !== 'H4') return c;
        const d = el('details', { class: c.className.replace(/\bcard\b/, '').trim() + ' fold card' }, el('summary', {}, h.textContent, badge ? ' ' : null, badge || null), ...[...c.childNodes].slice(1));
        if (open) d.open = true; return d;
    }
    const DNS_TYPES = ['A', 'AAAA', 'CNAME', 'TXT', 'MX'], dnsCtx = { site: 0, recs: {}, id: '' };
    const dnsFields = () => { const g = k => document.getElementById('cfd-' + k); return { type: g('type').value, name: g('name').value.trim(), content: g('content').value, priority: g('prio').value === '' ? null : Number(g('prio').value), ttl: Number(g('ttl').value || 1), proxied: g('proxied').checked, comment: g('comment').value }; };
    function renderDnsForm(rec) {
        const h = document.getElementById('cfd-editor'); if (!h) return; dnsCtx.id = rec ? rec.id : '';
        const fld = (label, node) => el('label', {}, el('span', { text: label }), node), inp = (k, v, extra) => el('input', { attrs: Object.assign({ id: 'cfd-' + k, value: v === null || v === undefined ? '' : String(v), maxlength: '2048' }, extra || {}) });
        const type = el('select', { attrs: { id: 'cfd-type', 'aria-label': 'Type' } }, ...DNS_TYPES.map(t => el('option', { text: t, attrs: Object.assign({ value: t }, rec && rec.type === t ? { selected: 'selected' } : {}) })));
        if (rec) type.disabled = true;
        const proxied = el('input', { attrs: Object.assign({ id: 'cfd-proxied', type: 'checkbox' }, rec && rec.proxied ? { checked: 'checked' } : {}) });
        setContent(h, el('div', { class: 'cfd-box' }, el('h5', { text: rec ? 'Change this record' : 'Add a record' }),
            el('div', { class: 'cfd-form' }, fld('Type', type), fld('Name (@ is the bare domain)', inp('name', rec ? rec.name : '')), el('div', { class: 'cfd-wide' }, fld('Content', inp('content', rec ? rec.content : ''))),
                fld('Priority (mail only)', inp('prio', rec ? rec.priority : '', { type: 'number', min: '0', max: '65535' })), fld('Time to live (1 is automatic)', inp('ttl', rec ? rec.ttl : 1, { type: 'number', min: '1', max: '86400' })), fld('Comment', inp('comment', rec ? rec.comment : '', { maxlength: '100' })),
                el('label', { class: 'cfd-check' }, proxied, el('span', { text: 'Proxied by Cloudflare (A, AAAA, CNAME)' }))),
            el('p', {}, smallButton('Preview', 'cfdns-preview', dnsCtx.site), ' ', smallButton('Save to DNS', 'cfdns-save', dnsCtx.site, 'btn-primary'), ' ', el('button', { class: 'btn btn-sm btn-secondary', text: 'Cancel', attrs: { type: 'button' }, data: { action: 'cfdns-cancel' } })), el('div', { attrs: { id: 'cfd-out' } })));
    }
    const dnsShow = (r, saved) => { const o = document.getElementById('cfd-out'); if (!o) return; const f = x => x ? x.type + ' ' + x.name + ' ' + (x.priority !== null && x.priority !== undefined ? x.priority + ' ' : '') + x.content + (x.proxied === null || x.proxied === undefined ? '' : x.proxied ? ' (proxied)' : ' (not proxied)') + ', TTL ' + (x.ttl === 1 ? 'auto' : x.ttl) : '(none)';
        setContent(o, el('p', { class: 'text-muted', text: saved ? 'Done.' : (r.action === 'delete' ? 'This would be deleted:' : 'The record would be:') }), r.action === 'delete' ? null : el('pre', { class: 'rb-pre', text: f(r.after) }), r.before ? muted('It was: ' + f(r.before)) : null, ...(r.warnings || []).map(w => el('div', { class: 'alert alert-warn', text: w }))); };
    async function dnsSend(action, preview, extra) {
        const o = document.getElementById('cfd-out') || document.getElementById('cfd-editor'); const old = dnsCtx.recs[dnsCtx.id];
        const body = Object.assign(action === 'delete' ? {} : dnsFields(), { action, preview, id: dnsCtx.id || undefined, expect: old ? { type: old.type, name: old.name, content: old.content, ttl: old.ttl, proxied: old.proxied, priority: old.priority, comment: old.comment } : undefined }, extra || {});
        try { const r = await apiRequest('POST', '/sites/' + encodeURIComponent(dnsCtx.site) + '/cloudflare/dns', body); if (preview) dnsShow(r, false); else { showToast(r.message || 'Saved'); loadCloudflareConsole(); } }
        catch (e) { setContent(o, el('div', { class: 'alert alert-error', text: e.message })); }
    }
    const ssCtx = { site: 0, cat: {}, vals: {}, id: '' };
    function ssForm(id) {
        const box = document.getElementById(id.startsWith('bot:') ? 'cfa-box' : 'cfs-box'), c = ssCtx.cat[id]; if (!box || !c) return; ['cfs-box', 'cfa-box'].forEach(b => { const o = document.getElementById(b); if (o && o !== box) setContent(o); }); ssCtx.id = id; const cur = String(ssCtx.vals[id]);
        const sel = el('select', { attrs: { id: 'cfs-value' } }, ...c.options.map(([v, t]) => el('option', { text: t, attrs: Object.assign({ value: String(v) }, String(v) === cur ? { selected: 'selected' } : {}) })));
        setContent(box, el('div', { class: 'cfd-box' }, el('p', {}, el('strong', { text: c.label }), ' ', muted(c.why)), el('p', {}, sel),
            el('p', {}, smallButton('Preview', 'cfs-preview', id), ' ', smallButton('Save to Cloudflare', 'cfs-save', id, 'btn-primary'), ' ', smallButton('Cancel', 'cfs-cancel', id)), el('div', { attrs: { id: 'cfs-out' } })));
        box.scrollIntoView({ block: 'nearest' });
    }
    async function ssSend(preview) {
        const o = document.getElementById('cfs-out'), v = document.getElementById('cfs-value'); if (!o || !v) return;
        try {
            const r = await apiRequest('POST', '/sites/' + encodeURIComponent(ssCtx.site) + '/cloudflare/setting', { setting: ssCtx.id, value: v.value, preview, expect: ssCtx.vals[ssCtx.id] });
            if (!preview) { showToast(r.message || 'Saved'); loadRobots(); return; }
            setContent(o, el('p', { class: 'text-muted', text: 'It would change from ' + cfVal(r.before) + ' to ' + cfVal(r.after) + '.' }), ...(r.warnings || []).map(w => el('div', { class: 'alert alert-warn', text: w })));
        } catch (e) { setContent(o, el('div', { class: 'alert alert-error', text: e.message })); }
    }
    /** r = the find answer: websites on the account that are not sites yet, ticked when they look ready and are not subdomains. */
    function renderFoundSites(box, accountId, r) {
        const u = r.unlisted || []; if (!u.length) { setContent(box); return; }
        setContent(box, el('div', { class: 'cfd-box' }, el('p', {}, el('strong', { text: u.length + ' website folder' + (u.length === 1 ? '' : 's') + ' on this account ' + (u.length === 1 ? 'is' : 'are') + ' not sites in Sitewright yet' }), r.capped ? ' (only the first 40 were looked at)' : ''),
            ...u.map((x, i) => el('p', {}, el('label', {}, el('input', { attrs: Object.assign({ type: 'checkbox', value: x.domain, id: 'hst-add-' + accountId + '-' + i }, x.ready && !x.sub ? { checked: 'checked' } : {}) }), ' ', el('strong', { text: x.domain }), ' ', el('small', { class: 'text-muted', text: x.kind + (x.zone ? ', on Cloudflare' : '') + (x.sub ? ', a subdomain' : '') + '. ' + x.note })))),
            el('p', {}, smallButton('Add the ticked sites', 'hosting-add-found', accountId, 'btn-primary'), ' ', muted('Added as sites without the plugin and tied to this account when their address points at this host; the rest are tied by "Find my sites here" once Cloudflare has been read.'))));
    }
    // ------------------------------------------------------------------ hosting accounts
    const pluginInfo = { data: null };   // the plugin download links from the server, once asked
    const hostCtx = { accounts: [], sites: [], found: {} };
    const hostLabel = (text, input) => el('label', { class: 'cfd-wide' }, el('span', { text }), input);
    /** Read-only text with a Copy button; copies exactly the plain text, no formatting. Use for anything the owner must run or paste elsewhere. */
    function copyBox(text, label) {
        const ta = el('textarea', { class: 'rb-pre', attrs: { rows: String(Math.min(6, Math.max(1, Math.ceil(text.length / 70)))), readonly: 'readonly', spellcheck: 'false', 'aria-label': label || 'Text to copy' } }); ta.value = text;
        return el('div', { class: 'copy-box' }, ta, el('p', {}, smallButton('Copy', 'copy-text', '', 'btn-secondary')));
    }
    /** Optional, per server: let Sitewright install certificates here through a second key that can run only the certificate script. */
    function certKeyCard(a) {
        const raw = 'https://raw.githubusercontent.com/ghostinator/Sitewright/main/deploy/ssh-host/', u = 'sitewright-cert', home = '/home/' + u + '/.ssh', file = home + '/authorized_keys';
        const install = 'd=$(mktemp -d) && curl -fsSL -o "$d/sitewright-cert" ' + raw + 'sitewright-cert && curl -fsSL -o "$d/sudoers" ' + raw + "sitewright-cert.sudoers && head -n1 \"$d/sitewright-cert\" | grep -q '^#!/bin/sh' && sudo visudo -cf \"$d/sudoers\" && sudo install -m 755 -o root -g root \"$d/sitewright-cert\" /usr/local/sbin/sitewright-cert && sudo install -m 440 -o root -g root \"$d/sudoers\" /etc/sudoers.d/sitewright-cert && sudo install -d -m 755 -o root -g root /etc/sitewright-cert/targets; rm -rf \"$d\"";
        const nodes = [muted('Sitewright can install this server\'s certificates itself. It uses a second key that can run only one script, as root, which writes a certificate into folders you list and reloads the service you name. It cannot do anything else. One-time setup per server; docs/SSH_HOSTS.md has the details.'),
            el('p', {}, el('strong', { text: 'Step 1. ' }), 'Install the script and its one sudo rule (it checks the rule before installing it):'), copyBox(install, 'Install the certificate script'),
            el('p', {}, el('strong', { text: 'Step 2. ' }), 'Nothing to write. On the Certificates page, press "Find where it goes on this server": Sitewright asks the server which nginx sites and Docker containers keep a certificate, and sets up the ones you tick. (Only an unusual layout needs a target file by hand: docs/SSH_HOSTS.md.)'),
            el('p', {}, el('strong', { text: 'Step 3. ' }), smallButton(a.cert_line ? 'Make a new certificate key' : 'Make the certificate key', 'ssh-cert-key', a.id, 'btn-secondary'), ' then run the command it shows on the server.'),
            el('p', {}, el('strong', { text: 'Step 4. ' }), smallButton('Check the certificate key', 'ssh-cert-check', a.id, a.cert_line ? 'btn-primary' : 'btn-secondary'), ' ', a.cert_check_at ? el('span', { class: 'badge ' + (a.cert_check_ok ? 'badge-ok' : 'badge-bad'), text: a.cert_check_ok ? 'working' : 'not working' }) : el('span', { class: 'badge', text: a.cert_line ? 'not checked yet' : 'no key yet' }), ' ',
                el('small', { class: 'text-muted', text: a.cert_check_at ? a.cert_check_note + ' (checked ' + a.cert_check_at + ' UTC)' : 'Reading the server (the other button on this card) does not use this key, so it cannot tell you. This does.' }))];
        if (a.cert_line) nodes.push(copyBox('id -u ' + u + " >/dev/null 2>&1 || sudo adduser --disabled-password --gecos '' " + u + ' && sudo install -d -m 700 -o ' + u + ' -g ' + u + ' ' + home + " && echo '" + a.cert_line + "' | sudo tee " + file + ' >/dev/null && sudo chown ' + u + ':' + u + ' ' + file + ' && sudo chmod 600 ' + file, 'Command to add the certificate key'));
        return el('details', { class: 'fold' }, el('summary', { text: 'Let Sitewright install certificates on this server' + (a.cert_line ? (a.cert_check_at ? (a.cert_check_ok ? ' (working)' : ' (not working)') : ' (key made, not checked)') : '') }), ...nodes);
    }
    /** An SSH server's part of its account card: the key line to add (until the host key is confirmed), the host key check, and what the wrapper last reported. */
    function sshCard(a) {
        const nodes = [el('p', { class: 'text-muted', text: 'SSH over Tailscale at ' + a.username + '@' + a.host + ':' + a.port + '. Read only: the key can run only the two words facts and containers.' })];
        const home = '/home/' + a.username + '/.ssh', file = home + '/authorized_keys', line = a.ssh_line || '';
        if (line) {
            const cmd = 'id -u ' + a.username + " >/dev/null 2>&1 || sudo adduser --disabled-password --gecos '' " + a.username + ' && sudo install -d -m 700 -o ' + a.username + ' -g ' + a.username + ' ' + home + ' && sudo touch ' + file + " && sudo sed -i '\\#sitewright-ro#d' " + file + " && echo '" + line + "' | sudo tee -a " + file + ' >/dev/null && sudo chown ' + a.username + ':' + a.username + ' ' + file + ' && sudo chmod 600 ' + file + ' && ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub';
            nodes.push(el('p', {}, el('strong', { text: 'Step 1. ' }), 'On the server, paste this one command into the terminal and press Enter. It replaces any old Sitewright key line, adds this one, and prints the server\'s host key as its last line. (The key line inside it is not a command by itself.)'), copyBox(cmd, 'Command to add the key'));
        }
        if (!a.ssh_pinned) {
            nodes.push(el('p', {}, el('strong', { text: 'Step 2. ' }), 'Paste that last line here. Sitewright checks it against the key the server really presents and pins it if they are the same.'),
                el('div', { class: 'cfd-form' }, hostLabel('Line printed by the server', el('input', { attrs: { id: 'ssh-paste-' + a.id, placeholder: '256 SHA256:… root@… (ED25519)', autocomplete: 'off', spellcheck: 'false', maxlength: '300' } }))),
                el('p', {}, smallButton('Check and pin', 'ssh-pin-paste', a.id, 'btn-primary'), ' ', smallButton('Just show me the key the server presents', 'ssh-scan', a.id, 'btn-secondary')), el('div', { attrs: { id: 'ssh-fp-' + a.id } }));
        } else nodes.push(el('p', {}, el('span', { class: 'badge badge-ok', text: 'Host key pinned' }), ' ', smallButton('Make a new key', 'ssh-renew', a.id, 'btn-secondary'), ' ', muted('Use it if Test connection says permission denied: it makes a new key and a new command that removes the old line.')));
        const f = a.ssh_facts;
        if (f) {
            nodes.push(el('p', {}, el('strong', { text: f.os || 'Server' }), ' ', muted('up ' + f.uptime_days + ' days, load ' + (f.load || []).join(' ') + (f.memory ? ', memory ' + f.memory.used_percent + '% of ' + f.memory.total_mb + ' MB' : '') + (f.reboot ? ', restart needed' : '') + ' (read ' + a.ssh_facts_at + ' UTC)')),
                (f.disks || []).length ? cfTable(['Disk', 'Used'], f.disks.map(d => [d.mount, d.percent + '%'])) : null,
                (f.containers || []).length ? cfTable(['Container', 'Image', 'State'], f.containers.map(c => [c.name, c.image, c.status || c.state])) : muted('No containers listed.'));
        }
        return el('div', {}, ...nodes);
    }
    function renderHostForm(box, a, kind) {
        kind = a ? a.kind : (kind || 'cpanel'); const mcp = kind === 'mcp', sp = kind === 'spaceship';
        if (kind === 'ssh' && !a) {
            const g = (id, v, ph) => hostLabel(id === 'hst-name' ? 'Name' : id === 'hst-host' ? 'Tailscale address' : id === 'hst-port' ? 'Port' : 'User on the server', el('input', { attrs: { id, value: v, placeholder: ph || '', maxlength: '100', autocomplete: 'off' } }));
            setContent(box, el('div', { class: 'cfd-box' }, el('h4', { text: 'Add a server of your own (SSH over Tailscale)' }), el('p', {}, smallButton('cPanel API token', 'hosting-add', 'cpanel', 'btn-secondary'), ' ', smallButton('My own server (SSH over Tailscale)', 'hosting-add', 'ssh', 'btn-primary')),
                el('div', { class: 'cfd-form', attrs: { 'data-kind': 'ssh' } }, g('hst-name', '', 'e.g. Mail server'), g('hst-host', '', '100.x.y.z'), g('hst-port', '22'), g('hst-user', 'sitewright')),
                muted('Sitewright makes a key for this server and shows one line to add to its authorized_keys. That key can only run the read-only wrapper (facts and containers), only from this Sitewright server. Only Tailscale addresses are accepted. Prepare the server first: docs/SSH_HOSTS.md.'),
                el('p', {}, smallButton('Add server', 'hosting-save-ssh', '', 'btn-primary'), ' ', smallButton('Cancel', 'hosting-cancel', ''))));
            box.dataset.kind = 'ssh'; return;
        }
        const f = (id, v, type, ph) => el('input', { attrs: { id, type: type || 'text', value: v || '', placeholder: ph || '', autocomplete: type === 'password' ? 'new-password' : 'off', maxlength: type === 'password' ? '4000' : '250' } });
        setContent(box, el('div', { class: 'cfd-box' }, el('h4', { text: a ? 'Edit ' + a.name : (mcp ? 'Add a Spaceship (MCP) account' : 'Add a cPanel account') }),
            a ? null : el('p', {}, smallButton('cPanel API token', 'hosting-add', 'cpanel', kind === 'cpanel' ? 'btn-primary' : 'btn-secondary'), ' ', smallButton('My own server (SSH over Tailscale)', 'hosting-add', 'ssh', kind === 'ssh' ? 'btn-primary' : 'btn-secondary'), ' ', smallButton('Spaceship cPanel access token', 'hosting-add', 'spaceship', sp ? 'btn-primary' : 'btn-secondary')),
            el('div', { class: 'cfd-form', attrs: { 'data-kind': kind } }, hostLabel('Name', f('hst-name', a && a.name, 'text', 'e.g. Main hosting')),
                mcp ? hostLabel('MCP server address', f('hst-endpoint', a && a.endpoint, 'text', 'https://… (from the AI agent setup instructions)')) : sp ? null : hostLabel('Host', f('hst-host', a && a.host, 'text', 'server.example')),
                (mcp || sp) ? null : hostLabel('cPanel user', f('hst-user', a && a.username)),
                hostLabel(a ? 'Token (leave empty to keep it)' : (mcp ? 'Access token' : 'API token'), f('hst-token', '', 'password'))),
            el('p', { class: 'text-muted', text: sp ? 'In the Spaceship hosting manager, open Manage, then Access, and generate a token under cPanel access. Sitewright signs in to cPanel with it the way Spaceship\'s own cPanel access page does, then uses cPanel\'s API. The token expires on the date you choose; Sitewright keeps it encrypted.' : mcp ? 'In the Spaceship hosting manager, open Manage, then Access: copy the server address from "AI Agent setup instructions" and generate an access token. The token has the same power as your account and expires; Sitewright keeps it encrypted.' : 'Create the token in cPanel under Manage API Tokens. Sitewright only reads from the host in this version, and keeps the token encrypted.' }),
            el('p', {}, smallButton('Save', 'hosting-save', a ? a.id : '', 'btn-primary'), ' ', smallButton('Cancel', 'hosting-cancel', ''))));
        box.dataset.kind = kind;
    }
    function renderHosting(box, accounts, sites) {
        hostCtx.accounts = accounts; hostCtx.sites = sites;
        const cards = accounts.map(a => {
            const free = sites.filter(s => !accounts.some(x => (x.sites || []).some(y => y.id === s.id)));
            const tie = el('select', { attrs: { id: 'hst-tie-' + a.id } }, el('option', { text: 'Tie a site to this account…', attrs: { value: '' } }), ...free.map(s => el('option', { text: s.name, attrs: { value: String(s.id) } })));
            return foldCard(el('div', { class: 'card' }, el('h4', { text: a.name }), el('p', { class: 'text-muted', text: a.kind === 'mcp' ? 'Spaceship MCP at ' + a.host + ' (old kind: it does not take the cPanel access token; delete it and add a Spaceship account instead)' : a.kind === 'spaceship' ? 'Spaceship cPanel access' : a.username + ' at ' + a.host + ':' + a.port }),
                a.kind === 'ssh' ? sshCard(a) : el('p', { class: 'text-muted', text: 'Stored token: ' + (a.token_hint || 'none') }),
                a.last_test_at ? el('p', {}, el('span', { class: 'badge ' + (Number(a.last_test_ok) === 1 ? 'badge-ok' : 'badge-bad'), text: Number(a.last_test_ok) === 1 ? 'Connected' : 'Not working' }), ' ', muted(a.last_test_note + ' (' + a.last_test_at + ' UTC)')) : muted('Not tested yet.'),
                el('p', {}, smallButton('Test connection', 'hosting-test', a.id, 'btn-primary'), ' ', ['mcp', 'ssh'].includes(a.kind) ? '' : smallButton('Find my sites here', 'hosting-find', a.id), (['mcp', 'ssh'].includes(a.kind) ? '' : ' '), a.kind === 'ssh' ? '' : smallButton('Edit', 'hosting-edit', a.id), ' ', smallButton('Delete', 'hosting-delete', a.id)), el('div', { attrs: { id: 'hst-found-' + a.id } }),
                (a.tools || []).length ? el('details', {}, el('summary', { text: 'What this host offers (' + a.tools.length + ' tools)' }), ...a.tools.map(t => el('p', {}, el('strong', { text: t.name }), ' ', muted(t.description)))) : null,
                Object.keys(a.domains || {}).length ? el('details', {}, el('summary', { text: 'Domains on this account (' + Object.keys(a.domains).length + ', read ' + a.domains_at + ' UTC)' }), ...Object.entries(a.domains).map(([d, r]) => el('p', {}, el('strong', { text: d }), ' ', el('code', { text: r })))) : null,
                el('h4', { text: 'Sites on this account' }),
                (a.sites || []).length ? el('ul', { class: 'hst-sites' }, ...a.sites.map(s => el('li', {}, el('span', {}, el('strong', { text: s.name }), s.url ? el('small', { class: 'text-muted', text: ' ' + s.url }) : null, s.docroot ? el('div', { class: 'text-muted hst-root' }, 'Folder on the host: ', el('code', { text: s.docroot }), ' ', el('small', { text: '(read ' + s.docroot_at + ' UTC)' })) : null), el('span', {}, (a.kind === 'mcp' ? '' : smallButton('Where is it?', 'hosting-where', s.id)), ' ', smallButton('Untie', 'hosting-untie', s.id)), el('span', { attrs: { id: 'hst-where-' + s.id }, class: 'text-muted hst-where' })))) : muted('No site is tied to this account yet.'),
                el('p', {}, tie, ' ', smallButton('Tie', 'hosting-tie', a.id))), Number(a.last_test_ok) !== 1 && !!a.last_test_at, a.last_test_at ? el('span', { class: 'badge ' + (Number(a.last_test_ok) === 1 ? 'badge-ok' : 'badge-bad'), text: Number(a.last_test_ok) === 1 ? 'Connected' : 'Not working' }) : el('span', { class: 'badge', text: 'not tested' }));
        });
        const tools = [hostFactsCard(accounts), ...serverCards(accounts)].filter(Boolean).map(c => foldCard(c, false)), acctBox = document.getElementById('hosting-accounts');
        setContent(box, tools.length ? el('div', { class: 'hst-tools' }, ...tools) : muted('Tie a site to a hosting account (Settings, Connections, Hosting accounts), then choose that site in the Site menu at the top right to use these tools.'));
        if (acctBox) setContent(acctBox, el('div', { attrs: { id: 'hst-form' } }), el('p', {}, smallButton('Add a cPanel account', 'hosting-add', 'cpanel', 'btn-primary'), ' ', smallButton('Add a Spaceship account (access token)', 'hosting-add', 'spaceship'), ' ', smallButton('Add my own server (SSH over Tailscale)', 'hosting-add', 'ssh')), accounts.length ? el('div', { class: 'hst-grid' }, ...cards) : muted('No hosting accounts yet. Several sites can share one account: add it once, then tie each site to it.'));
    }
    const hfxCtx = { box: null, ssl: null, timer: null };
    const hfxCert = async () => {
        clearTimeout(hfxCtx.timer); const sel = { value: String(siteId) }; if (!hfxCtx.box || !document.body.contains(hfxCtx.box)) return; if (!hfxCtx.ssl) { setContent(hfxCtx.box); return; }
        try {
            const st = await apiRequest('GET', '/sites/' + encodeURIComponent(sel.value) + '/hosting/certificate'); renderHostCert(hfxCtx.box, st, hfxCtx.ssl); const c = st.certificate;
            if (c && (c.state === 'new' || c.state === 'issuing' || (c.state === 'issued' && c.auto && !c.on_host && !c.host_error))) { hfxCtx.timer = setTimeout(() => { if (String(siteId) === sel.value) hfxCert(); }, 6000); }
            else if (c && c.on_host && hfxCtx.waited) { hfxCtx.waited = false; showToast('The certificate is installed on the host.', 'success'); const r = await apiRequest('POST', '/sites/' + encodeURIComponent(sel.value) + '/hosting/facts/ssl', {}); hfxCtx.ssl = r.data; }
            if (c && (c.state === 'new' || c.state === 'issuing' || c.state === 'issued') && !c.on_host) { hfxCtx.waited = true; }
        } catch (e) { setContent(hfxCtx.box, muted(e.message)); }
    };
    const hfxLine = (kind, f) => {
        if (!f) return muted('Nothing read yet.'); const d = f.data || {}, when = ' (read ' + f.read_at + ' UTC)';
        if (kind === 'ssl') {
            const v = d.verdict || {}, cls = { ok: 'badge-ok', warn: 'badge-warn', bad: 'badge-bad', info: '' }[v.level] || '';
            const cert = d.has_cert ? 'Host certificate: ends ' + d.not_after + ' (' + (d.days_left < 0 ? 'expired' : d.days_left + ' days left') + '), ' + (d.self_signed ? 'self-signed' : (d.issuer || 'unknown issuer')) + (d.auto ? ', renewed by the host' : '') : (d.note || 'No certificate found.');
            const c = d.cloudflare; const cf = c ? 'Cloudflare: SSL mode ' + (c.mode || 'unknown') + (c.proxied === true ? ', site proxied' : c.proxied === false ? ', site not proxied (DNS only)' : '') + ', ' + c.edge_active + ' of ' + c.edge_total + ' edge certificates active' : 'Not on Cloudflare (or its settings were not read yet).';
            return el('div', {}, v.text ? el('p', {}, el('span', { class: 'badge ' + cls, text: { ok: 'Fine', warn: 'Check', bad: 'Problem', info: 'Note' }[v.level] || 'Note' }), ' ', v.text) : null, muted(cert), muted(cf + when));
        }
        return muted('');
    };
    function renderHostCert(box, st, ssl) {
        const c = st.certificate, v = (ssl && ssl.verdict) || {}, kids = [];
        if (c) {
            const busy = c.state === 'new' || c.state === 'issuing' || (c.state === 'issued' && c.auto && !c.on_host && !c.host_error);
            if (busy) { const step = c.state === 'issued' ? 2 : 1; kids.push(el('div', { class: 'alert alert-info hfc-busy', attrs: { role: 'status' } }, el('strong', { text: step === 1 ? 'Getting the certificate now…' : 'Installing it on the host now…' }), el('div', { class: 'hfc-steps', text: (step === 1 ? '● ' : '✓ ') + 'Get it from Let\'s Encrypt (a minute or two)   ' + (step === 1 ? '○ ' : '● ') + 'Install it on the host   ○ Check the host serves it' }), el('small', { class: 'text-muted', text: 'This page updates by itself.' }))); }
            kids.push(el('h4', { text: 'Certificate kept by Sitewright' }), muted('"' + c.name + '": ' + ({ new: 'waiting to be issued', issuing: 'being issued', issued: 'issued, valid until ' + String(c.not_after || '').slice(0, 10), failed: 'could not be issued yet (see the Certificates page)' }[c.state] || c.state) + (c.auto ? '. Renewed and installed on the host automatically' + (c.renew_from ? ' from ' + c.renew_from : '') + '.' : '.')),
                muted(c.on_host ? 'The host has the newest version (installed ' + c.host_installed_at + ' UTC).' : 'The host does not have the newest version yet.'), c.host_error ? el('div', { class: 'alert alert-error', text: c.host_error }) : null,
                c.state === 'issued' && !c.on_host && (c.host_error || !c.auto) ? el('p', {}, smallButton('Install on the host now', 'hfc-push', '', 'btn-primary')) : null);
        } else if ((v.level === 'warn' || v.level === 'bad') && ssl.serves !== 'no') {
            kids.push(el('h4', { text: 'Fix it with a new certificate' }));
            if ((st.providers || []).length) {
                const sel = el('select', { attrs: { id: 'hfc-prov' } }, ...st.providers.map(p => el('option', { text: p.name + ' (' + p.type + ')', attrs: { value: String(p.id) } })));
                kids.push(muted('Sitewright gets a Let\'s Encrypt certificate for ' + (st.names || []).join(' and ') + ' (proved through DNS), installs it on the host, and renews and installs it again before it ends.'), el('p', {}, sel, ' ', smallButton('Set up certificate and keep it renewed', 'hfc-import', '', 'btn-primary')));
            } else { kids.push(muted('No DNS account Sitewright knows can prove ' + (st.names || []).join(' and ') + '. Add one on the Certificates page (for example the Cloudflare account that holds the DNS).')); }
        }
        const cf = ssl && ssl.cloudflare;
        if (cf && cf.mode === 'full' && cf.proxied === true && ssl.has_cert && !ssl.self_signed && ssl.days_left >= 21 && ssl.serves !== 'no') {
            kids.push(el('h4', { text: 'Make Cloudflare check the host certificate' }), muted('The host has a valid certificate (' + ssl.days_left + ' days left), but Cloudflare is in Full mode and does not check it. Full (strict) does, so a bad certificate can no longer go unnoticed. If the host\'s certificate ever expires while it is on, visitors get an error until it is renewed.'), el('p', {}, smallButton('Switch Cloudflare to Full (strict)', 'hfc-strict', '', 'btn-primary')));
        }
        setContent(box, ...kids);
    }
    const fmtSize = n => { n = Number(n) || 0; const u = ['B', 'KB', 'MB', 'GB', 'TB']; let i = 0; while (n >= 1024 && i < 4) { n /= 1024; i++; } return (i ? n.toFixed(n >= 100 ? 0 : 1) : n) + ' ' + u[i]; };
    const useTable = (head, rows) => el('table', { class: 'table' }, el('thead', {}, el('tr', {}, ...head.map(h => el('th', { text: h })))), el('tbody', {}, ...rows.map(r => el('tr', {}, ...r.map(c => el('td', { text: String(c) }))))));
    function renderHostUsage(kind, f) {
        if (!f) return muted('Nothing read yet.'); const d = f.data || {}, when = ' (read ' + f.read_at + ' UTC)';
        if (kind === 'usage') {
            const k = d.disk || {}, b = d.bandwidth || {};
            return el('div', {}, ...(d.flags || []).map(t => el('div', { class: 'alert alert-warning', text: t })),
                muted('Disk used: ' + fmtSize(k.used) + (k.limit ? ' of ' + fmtSize(k.limit) + ' (' + k.percent + '%)' : ' (no limit set)') + (k.files != null ? '; ' + k.files + ' files' + (k.files_limit ? ' of ' + k.files_limit : '') : '')),
                el('h4', { text: 'Bandwidth this month' + (b.month ? ' (' + b.month + ')' : '') + ': ' + fmtSize(b.total) }),
                (b.rows || []).length ? useTable(['Domain', 'Site', 'Web', 'Mail', 'Total', 'Share of total'], b.rows.map(r => [r.domain, r.site || '-', fmtSize(r.web), fmtSize(r.mail), fmtSize(r.total), r.share + '%'])) : muted('The host reports no bandwidth this month.'), muted('Read' + when));
        }
        if (kind === 'logs') {
            if (!d.found) return el('div', {}, muted(d.note || 'No access logs found.'), muted('Read' + when));
            const sid = siteId > 0 ? { value: String(siteId) } : null, st = d.status || {}, days = Object.entries(d.days || {});
            return el('div', {}, el('h4', { text: 'Access log ' + d.month + ': ' + d.requests + ' requests' + (d.first ? ' (' + d.first + ' to ' + d.last + ' UTC)' : '') }),
                d.cut ? el('div', { class: 'alert alert-warning', text: 'The log is bigger than Sitewright reads (25 MB): the summary covers the part it read.' }) : null, d.skipped_big ? muted(d.skipped_big + ' archive(s) over 12 MB were skipped.') : null,
                muted('Answers: ' + ['2xx', '3xx', '4xx', '5xx'].map(k => k + ' ' + (st[k] || 0)).join(', ') + '. AI crawler requests: ' + d.ai_hits + '.' + (d.excluded ? ' ' + d.excluded + ' requests from your own addresses (Settings) are left out.' : '') + ((d.bots || []).length ? ' Crawlers and bots: ' + d.bots.map(r => r.name + ' ' + r.count).join(', ') + '.' : '')),
                days.length ? useTable(['Day', 'Requests'], days.slice(-10).map(([k, n]) => [k, n])) : null,
                el('h4', { text: 'Most requested pages' }), (d.top_paths || []).length ? useTable(['Page', 'Requests'], d.top_paths.slice(0, 10).map(r => [r.path, r.count])) : muted('None.'),
                el('h4', { text: '404s' }),
                (d.probe_answered || []).length ? el('div', { class: 'alert alert-danger', text: 'Files that scanners asked for answered with a success code, so check that they are not exposing anything: ' + d.probe_answered.map(r => r.path).join(', ') }) : null,
                (d.top_404 || []).length || (d.probes || []).length ? useTable(['What was asked for', 'Requests', 'What it is'], (d.top_404 || []).map(r => [r.path, r.count, 'Missing page: worth a redirect']).concat((d.probes || []).map(r => [(r.examples || []).join(', '), r.count, 'Scanner looking for: ' + r.kind.toLowerCase()]))) : muted('No 404s.'),
                (d.top_404 || []).length ? muted('Add a redirect for the missing pages that matter under Redirect rules. Scanner rows are not broken links.' + (d.to_404_log ? ' The missing pages were also added to the 404 Log page (' + d.to_404_log + ').' : '')) : null,
                null,
                el('p', {}, smallButton('Show the log', 'hfx-log', 'logs'), ' ', sid ? el('a', { class: 'btn btn-secondary btn-sm', text: 'Download raw', attrs: { href: BASE + '/api/sites/' + encodeURIComponent(sid.value) + '/hosting/raw/logs/download' } }) : null),
                el('div', { attrs: { id: 'hfx-logview-logs' } }), muted('Read' + when + '. A raw copy (newest ' + fmtSize(d.kept_bytes) + ') is kept for administrators with email addresses removed, then deleted after the retention period (Settings). The summary keeps no visitor addresses.'));
        }
        if (kind === 'account') {
            const bk = d.backups || {}, cr = d.cron || {}, em = d.email || {}, fl = bk.folders || [];
            return el('div', {}, el('h4', { text: 'Backups, scheduled jobs and mailboxes' }),
                muted('Backups: ' + (bk.full === null ? 'the host does not list its own backups' : bk.full + ' full backup(s) listed by the host') + (fl.length ? '; ' + fl.map(x => x.name + ' (' + x.files + ' files, ' + fmtSize(x.bytes) + (x.newest_days != null ? ', newest ' + x.newest_days + ' days old' : '') + ')').join(', ') : '; no backup folders found in the home folder') + '.'),
                muted('Mailboxes: ' + (em.offered === false ? 'not offered by this host' : em.total + (em.total ? ' (' + Object.entries(em.domains || {}).map(([k, n]) => k + ' ' + n).join(', ') + ')' : '')) + '. Addresses are not kept.'),
                cr.offered === false ? muted('Scheduled jobs: not offered by this host.') : ((cr.jobs || []).length ? useTable(['Schedule (minute hour day month weekday)', 'Runs'], cr.jobs.map(j => [j.when, j.runs])) : muted('No scheduled jobs.')), muted('Read' + when));
        }
        if (kind === 'errors') {
            if (!d.found || d.too_big) return el('div', {}, muted(d.note || 'No PHP error log found.'), muted('Read' + when));
            const sid = siteId > 0 ? { value: String(siteId) } : null, lv = Object.entries(d.levels || {}).map(([k, n]) => k + ' ' + n).join(', ');
            return el('div', {}, el('h4', { text: 'PHP errors: ' + d.entries + ' in the log' + (d.first ? ' (' + d.first + ' to ' + d.last + ' UTC)' : '') }), muted(lv || 'No entries.'), d.kept_bytes && d.bytes > d.kept_bytes ? muted('The log is ' + fmtSize(d.bytes) + ': the summary covers all of it, the raw copy keeps the newest ' + fmtSize(d.kept_bytes) + '.') : null,
                (d.top || []).length ? useTable(['Level', 'Message', 'Where', 'Times', 'Last'], d.top.map(r => [r.level, r.message, r.file ? r.file + (r.line ? ':' + r.line : '') : '-', r.count, r.last || '-'])) : null,
                el('p', {}, smallButton('Show the log', 'hfx-log', 'errors'), ' ', sid ? el('a', { class: 'btn btn-secondary btn-sm', text: 'Download raw', attrs: { href: BASE + '/api/sites/' + encodeURIComponent(sid.value) + '/hosting/raw/errors/download' } }) : null),
                el('div', { attrs: { id: 'hfx-logview-errors' } }), muted('Read' + when + '. A raw copy is kept for administrators with email addresses removed, then deleted after the retention period (Settings).'));
        }
        return el('div', {}, muted('Where the disk space is used in this site\'s folder: ' + fmtSize(d.total) + ' counted'),
            d.partial ? el('div', { class: 'alert alert-warning', text: 'Partial: the walk stopped after ' + d.calls + ' requests with ' + d.not_walked + ' folders not looked at, so real sizes are larger.' }) : null,
            (d.rows || []).length ? useTable(['Folder', 'Size'], d.rows.map(r => [r.folder, fmtSize(r.bytes)])) : muted('Nothing found.'), muted('Read' + when));
    }
    /** The hosting cards follow the Site menu at the top right (one home for the choice): the chosen site, if it is tied to a host, else a line saying what to do. */
    function hostSitePick(tied, id) {
        const s = tied.find(x => x.id === siteId);
        if (s) return { site: s, field: el('input', { attrs: { type: 'hidden', id, value: String(s.id) } }), label: el('strong', { text: s.name }) };
        return { site: null, msg: muted(siteId > 0 ? 'The site chosen in the Site menu (top right) is not tied to a hosting account. Tie it under Settings, Connections, Hosting accounts.' : 'Choose a site in the Site menu at the top right to use this.') };
    }
    function renderHostLog(box, d) {
        const lv = el('select', { attrs: { id: 'hfx-lv' } }, ...['', 'Fatal error', 'Parse error', 'Warning', 'Notice', 'Deprecated', 'Other'].map(x => el('option', { text: x || 'All levels', attrs: { value: x } })));
        lv.value = d.level || ''; const q = el('input', { attrs: { id: 'hfx-q', type: 'search', placeholder: 'Search the log', maxlength: '100', value: d.q || '' } });
        setContent(box, el('p', {}, lv, ' ', q, ' ', smallButton('Filter', 'hfx-log', 'errors')), muted(d.total + ' entries match (newest first, copy taken ' + d.taken_at + ' UTC)'),
            (d.rows || []).length ? useTable(['Time (UTC)', 'Level', 'Where', 'Message'], d.rows.map(r => [r.time || r.at, r.level, r.file ? r.file + (r.line ? ':' + r.line : '') : '-', r.message + (r.detail ? ' (+ ' + r.detail.split('\n').length + ' more lines)' : '')])) : muted('Nothing matches.'));
    }
    function renderHostAccessLog(box, d) {
        const st = el('select', { attrs: { id: 'hfx-st' } }, ...[['', 'All answers'], ['2', '2xx'], ['3', '3xx'], ['4', '4xx'], ['404', '404 only'], ['5', '5xx']].map(([v, t]) => el('option', { text: t, attrs: { value: v } }))); st.value = d.status || '';
        const q = el('input', { attrs: { id: 'hfx-q2', type: 'search', placeholder: 'Search address, page, agent', maxlength: '100', value: d.q || '' } }), b = el('input', { attrs: { id: 'hfx-bots', type: 'checkbox' } }); b.checked = !!d.bots;
        setContent(box, el('p', {}, st, ' ', q, ' ', el('label', {}, b, ' bots only'), ' ', smallButton('Filter', 'hfx-log', 'logs')), muted(d.total + ' requests match (newest first, copy taken ' + d.taken_at + ' UTC)'),
            (d.rows || []).length ? useTable(['Time (UTC)', 'Address', 'Request', 'Answer', 'Size', 'Bot', 'Agent'], d.rows.map(r => [r.time || '', r.ip, r.method + ' ' + r.path, r.status, fmtSize(r.bytes), r.bot || '', String(r.ua || '').slice(0, 60)])) : muted('Nothing matches.'));
    }
    /** The result of "Look around this server": what each ticked check found (read live, never stored). */
    function renderScan(box, d) {
        const c = d.checks || {}, ch = d.changes || {}, out = [muted('Read just now from the server and saved (the newest 90 scans of each check are kept) so the next scan can show what changed.')], none = t => muted(t);
        const chg = k => { const x = ch[k]; if (!x) return null; if (x.first) return muted('First saved scan: nothing to compare with yet.'); const since = ' since ' + x.since + ' UTC'; if (!x.added.length && !x.removed.length) return muted('No change' + since + '.'); return el('p', {}, el('strong', { text: 'Changed' + since + ': ' }), x.added.length ? '+ ' + x.added.join(', ') + '  ' : '', x.removed.length ? '− ' + x.removed.join(', ') : ''); };
        if (c.web) out.push(el('h5', { text: 'Web server sites' }), c.web.length ? useTable(['Config', 'Names', 'Serves', 'Sitewright'], c.web.map(b => [b.file.split('/').slice(-2).join('/'), b.names.join(', ') || '-', b.proxy ? 'proxy to ' + b.proxy : (b.root || '-'), (b.matches || []).map(m => m.name + ': ' + (m.site ? m.site.name : 'not in Sitewright')).join('; ') || '-'])) : none('No readable web server config found (nginx or apache).'), chg('web'));
        if (c.services) out.push(el('h5', { text: 'Running services (' + c.services.length + ')' }), c.services.length ? el('p', { text: c.services.join(', ') }) : none('None listed.'), chg('services'));
        if (c.sites) out.push(el('h5', { text: 'Site folders' }), c.sites.length ? useTable(['Folder', 'Looks like'], c.sites.map(x => [x.dir, x.kind])) : none('No folders under /var/www or /srv.'), chg('sites'));
        if (c.php) out.push(el('h5', { text: 'PHP' }), (c.php.pools.length || c.php.units.length) ? el('p', { text: c.php.units.map(u => u.name + ' (' + u.state + ')').join(', ') + (c.php.pools.length ? ' · pools: ' + c.php.pools.map(p => p.version + '/' + p.pool).join(', ') : '') }) : none('No php-fpm found.'), chg('php'));
        if (c.db) out.push(el('h5', { text: 'Databases' }), c.db.length ? useTable(['Name', 'State', 'Version'], c.db.map(x => [x.name, x.state, x.version || '-'])) : none('None found.'), chg('db'));
        if (c.ports) out.push(el('h5', { text: 'Listening ports' }), c.ports.length ? el('p', { text: c.ports.join('  ') }) : none('None listed.'), chg('ports'));
        setContent(box, ...out);
    }
    /** Sites that run on a server of your own (SSH): what the server reports, with its sites. The cPanel tools do not apply to them. */
    function serverCards(accounts) {
        const base = 'https://raw.githubusercontent.com/ghostinator/Sitewright/main/deploy/ssh-host/';
        return accounts.filter(a => a.kind === 'ssh' && (a.sites || []).length).map(a => {
            const names = ((a.ssh_facts || {}).containers || []).map(c => c.name), old = a.ssh_facts && (a.ssh_facts.wrapper || 1) < 3;
            const stacks = {}; names.forEach(n => { const k = n.split('-')[0]; if (k !== n) (stacks[k] = stacks[k] || []).push(n); });
            const rows = a.sites.map(x => {
                const onC = (x.ssh_container || '').split(',').filter(Boolean), onS = (x.ssh_service || '').split(',').filter(Boolean), st = {}; ((a.ssh_facts || {}).containers || []).forEach(c => { st[c.name] = c.state; });
                const svcs = [...new Set([...(a.scan_services || []), ...onS])].sort();
                const cBoxes = names.map(n => { const cb = el('input', { attrs: { type: 'checkbox', value: n }, data: { ctrSite: x.id } }); cb.checked = onC.includes(n); return el('label', { class: 'ctr-opt' }, cb, ' ', n, ' ', el('small', { class: 'text-muted', text: st[n] === 'running' ? '' : '(' + (st[n] || '?') + ')' })); });
                const sBoxes = svcs.map(n => { const cb = el('input', { attrs: { type: 'checkbox', value: n }, data: { svcSite: x.id } }); cb.checked = onS.includes(n); return el('label', { class: 'ctr-opt' }, cb, ' ', n); });
                const quick = Object.keys(stacks).filter(k => stacks[k].length > 1).map(k => [smallButton('Select all ' + k + '-… (' + stacks[k].length + ')', 'ssh-ctr-prefix', x.id, 'btn-secondary'), ' ']).flat();
                quick.forEach(b => { if (b.dataset) b.dataset.prefix = b.textContent.match(/all (.+?)-…/)[1]; });
                return el('div', { class: 'cfd-box' }, el('p', {}, el('strong', { text: x.name }), ' runs on this server. Tick what it cannot run without: containers, services, or both. The dashboard flags one that stops.'),
                    names.length ? el('div', {}, el('p', { class: 'text-muted', text: 'Containers' }), el('div', { class: 'ctr-list' }, ...cBoxes), quick.length ? el('p', {}, ...quick) : null) : null,
                    svcs.length ? el('div', {}, el('p', { class: 'text-muted', text: 'Services (from the saved scans)' }), el('div', { class: 'ctr-list' }, ...sBoxes)) : muted('Scan this server with Running services ticked to choose services here.'),
                    el('p', {}, smallButton('Save', 'ssh-run-save', x.id)));
            });
            const lsel = el('select', { attrs: { id: 'ssh-lg-' + a.id } }, ...names.map(n => el('option', { attrs: { value: n }, text: n })));
            const reader = el('div', { class: 'cfd-box' }, el('p', {}, el('strong', { text: 'Read a container\'s log: ' }), lsel, ' ', smallButton('Read log', 'ssh-log', a.id, 'btn-secondary')), el('div', { attrs: { id: 'ssh-log-' + a.id } }));
            const things = [['services', 'Running services'], ['web', 'Web server sites'], ['sites', 'Site folders'], ['php', 'PHP'], ['db', 'Databases'], ['ports', 'Open ports']];
            const scan = el('div', { class: 'cfd-box' }, el('p', {}, el('strong', { text: 'Look around this server (tick only what you want checked): ' })), el('div', { class: 'ctr-list' }, ...things.map(([k, t]) => { const cb = el('input', { attrs: { type: 'checkbox', value: k }, data: { scanServer: a.id } }); return el('label', { class: 'ctr-opt' }, cb, ' ', t); })), el('p', {}, smallButton('Scan', 'ssh-scan-run', a.id, 'btn-secondary')), el('div', { attrs: { id: 'ssh-sc-' + a.id } }));
            return el('div', { class: 'card' }, el('h4', { text: 'Server: ' + a.name }),
                el('p', { class: 'text-muted', text: 'Sites here: ' + a.sites.map(x => x.name).join(', ') + '. Read only, over Tailscale, refreshed about every 30 minutes. The disk, error-log and mailbox tools of a hosting account do not apply to a server like this.' }),
                sshCard(a), ...rows, reader, scan, a.ssh_pinned ? certKeyCard(a) : null, el('p', {}, smallButton('Read the server now', 'hosting-test', a.id, 'btn-primary')),
                el('details', {}, el('summary', { text: old ? 'Update this server (needed for the scan and container logs)' : 'Commands to update this server\'s scripts' }),
                    muted('Run on the server. They fetch the two scripts from the Sitewright repository on GitHub, then rebuild the log files (container logs can contain e-mail addresses, so only the sitewright user can read them).'),
                    copyBox('id -u sitewright >/dev/null 2>&1 || sudo adduser --disabled-password --gecos \'\' sitewright; d=$(mktemp -d) && for f in sitewright-ro sitewright-containers; do curl -fsSL -o "$d/$f" ' + base + '$f && head -n1 "$d/$f" | grep -q \'^#!/bin/sh\' && sudo install -m 755 -o root -g root "$d/$f" /usr/local/bin/$f || { echo "FAILED: $f was not changed"; break; }; done; rm -rf "$d"; ! command -v docker >/dev/null || sudo systemctl start sitewright-containers.service', 'Update commands')));
        });
    }
    function hostFactsCard(accounts) {
        const tied = accounts.filter(a => a.kind !== 'mcp' && a.kind !== 'ssh').flatMap(a => a.sites || []); if (!tied.length) return null;
        const pick = hostSitePick(tied, 'hfx-site'), sel = pick.field;
        if (!pick.site) return el('div', { class: 'card' }, el('h4', { text: 'From your host' }), pick.msg);
        const useBox = el('div', { attrs: { id: 'hfx-use' } });
        const show = async () => { try { const r = await apiRequest('GET', '/sites/' + encodeURIComponent(sel.value) + '/hosting/facts'); setContent(useBox, ...['usage', 'folders', 'errors', 'logs', 'account'].map(k => el('div', { attrs: { id: 'hfx-k-' + k } }, (r.facts || {})[k] ? renderHostUsage(k, r.facts[k]) : null))); } catch (e) { setContent(useBox, muted(e.message)); } };
        show();
        return el('div', { class: 'card' }, el('h4', { text: 'From your host' }), el('p', { class: 'text-muted', text: 'What the host says about a site. Sitewright keeps a copy of everything it reads, with the time, and never changes anything here. Elsewhere: the certificate is on Certificates, the disk warning on Alerts, log summaries on Traffic and the 404 Log, and job and mailbox counts on each Sites row. Use the buttons below to read fresh.' }), el('p', {}, 'Site: ', pick.label, sel, ' ', smallButton('Read disk and bandwidth', 'hfx-read', 'usage'), ' ', smallButton('Measure folders (up to 300 requests)', 'hfx-read', 'folders'), ' ', smallButton('Read PHP errors', 'hfx-read', 'errors'), ' ', smallButton('Read access logs', 'hfx-read', 'logs'), ' ', smallButton('Read backups, jobs and mailboxes', 'hfx-read', 'account')), useBox);
    }
    /** The Certificates page's block for the site chosen in the Site menu: what its host serves, and the controls to fix or renew it. */
    async function loadHostCert() {
        const box = document.getElementById('cert-host'); if (!box) return; clearTimeout(hfxCtx.timer); hfxCtx.ssl = null; hfxCtx.box = null;
        if (!siteId || !isAdmin()) { setContent(box); return; }
        try {
            const d = await apiRequest('GET', '/hosting'), tied = (d.accounts || []).filter(a => a.kind !== 'mcp' && a.kind !== 'ssh').flatMap(a => a.sites || []), me = tied.find(x => x.id === siteId);
            if (!me) { setContent(box, el('div', { class: 'card' }, el('h4', { text: 'This site on its host' }), muted('The site chosen in the Site menu is not tied to a hosting account, so its host certificate cannot be read here. Tie it under Hosting, Settings.'))); return; }
            const out = el('div', { attrs: { id: 'hfx-out' } }), certBox = el('div', { attrs: { id: 'hfx-cert' } }); hfxCtx.box = certBox;
            setContent(box, el('div', { class: 'card' }, el('h4', { text: 'Certificate on the host: ' + me.name }), el('p', { class: 'text-muted', text: 'What the host serves for this site, whether Sitewright keeps it renewed, and the Cloudflare mode. Sitewright keeps a copy of what it reads, with the time.' }), el('p', {}, smallButton('Read certificate', 'hfx-read', 'ssl')), out, certBox));
            const r = await apiRequest('GET', '/sites/' + encodeURIComponent(siteId) + '/hosting/facts'), f = (r.facts || {}).ssl; setContent(out, hfxLine('ssl', f)); hfxCtx.ssl = f ? f.data : null; await hfxCert();
        } catch (e) { setContent(box, muted(e.message)); }
    }
    function renderHostFile(box, d) {
        hfCtx.name = d.name; hfCtx.expect = d.exists ? d.content : null;
        setContent(box, el('h4', { text: d.file }), muted(d.exists ? 'On the host now: ' + d.path : 'Not on the host yet (' + d.path + '). Starting text below: edit it, then publish.'),
            el('textarea', { attrs: { id: 'hf-text', rows: '10', spellcheck: 'false' }, class: 'hst-text', text: d.exists ? d.content : d.suggested }),
            el('p', {}, smallButton('Publish to the host', 'hf-save', d.name, 'btn-primary'), ' ', d.can_undo ? smallButton('Undo my last publish', 'hf-undo', d.name) : ''));
    }

    const loadHosting = async () => {
        const box = document.getElementById('hosting-area'); if (!box) return;
        try { const [d, sites] = await Promise.all([apiRequest('GET', '/hosting'), apiRequest('GET', '/sites/options')]); renderHosting(box, d.accounts || [], (sites || []).filter(s => s.id)); Object.entries(hostCtx.found).forEach(([id, r]) => { const f = document.getElementById('hst-found-' + id); if (f) renderFoundSites(f, id, r); }); } catch (e) { setContent(box, el('div', { class: 'alert alert-error', text: e.message })); }
    };
    const RD_KINDS = [['redirect', 'Redirects'], ['cache', 'Cache rules'], ['respheader', 'Response headers'], ['reqheader', 'Request headers']];
    const rdCtx = { site: 0, kind: 'redirect', rules: {}, id: '' };
    const rdScope = r => r.match === 'all' ? 'every address' : (r.match === 'starts_with' ? 'addresses starting with ' : '') + r.path;
    const rdLabel = r => rdCtx.kind === 'redirect' ? rdScope(r) + ' to ' + r.target + ' (' + r.status + ')' : rdCtx.kind === 'cache' ? rdScope(r) + ': ' + (r.mode === 'bypass' ? 'never cached' : 'cached' + (r.edge_ttl ? ', ' + r.edge_ttl + ' s at Cloudflare' : '') + (r.browser_ttl ? ', ' + r.browser_ttl + ' s in the browser' : '')) : (r.op === 'set' ? 'set ' + r.name + ': ' + r.value : 'remove ' + r.name) + ' on ' + rdScope(r);
    function renderCfRedirects(box, d) {
        rdCtx.rules = {}; (d.rules || []).forEach(r => { rdCtx.rules[r.id] = r; });
        const rows = (d.rules || []).map(r => [r.complex ? r.description : rdLabel(r), r.enabled ? 'on' : 'off', el('span', {}, smallButton(r.enabled ? 'Switch off' : 'Switch on', 'cfrd-toggle', r.id), ' ', r.complex ? '' : smallButton('Edit', 'cfrd-edit', r.id), ' ', smallButton('Delete', 'cfrd-delete', r.id))]);
        const tabs = el('p', {}, ...RD_KINDS.map(([k, t]) => el('button', { class: 'btn btn-sm ' + (k === rdCtx.kind ? 'btn-primary' : 'btn-secondary'), text: t, attrs: { type: 'button' }, data: { action: 'cfrd-kind', id: k } })).flatMap(x => [x, ' ']));
        const word = rdCtx.kind === 'redirect' ? 'redirect' : rdCtx.kind === 'cache' ? 'cache rule' : 'header rule';
        setContent(box, el('h5', { text: 'Rules Sitewright made here' }), tabs, rows.length ? cfTable(['Rule', 'State', ''], rows) : muted('None yet. Rules written by others are listed below and never changed by Sitewright.'), el('p', {}, smallButton('Add a ' + word, 'cfrd-add', rdCtx.site, 'btn-primary')), el('div', { attrs: { id: 'cfrd-editor' } }));
    }
    async function loadCfRedirects(siteId) { const b = document.getElementById('cfr-box'); if (!b) return; rdCtx.site = siteId; try { renderCfRedirects(b, await apiRequest('GET', '/sites/' + encodeURIComponent(siteId) + '/cloudflare/redirects?kind=' + rdCtx.kind)); } catch (e) { setContent(b, el('div', { class: 'alert alert-warn', text: 'Rules not read: ' + e.message })); } }
    function renderRdForm(rec) {
        const h = document.getElementById('cfrd-editor'); if (!h) return; rdCtx.id = rec ? rec.id : ''; const k = rdCtx.kind;
        const fld = (label, node) => el('label', {}, el('span', { text: label }), node), inp = (n, v, extra) => el('input', { attrs: Object.assign({ id: 'cfrd-' + n, value: v === null || v === undefined ? '' : String(v), maxlength: '2000' }, extra || {}) });
        const sel = (n, opts, cur) => el('select', { attrs: { id: 'cfrd-' + n } }, ...opts.map(([v, t]) => el('option', { text: t, attrs: Object.assign({ value: String(v) }, String(cur) === String(v) ? { selected: 'selected' } : {}) })));
        const matchOpts = [['eq', 'is exactly'], ['starts_with', 'starts with']].concat(k === 'redirect' ? [] : [['all', 'is anything (every request)']]);
        const f = [fld('When the address', sel('match', matchOpts, rec ? rec.match : 'eq')), fld('Address (starts with /; not needed for "anything")', inp('path', rec ? rec.path : ''))];
        if (k === 'redirect') f.push(el('div', { class: 'cfd-wide' }, fld('Send visitors to (full address, or a path starting with /)', inp('target', rec ? rec.target : ''))), fld('Kind', sel('status', [[302, '302 temporary (use while testing)'], [301, '301 permanent'], [307, '307 temporary, same method'], [308, '308 permanent, same method']], rec ? rec.status : 302)), el('label', { class: 'cfd-check' }, el('input', { attrs: Object.assign({ id: 'cfrd-keep', type: 'checkbox' }, !rec || rec.keep_query ? { checked: 'checked' } : {}) }), el('span', { text: 'Keep the ?query part' })));
        else if (k === 'cache') f.push(fld('Cloudflare cache', sel('mode', [['bypass', 'Never cache these'], ['cache', 'Cache these']], rec ? rec.mode : 'bypass')), fld('Time at Cloudflare in seconds (blank: Cloudflare decides)', inp('edge', rec ? rec.edge_ttl : '', { type: 'number', min: '60', max: '31536000' })), fld('Time in the visitor\'s browser in seconds (blank: leave)', inp('browser', rec ? rec.browser_ttl : '', { type: 'number', min: '60', max: '31536000' })));
        else f.push(fld('Header', sel('op', [['set', 'Set'], ['remove', 'Remove']], rec ? rec.op : 'set')), fld('Header name', inp('name', rec ? rec.name : '', { maxlength: '60' })), el('div', { class: 'cfd-wide' }, fld('Value (not needed to remove)', inp('value', rec ? rec.value : '', { maxlength: '500' }))));
        setContent(h, el('div', { class: 'cfd-box' }, el('h5', { text: rec ? 'Change this rule' : 'Add a rule' }), el('div', { class: 'cfd-form' }, ...f),
            el('p', {}, smallButton('Preview', 'cfrd-preview', rdCtx.site), ' ', smallButton('Save to Cloudflare', 'cfrd-save', rdCtx.site, 'btn-primary'), ' ', el('button', { class: 'btn btn-sm btn-secondary', text: 'Cancel', attrs: { type: 'button' }, data: { action: 'cfrd-cancel' } })), el('div', { attrs: { id: 'cfrd-out' } })));
    }
    async function rdSend(action, preview, extra) {
        const o = document.getElementById('cfrd-out') || document.getElementById('cfr-box'), g = n => document.getElementById('cfrd-' + n), old = rdCtx.rules[rdCtx.id], k = rdCtx.kind; let f = {};
        if (action === 'create' || action === 'update') {
            f = { match: g('match').value, path: g('path').value.trim() };
            if (k === 'redirect') Object.assign(f, { target: g('target').value.trim(), status: Number(g('status').value), keep_query: g('keep').checked });
            else if (k === 'cache') Object.assign(f, { mode: g('mode').value, edge_ttl: g('edge').value === '' ? null : Number(g('edge').value), browser_ttl: g('browser').value === '' ? null : Number(g('browser').value) });
            else Object.assign(f, { op: g('op').value, name: g('name').value.trim(), value: g('value').value });
        }
        try {
            const r = await apiRequest('POST', '/sites/' + encodeURIComponent(rdCtx.site) + '/cloudflare/redirects', Object.assign(f, { kind: k, action, preview, id: rdCtx.id || undefined, expect: old && !old.complex ? old : undefined }, extra || {}));
            if (!preview) { showToast(r.message || 'Done'); loadRedirectCf(); return; }
            setContent(o, el('p', { class: 'text-muted', text: action === 'delete' ? 'This would be deleted.' : action === 'toggle' ? 'This would be switched ' + (r.after.enabled ? 'on' : 'off') + '.' : 'The rule would be:' }), r.after && !r.after.complex ? el('pre', { class: 'rb-pre', text: rdLabel(r.after) }) : null, r.before && !r.before.complex ? muted('It was: ' + rdLabel(r.before)) : null, ...(r.warnings || []).map(w => el('div', { class: 'alert alert-warn', text: w })));
        } catch (e) { setContent(o, el('div', { class: 'alert alert-error', text: e.message })); }
    }
    /** The Cloudflare bot and AI-crawler settings of one site (d = the Cloudflare console data); shown on the Robots.txt page. */
    function aiSettings(site, d) {
        const A = d.areas || {}, dat = k => (A[k] && A[k].data) || null, sec = dat('security') || {}, bot = sec.bot, ai = dat('ai');
        ssCtx.site = site.id; ssCtx.cat = d.settings_catalog || {}; ssCtx.vals = {};
        const cb = (k, v) => { ssCtx.vals['bot:' + k] = v; return (ssCtx.cat['bot:' + k] && v !== null && v !== undefined) ? el('span', {}, cfVal(typeof v === 'boolean' ? (v ? 'on' : 'off') : v) + ' ', smallButton('Change', 'cfs-edit', 'bot:' + k, undefined)) : (typeof v === 'boolean' ? (v ? 'on' : 'off') : v); };
        return [el('div', { attrs: { id: 'cfa-box' } }), bot ? cfTable(['Cloudflare setting', 'Value'], [['Cloudflare\'s managed robots.txt', cb('is_robots_txt_managed', bot.is_robots_txt_managed)], ['Block AI bots', cb('ai_bots_protection', bot.ai_bots_protection)], ['AI training', bot.ai_training], ['AI search', bot.ai_search], ['AI user agents', bot.ai_user], ['AI agents', bot.ai_agents], ['Content bots', bot.content_bots_protection], ['Bot fight mode', cb('fight_mode', bot.fight_mode)], ['Crawler protection', cb('crawler_protection', bot.crawler_protection)]]) : muted('Cloudflare\'s bot settings were not read' + (sec.errors && sec.errors.bot ? ': ' + sec.errors.bot : '.')),
            ai && ai.robots ? muted('What Cloudflare sees in the live robots.txt: ' + Object.keys(ai.robots.user_agents || {}).length + ' crowd(s) of crawlers, ' + (ai.robots.sitemaps || []).length + ' sitemap(s)' + (ai.robots.content_signals ? ', content signals ' + JSON.stringify(ai.robots.content_signals) : '') + '.') : null];
    }
    /** What runs at Cloudflare for the zone (folded into the Zone card): each Worker, where it answers, when it changed, what it is bound to, and each D1 database. Names and kinds only. w = the 'workers' area data or null. */
    function workersInfo(w) {
        if (!w || !(w.scripts || []).length) return null;
        return el('div', {}, el('h5', { text: 'Runs at Cloudflare' }), cfTable(['Worker', 'Answers for', 'Changed', 'Bound to'], w.scripts.map(x => [x.name, (x.serves || []).join(', ') || 'not shown', x.modified_on ? String(x.modified_on).slice(0, 10) : '', (x.bindings || []).map(b => b.name + ' (' + b.type + ')').join(', ') || 'nothing'])),
            cfLink('workers-and-pages', 'Manage Workers and Pages'), (w.databases || []).length ? cfTable(['Database (D1)', 'Tables', 'Size', 'Created'], w.databases.map(x => [x.name, x.tables === null || x.tables === undefined ? '' : String(x.tables), x.bytes === null || x.bytes === undefined ? '' : fmtSize(x.bytes), x.created_on ? String(x.created_on).slice(0, 10) : ''])) : null);
    }

    function renderCloudflareConsole(box, site, d) {
        const A = d.areas || {}, dat = k => (A[k] && A[k].data) || null, kids = [];
        const when = d.fetched_at ? 'Read ' + d.fetched_at + ' UTC' : 'Not read yet';
        kids.push(el('div', { class: 'card' }, el('p', {}, el('strong', { text: d.zone ? d.zone.name : site.name }), ' ', el('small', { class: 'text-muted', text: when }), ' ', smallButton('Refresh now', 'cloudflare-refresh', site.id, 'btn-primary'))));
        if (!d.configured) { kids.push(el('div', { class: 'alert alert-warn', text: 'Add the Cloudflare token for changes first (Settings, Integrations).' })); setContent(box, ...kids); return; }
        if (A.zone && A.zone.error) { kids.push(el('div', { class: 'alert alert-warn', text: A.zone.error })); setContent(box, ...kids); return; }
        if (!d.fetched_at) { kids.push(muted('Nothing has been read for this site yet. Press Refresh now.')); setContent(box, ...kids); return; }
        const fnd = cfFindings(site, d.review || {}); if (fnd) kids.push(fnd); const hid = ((d.review || {}).silenced || []); if (hid.length) kids.push(el('div', { class: 'card' }, el('p', { class: 'text-muted', text: hid.length + ' hidden: ' }, ...hid.map(h => el('span', {}, h.rule + (h.reason ? ' (' + h.reason + ') ' : ' '), el('button', { class: 'btn btn-sm btn-secondary', text: 'Show again', attrs: { type: 'button' }, data: { action: 'cloudflare-unhide', id: site.id, rule: h.rule } }), ' ')))));
        const grid = [], push = c => grid.push(c);
        const z = dat('zone'); if (z) push(cfCard('Zone', A.zone, cfTable(['Name', 'Status', 'Plan', 'Name servers'], [[z.name, z.status + (z.paused ? ' (paused)' : ''), z.plan, (z.name_servers || []).join(', ')]]), workersInfo(dat('workers'))));
        const sec = dat('security') || {}, cat = d.settings_catalog || {}; ssCtx.site = site.id; ssCtx.cat = cat; ssCtx.vals = {};
        const dns = dat('dns'); if (dns) { dnsCtx.site = site.id; dnsCtx.recs = {}; dns.records.forEach(r => { dnsCtx.recs[r.id] = r; }); }
        if (dns) push(cfCard('DNS (' + dns.total + ' records)', A.dns, el('p', {}, smallButton('Add a record', 'cfdns-add', site.id, 'btn-primary')), el('div', { attrs: { id: 'cfd-editor' } }), cfTable(['Type', 'Name', 'Content', 'Proxied', 'TTL', ''], dns.records.map(r => [r.type, r.name, (r.type === 'MX' && r.priority !== null && r.priority !== undefined ? r.priority + ' ' : '') + r.content, r.proxied ? 'yes' : 'no', r.ttl === 1 ? 'auto' : r.ttl, DNS_TYPES.includes(r.type) ? el('span', {}, smallButton('Edit', 'cfdns-edit', r.id), ' ', smallButton('Delete', 'cfdns-delete', r.id)) : ''])), dns.truncated ? muted('Only the first ' + dns.records.length + ' are kept.') : null, muted('DNSSEC: ' + (dns.dnssec ? dns.dnssec.status : 'not read') + (dns.flatten_all_cnames ? '; all CNAMEs flattened' : ''))));
        const st = dat('settings') || {}, pick = ['ssl', 'min_tls_version', 'tls_1_3', 'always_use_https', 'automatic_https_rewrites', 'security_level', 'browser_cache_ttl', 'security_header', 'brotli', 'http3', 'early_hints', 'rocket_loader', 'email_obfuscation', 'hotlink_protection', 'waf', 'challenge_ttl', 'development_mode', 'cache_level'];
        pick.forEach(k => { if (st[k]) ssCtx.vals[k] = st[k].value; });
        push(cfCard('SSL and security', A.security, el('div', { attrs: { id: 'cfs-box' } }), cfTable(['Setting', 'Value'], pick.filter(k => st[k]).map(k => [k, cat[k] && st[k].editable !== false ? el('span', {}, cfVal(st[k].value) + ' ', smallButton('Change', 'cfs-edit', k)) : st[k].value])), (sec.certificates || []).length ? cfTable(['Certificate', 'Hosts', 'Status', 'Valid days'], sec.certificates.map(c => [c.type, (c.hosts || []).join(', '), c.status, c.validity_days])) : null, muted('Health checks: ' + ((sec.healthchecks || []).length) + '. Managed headers and Page Shield are read too.')));
        push(emailCard(site, d)); grid[grid.length - 1].classList.add('cf-full');
        push(el('details', { class: 'card cf-full' }, el('summary', { text: 'All ' + Object.keys(st).length + ' zone settings' }), cfLink(':zone', 'Open this zone in Cloudflare'), cfTable(['Setting', 'Value', 'Changed'], Object.entries(st).map(([k, v]) => [k, v.value, v.modified_on]))));
        kids.push(el('div', { class: 'cf-grid' }, ...grid.map(c => foldCard(c, c.firstElementChild && c.firstElementChild.textContent === 'Zone'))));
        setContent(box, ...kids);
    }
    function renderCloudflareOverview(box, rows) {
        const yn = v => v ? 'yes' : 'NO';
        setContent(box, el('div', { class: 'card' }, el('p', {}, el('strong', { text: 'All sites' }), ' ', smallButton('Refresh all sites', 'cloudflare-refresh-all', 0, 'btn-primary'), ' ', muted('Choose a site in the header for its full page. Zones that are read are shown with what the review found and the email records that exist.')),
            cfTable(['Site', 'Zone', 'Read (UTC)', 'High', 'Medium', 'Low', 'MX', 'SPF', 'DMARC', 'Reports go to', 'Cloudflare DMARC'], rows.map(r => r.zone ? [r.name, r.zone + (r.external ? ' (not on Cloudflare)' : ''), r.fetched_at, r.counts.high, r.counts.medium, r.counts.low, yn(r.mx), yn(r.spf), yn(r.dmarc), (r.rua || []).join(', ') || '-', r.cf_dmarc === null ? '-' : (r.cf_dmarc ? 'on' : 'off')] : [r.name, r.note || 'Not read yet', r.fetched_at || '', '', '', '', '', '', '', '', ''])),
            el('p', {}, ...rows.filter(r => r.zone).map(r => el('button', { class: 'btn btn-sm btn-secondary', text: 'Open ' + r.name, attrs: { type: 'button' }, data: { action: 'cloudflare-open-site', id: r.site_id } }), ' '))));
    }
    // ---- email records: what exists (a valid DMARC record is simply active) and an editor for DMARC and SPF
    function emailCard(site, d) {
        const A = d.areas || {}, em = (A.email && A.email.data) || {}, pub = A.public_email && A.public_email.data, dns = (A.dns && A.dns.data && A.dns.data.records) || [], zone = d.zone ? d.zone.name : (pub ? pub.domain : '');
        let dmarc = null, spf = [], mx = false;
        if (pub) { dmarc = (pub.dmarc || [])[0] || null; spf = pub.spf || []; mx = (pub.mx || []).length > 0; }
        else dns.forEach(r => { const v = String(r.content || '').replace(/^"|"$/g, ''), n = String(r.name || '').toLowerCase(); if (r.type === 'MX' && n === zone) mx = true; if (r.type === 'TXT' && n === zone && /^v=spf1/i.test(v)) spf.push(v); if (r.type === 'TXT' && n === '_dmarc.' + zone && /^v=dmarc1/i.test(v)) dmarc = v; });
        const rua = (dmarc && (dmarc.match(/rua\s*=\s*([^;]+)/i) || [])[1] || '').split(',').map(x => x.trim().replace(/^mailto:/i, '')).filter(Boolean), pol = dmarc && (dmarc.match(/;\s*p\s*=\s*(\w+)/i) || [])[1];
        const cfNote = em.dmarc && em.dmarc.status === 'missing-dmarc-rua' && rua.length ? muted('Cloudflare\'s own DMARC dashboard is not receiving reports, because your record sends them to ' + rua.join(', ') + '. That is fine. Tick "Also send reports to Cloudflare\'s dashboard" in the editor to see them in both places.') : null;
        return el('div', { class: 'card' }, el('h4', { text: 'Email (DMARC and SPF)' + (pub ? ' - read from public DNS, this domain is not on Cloudflare' : '') }),
            el('p', { text: dmarc ? 'DMARC is active: policy ' + (pol || '?') + ', reports go to ' + (rua.join(', ') || 'nobody') + '.' : 'There is no DMARC record.' }), cfNote,
            el('p', { text: 'SPF: ' + (spf.length ? (spf.length > 1 ? spf.length + ' records (receivers treat that as an error): ' : '') + spf.join(' | ') : 'no record') + (mx ? '. The domain receives mail (MX).' : '. No MX record.') }),
            el('p', {}, el('button', { class: 'btn btn-sm btn-primary', text: 'Edit DMARC and SPF', attrs: { type: 'button' }, data: { action: 'email-edit', id: site.id } })), el('div', { attrs: { id: 'email-editor' } }));
    }
    const emFld = (label, node, hint) => el('div', { class: 'rb-field' }, el('label', { text: label }), node, hint ? muted(hint) : null);
    const emInput = (id, v, type) => { const i = el('input', { attrs: { id, type: type || 'text' } }); i.value = v === null || v === undefined ? '' : String(v); return i; };
    const emArea = (id, list, rows) => { const t = el('textarea', { attrs: { id, rows: String(rows || 3), spellcheck: 'false' } }); t.value = (list || []).join('\n'); return t; };
    const emSel = (id, opts, cur) => { const s2 = el('select', { attrs: { id } }, ...opts.map(([v, l]) => el('option', { text: l, attrs: { value: v } }))); s2.value = cur || ''; return s2; };
    const emChk = (id, label, on) => { const c = el('input', { attrs: { type: 'checkbox', id } }); c.checked = !!on; return el('label', { class: 'rb-opt' }, c, ' ' + label); };
    function renderEmailEditor(holder, site, st) {
        const m = st.dmarc, p = st.spf, f = m.fields, g = p.fields, ed = m.editable;
        const dm = el('div', { class: 'card' }, el('h4', { text: 'DMARC record (' + m.record + ')' }), m.note ? el('div', { class: 'alert alert-warn', text: m.note }) : null,
            emFld('Policy for mail that fails', emSel('em-p', [['none', 'none (only watch)'], ['quarantine', 'quarantine (spam folder)'], ['reject', 'reject (refuse it)']], f.p)),
            emFld('Policy for subdomains', emSel('em-sp', [['', 'same as the policy'], ['none', 'none'], ['quarantine', 'quarantine'], ['reject', 'reject']], f.sp)),
            emFld('Apply to this share of failing mail (percent)', emInput('em-pct', f.pct, 'number')),
            emFld('Send summary reports (rua) to, one address per line', emArea('em-rua', f.rua)),
            emFld('Send failure reports (ruf) to, one address per line', emArea('em-ruf', f.ruf), 'Most large receivers never send these.'),
            emFld('Failure report options (fo)', emSel('em-fo', [['', 'default (when everything fails)'], ['1', '1: when anything fails'], ['d', 'd: when DKIM fails'], ['s', 's: when SPF fails'], ['0', '0: only when everything fails']], f.fo)),
            emFld('DKIM alignment', emSel('em-adkim', [['', 'default (relaxed)'], ['r', 'relaxed'], ['s', 'strict']], f.adkim)), emFld('SPF alignment', emSel('em-aspf', [['', 'default (relaxed)'], ['r', 'relaxed'], ['s', 'strict']], f.aspf)),
            m.cloudflare_address ? emChk('em-cf', 'Also send reports to Cloudflare\'s dashboard (' + m.cloudflare_address + ')', f.cloudflare) : muted('Cloudflare\'s dashboard address is not available for this domain.'),
            el('p', {}, smallButton('Preview', 'email-preview', site.id), ' ', ed ? smallButton('Save to DNS', 'email-save', site.id, 'btn-primary') : null), el('div', { attrs: { id: 'em-out-dmarc' } }));
        dm.querySelector('[data-action="email-preview"]').dataset.kind = 'dmarc'; const sv = dm.querySelector('[data-action="email-save"]'); if (sv) sv.dataset.kind = 'dmarc';
        const sp = el('div', { class: 'card' }, el('h4', { text: 'SPF record (' + p.record + ')' }), p.note && !m.note ? el('div', { class: 'alert alert-warn', text: p.note }) : null,
            emFld('Allowed senders: services to include, one domain per line', emArea('sp-inc', g.includes), 'For example _spf.google.com or spf.protection.outlook.com. Each one uses a DNS lookup; SPF allows 10.'),
            emFld('Allowed IPv4 addresses or ranges, one per line', emArea('sp-ip4', g.ip4, 2)), emFld('Allowed IPv6 addresses or ranges, one per line', emArea('sp-ip6', g.ip6, 2)),
            emChk('sp-a', 'The site\'s own address (a)', g.a), emChk('sp-mx', 'The domain\'s mail servers (mx)', g.mx),
            emFld('Everything else is', emSel('sp-all', [['-all', '-all: refuse (strongest)'], ['~all', '~all: soft fail (suggest it is fake)'], ['?all', '?all: neutral']], g.all), 'Now using ' + (g.lookups || 0) + ' of 10 DNS lookups.'),
            el('p', {}, smallButton('Preview', 'email-preview', site.id), ' ', ed ? smallButton('Save to DNS', 'email-save', site.id, 'btn-primary') : null), el('div', { attrs: { id: 'em-out-spf' } }));
        sp.querySelectorAll('[data-action]').forEach(b => { b.dataset.kind = 'spf'; });
        setContent(holder, dm, sp);
    }
    const emailFields = kind => {
        const v = id => document.getElementById(id), lines = id => v(id).value.split(/\r?\n/).map(x => x.trim()).filter(Boolean);
        if (kind === 'dmarc') return { p: v('em-p').value, sp: v('em-sp').value, pct: Number(v('em-pct').value || 100), rua: lines('em-rua'), ruf: lines('em-ruf'), fo: v('em-fo').value, adkim: v('em-adkim').value, aspf: v('em-aspf').value, cloudflare: v('em-cf') ? v('em-cf').checked : null };
        return { includes: lines('sp-inc'), ip4: lines('sp-ip4'), ip6: lines('sp-ip6'), a: v('sp-a').checked, mx: v('sp-mx').checked, all: v('sp-all').value };
    };
    async function emailSend(t, preview) {
        const kind = t.dataset.kind, out = document.getElementById('em-out-' + kind);
        if (!preview && !confirm('Write this ' + kind.toUpperCase() + ' record to the domain\'s DNS at Cloudflare now? The old record is kept in the log and you can undo it from the Sites page.')) return;
        try {
            const r = await apiRequest('POST', '/sites/' + encodeURIComponent(t.dataset.id) + '/cloudflare/email', { kind, fields: emailFields(kind), preview });
            setContent(out, el('p', { class: 'text-muted', text: r.same ? 'This is what the record says now.' : (preview ? 'The record would be:' : 'Saved. The record is now:') }), el('pre', { class: 'rb-pre', text: r.content }), ...(r.warnings || []).map(w => el('div', { class: 'alert alert-warn', text: w })), r.from ? muted('It was: ' + r.from) : null);
            if (!preview) { showToast(r.message || 'Saved'); loadCloudflareConsole(); }
        } catch (e) { setContent(out, el('div', { class: 'alert alert-error', text: e.message })); }
    }
    const loadCloudflareConsole = async () => {
        const box = document.getElementById('cloudflare-console'); if (!box) return;
        if (!isAdmin()) { setContent(box, muted('Only administrators can see this page.')); return; }
        setContent(box, muted('Loading…'));
        if (!siteId) { try { renderCloudflareOverview(box, (await apiRequest('GET', '/cloudflare/overview')).sites || []); } catch (e) { setContent(box, el('div', { class: 'alert alert-error', text: e.message })); } return; }
        const site = siteList.find(x => x.id === Number(siteId)); if (!site) return;   // loadSiteOptions calls this again when the list arrives
        try { renderCloudflareConsole(box, site, await apiRequest('GET', '/sites/' + encodeURIComponent(siteId) + '/cloudflare/console')); } catch (e) { setContent(box, el('div', { class: 'alert alert-error', text: e.message })); }
    };
    const SEV_BADGE = { high: 'badge-bad', medium: '', low: '', info: '' };
    function cfFindings(site, review, only) {
        const f = (review.findings || []).filter(x => !only || only.includes(x.area)); if (!f.length) return null;
        return el('div', { class: 'card cf-review' }, el('h4', { text: 'Review: ' + f.length + ' thing' + (f.length === 1 ? '' : 's') + ' to look at' }),
            ...f.map(x => el('div', { class: 'cf-finding' }, el('p', {}, el('span', { class: 'badge ' + (SEV_BADGE[x.severity] || ''), text: x.severity }), ' ', el('strong', { text: x.title })), el('p', { class: 'text-muted', text: x.why }), x.evidence ? el('p', {}, el('code', { text: x.evidence })) : null,
                el('p', {}, x.fix ? (/_edit$/.test(x.fix) ? el('button', { class: 'btn btn-sm btn-primary', text: 'Open the editor', attrs: { type: 'button' }, data: { action: 'email-edit', id: site.id } }) : el('button', { class: 'btn btn-sm btn-primary', text: 'Fix it', attrs: { type: 'button' }, data: { action: 'cloudflare-fix', id: site.id, fix: x.fix } })) : null, ' ', el('button', { class: 'btn btn-sm btn-secondary', text: 'Hide', attrs: { type: 'button' }, data: { action: 'cloudflare-hide', id: site.id, rule: x.rule } })))));
    }
    /** d.rows = CloudflareRules::everywhere: every redirect on the Cloudflare account, domains that are not sites here included. */
    function renderRedirectAll(box, d) {
        const rows = d.rows || [], real = rows.filter(r => r.kind === 'rule' || r.kind === 'page rule'), quiet = rows.filter(r => r.kind === 'none').map(r => r.zone), bad = rows.filter(r => r.kind === 'error');
        setContent(box, foldCard(el('div', { class: 'card' }, el('h4', { text: 'Redirects on every domain in Cloudflare' }), el('p', { class: 'text-muted', text: 'Read now from the whole account, including domains that are not sites in Sitewright. Read only.' }), cfLink('bulk-redirects', 'Manage redirects'),
            real.length ? cfTable(['Domain', 'Site here', 'Kind', 'Rule', 'When', 'Goes to', 'State'], real.map(r => [r.zone, r.site || 'not a site here', r.kind, r.what || '-', r.when, r.to || '-', r.enabled ? 'on' : 'off'])) : muted('No redirects found.'),
            bad.length ? el('div', { class: 'alert alert-warn', text: 'Not read: ' + bad.map(r => r.zone + ' (' + r.what.replace(/^Not read: /, '') + ')').join('; ') }) : null,
            quiet.length ? muted('No redirects on: ' + quiet.join(', ') + '.') : null, el('p', {}, smallButton('Read again', 'redirect-all-read', 0))), false, el('span', { class: 'badge', text: real.length + ' redirect' + (real.length === 1 ? '' : 's') })));
    }
    const loadRedirectAll = () => { const box = document.getElementById('redirect-all'); if (!box) return; if (!isAdmin()) { setContent(box); return; } setContent(box, foldCard(el('div', { class: 'card' }, el('h4', { text: 'Redirects on every domain in Cloudflare' }), cfLink('bulk-redirects', 'Manage redirects'), muted('Domains that redirect elsewhere but are not sites in Sitewright are listed here too.'), el('p', {}, smallButton('Read every domain', 'redirect-all-read', 0))), false)); };
    const loadRedirectCf = async () => {
        const box = document.getElementById('redirect-cf'); if (!box) return;
        if (!siteId || !isAdmin()) { setContent(box); return; }
        try {
            const d = await apiRequest('GET', '/sites/' + encodeURIComponent(siteId) + '/cloudflare/console'), rl = d.areas && d.areas.rules && d.areas.rules.data, site = siteList.find(x => x.id === Number(siteId)) || { id: siteId };
            if (!d.configured) { setContent(box); return; }
            if (!rl) { setContent(box, foldCard(el('div', { class: 'card' }, el('h4', { text: 'Rules at Cloudflare for this site' }), cfLink(':zone/rules/overview', 'Manage rules'), muted(d.fetched_at ? 'Cloudflare\'s rules were not read for this site' + (d.areas && d.areas.rules && d.areas.rules.error ? ': ' + d.areas.rules.error : '.') : 'Nothing has been read from Cloudflare for this site yet.'), el('p', {}, smallButton('Read Cloudflare now', 'cloudflare-refresh', siteId, 'btn-primary'))), false)); return; }
            const rows = []; Object.entries(rl.phases || {}).forEach(([k, ph]) => (ph.rules || []).forEach(r => rows.push([k.replace(/_/g, ' '), r.description || '(no description)', r.action, r.enabled ? 'on' : 'off', r.expression])));
            setContent(box, foldCard(el('div', { class: 'card' }, el('h4', { text: 'Rules at Cloudflare for this site' }), cfLink(':zone/rules/overview', 'Manage rules'), el('div', { attrs: { id: 'cfr-box' } }), rows.length ? cfTable(['Kind', 'Description', 'Action', 'State', 'When'], rows) : muted('No rules in redirects, cache, firewall, transform, origin, rate limiting or error pages.'), (rl.page_rules || []).length ? cfTable(['Page rule', 'Status', 'Actions'], rl.page_rules.map(p => [(p.targets || []).join(', '), p.status, (p.actions || []).map(a => a.id).join(', ')])) : muted('No page rules.'), muted('Rules Sitewright made can be changed here; the others are shown and never touched. Cloudflare answers these before the site is asked. Saved copy from ' + (d.fetched_at || 'never') + ' UTC (Cloudflare page, Refresh now).')), false, el('span', { class: 'badge', text: rows.length + ' rule' + (rows.length === 1 ? '' : 's') })), cfFindings(site, d.review || {}, ['rules']));
            loadCfRedirects(site.id).catch(() => {});
        } catch (e) { setContent(box); }
    };
    const loadRobots = async () => {
        const box = document.getElementById('robots-manager'); if (!box) return;
        if (!siteId || !isAdmin()) { setContent(box, muted(isAdmin() ? 'Choose a site in the header.' : 'Only administrators can manage robots.txt.')); return; }
        setContent(box, muted('Loading… (reading the site\'s live robots.txt and, if it uses Cloudflare, its settings)'));
        const site = siteList.find(x => x.id === Number(siteId)); if (!site) return;   // the site list is still loading: loadSiteOptions calls this again when it arrives
        try { const d = await apiRequest('GET', '/sites/' + encodeURIComponent(siteId) + '/robots'); let cf = null; try { cf = await apiRequest('GET', '/sites/' + encodeURIComponent(siteId) + '/cloudflare/console'); if (!cf.configured) cf = null; } catch (e) { cf = null; } renderRobots(box, site, d, cf); } catch (e) { setContent(box, el('div', { class: 'alert alert-error', text: e.message })); }
    };
    const robotsForm = () => ({
        mode: (document.querySelector('input[name="rb-mode"]:checked') || {}).value || 'full', platform_rules: document.getElementById('rb-platform').checked, block_paths: document.getElementById('rb-block').value, allow_paths: document.getElementById('rb-allow').value,
        ai: (document.querySelector('input[name="rb-ai"]:checked') || {}).value || 'allow', ai_agents: document.getElementById('rb-agents').value, block_agents: document.getElementById('rb-bots').value, crawl_delay: Number(document.getElementById('rb-delay').value) || 0,
        auto_sitemaps: document.getElementById('rb-auto-sm').checked, sitemaps: document.getElementById('rb-sitemaps').value, extra: document.getElementById('rb-extra').value });

    // ------------------------------------------------------------------ Discourse SEO tools (the admin API; each change logged and undoable)
    const DSET_HELP = { allow_index_in_robots_txt: 'Off tells search engines to stay away from the whole forum.', login_required: 'On hides the forum from visitors and search engines.' };
    function renderDiscourseSettings(container, site, d) {
        const rows = (d.settings || []).map(x => {
            const input = x.type === 'bool' ? el('select', { attrs: { id: 'dts-' + x.name, 'aria-label': x.name } }, el('option', { text: 'on (true)', attrs: { value: 'true' } }), el('option', { text: 'off (false)', attrs: { value: 'false' } })) : el('input', { attrs: { id: 'dts-' + x.name, type: 'text', maxlength: '500', 'aria-label': x.name } });
            input.value = x.value;
            return el('div', { class: 'dt-setting' }, el('strong', { text: x.name }), x.changed ? el('span', { class: 'badge', text: 'changed from default' }) : null, x.description ? muted(x.description) : null, DSET_HELP[x.name] ? el('small', { class: 'text-muted', text: DSET_HELP[x.name] }) : null,
                el('div', { class: 'dt-row' }, input, smallButton('Save', 'discourse-setting-save', x.name, 'btn-primary')), x.changed ? muted('Default: ' + (x.default || '(empty)')) : null);
        });
        setContent(container, el('h4', { text: 'Search settings' }), muted('The forum\'s own settings that matter for search. Each change is shown here first, kept with the old value and can be undone below.'), ...(rows.length ? rows : [muted('The forum has none of the settings Sitewright manages.')]));
    }
    function renderDiscoursePermalinks(container, site, d) {
        const type = el('select', { attrs: { id: 'dtp-type', 'aria-label': 'Goes to' } }, ...(d.types || []).map(t => el('option', { text: { topic_id: 'a topic (its number)', post_id: 'a post (its number)', category_id: 'a category (its number)', tag_name: 'a tag (its name)', user_id: 'a user (their number)', external_url: 'an address' }[t] || t, attrs: { value: t } })));
        const rows = (d.permalinks || []).map(p => el('tr', {}, el('td', { class: 'break-all', text: p.url }), el('td', { text: p.kind }), el('td', { class: 'break-all', text: p.target }), el('td', {}, smallButton('Remove', 'discourse-permalink-remove', p.id, 'btn-danger'))));
        setContent(container, el('h4', { text: 'Permalinks (the forum\'s redirects)' }), muted('An old path on the forum that now goes to a topic, category, tag or address. The old path must start with /.'),
            el('div', { class: 'dt-row' }, el('input', { attrs: { id: 'dtp-url', type: 'text', maxlength: '300', placeholder: '/old-page', 'aria-label': 'Old path' } }), type, el('input', { attrs: { id: 'dtp-value', type: 'text', maxlength: '500', placeholder: '42', 'aria-label': 'Where it goes' } }), smallButton('Add', 'discourse-permalink-add', site.id, 'btn-primary')),
            rows.length ? tableOf(['Old path', 'Goes to', 'Which', ''], rows) : muted('No permalinks yet.'));
    }
    function renderDiscourseReports(container, site, d) {
        const HOURS = { 0: 'only when I ask', 6: 'every 6 hours', 12: 'every 12 hours', 24: 'every day', 72: 'every 3 days', 168: 'every week' };
        const timer = el('select', { attrs: { id: 'dt-timer', 'aria-label': 'Refresh the reports' }, data: { change: 'discourse-timer' } }, ...(d.choices || [0, 6, 12, 24, 72, 168]).map(h => el('option', { text: HOURS[h] || (h + ' hours'), attrs: { value: String(h) } })));
        timer.value = String(Number(d.refresh_hours) || 0);
        const blocks = Object.keys(d.reports || {}).map(k => {
            const r = d.reports[k]; const rows = (r.rows || []).slice(0, 30).map(row => el('tr', {}, ...row.map(c => el('td', { class: 'break-all', text: c === null || c === undefined ? '' : String(c) }))));
            return el('div', {}, el('h5', { text: r.label }), r.error ? el('div', { class: 'alert alert-error', text: r.error }) : null, r.fetched_at ? el('small', { class: 'text-muted', text: 'Read ' + r.fetched_at + ' UTC' }) : null,
                rows.length ? el('div', { class: 'scroll-box scroll-tall' }, tableOf(r.columns || [], rows)) : muted(r.fetched_at ? 'Nothing in the last 30 days.' : 'Not read yet.'));
        });
        setContent(container, el('h4', { text: 'What members search for, and who visits' }), muted('The forum\'s own reports for the last 30 days, kept in Sitewright: opening this asks the forum nothing. Searches that find nothing are topics your forum could answer.'),
            el('p', {}, smallButton('Read the reports now', 'discourse-reports-refresh', site.id, 'btn-primary'), ' ', el('label', { class: 'inline-label' }, 'Refresh on its own: ', timer)), ...blocks);
    }
    function renderDiscourseChanges(container, site, d) {
        const rows = (d.changes || []).map(c => el('li', {}, c.kind + ' ' + c.target + ' | ' + c.at + ' UTC by ' + (c.by || 'unknown') + ' ', c.undone_at ? el('span', { class: 'badge', text: 'undone' }) : smallButton('Undo', 'discourse-change-undo', c.id)));
        setContent(container, ...(rows.length ? [el('h4', { text: 'Changes Sitewright made on the forum' }), el('ul', {}, ...rows)] : []));
    }

    const CLARITY_PART = { all: 'Totals for the last 24 hours', URL: 'By page', Source: 'By source' };
    /**
     * A site's Microsoft Clarity connection. d = {connected, status, error, last_pull_at, day, pulls:{all|URL|Source: [{metricName, information:[{key: plain value}]}]}}. What Clarity returned is shown as it is,
     * one small table per metric (the first rows), because Clarity decides the field names. The token is only ever typed here and never shown.
     */
    function renderClarity(container, site, d, canAdmin) {
        const nodes = [el('h4', { text: 'Microsoft Clarity: ' + site.name })];
        if (!d.connected) nodes.push(muted('Clarity records how visitors behave on a page (scrolling, clicks that go nowhere, time spent). It runs as a script in the visitor\'s browser, so an ad blocker can hide some visitors from it: use it to see behaviour, not to count visitors. In Clarity, as the project administrator: Settings, Data Export, Generate new API token, and enter it below. Sitewright makes one daily read of three requests (Clarity allows 10 a day) and keeps what it gets.'));
        else {
            if (d.status === 'error' && d.error) nodes.push(el('div', { class: 'alert alert-error', text: d.error }));
            nodes.push(el('p', {}, d.day ? el('strong', { text: 'Last kept: ' + d.day + ' (UTC)' }) : el('strong', { text: 'Nothing kept yet' }), ' ', el('small', { class: 'text-muted', text: d.last_pull_at ? 'read ' + d.last_pull_at + ' UTC' : 'waiting for the first read' })));
            for (const key of ['all', 'URL', 'Source']) {
                const metrics = (d.pulls || {})[key]; if (!metrics) continue;
                nodes.push(el('h5', { text: CLARITY_PART[key] }));
                if (!metrics.length) { nodes.push(muted('Clarity returned nothing for this.')); continue; }
                for (const m of metrics) {
                    const rows = (m.information || []).slice(0, 10), cols = [...new Set(rows.flatMap(r => Object.keys(r)))].slice(0, 8);
                    nodes.push(el('p', {}, el('strong', { text: m.metricName })));
                    nodes.push(rows.length ? tableOf(cols, rows.map(r => el('tr', {}, ...cols.map(c => el('td', { class: 'break-all', text: r[c] === null || r[c] === undefined ? '–' : String(r[c]) }))))) : muted('No rows.'));
                }
            }
            if (canAdmin) nodes.push(el('p', {}, smallButton('Read what is missing today', 'clarity-pull', site.id, 'btn-primary'), ' ', smallButton('Disconnect', 'clarity-disconnect', site.id)));
        }
        if (canAdmin) {
            const form = el('form', { class: 'form', attrs: { id: 'clarity-form', autocomplete: 'off' }, data: { id: site.id } },
                el('div', { class: 'form-row' }, el('label', { text: 'API token ', attrs: { for: 'clarity-token' } }, el('input', { attrs: { id: 'clarity-token', type: 'password', required: 'required', maxlength: '4000', autocomplete: 'new-password' } }))),
                muted('Stored encrypted and never shown again. Saving it replaces any token stored before and reads Clarity once now.'), el('button', { class: 'btn btn-primary', text: d.connected ? 'Replace the token' : 'Connect', attrs: { type: 'submit' } }));
            const det = el('details', {}, el('summary', { text: d.connected ? 'Change the token' : 'Connect' }), form); if (!d.connected) det.setAttribute('open', 'open'); nodes.push(det);
        }
        setContent(container, ...nodes); addClose(container);
    }

    const PIWIGO_COUNTS = [['photos', 'Photos'], ['albums', 'Albums'], ['tags', 'Tags'], ['users', 'Users'], ['comments', 'Comments'], ['comments_waiting', 'Comments waiting for approval']];
    const yesNo = v => v === true ? 'Yes' : v === false ? 'No' : 'Unknown';
    /**
     * A site's Piwigo gallery connection. d = {connected, state, error, fetched_at, data} from /sites/{id}/piwigo; data = {version, need_update, extensions_need_update,
     * plugins:[{name,version,state}], counts:{}, first_date}. The key is never shown; the form only ever sends it.
     */
    const PLUGIN_COUNTS = [['photos', 'Photos'], ['photos_public', 'Public photos'], ['photos_private', 'Not public'], ['albums', 'Albums'], ['photos_without_comment', 'Photos without a description']];
    const PLUGIN_CONSENTS = { read: 'read 404s and counts', sitemap: 'publish the image sitemap', seo_tags: 'add Open Graph and structured data', redirects: 'redirect old addresses to pages on the gallery', media_write: 'write approved photo titles, descriptions and tags', noindex: 'ask search engines not to index listed pages', robots: 'write robots.txt' };
    /** The Sitewright plugin installed in a gallery: pairing, what it reports, and which switches the gallery's administrator turned on (Sitewright never turns them on). p = PiwigoPlugin::status. */
    function piwigoPluginNodes(site, p) {
        const nodes = [el('h5', { text: 'Sitewright plugin for Piwigo' })];
        nodes.push(el('p', {}, el('a', { class: 'btn', text: 'Download the plugin (zip)', attrs: { href: (pluginInfo.data && pluginInfo.data.piwigo && pluginInfo.data.piwigo.zip) || 'https://github.com/ghostinator/Sitewright/releases', target: '_blank', rel: 'noopener noreferrer' } }), ' ', muted('Unzip it and copy the sitewright folder into the gallery\'s plugins folder (needs PHP 8.0 or newer).')));
        if (!p.paired) nodes.push(muted('Optional. Install the Sitewright plugin in the gallery (Piwigo, Administration, Plugins) to let Sitewright see which pages visitors do not find, publish an image sitemap and add sharing tags and structured data. Everything is off until the gallery administrator turns it on in the plugin settings. In Piwigo, press Generate secret on that page and paste the secret here.'));
        else {
            if (p.last_status === 'error' && p.last_error) nodes.push(el('div', { class: 'alert alert-error', text: p.last_error }));
            nodes.push(el('p', {}, el('strong', { text: 'Plugin ' + (p.version || 'not read yet') }), ' ', el('span', { class: 'badge' + (p.last_status === 'ok' ? ' badge-ok' : p.last_status === 'error' ? ' badge-bad' : ''), text: p.last_status === 'ok' ? 'Working' : p.last_status === 'error' ? 'Problem' : 'Waiting' }),
                p.fetched_at ? el('small', { class: 'text-muted', text: ' checked ' + p.fetched_at + ' UTC' }) : null));
            nodes.push(el('p', {}, ...Object.keys(PLUGIN_CONSENTS).flatMap((k, n) => [n ? ' ' : null, el('span', { class: 'badge' + (p.features && p.features[k] ? ' badge-ok' : ''), text: k + ': ' + (p.features && p.features[k] ? 'on' : 'off'), attrs: { title: PLUGIN_CONSENTS[k] } })])));
            nodes.push(muted('These switches are turned on in Piwigo (Administration, Plugins, Sitewright), never from here.'));
            if (p.inventory) {
                const rows = PLUGIN_COUNTS.filter(([k]) => p.inventory[k] !== undefined).map(([k, l]) => el('tr', {}, el('th', { text: l, attrs: { scope: 'row' } }), el('td', { text: fmtInt(p.inventory[k]) })));
                if (rows.length) nodes.push(el('div', { class: 'table-wrap' }, el('table', { class: 'data-table' }, el('tbody', {}, ...rows))));
            }
            if (p.sitemap_url && /^https?:\/\//i.test(p.sitemap_url)) nodes.push(el('p', {}, 'Sitemap: ', el('a', { text: p.sitemap_url, attrs: { href: p.sitemap_url, target: '_blank', rel: 'noopener noreferrer' } })));
            nodes.push(el('p', {}, smallButton('Check the plugin now', 'piwigo-plugin-check', site.id, 'btn-primary'), ' ', smallButton('Unpair', 'piwigo-plugin-unpair', site.id)));
        }
        const form = el('form', { class: 'form', attrs: { id: 'piwigo-plugin-form', autocomplete: 'off' }, data: { id: site.id } },
            el('div', { class: 'form-row' }, el('label', { text: 'Plugin secret (64 characters) ', attrs: { for: 'piwigo-plugin-secret' } }, el('input', { attrs: { id: 'piwigo-plugin-secret', type: 'password', required: 'required', maxlength: '80', autocomplete: 'new-password' } }))),
            muted('Stored encrypted and never shown again. Saving replaces any secret stored before.'), el('button', { class: 'btn btn-primary', text: p.paired ? 'Replace the secret' : 'Pair', attrs: { type: 'submit' } }));
        const det = el('details', {}, el('summary', { text: p.paired ? 'Change the secret' : 'Pair with the plugin' }), form);
        if (!p.paired) det.setAttribute('open', 'open');
        nodes.push(det);
        return nodes;
    }
    function renderPiwigoPlugin(container, site, p) { setContent(container, ...piwigoPluginNodes(site, p)); addClose(container); }

    function renderPiwigo(container, site, d) {
        const nodes = [el('h4', { text: 'Piwigo gallery: ' + site.name })];
        if (!d.connected) nodes.push(muted('Connect the gallery\'s API (no plugin to install) and Sitewright reads, with GET requests only: the Piwigo version, whether Piwigo or an extension needs an update, the plugins, and photo, album, tag, user and comment counts. In Piwigo, as an administrator: Profile, API keys, create a key (Piwigo 14 or newer). Piwigo shows an ID and a secret; enter both here.'));
        else {
            if (d.state === 'error' && d.error) nodes.push(el('div', { class: 'alert alert-error', text: d.error }));
            if (d.data) {
                const x = d.data;
                nodes.push(el('p', {}, el('strong', { text: 'Piwigo ' + x.version }), ' ', el('span', { class: 'badge' + (x.need_update === true ? ' badge-bad' : x.need_update === false ? ' badge-ok' : ''), text: x.need_update === true ? 'An update is available' : x.need_update === false ? 'Up to date' : 'Update status unknown' }),
                    d.fetched_at ? el('small', { class: 'text-muted', text: ' read ' + d.fetched_at + ' UTC' }) : null));
                nodes.push(el('p', {}, el('strong', { text: 'Plugin, theme or language updates waiting: ' }), el('span', { class: 'badge' + (x.extensions_need_update === true ? ' badge-bad' : ''), text: yesNo(x.extensions_need_update) })));
                const rows = PIWIGO_COUNTS.filter(([k]) => x.counts && x.counts[k] !== undefined).map(([k, l]) => el('tr', {}, el('th', { text: l, attrs: { scope: 'row' } }), el('td', { text: fmtInt(x.counts[k]) })));
                if (rows.length) nodes.push(el('h5', { text: 'Gallery' }), el('div', { class: 'table-wrap' }, el('table', { class: 'data-table' }, el('tbody', {}, ...rows))), x.first_date ? muted('First photo added ' + x.first_date + '.') : null);
                const on = (x.plugins || []).filter(p => p.state === 'active');
                if ((x.plugins || []).length) nodes.push(muted(on.length + ' of ' + x.plugins.length + ' plugins active: ' + on.map(p => p.name + (p.version ? ' ' + p.version : '')).join(', ')));
            } else nodes.push(muted(d.state === 'unknown' ? 'Reading the gallery…' : 'Nothing read yet.'));
            nodes.push(el('p', {}, smallButton('Check now', 'piwigo-check', site.id, 'btn-primary'), ' ', smallButton('Disconnect', 'piwigo-disconnect', site.id)));
        }
        const form = el('form', { class: 'form', attrs: { id: 'piwigo-form', autocomplete: 'off' }, data: { id: site.id } },
            el('div', { class: 'form-row' }, el('label', { text: 'Key ID (starts with pkid-) ', attrs: { for: 'piwigo-key-id' } }, el('input', { attrs: { id: 'piwigo-key-id', required: 'required', maxlength: '60', autocomplete: 'off' } })),
                el('label', { text: 'Secret ', attrs: { for: 'piwigo-key' } }, el('input', { attrs: { id: 'piwigo-key', type: 'password', required: 'required', maxlength: '120', autocomplete: 'new-password' } }))),
            muted('Both parts are needed: Piwigo does not accept the secret alone. They are stored encrypted, together, and the secret is never shown again. Saving replaces any key stored before.'), el('button', { class: 'btn btn-primary', text: d.connected ? 'Replace the key' : 'Connect', attrs: { type: 'submit' } }));
        const det = el('details', {}, el('summary', { text: d.connected ? 'Change the key' : 'Connect' }), form);
        if (!d.connected) det.setAttribute('open', 'open');
        if (d.connected) nodes.push(el('p', {}, smallButton('Open the photos and suggestions', 'piwigo-workspace', site.id, 'btn-primary'), el('small', { class: 'text-muted', text: ' They are on the Image SEO page, in their own cards.' })));
        nodes.push(det);
        if (d.plugin) nodes.push(...piwigoPluginNodes(site, d.plugin));
        setContent(container, ...nodes); addClose(container);
    }

    /** What Sitewright can change at Cloudflare for a site (administrators): each fix shows the exact change before it is pressed. d = CloudflareFixes::panel. */
    const CF_STATUS = { todo: ['To do', ''], done: ['Done', 'badge-ok'], covered: ['Already covered', 'badge-ok'], setup: ['Needs your addresses', ''] };
    function renderCloudflare(container, site, d) {
        const nodes = [el('h4', { text: 'Cloudflare: ' + site.name }), muted('Sitewright changes Cloudflare only when you press a button below, with the separate token for changes. It shows the exact setting or rule first, writes the old value to the Audit Log and lets you undo it. A challenge is the strongest rule it adds; it never edits a rule it did not create.')];
        if (d.error) nodes.push(el('div', { class: 'alert alert-error', text: d.error }));
        if (d.zone) nodes.push(el('p', {}, el('strong', { text: 'Zone ' + d.zone.name }), d.platform ? el('small', { class: 'text-muted', text: ' | built with ' + d.platform }) : null));
        if (d.ips) {
            const ip = d.ips, own = el('textarea', { attrs: { id: 'cf-ips-own', rows: '3', maxlength: '2000', placeholder: 'One address or range per line, for example 203.0.113.5' } }); own.value = ip.own || '';
            const modes = [['global', 'Use the global list (Settings, Integrations)'], ['site', 'Use only this site\'s own list'], ['both', 'Use the global list and this site\'s own list'], ['none', 'No addresses skip security on this site']];
            const radios = modes.map(([v, l]) => { const r = el('input', { attrs: { type: 'radio', name: 'cf-ip-mode', value: v } }); if (ip.mode === v) r.checked = true; return el('label', { class: 'cf-mode' }, r, ' ' + l); });
            nodes.push(el('div', { class: 'card' }, el('h5', { text: 'Addresses that skip security on this site' }), muted('Your own addresses (an office, a home line, your servers) can skip Cloudflare\'s firewall, bot and rate-limit protections and the login challenge. Pick where this site gets them from; the rule itself is added or updated below only when you press its button.'),
                ...radios.flatMap(r => [r, el('br')]), el('label', { text: 'This site\'s own addresses', attrs: { for: 'cf-ips-own' } }), own,
                muted('Global list: ' + (ip.global ? ip.global.replace(/\s+/g, ' ') : 'none yet') + ' (change it in Settings, Integrations). In use now: ' + ((ip.effective || []).length ? ip.effective.join(', ') : 'nothing') + '.' + ((ip.rejected || []).length ? ' Not accepted: ' + ip.rejected.join(', ') + '.' : '')),
                el('p', {}, smallButton('Save the addresses', 'cloudflare-ips-save', site.id, 'btn-primary'))));
        }
        for (const f of d.fixes || []) {
            const st = CF_STATUS[f.status] || [f.status, ''], c = f.change || {};
            const what = c.setting !== undefined ? el('p', {}, el('code', { text: c.setting }), ' ', fmtCf(c.from), ' \u2192 ', el('strong', { text: fmtCf(c.to) }))
                : el('div', {}, ...(c.rules || []).map(r => el('p', {}, el('strong', { text: (r.action === 'managed_challenge' ? 'Managed Challenge' : r.action === 'set_cache_settings' ? (r.action_parameters && r.action_parameters.cache ? 'Cache' : 'Do not cache') : r.action) + ': ' }), el('code', { class: 'break-all', text: r.expression }))));
            nodes.push(el('div', { class: 'card' }, el('h5', {}, f.label, ' ', el('span', { class: 'badge ' + st[1], text: st[0] })), muted(f.why),
                f.status === 'todo' ? el('div', {}, f.note ? muted(f.note) : null, what, el('p', { class: 'alert alert-warn', text: 'Risk: ' + f.risk }), el('p', {}, smallButton('Apply', 'cloudflare-apply', f.id, 'btn-primary'), f.apply_all ? ' ' : null, f.apply_all ? smallButton('Apply to every site', 'cloudflare-apply-all', f.id) : null)) : (f.note ? muted(f.note) : null)));
        }
        const ch = d.changes || [];
        if (ch.length) nodes.push(el('h5', { text: 'Changes Sitewright made' }), el('ul', {}, ...ch.map(x => el('li', {}, x.label + ' on ' + x.zone + ', ' + x.at + ' UTC by ' + (x.by || 'unknown') + ' ', x.undone_at ? el('span', { class: 'badge', text: 'undone' }) : smallButton('Undo', 'cloudflare-undo', x.id)))));
        setContent(container, ...nodes); addClose(container);
    }
    const fmtCf = v => v !== null && typeof v === 'object' ? JSON.stringify(v) : String(v);

    const PHOTO_ISSUES = { title: 'title is the file name', description: 'no description', tags: 'no tags' };
    /**
     * A gallery's photos that need attention. data = {summary:{total,title,description,tags,tags_known,scanned_at}, items:[{id,name,file,issues,page_url}]}; state = {issue, offset, limit}.
     * Read-only: each photo links to its edit page in Piwigo.
     */
    /** A tick-box in the photo table changed: the header box ticks every row; a row box updates the header box. @return {boolean} true when it was one of them */
    function pickPhotos(t) {
        const pk = t.closest && t.closest('#piwigo-photos .photo-pick-all, #piwigo-photos .photo-pick'); if (!pk) return false;
        const all = document.querySelector('#piwigo-photos .photo-pick-all'), boxes = [...document.querySelectorAll('#piwigo-photos .photo-pick')];
        if (pk === all) boxes.forEach(c => { c.checked = all.checked; }); else { all.checked = boxes.every(c => c.checked); all.indeterminate = !all.checked && boxes.some(c => c.checked); }
        return true;
    }
    const PHOTO_PAGE_SIZES = [10, 25, 50, 100, 200];
    function renderPiwigoPhotos(container, site, data, state = { issue: 'any', offset: 0, limit: 50 }) {
        const s = data.summary, items = data.items || [], head = [el('h4', { text: 'Photos that need attention' })];
        if (!s.scanned_at) return setContent(container, ...head, muted('Not read yet. Sitewright can list the photos whose title is only the file name, that have no description, or that have no tags, with a link to edit each one in Piwigo. It only reads; nothing in the gallery is changed.'), el('p', {}, smallButton('Read the photos', 'piwigo-scan', site.id, 'btn-primary')));
        const albumName = ((data.albums || []).find(a => a.id === Number(data.album)) || {}).name;
        const HOURS = { 0: 'only when I ask', 6: 'every 6 hours', 12: 'every 12 hours', 24: 'every day', 72: 'every 3 days', 168: 'every week' };
        const timer = el('select', { attrs: { id: 'piwigo-scan-timer', 'aria-label': 'Refresh the photo list' }, data: { change: 'piwigo-scan-timer' } }, ...(data.scan_choices || [0, 6, 12, 24, 72, 168]).map(h => el('option', { text: HOURS[h] || (h + ' hours'), attrs: { value: String(h) } })));
        timer.value = String(Number(data.scan_hours) || 0);
        const sel = el('select', { attrs: { id: 'piwigo-issue', 'aria-label': 'Show' }, data: { change: 'piwigo-issue' } }, ...[['any', 'Any issue'], ['title', 'Title is the file name'], ['description', 'No description'], ['tags', 'No tags']].map(([v, l]) => el('option', { text: l, attrs: { value: v } })));
        sel.value = state.issue;
        const base = String(site.base_url || '').replace(/\/+$/, '');
        const rows = items.map(i => el('tr', {}, el('td', {}, el('input', { class: 'photo-pick', attrs: { type: 'checkbox', value: String(i.id), 'aria-label': 'Select ' + (i.name || i.file || ('photo ' + i.id)) } })), el('td', { class: 'pwg-photo-cell' }, thumbImg(i.thumb_url, 'sg-thumb'), el('div', { class: 'break-all' }, el('strong', { text: i.name || i.file || ('Photo ' + i.id) }), i.file && i.name !== i.file ? el('br') : null, i.file && i.name !== i.file ? el('small', { class: 'text-muted', text: i.file }) : null)),
            el('td', {}, ...String(i.issues || '').split(',').filter(Boolean).flatMap((k, n) => [n ? ' ' : null, el('span', { class: 'badge', text: PHOTO_ISSUES[k] || k })])),
            el('td', {}, el('a', { text: 'Edit in Piwigo', attrs: { href: base + '/admin.php?page=photo-' + encodeURIComponent(String(i.id)), target: '_blank', rel: 'noopener noreferrer' } }), i.page_url ? ' ' : null, i.page_url ? el('a', { text: 'View', attrs: { href: i.page_url, target: '_blank', rel: 'noopener noreferrer' } }) : null)));
        const shown = state.issue === 'any' ? (Number(s.title) + Number(s.description) + (s.tags_known ? Number(s.tags) : 0) > 0) : true;
        const matched = Number(data.matched) || 0, pages = Math.max(1, Math.ceil(matched / state.limit)), page = Math.floor(state.offset / state.limit) + 1;
        const size = el('select', { attrs: { id: 'piwigo-limit', 'aria-label': 'Photos per page' }, data: { change: 'piwigo-limit' } }, ...PHOTO_PAGE_SIZES.map(n => el('option', { text: n + ' per page', attrs: { value: String(n) } })));
        size.value = String(state.limit);
        const pager = () => el('p', { class: 'no-print' }, smallButton('First', 'piwigo-photos-first', site.id, '', page <= 1), ' ', smallButton('Previous', 'piwigo-photos-prev', site.id, '', page <= 1), ' ', el('small', { class: 'text-muted', text: 'Page ' + fmtInt(page) + ' of ' + fmtInt(pages) + ' (' + fmtInt(matched) + ' photos) ' }), smallButton('Next', 'piwigo-photos-next', site.id, '', page >= pages), ' ', smallButton('Last', 'piwigo-photos-last', site.id, '', page >= pages));
        if (albumName) head.push(el('p', {}, el('strong', { text: 'Album: ' + albumName }), el('small', { class: 'text-muted', text: ' (change it in the card above)' })));
        setContent(container, ...head, el('p', { text: fmtInt(s.total) + ' photos read on ' + s.scanned_at + ' UTC: ' + fmtInt(s.title) + ' with the file name as the title, ' + fmtInt(s.description) + ' without a description, ' + (s.tags_known ? fmtInt(s.tags) + ' without tags.' : 'tags could not be read, so photos without tags are not listed.') }),
            el('p', {}, smallButton('Read the photos again', 'piwigo-scan', site.id), ' ', el('label', { class: 'inline-label' }, 'Refresh on its own: ', timer), ' ', sel, ' ', size, ' ', smallButton('Suggest for the selected', 'piwigo-suggest-selected', site.id, 'btn-primary')),
            rows.length && pages > 1 ? pager() : null,
            rows.length ? (t => { t.querySelector('th').append(el('input', { class: 'photo-pick-all', attrs: { type: 'checkbox', 'aria-label': 'Select every photo shown' } })); return t; })(tableOf(['', 'Photo', 'What is missing', ''], rows)) : muted(shown ? 'Nothing to show here.' : 'Every photo has a title, a description and tags.'),
            rows.length && pages > 1 ? pager() : null);
    }

    let sgPresets = [];
    let piwigoAlbum = 0;
    const piwigoSgItems = new Map();
    /** A photo's small picture: only an address on http(s) is ever used (the server keeps just the gallery's own). */
    /** Pictures from your sites are shown through Sitewright (the page's security policy only lets it load its own images). */
    let imgBase = '';   // the app's base path, set where the app starts
    const proxied = u => imgBase + '/api/image-proxy?u=' + encodeURIComponent(u);
    const thumbImg = (u, cls) => typeof u === 'string' && /^https?:\/\//i.test(u) ? el('img', { class: cls, attrs: { src: proxied(u), alt: '', loading: 'lazy' } }) : null;
    /** The big editor for one suggestion: the photo, roomy fields with counters, Save or Save and apply. */
    function openSuggestionEditor(i, done) {
        if (typeof document.createElement('dialog').showModal !== 'function') { showToast('This browser cannot open the editor.', 'error'); return; }
        const dlg = el('dialog', { class: 'sg-editor' });
        const count = (input, max) => { const c = el('small', { class: 'text-muted' }); const u = () => { c.textContent = ' ' + input.value.length + ' / ' + max; }; input.addEventListener('input', u); u(); return c; };
        const title = el('input', { class: 'sg-big', attrs: { id: 'sgx-title', maxlength: '80', autocomplete: 'off' } }), desc = el('textarea', { class: 'sg-big', attrs: { id: 'sgx-desc', rows: '8', maxlength: '400' } }), tags = el('input', { class: 'sg-big', attrs: { id: 'sgx-tags', maxlength: '300', autocomplete: 'off' } });
        title.value = i.title || ''; desc.value = i.description || ''; tags.value = (i.tags || []).join(', ');
        const msg = el('div', { class: 'alert alert-error hidden', attrs: { role: 'alert' } });
        const save = async apply => {
            msg.classList.add('hidden');
            try {
                await apiRequest('POST', '/sites/' + encodeURIComponent(piwigoSiteId) + '/piwigo/suggestions/edit', { id: Number(i.id), title: title.value, description: desc.value, tags: tags.value });
                if (apply) { const r = await apiRequest('POST', '/sites/' + encodeURIComponent(piwigoSiteId) + '/piwigo/suggestions/apply', { ids: [Number(i.id)] }); const x = (r.results || [])[0]; showToast(x && x.ok ? 'Saved and applied' : (x && x.error) || 'Saved', x && x.ok ? undefined : 'error'); } else showToast('Saved');
                dlg.close(); dlg.remove(); done();
            } catch (e) { msg.textContent = e.message; msg.classList.remove('hidden'); }
        };
        const bt = (label, cls, fn) => { const b = el('button', { class: 'btn ' + cls, text: label, attrs: { type: 'button' } }); b.addEventListener('click', fn); return b; };
        dlg.append(el('h4', { text: i.name || i.file || ('Photo ' + i.photo_id) }),
            el('div', { class: 'sg-editor-grid' }, el('div', {}, thumbImg(i.thumb, 'sg-editor-img'), i.page_url ? el('p', {}, el('a', { text: 'Open the photo page', attrs: { href: i.page_url, target: '_blank', rel: 'noopener noreferrer' } })) : null),
                el('div', {}, el('label', { text: 'Title', attrs: { for: 'sgx-title' } }), count(title, 80), title, el('label', { text: 'Description', attrs: { for: 'sgx-desc' } }), count(desc, 400), desc,
                    el('label', { text: 'Tags, separated by commas', attrs: { for: 'sgx-tags' } }), tags)), msg,
            el('p', { class: 'sg-editor-actions' }, bt('Save', 'btn-secondary', () => save(false)), ' ', bt('Save and apply to the gallery', 'btn-primary', () => save(true)), ' ', bt('Cancel', 'btn-secondary', () => { dlg.close(); dlg.remove(); })));
        dlg.addEventListener('cancel', () => dlg.remove()); document.body.append(dlg); dlg.showModal(); title.focus();
    }
    /** The album picker shared by the photo list and the suggestion wording (0 = all albums). */
    function albumPicker(albums, selected, id) {
        const sel = el('select', { attrs: { id: id, 'aria-label': 'Album' }, data: { change: 'piwigo-album' } }, el('option', { text: 'All albums', attrs: { value: '0' } }),
            ...(albums || []).map(a => el('option', { text: a.name + ' (' + fmtInt(a.count) + ')' + (a.set ? ' \u2022 wording set' : ''), attrs: { value: String(a.id) } })));
        sel.value = String(selected || 0); return sel;
    }
    const SUGGEST_STATES = [['pending', 'Waiting for you'], ['approved', 'Approved, written in batches'], ['applied', 'Applied'], ['dismissed', 'Skipped'], ['failed', 'No suggestion']];
    /**
     * Suggested titles, descriptions and tags for a gallery's photos (Azure writes them; nothing reaches the gallery until Apply).
     * d = {azure, counts:{pending,applied,dismissed,failed}, left, state, items:[{id,photo_id,name,file,issues,title,description,tags,state,error}]}; editing = suggestion id shown as a form.
     */
    /** The album picker and the wording for it: what to focus on, where the photos were taken. Sits above the photo and suggestion cards. */
    function renderPiwigoWording(container, site, d) {
        const head = [el('h4', { text: 'Album and wording' })];
        const st = d.style || {}; sgPresets = st.presets || []; const album = (d.albums || []).find(a => a.id === Number(d.album));
        const presets = el('select', { attrs: { id: 'sg-style-preset', 'aria-label': 'Start from' }, data: { change: 'piwigo-sg-preset' } }, el('option', { text: 'Start from an example…', attrs: { value: '' } }), ...(st.presets || []).map((p, n) => el('option', { text: p.label, attrs: { value: String(n) } })));
        const ta = el('textarea', { attrs: { id: 'sg-style', rows: '12', maxlength: '8000', placeholder: 'For example: focus on the main object, say what it is first, do not describe the room.' } });
        const loc = el('input', { attrs: { id: 'sg-location', maxlength: '200', placeholder: 'For example: Dubois, Wyoming' } });
        ta.value = st.style || ''; loc.value = st.location || ''; const from = st.from || {};
        const target = album ? album.name : 'all albums (the default)';
        head.splice(1, 0, el('p', {}, el('strong', { text: 'Album: ' }), albumPicker(d.albums, d.album, 'piwigo-album-sg'), el('small', { class: 'text-muted', text: ' The photo list and the suggestions below follow this choice.' })));
        head.push(el('div', { class: 'sg-style' }, el('h5', { text: 'How the suggestions are written for ' + target + (st.style || st.location ? ' (set)' : (from.style || from.location ? ' (inherited)' : '')) }),
            muted('What the model should focus on for the photos in this album and the albums below it, and where they were taken so the wording is accurate. An album without wording uses the nearest album above it, then the all-albums default, then the general voice from Settings. The model is told never to invent names, places or dates beyond what you give. New suggestions use it; ones already written are not changed.' + (!st.style && from.style ? ' Now using the wording of "' + from.style + '".' : '')),
            el('p', {}, presets, ' ', smallButton('Delete this template', 'piwigo-tpl-delete', site.id)), el('label', { text: 'Instruction ', attrs: { for: 'sg-style' } }, ta), el('label', { text: 'Where the photos were taken (optional) ', attrs: { for: 'sg-location' } }, loc),
            el('p', {}, el('input', { attrs: { id: 'sg-tpl-name', maxlength: '80', placeholder: 'Template name', 'aria-label': 'Template name' } }), ' ', smallButton('Save as a template', 'piwigo-tpl-save', site.id), el('small', { class: 'text-muted', text: ' Saving under an existing name replaces that template. Templates are shared across all albums and galleries.' })),
            el('p', {}, smallButton('Save', 'piwigo-sg-style', site.id, 'btn-primary'), ' ', album ? smallButton('Look up the location from the album name', 'piwigo-sg-locate', site.id) : null, album ? el('small', { class: 'text-muted', text: ' The model reads the album name only (no photos); you check it before saving.' }) : null)));
        setContent(container, ...head);
    }
    function renderPiwigoSuggestions(container, site, d, editing) {
        const c = d.counts || {}, items = d.items || [];
        const sel = el('select', { attrs: { id: 'piwigo-sg-state', 'aria-label': 'Show' }, data: { change: 'piwigo-sg-state' } }, ...SUGGEST_STATES.map(([v, l]) => el('option', { text: l + ' (' + fmtInt(c[v] || 0) + ')', attrs: { value: v } })));
        sel.value = d.state || 'pending';
        const head = [el('h5', { text: 'Suggested titles, descriptions and tags' })];
        if (!d.azure) head.push(muted('To get suggestions, set up Azure OpenAI under Settings, Integrations (endpoint, deployment name and key). Each photo is sent to your Azure resource once, with its album and tag names; the wording is a setting (the default is a plain description of what is shown). Nothing is changed in the gallery until you press Apply.'));
        const album = (d.albums || []).find(a => a.id === Number(d.album));
        head.push(muted('Album: ' + (album ? album.name : 'all albums') + '. Change it, and the wording, in the card above.'));
        const go = el('button', { class: 'btn btn-sm btn-primary', text: 'Suggest for the next photos', attrs: { type: 'button' }, data: { action: 'piwigo-suggest', id: site.id } });
        if (!(d.azure && Number(d.left) > 0)) go.disabled = true;
        head.push(el('p', {}, go, ' ', sel,
            el('small', { class: 'text-muted', text: ' ' + fmtInt(d.left || 0) + ' photos that need attention have no suggestion yet.' })));
        const base = String(site.base_url || '').replace(/\/+$/, '');
        piwigoSgItems.clear();
        const rows = items.map(i => {
            piwigoSgItems.set(i.id, i);
            const acts = i.state === 'pending' ? [smallButton('Edit', 'piwigo-sg-edit', i.id, 'btn-primary'), smallButton('Apply', 'piwigo-sg-apply', i.id), smallButton('Skip', 'piwigo-sg-skip', i.id)]
                : i.state === 'approved' ? [smallButton('Edit', 'piwigo-sg-edit', i.id)] : i.state === 'applied' ? [smallButton('Undo', 'piwigo-sg-undo', i.id)] : [];
            const name = i.name || i.file || ('Photo ' + i.photo_id);
            return el('div', { class: 'sg-card' }, thumbImg(i.thumb, 'sg-thumb'),
                el('div', { class: 'sg-body' }, el('div', {}, el('strong', { class: 'break-all', text: name }), ' ', el('a', { text: 'Edit in Piwigo', attrs: { href: base + '/admin.php?page=photo-' + encodeURIComponent(String(i.photo_id)), target: '_blank', rel: 'noopener noreferrer' } })),
                    i.state === 'failed' ? muted(i.error || 'Nothing usable.') : el('div', {},
                        i.title ? el('p', {}, el('strong', { text: 'Title: ' }), i.title) : null, i.description ? el('p', {}, el('strong', { text: 'Description: ' }), i.description) : null,
                        (i.tags || []).length ? el('p', {}, el('strong', { text: 'Tags: ' }), i.tags.join(', ')) : null),
                    acts.length ? el('div', { class: 'mini-badges' }, ...acts) : null));
        });
        const waiting = Number(d.counts && d.counts.pending) || 0, approved = Number(d.counts && d.counts.approved) || 0;
        const all = d.state === 'pending' && items.length > 1 ? el('p', {}, smallButton('Apply all ' + items.length + ' shown', 'piwigo-sg-apply-all', site.id, 'btn-primary'), ' ', waiting > 0 ? smallButton('Approve all ' + fmtInt(waiting) + ' to be written in batches', 'piwigo-sg-approve-all', site.id) : null)
            : d.state === 'approved' && approved > 0 ? el('p', {}, muted(fmtInt(approved) + ' approved. A few photos are written to the gallery every few minutes (Settings, Integrations) and each can be undone.'), smallButton('Stop the batches', 'piwigo-sg-unapprove', site.id)) : null;
        const n = Number(d.counts && d.counts[d.state]) || 0;
        const clear = d.state === 'applied' ? (n > 0 ? el('p', {}, smallButton('Undo all ' + fmtInt(n) + ' applied (25 at a time)', 'piwigo-sg-undo-all', site.id, 'btn-danger'), el('small', { class: 'text-muted', text: ' Puts the old text back; they return to "Waiting for you".' })) : null)
            : (n > 0 ? el('p', {}, smallButton('Clear these ' + fmtInt(n), 'piwigo-sg-clear', site.id, 'btn-danger'), el('small', { class: 'text-muted', text: ' Removes them from Sitewright (nothing changes on the gallery) so Suggest can write them again with the current wording.' })) : null);
        const more = items.length === 25;
        setContent(container, ...head, all, clear, rows.length ? el('div', { class: 'sg-list' }, ...rows) : muted(Number(d.counts && d.counts[d.state]) === 0 ? 'Nothing here.' : 'Nothing to show.'),
            muted('Apply fills in only what is still missing: a title that is still a file name, an empty description, tags on a photo that has none. It never replaces text you wrote, and Undo puts back what was there.'),
            el('p', {}, more ? smallButton('Show the next 25', 'piwigo-sg-next', site.id) : null));
    }

    const CHECK_ACTION = { 'profile-refresh': 'Read the site', 'profile-watch': 'Watch the home page', 'profile-audit': 'Run a first audit' };
    const REMOTE_STATE = { ok: ['Approved', ''], not_allowed: ['Not approved', 'The site owner has not ticked this in WordPress (Settings, Sitewright).'], unsupported: ['Plugin too old', 'Update the Sitewright plugin on the site to version 1.1 or newer to choose what to share.'], error: ['Problem', ''], unknown: ['Not checked yet', 'Sitewright has not synced this site since the plugin was updated.'] };
    const PROFILE_STATE = { pending: 'Not decided yet', used: 'Using what the site says', manual: 'Your own text', skipped: 'Skipped', empty: 'Nothing found' };
    const PROFILE_GROUPS = [['site', 'About the site'], ['business', 'Business details'], ['check', 'Checks']];
    const profileButton = (label, action, siteId, field, cls) => { const b = smallButton(label, action, siteId, cls); b.dataset.field = field; return b; };
    /** The setup guide for one site: what its public pages say, and per item Use / Type my own / Skip. d = {site, fields} from /sites/{id}/profile. */
    function renderSiteProfile(container, d) {
        const site = d.site, nodes = [el('h4', { text: 'Setup guide: ' + site.name })];
        nodes.push(el('p', { class: 'text-muted', text: site.profile_at ? 'Read from ' + site.base_url + ' on ' + site.profile_at + ' (UTC).' : 'Reading ' + site.base_url + ' now. This takes a few seconds.' }));
        nodes.push(el('p', { class: 'text-muted', text: 'Choose what Sitewright should use. "Use this" keeps the item in step with the site. "Type my own" is yours and is never overwritten. "Skip" leaves it out. Only items you use or type are filled in elsewhere in Sitewright.' }));
        if (site.profile_error) nodes.push(el('div', { class: 'alert alert-warn', text: site.profile_error }));
        const cl = d.checklist;
        if (cl && cl.items && cl.items.length) {
            const crows = cl.items.map(i => el('tr', {}, el('th', { text: i.label, attrs: { scope: 'row' } }),
                el('td', {}, el('span', { class: 'badge' + (i.done ? ' badge-ok' : ''), text: i.done ? 'Done' : 'To do' })),
                el('td', { class: 'break-all', text: i.detail }),
                el('td', { class: 'profile-actions' }, ...(i.action ? [profileButton(CHECK_ACTION[i.action] || 'Do it', i.action, site.id, '', 'btn-primary')] : []))));
            const chead = el('thead', {}, el('tr', {}, ...['Step', 'Status', 'Details', ''].map(h => el('th', { text: h, attrs: { scope: 'col' } }))));
            nodes.push(el('h5', { text: 'Setup checklist: ' + cl.done + ' of ' + cl.total + ' done' }), el('div', { class: 'table-wrap' }, el('table', { class: 'data-table' }, chead, el('tbody', {}, ...crows))));
        }
        for (const [group, title] of PROFILE_GROUPS) {
            const fields = d.fields.filter(f => f.group === group);
            if (!fields.length) continue;
            const rows = fields.map(f => {
                const shown = f.state === 'used' || f.state === 'manual' ? f.value : f.found;
                const cell = [el('span', { class: 'break-all', text: shown === null || shown === undefined ? '–' : shown })];
                if (f.state === 'manual' && f.found && f.found !== f.value) cell.push(el('br'), el('small', { class: 'text-muted break-all', text: 'The site now says: ' + f.found }));
                if (f.info) {
                    const good = /^(Yes|Allowed)/.test(f.found || '');
                    return el('tr', { class: 'profile-row' }, el('th', { text: f.label, attrs: { scope: 'row' } }), el('td', {}, ...cell),
                        el('td', {}, f.found ? el('span', { class: 'badge ' + (good ? 'badge-ok' : 'badge-bad'), text: good ? 'Good' : 'Look at this' }) : el('span', { class: 'badge', text: 'Unknown' })), el('td'));
                }
                const act = [];
                if (f.found && f.state !== 'used') act.push(profileButton('Use this', 'profile-use', site.id, f.field, 'btn-primary'));
                act.push(profileButton('Type my own', 'profile-type', site.id, f.field));
                if (f.state !== 'skipped') act.push(profileButton('Skip', 'profile-skip', site.id, f.field));
                if (['used', 'manual', 'skipped'].includes(f.state)) act.push(profileButton('Start over', 'profile-reset', site.id, f.field));
                const input = el('input', { attrs: { type: 'text', maxlength: String(f.max), 'aria-label': 'Your own ' + f.label.toLowerCase() } });
                input.value = f.state === 'manual' ? f.value : '';
                cell.push(el('div', { class: 'profile-edit hidden' }, input, ' ', profileButton('Save', 'profile-save', site.id, f.field, 'btn-primary')));
                return el('tr', { class: 'profile-row' }, el('th', { text: f.label, attrs: { scope: 'row' } }), el('td', {}, ...cell),
                    el('td', {}, el('span', { class: 'badge' + (f.state === 'used' || f.state === 'manual' ? ' badge-ok' : ''), text: PROFILE_STATE[f.state] || f.state })),
                    el('td', { class: 'profile-actions' }, ...act));
            });
            const head = el('thead', {}, el('tr', {}, ...['Item', 'What was found', 'Status', 'Your choice'].map(h => el('th', { text: h, attrs: { scope: 'col' } }))));
            nodes.push(el('h5', { text: title }), el('div', { class: 'table-wrap' }, el('table', { class: 'data-table' }, head, el('tbody', {}, ...rows))));
        }
        nodes.push(el('p', {}, profileButton('Read the site again', 'profile-refresh', site.id, '')));
        if ((d.expiry || []).length) {
            const erows = d.expiry.map(e => {
                const dl = e.days_left;
                const cls = e.state === 'ok' ? (dl !== null && dl <= 7 ? ' badge-bad' : dl !== null && dl <= 30 ? '' : ' badge-ok') : e.state === 'unknown' ? '' : ' badge-bad';
                const when = e.expires_at ? e.expires_at + ' UTC' + (dl === null ? '' : dl < 0 ? ' (expired ' + (-dl) + ' days ago)' : ' (' + dl + ' days left)') : '';
                const word = e.state === 'ok' ? 'Valid' : e.state === 'problem' ? 'Problem' : e.state === 'error' ? 'Could not check' : 'Not checked yet';
                return el('tr', {}, el('th', { text: e.label, attrs: { scope: 'row' } }), el('td', {}, el('span', { class: 'badge' + cls, text: word })), el('td', { class: 'break-all', text: when }),
                    el('td', { class: 'break-all', text: e.error || e.detail || '' }));
            });
            const ehead = el('thead', {}, el('tr', {}, ...['Item', 'Status', 'Runs out', 'Details'].map(h => el('th', { text: h, attrs: { scope: 'col' } }))));
            nodes.push(el('h5', { text: 'Certificate and domain' }),
                el('p', { class: 'text-muted', text: 'You are warned 30, 14, 7, 3 and 1 days before each runs out, and when it has. A site behind a CDN such as Cloudflare shows the CDN\'s certificate, which renews itself; the certificate on your own server is not seen.' }),
                el('div', { class: 'table-wrap' }, el('table', { class: 'data-table' }, ehead, el('tbody', {}, ...erows))));
        }
        if ((d.remote || []).length) {
            const rrows = d.remote.map(r => {
                const st = REMOTE_STATE[r.state] || REMOTE_STATE.unknown;
                const what = r.state === 'ok' ? (r.summary || '') : r.state === 'error' ? (r.error || 'Could not read it') : st[1];
                return el('tr', {}, el('th', { text: r.label, attrs: { scope: 'row' } }), el('td', {}, el('span', { class: 'badge' + (r.state === 'ok' ? ' badge-ok' : r.state === 'error' ? ' badge-bad' : ''), text: st[0] })),
                    el('td', { class: 'break-all', text: what }), el('td', { text: r.state === 'ok' && r.fetched_at ? r.fetched_at + ' UTC' : '' }));
            });
            const rhead = el('thead', {}, el('tr', {}, ...['Detail', 'Owner\'s choice', 'What Sitewright has', 'Read'].map(h => el('th', { text: h, attrs: { scope: 'col' } }))));
            nodes.push(el('h5', { text: 'Shared by the WordPress plugin' }),
                el('p', { class: 'text-muted', text: 'Each of these is off until the site owner ticks it in WordPress (Settings, Sitewright). Sitewright reads only what is ticked and deletes what it stored when a tick is removed. Everything a site sends is checked and shortened before it is saved.' }),
                el('div', { class: 'table-wrap' }, el('table', { class: 'data-table' }, rhead, el('tbody', {}, ...rrows))));
        }
        nodes.push(el('h5', { text: 'Next steps' }), el('p', { class: 'text-muted', text: 'Two things worth doing for every site:' }),
            el('p', {}, profileButton('Watch the home page', 'profile-watch', site.id, ''), ' ', profileButton('Run a first audit', 'profile-audit', site.id, '')));
        setContent(container, ...nodes); addClose(container);
    }

    // ------------------------------------------------------------------ add sites from a DNS account
    function renderSiteImport(container, accounts) {
        const head = [el('h4', { text: 'Add sites from a DNS account' })];
        if (!(accounts || []).length) return setContent(container, ...head, muted('Add a DNS account under Certificates first. Sitewright can then list the domains it manages and add the ones that have a website.'));
        const sel = el('select', { attrs: { id: 'import-account', 'aria-label': 'DNS account' } }, ...accounts.map(a => el('option', { text: a.name + ' (' + a.type_label + ')', attrs: { value: String(a.id) } })));
        setContent(container, ...head, muted('Sitewright looks at each domain and adds only those that serve a website. Parked domains, mail-only domains and domains that just redirect elsewhere are skipped, with the reason.'),
            el('div', { class: 'form-row' }, sel, smallButton('Find domains', 'import-find', '', 'btn-primary')), el('div', { attrs: { id: 'import-list' } }));
    }

    function renderImportPicker(container, d) {
        const domains = d.domains || [];
        if (!domains.length) return setContent(container, muted('This account manages no domains.'));
        const boxes = domains.map(x => el('label', { class: 'check-row' }, el('input', { attrs: { type: 'checkbox', value: x.name }, class: 'import-domain' }), ' ', el('span', { text: x.name }), x.added ? el('span', { class: 'badge', text: 'already a site' }) : null));
        boxes.forEach((b, i) => { const c = b.querySelector('input'); if (domains[i].added) c.disabled = true; else c.checked = true; });
        setContent(container, el('p', { class: 'text-muted', text: domains.filter(x => !x.added).length + ' of ' + domains.length + ' domains are not sites yet. Untick any you do not want.' }), el('div', { class: 'import-grid' }, ...boxes),
            el('p', {}, smallButton('Add the selected sites', 'import-run', '', 'btn-primary'), ' ', smallButton('Untick all', 'import-none', ''), ' ', smallButton('Tick all', 'import-all', '')));
    }

    function renderImportResult(container, r) {
        const added = r.added || [], skipped = r.skipped || [];
        setContent(container, el('div', { class: 'alert alert-info', text: 'Added ' + added.length + ' site' + (added.length === 1 ? '' : 's') + (skipped.length ? ', skipped ' + skipped.length : '') + '. New sites are read and checked in the background; open their Setup guide in a minute.' }),
            added.length ? el('p', { class: 'break-all', text: 'Added: ' + added.map(a => a.url).join(', ') }) : null,
            skipped.length ? tableOf(['Domain', 'Why it was skipped'], skipped.map(s => el('tr', {}, el('td', { class: 'break-all', text: s.domain }), el('td', { text: s.reason })))) : null);
    }

    // ------------------------------------------------------------------ certificates
    const CERT_STATE = { new: 'Waiting to start', issuing: 'Getting it now', issued: 'Issued', failed: 'Failed' };
    const certField = (id, label, input) => el('div', { class: 'form-group' }, el('label', { text: label, attrs: { for: id } }), input);
    /** The DNS accounts (Settings, Connections): where the names are hosted, and the form to add one. */
    function renderDnsAccounts(container, d) {
        const nodes = [];
        // DNS accounts
        nodes.push(muted('Where your names are hosted. Give each account a token limited to editing DNS records in the zones you need; Sitewright adds a TXT record to prove ownership and removes it again.'));
        const accounts = d.dns_accounts || [];
        nodes.push(...(accounts.length ? accounts.map(a => listItem([
            el('strong', { text: a.name }), ' ', el('span', { class: 'badge', text: a.type_label }), a.dns === false ? el('span', { class: 'badge', text: 'domain lists and expiry only' }) : null, ' ', a.check_ok === null ? el('span', { class: 'badge', text: 'not tested yet' }) : el('span', { class: 'badge ' + (a.check_ok ? 'badge-ok' : 'badge-bad'), text: a.check_ok ? 'works' : 'does not work' }),
            a.check_msg ? el('br') : null, a.check_msg ? el('small', { class: 'text-muted break-all', text: a.check_msg + (a.checked_at ? ' (' + a.checked_at + ' UTC)' : '') }) : null],
            [el('input', { class: 'cert-test-domain', attrs: { type: 'text', placeholder: 'domain to test, e.g. example.com', 'aria-label': 'Domain to test with ' + a.name, maxlength: '253' } }), smallButton('Test', 'dns-test', a.id), deleteButton('dns-delete', a.id)])) : [muted('No DNS account yet.')]));
        const typeSel = el('select', { attrs: { id: 'dns-type' }, data: { change: 'dns-type' } }, ...Object.entries(d.provider_types || {}).map(([k, v]) => el('option', { text: v, attrs: { value: k } })));
        const firstType = Object.keys(d.provider_types || {})[0];
        const secretFields = [];
        for (const [type, fields] of Object.entries(d.provider_fields || {})) for (const [key, label] of Object.entries(fields)) {
            const g = certField('dns-secret-' + type + '-' + key, (d.provider_types[type] || type) + ': ' + label, el('input', { attrs: { id: 'dns-secret-' + type + '-' + key, type: 'password', autocomplete: 'off', spellcheck: 'false', maxlength: '300' }, data: { type, key } }));
            g.dataset.typeGroup = type; if (type !== firstType) g.classList.add('hidden');   // only the chosen provider's fields show (see the change handler)
            secretFields.push(g);
        }
        nodes.push(el('button', { class: 'btn btn-secondary btn-sm', text: 'Add DNS account', attrs: { type: 'button' }, data: { action: 'toggle-form', target: 'dns-create-form' } }),
            el('form', { class: 'form hidden', attrs: { id: 'dns-create-form', autocomplete: 'off' } }, el('div', { class: 'form-row' }, certField('dns-name', 'Name', el('input', { attrs: { id: 'dns-name', required: 'required', maxlength: '100' } })), certField('dns-type', 'Provider', typeSel)),
                muted('Secrets are stored encrypted and never shown again. Give the key only the permissions needed to edit DNS records.'), ...secretFields, el('button', { class: 'btn btn-primary', text: 'Save DNS account', attrs: { type: 'submit' } })));

        setContent(container, ...nodes);
    }
    /** What a server listed that a certificate could go to: tick, then Set up. Reasons are shown for the rest, so an empty list is never a mystery. */
    function renderCertFound(box, certId, accountId, all, notes) {
        const info = (all || []).filter(r => r.kind === 'info'), items = (all || []).filter(r => r.kind !== 'info');
        const rows = items.map(r => {
            const ok = r.usable && r.covered, done = r.has_target;
            const cb = !!r.takeover, what = cb ? 'nginx site ' + (r.names || []).join(', ') + ' (' + r.dest + '): certbot renews this today. Take it over: Sitewright installs and renews it from now on, and certbot\'s renewal file for it is moved aside (nothing is deleted)' : r.kind === 'docker' ? 'Docker container ' + r.ref + (r.dest && r.dest !== '-' ? ' (' + r.dest + '); reloaded by sending it a HUP signal' : '') : 'nginx site ' + (r.names || []).join(', ') + ' (' + r.dest + '); checked and reloaded with nginx';
            const note = done ? 'already set up' : !r.usable ? (r.why || 'cannot be used') : !r.covered ? 'this certificate does not cover every name this site serves' : '';
            const box1 = ok && !done ? el('input', { attrs: { type: 'checkbox', 'aria-label': 'Set up ' + r.key, value: r.key }, class: 'cert-pick' }) : null;
            if (box1 && r.kind === 'nginx' && !r.takeover) box1.checked = true;
            return el('div', { class: 'list-item' }, el('label', {}, box1, box1 ? ' ' : null, el('strong', { text: what })), note ? el('div', { class: 'text-muted', text: note }) : null);
        });
        const ready = rows.length && items.some(r => r.usable && r.covered && !r.has_target);
        setContent(box, ...(rows.length ? rows : [muted('This server lists no nginx sites or Docker containers that keep a certificate. Use "Set a target by hand" for anything else.')]),
            ...info.map(r => el('div', { class: 'text-muted', text: 'What the server has: ' + r.why })),
            ...(notes || []).map(n => el('div', { class: 'alert alert-warn', text: n })),
            ready ? el('p', {}, smallButton('Set up and install the ticked ones', 'cert-set-up', certId, 'btn-primary')) : null);
        box.dataset.account = String(accountId);
    }
    const siteLabel = () => { const o = document.getElementById('site-switch'); return o && o.selectedOptions[0] ? o.selectedOptions[0].text : ''; };
    function renderCertificates(container, d, only) {
        const nodes = [];
        if (only) nodes.push(el('div', { class: 'alert alert-info', text: 'Showing only ' + only + ' and the hosts it uses. Choose All sites in the Site menu to see every certificate.' }));
        if (!d.encryption_ready) nodes.push(el('div', { class: 'alert alert-error', text: 'Set app_key first (php bin/gen-key.php): it encrypts the API tokens and private keys.' }));
        if (d.custom_service) nodes.push(el('div', { class: 'alert alert-info', text: 'A custom certificate service is set in the config file.' }));
        else if (d.environment !== 'production') nodes.push(el('div', { class: 'alert alert-info', text: 'Test mode: certificates are made with the Let\'s Encrypt test service, so browsers do not trust them. Try everything now; when it works, choose "production" under Settings, Certificates and every certificate is made again with the real service.' }));

        const plan = {}; for (const x of (d.shared_hosting || [])) if (x.certificate) (plan[x.certificate.id] = plan[x.certificate.id] || []).push(x);
        const top = nodes.length;   // the Add certificate button and form are placed here, above the lists
        nodes.push(el('h4', { text: 'Certificates' }));
        const certs = d.certificates || [];
        nodes.push(...(certs.length ? certs.map(c => {
            const bad = c.days_left !== null && c.days_left <= 7;
            const body = [el('strong', { text: c.name }), ' ', el('span', { class: 'badge' + (c.state === 'issued' ? ' badge-ok' : c.state === 'failed' ? ' badge-bad' : ''), text: CERT_STATE[c.state] || c.state }), c.test ? el('span', { class: 'badge', text: 'test certificate' }) : null, el('br'),
                el('small', { class: 'text-muted break-all', text: (c.names || []).join(', ') + (c.provider ? ' | DNS: ' + c.provider : '') }), el('br'),
                c.not_after ? el('small', {}, el('span', { class: 'badge' + (bad ? ' badge-bad' : ''), text: c.days_left < 0 ? 'expired' : c.days_left + ' days left' }), ' valid until ' + c.not_after + ' UTC') : el('small', { class: 'text-muted', text: 'No certificate yet.' }),
                c.last_error ? el('div', { class: 'alert alert-error', text: c.last_error + (c.next_attempt_at ? ' Next try: ' + c.next_attempt_at + ' UTC.' : '') }) : null,
                null];
            const servers = (c.targets || []).length ? c.targets.map(t => el('div', { class: 'list-item' }, el('div', {}, el('strong', { text: t.name }), ' ',
                t.up_to_date ? el('span', { class: 'badge badge-ok', text: 'up to date' }) : t.install_status === 'failed' ? el('span', { class: 'badge badge-bad', text: 'failed' }) : t.last_pull_at || t.installed_at ? el('span', { class: 'badge', text: 'behind' }) : el('span', { class: 'badge', text: t.push ? 'not installed yet' : 'never fetched' }),
                el('br'), el('small', { class: 'text-muted break-all', text: t.push ? 'pushed over SSH to the target "' + t.push_name + '"' + (t.installed_at ? ', last answer ' + t.installed_at + ' UTC' : '') : (t.last_pull_at ? 'last contact ' + t.last_pull_at + ' UTC from ' + (t.last_pull_ip || '?') : 'has not contacted Sitewright yet') + (t.allow_cidrs ? ' | only from ' + t.allow_cidrs : '') }),
                t.install_error ? el('div', { class: 'alert alert-error', text: t.install_error }) : null),
                el('div', { class: 'list-item-actions' }, t.push ? smallButton('Install now', 'cert-target-push', t.id) : null, deleteButton('cert-target-delete', t.id)))) : [muted('No server yet. Add the first one below.')];
            const add = el('div', { class: 'cert-target-add form-row' }, el('input', { attrs: { type: 'text', placeholder: 'server name, e.g. web1', 'aria-label': 'Server name for ' + c.name, maxlength: '100' }, data: { role: 'name' } }),
                el('input', { attrs: { type: 'text', placeholder: 'only from these addresses (optional)', 'aria-label': 'Allowed addresses for ' + c.name, maxlength: '480' }, data: { role: 'cidrs' } }), smallButton('Add server', 'cert-target-add', c.id, 'btn-primary'));
            const ssh = (d.ssh_servers || []).filter(x => x.has_cert_key);
            const push = ssh.length ? el('div', { class: 'cert-find' }, el('div', { class: 'form-row' }, el('select', { attrs: { 'aria-label': 'Server of your own for ' + c.name }, data: { role: 'account' } }, ...ssh.map(x => el('option', { text: x.name, attrs: { value: String(x.id) } }))), smallButton('Find where it goes on this server', 'cert-find', c.id, 'btn-primary')), el('div', { class: 'cert-found' }),
                el('details', {}, el('summary', { text: 'Set a target by hand' }), el('div', { class: 'cert-push-add form-row' }, el('select', { attrs: { 'aria-label': 'SSH server for ' + c.name }, data: { role: 'account' } }, ...ssh.map(x => el('option', { text: x.name, attrs: { value: String(x.id) } }))),
                    el('input', { attrs: { type: 'text', placeholder: 'target name on that server, e.g. art', 'aria-label': 'Target name for ' + c.name, maxlength: '61' }, data: { role: 'target' } }), smallButton('Install on that server', 'cert-push-add', c.id, 'btn-primary')))) : muted('To install this on a server of your own, make its certificate key first (Hosting, the server\'s card).');
            const tg = c.targets || [], pl = plan[c.id] || [], fresh = tg.filter(t => t.up_to_date).length + pl.filter(x => x.certificate.on_host).length, trouble = tg.some(t => t.install_status === 'failed') || pl.some(x => x.certificate.host_error), n = tg.length + pl.length;
            const onPlan = pl.map(x => el('div', { class: 'list-item' }, el('div', {}, el('strong', { text: x.site + ' on ' + x.account }), ' ', el('span', { class: 'badge' + (x.certificate.on_host ? ' badge-ok' : x.certificate.host_error ? ' badge-bad' : ''), text: x.certificate.on_host ? 'on the host' : x.certificate.host_error ? 'install failed' : 'not installed yet' }), el('br'), el('small', { class: 'text-muted', text: 'shared hosting: installed by Sitewright now and after each renewal' }))));
            const where = el('details', { class: 'fold cert-where', attrs: trouble ? { open: 'open' } : {} }, el('summary', { text: n ? 'Where it goes: ' + n + (n === 1 ? ' place, ' : ' places, ') + fresh + ' up to date' : 'Where it goes: nowhere yet' }),
                ...onPlan, ...servers, push, el('details', {}, el('summary', { text: 'A server that fetches it by itself (token)' }), add));
            return listItem([...body, where], [smallButton('Renew now', 'cert-renew', c.id), deleteButton('cert-delete', c.id)]);
        }) : [muted('No certificate yet.')]));
        const shared = d.shared_hosting || [];
        if (shared.length) {
            const row = x => {
                const c = x.certificate, provs = x.providers || [];
                const state = !c ? el('span', { class: 'badge', text: 'no certificate' }) : c.on_host ? el('span', { class: 'badge badge-ok', text: 'on the host' }) : c.host_error ? el('span', { class: 'badge badge-bad', text: 'install failed' }) : el('span', { class: 'badge', text: c.state === 'issued' ? 'not installed yet' : 'being issued' });
                const act = !c ? (provs.length ? el('span', { class: 'shared-setup' }, el('select', { attrs: { 'aria-label': 'DNS account for ' + x.site } }, ...provs.map(p => el('option', { text: p.name, attrs: { value: String(p.id) } }))), smallButton('Set up a certificate', 'shared-cert-setup', x.site_id, 'btn-primary')) : muted('Add a DNS account that manages ' + x.names.join(', ') + ' first.'))
                    : c.state === 'issued' && !c.on_host ? smallButton('Install now', 'shared-cert-push', x.site_id) : null;
                return listItem([el('strong', { text: x.site }), ' ', state, el('br'), el('small', { class: 'text-muted break-all', text: x.names.join(', ') + (c && c.not_after ? ' | valid until ' + c.not_after + ' UTC' : '') }),
                    c && c.host_error ? el('div', { class: 'alert alert-error', text: c.host_error }) : null], [act]);
            };
            const done = x => !!(x.certificate && x.certificate.on_host), need = shared.filter(x => !done(x)), ok = shared.filter(done);
            const plans = [...new Set(need.map(x => x.account))];
            nodes.push(el('h4', { text: 'Shared hosting (cPanel, Spaceship)' }), muted(need.length + ' of ' + shared.length + ' sites need attention. Sitewright makes the certificate, installs it on the plan, and installs it again after each renewal.'));
            for (const a of plans) nodes.push(el('h5', { text: a }), ...need.filter(x => x.account === a).map(row));
            if (ok.length) nodes.push(el('details', { class: 'fold' }, el('summary', { text: 'Already on the host (' + ok.length + ')' }), ...ok.map(row)));
        }
        const accounts = d.dns_accounts || [], sel = el('select', { attrs: { id: 'cert-dns' } }, ...accounts.filter(a => a.dns !== false).map(a => el('option', { text: a.name + ' (' + a.type_label + ')', attrs: { value: String(a.id) } })));
        nodes.splice(top, 0, el('button', { class: 'btn btn-primary btn-sm', text: 'Add certificate', attrs: { type: 'button' }, data: { action: 'toggle-form', target: 'cert-create-form' } }),
            el('form', { class: 'form hidden', attrs: { id: 'cert-create-form', autocomplete: 'off' } }, accounts.some(a => a.dns !== false) ? null : muted('Add a DNS account first (Settings, Connections, DNS accounts; a registrar-only account such as Namecheap cannot be used for a certificate).'),
                el('div', { class: 'form-row' }, certField('cert-name', 'Name', el('input', { attrs: { id: 'cert-name', required: 'required', maxlength: '100' } })), certField('cert-dns', 'DNS account', sel)),
                certField('cert-names', 'Domain names, one per line (a wildcard such as *.example.com is fine; they must be in a domain this DNS account manages)', el('textarea', { attrs: { id: 'cert-names', required: 'required', rows: '3', maxlength: '2000', spellcheck: 'false' } })),
                el('button', { class: 'btn btn-primary', text: 'Get the certificate', attrs: { type: 'submit' } })));
        setContent(container, ...nodes);
    }

    const SVG_NS = 'http://www.w3.org/2000/svg';
    /** Small score trend (values 0-100, oldest first). Fewer than two points draws nothing. */
    function sparkline(values) {
        const v = (values || []).filter(x => x !== null && x !== undefined).map(Number);
        if (v.length < 2) return null;
        const W = 80, H = 22, step = W / (v.length - 1);
        const svg = document.createElementNS(SVG_NS, 'svg');
        for (const [k, val] of Object.entries({ class: 'spark', viewBox: '0 0 ' + W + ' ' + H, width: W, height: H, role: 'img', 'aria-label': 'Score trend: ' + v.join(', ') })) svg.setAttribute(k, String(val));
        const line = document.createElementNS(SVG_NS, 'polyline');
        line.setAttribute('points', v.map((x, i) => (i * step).toFixed(1) + ',' + (H - 1 - (Math.max(0, Math.min(100, x)) / 100) * (H - 2)).toFixed(1)).join(' '));
        svg.append(line);
        return svg;
    }
    const everyText = h => h === 24 ? 'daily' : h === 168 ? 'weekly' : 'every ' + h + (h === 1 ? ' hour' : ' hours');

    /** Watchlist table. canEdit: editors and admins may run, pause and remove. */
    function renderWatchlist(container, data, canEdit, psiOn) {
        const items = data.items || [];
        if (!items.length) return setContent(container, muted('Nothing is watched yet. Add a page above, or press "Watch this page" on an analysis result.'));
        const status = w => !w.enabled ? el('span', { class: 'badge', text: 'Paused' })
            : w.last_status === 'down' ? el('span', { class: 'badge badge-bad', text: 'Down' })
            : w.last_status === 'new' ? el('span', { class: 'badge', text: 'Waiting for the first check' }) : el('span', { class: 'badge badge-ok', text: 'OK' });
        const head = el('thead', {}, el('tr', {}, ...['Page', 'Status', 'Score', 'Web Vitals', 'Last check', 'Actions'].map(h => el('th', { text: h, attrs: { scope: 'col' } }))));
        const body = el('tbody', {}, ...items.map(w => {
            const actions = [smallButton('History', 'watch-history', w.id)];
            if (canEdit && psiOn) { const b = smallButton('Web Vitals: ' + (w.pagespeed ? 'on' : 'off'), 'watch-psi', w.id); b.dataset.on = w.pagespeed ? '1' : '0'; actions.push(b); }
            if (canEdit) actions.push(smallButton('Check now', 'watch-run', w.id), smallButton(w.enabled ? 'Pause' : 'Resume', 'watch-toggle', w.id), smallButton('Remove', 'delete-watch', w.id, 'btn-danger'));
            actions.forEach(a => { if (a.dataset.action === 'watch-toggle') a.dataset.enabled = w.enabled ? '1' : '0'; });
            return el('tr', {},
                el('td', {}, el('strong', { text: w.label || w.url }), el('br'), el('small', { class: 'text-muted break-all', text: (w.label ? w.url + ' | ' : '') + (w.site ? w.site + ' | ' : '') + everyText(w.interval_hours) })),
                el('td', {}, status(w), w.last_status === 'down' && w.last_error ? el('div', { class: 'text-muted', text: w.last_error }) : null),
                el('td', {}, w.last_score === null || w.last_score === undefined ? '–' : String(w.last_score), ' ', sparkline(w.trend)),
                el('td', { text: w.psi ? 'Score ' + w.psi.perf_score + (w.psi.lcp_ms !== null ? ', LCP ' + (w.psi.lcp_ms / 1000).toFixed(1) + ' s' : '') : (w.pagespeed ? 'waiting' : '–') }),
                el('td', { text: w.last_run_at || 'never' }),
                el('td', { class: 'row-actions' }, ...actions.flatMap((a, i) => i ? [' ', a] : [a])));
        }));
        setContent(container, el('p', { class: 'no-print' }, exportLink('/watch', 'Download CSV', true)), el('div', { class: 'table-wrap' }, el('table', { class: 'data-table' }, head, body)));
    }

    function renderWatchHistory(container, data, watchId) {
        const pts = (data.points || []).slice().reverse();
        if (!pts.length) return setContent(container, muted('No checks yet.'));
        const head = el('thead', {}, el('tr', {}, ...['Checked', 'Score', 'Fetch time', 'Words', 'Notes'].map(h => el('th', { text: h, attrs: { scope: 'col' } }))));
        const body = el('tbody', {}, ...pts.map(p => el('tr', {}, el('td', { text: p.at }), el('td', { text: p.score === null ? '–' : String(p.score) }),
            el('td', { text: p.load_time === null || p.load_time === undefined ? '–' : p.load_time + 's' }), el('td', { text: p.word_count === null || p.word_count === undefined ? '–' : fmtInt(p.word_count) }),
            el('td', { text: p.noindex ? 'noindex' : '' }))));
        setContent(container, watchId ? el('p', { class: 'no-print' }, exportLink('/watch/' + watchId + '/history', 'Download history (CSV)')) : null, el('div', { class: 'table-wrap' }, el('table', { class: 'data-table' }, head, body)));
    }

    const sevBadge = sev => el('span', { class: 'badge ' + (sev === 'high' ? 'badge-bad' : ''), text: sev.charAt(0).toUpperCase() + sev.slice(1) });
    const tableOf = (heads, rows) => el('div', { class: 'table-wrap' }, el('table', { class: 'data-table' },
        el('thead', {}, el('tr', {}, ...heads.map(h => el('th', { text: h, attrs: { scope: 'col' } })))), el('tbody', {}, ...rows)));

    /** A CSV download. The real address is filled in by syncExportLinks() (it needs the base path and the chosen site). */
    const exportLink = (path, label, scoped) => el('a', { class: 'btn btn-secondary btn-sm export-link no-print', text: label, attrs: { href: '#' }, data: { export: path, scoped: scoped ? '1' : '0' } });
    /** Opens the browser's print dialog on the visible report (Save as PDF there). */
    const printButton = title => el('button', { class: 'btn btn-secondary btn-sm no-print', text: 'Print or save as PDF', attrs: { type: 'button' }, data: { action: 'print-report', title } });

    const OUTCOME_LABELS = { sent: 'Sent', suppressed: 'Held back', batched: 'Batched', digest: 'Daily digest', muted: 'Paused' };
    /** Alerts page, top part: what happened lately, what is waiting, pauses and presets. */
    function renderAlertSummary(container, data, sites) {
        const s = data.summary || {}, w = data.waiting || {}, set = data.settings || {};
        const head = el('p', {}, el('strong', { text: 'Last 24 hours: ' }), (s.sent || 0) + ' sent, ' + (s.suppressed || 0) + ' held back (cooldown, limits or not enabled), ' + (s.batched || 0) + ' batched, ' + (s.digest || 0) + ' for the daily digest, ' + (s.muted || 0) + ' paused.');
        const mutes = (data.mutes || []).map(m => el('div', { class: 'list-item' }, el('div', {}, el('strong', { text: m.site ? 'Paused: ' + m.site : 'Paused: everything' }), ' until ' + m.until + ' UTC' + (m.reason ? ' (' + m.reason + ')' : '')),
            el('div', {}, smallButton('Resume', 'alerts-resume', m.id))));
        const siteSel = el('select', { attrs: { id: 'alerts-pause-site', 'aria-label': 'What to pause' } }, el('option', { text: 'Everything', attrs: { value: '0' } }), ...(sites || []).map(x => el('option', { text: x.name, attrs: Object.assign({ value: String(x.id) }, typeof siteId !== 'undefined' && x.id === siteId ? { selected: 'selected' } : {}) })));
        const pause = el('div', { class: 'form-inline' }, el('label', { class: 'inline-label', text: 'Pause alerts for', attrs: { for: 'alerts-pause-site' } }), siteSel,
            ...[1, 4, 24].flatMap(h => [' ', el('button', { class: 'btn btn-secondary btn-sm', text: h + (h === 1 ? ' hour' : ' hours'), attrs: { type: 'button' }, data: { action: 'alerts-pause', hours: h } })]));
        // The fold's label stays the same while the count after it changes, so an open fold stays open when the list is redrawn.
        const lines = [];
        if (w.batch) lines.push(muted(w.batch + ' alert' + (w.batch === 1 ? ' is' : 's are') + ' waiting for the next batch (every ' + set.batch_minutes + ' minutes).'));
        if (w.digest) lines.push(muted(w.digest + ' alert' + (w.digest === 1 ? ' is' : 's are') + ' waiting for the daily digest at ' + set.digest_time + ' (' + set.timezone + ').'));
        lines.push(muted('Channels set up: ' + ((data.channels || []).join(', ').replace('email', 'e-mail') || 'none') + '. At most ' + (set.max_per_hour || 'unlimited') + ' alerts an hour per channel. The same alert about the same item is held back for ' + (set.cooldown >= 3600 ? (set.cooldown / 3600) + ' hours' : Math.round(set.cooldown / 60) + ' minutes') + '.'
            + (set.quiet_start && set.quiet_end ? ' Quiet hours ' + set.quiet_start + ' to ' + set.quiet_end + ' (' + set.timezone + '): only errors get through.' : '')));
        const waiting = (w.batch || 0) + (w.digest || 0);
        const rules = el('details', { class: 'fold' }, el('summary', {}, 'Rules in effect', waiting ? ' ' : null, waiting ? el('span', { class: 'badge', text: waiting + ' waiting' }) : null), ...lines);
        const presets = el('details', { class: 'fold' }, el('summary', { text: 'Presets' }),
            el('p', { class: 'text-muted', text: 'Too many alerts? Calm sends only real problems at once, batches the rest, puts notices in one daily digest and keeps nights quiet. Everything goes back to one message per event.' }),
            el('button', { class: 'btn btn-primary btn-sm', text: 'Calm', attrs: { type: 'button' }, data: { action: 'alerts-preset', name: 'calm' } }), ' ',
            el('button', { class: 'btn btn-secondary btn-sm', text: 'Everything', attrs: { type: 'button' }, data: { action: 'alerts-preset', name: 'everything' } }),
            el('p', { class: 'text-muted' }, 'Fine-tune every rule under ', el('button', { class: 'btn-link', text: 'Settings, Alert controls', attrs: { type: 'button' }, data: { goto: 'settings' } }), '.'));
        setContent(container, head, ...mutes, pause, rules, presets);
    }

    function renderAlertLog(container, data) {
        const rows = (data.rows || []).map(r => el('tr', {}, el('td', { text: r.created_at }), el('td', {}, el('strong', { text: r.event }), r.site ? el('br') : null, r.site ? el('small', { class: 'text-muted', text: r.site }) : null),
            el('td', {}, el('span', { class: 'badge' + (r.outcome === 'sent' ? ' badge-ok' : ''), text: OUTCOME_LABELS[r.outcome] || r.outcome }), r.channels ? el('br') : null, r.channels ? el('small', { class: 'text-muted', text: r.channels.split(',').join(', ') }) : null),
            el('td', { class: 'break-all' }, r.message, r.reason ? el('br') : null, r.reason ? el('small', { class: 'text-muted', text: r.reason }) : null)));
        setContent(container, rows.length ? tableOf(['When (UTC)', 'Event', 'What happened', 'Message and reason'], rows) : muted('No alerts recorded yet.'));
    }

    /** My Account: browsers that stay signed in. */
    function renderDevices(container, data) {
        const devices = data.devices || [];
        if (!devices.length) return setContent(container, muted('No remembered devices. Tick "Keep me signed in" on the sign-in page to add this browser.'));
        const rows = devices.map(d => el('tr', {},
            el('td', { class: 'break-all' }, el('strong', { text: d.current ? 'This browser' : 'Another browser' }), el('br'), el('small', { class: 'text-muted', text: d.browser })),
            el('td', { text: d.created_at }), el('td', { text: d.last_used_at }), el('td', { text: d.expires_at }),
            el('td', { class: 'row-actions' }, smallButton('Forget', 'device-forget', d.id, 'btn-danger'))));
        setContent(container, tableOf(['Browser', 'Signed in', 'Last used', 'Stays signed in until', ''], rows),
            el('p', {}, smallButton('Forget all remembered devices', 'devices-forget-all', 0, 'btn-danger')));
    }

    /** Audit history. A running audit has nothing to view yet; a failed one shows why. */
    function renderSiteAudits(container, data, canEdit, selected) {
        const audits = data.audits || [];
        if (!audits.length) return setContent(container, muted('No audits yet. Run one above.'));
        const rows = audits.map(a => {
            const sev = a.by_severity;
            const state = a.status === 'done' ? (sev && (sev.high + sev.medium + sev.low) === 0 ? [el('span', { class: 'badge badge-ok', text: 'No issues' })]
                    : sev ? [el('span', { class: 'badge badge-bad', text: sev.high + ' high' }), ' ', el('span', { class: 'badge', text: sev.medium + ' medium' }), ' ', el('span', { class: 'badge', text: sev.low + ' low' })] : [])
                : a.status === 'failed' ? [el('span', { class: 'badge badge-bad', text: 'Failed' }), el('div', { class: 'text-muted', text: a.error || '' })]
                : [el('span', { class: 'badge', text: a.status === 'queued' ? (a.position ? 'Waiting: number ' + a.position + ' in line' : 'Waiting for a worker') : 'Running…' }), a.status === 'running' && a.progress ? el('div', { class: 'text-muted', text: a.progress }) : null];
            const change = a.status === 'done' && a.new !== null && a.new !== undefined ? el('div', { class: 'text-muted', text: a.new + ' new, ' + a.fixed + ' fixed since the previous audit' }) : null;
            const actions = [];
            if (a.status === 'done') actions.push(Number(selected) === Number(a.id) ? el('span', { class: 'badge badge-ok', text: 'Viewing' }) : smallButton('View', 'audit-view', a.id));
            if (canEdit && a.status !== 'queued' && a.status !== 'running') actions.push(smallButton('Delete', 'delete-audit', a.id, 'btn-danger'));
            return el('tr', { class: Number(selected) === Number(a.id) ? 'row-selected' : '' }, el('td', {}, el('strong', { text: a.site || a.base_url }), el('br'), el('small', { class: 'text-muted break-all', text: (a.site ? a.base_url + ' | ' : '') + a.created_at })),
                el('td', {}, ...state, change), el('td', { text: a.status === 'done' ? String(a.pages) : '–' }), el('td', { text: a.avg_score === null || a.avg_score === undefined ? '–' : String(a.avg_score) }),
                el('td', { class: 'row-actions' }, ...actions.flatMap((x, i) => i ? [' ', x] : [x])));
        });
        const q = data.queue, busy = q ? Number(q.running) + Number(q.waiting) : 0;
        setContent(container, busy > 0 ? el('p', { class: 'alert alert-warn' }, el('strong', { text: q.running + ' audit' + (Number(q.running) === 1 ? '' : 's') + ' running' }),
            ' (up to ' + q.limit + ' at once)' + (Number(q.waiting) > 0 ? ', ' + q.waiting + ' waiting for a free slot. A new audit goes to the back of the line and starts when one of the running ones finishes.' : '.')) : null,
            tableOf(['Site', 'Result', 'Pages', 'Average score', 'Actions'], rows));
    }

    /** The "All sites" table of a page: d = {title, columns:[...], rows:[{id,name,cells:[text|null]}]}. A dash is "no data for this site". Choosing a name picks that site. */
    function renderSiteSummary(container, d) {
        const rows = (d.rows || []).map(r => el('tr', {}, el('td', {}, el('button', { class: 'btn-link', text: r.name, attrs: { type: 'button' }, data: { pickSite: r.id } })),
            ...(r.cells || []).map(c => el('td', { text: c === null || c === undefined || c === '' ? '–' : String(c) }))));
        setContent(container, el('h4', { text: d.title }), muted('Every site at a glance. Choose a site in the header, or click its name, to work on just that one.'),
            rows.length ? tableOf(['Site'].concat(d.columns || []), rows) : muted('No sites yet. Add one under Sites.'));
    }

    const pctChange = (cur, prev) => cur === null || cur === undefined || prev === null || prev === undefined ? null : Number(prev) === 0 ? (Number(cur) === 0 ? 0 : null) : Math.round((Number(cur) - Number(prev)) / Number(prev) * 100);
    const changeText = c => c === null ? 'no comparison yet' : c === 0 ? 'no change' : (c > 0 ? '+' : '') + c + '%';
    /** A short number for an axis label: 1,200 becomes 1.2k. */
    const axisNum = n => n >= 1e6 ? +(n / 1e6).toFixed(1) + 'M' : n >= 1e3 ? +(n / 1e3).toFixed(1) + 'k' : String(Math.round(n * 10) / 10);
    /** The next "round" number at or above n (1, 2, 5 times a power of ten), so the top of the scale is readable. */
    const niceMax = n => { if (!(n > 0)) return 1; const p = Math.pow(10, Math.floor(Math.log10(n))), m = n / p; return (m <= 1 ? 1 : m <= 2 ? 2 : m <= 5 ? 5 : 10) * p; };
    /**
     * A line chart with a value scale (0 to a round top, three gridlines), dates under it and a tooltip on every day, so the line always says what it shows.
     * values = one number per day; dates = the matching "YYYY-MM-DD" strings (optional).
     */
    function trendSvg(values, label, dates, second) {
        const v = (values || []).map(Number).filter(Number.isFinite); if (v.length < 2) return null;
        const w = second && second.values && second.values.length === v.length ? second.values.map(Number) : null;
        const W = 960, H = 300, L = 52, R = 14, T = 14, B = 30, top = niceMax(Math.max(...v, ...(w || []))), step = (W - L - R) / (v.length - 1);
        const X = i => L + i * step, Y = x => T + (H - T - B) * (1 - x / top);
        const svg = document.createElementNS(SVG_NS, 'svg');
        for (const [k, val] of Object.entries({ class: 'trend', viewBox: '0 0 ' + W + ' ' + H, role: 'img', 'aria-label': label + (dates ? ' from ' + dates[0] + ' to ' + dates[dates.length - 1] : '') + ': ' + v.map(fmtInt).join(', ') })) svg.setAttribute(k, String(val));
        const node = (name, attrs, text) => { const n = document.createElementNS(SVG_NS, name); for (const [k, val] of Object.entries(attrs || {})) n.setAttribute(k, String(val)); if (text !== undefined) n.textContent = text; return n; };
        for (const f of [0, 0.25, 0.5, 0.75, 1]) {
            const y = Y(top * f).toFixed(1);
            svg.append(node('line', { class: 'trend-grid', x1: L, x2: W - R, y1: y, y2: y }), node('text', { class: 'trend-axis', x: L - 6, y: Number(y) + 4, 'text-anchor': 'end' }, axisNum(top * f)));
        }
        if (dates && dates.length === v.length) {
            const n = Math.min(v.length, 8), ix = [...new Set(Array.from({ length: n }, (_, k) => Math.round(k * (v.length - 1) / (n - 1))))];
            ix.forEach((i, k) => { svg.append(node('line', { class: 'trend-tick', x1: X(i).toFixed(1), x2: X(i).toFixed(1), y1: H - B, y2: H - B + 4 }), node('text', { class: 'trend-axis', x: X(i).toFixed(1), y: H - 8, 'text-anchor': k === 0 ? 'start' : k === ix.length - 1 ? 'end' : 'middle' }, String(dates[i]).slice(5))); });
        }
        const pts = a => a.map((x, i) => X(i).toFixed(1) + ',' + Y(x).toFixed(1)).join(' ');
        svg.append(node('polygon', { class: 'trend-area', points: X(0).toFixed(1) + ',' + Y(0).toFixed(1) + ' ' + pts(v) + ' ' + X(v.length - 1).toFixed(1) + ',' + Y(0).toFixed(1) }));
        if (w) svg.append(node('polyline', { class: 'trend-line2', points: pts(w) }));
        svg.append(node('polyline', { points: pts(v) }));
        const lo = v.indexOf(Math.min(...v)), hi = v.indexOf(Math.max(...v));
        v.forEach((x, i) => {
            const c = node('circle', { class: 'trend-dot' + (i === hi || i === lo ? ' trend-key' : ''), cx: X(i).toFixed(1), cy: Y(x).toFixed(1), r: 5 });
            c.append(node('title', {}, (dates && dates[i] ? dates[i] + ': ' : 'Day ' + (i + 1) + ': ') + fmtInt(x) + ' ' + label.toLowerCase().replace(/ per day$/, '') + (w ? ', ' + fmtInt(w[i]) + ' ' + second.label.toLowerCase() : '')));
            svg.append(c);
        });
        if (v.length > 2) svg.append(node('text', { class: 'trend-peak', x: Math.min(Math.max(X(hi), L + 30), W - R - 30).toFixed(1), y: Math.max(Y(v[hi]) - 8, 10).toFixed(1), 'text-anchor': 'middle' }, 'peak ' + fmtInt(v[hi])));
        return svg;
    }
    /** A chart with a small legend and a one-line summary (total, daily average, busiest day) under it. */
    function trendBlock(values, label, dates, second) {
        const svg = trendSvg(values, label, dates, second); if (!svg) return null;
        const v = values.map(Number), sum = v.reduce((a, b) => a + b, 0), hi = v.indexOf(Math.max(...v));
        return el('div', { class: 'trend-block' },
            el('div', { class: 'trend-legend' }, el('span', { class: 'lg lg1', text: label.replace(/ per day$/, '') }), second ? el('span', { class: 'lg lg2', text: second.label }) : null),
            svg,
            el('small', { class: 'text-muted', text: label + ', ' + (dates ? dates[0] + ' to ' + dates[dates.length - 1] + ': ' : '') + fmtInt(sum) + ' in all, ' + fmtInt(Math.round(sum / v.length)) + ' a day on average' + (dates ? ', busiest day ' + dates[hi] + ' (' + fmtInt(v[hi]) + ')' : '') + '.' }));
    }
    /**
     * The Traffic page. All sites: d = {sites:[{id,name,linked,status,last_sync_at,requests,visits,prev_requests,prev_visits}], has_sources}. One site: d = {site_id, sources:[{label,account,zone,host,last_sync_at,status,error,note,since,
     * days:[[day,requests,visits]], last7:{requests,visits}, prev7:{..}|null, paths:[[path,n]], referrers:[[host,n]]}]}. A dash is "nothing to compare or show", never a made-up zero.
     */
    function renderTraffic(container, d, canAdmin) {
        /** The first ten rows in a table, the rest behind "Show N more" (a long list never needs its own scroll box). */
        const capped = (heads, rows) => rows.length <= 10 ? tableOf(heads, rows) : el('div', {}, tableOf(heads, rows.slice(0, 10)), el('details', { class: 'fold' }, el('summary', { text: 'Show ' + (rows.length - 10) + ' more' }), tableOf(heads, rows.slice(10))));
        const num = v => v === null || v === undefined ? '–' : fmtInt(v);
        if (Array.isArray(d.sites)) {
            if (!d.has_sources) return setContent(container, muted('No traffic source is connected yet.' + (canAdmin ? ' Add your Cloudflare account under Traffic sources below.' : ' Ask an administrator to connect one.')));
            const rows = d.sites.map(s => el('tr', {}, el('td', {}, el('button', { class: 'btn-link', text: s.name, attrs: { type: 'button' }, data: { pickSite: s.id } })),
                ...(s.linked ? [el('td', { text: num(s.visits) }), el('td', { text: changeText(pctChange(s.visits, s.prev_visits)) }), el('td', { text: num(s.requests) }), el('td', { text: changeText(pctChange(s.requests, s.prev_requests)) }),
                    el('td', {}, s.status === 'error' ? el('span', { class: 'badge badge-bad', text: 'could not read' }) : s.last_sync_at ? el('span', { text: s.last_sync_at + ' UTC' }) : el('span', { class: 'badge', text: 'waiting for the first read' }))]
                    : [el('td', { class: 'text-muted', text: 'Not linked to a Cloudflare zone', attrs: { colspan: '5' } })])));
            return setContent(container, el('h4', { text: 'All sites: the last 7 days' }), tableOf(['Site', 'Visits', 'vs the week before', 'Requests', 'vs the week before', 'Last read'], rows),
                muted('Visits are Cloudflare\'s count of page visits; requests count everything browsers asked for (pages, images, files). Both include bots and are sampled estimates.'));
        }
        if (!(d.sources || []).length) return setContent(container, muted('This site is not linked to a Cloudflare zone yet.' + (canAdmin ? ' Link it under Traffic sources below.' : '')));
        const nodes = [];
        for (const s of d.sources) {
            nodes.push(el('h4', { text: s.label + ': ' + s.host }), muted('Account "' + s.account + '", zone ' + s.zone + '. Cloudflare edge requests, bots included.'));
            nodes.push(cfLink(':zone/analytics/traffic', 'Open the full analytics in Cloudflare'));
            if (s.status === 'error' && s.error) nodes.push(el('div', { class: 'alert alert-error', text: s.error }));
            if (s.note) nodes.push(el('div', { class: 'alert alert-warn', text: s.note }));
            if (!s.days.length) { nodes.push(muted(s.last_sync_at ? 'No traffic recorded yet.' : 'Reading the first numbers now. This takes a minute or two.')); continue; }
            const stat = (label, cur, prev) => el('p', {}, el('strong', { text: label + ': ' + num(cur) }), ' ', el('span', { class: 'text-muted', text: changeText(pctChange(cur, prev)) + ' (the 7 days before)' }));
            nodes.push(stat('Visits, last 7 days', s.last7.visits, s.prev7 ? s.prev7.visits : null), stat('Requests, last 7 days', s.last7.requests, s.prev7 ? s.prev7.requests : null),
                el('div', {}, trendBlock(s.days.map(x => x[1]), 'Requests per day', s.days.map(x => x[0]), s.days.every(x => x[2] === null || x[2] === undefined) ? null : { label: 'Visits', values: s.days.map(x => Number(x[2]) || 0) })));
            if (s.paths.length) nodes.push(el('h5', { text: 'Top pages (28 days)' }), capped(['Page', 'Requests'], s.paths.map(([p, n]) => el('tr', {}, el('td', { class: 'break-all', text: p }), el('td', { text: fmtInt(n) })))));
            if (s.referrers.length) nodes.push(el('h5', { text: 'Where visitors came from (28 days)' }), capped(['Referrer', 'Requests'], s.referrers.map(([h, n]) => el('tr', {}, el('td', { class: 'break-all', text: h }), el('td', { text: fmtInt(n) })))));
            else if ((s.unavailable || []).includes('referrers')) nodes.push(muted('Where visitors came from: Cloudflare does not include referrer data for this zone\'s plan, so it cannot be shown here. Search Console and Google Analytics cover it.'));
            const small = (title, rows, head) => rows && rows.length ? [el('h5', { text: title }), capped([head, 'Requests'], rows.map(([k, n]) => el('tr', {}, el('td', { text: k }), el('td', { text: fmtInt(n) }))))] : [];
            nodes.push(...small('Countries (28 days)', s.countries, 'Country'), ...small('Device types (28 days)', s.devices, 'Device'), ...small('Response codes (28 days): 404 means a page was not found, 5xx a server error', s.statuses, 'Code'));
            nodes.push(el('small', { class: 'text-muted', text: 'Last read ' + (s.last_sync_at || 'never') + ' UTC. Kept by Sitewright since ' + (s.since || '–') + '.' }));
            if (canAdmin && d.site_id) nodes.push(el('p', {}, smallButton('Read now', 'traffic-sync', d.site_id)));
        }
        setContent(container, ...nodes);
    }
    /** Google Analytics numbers: d = {sites:[...]} for every site, or one site's view. */
    function renderGa(container, d, canAdmin, siteId) {
        const num = v => v === null || v === undefined ? '–' : fmtInt(v);
        if (Array.isArray(d.sites)) {
            const any = d.sites.some(s => s.linked);
            if (!any) return setContent(container, muted('No site is linked to a Google Analytics property yet.' + (canAdmin ? ' Link them under Google Analytics properties below.' : '')));
            const rows = d.sites.map(s => el('tr', {}, el('td', {}, el('button', { class: 'btn-link', text: s.name, attrs: { type: 'button' }, data: { pickSite: s.id } })),
                ...(s.linked ? [el('td', { text: num(s.last7 && s.last7.sessions) }), el('td', { text: changeText(pctChange(s.last7 && s.last7.sessions, s.prev7 && s.prev7.sessions)) }), el('td', { text: num(s.last7 && s.last7.views) }), el('td', { text: changeText(pctChange(s.last7 && s.last7.views, s.prev7 && s.prev7.views)) }),
                    el('td', {}, s.status === 'error' ? el('span', { class: 'badge badge-bad', text: 'could not read' }) : s.last_sync_at ? el('span', { text: s.last_sync_at + ' UTC' }) : el('span', { class: 'text-muted', text: 'waiting for the first read' }))]
                    : [el('td', { class: 'text-muted', text: 'Not linked to a Google Analytics property', attrs: { colspan: '5' } })])));
            return setContent(container, el('h4', { text: 'All sites: the last 7 days' }), tableOf(['Site', 'Sessions', 'vs the week before', 'Page views', 'vs the week before', 'Last read'], rows),
                muted('Sessions are visits as Google Analytics counts them. People who block the tag are missing.'));
        }
        if (!d.linked) return setContent(container, muted('This site is not linked to a Google Analytics property yet.' + (canAdmin ? ' Link it under Google Analytics properties below.' : '')));
        const nodes = [el('h4', { text: d.property || 'Google Analytics' })];
        if (d.status === 'error' && d.error) nodes.push(el('div', { class: 'alert alert-error', text: d.error }));
        if (!d.last_sync_at) { nodes.push(muted('Reading the first numbers now. This takes a minute or two.')); }
        else if (!(d.days || []).length) { nodes.push(muted('Google Analytics has no visits recorded for this property in the last 28 days.')); }
        else {
            const stat = (label, cur, prev) => el('p', {}, el('strong', { text: label + ': ' + num(cur) }), ' ', el('span', { class: 'text-muted', text: changeText(pctChange(cur, prev)) + ' (the 7 days before)' }));
            nodes.push(stat('Sessions, last 7 days', d.last7 && d.last7.sessions, d.prev7 && d.prev7.sessions), stat('Page views, last 7 days', d.last7 && d.last7.views, d.prev7 && d.prev7.views));
            if (d.totals) nodes.push(el('p', {}, el('strong', { text: 'Last 28 days: ' }), num(d.totals.sessions) + ' sessions, ' + num(d.totals.users) + ' people, ' + num(d.totals.views) + ' page views, ' + num(d.totals.engaged) + ' engaged sessions. '), el('small', { class: 'text-muted', text: 'People are counted once over the whole period, so they cannot be added up from the days.' }));
            nodes.push(el('div', {}, trendBlock(d.days.map(x => x[1]), 'Sessions per day', d.days.map(x => x[0])), muted((d.time_zone ? 'Days are in the property\'s time zone (' + d.time_zone + '). ' : '') + 'The newest days can still change.')));
            if ((d.pages || []).length) nodes.push(el('h5', { text: 'Top pages (28 days)' }), tableOf(['Page', 'Views', 'People'], d.pages.map(([p, s, u, v]) => el('tr', {}, el('td', { class: 'break-all', text: p }), el('td', { text: fmtInt(v) }), el('td', { text: fmtInt(u) })))));
            if ((d.channels || []).length) nodes.push(el('h5', { text: 'Where sessions came from (28 days)' }), tableOf(['Channel', 'Sessions', 'People'], d.channels.map(([c, s, u]) => el('tr', {}, el('td', { text: c }), el('td', { text: fmtInt(s) }), el('td', { text: fmtInt(u) })))));
        }
        nodes.push(el('small', { class: 'text-muted', text: 'Last read ' + (d.last_sync_at || 'never') + ' UTC.' }));
        if (canAdmin && siteId) nodes.push(el('p', {}, smallButton('Read now', 'ga-sync', siteId)));
        setContent(container, ...nodes);
    }
    /** Page views the plugin counted on one site: d = {state, fetched_at, error, days:[[day,views]], week:{cur,prev}|null, pages:[[path,views]]}. */
    function renderVisits(container, d, siteId) {
        if (!siteId) return setContent(container, muted('Choose a site in the header to see the page views its plugin counted.'));
        const num = v => v === null || v === undefined ? '–' : fmtInt(v);
        if (d.state === 'not_allowed') return setContent(container, muted('Not counting yet. On the WordPress site, under Settings, Sitewright, tick "Visit counts" (plugin 1.4 or newer). Nothing is counted until you do.'));
        if (d.state === 'unsupported') return setContent(container, muted('This site\'s plugin is older than 1.4. Update the Sitewright plugin to count page views.'));
        if (d.state === 'error' && d.error) return setContent(container, el('div', { class: 'alert alert-error', text: d.error }));
        if (!(d.days || []).length) return setContent(container, muted(d.state === 'ok' ? 'Counting is on, and no page views have been counted yet.' : 'Not read from this site yet.'));
        const nodes = [];
        if (d.week) nodes.push(el('p', {}, el('strong', { text: 'Page views, last 7 days: ' + num(d.week.cur) }), ' ', el('span', { class: 'text-muted', text: changeText(pctChange(d.week.cur, d.week.prev)) + ' (the 7 days before)' })));
        nodes.push(el('div', {}, trendBlock(d.days.map(x => x[1]), 'Page views per day', d.days.map(x => x[0]))));
        if ((d.pages || []).length) nodes.push(el('h5', { text: 'Most viewed pages (28 days)' }), el('div', { class: 'scroll-box' }, tableOf(['Page', 'Views'], d.pages.map(([p, n]) => el('tr', {}, el('td', { class: 'break-all', text: p }), el('td', { text: fmtInt(n) }))))));
        nodes.push(el('small', { class: 'text-muted', text: 'Read ' + (d.fetched_at || 'never') + ' UTC. Counted by the plugin on the site: signed-in users, bots and visitors who send Do Not Track are left out.' }));
        setContent(container, ...nodes);
    }
    /** The host's own access log for the chosen site, in the Traffic card for what the site itself counts: requests per day, busiest pages and crawlers. f = a saved read {data, read_at} or null. */
    function renderHostTraffic(container, f, canRead) {
        const d = (f && f.data) || {}, nodes = [el('h5', { text: 'Requests the web server saw (host access log)' })], days = Object.entries(d.days || {});
        if (!f || !d.found) nodes.push(muted(f && d.note ? d.note : 'Not read from the host yet.'));
        else {
            nodes.push(muted(d.month + ': ' + d.requests + ' requests, including bots and crawlers; AI crawler requests ' + (d.ai_hits || 0) + (d.excluded ? '; ' + d.excluded + ' from your own addresses (Settings) left out' : '') + '. Read ' + f.read_at + ' UTC.'));
            if (days.length > 1) nodes.push(el('div', {}, trendBlock(days.map(x => x[1]), 'Requests per day', days.map(x => x[0]))));
            if ((d.top_paths || []).length) nodes.push(el('div', { class: 'scroll-box' }, tableOf(['Page', 'Requests'], d.top_paths.slice(0, 10).map(r => el('tr', {}, el('td', { class: 'break-all', text: r.path }), el('td', { text: fmtInt(r.count) }))))));
            if ((d.bots || []).length) nodes.push(muted('Crawlers and bots: ' + d.bots.map(r => r.name + ' ' + r.count).join(', ') + '.'));
        }
        if (canRead) nodes.push(el('p', {}, smallButton('Update from the host', 'htr-read')));
        setContent(container, ...nodes);
    }
    /** Which Google Analytics property each site reads: state = {accounts:[{id,label,email,error,properties:[{id,name,account}]}], missing:[{id,label}], links:[{site_id,account_id,property_id,last_status,last_sync_at,last_error}]}. */
    function renderGaLinks(container, state, sites) {
        const accounts = state.accounts || [], missing = state.missing || [], links = state.links || [], nodes = [];
        for (const a of accounts) if (a.error) nodes.push(el('div', { class: 'alert alert-error', text: a.label + ': ' + a.error }));
        if (missing.length) nodes.push(el('div', { class: 'alert alert-warn', text: 'Not allowed to read Google Analytics yet: ' + missing.map(m => m.label).join(', ') + '. Use Allow Google Analytics next to the account under Analytics, Google accounts.' }));
        if (!accounts.length) { nodes.push(muted('No Google account has allowed Google Analytics yet.')); return setContent(container, ...nodes); }
        if (Array.isArray(sites) && sites.length) {
            const rows = sites.map(site => {
                const l = links.find(x => Number(x.site_id) === Number(site.id));
                const sel = el('select', { attrs: { id: 'ga-link-' + site.id, 'aria-label': 'Google Analytics property for ' + site.name } }, el('option', { text: 'Not linked', attrs: { value: '' } }),
                    ...accounts.filter(a => (a.properties || []).length).map(a => el('optgroup', { attrs: { label: a.label + (a.email ? ' (' + a.email + ')' : '') } }, ...a.properties.map(p => el('option', { text: p.name + ' (' + p.account + ')', attrs: { value: a.id + '|' + p.id } })))));
                sel.value = l ? l.account_id + '|' + l.property_id : '';
                const status = l ? [el('span', { class: 'badge' + (l.last_status === 'ok' ? ' badge-ok' : l.last_status === 'error' || l.last_status === 'reauth' ? ' badge-bad' : ''), text: l.last_status }), l.last_sync_at ? ' ' + l.last_sync_at + ' UTC' : ' not read yet', l.last_error ? el('div', { class: 'text-muted break-all', text: l.last_error }) : null] : [muted('Not linked')];
                return el('tr', {}, el('th', { text: site.name, attrs: { scope: 'row' } }), el('td', {}, sel), el('td', {}, ...status), el('td', { class: 'row-actions' }, smallButton('Save', 'ga-link-save', site.id, 'btn-primary')));
            });
            nodes.push(el('div', { class: 'table-wrap' }, el('table', { class: 'data-table' }, el('thead', {}, el('tr', {}, ...['Site', 'Google Analytics property', 'Reading', ''].map(h => el('th', { text: h, attrs: { scope: 'col' } })))), el('tbody', {}, ...rows))));
        }
        setContent(container, ...nodes);
    }
    /** The accounts that traffic is read from: state = {sources:[{id,name,check_ok,check_msg,zones:[{id,name}],zones_error}], links:[{site_id,source_id,zone_id,zone_name,last_status,last_sync_at,last_error,note}]}. The token is only ever typed here. */
    function renderTrafficSources(container, state, sites) {
        const nodes = [], sources = state.sources || [], links = state.links || [];
        if (!sources.length) nodes.push(muted('No account connected yet. Create a read-only API token in Cloudflare (My Profile, API Tokens, Custom token) with two permissions, Zone: Zone: Read and Zone: Analytics: Read, and paste it below. It is stored encrypted and never shown again.'));
        for (const s of sources) {
            const bad = s.check_ok === false || s.zones_error;
            nodes.push(listItem([el('strong', { text: s.name }), ' ', el('span', { class: 'badge' + (bad ? ' badge-bad' : s.check_ok ? ' badge-ok' : ''), text: bad ? 'problem' : s.check_ok ? 'working' : 'not checked' }), el('br'), el('small', { class: 'text-muted', text: s.check_msg || '' }),
                s.zones_error ? el('div', { class: 'alert alert-error', text: s.zones_error }) : null], [smallButton('Test', 'traffic-test', s.id), smallButton('Remove', 'traffic-remove', s.id, 'btn-danger')]));
            if (!s.zones_error && Array.isArray(sites) && sites.length) {
                const rows = sites.map(site => {
                    const l = links.find(x => Number(x.site_id) === Number(site.id) && Number(x.source_id) === Number(s.id));
                    const sel = el('select', { attrs: { id: 'traffic-zone-' + s.id + '-' + site.id, 'aria-label': 'Cloudflare zone for ' + site.name } }, el('option', { text: 'Not linked', attrs: { value: '' } }), ...(s.zones || []).map(z => el('option', { text: z.name, attrs: { value: z.id } })));
                    sel.value = l ? l.zone_id : '';
                    const save = el('button', { class: 'btn btn-sm btn-primary', text: 'Save', attrs: { type: 'button' }, data: { action: 'traffic-link-save', id: site.id, source: s.id } });
                    return el('tr', {}, el('th', { text: site.name, attrs: { scope: 'row' } }), el('td', {}, sel), el('td', {}, ...(l ? [el('span', { class: 'badge' + (l.last_status === 'ok' ? ' badge-ok' : l.last_status === 'error' ? ' badge-bad' : ''), text: l.last_status }), l.last_error ? el('div', { class: 'text-muted break-all', text: l.last_error }) : null] : [muted('Not linked')])), el('td', {}, save));
                });
                nodes.push(el('div', { class: 'table-wrap' }, el('table', { class: 'data-table' }, el('thead', {}, el('tr', {}, ...['Site', 'Cloudflare zone', 'Reading', ''].map(h => el('th', { text: h, attrs: { scope: 'col' } })))), el('tbody', {}, ...rows))));
            }
        }
        const form = el('form', { class: 'form', attrs: { id: 'traffic-add-form', autocomplete: 'off' } },
            el('div', { class: 'form-row' }, el('label', { text: 'Name ', attrs: { for: 'traffic-name' } }, el('input', { attrs: { id: 'traffic-name', required: 'required', maxlength: '100', placeholder: 'Main Cloudflare' } })),
                el('label', { text: 'API token ', attrs: { for: 'traffic-token' } }, el('input', { attrs: { id: 'traffic-token', type: 'password', required: 'required', maxlength: '100', autocomplete: 'new-password' } }))),
            muted('Sites are matched to the zone their address belongs to; you can change that above afterwards.'), el('button', { class: 'btn btn-primary', text: 'Connect Cloudflare', attrs: { type: 'submit' } }));
        nodes.push(el('details', {}, el('summary', { text: sources.length ? 'Add another Cloudflare account' : 'Connect Cloudflare' }), form));
        if (!sources.length) nodes[nodes.length - 1].setAttribute('open', 'open');
        if (sources.length) nodes.push(el('p', {}, smallButton('Read all sites now', 'traffic-sync', 0, 'btn-primary')));
        setContent(container, ...nodes);
    }

    const BULK_ACTIONS = [['audit', 'Site audit'], ['seo', 'SEO analysis of the home page'], ['profile', 'Read the site again (setup guide)'], ['expiry', 'Check certificate and domain'], ['sync', 'Sync (sites with the plugin)'], ['watch', 'Watch the home page'], ['connectors', 'Read the Discourse and Piwigo connections'], ['cloudflare', 'Read Cloudflare again'], ['alias_on', 'Mark as alias'], ['alias_off', 'Not an alias'], ['tie_host', 'Tie to a hosting account'], ['untie_host', 'Untie from its hosting account']];
    /** What a bulk run did: d = {label, queued, skipped:[{site,reason}], unknown}. */
    function renderBulkResult(container, d) {
        const n = Number(d.queued) || 0, skipped = d.skipped || [];
        setContent(container, el('p', { class: n ? 'alert alert-ok' : 'alert alert-warn' }, el('strong', { text: d.label + ': ' + (n ? n + ' queued' : 'nothing queued') }), skipped.length ? ', ' + skipped.length + ' skipped.' : '.',
            n && /audit/i.test(d.label) ? ' Audits start as workers are free, up to the limit at once; follow them under Site audit.' : (n ? ' They run in the background.' : '')),
            d.queue ? el('p', { text: d.queue.running + ' audit' + (Number(d.queue.running) === 1 ? '' : 's') + ' running now (up to ' + d.queue.limit + ' at once); ' + d.queue.waiting + ' waiting in line, and each starts as one finishes.' }) : null,
            skipped.length ? el('ul', {}, ...skipped.map(s => el('li', {}, el('strong', { text: s.site }), ': ' + s.reason))) : null,
            Number(d.unknown) ? muted(d.unknown + ' chosen site' + (Number(d.unknown) === 1 ? ' was' : 's were') + ' not found.') : null);
    }
    /** The bar above the sites list: choose sites with the boxes (or all), choose one action, run it. */
    function bulkBar() {
        const sel = el('select', { attrs: { id: 'bulk-action', 'aria-label': 'Action to run' } }, ...BULK_ACTIONS.map(([v, l]) => el('option', { text: l, attrs: { value: v } })));
        const acct = el('select', { attrs: { id: 'bulk-account', 'aria-label': 'Hosting account to tie to' } }, ...hostCtx.accounts.filter(a => a.kind !== 'mcp').map(a => el('option', { text: a.name, attrs: { value: String(a.id) } })));
        acct.hidden = true; sel.addEventListener('change', () => { acct.hidden = sel.value !== 'tie_host'; });
        return el('div', { class: 'bulk-bar' }, el('label', {}, el('input', { attrs: { type: 'checkbox', id: 'sites-pick-all' }, data: { change: 'sites-pick-all' } }), ' Select all'), ' ', sel, ' ', acct, ' ',
            smallButton('Run on selected sites', 'sites-bulk', '', 'btn-primary'), ' ', smallButton('Run on all sites', 'sites-bulk-all', ''), el('div', { class: 'list-area', attrs: { id: 'bulk-result' } }));
    }

    /** The manual steps for a finding, as plain text in a collapsed list. Server text is never HTML. */
    function howTo(remedy) {
        const steps = (remedy && remedy.steps) || [];
        return steps.length ? el('details', { class: 'how-to' }, el('summary', { text: 'How to fix' }), el('ol', {}, ...steps.map(x => el('li', { text: String(x) })))) : null;
    }

    /** The one-click fix for a finding type: a button when it can run, the reason when it cannot; viewers only get a note. */
    function fixControl(remedy, auditId, code, canEdit) {
        const f = remedy && remedy.fix;
        if (!f) return null;
        if (!canEdit) return el('div', { class: 'fix-row' }, el('small', { class: 'text-muted', text: 'A one-click fix exists (' + f.label + '); editors can press it.' }));
        if (!f.available) return el('div', { class: 'fix-row' }, el('small', { class: 'text-muted', text: f.why_not || 'This fix is not available right now.' }));
        return el('div', { class: 'fix-row' }, el('button', { class: 'btn btn-secondary btn-sm', text: f.label, attrs: { type: 'button' },
            data: Object.assign({ action: 'audit-fix', audit: auditId, fix: f.action, code }, f.confirm ? { confirm: '1' } : {}) }), ' ', el('span', { class: 'fix-msg', attrs: { 'aria-live': 'polite' } }));
    }

    function renderSiteAuditReport(container, data, canEdit = true) {
        const a = data.audit, s = a.summary || {};
        const empty = Number(a.pages) === 0;   // nothing was read (robots.txt blocked the site): no score, and every old issue must not be called fixed
        const lines = [el('p', { class: 'no-print' }, exportLink('/audit/' + a.id + '?part=issues', 'Download issues (CSV)'), ' ', exportLink('/audit/' + a.id + '?part=pages', 'Download pages (CSV)'), ' ', printButton('Site audit: ' + a.base_url)),
            empty ? el('p', {}, el('strong', { text: a.base_url })) : el('p', {}, el('strong', { text: a.base_url }), ' ' + a.pages + ' pages checked, average score ' + (s.avg_score === null || s.avg_score === undefined ? '–' : s.avg_score) + '/100.'
            + (s.new !== null && s.new !== undefined ? ' Since the previous audit: ' + s.new + ' new, ' + s.fixed + ' fixed.' : ' This is the first audit of this site, so there is nothing to compare with yet.'))];
        if (s.note) lines.push(el('div', { class: 'alert alert-warn', text: String(s.note) }));
        if (Number(a.stopped_early)) lines.push(el('div', { class: 'alert alert-warn', text: 'The audit stopped early at its page or time limit, so some pages were not checked. Raise the limits under Settings → Monitoring to cover more.' }));
        if (s.issues_truncated) lines.push(muted('There were more issues than are stored; the list shows the first 5,000.'));
        if (Number(s.actions_skipped) > 0) lines.push(muted(fmtInt(s.actions_skipped) + ' link' + (Number(s.actions_skipped) === 1 ? '' : 's') + ' that trigger an action (share buttons, add to cart, log out) were left out: they are not pages.'));
        const fo = s.fix_once || [];
        if (fo.length) {
            const pathOf = u => { try { const x = new URL(u); return x.pathname + x.search; } catch (e) { return String(u); } };
            const frows = fo.map(f => {
                const redirected = f.code === 'redirected_link';
                const fix = redirected ? el('span', { text: 'Change the link to ' + (f.destination || 'its final address') + '. It is usually in a menu, widget or the theme, so one change fixes every page.' })
                    : f.suggestion ? el('span', {}, canEdit ? el('button', { class: 'btn btn-secondary btn-sm', text: 'Redirect to ' + f.suggestion.target, attrs: { type: 'button' }, data: { action: 'redirect-accept', uri: pathOf(f.target), target: f.suggestion.target, project: a.project_id } }) : el('span', { class: 'break-all', text: 'Redirect to ' + f.suggestion.target }),
                        ' ', el('span', { class: 'badge', text: f.suggestion.score + '% match' }), el('br'), el('small', { class: 'text-muted', text: 'Or restore the page, or remove the link.' }))
                    : el('span', { text: 'Restore the page, redirect it to a page that fits, or remove the link.' });
                return el('tr', {}, el('td', { class: 'break-all' }, el('strong', { text: pathOf(f.target) }), el('br'), el('small', { class: 'text-muted', text: redirected ? 'redirects to ' + (f.destination || '?') : 'missing' + (f.status ? ' (HTTP ' + f.status + ')' : '') })),
                    el('td', { text: String(f.pages) }), el('td', {}, fix), el('td', { class: 'break-all' }, el('small', { class: 'text-muted', text: (f.sample || []).map(pathOf).join(', ') + (f.pages > (f.sample || []).length ? ', …' : '') })));
            });
            lines.push(el('h4', { text: 'Fix once, fixes many' }), muted('The same link is on many pages. Each row is one thing to change.'), tableOf(['Link', 'Pages', 'What to do', 'For example on'], frows));
        }
        const types = data.types || [];
        if (!types.length) { lines.push(el('div', { class: 'alert alert-info', text: 'No issues found.' })); return setContent(container, ...lines); }
        const rows = types.map(t => el('tr', {}, el('td', {}, sevBadge(t.severity)), el('td', { class: 'audit-problem' }, el('strong', { text: t.title }), el('br'), el('small', { class: 'text-muted', text: t.advice }), howTo(t.remedy), fixControl(t.remedy, a.id, t.code, canEdit)), el('td', { text: String(t.count) }),
            el('td', {}, el('button', { class: 'btn btn-secondary btn-sm', text: 'Show pages', attrs: { type: 'button' }, data: { action: 'audit-issues', id: a.id, code: t.code } }))));
        setContent(container, ...lines, tableOf(['Priority', 'Problem', 'Count', ''], rows));
    }

    function renderSiteAuditIssues(container, data) {
        const rows = (data.issues || []).map(i => el('tr', {}, el('td', {}, sevBadge(i.severity)), el('td', { class: 'break-all', text: i.url }), el('td', { text: i.detail || '' })));
        setContent(container, rows.length ? tableOf(['Priority', 'Page', 'Detail'], rows) : muted('Nothing to list.'));
    }

    function renderSiteAuditPages(container, data) {
        const rows = (data.pages || []).map(p => el('tr', {}, el('td', { class: 'break-all' }, p.url, p.title ? el('br') : null, p.title ? el('small', { class: 'text-muted', text: p.title }) : null),
            el('td', { text: p.score === null ? '–' : String(p.score) }), el('td', { text: fmtInt(p.word_count) }), el('td', { text: p.load_ms + ' ms' }), el('td', { text: String(p.inbound) }), el('td', { text: Number(p.noindex) ? 'noindex' : '' })));
        setContent(container, rows.length ? tableOf(['Page (worst first)', 'Score', 'Words', 'Fetch time', 'Linked from', 'Notes'], rows) : muted('No pages.'));
    }

    /** Suggested redirects for the 404 log. Accepting creates a 301 rule; viewers can read but not accept. */
    function renderRedirectSuggestions(container, data, canEdit) {
        if (!data.has_inventory) return setContent(container, muted('No list of your live pages yet. Run a site audit (or crawl a sitemap) for this site, then come back: suggestions are matched against it.'),
            el('p', {}, el('button', { class: 'btn btn-secondary btn-sm', text: 'Go to Site Audit', attrs: { type: 'button' }, data: { goto: 'site-audit' } })));
        const items = data.items || [];
        const more = data.unmatched ? muted(data.unmatched + ' more 404 address' + (data.unmatched === 1 ? ' has' : 'es have') + ' no good match; add a rule for those by hand.') : null;
        if (!items.length) return setContent(container, muted('Nothing to suggest right now.'), more);
        const rows = items.map(i => el('tr', {}, el('td', { class: 'break-all' }, el('strong', { text: i.uri }), el('br'), el('small', { class: 'text-muted', text: fmtInt(i.hits) + ' hit' + (Number(i.hits) === 1 ? '' : 's') })),
            el('td', {}, ...i.suggestions.flatMap(s => [el('div', { class: 'suggestion' },
                canEdit ? el('button', { class: 'btn btn-secondary btn-sm', text: 'Redirect to ' + s.target, attrs: { type: 'button' }, data: { action: 'redirect-accept', uri: i.uri, target: s.target, project: i.project_id } }) : el('span', { class: 'break-all', text: s.target }),
                ' ', el('span', { class: 'badge', text: s.score + '% match' + (s.score < 55 ? ', low confidence' : '') }), ' ', el('small', { class: 'text-muted', text: s.reason }))]))));
        setContent(container, el('p', { class: 'no-print' }, exportLink('/redirect-suggestions', 'Download CSV', true)), tableOf(['404 address', 'Suggested pages'], rows), more);
    }

    const rate = (v, good, ok) => v <= good ? ['Good', 'check-ok'] : v <= ok ? ['Needs work', 'check-warn'] : ['Poor', 'check-bad'];
    /** Core Web Vitals result card. A refused measurement shows its reason instead of numbers. */
    function renderPageSpeed(container, run) {
        if (run.status !== 'ok') return setContent(container, el('div', { class: 'alert ' + (run.status === 'rate_limited' ? 'alert-warn' : 'alert-error'), text: run.error || 'The measurement did not complete.' }));
        const sec = v => (v / 1000).toFixed(1) + ' s';
        const metric = (label, shown, r) => el('tr', {}, el('td', { text: label }), el('td', { text: shown }), el('td', {}, r ? el('span', { class: 'check ' + r[1], text: r[0] }) : null));
        const rows = [];
        if (run.lcp_ms !== null) rows.push(metric('Largest Contentful Paint', sec(run.lcp_ms), rate(run.lcp_ms, 2500, 4000)));
        if (run.cls !== null) rows.push(metric('Layout shift', String(run.cls), rate(run.cls, 0.1, 0.25)));
        if (run.tbt_ms !== null) rows.push(metric('Total blocking time', run.tbt_ms + ' ms', rate(run.tbt_ms, 200, 600)));
        if (run.fcp_ms !== null) rows.push(metric('First Contentful Paint', sec(run.fcp_ms), rate(run.fcp_ms, 1800, 3000)));
        if (run.ttfb_ms !== null) rows.push(metric('Server response time', run.ttfb_ms + ' ms', rate(run.ttfb_ms, 800, 1800)));
        const field = [];
        if (run.field_lcp_ms !== null) field.push(metric('Largest Contentful Paint (real users)', sec(run.field_lcp_ms), rate(run.field_lcp_ms, 2500, 4000)));
        if (run.field_cls !== null) field.push(metric('Layout shift (real users)', String(run.field_cls), rate(run.field_cls, 0.1, 0.25)));
        if (run.field_inp_ms !== null) field.push(metric('Interaction to Next Paint (real users)', run.field_inp_ms + ' ms', rate(run.field_inp_ms, 200, 500)));
        setContent(container, el('h4', { text: 'Core Web Vitals' }),
            el('p', {}, el('strong', { text: 'Performance score ' + (run.perf_score === null ? '–' : run.perf_score) + '/100' }), ' (' + run.strategy + ', measured by Google PageSpeed Insights ' + run.fetched_at + ').'),
            tableOf(['Measure', 'Value', 'Rating'], rows.concat(field)),
            field.length ? muted('"Real users" figures come from Chrome users over the last 28 days. They are what Google uses for ranking, and only exist for pages with enough visits.') : muted('No real-user data exists for this page yet (too few visits), so only the lab test above is shown.'));
    }

    const OPP_LABELS = { ctr_gap: 'Low click-through', striking_distance: 'Within reach of page one', cannibalisation: 'Pages competing', falling: 'Losing clicks' };
    /** Search opportunities: what to fix first, ranked by the clicks it could win back (a rough estimate). */
    function renderOpportunities(container, data) {
        if (!data.has_data) return setContent(container, muted('No Search Console data for this view yet. Connect Search Console under Settings, Connections, Google and choose which site each connection belongs to; the first import runs within a day (or press Sync now there).'),
            el('p', {}, el('button', { class: 'btn btn-secondary btn-sm', text: 'Go to Settings', attrs: { type: 'button' }, data: { goto: 'settings' } })));
        const items = data.items || [];
        if (!items.length) return setContent(container, muted('Nothing stands out right now. Opportunities need at least the minimum number of impressions set under Settings.'));
        const lead = el('p', {}, el('strong', { text: items.length + ' opportunit' + (items.length === 1 ? 'y' : 'ies') }), ' worth roughly ' + fmtInt((data.summary && data.summary.potential_clicks) || 0) + ' more clicks over 28 days.' + (data.last_sync_at ? ' Data from ' + data.last_sync_at + '.' : ''));
        const rows = items.map(i => el('tr', {},
            el('td', {}, el('span', { class: 'badge' + (i.type === 'falling' ? ' badge-bad' : ''), text: OPP_LABELS[i.type] || i.type })),
            el('td', { class: 'break-all' }, el('strong', { text: i.query }), i.site ? el('small', { class: 'text-muted', text: '  ' + i.site }) : null, i.page ? el('br') : null, i.page ? el('small', { class: 'text-muted', text: i.page }) : null,
                ...(i.other_pages || []).flatMap(p => [el('br'), el('small', { class: 'text-muted', text: 'also: ' + p })]), el('br'), el('small', { class: 'text-muted', text: i.advice })),
            el('td', { text: fmtInt(i.impressions) }), el('td', { text: i.type === 'falling' ? fmtInt(i.previous_clicks) + ' → ' + fmtInt(i.clicks) : fmtInt(i.clicks) }),
            el('td', { text: i.type === 'falling' ? '–' : i.ctr + '% at #' + i.position }), el('td', { text: i.potential_clicks > 0 ? '+' + fmtInt(i.potential_clicks) : '–' })));
        setContent(container, el('p', { class: 'no-print' }, exportLink('/opportunities', 'Download CSV', true), ' ', printButton('Search opportunities')), lead, tableOf(['Type', 'Query and page', 'Views', 'Clicks', 'Click-through', 'Could gain'], rows), data.note ? muted(data.note) : null);
    }

    /** "All sites" dashboard table. A missing number is a dash, never 0. */
    /** "+12% against the week before", or '' when either week is unknown. */
    function weekChange(cur, prev) {
        if (cur === null || cur === undefined || prev === null || prev === undefined) return '';
        if (Number(prev) === 0) return Number(cur) > 0 ? 'new' : '';
        const p = Math.round((cur - prev) / prev * 100);
        return (p > 0 ? '+' : '') + p + '% vs the week before';
    }
    const overviewView = { mode: 'table', data: null };
    try { if (window.localStorage.getItem('sw-overview') === 'cards') overviewView.mode = 'cards'; } catch (e) { /* storage blocked: stay on the table */ }
    const needsAttention = s => Number(s.down) > 0 || (Array.isArray(s.updates) && s.updates.length > 0) || !!(s.forum && (s.forum.behind > 0 || s.forum.problems > 0)) || !!(s.gallery && s.gallery.update);

    /** The totals above the site list. Only sites that have the number count; a site without Google Analytics adds nothing rather than a zero. */
    function renderNetworkStats(sites) {
        const box = document.getElementById('network-stats'); if (!box) return;
        const total = (a, b) => { const have = sites.filter(s => s[a] !== null && s[a] !== undefined); return have.length ? { cur: have.reduce((n, s) => n + Number(s[a]), 0), prev: have.reduce((n, s) => n + Number(s[b] || 0), 0), n: have.length } : null; };
        const tile = (title, t, note) => el('div', { class: 'stat-card' }, el('div', { class: 'stat-info' }, el('h3', { text: title }), el('p', { class: 'stat-value', text: t === null ? '–' : fmtInt(t.cur) }), el('p', { class: 'text-muted', text: t === null ? note : (weekChange(t.cur, t.prev) || '') + (t.n < sites.length ? ' (' + t.n + ' of ' + sites.length + ' sites)' : '') })));
        const ga = total('sessions', 'sessions_prev'), cf = total('visits', 'visits_prev'), own = total('counted', 'counted_prev');
        const attn = sites.filter(needsAttention).length;
        const gal = sites.filter(s => s.gallery && s.gallery.scanned);
        const photos = gal.reduce((n, s) => n + Number(s.gallery.no_title || 0), 0);
        setContent(box, tile('Visits, Google Analytics (7 days)', ga, 'Link a property under Settings, Connections, Google'), tile('Visits, Cloudflare (7 days)', cf, 'Connect an account under Settings, Connections, Traffic'),
            own ? tile('Page views counted on the sites (7 days)', own, '') : null,
            el('div', { class: 'stat-card' }, el('div', { class: 'stat-info' }, el('h3', { text: 'Sites that need you' }), el('p', { class: 'stat-value', text: String(attn) }), el('p', { class: 'text-muted', text: attn ? 'a page down, an update waiting or a problem reported' : 'nothing is waiting' }))),
            gal.length ? el('div', { class: 'stat-card' }, el('div', { class: 'stat-info' }, el('h3', { text: 'Photos without a real title' }), el('p', { class: 'stat-value', text: fmtInt(photos) }), el('p', { class: 'text-muted', text: 'across ' + gal.length + (gal.length === 1 ? ' gallery' : ' galleries') }))) : null);
    }

    /** The forum and gallery cards: one row per connected site, in a box that scrolls when there are many. */
    function renderForumGallery(sites) {
        const rowOf = (s, kind) => {
            const d = s[kind], badges = [];
            if (kind === 'forum') {
                badges.push(Number(d.behind) > 0 ? el('span', { class: 'badge badge-bad', text: d.behind + ' version' + (Number(d.behind) === 1 ? '' : 's') + ' behind' }) : el('span', { class: 'badge badge-ok', text: 'up to date' }));
                if (d.problems > 0) badges.push(el('span', { class: 'badge badge-bad', text: d.problems + ' problem' + (d.problems === 1 ? '' : 's') }));
            } else {
                badges.push(d.update ? el('span', { class: 'badge badge-bad', text: 'update waiting' }) : el('span', { class: 'badge badge-ok', text: 'up to date' }));
                if (d.scanned && d.no_title > 0) badges.push(el('span', { class: 'badge', text: fmtInt(d.no_title) + ' without a title' }));
            }
            const facts = kind === 'forum'
                ? [d.members !== null ? fmtInt(d.members) + ' members' : null, d.new_topics !== null ? fmtInt(d.new_topics) + ' new topics this week' : null, d.new_posts !== null ? fmtInt(d.new_posts) + ' new posts' : null]
                : [d.photos !== null ? fmtInt(d.photos) + ' photos' : null, d.albums !== null ? fmtInt(d.albums) + ' albums' : null, d.scanned && d.no_description > 0 ? fmtInt(d.no_description) + ' without a description' : null];
            return el('div', { class: 'mini-row' }, el('div', {}, el('button', { class: 'btn-link', text: s.name, attrs: { type: 'button' }, data: { pickSite: s.id } }), ' ', el('small', { class: 'text-muted', text: (kind === 'forum' ? 'Discourse ' : 'Piwigo ') + (d.version || '') })),
                el('div', { class: 'mini-badges' }, ...badges), el('small', { class: 'text-muted', text: facts.filter(Boolean).join(' · ') }));
        };
        for (const [id, kind, none] of [['forum-list', 'forum', 'No forum is connected. Connect one from a site\'s page.'], ['gallery-list', 'gallery', 'No gallery is connected. Connect one from a site\'s page.']]) {
            const box = document.getElementById(id); if (!box) continue;
            const rows = sites.filter(s => s[kind]).map(s => rowOf(s, kind));
            setContent(box, ...(rows.length ? rows : [muted(none)]));
        }
        const fg = document.getElementById('fg-note'); if (fg) { const n = sites.filter(s => s.forum).length, g = sites.filter(s => s.gallery).length; fg.textContent = n + ' forum' + (n === 1 ? '' : 's') + ', ' + g + ' galler' + (g === 1 ? 'y' : 'ies'); }
    }

    /** One card per site (the second dashboard view): the same numbers as the table, with a red edge on a site that needs you. */
    function overviewCards(sites) {
        const metric = (label, value, note) => el('div', { class: 'metric' }, el('span', { class: 'metric-label', text: label }), el('strong', { text: value }), note ? el('small', { class: 'text-muted', text: note }) : null);
        const num = v => (v === null || v === undefined) ? '–' : fmtInt(v);
        return el('div', { class: 'site-cards' }, ...sites.map(s => {
            const flags = [];
            if (Number(s.down) > 0) flags.push(el('span', { class: 'badge badge-bad', text: s.down + ' page' + (Number(s.down) === 1 ? '' : 's') + ' down' }));
            if (Array.isArray(s.updates) && s.updates.length) flags.push(el('span', { class: 'badge badge-bad', text: 'Updates: ' + s.updates.join(', ') }));
            if (s.forum && (s.forum.behind > 0 || s.forum.problems > 0)) flags.push(el('span', { class: 'badge badge-bad', text: 'Forum needs attention' }));
            if (s.gallery && s.gallery.update) flags.push(el('span', { class: 'badge badge-bad', text: 'Gallery update waiting' }));
            if (!Number(s.plugin)) flags.push(el('span', { class: 'badge', text: 'no plugin' }));
            if (healthSite(s.id) && healthSite(s.id).problems) flags.push(el('span', { class: 'badge badge-bad', text: healthSite(s.id).problems + ' to look at' }));
            if (runsOn(healthSite(s.id))) flags.push(el('span', { class: 'badge', text: 'Runs on: ' + runsOn(healthSite(s.id)) }));
            return el('div', { class: 'site-card' + (needsAttention(s) ? ' site-card-attn' : '') },
                el('div', { class: 'site-card-head' }, el('button', { class: 'btn-link', text: s.name, attrs: { type: 'button' }, data: { pickSite: s.id } }), el('small', { class: 'text-muted break-all', text: s.base_url })),
                el('div', { class: 'metrics' }, metric('Score', s.last_score === null || s.last_score === undefined ? '–' : String(s.last_score)),
                    metric('Visits (GA, 7d)', num(s.sessions), weekChange(s.sessions, s.sessions_prev)), metric('Clicks (28d)', num(s.clicks), s.impressions !== null && s.impressions !== undefined ? fmtInt(s.impressions) + ' impressions' : ''), metric('404s (30d)', num(s.not_found))),
                flags.length ? el('div', { class: 'site-card-flags' }, ...flags) : null);
        }));
    }

    function renderOverview(container, data, view) {
        const sites = data.sites || [];
        overviewView.data = data; renderNetworkStats(sites); renderForumGallery(sites);
        if (!sites.length) return setContent(container, muted('No sites yet. Add your first site under Sites.'));
        const mode = view || overviewView.mode;
        const num = v => (v === null || v === undefined) ? '–' : fmtInt(v);
        const toggle = el('span', { class: 'view-toggle no-print', attrs: { role: 'group', 'aria-label': 'How to show the sites' } }, ...[['table', 'Table'], ['cards', 'Cards']].map(([m, l]) => el('button', { class: 'btn btn-sm ' + (m === mode ? 'btn-primary' : 'btn-secondary'), text: l, attrs: { type: 'button', 'aria-pressed': m === mode ? 'true' : 'false' }, data: { action: 'overview-view', mode: m } })));
        const bar = el('p', { class: 'no-print' }, toggle, ' ', exportLink('/overview', 'Download CSV'), ' ', printButton('All sites overview'));
        const draw = list => mode === 'cards' ? overviewCards(list) : tableOf(list);
        const tableOf = list => {
        const head = el('thead', {}, el('tr', {}, ...['Site', 'Latest score', 'Watched pages', 'Updates waiting', 'Visits (GA, 7d)', 'Impressions (28d)', 'Clicks (28d)', '404s (30d)'].concat(healthState.data ? ['Runs on', 'Health'] : []).map(h => el('th', { text: h, attrs: { scope: 'col' } }))));
        const body = el('tbody', {}, ...list.map(s => el('tr', {},
            el('td', { class: 'site-cell', attrs: { title: s.base_url + (s.last_analyzed_at ? ' | analysed ' + s.last_analyzed_at : '') } }, el('button', { class: 'btn-link', text: s.name, attrs: { type: 'button' }, data: { pickSite: s.id } }), ' ', Number(s.plugin) ? null : el('span', { class: 'badge', text: 'no plugin' })),
            el('td', { text: s.last_score === null || s.last_score === undefined ? '–' : String(s.last_score) }),
            el('td', {}, s.watched ? String(s.watched) : '–', ...(Number(s.down) > 0 ? [' ', el('span', { class: 'badge badge-bad', text: s.down + ' down' })] : [])),
            el('td', {}, s.updates === null || s.updates === undefined ? '–' : s.updates.length ? el('span', { class: 'badge badge-bad', text: s.updates.join(', ') }) : el('span', { class: 'badge badge-ok', text: 'none' })),
            el('td', { text: num(s.sessions) }), el('td', { text: num(s.impressions) }), el('td', { text: num(s.clicks) }), el('td', { text: num(s.not_found) }),
            ...(healthState.data ? [el('td', { class: 'runs-cell', text: runsOn(healthSite(s.id)), attrs: { title: runsOn(healthSite(s.id)) } }), el('td', { class: 'nowrap' }, healthSite(s.id) && healthSite(s.id).problems ? el('span', { class: 'badge badge-bad', text: healthSite(s.id).problems + ' to look at' }) : el('span', { class: 'badge badge-ok', text: 'fine so far' }))] : []))));
        return el('div', { class: 'table-wrap' }, el('table', { class: 'data-table' }, head, body));
        };
        const bad = sites.filter(needsAttention), fine = sites.filter(s => !needsAttention(s));
        setContent(container, bar, bad.length ? draw(bad) : null, fine.length ? el('details', { class: 'fine-sites' + (bad.length ? '' : ' fine-all'), attrs: bad.length ? {} : { open: '' } }, el('summary', { text: fine.length === 1 ? '1 site is fine' : fine.length + ' sites are fine' }), draw(fine)) : null);
    }

    /** Search Console panel. state = {configured, redirect_uri, connections:[...]}; properties = {id: [{site_url}]} for connections being set up. */
    /** The Search Console property that matches a site's address (a domain property first), or null. */
    function suggestGscProperty(site, props) {
        let host; try { host = new URL(site.base_url).hostname.toLowerCase().replace(/^www\./, ''); } catch (e) { return null; }
        const urls = props.map(p => p.site_url);
        const hit = urls.find(u => u === 'sc-domain:' + host) || urls.find(u => { try { return new URL(u).hostname.toLowerCase().replace(/^www\./, '') === host; } catch (e) { return false; } });
        return hit || null;
    }
    /**
     * Google Search Console. state = {configured, redirect_uri, accounts:[{id,label,status,error,properties:[{site_url,permission}]}], links:[{connection_id,site_id,account_id,property_url,last_sync_at,last_status,last_error,rows_synced}]};
     * sites = [{id,name,base_url}]. Accounts are the Google sign-ins; each site is paired with a property of ANY of them in the table below.
     */
    function renderGsc(container, state, sites) {
        const nodes = [], accounts = state.accounts || [], links = state.links || [];
        if (!state.configured) {
            nodes.push(el('div', { class: 'alert' }, 'Not configured yet. Create an OAuth client (type "Web application") in the Google Cloud console, add ', el('code', { text: state.redirect_uri || 'https://YOUR-HOST/api/gsc/callback' }),
                ' as an authorized redirect URI, then enter the client under Settings, Integrations. The redirect happens in your browser, so the server does not need to be reachable from the internet.'));
        }
        nodes.push(el('h5', { text: 'Google accounts' }));
        if (!accounts.length) nodes.push(muted('No Google account connected yet. Each Google account you add shows all the Search Console properties it can see below.'));
        for (const a of accounts) {
            const bad = a.error || a.status === 'reauth';
            nodes.push(listItem([el('strong', { text: a.label }), ' ', el('small', { class: 'text-muted', text: a.service ? '(service account ' + a.email + ')' : a.email ? '(' + a.email + ')' : '(email not known: use Allow Google Analytics to learn it)' }), ' ', el('span', { class: 'badge' + (bad ? ' badge-bad' : ' badge-ok'), text: bad ? 'needs sign-in again' : (a.properties || []).length + ' propert' + ((a.properties || []).length === 1 ? 'y' : 'ies') + ' visible' }), ' ', el('span', { class: 'badge' + (a.analytics ? ' badge-ok' : ''), text: a.analytics ? 'Analytics allowed' : 'Analytics not allowed yet' }),
                a.error ? el('div', { class: 'alert alert-error', text: a.error }) : null,
                a.same_as ? el('div', { class: 'alert alert-warn', text: 'This sees exactly the same properties as "' + a.same_as + '", so it is the same Google account signed in twice. Use Merge: it keeps the earlier one with its links and takes this one\'s newer permissions. (Do not use Remove here: it would end the access both share.)' }) : null], [].concat(a.same_as_id ? [(() => { const b = smallButton('Merge into ' + a.same_as, 'gsc-merge', a.id, 'btn-primary'); b.dataset.into = String(a.same_as_id); return b; })()] : [], bad && !a.service && state.configured ? [smallButton('Sign in again', 'gsc-connect', a.id, 'btn-primary')] : [], [smallButton('Rename', 'gsc-rename', a.id)], a.analytics || bad || !state.configured ? [] : [smallButton('Allow Google Analytics', 'gsc-connect', a.id)], [smallButton('Remove account', 'gsc-disconnect', a.id, 'btn-danger')])));
        }
        if (state.configured) nodes.push(el('p', {}, smallButton(accounts.length ? 'Add another Google account' : 'Connect Google Search Console', 'gsc-connect', 0, 'btn-primary'),
            accounts.length ? el('small', { class: 'text-muted', text: ' A property you cannot see here belongs to a different Google account: add that account.' }) : null));
        nodes.push(el('p', {}, smallButton('Add a service account', 'gsc-service', 0), el('small', { class: 'text-muted', text: ' A robot Google identity with a key file: no sign-in, no expiry. Add its email as a user of each Search Console and Analytics property, then choose its key file here.' })));
        if (accounts.length && Array.isArray(sites) && sites.length) {
            const linkOf = id => links.find(l => Number(l.site_id) === Number(id));
            const rows = sites.map(site => {
                const l = linkOf(site.id);
                const sel = el('select', { attrs: { id: 'gsc-link-' + site.id, 'aria-label': 'Search Console property for ' + site.name } }, el('option', { text: 'Not linked', attrs: { value: '' } }),
                    ...accounts.filter(a => (a.properties || []).length).map(a => el('optgroup', { attrs: { label: a.label } }, ...a.properties.map(pr => el('option', { text: pr.site_url + ' (' + pr.permission + ')', attrs: { value: a.id + '|' + pr.site_url } })))));
                let suggested = false;
                if (l) sel.value = l.account_id + '|' + l.property_url;
                else for (const a of accounts) { const g = suggestGscProperty(site, a.properties || []); if (g) { sel.value = a.id + '|' + g; suggested = true; break; } }
                const status = l ? [el('span', { class: 'badge' + (l.last_status === 'ok' ? ' badge-ok' : l.last_status === 'error' || l.last_status === 'reauth' ? ' badge-bad' : ''), text: l.last_status }), l.last_sync_at ? ' ' + l.last_sync_at + ' UTC' : ' not imported yet', l.last_error ? el('div', { class: 'text-muted break-all', text: l.last_error }) : null] : [muted('Not linked')];
                return el('tr', {}, el('th', { text: site.name, attrs: { scope: 'row' } }), el('td', {}, sel, suggested ? el('br') : null, suggested ? el('small', { class: 'text-muted', text: 'Suggested: it matches this site\'s address. Press Save to use it.' }) : null),
                    el('td', {}, ...status), el('td', { class: 'row-actions' }, smallButton('Save', 'gsc-link-save', site.id, 'btn-primary'), l ? ' ' : null, l ? smallButton('Import now', 'gsc-sync', l.connection_id) : null));
            });
            nodes.push(el('h5', { text: 'Link each site to its property' }), el('div', { class: 'table-wrap' }, el('table', { class: 'data-table' },
                el('thead', {}, el('tr', {}, ...['Site', 'Search Console property', 'Import', ''].map(h => el('th', { text: h, attrs: { scope: 'col' } })))), el('tbody', {}, ...rows))));
        }
        setContent(container, el('h4', { text: 'Google Search Console' }), ...nodes);
    }

    function renderAudit(container, rows, append) {
        const items = rows.map(r => listItem([
            el('strong', { text: r.action }), ' ', el('span', { class: 'text-muted', text: (r.username || '-') + ' · ' + r.ip }), el('br'),
            el('small', { class: 'text-muted break-all', text: r.created_at + (r.detail ? ' · ' + r.detail : '') })], []));
        if (append) { container.append(...items); return; }
        setContent(container, ...(items.length ? items : [muted('No entries.')]));
    }

    function renderLocations(container, locs) {
        if (!locs.length) return setContent(container, muted('No locations added yet.'));
        setContent(container, ...locs.map(l => listItem([
            el('strong', { text: l.name }), sampleBadge(l), el('br'),
            el('small', { class: 'text-muted', text: [l.address, l.city, l.state, l.postal_code, l.country].filter(Boolean).join(', ') + (l.latitude !== null && l.latitude !== undefined ? ' | ' + l.latitude + ', ' + l.longitude : '') })],
            [smallButton('Edit', 'edit-location', l.id), smallButton('JSON-LD', 'location-schema', l.id), deleteButton('delete-location', l.id)])));
    }

    function renderSitemapResult(container, data, xmlHref) {
        setContent(container, el('div', { class: 'result-card' }, el('h4', { text: 'Crawl finished' }),
            el('p', { text: 'Pages fetched: ' + data.fetched + ' | URLs found: ' + data.total_found + ' | New: ' + data.added }),
            data.stopped_early ? muted('Stopped early (page cap ' + data.max_pages + ' or time budget reached).') : null,
            el('a', { class: 'btn btn-primary', text: 'Download XML Sitemap', attrs: { href: xmlHref, target: '_blank', rel: 'noopener' } })));
    }

    function renderDashboard(stats) {
        const set = (id, text) => { const n = document.getElementById(id); if (n) n.textContent = text; };
        set('stat-seo', stats.seo_score === null ? 'N/A' : String(stats.seo_score));
        set('stat-keywords', fmtInt(stats.total_keywords));
        set('stat-impressions', fmtInt(stats.impressions));
        set('stat-clicks', fmtInt(stats.clicks));
        const win = stats.window_days || 30;
        set('dashboard-note', 'Showing the last ' + win + ' days.' + (stats.includes_sample_data ? ' Includes generated SAMPLE data.' : ''));
        document.querySelectorAll('[data-card="impressions"] h3').forEach(h => { h.textContent = 'Impressions (' + win + 'd)'; });
        document.querySelectorAll('[data-card="clicks"] h3').forEach(h => { h.textContent = 'Clicks (' + win + 'd)'; });
        if (Array.isArray(stats.cards) && stats.cards.length) {
            const grid = document.getElementById('site-stats');
            if (grid) { stats.cards.forEach(id => { const c = grid.querySelector('[data-card="' + id + '"]'); if (c) { c.classList.remove('hidden'); grid.append(c); } });
                grid.querySelectorAll('.stat-card').forEach(c => c.classList.toggle('hidden', !stats.cards.includes(c.dataset.card))); }
        }
        const box = document.getElementById('recent-activity');
        if (!box) return;
        const items = (stats.recent_activity || []).map(a => el('p', { class: 'text-muted break-all', text:
            (a.type === 'competitor' ? 'Competitor analysis' : 'Analysis') + ' of ' + a.url + ' - score ' + a.score + '/100 (' + a.date + ')' + (Number(a.is_sample) === 1 ? ' [sample]' : '') }));
        setContent(box, ...(items.length ? items : [muted('No recent activity')]));
    }

    const DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
    let locationsById = {};

    function resetLocationForm(form) {
        form.reset(); form.elements.loc_id.value = '';
        document.getElementById('loc-form-title').textContent = 'New location';
        document.getElementById('loc-cancel').classList.add('hidden');
    }

    /** Fill the form from a stored location (all values via .value: never HTML). */
    function editLocation(l) {
        const form = document.getElementById('location-form');
        resetLocationForm(form);
        form.elements.loc_id.value = String(l.id);
        for (const f of ['name', 'phone', 'address', 'city', 'state', 'postal_code', 'country', 'email', 'website', 'latitude', 'longitude']) { form.elements[f].value = l[f] === null || l[f] === undefined ? '' : String(l[f]); }
        const hours = l.business_hours || {};
        for (const d of DAYS) { form.elements['open_' + d].value = hours[d] ? hours[d].open : ''; form.elements['close_' + d].value = hours[d] ? hours[d].close : ''; form.elements['closed_' + d].checked = !hours[d]; }
        document.getElementById('loc-form-title').textContent = 'Edit ' + l.name;
        document.getElementById('loc-cancel').classList.remove('hidden');
        form.classList.remove('hidden'); if (form.scrollIntoView) form.scrollIntoView({ block: 'nearest' });
    }

    /** {monday:{open,close},...} from the form; days that are empty or ticked "closed" are left out. null when no day has hours. */
    function hoursFromForm(form) {
        const out = {};
        for (const d of DAYS) {
            const o = form.elements['open_' + d].value, c = form.elements['close_' + d].value;
            if (!form.elements['closed_' + d].checked && o && c) out[d] = { open: o, close: c };
        }
        return Object.keys(out).length ? out : null;
    }

    // ------------------------------------------------------------------ settings page (pure renderers; wiring is further down)

    const SETTING_SOURCES = { default: 'Built-in default', file: 'Config file', saved: 'Saved here', env: 'Locked by server' };
    const newSettingsState = () => ({ group: 'mail', q: '', only: false, edits: {}, replacing: {}, errors: {}, testResult: {} });
    const settingId = key => 'set-' + key.replace(/[^a-z0-9]+/gi, '-');
    const allSettings = data => data.groups.flatMap(g => g.settings.map(s => Object.assign({ group: g.id }, s)));

    function settingValueText(s, v) {
        if (s.secret) return v ? '(new value)' : (s.value && s.value.set ? '(set)' : '(not set)');
        if (Array.isArray(v)) return v.length ? v.join(', ') : '(empty)';
        if (typeof v === 'boolean') return v ? 'On' : 'Off';
        return v === null || v === undefined || v === '' ? '(empty)' : String(v) + (s.unit ? ' ' + s.unit : '');
    }

    /** Changes the user has made but not saved: [{key,label,from,to,secret,effects}]. Equal-to-current edits are not changes. */
    function diffSettings(data, edits) {
        const changes = [];
        for (const s of allSettings(data)) {
            if (!(s.key in edits) || s.locked) continue;
            const v = edits[s.key];
            if (s.secret) { if (v === '' || v === undefined) continue; changes.push({ key: s.key, label: s.label, from: s.value && s.value.set ? '(set)' : '(not set)', to: '(new value)', secret: true, effects: s.danger ? s.danger_effects : [] }); continue; }
            if (JSON.stringify(v) === JSON.stringify(s.value)) continue;
            changes.push({ key: s.key, label: s.label, from: settingValueText(s, s.value), to: settingValueText(s, v), secret: false, effects: s.danger ? s.danger_effects : [] });
        }
        return { changes };
    }

    function settingMatches(s, q) {
        if (!q) return true;
        const hay = [s.label, s.help, s.key, s.env || ''].join(' ').toLowerCase();
        return q.toLowerCase().split(/\s+/).filter(Boolean).every(w => hay.includes(w));
    }

    function settingControl(s, st) {
        const id = settingId(s.key), cur = s.key in st.edits ? st.edits[s.key] : s.value;
        const common = { data: { setting: s.key, type: s.type }, attrs: { id, name: s.key } };
        let c;
        if (s.secret) {
            if (!st.replacing[s.key]) return null;
            c = el('input', { data: common.data, attrs: Object.assign({ type: 'password', autocomplete: 'new-password', placeholder: 'Paste the new value', spellcheck: 'false' }, common.attrs) });
            c.value = '';
        } else if (s.type === 'bool') {
            c = el('input', { data: common.data, attrs: Object.assign({ type: 'checkbox' }, common.attrs) }); c.checked = !!cur;
        } else if (s.type === 'enum') {
            c = el('select', { data: common.data, attrs: common.attrs }, ...s.enum.map(o => { const op = el('option', { text: o, attrs: { value: o } }); if (o === cur) op.selected = true; return op; }));
        } else if (s.type === 'list' || s.type === 'email_list') {
            c = el('textarea', { data: common.data, attrs: Object.assign({ rows: '3', spellcheck: 'false' }, common.attrs) }); c.value = (cur || []).join('\n');
        } else if (s.type === 'int' || s.type === 'float') {
            c = el('input', { data: common.data, attrs: Object.assign({ type: 'number', step: s.type === 'int' ? '1' : 'any' }, s.min !== null && s.min !== undefined ? { min: String(s.min) } : {}, s.max !== null && s.max !== undefined ? { max: String(s.max) } : {}, common.attrs) }); c.value = cur === null || cur === undefined ? '' : String(cur);
        } else {
            c = el('input', { data: common.data, attrs: Object.assign({ type: s.type === 'email' ? 'email' : 'text', autocomplete: 'off', spellcheck: 'false' }, common.attrs) }); c.value = cur === null || cur === undefined ? '' : String(cur);
        }
        if (s.locked) c.disabled = true;
        return c;
    }

    // A setting that only matters for one choice of another (SMTP fields vs Postal fields) is hidden while the other choice is selected; searching shows everything.
    function settingApplies(s, data, st) {
        if (!s.show_when) return true;
        const dep = s.show_when[0], other = data.groups.flatMap(g => g.settings).find(x => x.key === dep);
        if (!other) return true;
        return (dep in st.edits ? st.edits[dep] : other.value) === s.show_when[1];
    }

    function settingRow(s, st) {
        const id = settingId(s.key), ctl = settingControl(s, st), err = st.errors[s.key];
        const dirty = s.key in st.edits && !s.locked;
        const badge = el('span', { class: 'badge settings-src settings-src-' + s.source, text: (s.locked ? 'Locked · ' : '') + (SETTING_SOURCES[s.source] || s.source) });
        const head = el('div', { class: 'settings-row-head' }, el('label', { text: s.label, attrs: { for: ctl ? id : id + '-none' } }), badge, dirty ? el('span', { class: 'badge', text: 'Unsaved' }) : null);
        const body = [];
        if (s.secret) {
            const isSet = s.value && s.value.set;
            body.push(el('span', { class: 'settings-secret-state', text: isSet ? 'Set' + (s.changed_by ? ' by ' + s.changed_by : '') + (s.changed_at ? ', ' + s.changed_at : '') : 'Not set' }));
            if (ctl) body.push(ctl); else if (!s.locked) body.push(el('button', { class: 'btn btn-secondary btn-sm', text: isSet ? 'Replace' : 'Set a value', attrs: { type: 'button' }, data: { action: 'settings-replace-secret', key: s.key } }));
            if (isSet && s.source === 'saved') body.push(el('button', { class: 'btn btn-secondary btn-sm', text: 'Remove', attrs: { type: 'button' }, data: { action: 'settings-reset', key: s.key } }));
        } else {
            body.push(ctl);
            if (s.unit) body.push(el('span', { class: 'settings-unit', text: s.unit }));
        }
        const meta = [el('span', { class: 'mono settings-key', text: s.key + (s.env ? ' · ' + s.env : '') })];
        if (s.locked) meta.push(el('span', { text: 'Set by ' + s.env + ' on the server; change it there.' }));
        else if (s.source === 'saved') {
            meta.push(el('span', { text: 'Reset would use the ' + s.fallback + '.' }));
            if (!s.secret) meta.push(el('button', { class: 'btn btn-link btn-sm', text: 'Reset', attrs: { type: 'button' }, data: { action: 'settings-reset', key: s.key } }));
            if (!s.secret && s.changed_by) meta.push(el('span', { text: 'Saved by ' + s.changed_by + (s.changed_at ? ', ' + s.changed_at : '') }));
        } else if (s.source === 'file') {
            meta.push(el('button', { class: 'btn btn-secondary btn-sm', text: s.secret ? 'Move to encrypted storage' : 'Save this value here', attrs: { type: 'button' }, data: { action: 'settings-promote', key: s.key } }));
        }
        if (s.danger) meta.push(el('span', { class: 'settings-danger', text: 'Needs confirmation: ' + s.danger_effects.join(' ') }));
        return el('div', { class: 'settings-row' + (dirty ? ' settings-row-dirty' : '') + (err ? ' settings-row-error' : ''), data: { settingRow: s.key } },
            head, el('div', { class: 'settings-row-body' }, ...body), s.help ? el('p', { class: 'settings-help', text: s.help }) : null,
            err ? el('p', { class: 'settings-error', text: err, attrs: { role: 'alert' } }) : null, el('div', { class: 'settings-meta' }, ...meta));
    }

    function renderSettings(container, data, st) {
        const shown = (st.q ? data.groups : data.groups.filter(g => g.id === st.group));
        const nav = el('nav', { class: 'settings-nav', attrs: { 'aria-label': 'Settings groups' } },
            ...data.groups.map(g => {
                const n = g.changed_count + g.settings.filter(s => s.key in st.edits).length;
                return el('button', { class: 'settings-nav-item' + (g.id === st.group && !st.q ? ' active' : ''), attrs: { type: 'button', 'aria-current': g.id === st.group && !st.q ? 'true' : 'false' }, data: { action: 'settings-group', id: g.id } },
                    el('span', { text: g.label }), n ? el('span', { class: 'badge', text: String(n), attrs: { title: 'Changed from the default' } }) : null);
            }));
        const sel = el('select', { class: 'settings-nav-select', attrs: { 'aria-label': 'Settings group', id: 'settings-group-select' }, data: { change: 'settings-group-select' } },
            ...data.groups.map(g => { const o = el('option', { text: g.label, attrs: { value: g.id } }); if (g.id === st.group) o.selected = true; return o; }));
        const panels = [];
        for (const g of shown) {
            const rows = g.settings.filter(s => settingMatches(s, st.q) && (!st.only || s.source === 'saved' || s.key in st.edits) && (st.q || settingApplies(s, data, st)));
            if (!rows.length) continue;
            const kids = [el('legend', { text: g.label }), g.description && !st.q ? el('p', { class: 'text-muted', text: g.description }) : null];
            if (g.id === 'mail' && !st.q) kids.push(el('p', {}, el('button', { class: 'btn btn-secondary btn-sm', text: 'Send test mail to me', attrs: { type: 'button' }, data: { action: 'settings-test', name: 'mail' } }), ' ',
                el('span', { class: 'settings-test-result', text: st.testResult.mail || '', attrs: { role: 'status', 'aria-live': 'polite' } })));
            kids.push(...rows.map(s => settingRow(s, st)));
            panels.push(el('fieldset', { class: 'settings-group' }, ...kids));
        }
        if (!panels.length) panels.push(muted(st.q ? 'No setting matches “' + st.q + '”. Try a word from its description.' : 'Nothing here differs from its default.'));
        const ro = !st.q && data.readonly.length ? el('details', { class: 'settings-readonly' }, el('summary', { text: 'Set on the server (read-only)' }),
            ...data.readonly.map(r => el('div', { class: 'settings-row settings-row-ro' }, el('span', { class: 'mono', text: r.key }), ' ', el('span', { class: 'mono', text: Array.isArray(r.value) ? r.value.join(', ') : String(r.value === null ? '' : r.value) }), ' ', el('span', { class: 'badge', text: SETTING_SOURCES[r.source] || r.source })))) : null;
        setContent(container, data.encryption_ready ? null : el('div', { class: 'alert settings-note', text: 'app_key is not set, so secrets cannot be saved yet. Run php bin/gen-key.php and put the result in the config file as app_key.' }),
            el('div', { class: 'settings-layout' }, el('div', { class: 'settings-side' }, sel, nav), el('div', { class: 'settings-main' }, ...panels, ro)));
    }

    function renderSettingsBar(bar, data, st) {
        const { changes } = diffSettings(data, st.edits);
        bar.classList.toggle('hidden', !changes.length);
        // Do not rebuild the bar when nothing in it changed: a blur-triggered re-render would swap the button out from under a click.
        const sig = JSON.stringify(changes.map(c => c.key + '=' + c.to));
        if (bar.dataset.sig === sig) return;
        bar.dataset.sig = sig;
        if (!changes.length) { setContent(bar); return; }
        setContent(bar, el('span', { class: 'settings-bar-text' }, el('strong', { text: changes.length + (changes.length === 1 ? ' unsaved change' : ' unsaved changes') }), ': ' + changes.map(c => c.label).join(', ')),
            el('span', { class: 'settings-bar-actions' },
                el('button', { class: 'btn btn-secondary btn-sm', text: 'Review', attrs: { type: 'button' }, data: { action: 'settings-review' } }), ' ',
                el('button', { class: 'btn btn-secondary btn-sm', text: 'Discard', attrs: { type: 'button' }, data: { action: 'settings-discard' } }), ' ',
                el('button', { class: 'btn btn-primary btn-sm', text: 'Save changes', attrs: { type: 'button' }, data: { action: 'settings-save' } })));
    }

    // ------------------------------------------------------------------ test export (no side effects)

    const exported = { renderCertFound, certKeyCard, pickPhotos, el, renderScan, renderHosting, renderDnsAccounts, renderFoundSites, setSiteView, renderHostTraffic, renderHostCert, renderHostUsage, renderHostLog, renderHostAccessLog, renderHostForm, renderCloudflareConsole, workersInfo, sshCard, copyBox, renderAttention, renderSiteRuns, healthState, renderEmailEditor, renderCloudflareOverview, renderRobots, renderDiscourseSettings, renderDiscoursePermalinks, renderDiscourseReports, renderDiscourseChanges, renderPiwigoWording, renderCloudflare, aiSettings, renderRedirectAll, renderPageRules, renderClarity, renderGa, renderVisits, renderGaLinks, renderTraffic, renderTrafficSources, renderSiteSummary, renderPiwigoPhotos, renderPiwigoPlugin, renderPiwigoSuggestions, renderBulkResult, siteForUrl, watchTarget, renderPiwigo, renderDiscourse, renderMediaFill, renderMediaChanges, renderSiteImport, renderImportPicker, renderImportResult, renderCertificates, renderSiteProfile, renderAlertSummary, renderAlertLog, renderDevices, renderPageSpeed, renderOpportunities, renderRedirectSuggestions, renderSiteAudits, renderSiteAuditReport, renderSiteAuditIssues, renderSiteAuditPages, renderOverview, weekChange, renderWatchlist, renderWatchHistory, sparkline, renderSeoResults, renderContentResult, renderImageResults, renderAnalytics, render404Logs, renderRedirections, renderLocations, renderSitemapResult, renderDashboard, renderUsers, renderAudit, renderSites, renderGsc, hoursFromForm, editLocation, renderSettings, renderSettingsBar, diffSettings, newSettingsState };
    window.SW = exported;

    const cfgNode = document.getElementById('app-config');
    if (!cfgNode) return; // loaded by a test harness
    const cfg = JSON.parse(cfgNode.textContent);
    const BASE = cfg.basePath || '';
    if (window.SWTables) { window.SWTables.makeViews = viewsControl; window.SWTables.scan(document); }
    imgBase = BASE;
    let csrf = cfg.csrfToken;

    // ------------------------------------------------------------------ API

    class ApiError extends Error {
        constructor(message, status, errors) { super(message); this.status = status; this.errors = errors || {}; }
    }

    async function apiRequest(method, path, body) {
        const opts = { method, credentials: 'same-origin', headers: { Accept: 'application/json' } };
        if (method !== 'GET') {
            opts.headers['Content-Type'] = 'application/json';
            opts.headers['X-CSRF-Token'] = csrf;
            opts.body = JSON.stringify(body || {});
        }
        let res;
        try { res = await fetch(BASE + '/api' + path, opts); } catch (e) { throw new ApiError('Network error - is the server reachable?', 0); }
        let payload = null;
        try { payload = await res.json(); } catch (e) { /* non-JSON error page */ }
        if (res.status === 401 && path !== '/auth/login' && path !== '/auth/mfa' && path !== '/auth/reset' && path !== '/auth/forgot') { window.location.reload(); throw new ApiError('Session expired', 401); }
        if (!res.ok || !payload || payload.success !== true) throw new ApiError((payload && payload.message) || ('Request failed (HTTP ' + res.status + ')'), res.status, payload && payload.errors);
        return payload.data;
    }

    function showToast(message, type) {
        const toast = document.getElementById('toast');
        if (!toast) return;
        toast.textContent = message;
        toast.className = 'toast ' + (type || 'success') + ' show';
        clearTimeout(showToast.t);
        showToast.t = setTimeout(() => toast.classList.remove('show'), 4000);
    }

    /** Runs fn with the form's submit button disabled; shows failures; returns result or undefined. */
    async function withPending(trigger, fn) {
        const buttons = trigger ? trigger.querySelectorAll('button[type="submit"], button[data-action]') : [];
        buttons.forEach(b => { b.disabled = true; });
        try { return await fn(); } finally { buttons.forEach(b => { b.disabled = false; }); }
    }

    // ------------------------------------------------------------------ login

    const resetForm = document.getElementById('reset-form');
    if (resetForm) {
        const token = new URLSearchParams(window.location.search).get('token') || '';
        resetForm.addEventListener('submit', async e => {
            e.preventDefault();
            const err = document.getElementById('reset-error'); err.classList.add('hidden');
            await withPending(resetForm, async () => {
                try {
                    await apiRequest('POST', '/auth/reset', { token, password: resetForm.elements.password.value });
                    resetForm.elements.password.value = '';
                    const done = document.getElementById('reset-done'); done.textContent = 'Password changed. You can sign in now.'; done.classList.remove('hidden');
                } catch (ex) { err.textContent = ex.message; err.classList.remove('hidden'); }
            });
        });
        return;
    }

    const loginForm = document.getElementById('login-form');
    if (loginForm) {
        let awaitingCode = false;
        const field = n => loginForm.elements[n];
        const forgotForm = document.getElementById('forgot-form');
        if (forgotForm) {
            document.getElementById('forgot-toggle').addEventListener('click', () => { loginForm.classList.add('hidden'); forgotForm.classList.remove('hidden'); });
            document.getElementById('forgot-back').addEventListener('click', () => { forgotForm.classList.add('hidden'); loginForm.classList.remove('hidden'); });
            forgotForm.addEventListener('submit', async e => {
                e.preventDefault();
                const msg = document.getElementById('forgot-msg');
                await withPending(forgotForm, async () => {
                    try { await apiRequest('POST', '/auth/forgot', { email: forgotForm.elements.email.value }); msg.textContent = 'If that address belongs to an account, a reset link has been sent.'; }
                    catch (ex) { msg.textContent = ex.message; }
                    msg.classList.remove('hidden');
                });
            });
        }
        loginForm.addEventListener('submit', async e => {
            e.preventDefault();
            const err = document.getElementById('login-error');
            err.classList.add('hidden');
            await withPending(loginForm, async () => {
                try {
                    if (!awaitingCode) {
                        const r = await apiRequest('POST', '/auth/login', { username: field('username').value, password: field('password').value, remember: !!(field('remember') && field('remember').checked) });
                        if (r && r.mfa_required) {
                            // Second step: hide the credentials, ask for the code.
                            awaitingCode = true;
                            field('username').closest('.form-group').classList.add('hidden');
                            field('password').closest('.form-group').classList.add('hidden');
                            field('password').value = '';
                            field('username').required = false; field('password').required = false; field('code').required = true;   // hidden required fields would make the browser block the submit
                            document.getElementById('login-mfa').classList.remove('hidden');
                            field('code').focus();
                            return;
                        }
                    } else {
                        await apiRequest('POST', '/auth/mfa', { code: field('code').value });
                    }
                    window.location.reload();
                } catch (ex) {
                    err.textContent = ex.message; err.classList.remove('hidden');
                    if (awaitingCode && ex.status === 401 && /sign in again/i.test(ex.message)) { window.location.reload(); }
                }
            });
        });
        return;
    }

    // ------------------------------------------------------------------ navigation

    const TITLES = { dashboard: 'Overview', 'seo-analysis': 'SEO Analysis', competitor: 'Competitor Analysis', watchlist: 'Watchlist', alerts: 'Alerts', 'site-audit': 'Site Audit', opportunities: 'Search Opportunities', analytics: 'Analytics', traffic: 'Traffic', 'content-ai': 'Content AI',
        'local-seo': 'Local SEO', 'image-seo': 'Image SEO', robots: 'Robots.txt', cloudflare: 'Cloudflare', hosting: 'Hosting', sitemaps: 'Sitemaps', '404-monitor': '404 Log', redirections: 'Redirect Rules',
        account: 'My Account', sites: 'Sites', certificates: 'Certificates', users: 'Users', audit: 'Audit Log', settings: 'Settings' };
    const viewUrl = v => BASE + (v === 'dashboard' ? '/' : '/' + v);

    function viewFromLocation() {
        const rel = window.location.pathname.slice(BASE.length).replace(/^\/+|\/+$/g, '');
        return TITLES[rel] ? rel : 'dashboard';
    }

    // With "All sites" chosen, each of these pages starts with a table of what it knows about every site (what the dashboard does for the whole app).
    const SUMMARY_VIEWS = new Set(['seo-analysis', 'competitor', 'watchlist', 'site-audit', 'opportunities', 'local-seo', 'image-seo', 'sitemaps', '404-monitor', 'redirections', 'alerts']);
    async function loadAllSitesSummary(view) {
        const card = document.querySelector('#view-' + view + ' .card'); if (!card) return;
        let box = document.getElementById('summary-' + view);
        if (siteId > 0 || !SUMMARY_VIEWS.has(view)) { if (box) box.remove(); return; }
        if (!box) { box = el('div', { class: 'card card-wide all-sites-summary', attrs: { id: 'summary-' + view } }); const v = document.getElementById('view-' + view); v.insertBefore(box, v.firstChild); }
        try { renderSiteSummary(box, await apiRequest('GET', '/site-summary?page=' + encodeURIComponent(view))); }
        catch (e) { setContent(box, el('div', { class: 'alert alert-error', text: 'Could not load the all-sites summary: ' + e.message })); }
    }

    // The theme is kept in a plain cookie so the server can print it into <html> before the first paint (the page allows no inline scripts).
    const THEMES = ['volt', 'paper', 'slate', 'mint', 'ink', 'rose'];
    function setTheme(name) {
        if (!THEMES.includes(name)) return;
        document.documentElement.dataset.theme = name;
        document.cookie = 'sw_theme=' + name + '; path=/; max-age=31536000; SameSite=Lax' + (window.location.protocol === 'https:' ? '; Secure' : '');
    }
    exported.setTheme = setTheme;

    function switchView(view, push) {
        if (!TITLES[view]) view = 'dashboard';
        const group = (cfg.groups || {})[view];
        document.querySelectorAll('.nav-item').forEach(n => n.classList.toggle('active', n.dataset.group ? n.dataset.group === group : n.dataset.view === view));
        document.querySelectorAll('.subnav').forEach(n => n.classList.toggle('hidden', n.id !== 'subnav-' + group));
        document.querySelectorAll('.subnav-item').forEach(n => n.classList.toggle('active', n.dataset.view === view));
        document.querySelectorAll('.view').forEach(v => v.classList.toggle('active', v.id === 'view-' + view));
        document.getElementById('page-title').textContent = TITLES[view];
        document.title = 'Sitewright - ' + TITLES[view];
        if (push) history.pushState({ view }, '', viewUrl(view));
        const loaders = { opportunities: () => { loadOpportunities(); loadForumSearches(); }, robots: loadRobots, cloudflare: loadCloudflareConsole, hosting: loadHosting, 'image-seo': () => { loadImageSeo(); }, dashboard: loadDashboard, watchlist: loadWatchlist, alerts: loadAlerts, 'site-audit': () => { loadSiteAudits(); loadPageRules(); }, analytics: loadAnalytics, traffic: () => { loadTraffic(); loadGa(); loadVisits(); }, 'content-ai': loadAiStatus, 'local-seo': loadLocations, '404-monitor': load404, redirections: () => { loadRedirections(); loadRedirectCf(); loadRedirectAll(); }, sitemaps: loadSitemaps, account: loadAccount, sites: loadSites, certificates: loadCertificates, users: loadUsers, audit: () => loadAudit(false), settings: () => { loadSettings(); loadGsc(); loadGaLinks(); loadHosting(); loadTrafficSources(); loadCertData(); } };
        syncExportLinks();
        if (loaders[view]) loaders[view]();
        loadAllSitesSummary(view);
    }

    function showError(container, message) {
        setContent(container, el('div', { class: 'alert alert-error', text: message, attrs: { role: 'alert' } }));
    }

    // ------------------------------------------------------------------ loaders

    async function loadInto(containerId, path, render, label) {
        const box = document.getElementById(containerId);
        setContent(box, muted('Loading…'));
        try { render(box, await apiRequest('GET', path)); syncExportLinks(); } catch (e) { showError(box, 'Could not load ' + label + ': ' + e.message); }
    }

    async function loadDashboard() {
        document.querySelectorAll('.all-sites-only').forEach(n => n.classList.toggle('hidden', siteId > 0));
        if (isAdmin()) { try { healthState.data = await apiRequest('GET', '/dashboard/health'); } catch (e) { healthState.data = null; } } else healthState.data = null;
        renderAttention(); renderSiteRuns();
        try { renderDashboard(await apiRequest('GET', '/dashboard/stats' + siteQuery('?'))); } catch (e) { showToast(e.message, 'error'); }
        if (siteId === 0 && document.getElementById('overview-list')) loadInto('overview-list', '/overview', renderOverview, 'the site overview');
    }
    const loadAnalytics = () => loadInto('analytics-dashboard', '/analytics/dashboard' + siteQuery('?'), (b, d) => { renderAnalytics(b, d); groupSections(b, 'H4'); }, 'analytics');
    // The site selector (404 log and redirect rules) scopes data to one connected site; 0 = everything / not tied to a site.
    let siteList = [];
    async function loadSiteOptions() {
        try { siteList = await apiRequest('GET', '/sites/options'); } catch (e) { siteList = []; }
        if (siteId > 0 && !siteList.some(s => s.id === siteId)) setSite(0, false);   // the remembered site was removed
        const sel = document.getElementById('site-switch');
        if (sel) {
            sel.replaceChildren(el('option', { text: 'All sites', attrs: { value: '0' } }), ...siteList.map(s => el('option', { text: s.name, attrs: { value: String(s.id) } })));
            sel.value = String(siteId);
        }
        prefillForms(); if (siteId > 0 && document.getElementById('page-rules') && viewFromLocation() === 'site-audit') loadPageRules();
        const rb = document.getElementById('robots-manager'); if (rb && rb.textContent.startsWith('Loading')) loadRobots(); const cb = document.getElementById('cloudflare-console'); if (cb && cb.textContent.startsWith('Loading')) loadCloudflareConsole();   // opened with a site already chosen: the list was not there yet when the page first asked
    }
    /** Results of the last analysis belong to the site that was chosen when it ran, so they go when the site changes (they would otherwise sit under another site's name). */
    const RUN_RESULTS = ['seo-results', 'competitor-results', 'ai-results', 'image-results', 'sitemap-results'];
    function setSite(id, reload) {
        if ((Number(id) || 0) !== siteId) for (const rid of RUN_RESULTS) { const b = document.getElementById(rid); if (b) b.replaceChildren(); }
        siteId = Number(id) || 0;
        prefillForms();
        try { window.localStorage.setItem('sw-site', String(siteId)); } catch (e) { /* ignore */ }
        const sel = document.getElementById('site-switch'); if (sel) sel.value = String(siteId);
        if (reload) switchView(viewFromLocation(), false);
    }
    const siteQuery = sep => (siteId > 0 ? sep + 'project_id=' + siteId : '');
    // With a site chosen in the header, the address fields start with that site's address; anything the user typed stays.
    const PREFILL_URLS = ['seo-url', 'watch-url', 'image-url', 'sitemap-url'];
    function prefillForms() {
        const site = siteList.find(s => s.id === siteId);
        for (const id of PREFILL_URLS) {
            const input = document.getElementById(id); if (!input) continue;
            if (site && (input.value === '' || input.dataset.pf === '1')) { input.value = site.base_url; input.dataset.pf = '1'; }
            else if (!site && input.dataset.pf === '1') { input.value = ''; delete input.dataset.pf; }
        }
    }
    document.addEventListener('input', e => { if (e.target && e.target.dataset && e.target.dataset.pf) delete e.target.dataset.pf; });
    function syncExportLinks() {
        document.querySelectorAll('a.export-link').forEach(a => {
            const path = a.dataset.export; const sep = path.includes('?') ? '&' : '?';
            let q = a.dataset.scoped === '1' ? siteQuery(sep) : '';
            const t = document.getElementById('opp-type');
            if (path === '/opportunities' && t && t.value) q += (q ? '&' : '?') + 'type=' + encodeURIComponent(t.value);
            a.href = BASE + '/api/export' + path + q;
        });
        const e404 = document.getElementById('export-404'); if (e404) e404.href = BASE + '/api/404-monitor/export' + siteQuery('?');
        document.querySelectorAll('.export-rules').forEach(a => { a.href = BASE + '/api/redirections/export?format=' + a.dataset.format + siteQuery('&'); });
    }
    const loadSuggestions = () => loadInto('redirect-suggestions', '/404-monitor/suggestions' + siteQuery('?'), (box, d) => renderRedirectSuggestions(box, d, canEdit()), 'redirect suggestions');
    // ---- windowed lists (404 log, audit log): search, sort and export are asked of the server, so they cover every row and not only the ones loaded
    const remoteState = {};
    function remoteBar(name, boxId, sorts, onChange) {
        const box = document.getElementById(boxId); if (!box) return null;
        let st = remoteState[name]; if (st && st.bar && document.body.contains(st.bar)) return st;
        st = remoteState[name] = Object.assign({ q: '', sort: sorts[0][0], dir: 'desc', page: 1, shown: 0, total: 0 }, remoteState[name]);
        const q = el('input', { class: 'tbl-filter', attrs: { type: 'search', placeholder: 'Search all entries', 'aria-label': 'Search all entries' } }), by = el('select', { attrs: { 'aria-label': 'Sort by' } }, ...sorts.map(([v, t]) => el('option', { text: t, attrs: { value: v } }))), dir = el('select', { attrs: { 'aria-label': 'Order' } }, el('option', { text: 'Highest or newest first', attrs: { value: 'desc' } }), el('option', { text: 'Lowest or oldest first', attrs: { value: 'asc' } }));
        q.value = st.q; by.value = st.sort; dir.value = st.dir; let t = null;
        q.addEventListener('input', () => { clearTimeout(t); t = setTimeout(() => { st.q = q.value.trim(); onChange(); }, 300); });
        by.addEventListener('change', () => { st.sort = by.value; onChange(); }); dir.addEventListener('change', () => { st.dir = dir.value; onChange(); });
        st.count = el('small', { class: 'tbl-count text-muted' }); st.bar = el('div', { class: 'tbl-tools no-print' }, q, ' ', by, ' ', dir, ' ', st.count, ' ', viewsControl('r:' + name, () => ({ q: st.q, sort: st.sort, dir: st.dir }), v => { st.q = v.q || ''; st.sort = v.sort || sorts[0][0]; st.dir = v.dir || 'desc'; q.value = st.q; by.value = st.sort; dir.value = st.dir; onChange(); }));
        box.classList.add('no-enhance'); box.parentNode.insertBefore(st.bar, box); return st;
    }
    const remoteCount = (st, shown, total, offset) => { st.shown = shown; st.total = total; st.count.textContent = offset ? 'Showing ' + (offset + 1) + ' to ' + (offset + shown) + ' of ' + total + (st.q ? ' matching' : '') : (st.q ? 'Showing ' + shown + ' of ' + total + ' matching entries' : 'Showing ' + shown + ' of ' + total + ' entries'); };
    const remoteParams = st => '&q=' + encodeURIComponent(st.q) + (st.sort ? '&sort=' + encodeURIComponent(st.sort) + '&dir=' + st.dir : '');
    const load404 = (more) => { syncExportLinks(); loadSuggestions(); return load404Rows(more === true); };
    const load404Rows = async (more) => {
        const box = document.getElementById('404-logs'); if (!box) return;
        const st = remoteBar('404', '404-logs', [['last_accessed', 'Last seen'], ['hits', 'Hits'], ['uri', 'Address'], ['created_at', 'First seen']], () => load404Rows(false)); st.page = more ? st.page + 1 : 1;
        const params = '&q=' + encodeURIComponent(st.q) + '&order_by=' + encodeURIComponent(st.sort) + '&order=' + st.dir + siteQuery('&');
        const ex = document.getElementById('export-404'); if (ex) ex.href = BASE + '/api/404-monitor/export?x=1' + params;
        if (!more) setContent(box, muted('Loading…'));
        try {
            const d = await apiRequest('GET', '/404-monitor/logs?per_page=100&page=' + st.page + params);
            render404Logs(box, d, more); remoteCount(st, (more ? st.shown : 0) + d.logs.length, d.pagination.total);
            const m = document.getElementById('404-more'); if (m) m.classList.toggle('hidden', st.shown >= st.total);
        } catch (e) { showError(box, 'Could not load 404 log: ' + e.message); }
    };
    const loadRedirections = () => { syncExportLinks(); loadForumRedirects(); return loadInto('redirections-list', '/redirections' + siteQuery('?'), renderRedirections, 'redirect rules'); };
    const loadLocations = () => loadInto('locations-list', '/local-seo/locations', (box, locs) => { locationsById = {}; locs.forEach(l => { locationsById[l.id] = l; }); renderLocations(box, locs); }, 'locations');
    async function loadGsc() {
        const box = document.getElementById('gsc-box');
        if (cfg.user && cfg.user.role !== 'admin') { setContent(box, muted('Ask an administrator to connect Google Search Console.')); return; }
        try { renderGsc(box, await apiRequest('GET', '/gsc/accounts'), siteList); } catch (e) { showError(box, 'Could not load Search Console: ' + e.message); }
    }
    let psiOn = false;
    apiRequest('GET', '/pagespeed/status').then(s => { psiOn = !!s.enabled; }).catch(() => {});
    const canEdit = () => !!(cfg.user && cfg.user.role !== 'viewer');
    const isAdmin = () => !!(cfg.user && cfg.user.role === 'admin');
    const loadWatchlist = () => { setContent(document.getElementById('watch-history'), null); return loadInto('watch-list', '/watch' + siteQuery('?'), (box, d) => renderWatchlist(box, d, canEdit(), psiOn), 'the watchlist'); };
    const loadOpportunities = () => { const t = document.getElementById('opp-type'); return loadInto('opp-list', '/opportunities' + siteQuery('?') + (t && t.value ? (siteId > 0 ? '&' : '?') + 'type=' + encodeURIComponent(t.value) : ''), renderOpportunities, 'search opportunities'); };
    async function loadAlerts() {
        const f = document.getElementById('alert-outcome'), sumBox = document.getElementById('alerts-summary'), logBox = document.getElementById('alerts-log');
        if (!sumBox) return;
        try {
            const d = await apiRequest('GET', '/alerts?limit=100' + (f && f.value ? '&outcome=' + encodeURIComponent(f.value) : ''));
            renderAlertSummary(sumBox, d, siteList); renderAlertLog(logBox, d);
            const open = document.getElementById('alerts-open');
            if (open) { if (isAdmin()) { try { healthState.data = await apiRequest('GET', '/dashboard/health'); } catch (e) { /* keep what was read before */ } } setContent(open, el('h4', { text: 'Open now' }), muted('Problems Sitewright can see right now: a disk 85% full or more, a certificate close to expiring, a backup more than a week old, a stopped container or a missing daily scan. Each one is also sent to your alert channels, at most once a day, when the host problems event is on in Settings.'), healthState.data ? el('p', { class: 'no-print' }, exportLink('/problems', 'Export open problems (CSV)')) : null, healthState.data ? attentionList((healthState.data.items || []).filter(i => !siteId || i.site_id === siteId), !siteId) : muted('Only administrators can see these.')); syncExportLinks(); }
        } catch (e) { showError(sumBox, 'Could not load alerts: ' + e.message); }
    }
    const AUDIT_DETAILS_EMPTY = 'Nothing opened yet. Choose View on an audit in the history above to see its report here: the problems found, what to fix first, and the lowest-scoring pages.';
    let viewedAudit = null;
    let auditPoll = null;
    async function loadSiteAudits() {
        clearTimeout(auditPoll);
        const box = document.getElementById('audit-runs');
        const url = document.getElementById('audit-url'), site = siteList.find(s => s.id === siteId);
        if (url) { url.readOnly = !!site; if (site) url.value = site.base_url; }
        try {
            const d = await apiRequest('GET', '/site-audits' + siteQuery('?'));
            renderSiteAudits(box, d, canEdit(), viewedAudit);
            const det = document.getElementById('audit-report'); if (det && !det.firstChild) setContent(det, muted(AUDIT_DETAILS_EMPTY));
            if (d.audits.some(a => a.status === 'queued' || a.status === 'running') && viewFromLocation() === 'site-audit') auditPoll = setTimeout(loadSiteAudits, 4000);
        } catch (e) { showError(box, 'Could not load audits: ' + e.message); }
    }
    const loadTraffic = async () => {
        const box = document.getElementById('traffic-view'); if (!box) return;
        try { renderTraffic(box, await apiRequest('GET', '/traffic' + (siteId > 0 ? '?site_id=' + siteId : '')), isAdmin()); groupSections(box); } catch (e) { showError(box, 'Could not load traffic: ' + e.message); }
    };
    const loadGa = async () => {
        const box = document.getElementById('ga-view'); if (!box) return;
        try { renderGa(box, await apiRequest('GET', '/ga' + (siteId > 0 ? '?site_id=' + siteId : '')), isAdmin(), siteId > 0 ? siteId : 0); groupSections(box); } catch (e) { showError(box, 'Could not load Google Analytics: ' + e.message); }
    };
    const loadGaLinks = async () => {
        const lk = document.getElementById('ga-links'); if (!lk || !isAdmin()) return;
        try { renderGaLinks(lk, await apiRequest('GET', '/ga/accounts'), siteList); } catch (e) { showError(lk, 'Could not load Google Analytics accounts: ' + e.message); }
    };
    const loadHostTraffic = async () => {
        const box = document.getElementById('host-traffic'); if (!box) return;
        if (siteId <= 0 || !isAdmin()) { setContent(box); return; }
        try { const r = await apiRequest('GET', '/sites/' + encodeURIComponent(siteId) + '/hosting/facts'); renderHostTraffic(box, (r.facts || {}).logs || null, true); } catch (e) { setContent(box); }
    };
    const loadVisits = async () => {
        const box = document.getElementById('visits-view'); if (!box) return; loadHostTraffic();
        if (siteId <= 0) return renderVisits(box, {}, 0);
        try { renderVisits(box, await apiRequest('GET', '/visits?site_id=' + siteId), siteId); groupSections(box); } catch (e) { showError(box, 'Could not load the page views: ' + e.message); }
    };
    const loadTrafficSources = async () => {
        const box = document.getElementById('traffic-sources'); if (!box || !isAdmin()) return;
        try { renderTrafficSources(box, await apiRequest('GET', '/traffic/sources'), siteList); } catch (e) { showError(box, 'Could not load the accounts: ' + e.message); }
    };
    let claritySiteId = null;
    const loadClarity = async () => {
        const box = document.getElementById('clarity-panel'); if (!box || !claritySiteId) return;
        const site = siteList.find(s => s.id === Number(claritySiteId)); if (!site) return;
        try { renderClarity(box, site, await apiRequest('GET', '/sites/' + encodeURIComponent(claritySiteId) + '/clarity'), isAdmin()); box.classList.remove('hidden'); }
        catch (e) { setContent(box, el('div', { class: 'alert alert-error', text: e.message })); box.classList.remove('hidden'); }
    };
    let piwigoSiteId = null;
    const piwigoPhotos = { issue: 'any', offset: 0, limit: 50 };
    try { const n = Number(localStorage.getItem('sw-photo-limit')); if (PHOTO_PAGE_SIZES.includes(n)) piwigoPhotos.limit = n; } catch (e) { /* no storage: keep 50 */ }
    const loadPiwigoPhotos = async () => {
        const box = document.getElementById('piwigo-photos'); if (!box || !piwigoSiteId) return;
        const site = siteList.find(s => s.id === Number(piwigoSiteId)); if (!site) return;
        const st = remoteBar('piwigo-photos', 'piwigo-photos', [['', 'Photo number'], ['name', 'Name'], ['file', 'File'], ['issues', 'Problem']], () => { piwigoPhotos.offset = 0; loadPiwigoPhotos(); });
        try { const d = await apiRequest('GET', '/sites/' + encodeURIComponent(piwigoSiteId) + '/piwigo/photos?issue=' + piwigoPhotos.issue + '&limit=' + piwigoPhotos.limit + '&offset=' + piwigoPhotos.offset + '&album=' + piwigoAlbum + remoteParams(st)); renderPiwigoPhotos(box, site, d, piwigoPhotos); remoteCount(st, d.items.length, d.matched, piwigoPhotos.offset); }
        catch (e) { setContent(box, el('div', { class: 'alert alert-error', text: e.message })); }
    };
    const piwigoSuggest = { state: 'pending', offset: 0, editing: null };
    const loadPiwigoSuggest = async (quiet) => {
        const box = document.getElementById('piwigo-suggest'); if (!box || !piwigoSiteId) return;
        const site = siteList.find(s => s.id === Number(piwigoSiteId)); if (!site) return;
        const st = remoteBar('piwigo-suggest', 'piwigo-suggest', [['', 'Photo number'], ['name', 'Name'], ['file', 'File'], ['title', 'Suggested title']], () => { piwigoSuggest.offset = 0; loadPiwigoSuggest(); });
        try { const d = await apiRequest('GET', '/sites/' + encodeURIComponent(piwigoSiteId) + '/piwigo/suggestions?state=' + piwigoSuggest.state + '&limit=25&offset=' + piwigoSuggest.offset + '&album=' + piwigoAlbum + remoteParams(st)); remoteCount(st, d.items.length, d.matched, piwigoSuggest.offset); const wb = document.getElementById('piwigo-wording'); if (wb && !quiet) renderPiwigoWording(wb, site, d); renderPiwigoSuggestions(box, site, d, piwigoSuggest.editing); }
        catch (e) { setContent(box, el('div', { class: 'alert alert-error', text: e.message })); }
    };
    async function runSuggest(siteId, photoIds) {
        const box = document.getElementById('piwigo-suggest');
        // each photo is saved as soon as the model answers it, so the list is refreshed while the job runs and you can approve or skip finished ones; it is left alone while you are editing or have ticked something
        const note = el('p', { class: 'text-muted', attrs: { id: 'sg-running', role: 'status' } }); box.parentNode.insertBefore(note, box);
        piwigoSuggest.state = 'pending'; piwigoSuggest.offset = 0; let last = 0;
        const tick = async job => {
            const pr = job.result && job.result.progress; note.textContent = job.status === 'queued' ? 'Writing suggestions (waiting for a worker…)' : 'Writing suggestions: ' + (pr ? fmtInt(pr.done) + ' of ' + fmtInt(pr.total) + ' photos done' : 'starting') + '. New ones appear below as each photo is done.';
            if (Date.now() - last < 5000 || piwigoSuggest.editing || box.querySelector('input:checked') || document.querySelector('dialog[open]')) return;
            last = Date.now(); await loadPiwigoSuggest(true);
        };
        try {
            // a run stops after about seven minutes; photos you picked that it did not reach are sent again until all are done
            let ids = photoIds, made = 0, failed = 0;
            for (let round = 0; round < 20; round++) {
                const r = await runJob('/sites/' + encodeURIComponent(siteId) + '/piwigo/suggest', ids.length ? { photo_ids: ids } : (piwigoAlbum > 0 ? { album_id: piwigoAlbum } : {}), box, '', tick);
                made += r.made; failed += r.failed; ids = r.remaining || [];
                if (!ids.length) break;
            }
            showToast('Wrote ' + made + ' suggestions' + (failed ? ', ' + failed + ' had nothing usable' : ''));
        } catch (e) { showToast(e.message, 'error'); }
        note.remove(); loadPiwigoSuggest();
    }
    async function applySuggestions(ids) {
        try {
            const r = await apiRequest('POST', '/sites/' + encodeURIComponent(piwigoSiteId) + '/piwigo/suggestions/apply', { ids });
            const ok = r.results.filter(x => x.ok).length, bad = r.results.filter(x => !x.ok);
            showToast('Applied ' + ok + (bad.length ? '; ' + bad.length + ' not applied: ' + bad[0].error : ''), bad.length ? 'error' : undefined);
        } catch (e) { showToast(e.message, 'error'); }
        loadPiwigoSuggest(); loadPiwigoPhotos();
    }
    const sgPost = (what, body) => apiRequest('POST', '/sites/' + encodeURIComponent(piwigoSiteId) + '/piwigo/suggestions/' + what, body);
    const loadPiwigo = async () => {
        const box = document.getElementById('piwigo-panel'); if (!box || !piwigoSiteId) return;
        const site = siteList.find(s => s.id === Number(piwigoSiteId)); if (!site) return;
        try { renderPiwigo(box, site, await apiRequest('GET', '/sites/' + encodeURIComponent(piwigoSiteId) + '/piwigo')); box.classList.remove('hidden'); }
        catch (e) { setContent(box, el('div', { class: 'alert alert-error', text: e.message })); box.classList.remove('hidden'); }
    };
    let cloudflareSiteId = null;
    const loadCloudflare = async () => {
        const box = document.getElementById('cloudflare-panel'); if (!box || !cloudflareSiteId) return;
        const site = siteList.find(s => s.id === Number(cloudflareSiteId)); if (!site) return;
        try { renderCloudflare(box, site, await apiRequest('GET', '/sites/' + encodeURIComponent(cloudflareSiteId) + '/cloudflare')); box.classList.remove('hidden'); }
        catch (e) { setContent(box, el('div', { class: 'alert alert-error', text: e.message })); box.classList.remove('hidden'); }
    };
    let discourseSiteId = null;
    // where each forum tool lives: settings and changes on the Sites panel, permalinks on Redirect Rules, searches on Search Opportunities (robots.txt has its own page for every site)
    const DT = { settings: ['dt-settings', 'seo-settings', renderDiscourseSettings], permalinks: ['dt-permalinks', 'permalinks', renderDiscoursePermalinks], reports: ['dt-reports', 'reports', renderDiscourseReports], changes: ['dt-changes', 'changes', renderDiscourseChanges], changesR: ['dt-changes-r', 'changes', renderDiscourseChanges] };
    const loadDiscourseTool = async which => {
        const [id, path, fn] = DT[which], box = document.getElementById(id), site = siteList.find(x => x.id === Number(discourseSiteId)); if (!box || !site) return;
        try { fn(box, site, await apiRequest('GET', '/sites/' + encodeURIComponent(discourseSiteId) + '/discourse/' + path)); } catch (e) { setContent(box, el('div', { class: 'alert alert-error', text: e.message })); }
    };
    /** The forum chosen in the header, when it is a connected Discourse forum. */
    const forumSite = async () => {
        if (!siteId || !isAdmin()) return null;
        const site = siteList.find(x => x.id === Number(siteId)); if (!site) return null;
        try { const d = await apiRequest('GET', '/sites/' + encodeURIComponent(siteId) + '/discourse'); return d.connected ? site : null; } catch (e) { return null; }
    };
    /** Redirect Rules: the forum's own permalinks, with add and remove, under the rules. */
    const loadForumRedirects = async () => {
        const box = document.getElementById('forum-redirects'); if (!box) return; setContent(box);
        const site = await forumSite(); if (!site) return;
        discourseSiteId = String(site.id);
        setContent(box, el('div', { class: 'card', attrs: { id: 'dt-permalinks' } }, muted('Loading…')), el('div', { class: 'card', attrs: { id: 'dt-changes-r' } }));
        loadDiscourseTool('permalinks'); loadDiscourseTool('changesR');
    };
    /** Search Opportunities: what the forum's members search for, from Sitewright's copy. */
    const loadForumSearches = async () => {
        const box = document.getElementById('forum-searches'); if (!box) return; setContent(box);
        const site = await forumSite(); if (!site) return;
        discourseSiteId = String(site.id); setContent(box, el('div', { class: 'card', attrs: { id: 'dt-reports' } }, muted('Loading…'))); loadDiscourseTool('reports');
    };
    const loadDiscourse = async () => {
        const box = document.getElementById('discourse-panel'); if (!box || !discourseSiteId) return;
        const site = siteList.find(s => s.id === Number(discourseSiteId)); if (!site) return;
        try { const d = await apiRequest('GET', '/sites/' + encodeURIComponent(discourseSiteId) + '/discourse'); renderDiscourse(box, site, d); box.classList.remove('hidden'); if (d.connected) { loadDiscourseTool('settings'); loadDiscourseTool('changes'); } }
        catch (e) { setContent(box, el('div', { class: 'alert alert-error', text: e.message })); box.classList.remove('hidden'); }
    };
    const mediaFill = { conf: 'all', offset: 0, limit: 50 };
    /** Image SEO: a Piwigo gallery gets the photo workspace (photos card + suggestions card); any other site the media library worklist. */
    const loadImageSeo = async () => {
        const ws = document.getElementById('piwigo-workspace'), box = document.getElementById('media-fill'); if (!ws) { loadMediaFill(); return; }
        ws.classList.add('hidden'); imageSiteIsPiwigo = false;
        if (siteId && isAdmin()) {
            try {
                const d = await apiRequest('GET', '/sites/' + encodeURIComponent(siteId) + '/piwigo');
                if (d.connected || (d.plugin && d.plugin.paired)) {
                    if (piwigoSiteId !== String(siteId)) piwigoAlbum = 0; piwigoSiteId = String(siteId); imageSiteIsPiwigo = true;
                    if (box) setContent(box); ws.classList.remove('hidden'); loadPiwigoPhotos(); loadPiwigoSuggest(); return;
                }
            } catch (e) { /* not a Piwigo site, or not readable: the media library worklist is shown */ }
        }
        loadMediaFill();
    };
    const loadMediaFill = async () => {
        const box = document.getElementById('media-fill'); if (!box) return;
        if (!siteId || !isAdmin()) { setContent(box, ...(isAdmin() ? [muted('Choose a site in the header to see its images without alt text.')] : [])); return; }
        const st = remoteBar('media', 'media-fill', [['', 'Best match first'], ['url', 'Image address'], ['title', 'Title'], ['page', 'Page'], ['attachment_id', 'Number']], () => { mediaFill.offset = 0; loadMediaFill(); });
        try { const d = await apiRequest('GET', '/sites/' + encodeURIComponent(siteId) + '/media-missing?confidence=' + mediaFill.conf + '&limit=' + mediaFill.limit + '&offset=' + mediaFill.offset + remoteParams(st)); if (st.q && d.summary) d.summary = Object.assign({}, d.summary, { open: d.matched }); renderMediaFill(box, d, mediaFill); remoteCount(st, d.items.length, d.matched, mediaFill.offset); }
        catch (e) { setContent(box, el('div', { class: 'alert alert-error', text: e.message })); }
    };
    const pickedMedia = () => [...document.querySelectorAll('#media-fill .media-pick:checked')].map(c => ({ id: Number(c.value), alt: c.closest('tr').querySelector('.media-alt').value.trim() }));
    const loadMediaChanges = async () => {
        const box = document.getElementById('image-changes'); if (!box || !siteId || !isAdmin()) return;
        try { renderMediaChanges(box, await apiRequest('GET', '/sites/' + encodeURIComponent(siteId) + '/media-changes')); } catch (e) { setContent(box); }
    };
    /** The help under "What runs the site": which plugin to download (links come from the server, built from the plugin's own version) and what happens after adding. */
    async function showKindHelp() {
        const box = document.getElementById('site-kind-help'), sel = document.getElementById('site-kind'); if (!box || !sel) return;
        if (!pluginInfo.data) { try { pluginInfo.data = await apiRequest('GET', '/sites/plugins'); } catch (e) { pluginInfo.data = {}; } }
        const k = sel.value, p = pluginInfo.data[k], link = (t, h) => el('a', { text: t, attrs: { href: h, target: '_blank', rel: 'noopener noreferrer' } });
        if (p) setContent(box, el('p', {}, k === 'wordpress' ? 'Sitewright calls the site (the site never calls Sitewright). The plugin records 404s and enforces your redirects. After adding, a secret is shown once: copy it into the plugin. ' : 'After adding, the Piwigo panel opens so you can pair the plugin. '), el('p', {}, p.zip ? link('Download ' + p.name + ' ' + p.version + ' (zip)', p.zip) : null, p.zip ? ' ' : null, link('All releases', p.page)), muted(p.install));
        else setContent(box, muted(k === 'discourse' ? 'No plugin to install yet. After adding, the Discourse panel opens so you can connect the forum\'s admin API.' : 'No plugin. Sitewright analyses and monitors the site from here.'));
    }
    const loadSites = () => loadInto('sites-list', '/sites', (box, d) => { renderSites(box, d.sites, d.cloudflare_ready); if (isAdmin() && !hostCtx.accounts.length) apiRequest('GET', '/hosting').then(h => { hostCtx.accounts = h.accounts || []; if (hostCtx.accounts.length) rerenderSites(); }).catch(() => {}); if (isAdmin() && !healthState.data) apiRequest('GET', '/dashboard/health').then(h => { healthState.data = h; rerenderSites(); }).catch(() => {}); const imp = document.getElementById('site-import'); if (imp && !imp.querySelector('#import-list .import-grid')) renderSiteImport(imp, d.dns_accounts); showKindHelp(); }, 'sites');
    const loadCertData = async () => {
        const area = document.getElementById('cert-area'), dns = document.getElementById('dns-accounts'); if (!area && !dns) return;
        try { const d = await apiRequest('GET', '/certificates' + (siteId ? '?site=' + encodeURIComponent(siteId) : '')); if (area) renderCertificates(area, d, siteId ? siteLabel() : ''); if (dns) renderDnsAccounts(dns, d); syncExportLinks(); } catch (e) { if (area) showError(area, 'Could not load certificates: ' + e.message); if (dns) showError(dns, 'Could not load DNS accounts: ' + e.message); }
    };
    /** Every certificate and domain date in one sortable table (the table tools give filter and CSV). */
    const loadExpiry = async () => {
        const box = document.getElementById('expiry-list'); if (!box) return;
        try { const d = await apiRequest('GET', '/sites/expiry'); if (siteId) d.rows = d.rows.filter(r => r.site === siteLabel()); setContent(box, d.rows.length ? tableOf(['Site', 'What', 'Ends (UTC)', 'Days left', 'State', 'Detail'], d.rows.map(r => el('tr', {}, ...[r.site + (r.alias ? ' (alias)' : ''), r.kind, r.ends || '-', r.days === null ? '-' : r.days, r.state, r.detail || ''].map(c => el('td', { text: String(c) }))))) : muted('Nothing has been checked yet.')); } catch (e) { showError(box, 'Could not load the dates: ' + e.message); }
    };
    const loadCertificates = () => { loadHostCert(); loadExpiry(); return loadCertData(); };
    let profileSiteId = 0, profilePoll = null;
    /** Show the setup guide of one site; while the first read is still queued, look again every 2 seconds (at most 10 times). */
    async function openProfile(id, attempt) {
        clearTimeout(profilePoll);
        profileSiteId = Number(id) || 0;
        const box = document.getElementById('site-profile'); if (!box || !profileSiteId) return;
        box.classList.remove('hidden');
        try {
            const d = await apiRequest('GET', '/sites/' + encodeURIComponent(profileSiteId) + '/profile');
            if (profileSiteId !== Number(id)) return;
            renderSiteProfile(box, d);
            if (!d.site.profile_at && (attempt || 0) < 10) profilePoll = setTimeout(() => openProfile(id, (attempt || 0) + 1), 2000);
        } catch (e) { showError(box, 'Could not load the setup guide: ' + e.message); }
    }
    const profileChoice = async (t, action, value) => {
        await apiRequest('POST', '/sites/' + encodeURIComponent(t.dataset.id) + '/profile', { field: t.dataset.field, action, value });
        await openProfile(t.dataset.id); loadSiteOptions();
    };
    const loadSitemaps = () => loadInto('sitemap-list', '/sitemap' + siteQuery('?'), (box, rows) => setContent(box,
        rows.length ? el('p', { class: 'text-muted', text: rows.length + ' URL(s) stored. ' }, el('a', { text: 'Download XML', attrs: { href: BASE + '/api/sitemap/generate-xml', target: '_blank', rel: 'noopener' } })) : muted('No sitemap URLs stored yet.')), 'sitemap');

    async function loadAiStatus() {
        const box = document.getElementById('ai-status');
        try {
            const s = await apiRequest('GET', '/content-ai/status');
            box.className = 'alert ' + (s.ai_configured ? 'alert-info' : 'alert-warn');
            box.textContent = s.ai_configured ? 'AI: Google Gemini (' + s.model + ') is configured. Prompts you enter are sent to Google.' : 'No AI is configured: output is simple fixed templates, not AI-generated.';
            // only offer what Settings allows
            const TYPE_LABELS = { paragraph: 'Paragraph', title: 'Title', meta_description: 'Meta Description', heading: 'Heading', conclusion: 'Conclusion' };
            const fill = (id, values, label, current) => { const sel = document.getElementById(id); if (!sel || !Array.isArray(values) || !values.length) return; const keep = sel.value;
                sel.replaceChildren(...values.map(v => { const o = el('option', { text: label(v), attrs: { value: v } }); if (v === (values.includes(keep) ? keep : current)) o.selected = true; return o; })); };
            fill('ai-content-type', s.types, v => TYPE_LABELS[v] || v, s.types && s.types[0]);
            fill('ai-tone', s.tones, v => v.charAt(0).toUpperCase() + v.slice(1), s.default_tone);
        } catch (e) { box.className = 'alert hidden'; }
    }

    // ------------------------------------------------------------------ accounts

    async function loadUsers() {
        const me = await apiRequest('GET', '/auth/me');
        loadInto('users-list', '/users', (box, users) => renderUsers(box, users, me.user.id), 'users');
    }

    async function loadAudit(more) {
        const box = document.getElementById('audit-list'); if (!box) return;
        const st = remoteBar('audit', 'audit-list', [['id', 'Newest'], ['created_at', 'Time'], ['username', 'User'], ['action', 'Action']], () => loadAudit(false)); st.page = more ? st.page + 1 : 1;
        const filter = document.getElementById('audit-action').value.trim(), params = (filter ? '&action=' + encodeURIComponent(filter) : '') + '&q=' + encodeURIComponent(st.q) + '&sort=' + encodeURIComponent(st.sort) + '&dir=' + st.dir;
        const ex = document.getElementById('export-audit'); if (ex) ex.href = BASE + '/api/export/audit-log?x=1' + params;
        try {
            const d = await apiRequest('GET', '/audit?limit=100&offset=' + ((st.page - 1) * 100) + params);
            renderAudit(box, d.rows, more); remoteCount(st, (more ? st.shown : 0) + d.rows.length, d.total);
            document.getElementById('audit-more').classList.toggle('hidden', st.shown >= st.total);
        } catch (e) { showError(box, 'Could not load the audit log: ' + e.message); }
    }

    const loadDevices = () => loadInto('devices-list', '/auth/devices', renderDevices, 'remembered devices');
    async function loadAccount() {
        try {
            const me = await apiRequest('GET', '/auth/me');
            document.getElementById('mfa-state').textContent = me.mfa_enabled ? 'Two-step verification is ON for your account.' : 'Two-step verification is OFF. Turn it on to protect your account.';
            document.getElementById('mfa-setup-form').classList.toggle('hidden', me.mfa_enabled);
            document.getElementById('mfa-disable-form').classList.toggle('hidden', !me.mfa_enabled);
            document.getElementById('mfa-secret').classList.add('hidden');
            if (me.csrf_token) csrf = me.csrf_token;
        } catch (e) { document.getElementById('mfa-state').textContent = 'Could not load: ' + e.message; }
        loadDevices();
    }

    async function saveImageText(row, id) {
        await apiRequest('PUT', '/image-seo/' + encodeURIComponent(id), { alt_text: row.querySelector('.image-alt').value.trim(), title: row.querySelector('.image-title').value.trim() });
    }

    async function applyImages(project, ids) {
        const d = await apiRequest('POST', '/sites/' + encodeURIComponent(project) + '/media-text', { image_ids: ids });
        showToast(d.applied + ' image' + (d.applied === 1 ? '' : 's') + ' updated on the site' + (d.failed.length ? '; ' + d.failed.length + ' refused: ' + d.failed[0].error : '') + (d.skipped ? '; ' + d.skipped + ' had no text to send' : ''), d.failed.length && !d.applied ? 'error' : undefined);
        loadMediaChanges();
    }

    // ------------------------------------------------------------------ background jobs

    /** Submit a job (202 + job_id), then poll its status until it finishes. Resolves with the job's result data. */
    async function runJob(path, body, box, label, onTick) {
        const { job_id: id } = await apiRequest('POST', path, body);
        const started = Date.now();
        for (;;) {
            await new Promise(r => setTimeout(r, Math.min(4000, 800 + (Date.now() - started) / 10)));
            const job = await apiRequest('GET', '/jobs/' + encodeURIComponent(id));
            if (job.status === 'done') return job.result.data;
            if (job.status === 'failed') throw new ApiError(job.error || 'The job failed', job.error_status || 500);
            if (Date.now() - started > 15 * 60 * 1000) throw new ApiError('Still running; check back later (job #' + id + ')', 504);
            if (onTick) await onTick(job); else setContent(box, muted(label + (job.status === 'queued' ? ' (waiting for a worker…)' : ' (working…)')));
        }
    }

    // ------------------------------------------------------------------ forms

    let lastGenerated = '';

    const submitHandlers = {
        'clarity-form': async form => {
            const box = document.getElementById('clarity-panel'), id = form.dataset.id;
            try {
                await apiRequest('POST', '/sites/' + encodeURIComponent(id) + '/clarity', { token: form.querySelector('#clarity-token').value.trim() });
                form.querySelector('#clarity-token').value = '';
                await runJob('/sites/' + encodeURIComponent(id) + '/clarity/pull', {}, box, 'Reading Clarity'); showToast('Connected and read');
            } catch (e) { showToast(e.message, 'error'); }   // what was typed stays after a refusal, so a typo can be fixed
            loadClarity();
        },
        'traffic-add-form': async form => {
            try {
                const d = await apiRequest('POST', '/traffic/sources', { name: form.querySelector('#traffic-name').value.trim(), token: form.querySelector('#traffic-token').value.trim() });
                form.querySelector('#traffic-token').value = ''; showToast(d.linked + ' site' + (d.linked === 1 ? '' : 's') + ' matched a zone and are being read now');
                loadTrafficSources(); setTimeout(loadTraffic, 15000);
            } catch (e) { showToast(e.message, 'error'); }   // what was typed stays, so a typo can be fixed
        },
        'piwigo-form': async form => {
            const box = document.getElementById('piwigo-panel'), id = form.dataset.id;
            try {
                await apiRequest('POST', '/sites/' + encodeURIComponent(id) + '/piwigo', { key_id: form.querySelector('#piwigo-key-id').value.trim(), secret: form.querySelector('#piwigo-key').value.trim() });
                form.querySelector('#piwigo-key').value = '';
                await runJob('/sites/' + encodeURIComponent(id) + '/piwigo/check', {}, box, 'Reading the gallery'); showToast('Connected and read');
            } catch (e) { showToast(e.message, 'error'); }
            loadPiwigo();
        },
        'piwigo-plugin-form': async form => {
            const box = document.getElementById('piwigo-panel'), id = form.dataset.id;
            try {
                await apiRequest('POST', '/sites/' + encodeURIComponent(id) + '/piwigo/plugin', { secret: form.querySelector('#piwigo-plugin-secret').value.trim() });
                form.querySelector('#piwigo-plugin-secret').value = '';
                await runJob('/sites/' + encodeURIComponent(id) + '/piwigo/plugin/check', {}, box, 'Asking the plugin'); showToast('Paired and checked');
            } catch (e) { showToast(e.message, 'error'); }
            loadPiwigo();
        },
        'discourse-form': async form => {
            const box = document.getElementById('discourse-panel'), id = form.dataset.id;
            try {
                await apiRequest('POST', '/sites/' + encodeURIComponent(id) + '/discourse', { api_user: form.querySelector('#discourse-user').value.trim(), api_key: form.querySelector('#discourse-key').value.trim() });
                form.querySelector('#discourse-key').value = '';
                await runJob('/sites/' + encodeURIComponent(id) + '/discourse/check', {}, box, 'Reading the forum'); showToast('Connected and read');
            } catch (e) { showToast(e.message, 'error'); }
            loadDiscourse();
        },
        'dns-create-form': async form => {
            try {
                const type = form.querySelector('#dns-type').value, secrets = {};
                for (const i of form.querySelectorAll('input[data-type="' + type + '"]')) secrets[i.dataset.key] = i.value.trim();
                await apiRequest('POST', '/dns-accounts', { name: form.querySelector('#dns-name').value.trim(), type, secrets });
                showToast('DNS account saved. Test it next.'); loadCertificates();
            } catch (e) { showToast(e.message, 'error'); }
        },
        'cert-create-form': async form => {
            try {
                await apiRequest('POST', '/certificates', { name: form.querySelector('#cert-name').value.trim(), names: form.querySelector('#cert-names').value, dns_provider_id: Number(form.querySelector('#cert-dns').value) });
                showToast('Certificate requested. This takes a minute or two.'); loadCertificates(); setTimeout(loadCertificates, 20000);
            } catch (e) { showToast(e.message, 'error'); }
        },
        'seo-analysis-form': form => analyse(form, 'seo-url', 'seo-results', false),
        'competitor-form': form => analyse(form, 'competitor-url', 'competitor-results', true),
        'audit-form': async form => {
            try {
                await apiRequest('POST', '/site-audits', siteId > 0 ? { project_id: siteId } : { base_url: form.querySelector('#audit-url').value.trim() });
                showToast('Audit started. It can take a few minutes.'); loadSiteAudits();
            } catch (e) { showToast(e.message, 'error'); }
        },
        'watch-form': async form => {
            try {
                await apiRequest('POST', '/watch', { url: form.querySelector('#watch-url').value.trim(), label: form.querySelector('#watch-label').value.trim(), interval_hours: Number(form.querySelector('#watch-interval').value), project_id: siteId, pagespeed: !!(form.querySelector('#watch-psi') && form.querySelector('#watch-psi').checked) });
                form.reset(); showToast('Added. The first check runs within a minute or two.'); loadWatchlist();
            } catch (e) { showToast(e.message, 'error'); }
        },
        'content-ai-form': async form => {
            const box = document.getElementById('ai-results');
            setContent(box, muted('Generating…'));
            try {
                const d = await apiRequest('POST', '/content-ai/generate', { keyword: form.querySelector('#ai-keyword').value, content_type: form.querySelector('#ai-content-type').value, tone: form.querySelector('#ai-tone').value });
                renderContentResult(box, d, t => { lastGenerated = t; });
            } catch (e) { showError(box, e.message); }
        },
        'image-bulk-form': async form => {
            const box = document.getElementById('image-results');
            setContent(box, muted('Analyzing images… this can take a minute.'));
            try { renderImageResults(box, await runJob('/image-seo/bulk-analyze', { url: form.querySelector('#image-url').value, project_id: siteId }, box, 'Analyzing images'), canEdit()); loadMediaChanges(); } catch (e) { showError(box, e.message); }
        },
        'sitemap-crawl-form': async form => {
            const box = document.getElementById('sitemap-results');
            setContent(box, muted('Crawling… this can take a couple of minutes.'));
            try {
                renderSitemapResult(box, await runJob('/sitemap/crawl', { base_url: form.querySelector('#sitemap-url').value, max_pages: 100, project_id: siteId }, box, 'Crawling'), BASE + '/api/sitemap/generate-xml');
                loadSitemaps();
            } catch (e) { showError(box, e.message); }
        },
        'location-form': async form => {
            const id = form.elements.loc_id.value;
            const text = ['name', 'phone', 'address', 'city', 'state', 'postal_code', 'country', 'email', 'website'];
            const body = {};
            for (const f of text) { const v = form.elements[f].value.trim(); if (id) body[f] = v === '' ? null : v; else if (v !== '') body[f] = v; }
            const lat = form.elements.latitude.value.trim(), lng = form.elements.longitude.value.trim();
            if (id) { body.latitude = lat === '' ? null : lat; body.longitude = lng === '' ? null : lng; } else { if (lat !== '') body.latitude = lat; if (lng !== '') body.longitude = lng; }
            const hours = hoursFromForm(form);
            if (id || hours) body.business_hours = hours;
            try {
                if (id) await apiRequest('PUT', '/local-seo/locations/' + encodeURIComponent(id), body); else await apiRequest('POST', '/local-seo/locations', body);
                resetLocationForm(form); form.classList.add('hidden'); showToast(id ? 'Location updated' : 'Location added'); loadLocations();
            } catch (e) { showToast(e.message, 'error'); }
        },
        'redirection-form': async form => {
            try {
                await apiRequest('POST', '/redirections', { source_url: form.querySelector('#redir-source').value, target_url: form.querySelector('#redir-target').value, redirect_type: form.querySelector('#redir-type').value, project_id: siteId });
                form.reset(); form.classList.add('hidden'); showToast('Rule saved'); loadRedirections();
            } catch (e) { showToast(e.message, 'error'); }
        },
        'site-create-form': async form => {
            const kind = form.querySelector('#site-kind').value;
            try {
                const d = await apiRequest('POST', '/sites', { name: form.querySelector('#site-name').value.trim(), base_url: form.querySelector('#site-url').value.trim(), kind: form.querySelector('#site-kind').value });
                form.reset(); form.classList.add('hidden');
                const box = document.getElementById('site-secret');
                if (d.secret) setContent(box, el('div', { class: 'alert alert-error', text: 'Copy this secret into the plugin now. It is not shown again.' }), copyBox(d.secret, 'Plugin secret'));
                else setContent(box, el('div', { class: 'alert alert-info', text: 'Site added. It will be analysed and monitored from here.' }));
                box.classList.remove('hidden'); loadSites(); loadSiteOptions(); openProfile(d.id);
                if (kind === 'piwigo' || kind === 'discourse') clickActions[kind + '-open']({ dataset: { id: String(d.id) } });
            } catch (e) { showToast(e.message, 'error'); }
        },
        'user-create-form': async form => {
            const body = { username: form.querySelector('#nu-username').value.trim(), email: form.querySelector('#nu-email').value.trim(), role: form.querySelector('#nu-role').value };
            const pw = form.querySelector('#nu-password').value; if (pw) body.password = pw;
            try { const r = await apiRequest('POST', '/users', body); form.reset(); form.classList.add('hidden'); showToast(pw ? 'User created' : 'Invitation sent'); loadUsers(); return r; } catch (e) { showToast(e.message, 'error'); }
        },
        'password-form': async form => {
            try {
                const d = await apiRequest('POST', '/auth/password', { current_password: form.querySelector('#pw-current').value, new_password: form.querySelector('#pw-new').value });
                if (d && d.csrf_token) csrf = d.csrf_token;
                form.reset(); showToast('Password changed');
            } catch (e) { showToast(e.message, 'error'); }
        },
        'mfa-setup-form': async form => {
            try {
                const d = await apiRequest('POST', '/auth/mfa/setup', { password: form.querySelector('#mfa-setup-pw').value });
                form.reset(); form.classList.add('hidden');
                document.getElementById('mfa-secret-text').textContent = d.secret;
                document.getElementById('mfa-uri').textContent = d.uri;
                document.getElementById('mfa-secret').classList.remove('hidden');
            } catch (e) { showToast(e.message, 'error'); }
        },
        'mfa-enable-form': async form => {
            try {
                const d = await apiRequest('POST', '/auth/mfa/enable', { code: form.querySelector('#mfa-code').value });
                if (d.csrf_token) csrf = d.csrf_token;
                form.reset(); document.getElementById('mfa-secret').classList.add('hidden');
                const box = document.getElementById('mfa-codes');
                setContent(box, el('div', { class: 'alert alert-error', text: 'Save these recovery codes now. Each works once and they are not shown again.' }),
                    copyBox(d.recovery_codes.join('\n'), 'Recovery codes'));
                box.classList.remove('hidden');
                document.getElementById('mfa-state').textContent = 'Two-step verification is ON for your account.';
                document.getElementById('mfa-disable-form').classList.remove('hidden');
            } catch (e) { showToast(e.message, 'error'); }
        },
        'mfa-disable-form': async form => {
            if (!confirm('Turn off two-step verification?')) return;
            try {
                const d = await apiRequest('POST', '/auth/mfa/disable', { password: form.querySelector('#mfa-disable-pw').value });
                if (d.csrf_token) csrf = d.csrf_token;
                form.reset(); document.getElementById('mfa-codes').classList.add('hidden'); showToast('Two-step verification is off'); loadAccount();
            } catch (e) { showToast(e.message, 'error'); }
        },
        'log404-form': async form => {
            try { await apiRequest('POST', '/404-monitor/log', { uri: form.querySelector('#log404-uri').value, project_id: siteId }); form.reset(); showToast('Entry added'); load404(); } catch (e) { showToast(e.message, 'error'); }
        },
    };

    async function analyse(form, inputId, resultId, competitor) {
        const box = document.getElementById(resultId);
        setContent(box, muted('Analyzing… this may take a moment.'));
        try {
            const data = await apiRequest('POST', '/seo-analysis/analyze', { url: form.querySelector('#' + inputId).value, is_competitor: competitor, project_id: siteId });
            renderSeoResults(box, data, { canWatch: !competitor && cfg.user && cfg.user.role !== 'viewer', canPsi: !competitor && psiOn && cfg.user && cfg.user.role !== 'viewer' });
            showToast(competitor ? 'Competitor analysis complete' : 'Analysis complete');
        } catch (e) { showError(box, e.message); }
    }

    document.addEventListener('submit', e => {
        const h = submitHandlers[e.target.id];
        if (!h) return;
        e.preventDefault();
        withPending(e.target, () => h(e.target));
    });

    document.addEventListener('change', async e => {
        if (e.target.closest('#opp-type')) { loadOpportunities(); return; }
        if (e.target.closest('#alert-outcome')) { loadAlerts(); return; }
        const sw = e.target.closest('#site-switch');
        if (sw) { setSite(sw.value, true); return; }
        const th = e.target.closest('#theme-switch');
        if (th) { setTheme(th.value); return; }
        const t = e.target.closest('[data-change="user-role"]');
        if (!t) return;
        try { await apiRequest('PATCH', '/users/' + encodeURIComponent(t.dataset.id), { role: t.value }); showToast('Role updated'); } catch (err) { showToast(err.message, 'error'); loadUsers(); }
    });

    // ------------------------------------------------------------------ settings page wiring

    let settingsData = null;
    const settingsState = newSettingsState();

    function drawSettings() {
        renderSettings(document.getElementById('settings-root'), settingsData, settingsState);
        renderSettingsBar(document.getElementById('settings-bar'), settingsData, settingsState);
    }
    async function loadSettings() {
        const box = document.getElementById('settings-root');
        try {
            settingsData = await apiRequest('GET', '/settings');
            const g = window.location.hash.replace('#', '');
            if (settingsData.groups.some(x => x.id === g)) settingsState.group = g;
            drawSettings();
        } catch (e) { showError(box, 'Could not load settings: ' + e.message); }
    }
    function settingFromControl(node) {
        const s = allSettings(settingsData).find(x => x.key === node.dataset.setting);
        if (!s) return;
        let v;
        if (s.type === 'bool') v = node.checked;
        else if (s.type === 'int' || s.type === 'float') v = node.value.trim() === '' ? null : Number(node.value);
        else if (s.type === 'list' || s.type === 'email_list') v = node.value.split(/[\n,]+/).map(x => x.trim()).filter(Boolean);
        else v = node.value;
        if (!s.secret && JSON.stringify(v) === JSON.stringify(s.value)) delete settingsState.edits[s.key]; else if (s.secret && v === '') delete settingsState.edits[s.key]; else settingsState.edits[s.key] = v;
        delete settingsState.errors[s.key];
        renderSettingsBar(document.getElementById('settings-bar'), settingsData, settingsState);
        const row = node.closest('.settings-row'); if (row) row.classList.toggle('settings-row-dirty', s.key in settingsState.edits);
        if (allSettings(settingsData).some(x => x.show_when && x.show_when[0] === s.key)) { drawSettings(); const again = document.querySelector('[data-setting="' + s.key + '"]'); if (again) again.focus(); }
    }
    function openSettingsDialog() {
        const { changes } = diffSettings(settingsData, settingsState.edits);
        if (!changes.length) return;
        const effects = [...new Set(changes.flatMap(c => c.effects))];
        const dlg = document.getElementById('settings-dialog');
        setContent(dlg, el('h3', { text: 'Review changes', attrs: { id: 'settings-dialog-title' } }),
            el('ul', { class: 'settings-review' }, ...changes.map(c => el('li', {}, el('strong', { text: c.label }), ': ', el('span', { class: 'mono', text: c.from }), ' → ', el('span', { class: 'mono', text: c.to })))),
            effects.length ? el('div', { class: 'alert alert-error' }, el('strong', { text: 'Side effects' }), el('ul', {}, ...effects.map(e => el('li', { text: e })))) : null,
            el('div', { class: 'settings-dialog-actions' },
                el('button', { class: 'btn btn-secondary', text: 'Keep editing', attrs: { type: 'button' }, data: { action: 'settings-dialog-cancel' } }), ' ',
                el('button', { class: 'btn ' + (effects.length ? 'btn-danger' : 'btn-primary'), text: effects.length ? 'Save and apply these effects' : 'Save changes', attrs: { type: 'button' }, data: { action: 'settings-confirm' } })));
        if (dlg.showModal) dlg.showModal(); else dlg.setAttribute('open', '');
    }
    function closeSettingsDialog() { const dlg = document.getElementById('settings-dialog'); if (dlg.close) dlg.close(); else dlg.removeAttribute('open'); }
    async function saveSettings(confirmed) {
        const { changes } = diffSettings(settingsData, settingsState.edits);
        if (!changes.length) return;
        const payload = {}; for (const c of changes) payload[c.key] = settingsState.edits[c.key];
        const box = document.getElementById('settings-error'); box.classList.add('hidden');
        try {
            const r = await apiRequest('PUT', '/settings', { changes: payload, confirm: confirmed });
            closeSettingsDialog();
            settingsState.edits = {}; settingsState.replacing = {}; settingsState.errors = {};
            showToast(r.changed.length ? 'Changes saved' + (r.cleared.length ? '; cleared ' + r.cleared.join(', ') : '') : 'Nothing changed');
            await loadSettings();
        } catch (e) {
            closeSettingsDialog();
            const errs = e.errors && typeof e.errors === 'object' ? e.errors : {};
            if (e.status === 409 && errs.code === 'confirm_required') { openSettingsDialog(); return; }
            for (const k of Object.keys(errs)) if (typeof errs[k] === 'string') settingsState.errors[k] = errs[k];
            drawSettings();
            box.textContent = e.message + (Object.keys(settingsState.errors).length ? ' Fix the highlighted settings.' : '');
            box.classList.remove('hidden'); box.focus();
        }
    }
    window.addEventListener('beforeunload', e => { if (settingsData && Object.keys(settingsState.edits).length) { e.preventDefault(); e.returnValue = ''; } });
    document.addEventListener('input', e => {
        if (e.target.id === 'settings-search') { settingsState.q = e.target.value.trim(); if (settingsData) drawSettings(); return; }
        if (e.target.dataset && e.target.dataset.change === 'discourse-timer') { apiRequest('POST', '/sites/' + encodeURIComponent(discourseSiteId) + '/discourse/reports/timer', { hours: Number(e.target.value) }).then(() => showToast('Saved: the reports refresh ' + e.target.options[e.target.selectedIndex].text + '.')).catch(err => showToast(err.message, 'error')); return; }
        if (e.target.dataset && e.target.dataset.change === 'piwigo-scan-timer') { apiRequest('POST', '/sites/' + encodeURIComponent(piwigoSiteId) + '/piwigo/scan-timer', { hours: Number(e.target.value) }).then(() => showToast('Saved: the photo list refreshes ' + e.target.options[e.target.selectedIndex].text + '.')).catch(err => showToast(err.message, 'error')); return; }
        if (e.target.dataset && e.target.dataset.change === 'piwigo-album') { piwigoAlbum = Number(e.target.value) || 0; piwigoPhotos.offset = 0; piwigoSuggest.offset = 0; piwigoSuggest.editing = null; loadPiwigoPhotos(); loadPiwigoSuggest(); return; }
        if (e.target.dataset && e.target.dataset.change === 'piwigo-sg-preset') { const p = sgPresets[Number(e.target.value)]; const ta = document.getElementById('sg-style'), nm = document.getElementById('sg-tpl-name'); if (p && ta) { ta.value = p.text; if (nm) nm.value = p.id ? p.label : ''; } return; }
        if (e.target.dataset && e.target.dataset.change === 'piwigo-sg-state') { piwigoSuggest.state = e.target.value; piwigoSuggest.offset = 0; piwigoSuggest.editing = null; loadPiwigoSuggest(); return; }
        if (e.target.dataset && e.target.dataset.change === 'piwigo-limit') { piwigoPhotos.limit = Number(e.target.value) || 50; piwigoPhotos.offset = 0; try { localStorage.setItem('sw-photo-limit', String(piwigoPhotos.limit)); } catch (x) { /* not saved */ } loadPiwigoPhotos(); return; }
        if (e.target.dataset && e.target.dataset.change === 'piwigo-issue') { piwigoPhotos.issue = e.target.value; piwigoPhotos.offset = 0; loadPiwigoPhotos(); return; }
        if (e.target.dataset && e.target.dataset.change === 'site-kind') { showKindHelp(); return; }
        if (e.target.dataset && e.target.dataset.change === 'sites-view') { setSiteView(e.target.dataset.key, e.target.value); return; }
        if (e.target.dataset && e.target.dataset.change === 'sites-pick-all') { for (const c of document.querySelectorAll('#sites-list .site-pick')) c.checked = e.target.checked; return; }
        if (e.target.dataset && e.target.dataset.change === 'media-conf') { mediaFill.conf = e.target.value; mediaFill.offset = 0; loadMediaFill(); return; }
        if (e.target.dataset && e.target.dataset.change === 'dns-type') { for (const g of document.querySelectorAll('#dns-create-form [data-type-group]')) g.classList.toggle('hidden', g.dataset.typeGroup !== e.target.value); return; }
        if (e.target.matches && e.target.matches('[data-setting]')) settingFromControl(e.target);
    });
    document.addEventListener('change', e => {
        if (pickPhotos(e.target)) return;
        if (e.target.id === 'settings-only') { settingsState.only = e.target.checked; if (settingsData) drawSettings(); return; }
        if (e.target.dataset && e.target.dataset.change === 'settings-group-select') { settingsState.group = e.target.value; settingsState.q = ''; document.getElementById('settings-search').value = ''; drawSettings(); return; }
        if (e.target.matches && e.target.matches('[data-setting]')) settingFromControl(e.target);
    });

    // ------------------------------------------------------------------ delegated clicks

    const runBulk = async (all) => {
        const box = document.getElementById('bulk-result'), action = document.getElementById('bulk-action').value, label = (BULK_ACTIONS.find(a => a[0] === action) || [0, action])[1];
        const picked = [...document.querySelectorAll('#sites-list .site-pick:checked')].map(c => Number(c.value)), filtered = all && siteFiltersOn(), ids = filtered ? sitesShown().map(s => s.id) : picked, total = all && !filtered ? siteList.length : ids.length;   // with filters on, "all" means the sites shown
        if (!all && !ids.length) { showToast('Tick the sites first, or use Run on all sites', 'error'); return; }
        if (!total) { showToast('No sites are shown', 'error'); return; }
        if (!confirm('Run "' + label + '" on ' + (all && !filtered ? 'ALL ' : '') + total + ' site' + (total === 1 ? '' : 's') + (filtered ? ' (the ones shown)' : '') + '?')) return;
        const accSel = document.getElementById('bulk-account'), extra = action === 'tie_host' && accSel ? { account_id: Number(accSel.value) } : {};
        if (action === 'tie_host' && !extra.account_id) { showToast('Add a hosting account first (Settings, Connections)', 'error'); return; }
        try { const d = await apiRequest('POST', '/sites/bulk', Object.assign(all && !filtered ? { action, all: true } : { action, site_ids: ids }, extra)); renderBulkResult(box, d); showToast(d.queued + ' queued' + (d.skipped.length ? ', ' + d.skipped.length + ' skipped' : '')); }
        catch (e) { showToast(e.message, 'error'); }
    };
    const clickActions = {
        'tab': t => {
            const g = t.dataset.group;
            document.querySelectorAll('[data-action="tab"][data-group="' + g + '"]').forEach(b => { const on = b === t; b.classList.toggle('tab-on', on); b.setAttribute('aria-selected', on ? 'true' : 'false'); });
            document.querySelectorAll('[data-tabgroup="' + g + '"]').forEach(p => p.classList.toggle('hidden', p.dataset.tabpanel !== t.dataset.tab));
        },
        'panel-close': t => { const b = document.getElementById(t.dataset.target); if (b) { b.classList.add('hidden'); b.replaceChildren(); } },
        'overview-view': t => {
            overviewView.mode = t.dataset.mode === 'cards' ? 'cards' : 'table';
            try { window.localStorage.setItem('sw-overview', overviewView.mode); } catch (e) { /* ignore */ }
            const box = document.getElementById('overview-list'); if (box && overviewView.data) renderOverview(box, overviewView.data);
        },
        'page-rules-save': async t => {
            try { const r = await apiRequest('POST', '/sites/' + encodeURIComponent(t.dataset.id) + '/page-rules', { audit: document.getElementById('rules-audit').value, noindex: document.getElementById('rules-noindex').value }); showToast(r.message || 'Saved'); } catch (e) { showToast(e.message, 'error'); }
            loadPageRules();
        },
        'image-preview': t => openImagePreview(t.dataset.src, t.dataset.src),
        'cloudflare-open': t => { cloudflareSiteId = t.dataset.id; loadCloudflare().then(() => { const b = document.getElementById('cloudflare-panel'); if (b && b.scrollIntoView) b.scrollIntoView({ block: 'nearest' }); }); },
        'cloudflare-apply': async t => {
            const hsts = t.dataset.id === 'hsts';
            if (hsts && !confirm('HSTS is hard to undo: browsers keep enforcing it for 6 months. Does every page of this site work on https?')) return;
            if (!hsts && !confirm('Apply this change at Cloudflare now?')) return;
            try { const r = await apiRequest('POST', '/sites/' + encodeURIComponent(cloudflareSiteId) + '/cloudflare/apply', { fix: t.dataset.id, confirm: hsts }); showToast(r.message); } catch (e) { showToast(e.message); }
            loadCloudflare();
        },
        'cloudflare-ips-save': async () => {
            const mode = (document.querySelector('input[name="cf-ip-mode"]:checked') || {}).value || 'global';
            try { const r = await apiRequest('POST', '/sites/' + encodeURIComponent(cloudflareSiteId) + '/cloudflare/ips', { mode, ips: document.getElementById('cf-ips-own').value }); showToast(r.message || 'Saved'); } catch (e) { showToast(e.message, 'error'); }
            loadCloudflare();
        },
        'cloudflare-apply-all': async t => {
            if (!confirm('Add the rule for your own addresses to the Cloudflare zone of EVERY site that has one? Each is changed one at a time and can be undone from its own Cloudflare panel.')) return;
            try { const r = await apiRequest('POST', '/cloudflare/apply-all', { fix: t.dataset.id }); showToast(r.message + ' ' + (r.results || []).filter(x => !x.ok).map(x => x.site + ': ' + x.message).join(' | ').slice(0, 400)); } catch (e) { showToast(e.message, 'error'); }
            loadCloudflare();
        },
        'cloudflare-undo': async t => {
            if (!confirm('Undo this change at Cloudflare?')) return;
            try { const r = await apiRequest('POST', '/sites/' + encodeURIComponent(cloudflareSiteId) + '/cloudflare/undo', { change_id: Number(t.dataset.id) }); showToast(r.message); } catch (e) { showToast(e.message); }
            loadCloudflare();
        },
        'clarity-open': t => { claritySiteId = t.dataset.id; loadClarity().then(() => { const b = document.getElementById('clarity-panel'); if (b && b.scrollIntoView) b.scrollIntoView({ block: 'nearest' }); }); },
        'clarity-pull': async t => { const box = document.getElementById('clarity-panel'); try { await runJob('/sites/' + encodeURIComponent(t.dataset.id) + '/clarity/pull', {}, box, 'Reading Clarity'); showToast('Clarity read'); } catch (e) { showToast(e.message, 'error'); } loadClarity(); },
        'clarity-disconnect': async t => { if (!confirm('Disconnect Clarity? The stored token and what was read are deleted.')) return; await apiRequest('DELETE', '/sites/' + encodeURIComponent(t.dataset.id) + '/clarity'); showToast('Disconnected'); loadClarity(); },
        'traffic-test': async t => { try { const r = await apiRequest('POST', '/traffic/sources/' + encodeURIComponent(t.dataset.id) + '/test', {}); showToast(r.message, r.ok ? undefined : 'error'); } catch (e) { showToast(e.message, 'error'); } loadTrafficSources(); },
        'traffic-remove': async t => { if (!confirm('Remove this Cloudflare account? The numbers already kept stay; no new ones are read.')) return; await apiRequest('DELETE', '/traffic/sources/' + encodeURIComponent(t.dataset.id)); showToast('Removed'); loadTrafficSources(); loadTraffic(); },
        'traffic-link-save': async t => {
            const z = document.getElementById('traffic-zone-' + t.dataset.source + '-' + t.dataset.id).value;
            try { await apiRequest('POST', '/traffic/link', { site_id: Number(t.dataset.id), source_id: Number(t.dataset.source), zone_id: z }); showToast(z ? 'Linked. Reading its traffic now.' : 'Link removed'); } catch (e) { showToast(e.message, 'error'); }
            loadTrafficSources(); setTimeout(loadTraffic, 15000);
        },
        'traffic-sync': async t => { try { const r = await apiRequest('POST', '/traffic/sync', Number(t.dataset.id) > 0 ? { site_id: Number(t.dataset.id) } : {}); showToast(r.queued + ' read' + (r.queued === 1 ? '' : 's') + ' queued'); } catch (e) { showToast(e.message, 'error'); } setTimeout(loadTraffic, 20000); },
        'sites-bulk': () => runBulk(false),
        'sites-bulk-all': () => runBulk(true),
        'sites-view-clear': () => { Object.assign(siteView, { built: '', plugin: '', status: '', host: '' , cf: '', alias: '' }); setSiteView('sort', siteView.sort); },
        'audit-all': async () => {
            if (!confirm('Start a site audit of ALL ' + siteList.length + ' sites? They run as workers are free, up to the limit at once; the rest wait their turn.')) return;
            try {
                const d = await apiRequest('POST', '/sites/bulk', { action: 'audit', all: true }), q = d.queue || { running: 0, waiting: 0, limit: 0 };
                showToast(d.queued + ' audit' + (d.queued === 1 ? '' : 's') + ' queued: ' + q.running + ' running now, ' + q.waiting + ' waiting in line (' + q.limit + ' at once)' + (d.skipped.length ? '. ' + d.skipped.length + ' skipped: ' + d.skipped[0].reason : ''));
                loadSiteAudits();
            }
            catch (e) { showToast(e.message, 'error'); }
        },
        'piwigo-scan': async t => {
            const box = document.getElementById('piwigo-photos');
            try { const r = await runJob('/sites/' + encodeURIComponent(t.dataset.id) + '/piwigo/scan', {}, box, 'Reading the photos (a large gallery takes a few minutes)'); showToast('Read ' + r.photos + ' photos'); piwigoPhotos.offset = 0; } catch (e) { showToast(e.message, 'error'); }
            loadPiwigoPhotos();
        },
        'piwigo-suggest': t => runSuggest(t.dataset.id, []),
        'piwigo-suggest-selected': t => {
            const ids = [...document.querySelectorAll('#piwigo-photos .photo-pick:checked')].map(c => Number(c.value));
            if (!ids.length) { showToast('Tick the photos you want suggestions for first.', 'error'); return; }
            return runSuggest(t.dataset.id, ids);
        },
        'piwigo-sg-apply': async t => { await applySuggestions([Number(t.dataset.id)]); },
        'piwigo-sg-apply-all': async () => {
            const ids = [...document.querySelectorAll('#piwigo-suggest [data-action="piwigo-sg-apply"]')].map(b => Number(b.dataset.id));
            if (!ids.length || !confirm('Apply ' + ids.length + ' suggestions to the gallery? Each fills in only what is missing, and Undo puts it back.')) return;
            await applySuggestions(ids);
        },
        'piwigo-tpl-save': async () => {
            try { const r = await apiRequest('POST', '/sites/' + encodeURIComponent(piwigoSiteId) + '/piwigo/templates', { name: document.getElementById('sg-tpl-name').value, text: document.getElementById('sg-style').value }); showToast(r.message || 'Saved.'); loadPiwigoSuggest(); } catch (e) { showToast(e.message, 'error'); }
        },
        'piwigo-tpl-delete': async () => {
            const p = sgPresets[Number(document.getElementById('sg-style-preset').value)]; if (!p || !p.id) { showToast('Pick a template to delete first.', 'error'); return; }
            if (!confirm('Delete the template "' + p.label + '"?')) return;
            try { await apiRequest('DELETE', '/sites/' + encodeURIComponent(piwigoSiteId) + '/piwigo/templates/' + p.id); showToast('Template deleted.'); loadPiwigoSuggest(); } catch (e) { showToast(e.message, 'error'); }
        },
        'piwigo-sg-style': async () => {
            try { const r = await apiRequest('POST', '/sites/' + encodeURIComponent(piwigoSiteId) + '/piwigo/suggest-style', { album_id: piwigoAlbum, style: document.getElementById('sg-style').value, location: document.getElementById('sg-location').value }); showToast(r.message || 'Saved.'); } catch (e) { showToast(e.message, 'error'); }
            loadPiwigoSuggest();
        },
        'piwigo-sg-locate': async () => {
            try { const r = await apiRequest('POST', '/sites/' + encodeURIComponent(piwigoSiteId) + '/piwigo/suggest-location', { album_id: piwigoAlbum }); if (r.location) document.getElementById('sg-location').value = r.location; showToast(r.note || (r.location ? 'Check it, then Save.' : 'Nothing found.')); } catch (e) { showToast(e.message, 'error'); }
        },
        'piwigo-sg-clear': async () => {
            if (!confirm('Remove these suggestions from Sitewright? Nothing changes on the gallery; Suggest can then write them again.')) return;
            try { const r = await apiRequest('POST', '/sites/' + encodeURIComponent(piwigoSiteId) + '/piwigo/suggestions/clear', { state: piwigoSuggest.state, album_id: piwigoAlbum }); showToast(r.message || 'Cleared'); } catch (e) { showToast(e.message, 'error'); }
            piwigoSuggest.offset = 0; loadPiwigoSuggest(); loadPiwigoPhotos();
        },
        'piwigo-sg-undo-all': async () => {
            if (!confirm('Put the old titles and descriptions back on the gallery for these photos (25 at a time)?')) return;
            try { const r = await apiRequest('POST', '/sites/' + encodeURIComponent(piwigoSiteId) + '/piwigo/suggestions/undo-all', { album_id: piwigoAlbum }); showToast(r.message || 'Done'); } catch (e) { showToast(e.message, 'error'); }
            loadPiwigoSuggest(); loadPiwigoPhotos();
        },
        'piwigo-sg-approve-all': async t => {
            if (!confirm('Approve every waiting suggestion? A few photos at a time are then written to the gallery on their own, each filling in only what is missing; you can stop the batches and undo any photo.')) return;
            try { const r = await sgPost('approve', { all: true }); showToast(r.message || 'Approved.'); } catch (e) { showToast(e.message, 'error'); }
            loadPiwigoSuggest(); loadPiwigoPhotos();
        },
        'piwigo-sg-unapprove': async () => { try { const r = await sgPost('unapprove', {}); showToast(r.message || 'Stopped.'); } catch (e) { showToast(e.message, 'error'); } loadPiwigoSuggest(); },
        'piwigo-sg-skip': async t => { try { await sgPost('dismiss', { ids: [Number(t.dataset.id)] }); } catch (e) { showToast(e.message, 'error'); } loadPiwigoSuggest(); loadPiwigoPhotos(); },
        'piwigo-sg-edit': t => { const it = piwigoSgItems.get(Number(t.dataset.id)); if (it) openSuggestionEditor(it, () => { loadPiwigoSuggest(); loadPiwigoPhotos(); }); },
        'piwigo-sg-cancel': () => { piwigoSuggest.editing = null; loadPiwigoSuggest(); },
        'piwigo-sg-save': async t => {
            const f = t.closest('[data-sg-form]');
            try { await sgPost('edit', { id: Number(t.dataset.id), title: f.querySelector('#sg-title').value, description: f.querySelector('#sg-desc').value, tags: f.querySelector('#sg-tags').value }); piwigoSuggest.editing = null; showToast('Saved'); } catch (e) { showToast(e.message, 'error'); }
            loadPiwigoSuggest();
        },
        'piwigo-sg-undo': async t => { try { await sgPost('undo', { id: Number(t.dataset.id) }); showToast('Put back'); } catch (e) { showToast(e.message, 'error'); } loadPiwigoSuggest(); loadPiwigoPhotos(); },
        'piwigo-sg-next': () => { piwigoSuggest.offset += 25; loadPiwigoSuggest(); },
        'piwigo-photos-first': () => { piwigoPhotos.offset = 0; loadPiwigoPhotos(); },
        'piwigo-photos-last': () => { const st = remoteState['piwigo-photos']; piwigoPhotos.offset = Math.max(0, Math.ceil(((st && st.total) || 0) / piwigoPhotos.limit) - 1) * piwigoPhotos.limit; loadPiwigoPhotos(); },
        'piwigo-photos-next': () => { piwigoPhotos.offset += piwigoPhotos.limit; loadPiwigoPhotos(); },
        'piwigo-photos-prev': () => { piwigoPhotos.offset = Math.max(0, piwigoPhotos.offset - piwigoPhotos.limit); loadPiwigoPhotos(); },
        'piwigo-workspace': t => { piwigoSiteId = t.dataset.id; setSite(t.dataset.id, false); switchView('image-seo', true); },
        'piwigo-open': t => { if (piwigoSiteId !== t.dataset.id) piwigoAlbum = 0; piwigoSiteId = t.dataset.id; loadPiwigo().then(() => { const b = document.getElementById('piwigo-panel'); if (b && b.scrollIntoView) b.scrollIntoView({ block: 'nearest' }); }); },
        'piwigo-check': async t => {
            const box = document.getElementById('piwigo-panel');
            try { await runJob('/sites/' + encodeURIComponent(t.dataset.id) + '/piwigo/check', {}, box, 'Reading the gallery'); showToast('Gallery read'); } catch (e) { showToast(e.message, 'error'); }
            loadPiwigo();
        },
        'piwigo-plugin-check': async t => {
            const box = document.getElementById('piwigo-panel');
            try { await runJob('/sites/' + encodeURIComponent(t.dataset.id) + '/piwigo/plugin/check', {}, box, 'Asking the plugin'); showToast('Plugin checked'); } catch (e) { showToast(e.message, 'error'); }
            loadPiwigo();
        },
        'piwigo-plugin-unpair': async t => { if (!confirm('Unpair the plugin? The stored secret is deleted; the plugin stays installed in the gallery.')) return; await apiRequest('DELETE', '/sites/' + encodeURIComponent(t.dataset.id) + '/piwigo/plugin'); showToast('Unpaired'); loadPiwigo(); },
        'piwigo-disconnect': async t => { if (!confirm('Disconnect the gallery? The stored key and everything read from it are deleted.')) return; await apiRequest('DELETE', '/sites/' + encodeURIComponent(t.dataset.id) + '/piwigo'); showToast('Disconnected'); loadPiwigo(); },
        'robots-save': async () => { try { await apiRequest('POST', '/sites/' + encodeURIComponent(siteId) + '/robots', robotsForm()); showToast('Saved'); } catch (e) { showToast(e.message, 'error'); } loadRobots(); },
        'robots-read': async () => { try { await apiRequest('POST', '/sites/' + encodeURIComponent(siteId) + '/robots/read', {}); showToast('Read the site\'s robots.txt'); } catch (e) { showToast(e.message, 'error'); } loadRobots(); },
        'robots-cf': async t => {
            const n = ((window.__rbCf || {}).notes || []).find(x => x.label === t.textContent); if (!n) return;
            if (!confirm(n.label + ' for this domain at Cloudflare now? It is logged and can be undone from the Cloudflare panel on the Sites page.')) return;
            try { const r = await apiRequest('POST', '/sites/' + encodeURIComponent(t.dataset.id) + '/cloudflare/apply', { fix: n.fix, confirm: false }); showToast(r.message); } catch (e) { showToast(e.message); }
            loadRobots();
        },
        'cloudflare-fix': async t => {
            if (!confirm('Make this change at Cloudflare now? It is logged and can be undone from the Cloudflare panel on the Sites page.')) return;
            try { const r = await apiRequest('POST', '/sites/' + encodeURIComponent(t.dataset.id) + '/cloudflare/apply', { fix: t.dataset.fix, confirm: false }); showToast(r.message); await apiRequest('POST', '/sites/' + encodeURIComponent(t.dataset.id) + '/cloudflare/refresh', {}); } catch (e) { showToast(e.message); }
            loadCloudflareConsole(); loadRedirectCf();
        },
        'redirect-all-read': async t => { const box = document.getElementById('redirect-all'); t.disabled = true; t.textContent = 'Reading Cloudflare…'; try { renderRedirectAll(box, await apiRequest('GET', '/cloudflare/redirects-everywhere')); } catch (e) { setContent(box, el('div', { class: 'alert alert-error', text: e.message })); } },
        'cloudflare-hide': async t => { const why = prompt('Why hide this finding for this site? (shown next to it, so you remember)', ''); if (why === null) return; try { await apiRequest('POST', '/sites/' + encodeURIComponent(t.dataset.id) + '/cloudflare/silence', { rule: t.dataset.rule, reason: why }); } catch (e) { showToast(e.message); } loadCloudflareConsole(); loadRedirectCf(); },
        'cloudflare-unhide': async t => { try { await apiRequest('POST', '/sites/' + encodeURIComponent(t.dataset.id) + '/cloudflare/unsilence', { rule: t.dataset.rule }); } catch (e) { showToast(e.message); } loadCloudflareConsole(); loadRedirectCf(); },
        'email-edit': async t => { const h = document.getElementById('email-editor'); if (!h) return; setContent(h, muted('Loading…')); try { renderEmailEditor(h, { id: t.dataset.id }, await apiRequest('GET', '/sites/' + encodeURIComponent(t.dataset.id) + '/cloudflare/email')); } catch (e) { setContent(h, el('div', { class: 'alert alert-error', text: e.message })); } },
        'cfrd-kind': t => { rdCtx.kind = t.dataset.id; loadCfRedirects(rdCtx.site); },
        'cfrd-add': () => renderRdForm(null),
        'cfrd-edit': t => renderRdForm(rdCtx.rules[t.dataset.id]),
        'cfrd-cancel': () => { const h = document.getElementById('cfrd-editor'); if (h) setContent(h); },
        'cfrd-preview': () => rdSend(rdCtx.id ? 'update' : 'create', true),
        'cfrd-save': () => { if (confirm('Save this rule at Cloudflare now? It takes effect at once. You can undo it from the Sites page.')) rdSend(rdCtx.id ? 'update' : 'create', false); },
        'cfrd-toggle': t => { rdCtx.id = t.dataset.id; const r = rdCtx.rules[rdCtx.id]; if (r && confirm('Switch this rule ' + (r.enabled ? 'off' : 'on') + ' at Cloudflare now?')) rdSend('toggle', false); },
        'cfrd-delete': t => { rdCtx.id = t.dataset.id; const r = rdCtx.rules[rdCtx.id]; if (!r) return; const typed = prompt('Type this to delete the rule:\n' + (r.path || r.name || r.description), ''); if (typed !== null) rdSend('delete', false, { confirm: typed }); },
        'cfdns-add': () => renderDnsForm(null),
        'cfdns-edit': t => renderDnsForm(dnsCtx.recs[t.dataset.id]),
        'hosting-add': t => renderHostForm(document.getElementById('hst-form'), null, t.dataset.id), 'hosting-cancel': () => setContent(document.getElementById('hst-form')),
        'hfx-log': async t => {
            const kind = t.dataset.id === 'logs' ? 'logs' : 'errors', box = document.getElementById('hfx-logview-' + kind), site = String(siteId); if (!box) return;
            try {
                if (kind === 'logs') { const st = document.getElementById('hfx-st'), q = document.getElementById('hfx-q2'), bo = document.getElementById('hfx-bots'), status = st ? st.value : '', text = q ? q.value : '', bots = !!(bo && bo.checked); const d = await apiRequest('GET', '/sites/' + encodeURIComponent(site) + '/hosting/raw/logs?status=' + encodeURIComponent(status) + '&q=' + encodeURIComponent(text) + '&bots=' + (bots ? '1' : '0') + '&limit=100'); renderHostAccessLog(box, { ...d, status, q: text, bots }); return; }
                const lv = document.getElementById('hfx-lv'), q = document.getElementById('hfx-q'), level = lv ? lv.value : '', text = q ? q.value : ''; const d = await apiRequest('GET', '/sites/' + encodeURIComponent(site) + '/hosting/raw/errors?level=' + encodeURIComponent(level) + '&q=' + encodeURIComponent(text) + '&limit=100'); renderHostLog(box, { ...d, level, q: text });
            } catch (e) { setContent(box, el('div', { class: 'alert alert-error', text: e.message })); }
        },
        'htr-read': async t => { const box = document.getElementById('host-traffic'); t.disabled = true; try { const r = await apiRequest('POST', '/sites/' + encodeURIComponent(siteId) + '/hosting/facts/logs', {}); renderHostTraffic(box, r, true); showToast(r.data && r.data.found ? 'Read the host\'s access log (missing pages went to the 404 Log).' : (r.data && r.data.note) || 'The host has no access log for this site.', 'success'); } catch (e) { showToast(e.message, 'error'); t.disabled = false; } },
        'hfx-read': async t => { if (t.dataset.id !== 'ssl') { const box = document.getElementById('hfx-k-' + t.dataset.id) || document.getElementById('hfx-use'); setContent(box, muted(t.dataset.id === 'folders' ? 'Walking the site\'s folder… this can take up to a minute.' : 'Asking the host…')); try { const r = await apiRequest('POST', '/sites/' + encodeURIComponent(String(siteId)) + '/hosting/facts/' + encodeURIComponent(t.dataset.id), {}); setContent(box, renderHostUsage(r.kind, r)); } catch (e) { setContent(box, el('div', { class: 'alert alert-error', text: e.message })); } return; } const out = document.getElementById('hfx-out'); setContent(out, muted('Asking the host…')); try { const r = await apiRequest('POST', '/sites/' + encodeURIComponent(String(siteId)) + '/hosting/facts/' + encodeURIComponent(t.dataset.id), {}); setContent(out, hfxLine(r.kind, r)); hfxCtx.ssl = r.data; await hfxCert(); } catch (e) { setContent(out, el('div', { class: 'alert alert-error', text: e.message })); } },
        'hfc-import': async t => { const sel = document.getElementById('hfc-prov'), site = String(siteId); if (!sel || !confirm('Set up a Let\'s Encrypt certificate for this site and install it on its host now and after every renewal? Sitewright replaces the host\'s certificate for this site with its own.')) return; t.disabled = true; try { const r = await apiRequest('POST', '/sites/' + encodeURIComponent(site) + '/hosting/certificate', { dns_provider_id: Number(sel.value) }); showToast(r.message, 'success'); await hfxCert(); } catch (e) { showToast(e.message, 'error'); t.disabled = false; } },
        'hfc-strict': async t => {
            const site = String(siteId), url = '/sites/' + encodeURIComponent(site) + '/cloudflare/setting', body = { setting: 'ssl', value: 'strict', expect: 'full' }; t.disabled = true;
            try {
                const p = await apiRequest('POST', url, { ...body, preview: true });
                if (confirm('Change this site\'s Cloudflare encryption mode from Full to Full (strict)?' + ((p.warnings || []).length ? '\n\n' + p.warnings.join('\n') : '') + '\n\nThis changes the live Cloudflare zone. You can undo it from the Sites page.')) { const r = await apiRequest('POST', url, { ...body, preview: false }); showToast(r.message, 'success'); const f = await apiRequest('POST', '/sites/' + encodeURIComponent(site) + '/hosting/facts/ssl', {}); hfxCtx.ssl = f.data; await hfxCert(); return; }
            } catch (e) { showToast(e.message, 'error'); }
            t.disabled = false;
        },
        'hfc-push': async t => { t.disabled = true; try { const r = await apiRequest('POST', '/sites/' + encodeURIComponent(String(siteId)) + '/hosting/certificate/push', {}); showToast(r.message, 'success'); } catch (e) { showToast(e.message, 'error'); } await hfxCert(); },
        'hf-open': async t => { const box = document.getElementById('hf-edit'); hfCtx.site = siteId; setContent(box, muted('Reading the file on the host…')); try { renderHostFile(box, await apiRequest('GET', '/sites/' + encodeURIComponent(hfCtx.site) + '/hosting/file/' + encodeURIComponent(t.dataset.id))); } catch (e) { setContent(box, el('div', { class: 'alert alert-error', text: e.message })); } },
        'hf-save': async t => { if (!confirm('Write this file to the site\'s folder on its host now? The old file is kept and you can undo.')) return; const box = document.getElementById('hf-edit'); try { const r = await apiRequest('POST', '/sites/' + encodeURIComponent(hfCtx.site) + '/hosting/file/' + encodeURIComponent(t.dataset.id), { content: document.getElementById('hf-text').value, expect: hfCtx.expect }); showToast(r.message, 'success'); renderHostFile(box, await apiRequest('GET', '/sites/' + encodeURIComponent(hfCtx.site) + '/hosting/file/' + encodeURIComponent(t.dataset.id))); } catch (e) { showToast(e.message, 'error'); } },
        'hf-undo': async t => { if (!confirm('Put the earlier file back on the host?')) return; const box = document.getElementById('hf-edit'); try { const r = await apiRequest('POST', '/sites/' + encodeURIComponent(hfCtx.site) + '/hosting/file/' + encodeURIComponent(t.dataset.id) + '/undo', {}); showToast(r.message, 'success'); renderHostFile(box, await apiRequest('GET', '/sites/' + encodeURIComponent(hfCtx.site) + '/hosting/file/' + encodeURIComponent(t.dataset.id))); } catch (e) { showToast(e.message, 'error'); } },
        'hosting-edit': t => renderHostForm(document.getElementById('hst-form'), hostCtx.accounts.find(a => String(a.id) === t.dataset.id)),
        'hosting-save': async t => { const v = i => { const x = document.getElementById(i); return x ? x.value.trim() : undefined; }; try { await apiRequest('POST', '/hosting', { id: t.dataset.id || undefined, kind: document.getElementById('hst-form').dataset.kind || 'cpanel', name: v('hst-name'), host: v('hst-host'), username: v('hst-user'), endpoint: v('hst-endpoint'), token: v('hst-token') }); showToast('Saved'); loadHosting(); } catch (e) { showToast(e.message, 'error'); } },
        /** Looks at the host, then offers to put the Sitewright plugin's files on a WordPress or Piwigo site (or take Sitewright's own copy away). Activating and pairing stay the site owner's step. */
        'host-plugin': async t => {
            t.disabled = true; const label = t.textContent; t.textContent = 'Asking the host…';
            try {
                const base = '/sites/' + encodeURIComponent(t.dataset.id) + '/hosting/plugin', c = await apiRequest('GET', base);
                if (c.can_remove) { if (confirm('Sitewright put the plugin files in ' + c.folder + '. Move that folder to the host\'s trash?\n\nDeactivate the plugin in the site\'s own admin first if it is active.\nIt is refused if any file changed since, or if the folder holds a file Sitewright did not put there.')) { const r = await apiRequest('DELETE', base); showToast(r.message || 'Removed'); } }
                else if (c.can_install) { if (confirm('Put the Sitewright plugin on this ' + c.kind + ' site?\n\n' + c.files + ' file' + (c.files === 1 ? '' : 's') + ' are written to ' + c.folder + ' through your hosting account. Nothing else on the site changes, and the plugin does nothing until you activate it in the site\'s own admin and pair it. You can remove it from here again.')) { const r = await apiRequest('POST', base); showToast(r.message || 'Installed'); } }
                else showToast(c.reason || 'Nothing to do here.', c.installed ? undefined : 'error');
            } catch (e) { showToast(e.message, 'error'); } finally { t.disabled = false; t.textContent = label; }
        },
        'health-silence': async t => { t.disabled = true; try { await apiRequest('POST', '/hosting/' + encodeURIComponent(t.dataset.id) + '/silence', { names: JSON.parse(t.dataset.names), on: true }); healthState.data = await apiRequest('GET', '/dashboard/health'); renderAttention(); showToast('Silenced.'); } catch (e) { showToast(e.message, 'error'); t.disabled = false; } },
        'health-unsilence': async t => { t.disabled = true; try { await apiRequest('POST', '/hosting/' + encodeURIComponent(t.dataset.id) + '/silence', { names: JSON.parse(t.dataset.names), on: false }); healthState.data = await apiRequest('GET', '/dashboard/health'); renderAttention(); showToast('Alerting again.'); } catch (e) { showToast(e.message, 'error'); t.disabled = false; } },
        'attention-go': t => { setSite(t.dataset.id, false); switchView(t.dataset.go, true); },
        'hosting-save-ssh': async t => {
            const v = i => document.getElementById(i).value.trim();
            try { const r = await apiRequest('POST', '/hosting/ssh', { name: v('hst-name'), host: v('hst-host'), port: Number(v('hst-port')) || 22, username: v('hst-user') }); showToast('Server added: now add the key line shown on its card.'); setContent(document.getElementById('hst-form')); hostCtx.tab = 'settings'; loadHosting(); } catch (e) { showToast(e.message, 'error'); }
        },
        'copy-text': async t => { const ta = t.closest('.copy-box').querySelector('textarea'); try { await navigator.clipboard.writeText(ta.value); showToast('Copied'); } catch (e) { ta.focus(); ta.select(); try { document.execCommand('copy'); showToast('Copied'); } catch (e2) { showToast('Press Ctrl/Cmd+C to copy the selected text', 'error'); } } },
        'ssh-scan': async t => {
            t.disabled = true; const label = t.textContent; t.textContent = 'Asking the server…';
            try {
                const r = await apiRequest('POST', '/hosting/' + encodeURIComponent(t.dataset.id) + '/ssh-scan', {});
                setContent(document.getElementById('ssh-fp-' + t.dataset.id), el('p', {}, el('strong', { text: 'The server says its host key is:' })), el('div', { class: 'ssh-fp', text: r.fingerprint }),
                    muted('It must be exactly the same as the line the server printed for the ssh-keygen command above (the part starting SHA256:). If it is, pin it.'), el('p', {}, smallButton('They match: pin this key', 'ssh-pin', t.dataset.id, 'btn-primary')));
                document.getElementById('ssh-fp-' + t.dataset.id).dataset.fp = r.fingerprint;
            } catch (e) { showToast(e.message, 'error'); } finally { t.disabled = false; t.textContent = label; }
        },
        'ssh-run-save': async t => {
            const id = t.dataset.id, pick = a => [...document.querySelectorAll('input[data-' + a + '-site="' + id + '"]:checked')].map(c => c.value), has = a => document.querySelector('input[data-' + a + '-site="' + id + '"]');
            try { if (has('ctr') || !has('svc')) await apiRequest('POST', '/sites/' + encodeURIComponent(id) + '/container', { names: pick('ctr') }); if (has('svc')) await apiRequest('POST', '/sites/' + encodeURIComponent(id) + '/services', { names: pick('svc') }); showToast('Saved'); loadHosting(); } catch (e) { showToast(e.message, 'error'); }
        },
        'ssh-ctr-prefix': t => { document.querySelectorAll('input[data-ctr-site="' + t.dataset.id + '"]').forEach(c => { if (c.value.startsWith(t.dataset.prefix + '-')) c.checked = true; }); },
        'ssh-log': async t => {
            const box = document.getElementById('ssh-log-' + t.dataset.id), name = document.getElementById('ssh-lg-' + t.dataset.id).value; t.disabled = true; const label = t.textContent; t.textContent = 'Reading…';
            try { const r = await apiRequest('POST', '/hosting/' + encodeURIComponent(t.dataset.id) + '/ssh-logs', { container: name }); setContent(box, muted('Newest lines of ' + r.container + ' (' + r.lines + ' lines, read just now, not stored). Anything in it is shown as it is.'), copyBox(r.text, 'Container log')); box.querySelector('textarea').rows = '16'; }
            catch (e) { setContent(box, el('div', { class: 'alert alert-error', text: e.message })); } finally { t.disabled = false; t.textContent = label; }
        },
        'ssh-scan-run': async t => {
            const box = document.getElementById('ssh-sc-' + t.dataset.id), checks = [...document.querySelectorAll('input[data-scan-server="' + t.dataset.id + '"]:checked')].map(c => c.value);
            if (!checks.length) { showToast('Tick at least one thing to look for', 'error'); return; } t.disabled = true; const label = t.textContent; t.textContent = 'Scanning…';
            try { renderScan(box, await apiRequest('POST', '/hosting/' + encodeURIComponent(t.dataset.id) + '/ssh-discover', { checks })); }
            catch (e) { setContent(box, el('div', { class: 'alert alert-error', text: e.message })); } finally { t.disabled = false; t.textContent = label; }
        },
        'ssh-pin-paste': async t => {
            const v = document.getElementById('ssh-paste-' + t.dataset.id).value.trim(); if (!v) { showToast('Paste the line the server printed first', 'error'); return; } t.disabled = true;
            try { await apiRequest('POST', '/hosting/' + encodeURIComponent(t.dataset.id) + '/ssh-pin', { fingerprint: v }); showToast('Matches: host key pinned. Press Test connection to read the server.'); loadHosting(); } catch (e) { showToast(e.message, 'error'); t.disabled = false; }
        },
        'ssh-cert-check': async t => {
            t.disabled = true;
            try { const r = await apiRequest('POST', '/hosting/' + encodeURIComponent(t.dataset.id) + '/cert-check', {}); showToast(r.note, r.ok ? undefined : 'error'); } catch (e) { showToast(e.message, 'error'); }
            loadHosting();
        },
        'ssh-cert-key': async t => {
            if (t.textContent.includes('new') && !confirm('Make a new certificate key? The old one stops working once you run the new command on the server.')) return;
            try { await apiRequest('POST', '/hosting/' + encodeURIComponent(t.dataset.id) + '/cert-key', {}); showToast('Certificate key made: run the command now shown.'); loadHosting(); } catch (e) { showToast(e.message, 'error'); }
        },
        'cert-target-push': async t => { t.disabled = true; try { await apiRequest('POST', '/cert-targets/' + encodeURIComponent(t.dataset.id) + '/push', {}); showToast('Installed on the server.'); } catch (e) { showToast(e.message, 'error'); } loadCertificates(); },
        'shared-cert-setup': async t => { const sel = t.closest('.shared-setup').querySelector('select'); if (!confirm('Set up a Let\'s Encrypt certificate for this site and install it on its hosting plan now and after every renewal? Sitewright replaces the plan\'s certificate for this site with its own.')) return; t.disabled = true; try { const r = await apiRequest('POST', '/sites/' + encodeURIComponent(t.dataset.id) + '/hosting/certificate', { dns_provider_id: Number(sel.value) }); showToast(r.message, 'success'); } catch (e) { showToast(e.message, 'error'); } loadCertificates(); },
        'shared-cert-push': async t => { t.disabled = true; try { const r = await apiRequest('POST', '/sites/' + encodeURIComponent(t.dataset.id) + '/hosting/certificate/push', {}); showToast(r.message, 'success'); } catch (e) { showToast(e.message, 'error'); } loadCertificates(); },
        'cert-find': async t => {
            const wrap = t.closest('.cert-find'), box = wrap.querySelector('.cert-found'), acct = Number(wrap.querySelector('[data-role="account"]').value); t.disabled = true; setContent(box, muted('Asking the server what it uses…'));
            try { const d = await apiRequest('POST', '/certificates/' + encodeURIComponent(t.dataset.id) + '/discover-targets', { account_id: acct }); renderCertFound(box, Number(t.dataset.id), acct, d.items); } catch (e) { setContent(box, el('div', { class: 'alert alert-error', text: e.message })); }
            t.disabled = false;
        },
        'cert-set-up': async t => {
            const box = t.closest('.cert-found'), picks = [...box.querySelectorAll('.cert-pick:checked')].map(x => x.value); if (!picks.length) { showToast('Tick at least one.', 'error'); return; }
            t.disabled = true;
            try { const d = await apiRequest('POST', '/certificates/' + encodeURIComponent(t.dataset.id) + '/set-up', { account_id: Number(box.dataset.account), picks }); showToast(d.pushed + ' installed' + (d.notes.length ? ', ' + d.notes.length + ' not done' : '') + '.', d.notes.length ? 'error' : undefined); if (d.notes.length) { setContent(box, ...d.notes.map(n => el('div', { class: 'alert alert-warn', text: n }))); return; } } catch (e) { showToast(e.message, 'error'); }
            loadCertificates();
        },
        'cert-push-add': async t => {
            const row = t.closest('.cert-push-add'), q = r => row.querySelector('[data-role="' + r + '"]');
            try { const d = await apiRequest('POST', '/certificates/' + encodeURIComponent(t.dataset.id) + '/push-targets', { account_id: Number(q('account').value), target: q('target').value.trim() }); showToast(d.error ? 'Added. Not installed yet: ' + d.error : 'Added and installed on the server.', d.error ? 'error' : undefined); } catch (e) { showToast(e.message, 'error'); }
            loadCertificates();
        },
        'ssh-renew': async t => {
            if (!confirm('Make a new key for this server? The old key stops working once you run the new command on the server (it removes the old line).')) return;
            try { await apiRequest('POST', '/hosting/' + encodeURIComponent(t.dataset.id) + '/ssh-renew', {}); showToast('New key made: run the command now shown on the card.'); loadHosting(); } catch (e) { showToast(e.message, 'error'); }
        },
        'ssh-pin': async t => {
            const fp = document.getElementById('ssh-fp-' + t.dataset.id).dataset.fp; t.disabled = true;
            try { await apiRequest('POST', '/hosting/' + encodeURIComponent(t.dataset.id) + '/ssh-pin', { fingerprint: fp }); showToast('Host key pinned. Press Test connection to read the server.'); loadHosting(); } catch (e) { showToast(e.message, 'error'); t.disabled = false; }
        },
        'hosting-find': async t => {
            t.disabled = true; const label = t.textContent; t.textContent = 'Asking the host…';
            try {
                const r = await apiRequest('POST', '/hosting/' + encodeURIComponent(t.dataset.id) + '/find', { apply: false }); hostCtx.found[t.dataset.id] = r; renderFoundSites(document.getElementById('hst-found-' + t.dataset.id), t.dataset.id, r); const fresh = r.matches.filter(m => m.state === 'new'), other = r.matches.filter(m => m.state === 'other'), away = r.matches.filter(m => m.state === 'elsewhere' || (m.state === 'already' && m.serves === 'no')); if (away.length) showToast(away.length + ' site(s) have a domain on this account but their address points at another server, so they are not tied: ' + away.map(m => m.name).join(', ') + (r.matches.some(m => m.state === 'already' && m.serves === 'no') ? ' (some tied ones: untie them if they are not hosted here)' : ''));
                if (!fresh.length) { showToast(r.matches.length ? 'Your sites on this account are already tied.' + (other.length ? ' ' + other.length + ' are tied to another account.' : '') : 'None of your sites uses a domain on this account (' + r.domains + ' domains found).'); return; }
                if (!confirm('Tie these ' + fresh.length + ' site(s) to this account?\n\n' + fresh.map(m => m.name + ' (' + m.domain + ')').join('\n'))) return;
                const done = await apiRequest('POST', '/hosting/' + encodeURIComponent(t.dataset.id) + '/find', { apply: true }); showToast(done.message || 'Tied');
            } catch (e) { showToast(e.message, 'error'); } finally { t.disabled = false; t.textContent = label; }
            loadHosting();
        },
        'hosting-add-found': async t => { const box = document.getElementById('hst-found-' + t.dataset.id), d = [...box.querySelectorAll('input[type=checkbox]:checked')].map(x => x.value); if (!d.length) { showToast('Tick at least one', 'error'); return; } if (!confirm('Add ' + d.length + ' site(s) to Sitewright (without the plugin)?\n\n' + d.join('\n'))) return; t.disabled = true; try { const r = await apiRequest('POST', '/hosting/' + encodeURIComponent(t.dataset.id) + '/add-found', { domains: d }); showToast(r.added + ' added, ' + r.tied + ' tied to this account' + (r.added > r.tied ? '; press "Find my sites here" again once Cloudflare has been read to tie the rest' : '')); setContent(box); delete hostCtx.found[t.dataset.id]; } catch (e) { showToast(e.message, 'error'); t.disabled = false; } loadHosting(); },
        'hosting-test': async t => { t.disabled = true; t.textContent = 'Testing…'; try { const r = await apiRequest('POST', '/hosting/' + encodeURIComponent(t.dataset.id) + '/test', {}); showToast(r.note, r.ok ? undefined : 'error'); } catch (e) { showToast(e.message, 'error'); } loadHosting(); },
        'hosting-delete': async t => { const a = hostCtx.accounts.find(x => String(x.id) === t.dataset.id); if (!a || !confirm('Delete the hosting account "' + a.name + '"? Sites tied to it must be untied first.')) return; try { await apiRequest('DELETE', '/hosting/' + encodeURIComponent(t.dataset.id)); showToast('Deleted'); loadHosting(); } catch (e) { showToast(e.message, 'error'); } },
        'hosting-tie': async t => { const sel = document.getElementById('hst-tie-' + t.dataset.id); if (!sel || !sel.value) { showToast('Choose a site first', 'error'); return; } try { await apiRequest('POST', '/sites/' + encodeURIComponent(sel.value) + '/hosting', { account_id: Number(t.dataset.id) }); loadHosting(); } catch (e) { showToast(e.message, 'error'); } },
        'hosting-untie': async t => { try { await apiRequest('POST', '/sites/' + encodeURIComponent(t.dataset.id) + '/hosting', { account_id: null }); loadHosting(); } catch (e) { showToast(e.message, 'error'); } },
        'hosting-where': async t => { const o = document.getElementById('hst-where-' + t.dataset.id); if (o) o.textContent = 'Asking the host…'; try { const r = await apiRequest('GET', '/sites/' + encodeURIComponent(t.dataset.id) + '/hosting'); if (o) o.textContent = r.domain_found ? 'Document root: ' + r.docroot + ' (saved)' : r.note; loadHosting(); } catch (e) { if (o) o.textContent = e.message; } },
        'cfs-edit': t => ssForm(t.dataset.id), 'cfs-preview': () => ssSend(true), 'cfs-cancel': () => ['cfs-box', 'cfa-box'].forEach(b => { const h = document.getElementById(b); if (h) setContent(h); }),
        'cfs-save': () => { if (confirm('Change this setting at Cloudflare now? The old value is kept in the log and you can undo it from the Sites page.')) ssSend(false); },
        'cfdns-cancel': () => { const h = document.getElementById('cfd-editor'); if (h) setContent(h); },
        'cfdns-preview': () => dnsSend(dnsCtx.id ? 'update' : 'create', true),
        'cfdns-save': () => { if (confirm('Write this record to the domain\'s DNS at Cloudflare now? The old record is kept in the log and you can undo it from the Sites page.')) dnsSend(dnsCtx.id ? 'update' : 'create', false); },
        'cfdns-delete': async t => {
            const r = dnsCtx.recs[t.dataset.id]; if (!r) return; dnsCtx.id = r.id; renderDnsForm(r); const o = document.getElementById('cfd-out');
            try { const p = await apiRequest('POST', '/sites/' + encodeURIComponent(dnsCtx.site) + '/cloudflare/dns', { action: 'delete', id: r.id, preview: true }); dnsShow(p, false); } catch (e) { setContent(o, el('div', { class: 'alert alert-error', text: e.message })); return; }
            const typed = prompt('Type the record name to delete it:\n' + r.name, ''); if (typed === null) return; dnsSend('delete', false, { confirm: typed });
        },
        'email-preview': async t => emailSend(t, true),
        'email-save': async t => emailSend(t, false),
        'cloudflare-refresh-all': async t => { try { const r = await apiRequest('POST', '/cloudflare/refresh-all', {}); showToast(r.queued + ' site' + (r.queued === 1 ? '' : 's') + ' queued to be read; the pages fill in over the next few minutes.'); } catch (e) { showToast(e.message); } },
        'cloudflare-open-site': t => setSite(Number(t.dataset.id), true),
        'cloudflare-refresh': async t => { t.disabled = true; t.textContent = 'Reading Cloudflare…'; try { const r = await apiRequest('POST', '/sites/' + encodeURIComponent(t.dataset.id) + '/cloudflare/refresh', {}); showToast(r.message || 'Refreshed'); } catch (e) { showToast(e.message); } loadCloudflareConsole(); loadRedirectCf(); },
        'robots-sm': t => { const b = document.getElementById('rb-sitemaps'), u = t.dataset.url; const ls = b.value.split(/\r?\n/).map(x => x.trim()).filter(Boolean).filter(x => x !== u); if (t.dataset.op === 'add') ls.push(u); b.value = ls.join('\n'); showToast('Press "Save the choices" to keep it'); },
        'robots-copy': async () => { const t = document.getElementById('rb-result'); try { await navigator.clipboard.writeText(t.value); showToast('Copied'); } catch (e) { t.select(); showToast('Select and copy it (this browser did not allow copying)', 'error'); } },
        'robots-download': () => { const a = document.createElement('a'); a.href = URL.createObjectURL(new Blob([document.getElementById('rb-result').value], { type: 'text/plain' })); a.download = 'robots.txt'; document.body.append(a); a.click(); a.remove(); },
        'robots-apply': async t => {
            const m = t.dataset.field, where = m === 'discourse' ? 'forum' : m === 'hosting' ? 'host' : 'site', done = 'robots.txt saved on the ' + where;
            if (!confirm(m === 'hosting' ? 'Write robots.txt into this site\'s folder on the host now? The file that is there is kept in the log and can be put back.' : 'Change the ' + where + '\'s robots.txt now? It is logged and can be undone.')) return;
            const call = confirm_ => apiRequest('POST', '/sites/' + encodeURIComponent(siteId) + '/robots/apply', { method: m, confirm: confirm_ });
            try { await call(false); showToast(done); } catch (e) { if (/whole (forum|site)/.test(e.message) && confirm(e.message + ' Apply it anyway?')) { try { await call(true); showToast(done); } catch (e2) { showToast(e2.message, 'error'); } } else if (!/whole (forum|site)/.test(e.message)) showToast(e.message, 'error'); }
            loadRobots();
        },
        'robots-revert': async () => {
            if (!confirm('Take Sitewright\'s robots.txt off this site? The site\'s own file comes back.')) return;
            try { await apiRequest('POST', '/sites/' + encodeURIComponent(siteId) + '/robots/revert', {}); showToast('Removed'); } catch (e) { showToast(e.message, 'error'); }
            loadRobots();
        },
        'discourse-setting-save': async t => {
            const name = t.dataset.id, v = document.getElementById('dts-' + name).value;
            if (!confirm('Change "' + name + '" on the forum to "' + v + '"? It is logged with the old value and can be undone.')) return;
            try { const r = await apiRequest('POST', '/sites/' + encodeURIComponent(discourseSiteId) + '/discourse/seo-settings', { name, value: v }); showToast(r.message); } catch (e) { showToast(e.message, 'error'); }
            loadDiscourseTool('settings'); loadDiscourseTool('changes');
        },
        'discourse-permalink-add': async () => {
            try { const r = await apiRequest('POST', '/sites/' + encodeURIComponent(discourseSiteId) + '/discourse/permalinks', { url: document.getElementById('dtp-url').value, type: document.getElementById('dtp-type').value, value: document.getElementById('dtp-value').value }); showToast(r.message); } catch (e) { showToast(e.message, 'error'); }
            loadDiscourseTool('permalinks'); loadDiscourseTool('changes');
        },
        'discourse-permalink-remove': async t => { if (!confirm('Remove this permalink from the forum? It can be undone.')) return; try { const r = await apiRequest('DELETE', '/sites/' + encodeURIComponent(discourseSiteId) + '/discourse/permalinks/' + encodeURIComponent(t.dataset.id)); showToast(r.message); } catch (e) { showToast(e.message, 'error'); } loadDiscourseTool('permalinks'); loadDiscourseTool('changes'); },
        'discourse-change-undo': async t => {
            if (!confirm('Undo this change on the forum?')) return;
            try { const r = await apiRequest('POST', '/sites/' + encodeURIComponent(discourseSiteId) + '/discourse/changes/' + encodeURIComponent(t.dataset.id) + '/undo', {}); showToast(r.message); } catch (e) { showToast(e.message, 'error'); }
            for (const k of Object.keys(DT)) loadDiscourseTool(k);
        },
        'discourse-reports-refresh': async () => {
            const box = document.getElementById('dt-reports'); try { await runJob('/sites/' + encodeURIComponent(discourseSiteId) + '/discourse/reports/refresh', {}, box, 'Reading the forum\'s reports'); showToast('Reports read'); } catch (e) { showToast(e.message, 'error'); }
            loadDiscourseTool('reports');
        },
        'discourse-open': t => { discourseSiteId = t.dataset.id; loadDiscourse().then(() => { const b = document.getElementById('discourse-panel'); if (b && b.scrollIntoView) b.scrollIntoView({ block: 'nearest' }); }); },
        'discourse-plugin-pair': async t => {
            if (t.textContent === 'New secret' && !confirm('Make a new secret? The plugin stops answering until you paste the new one into the forum\'s sitewright_secret setting.')) return;
            try { const r = await apiRequest('POST', '/sites/' + encodeURIComponent(t.dataset.id) + '/discourse/plugin', {}); setContent(document.getElementById('dp-secret'), muted('Paste this into the forum: Admin, Settings, search "sitewright_secret". It is shown once. Then turn on sitewright_enabled there and press Check the plugin now.'), copyBox(r.secret, 'Secret')); showToast('Secret made'); }
            catch (e) { showToast(e.message, 'error'); }
        },
        'discourse-plugin-check': async t => {
            try { await runJob('/sites/' + encodeURIComponent(t.dataset.id) + '/discourse/plugin/check', {}, document.getElementById('dp-secret'), 'Asking the plugin'); showToast('Plugin checked'); } catch (e) { showToast(e.message, 'error'); }
            loadDiscourse();
        },
        'discourse-plugin-unpair': async t => { if (!confirm('Disconnect the plugin? The stored secret is deleted; the plugin stays installed in the forum.')) return; await apiRequest('DELETE', '/sites/' + encodeURIComponent(t.dataset.id) + '/discourse/plugin'); showToast('Disconnected'); loadDiscourse(); },
        'discourse-check': async t => {
            const box = document.getElementById('discourse-panel');
            try { await runJob('/sites/' + encodeURIComponent(t.dataset.id) + '/discourse/check', {}, box, 'Reading the forum'); showToast('Forum read'); } catch (e) { showToast(e.message, 'error'); }
            loadDiscourse();
        },
        'discourse-disconnect': async t => { if (!confirm('Disconnect the forum? The stored key and everything read from it are deleted.')) return; await apiRequest('DELETE', '/sites/' + encodeURIComponent(t.dataset.id) + '/discourse'); showToast('Disconnected'); loadDiscourse(); },
        'media-scan': async () => {
            const box = document.getElementById('media-fill');
            try { const r = await runJob('/sites/' + encodeURIComponent(siteId) + '/media-scan', {}, box, 'Reading the media library'); showToast('Found ' + r.seen + ' images without alt text'); mediaFill.offset = 0; loadMediaFill(); }
            catch (e) { setContent(box, el('div', { class: 'alert alert-error', text: e.message })); }
        },
        'media-tick-good': () => { for (const c of document.querySelectorAll('#media-fill .media-pick')) c.checked = c.dataset.conf === 'good'; },
        'media-apply': async () => {
            const items = pickedMedia().filter(i => i.alt);
            if (!items.length) { showToast('Tick images that have alt text filled in', 'error'); return; }
            if (!confirm('Send the alt text of ' + items.length + ' image' + (items.length === 1 ? '' : 's') + ' to the site? Each change is logged and can be undone.')) return;
            const d = await apiRequest('POST', '/sites/' + encodeURIComponent(siteId) + '/media-missing/apply', { items });
            showToast(d.applied + ' updated on the site' + (d.failed.length ? '; ' + d.failed.length + ' refused: ' + d.failed[0].error : ''), d.failed.length && !d.applied ? 'error' : undefined); loadMediaFill(); loadMediaChanges();
        },
        'media-skip': async () => { const ids = pickedMedia().map(i => i.id); if (!ids.length) { showToast('Tick some images first', 'error'); return; } await apiRequest('POST', '/sites/' + encodeURIComponent(siteId) + '/media-missing/skip', { ids }); showToast('Left as they are'); loadMediaFill(); },
        'media-skip-none': async () => {
            if (!confirm('Leave every image that needs a person as it is? They will no longer be listed here (you can read the media library again to bring back any that still have no alt text).')) return;
            const d = await apiRequest('POST', '/sites/' + encodeURIComponent(siteId) + '/media-missing/skip', { confidence: 'none' }); showToast(d.skipped + ' left as they are'); mediaFill.offset = 0; loadMediaFill();
        },
        'media-page-next': () => { mediaFill.offset += mediaFill.limit; loadMediaFill(); },
        'media-page-prev': () => { mediaFill.offset = Math.max(0, mediaFill.offset - mediaFill.limit); loadMediaFill(); },
        'image-suggest': async t => {
            const row = t.closest('.img-result'), d = await apiRequest('GET', '/image-seo/suggest-alt?image_url=' + encodeURIComponent(t.dataset.src));
            row.querySelector('.image-alt').value = d.suggestion; showToast('Suggestion filled in. It comes from the file name, so please improve it.');
        },
        'image-save': async t => { await saveImageText(t.closest('.img-result'), t.dataset.id); showToast('Saved in Sitewright'); },
        'image-apply': async t => { await saveImageText(t.closest('.img-result'), t.dataset.id); await applyImages(Number(t.dataset.project), [Number(t.dataset.id)]); },
        'image-apply-all': async t => {
            const ids = [];
            for (const row of document.querySelectorAll('#image-results .img-result[data-image-row]')) {
                const b = row.querySelector('[data-action="image-save"]'); if (!b) continue;
                if (row.querySelector('.image-alt').value.trim() || row.querySelector('.image-title').value.trim()) { await saveImageText(row, b.dataset.id); ids.push(Number(b.dataset.id)); }
            }
            if (!ids.length) { showToast('Type some alt text first', 'error'); return; }
            await applyImages(Number(t.dataset.project), ids);
        },
        'media-undo': async t => { if (confirm('Put the previous text back on the site?')) { await apiRequest('POST', '/media-changes/' + encodeURIComponent(t.dataset.id) + '/undo', {}); showToast('The previous text is back on the site'); loadMediaChanges(); } },
        'import-find': async () => {
            const id = document.getElementById('import-account').value, box = document.getElementById('import-list');
            setContent(box, muted('Looking up the domains…'));
            try { renderImportPicker(box, await apiRequest('GET', '/dns-accounts/' + encodeURIComponent(id) + '/domains')); } catch (e) { setContent(box, el('div', { class: 'alert alert-error', text: e.message })); }
        },
        'import-all': () => { for (const c of document.querySelectorAll('#import-list .import-domain:not(:disabled)')) c.checked = true; },
        'import-none': () => { for (const c of document.querySelectorAll('#import-list .import-domain')) c.checked = false; },
        'import-run': async () => {
            const domains = [...document.querySelectorAll('#import-list .import-domain:checked')].map(c => c.value), box = document.getElementById('import-list');
            if (!domains.length) { showToast('Tick at least one domain', 'error'); return; }
            try { renderImportResult(box, await runJob('/sites/import', { domains }, box, 'Checking ' + domains.length + ' domains for a website')); loadSites(); loadSiteOptions(); } catch (e) { setContent(box, el('div', { class: 'alert alert-error', text: e.message })); }
        },
        'dns-test': async t => { const inp = t.parentElement.querySelector('.cert-test-domain'); const d = await apiRequest('POST', '/dns-accounts/' + encodeURIComponent(t.dataset.id) + '/test', { domain: inp ? inp.value.trim() : '' }); showToast(d.message, d.ok ? 'success' : 'error'); loadCertificates(); },
        'dns-delete': async t => { if (confirm('Delete this DNS account?')) { await apiRequest('DELETE', '/dns-accounts/' + encodeURIComponent(t.dataset.id)); showToast('DNS account deleted'); loadCertificates(); } },
        'cert-renew': async t => { await apiRequest('POST', '/certificates/' + encodeURIComponent(t.dataset.id) + '/renew', {}); showToast('Getting a new certificate now'); setTimeout(loadCertificates, 15000); loadCertificates(); },
        'cert-delete': async t => { if (confirm('Delete this certificate? Servers that already installed it keep it until it expires.')) { await apiRequest('DELETE', '/certificates/' + encodeURIComponent(t.dataset.id)); showToast('Certificate deleted'); loadCertificates(); } },
        'cert-target-delete': async t => { if (confirm('Remove this server? Its token stops working.')) { await apiRequest('DELETE', '/cert-targets/' + encodeURIComponent(t.dataset.id)); showToast('Server removed'); loadCertificates(); } },
        'cert-target-add': async t => {
            const row = t.closest('.cert-target-add'), q = r => row.querySelector('[data-role="' + r + '"]');
            const d = await apiRequest('POST', '/certificates/' + encodeURIComponent(t.dataset.id) + '/targets', { name: q('name').value.trim(), allow_cidrs: q('cidrs').value.trim() });
            const box = document.getElementById('cert-secret');
            setContent(box, el('div', { class: 'alert alert-error', text: 'Copy this now. The token is not shown again.' }),
                el('p', { class: 'text-muted', text: 'On the server: copy deploy/sw-cert-pull from the Sitewright install to /usr/local/sbin/ (mode 755); save the text below as /etc/sitewright-cert/<name>.conf (mode 600, owner root); run "sudo sw-cert-pull /etc/sitewright-cert/<name>.conf"; then run it from a timer (deploy/sw-cert-pull@.timer). Finally point the web server at DEST/fullchain.pem and DEST/privkey.pem. Existing certificates (for example certbot\'s) are not touched.' }),
                copyBox(d.config, 'Configuration'));
            box.classList.remove('hidden'); loadCertificates();
        },
        'delete-404': async t => { if (confirm('Delete this log entry?')) { await apiRequest('DELETE', '/404-monitor/' + encodeURIComponent(t.dataset.id)); showToast('Entry deleted'); load404(); } },
        'clear-404': async () => { if (confirm(siteId > 0 ? 'Clear all 404 entries of the selected site? This cannot be undone.' : 'Clear ALL 404 log entries of ALL sites? This cannot be undone.')) { await apiRequest('POST', '/404-monitor/clear', { confirm: true, project_id: siteId }); showToast('Log cleared'); load404(); } },
        'refresh-404': async () => {   // for an administrator with a hosted site chosen, Refresh also asks the host's access log for missing pages (they land in this log)
            const note = document.getElementById('404-host-note');
            if (siteId > 0 && isAdmin()) { if (note) note.textContent = 'Asking the host for missing pages…'; try { const r = await apiRequest('POST', '/sites/' + encodeURIComponent(siteId) + '/hosting/facts/logs', {}); const d = r.data || {}; if (note) note.textContent = d.found === false ? (d.note || 'The host has no access log for this site.') : 'From the host (' + (d.month || '') + '): ' + (d.to_404_log || 0) + ' missing pages added or updated.'; } catch (e) { if (note) note.textContent = 'Host: ' + e.message; } }
            else if (note) note.textContent = '';
            load404();
        },
        'delete-redirection': async t => { if (confirm('Delete this rule?')) { await apiRequest('DELETE', '/redirections/' + encodeURIComponent(t.dataset.id)); showToast('Rule deleted'); loadRedirections(); } },
        'edit-location': t => { const l = locationsById[t.dataset.id]; if (l) editLocation(l); },
        'loc-cancel': () => { const f = document.getElementById('location-form'); resetLocationForm(f); f.classList.add('hidden'); },
        'location-schema': async t => {
            const d = await apiRequest('GET', '/local-seo/locations/' + encodeURIComponent(t.dataset.id) + '/schema');
            const box = document.getElementById('loc-schema');
            box.textContent = '<script type="application/ld+json">\n' + JSON.stringify(d.schema || d, null, 2) + '\n<\/script>';
            box.classList.remove('hidden');
        },
        'delete-location': async t => { if (confirm('Delete this location?')) { await apiRequest('DELETE', '/local-seo/locations/' + encodeURIComponent(t.dataset.id)); showToast('Location deleted'); loadLocations(); } },
        'site-profile': t => { openProfile(t.dataset.id); const b = document.getElementById('site-profile'); if (b && b.scrollIntoView) b.scrollIntoView({ block: 'nearest' }); },
        'profile-use': t => profileChoice(t, 'use'),
        'profile-skip': t => profileChoice(t, 'skip'),
        'profile-reset': t => profileChoice(t, 'reset'),
        'profile-type': t => { const e = t.closest('tr').querySelector('.profile-edit'); e.classList.toggle('hidden'); if (!e.classList.contains('hidden')) e.querySelector('input').focus(); },
        'profile-save': t => profileChoice(t, 'manual', t.closest('.profile-edit').querySelector('input').value),
        'profile-refresh': async t => { await apiRequest('POST', '/sites/' + encodeURIComponent(t.dataset.id) + '/profile/refresh', {}); showToast('Reading the site'); await new Promise(r => setTimeout(r, 3000)); openProfile(t.dataset.id); loadSiteOptions(); },
        'profile-watch': async t => { const s = siteList.find(x => x.id === Number(t.dataset.id)); await apiRequest('POST', '/watch', { url: s.base_url, label: s.name + ' home page', project_id: s.id }); showToast('Added to the watchlist'); },
        'profile-audit': async t => { await apiRequest('POST', '/site-audits', { project_id: Number(t.dataset.id) }); showToast('Audit started: see Site audit'); },
        'loc-prefill': () => {
            const site = siteList.find(s => s.id === siteId), p = (site && site.profile) || {}, form = document.getElementById('location-form');
            if (!site) { showToast('Choose a site in the header first', 'error'); return; }
            const map = { name: p.business_name, phone: p.phone, address: p.street, city: p.city, state: p.region, postal_code: p.postal_code, country: p.country, website: site.base_url };
            let n = 0; for (const [f, v] of Object.entries(map)) { if (v && form.elements[f].value.trim() === '') { form.elements[f].value = v; n++; } }
            showToast(p.business_name || p.phone || p.street ? 'Filled ' + n + ' empty field(s) from ' + site.name : 'No business details are chosen for ' + site.name + ' yet: open its setup guide on the Sites page');
        },
        'site-sync': async t => { const d = await apiRequest('POST', '/sites/' + encodeURIComponent(t.dataset.id) + '/sync', {}); showToast('Sync started'); await new Promise(r => setTimeout(r, 2500)); loadSites(); return d; },
        'site-enable-plugin': async t => { if (confirm('Start using the Sitewright plugin on this site? You will get a secret to put into the plugin (shown once).')) { const d = await apiRequest('POST', '/sites/' + encodeURIComponent(t.dataset.id) + '/enable-plugin', {}); const box = document.getElementById('site-secret'); setContent(box, el('div', { class: 'alert alert-error', text: 'Secret (shown once): install the plugin on the site (download it above), put this secret into it under Settings, Sitewright, then tick what to share.' }), copyBox(d.secret, 'Plugin secret')); box.classList.remove('hidden'); loadSites(); } },
        'site-rotate': async t => { if (confirm('Create a new secret? Syncing stops until the plugin has it.')) { const d = await apiRequest('POST', '/sites/' + encodeURIComponent(t.dataset.id) + '/rotate-secret', {}); const box = document.getElementById('site-secret'); setContent(box, el('div', { class: 'alert alert-error', text: 'New secret (shown once): put it into the plugin.' }), copyBox(d.secret, 'Plugin secret')); box.classList.remove('hidden'); loadSites(); } },
        'redirect-accept': async t => {
            await apiRequest('POST', '/redirections', { source_url: t.dataset.uri, target_url: t.dataset.target, redirect_type: '301', project_id: Number(t.dataset.project) || 0 });
            showToast('Redirect created: ' + t.dataset.uri + ' → ' + t.dataset.target); load404();
        },
        'audit-fix': async t => {
            const row = t.closest('.fix-row'), msg = row.querySelector('.fix-msg'), isHsts = t.dataset.confirm === '1';
            if (isHsts && !confirm('Browsers will then insist on https for this site for a year. Only do this if the whole site works over https and the certificate renews itself.')) return;
            t.disabled = true; setContent(msg, null);
            try {
                const params = { code: t.dataset.code };   // redirects: the server picks the findings that have no rule yet
                if (isHsts) { params.hsts = true; params.confirm_hsts = true; }
                const r = await apiRequest('POST', '/site-audits/' + encodeURIComponent(t.dataset.audit) + '/fix', { action: t.dataset.fix, params });
                if (r.remaining > 0) { t.disabled = false; setContent(msg, el('span', { text: r.message || 'Done.' })); }   // more findings left: the next press does the next ones
                else setContent(msg, el('span', { text: (r.message || 'Done.') + ' Run the audit again to confirm.' }));   // stays disabled: pressing twice would only repeat it
            } catch (err) {
                t.disabled = false;
                setContent(msg, el('div', { class: 'alert alert-error', attrs: { role: 'alert' }, text: err.message }));
            }
        },
        'alerts-pause': async t => { const site = document.getElementById('alerts-pause-site'); await apiRequest('POST', '/alerts/mute', { project_id: Number(site && site.value) || 0, hours: Number(t.dataset.hours) }); showToast('Alerts paused'); loadAlerts(); },
        'alerts-resume': async t => { await apiRequest('DELETE', '/alerts/mute/' + encodeURIComponent(t.dataset.id)); showToast('Alerts resumed'); loadAlerts(); },
        'alerts-preset': async t => { if (confirm((t.dataset.name === 'calm' ? 'Apply the Calm preset?' : 'Go back to sending every alert immediately?') + ' This replaces your alert event lists, channels, limits and quiet hours.')) { const d = await apiRequest('POST', '/alerts/preset', { name: t.dataset.name }); showToast('Preset applied (' + d.changed.length + ' settings changed)'); loadAlerts(); } },
        'device-forget': async t => { await apiRequest('DELETE', '/auth/devices/' + encodeURIComponent(t.dataset.id)); showToast('Device forgotten'); loadDevices(); },
        'devices-forget-all': async () => { if (confirm('Forget every remembered browser, including this one? You will sign in again once your current session ends.')) { await apiRequest('DELETE', '/auth/devices'); showToast('All devices forgotten'); loadDevices(); } },
        'print-report': t => {
            const pt = document.getElementById('print-title');
            if (pt) pt.textContent = (t.dataset.title || 'Report') + ' – ' + new Date().toISOString().slice(0, 10);
            window.print();
        },
        'psi-run': async t => {
            const box = document.getElementById('psi-result');
            await runJob('/pagespeed/run', { url: t.dataset.url, project_id: siteId }, box, 'Measuring with Google PageSpeed Insights (up to a minute)');
            const d = await apiRequest('GET', '/pagespeed?limit=1&url=' + encodeURIComponent(t.dataset.url));
            renderPageSpeed(box, d.runs[0] || { status: 'error', error: 'No result was stored.' });
        },
        'watch-psi': async t => { await apiRequest('PATCH', '/watch/' + encodeURIComponent(t.dataset.id), { pagespeed: t.dataset.on !== '1' }); loadWatchlist(); },
        'watch-add': async t => { const w = watchTarget(t.dataset.url, siteList, siteId); if (w.ask && !confirm(w.ask)) return; await apiRequest('POST', '/watch', { url: t.dataset.url, project_id: w.project }); showToast('Added to the watchlist' + w.note); },
        'watch-run': async t => { await apiRequest('POST', '/watch/' + encodeURIComponent(t.dataset.id) + '/run', {}); showToast('Check queued'); setTimeout(loadWatchlist, 6000); },
        'watch-toggle': async t => { await apiRequest('PATCH', '/watch/' + encodeURIComponent(t.dataset.id), { enabled: t.dataset.enabled !== '1' }); loadWatchlist(); },
        'delete-watch': async t => { if (confirm('Remove this page from the watchlist? Its check history is deleted too.')) { await apiRequest('DELETE', '/watch/' + encodeURIComponent(t.dataset.id)); showToast('Removed'); loadWatchlist(); } },
        'watch-history': async t => {
            const box = document.getElementById('watch-history');
            setContent(box, muted('Loading…'));
            const d = await apiRequest('GET', '/watch/' + encodeURIComponent(t.dataset.id) + '/history');
            const tmp = el('div'); renderWatchHistory(tmp, d, t.dataset.id);
            setContent(box, el('h4', { text: 'Check history' }), tmp); syncExportLinks();
        },
        'audit-view': async t => {
            const box = document.getElementById('audit-report');
            setContent(box, muted('Loading…'));
            const id = encodeURIComponent(t.dataset.id);
            const [d, pages] = await Promise.all([apiRequest('GET', '/site-audits/' + id), apiRequest('GET', '/site-audits/' + id + '/pages?limit=20')]);
            const rep = el('div'), worst = el('div'); renderSiteAuditReport(rep, d, canEdit()); renderSiteAuditPages(worst, pages);
            viewedAudit = Number(t.dataset.id); loadSiteAudits();   // marks the audit being viewed in the history
            setContent(box, el('h4', { text: 'Report for ' + (d.audit.site || d.audit.base_url) + ', ' + d.audit.created_at + ' UTC' }), rep, el('div', { attrs: { id: 'audit-issue-list' } }));
            setContent(document.getElementById('audit-pages'), worst); document.getElementById('audit-pages-card').classList.remove('hidden'); syncExportLinks();
        },
        'audit-issues': async t => {
            const box = document.getElementById('audit-issue-list');
            setContent(box, muted('Loading…'));
            const d = await apiRequest('GET', '/site-audits/' + encodeURIComponent(t.dataset.id) + '/issues?code=' + encodeURIComponent(t.dataset.code) + '&limit=200');
            const tmp = el('div'); renderSiteAuditIssues(tmp, d); setContent(box, tmp);
            box.scrollIntoView && box.scrollIntoView({ block: 'nearest' });
        },
        'delete-audit': async t => { if (confirm('Delete this audit and its results?')) { await apiRequest('DELETE', '/site-audits/' + encodeURIComponent(t.dataset.id)); showToast('Audit deleted');  viewedAudit = null; setContent(document.getElementById('audit-report'), null); loadSiteAudits(); } },
        'site-history': t => { const s = siteCache.sites.find(x => String(x.id) === t.dataset.id); remoteState.audit = Object.assign(remoteState.audit || { sort: 'id', dir: 'desc', page: 1, shown: 0, total: 0 }, { q: s ? s.name : '' }); if (remoteState.audit.bar) { remoteState.audit.bar.remove(); remoteState.audit.bar = null; } switchView('audit', true); },
        'site-alias': async t => { const on = t.textContent.trim() === 'Mark as alias'; if (on && !confirm('Mark this site as an alias? Sitewright stops checking it (health, certificate, audits, Cloudflare, plugin) and only watches its domain expiry.')) return; try { await apiRequest('POST', '/sites/' + encodeURIComponent(t.dataset.id) + '/alias', { alias: on }); showToast(on ? 'Marked as an alias' : 'Back to a normal site'); healthState.data = null; loadSites(); } catch (e) { showToast(e.message, 'error'); } },
        'delete-site': async t => { if (confirm('Remove this site from Sitewright? Its rules and 404 entries are kept.')) { await apiRequest('DELETE', '/sites/' + encodeURIComponent(t.dataset.id)); showToast('Site removed'); loadSites(); loadSiteOptions(); } },
        'gsc-connect': async t => { const id = Number(t.dataset.id) || 0; const d = await apiRequest('POST', '/gsc/connect', id ? { account_id: id } : {}); window.location.assign(d.url); },
        'gsc-service': async () => {   // the key file is read in the browser and sent once; it is never displayed
            const inp = document.createElement('input'); inp.type = 'file'; inp.accept = '.json,application/json';
            inp.addEventListener('change', async () => {
                const f = inp.files && inp.files[0]; if (!f) return;
                if (f.size > 8192) { showToast('That file is too large to be a service account key.', 'error'); return; }
                try { await apiRequest('POST', '/gsc/service-account', { key: await f.text() }); showToast('Service account saved. Now add its email as a user of your properties.'); await loadGsc(); }
                catch (e) { showToast(e.message || 'Could not add that key', 'error'); }
            });
            inp.click();
        },
        'gsc-link-save': async t => {
            const v = document.getElementById('gsc-link-' + t.dataset.id).value, [acc, ...rest] = v.split('|');
            try { await apiRequest('POST', '/gsc/link', { site_id: Number(t.dataset.id), account_id: v ? Number(acc) : 0, property_url: v ? rest.join('|') : '' }); showToast(v ? 'Linked. Importing now: refresh in a minute.' : 'Link removed'); } catch (e) { showToast(e.message, 'error'); }
            loadGsc(); setTimeout(loadAnalytics, 20000);
        },
        'ga-link-save': async t => {
            const v = document.getElementById('ga-link-' + t.dataset.id).value, [acc, ...rest] = v.split('|');
            try { await apiRequest('POST', '/ga/link', { site_id: Number(t.dataset.id), account_id: v ? Number(acc) : 0, property_id: v ? rest.join('|') : '' }); showToast(v ? 'Linked. Reading now: refresh in a minute.' : 'Link removed'); } catch (e) { showToast(e.message, 'error'); }
            loadGaLinks(); loadGa(); setTimeout(() => { loadGa(); loadGaLinks(); }, 15000);
        },
        'ga-sync': async t => { try { await apiRequest('POST', '/ga/' + encodeURIComponent(t.dataset.id) + '/sync', {}); showToast('Reading now: refresh in a minute'); } catch (e) { showToast(e.message, 'error'); } setTimeout(loadGa, 15000); },
        'gsc-rename': async t => { const cur = (t.closest('.list-item')?.querySelector('strong')?.textContent) || ''; const v = window.prompt('A name you will recognise for this Google account', cur); if (v && v.trim()) { await apiRequest('POST', '/gsc/' + encodeURIComponent(t.dataset.id) + '/rename', { label: v.trim() }); showToast('Renamed', 'success'); loadGsc(); } },
        'gsc-merge': async t => { const into = Number(t.dataset.into) || 0; if (confirm('Merge these two? They are the same Google account.')) { await apiRequest('POST', '/gsc/' + encodeURIComponent(t.dataset.id) + '/merge', { into }); showToast('Merged', 'success'); loadGsc(); } },
        'gsc-sync': async t => { await apiRequest('POST', '/gsc/' + encodeURIComponent(t.dataset.id) + '/sync', {}); showToast('Sync started; refresh in a minute'); },
        'gsc-disconnect': async t => { if (confirm('Remove this Google account? Its site links are removed too. Keyword data already imported is kept.')) { await apiRequest('DELETE', '/gsc/' + encodeURIComponent(t.dataset.id)); showToast('Disconnected'); loadGsc(); } },
        'settings-group': t => { settingsState.group = t.dataset.id; settingsState.q = ''; document.getElementById('settings-search').value = ''; drawSettings(); },
        'settings-replace-secret': t => { settingsState.replacing[t.dataset.key] = true; drawSettings(); const c = document.getElementById(settingId(t.dataset.key)); if (c) c.focus(); },
        'settings-reset': async t => { if (confirm('Reset this setting? It falls back to the config file or built-in default.')) { const d = await apiRequest('DELETE', '/settings/' + encodeURIComponent(t.dataset.key)); delete settingsState.edits[t.dataset.key]; showToast('Reset to the ' + d.fallback); await loadSettings(); } },
        'settings-promote': async t => { await apiRequest('POST', '/settings/' + encodeURIComponent(t.dataset.key) + '/promote', {}); showToast('Moved to encrypted storage'); await loadSettings(); },
        'settings-test': async t => { settingsState.testResult[t.dataset.name] = 'Sending…'; drawSettings(); const d = await apiRequest('POST', '/settings/test/' + encodeURIComponent(t.dataset.name), {}); settingsState.testResult[t.dataset.name] = (d.ok ? 'Worked: ' : 'Failed: ') + d.message; drawSettings(); },
        'settings-discard': () => { settingsState.edits = {}; settingsState.replacing = {}; settingsState.errors = {}; drawSettings(); },
        'settings-review': () => openSettingsDialog(),
        'settings-save': async () => { const { changes } = diffSettings(settingsData, settingsState.edits); if (changes.some(c => c.effects.length)) openSettingsDialog(); else await saveSettings(false); },
        'settings-confirm': async () => { await saveSettings(true); },
        'settings-dialog-cancel': () => closeSettingsDialog(),
        'delete-user': async t => { if (confirm('Delete this user permanently?')) { await apiRequest('DELETE', '/users/' + encodeURIComponent(t.dataset.id)); showToast('User deleted'); loadUsers(); } },
        'user-toggle': async t => { const disabling = t.textContent === 'Disable'; if (!disabling || confirm('Disable this account? Their sessions end immediately.')) { await apiRequest('PATCH', '/users/' + encodeURIComponent(t.dataset.id), { disabled: disabling }); showToast(disabling ? 'Disabled' : 'Enabled'); loadUsers(); } },
        'user-reset-mfa': async t => { if (confirm('Remove two-step verification from this account?')) { await apiRequest('POST', '/users/' + encodeURIComponent(t.dataset.id) + '/reset-mfa', {}); showToast('Two-step verification removed'); loadUsers(); } },
        'user-send-reset': async t => { await apiRequest('POST', '/users/' + encodeURIComponent(t.dataset.id) + '/send-reset', {}); showToast('Reset e-mail queued'); },
        'audit-refresh': () => loadAudit(false),
        'audit-more': () => loadAudit(true),
        '404-more': () => load404(true),
        'toggle-form': t => document.getElementById(t.dataset.target).classList.toggle('hidden'),
        'copy': async () => { try { await navigator.clipboard.writeText(lastGenerated); showToast('Copied to clipboard'); } catch (e) { showToast('Copy failed', 'error'); } },
        'logout': async () => { try { await apiRequest('POST', '/auth/logout', {}); } finally { window.location.reload(); } },
    };

    exported.clickActions = clickActions;   // reachable by tests
    document.addEventListener('click', async e => {
        const nav = e.target.closest('.nav-item, .subnav-item');
        if (nav) { e.preventDefault(); switchView(nav.dataset.view, true); return; }
        const pickSite = e.target.closest('[data-pick-site]');
        if (pickSite) { setSite(pickSite.dataset.pickSite, true); return; }
        const go = e.target.closest('[data-goto]');
        if (go) { switchView(go.dataset.goto, true); return; }
        const t = e.target.closest('[data-action]');
        if (!t || !clickActions[t.dataset.action]) return;
        try { await withPending(null, () => clickActions[t.dataset.action](t)); } catch (err) { showToast(err.message, 'error'); }
    });

    const gscResult = new URLSearchParams(window.location.search).get('gsc');
    if (gscResult) { showToast(gscResult === 'connected' ? 'Google account saved. Choose a property next.' : 'Could not connect Google Search Console. Try again.', gscResult === 'connected' ? 'success' : 'error'); history.replaceState({}, '', window.location.pathname); const g = document.getElementById('conn-google'); if (g) g.open = true; }
    loadSiteOptions();
    window.addEventListener('popstate', () => switchView(viewFromLocation(), false));
    switchView(viewFromLocation(), false);
})();
