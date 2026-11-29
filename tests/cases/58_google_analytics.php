<?php
use Sitewright\Core\{Config, Crypto, Gsc, GscException, GaController, GoogleAnalytics, JobFailedException, JobRetryException};

// Google Analytics 4: fakes follow the shapes Google really returned for a real property (accountSummaries; runReport rows, totals, metadata).
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); $appKey = Crypto::generateKey(); Config::set('app_key', $appKey);
Config::set('google', ['client_id' => 'cid-123456789.apps.googleusercontent.com', 'client_secret' => 'SECRET-abcdefghij', 'redirect_uri' => 'https://sitewright.example/api/gsc/callback']);
Config::set('alerts', ['email_to' => [], 'teams_webhook' => 'https://example.webhook.office.com/x', 'telegram_token' => '', 'telegram_chat_id' => '', 'cooldown' => 0, 'login_failures' => 3, 'events' => ['gsc_sync_failed']]);
seedAdmin('root', 'root passphrase long here', 'admin'); seedAdmin('vera', 'viewer passphrase long here', 'viewer');
$srv = startServer(['SW_APP_KEY' => $appKey]); $base = $srv['base'];
$TOKEN = 'https://oauth2.googleapis.com/token'; $ADMIN = 'https://analyticsadmin.googleapis.com/v1beta/accountSummaries?pageSize=200'; $RUN = 'https://analyticsdata.googleapis.com/v1beta/properties/100200300:runReport';
$ALL = Gsc::SCOPE . ' ' . Gsc::SCOPE_GA . ' openid email';
$json = fn ($d, int $s = 200) => [$s, ['Content-Type' => 'application/json'], json_encode($d)];
$summaries = ['accountSummaries' => [['name' => 'accountSummaries/111', 'account' => 'accounts/111', 'displayName' => 'Example Studio', 'propertySummaries' => [['property' => 'properties/100200300', 'displayName' => 'Example Site', 'propertyType' => 'PROPERTY_TYPE_ORDINARY', 'parent' => 'accounts/111'], ['property' => 'properties/777', 'displayName' => 'Other', 'propertyType' => 'PROPERTY_TYPE_ORDINARY', 'parent' => 'accounts/111']]]]];
// 16 days, 20260801..20260816: sessions 10..25, users = sessions - 1, views = sessions * 2, engaged = sessions - 3
$dayRows = []; for ($i = 0; $i < 16; $i++) { $s = 10 + $i; $dayRows[] = ['dimensionValues' => [['value' => sprintf('202608%02d', $i + 1)]], 'metricValues' => [['value' => (string)$s], ['value' => (string)($s - 1)], ['value' => (string)($s * 2)], ['value' => (string)($s - 3)]]]; }
shuffle($dayRows);   // Google does not promise an order unless asked: the reader must not depend on it
$daily = ['dimensionHeaders' => [['name' => 'date']], 'metricHeaders' => [['name' => 'sessions', 'type' => 'TYPE_INTEGER']], 'rows' => $dayRows, 'totals' => [['dimensionValues' => [['value' => 'RESERVED_TOTAL']], 'metricValues' => [['value' => '280'], ['value' => '150'], ['value' => '560'], ['value' => '232']]]], 'rowCount' => 16, 'metadata' => ['currencyCode' => 'USD', 'timeZone' => 'America/Denver'], 'kind' => 'analyticsData#runReport'];
$pages = ['rows' => [['dimensionValues' => [['value' => '/']], 'metricValues' => [['value' => '300'], ['value' => '120'], ['value' => '200']]], ['dimensionValues' => [['value' => "/about/\n"]], 'metricValues' => [['value' => '40'], ['value' => '30'], ['value' => '35']]], ['dimensionValues' => [['value' => '']], 'metricValues' => [['value' => '1'], ['value' => '1'], ['value' => '1']]]], 'metadata' => ['timeZone' => 'America/Denver']];
$chan = ['rows' => [['dimensionValues' => [['value' => 'Organic Search']], 'metricValues' => [['value' => '150'], ['value' => '100'], ['value' => '320']]], ['dimensionValues' => [['value' => 'Direct']], 'metricValues' => [['value' => '90'], ['value' => '60'], ['value' => '200']]]], 'metadata' => ['timeZone' => 'America/Denver']];
$google = function (array $over = []) use ($TOKEN, $ADMIN, $RUN, $json, $summaries, &$daily, &$pages, &$chan) {
    fakeWeb($over + [
        $TOKEN => $json(['access_token' => 'tokA', 'expires_in' => 3599]),
        $ADMIN => $json($summaries),
        $RUN => function ($r) use ($json, &$daily, &$pages, &$chan) { $b = json_decode($r['body'], true); $d = $b['dimensions'][0]['name']; return $json($d === 'date' ? $daily : ($d === 'pagePath' ? $pages : $chan)); },
    ]);
};
$reset = function (string $scopes = '') use ($db, $ALL) {
    foreach (['sites', 'gsc_connections', 'ga_links', 'ga_daily', 'ga_rows', 'jobs', 'alert_log', 'rate_limits'] as $t) { $db->query("TRUNCATE sw_$t"); }
    $acct = (int)$db->insert('gsc_connections', ['user_id' => 1, 'refresh_token_enc' => 'x', 'label' => 'Main', 'email' => 'me@example.com', 'scopes' => $scopes === '' ? $ALL : $scopes]); $db->update('gsc_connections', ['refresh_token_enc' => Crypto::encrypt('1//R', "gsc:$acct")], ['id' => $acct]);
    return [$acct, (int)$db->insert('sites', ['name' => 'School', 'base_url' => 'https://school.example', 'secret_enc' => '', 'sync_enabled' => 0])];
};

