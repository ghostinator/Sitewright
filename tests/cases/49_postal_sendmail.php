<?php
// deploy/postal-sendmail: a sendmail replacement that delivers through Postal's HTTP API. Tested against a stub that behaves like Postal's /api/v1/send/raw.
$root = dirname(__DIR__, 2); $script = "$root/deploy/postal-sendmail"; $tmp = sys_get_temp_dir() . '/pms-' . bin2hex(random_bytes(4)); mkdir($tmp);
$log = "$tmp/requests.log"; $port = random_int(20000, 40000);
$stub = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", "$root/tests/fixtures/postal-stub.php"], [0 => ['pipe', 'r'], 1 => ['file', "$tmp/stub.out", 'w'], 2 => ['file', "$tmp/stub.err", 'w']], $pipes, $root, ['POSTAL_STUB_LOG' => $log, 'PATH' => (string)getenv('PATH')]);
for ($i = 0; $i < 50; $i++) { if (@fsockopen('127.0.0.1', $port, $e, $s, 0.2)) { break; } usleep(100000); }
register_shutdown_function(function () use ($stub, $tmp) { proc_terminate($stub); foreach (glob("$tmp/*") ?: [] as $f) { @unlink($f); } @rmdir($tmp); });
$KEY = 'goodkeygoodkeygoodkey1234';
$conf = function (?string $url = null, ?string $key = null, ?string $from = null) use ($tmp, $port, $KEY): string { $f = "$tmp/conf-" . bin2hex(random_bytes(3)); file_put_contents($f, "url=" . ($url ?? "http://127.0.0.1:$port") . "\nkey=" . ($key ?? $KEY) . "\n" . ($from !== null ? "from=$from\n" : '')); return $f; };
/** @return array{code:int,err:string,req:?array} */
$run = function (string $message, array $args = ['-t', '-i'], ?string $confFile = null, array $extraEnv = []) use ($script, $conf, $log, $tmp): array {
    @unlink($log); $p = proc_open(array_merge([PHP_BINARY, $script], $args), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $tmp, ['POSTAL_SENDMAIL_CONF' => $confFile ?? $conf(), 'PATH' => (string)getenv('PATH')] + $extraEnv);
    fwrite($pipes[0], $message); fclose($pipes[0]); stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]); $code = proc_close($p);
    if ($code === 0 && $err !== '' && !$extraEnv) { throw new RuntimeException('a successful run must be silent, but wrote to stderr: ' . $err); }   // a PHP warning (a bad regex, say) would otherwise pass unnoticed
    $line = is_file($log) ? trim((string)file_get_contents($log)) : ''; $req = $line === '' ? null : json_decode(explode("\n", $line)[0], true);
    if ($req) { $req['raw'] = base64_decode((string)($req['body']['data'] ?? '')); }
    return ['code' => $code, 'err' => $err, 'req' => $req];
};
$msg = "From: Art Gallery <noreply@ghostinator.co>\r\nTo: Brandon <brandon@ghostinator.co>, \"Doe, John\" <john@example.org>\r\nCc: cc@example.org, BRANDON@ghostinator.co\r\nBcc: hidden@example.org,\r\n second@example.org\r\nSubject: Hello\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nBody line 1\r\n\r\nBody line 2 with Bcc: kept in the body\r\n";

test('a message goes to Postal\'s raw endpoint with the key in a header; recipients come from To, Cc and Bcc (once each, display names and quoted commas handled); the sender is the From address', function () use ($run, $msg, $KEY) {
    $r = $run($msg); eq($r['code'], 0, $r['err']); $q = $r['req'];
    eq([$q['method'], $q['path'], $q['key']], ['POST', '/api/v1/send/raw', $KEY]);
    eq($q['body']['mail_from'], 'noreply@ghostinator.co'); eq($q['body']['rcpt_to'], ['brandon@ghostinator.co', 'john@example.org', 'cc@example.org', 'hidden@example.org', 'second@example.org']);
    ok(str_contains($q['raw'], "Subject: Hello") && str_contains($q['raw'], "To: Brandon <brandon@ghostinator.co>") && str_contains($q['raw'], "Body line 2 with Bcc: kept in the body"), $q['raw']);
});

