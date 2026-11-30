<?php
declare(strict_types=1);

use Sitewright\Core\AuditChecks;
use Sitewright\Core\Html;
use Sitewright\Core\SeoAnalyzer;

/** codes (and details) AuditChecks::page reports for a body/head, no network */
$pc = function (string $body, string $head = '', string $url = 'https://ex.com/p/', ?int $bytes = null, array $headers = []): array {
    [, $h, $b] = html($body, $head); $h += $headers;
    $res = ['final_url' => $url, 'status' => 200, 'headers' => array_change_key_case($h), 'body' => $b, 'bytes' => $bytes ?? strlen($b), 'elapsed_ms' => 50, 'redirects' => [], 'content_type' => 'text/html'];
    $a = SeoAnalyzer::analyseHtml($res);
    $out = [];
    foreach (AuditChecks::page($a, $res, Html::load($b)) as [$c, $d]) { $out[$c] = $d; }
    return $out;
};
const SCORE_FIXTURE = 40;
$img = fn (int $n, string $extra = '') => str_repeat('<img src="/a.jpg" width="10" height="10" alt="x"' . $extra . '>', $n);

test('heading_skip names the jump', function () use ($pc) {
    eq('H2 then H4', $pc('<h1>a</h1><h2>b</h2><h4>c</h4>')['heading_skip'] ?? null);
    ok(!isset($pc('<h1>a</h1><h2>b</h2><h3>c</h3><h2>d</h2>')['heading_skip']));
});
test('social_tags_missing lists what is absent', function () use ($pc) {
    $d = $pc('<p>x</p>', '<meta property="og:title" content="t"><meta property="og:description" content="d"><meta name="twitter:card" content="summary">')['social_tags_missing'] ?? '';
    ok(str_contains($d, 'og:image') && !str_contains($d, 'og:title'));
    ok(!isset($pc('<p>x</p>', '<meta property="og:title" content="t"><meta property="og:description" content="d"><meta property="og:image" content="i"><meta name="twitter:card" content="summary">')['social_tags_missing']));
});
test('mixed_content only on https pages and names the URL', function () use ($pc) {
    ok(str_contains($pc('<img src="http://x/a.jpg" width="1" height="1">')['mixed_content'] ?? '', 'http://x/a.jpg'));
    ok(!isset($pc('<img src="http://x/a.jpg">', '', 'http://ex.com/p/')['mixed_content']));
    ok(!isset($pc('<a href="http://x/">l</a><img src="https://x/a.jpg">')['mixed_content']));
});
test('mixed_content is not raised when the response CSP upgrades insecure requests (the browser fixes it), in any header position', function () use ($pc) {
    ok(!isset($pc('<img src="http://x/a.jpg" width="1" height="1">', '', 'https://ex.com/p/', null, ['Content-Security-Policy' => 'upgrade-insecure-requests'])['mixed_content']));
    ok(!isset($pc('<img src="http://x/a.jpg" width="1" height="1">', '', 'https://ex.com/p/', null, ['Content-Security-Policy' => "default-src 'self', Upgrade-Insecure-Requests"])['mixed_content']));
    ok(isset($pc('<img src="http://x/a.jpg" width="1" height="1">', '', 'https://ex.com/p/', null, ['Content-Security-Policy' => "default-src 'self'"])['mixed_content']));
});
test('canonical_multiple and canonical_offsite', function () use ($pc) {
    $r = $pc('<p>x</p>', '<link rel="canonical" href="https://ex.com/a"><link rel="canonical" href="https://ex.com/b">');
    ok(isset($r['canonical_multiple']) && !isset($r['canonical_offsite']));
    ok(isset($pc('<p>x</p>', '<link rel="canonical" href="https://other.com/p/">')['canonical_offsite']));
    ok(!isset($pc('<p>x</p>', '<link rel="canonical" href="https://www.ex.com/p/">')['canonical_offsite']));
    ok(!isset($pc('<p>x</p>', '<link rel="canonical" href="/p/">')['canonical_offsite']));
});
test('image dimensions and lazy loading', function () use ($pc, $img) {
    ok(str_contains($pc('<img src="/a.jpg" alt="x"><img src="/b.jpg" width="5" height="5" alt="y">')['image_no_dimensions'] ?? '', '1 of 2'));
    ok(isset($pc($img(8))['image_not_lazy']));
    ok(!isset($pc($img(3))['image_not_lazy']));
    ok(!isset($pc($img(8, ' loading="lazy"'))['image_not_lazy']));
    ok(!isset($pc($img(2) . $img(5, ' loading="lazy"'))['image_not_lazy']));
});
test('page_heavy above audit.html_max_kb', function () use ($pc) {
    ok(isset($pc('<p>x</p>', '', 'https://ex.com/p/', 600 * 1024)['page_heavy']));
    ok(!isset($pc('<p>x</p>', '', 'https://ex.com/p/', 100 * 1024)['page_heavy']));
});
test('structured data: broken JSON counted, never throws; required fields', function () use ($pc) {
    $ld = fn (string $j) => '<script type="application/ld+json">' . $j . '</script>';
    $r = $pc('<p>x</p>', $ld('{"@type": "Product", ') . $ld('{bad'));
    ok(str_contains($r['schema_invalid'] ?? '', '2'));
    $r = $pc('<p>x</p>', $ld('{"@context":"https://schema.org","@type":"Product","name":"n"}'));
    ok(str_contains($r['schema_missing_fields'] ?? '', 'offers') && !isset($r['schema_invalid']));
    ok(!isset($pc('<p>x</p>', $ld('{"@type":"Product","name":"n","aggregateRating":{"@type":"AggregateRating"}}'))['schema_missing_fields']));
    $g = $ld('{"@context":"https://schema.org","@graph":[{"@type":["Organization","LocalBusiness"],"name":"A","address":"1 Main St"},{"@type":"WebSite","name":"w"}]}');
    $r = $pc('<p>x</p>', $g);
    ok(!isset($r['schema_missing_fields']) && !isset($r['schema_invalid']));
    ok(str_contains($pc('<p>x</p>', $ld('{"@type":"Article","headline":"h"}'))['schema_missing_fields'] ?? '', 'datePublished'));
});
test('hreflang: bad code, no self, no x-default, none when absent', function () use ($pc) {
    $l = fn (string $lang, string $href) => '<link rel="alternate" hreflang="' . $lang . '" href="' . $href . '">';
    $r = $pc('<p>x</p>', $l('en-XX-bad', 'https://ex.com/p/') . $l('fr', 'https://ex.com/fr/'));
    ok(isset($r['hreflang_bad_code']) && isset($r['hreflang_no_x_default']) && !isset($r['hreflang_no_self']));
    $r = $pc('<p>x</p>', $l('fr', 'https://ex.com/fr/') . $l('de', 'https://ex.com/de/') . $l('x-default', 'https://ex.com/'));
    ok(isset($r['hreflang_no_self']) && !isset($r['hreflang_bad_code']) && !isset($r['hreflang_no_x_default']));
    $r = $pc('<p>x</p>', $l('en-GB', '/p/') . $l('zh-Hans', '/zh/') . $l('x-default', '/'));
    ok(!isset($r['hreflang_bad_code']) && !isset($r['hreflang_no_self']) && !isset($r['hreflang_no_x_default']));
    $r = $pc('<p>x</p>');
    ok(!isset($r['hreflang_bad_code']) && !isset($r['hreflang_no_self']) && !isset($r['hreflang_no_x_default']));
});
test('hreflang_no_self ignores slash, scheme and www differences but still catches a real absence', function () use ($pc) {
    $l = fn (string $lang, string $href) => '<link rel="alternate" hreflang="' . $lang . '" href="' . $href . '">';
    foreach (['https://ex.com/p/', 'http://ex.com/p', 'https://www.ex.com/p/', 'HTTP://WWW.EX.COM/p'] as $v) {
        ok(!isset($pc('<p>x</p>', $l('en', $v) . $l('x-default', 'https://ex.com/'), 'https://ex.com/p')['hreflang_no_self']), $v);
    }
    ok(isset($pc('<p>x</p>', $l('en', 'https://ex.com/other/') . $l('x-default', 'https://ex.com/'), 'https://ex.com/p')['hreflang_no_self']));
});
test('new analyser keys are present and the score is unchanged by them', function () {
    [, $h, $b] = html('<h1>a</h1><h3>b</h3><img src="/a.jpg">', '<link rel="canonical" href="/x">');
    $a = SeoAnalyzer::analyseHtml(['final_url' => 'https://ex.com/', 'status' => 200, 'headers' => array_change_key_case($h), 'body' => $b, 'bytes' => 99, 'elapsed_ms' => 10, 'redirects' => [], 'content_type' => 'text/html']);
    eq([1, 3], $a['headings']['order']);
    eq(['/x'], $a['links_canonical']);
    eq(0, $a['schema_errors']);
    // the score of the fixture is pinned, and removing every key the new checks added leaves it the same
    $score = SeoAnalyzer::calculateScore($a);
    $old = $a; unset($old['headings']['order'], $old['links_canonical'], $old['schema_errors'], $old['social'], $old['mixed'], $old['hreflang']);
    foreach ($old['images']['images'] as &$im) { unset($im['has_dims'], $im['lazy']); } unset($im);
    eq(SCORE_FIXTURE, $score); eq($score, SeoAnalyzer::calculateScore($old));
});
