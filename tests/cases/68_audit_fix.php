<?php
use Sitewright\Core\{AuditFix, Config, Crypto, Database, Jobs, Remedies, ResponseException, SiteAudit, SiteSync};

// One-click fixes from audit findings: redirect rules and the plugin's site fixes. Every refusal, idempotency, and what is (not) sent.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey());
$B = 'https://p.example/?rest_route=/sitewright/v1'; $json = fn ($d, int $s = 200) => [$s, ['Content-Type' => 'application/json'], json_encode($d)];
$ed = ['id' => 5, 'username' => 'ed', 'role' => 'editor'];
$reset = function (string $base = 'https://p.example') use ($db) {
    foreach (['sites', 'audits', 'audit_issues', 'redirections', 'audit_log', 'site_profile'] as $t) { $db->query("TRUNCATE sw_$t"); }
    $id = (int)$db->insert('sites', ['name' => 'P', 'base_url' => $base, 'secret_enc' => 'x', 'plugin_version' => '1.5.0']); $db->update('sites', ['secret_enc' => Crypto::encrypt('s3cret', "site:$id")], ['id' => $id]);
    $a = (int)$db->insert('audits', ['project_id' => $id, 'base_url' => $base, 'status' => 'done', 'summary' => json_encode(['fix_once' => [['code' => 'broken_link', 'target' => "$base/old-page", 'pages' => 3, 'suggestion' => ['target' => '/new-page', 'score' => 90, 'reason' => 'x']]]])]);
    return [$id, $a];
};
$issue = fn (int $a, string $code, string $url, string $detail) => $db->insert('audit_issues', ['audit_id' => $a, 'code' => $code, 'severity' => 'medium', 'url' => $url, 'detail' => $detail]);
$rulesOf = fn () => $db->fetchAll('SELECT source_url, target_url, redirect_type, project_id FROM sw_redirections ORDER BY source_url');
/** The site as it answers now, without following redirects: path => [status, location]. */
$live = fn (array $m) => array_combine(array_map(fn ($p) => 'https://p.example' . $p, array_keys($m)), array_map(fn ($v) => [$v[0], isset($v[1]) ? ['Location' => $v[1]] : [], ''], $m));
/** A plugin with a settable state; records what it was sent. $pages: more of the fake web (probe answers). */
$wp = function (?array &$sent = null, array $state = [], int $postStatus = 200, array $pages = []) use ($B, $json) {
    $sent = []; $st = $state + ['headers' => ['nosniff' => false, 'frame' => false, 'referrer' => false, 'hsts' => false], 'upgrade_insecure' => false, 'social' => false, 'robots_sitemap' => false, 'search_visible' => false, 'seo_plugin' => 'none', 'robots_physical_file' => false, 'core_sitemaps' => true, 'https' => true];
    fakeWeb($pages + ["$B/site-fixes" => function ($r) use ($json, &$sent, &$st, $postStatus) {
        if ($r['method'] === 'POST') {
            if ($postStatus !== 200) { return $json(['code' => 'sitewright_not_approved', 'message' => 'The site owner has not approved sharing this'], $postStatus); }
            $p = json_decode($r['body'], true); $sent[] = $p;
            foreach ($p['headers'] ?? [] as $k => $v) { $st['headers'][$k] = $v; }
            foreach (['upgrade_insecure', 'social', 'robots_sitemap', 'search_visible'] as $k) { if (isset($p[$k])) { $st[$k] = $p[$k]; } }
        }
        $out = $st; if ($st['https'] === false) { $out['upgrade_insecure'] = false; $out['headers']['hsts'] = false; }   // as the plugin reports it: not in force without https
        return $json($out);
    }]);
};

