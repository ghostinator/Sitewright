<?php
use Sitewright\Core\{Acme, Certificates, Config, Crypto, DnsProvider, HostingAccounts, JobFailedException, ResponseException, SshHost};

// Certificates pushed to an owner's own SSH server: a second, separate key; one fixed word with the PEM on stdin; per-target status, retry and the refusals.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey()); $ed = ['id' => 5, 'username' => 'adm', 'role' => 'admin'];
DnsProvider::$factories['fake'] = static fn (array $c) => new class($c) extends DnsProvider {
    public function __construct(private array $c) {}
    public function addTxt(string $name, string $value): string { return $name; }
    public function removeTxt(string $handle): void {}
    public function verify(): string { return 'fake ok'; }
    public function domains(): ?array { return null; }
    public function elsewhere(): array { return []; }
};
$KEY = "-----BEGIN OPENSSH PRIVATE KEY-----\nCERTKEYCERTKEY\n-----END OPENSSH PRIVATE KEY-----\n"; $PUB = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIFAKEFAKEFAKEFAKEFAKEFAKEFAKEFAKEFAKEFAKEFAK sitewright';
$HK = '[100.64.1.2]:22 ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIHOSTHOSTHOSTHOSTHOSTHOSTHOSTHOSTHOSTHOSTHOST';
$sent = []; $answer = ['code' => 0, 'out' => '', 'err' => ''];
SshHost::$exec = function (array $argv, ?string $in, int $t) use (&$sent, &$answer, $KEY, $PUB, $HK): array {
    $c = $argv[0];
    if ($c === 'ssh-keygen' && $argv[1] === '-q') { file_put_contents(end($argv), $KEY); file_put_contents(end($argv) . '.pub', $PUB . "\n"); return ['code' => 0, 'out' => '', 'err' => '']; }
    if ($c === 'ssh-keygen') { return ['code' => 0, 'out' => "256 SHA256:abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOP+ [100.64.1.2]:22 (ED25519)\n", 'err' => '']; }
    if ($c === 'ssh-keyscan') { return ['code' => 0, 'out' => "$HK\n", 'err' => '']; }
    if ($c === 'tailscale') { return ['code' => 0, 'out' => "100.100.0.9\n", 'err' => '']; }
    if ($c === 'ssh') { $sent[] = ['argv' => $argv, 'in' => $in, 'timeout' => $t]; return is_callable($answer) ? $answer($argv, $in) : $answer; }
    return ['code' => 1, 'out' => '', 'err' => 'unexpected ' . $c];
};
$reset = function () use ($db) { foreach (['hosting_accounts', 'dns_providers', 'certificates', 'cert_targets', 'jobs', 'alert_log', 'ssh_scans', 'sites'] as $t) { $db->query("TRUNCATE sw_$t"); } };
$server = function (bool $pin = true, bool $certKey = true) use ($ed): int { $id = SshHost::create('Web', '100.64.1.2', 22, 'sitewright', $ed)['id']; if ($pin) { SshHost::pin($id, 'SHA256:abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOP+', $ed); } if ($certKey) { SshHost::certKey($id, $ed); } return $id; };
$seed = function (bool $staging = false) use ($db): array {
    $k = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']); $csr = openssl_csr_new(['commonName' => 'seed.example.test'], $k); $crt = openssl_csr_sign($csr, null, $k, 90); openssl_x509_export($crt, $chain); openssl_pkey_export($k, $kp);
    $row = $db->fetchOne('SELECT id FROM sw_dns_providers LIMIT 1'); $pid = $row ? (int)$row['id'] : Certificates::createProvider('P', 'fake', []);
    $id = Certificates::create('Web ' . bin2hex(random_bytes(2)), ['seed.example.test'], $pid); $info = Acme::describe($chain);
    $db->update('certificates', ['state' => 'issued', 'directory' => $staging ? 'https://acme-staging-v02.api.letsencrypt.org/directory' : 'https://acme-v02.api.letsencrypt.org/directory', 'key_enc' => Crypto::encrypt($kp, 'cert:' . $id), 'chain_pem' => $chain, 'not_before' => $info['not_before'], 'not_after' => $info['not_after'], 'fingerprint' => $info['fingerprint'], 'issued_at' => gmdate('Y-m-d H:i:s', time() - 86400)], ['id' => $id]);
    return ['id' => $id, 'chain' => $chain, 'key' => $kp, 'fp' => $info['fingerprint']];
};

