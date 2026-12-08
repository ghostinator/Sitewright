<?php
use Sitewright\Core\{SshHost, HostingAccounts, JobFailedException, Config, Crypto};

// A server of your own over SSH, Tailscale only: addresses outside Tailscale are refused, the key is made and kept encrypted, the host key is pinned only when the owner's fingerprint matches, only two words are ever sent, and facts are shaped.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey()); $ed = ['id' => 5, 'username' => 'adm', 'role' => 'admin']; $log = [];
$KEY = "-----BEGIN OPENSSH PRIVATE KEY-----\nAAAA\n-----END OPENSSH PRIVATE KEY-----\n"; $PUB = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIFAKEFAKEFAKEFAKEFAKEFAKEFAKEFAKEFAKEFAKEFAK sitewright';
$HK = '[100.64.1.2]:22 ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIHOSTHOSTHOSTHOSTHOSTHOSTHOSTHOSTHOSTHOSTHOST';
SshHost::$exec = function (array $argv, ?string $in, int $t) use (&$log, $KEY, $PUB, $HK): array {
    $log[] = $argv; $c = $argv[0];
    if ($c === 'ssh-keygen' && $argv[1] === '-q') { file_put_contents(end($argv), $KEY); file_put_contents(end($argv) . '.pub', $PUB . "\n"); return ['code' => 0, 'out' => '', 'err' => '']; }
    if ($c === 'ssh-keygen') { return ['code' => 0, 'out' => "256 SHA256:abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOP+ [100.64.1.2]:22 (ED25519)\n", 'err' => '']; }
    if ($c === 'ssh-keyscan') { return ['code' => 0, 'out' => "# 100.64.1.2:22 SSH-2.0-OpenSSH\n$HK\n", 'err' => '']; }
    if ($c === 'tailscale') { return ['code' => 0, 'out' => "100.100.0.9\n", 'err' => '']; }
    if ($c === 'ssh' && end($argv) === 'discover web') { return ['code' => 0, 'out' => "== /etc/nginx/sites-enabled/a\n  server_name art.example.test www.art.example.test _;\n  listen 80;\n  root /var/www/art;\n== /etc/nginx/conf.d/b.conf\nserver_name app.example.test;\nproxy_pass http://127.0.0.1:3000;\n", 'err' => '']; }
    if ($c === 'ssh' && end($argv) === 'discover ports') { return ['code' => 1, 'out' => '', 'err' => 'not allowed']; }
    if ($c === 'ssh' && str_starts_with((string)end($argv), 'logs ')) { return ['code' => 0, 'out' => "2026-12-04 error for bob@example.com\nline2\n", 'err' => '']; }
    if ($c === 'ssh') { $w = end($argv); return $w === 'facts' ? ['code' => 0, 'out' => "sitewright-ro 2\n== uptime\n864000.5 1\n== load\n0.10 0.20 0.30 1/200 99\n== os\nDebian GNU/Linux 12\n6.1.0\n== memory\n              total        used\nMem:           2000         500        100\n== disk\nFilesystem 1024-blocks Used Available Capacity Mounted on\n/dev/sda1 1000 900 100 90% /\n== reboot\nyes\n", 'err' => ''] : ['code' => 0, 'out' => "{\"Names\":\"web\",\"Image\":\"discourse\",\"State\":\"running\",\"Status\":\"Up 3 days\"}\n{\"Names\":\"db\",\"Image\":\"pg\",\"State\":\"exited\",\"Status\":\"Exited (1)\"}\n", 'err' => '']; }
    return ['code' => 1, 'out' => '', 'err' => 'unexpected'];
};
$reset = function () use ($db) { $db->query('TRUNCATE sw_hosting_accounts'); $db->query('TRUNCATE sw_audit_log'); $db->query('TRUNCATE sw_ssh_scans'); };
test('only Tailscale addresses are accepted', function () {
    foreach (['100.64.0.1', '100.127.255.254', 'fd7a:115c:a1e0::1'] as $ok) { ok(SshHost::tailnet($ok), $ok); }
    foreach (['100.63.255.255', '100.128.0.1', '203.0.113.9', '192.168.1.5', 'fd7b::1', 'host.example', '', '100.64.0.1; id'] as $bad) { ok(!SshHost::tailnet($bad), $bad); }
});
test('adding a server makes a key, stores the private half encrypted, and returns a restricted authorized_keys line', function () use ($reset, $db, $ed, $PUB, $KEY) {
    $reset(); $r = SshHost::create('Mail', '100.64.1.2', 22, 'sitewright', $ed);
    eq($r['authorized_keys'], 'restrict,from="100.100.0.9",command="/usr/local/bin/sitewright-ro" ' . $PUB);
    $row = $db->fetchOne('SELECT kind, secret_enc FROM sw_hosting_accounts'); eq($row['kind'], 'ssh'); ok(!str_contains($row['secret_enc'], 'PRIVATE')); eq(HostingAccounts::token((int)$r['id']), $KEY);
    foreach ([['x', '203.0.113.9', 22, 'sitewright'], ['x', '100.64.1.3', 0, 'sitewright'], ['x', '100.64.1.3', 22, 'bad user'], ['', '100.64.1.3', 22, 'sitewright']] as $a) { try { SshHost::create($a[0], $a[1], $a[2], $a[3], $ed); ok(false, json_encode($a)); } catch (JobFailedException $e) { ok(true); } }
    try { SshHost::create('Again', '100.64.1.2', 22, 'sitewright', $ed); ok(false); } catch (JobFailedException $e) { eq($e->httpStatus, 409); }
    $l = array_values(array_filter(HostingAccounts::list(), fn ($a) => $a['kind'] === 'ssh'))[0]; ok(!array_key_exists('secret_enc', $l) && !array_key_exists('ssh_pub', $l)); ok($l['ssh_line'] !== null && !$l['ssh_pinned']);
});
test('the host key is pinned only when the confirmed fingerprint matches, and nothing is read before that', function () use ($reset, $ed, $db) {
    $reset(); $id = SshHost::create('Mail', '100.64.1.2', 22, 'sitewright', $ed)['id'];
    try { SshHost::word($id, 'facts'); ok(false); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'host key')); }
    eq(SshHost::scan($id), ['fingerprint' => 'SHA256:abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOP+', 'pinned' => false]);
    try { SshHost::pin($id, 'SHA256:'.str_repeat('x', 43), $ed); ok(false); } catch (JobFailedException $e) { eq($e->httpStatus, 409); } eq($db->fetchOne('SELECT ssh_hostkey FROM sw_hosting_accounts')['ssh_hostkey'], null);
    SshHost::pin($id, 'SHA256:abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOP+', $ed); ok(SshHost::scan($id)['pinned']);
});
test('only facts and containers are ever sent, with the safe ssh options', function () use ($reset, $ed, &$log) {
    $reset(); $id = SshHost::create('Mail', '100.64.1.2', 22, 'sitewright', $ed)['id']; SshHost::pin($id, 'SHA256:abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOP+', $ed);
    try { SshHost::word($id, 'id; rm -rf /'); ok(false); } catch (JobFailedException $e) { eq($e->httpStatus, 400); }
    $log = []; SshHost::word($id, 'facts'); $c = $log[0]; eq($c[0], 'ssh'); ok(in_array('BatchMode=yes', $c, true) && in_array('StrictHostKeyChecking=yes', $c, true) && in_array('IdentitiesOnly=yes', $c, true) && in_array('-F', $c, true)); eq(array_slice($c, -3), ['--', 'sitewright@100.64.1.2', 'facts']);
});
test('facts are shaped: uptime, memory, disks, reboot, containers', function () use ($reset, $ed) {
    $reset(); $id = SshHost::create('Mail', '100.64.1.2', 22, 'sitewright', $ed)['id']; SshHost::pin($id, 'SHA256:abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOP+', $ed); $f = SshHost::read($id);
    eq([$f['uptime_days'], $f['memory'], $f['disks'], $f['reboot']], [10, ['total_mb' => 2000, 'used_percent' => 25], [['mount' => '/', 'percent' => 90]], true]); eq(array_column($f['containers'], 'state'), ['running', 'exited']);
});
test('the real process runner returns the exit code and output (and finds the program with a bare PATH)', function () {
    $keep = SshHost::$exec; SshHost::$exec = null; $m = new ReflectionMethod(SshHost::class, 'run');
    $r = $m->invoke(null, ['sh', '-c', 'printf hi; exit 3']); eq([$r['code'], $r['out']], [3, 'hi']); eq($m->invoke(null, ['true'])['code'], 0);
    $r = $m->invoke(null, ['sh', '-c', 'sleep 5'], null, 1); eq($r['code'], 124); SshHost::$exec = $keep;
});
test('a key line is never made without this server\'s own Tailscale address', function () use ($ed) {
    $keep = SshHost::$exec; SshHost::$exec = function (array $a, ?string $i, int $t) use ($keep): array { return $a[0] === 'tailscale' ? ['code' => 1, 'out' => '', 'err' => 'not found'] : $keep($a, $i, $t); };
    $db = \Sitewright\Core\Database::getInstance(); $db->query('TRUNCATE sw_hosting_accounts');
    try { SshHost::create('Mail', '100.64.1.2', 22, 'sitewright', $ed); ok(false); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'Tailscale address')); } eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_hosting_accounts')['n'], 0); SshHost::$exec = $keep;
});

