<?php
use Sitewright\Core\{DashboardHealth, Config, Database};

// What needs attention, from saved reads only: each problem type and its threshold, old reads count as unknown, and the route is for administrators only.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); $NOW = strtotime('2026-12-04 12:00:00 UTC');
$reset = function () use ($db) { foreach (['sites', 'hosting_accounts', 'site_hosting_facts', 'cloudflare_snapshot', 'watch_items', 'site_remote'] as $t) { $db->query("TRUNCATE sw_$t"); } return (int)$db->insert('sites', ['name' => 'Shop', 'base_url' => 'https://shop.example', 'secret_enc' => '', 'sync_enabled' => 0]); };
$fact = fn (int $id, string $k, array $d, string $at) => $db->insert('site_hosting_facts', ['site_id' => $id, 'kind' => $k, 'data_json' => json_encode($d), 'read_at' => $at]);
test('disk, backup and certificate problems come from saved reads, with the thresholds', function () use ($reset, $fact, $NOW, $db) {
    $id = $reset(); $fact($id, 'usage', ['disk' => ['percent' => 90]], '2026-12-03 12:00:00'); $fact($id, 'account', ['backups' => ['folders' => [['name' => 'backups', 'newest_days' => 12]]]], '2026-12-03 12:00:00'); $fact($id, 'ssl', ['verdict' => ['level' => 'bad', 'text' => 'Visitors get an expired certificate.'], 'days_left' => -2], '2026-12-03 12:00:00');
    $r = DashboardHealth::all($NOW); eq(array_column($r['items'], 'kind'), ['certificate', 'disk', 'backup']); eq(array_column($r['items'], 'level'), ['bad', 'warn', 'warn']); eq($r['sites'][$id]['problems'], 3);
    $db->query("UPDATE sw_site_hosting_facts SET data_json = '{\"disk\":{\"percent\":96}}' WHERE kind = 'usage'"); eq(DashboardHealth::all($NOW)['items'][1]['level'], 'bad');
});
test('a reading older than a week is not trusted, and no readings means no problems listed', function () use ($reset, $fact, $NOW) {
    $id = $reset(); eq(DashboardHealth::all($NOW)['items'], []); $fact($id, 'usage', ['disk' => ['percent' => 99]], '2026-11-01 12:00:00'); eq(DashboardHealth::all($NOW)['items'], []);
});
test('a failing site read, a watched page down and updates waiting are listed', function () use ($reset, $db, $NOW) {
    $id = $reset(); $db->query("UPDATE sw_sites SET last_status = 'error', last_error = 'timeout' WHERE id = $id"); $db->insert('watch_items', ['project_id' => $id, 'url' => 'https://shop.example/', 'enabled' => 1, 'last_status' => 'down']);
    $k = array_column(DashboardHealth::all($NOW)['items'], 'kind'); sort($k); eq($k, ['down', 'sync']);
});
test('the health route is for administrators only', function () {
    $routes = require __DIR__ . '/../../config/routes.php'; $m = array_values(array_filter($routes, fn ($r) => $r[1] === '/api/dashboard/health')); eq(count($m), 1); eq($m[0][3]['role'], 'admin');
});
test('an SSH server with a nearly full disk or stopped containers is listed against the first site tied to it; a stale reading is not', function () use ($reset, $db, $NOW) {
    $id = $reset(); $aid = (int)$db->insert('hosting_accounts', ['name' => 'Mail', 'kind' => 'ssh', 'host' => '100.64.1.2', 'port' => 22, 'username' => 'sitewright', 'secret_enc' => '', 'ssh_facts' => json_encode(['disks' => [['mount' => '/', 'percent' => 91]], 'containers' => [['name' => 'web', 'state' => 'running'], ['name' => 'db', 'state' => 'exited']]]), 'ssh_facts_at' => '2026-12-04 10:00:00']);
    $db->query("UPDATE sw_sites SET hosting_account_id = $aid WHERE id = $id"); $k = array_column(DashboardHealth::all($NOW)['items'], 'kind'); sort($k); eq($k, ['containers', 'disk']);
    $db->query("UPDATE sw_hosting_accounts SET ssh_facts_at = '2026-11-01 10:00:00'"); eq(DashboardHealth::all($NOW)['items'], []);
});
test('a site\'s chosen containers (a stack) that are not running are one problem for that site, and are not counted again for the server', function () use ($reset, $db, $NOW) {
    $id = $reset(); $aid = (int)$db->insert('hosting_accounts', ['name' => 'Mail', 'kind' => 'ssh', 'host' => '100.64.1.2', 'port' => 22, 'username' => 'sitewright', 'secret_enc' => '', 'ssh_facts' => json_encode(['disks' => [], 'containers' => [['name' => 'forum2', 'state' => 'exited', 'status' => 'Exited (5) 6 weeks ago'], ['name' => 'web', 'state' => 'running', 'status' => 'Up'], ['name' => 'tunnel', 'state' => 'running', 'status' => 'Up']]]), 'ssh_facts_at' => '2026-12-04 11:00:00']);
    $db->query("UPDATE sw_sites SET hosting_account_id = $aid, ssh_container = 'forum2,tunnel' WHERE id = $id"); $r = DashboardHealth::all($NOW);
    eq(array_column($r['items'], 'kind'), ['container']); eq($r['items'][0]['level'], 'bad'); ok(str_contains($r['items'][0]['text'], 'forum2')); eq(array_column($r['sites'][$id]['container'], 'name'), ['forum2', 'tunnel']);
    $db->query("UPDATE sw_sites SET ssh_container = 'web,gone' WHERE id = $id"); $k = array_column(DashboardHealth::all($NOW)['items'], 'kind'); sort($k); eq($k, ['container', 'containers']);   // the missing one is named; forum2 is no longer tied to the site, so the server reports it
});
