<?php
use Sitewright\Core\{Config, Crypto, JobFailedException, Traffic, TrafficCloudflare, TrafficController, TrafficException};

// Website traffic from Cloudflare: token and zone handling, what is stored, what happens when Cloudflare refuses, and who may do what.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); $appKey = Crypto::generateKey(); Config::set('app_key', $appKey);
Config::set('alerts', ['email_to' => [], 'teams_webhook' => 'https://example.webhook.office.com/x', 'telegram_token' => '', 'telegram_chat_id' => '', 'cooldown' => 0, 'login_failures' => 3, 'events' => ['site_sync_failed']]);
seedAdmin('root', 'root passphrase long here', 'admin'); seedAdmin('vera', 'viewer passphrase long here', 'viewer');
$srv = startServer(['SW_APP_KEY' => $appKey]); $base = $srv['base'];
$TOKEN = 'cftoken_abcdefghijklmnopqrstuvwxyz0123456789'; $API = 'https://api.cloudflare.com/client/v4';
$Z1 = str_repeat('a', 32); $Z2 = str_repeat('b', 32);
$json = fn ($d, int $s = 200) => [$s, ['Content-Type' => 'application/json'], json_encode($d)];
$ago = fn (int $d) => gmdate('Y-m-d', time() - $d * 86400);
/** A fake Cloudflare. $over overrides any URL; $gql($dims, $vars) returns the groups for a GraphQL call. */
$cf = function (?callable $gql = null, array $over = [], ?array $zones = null, ?array $settings = null) use ($API, $json, $Z1, $Z2, $TOKEN, $ago) {
    $settings ??= ['enabled' => true, 'maxDuration' => 86400 * 40, 'notOlderThan' => 86400 * 400, 'maxPageSize' => 10000];
    $zones ??= [['id' => $Z1, 'name' => 'example.com'], ['id' => $Z2, 'name' => 'other.org']];
    return fakeWeb($over + [
        "$API/zones?per_page=50&page=1" => function ($r) use ($json, $zones, $TOKEN) { return in_array("Authorization: Bearer $TOKEN", $r['headers'], true) ? $json(['success' => true, 'result' => $zones, 'result_info' => ['total_pages' => 1]]) : $json(['success' => false, 'errors' => [['message' => 'Invalid token']]], 403); },
        "$API/graphql" => function ($r) use ($json, $gql, $ago, $settings) {
            $b = json_decode($r['body'], true);
            if (str_contains($b['query'], 'settings {')) { return isset($settings['__error']) ? $json(['data' => null, 'errors' => [['message' => 'unknown field "settings"']]]) : $json(['data' => ['viewer' => ['zones' => [['settings' => ['httpRequestsAdaptiveGroups' => $settings]]]]]]); }
            preg_match('/dimensions \{ ([^}]*) \}/', $b['query'], $m); $dims = preg_split('/\s+/', trim($m[1]));
            $rows = $gql ? $gql($dims, $b['variables']['filter'], $b) : [['dimensions' => ['date' => $ago(0)], 'count' => 100, 'sum' => ['visits' => 40, 'edgeResponseBytes' => 5000]]];
            return $json(['data' => ['viewer' => ['zones' => [['httpRequestsAdaptiveGroups' => $rows]]]], 'errors' => null]);
        },
    ]);
};
$reset = function () use ($db) { foreach (['sites', 'traffic_sources', 'traffic_links', 'traffic_daily', 'traffic_paths', 'traffic_referrers', 'jobs', 'alert_log', 'rate_limits'] as $t) { $db->query("TRUNCATE sw_$t"); } };
$site = fn (string $host) => (int)$db->insert('sites', ['name' => $host, 'base_url' => "https://$host", 'secret_enc' => '', 'sync_enabled' => 0]);

test('tokens: the shape is checked; zones are read across pages; a host belongs to the longest zone it ends with (www and subdomains included, look-alikes not)', function () use ($cf, $API, $json, $Z1, $Z2, $TOKEN) {
    foreach (['', 'short', 'has spaces in it not allowed 12345', str_repeat('a', 101)] as $bad) { throws(TrafficException::class, fn () => new TrafficCloudflare($bad)); }
    $cf(null, ["$API/zones?per_page=50&page=1" => $json(['result' => [['id' => $Z1, 'name' => 'Example.com'], ['id' => 'not-a-zone-id', 'name' => 'bad.com'], 'junk'], 'result_info' => ['total_pages' => 2]]), "$API/zones?per_page=50&page=2" => $json(['result' => [['id' => $Z2, 'name' => 'art.example.com']], 'result_info' => ['total_pages' => 2]])]);
    $z = (new TrafficCloudflare($TOKEN))->zones(); eq(array_column($z, 'name'), ['example.com', 'art.example.com'], 'two pages, bad entries dropped, names lower-cased');
    eq(TrafficCloudflare::zoneFor('example.com', $z)['name'], 'example.com'); eq(TrafficCloudflare::zoneFor('www.example.com', $z)['name'], 'example.com'); eq(TrafficCloudflare::zoneFor('art.example.com', $z)['name'], 'art.example.com', 'the longest match'); eq(TrafficCloudflare::zoneFor('x.art.example.com', $z)['name'], 'art.example.com');
    eq(TrafficCloudflare::zoneFor('badexample.com', $z), null); eq(TrafficCloudflare::zoneFor('example.com.evil.org', $z), null); eq(TrafficCloudflare::zoneFor('', $z), null);
});