test('a pasted ssh-keygen line pins when it matches; a changed host key and a refused connection say so; a new key keeps the pin', function () use ($reset, $ed, $db) {
    $reset(); $id = SshHost::create('Mail', '100.64.1.2', 22, 'sitewright', $ed)['id'];
    try { SshHost::pin($id, 'no fingerprint here', $ed); ok(false); } catch (JobFailedException $e) { eq($e->httpStatus, 400); }
    SshHost::pin($id, '256 SHA256:abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOP+ root@server (ED25519)', $ed); ok(SshHost::scan($id)['pinned']);
    $old = (string)$db->fetchOne('SELECT ssh_pub FROM sw_hosting_accounts')['ssh_pub']; $r = SshHost::renew($id, $ed);
    ok($r['authorized_keys'] !== '' && str_contains($r['authorized_keys'], 'restrict,from='));
    ok(SshHost::scan($id)['pinned']); ok((string)$db->fetchOne('SELECT secret_enc FROM sw_hosting_accounts')['secret_enc'] !== '');
    $keep = SshHost::$exec; SshHost::$exec = function (array $a, ?string $i, int $t) use ($keep): array { return $a[0] === 'ssh' ? ['code' => 255, 'out' => '', 'err' => 'Host key verification failed.'] : $keep($a, $i, $t); };
    try { SshHost::word($id, 'facts'); ok(false); } catch (JobFailedException $e) { eq($e->httpStatus, 409); ok(str_contains($e->getMessage(), 'no longer the one')); }
    SshHost::$exec = function (array $a, ?string $i, int $t) use ($keep): array { return $a[0] === 'ssh-keyscan' ? ['code' => 1, 'out' => '', 'err' => 'connect: Connection refused'] : $keep($a, $i, $t); };
    try { SshHost::scan($id); ok(false); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'firewall')); }
    SshHost::$exec = $keep;
});

