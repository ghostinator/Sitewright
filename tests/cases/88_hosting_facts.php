<?php
use Sitewright\Core\{HostingAccounts, HostingFacts, JobFailedException, Config, Crypto};

// Facts read from a host (certificate first): the field names are the ones a real cPanel returned for SSL::installed_hosts.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey()); $ed = ['id' => 5, 'username' => 'adm', 'role' => 'admin']; $TOK = 'abcdEFGH1234abcdEFGH1234'; $B = 'https://server.example:2083/execute';
$end = time() + 10 * 86400; $hostsData = [];
$setup = function () use ($db, $ed, $TOK, $B, &$hostsData, &$end) {
    foreach (['hosting_accounts', 'sites', 'site_hosting_facts', 'audit_log'] as $t) { $db->query("TRUNCATE sw_$t"); }
    $acct = HostingAccounts::save(['name' => 'Main', 'host' => 'server.example', 'username' => 'bob', 'token' => $TOK], null, $ed)['id'];
    $site = (int)$db->insert('sites', ['name' => 'Shop', 'base_url' => 'https://www.shop.example', 'secret_enc' => '', 'sync_enabled' => 0]); HostingAccounts::link($site, $acct, $ed);
    $ok = fn ($d) => [200, [], json_encode(['result' => ['status' => 1, 'data' => $d, 'errors' => null]])];
    $hostsData = [['servername' => 'other.example', 'domains' => ['other.example'], 'certificate' => ['not_after' => $end + 999999, 'is_self_signed' => '0']],
        ['servername' => 'shop.example', 'domains' => ['shop.example', 'www.shop.example'], 'docroot' => '/home/bob/public_html', 'certificate' => ['not_after' => $end, 'is_self_signed' => '0', 'issuer.organizationName' => "Let's Encrypt", 'is_autossl' => 1, 'auto_ssl_provider_display_name' => 'Let’s Encrypt™', 'domains' => ['shop.example', 'www.shop.example']]]];
    fakeWeb(["$B/DomainInfo/domains_data" => $ok(['main_domain' => ['domain' => 'shop.example', 'documentroot' => '/home/bob/public_html']]), "$B/SSL/installed_hosts" => function () use ($ok, &$hostsData) { return $ok($hostsData); }]);
    return $site;
};

test('the certificate of the site\'s own host is picked and days left are counted', function () use ($setup) {
    $s = $setup(); $r = HostingFacts::read($s, 'ssl'); $d = $r['data'];
    eq([$d['found'], $d['has_cert'], $d['days_left'], $d['self_signed'], $d['auto'], $d['issuer']], [true, true, 10, false, true, "Let's Encrypt"]); ok($d['not_after'] === gmdate('Y-m-d', time() + 10 * 86400));
});
test('what was read is kept with its time and returned without calling the host', function () use ($setup, $db) {
    $s = $setup(); HostingFacts::read($s, 'ssl'); fakeWeb([]); $k = HostingFacts::saved($s); eq(array_keys($k), ['ssl']); ok($k['ssl']['data']['has_cert'] && $k['ssl']['read_at'] !== '');
});
test('a site the host lists without a certificate, or not at all, says so', function () use ($setup, &$hostsData) {
    $s = $setup(); unset($hostsData[1]['certificate']); $d = HostingFacts::read($s, 'ssl')['data']; eq([$d['found'], $d['has_cert']], [true, false]);
    $s = $setup(); $hostsData = [$hostsData[0]]; $d = HostingFacts::read($s, 'ssl')['data']; eq($d['found'], false);
});
test('an unknown kind and a missing cPanel function are plain refusals', function () use ($setup, $B) {
    $s = $setup(); try { HostingFacts::read($s, 'nope'); ok(false); } catch (JobFailedException $e) { ok(true); }
    fakeWeb(["$B/DomainInfo/domains_data" => [200, [], json_encode(['result' => ['status' => 1, 'data' => ['main_domain' => ['domain' => 'shop.example', 'documentroot' => '/r']], 'errors' => null]])], "$B/SSL/installed_hosts" => [200, [], json_encode(['result' => ['status' => 0, 'data' => null, 'errors' => ['Failed to load module SSL.']]])]]);
    try { HostingFacts::read($s, 'ssl'); ok(false); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'SSL')); }
});
