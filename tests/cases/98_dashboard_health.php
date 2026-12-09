<?php
use Sitewright\Core\{DashboardHealth, Config, Database};

// What needs attention, from saved reads only: each problem type and its threshold, old reads count as unknown, and the route is for administrators only.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); $NOW = strtotime('2026-12-04 12:00:00 UTC');
$reset = function () use ($db) { foreach (['sites', 'hosting_accounts', 'site_hosting_facts', 'cloudflare_snapshot', 'watch_items', 'site_remote', 'ssh_scans'] as $t) { $db->query("TRUNCATE sw_$t"); } return (int)$db->insert('sites', ['name' => 'Shop', 'base_url' => 'https://shop.example', 'secret_enc' => '', 'sync_enabled' => 0]); };
$fact = fn (int $id, string $k, array $d, string $at) => $db->insert('site_hosting_facts', ['site_id' => $id, 'kind' => $k, 'data_json' => json_encode($d), 'read_at' => $at]);
test('disk, backup and certificate problems come from saved reads, with the thresholds', function () use ($reset, $fact, $NOW, $db) {
    $id = $reset(); $fact($id, 'usage', ['disk' => ['percent' => 90]], '2026-12-03 12:00:00'); $fact($id, 'account', ['backups' => ['folders' => [['name' => 'backups', 'newest_days' => 12]]]], '2026-12-03 12:00:00'); $fact($id, 'ssl', ['verdict' => ['level' => 'bad', 'text' => 'Visitors get an expired certificate.'], 'days_left' => -2], '2026-12-03 12:00:00');
    $r = DashboardHealth::all($NOW); eq(array_column($r['items'], 'kind'), ['certificate', 'disk', 'backup']); eq(array_column($r['items'], 'level'), ['bad', 'warn', 'warn']); eq($r['sites'][$id]['problems'], 3);
    eq([$r['sites'][$id]['cron'], $r['sites'][$id]['mailboxes'], $r['sites'][$id]['dns_records']], [null, null, null]);   // nothing read, nothing shown
    $db->query("UPDATE sw_site_hosting_facts SET data_json = '{\"disk\":{\"percent\":96}}' WHERE kind = 'usage'"); eq(DashboardHealth::all($NOW)['items'][1]['level'], 'bad');
});
test('a site row can show its scheduled jobs and mailboxes from the saved host read', function () use ($reset, $fact, $NOW) {
    $id = $reset(); $fact($id, 'account', ['cron' => ['offered' => true, 'jobs' => [['when' => '* * * * *', 'runs' => 'php'], ['when' => '0 * * * *', 'runs' => 'sh']]], 'email' => ['offered' => true, 'total' => 5, 'domains' => []]], '2026-12-03 12:00:00'); $r = DashboardHealth::all($NOW); eq([$r['sites'][$id]['cron'], $r['sites'][$id]['mailboxes']], [2, 5]);
});