test('accounts: those that allowed Analytics list every property they can read; those that have not are told apart; a switched-off API says which one to enable', function () use ($reset, $google, $db, $ADMIN, $json) {
    [$a] = $reset(); $b = (int)$db->insert('gsc_connections', ['user_id' => 1, 'refresh_token_enc' => 'x', 'label' => 'Old', 'scopes' => Gsc::SCOPE]); $google();
    $r = GoogleAnalytics::accounts(); eq(array_column($r['accounts'], 'id'), [$a]); eq($r['accounts'][0]['properties'], [['id' => 'properties/100200300', 'name' => 'Example Site', 'account' => 'Example Studio'], ['id' => 'properties/777', 'name' => 'Other', 'account' => 'Example Studio']]);
    eq(array_column($r['missing'], 'id'), [$b]);
    $google([$ADMIN => $json(['error' => ['code' => 403, 'message' => 'Google Analytics Admin API has not been used in project 1 before or it is disabled.', 'status' => 'PERMISSION_DENIED', 'details' => [['@type' => 'type.googleapis.com/google.rpc.ErrorInfo', 'reason' => 'SERVICE_DISABLED']]]], 403)]);
    $r = GoogleAnalytics::accounts(); ok(str_contains((string)$r['accounts'][0]['error'], 'Google Analytics Admin API is not switched on'), (string)$r['accounts'][0]['error']);
});

