<?php
use Sitewright\Core\{AuditFix, Config, Crypto, Remedies, ResponseException, SiteSync};

// One-click fixes from audit findings: redirect rules and the plugin's site fixes. Every refusal, idempotency, and what is (not) sent.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey());
$B = 'https://p.example/?rest_route=/sitewright/v1'; $json = fn ($d, int $s = 200) => [$s, ['Content-Type' => 'application/json'], json_encode($d)];
$ed = ['id' => 5, 'username' => 'ed', 'role' => 'editor'];
$reset = function (string $base = 'https://p.example') use ($db) {
    foreach (['sites', 'audits', 'audit_issues', 'redirections', 'audit_log', 'site_profile'] as $t) { $db->query("TRUNCATE sw_$t"); }
    $id = (int)$db->insert('sites', ['name' => 'P', 'base_url' => $base, 'secret_enc' => 'x']); $db->update('sites', ['secret_enc' => Crypto::encrypt('s3cret', "site:$id")], ['id' => $id]);
    $a = (int)$db->insert('audits', ['project_id' => $id, 'base_url' => $base, 'status' => 'done', 'summary' => json_encode(['fix_once' => [['code' => 'broken_link', 'target' => "$base/old-page", 'pages' => 3, 'suggestion' => ['target' => '/new-page', 'score' => 90, 'reason' => 'x']]]])]);
    return [$id, $a];
};
$issue = fn (int $a, string $code, string $url, string $detail) => $db->insert('audit_issues', ['audit_id' => $a, 'code' => $code, 'severity' => 'medium', 'url' => $url, 'detail' => $detail]);
$rulesOf = fn () => $db->fetchAll('SELECT source_url, target_url, redirect_type, project_id FROM sw_redirections ORDER BY source_url');
/** A plugin with a settable state; records what it was sent. */
$wp = function (?array &$sent = null, array $state = [], int $postStatus = 200) use ($B, $json) {
    $sent = []; $st = $state + ['headers' => ['nosniff' => false, 'frame' => false, 'referrer' => false, 'hsts' => false], 'upgrade_insecure' => false, 'social' => false, 'robots_sitemap' => false, 'search_visible' => false, 'seo_plugin' => 'none', 'robots_physical_file' => false];
    fakeWeb(["$B/site-fixes" => function ($r) use ($json, &$sent, &$st, $postStatus) {
        if ($r['method'] === 'POST') {
            if ($postStatus !== 200) { return $json(['code' => 'sitewright_not_approved', 'message' => 'The site owner has not approved sharing this'], $postStatus); }
            $p = json_decode($r['body'], true); $sent[] = $p;
            foreach ($p['headers'] ?? [] as $k => $v) { $st['headers'][$k] = $v; }
            foreach (['upgrade_insecure', 'social', 'robots_sitemap', 'search_visible'] as $k) { if (isset($p[$k])) { $st[$k] = $p[$k]; } }
        }
        return $json($st);
    }]);
};