test('connect: the token is proved first and stored encrypted; sites are linked to the zone their host belongs to; a refused token stores nothing and never shows the token', function () use ($reset, $cf, $site, $db, $TOKEN, $Z1, $Z2, $json, $API) {
    $reset(); $a = $site('art.example.com'); $b = $site('www.other.org'); $c = $site('nozone.net'); $cf();
    $id = Traffic::addCloudflare('Main', $TOKEN); ok(!str_contains(json_encode($db->fetchAll('SELECT * FROM sw_traffic_sources')), $TOKEN), 'encrypted at rest'); eq(Crypto::decrypt($db->fetchOne('SELECT secret_enc FROM sw_traffic_sources')['secret_enc'], "traffic:$id"), $TOKEN);
    $links = array_column(Traffic::links(), null, 'site_id'); eq([$links[$a]['zone_id'], $links[$a]['host']], [$Z1, 'art.example.com']); eq([$links[$b]['zone_id'], $links[$b]['host']], [$Z2, 'other.org'], 'www is dropped from the host'); ok(!isset($links[$c]), 'no zone, no link');
    eq(Traffic::sources()[0]['check_ok'], true); ok(str_contains((string)Traffic::sources()[0]['check_msg'], 'Sees 2 zones'));
    $cf(null, [], []); eq(Traffic::autoLink($id), 0, 'running it again links nothing new');
    $db->query('TRUNCATE sw_traffic_sources'); fakeWeb(["$API/zones?per_page=50&page=1" => $json(['success' => false, 'errors' => [['message' => 'Invalid ' . $TOKEN]]], 403)]);
    $e = throws(TrafficException::class, fn () => Traffic::addCloudflare('Bad', $TOKEN)); ok(str_contains($e->getMessage(), 'did not accept the token') && !str_contains($e->getMessage(), $TOKEN), $e->getMessage()); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_traffic_sources')['n'], 0);
    throws(TrafficException::class, fn () => Traffic::addCloudflare('', $TOKEN));
});

test('first read takes 31 days, later reads 3; daily totals are upserted; paths and referrers are cleaned, capped per day, and replaced as a window; a page that left the top list goes', function () use ($reset, $cf, $site, $db, $TOKEN, $ago) {
    $reset(); $a = $site('art.example.com'); $seen = []; $day = [$ago(1), $ago(0)];
    $cf(function ($dims, $f, $b) use (&$seen, $day, $ago) {
        $seen[] = [$dims, $f['datetime_geq'], $f['clientRequestHTTPHost_in'], $f['requestSource'], $f['edgeResponseContentTypeName'] ?? null];
        if ($dims === ['date']) { return [['dimensions' => ['date' => $day[0]], 'count' => 1000, 'sum' => ['visits' => 300, 'edgeResponseBytes' => 9000]], ['dimensions' => ['date' => $day[1]], 'count' => 50, 'sum' => ['visits' => 20, 'edgeResponseBytes' => 100]], ['dimensions' => ['date' => 'junk'], 'count' => 9], ['dimensions' => ['date' => '2001-01-01'], 'count' => 9]]; }
        if ($dims[1] === 'clientRequestPath') { $rows = []; foreach (range(1, 60) as $i) { $rows[] = ['dimensions' => ['date' => $day[0], 'clientRequestPath' => "/page-$i"], 'count' => 1000 - $i]; } $rows[] = ['dimensions' => ['date' => $day[0], 'clientRequestPath' => "no-slash"], 'count' => 5000]; $rows[] = ['dimensions' => ['date' => $day[0], 'clientRequestPath' => "/ev\nil<script>"], 'count' => 4000]; return $rows; }
        return [['dimensions' => ['date' => $day[0], 'clientRefererHost' => 'Google.com'], 'count' => 70], ['dimensions' => ['date' => $day[0], 'clientRefererHost' => "evil\nhost<b>"], 'count' => 5], ['dimensions' => ['date' => $day[0], 'clientRefererHost' => ''], 'count' => 99]];
    });
    $id = Traffic::addCloudflare('Main', $TOKEN); $r = Traffic::handleJob(['site_id' => $a, 'source_id' => $id]); eq($r['data']['days'], 2, 'junk and implausible dates are dropped');
    eq([$seen[0][0], $seen[0][1], $seen[0][2], $seen[0][3]], [['date'], $ago(30) . 'T00:00:00Z', ['art.example.com', 'www.art.example.com'], 'eyeball'], 'the first read: 31 days, the site and its www, real visitors only'); eq($seen[1][4], 'html', 'top pages count HTML pages only');
    $d = array_column($db->fetchAll('SELECT day, requests, visits, bytes FROM sw_traffic_daily ORDER BY day'), null, 'day'); eq([(int)$d[$day[0]]['requests'], (int)$d[$day[0]]['visits'], (int)$d[$day[0]]['bytes']], [1000, 300, 9000]); eq(count($d), 2);
    eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_traffic_paths')['n'], 50, 'at most 50 pages a day'); ok($db->fetchOne("SELECT 1 x FROM sw_traffic_paths WHERE path = '/page-1'") !== null && $db->fetchOne("SELECT 1 x FROM sw_traffic_paths WHERE path = 'no-slash'") === null, 'a path must start with /'); ok(!str_contains(json_encode($db->fetchAll('SELECT path FROM sw_traffic_paths')), "\\n"), 'control characters are removed');
    eq(array_column($db->fetchAll('SELECT host FROM sw_traffic_referrers ORDER BY requests DESC'), 'host'), ['google.com', 'evilhostb'], 'host names are cleaned to plain host characters, an empty one dropped');
    Traffic::handleJob(['site_id' => $a, 'source_id' => $id]); $dateCalls = array_values(array_filter($seen, fn ($x) => $x[0] === ['date'])); eq($dateCalls[1][1], $ago(2) . 'T00:00:00Z', 'later reads: 3 days'); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_traffic_daily')['n'], 2, 'upserted, not duplicated'); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_traffic_paths')['n'], 50);
    $l = $db->fetchOne('SELECT last_status, last_error, note FROM sw_traffic_links'); eq([$l['last_status'], $l['last_error'], $l['note']], ['ok', null, null]);
});