test('the certificate key is its own key: a line that forces sudo on sitewright-cert, a different line from the read-only one, kept encrypted, replaced by the next', function () use ($reset, $server, $db, $ed) {
    $reset(); $id = $server(true, false); $ro = (string)$db->fetchOne('SELECT ssh_pub FROM sw_hosting_accounts')['ssh_pub'];
    $l = SshHost::certKey($id, $ed)['authorized_keys']; ok(str_starts_with($l, 'restrict,from="100.100.0.9",command="/usr/bin/sudo -n /usr/local/sbin/sitewright-cert" ssh-ed25519 '), $l); ok($l !== $ro && str_contains($ro, 'sitewright-ro') && !str_contains($l, 'sitewright-ro'));
    $r = $db->fetchOne('SELECT cert_pub, cert_key_enc FROM sw_hosting_accounts'); eq($r['cert_pub'], $l); ok(!str_contains($r['cert_key_enc'], 'PRIVATE KEY') && !str_contains($r['cert_key_enc'], 'CERTKEY')); eq(Crypto::decrypt($r['cert_key_enc'], 'hosting-cert:' . $id), $GLOBALS['KEY'] ?? "-----BEGIN OPENSSH PRIVATE KEY-----\nCERTKEYCERTKEY\n-----END OPENSSH PRIVATE KEY-----\n");
    $before = $r['cert_key_enc']; SshHost::certKey($id, $ed); ok($db->fetchOne('SELECT cert_key_enc FROM sw_hosting_accounts')['cert_key_enc'] !== $before, 'a new key replaces the old');
    $a = array_values(array_filter(HostingAccounts::list(), fn ($x) => (int)$x['id'] === $id))[0]; eq($a['cert_line'], $db->fetchOne('SELECT cert_pub FROM sw_hosting_accounts')['cert_pub']); ok(!array_key_exists('cert_pub', $a) && !array_key_exists('cert_key_enc', $a));
});
test('pushing sends one fixed word as the certificate user, the PEM only on stdin, and reports what the script said', function () use ($reset, $server, $seed, &$sent, &$answer) {
    $reset(); $id = $server(); $c = $seed(); $sent = [];
    $answer = ['code' => 0, 'out' => 'ok ' . $c['fp'] . "\n", 'err' => ''];
    eq(SshHost::pushCert($id, 'art', $c['chain'], $c['key']), $c['fp']);
    $s = $sent[0]; eq(end($s['argv']), 'install art'); ok(in_array('sitewright-cert@100.64.1.2', $s['argv'], true), 'logs in as the certificate user'); ok(!str_contains(implode(' ', $s['argv']), 'BEGIN'), 'no PEM in the command line');
    ok(str_contains($s['in'], 'BEGIN CERTIFICATE') && str_contains($s['in'], 'PRIVATE KEY') && strpos($s['in'], 'BEGIN CERTIFICATE') < strpos($s['in'], 'PRIVATE KEY'), 'chain first, then the key, on stdin'); ok($s['timeout'] >= 60, 'time for a reload');
    $answer = ['code' => 1, 'out' => "failed the private key does not belong to the certificate\n", 'err' => ''];
    try { SshHost::pushCert($id, 'art', $c['chain'], $c['key']); ok(false); } catch (JobFailedException $e) { eq($e->getMessage(), 'the private key does not belong to the certificate'); ok(!str_contains($e->getMessage(), 'BEGIN')); }
    $answer = ['code' => 1, 'out' => '', 'err' => 'sudo: a password is required']; try { SshHost::pushCert($id, 'art', $c['chain'], $c['key']); ok(false); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'password is required') && !str_contains($e->getMessage(), 'BEGIN')); }
    $answer = ['code' => 0, 'out' => 'whatever', 'err' => '']; try { SshHost::pushCert($id, 'art', $c['chain'], $c['key']); ok(false); } catch (JobFailedException $e) { eq($e->httpStatus, 502); }
    $n = count($sent); foreach (['../x', 'a b', 'a;id', '', '-n', str_repeat('a', 70)] as $bad) { try { SshHost::pushCert($id, $bad, $c['chain'], $c['key']); ok(false, $bad); } catch (JobFailedException $e) { eq($e->httpStatus, 400, $bad); } } eq(count($sent), $n, 'a bad target name starts no process');
});
test('no push without a pinned host key or without the certificate key', function () use ($reset, $server, $seed, &$sent) {
    $reset(); $c = $seed(); $sent = [];
    $a = $server(false, true); try { SshHost::pushCert($a, 'art', $c['chain'], $c['key']); ok(false); } catch (JobFailedException $e) { eq($e->httpStatus, 409); }
    $reset(); $b = $server(true, false); try { SshHost::pushCert($b, 'art', $c['chain'], $c['key']); ok(false); } catch (JobFailedException $e) { eq($e->httpStatus, 409); ok(str_contains($e->getMessage(), 'certificate key')); } eq($sent, []);
});
test('push targets: only SSH accounts that have the certificate key, a clean name, no duplicates; a pull can never sign in as a push row; the account cannot be deleted while used', function () use ($reset, $server, $seed, $db, $ed) {
    $reset(); $c = $seed(); $id = $server(true, false);
    throws(ResponseException::class, fn () => Certificates::createPushTarget($c['id'], $id, 'art'));   // no certificate key yet
    SshHost::certKey($id, $ed);
    foreach ([[$c['id'], $id + 99, 'art'], [$c['id'] + 99, $id, 'art'], [$c['id'], $id, '../x'], [$c['id'], $id, 'a b'], [$c['id'], $id, '']] as [$x, $y, $z]) { throws(ResponseException::class, fn () => Certificates::createPushTarget($x, $y, $z)); }
    $db->insert('hosting_accounts', ['name' => 'cp', 'kind' => 'cpanel', 'host' => 'h.example', 'port' => 2083, 'username' => 'u', 'secret_enc' => '']); $cp = (int)$db->fetchOne("SELECT id FROM sw_hosting_accounts WHERE kind = 'cpanel'")['id'];
    throws(ResponseException::class, fn () => Certificates::createPushTarget($c['id'], $cp, 'art'));
    $t = Certificates::createPushTarget($c['id'], $id, 'art'); throws(ResponseException::class, fn () => Certificates::createPushTarget($c['id'], $id, 'art'));
    $row = $db->fetchOne('SELECT * FROM sw_cert_targets WHERE id = :i', ['i' => $t]); eq([(int)$row['account_id'], $row['push_name']], [$id, 'art']); eq(Certificates::authTarget($t, 'Bearer swc_' . str_repeat('a', 48), '1.2.3.4'), null);
    try { HostingAccounts::delete($id, $ed); ok(false); } catch (\Throwable $e) { ok(true); } eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_hosting_accounts WHERE id = ' . $id)['n'], 1);
    Certificates::delete($c['id']); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_cert_targets')['n'], 0, 'deleting the certificate removes its push rows');
});
test('after an issue every push target gets the certificate; a failure is kept on the row with its reason; the hourly retry only picks rows that are behind and not tried within an hour; a test certificate is not pushed', function () use ($reset, $server, $seed, $db, $ed, &$sent, &$answer) {
    $reset(); $id = $server(); $c = $seed(); $t = Certificates::createPushTarget($c['id'], $id, 'art'); $sent = [];
    $answer = ['code' => 1, 'out' => "failed the reload command failed, the previous certificate was put back: nginx: down\n", 'err' => ''];
    Certificates::pushAll($c['id']); eq(count($sent), 1); $r = $db->fetchOne('SELECT * FROM sw_cert_targets'); eq($r['install_status'], 'failed'); ok(str_contains($r['install_error'], 'put back') && !str_contains($r['install_error'], 'BEGIN')); ok($r['push_attempt_at'] !== null);
    eq(Certificates::pushDue(), 0, 'not again within an hour'); eq(count($sent), 1);
    $db->update('cert_targets', ['push_attempt_at' => gmdate('Y-m-d H:i:s', time() - 7200)], ['id' => $t]);
    $answer = ['code' => 0, 'out' => 'ok ' . $c['fp'] . "\n", 'err' => '']; eq(Certificates::pushDue(), 1); $r = $db->fetchOne('SELECT * FROM sw_cert_targets'); eq([$r['install_status'], $r['installed_fingerprint'], $r['install_error']], ['ok', $c['fp'], null]);
    $db->update('cert_targets', ['push_attempt_at' => gmdate('Y-m-d H:i:s', time() - 7200)], ['id' => $t]); eq(Certificates::pushDue(), 0, 'up to date: nothing to send'); eq(count($sent), 2);
    $db->update('certificates', ['fingerprint' => str_repeat('b', 64)], ['id' => $c['id']]); eq(Certificates::pushDue(), 1, 'a newer certificate is behind');
    $s = $seed(true); $t2 = Certificates::createPushTarget($s['id'], $id, 'forum'); $n = count($sent); Certificates::pushAll($s['id']); eq(count($sent), $n, 'a TEST certificate never leaves Sitewright'); eq($db->fetchOne('SELECT install_status st FROM sw_cert_targets WHERE id = :i', ['i' => $t2])['st'], null, 'nothing was tried'); throws(JobFailedException::class, fn () => Certificates::pushTarget($t2));
});
test('the stale alert for a push row names the SSH push, not the pull timer', function () use ($reset, $server, $seed, $db) {
    $reset(); Config::set('alerts', ['email_to' => [], 'teams_webhook' => 'https://example.webhook.office.com/x', 'telegram_token' => '', 'telegram_chat_id' => '', 'cooldown' => 0, 'login_failures' => 3, 'events' => ['cert_target_stale']]);
    $id = $server(); $c = $seed(); Certificates::createPushTarget($c['id'], $id, 'art'); $db->update('certificates', ['issued_at' => gmdate('Y-m-d H:i:s', time() - 30 * 86400)], ['id' => $c['id']]);
    eq(Certificates::checkTargets(), 1); $p = json_decode($db->fetchOne("SELECT payload FROM sw_jobs WHERE type = 'alert'")['payload'], true); ok(str_contains(json_encode($p), 'over SSH') && !str_contains(json_encode($p), 'sw-cert-pull'), json_encode($p));
});

