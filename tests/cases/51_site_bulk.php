<?php
use Sitewright\Core\{Config, Crypto, Jobs, SiteAudit, SiteAuditController, SiteBulk, SiteBulkController};

// Several workers share one queue: at most N site audits run at once, the rest wait in order and say where they are; one action can be queued for many sites.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey());
seedAdmin('root', 'root passphrase long here', 'admin'); seedAdmin('ed', 'editor passphrase long here', 'editor');
$srv = startServer(['SW_APP_KEY' => Config::get('app_key')]); $base = $srv['base'];
$claim = (function () { $m = new ReflectionMethod(Jobs::class, 'claim'); $m->setAccessible(true); return fn () => $m->invoke(null); })();
$reset = function () use ($db) { foreach (['sites', 'audits', 'jobs', 'watch_items', 'site_discourse', 'site_piwigo', 'site_profile', 'site_expiry', 'rate_limits', 'seo_analysis'] as $t) { $db->query("TRUNCATE sw_$t"); } };
$site = fn (string $n, int $plugin = 0) => (int)$db->insert('sites', ['name' => $n, 'base_url' => "https://$n.example", 'secret_enc' => '', 'sync_enabled' => $plugin]);
$jobs = fn (string $type, string $status) => (int)$db->fetchOne('SELECT COUNT(*) n FROM sw_jobs WHERE type = :t AND status = :s', ['t' => $type, 's' => $status])['n'];

test('the job picker lets at most "Site audits at once" audits run; other jobs behind them still run; a finished audit frees a slot for the next one in line', function () use ($reset, $db, $claim, $jobs) {
    $reset(); Config::set('audit', Config::get('audit') + []); $audit = Config::get('audit'); $audit['max_concurrent'] = 2; Config::set('audit', $audit);
    $a = []; foreach (range(1, 4) as $i) { $a[] = Jobs::enqueue('site_audit', ['audit_id' => $i], null, 0, 1); } $mail = Jobs::enqueue('alert', ['x' => 1], null, 0, 1);
    $c1 = $claim(); $c2 = $claim(); eq([$c1['id'], $c2['id']], [$a[0], $a[1]], 'the first two audits start, in order');
    $c3 = $claim(); eq($c3['id'], $mail, 'the third audit must wait, but the job queued behind it is not blocked'); eq($claim(), null, 'nothing else may start: both slots are taken');
    eq($jobs('site_audit', 'running'), 2); eq($jobs('site_audit', 'queued'), 2);
    $db->query("UPDATE sw_jobs SET status = 'done' WHERE id = :i", ['i' => $a[0]]); $c4 = $claim(); eq($c4['id'], $a[2], 'a free slot goes to the audit that has waited longest'); eq($claim(), null);
    eq((int)$db->fetchOne("SELECT IS_FREE_LOCK('sitewright_claim') f")['f'], 1, 'the claim lock is always released');
    $audit['max_concurrent'] = 5; Config::set('audit', $audit); eq($claim()['id'], $a[3], 'raising the limit lets the next one start at once');
});

test('the audit page knows how many audits are running and waiting and each waiting audit\'s place in line; starting one says where it is', function () use ($reset, $db, $site, $claim) {
    $reset(); $audit = Config::get('audit'); $audit['max_concurrent'] = 1; Config::set('audit', $audit);
    $ids = []; $sid = []; foreach (['a', 'b', 'c'] as $n) { $s = $site($n); $sid[$n] = $s; $r = call(SiteAuditController::class, 'start', ['method' => 'POST', 'body' => ['project_id' => $s]], []); eq($r['status'], 202); $ids[$n] = $r; }
    ok(str_contains($ids['a']['json']['message'], 'number 1 in line') && $ids['a']['json']['data']['position'] === 1, $ids['a']['json']['message']);
    eq($ids['c']['json']['data']['position'], 3); ok(str_contains($ids['c']['json']['message'], 'number 3 in line (0 running, limit 1)'), $ids['c']['json']['message']);
    $claimed = $claim(); eq($claimed['type'], 'site_audit'); $db->query("UPDATE sw_audits SET status = 'running' WHERE job_id = :j", ['j' => $claimed['id']]);
    eq(SiteAudit::queueState(), ['running' => 1, 'waiting' => 2, 'limit' => 1]); eq(array_values(SiteAudit::positions()), [1, 2], 'the one that started is no longer in line');
    $l = call(SiteAuditController::class, 'list', [], []); $d = $l['json']['data']; eq($d['queue'], ['running' => 1, 'waiting' => 2, 'limit' => 1]);
    $by = array_column($d['audits'], null, 'status'); eq($by['running']['position'], null); $waiting = array_values(array_filter($d['audits'], fn ($x) => $x['status'] === 'queued')); eq(array_column($waiting, 'position'), [2, 1], 'newest first in the list: the later audit has the higher number');
    $again = call(SiteAuditController::class, 'start', ['method' => 'POST', 'body' => ['project_id' => $sid['c']]], []); eq($again['status'], 409, 'a site with an audit already waiting cannot queue a second one');
});