test('a read longer than the plan allows is split into the windows that fit, merged, clamped to how far back Cloudflare looks, and sized to its row limit; a plan without these analytics is refused plainly; if Cloudflare will not say, one day at a time', function () use ($reset, $cf, $site, $db, $TOKEN, $ago) {
    $reset(); $a = $site('art.example.com'); $windows = []; $limit = null;
    $gql = function ($dims, $f, $b) use (&$windows, &$limit, $ago) { if (count($dims) === 1) { $windows[] = [substr($f['datetime_geq'], 0, 10), substr($f['datetime_lt'], 0, 10)]; $limit = (int)preg_match('/limit: (\d+)/', $b['query'], $m) ? (int)$m[1] : null; return [['dimensions' => ['date' => substr($f['datetime_geq'], 0, 10)], 'count' => 10, 'sum' => ['visits' => 1, 'edgeResponseBytes' => 1]]]; } return []; };
    $days = fn (array $w) => (int)((strtotime($w[1]) - strtotime($w[0])) / 86400);
    $cf($gql, [], null, ['enabled' => true, 'maxDuration' => 86400 * 3, 'notOlderThan' => 86400 * 400, 'maxPageSize' => 777]); $id = Traffic::addCloudflare('Main', $TOKEN); Traffic::handleJob(['site_id' => $a, 'source_id' => $id]);
    ok(count($windows) >= 11 && max(array_map($days, $windows)) <= 3, 'a 31-day read in windows of at most 3 days: ' . count($windows)); eq($windows[0][0], $ago(30), 'starts where it should'); eq(end($windows)[1], gmdate('Y-m-d', time() + 86400), 'ends where it should'); eq($limit, 777, 'the row limit comes from Cloudflare');
    for ($i = 1; $i < count($windows); $i++) { eq($windows[$i][0], $windows[$i - 1][1], 'no gap and no overlap'); } eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_traffic_daily')['n'], count($windows), 'every window\'s rows are kept');
    $windows = []; $db->query('TRUNCATE sw_traffic_daily'); $cf($gql, [], null, ['enabled' => true, 'maxDuration' => 86400 * 40, 'notOlderThan' => 86400 * 10, 'maxPageSize' => 5000]); Traffic::handleJob(['site_id' => $a, 'source_id' => $id]); eq($windows[0][0], $ago(9), 'clamped to the 10 days Cloudflare can look back'); eq(count($windows), 1, 'one window when the plan allows it');
    $windows = []; $db->query('TRUNCATE sw_traffic_daily'); $cf($gql, [], null, ['__error' => true]); Traffic::handleJob(['site_id' => $a, 'source_id' => $id]); ok(count($windows) >= 30 && max(array_map($days, $windows)) === 1, 'Cloudflare would not say: one day at a time (' . count($windows) . ' windows)');
    $cf($gql, [], null, ['enabled' => false, 'maxDuration' => 86400, 'notOlderThan' => 0, 'maxPageSize' => 1000]); $e = throws(JobFailedException::class, fn () => Traffic::handleJob(['site_id' => $a, 'source_id' => $id])); ok(str_contains($e->getMessage(), 'does not offer these analytics for this zone'), $e->getMessage());
});

