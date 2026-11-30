<?php
use Sitewright\Core\{AuditChecks, Config, Jobs, Remedies, SafeHttpClient, SiteAudit, SiteExpiry};

$codes = fn (array $l): array => array_column($l, 0);
$mkClient = function (array $heads) {
    $transport = static function (array $r) use ($heads): array { $GLOBALS['__calls'][] = $r; return ['status' => $heads[$r['url']][0] ?? 404, 'headers' => $heads[$r['url']][1] ?? [], 'body' => '']; };
    $GLOBALS['__calls'] = [];
    return new SafeHttpClient(static fn (string $h): array => ['93.184.216.34'], $transport, Config::get('fetch'));
};

test('headers: none present gives four codes on https and no hsts on http', function () use ($codes) {
    eq(['hdr_hsts', 'hdr_nosniff', 'hdr_frame', 'hdr_referrer'], $codes(AuditChecks::headers([], 'https://a.example/')));
    eq(['hdr_nosniff', 'hdr_frame', 'hdr_referrer'], $codes(AuditChecks::headers([], 'http://a.example/')));
    eq([], AuditChecks::headers(['Strict-Transport-Security' => 'max-age=1', 'X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => 'DENY', 'Referrer-Policy' => 'no-referrer'], 'https://a.example/'));
});
test('hdr_frame is satisfied by X-Frame-Options or a CSP frame-ancestors', function () use ($codes) {
    ok(!in_array('hdr_frame', $codes(AuditChecks::headers(['x-frame-options' => 'DENY'], 'https://a.example/'))));
    ok(!in_array('hdr_frame', $codes(AuditChecks::headers(['Content-Security-Policy' => "default-src 'self'; frame-ancestors 'self'"], 'https://a.example/'))));
    ok(in_array('hdr_frame', $codes(AuditChecks::headers(['Content-Security-Policy' => "default-src 'self'"], 'https://a.example/'))));
    ok(!in_array('hdr_frame', $codes(AuditChecks::headers(['Content-Security-Policy' => ["default-src 'self'", "frame-ancestors 'self'"]], 'https://a.example/'))), 'a second CSP header (joined with ", ") counts');
});
test('imageSizes flags a 1.4 MB image, skips an unknown length, and never exceeds maxChecks requests', function () use ($mkClient) {
    $c = $mkClient(['https://a.example/big.jpg' => [200, ['Content-Length' => '1468006']], 'https://a.example/small.jpg' => [200, ['Content-Length' => '1000']], 'https://a.example/nolen.jpg' => [200, []]]);
    $r = AuditChecks::imageSizes($c, ['https://a.example/big.jpg', 'https://a.example/small.jpg', 'https://a.example/nolen.jpg'], 300, 60, microtime(true) + 30);
    eq([['image_too_large', 'https://a.example/big.jpg', 'big.jpg, 1.4 MB']], $r);
    eq(3, count($GLOBALS['__calls']));
    $c = $mkClient([]); AuditChecks::imageSizes($c, array_map(fn ($i) => "https://a.example/$i.jpg", range(1, 20)), 300, 5, microtime(true) + 30);
    eq(5, count($GLOBALS['__calls']));
    eq('HEAD', $GLOBALS['__calls'][0]['method']);
});
test('ogImages flags a 404 only', function () use ($mkClient) {
    $c = $mkClient(['https://a.example/ok.png' => [200, []]]);
    $r = AuditChecks::ogImages($c, ['https://a.example/ok.png', 'https://a.example/gone.png'], 10, microtime(true) + 30);
    eq(['og_image_broken'], array_column($r, 0)); eq('https://a.example/gone.png', $r[0][1]);
});
test('ogImages: a HEAD refusal is retried with GET and judged by that answer', function () use ($mkClient) {
    $t = static function (array $r): array { $GLOBALS['__calls'][] = $r; $ok = str_contains($r['url'], 'ok'); return ['status' => $r['method'] === 'HEAD' ? 405 : ($ok ? 206 : 404), 'headers' => [], 'body' => '']; };
    $GLOBALS['__calls'] = [];
    $c = new SafeHttpClient(static fn (string $h): array => ['93.184.216.34'], $t, Config::get('fetch'));
    $r = AuditChecks::ogImages($c, ['https://a.example/ok.png', 'https://a.example/gone.png'], 10, microtime(true) + 30);
    eq([['og_image_broken', 'https://a.example/gone.png', 'https://a.example/gone.png (HTTP 404)']], $r);
    eq(['HEAD', 'GET', 'HEAD', 'GET'], array_column($GLOBALS['__calls'], 'method'));
});
test('certificate: 10 days high, 25 days medium, 60 none, CDN-renewed only in the last week, untrusted is invalid', function () {
    $row = fn (int $d, string $state = 'ok', string $detail = '') => ['state' => $state, 'days_left' => $d, 'detail' => $detail];
    eq(['cert_expiring', 'high'], [AuditChecks::certificate($row(10))[0][0], AuditChecks::certificate($row(10))[0][2]]);
    eq('medium', AuditChecks::certificate($row(25))[0][2]);
    eq([], AuditChecks::certificate($row(60)));
    eq([], AuditChecks::certificate($row(20, 'ok', 'Served through Cloudflare, which renews it by itself')));
    eq('high', AuditChecks::certificate($row(5, 'ok', 'Served through Cloudflare'))[0][2]);
    eq('cert_invalid', AuditChecks::certificate($row(100, 'problem', 'Browsers will not trust it.'))[0][0]);
    eq([], AuditChecks::certificate(['state' => 'error', 'days_left' => null]));
});
test('vitals: LCP 5200 is high, thresholds for CLS and field INP, lab INP ignored', function () {
    eq([['cwv_lcp', 'LCP 5200 ms (good is under 2500)', 'high']], AuditChecks::vitals(['lcp_ms' => 5200]));
    eq(['medium'], array_column(AuditChecks::vitals(['lcp_ms' => 3000]), 2));
    eq([], AuditChecks::vitals(['lcp_ms' => 2500, 'cls' => 0.1, 'field_inp_ms' => 200]));
    eq(['cwv_cls', 'cwv_inp'], array_column(AuditChecks::vitals(['cls' => 0.3, 'field_inp_ms' => 300, 'tbt_ms' => 9000]), 0));
});
test('every new code has a catalog entry and a remedy; hdr fixes are plugin_headers and hsts needs confirmation', function () {
    foreach (['hdr_hsts', 'hdr_nosniff', 'hdr_frame', 'hdr_referrer', 'cert_expiring', 'cert_invalid', 'image_too_large', 'og_image_broken', 'cwv_lcp', 'cwv_cls', 'cwv_inp'] as $c) {
        ok(isset(SiteAudit::CATALOG[$c]) && isset(Remedies::CATALOG[$c]['steps']['generic']), $c);
    }
    $ctx = ['platform' => 'wordpress', 'connected' => true, 'features' => ['site_fixes' => true], 'role' => 'editor'];
    eq('plugin_headers', Remedies::for('hdr_nosniff', $ctx)['fix']['action']);
    ok(!empty(Remedies::for('hdr_hsts', $ctx)['fix']['confirm']) && empty(Remedies::for('hdr_nosniff', $ctx)['fix']['confirm']));
    eq(null, Remedies::for('cwv_lcp', $ctx)['fix']);
});

if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb();
$API = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed';
$H = ['Content-Type' => 'text/html; charset=utf-8'];
$desc = 'A description for this page that is long enough to count as optimal for search results, with plenty of useful words in it for readers.';
$pg = fn (string $title, string $body = '', string $head = '') => [200, $H + ['X-Frame-Options' => 'DENY'], '<!doctype html><html lang="en"><head><title>' . $title . '</title><meta name="description" content="' . $desc . '"><meta name="viewport" content="width=device-width">'
    . $head . '</head><body><h1>H</h1>' . $body . '<p>' . str_repeat('word ', 400) . '</p></body></html>'];
$audit = function (array $web, int $project = 0, string $url = 'https://c.example/') use ($db) {
    foreach (['audits', 'audit_pages', 'audit_issues', 'jobs', 'sitemaps', 'rate_limits', 'pagespeed_runs'] as $t) { $db->query("TRUNCATE sw_$t"); }
    Config::set('limits.crawl_delay_ms', 0); Config::set('sites.rdap_enabled', false);
    fakeWeb($web);
    SiteAudit::start($project, $url, null); while (Jobs::runNext()) {}
    $id = (int)$db->fetchOne('SELECT MAX(id) AS i FROM sw_audits')['i'];
    $out = ['summary' => json_decode((string)$db->fetchOne('SELECT summary FROM sw_audits WHERE id = :i', ['i' => $id])['summary'], true)];
    foreach ($db->fetchAll('SELECT code, severity, url, detail FROM sw_audit_issues WHERE audit_id = :a', ['a' => $id]) as $r) { $out[$r['code']][str_replace('https://c.example', '', $r['url'])] = [$r['severity'], $r['detail']]; }
    return $out;
};
$psi = fn (array $m) => [200, [], json_encode(['lighthouseResult' => ['categories' => ['performance' => ['score' => 0.5]], 'audits' => ['largest-contentful-paint' => ['numericValue' => $m['lcp'] ?? 1000], 'cumulative-layout-shift' => ['numericValue' => 0.01]]]])];

test('audit: start page headers judged from the crawler response; images and og:image checked; issue points at the first page using the image', function () use ($audit, $pg) {
    Config::set('pagespeed.enabled', false);
    $i = $audit([
        'https://c.example/' => $pg('Home', '<a href="/p">p</a><img src="/big.jpg"><img src="data:image/gif;base64,AAAA">', '<meta property="og:image" content="/og.png">'),
        'https://c.example/p' => $pg('P', '<img src="/big.jpg">'),
        'https://c.example/big.jpg' => [200, ['Content-Length' => '2097152'], ''], 'https://c.example/og.png' => [404, [], ''],
    ]);
    ok(!isset($i['hdr_frame']) && isset($i['hdr_nosniff']['/']) && isset($i['hdr_hsts']['/']) && isset($i['hdr_referrer']['/']));
    eq(['medium', 'big.jpg, 2.0 MB'], $i['image_too_large']['/'] ?? null); eq(1, count($i['image_too_large']));
    ok(isset($i['og_image_broken']['/']));
    ok(!isset($i['cwv_lcp']) && $i['summary']['psi_note'] === null);
});
test('audit: pagespeed off makes zero PageSpeed calls; on gives a severity per metric and one run per page', function () use ($audit, $pg, $psi, $API) {
    $web = ['https://c.example/' => $pg('Home', '<a href="/p">p</a>'), 'https://c.example/p' => $pg('P')];
    Config::set('pagespeed', ['enabled' => false, 'api_key' => '', 'strategy' => 'mobile', 'watch_days' => 7]);
    $audit($web); eq(0, count(array_filter($GLOBALS['__calls'], fn ($c) => str_contains($c['url'], 'pagespeedonline'))));
    Config::set('pagespeed.enabled', true);
    $i = $audit($web + [$API . '?url=' . rawurlencode('https://c.example/') . '&strategy=mobile&category=performance' => $psi(['lcp' => 5200]),
        $API . '?url=' . rawurlencode('https://c.example/p') . '&strategy=mobile&category=performance' => $psi(['lcp' => 1000])]);
    eq('high', $i['cwv_lcp']['/'][0]); eq(1, count($i['cwv_lcp']));
    eq(2, count(array_filter($GLOBALS['__calls'], fn ($c) => str_contains($c['url'], 'pagespeedonline'))));
});
test('audit: rate-limited PageSpeed sets psi_note, no issue, and stops calling', function () use ($audit, $pg, $API, $db) {
    Config::set('pagespeed.enabled', true);
    $i = $audit(['https://c.example/' => $pg('Home', '<a href="/p">p</a>'), 'https://c.example/p' => $pg('P'),
        $API . '?url=' . rawurlencode('https://c.example/') . '&strategy=mobile&category=performance' => [429, [], '{}']]);
    ok(is_string($i['summary']['psi_note']) && $i['summary']['psi_note'] !== ''); ok(!isset($i['cwv_lcp']));
    eq(1, count(array_filter($GLOBALS['__calls'], fn ($c) => str_contains($c['url'], 'pagespeedonline'))));
    eq('done', $db->fetchOne('SELECT status FROM sw_audits ORDER BY id DESC LIMIT 1')['status'] ?? 'done');
});
test('audit: certificate read through SiteExpiry for a known site; 10 days is high', function () use ($audit, $pg, $db) {
    Config::set('pagespeed.enabled', false);
    $db->query('TRUNCATE sw_site_expiry'); $db->query('TRUNCATE sw_sites');
    $sid = (int)$db->insert('sites', ['name' => 'C', 'base_url' => 'https://c.example', 'secret_enc' => 'x']);
    SiteExpiry::$certReader = fn () => ['expires' => time() + 10 * 86400, 'issuer' => 'Test CA', 'names' => 'c.example', 'trusted' => true, 'problem' => null];
    try { $i = $audit(['https://c.example/' => $pg('Home')], $sid, 'https://c.example'); } finally { SiteExpiry::$certReader = null; }
    eq('high', $i['cert_expiring']['/'][0] ?? null);
});
test('audit comparison: changing days-left is neither new nor fixed and raises no new-high alert; other codes still compare by detail', function () use ($db, $pg) {
    Config::set('pagespeed.enabled', false);
    $db->query('TRUNCATE sw_site_expiry'); $db->query('TRUNCATE sw_sites');
    $sid = (int)$db->insert('sites', ['name' => 'C', 'base_url' => 'https://c.example', 'secret_enc' => 'x']);
    Config::set('limits.crawl_delay_ms', 0); Config::set('sites.rdap_enabled', false);
    $thin = fn (int $n) => ['https://c.example/' => [200, ['Content-Type' => 'text/html', 'X-Frame-Options' => 'DENY'], '<!doctype html><html lang="en"><head><title>Home</title></head><body><h1>H</h1><p>' . str_repeat('w ', $n) . '</p></body></html>']];
    $run = function (int $days, int $words) use ($db, $sid, $thin) {
        $db->query('TRUNCATE sw_site_expiry');
        SiteExpiry::$certReader = fn () => ['expires' => time() + $days * 86400 + 3600, 'issuer' => 'CA', 'names' => 'c.example', 'trusted' => true, 'problem' => null];
        fakeWeb($thin($words)); SiteAudit::start($sid, 'https://c.example', null); while (Jobs::runNext()) {}
        return json_decode((string)$db->fetchOne('SELECT summary FROM sw_audits ORDER BY id DESC LIMIT 1')['summary'], true);
    };
    try {
        $db->query('TRUNCATE sw_audits'); $db->query('TRUNCATE sw_audit_issues');
        $run(10, 50); $s = $run(9, 50); $t = $run(8, 60);
    } finally { SiteExpiry::$certReader = null; }
    eq(0, $s['new'], json_encode($s)); eq(0, $s['fixed']); eq(0, $s['new_high']);
    ok($t['new'] === 1 && $t['fixed'] === 1 && $t['new_high'] === 0, json_encode($t));   // thin_content word count still differs: new + fixed as before
});

/** Several audits of the same site in a row (no reset between them); returns each audit's summary plus its id. */
$seq = function (...$webs) use ($db) {
    foreach (['audits', 'audit_pages', 'audit_issues', 'jobs', 'sitemaps', 'rate_limits', 'pagespeed_runs'] as $t) { $db->query("TRUNCATE sw_$t"); }
    Config::set('limits.crawl_delay_ms', 0); Config::set('sites.rdap_enabled', false);
    $out = [];
    foreach ($webs as $web) {
        if (is_callable($web)) { $web(); continue; }   // a step between audits (simulates old data)
        fakeWeb($web); SiteAudit::start(0, 'https://c.example/', null); while (Jobs::runNext()) {}
        $a = $db->fetchOne('SELECT id, summary FROM sw_audits ORDER BY id DESC LIMIT 1');
        $out[] = ['id' => (int)$a['id']] + json_decode((string)$a['summary'], true);
    }
    return $out;
};
$sm = fn (array $paths) => [200, ['Content-Type' => 'application/xml'], '<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . implode('', array_map(fn ($p) => "<url><loc>https://c.example$p</loc></url>", $paths)) . '</urlset>'];

test('comparison: an issue whose detail is longer than its column (mixed content with long URLs) matches itself next time, so no alert every audit', function () use ($seq, $pg) {
    Config::set('pagespeed.enabled', false);
    $imgs = implode('', array_map(fn ($n) => '<img src="http://cdn.example/' . str_repeat($n, 220) . '.jpg" width="1" height="1">', ['a', 'b', 'c']));
    $web = ['https://c.example/' => $pg('Home', $imgs)];
    [$a, $b] = $seq($web, $web);
    eq(1, $a['by_code']['mixed_content'] ?? 0);
    eq(0, $b['new'], json_encode($b)); eq(0, $b['fixed']); eq(0, $b['new_high']);
});
test('comparison: a 0-page (robots-blocked) audit is never the one compared with', function () use ($seq, $pg) {
    Config::set('pagespeed.enabled', false);
    $ok = ['https://c.example/' => $pg('Home', '<img src="http://cdn.example/x.jpg" width="1" height="1">')];
    $blocked = $ok + ['https://c.example/robots.txt' => [200, ['Content-Type' => 'text/plain'], "User-agent: *\nDisallow: /\n"]];
    [$a, $b, $c] = $seq($ok, $blocked, $ok);
    eq(0, $b['pages']); eq($a['id'], $c['previous_audit_id']); eq(0, $c['new'], json_encode($c)); eq(0, $c['new_high']);
});
test('comparison: the first audit after the new checks (previous audit has no checks_version) raises no new-high alert for them; they still show', function () use ($seq, $pg, $db) {
    Config::set('pagespeed.enabled', false);
    $web = ['https://c.example/' => $pg('Home', '<img src="http://cdn.example/x.jpg" width="1" height="1">')];
    $legacy = function () use ($db) {   // what the code before this release left behind: no checks_version and none of the new codes
        $id = (int)$db->fetchOne('SELECT MAX(id) i FROM sw_audits')['i'];
        $s = json_decode((string)$db->fetchOne('SELECT summary FROM sw_audits WHERE id = :i', ['i' => $id])['summary'], true); unset($s['checks'], $s['checks_version']);
        $db->update('audits', ['summary' => json_encode($s)], ['id' => $id]);
        $db->query("DELETE FROM sw_audit_issues WHERE audit_id = $id AND code NOT IN ('" . implode("','", SiteAudit::V1_CODES) . "')");
    };
    [, $b] = $seq($web, $legacy, $web);
    eq(1, $b['by_code']['mixed_content'] ?? 0, 'still in the report'); eq(0, $b['new'], json_encode($b)); eq(0, $b['new_high']);
    eq(SiteAudit::CHECKS_VERSION, $b['checks_version']); ok(in_array('headers', $b['checks'], true) && in_array('sitemap', $b['checks'], true), json_encode($b['checks']));
});
test('comparison: a phase that did not run (sitemap unreadable) makes its codes neither fixed nor, next time, new', function () use ($seq, $pg, $sm) {
    Config::set('pagespeed.enabled', false);
    $base = ['https://c.example/' => $pg('Home'), 'https://c.example/gone' => [404, [], 'x']];
    $good = $base + ['https://c.example/sitemap.xml' => $sm(['/', '/gone'])];
    $bad = $base + ['https://c.example/sitemap.xml' => new \Sitewright\Core\ResponseTooLargeException('Response too large')];
    [$a, $b, $c] = $seq($good, $bad, $good);
    eq(1, $a['by_code']['sitemap_error'] ?? 0); ok(in_array('sitemap', $a['checks'], true)); ok(!in_array('sitemap', $b['checks'], true), json_encode($b['checks']));
    eq(0, $b['fixed'], json_encode($b)); eq(0, $c['new'], json_encode($c)); eq(0, $c['new_high']);
});
test('comparison: on a site whose sitemap hit audit.sitemap_urls_max a new sitemap_error still raises the new-high alert', function () use ($seq, $pg, $sm) {
    Config::set('pagespeed.enabled', false); $was = Config::get('audit.sitemap_urls_max'); Config::set('audit.sitemap_urls_max', 2);
    $base = ['https://c.example/' => $pg('Home'), 'https://c.example/ok' => $pg('Ok'), 'https://c.example/gone' => [404, [], 'x']];
    [$a, $b] = $seq($base + ['https://c.example/sitemap.xml' => $sm(['/', '/ok'])], $base + ['https://c.example/sitemap.xml' => $sm(['/', '/gone'])]);
    Config::set('audit.sitemap_urls_max', $was);
    ok(!in_array('sitemap', $b['checks'], true) && in_array('sitemap', $b['checks_partial'], true), json_encode($b));
    eq(1, $b['by_code']['sitemap_error'] ?? 0); eq(1, $b['new_high'], json_encode($b));
});
test('comparison: a Core Web Vitals finding is new but never a new-high alert', function () use ($seq, $pg, $psi, $API) {
    Config::set('pagespeed', ['enabled' => true, 'api_key' => '', 'strategy' => 'mobile', 'watch_days' => 7]); Config::set('audit.psi_pages', 1);
    $k = $API . '?url=' . rawurlencode('https://c.example/') . '&strategy=mobile&category=performance';
    $web = ['https://c.example/' => $pg('Home')];
    [, $b] = $seq($web + [$k => $psi(['lcp' => 1000])], $web + [$k => $psi(['lcp' => 5200])]);
    eq(1, $b['by_code']['cwv_lcp'] ?? 0); eq(1, $b['new'], json_encode($b)); eq(0, $b['new_high']);
    Config::set('pagespeed.enabled', false);
});
test('the 5000-issue cap drops low findings first and keeps the order within a severity', function () {
    $i = [['title_length', '/a', 'x'], ['mixed_content', '/b', 'x'], ['redirect_chain', '/c', 'x'], ['cert_expiring', '/d', 'x', 'high'], ['heading_skip', '/e', 'x'], ['broken_link', '/f', 'x']];
    [$kept, $cut] = SiteAudit::capIssues($i, 4);
    ok($cut); eq(['/b', '/d', '/f', '/c'], array_column($kept, 1));
    eq([$i, false], SiteAudit::capIssues($i, 10));
});
test('comparison: robots.txt answering 5xx means the robots phase did not run; 200 and 404 mean it did', function () use ($seq, $pg) {
    Config::set('pagespeed.enabled', false);
    $web = fn ($robots) => ['https://c.example/' => $pg('Home'), 'https://c.example/robots.txt' => $robots];
    [$a, $b, $c] = $seq($web([503, [], 'busy']), $web([404, [], 'x']), $web([200, ['Content-Type' => 'text/plain'], "User-agent: *\nAllow: /\n"]));
    ok(!in_array('robots', $a['checks'], true)); ok(in_array('robots', $b['checks'], true)); ok(in_array('robots', $c['checks'], true));
});
