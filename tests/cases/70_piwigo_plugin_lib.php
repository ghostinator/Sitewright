<?php
use Sitewright\Core\SiteSync;
use SitewrightPiwigo\{Consents, Signature};

// The Piwigo plugin's own classes (agent/piwigo/sitewright/include) are plain PHP with no Piwigo calls, so they run here; the parts that need a real Piwigo run in tests/docker/piwigo-e2e.sh.
foreach (glob(__DIR__ . '/../../agent/piwigo/sitewright/include/*.php') ?: [] as $f) { require_once $f; }

$SECRET = str_repeat('ab', 32);
$sig = function (string $method = 'GET', string $route = '/sitewright/v1/status', string $body = '', ?int $t = null, string $n = 'aaaaaaaaaaaaaaaa', ?string $secret = null) use ($SECRET): string {
    $t ??= 1000000000; $secret ??= $SECRET;
    return 't=' . $t . ',n=' . $n . ',s=' . SiteSync::sign($secret, $method, $route, $t, $n, $body);
};
$never = fn (string $k): bool => false;

test('plugin signature: what Sitewright signs with SiteSync::sign verifies; wrong secret, other body, other route, stale time, bad header are each refused', function () use ($SECRET, $sig, $never) {
    $now = 1000000000;
    eq(null, Signature::verify($SECRET, 'GET', '/sitewright/v1/status', $sig(), '', $now, $never));
    eq('Bad signature', Signature::verify($SECRET, 'GET', '/sitewright/v1/status', $sig(secret: str_repeat('cd', 32)), '', $now, $never));
    eq('Bad signature', Signature::verify($SECRET, 'POST', '/sitewright/v1/status', $sig(body: '{"a":1}'), '{"a":2}', $now, $never));
    eq('Bad signature', Signature::verify($SECRET, 'GET', '/sitewright/v1/statuS', $sig(), '', $now, $never));
    eq('Stale signature', Signature::verify($SECRET, 'GET', '/sitewright/v1/status', $sig(), '', $now + 301, $never));
    eq(null, Signature::verify($SECRET, 'GET', '/sitewright/v1/status', $sig(), '', $now + 299, $never));
    foreach (['', 'garbage', 't=1,n=aa,s=bb', 't=1000000000,n=aaaaaaaaaaaaaaaa,s=' . str_repeat('z', 64)] as $bad) {
        eq('Bad signature', Signature::verify($SECRET, 'GET', '/sitewright/v1/status', $bad, '', $now, $never), $bad);
    }
    eq('Bad signature', Signature::verify('', 'GET', '/sitewright/v1/status', $sig(secret: ''), '', $now, $never), 'no secret set: nothing verifies');
});
test('plugin signature: the same signature twice is a replay; two different nonces in one second are both fine', function () use ($SECRET, $sig) {
    $used = []; $seen = function (string $k) use (&$used): bool { if (isset($used[$k])) { return true; } $used[$k] = 1; return false; };
    $now = 1000000000;
    eq(null, Signature::verify($SECRET, 'GET', '/r', $sig('GET', '/r'), '', $now, $seen));
    eq('Replay', Signature::verify($SECRET, 'GET', '/r', $sig('GET', '/r'), '', $now, $seen));
    eq(null, Signature::verify($SECRET, 'GET', '/r', $sig('GET', '/r', '', null, 'bbbbbbbbbbbbbbbb'), '', $now, $seen));
});
test('plugin consents: all three are off unless stored as a real boolean true; unknown keys are dropped; require() answers a 403 body for an off consent', function () {
    eq(['read' => false, 'sitemap' => false, 'seo_tags' => false], Consents::normalize(null));
    eq(['read' => false, 'sitemap' => false, 'seo_tags' => false], Consents::normalize('{bad json'));
    eq(['read' => false, 'sitemap' => true, 'seo_tags' => false], Consents::normalize(['read' => 1, 'sitemap' => true, 'x' => true]));
    eq(['read' => true, 'sitemap' => false, 'seo_tags' => false], Consents::normalize('{"read":true}'));
    eq(null, Consents::require(['read' => true, 'sitemap' => false, 'seo_tags' => false], 'read'));
    $e = Consents::require(['read' => false, 'sitemap' => false, 'seo_tags' => false], 'sitemap');
    eq('sitewright_consent', $e['code']); ok(str_contains($e['message'], 'sitemap'));
});