test('a site is tied to several containers from the server list, any container\'s log is read live (e-mail addresses kept unless the setting is on), only listed names are asked for, and an old wrapper is explained', function () use ($reset, $ed, $db, &$log) {
    $reset(); $db->query('TRUNCATE sw_sites'); $id = SshHost::create('Mail', '100.64.1.2', 22, 'sitewright', $ed)['id']; SshHost::pin($id, 'x ' . 'SHA256:abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOP+', $ed);
    $site = (int)$db->insert('sites', ['name' => 'Forum', 'base_url' => 'https://f.example', 'secret_enc' => '', 'sync_enabled' => 0, 'hosting_account_id' => $id]);
    SshHost::read($id); $db->query("UPDATE sw_hosting_accounts SET ssh_facts = '" . json_encode(['containers' => [['name' => 'forum1', 'state' => 'running'], ['name' => 'cloudflared-castaneda', 'state' => 'running']]]) . "'");
    foreach ([['nope'], ['../x'], ['a;id'], ['forum1', 'nope']] as $bad) { try { SshHost::setContainers($site, $bad, $ed); ok(false, implode(',', $bad)); } catch (JobFailedException $e) { eq($e->httpStatus, 400); } }
    SshHost::setContainers($site, ['forum1', 'cloudflared-castaneda', 'forum1'], $ed); eq($db->fetchOne('SELECT ssh_container FROM sw_sites')['ssh_container'], 'forum1,cloudflared-castaneda'); eq(SshHost::containersOf('forum1,cloudflared-castaneda'), ['forum1', 'cloudflared-castaneda']);
    foreach (['../x', 'a;id', '-n', '.h', 'nope', ''] as $bad) { try { SshHost::logs($id, $bad); ok(false, $bad); } catch (JobFailedException $e) { eq($e->httpStatus, 400); } }
    $log = []; $r = SshHost::logs($id, 'cloudflared-castaneda'); ok(str_contains($r['text'], 'bob@example.com')); eq(end($log)[count(end($log)) - 1], 'logs cloudflared-castaneda');
    Config::set('ssh', ['logs_hide_emails' => true]); $r = SshHost::logs($id, 'forum1'); ok(!str_contains($r['text'], 'bob@') && str_contains($r['text'], '[email]')); Config::set('ssh', ['logs_hide_emails' => false]);
    $keep = SshHost::$exec; SshHost::$exec = function (array $a, ?string $i, int $t) use ($keep): array { return $a[0] === 'ssh' && str_starts_with(end($a), 'logs ') ? ['code' => 2, 'out' => '', 'err' => 'not allowed'] : $keep($a, $i, $t); };
    try { SshHost::logs($id, 'forum1'); ok(false); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'too old')); } SshHost::$exec = $keep;
    SshHost::setContainers($site, [], $ed); eq($db->fetchOne('SELECT ssh_container FROM sw_sites')['ssh_container'], null);
    SshHost::setContainers($site, ['forum1'], $ed); HostingAccounts::link($site, null, $ed); eq($db->fetchOne('SELECT ssh_container FROM sw_sites')['ssh_container'], null);
});
test('the server read refreshes by itself, only pinned servers, not more often than every 30 minutes', function () use ($reset, $ed, $db) {
    $reset(); $id = SshHost::create('Mail', '100.64.1.2', 22, 'sitewright', $ed)['id']; eq(SshHost::refreshDue(), 0);
    SshHost::pin($id, 'SHA256:abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOP+', $ed); eq(SshHost::refreshDue(), 1); ok($db->fetchOne('SELECT ssh_facts_at FROM sw_hosting_accounts')['ssh_facts_at'] !== null); eq(SshHost::refreshDue(), 0);
});
test('the real sitewright-ro answers its words and refuses hostile logs requests with no output', function () {
    $w = __DIR__ . '/../../deploy/ssh-host/sitewright-ro';
    foreach (['logs ../x', 'logs a;id', 'logs -n', 'logs $(id)', 'logs', 'logs ', 'logs .hidden', "logs a\nb", 'logs a b', 'shell', ''] as $cmd) {
        $o = []; $code = 0; exec('SSH_ORIGINAL_COMMAND=' . escapeshellarg($cmd) . ' sh ' . escapeshellarg($w) . ' 2>/dev/null', $o, $code); eq($code, 2, $cmd); eq($o, [], $cmd);
    }
    $o = []; exec('SSH_ORIGINAL_COMMAND=' . escapeshellarg('logs nothere') . ' sh ' . escapeshellarg($w) . ' 2>&1', $o, $code); eq($code, 0); eq($o, []);
});
test('the real sitewright-cert refuses hostile requests and installs only what its target file allows', function () {
    if (posix_geteuid() !== 0) { ok(true, 'needs root to prove the root-owned checks'); return; }
    $root = sys_get_temp_dir() . '/swc-' . bin2hex(random_bytes(6)); $conf = $root . '/targets'; $dest = $root . '/dest'; mkdir($conf, 0755, true); mkdir($dest, 0755);
    $src = (string)file_get_contents(__DIR__ . '/../../deploy/ssh-host/sitewright-cert'); $copy = str_replace('CONFDIR=/etc/sitewright-cert/targets', 'CONFDIR=' . $conf, $src, $n); eq($n, 1, 'the conf folder is one constant'); file_put_contents($root . '/run.sh', $copy);
    $pem = function (string $cn, int $days) use ($root): array { $b = $root . '/' . bin2hex(random_bytes(4)); exec('openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -keyout ' . $b . '.key -out ' . $b . '.crt -subj /CN=' . $cn . ' -addext subjectAltName=DNS:' . $cn . ' -days ' . $days . ' 2>/dev/null'); return [(string)file_get_contents($b . '.crt'), (string)file_get_contents($b . '.key')]; };
    $run = function (string $cmd, string $stdin = '') use ($root): array { $p = proc_open(['sh', $root . '/run.sh'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, null, ['SSH_ORIGINAL_COMMAND' => $cmd, 'PATH' => '/usr/bin:/bin']); fwrite($pp[0], $stdin); fclose($pp[0]); $o = trim((string)stream_get_contents($pp[1])); stream_get_contents($pp[2]); return [proc_close($p), $o]; };
    $fp = fn (string $crt): string => (string)\Sitewright\Core\Acme::describe($crt)['fingerprint'];
    [$c1, $k1] = $pem('art.example.test', 30); [$c2, $k2] = $pem('art.example.test', 30); [$cx, $kx] = $pem('art.example.test', 1); [$co, $ko] = $pem('other.example.test', 30);
    file_put_contents($conf . '/art.conf', "DEST=$dest\nRELOAD=\"true\"\nNAMES=\"art.example.test\"\n"); chmod($conf . '/art.conf', 0644);
    foreach (['install ../x', 'install a;id', 'install $(id)', 'install a b', 'install', 'install ', 'install .hidden', "install a\nb", 'shell', '', 'fingerprint ../art', 'install nothere', 'install ' . str_repeat('a', 80)] as $cmd) { [$code, $out] = $run($cmd, $c1 . $k1); eq([$code, $out], [2, ''], $cmd); }
    eq(glob($dest . '/*'), [], 'nothing written by a refused request');
    eq($run('fingerprint art'), [0, 'none']);
    eq($run('install art', $c1 . $k1), [0, 'ok ' . $fp($c1)], 'a good pair installs and the fingerprint is the one Sitewright knows'); eq(file_get_contents($dest . '/fullchain.pem'), $c1); eq(decoct(fileperms($dest . '/privkey.pem') & 0777), '600');
    eq($run('fingerprint art'), [0, $fp($c1)]);
    foreach ([['key of another certificate', $c2 . $k1, 'does not belong'], ['expires within a day', $cx . $kx, 'expires within a day'], ['not covering NAMES', $co . $ko, 'does not cover'], ['only a certificate', $c2, 'not both sent']] as [$why, $in, $word]) {
        [$code, $out] = $run('install art', $in); eq($code, 1, $why); ok(str_starts_with($out, 'failed ') && str_contains($out, $word), "$why: $out"); eq(file_get_contents($dest . '/fullchain.pem'), $c1, "$why: the old pair stays"); eq(file_get_contents($dest . '/privkey.pem'), $k1, "$why: the old key stays");
    }
    eq($run('install art', $c2 . $k2), [0, 'ok ' . $fp($c2)], 'a second install over the first');
    file_put_contents($conf . '/bad.conf', "DEST=$dest\nRELOAD=\"false\"\n"); chmod($conf . '/bad.conf', 0644);
    [$code, $out] = $run('install bad', $c1 . $k1); eq($code, 1); ok(str_contains($out, 'previous certificate was put back'), $out); eq(file_get_contents($dest . '/fullchain.pem'), $c2, 'a failed reload puts the old pair back');
    chmod($conf . '/art.conf', 0666); [$code, $out] = $run('install art', $c1 . $k1); eq($code, 1, 'a target file others can write is not trusted'); ok(str_contains($out, 'not owned by root'), $out); chmod($conf . '/art.conf', 0644);
    chmod($dest, 0777); [$code] = $run('install art', $c1 . $k1); eq($code, 1, 'a DEST others can write is not trusted'); chmod($dest, 0755);
    file_put_contents($conf . '/rel.conf', "DEST=relative/dir\n"); [$code, $out] = $run('install rel', $c1 . $k1); eq($code, 1); ok(str_contains($out, 'absolute'), $out);
    symlink($dest, $root . '/link'); file_put_contents($conf . '/link.conf', "DEST=" . $root . "/link\n"); [$code] = $run('install link', $c1 . $k1); eq($code, 1, 'a DEST that is a symlink is refused');
    exec('rm -rf ' . escapeshellarg($root));
});
test('the discovery scan: only ticked checks run, web names are matched to Sitewright sites, parsers keep only what they know, an old wrapper says so', function () use ($reset, $db, $ed) {
    $reset(); $db->query('TRUNCATE sw_sites'); $id = SshHost::create('Web', '100.64.1.2', 22, 'sitewright', $ed)['id']; SshHost::pin($id, 'x ' . 'SHA256:abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOP+', $ed);
    $db->insert('sites', ['name' => 'Art', 'base_url' => 'https://art.example.test', 'secret_enc' => '', 'sync_enabled' => 0]);
    try { SshHost::discover($id, ['nope', '../x']); ok(false); } catch (JobFailedException $e) { eq($e->httpStatus, 400); }
    $r = SshHost::discover($id, ['web', 'web']); eq(array_keys($r['checks']), ['web']); $w = $r['checks']['web'];
    eq(count($w), 2); eq($w[0]['names'], ['art.example.test', 'www.art.example.test']); eq($w[0]['root'], '/var/www/art'); eq($w[0]['matches'][0]['site']['name'], 'Art'); eq($w[0]['matches'][1]['site']['name'], 'Art');
    eq($w[1]['proxy'], 'http://127.0.0.1:3000'); eq($w[1]['matches'][0]['site'], null);
    try { SshHost::discover($id, ['ports']); ok(false); } catch (JobFailedException $e) { eq($e->httpStatus, 409); ok(str_contains($e->getMessage(), 'too old')); }
    eq(SshHost::parseDiscover('services', "nginx.service\nphp8.2-fpm.service\n"), ['nginx', 'php8.2-fpm']);
    eq(SshHost::parseDiscover('sites', "wordpress /var/www/a\nbogus /etc\nunreadable /srv/x\n"), [['kind' => 'wordpress', 'dir' => '/var/www/a'], ['kind' => 'unreadable', 'dir' => '/srv/x']]);
    eq(SshHost::parseDiscover('php', "/etc/php/8.2/fpm/pool.d/www.conf\nunit php8.2-fpm.service active running\n"), ['pools' => [['version' => '8.2', 'pool' => 'www']], 'units' => [['name' => 'php8.2-fpm', 'state' => 'active']]]);
    eq(SshHost::parseDiscover('db', "service mariadb active\npackage mariadb-server 1:10.11\ngarbage\n"), [['name' => 'mariadb', 'state' => 'active', 'version' => ''], ['name' => 'mariadb-server', 'state' => 'installed', 'version' => '1:10.11']]);
    eq(SshHost::parseDiscover('ports', "0.0.0.0:80\n127.0.0.1:3306\n"), ['0.0.0.0:80', '127.0.0.1:3306']);
});
test('the real sitewright-ro only runs the six fixed discover words', function () {
    $w = __DIR__ . '/../../deploy/ssh-host/sitewright-ro';
    foreach (['discover', 'discover ', 'discover all', 'discover web;id', 'discover $(id)', 'discover web web', 'discover ../web', 'discover Web'] as $cmd) {
        $o = []; $code = 0; exec('SSH_ORIGINAL_COMMAND=' . escapeshellarg($cmd) . ' sh ' . escapeshellarg($w) . ' 2>/dev/null', $o, $code); eq($code, 2, $cmd); eq($o, [], $cmd);
    }
    foreach (SshHost::CHECKS as $c) { $o = []; exec('SSH_ORIGINAL_COMMAND=' . escapeshellarg('discover ' . $c) . ' sh ' . escapeshellarg($w) . ' 2>/dev/null', $o, $code); eq($code, 0, $c); }
});
test('saved scans: the next scan shows what changed per check, a failed scan stores nothing, only the newest 90 are kept, deleting the server removes them', function () use ($reset, $db, $ed) {
    $reset(); $id = SshHost::create('Web', '100.64.1.2', 22, 'sitewright', $ed)['id']; SshHost::pin($id, 'x ' . 'SHA256:abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOP+', $ed);
    $r = SshHost::discover($id, ['web']); eq($r['changes']['web'], ['first' => true]);
    try { SshHost::discover($id, ['web', 'ports']); ok(false); } catch (JobFailedException $e) { ok(true); }
    eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_ssh_scans')['n'], 1);
    $r = SshHost::discover($id, ['web']); eq($r['changes']['web']['added'], []); eq($r['changes']['web']['removed'], []); ok(isset($r['changes']['web']['since']));
    eq(SshHost::diffScan('services', ['nginx', 'sshd'], ['nginx', 'redis']), ['added' => ['redis'], 'removed' => ['sshd']]);
    eq(SshHost::diffScan('web', [['names' => ['a.example.test'], 'root' => '/var/www/a', 'proxy' => '']], [['names' => ['a.example.test'], 'root' => '', 'proxy' => 'http://127.0.0.1:1']]), ['added' => ['a.example.test → proxy http://127.0.0.1:1'], 'removed' => ['a.example.test → /var/www/a']]);
    for ($i = 0; $i < SshHost::KEEP_SCANS + 5; $i++) { SshHost::discover($id, ['web']); } eq((int)$db->fetchOne("SELECT COUNT(*) n FROM sw_ssh_scans WHERE scan_kind = 'web'")['n'], SshHost::KEEP_SCANS);
    HostingAccounts::delete($id, $ed); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_ssh_scans')['n'], 0);
});
test('the daily scan: once per server per day, never repeated after a failed try, off with the setting', function () use ($reset, $db, $ed) {
    $reset(); $id = SshHost::create('Web', '100.64.1.2', 22, 'sitewright', $ed)['id']; eq(SshHost::scanDue(), 0);
    SshHost::pin($id, 'x ' . 'SHA256:abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOP+', $ed);
    Config::set('ssh', ['daily_scan' => false]); eq(SshHost::scanDue(), 0); Config::set('ssh', ['daily_scan' => true]);
    eq(SshHost::scanDue(), 1); ok($db->fetchOne('SELECT scan_at FROM sw_hosting_accounts')['scan_at'] !== null); eq(SshHost::scanDue(), 0);
    $db->query("UPDATE sw_hosting_accounts SET scan_at = '2020-01-01 00:00:00'"); eq(SshHost::scanDue(), 1);
});
test('a site picks the services it depends on, only from names a scan has listed', function () use ($reset, $db, $ed) {
    $reset(); $db->query('TRUNCATE sw_sites'); $id = SshHost::create('Web', '100.64.1.2', 22, 'sitewright', $ed)['id'];
    $site = (int)$db->insert('sites', ['name' => 'Art', 'base_url' => 'https://art.example.test', 'secret_enc' => '', 'sync_enabled' => 0, 'hosting_account_id' => $id]);
    $db->insert('ssh_scans', ['hosting_account_id' => $id, 'scan_kind' => 'services', 'data_json' => json_encode(['nginx', 'getty@tty1']), 'read_at' => '2026-12-04 10:00:00']);
    eq(SshHost::scannedServices($id), ['getty@tty1', 'nginx']);
    foreach ([['nope'], ['../x'], ['nginx;id'], ['nginx', 'nope']] as $bad) { try { SshHost::setServices($site, $bad, $ed); ok(false, implode(',', $bad)); } catch (JobFailedException $e) { eq($e->httpStatus, 400); } }
    SshHost::setServices($site, ['nginx', 'getty@tty1', 'nginx'], $ed); eq($db->fetchOne('SELECT ssh_service FROM sw_sites')['ssh_service'], 'nginx,getty@tty1'); eq(SshHost::servicesOf('nginx,../x,php8.3-fpm'), ['nginx', 'php8.3-fpm']);
    $l = array_values(array_filter(HostingAccounts::list(), fn ($a) => $a['kind'] === 'ssh'))[0]; eq($l['scan_services'], ['getty@tty1', 'nginx']); eq($l['sites'][0]['ssh_service'], 'nginx,getty@tty1');
    SshHost::setServices($site, [], $ed); eq($db->fetchOne('SELECT ssh_service FROM sw_sites')['ssh_service'], null);
    SshHost::setServices($site, ['nginx'], $ed); HostingAccounts::link($site, null, $ed); eq($db->fetchOne('SELECT ssh_service FROM sw_sites')['ssh_service'], null);
});