test('link: only an account that allowed Analytics, only a property it can read; changing the property drops the old numbers; an empty property removes the link and the numbers', function () use ($reset, $google, $db) {
    [$a, $s] = $reset(); $old = (int)$db->insert('gsc_connections', ['user_id' => 1, 'refresh_token_enc' => 'x', 'label' => 'Old', 'scopes' => Gsc::SCOPE]); $google();
    throws(GscException::class, fn () => GoogleAnalytics::link($s, $old, 'properties/100200300'), 'not allowed Analytics'); throws(GscException::class, fn () => GoogleAnalytics::link($s, $a, 'properties/999'), 'not a property of the account'); throws(GscException::class, fn () => GoogleAnalytics::link(9999, $a, 'properties/777'), 'unknown site');
    ok(GoogleAnalytics::link($s, $a, 'properties/100200300')); eq($db->fetchOne('SELECT property_name, last_status FROM sw_ga_links')['property_name'], 'Example Site');
    GoogleAnalytics::handleJob(['site_id' => $s]); ok((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_ga_daily')['n'] > 0);
    GoogleAnalytics::link($s, $a, 'properties/777'); eq([(int)$db->fetchOne('SELECT COUNT(*) n FROM sw_ga_daily')['n'], (int)$db->fetchOne('SELECT COUNT(*) n FROM sw_ga_rows')['n'], $db->fetchOne('SELECT property_id FROM sw_ga_links')['property_id']], [0, 0, 'properties/777']);
    GoogleAnalytics::link($s, $a, 'properties/100200300'); GoogleAnalytics::handleJob(['site_id' => $s]); ok(!GoogleAnalytics::link($s, 0, '')); eq([(int)$db->fetchOne('SELECT COUNT(*) n FROM sw_ga_links')['n'], (int)$db->fetchOne('SELECT COUNT(*) n FROM sw_ga_daily')['n']], [0, 0]);
});

test('the daily read stores the days (dates converted, any order), the whole-period totals as Google counts them, the property time zone, the top pages and channels; a repeat overwrites instead of duplicating', function () use ($reset, $google, $db, &$daily, &$pages) {
    [$a, $s] = $reset(); $google(); GoogleAnalytics::link($s, $a, 'properties/100200300'); $r = GoogleAnalytics::handleJob(['site_id' => $s]); eq($r['data'], ['days' => 16, 'pages' => 2, 'channels' => 2], 'a page with no path is dropped');
    $d = $db->fetchAll('SELECT day, sessions, users, views, engaged FROM sw_ga_daily ORDER BY day'); eq(count($d), 16); eq([$d[0]['day'], (int)$d[0]['sessions'], (int)$d[0]['users'], (int)$d[0]['views'], (int)$d[0]['engaged']], ['2026-08-01', 10, 9, 20, 7]); eq($d[15]['day'], '2026-08-16');
    $l = $db->fetchOne('SELECT * FROM sw_ga_links'); eq([$l['time_zone'], $l['last_status'], json_decode($l['totals'], true)], ['America/Denver', 'ok', ['sessions' => 280, 'users' => 150, 'views' => 560, 'engaged' => 232]]);
    $p = $db->fetchAll("SELECT label, sessions, users, views FROM sw_ga_rows WHERE kind = 'page' ORDER BY views DESC"); eq([$p[0]['label'], (int)$p[0]['views'], (int)$p[0]['users'], (int)$p[0]['sessions']], ['/', 300, 120, 200], 'views, users, sessions in that report\'s order'); eq($p[1]['label'], '/about/');
    $c = $db->fetchAll("SELECT label, sessions, users, views FROM sw_ga_rows WHERE kind = 'channel' ORDER BY sessions DESC"); eq([$c[0]['label'], (int)$c[0]['sessions'], (int)$c[0]['users'], (int)$c[0]['views']], ['Organic Search', 150, 100, 320]);
    $keepDaily = $daily; $keepPages = $pages; $daily['rows'][0]['metricValues'][0]['value'] = '999'; $pages['rows'] = [$pages['rows'][0]]; GoogleAnalytics::handleJob(['site_id' => $s]);
    eq([(int)$db->fetchOne('SELECT COUNT(*) n FROM sw_ga_daily')['n'], (int)$db->fetchOne("SELECT COUNT(*) n FROM sw_ga_rows WHERE kind = 'page'")['n']], [16, 1], 'days are overwritten, the page list is replaced');
    $daily = $keepDaily; $pages = $keepPages;
});

test('what the page shows: last 7 days against the 7 before from sessions and page views, users only as the 28-day figure Google gave; one week of data has no comparison; unlinked sites say so', function () use ($reset, $google, $db) {
    [$a, $s] = $reset(); $other = (int)$db->insert('sites', ['name' => 'Bare', 'base_url' => 'https://bare.example', 'secret_enc' => '', 'sync_enabled' => 0]); $google(); GoogleAnalytics::link($s, $a, 'properties/100200300'); GoogleAnalytics::$now = strtotime('2026-08-17 12:00:00 UTC'); GoogleAnalytics::handleJob(['site_id' => $s]); GoogleAnalytics::$now = null;
    $v = GoogleAnalytics::view($s); eq($v['linked'], true);
    eq($v['last7'], ['sessions' => 19 + 20 + 21 + 22 + 23 + 24 + 25, 'views' => 2 * (19 + 20 + 21 + 22 + 23 + 24 + 25)]); eq($v['prev7'], ['sessions' => 12 + 13 + 14 + 15 + 16 + 17 + 18, 'views' => 2 * (12 + 13 + 14 + 15 + 16 + 17 + 18)]);
    eq($v['totals']['users'], 150); eq($v['pages'][0], ['/', 200, 120, 300]); eq($v['channels'][0][0], 'Organic Search');
    eq(count($v['days']), 28, 'the chart has every one of the 28 days'); eq($v['days'][0], ['2026-07-20', 0], 'days before the first visit are zero'); eq($v['days'][12], ['2026-08-01', 10]);
    eq(GoogleAnalytics::view($other), ['linked' => false]); $all = array_column(GoogleAnalytics::overview(), null, 'id'); eq([$all[$s]['linked'], $all[$other]['linked']], [true, false]); ok(!isset($all[$other]['last7']));
});

test('failures are plain: a switched-off Data API, a refused property, a sign-in Google no longer accepts; the link remembers the error; a busy Google is retried, not reported', function () use ($reset, $google, $db, $RUN, $json) {
    [$a, $s] = $reset(); $google(); GoogleAnalytics::link($s, $a, 'properties/100200300');
    $google([$RUN => $json(['error' => ['code' => 403, 'message' => 'Google Analytics Data API has not been used in project 1 before or it is disabled.', 'details' => [['reason' => 'SERVICE_DISABLED']]]], 403)]);
    try { GoogleAnalytics::handleJob(['site_id' => $s]); ok(false, 'should fail'); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'Google Analytics Data API is not switched on'), $e->getMessage()); }
    $l = $db->fetchOne('SELECT last_status, last_error FROM sw_ga_links'); eq($l['last_status'], 'error'); ok(str_contains((string)$l['last_error'], 'not switched on'));
    $google([$RUN => $json(['error' => ['code' => 403, 'message' => 'User does not have sufficient permissions for this property.']], 403)]); try { GoogleAnalytics::handleJob(['site_id' => $s]); ok(false); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'cannot read that property'), $e->getMessage()); }
    $google([$RUN => $json(['error' => ['code' => 401]], 401)]); try { GoogleAnalytics::handleJob(['site_id' => $s]); ok(false); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'Allow Google Analytics'), $e->getMessage()); }
    $google([$RUN => $json(['error' => ['code' => 429]], 429)]); throws(JobRetryException::class, fn () => GoogleAnalytics::handleJob(['site_id' => $s]));
    $db->query('TRUNCATE sw_ga_links'); try { GoogleAnalytics::handleJob(['site_id' => $s]); ok(false); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'not linked'), $e->getMessage()); }
});

