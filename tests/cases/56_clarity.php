<?php
use Sitewright\Core\{Clarity, ClarityController, ClarityException, Config, Crypto, JobFailedException};

// Microsoft Clarity: a token per site, one fixed pull of three requests a day, nothing retried after a refusal, everything cleaned.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); $appKey = Crypto::generateKey(); Config::set('app_key', $appKey);
Config::set('alerts', ['email_to' => [], 'teams_webhook' => 'https://example.webhook.office.com/x', 'telegram_token' => '', 'telegram_chat_id' => '', 'cooldown' => 0, 'login_failures' => 3, 'events' => ['site_sync_failed']]);
seedAdmin('root', 'root passphrase long here', 'admin'); seedAdmin('vera', 'viewer passphrase long here', 'viewer');
$srv = startServer(['SW_APP_KEY' => $appKey]); $base = $srv['base'];
$TOKEN = 'eyJhbGciOiJSUzI1NiJ9.eyJzdWIiOiJ0ZXN0In0.signature-part_abcdef12345'; $U = 'https://www.clarity.ms/export-data/api/v1/project-live-insights';
$json = fn ($d, int $s = 200) => [$s, ['Content-Type' => 'application/json'], json_encode($d)];
$traffic = [['metricName' => 'Traffic', 'information' => [['totalSessionCount' => '9554', 'totalBotSessionCount' => '8369', 'distantUserCount' => '189733', 'PagesPerSessionPercentage' => 1.0931]]], ['metricName' => 'EngagementTime', 'information' => [['totalTime' => '120', 'activeTime' => '45']]]];
$clar = function (array $over = [], ?array $calls = null) use ($U, $json, $traffic, $TOKEN) {
    return fakeWeb($over + ["$U?numOfDays=1" => fn ($r) => in_array("Authorization: Bearer $TOKEN", $r['headers'], true) ? $json($traffic) : [401, [], '{}'], "$U?numOfDays=1&dimension1=URL" => $json([['metricName' => 'PopularPages', 'information' => [['Url' => 'https://s.example/a', 'visitsCount' => '40']]]]), "$U?numOfDays=1&dimension1=Source" => $json([['metricName' => 'Traffic', 'information' => [['Source' => 'google', 'totalSessionCount' => '30']]]])]);
};
$reset = function () use ($db) { foreach (['sites', 'site_clarity', 'clarity_pulls', 'site_profile', 'jobs', 'alert_log', 'rate_limits'] as $t) { $db->query("TRUNCATE sw_$t"); } return (int)$db->insert('sites', ['name' => 'Shop', 'base_url' => 'https://s.example', 'secret_enc' => '', 'sync_enabled' => 0]); };

test('connect: the token is stored encrypted and never returned; odd tokens are refused; connecting again resets the state; removing deletes the token and the kept pulls', function () use ($reset, $db, $TOKEN, $clar) {
    $id = $reset(); Clarity::connect($id, $TOKEN); ok(!str_contains(json_encode($db->fetchAll('SELECT * FROM sw_site_clarity')), $TOKEN), 'encrypted at rest'); eq(Crypto::decrypt($db->fetchOne('SELECT token_enc FROM sw_site_clarity')['token_enc'], "clarity:$id"), $TOKEN);
    foreach (['', 'short', 'has spaces in it that is long enough 12345', "line\nbreak-and-long-enough-to-pass-length-123", str_repeat('a', 4001)] as $bad) { throws(Sitewright\Core\ResponseException::class, fn () => Clarity::connect($id, $bad), $bad); }
    $clar(); Clarity::handleJob(['site_id' => $id]); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_clarity_pulls')['n'], 3); Clarity::connect($id, $TOKEN); eq($db->fetchOne('SELECT last_status FROM sw_site_clarity')['last_status'], 'new');
    Clarity::disconnect($id); eq([(int)$db->fetchOne('SELECT COUNT(*) n FROM sw_site_clarity')['n'], (int)$db->fetchOne('SELECT COUNT(*) n FROM sw_clarity_pulls')['n']], [0, 0]); eq(Clarity::view($id)['connected'], false);
});

