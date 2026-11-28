<?php
// deploy/postal-sendmail: a sendmail replacement that delivers through Postal's HTTP API. Tested against a stub that behaves like Postal's /api/v1/send/raw.
$root = dirname(__DIR__, 2); $script = "$root/deploy/postal-sendmail"; $tmp = sys_get_temp_dir() . '/pms-' . bin2hex(random_bytes(4)); mkdir($tmp);
$log = "$tmp/requests.log"; $port = random_int(20000, 40000);
$stub = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", "$root/tests/fixtures/postal-stub.php"], [0 => ['pipe', 'r'], 1 => ['file', "$tmp/stub.out", 'w'], 2 => ['file', "$tmp/stub.err", 'w']], $pipes, $root, ['POSTAL_STUB_LOG' => $log, 'PATH' => (string)getenv('PATH')]);
for ($i = 0; $i < 50; $i++) { if (@fsockopen('127.0.0.1', $port, $e, $s, 0.2)) { break; } usleep(100000); }
register_shutdown_function(function () use ($stub, $tmp) { proc_terminate($stub); foreach (glob("$tmp/*") ?: [] as $f) { @unlink($f); } @rmdir($tmp); });
$KEY = 'goodkeygoodkeygoodkey1234';
$conf = function (?string $url = null, ?string $key = null) use ($tmp, $port, $KEY): string { $f = "$tmp/conf-" . bin2hex(random_bytes(3)); file_put_contents($f, "url=" . ($url ?? "http://127.0.0.1:$port") . "\nkey=" . ($key ?? $KEY) . "\n"); return $f; };
/** @return array{code:int,err:string,req:?array} */
$run = function (string $message, array $args = ['-t', '-i'], ?string $confFile = null) use ($script, $conf, $log, $tmp): array {
    @unlink($log); $p = proc_open(array_merge([PHP_BINARY, $script], $args), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $tmp, ['POSTAL_SENDMAIL_CONF' => $confFile ?? $conf(), 'PATH' => (string)getenv('PATH')]);
    fwrite($pipes[0], $message); fclose($pipes[0]); stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]); $code = proc_close($p);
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
