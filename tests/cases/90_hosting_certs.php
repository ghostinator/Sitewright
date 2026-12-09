<?php
use Sitewright\Core\{Acme, Certificates, HostingAccounts, HostingCerts, HostingFacts, DnsProvider, JobFailedException, Config, Crypto};

// Keeping a Sitewright certificate installed on a cPanel host: set up for a site, pushed with install_ssl, checked, retried. cPanel and the DNS account are faked.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey()); $ed = ['id' => 5, 'username' => 'adm', 'role' => 'admin']; $TOK = 'abcdEFGH1234abcdEFGH1234'; $B = 'https://server.example:2083/execute';
DnsProvider::$factories['fake'] = static fn (array $c) => new class($c) extends DnsProvider {
    public function __construct(private array $c) {}
    public function addTxt(string $name, string $value): string { return $name; }
    public function removeTxt(string $handle): void {}
    public function verify(): string { return 'ok'; }
    public function domains(): ?array { return explode(',', $this->c['zones'] ?? 'shop.example'); }
    public function elsewhere(): array { return []; }
};
HostingCerts::$verifyWait = 0;
$ok = fn ($d) => [200, [], json_encode(['result' => ['status' => 1, 'data' => $d, 'errors' => null]])];
$posts = []; $installed = false; $notAfter = 0; $refuse = false;
$setup = function () use ($db, $ed, $TOK, $B, $ok, &$posts, &$installed, &$notAfter, &$refuse) {
    foreach (['hosting_accounts', 'sites', 'dns_providers', 'certificates', 'jobs', 'cloudflare_snapshot', 'audit_log'] as $t) { $db->query("TRUNCATE sw_$t"); }
    $acct = HostingAccounts::save(['name' => 'Main', 'host' => 'server.example', 'username' => 'bob', 'token' => $TOK], null, $ed)['id'];
    $site = (int)$db->insert('sites', ['name' => 'Shop', 'base_url' => 'https://shop.example', 'secret_enc' => '', 'sync_enabled' => 0]); HostingAccounts::link($site, $acct, $ed);
    $posts = []; $installed = false; $refuse = false;
    fakeWeb(["$B/DomainInfo/domains_data" => $ok(['main_domain' => ['domain' => 'shop.example', 'documentroot' => '/h/a']]),
        "$B/SSL/installed_hosts" => function () use ($ok, &$installed, &$notAfter) { return $ok([['servername' => 'shop.example', 'ip' => '203.0.113.5', 'domains' => ['shop.example', 'www.shop.example'], 'certificate' => ['not_after' => $installed ? $notAfter : time() - 100]]]); },
        "$B/SSL/install_ssl" => function ($r) use ($ok, &$posts, &$installed, &$refuse) { parse_str($r['body'], $b); $posts[] = $b + ['method' => $r['method'], 'url' => $r['url']]; if ($refuse) { return [200, [], json_encode(['result' => ['status' => 0, 'data' => null, 'errors' => ['The key does not match: ' . $b['key']]]])]; } $installed = true; return $ok(['message' => 'ok']); }]);
    return [$site, Certificates::createProvider('CF', 'fake', ['zones' => 'shop.example'])];
};
/** an "issued" certificate for the site, with a self-signed certificate standing in for the real one */
$issue = function (int $site, int $days = 90) use ($db, &$notAfter) {
    $k = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']); $csr = openssl_csr_new(['commonName' => 'shop.example'], $k); $crt = openssl_csr_sign($csr, null, $k, $days); openssl_x509_export($crt, $chain); openssl_pkey_export($k, $kp);
    $c = $db->fetchOne('SELECT id FROM sw_certificates WHERE site_id = ' . $site)['id']; $info = Acme::describe($chain); $notAfter = strtotime($info['not_after'] . ' UTC');
    $db->update('certificates', ['state' => 'issued', 'directory' => 'https://acme-v02.api.letsencrypt.org/directory', 'key_enc' => Crypto::encrypt($kp, 'cert:' . $c), 'chain_pem' => $chain, 'not_before' => $info['not_before'], 'not_after' => $info['not_after'], 'fingerprint' => $info['fingerprint'], 'issued_at' => gmdate('Y-m-d H:i:s')], ['id' => $c]);
    return [(int)$c, $kp];
};