test('a daily pull is exactly three requests (totals, by page, by source) with the token in a header; the answers are kept under today; a second pull the same day makes no request; a forced one repeats all three', function () use ($reset, $db, $TOKEN, $clar, $U) {
    $id = $reset(); Clarity::connect($id, $TOKEN); $seen = [];
    $clar([], null); fakeWeb(["$U?numOfDays=1" => function ($r) use (&$seen, $U) { $seen[] = $r; return [200, ['Content-Type' => 'application/json'], '[{"metricName":"Traffic","information":[{"totalSessionCount":"5"}]}]']; }, "$U?numOfDays=1&dimension1=URL" => function ($r) use (&$seen) { $seen[] = $r; return [200, [], '[]']; }, "$U?numOfDays=1&dimension1=Source" => function ($r) use (&$seen) { $seen[] = $r; return [200, [], '[]']; }]);
    $r = Clarity::handleJob(['site_id' => $id]); eq($r['data']['requests'], 3); eq(count($seen), 3); foreach ($seen as $q) { eq($q['method'], 'GET'); ok(in_array("Authorization: Bearer $TOKEN", $q['headers'], true)); ok(!str_contains($q['url'], $TOKEN), 'the token is never in the address'); }
    $kept = $db->fetchAll('SELECT day, dim FROM sw_clarity_pulls'); usort($kept, fn ($a, $b) => strcmp($a['dim'], $b['dim'])); eq($kept, [['day' => gmdate('Y-m-d'), 'dim' => 'Source'], ['day' => gmdate('Y-m-d'), 'dim' => 'URL'], ['day' => gmdate('Y-m-d'), 'dim' => 'all']]); $l = $db->fetchOne('SELECT last_status, last_error FROM sw_site_clarity'); eq([$l['last_status'], $l['last_error']], ['ok', null]);
    $seen = []; $r = Clarity::handleJob(['site_id' => $id]); eq([$r['data'], count($seen)], [['skipped' => true], 0]); Clarity::handleJob(['site_id' => $id, 'force' => true]); eq(count($seen), 3, 'forced: all three again');
    $v = Clarity::view($id); eq([$v['connected'], $v['status'], $v['day']], [true, 'ok', gmdate('Y-m-d')]); $ks = array_keys($v['pulls']); sort($ks); eq($ks, ['Source', 'URL', 'all']); eq($v['pulls']['all'][0]['information'][0]['totalSessionCount'], '5'); ok(!str_contains(json_encode($v), $TOKEN));
});

test('a request already kept today is never made again; a partly done day finishes only what is missing', function () use ($reset, $db, $TOKEN, $U) {
    $id = $reset(); Clarity::connect($id, $TOKEN); $d = gmdate('Y-m-d'); $db->query("INSERT INTO sw_clarity_pulls (site_id, day, dim, pulled_at, data) VALUES ($id, '$d', 'all', NOW(), '[]'), ($id, '$d', 'URL', NOW(), '[]')"); $urls = [];
    fakeWeb(["$U?numOfDays=1&dimension1=Source" => function ($r) use (&$urls) { $urls[] = $r['url']; return [200, [], '[]']; }]); $r = Clarity::handleJob(['site_id' => $id]); eq($r['data']['requests'], 1); eq(count($urls), 1); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_clarity_pulls')['n'], 3);
});

