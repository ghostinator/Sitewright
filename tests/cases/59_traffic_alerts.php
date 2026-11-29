<?php
use Sitewright\Core\{Config, GoogleAnalytics, Traffic, WeeklySummary};

// Alerts from Google Analytics (visits fell) and from Cloudflare's response codes (server errors, a jump of "not found"), and the Analytics line of the weekly summary.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb();
Config::set('alerts', ['email_to' => [], 'teams_webhook' => 'https://example.webhook.office.com/x', 'telegram_token' => '', 'telegram_chat_id' => '', 'cooldown' => 0, 'login_failures' => 3, 'events' => ['traffic_drop', 'weekly_summary']]);
$NOW = strtotime('2026-09-16 12:00:00 UTC'); $d = fn (int $n) => gmdate('Y-m-d', $NOW - $n * 86400);   // d(1) is "yesterday"
$reset = function () use ($db) { foreach (['sites', 'ga_links', 'ga_daily', 'traffic_breakdown', 'jobs', 'alert_log', 'rate_limits', 'kv'] as $t) { $db->query("TRUNCATE sw_$t"); } return (int)$db->insert('sites', ['name' => 'School', 'base_url' => 'https://school.example', 'secret_enc' => '', 'sync_enabled' => 0]); };
$alerts = function () use ($db): array { return array_map(fn ($r) => (string)json_decode($r['payload'], true)['message'], $db->fetchAll("SELECT payload FROM sw_jobs WHERE type = 'alert' ORDER BY id")); };
$ga = function (int $site, int $cur, int $prev, string $status = 'ok') use ($db, $d) {
    $db->query('TRUNCATE sw_ga_daily'); $db->query('DELETE FROM sw_ga_links');
    $db->query("INSERT INTO sw_ga_links (site_id, account_id, property_id, property_name, last_status, end_day) VALUES ($site, 1, 'properties/1', 'P', '$status', '{$d(1)}')");
    foreach (range(1, 7) as $i) { $db->query("INSERT INTO sw_ga_daily (site_id, day, sessions, users, views, engaged) VALUES ($site, '{$d($i)}', " . intdiv($cur, 7) . ', 1, 1, 1)'); }
    foreach (range(8, 14) as $i) { $db->query("INSERT INTO sw_ga_daily (site_id, day, sessions, users, views, engaged) VALUES ($site, '{$d($i)}', " . intdiv($prev, 7) . ', 1, 1, 1)'); }
};

test('Google Analytics drop: visits down by the set percent against the week before alert once a week; small sites, a failed read, steady traffic and 0 (off) do not', function () use ($reset, $ga, $alerts, $db, $NOW) {
    $site = $reset(); Config::set('traffic', ['drop_percent' => 50, 'drop_min_requests' => 700, 'error_percent' => 2, 'sync_minutes' => 60, 'keep_days' => 400]);
    $ga($site, 140, 700); ok(GoogleAnalytics::checkDrop($site, $NOW), 'down 80%: alert'); eq(count($alerts()), 1); ok(str_contains($alerts()[0], 'School: visits fell 80% in Google Analytics (140 sessions') && str_contains($alerts()[0], '700 in the 7 before'), $alerts()[0]);
    ok(!GoogleAnalytics::checkDrop($site, $NOW), 'the same week: not again'); eq(count($alerts()), 1);
    $db->query('TRUNCATE sw_kv'); $ga($site, 140, 700, 'error'); ok(!GoogleAnalytics::checkDrop($site, $NOW), 'a failed read looks like zero visits and is never compared');
    $ga($site, 20, 42); ok(!GoogleAnalytics::checkDrop($site, $NOW), 'a week of fewer than 50 sessions is too small'); $ga($site, 400, 700); ok(!GoogleAnalytics::checkDrop($site, $NOW), 'down 43%: under the 50% set');
    $ga($site, 700, 700); ok(!GoogleAnalytics::checkDrop($site, $NOW), 'steady'); Config::set('traffic', ['drop_percent' => 0] + (array)Config::get('traffic')); $ga($site, 7, 700); ok(!GoogleAnalytics::checkDrop($site, $NOW), '0 turns it off'); eq(count($alerts()), 1);
});

test('Cloudflare response codes: 5xx at the set share of yesterday, or 404 tripling against the 7 days before, alert once a day each; quiet days, small days and 0 (off) do not', function () use ($reset, $db, $d, $alerts, $NOW) {
    $site = $reset(); Config::set('traffic', ['drop_percent' => 50, 'drop_min_requests' => 700, 'error_percent' => 2, 'sync_minutes' => 60, 'keep_days' => 400]);
    $put = function (int $day, array $codes) use ($db, $site, $d) { foreach ($codes as $code => $n) { $db->query("INSERT INTO sw_traffic_breakdown (site_id, source, day, kind, k, requests) VALUES ($site, 'cloudflare', '{$d($day)}', 'status', '$code', $n)"); } };
    foreach (range(2, 8) as $i) { $put($i, ['200' => 900, '404' => 50]); }   // the week before: 5% not found
    $put(1, ['200' => 970, '503' => 30]); eq(Traffic::checkErrors($site, 'School', $NOW), ['5xx'], '3% server errors'); ok(str_contains($alerts()[0], 'server errors (5xx) were 3% of requests yesterday (30 of 1,000)'), $alerts()[0]);
    eq(Traffic::checkErrors($site, 'School', $NOW), [], 'once a day'); eq(count($alerts()), 1);
    $db->query('TRUNCATE sw_traffic_breakdown'); $db->query('TRUNCATE sw_kv'); foreach (range(2, 8) as $i) { $put($i, ['200' => 900, '404' => 50]); } $put(1, ['200' => 700, '404' => 300]);
    eq(Traffic::checkErrors($site, 'School', $NOW), ['404'], '404 went from 5% to 30%'); ok(str_contains($alerts()[1], '"not found" (404) answers jumped to 30%') && str_contains($alerts()[1], 'against 5% the 7 days before'), $alerts()[1]);
    $db->query('TRUNCATE sw_traffic_breakdown'); $db->query('TRUNCATE sw_kv'); foreach (range(2, 8) as $i) { $put($i, ['200' => 500, '404' => 400]); } $put(1, ['200' => 500, '404' => 450]); eq(Traffic::checkErrors($site, 'School', $NOW), [], 'a site that is always scanned is not news');
    $db->query('TRUNCATE sw_traffic_breakdown'); $put(1, ['200' => 150, '503' => 40]); eq(Traffic::checkErrors($site, 'School', $NOW), [], 'under 200 requests: too few');
    $db->query('TRUNCATE sw_traffic_breakdown'); $put(1, ['200' => 900, '503' => 300]); Config::set('traffic', ['error_percent' => 0] + (array)Config::get('traffic')); eq(Traffic::checkErrors($site, 'School', $NOW), [], '0 turns it off'); eq(count($alerts()), 2);
});

test('weekly summary: a site with a good Google Analytics read gets one line with its sessions and the change; none for a failed read', function () use ($reset, $ga, $NOW) {
    $site = $reset(); $ga($site, 140, 98); $t = WeeklySummary::build($NOW); ok(str_contains($t, 'Visits (Google Analytics): 140 sessions in the last 7 days, +43% against the week before'), $t);
    $ga($site, 140, 98, 'error'); ok(!str_contains(WeeklySummary::build($NOW), 'Google Analytics'), 'a failed read says nothing');
});
