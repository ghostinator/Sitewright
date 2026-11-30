<?php
declare(strict_types=1);

use Sitewright\Core\Remedies;
use Sitewright\Core\SiteAudit;

$ctx = fn (array $o = []) => $o + ['platform' => null, 'seo_plugin' => null, 'connected' => true, 'features' => [], 'role' => 'editor'];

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
    $f = Remedies::for('redirected_link', $ctx(['role' => 'viewer']))['fix'];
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
