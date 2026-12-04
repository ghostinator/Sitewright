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
    if ($c === 'ssh') { $w = end($argv); return $w === 'facts' ? ['code' => 0, 'out' => "sitewright-ro 1\n== uptime\n864000.5 1\n== load\n0.10 0.20 0.30 1/200 99\n== os\nDebian GNU/Linux 12\n6.1.0\n== memory\n              total        used\nMem:           2000         500        100\n== disk\nFilesystem 1024-blocks Used Available Capacity Mounted on\n/dev/sda1 1000 900 100 90% /\n== reboot\nyes\n", 'err' => ''] : ['code' => 0, 'out' => "{\"Names\":\"web\",\"Image\":\"discourse\",\"State\":\"running\",\"Status\":\"Up 3 days\"}\n{\"Names\":\"db\",\"Image\":\"pg\",\"State\":\"exited\",\"Status\":\"Exited (1)\"}\n", 'err' => '']; }
    return ['code' => 1, 'out' => '', 'err' => 'unexpected'];
};
$reset = function () use ($db) { $db->query('TRUNCATE sw_hosting_accounts'); $db->query('TRUNCATE sw_audit_log'); };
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