test('names for a certificate: a main address gets www too, a sub domain only itself', function () {
    eq(HostingCerts::names('shop.example'), ['shop.example', 'www.shop.example']); eq(HostingCerts::names('www.shop.example'), ['shop.example', 'www.shop.example']);
    eq(HostingCerts::names('art.shop.example'), ['art.shop.example']); eq(HostingCerts::names('shop.co.uk'), ['shop.co.uk', 'www.shop.co.uk']);
});
test('import sets up a certificate for the site, kept on the host, queued for issue; it lists only DNS accounts that can prove the names', function () use ($setup, $db, $ed) {
    [$site, $prov] = $setup(); $other = Certificates::createProvider('Other', 'fake', ['zones' => 'elsewhere.example']);
    eq(array_column(HostingCerts::status($site)['providers'], 'id'), [$prov]);
    $r = HostingCerts::import($site, $prov, $ed); $c = $db->fetchOne('SELECT * FROM sw_certificates'); eq([(int)$c['site_id'], (int)$c['hosting_install'], $c['state'], json_decode($c['names'])], [$site, 1, 'new', ['shop.example', 'www.shop.example']]);
    eq((int)$db->fetchOne("SELECT COUNT(*) n FROM sw_jobs WHERE type = 'cert_issue'")['n'], 1); ok(str_contains($r['message'], 'renewed and installed again automatically'));
    try { HostingCerts::import($site, $prov, $ed); ok(false); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'already has a certificate')); }
});
test('import refuses a DNS account that cannot prove the names, an untied site, and a site behind a Cloudflare Tunnel', function () use ($setup, $db, $ed) {
    [$site] = $setup(); $other = Certificates::createProvider('Other', 'fake', ['zones' => 'elsewhere.example']);
    try { HostingCerts::import($site, $other, $ed); ok(false); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'not in any domain')); }
    $free = (int)$db->insert('sites', ['name' => 'Free', 'base_url' => 'https://free.example', 'secret_enc' => '', 'sync_enabled' => 0]);
    try { HostingCerts::import($free, $other, $ed); ok(false); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'not tied')); }
    $z = str_repeat('a', 32); $db->insert('cloudflare_snapshot', ['site_id' => $site, 'area' => 'dns', 'zone_id' => $z, 'zone_name' => 'x', 'data' => json_encode(['records' => [['type' => 'CNAME', 'name' => 'shop.example', 'content' => 'x.cfargotunnel.com', 'proxied' => true]]]), 'fetched_at' => gmdate('Y-m-d H:i:s')]);
    [$site2, $prov2] = [$site, (int)$db->fetchOne("SELECT id FROM sw_dns_providers WHERE name = 'Other'")['id']];
    $good = Certificates::createProvider('Good', 'fake', ['zones' => 'shop.example']); try { HostingCerts::import($site2, $good, $ed); ok(false); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'Tunnel')); }
});
test('install pushes the leaf, key and chain with a POST, checks the host now lists it, and records it', function () use ($setup, $issue, $db, $ed, &$posts) {
    [$site, $prov] = $setup(); HostingCerts::import($site, $prov, $ed); [$c, $kp] = $issue($site);
    $msg = HostingCerts::install($c, $ed); ok(str_contains($msg, 'Installed on the host')); eq(count($posts), 1); eq([$posts[0]['method'], $posts[0]['domain']], ['POST', 'shop.example']);
    ok(str_contains($posts[0]['cert'], 'BEGIN CERTIFICATE') && str_contains($posts[0]['key'], 'PRIVATE KEY') && !str_contains($posts[0]['url'], 'PRIVATE'), 'key only in the body');
    $row = $db->fetchOne('SELECT * FROM sw_certificates'); eq([$row['host_fp'] === $row['fingerprint'], $row['host_error']], [true, null]); ok(HostingCerts::status($site)['certificate']['on_host']);
    ok(!str_contains((string)$db->fetchOne("SELECT detail FROM sw_audit_log WHERE action = 'hosting_cert_install'")['detail'], 'PRIVATE'));
});
test('a host whose web hosts have internal names (Spaceship) is installed for the site\'s own name, and a list that lags a moment is checked again', function () use ($setup, $issue, $db, $ed, $B, $ok, &$posts, &$installed, &$notAfter) {
    [$site, $prov] = $setup(); HostingCerts::import($site, $prov, $ed); [$c] = $issue($site); $calls = 0;
    fakeWeb(["$B/DomainInfo/domains_data" => $ok(['main_domain' => ['domain' => 'shop.example', 'documentroot' => '/h/a']]),
        "$B/SSL/installed_hosts" => function () use ($ok, &$installed, &$notAfter, &$calls) { $calls++; return $ok([['servername' => 'internal-abc.host.test', 'ip' => '203.0.113.5', 'domains' => ['internal-abc.host.test', 'shop.example', 'www.shop.example'], 'certificate' => ['not_after' => ($installed && $calls >= 4) ? $notAfter : time() - 100]]]); },
        "$B/SSL/install_ssl" => function ($r) use ($ok, &$posts, &$installed) { parse_str($r['body'], $b); $posts[] = $b; $installed = true; return $ok([]); }]);
    ok(str_contains(HostingCerts::install($c, $ed), 'shop.example')); eq($posts[0]['domain'], 'shop.example'); ok($calls >= 4, 'asked again until the list showed it');
});
test('a refusal is kept as a sentence without the key, and the retry runs at most once an hour', function () use ($setup, $issue, $db, $ed, &$posts, &$refuse, &$installed) {
    [$site, $prov] = $setup(); HostingCerts::import($site, $prov, $ed); [$c] = $issue($site); $refuse = true;
    try { HostingCerts::install($c, $ed); ok(false); } catch (JobFailedException $e) { ok(!str_contains($e->getMessage(), 'PRIVATE KEY') && str_contains($e->getMessage(), 'does not match') && str_contains($e->getMessage(), 'key removed')); }
    $err = $db->fetchOne('SELECT host_error FROM sw_certificates')['host_error']; ok($err !== null && !str_contains($err, 'PRIVATE KEY'));
    eq(HostingCerts::retryDue(), 0, 'just tried'); $db->query("UPDATE sw_certificates SET host_attempt_at = '" . gmdate('Y-m-d H:i:s', time() - 7200) . "'"); $refuse = false; eq(HostingCerts::retryDue(), 1); ok($installed);
    eq(HostingCerts::retryDue(), 0, 'already on the host');
});
test('a staging (test) certificate is never pushed to a host', function () use ($setup, $issue, $db, $ed, &$posts) {
    [$site, $prov] = $setup(); HostingCerts::import($site, $prov, $ed); [$c] = $issue($site); $db->query("UPDATE sw_certificates SET directory = 'https://acme-staging-v02.api.letsencrypt.org/directory'");
    try { HostingCerts::install($c, $ed); ok(false); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'TEST certificate')); } eq(count($posts), 0); eq(HostingCerts::retryDue(), 0);
});
test('autoPush does nothing for a certificate that is not kept on a host, and never throws', function () use ($setup, $issue, $db, $ed, &$posts) {
    [$site, $prov] = $setup(); HostingCerts::import($site, $prov, $ed); [$c] = $issue($site); $db->query('UPDATE sw_certificates SET hosting_install = 0'); HostingCerts::autoPush($c); eq(count($posts), 0);
    $db->query('UPDATE sw_certificates SET hosting_install = 1'); $db->query("UPDATE sw_certificates SET chain_pem = NULL"); HostingCerts::autoPush($c); eq(count($posts), 0); ok(true);
});

