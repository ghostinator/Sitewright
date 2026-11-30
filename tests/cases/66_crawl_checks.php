<?php
use Sitewright\Core\{AuditChecks, Config, Jobs, ResponseTooLargeException, Robots, SiteAudit};

if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb();
$H = ['Content-Type' => 'text/html; charset=utf-8'];
$desc = 'A description for this page that is long enough to count as optimal for search results, with plenty of useful words in it for readers.';
$pg = fn (string $title, string $links = '', string $head = '') => [200, $H, '<!doctype html><html lang="en"><head><title>' . $title . '</title><meta name="description" content="' . $desc . '"><meta name="viewport" content="width=device-width">'
    . $head . '</head><body><h1>H</h1>' . $links . '<p>' . str_repeat('word ', 400) . '</p></body></html>'];
$R = fn (string $to) => [301, ['Location' => $to], ''];
$u = $GLOBALS['u'] = 'https://c.example'; $GLOBALS['db'] = $db;
$run = function (array $web) use ($db) {
    foreach (['audits', 'audit_pages', 'audit_issues', 'jobs', 'sitemaps', 'sites', 'rate_limits'] as $t) { $db->query("TRUNCATE sw_$t"); }
    Config::set('limits.crawl_delay_ms', 0);
    fakeWeb($web);
    $r = SiteAudit::start(0, 'https://c.example/', null); while (Jobs::runNext()) {}
    $id = (int)$db->fetchOne('SELECT MAX(id) AS i FROM sw_audits')['i'];
    $out = [];
    foreach ($db->fetchAll('SELECT code, url, detail FROM sw_audit_issues WHERE audit_id = :a', ['a' => $id]) as $row) { $out[$row['code']][str_replace('https://c.example', '', $row['url'])] = $row['detail']; }
    return $out;
};
$sm = fn (array $paths) => [200, ['Content-Type' => 'application/xml'], '<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . implode('', array_map(fn ($p) => "<url><loc>https://c.example$p</loc></url>", $paths)) . '</urlset>'];
$robots = fn (string $body) => [200, ['Content-Type' => 'text/plain'], $body];
$base = fn (string $links, array $extra = []) => $extra + ["$u/" => $pg('Home', $links)];

test('redirect chain names every step with the final target last; a loop is its own finding', function () use ($run, $base, $pg, $R, $u) {
    $i = $run($base('<a href="/a">a</a><a href="/loop">l</a>', ["$u/a" => $R("$u/b"), "$u/b" => $R("$u/c"), "$u/c" => $pg('C'), "$u/loop" => $R("$u/loop2"), "$u/loop2" => $R("$u/loop")]));
    eq("$u/a → $u/b → $u/c", $i['redirect_chain']['/a'] ?? null);
    ok(isset($i['redirect_loop']['/loop']));
    ok(!isset($i['redirect_chain']['/loop']));
});
test('canonical targets: missing page, redirecting address, noindex page', function () use ($run, $base, $pg, $R, $u) {
    $i = $run($base('<a href="/p1">1</a><a href="/p2">2</a><a href="/p3">3</a><a href="/hidden">h</a>', [
        "$u/p1" => $pg('P1', '', "<link rel=\"canonical\" href=\"$u/dead\">"),
        "$u/p2" => $pg('P2', '', "<link rel=\"canonical\" href=\"$u/moved\">"), "$u/moved" => $R("$u/final"), "$u/final" => $pg('F'),
        "$u/p3" => $pg('P3', '', "<link rel=\"canonical\" href=\"$u/hidden\">"), "$u/hidden" => $pg('H', '', '<meta name="robots" content="noindex">'),
    ]));
    ok(isset($i['canonical_broken']['/p1']));
    ok(isset($i['canonical_redirects']['/p2']));
    ok(isset($i['canonical_noindex']['/p3']));
    ok(!isset($i['canonical_broken']['/p2']));
});
test('hreflang return links: only the page that is not listed back is reported', function () use ($run, $base, $pg, $u) {
    $i = $run($base('<a href="/en">e</a><a href="/fr">f</a>', [
        "$u/en" => $pg('En', '', "<link rel=\"alternate\" hreflang=\"en\" href=\"$u/en\"><link rel=\"alternate\" hreflang=\"fr\" href=\"$u/fr\">"),
        "$u/fr" => $pg('Fr', '', "<link rel=\"alternate\" hreflang=\"fr\" href=\"$u/fr\">"),
    ]));
    ok(isset($i['hreflang_no_return']['/en']) && !isset($i['hreflang_no_return']['/fr']));
});
test('sitemap findings: noindex, 404, redirect, robots-blocked; a crawled page missing from the sitemap', function () use ($run, $base, $pg, $R, $sm, $robots, $u) {
    $i = $run($base('<a href="/ok">o</a><a href="/extra">x</a>', [
        "$u/robots.txt" => $robots("User-agent: *\nDisallow: /private/\nSitemap: $u/sitemap.xml\n"),
        "$u/sitemap.xml" => $sm(['/', '/ok', '/hid', '/gone', '/old', '/private/x']),
        "$u/ok" => $pg('Ok'), "$u/extra" => $pg('Extra'), "$u/hid" => $pg('Hid', '', '<meta name="robots" content="noindex">'),
        "$u/old" => $R("$u/ok"),
    ]));
    foreach (['sitemap_noindex' => '/hid', 'sitemap_error' => '/gone', 'sitemap_redirects' => '/old', 'sitemap_blocked' => '/private/x', 'indexable_not_in_sitemap' => '/extra'] as $c => $p) { ok(isset($i[$c][$p]), "$c $p"); }
    ok(!isset($i['sitemap_missing']) && !isset($i['robots_missing_sitemap']) && !isset($i['indexable_not_in_sitemap']['/ok']));
});
test('no sitemap: exactly one sitemap_missing and no indexable_not_in_sitemap; setting 0 skips the sitemap checks', function () use ($run, $base, $pg, $u) {
    $i = $run($base('<a href="/a">a</a>', ["$u/a" => $pg('A')]));
    eq(1, count($i['sitemap_missing'] ?? []));
    ok(!isset($i['indexable_not_in_sitemap']));
    Config::set('audit.sitemap_urls_max', 0);
    $i = $run($base('<a href="/a">a</a>', ["$u/a" => $pg('A')]));
    Config::set('audit.sitemap_urls_max', 2000);
    ok(!isset($i['sitemap_missing']));
});
test('robots.txt: 500 or missing gives no robots findings and the audit still finishes; Disallow / gives robots_blocks_all', function () use ($run, $base, $robots, $u) {
    foreach ([[500, [], 'x'], [404, [], 'x']] as $bad) {
        $i = $run($base('', ["$u/robots.txt" => $bad]));
        ok(!isset($i['robots_blocks_all']) && !isset($i['robots_missing_sitemap']) && !isset($i['sitemap_blocked']));
    }
    $r = ['rules' => Robots::parse("User-agent: *\nDisallow: /\n"), 'status' => 200];
    $c = fn (array $r) => array_column(AuditChecks::crossPage([], [], ['urls' => [], 'files' => [], 'error' => null, 'skip' => true], $r, $GLOBALS['u']), 0);
    ok(in_array('robots_blocks_all', $c($r), true) && in_array('robots_missing_sitemap', $c($r), true));
    ok(!in_array('robots_blocks_all', $c(['rules' => Robots::parse("User-agent: *\nDisallow: /\nAllow: /\n"), 'status' => 200]), true));
    ok(!in_array('robots_blocks_all', $c(['rules' => $r['rules'], 'status' => 500]), true));
    $i = $run($base('', ["$GLOBALS[u]/robots.txt" => $robots("User-agent: *\nDisallow: /\n")]));
    eq(['robots_blocks_all'], array_keys($i));
    $a = $GLOBALS['db']->fetchOne('SELECT status, pages, summary FROM sw_audits ORDER BY id DESC LIMIT 1');
    eq('done', $a['status']); eq(0, (int)$a['pages']); ok(str_contains($a['summary'], 'blocked the whole site'));
    eq('high', $GLOBALS['db']->fetchOne("SELECT severity FROM sw_audit_issues WHERE code = 'robots_blocks_all' ORDER BY id DESC LIMIT 1")['severity']);
    // an unreachable site (robots.txt answers nothing) still fails the audit as before
    $run(['https://c.example/' => new RuntimeException('down')]);
    $a = $GLOBALS['db']->fetchOne('SELECT status FROM sw_audits ORDER BY id DESC LIMIT 1');
    eq('failed', $a['status']);
    $i = $run($base('', ["$u/robots.txt" => $robots("User-agent: *\nDisallow: /\nAllow: /\nSitemap: $u/s.xml\n")]));
    ok(!isset($i['robots_blocks_all']) && !isset($i['robots_missing_sitemap']));
});
test('a partial sitemap (a child answers 500) gives no indexable_not_in_sitemap; a complete one still does', function () use ($run, $base, $pg, $sm, $u) {
    $idx = fn (array $kids) => [200, [], '<?xml version="1.0"?><sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . implode('', array_map(fn ($k) => "<sitemap><loc>$u$k</loc></sitemap>", $kids)) . '</sitemapindex>'];
    $web = fn (array $kids, array $kidPages) => $base('<a href="/extra">x</a>', ["$u/sitemap.xml" => $idx($kids), "$u/extra" => $pg('Extra')] + $kidPages);
    $i = $run($web(['/s1.xml', '/s2.xml'], ["$u/s1.xml" => $sm(['/']), "$u/s2.xml" => [500, [], 'x']]));
    ok(!isset($i['indexable_not_in_sitemap']));
    $i = $run($web(['/s1.xml', '/s2.xml'], ["$u/s1.xml" => $sm(['/']), "$u/s2.xml" => $sm([])]));
    ok(isset($i['indexable_not_in_sitemap']['/extra']));
});

test('an oversized, 5xx or timed-out sitemap is not reported as "No sitemap found"; a truly absent one still is', function () use ($run, $base, $pg, $u) {
    foreach ([new ResponseTooLargeException('Response too large'), [503, [], 'busy']] as $bad) {
        $i = $run($base('<a href="/a">a</a>', ["$u/a" => $pg('A'), "$u/sitemap.xml" => $bad]));
        ok(!isset($i['sitemap_missing']), json_encode(array_keys($i))); ok(!isset($i['indexable_not_in_sitemap']));
    }
    $i = $run($base('<a href="/a">a</a>', ["$u/a" => $pg('A')]));
    eq(1, count($i['sitemap_missing'] ?? []));
});
test('a redirect chain too long for the detail column keeps its first and LAST address intact', function () use ($u) {
    $hops = array_map(fn ($n) => "$u/" . str_repeat(chr(97 + $n), 150), range(0, 4));
    $out = AuditChecks::crossPage([], [$hops[0] => ['status' => 200, 'final' => "$u/the-final-page", 'redirected' => true, 'hops' => $hops, 'loop' => false]], ['urls' => [], 'files' => [], 'error' => null, 'skip' => true], ['rules' => Robots::EMPTY, 'status' => 0], $u);
    $d = $out[0][2]; eq('redirect_chain', $out[0][0]);
    ok(mb_strlen($d) < 500, (string)mb_strlen($d)); eq($hops[0] . ' → … → ' . "$u/the-final-page", $d);
    $short = AuditChecks::crossPage([], ["$u/a" => ['status' => 200, 'final' => "$u/c", 'redirected' => true, 'hops' => ["$u/a", "$u/b"], 'loop' => false]], ['urls' => [], 'files' => [], 'error' => null, 'skip' => true], ['rules' => Robots::EMPTY, 'status' => 0], $u);
    eq("$u/a → $u/b → $u/c", $short[0][2]);
});