test('if the top pages or referrers cannot be read the totals are still kept and the page says what is missing; if the totals fail the link says why, alerts once, and the job fails without the token', function () use ($reset, $cf, $site, $db, $TOKEN, $ago, $API, $json) {
    $reset(); $a = $site('art.example.com');
    $cf(function ($dims) use ($ago) { if (count($dims) > 1) { return null; } return [['dimensions' => ['date' => $ago(0)], 'count' => 10, 'sum' => ['visits' => 4, 'edgeResponseBytes' => 1]]]; }, ["$API/graphql" => function ($r) use ($json, $ago) {
        $b = json_decode($r['body'], true); if (str_contains($b['query'], 'settings {')) { return $json(['data' => ['viewer' => ['zones' => [['settings' => ['httpRequestsAdaptiveGroups' => ['enabled' => true, 'maxDuration' => 86400 * 40, 'notOlderThan' => 86400 * 400, 'maxPageSize' => 10000]]]]]]]); }
        if (str_contains($b['query'], 'clientRequestPath') || str_contains($b['query'], 'clientRefererHost')) { return $json(['data' => null, 'errors' => [['message' => 'unknown field "clientRefererHost"']]]); }
        return $json(['data' => ['viewer' => ['zones' => [['httpRequestsAdaptiveGroups' => [['dimensions' => ['date' => $ago(0)], 'count' => 10, 'sum' => ['visits' => 4, 'edgeResponseBytes' => 1]]]]]]]]); }]);
    $id = Traffic::addCloudflare('Main', $TOKEN); $r = Traffic::handleJob(['site_id' => $a, 'source_id' => $id]); eq($r['data']['days'], 1); $l = $db->fetchOne('SELECT last_status, note FROM sw_traffic_links'); eq($l['last_status'], 'ok'); ok(str_contains((string)$l['note'], 'Top pages could not be read') && str_contains((string)$l['note'], 'Referrers could not be read'), (string)$l['note']);
    fakeWeb(["$API/zones?per_page=50&page=1" => $json(['result' => [], 'result_info' => ['total_pages' => 1]]), "$API/graphql" => $json(['data' => null, 'errors' => [['message' => 'zone does not have access to the path ' . $TOKEN]]])]);
    $e = throws(JobFailedException::class, fn () => Traffic::handleJob(['site_id' => $a, 'source_id' => $id])); ok(!str_contains($e->getMessage(), $TOKEN) && str_contains($e->getMessage(), 'does not have access'), $e->getMessage());
    $l = $db->fetchOne('SELECT last_status, last_error FROM sw_traffic_links'); eq($l['last_status'], 'error'); ok(!str_contains((string)$l['last_error'], $TOKEN), (string)$l['last_error']); eq((int)$db->fetchOne("SELECT COUNT(*) n FROM sw_jobs WHERE type = 'alert'")['n'], 1); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_traffic_daily')['n'], 1, 'earlier numbers are kept');
    foreach ([[401, 'did not accept the token'], [429, 'limiting requests'], [503, 'HTTP 503']] as [$code, $say]) { fakeWeb(["$API/graphql" => [$code, [], '{}']]); $e = throws(JobFailedException::class, fn () => Traffic::handleJob(['site_id' => $a, 'source_id' => $id])); ok(str_contains($e->getMessage(), $say), "$code: " . $e->getMessage()); }
    eq(Traffic::handleJob(['site_id' => 9999, 'source_id' => $id])['data'], ['skipped' => true], 'a link that no longer exists is skipped');
});

test('countries, device types and response codes are read and cleaned; a plan that refuses referrers is a fact, not a fault: no warning, not asked again for a week, asked again after; the page data says so', function () use ($reset, $cf, $site, $db, $TOKEN, $ago, $API, $json) {
    $reset(); $a = $site('art.example.com'); $calls = []; $d = $ago(1);
    $handler = function ($r) use ($json, &$calls, $d) {
        $b = json_decode($r['body'], true);
        if (str_contains($b['query'], 'settings {')) { return $json(['data' => ['viewer' => ['zones' => [['settings' => ['httpRequestsAdaptiveGroups' => ['enabled' => true, 'maxDuration' => 86400 * 30, 'notOlderThan' => 86400 * 31, 'maxPageSize' => 10000]]]]]]]); }
        preg_match('/dimensions \{ ([^}]*) \}/', $b['query'], $m); $dims = preg_split('/\s+/', trim($m[1])); $dim = $dims[1] ?? null; $calls[] = $dim; $f = $b['variables']['filter'];
        if ($d < substr($f['datetime_geq'], 0, 10) || $d >= substr($f['datetime_lt'], 0, 10)) { return $json(['data' => ['viewer' => ['zones' => [['httpRequestsAdaptiveGroups' => []]]]]]); }   // a day belongs to one window only, as in Cloudflare
        if ($dim === 'clientRefererHost') { return $json(['data' => null, 'errors' => [['message' => "zone 'x' does not have access to the field 'clientrefererhost' from the path"]]]); }
        $rows = match ($dim) {
            null => [['dimensions' => ['date' => $d], 'count' => 100, 'sum' => ['visits' => 40, 'edgeResponseBytes' => 1]]],
            'clientCountryName' => [['dimensions' => ['date' => $d, 'clientCountryName' => 'us'], 'count' => 9], ['dimensions' => ['date' => $d, 'clientCountryName' => '<b>evil</b>'], 'count' => 99], ['dimensions' => ['date' => $d, 'clientCountryName' => 'T1'], 'count' => 2]],
            'clientDeviceType' => [['dimensions' => ['date' => $d, 'clientDeviceType' => 'Mobile'], 'count' => 6], ['dimensions' => ['date' => $d, 'clientDeviceType' => 'desktop'], 'count' => 4], ['dimensions' => ['date' => $d, 'clientDeviceType' => 'bad value!'], 'count' => 50]],
            'edgeResponseStatus' => [['dimensions' => ['date' => $d, 'edgeResponseStatus' => 200], 'count' => 90], ['dimensions' => ['date' => $d, 'edgeResponseStatus' => 404], 'count' => 7], ['dimensions' => ['date' => $d, 'edgeResponseStatus' => 'abc'], 'count' => 5], ['dimensions' => ['date' => $d, 'edgeResponseStatus' => 999], 'count' => 5]],
            default => [],
        };
        return $json(['data' => ['viewer' => ['zones' => [['httpRequestsAdaptiveGroups' => $rows]]]]]);
    };
    $cf(null, ["$API/graphql" => $handler]); $id = Traffic::addCloudflare('Main', $TOKEN); $r = Traffic::handleJob(['site_id' => $a, 'source_id' => $id]);
    $k = fn (string $kind) => $db->fetchAll("SELECT k, requests FROM sw_traffic_breakdown WHERE kind = '$kind' ORDER BY requests DESC");
    eq(array_column($k('country'), 'requests', 'k'), ['US' => 9, 'T1' => 2], 'upper-cased, markup dropped'); eq(array_column($k('device'), 'requests', 'k'), ['mobile' => 6, 'desktop' => 4]); eq(array_column($k('status'), 'requests', 'k'), ['200' => 90, '404' => 7], 'only real HTTP codes');
    $l = $db->fetchOne('SELECT last_status, note, unavailable FROM sw_traffic_links'); eq([$l['last_status'], $l['note']], ['ok', null]); $u = json_decode($l['unavailable'], true); ok(isset($u['referrers']) && $u['referrers'] > gmdate('Y-m-d', time() + 6 * 86400), 'remembered for about a week'); eq($r['data']['notes'], [], 'no warning for a plan limit');
    $n1 = count(array_keys($calls, 'clientRefererHost', true)); eq($n1, 1); Traffic::handleJob(['site_id' => $a, 'source_id' => $id]); eq(count(array_keys($calls, 'clientRefererHost', true)), 1, 'not asked again while remembered');
    $db->query("UPDATE sw_traffic_links SET unavailable = :u", ['u' => json_encode(['referrers' => $ago(1)])]); Traffic::handleJob(['site_id' => $a, 'source_id' => $id]); eq(count(array_keys($calls, 'clientRefererHost', true)), 2, 'asked again once the week is over');
    $v = Traffic::siteView($a)['sources'][0]; eq($v['countries'], [['US', 9], ['T1', 2]]); eq($v['devices'], [['mobile', 6], ['desktop', 4]]); eq($v['statuses'], [['200', 90], ['404', 7]]); eq($v['unavailable'], ['referrers']); eq($v['referrers'], []);
    $db->query("UPDATE sw_traffic_links SET unavailable = :u", ['u' => json_encode(['referrers' => $ago(1)])]); eq(Traffic::siteView($a)['sources'][0]['unavailable'], [], 'an expired memory is not shown');
});