$tsv = fn (array ...$rows): string => implode("\n", array_map(fn (array $r) => implode("\t", $r), $rows));
test('discovery: the server\'s lines are read and cleaned (junk dropped, names validated, a reason kept), and an old script gives a clear hint', function () use ($reset, $server, &$answer, $tsv) {
    $reset(); $id = $server();
    $answer = fn (array $argv) => end($argv) === 'discover' ? ['code' => 0, 'err' => '', 'out' => $tsv(
        ['nginx', 'seed.example.test', 'seed.example.test,WWW.Seed.Example.Test,bad name,*.x', '/etc/ssl/s', 'fullchain.pem', 'privkey.pem', 'ok'],
        ['nginx', 'lets.example.test', 'lets.example.test', '/etc/le', 'a.pem', 'b.pem', "managed by another tool\x01"], ['nginx', 'cb.example.test', 'cb.example.test', '/etc/letsencrypt/live/cb', 'fullchain.pem', 'privkey.pem', 'certbot:cb'], ['other', 'x', 'x.test', '/', 'a', 'b', 'ok'], ['nginx', 'bad ref', 'a.test', '/', 'a', 'b', 'ok'], ['nginx', 'short']) . "\n"] : ['code' => 1, 'out' => '', 'err' => ''];
    $r = SshHost::discoverCert($id); eq(count($r), 3);
    eq([$r[0]['kind'], $r[0]['ref'], $r[0]['names'], $r[0]['usable'], $r[0]['why']], ['nginx', 'seed.example.test', ['seed.example.test', 'www.seed.example.test'], true, '']);
    eq([$r[1]['usable'], $r[1]['why'], $r[1]['takeover']], [false, 'managed by another tool', null]); eq([$r[2]['usable'], $r[2]['takeover'], $r[2]['why']], [true, 'cb', 'certbot renews this today (cb)']);
    $answer = ['code' => 2, 'out' => '', 'err' => 'not allowed']; try { SshHost::discoverCert($id); ok(false); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'run the install command on its Hosting card again'), $e->getMessage()); }
    $answer = ['code' => 0, 'out' => '', 'err' => '']; eq(SshHost::discoverCert($id), [], 'neither nginx nor Docker: nothing, not an error');
    $answer = ['code' => 0, 'out' => "info\tsummary\t-\t-\t-\t-\tnginx is not installed; Docker is installed, running containers: web db \x01", 'err' => '']; $i = SshHost::discoverCert($id);
    eq(count($i), 1); eq($i[0]['kind'], 'info'); eq($i[0]['usable'], false); eq($i[0]['why'], 'nginx is not installed; Docker is installed, running containers: web db', 'the what-the-server-has line comes through, cleaned');
});
test('a certificate covers a name exactly or by a one-label wildcard', function () {
    ok(Certificates::covers(['a.test'], 'A.test')); ok(Certificates::covers(['*.a.test'], 'www.a.test')); ok(!Certificates::covers(['*.a.test'], 'a.test')); ok(!Certificates::covers(['*.a.test'], 'x.y.a.test')); ok(!Certificates::covers(['a.test'], 'b.test'));
    eq(Certificates::adoptName('nginx', 'art.example.test'), 'sw-nginx-art.example.test'); eq(preg_match(SshHost::CERT_TARGET, Certificates::adoptName('docker', str_repeat('a', 99))), 1);
});
test('set up: only what the server lists, usable and covered, is adopted and pushed, once; Docker waits for a press; reasons come back as notes', function () use ($reset, $server, $seed, $db, &$answer, &$sent, $tsv) {
    $reset(); $id = $server(); $s = $seed(); $sent = []; $adopted = [];
    $answer = function (array $argv) use (&$adopted, $tsv, $s) {
        $w = end($argv);
        if ($w === 'discover') { return ['code' => 0, 'err' => '', 'out' => $tsv(['nginx', 'seed.example.test', 'seed.example.test', '/e/s', 'fullchain.pem', 'privkey.pem', 'ok'], ['nginx', 'other.example.test', 'other.example.test', '/e/o', 'a.pem', 'b.pem', 'ok'], ['nginx', 'lets.example.test', 'seed.example.test', '/e/l', 'a.pem', 'b.pem', 'managed by another tool'], ['docker', 'web1', 'seed.example.test', '/d/w', 'fullchain.pem', 'privkey.pem', 'ok'])]; }
        if (str_starts_with($w, 'adopt ')) { $adopted[] = $w; return ['code' => 0, 'err' => '', 'out' => 'ok ' . explode(' ', $w)[1]]; }
        if (str_starts_with($w, 'install ')) { return ['code' => 0, 'err' => '', 'out' => 'ok ' . $s['fp']]; }
        return ['code' => 1, 'out' => '', 'err' => ''];
    };
    $f = Certificates::findTargets($s['id'], $id); eq(array_column($f, 'covered'), [true, false, true, true]); eq(array_column($f, 'has_target'), [false, false, false, false]);
    $r = Certificates::setUp($s['id'], $id, ['nginx:seed.example.test', 'nginx:other.example.test', 'nginx:lets.example.test', 'nginx:gone.example.test', 'nginx:../x']);
    eq($r['pushed'], 1); eq($adopted, ['adopt sw-nginx-seed.example.test nginx seed.example.test']); eq(count($r['notes']), 4);
    ok(str_contains(implode(' ', $r['notes']), 'does not cover every name') && str_contains(implode(' ', $r['notes']), 'managed by another tool') && str_contains(implode(' ', $r['notes']), 'does not list this any more'), implode(' | ', $r['notes']));
    $t = $db->fetchOne('SELECT push_name, install_status, installed_fingerprint FROM sw_cert_targets'); eq([$t['push_name'], $t['install_status'], $t['installed_fingerprint']], ['sw-nginx-seed.example.test', 'ok', $s['fp']]);
    $adopted = []; $r = Certificates::setUp($s['id'], $id, ['nginx:seed.example.test']); eq([$r['pushed'], $adopted, (int)$db->fetchOne('SELECT COUNT(*) n FROM sw_cert_targets')['n']], [0, [], 1], 'asking again adds nothing');
    // a target file that exists already (made for another certificate) is reused
    $answer2 = $answer; $answer = function (array $argv) use ($answer2) { $w = end($argv); return str_starts_with($w, 'adopt ') ? ['code' => 1, 'out' => 'failed a target named x already exists', 'err' => ''] : $answer2($argv); };
    $db->query('TRUNCATE sw_cert_targets'); $r = Certificates::setUp($s['id'], $id, ['docker:web1']); eq($r['pushed'], 1, 'Docker is set up when a person picks it');
});
test('after an issue, a server the owner already set up gets new nginx sites this certificate covers; a server with nothing set up is left alone; Docker is never automatic', function () use ($reset, $server, $seed, $db, $ed, &$answer, &$sent, $tsv) {
    $reset(); $id = $server(); SshHost::create('Quiet', '100.64.1.9', 22, 'sitewright', $ed); $first = $seed(); $s = $seed(); $calls = []; $hosts = [];
    Certificates::createPushTarget($first['id'], $id, 'old');
    $answer = function (array $argv) use (&$calls, &$hosts, $tsv, $s) {
        $w = end($argv); $calls[] = $w; $hosts[] = $argv[count($argv) - 2];
        if ($w === 'discover') { return ['code' => 0, 'err' => '', 'out' => $tsv(['nginx', 'seed.example.test', 'seed.example.test', '/e/s', 'fullchain.pem', 'privkey.pem', 'ok'], ['docker', 'web1', 'seed.example.test', '/d/w', 'fullchain.pem', 'privkey.pem', 'ok'])]; }
        if (str_starts_with($w, 'adopt ')) { return ['code' => 0, 'err' => '', 'out' => 'ok ' . explode(' ', $w)[1]]; }
        if (str_starts_with($w, 'install ')) { return ['code' => 0, 'err' => '', 'out' => 'ok ' . $s['fp']]; }
        return ['code' => 1, 'out' => '', 'err' => ''];
    };
    Certificates::autoSetup($s['id']);
    eq(array_values(array_filter($calls, fn ($c) => str_starts_with($c, 'adopt '))), ['adopt sw-nginx-seed.example.test nginx seed.example.test'], 'one nginx site, no Docker');
    eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_cert_targets WHERE certificate_id = :c', ['c' => $s['id']])['n'], 1);
    eq(array_values(array_unique($hosts)), ['sitewright-cert@100.64.1.2'], 'only the server that was already set up was talked to');
});