test('redirect: two chain findings create two 301 rules to the LAST hop, scoped to the site, and the site is marked for sync', function () use ($reset, $issue, $rulesOf, $db, $ed, $live) {
    [$id, $a] = $reset(); $issue($a, 'redirect_chain', 'https://p.example/a', 'https://p.example/a → https://p.example/b → https://p.example/c'); $issue($a, 'redirect_chain', 'https://p.example/x', 'https://p.example/x → https://p.example/y → https://p.example/z → https://p.example/final');
    $db->query('UPDATE sw_sites SET sync_enabled = 1, sync_requested = 0');
    fakeWeb($live(['/a' => [301, '/b'], '/b' => [301, 'https://p.example/c'], '/x' => [308, '/y'], '/y' => [301, '/z'], '/z' => [301, '/final']]));
    $r = AuditFix::run($a, 'redirect', ['urls' => ['https://p.example/a', 'https://p.example/x']], $ed);
    eq([$r['done'], $r['skipped']], [2, 0]);
    eq($rulesOf(), [['source_url' => '/a', 'target_url' => 'https://p.example/c', 'redirect_type' => '301', 'project_id' => $id], ['source_url' => '/x', 'target_url' => 'https://p.example/final', 'redirect_type' => '301', 'project_id' => $id]]);
    eq((int)$db->fetchOne('SELECT sync_requested s FROM sw_sites')['s'], 1, 'markDirty ran');
});
test('redirect pressed twice: no new rules, skipped 2, nothing marked dirty', function () use ($reset, $issue, $db, $ed, $live) {
    [$id, $a] = $reset(); fakeWeb($live(['/a' => [301, '/b'], '/b' => [301, '/c'], '/x' => [301, '/y'], '/y' => [301, '/z']])); $issue($a, 'redirect_chain', 'https://p.example/a', 'https://p.example/a → https://p.example/b → https://p.example/c'); $issue($a, 'redirect_chain', 'https://p.example/x', 'https://p.example/x → https://p.example/y → https://p.example/z');
    $u = ['urls' => ['https://p.example/a', 'https://p.example/x']]; AuditFix::run($a, 'redirect', $u, $ed); $db->query('UPDATE sw_sites SET sync_requested = 0');
    $r = AuditFix::run($a, 'redirect', $u, $ed); eq([$r['done'], $r['skipped']], [0, 2]);
    eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_redirections')['n'], 2); eq((int)$db->fetchOne('SELECT sync_requested s FROM sw_sites')['s'], 0);
});
test('redirect: broken link uses the audit\'s stored suggestion (still missing on the site); redirected_link has no fix; the request never supplies a target; other hosts and unknown findings are skipped', function () use ($reset, $issue, $rulesOf, $ed, $live) {
    [$id, $a] = $reset(); fakeWeb($live(['/old-page' => [404]]));
    $issue($a, 'broken_link', 'https://p.example/blog', 'Links to https://p.example/old-page (HTTP 404)'); $issue($a, 'broken_link', 'https://p.example/blog2', 'Links to https://p.example/other-gone (HTTP 404)');
    $issue($a, 'redirected_link', 'https://p.example/home', 'Links to https://p.example/moved, which redirects to https://p.example/landing'); $issue($a, 'redirect_chain', 'https://p.example/ext', 'https://p.example/ext → https://evil.example/a → https://evil.example/b');
    $r = AuditFix::run($a, 'redirect', ['urls' => ['https://p.example/blog', 'https://p.example/blog2', 'https://p.example/home', 'https://p.example/ext', 'https://p.example/nothing'], 'target' => 'https://evil.example/', 'target_url' => 'https://evil.example/'], $ed);
    eq([$r['done'], $r['skipped']], [1, 4]);
    eq(array_column($rulesOf(), 'target_url', 'source_url'), ['/old-page' => '/new-page']);
});
test('a viewer is refused with 403 and nothing changes; an unknown audit is 404; an unknown action and a mismatched code are 400', function () use ($reset, $issue, $db, $ed) {
    [$id, $a] = $reset(); $issue($a, 'redirect_chain', 'https://p.example/a', 'https://p.example/a → https://p.example/b → https://p.example/c');
    $e = throws(ResponseException::class, fn () => AuditFix::run($a, 'redirect', ['urls' => ['https://p.example/a']], ['role' => 'viewer'])); eq($e->status, 403);
    eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_redirections')['n'], 0);
    eq(throws(ResponseException::class, fn () => AuditFix::run(99999, 'redirect', ['urls' => ['x']], $ed))->status, 404);
    eq(throws(ResponseException::class, fn () => AuditFix::run($a, 'format_disk', [], $ed))->status, 400);
    eq(throws(ResponseException::class, fn () => AuditFix::run($a, 'plugin_headers', ['code' => 'thin_content'], $ed))->status, 400);
    eq(throws(ResponseException::class, fn () => AuditFix::run($a, 'redirect', ['code' => 'hdr_nosniff', 'urls' => ['https://p.example/a']], $ed))->status, 400);
});
test('a site without the plugin (sync off) or an audit without a site is refused; no web call is made', function () use ($reset, $db, $wp, $ed) {
    [$id, $a] = $reset(); $wp($sent); $db->query('UPDATE sw_sites SET sync_enabled = 0');
    $e = throws(ResponseException::class, fn () => AuditFix::run($a, 'plugin_social', [], $ed)); eq($e->status, 409); ok(str_contains($e->body, 'does not use the Sitewright plugin'), $e->body); eq($sent, []);
    $db->query('UPDATE sw_sites SET sync_enabled = 1, secret_enc = \'\''); eq(throws(ResponseException::class, fn () => AuditFix::run($a, 'plugin_social', [], $ed))->status, 409);
    $db->query('UPDATE sw_audits SET project_id = 0'); eq(throws(ResponseException::class, fn () => AuditFix::run($a, 'plugin_social', [], $ed))->status, 404);
});
test('a platform that is not WordPress is refused for plugin fixes', function () use ($reset, $db, $wp, $ed) {
    [$id, $a] = $reset(); $db->query('UPDATE sw_sites SET sync_enabled = 1'); $db->insert('site_profile', ['site_id' => $id, 'field' => 'platform', 'value' => 'Shopify', 'updated_at' => gmdate('Y-m-d H:i:s')]); $wp($sent);
    eq(throws(ResponseException::class, fn () => AuditFix::run($a, 'plugin_social', [], $ed))->status, 409); eq($sent, []);
});
test('the plugin refusing with 403 becomes the "Site fixes" sentence (409)', function () use ($reset, $db, $wp, $ed) {
    [$id, $a] = $reset(); $db->query('UPDATE sw_sites SET sync_enabled = 1'); $wp($sent, [], 403);
    $e = throws(ResponseException::class, fn () => AuditFix::run($a, 'plugin_search_visibility', [], $ed)); eq($e->status, 409);
    ok(str_contains($e->body, "The site owner has not ticked 'Site fixes' in WordPress, Settings, Sitewright"), $e->body);
    eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_audit_log')['n'], 0, 'a refusal is not logged as a success');
});
test('plugin_headers sends ONLY the header of the finding pressed; HSTS only when confirmed; no finding named is 400', function () use ($reset, $db, $wp, $ed) {
    [$id, $a] = $reset(); $db->query('UPDATE sw_sites SET sync_enabled = 1');
    foreach (['hdr_nosniff' => 'nosniff', 'hdr_frame' => 'frame', 'hdr_referrer' => 'referrer'] as $code => $key) {
        $wp($sent); $r = AuditFix::run($a, 'plugin_headers', ['code' => $code, 'hsts' => true, 'confirm_hsts' => true], $ed);
        eq($sent, [['headers' => [$key => true]]], $code); eq([$r['done'], $r['skipped']], [1, 0]);
    }
    $wp($sent); eq(throws(ResponseException::class, fn () => AuditFix::run($a, 'plugin_headers', [], $ed))->status, 400); eq($sent, []);
    $e = throws(ResponseException::class, fn () => AuditFix::run($a, 'plugin_headers', ['code' => 'hdr_hsts'], $ed)); eq($e->status, 409); eq($sent, [], 'nothing sent without confirmation');
    $e = throws(ResponseException::class, fn () => AuditFix::run($a, 'plugin_headers', ['code' => 'hdr_hsts', 'confirm_hsts' => 'yes'], $ed)); eq($e->status, 409);
    $r = AuditFix::run($a, 'plugin_headers', ['code' => 'hdr_hsts', 'confirm_hsts' => true], $ed); eq($sent, [['headers' => ['hsts' => true]]]); eq($r['done'], 1);
});
test('https-only fixes are refused on an http site, before anything is sent', function () use ($reset, $db, $wp, $ed) {
    [$id, $a] = $reset('http://p.example'); $db->query('UPDATE sw_sites SET sync_enabled = 1'); $wp($sent);
    foreach ([['plugin_upgrade_insecure', []], ['plugin_headers', ['code' => 'hdr_hsts', 'confirm_hsts' => true]]] as [$act, $p]) { $e = throws(ResponseException::class, fn () => AuditFix::run($a, $act, $p, $ed)); eq($e->status, 409); ok(str_contains($e->body, 'not served over https'), $e->body); }
    eq($sent, []);
});
test('each plugin action sends only its own key and reports what took; a physical robots.txt is said so', function () use ($reset, $db, $wp, $ed) {
    [$id, $a] = $reset(); $db->query('UPDATE sw_sites SET sync_enabled = 1');
    foreach ([['plugin_upgrade_insecure', ['upgrade_insecure' => true]], ['plugin_social', ['social' => true]], ['plugin_robots_sitemap', ['robots_sitemap' => true]], ['plugin_search_visibility', ['search_visible' => true]]] as [$act, $body]) {
        $wp($sent); $r = AuditFix::run($a, $act, [], $ed); eq($sent, [$body], $act); eq([$r['done'], $r['skipped']], [1, 0], $act);
    }
    $wp($sent, ['robots_physical_file' => true]); $r = AuditFix::run($a, 'plugin_robots_sitemap', [], $ed); eq([$r['done'], $r['skipped']], [0, 1]); ok(str_contains($r['message'], 'real robots.txt file'), $r['message']);
    $wp($sent, ['seo_plugin' => 'yoast']); $r = AuditFix::run($a, 'plugin_social', [], $ed); ok(str_contains($r['message'], 'yoast'), $r['message']);
});
test('an audit-log entry per success, with no body, secret or signature in the log or the result', function () use ($reset, $issue, $db, $wp, $ed, $live) {
    [$id, $a] = $reset(); $db->query('UPDATE sw_sites SET sync_enabled = 1'); $issue($a, 'redirect_chain', 'https://p.example/a', 'https://p.example/a → https://p.example/b → https://p.example/c');
    $wp($sent, [], 200, $live(['/a' => [301, '/b'], '/b' => [301, '/c']])); $r1 = AuditFix::run($a, 'plugin_social', [], $ed); $r2 = AuditFix::run($a, 'redirect', ['urls' => ['https://p.example/a']], $ed);
    $log = $db->fetchAll("SELECT user_id, username, action, detail FROM sw_audit_log WHERE action = 'audit_fix' ORDER BY id");
    eq(count($log), 2); eq([(int)$log[0]['user_id'], $log[0]['username'], $log[0]['detail']], [5, 'ed', 'P, plugin_social, done 1/skipped 0']); eq($log[1]['detail'], 'P, redirect, done 1/skipped 0');
    foreach ([json_encode($log), json_encode($r1), json_encode($r2)] as $out) { foreach (['s3cret', 'X-Sitewright', 'social":true', 'secret_enc'] as $bad) { ok(!str_contains($out, $bad), "$bad leaked"); } }
});

