<?php
declare(strict_types=1);

use Sitewright\Core\Robots;
use Sitewright\Core\SafeHttpClient;
use Sitewright\Core\SitemapReader;
use Sitewright\Core\ResponseTooLargeException;
use Sitewright\Core\FetchTimeoutException;

test('Robots::parse reads * rules and sitemaps, ignores other agents', function () {
    $r = Robots::parse("User-agent: Bot\nDisallow: /bot\n\nUser-agent: *\nDisallow: /a # c\nAllow: /a/ok\nDisallow:\nSitemap: https://e.com/s.xml\n");
    eq(['/a'], $r['disallow']); eq(['/a/ok'], $r['allow']); eq(['https://e.com/s.xml'], $r['sitemaps']);
});
test('Robots::blocks: longest match wins, Allow wins a tie, wildcards', function () {
    $rules = ['disallow' => ['/private'], 'allow' => ['/private/ok']];
    ok(!Robots::blocks($rules, '/private/ok/x')); ok(Robots::blocks($rules, '/private/y')); ok(!Robots::blocks($rules, '/public'));
    ok(!Robots::blocks(['disallow' => ['/x'], 'allow' => ['/x']], '/x'));
    $pdf = ['disallow' => ['/*.pdf$']];
    ok(Robots::blocks($pdf, '/a.pdf')); ok(!Robots::blocks($pdf, '/a.pdf?x'));
    ok(!Robots::blocks(Robots::parse("User-agent: *\nDisallow:\n"), '/anything'));
});
test('Robots::fetch: missing or 5xx means no rules', function () {
    fakeWeb(['https://e.com/robots.txt' => [200, [], "User-agent: *\nDisallow: /p\n"]]);
    $f = Robots::fetch(SafeHttpClient::default(), 'https://e.com', microtime(true) + 10);
    eq(200, $f['status']); ok(Robots::blocks($f['rules'], '/p'));
    fakeWeb(['https://e.com/robots.txt' => [500, [], 'x']]);
    $f = Robots::fetch(SafeHttpClient::default(), 'https://e.com', microtime(true) + 10);
    eq(500, $f['status']); ok(!Robots::blocks($f['rules'], '/p'));
});
test('SitemapReader follows an index, skips a 500 child, honours maxUrls, reports nothing found', function () {
    $x = 'application/xml';
    $set = fn (array $u) => [200, [], '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . implode('', array_map(fn ($v) => "<url><loc>$v</loc></url>", $u)) . '</urlset>'];
    fakeWeb([
        'https://e.com/sitemap.xml' => [200, [], '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><sitemap><loc>https://e.com/a.xml</loc></sitemap><sitemap><loc>https://e.com/b.xml</loc></sitemap><sitemap><loc>https://e.com/c.xml</loc></sitemap></sitemapindex>'],
        'https://e.com/a.xml' => $set(['https://e.com/1', 'https://e.com/2']),
        'https://e.com/b.xml' => [500, [], 'err'],
        'https://e.com/c.xml' => $set(['https://e.com/3']),
    ]);
    $c = SafeHttpClient::default();
    $r = SitemapReader::read($c, 'https://e.com', [], microtime(true) + 10, 100);
    eq(['https://e.com/1', 'https://e.com/2', 'https://e.com/3'], $r['urls']); eq(null, $r['error']); eq(true, $r['partial']);   // the 500 child
    $cut = SitemapReader::read($c, 'https://e.com', [], microtime(true) + 10, 2); eq(2, count($cut['urls'])); eq(true, $cut['partial']);
    fakeWeb([]);
    $r = SitemapReader::read(SafeHttpClient::default(), 'https://e.com', [], microtime(true) + 10, 100);
    eq([], $r['urls']); ok($r['error'] !== null);
});
test('SitemapReader ignores image:loc inside a url and inside an index', function () {
    $ns = 'xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1"';
    fakeWeb([
        'https://e.com/sitemap.xml' => [200, [], "<sitemapindex $ns><sitemap><loc>https://e.com/a.xml</loc><image:image><image:loc>https://e.com/i0.jpg</image:loc></image:image></sitemap></sitemapindex>"],
        'https://e.com/a.xml' => [200, [], "<urlset $ns><url><loc>https://e.com/1</loc><image:image><image:loc>https://e.com/i.jpg</image:loc></image:image></url></urlset>"],
    ]);
    eq(['https://e.com/1'], SitemapReader::read(SafeHttpClient::default(), 'https://e.com', [], microtime(true) + 10, 100)['urls']);
});
test('SitemapReader marks a read partial when a child fails or is gz, but not when a guessed address is absent', function () {
    $ns = 'xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"';
    $idx = "<sitemapindex $ns><sitemap><loc>https://e.com/a.xml</loc></sitemap><sitemap><loc>https://e.com/b.xml</loc></sitemap></sitemapindex>";
    $a = "<urlset $ns><url><loc>https://e.com/1</loc></url></urlset>";
    foreach ([[500, [], 'x'], [200, [], "\x1f\x8bzz"]] as $bad) {
        fakeWeb(['https://e.com/sitemap.xml' => [200, [], $idx], 'https://e.com/a.xml' => [200, [], $a], 'https://e.com/b.xml' => $bad]);
        $r = SitemapReader::read(SafeHttpClient::default(), 'https://e.com', [], microtime(true) + 10, 100);
        eq(['https://e.com/1'], $r['urls']); eq(true, $r['partial']);
    }
    fakeWeb(['https://e.com/wp-sitemap.xml' => [200, [], $a]]);   // /sitemap.xml absent is normal
    eq(false, SitemapReader::read(SafeHttpClient::default(), 'https://e.com', [], microtime(true) + 10, 100)['partial']);
});

test('SitemapReader: an oversized, timed-out or 5xx sitemap (listed or guessed) makes the read partial; a truly absent one does not', function () {
    foreach ([new ResponseTooLargeException('Response too large'), new FetchTimeoutException('Time budget exceeded'), [503, [], 'busy']] as $bad) {
        fakeWeb(['https://e.com/sitemap.xml' => $bad]);
        $r = SitemapReader::read(SafeHttpClient::default(), 'https://e.com', [], microtime(true) + 10, 100);
        eq([], $r['urls']); eq(true, $r['partial'], 'guessed /sitemap.xml');
        fakeWeb(['https://e.com/listed.xml' => $bad]);
        eq(true, SitemapReader::read(SafeHttpClient::default(), 'https://e.com', ['https://e.com/listed.xml'], microtime(true) + 10, 100)['partial'], 'listed');
    }
    fakeWeb([]);
    eq(false, SitemapReader::read(SafeHttpClient::default(), 'https://e.com', [], microtime(true) + 10, 100)['partial']);
});
test('Robots::parse keeps at most 2000 rules, so a huge robots.txt cannot hold the audit', function () {
    $r = Robots::parse("User-agent: *\n" . str_repeat("Disallow: /x\nAllow: /y\n", 3000) . "Sitemap: https://e.com/s.xml\n");
    eq(2000, count($r['disallow']) + count($r['allow'])); eq(['https://e.com/s.xml'], $r['sitemaps']);
});
