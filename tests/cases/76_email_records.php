<?php
use Sitewright\Core\{CloudflareFixes, CloudflareReview, CloudflareSnapshot, Config, Crypto, EmailRecords, ResponseException};

// DMARC and SPF as fields: read, built and checked without touching DNS; the editor previews and saves through Cloudflare (logged, undoable); a domain that is not on Cloudflare can be previewed and reviewed from public DNS.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey()); $ed = ['id' => 5, 'username' => 'adm', 'role' => 'admin'];
$API = 'https://api.cloudflare.com/client/v4'; $Z = str_repeat('a', 32); $ok = fn ($r) => [200, ['Content-Type' => 'application/json'], json_encode(['success' => true, 'errors' => [], 'result' => $r])];
test('DMARC fields: parsed, built in a fixed order with unknown tags kept, validated with a sentence, and the Cloudflare address added or taken out on request', function () {
    $f = EmailRecords::parseDmarc('"v=DMARC1; p=quarantine; sp=reject; pct=50; rua=mailto:a@x.example,mailto:b@x.example; ruf=mailto:f@x.example; fo=1; adkim=s; ri=86400"');
    eq([$f['p'], $f['sp'], $f['pct'], $f['rua'], $f['ruf'], $f['fo'], $f['adkim'], $f['other']], ['quarantine', 'reject', 50, ['a@x.example', 'b@x.example'], ['f@x.example'], '1', 's', ['ri' => '86400']]);
    $b = EmailRecords::buildDmarc(['p' => 'reject', 'pct' => 100, 'rua' => "a@x.example\nA@x.example\nc@y.example", 'ruf' => ['f@x.example'], 'fo' => '1:d', 'cloudflare' => true], 'v=DMARC1; p=none; ri=86400', 'abc123abc123abc123@dmarc-reports.cloudflare.net');
    eq($b['content'], 'v=DMARC1; p=reject; rua=mailto:a@x.example,mailto:c@y.example,mailto:abc123abc123abc123@dmarc-reports.cloudflare.net; ruf=mailto:f@x.example; fo=1:d; ri=86400');
    $b = EmailRecords::buildDmarc(['p' => 'none', 'rua' => ['abc123abc123abc123@dmarc-reports.cloudflare.net', 'me@x.example'], 'cloudflare' => false], null, 'abc123abc123abc123@dmarc-reports.cloudflare.net'); eq($b['content'], 'v=DMARC1; p=none; rua=mailto:me@x.example');
    $w = EmailRecords::buildDmarc(['p' => 'none', 'pct' => 50, 'ruf' => ['f@x.example']])['warnings']; ok(count($w) >= 3);
    foreach ([['p' => 'maybe'], ['p' => 'none', 'rua' => ['not an address']], ['p' => 'none', 'pct' => 120], ['p' => 'none', 'fo' => 'x'], ['p' => 'none', 'rua' => ['1@a.example', '2@a.example', '3@a.example', '4@a.example', '5@a.example', '6@a.example']]] as $bad) { try { EmailRecords::buildDmarc($bad); ok(false, json_encode($bad)); } catch (ResponseException $e) { ok(true); } }
});
test('SPF fields: parsed, built with includes, ranges and the ending, lookups counted (more than ten refused), unknown mechanisms kept', function () {
    $f = EmailRecords::parseSpf('"v=spf1 a mx ip4:203.0.113.0/24 include:_spf.google.com include:sendgrid.net exists:%{i}.x.example ~all"');
    eq([$f['a'], $f['mx'], $f['ip4'], $f['includes'], $f['all'], $f['other']], [true, true, ['203.0.113.0/24'], ['_spf.google.com', 'sendgrid.net'], '~all', ['exists:%{i}.x.example']]);
    $b = EmailRecords::buildSpf(['includes' => "_spf.google.com\nspf.protection.outlook.com", 'ip4' => ['203.0.113.9'], 'ip6' => ['2001:db8::/32'], 'a' => false, 'mx' => true, 'all' => '-all'], 'v=spf1 exists:%{i}.x.example ~all');
    eq($b['content'], 'v=spf1 mx ip4:203.0.113.9 ip6:2001:db8::/32 include:_spf.google.com include:spf.protection.outlook.com exists:%{i}.x.example -all'); eq($b['lookups'], 4);
    foreach ([['includes' => ['x'], 'all' => '-all'], ['ip4' => ['999.1.1.1']], ['ip6' => ['nope']], ['all' => '+all'], ['includes' => array_map(fn ($i) => "d$i.example", range(1, 11))]] as $bad) { try { EmailRecords::buildSpf($bad); ok(false, json_encode($bad)); } catch (ResponseException $e) { ok(true); } }
    ok(count(EmailRecords::buildSpf(['includes' => array_map(fn ($i) => "d$i.example", range(1, 8)), 'all' => '?all'])['warnings']) === 2);
});
$setup = function (string $base = 'https://shop.example') use ($db) { foreach (['sites', 'cloudflare_snapshot', 'cloudflare_changes', 'cloudflare_review_silenced', 'audit_log'] as $t) { $db->query("TRUNCATE sw_$t"); } Config::set('cloudflare', ['write_token' => 'cf_' . str_repeat('q', 40), 'refresh_hours' => 6, 'dmarc_rua' => []]); return (int)$db->insert('sites', ['name' => 'Shop', 'base_url' => $base, 'secret_enc' => '']); };
test('the editor on a Cloudflare zone: shows the record as fields, previews, saves through DNS with the old record logged, refuses a no-op and a doubled SPF, and undo puts the old record back', function () use ($setup, $ed, $API, $Z, $ok, $db) {
    $id = $setup(); $dm = ['id' => 'dm1', 'content' => '"v=DMARC1; p=none; rua=mailto:dmarc@hq.example"']; $spf = [['id' => 'sp1', 'content' => '"v=spf1 include:_spf.google.com ~all"']]; $calls = [];
    fakeWeb(["$API/zones?per_page=1&name=shop.example" => $ok([['id' => $Z, 'name' => 'shop.example']]), "$API/zones/$Z/email/auth/dmarc-reports" => $ok(['rua_prefix' => str_repeat('b', 32), 'enabled' => true]),
        "$API/zones/$Z/dns_records?type=TXT&name=_dmarc.shop.example" => function () use (&$dm, $ok) { return $ok($dm ? [$dm] : []); }, "$API/zones/$Z/dns_records?type=TXT&name=shop.example" => function () use (&$spf, $ok) { return $ok($spf); },
        "$API/zones/$Z/dns_records/dm1" => function ($r) use (&$dm, $ok, &$calls) { if ($r['method'] === 'PATCH') { $b = json_decode((string)$r['body'], true); $calls[] = ['dm1', $b['content']]; $dm['content'] = $b['content']; } return $ok($dm); },
        "$API/zones/$Z/dns_records/sp1" => function ($r) use (&$spf, $ok, &$calls) { if ($r['method'] === 'PATCH') { $b = json_decode((string)$r['body'], true); $calls[] = ['sp1', $b['content']]; $spf[0]['content'] = $b['content']; } return $ok($spf[0]); }]);
    $st = CloudflareFixes::emailState($id); eq([$st['dmarc']['fields']['rua'], $st['dmarc']['fields']['cloudflare'], $st['dmarc']['editable'], $st['dmarc']['cloudflare_address'], $st['spf']['fields']['includes'], $st['spf']['fields']['lookups']], [['dmarc@hq.example'], false, true, str_repeat('b', 32) . '@dmarc-reports.cloudflare.net', ['_spf.google.com'], 1]);
    $f = $st['dmarc']['fields']; $f['rua'][] = 'extra@hq.example'; $f['ruf'] = ['f@hq.example']; $f['fo'] = '1'; $f['cloudflare'] = true;
    $pv = CloudflareFixes::editEmail($id, 'dmarc', $f, true, $ed); eq($calls, []); ok(str_contains($pv['content'], 'rua=mailto:dmarc@hq.example,mailto:extra@hq.example,mailto:' . str_repeat('b', 32) . '@dmarc-reports.cloudflare.net; ruf=mailto:f@hq.example; fo=1'));
    $r = CloudflareFixes::editEmail($id, 'dmarc', $f, false, $ed); eq($calls[0][0], 'dm1'); ok(str_contains($r['message'], 'saved'));
    try { CloudflareFixes::editEmail($id, 'dmarc', $f, false, $ed); ok(false); } catch (ResponseException $e) { ok(str_contains($e->body, 'Nothing to change')); }
    $g = $st['spf']['fields']; $g['includes'][] = 'spf.protection.outlook.com'; CloudflareFixes::editEmail($id, 'spf', $g, false, $ed); eq(end($calls), ['sp1', 'v=spf1 include:_spf.google.com include:spf.protection.outlook.com ~all']);
    $log = $db->fetchAll('SELECT id, fix FROM sw_cloudflare_changes ORDER BY id'); eq(array_column($log, 'fix'), ['dmarc_edit', 'spf_edit']);
    CloudflareFixes::undo($id, (int)$log[1]['id'], $ed); eq(end($calls), ['sp1', 'v=spf1 include:_spf.google.com ~all']); CloudflareFixes::undo($id, (int)$log[0]['id'], $ed); eq(end($calls), ['dm1', 'v=DMARC1; p=none; rua=mailto:dmarc@hq.example']);
    $spf[] = ['id' => 'sp2', 'content' => '"v=spf1 -all"']; try { CloudflareFixes::editEmail($id, 'spf', $g, true, $ed); ok(false); } catch (ResponseException $e) { ok(str_contains($e->body, 'more than one SPF')); }
    ok(str_contains(CloudflareFixes::panel($id)['changes'][0]['label'], 'record'));
});
test('a domain that is not on Cloudflare: its email records are read from public DNS, reviewed without fixes, listed in the overview, previewable but never written', function () use ($setup, $ed, $API, $ok, $db) {
    $id = $setup('https://plain.example'); CloudflareSnapshot::$resolver = function (string $name, int $type): array {
        return match ([$name, $type]) { ['plain.example', DNS_MX] => [['target' => 'mail.plain.example']], ['plain.example', DNS_TXT] => [['txt' => 'v=spf1 +all'], ['txt' => 'google-site-verification=x']], ['_dmarc.plain.example', DNS_TXT] => [['txt' => 'v=DMARC1; p=none']], default => [] };
    };
    fakeWeb(["$API/zones?per_page=1&name=plain.example" => $ok([])]); $r = CloudflareSnapshot::refresh($id); eq($r['ok'], false);
    $g = CloudflareSnapshot::get($id); $k = array_keys($g['areas']); sort($k); eq($k, ['public_email', 'zone']); eq($g['areas']['public_email']['data']['spf'], ['v=spf1 +all']);
    $rv = CloudflareReview::review($id); $rules = array_column($rv['findings'], 'severity', 'rule'); eq([$rules['dmarc_no_rua'], $rules['spf_allows_all']], ['medium', 'high']); foreach ($rv['findings'] as $x) { eq($x['fix'], null); }
    $o = array_column(CloudflareReview::overview(), null, 'name')['Shop']; eq([$o['zone'], $o['external'], $o['mx'], $o['spf'], $o['dmarc']], ['plain.example', true, true, true, true]);
    $pv = CloudflareFixes::editEmail($id, 'dmarc', ['p' => 'quarantine', 'rua' => ['me@plain.example']], true, $ed); eq([$pv['editable'], $pv['content'], $pv['from']], [false, 'v=DMARC1; p=quarantine; rua=mailto:me@plain.example', 'v=DMARC1; p=none']);
    try { CloudflareFixes::editEmail($id, 'dmarc', ['p' => 'quarantine'], false, $ed); ok(false); } catch (ResponseException $e) { ok(str_contains($e->body, 'not at Cloudflare')); }
    CloudflareSnapshot::$resolver = null;
});
test('a record that names any report address is "active": no finding about Cloudflare\'s own reports; a missing record is a finding whether or not Cloudflare\'s switch is on', function () use ($setup, $db) {
    $id = $setup(); $now = gmdate('Y-m-d H:i:s'); $put = fn (string $a, array $d) => $db->insert('cloudflare_snapshot', ['site_id' => $id, 'area' => $a, 'zone_id' => str_repeat('a', 32), 'zone_name' => 'shop.example', 'data' => json_encode($d), 'fetched_at' => $now]);
    $put('zone', ['name' => 'shop.example']); $put('dns', ['records' => [['type' => 'MX', 'name' => 'shop.example', 'content' => 'm'], ['type' => 'TXT', 'name' => 'shop.example', 'content' => 'v=spf1 -all']]]); $put('email', ['dmarc' => ['enabled' => true, 'status' => 'missing-dmarc-report']]);
    eq(array_column(CloudflareReview::review($id)['findings'], 'severity', 'rule')['dmarc_missing'], 'medium');
});