test('a sync stores the consent map the plugin reports; contextFor reads it; unknown means nothing ticked; https comes from the base URL', function () use ($reset, $db, $json) {
    [$id, $a] = $reset(); $db->query('UPDATE sw_sites SET sync_enabled = 1');
    eq(Remedies::contextFor($id, 'editor')['features'], [], 'never synced: nothing ticked'); ok(Remedies::contextFor($id, 'editor')['https']);
    $B = 'https://p.example/?rest_route=/sitewright/v1';
    fakeWeb(["$B/status" => $json(['plugin_version' => '1.5.0', 'features' => ['site_fixes' => true, 'visits' => false, 'bogus' => 'yes']]), "$B/404s&since_seq=0&limit=500" => $json(['items' => [], 'max_seq' => 0]), "$B/redirects" => $json(['ok' => true])]);
    SiteSync::handleJob(['site_id' => $id]);
    eq(json_decode($db->fetchOne('SELECT features f FROM sw_sites')['f'], true), ['site_fixes' => true, 'visits' => false]);
    $c = Remedies::contextFor($id, 'editor'); eq($c['features'], ['site_fixes' => true]);
    $f = Remedies::for('hdr_nosniff', $c)['fix']; ok($f['available'], json_encode($f));
    $db->query("UPDATE sw_sites SET base_url = 'http://p.example'"); $c = Remedies::contextFor($id, 'editor'); ok(!$c['https']);
    foreach (['mixed_content', 'hdr_hsts'] as $code) { $f = Remedies::for($code, $c)['fix']; ok(!$f['available'] && $f['why_not'] === 'This site is not served over https, so this fix would break it', "$code: " . json_encode($f)); }
    ok(Remedies::for('hdr_nosniff', $c)['fix']['available'], 'the plain headers are fine on http');
});