test('renewal date: configured days before the end, never more than a third of the life', function () {
    Config::set('acme.renew_days', '30');
    eq(HostingCerts::renewFrom(['not_before' => '2026-12-02 22:27:53', 'not_after' => '2027-03-02 22:27:53']), '2027-01-31');
    eq(HostingCerts::renewFrom(['not_before' => null, 'not_after' => null]), null);
    eq(HostingCerts::renewFrom(['not_before' => '2026-12-01 00:00:00', 'not_after' => '2026-12-13 00:00:00']), '2026-12-09', 'short-lived: a third of 12 days is 4 days before');
});

test('the Certificates page lists every cPanel or Spaceship site with its certificate state, so shared hosting is managed from there', function () use ($setup, $db, $issue) {
    [$site] = $setup();
    $d = call(\Sitewright\Core\CertificateController::class, 'list')['json']['data']['shared_hosting'];
    eq(count($d), 1); eq($d[0]['site'], 'Shop'); eq($d[0]['kind'], 'cpanel'); eq($d[0]['certificate'], null, 'no certificate yet: the page offers to set one up'); eq($d[0]['names'], ['shop.example', 'www.shop.example']); eq(count($d[0]['providers']), 1, 'the DNS account that can prove the names is offered');
    $db->insert('hosting_accounts', ['name' => 'Box', 'kind' => 'ssh', 'host' => 'x.example', 'port' => 22, 'username' => 'root', 'secret_enc' => '']);
    eq(count(call(\Sitewright\Core\CertificateController::class, 'list')['json']['data']['shared_hosting']), 1, 'an SSH server is not shared hosting');
});