test('bulk: each action queues work for the sites it applies to and says why it skipped the others; nothing is queued twice while it is still waiting', function () use ($reset, $db, $site, $jobs) {
    $reset(); $s1 = $site('one', 1); $s2 = $site('two'); $s3 = $site('three');
    $r = SiteBulk::run('audit', null, null); eq([$r['queued'], $r['skipped'], $r['unknown']], [3, [], 0]); eq($jobs('site_audit', 'queued'), 3);
    $r = SiteBulk::run('audit', [$s1, $s2], null); eq($r['queued'], 0); eq(count($r['skipped']), 2); ok(str_contains($r['skipped'][0]['reason'], 'already waiting or running'), $r['skipped'][0]['reason']);
    $r = SiteBulk::run('seo', [$s1, $s2, 9999], null); eq([$r['queued'], $r['unknown']], [2, 1]); eq($jobs('site_seo', 'queued'), 2); eq(SiteBulk::run('seo', [$s1], null)['queued'], 0);
    $r = SiteBulk::run('profile', null, null); eq($r['queued'], 3); eq(SiteBulk::run('profile', null, null)['queued'], 0);
    $r = SiteBulk::run('expiry', null, null); eq($r['queued'], 3);
    $r = SiteBulk::run('sync', null, null); eq($r['queued'], 1, 'only the site with the plugin'); eq(array_column($r['skipped'], 'reason'), ['this site does not use the plugin', 'this site does not use the plugin']); eq(SiteBulk::run('sync', null, null)['queued'], 0);
    $r = SiteBulk::run('watch', [$s1, $s2], 7); eq($r['queued'], 2); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_watch_items')['n'], 2); $w = $db->fetchOne('SELECT project_id, url, label, interval_hours FROM sw_watch_items WHERE project_id = :p', ['p' => $s1]); eq([$w['url'], $w['label'], (int)$w['interval_hours']], ['https://one.example', 'one home page', 24]);
    $r = SiteBulk::run('watch', [$s1, $s3], 7); eq([$r['queued'], count($r['skipped'])], [1, 1]); ok(str_contains($r['skipped'][0]['reason'], 'already on the watchlist'));
    $w = Config::get('watch'); $w['max_items'] = 3; Config::set('watch', $w); $s4 = $site('four'); $r = SiteBulk::run('watch', [$s4], 7); eq($r['queued'], 0); ok(str_contains($r['skipped'][0]['reason'], 'watchlist is full'), $r['skipped'][0]['reason']);
    $r = SiteBulk::run('connectors', null, null); eq($r['queued'], 0); eq(count($r['skipped']), 4);
    $db->query("INSERT INTO sw_site_discourse (site_id, api_user, key_enc) VALUES ($s2, 'a', 'x')"); $db->query("INSERT INTO sw_site_piwigo (site_id, key_enc) VALUES ($s3, 'x')");
    $r = SiteBulk::run('connectors', null, null); eq($r['queued'], 2); eq([$jobs('discourse_sync', 'queued'), $jobs('piwigo_sync', 'queued')], [1, 1]);
    throws(Sitewright\Core\ResponseException::class, fn () => SiteBulk::run('nonsense', null, null)); throws(Sitewright\Core\ResponseException::class, fn () => SiteBulk::run('audit', range(1, 501), null));
});

test('the SEO analysis job analyses the site\'s home page and stores it under that site; a page that cannot be read fails the job with the reason, not the whole queue', function () use ($reset, $db, $site) {
    $reset(); $s = $site('seo'); $html = '<!doctype html><html lang="en"><head><title>A reasonable title for the home page of this site</title><meta name="description" content="A sensible description of the page that is long enough to count as a description for search results to show."></head><body><h1>Hello</h1><p>Some words here.</p></body></html>';
    fakeWeb(['https://seo.example' => [200, ['Content-Type' => 'text/html'], $html], 'https://seo.example/' => [200, ['Content-Type' => 'text/html'], $html]]);
    $r = SiteBulk::handleSeoJob(['site_id' => $s]); eq($r['message'], 'Analysed'); $row = $db->fetchOne('SELECT project_id, url, analysis_type, score FROM sw_seo_analysis'); eq([(int)$row['project_id'], $row['analysis_type']], [$s, 'site']); ok((int)$row['score'] > 0 && str_contains($row['url'], 'seo.example'), json_encode($row));
    fakeWeb(['https://seo.example' => [500, [], 'down'], 'https://seo.example/' => [500, [], 'down']]); throws(Sitewright\Core\JobFailedException::class, fn () => SiteBulk::handleSeoJob(['site_id' => $s]));
    throws(Sitewright\Core\JobFailedException::class, fn () => SiteBulk::handleSeoJob(['site_id' => 99999]));
});

test('API: administrators only; "all sites" or a chosen list; bad input is refused', function () use ($reset, $db, $site, $base) {
    $reset(); $a = $site('x1'); $b = $site('x2'); $ed = new TestHttp($base); eq($ed->login('ed', 'editor passphrase long here')['status'], 200); eq($ed->api('POST', '/api/sites/bulk', ['action' => 'audit', 'all' => true])['status'], 403);
    $c = SiteBulkController::class;
    $r = call($c, 'run', ['method' => 'POST', 'body' => ['action' => 'audit', 'all' => true]], []); eq($r['status'], 202); eq($r['json']['data']['queued'], 2); ok(str_contains($r['json']['message'], '2 queued'), $r['json']['message']);
    $r = call($c, 'run', ['method' => 'POST', 'body' => ['action' => 'seo', 'site_ids' => [$a, 'junk', -3, 0]]], []); eq($r['json']['data']['queued'], 1);
    foreach ([['action' => 'seo'], ['action' => 'seo', 'site_ids' => []], ['action' => 'seo', 'site_ids' => ['x']], ['action' => 'nope', 'all' => true], ['all' => true]] as $bad) { eq(call($c, 'run', ['method' => 'POST', 'body' => $bad], [])['status'], 400, json_encode($bad)); }
    $r = call($c, 'run', ['method' => 'POST', 'body' => ['action' => 'audit', 'all' => true]], []); eq([$r['json']['data']['queued'], count($r['json']['data']['skipped'])], [0, 2]); ok(str_contains($r['json']['message'], 'Nothing was queued, 2 skipped'), $r['json']['message']);
});