test('checking the certificate key: the answer (working with counts, or the reason) is kept on the card, and a new key clears it', function () use ($reset, $server, $db, $ed, &$answer, $tsv) {
    $reset(); $id = $server();
    $answer = fn (array $argv) => ['code' => 0, 'err' => '', 'out' => $tsv(['nginx', 'a.example.test', 'a.example.test', '/e', 'f.pem', 'k.pem', 'ok'], ['docker', 'web1', 'a.example.test', '/d', 'fullchain.pem', 'privkey.pem', 'ok'], ['docker', 'discourse', '-', '-', '-', '-', 'it serves HTTPS but no pair'])];
    $r = SshHost::certCheck($id); eq($r['ok'], true); ok(str_contains($r['note'], '1 nginx site and 1 Docker container'), $r['note']);
    $row = HostingAccounts::list()[0]; eq([$row['cert_check_ok'], str_contains((string)$row['cert_check_note'], 'Working')], [true, true]); ok($row['cert_check_at'] !== null);
    $answer = ['code' => 2, 'out' => '', 'err' => 'not allowed']; $r = SshHost::certCheck($id); eq($r['ok'], false); ok(str_contains($r['note'], 'install command'), $r['note']); eq(HostingAccounts::list()[0]['cert_check_ok'], false);
    SshHost::certKey($id, $ed); $row = HostingAccounts::list()[0]; eq([$row['cert_check_ok'], $row['cert_check_at']], [null, null], 'a new key has not been checked');
});