test('what is kept is shown: this week against the one before (only when there is enough history), top pages and referrers, and a row per site with nothing invented for a site that is not linked', function () use ($reset, $cf, $site, $db, $TOKEN, $ago) {
    $reset(); $a = $site('art.example.com'); $b = $site('www.other.org'); $c = $site('nozone.net'); $cf(); $id = Traffic::addCloudflare('Main', $TOKEN);
    foreach (range(0, 20) as $d) { $db->query("INSERT INTO sw_traffic_daily (site_id, source, day, requests, visits, bytes) VALUES ($a, 'cloudflare', '{$ago($d)}', " . ($d < 7 ? 200 : 100) . ", " . ($d < 7 ? 50 : 40) . ", 1)"); }
    $db->query("INSERT INTO sw_traffic_daily (site_id, source, day, requests, visits, bytes) VALUES ($b, 'cloudflare', '{$ago(1)}', 30, 10, 1)");
    $db->query("INSERT INTO sw_traffic_paths (site_id, source, day, path_hash, path, requests) VALUES ($a, 'cloudflare', '{$ago(1)}', 'h1', '/best', 90), ($a, 'cloudflare', '{$ago(2)}', 'h1', '/best', 60), ($a, 'cloudflare', '{$ago(2)}', 'h2', '/other', 10), ($a, 'cloudflare', '{$ago(100)}', 'h3', '/ancient', 999)");
    $db->query("INSERT INTO sw_traffic_referrers (site_id, source, day, host, requests) VALUES ($a, 'cloudflare', '{$ago(1)}', 'google.com', 40)");
    $v = Traffic::siteView($a)['sources'][0]; eq([$v['last7']['requests'], $v['last7']['visits']], [1400, 350]); eq([$v['prev7']['requests'], $v['prev7']['visits']], [700, 280]); eq($v['paths'], [['/best', 150], ['/other', 10]], 'the 100-day-old page is outside the 28 days'); eq($v['referrers'], [['google.com', 40]]); eq(count($v['days']), 21); eq($v['since'], $ago(20)); eq($v['label'], 'Cloudflare');
    $w = Traffic::siteView($b)['sources'][0]; eq($w['prev7'], null, 'one day of history: no comparison'); eq(Traffic::siteView($c), ['site_id' => $c, 'sources' => []]);
    $o = array_column(Traffic::overview(), null, 'id'); eq([$o[$a]['requests'], $o[$a]['prev_requests'], $o[$a]['linked']], [1400, 700, true]); eq([$o[$b]['requests'], $o[$b]['prev_requests']], [30, null]); eq([$o[$c]['linked'], $o[$c]['requests'], $o[$c]['visits']], [false, null, null]);
});