test('an alias site is left out of the health list and the sites map', function () use ($reset, $fact, $NOW, $db) {
    $id = $reset(); $fact($id, 'usage', ['disk' => ['percent' => 99]], '2026-12-03 12:00:00'); eq(count(DashboardHealth::all($NOW)['items']), 1);
    $db->query("UPDATE sw_sites SET is_alias = 1 WHERE id = $id"); $r = DashboardHealth::all($NOW); eq($r['items'], []); ok(!isset($r['sites'][$id]));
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
test('server scans: a service that was there twice and is gone, new network ports, web changes and an inactive database alert; one-offs, loopback ports and stale scans do not; a silent daily scan is reported', function () use ($reset, $db, $NOW) {
    $id = $reset(); $aid = (int)$db->insert('hosting_accounts', ['name' => 'Web', 'kind' => 'ssh', 'host' => '100.64.1.2', 'port' => 22, 'username' => 'sitewright', 'secret_enc' => '', 'ssh_facts' => json_encode(['disks' => [], 'containers' => []]), 'ssh_facts_at' => '2026-12-04 10:00:00']);
    $db->query("UPDATE sw_sites SET hosting_account_id = $aid WHERE id = $id");
    $scan = function (string $at, array $services, array $ports, array $web, array $dbs) use ($db, $aid) { foreach (['services' => $services, 'ports' => $ports, 'web' => $web, 'db' => $dbs] as $k => $d) { $db->insert('ssh_scans', ['hosting_account_id' => $aid, 'scan_kind' => $k, 'data_json' => json_encode($d), 'read_at' => $at]); } };
    $w = fn (string $n) => [['file' => '/etc/nginx/sites-enabled/a', 'names' => [$n], 'listen' => [], 'root' => '/var/www/a', 'proxy' => '']];
    $scan('2026-12-02 10:00:00', ['nginx', 'redis', 'apt-daily'], ['0.0.0.0:80'], $w('a.example.test'), [['name' => 'mariadb', 'state' => 'active', 'version' => '']]);
    $scan('2026-12-03 10:00:00', ['nginx', 'redis'], ['0.0.0.0:80'], $w('a.example.test'), [['name' => 'mariadb', 'state' => 'active', 'version' => '']]);
    $scan('2026-12-04 10:00:00', ['nginx'], ['0.0.0.0:80', '0.0.0.0:6379', '127.0.0.1:3306'], $w('b.example.test'), [['name' => 'mariadb', 'state' => 'inactive', 'version' => ''], ['name' => 'mariadb-server', 'state' => 'installed', 'version' => '11']]);
    $t = implode(' | ', array_column(array_filter(DashboardHealth::all($NOW)['items'], fn ($i) => $i['kind'] === 'scan'), 'text'));
    ok(str_contains($t, 'Service no longer running: redis') && !str_contains($t, 'apt-daily') && !str_contains($t, 'nginx,'), $t);
    ok(str_contains($t, '0.0.0.0:6379') && !str_contains($t, '3306') && str_contains($t, '+ b.example.test') && str_contains($t, '− a.example.test') && str_contains($t, 'mariadb is inactive') && !str_contains($t, 'mariadb-server'), $t);
    ok(str_starts_with($t, 'Server Web: '));
    eq(count(array_filter(DashboardHealth::all(strtotime('2026-12-07 12:00:00 UTC'))['items'], fn ($i) => $i['kind'] === 'scan' && str_contains($i['text'], 'Service no longer'))), 0);   // newest scan older than 2 days: nothing
    $db->query("UPDATE sw_hosting_accounts SET scan_at = '2026-12-04 11:00:00'"); eq(count(array_filter(DashboardHealth::all($NOW)['items'], fn ($i) => str_contains($i['text'], 'has not saved'))), 0);
    $it = array_filter(DashboardHealth::all(strtotime('2026-12-07 12:00:00 UTC'))['items'], fn ($i) => str_contains($i['text'], 'has not saved')); eq(count($it), 1);
    $db->query('TRUNCATE sw_ssh_scans'); $it = array_filter(DashboardHealth::all($NOW)['items'], fn ($i) => str_contains($i['text'], 'has not saved')); eq(count($it), 1);
});
test('a site\'s chosen services: one not in the newest scan is a problem for that site (not repeated in the server line); a stale scan says nothing', function () use ($reset, $db, $NOW) {
    $id = $reset(); $aid = (int)$db->insert('hosting_accounts', ['name' => 'Web', 'kind' => 'ssh', 'host' => '100.64.1.2', 'port' => 22, 'username' => 'sitewright', 'secret_enc' => '', 'ssh_facts' => json_encode(['disks' => [], 'containers' => []]), 'ssh_facts_at' => '2026-12-04 10:00:00']);
    $db->query("UPDATE sw_sites SET hosting_account_id = $aid, ssh_service = 'nginx,php8.3-fpm' WHERE id = $id");
    foreach (['2026-12-02 10:00:00' => ['nginx', 'php8.3-fpm'], '2026-12-03 10:00:00' => ['nginx', 'php8.3-fpm'], '2026-12-04 10:00:00' => ['php8.3-fpm']] as $at => $d) { $db->insert('ssh_scans', ['hosting_account_id' => $aid, 'scan_kind' => 'services', 'data_json' => json_encode($d), 'read_at' => $at]); }
    $it = DashboardHealth::all($NOW)['items']; eq(array_column($it, 'kind'), ['service']); eq($it[0]['level'], 'bad'); ok(str_contains($it[0]['text'], 'nginx') && !str_contains($it[0]['text'], 'php8.3'));
    eq(DashboardHealth::all(strtotime('2026-12-08 12:00:00 UTC'))['items'], []);
});
test('host problems reach the alert channels only when the host_problem event is on, once per problem, and not for kinds that have their own event', function () use ($reset, $db, $NOW) {
    $id = $reset(); $db->query('TRUNCATE sw_jobs'); $db->query('TRUNCATE sw_rate_limits'); $db->query('TRUNCATE sw_alert_log');
    $aid = (int)$db->insert('hosting_accounts', ['name' => 'Mail', 'kind' => 'ssh', 'host' => '100.64.1.2', 'port' => 22, 'username' => 'sitewright', 'secret_enc' => '', 'ssh_facts' => json_encode(['disks' => [['mount' => '/', 'percent' => 91]], 'containers' => []]), 'ssh_facts_at' => '2026-12-04 10:00:00']);
    $db->query("UPDATE sw_sites SET hosting_account_id = $aid WHERE id = $id");
    $base = ['email_to' => [], 'teams_webhook' => 'https://example.webhook.office.com/x', 'telegram_token' => '', 'telegram_chat_id' => '', 'cooldown' => 0, 'login_failures' => 3];
    $jobs = fn () => array_map(fn ($r) => (string)json_decode($r['payload'], true)['message'], $db->fetchAll("SELECT payload FROM sw_jobs WHERE type = 'alert' ORDER BY id"));
    Config::set('alerts', $base + ['events' => ['weekly_summary']]); eq(DashboardHealth::alertDue($NOW), 1); eq($jobs(), []);   // seen, but the event is off
    $db->query("DELETE FROM sw_rate_limits WHERE bucket = '" . hash('sha256', 'hostalerts') . "'");
    Config::set('alerts', $base + ['events' => ['host_problem']]); eq(DashboardHealth::alertDue($NOW), 1); eq(count($jobs()), 1); ok(str_contains($jobs()[0], 'Shop: Server Mail: / is 91% full'), $jobs()[0]);
    eq(DashboardHealth::alertDue($NOW), 0); eq(count($jobs()), 1);   // once an hour
    $db->query("DELETE FROM sw_rate_limits WHERE bucket = '" . hash('sha256', 'hostalerts') . "'"); eq(DashboardHealth::alertDue($NOW), 1); eq(count($jobs()), 1);   // the same open problem is held back for a day
});

test('silencing names on a server hides exactly those containers and inactive databases from the list; something new still shows; bringing them back lists them again', function () use ($reset, $db, $NOW) {
    $id = $reset(); $aid = (int)$db->insert('hosting_accounts', ['name' => 'Mail', 'kind' => 'ssh', 'host' => '100.64.1.2', 'port' => 22, 'username' => 'sitewright', 'secret_enc' => '', 'ssh_facts' => json_encode(['disks' => [], 'containers' => [['name' => 'web', 'state' => 'running'], ['name' => 'old1', 'state' => 'exited'], ['name' => 'old2', 'state' => 'exited']]]), 'ssh_facts_at' => '2026-12-04 10:00:00']);
    $db->query("UPDATE sw_sites SET hosting_account_id = $aid WHERE id = $id");
    $db->insert('ssh_scans', ['hosting_account_id' => $aid, 'scan_kind' => 'db', 'data_json' => json_encode([['name' => 'postgresql', 'state' => 'inactive', 'version' => ''], ['name' => 'redis-server', 'state' => 'inactive', 'version' => '']]), 'read_at' => '2026-12-04 10:00:00']);
    $items = fn () => DashboardHealth::all($NOW)['items']; $by = fn (string $kind) => array_values(array_filter($items(), fn ($i) => $i['kind'] === $kind));
    $c = $by('containers')[0]; eq($c['quiet'], ['container:old1', 'container:old2']); eq($c['account_id'], $aid);
    $n = array_values(array_filter($by('scan'), fn ($i) => str_contains($i['text'], 'Not active')))[0]; eq($n['quiet'], ['unit:postgresql', 'unit:redis-server']);
    \Sitewright\Core\SshHost::silence($aid, $c['quiet'], true); \Sitewright\Core\SshHost::silence($aid, $n['quiet'], true);
    eq($by('containers'), [], 'silenced containers are gone'); eq(array_filter($by('scan'), fn ($i) => str_contains($i['text'], 'Not active')), [], 'silenced databases are gone');
    eq(DashboardHealth::all($NOW)['silenced'][0]['names'], ['container:old1', 'container:old2', 'unit:postgresql', 'unit:redis-server']);
    $db->query("UPDATE sw_hosting_accounts SET ssh_facts = '" . json_encode(['disks' => [], 'containers' => [['name' => 'old1', 'state' => 'exited'], ['name' => 'brand-new', 'state' => 'exited']]]) . "'");
    eq($by('containers')[0]['quiet'], ['container:brand-new'], 'a container that was not silenced still shows');
    \Sitewright\Core\SshHost::silence($aid, ['container:old1'], false); eq(count($by('containers')[0]['quiet']), 2, 'brought back');
    try { \Sitewright\Core\SshHost::silence($aid, ['bad name;rm'], true); ok(false); } catch (\Sitewright\Core\JobFailedException $e) { ok(true); }
});