test('refusals: a rejected token, the daily limit, an outage and an odd answer each say what happened in plain words without the token; a failure alerts once; the failed day is not retried until tomorrow', function () use ($reset, $db, $TOKEN, $U, $clar) {
    foreach ([[401, 'did not accept the token'], [403, 'did not accept the token'], [429, 'limit of 10 requests a day'], [503, 'HTTP 503'], [400, 'HTTP 400'], [200, 'not its data']] as [$code, $say]) {
        $id = $reset(); Clarity::connect($id, $TOKEN); fakeWeb(["$U?numOfDays=1" => [$code, [], $code === 200 ? 'not json ' . $TOKEN : '{"error":"' . $TOKEN . '"}']]);
        $e = throws(JobFailedException::class, fn () => Clarity::handleJob(['site_id' => $id])); ok(str_contains($e->getMessage(), $say) && !str_contains($e->getMessage(), $TOKEN), "$code: " . $e->getMessage());
        $l = $db->fetchOne('SELECT last_status, last_error FROM sw_site_clarity'); eq($l['last_status'], 'error'); ok(!str_contains((string)$l['last_error'], $TOKEN)); eq((int)$db->fetchOne("SELECT COUNT(*) n FROM sw_jobs WHERE type = 'alert'")['n'], 1, "$code: one alert"); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_clarity_pulls')['n'], 0);
        $db->query('TRUNCATE sw_jobs'); eq(Clarity::scheduleDue(), 0, "$code: today's failure is not retried by the scheduler");
    }
    $id = $reset(); Clarity::connect($id, $TOKEN); $clar(["$U?numOfDays=1&dimension1=URL" => [429, [], '{}']]); throws(JobFailedException::class, fn () => Clarity::handleJob(['site_id' => $id])); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_clarity_pulls')['n'], 1, 'what was read before the refusal is kept');
});

test('the answer is cleaned: only plain values in bounded rows, odd metric names and keys dropped, markup and control characters flattened, nothing nested, at most 1000 rows', function () {
    $evil = '<img src=x onerror=alert(1)>' . str_repeat('x', 400);
    $c = Clarity::clean([['metricName' => 'Traffic', 'information' => [['totalSessionCount' => '5', 'Url' => "a\nb", 'bad key!' => 1, 'nested' => ['x' => 1], 'text' => $evil, 'n' => 1.5, 'flag' => true, 'nan' => NAN]]], ['metricName' => '<script>', 'information' => [['a' => 1]]], 'junk', ['metricName' => 'Empty', 'information' => 'not a list'], ['metricName' => 'Many', 'information' => array_map(fn ($i) => ['i' => $i], range(1, 1500))]]);
    eq(array_column($c, 'metricName'), ['Traffic', 'Empty', 'Many']); $row = $c[0]['information'][0]; eq(array_keys($row), ['totalSessionCount', 'Url', 'text', 'n', 'flag', 'nan']); eq($row['Url'], 'a b'); ok(mb_strlen($row['text']) <= 300); eq($row['nan'], null); eq($c[1]['information'], []); eq(count($c[2]['information']), 999, 'bounded: 1,000 rows in all (one is used by the first metric)');
    eq(Clarity::clean(['not' => 'a list']), []); eq(count(Clarity::clean(array_fill(0, 200, ['metricName' => 'M', 'information' => []]))), 60);
});

test('scheduling: a connected site is pulled once a day by the worker; one already pulled today, one that failed today and a disconnected one are left alone; a queued pull is not queued twice (site 8 is not site 80)', function () use ($reset, $db, $TOKEN, $clar) {
    $id = $reset(); $other = (int)$db->insert('sites', ['name' => 'Other', 'base_url' => 'https://o.example', 'secret_enc' => '', 'sync_enabled' => 0]); Clarity::connect($id, $TOKEN); $clar();
    eq(Clarity::scheduleDue(), 1); eq(Clarity::scheduleDue(), 0, 'already waiting'); $db->query('TRUNCATE sw_jobs'); Clarity::handleJob(['site_id' => $id]); $db->query('TRUNCATE sw_jobs'); eq(Clarity::scheduleDue(), 0, 'pulled today');
    $db->query("UPDATE sw_site_clarity SET last_pull_at = UTC_TIMESTAMP() - INTERVAL 1 DAY"); eq(Clarity::scheduleDue(), 1, 'tomorrow: again'); $db->query('TRUNCATE sw_jobs');
    $db->query("INSERT INTO sw_jobs (type, payload, status) VALUES ('clarity_pull', '{\"site_id\":" . ($id * 10) . "}', 'queued')"); eq(Clarity::queueUnlessOpen($id, null, false) > 0, true, 'a job for another site with a similar number does not block this one');
    eq(Clarity::queueUnlessOpen($id, null, false), 0, 'but its own does'); eq(Clarity::queueUnlessOpen($id, null, true), 0, 'a forced one counts as the same site');
});