test('traffic_drop: a fall of the set percent over two whole weeks alerts once a week; small sites, short history, steady or rising traffic, and today\'s incomplete day do not; 0 turns it off', function () use ($reset, $cf, $site, $db, $TOKEN, $ago) {
    $reset(); $a = $site('art.example.com'); $cf(); Traffic::addCloudflare('Main', $TOKEN);
    Config::set('alerts', ['email_to' => [], 'teams_webhook' => 'https://example.webhook.office.com/x', 'telegram_token' => '', 'telegram_chat_id' => '', 'cooldown' => 0, 'login_failures' => 3, 'events' => ['traffic_drop']]);
    $alerts = fn () => (int)$db->fetchOne("SELECT COUNT(*) n FROM sw_jobs WHERE type = 'alert'")['n'];
    $fill = function (int $prev, int $cur, int $history = 20) use ($db, $a, $ago) { $db->query('TRUNCATE sw_traffic_daily'); foreach (range(1, $history) as $d) { $db->query("INSERT INTO sw_traffic_daily (site_id, source, day, requests) VALUES ($a, 'cloudflare', '{$ago($d)}', " . ($d <= 7 ? intdiv($cur, 7) : intdiv($prev, 7)) . ")"); } $db->query("INSERT INTO sw_traffic_daily (site_id, source, day, requests) VALUES ($a, 'cloudflare', '{$ago(0)}', 1)"); };
    ok(in_array('traffic_drop', Sitewright\Core\Alerts::EVENTS, true) && in_array('traffic_drop', (array)Config::defaults()['alerts']['events'], true), 'registered, on by default');
    $fill(7000, 2800); ok(Traffic::checkDrop($a, 'Art'), 'down 60%: alert'); eq($alerts(), 1); $m = json_decode($db->fetchOne("SELECT payload FROM sw_jobs WHERE type = 'alert'")['payload'], true); ok(str_contains($m['message'], 'Art: traffic fell 60%') && str_contains($m['message'], '2,800') && str_contains($m['message'], '7,000'), $m['message']);
    Traffic::checkDrop($a, 'Art'); eq($alerts(), 1, 'the same week: not again');
    eq($db->fetchOne("SELECT v FROM sw_kv WHERE k = 'tdrop_$a'")['v'], gmdate('o-W'), 'the week of the alert is remembered'); $db->query("UPDATE sw_kv SET v = '2000-01' WHERE k = 'tdrop_$a'"); ok(Traffic::checkDrop($a, 'Art') === true, 'a later week: alerts again'); eq($alerts(), 2); $fill(7000, 3600); $db->query('TRUNCATE sw_jobs'); $db->query('TRUNCATE sw_alert_log'); $db->query("DELETE FROM sw_kv WHERE k LIKE 'tdrop_%'"); ok(!Traffic::checkDrop($a, 'Art'), 'down 48.6%: under the 50% line'); eq($alerts(), 0);
    $fill(7000, 7700); ok(!Traffic::checkDrop($a, 'Art'), 'rising'); $fill(350, 0); ok(!Traffic::checkDrop($a, 'Art'), 'a tiny site (350 requests a week) is too small for a percentage'); $fill(7000, 2800, 10); ok(!Traffic::checkDrop($a, 'Art'), 'only 10 days of history');
    $fill(7000, 2800); $c = Config::get('traffic'); $c['drop_percent'] = 0; Config::set('traffic', $c); ok(!Traffic::checkDrop($a, 'Art'), 'off'); $c['drop_percent'] = 30; Config::set('traffic', $c); $fill(7000, 4200); ok(Traffic::checkDrop($a, 'Art'), 'a 30% line catches a 40% fall'); $c['drop_percent'] = 50; Config::set('traffic', $c);
    $db->query('TRUNCATE sw_traffic_daily'); foreach (range(1, 20) as $d) { $db->query("INSERT INTO sw_traffic_daily (site_id, source, day, requests) VALUES ($a, 'cloudflare', '{$ago($d)}', 1000)"); } $db->query("INSERT INTO sw_traffic_daily (site_id, source, day, requests) VALUES ($a, 'cloudflare', '{$ago(0)}', 1)"); $db->query('TRUNCATE sw_jobs'); ok(!Traffic::checkDrop($a, 'Art'), 'a steady site is quiet even though today has only a few requests so far');
});

test('linking by hand: any zone of the account, replaced in place, cleared with an empty zone; a zone the account cannot see is refused', function () use ($reset, $cf, $site, $db, $TOKEN, $Z1, $Z2) {
    $reset(); $c = $site('nozone.net'); $cf(); $id = Traffic::addCloudflare('Main', $TOKEN); eq(Traffic::links(), []);
    Traffic::link($c, $id, $Z2); $l = Traffic::links()[0]; eq([$l['zone_id'], $l['zone_name'], $l['host']], [$Z2, 'other.org', 'nozone.net']); Traffic::link($c, $id, $Z1); eq(count(Traffic::links()), 1); eq(Traffic::links()[0]['zone_id'], $Z1);
    $e = throws(TrafficException::class, fn () => Traffic::link($c, $id, str_repeat('c', 32))); ok(str_contains($e->getMessage(), 'not available to this Cloudflare account')); throws(TrafficException::class, fn () => Traffic::link(99999, $id, $Z1)); eq(Traffic::links()[0]['zone_id'], $Z1, 'a refusal changes nothing');
    Traffic::link($c, $id, ''); eq(Traffic::links(), []);
});