test('taking a site over from certbot: only when a person ticks it, asked of the server as a takeover; never by the automatic setup', function () use ($reset, $server, $seed, $db, &$answer, $tsv) {
    $reset(); $id = $server(); $first = $seed(); $s = $seed(); $words = [];
    $answer = function (array $argv) use (&$words, $tsv, $s) {
        $w = end($argv); $words[] = $w;
        if ($w === 'discover') { return ['code' => 0, 'err' => '', 'out' => $tsv(['nginx', 'seed.example.test', 'seed.example.test', '/etc/letsencrypt/live/seed', 'fullchain.pem', 'privkey.pem', 'certbot:seed'])]; }
        if (str_starts_with($w, 'takeover ') || str_starts_with($w, 'adopt ')) { return ['code' => 0, 'err' => '', 'out' => 'ok ' . explode(' ', $w)[1]]; }
        if (str_starts_with($w, 'install ')) { return ['code' => 0, 'err' => '', 'out' => 'ok ' . $s['fp']]; }
        return ['code' => 1, 'out' => '', 'err' => ''];
    };
    Certificates::createPushTarget($first['id'], $id, 'old'); Certificates::autoSetup($s['id']);
    eq(array_values(array_filter($words, fn ($w) => str_starts_with($w, 'takeover ') || str_starts_with($w, 'adopt '))), [], 'the automatic setup never takes a site over');
    $r = Certificates::setUp($s['id'], $id, ['nginx:seed.example.test']); eq($r['pushed'], 1);
    eq(array_values(array_filter($words, fn ($w) => str_starts_with($w, 'takeover ') || str_starts_with($w, 'adopt '))), ['takeover sw-nginx-seed.example.test nginx seed.example.test'], 'a press asks the server for a takeover');
});