test('redirect: two chain findings create two 301 rules to the LAST hop, scoped to the site, and the site is marked for sync', function () use ($reset, $issue, $rulesOf, $db, $ed) {
    [$id, $a] = $reset(); $issue($a, 'redirect_chain', 'https://p.example/a', 'https://p.example/a → https://p.example/b → https://p.example/c'); $issue($a, 'redirect_chain', 'https://p.example/x', 'https://p.example/x → https://p.example/y → https://p.example/z → https://p.example/final');
    $db->query('UPDATE sw_sites SET sync_enabled = 1, sync_requested = 0');
    $r = AuditFix::run($a, 'redirect', ['urls' => ['https://p.example/a', 'https://p.example/x']], $ed);
    eq([$r['done'], $r['skipped']], [2, 0]);
    eq($rulesOf(), [['source_url' => '/a', 'target_url' => 'https://p.example/c', 'redirect_type' => '301', 'project_id' => $id], ['source_url' => '/x', 'target_url' => 'https://p.example/final', 'redirect_type' => '301', 'project_id' => $id]]);
    eq((int)$db->fetchOne('SELECT sync_requested s FROM sw_sites')['s'], 1, 'markDirty ran');
});
test('redirect pressed twice: no new rules, skipped 2, nothing marked dirty', function () use ($reset, $issue, $db, $ed) {
    [$id, $a] = $reset(); $issue($a, 'redirect_chain', 'https://p.example/a', 'https://p.example/a → https://p.example/b → https://p.example/c'); $issue($a, 'redirect_chain', 'https://p.example/x', 'https://p.example/x → https://p.example/y → https://p.example/z');
    $u = ['urls' => ['https://p.example/a', 'https://p.example/x']]; AuditFix::run($a, 'redirect', $u, $ed); $db->query('UPDATE sw_sites SET sync_requested = 0');
    $r = AuditFix::run($a, 'redirect', $u, $ed); eq([$r['done'], $r['skipped']], [0, 2]);
    eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_redirections')['n'], 2); eq((int)$db->fetchOne('SELECT sync_requested s FROM sw_sites')['s'], 0);
});
test('redirect: broken link uses the audit\'s stored suggestion; redirected_link uses its detail; the request never supplies a target; other hosts and unknown findings are skipped', function () use ($reset, $issue, $rulesOf, $ed) {
    [$id, $a] = $reset();
    $issue($a, 'broken_link', 'https://p.example/blog', 'Links to https://p.example/old-page (HTTP 404)'); $issue($a, 'broken_link', 'https://p.example/blog2', 'Links to https://p.example/other-gone (HTTP 404)');
    $issue($a, 'redirected_link', 'https://p.example/home', 'Links to https://p.example/moved, which redirects to https://p.example/landing'); $issue($a, 'redirect_chain', 'https://p.example/ext', 'https://p.example/ext → https://evil.example/a → https://evil.example/b');
    $r = AuditFix::run($a, 'redirect', ['urls' => ['https://p.example/blog', 'https://p.example/blog2', 'https://p.example/home', 'https://p.example/ext', 'https://p.example/nothing'], 'target' => 'https://evil.example/', 'target_url' => 'https://evil.example/'], $ed);
    eq([$r['done'], $r['skipped']], [2, 3]);
    eq(array_column($rulesOf(), 'target_url', 'source_url'), ['/moved' => 'https://p.example/landing', '/old-page' => '/new-page']);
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
test('plugin_headers sends only nosniff, frame and referrer unless HSTS is asked for AND confirmed', function () use ($reset, $db, $wp, $ed) {
    [$id, $a] = $reset(); $db->query('UPDATE sw_sites SET sync_enabled = 1'); $wp($sent);
    $r = AuditFix::run($a, 'plugin_headers', ['hsts' => false], $ed); eq($sent, [['headers' => ['nosniff' => true, 'frame' => true, 'referrer' => true]]]); eq([$r['done'], $r['skipped']], [3, 0]);
    $wp($sent); $e = throws(ResponseException::class, fn () => AuditFix::run($a, 'plugin_headers', ['hsts' => true], $ed)); eq($e->status, 409); eq($sent, [], 'nothing sent without confirmation');
    $e = throws(ResponseException::class, fn () => AuditFix::run($a, 'plugin_headers', ['hsts' => true, 'confirm_hsts' => 'yes'], $ed)); eq($e->status, 409);
    $r = AuditFix::run($a, 'plugin_headers', ['hsts' => true, 'confirm_hsts' => true], $ed); eq($sent, [['headers' => ['nosniff' => true, 'frame' => true, 'referrer' => true, 'hsts' => true]]]); eq($r['done'], 4);
});
test('https-only fixes are refused on an http site, before anything is sent', function () use ($reset, $db, $wp, $ed) {
    [$id, $a] = $reset('http://p.example'); $db->query('UPDATE sw_sites SET sync_enabled = 1'); $wp($sent);
    foreach ([['plugin_upgrade_insecure', []], ['plugin_headers', ['hsts' => true, 'confirm_hsts' => true]]] as [$act, $p]) { $e = throws(ResponseException::class, fn () => AuditFix::run($a, $act, $p, $ed)); eq($e->status, 409); ok(str_contains($e->body, 'not served over https'), $e->body); }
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
test('an audit-log entry per success, with no body, secret or signature in the log or the result', function () use ($reset, $issue, $db, $wp, $ed) {
    [$id, $a] = $reset(); $db->query('UPDATE sw_sites SET sync_enabled = 1'); $issue($a, 'redirect_chain', 'https://p.example/a', 'https://p.example/a → https://p.example/b → https://p.example/c');
    $wp($sent); $r1 = AuditFix::run($a, 'plugin_social', [], $ed); $r2 = AuditFix::run($a, 'redirect', ['urls' => ['https://p.example/a']], $ed);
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

test('redirect safety: other audit/site findings, protocol-relative and backslash targets, self and opposing redirects make no rule; a normal chain still does', function () use ($reset, $issue, $rulesOf, $db, $ed) {
    [$id, $a] = $reset();
    $other = (int)$db->insert('audits', ['project_id' => $id, 'base_url' => 'https://p.example', 'status' => 'done', 'summary' => '{}']);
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