test('redirect safety: other audit/site findings, protocol-relative and backslash targets, self and opposing redirects make no rule; a normal chain still does', function () use ($reset, $issue, $rulesOf, $db, $ed, $live) {
    [$id, $a] = $reset(); fakeWeb($live(['/ok' => [301, '/m'], '/m' => [301, '/fine']]));
    $other = (int)$db->insert('audits', ['project_id' => $id, 'base_url' => 'https://p.example', 'status' => 'running', 'summary' => '{}']);
    $issue($other, 'redirect_chain', 'https://p.example/elsewhere', 'https://p.example/elsewhere → https://p.example/m → https://p.example/n');
    $r = AuditFix::run($a, 'redirect', ['urls' => ['https://p.example/elsewhere']], $ed); eq([$r['done'], $r['skipped']], [0, 1], 'a finding of another audit');
    $issue($a, 'redirect_chain', 'https://p.example/e1', 'https://p.example/e1 → https://p.example/m → //evil.example/x');
    $issue($a, 'redirect_chain', 'https://p.example/e2', 'https://p.example/e2 → https://p.example/m → /\\evil.example/x');
    $issue($a, 'redirect_chain', 'https://p.example/e3', 'https://p.example/e3 → https://p.example/m → /ok\\bad');
    $r = AuditFix::run($a, 'redirect', ['urls' => ['https://p.example/e1', 'https://p.example/e2', 'https://p.example/e3']], $ed); eq([$r['done'], $r['skipped']], [0, 3]); eq($rulesOf(), []);
    $issue($a, 'redirect_chain', 'http://www.p.example/a', 'http://www.p.example/a → https://www.p.example/a → https://p.example/a');
    $r = AuditFix::run($a, 'redirect', ['urls' => ['http://www.p.example/a']], $ed); eq([$r['done'], $r['skipped']], [0, 1]); ok(str_contains($r['message'], 'itself'), $r['message']); eq($rulesOf(), []);
    $db->insert('redirections', ['project_id' => $id, 'source_url' => '/b', 'target_url' => '/a', 'redirect_type' => '301', 'status' => 'active']);
    $issue($a, 'redirect_chain', 'https://p.example/a', 'https://p.example/a → https://p.example/x → https://p.example/B/');
    $r = AuditFix::run($a, 'redirect', ['urls' => ['https://p.example/a']], $ed); eq([$r['done'], $r['skipped']], [0, 1], 'B already goes to A'); eq(count($rulesOf()), 1);
    $issue($a, 'redirect_chain', 'https://p.example/ok', 'https://p.example/ok → https://p.example/m → https://p.example/fine');
    $r = AuditFix::run($a, 'redirect', ['urls' => ['https://p.example/ok']], $ed); eq([$r['done'], $r['skipped']], [1, 0]);
});