test('Bcc recipients get the message but the Bcc header (even a folded one) is removed from what is sent; the body is untouched', function () use ($run, $msg) {
    $q = $run($msg)['req']; [$head, $body] = explode("\r\n\r\n", $q['raw'], 2);
    ok(!preg_match('/^Bcc:/im', $head) && !str_contains($head, 'hidden@example.org') && !str_contains($head, 'second@example.org'), $head); eq($body, "Body line 1\r\n\r\nBody line 2 with Bcc: kept in the body\r\n");
    $r = $run("From: a@ghostinator.co\nTo: x@example.org\nBcc: y@example.org\nSubject: LF only\n\nhi\n"); eq($r['code'], 0, $r['err']); ok(!preg_match('/^Bcc:/im', $r['req']['raw']) && $r['req']['body']['rcpt_to'] === ['x@example.org', 'y@example.org']);
});

test('-f sets the sender; recipients can be arguments instead of headers; unknown options are ignored (a caller of mail() cannot name another server or config file)', function () use ($run, $msg, $conf) {
    $q = $run($msg, ['-t', '-i', '-f', 'bounce@ghostinator.co'])['req']; eq($q['body']['mail_from'], 'bounce@ghostinator.co');
    $q = $run($msg, ['-t', '-fattached@ghostinator.co'])['req']; eq($q['body']['mail_from'], 'attached@ghostinator.co');
    $q = $run("From: a@ghostinator.co\r\nSubject: s\r\n\r\nx", ['-i', 'one@example.org', 'Two <two@example.org>'])['req']; eq($q['body']['rcpt_to'], ['one@example.org', 'two@example.org']);
    $evil = $run($msg, ['-t', '-C', '/etc/passwd', '-X', '/tmp/x', '-oi', '--conf=/tmp/evil', '-Ohost=evil.example']); eq($evil['code'], 0, $evil['err']); eq($evil['req']['key'], 'goodkeygoodkeygoodkey1234');
});

test('refusals: a wrong key, an unverified sender, a Postal outage, an unreachable server and unusable input each fail with a plain reason that never contains the key', function () use ($run, $msg, $conf, $KEY, $port) {
    $r = $run($msg, ['-t', '-i'], $conf(null, 'wrongkeywrongkeywrongkey1')); eq($r['code'], 1); ok(str_contains($r['err'], 'rejected the API key') && !str_contains($r['err'], 'wrongkeywrongkeywrongkey1'), $r['err']);
    $r = $run("From: a@unverified.example\r\nTo: x@example.org\r\nSubject: s\r\n\r\nx"); eq($r['code'], 1); ok(str_contains($r['err'], 'not on a domain verified in Postal'), $r['err']);
    $r = $run("From: a@ghostinator.co\r\nTo: boom@example.test\r\nSubject: s\r\n\r\nx"); eq($r['code'], 75); ok(str_contains($r['err'], 'HTTP 500'), $r['err']);
    $r = $run($msg, ['-t'], $conf('http://127.0.0.1:9')); eq($r['code'], 75); ok(str_contains($r['err'], 'could not reach'), $r['err']);
    foreach ([["From: a@ghostinator.co\r\nSubject: s\r\n\r\nno recipients", 'no valid recipient'], ["To: x@example.org\r\nSubject: s\r\n\r\nno sender", 'no valid sender'], ['', 'no message'], ["From: a@ghostinator.co\r\nTo: not-an-address, @bad, a@\r\n\r\nx", 'no valid recipient']] as [$m, $say]) {
        $r = $run($m); eq($r['code'], 1, $say); ok(str_contains($r['err'], $say), $r['err']);
    }
    foreach ([$conf('ftp://x.example'), $conf('http://evil.example'), $conf('http://127.0.0.1.evil.example'), $conf(null, 'short'), $conf(null, "bad key with spaces 12345")] as $c) { $r = $run($msg, ['-t'], $c); eq($r['code'], 1); ok(str_contains($r['err'], 'config file'), $r['err']); }
    $r = $run($msg, ['-t'], '/nonexistent/conf'); eq($r['code'], 1);
    $many = "From: a@ghostinator.co\r\nTo: " . implode(', ', array_map(fn ($i) => "u$i@example.org", range(1, 101))) . "\r\nSubject: s\r\n\r\nx"; $r = $run($many); eq($r['code'], 1); ok(str_contains($r['err'], 'more than 100'), $r['err']);
    $r = $run("From: a@ghostinator.co\r\nTo: x@example.org\r\nSubject: s\r\n\r\n" . str_repeat('x', 26214401)); eq($r['code'], 1); ok(str_contains($r['err'], '25 MB'), $r['err']);
});