test('a certificate made on the Certificates page for a shared hosting site is tied to that site by itself and installed; a wildcard that fits several sites is left alone', function () use ($setup, $issue, $db, $ed, &$posts) {
    [$site, $prov] = $setup();
    $id = Certificates::create('Shop', ['shop.example', 'www.shop.example'], $prov, 0); $db->update('certificates', ['site_id' => $site], ['id' => $id]); $issue($site); $db->update('certificates', ['site_id' => 0, 'hosting_install' => 0], ['id' => $id]);
    HostingCerts::autoLink($id); $r = $db->fetchOne('SELECT site_id, hosting_install FROM sw_certificates WHERE id = ' . $id); eq([(int)$r['site_id'], (int)$r['hosting_install']], [$site, 1], 'tied and kept on the host');
    HostingCerts::retryDue(); ok(count($posts) === 1, 'and pushed by the next worker pass');
    $db->query('TRUNCATE sw_certificates');
    $site2 = (int)$db->insert('sites', ['name' => 'Shop2', 'base_url' => 'https://other.shop.example', 'secret_enc' => '', 'sync_enabled' => 0]); HostingAccounts::link($site2, HostingAccounts::forSite($site)['id'], $ed);
    $w = Certificates::create('Wild', ['*.shop.example', 'shop.example'], $prov, 0); HostingCerts::autoLink($w); eq((int)$db->fetchOne('SELECT site_id FROM sw_certificates WHERE id = ' . $w)['site_id'], 0, 'two sites fit: a person chooses');
});

test('with one site chosen, the Certificates list holds only that site\'s certificates and host', function () use ($setup, $issue, $db, $ed) {
    [$site, $prov] = $setup(); $L = \Sitewright\Core\CertificateController::class;
    $mine = Certificates::create('Shop', ['shop.example', 'www.shop.example'], $prov, $site); $theirs = Certificates::create('Other', ['blog.shop.example'], $prov, 0);
    $other = (int)$db->insert('sites', ['name' => 'Elsewhere', 'base_url' => 'https://blog.shop.example', 'secret_enc' => '', 'sync_enabled' => 0]); HostingAccounts::link($other, HostingAccounts::forSite($site)['id'], $ed);
    $all = call($L, 'list')['json']['data']; eq(count($all['certificates']), 2); eq(count($all['shared_hosting']), 2);
    $one = call($L, 'list', ['query' => ['site' => (string)$site]])['json']['data'];
    eq(array_column($one['certificates'], 'name'), ['Shop'], 'only the certificate that covers the site'); eq(array_column($one['shared_hosting'], 'site'), ['Shop'], 'only its own host');
});