test('redirect: the source is asked again first; a temporary (302/303/307) step, a page that works again, a changed chain or an unreachable site makes no rule', function () use ($reset, $issue, $rulesOf, $ed, $live) {
    [$id, $a] = $reset();
    $chain = fn (string $p) => $issue($a, 'redirect_chain', "https://p.example/$p", "https://p.example/$p → https://p.example/$p-2 → https://p.example/end");
    foreach (['members', 'latest', 'back', 'moved', 'down', 'good'] as $p) { $chain($p); }
    $web = $live(['/members' => [302, '/login/?redirect_to=/members/'], '/latest' => [301, '/latest-2'], '/latest-2' => [307, '/end'], '/back' => [200], '/moved' => [301, '/elsewhere'], '/elsewhere' => [200],
        '/good' => [301, '/good-2'], '/good-2' => [308, 'https://p.example/end']]);
    $web['https://p.example/down'] = new \Sitewright\Core\FetchException('Connection refused');
    fakeWeb($web);
    $r = AuditFix::run($a, 'redirect', ['code' => 'redirect_chain'], $ed);
    eq([$r['done'], $r['skipped']], [1, 5]); eq(array_column($rulesOf(), 'target_url', 'source_url'), ['/good' => 'https://p.example/end']);
    ok(str_contains($r['message'], 'temporary redirect') && str_contains($r['message'], 'could not be checked'), $r['message']);
    foreach ($GLOBALS['__calls'] as $c) { ok(!str_contains($c['url'], 'login'), 'never follows a redirect while checking'); }
});
test('redirect: a broken link whose page works again (200) is not redirected away; a target with a query is refused', function () use ($reset, $issue, $rulesOf, $db, $ed, $live) {
    [$id, $a] = $reset(); fakeWeb($live(['/old-page' => [200]]));
    $issue($a, 'broken_link', 'https://p.example/blog', 'Links to https://p.example/old-page (HTTP 404)');
    $r = AuditFix::run($a, 'redirect', ['code' => 'broken_link'], $ed); eq([$r['done'], $r['skipped']], [0, 1]); eq($rulesOf(), []);
    $issue($a, 'redirect_chain', 'https://p.example/q', 'https://p.example/q → https://p.example/q2 → https://p.example/end?ref=1');
    fakeWeb($live(['/q' => [301, '/q2'], '/q2' => [301, '/end?ref=1']]));
    $r = AuditFix::run($a, 'redirect', ['code' => 'redirect_chain'], $ed); eq([$r['done'], $r['skipped']], [0, 1]); eq($rulesOf(), []);
});
test('redirect: only the newest finished audit of the site can make rules', function () use ($reset, $issue, $db, $ed, $live) {
    [$id, $a] = $reset(); $issue($a, 'redirect_chain', 'https://p.example/a', 'https://p.example/a → https://p.example/b → https://p.example/c');
    $db->insert('audits', ['project_id' => $id, 'base_url' => 'https://p.example', 'status' => 'done', 'summary' => '{}']);
    fakeWeb($live(['/a' => [301, '/b'], '/b' => [301, '/c']]));
    $e = throws(ResponseException::class, fn () => AuditFix::run($a, 'redirect', ['code' => 'redirect_chain'], $ed)); eq($e->status, 409); ok(str_contains($e->body, 'This audit is out of date. Run the audit again.'), $e->body);
    eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_redirections')['n'], 0);
});
test('redirect: a detail that filled its column is skipped; the shortened "A → … → Z" form uses its last address', function () use ($reset, $issue, $rulesOf, $ed, $live) {
    [$id, $a] = $reset();
    $issue($a, 'redirect_chain', 'https://p.example/long', mb_substr('https://p.example/long → https://p.example/' . str_repeat('x', 600), 0, 500));
    $issue($a, 'redirect_chain', 'https://p.example/s', 'https://p.example/s → … → https://p.example/end');
    fakeWeb($live(['/long' => [301, '/x'], '/s' => [301, '/s1'], '/s1' => [301, '/s2'], '/s2' => [301, '/end']]));
    $r = AuditFix::run($a, 'redirect', ['code' => 'redirect_chain'], $ed); eq([$r['done'], $r['skipped']], [1, 1]);
    eq(array_column($rulesOf(), 'target_url', 'source_url'), ['/s' => 'https://p.example/end']);
});
test('redirect: the self-check compares the path only, and two opposing findings in one press make only the first rule', function () use ($reset, $issue, $rulesOf, $ed, $live) {
    [$id, $a] = $reset();
    $issue($a, 'redirect_chain', 'https://p.example/one', 'https://p.example/one → https://p.example/m → https://p.example/two');
    $issue($a, 'redirect_chain', 'https://p.example/two', 'https://p.example/two → https://p.example/m2 → https://p.example/one');
    $issue($a, 'redirect_chain', 'https://p.example/self', 'https://p.example/self → https://p.example/m3 → https://p.example/SELF/');
    fakeWeb($live(['/one' => [301, '/m'], '/m' => [301, '/two'], '/two' => [301, '/m2'], '/m2' => [301, '/one'], '/self' => [301, '/m3'], '/m3' => [301, '/SELF/']]));
    $r = AuditFix::run($a, 'redirect', ['code' => 'redirect_chain'], $ed); eq([$r['done'], $r['skipped']], [1, 2]);
    eq(array_column($rulesOf(), 'target_url', 'source_url'), ['/one' => 'https://p.example/two']);
});
test('redirect without urls: the server takes the next 50 findings that have no rule, says how many remain, and the next press does the rest', function () use ($reset, $issue, $db, $ed, $live) {
    [$id, $a] = $reset(); $m = [];
    for ($n = 0; $n < 52; $n++) { $issue($a, 'redirect_chain', "https://p.example/p$n", "https://p.example/p$n → https://p.example/m$n → https://p.example/final"); $m["/p$n"] = [301, "/m$n"]; $m["/m$n"] = [301, '/final']; }
    fakeWeb($live($m));
    $r = AuditFix::run($a, 'redirect', ['code' => 'redirect_chain'], $ed); eq([$r['done'], $r['skipped'], $r['remaining']], [50, 0, 2]); ok(str_contains($r['message'], '2 more: press again'), $r['message']);
    $r = AuditFix::run($a, 'redirect', ['code' => 'redirect_chain'], $ed); eq([$r['done'], $r['skipped'], $r['remaining']], [2, 0, 0]); ok(!str_contains($r['message'], 'press again'), $r['message']);
    eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_redirections')['n'], 52);
    $r = AuditFix::run($a, 'redirect', ['code' => 'redirect_chain'], $ed); eq([$r['done'], $r['skipped']], [0, 0]);
    eq(throws(ResponseException::class, fn () => AuditFix::run($a, 'redirect', [], $ed))->status, 400, 'no urls and no code');
});
test('the real sameSiteTarget guard refuses protocol-relative and backslash targets on its own', function () {
    foreach (['//evil.example/x', '/\\evil.example/x', '/ok\\bad', 'https://evil.example/', 'javascript:alert(1)'] as $bad) { ok(!AuditFix::sameSiteTarget($bad, 'https://p.example'), $bad); }
    foreach (['/fine', 'https://p.example/x', 'https://www.p.example/x'] as $good) { ok(AuditFix::sameSiteTarget($good, 'https://p.example'), $good); }
});
test('a plugin older than 1.5.0 is told to update (409, nothing sent); a 404 from /site-fixes says the same', function () use ($reset, $db, $wp, $ed, $B, $json) {
    $why = 'Update the Sitewright plugin on this site to version 1.5.0 or newer to use this fix.';
    [$id, $a] = $reset(); $db->query("UPDATE sw_sites SET sync_enabled = 1, plugin_version = '1.4.3'"); $wp($sent);
    $e = throws(ResponseException::class, fn () => AuditFix::run($a, 'plugin_social', [], $ed)); eq($e->status, 409); ok(str_contains($e->body, $why), $e->body); eq($sent, []);
    $db->query("UPDATE sw_sites SET plugin_version = NULL"); eq(throws(ResponseException::class, fn () => AuditFix::run($a, 'plugin_social', [], $ed))->status, 409);
    $db->query("UPDATE sw_sites SET plugin_version = '1.5.0'"); fakeWeb(["$B/site-fixes" => [404, [], 'nope']]);
    $e = throws(ResponseException::class, fn () => AuditFix::run($a, 'plugin_social', [], $ed)); eq($e->status, 409); ok(str_contains($e->body, $why), $e->body);
});
test('robots_sitemap tells the truth when WordPress\'s own sitemap is off; search visibility already on says where the noindex comes from', function () use ($reset, $db, $wp, $ed) {
    [$id, $a] = $reset(); $db->query('UPDATE sw_sites SET sync_enabled = 1');
    $wp($sent, ['core_sitemaps' => false]); $r = AuditFix::run($a, 'plugin_robots_sitemap', [], $ed); eq([$r['done'], $r['skipped']], [0, 1]); ok(str_contains($r['message'], 'sitemap is off'), $r['message']);
    $wp($sent, ['search_visible' => true]); $r = AuditFix::run($a, 'plugin_search_visibility', [], $ed); eq([$r['done'], $r['skipped']], [0, 1]); eq($sent, [], 'nothing to switch'); ok(str_contains($r['message'], 'already off'), $r['message']);
    $wp($sent, ['https' => false]); $r = AuditFix::run($a, 'plugin_upgrade_insecure', [], $ed); ok($r['done'] === 0 && str_contains($r['message'], 'does not see this site as https'), $r['message']);
});
test('the change applied but the confirming read failed: a success that says it could not confirm, not an error', function () use ($reset, $db, $ed, $B, $json) {
    [$id, $a] = $reset(); $db->query('UPDATE sw_sites SET sync_enabled = 1');
    fakeWeb(["$B/site-fixes" => fn ($r) => $r['method'] === 'POST' ? $json(['social' => true]) : [500, [], 'oops']]);
    $r = AuditFix::run($a, 'plugin_social', [], $ed); eq($r['message'], 'Applied. Could not confirm it; run the audit again.'); eq($r['done'], 1);
});
test('without migration 036 (no sites.features column) a sync still saves its status and the report context still loads', function () use ($reset, $db, $json) {
    [$id, $a] = $reset(); $db->query('UPDATE sw_sites SET sync_enabled = 1');
    $B = 'https://p.example/?rest_route=/sitewright/v1';
    fakeWeb(["$B/status" => $json(['plugin_version' => '1.5.0', 'features' => ['site_fixes' => true]]), "$B/404s&since_seq=0&limit=500" => $json(['items' => [], 'max_seq' => 0]), "$B/redirects" => $json(['ok' => true])]);
    $db->query('ALTER TABLE sw_sites DROP COLUMN features');
    try {
        SiteSync::handleJob(['site_id' => $id]);
        $s = $db->fetchOne('SELECT last_status, plugin_version FROM sw_sites'); eq([$s['last_status'], $s['plugin_version']], ['ok', '1.5.0']);
        $c = Remedies::contextFor($id, 'editor'); eq($c['features'], []); eq($c['plugin_version'], '1.5.0');
    } finally { $db->query('ALTER TABLE sw_sites ADD COLUMN features TEXT NULL DEFAULT NULL'); }
});
test('Review Focus 5: audit finds a chain, the fix makes a rule, the next audit (the rule in force) reports the chain fixed', function () use ($db, $ed) {
    foreach (['sites', 'audits', 'audit_issues', 'audit_pages', 'redirections', 'jobs', 'sitemaps', 'rate_limits'] as $t) { $db->query("TRUNCATE sw_$t"); }
    Config::set('limits.crawl_delay_ms', 0); Config::set('pagespeed.enabled', false); Config::set('sites.rdap_enabled', false);
    $id = (int)$db->insert('sites', ['name' => 'R', 'base_url' => 'https://r.example', 'secret_enc' => 'x', 'plugin_version' => '1.5.0']);
    $page = fn (string $t, string $b = '') => [200, ['Content-Type' => 'text/html'], "<!doctype html><html lang=\"en\"><head><title>$t</title></head><body><h1>$t</h1>$b<p>" . str_repeat('word ', 350) . '</p></body></html>'];
    $home = $page('Home', '<a href="/old">old</a>');
    $audit = function (array $web) use ($db, $id) { fakeWeb($web); SiteAudit::start($id, 'https://r.example', null); while (Jobs::runNext()) {} return $db->fetchOne('SELECT id, summary FROM sw_audits ORDER BY id DESC LIMIT 1'); };
    $chain = ['https://r.example/' => $home, 'https://r.example/old' => [301, ['Location' => '/mid'], ''], 'https://r.example/mid' => [301, ['Location' => '/new'], ''], 'https://r.example/new' => $page('New')];
    $first = $audit($chain);
    eq(1, (int)$db->fetchOne("SELECT COUNT(*) n FROM sw_audit_issues WHERE audit_id = :a AND code = 'redirect_chain'", ['a' => (int)$first['id']])['n']);
    fakeWeb($chain); $r = AuditFix::run((int)$first['id'], 'redirect', ['code' => 'redirect_chain'], $ed); eq($r['done'], 1, $r['message']);
    $rule = $db->fetchOne('SELECT source_url, target_url FROM sw_redirections'); eq([$rule['source_url'], $rule['target_url']], ['/old', 'https://r.example/new']);
    $second = $audit(['https://r.example/old' => [301, ['Location' => $rule['target_url']], '']] + $chain);   // the plugin now answers /old with one step
    eq(0, (int)$db->fetchOne("SELECT COUNT(*) n FROM sw_audit_issues WHERE audit_id = :a AND code = 'redirect_chain'", ['a' => (int)$second['id']])['n']);
    $s = json_decode((string)$second['summary'], true); eq($s['previous_audit_id'], (int)$first['id']); ok($s['fixed'] >= 1, json_encode($s));
});