test('scheduling: a few reads are queued per minute, each link at most once at a time, and links already waiting are passed over so the rest are not starved; only links not read within the interval are due', function () use ($reset, $cf, $site, $db, $TOKEN) {
    $reset(); foreach (range(1, 7) as $i) { $site("s$i.example.com"); } $cf(null, [], [['id' => str_repeat('a', 32), 'name' => 'example.com']]); $id = Traffic::addCloudflare('Main', $TOKEN); eq(count(Traffic::links()), 7);
    $jobs = fn () => (int)$db->fetchOne("SELECT COUNT(*) n FROM sw_jobs WHERE type = 'traffic_sync' AND status = 'queued'")['n'];
    eq(Traffic::scheduleDue(), 5, 'at most five a minute'); eq(Traffic::scheduleDue(), 2, 'the next minute: the two that were not reached, not the five that are already waiting'); eq(Traffic::scheduleDue(), 0, 'now every link has a job'); eq($jobs(), 7);
    $db->query("TRUNCATE sw_jobs"); $db->query("UPDATE sw_traffic_links SET last_sync_at = UTC_TIMESTAMP()"); eq(Traffic::scheduleDue(), 0, 'read just now: not due');
    $db->query("UPDATE sw_traffic_links SET last_sync_at = UTC_TIMESTAMP() - INTERVAL 3 HOUR WHERE site_id = (SELECT MIN(id) FROM sw_sites)"); eq(Traffic::scheduleDue(), 1, 'only the stale one'); eq(Traffic::queueUnlessOpen((int)$db->fetchOne('SELECT MIN(id) i FROM sw_sites')['i'], $id, null), 0, 'and not twice');
});

test('old top lists are purged but daily totals stay; removing an account removes its links and keeps the numbers; removing a site removes its traffic', function () use ($reset, $cf, $site, $db, $TOKEN, $ago) {
    $reset(); $a = $site('art.example.com'); $cf(); $id = Traffic::addCloudflare('Main', $TOKEN);
    $db->query("INSERT INTO sw_traffic_daily (site_id, source, day, requests) VALUES ($a, 'cloudflare', '{$ago(500)}', 5), ($a, 'cloudflare', '{$ago(1)}', 6)");
    $db->query("INSERT INTO sw_traffic_paths (site_id, source, day, path_hash, path, requests) VALUES ($a, 'cloudflare', '{$ago(500)}', 'h', '/old', 1), ($a, 'cloudflare', '{$ago(1)}', 'h', '/new', 1)"); $db->query("INSERT INTO sw_traffic_referrers (site_id, source, day, host, requests) VALUES ($a, 'cloudflare', '{$ago(500)}', 'old.example', 1), ($a, 'cloudflare', '{$ago(1)}', 'new.example', 1)");
    eq(Traffic::purge(), 2); eq([(int)$db->fetchOne('SELECT COUNT(*) n FROM sw_traffic_daily')['n'], (int)$db->fetchOne('SELECT COUNT(*) n FROM sw_traffic_paths')['n'], (int)$db->fetchOne('SELECT COUNT(*) n FROM sw_traffic_referrers')['n']], [2, 1, 1], 'totals are kept');
    Traffic::removeSource($id); eq(Traffic::links(), []); eq(Traffic::sources(), []); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_traffic_daily')['n'], 2, 'the numbers already kept stay');
    $cf(); $id2 = Traffic::addCloudflare('Again', $TOKEN); eq(count(Traffic::links()), 1);
    $res = resp(fn () => (new Sitewright\Core\SiteController())->delete(['id' => (string)$a])); eq($res['status'], 200); eq([(int)$db->fetchOne('SELECT COUNT(*) n FROM sw_traffic_daily')['n'], (int)$db->fetchOne('SELECT COUNT(*) n FROM sw_traffic_links')['n'], (int)$db->fetchOne('SELECT COUNT(*) n FROM sw_traffic_paths')['n']], [0, 0, 0]);
});

test('API: everyone signed in reads the numbers; only administrators connect accounts, link sites and read now; the token never comes back', function () use ($reset, $cf, $site, $db, $TOKEN, $base, $Z1) {
    $reset(); $a = $site('art.example.com'); $cf(); $v = new TestHttp($base); eq($v->login('vera', 'viewer passphrase long here')['status'], 200);
    $db->query("INSERT INTO sw_traffic_daily (site_id, source, day, requests, visits) VALUES ($a, 'cloudflare', '" . gmdate('Y-m-d') . "', 12, 5)");
    $c = TrafficController::class; $r = call($c, 'add', ['method' => 'POST', 'body' => ['name' => 'Main', 'token' => $TOKEN]]); eq($r['status'], 201); eq($r['json']['data']['linked'], 1); ok(!str_contains(json_encode($r), $TOKEN)); $id = $r['json']['data']['id'];
    eq((int)$db->fetchOne("SELECT COUNT(*) n FROM sw_jobs WHERE type = 'traffic_sync'")['n'], 1, 'a read is queued for each linked site');
    eq($v->api('GET', "/api/traffic?site_id=$a")['status'], 200); eq($v->api('GET', '/api/traffic')['status'], 200); eq($v->api('GET', '/api/traffic?site_id=99999')['status'], 404);
    foreach ([['GET', '/api/traffic/sources', null], ['POST', '/api/traffic/sources', ['name' => 'x', 'token' => $TOKEN]], ['POST', "/api/traffic/sources/$id/test", []], ['DELETE', "/api/traffic/sources/$id", null], ['POST', '/api/traffic/link', ['site_id' => $a, 'source_id' => $id, 'zone_id' => '']], ['POST', '/api/traffic/sync', []]] as [$m, $p, $b]) { eq($v->api($m, $p, $b)['status'], 403, "$m $p"); }
    $s = call($c, 'sources'); eq($s['status'], 200); eq(count($s['json']['data']['sources'][0]['zones']), 2); ok(!str_contains(json_encode($s), $TOKEN) && !str_contains(json_encode($s), 'secret_enc'), 'no secret in the list'); eq(count($s['json']['data']['links']), 1);
    eq(call($c, 'test', [], ['id' => (string)$id])['json']['data']['ok'], true);
    foreach ([['site_id' => 0, 'source_id' => $id, 'zone_id' => ''], ['site_id' => $a, 'source_id' => 0, 'zone_id' => ''], ['site_id' => $a, 'source_id' => $id, 'zone_id' => 'bad zone']] as $bad) { eq(call($c, 'link', ['method' => 'POST', 'body' => $bad])['status'], 400, json_encode($bad)); }
    $l = call($c, 'link', ['method' => 'POST', 'body' => ['site_id' => $a, 'source_id' => $id, 'zone_id' => $Z1]]); eq($l['status'], 200); $cl = call($c, 'link', ['method' => 'POST', 'body' => ['site_id' => $a, 'source_id' => $id, 'zone_id' => '']]); eq([$cl['status'], $cl['json']['data']['job_id']], [200, null]);
    eq(call($c, 'add', ['method' => 'POST', 'body' => ['name' => 'Bad', 'token' => 'short']])['status'], 400); $db->query('TRUNCATE sw_jobs'); call($c, 'link', ['method' => 'POST', 'body' => ['site_id' => $a, 'source_id' => $id, 'zone_id' => $Z1]]); $db->query('TRUNCATE sw_jobs');
    $sy = call($c, 'sync', ['method' => 'POST', 'body' => []]); eq([$sy['status'], $sy['json']['data']['queued']], [202, 1]); eq(call($c, 'sync', ['method' => 'POST', 'body' => []])['json']['data']['queued'], 0, 'already queued');
    eq(call($c, 'remove', [], ['id' => (string)$id])['status'], 200);
});