test('scheduling: a linked site is read once a day by the worker; one read today, an already queued one, and a site that is not linked are left alone (site 8 is not site 80)', function () use ($reset, $google, $db) {
    [$a, $s] = $reset(); $google(); GoogleAnalytics::link($s, $a, 'properties/100200300'); eq(GoogleAnalytics::scheduleDue(), 1); eq(GoogleAnalytics::scheduleDue(), 0, 'already queued');
    $db->query("UPDATE sw_jobs SET status = 'done'"); $db->query('UPDATE sw_ga_links SET last_sync_at = NOW()'); eq(GoogleAnalytics::scheduleDue(), 0, 'read today'); $db->query('UPDATE sw_ga_links SET last_sync_at = NOW() - INTERVAL 2 DAY'); eq(GoogleAnalytics::scheduleDue(), 1);
    $db->query("UPDATE sw_jobs SET status = 'done'"); Sitewright\Core\Jobs::enqueue('ga_sync', ['site_id' => $s * 10], null, 0, 2); eq(GoogleAnalytics::scheduleDue(), 1, 'another site\'s job does not count');
});

test('over HTTP: everyone signed in reads the numbers; only administrators see accounts, link or read now; removing a site removes its Analytics data', function () use ($reset, $google, $db, $base) {
    [$a, $s] = $reset(); $google(); GoogleAnalytics::link($s, $a, 'properties/100200300'); GoogleAnalytics::handleJob(['site_id' => $s]);
    $v = new TestHttp($base); eq($v->login('vera', 'viewer passphrase long here')['status'], 200);
    eq($v->api('GET', "/api/ga?site_id=$s")['status'], 200); eq($v->api('GET', '/api/ga')['status'], 200);
    foreach ([['GET', '/api/ga/accounts', null], ['POST', '/api/ga/link', ['site_id' => $s, 'account_id' => $a, 'property_id' => 'properties/777']], ['POST', "/api/ga/$s/sync", []]] as [$m, $p, $b]) { eq($v->api($m, $p, $b)['status'], 403, "$m $p"); }
    $r = call(GaController::class, 'link', ['method' => 'POST', 'body' => ['site_id' => $s, 'account_id' => $a, 'property_id' => 'not-a-property']], []); eq($r['status'], 400);
    $r = call(GaController::class, 'link', ['method' => 'POST', 'body' => ['site_id' => $s, 'account_id' => $a, 'property_id' => 'properties/777']], []); eq($r['status'], 200); ok($r['json']['data']['job_id'] > 0);
    eq(call(GaController::class, 'sync', ['method' => 'POST', 'body' => []], ['id' => '9999'])['status'], 409);
    $res = resp(fn () => (new Sitewright\Core\SiteController())->delete(['id' => (string)$s])); eq($res['status'], 200); eq([(int)$db->fetchOne('SELECT COUNT(*) n FROM sw_ga_links')['n'], (int)$db->fetchOne('SELECT COUNT(*) n FROM sw_ga_daily')['n'], (int)$db->fetchOne('SELECT COUNT(*) n FROM sw_ga_rows')['n']], [0, 0, 0]);
});