test('redirect without urls: findings that fail the live check do not block the ones after them', function () use ($reset, $issue, $rulesOf, $ed, $live) {
    [$id, $a] = $reset(); $m = [];
    for ($n = 0; $n < 60; $n++) { $issue($a, 'redirect_chain', "https://p.example/p$n", "https://p.example/p$n → https://p.example/m$n → https://p.example/final"); $m["/p$n"] = [$n < 50 ? 302 : 301, "/m$n"]; $m["/m$n"] = [301, '/final']; }
    fakeWeb($live($m));
    $r = AuditFix::run($a, 'redirect', ['code' => 'redirect_chain'], $ed); eq([$r['done'], $r['skipped'], $r['remaining']], [10, 50, 0], $r['message']);
});

test('redirect fix on a Piwigo gallery with the plugin: addresses with the page in the query (index.php?/category/old) become rules; without the plugin they are still refused', function () use ($db, $reset, $issue, $rulesOf, $live, $ed) {
    $chain = ['/index.php?/category/old' => [301, '/index.php?/category/mid'], '/index.php?/category/mid' => [301, '/index.php?/category/final']];
    $d = 'https://p.example/index.php?/category/old → https://p.example/index.php?/category/mid → https://p.example/index.php?/category/final';
    [$id, $a] = $reset(); $db->query('TRUNCATE sw_site_piwigo_plugin'); fakeWeb($live($chain)); $issue($a, 'redirect_chain', 'https://p.example/index.php?/category/old', $d);
    $r = AuditFix::run($a, 'redirect', ['urls' => ['https://p.example/index.php?/category/old']], $ed); eq([$r['done'], $r['skipped']], [0, 1], 'no plugin: a query address is not redirected');
    Sitewright\Core\PiwigoPlugin::pair($id, str_repeat('ab', 32)); $db->query('UPDATE sw_site_piwigo_plugin SET fetched_at = NOW()');
    $r = AuditFix::run($a, 'redirect', ['urls' => ['https://p.example/index.php?/category/old']], $ed); eq([$r['done'], $r['skipped']], [1, 0], $r['message']);
    eq($rulesOf(), [['source_url' => '/index.php?/category/old', 'target_url' => 'https://p.example/index.php?/category/final', 'redirect_type' => '301', 'project_id' => $id]]);
    eq($db->fetchOne('SELECT fetched_at FROM sw_site_piwigo_plugin')['fetched_at'], null, 'the gallery is asked to take the new rule at the next scheduler pass');
});
