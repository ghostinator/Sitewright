<?php
declare(strict_types=1);

use Sitewright\Core\Config;
use Sitewright\Core\Remedies;
use Sitewright\Core\SiteAudit;

$ctx = fn (array $o = []) => $o + ['platform' => null, 'seo_plugin' => null, 'connected' => true, 'features' => [], 'role' => 'editor', 'plugin_version' => '1.5.0'];

test('every SiteAudit::CATALOG code has a Remedies entry with a non-empty generic step list', function () {
    foreach (array_keys(SiteAudit::CATALOG) as $code) {
        ok(isset(Remedies::CATALOG[$code]), "$code has a remedy");
        ok(count(Remedies::CATALOG[$code]['steps']['generic'] ?? []) > 0, "$code has generic steps");
    }
    foreach (array_keys(Remedies::CATALOG) as $code) { ok(isset(SiteAudit::CATALOG[$code]), "$code is a real audit code"); }
});
test('Remedies::for picks the most specific steps and falls back to generic', function () use ($ctx) {
    $g = Remedies::CATALOG['missing_description']['steps'];
    eq($g['rank_math'], Remedies::for('missing_description', $ctx(['seo_plugin' => 'rank_math']))['steps']);
    eq($g['yoast'], Remedies::for('missing_description', $ctx(['seo_plugin' => 'yoast']))['steps']);
    eq($g['wordpress'], Remedies::for('missing_description', $ctx(['platform' => 'WordPress', 'seo_plugin' => 'none']))['steps']);
    eq($g['generic'], Remedies::for('missing_description', $ctx(['platform' => 'Shopify']))['steps']);
    eq(Remedies::CATALOG['thin_content']['steps']['generic'], Remedies::for('thin_content', $ctx(['seo_plugin' => 'rank_math']))['steps'], 'no variant for this code');
    eq(null, Remedies::for('thin_content', $ctx())['fix']);
});
test('fix availability: connected editor ok; viewer or not connected gets a reason', function () use ($ctx) {
    $f = Remedies::for('broken_link', $ctx())['fix'];
    eq(['redirect', true, null], [$f['action'], $f['available'], $f['why_not']]);
    $f = Remedies::for('redirect_chain', $ctx(['role' => 'viewer']))['fix'];
    ok(!$f['available'] && $f['why_not'] !== '');
    $f = Remedies::for('broken_link', $ctx(['connected' => false]))['fix'];
    ok(!$f['available'] && $f['why_not'] !== '');
    ok(Remedies::for('broken_link', $ctx(['role' => 'admin']))['fix']['available']);
});
test('consent-gated and plugin-only fixes (synthetic entries)', function () use ($ctx) {
    Remedies::$extra = [
        'x_gated' => ['steps' => ['generic' => ['s']], 'fix' => ['action' => 'a', 'label' => 'L', 'needs' => 'site_fixes']],
        'x_none' => ['steps' => ['generic' => ['s']], 'fix' => ['action' => 'a', 'label' => 'L', 'needs' => 'site_fixes'], 'only_seo_plugin' => 'none'],
    ];
    try {
        $f = Remedies::for('x_gated', $ctx())['fix'];
        ok(!$f['available'] && str_contains((string)$f['why_not'], 'Site fixes'));
        ok(Remedies::for('x_gated', $ctx(['features' => ['site_fixes' => true]]))['fix']['available']);
        eq(null, Remedies::for('x_none', $ctx(['seo_plugin' => 'yoast']))['fix']);
        eq(null, Remedies::for('x_none', $ctx(['seo_plugin' => null]))['fix']);
        ok(Remedies::for('x_none', $ctx(['seo_plugin' => 'none', 'features' => ['site_fixes' => true]]))['fix']['available']);
        eq(['steps' => [], 'fix' => null], Remedies::for('nope', $ctx()));
    } finally { Remedies::$extra = []; }
});