test('header tricks do not add recipients or change the sender: a newline-injected Bcc inside another header, a comment, a group', function () use ($run) {
    $r = $run("From: a@ghostinator.co\r\nTo: x@example.org\r\nSubject: Re: test\r\n Bcc: sneaky@example.org\r\n\r\nx"); eq($r['code'], 0, $r['err']); eq($r['req']['body']['rcpt_to'], ['x@example.org'], 'a folded line belongs to Subject, not a Bcc header');
    $r = $run("From: a@ghostinator.co (comment b@evil.example)\r\nTo: friends: x@example.org, (c@evil.example) y@example.org;\r\n\r\nx"); eq($r['code'], 0, $r['err']); eq([$r['req']['body']['mail_from'], $r['req']['body']['rcpt_to']], ['a@ghostinator.co', ['x@example.org', 'y@example.org']]);
});

// ---- re-addressing: a message From some other domain is sent From the allowed address, and says who it really came from
$SAFE = 'noreply@postal.example.org'; $withFrom = fn () => $conf(null, null, $SAFE);
$parts = fn (string $raw): array => explode("\r\n\r\n", str_replace("\n", "\r\n", str_replace("\r\n", "\n", $raw)), 2);

test('From re-addressing: a message from another domain goes out From the allowed address, keeps its display name, replies go to the original sender, and the body starts with who it really came from', function () use ($run, $withFrom, $SAFE, $parts) {
    $r = $run("From: Art Gallery <webmaster@art.ghostinator.co>\r\nTo: me@example.org\r\nSubject: Welcome\r\n\r\nHello there\r\nSecond line\r\n", ['-t', '-i', '-f', 'webmaster@art.ghostinator.co'], $withFrom()); eq($r['code'], 0, $r['err']);
    $q = $r['req']; eq($q['body']['mail_from'], $SAFE, 'the envelope sender is the allowed address too'); [$head, $body] = $parts($q['raw']);
    eq(preg_match_all('/^From:/mi', $head), 1, 'exactly one From header'); ok(str_contains($head, 'From: "Art Gallery" <' . $SAFE . '>'), $head);
    ok(str_contains($head, 'X-Original-From: Art Gallery <webmaster@art.ghostinator.co>') && str_contains($head, 'Reply-To: webmaster@art.ghostinator.co') && str_contains($head, 'Subject: Welcome') && str_contains($head, 'To: me@example.org'), $head);
    ok(str_starts_with($body, "Original From: Art Gallery <webmaster@art.ghostinator.co>\r\n(re-addressed to $SAFE so it is delivered and passes DMARC; update the sending system, or Postal, to stop this)\r\n\r\nHello there"), $body); ok(str_contains($body, 'Second line'));
    eq($q['body']['rcpt_to'], ['me@example.org'], 'recipients are untouched');
});

test('mail already From the allowed domain or one of its subdomains passes through untouched (no note, no extra headers); an existing Reply-To is kept; no From at all gets one', function () use ($run, $withFrom, $SAFE, $parts) {
    foreach (['noreply@postal.example.org', 'Bob <bob@mail.postal.example.org>', 'NOREPLY@POSTAL.EXAMPLE.ORG'] as $from) {
        $r = $run("From: $from\r\nTo: me@example.org\r\nSubject: s\r\n\r\nBody only\r\n", ['-t'], $withFrom()); eq($r['code'], 0, $r['err']); [$head, $body] = $parts($r['req']['raw']);
        ok(!str_contains($head, 'X-Original-From') && !str_contains($head, 'Reply-To') && str_contains($head, "From: $from") && $body === "Body only\r\n", "$from | $head | $body");
    }
    $r = $run("From: Shop <shop@other.example>\r\nReply-To: support@other.example\r\nTo: me@example.org\r\nSubject: s\r\n\r\nx", ['-t'], $withFrom()); [$head] = $parts($r['req']['raw']); eq(preg_match_all('/^Reply-To:/mi', $head), 1); ok(str_contains($head, 'Reply-To: support@other.example'), $head);
    $r = $run("To: me@example.org\r\nSubject: s\r\n\r\nno from header", ['-t', '-f', 'sender@other.example'], $withFrom()); eq($r['code'], 0, $r['err']); [$head, $body] = $parts($r['req']['raw']);
    ok(str_contains($head, 'From: "Website" <' . $SAFE . '>') && str_contains($head, 'X-Original-From: (none)') && str_contains($body, 'Original From: (none)') && $r['req']['body']['mail_from'] === $SAFE, $head);
});