test('detection and API: a page that loads Clarity\'s tag gets the "Clarity" button; only administrators connect, pull or disconnect, everyone reads; the token never comes back', function () use ($reset, $db, $TOKEN, $base, $clar) {
    $id = $reset(); $quiet = (int)$db->insert('sites', ['name' => 'Quiet', 'base_url' => 'https://q.example', 'secret_enc' => '', 'sync_enabled' => 0]);
    $html = '<html><head><title>T</title><script type="text/javascript">(function(c,l,a,r,i,t,y){ t=l.createElement(r); t.src="https://www.clarity.ms/tag/"+i; })(window, document, "clarity", "script", "abc123def4");</script><script src="https://www.clarity.ms/tag/abc123def4"></script></head><body>x</body></html>';
    $f = Sitewright\Core\SiteProfile::parse($html, 'text/html', 'https://s.example/', ''); eq($f['clarity'], 'Yes (project abc123def4)'); $stock = '<html><head><title>T</title><script>(function(c,l,a,r,i,t,y){c[a]=c[a]||function(){};t=l.createElement(r);t.async=1;t.src="https://www.clarity.ms/tag/"+i;})(window, document, "clarity", "script", "abc123xyz0");</script></head><body>x</body></html>'; eq(Sitewright\Core\SiteProfile::parse($stock, 'text/html', 'https://s.example/', '')['clarity'], 'Yes (project abc123xyz0)', 'the stock snippet alone, as sites really have it'); ok(!isset(Sitewright\Core\SiteProfile::parse('<html><head><title>T</title></head><body>clarity.ms is mentioned in text</body></html>', 'text/html', 'https://q.example/', '')['clarity']), 'a mention is not the tag');
    $db->query("INSERT INTO sw_site_profile (site_id, field, found, state, found_at, updated_at) VALUES ($id, 'clarity', 'Yes (project abc123def4)', 'pending', NOW(), NOW())"); $by = array_column(call(Sitewright\Core\SiteController::class, 'list', [], [])['json']['data']['sites'], null, 'id'); eq([$by[$id]['clarity'], $by[$quiet]['clarity']], [true, false]);
    $v = new TestHttp($base); eq($v->login('vera', 'viewer passphrase long here')['status'], 200); $c = ClarityController::class;
    foreach ([['POST', "/api/sites/$id/clarity", ['token' => $TOKEN]], ['POST', "/api/sites/$id/clarity/pull", []], ['DELETE', "/api/sites/$id/clarity", null]] as [$m, $p, $b]) { eq($v->api($m, $p, $b)['status'], 403, "$m $p"); } eq($v->api('GET', "/api/sites/$id/clarity")['status'], 200);
    $r = call($c, 'connect', ['method' => 'POST', 'body' => ['token' => $TOKEN]], ['id' => (string)$id]); eq($r['status'], 202); ok(!str_contains(json_encode($r), $TOKEN)); ok($r['json']['data']['job_id'] > 0); eq(call($c, 'connect', ['method' => 'POST', 'body' => ['token' => 'bad']], ['id' => (string)$id])['status'], 400); eq(call($c, 'connect', ['method' => 'POST', 'body' => ['token' => $TOKEN]], ['id' => '99999'])['status'], 404);
    $clar(); Clarity::handleJob(['site_id' => $id]); $s = call($c, 'show', [], ['id' => (string)$id]); eq($s['json']['data']['connected'], true); ok(!str_contains(json_encode($s), $TOKEN)); eq(call($c, 'pull', ['method' => 'POST', 'body' => []], ['id' => (string)$quiet])['status'], 409, 'nothing connected');
    $res = resp(fn () => (new Sitewright\Core\SiteController())->delete(['id' => (string)$id])); eq($res['status'], 200); eq([(int)$db->fetchOne('SELECT COUNT(*) n FROM sw_site_clarity')['n'], (int)$db->fetchOne('SELECT COUNT(*) n FROM sw_clarity_pulls')['n']], [0, 0], 'removing the site removes its token and pulls');
    eq(call($c, 'disconnect', [], ['id' => (string)$quiet])['status'], 200);
});