test('days are counted by date, never by rows: Google leaves out days with no visits, so a quiet site\'s "last 7 days" is the last 7 calendar days, the week before is the 7 before that, and the chart has every day', function () use ($reset, $google, $db, &$daily) {
    [$a, $s] = $reset(); $keep = $daily; $row = fn (string $d, int $n) => ['dimensionValues' => [['value' => $d]], 'metricValues' => [['value' => (string)$n], ['value' => (string)$n], ['value' => (string)($n * 2)], ['value' => '0']]];
    $daily['rows'] = [$row('20260701', 50), $row('20260720', 7), $row('20260809', 4), $row('20260814', 3), $row('20260816', 5)];   // read on 2026-08-17: window ends 08-16
    GoogleAnalytics::$now = strtotime('2026-08-17 12:00:00 UTC'); $google(); GoogleAnalytics::link($s, $a, 'properties/100200300'); GoogleAnalytics::handleJob(['site_id' => $s]); GoogleAnalytics::$now = null; $daily = $keep;
    eq($db->fetchOne('SELECT end_day FROM sw_ga_links')['end_day'], '2026-08-16'); $v = GoogleAnalytics::view($s);
    eq($v['last7'], ['sessions' => 3 + 5, 'views' => 2 * (3 + 5)], '08-10..08-16: the 14th and the 16th only'); eq($v['prev7'], ['sessions' => 4, 'views' => 8], '08-03..08-09: the 9th only');
    eq(count($v['days']), 28); eq($v['days'][0][0], '2026-07-20'); eq($v['days'][27], ['2026-08-16', 5]); eq(array_sum(array_column($v['days'], 1)), 7 + 4 + 3 + 5, 'the missing days are zero');
    $o = array_column(GoogleAnalytics::overview(), null, 'id')[$s]; eq($o['last7'], $v['last7']); eq($o['prev7'], $v['prev7']);
    $other = (int)$db->insert('sites', ['name' => 'Fresh', 'base_url' => 'https://fresh.example', 'secret_enc' => '', 'sync_enabled' => 0]); eq(GoogleAnalytics::view($other), ['linked' => false]);
});

test('merging or removing a Google account takes its Analytics links with it: merged, they follow the account that stays; removed, the links and their numbers go', function () use ($reset, $google, $db, $ALL) {
    [$a, $s] = $reset(); $google(); GoogleAnalytics::link($s, $a, 'properties/100200300'); GoogleAnalytics::handleJob(['site_id' => $s]);
    $keep = (int)$db->insert('gsc_connections', ['user_id' => 1, 'refresh_token_enc' => 'x', 'label' => 'Earlier', 'scopes' => Gsc::SCOPE]); $db->update('gsc_connections', ['refresh_token_enc' => Crypto::encrypt('1//K', "gsc:$keep")], ['id' => $keep]);
    $site = fn (array $u) => [200, ['Content-Type' => 'application/json'], json_encode(['siteEntry' => array_map(fn ($x) => ['siteUrl' => $x, 'permissionLevel' => 'siteOwner'], $u)])];
    fakeWeb(['https://oauth2.googleapis.com/token' => [200, [], '{"access_token":"tokA","expires_in":3599}'], 'https://www.googleapis.com/webmasters/v3/sites' => $site(['sc-domain:x.example'])]);
    Gsc::merge($a, $keep); eq((int)$db->fetchOne('SELECT account_id FROM sw_ga_links WHERE site_id = ' . $s)['account_id'], $keep, 'the link follows the account that stays');
    $google(); GoogleAnalytics::handleJob(['site_id' => $s]); eq($db->fetchOne('SELECT last_status FROM sw_ga_links')['last_status'], 'ok', 'and still reads');
    fakeWeb(['https://oauth2.googleapis.com/revoke' => [200, [], '{}']]); Gsc::disconnect($keep);
    eq([(int)$db->fetchOne('SELECT COUNT(*) n FROM sw_ga_links')['n'], (int)$db->fetchOne('SELECT COUNT(*) n FROM sw_ga_daily')['n'], (int)$db->fetchOne('SELECT COUNT(*) n FROM sw_ga_rows')['n']], [0, 0, 0]);
});