test('length steps take their numbers from the settings at render time and name Sitewright Settings, SEO scoring', function () use ($ctx) {
    $d = implode(' ', Remedies::for('description_length', $ctx())['steps']); ok(str_contains($d, 'between 120 and 160') && str_contains($d, 'Sitewright Settings, SEO scoring'), $d);
    $t = implode(' ', Remedies::for('title_length', $ctx())['steps']); ok(str_contains($t, 'between 30 and 60'), $t);
    $old = Config::get('seo.meta_min'); Config::set('seo.meta_min', 100);
    try { ok(str_contains(implode(' ', Remedies::for('description_length', $ctx())['steps']), 'between 100 and 160')); } finally { Config::set('seo.meta_min', $old); }
    foreach (['title_length', 'description_length'] as $c) { ok(!str_contains(json_encode(SiteAudit::CATALOG[$c]), 'under Settings'), $c); }
});
test('step wording: title-tag theme support, block-theme navigation, current Yoast fields; the steps key is whitelisted', function () use ($ctx) {
    ok(str_contains(implode(' ', Remedies::CATALOG['missing_title']['steps']['wordpress']), "add_theme_support('title-tag')"));
    $all = json_encode(Remedies::CATALOG, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    ok(!str_contains($all, 'Edit snippet') && !str_contains($all, 'Google preview'));
    ok(substr_count($all, 'Appearance, Menus') === substr_count($all, 'Appearance, Editor, Navigation'), 'every classic menu step names the block-theme place too');
    foreach (['missing_title', 'missing_description'] as $c) { ok(str_contains(implode(' ', Remedies::CATALOG[$c]['steps']['yoast']), 'SEO tab'), $c); }
    $g = Remedies::CATALOG['missing_description']['steps'];
    eq(Remedies::for('missing_description', $ctx(['seo_plugin' => 'wordpress', 'platform' => 'Shopify']))['steps'], $g['generic'], 'a plugin string is not a steps key');
    eq(Remedies::for('missing_description', $ctx(['seo_plugin' => 'generic', 'platform' => 'WordPress']))['steps'], $g['wordpress']);
    eq(Remedies::for('missing_description', $ctx(['seo_plugin' => 'aioseo', 'platform' => 'WordPress']))['steps'], $g['wordpress']);
});
test('header fixes say exactly which header they add; fixes that could never clear their finding are gone or moved', function () use ($ctx) {
    $ok = $ctx(['features' => ['site_fixes' => true]]);
    foreach (['hdr_hsts' => 'Add the Strict-Transport-Security (HSTS) header', 'hdr_nosniff' => 'Add the X-Content-Type-Options header', 'hdr_frame' => 'Add the X-Frame-Options header', 'hdr_referrer' => 'Add the Referrer-Policy header'] as $c => $label) {
        eq(Remedies::for($c, $ok)['fix']['label'], $label, $c);
    }
    eq(Remedies::for('redirected_link', $ok)['fix'], null); ok(count(Remedies::for('redirected_link', $ok)['steps']) > 0);
    eq(Remedies::for('robots_blocks_all', $ok)['fix'], null);
    $w = implode(' ', Remedies::CATALOG['robots_blocks_all']['steps']['wordpress']);
    ok(str_contains($w, '/robots.txt') && str_contains($w, 'robots.txt file') && !str_starts_with($w, 'Go to Settings, Reading'), $w);
    $f = Remedies::for('noindex', $ok + ['platform' => 'WordPress'])['fix'];
    eq([$f['action'], $f['label'], $f['available']], ['plugin_search_visibility', 'Allow search engines on this site', true]);
    eq(Remedies::for('noindex', $ctx(['platform' => 'Shopify', 'features' => ['site_fixes' => true]]))['fix'], null, 'WordPress only');
    ok(str_contains(Remedies::CATALOG['noindex']['steps']['wordpress'][0], 'Discourage search engines'));
});
test('a site whose plugin is older than 1.5.0 (or unknown) is told to update it, not to tick a box it does not have', function () use ($ctx) {
    $why = 'Update the Sitewright plugin on this site to version 1.5.0 or newer to use this fix.';
    foreach (['1.4.3', '', null] as $v) {
        $f = Remedies::for('hdr_nosniff', $ctx(['plugin_version' => $v, 'features' => []]))['fix'];
        eq([$f['available'], $f['why_not']], [false, $why], var_export($v, true));
    }
    ok(Remedies::for('hdr_nosniff', $ctx(['plugin_version' => '1.5.1', 'features' => ['site_fixes' => true]]))['fix']['available']);
    ok(Remedies::for('broken_link', $ctx(['plugin_version' => '1.4.0']))['fix']['available'], 'redirect rules work with any plugin version');
});