test('the note goes into the readable body whatever the encoding or structure: HTML after <body>, quoted-printable, base64, nested multipart; attachments and other parts are left alone', function () use ($run, $withFrom, $SAFE, $parts) {
    $orig = 'Original From: Art <w@art.example.net>';
    $html = $run("From: Art <w@art.example.net>\r\nTo: me@example.org\r\nContent-Type: text/html; charset=UTF-8\r\n\r\n<html><body class=\"x\"><p>Hi &amp; bye</p></body></html>", ['-t'], $withFrom()); [, $b] = $parts($html['req']['raw']);
    ok(preg_match('#<body class="x"><p style="[^"]*">Original From: Art &lt;w@art.example.net&gt;<br>\(re-addressed to noreply@postal.example.org#', $b) === 1 && str_contains($b, '<p>Hi &amp; bye</p>'), $b);
    $bare = $run("From: Art <w@art.example.net>\r\nTo: me@example.org\r\nContent-Type: text/html\r\n\r\n<p>fragment</p>", ['-t'], $withFrom()); [, $b] = $parts($bare['req']['raw']); ok(str_starts_with($b, '<p style=') && str_ends_with($b, '<p>fragment</p>'), $b);
    $qp = $run("From: Art <w@art.example.net>\r\nTo: me@example.org\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\nCaf=C3=A9 =3D done\r\n", ['-t'], $withFrom()); [, $b] = $parts($qp['req']['raw']);
    $dec = quoted_printable_decode($b); ok(str_starts_with($dec, $orig) && str_contains($dec, "Caf\xC3\xA9 = done"), $dec);
    $b64 = $run("From: Art <w@art.example.net>\r\nTo: me@example.org\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode("Caf\xC3\xA9 body"), 76, "\r\n"), ['-t'], $withFrom()); [, $b] = $parts($b64['req']['raw']);
    $dec = base64_decode(str_replace(["\r", "\n"], '', $b)); ok(str_starts_with($dec, $orig) && str_ends_with($dec, "Caf\xC3\xA9 body"), $dec);
    $multi = "From: Art <w@art.example.net>\r\nTo: me@example.org\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"OUTER\"\r\n\r\nPreamble\r\n--OUTER\r\nContent-Type: multipart/alternative; boundary=\"INNER\"\r\n\r\n--INNER\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nPLAIN BODY\r\n--INNER\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode('<html><body><b>HTML BODY</b></body></html>'), 76, "\r\n") . "--INNER--\r\n--OUTER\r\nContent-Type: text/plain; name=\"notes.txt\"\r\nContent-Disposition: attachment; filename=\"notes.txt\"\r\n\r\nATTACHMENT TEXT\r\n--OUTER\r\nContent-Type: image/png\r\nContent-Transfer-Encoding: base64\r\n\r\niVBORw0KGgo=\r\n--OUTER--\r\nEpilogue\r\n";
    $m = $run($multi, ['-t'], $withFrom()); eq($m['code'], 0, $m['err']); $raw = $m['req']['raw'];
    ok(str_contains($raw, "Content-Type: text/plain; charset=UTF-8\r\n\r\nOriginal From: Art <w@art.example.net>\r\n(re-addressed") && str_contains($raw, "\r\n\r\nPLAIN BODY"), 'the plain part');
    preg_match('/Content-Transfer-Encoding: base64\r\n\r\n([A-Za-z0-9+\/=\r\n]+?)\r\n--INNER--/', $raw, $hm); $h = base64_decode(str_replace(["\r", "\n"], '', $hm[1] ?? '')); ok(preg_match('#<body><p style="[^"]*">Original From: Art &lt;w@art.example.net&gt;#', $h) === 1 && str_contains($h, '<b>HTML BODY</b>'), $h);
    ok(str_contains($raw, "\r\n\r\nATTACHMENT TEXT\r\n--OUTER") && str_contains($raw, "\r\n\r\niVBORw0KGgo=\r\n--OUTER--") && str_contains($raw, "Preamble\r\n--OUTER") && str_ends_with($raw, "Epilogue\r\n"), 'attachments, preamble and epilogue are untouched');
    eq(substr_count($raw, 'Original From:'), 1, 'readable once in the plain part (the HTML part is base64, checked above), and not in the attachment');
    foreach (['--OUTER', '--INNER', '--INNER--', '--OUTER--'] as $d) { ok(str_contains($raw, $d), "boundary $d kept"); }
});

test('the original From is made safe before it is used: odd display names, encoded names, a name that is an address, line breaks and markup cannot add headers, recipients or HTML', function () use ($run, $withFrom, $SAFE, $parts) {
    $cases = [
        ['"Evil\" <x@y>, \"z" <a@other.example>', 'other.example'],
        ['=?UTF-8?B?' . base64_encode("Gal\xC3\xA9rie d'art") . '?= <a@other.example>', 'Gal?rie'],
        ['"admin@other.example" <a@other.example>', 'other.example'],
        ['<script>alert(1)</script> <a@other.example>', 'scriptalert(1)/script'],
    ];
    foreach ($cases as [$from, $nameBit]) {
        $r = $run("From: $from\r\nTo: me@example.org\r\nContent-Type: text/html\r\n\r\n<body>x</body>", ['-t'], $withFrom()); eq($r['code'], 0, $r['err'] . " | $from"); [$head, $body] = $parts($r['req']['raw']);
        eq(preg_match_all('/^From:/mi', $head), 1, $from); ok(!preg_match('/^(Bcc|Cc|To):.*(evil|y\.)/mi', $head), $head); eq($r['req']['body']['rcpt_to'], ['me@example.org'], $from); ok(!str_contains($body, '<script>') && !preg_match('/<(img|iframe|svg)/i', $body), $body);
        preg_match('/^From: "([^"]*)" <' . preg_quote($SAFE, '/') . '>\r?$/m', $head, $m); ok(isset($m[1]) && !preg_match('/["\\<>\r\n]/', $m[1]) && mb_strlen($m[1]) <= 60, $head); ok(!preg_match('/[^\x20-\x7E\r\n]/', $head), 'only plain ASCII in the headers: ' . $head);
    }
    $long = $run("From: " . str_repeat('N', 300) . " <a@other.example>\r\nTo: me@example.org\r\n\r\nx", ['-t'], $withFrom()); [$head] = $parts($long['req']['raw']); ok(preg_match('/^From: "N{1,60}" </m', $head) === 1 && strlen($head) < 900, substr($head, 0, 200));
});

test('from= must be an address; without it nothing is rewritten', function () use ($run, $conf, $msg) {
    $r = $run($msg, ['-t'], $conf(null, null, 'not-an-address')); eq($r['code'], 1); ok(str_contains($r['err'], 'from= is not an e-mail address'), $r['err']);
    $r = $run("From: Art <w@other.example>\r\nTo: me@example.org\r\nSubject: s\r\n\r\nbody", ['-t'], $conf()); eq($r['code'], 0, $r['err']); [$h, $b] = explode("\r\n\r\n", $r['req']['raw'], 2); ok(str_contains($h, 'From: Art <w@other.example>') && !str_contains($h, 'X-Original') && $b === 'body');
});

// ---- system mail: recipients on our own domain (or with no real domain) go to one person, and the body says who it was meant for
$confKv = function (array $kv) use ($tmp, $port, $KEY): string { $f = "$tmp/conf-" . bin2hex(random_bytes(3)); $lines = ["url=http://127.0.0.1:$port", "key=$KEY"]; foreach ($kv as $k => $v) { $lines[] = "$k=$v"; } file_put_contents($f, implode("\n", $lines) . "\n"); return $f; };
$sysConf = fn (array $more = []) => $confKv($more + ['from' => 'noreply@postal.example.org', 'to' => 'boss@elsewhere.example', 'redirect_domains' => 'ours.example']);

test('system recipients (our own domain and its subdomains, addresses with no real domain) are replaced by the one address, once, and the body names who they were meant for; everyone else still gets their mail', function () use ($run, $sysConf, $parts) {
    $msg = "From: noreply@postal.example.org\r\nTo: webmaster@art.ours.example, Real Person <real@customer.example>\r\nCc: root@localhost, www-data@host.localdomain, ADMIN@OURS.EXAMPLE\r\nSubject: Nightly\r\n\r\nBody text\r\n";
    $r = $run($msg, ['-t'], $sysConf()); eq($r['code'], 0, $r['err']); $q = $r['req']; eq($q['body']['rcpt_to'], ['real@customer.example', 'boss@elsewhere.example'], 'the real person keeps their mail; the system addresses become one'); [$head, $body] = $parts($q['raw']);
    ok(str_contains($head, 'X-Original-To: webmaster@art.ours.example, root@localhost, www-data@host.localdomain, ADMIN@OURS.EXAMPLE'), $head);
    ok(str_starts_with($body, "Original recipients: webmaster@art.ours.example, root@localhost, www-data@host.localdomain, ADMIN@OURS.EXAMPLE\r\n(redirected to boss@elsewhere.example because it is system mail; this server cannot deliver to that address)\r\n\r\nBody text"), $body);
    ok(!str_contains($head, 'Original From') && str_contains($head, 'From: noreply@postal.example.org'), 'From was already fine: untouched');
    $one = $run("From: noreply@postal.example.org\r\nTo: webmaster@ours.example\r\nSubject: s\r\n\r\nx", ['-t'], $sysConf()); eq($one['req']['body']['rcpt_to'], ['boss@elsewhere.example']); ok(str_contains($one['req']['raw'], 'Original recipient: webmaster@ours.example'), 'singular for one address');
});

test('nothing moves when there is nothing to move: the target is already a recipient, or all recipients are outside; a lookalike domain is not "ours"; without to= nothing changes', function () use ($run, $sysConf, $confKv, $parts) {
    $same = $run("From: noreply@postal.example.org\r\nTo: boss@elsewhere.example, webmaster@ours.example\r\nSubject: s\r\n\r\nx", ['-t'], $sysConf()); eq($same['req']['body']['rcpt_to'], ['boss@elsewhere.example'], 'one copy only, even when the target was already there'); ok(str_contains($same['req']['raw'], 'Original recipient: webmaster@ours.example'));
    $none = $run("From: noreply@postal.example.org\r\nTo: a@customer.example, b@notours.example, c@ours.example.evil.example\r\nSubject: s\r\n\r\nplain", ['-t'], $sysConf()); eq($none['req']['body']['rcpt_to'], ['a@customer.example', 'b@notours.example', 'c@ours.example.evil.example']); [$h, $b] = $parts($none['req']['raw']); ok(!str_contains($h, 'X-Original-To') && $b === 'plain', "$h | $b");
    $own = $run("From: noreply@postal.example.org\r\nTo: boss@elsewhere.example\r\nSubject: s\r\n\r\nplain", ['-t'], $sysConf()); [$h, $b] = $parts($own['req']['raw']); eq($b, 'plain', 'a message to the target itself gets no note');
    $off = $run("From: noreply@postal.example.org\r\nTo: webmaster@ours.example\r\nSubject: s\r\n\r\nplain", ['-t'], $confKv(['from' => 'noreply@postal.example.org'])); eq($off['req']['body']['rcpt_to'], ['webmaster@ours.example']);
    $bad = $run("From: a@postal.example.org\r\nTo: x@ours.example\r\n\r\nx", ['-t'], $confKv(['to' => 'not-an-address'])); eq($bad['code'], 1); ok(str_contains($bad['err'], 'to= is not an e-mail address'), $bad['err']);
});

test('redirect=all sends every message to the one address, whoever it was for', function () use ($run, $sysConf, $parts) {
    $r = $run("From: noreply@postal.example.org\r\nTo: a@customer.example, b@other.example\r\nBcc: c@third.example\r\nSubject: s\r\n\r\nbody", ['-t'], $sysConf(['redirect' => 'all'])); eq($r['req']['body']['rcpt_to'], ['boss@elsewhere.example']);
    [, $b] = $parts($r['req']['raw']); ok(str_starts_with($b, 'Original recipients: a@customer.example, b@other.example, c@third.example'), $b);
});

test('a message that needs both rewrites gets ONE note (in the text part and the HTML part) saying who it was from and who it was for; the other parts are untouched', function () use ($run, $sysConf, $parts) {
    $multi = "From: Art <webmaster@art.other.example>\r\nTo: webmaster@ours.example\r\nMIME-Version: 1.0\r\nContent-Type: multipart/alternative; boundary=\"B\"\r\n\r\n--B\r\nContent-Type: text/plain\r\n\r\nPLAIN\r\n--B\r\nContent-Type: text/html\r\n\r\n<html><body>HTML</body></html>\r\n--B--\r\n";
    $r = $run($multi, ['-t'], $sysConf()); eq($r['code'], 0, $r['err']); $raw = $r['req']['raw']; eq($r['req']['body']['rcpt_to'], ['boss@elsewhere.example']); eq($r['req']['body']['mail_from'], 'noreply@postal.example.org');
    ok(str_contains($raw, "Content-Type: text/plain\r\n\r\nOriginal From: Art <webmaster@art.other.example>\r\n(re-addressed to noreply@postal.example.org so it is delivered and passes DMARC; update the sending system, or Postal, to stop this)\r\nOriginal recipient: webmaster@ours.example\r\n(redirected to boss@elsewhere.example because it is system mail; this server cannot deliver to that address)\r\n\r\nPLAIN"), $raw);
    ok(preg_match('#<body><p style="[^"]*">Original From: Art &lt;webmaster@art.other.example&gt;<br>\(re-addressed[^<]*<br>Original recipient: webmaster@ours.example<br>\(redirected to boss@elsewhere.example[^<]*</p>HTML</body>#', $raw) === 1, $raw);
    eq(substr_count($raw, 'Original recipient:'), 2, 'once in each readable part, nowhere else'); ok(str_contains($raw, 'X-Original-From:') && str_contains($raw, 'X-Original-To: webmaster@ours.example'));
});

test('display names with backslashes, quotes and angle brackets are cleaned (no PHP warnings, one From header); an empty or odd From is handled', function () use ($run, $withFrom, $SAFE, $parts) {
    $cases = [
        ['"Back\\\\slash \\"quoted\\" Name" <a@other.example>', 'Backslash quoted Name'],
        ['Plain Name <a@other.example>', 'Plain Name'],
        ['"Semi;colon, Comma" <a@other.example>', 'Semi;colon, Comma'],
        ['a@other.example', 'other.example'],
        ['"<b>Bold</b>" <a@other.example>', 'bBold/b'],
    ];
    foreach ($cases as [$from, $want]) {
        $r = $run("From: $from\r\nTo: me@example.org\r\nSubject: s\r\n\r\nx", ['-t'], $withFrom()); eq($r['code'], 0, $r['err'] . " | $from"); [$head] = $parts($r['req']['raw']);
        eq(preg_match_all('/^From:/mi', $head), 1, $from); ok(str_contains($head, 'From: "' . $want . '" <' . $SAFE . '>'), "$from -> " . $head);
    }
});

test('debug mode (set by hand, never by a mail() caller) says what was sent and the id Postal gave it; normal runs stay silent', function () use ($run, $msg) {
    $r = $run($msg, ['-t'], null, ['POSTAL_SENDMAIL_DEBUG' => '1']); eq($r['code'], 0); ok(str_contains($r['err'], 'accepted. mail_from=noreply@ghostinator.co rcpt_to=brandon@ghostinator.co,john@example.org,'), $r['err']);
    $q = $run($msg); eq([$q['code'], $q['err']], [0, ''], 'silent without the variable');
});