test('your own addresses (Settings) are left out of the Cloudflare counts: single addresses are sent as a filter, ranges and junk are not; a Cloudflare that refuses the filter still gives numbers, with a note; changing the list re-reads the window', function () use ($reset, $cf, $site, $db, $TOKEN, $ago, $API, $json) {
    $reset(); $a = $site('art.example.com'); $seen = []; $refuse = false; $d = $ago(1);
    Config::set('traffic.exclude_ips', ['203.0.113.7', '198.51.100.0/24', 'not an address', '2001:db8::1/128']);
    eq(TrafficCloudflare::ownIps(), ['203.0.113.7', '2001:db8::1'], 'single addresses only');
    $cf(function ($dims, $f) use (&$seen, $d) { $seen[] = $f; return count($dims) > 1 ? [] : [['dimensions' => ['date' => $d], 'count' => 5, 'sum' => ['visits' => 2, 'edgeResponseBytes' => 1]]]; }, ["$API/graphql" => function ($r) use ($json, &$seen, &$refuse, $d) {
        $b = json_decode($r['body'], true);
        if (str_contains($b['query'], 'settings {')) { return $json(['data' => ['viewer' => ['zones' => [['settings' => ['httpRequestsAdaptiveGroups' => ['enabled' => true, 'maxDuration' => 86400 * 30, 'notOlderThan' => 86400 * 31, 'maxPageSize' => 10000]]]]]]]); }
        $f = $b['variables']['filter']; $seen[] = $f;
        if ($refuse && isset($f['clientIP_notin'])) { return $json(['data' => null, 'errors' => [['message' => 'unknown field clientIP_notin']]]); }
        preg_match('/dimensions \{ ([^}]*) \}/', $b['query'], $m); $dims = preg_split('/\s+/', trim($m[1]));
        return $json(['data' => ['viewer' => ['zones' => [['httpRequestsAdaptiveGroups' => count($dims) > 1 ? [] : [['dimensions' => ['date' => $d], 'count' => 5, 'sum' => ['visits' => 2, 'edgeResponseBytes' => 1]]]]]]], 'errors' => null]);
    }]);
    $id = Traffic::addCloudflare('Main', $TOKEN); $r = Traffic::handleJob(['site_id' => $a, 'source_id' => $id]);
    ok($seen !== [] && $seen[0]['clientIP_notin'] === ['203.0.113.7', '2001:db8::1'], 'the filter is sent'); eq($db->fetchOne('SELECT note FROM sw_traffic_links')['note'], null);
    $seen = []; Traffic::handleJob(['site_id' => $a, 'source_id' => $id]); eq(substr($seen[0]['datetime_geq'], 0, 10), $ago(2), 'unchanged list: only the newest days are re-read');
    Config::set('traffic.exclude_ips', ['203.0.113.7']); $seen = []; Traffic::handleJob(['site_id' => $a, 'source_id' => $id]); eq(substr($seen[0]['datetime_geq'], 0, 10), $ago(30), 'a changed list: the whole window is read again');
    $refuse = true; Config::set('traffic.exclude_ips', ['203.0.113.9']); $seen = []; $r = Traffic::handleJob(['site_id' => $a, 'source_id' => $id]);
    ok(str_contains((string)$db->fetchOne('SELECT note FROM sw_traffic_links')['note'], 'include them'), 'said plainly'); ok(!isset(end($seen)['clientIP_notin']), 'asked again without it'); eq((int)$db->fetchOne('SELECT SUM(requests) n FROM sw_traffic_daily')['n'], 5);
    Config::set('traffic.exclude_ips', []);
});
