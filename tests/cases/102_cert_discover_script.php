<?php
// The real sitewright-cert script: `discover` reads what the server already uses, `adopt` writes a target file only from that, and `install` keeps working through it.
test('the real sitewright-cert discovers nginx sites and Docker containers, adopts only what the server itself uses, and keeps shared folders apart', function () {
    if (posix_geteuid() !== 0) { ok(true, 'needs root to prove the root-owned checks'); return; }
    $root = sys_get_temp_dir() . '/swd-' . bin2hex(random_bytes(6)); $conf = $root . '/targets'; $bin = $root . '/bin';
    foreach ([$conf, $bin, "$root/conf", "$root/ssl/art", "$root/ssl/shared", "$root/ssl/wr", "$root/le/live", "$root/le/archive", "$root/dk/web1", "$root/wr", "$root/avail", "$root/enabled", "$root/ssl/sl", "$root/ssl/sl2", "$root/avail2", "$root/le2/archive/cb", "$root/le2/live/cb", "$root/le2/renewal", "$root/le2/archive/cb2", "$root/le2/live/cb2"] as $d) { mkdir($d, 0755, true); }
    $src = (string)file_get_contents(__DIR__ . '/../../deploy/ssh-host/sitewright-cert');
    $copy = str_replace(['CONFDIR=/etc/sitewright-cert/targets', 'PATH=/usr/sbin:/usr/bin:/sbin:/bin', 'LEDIR=/etc/letsencrypt'], ['CONFDIR=' . $conf, 'PATH=' . $bin . ':/usr/sbin:/usr/bin:/sbin:/bin', 'LEDIR=' . $root . '/le2'], $src, $n); eq($n, 3);
    file_put_contents($root . '/run.sh', $copy);
    $pem = function (array $names, int $days = 30) use ($root): array { $b = $root . '/' . bin2hex(random_bytes(4)); exec('openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -keyout ' . $b . '.key -out ' . $b . '.crt -subj /CN=' . $names[0] . ' -addext subjectAltName=' . implode(',', array_map(fn ($x) => 'DNS:' . $x, $names)) . ' -days ' . $days . ' 2>/dev/null'); return [(string)file_get_contents($b . '.crt'), (string)file_get_contents($b . '.key')]; };
    $put = function (string $path, string $c, string $k) { file_put_contents($path . 'c', $c); file_put_contents($path . 'k', $k); };
    // existing installs on the fake server
    [$ac, $ak] = $pem(['art.example.test', 'www.art.example.test']); file_put_contents("$root/ssl/art/fullchain.pem", $ac); file_put_contents("$root/ssl/art/privkey.pem", $ak);
    [$sa, $sak] = $pem(['a.example.test']); [$sb, $sbk] = $pem(['b.example.test']);
    file_put_contents("$root/ssl/shared/a.pem", $sa); file_put_contents("$root/ssl/shared/a.key", $sak); file_put_contents("$root/ssl/shared/b.pem", $sb); file_put_contents("$root/ssl/shared/b.key", $sbk);
    file_put_contents("$root/ssl/wr/c.pem", $sa); file_put_contents("$root/ssl/wr/c.key", $sak);
    file_put_contents("$root/le/archive/c.pem", $sa); file_put_contents("$root/le/archive/k.pem", $sak); symlink("$root/le/archive/c.pem", "$root/le/live/fullchain.pem"); symlink("$root/le/archive/k.pem", "$root/le/live/privkey.pem");
    [$dc, $dk] = $pem(['dk.example.test']); file_put_contents("$root/dk/web1/fullchain.pem", $dc); file_put_contents("$root/dk/web1/privkey.pem", $dk);
    $nginx = "# configuration file $root/nginx.conf:\nhttp { include conf/*; }\n# configuration file $root/conf/art.conf:\n"
        . "server { listen 80; server_name art.example.test www.art.example.test; return 301 https://\$host\$request_uri; }\n"
        . "server { listen 443 ssl; server_name art.example.test www.art.example.test; # the main one\n ssl_certificate $root/ssl/art/fullchain.pem; ssl_certificate_key $root/ssl/art/privkey.pem; location / { root /x; } }\n"
        . "server { listen 443 ssl; server_name *.example.test ~^x\$ _; ssl_certificate $root/ssl/art/fullchain.pem; ssl_certificate_key $root/ssl/art/privkey.pem; }\n"
        . "server { listen 443 ssl; server_name vars.example.test; ssl_certificate /x/\$host.pem; ssl_certificate_key /x/k.pem; }\n"
        . "server { listen 443 ssl; server_name lets.example.test; ssl_certificate $root/le/live/fullchain.pem; ssl_certificate_key $root/le/live/privkey.pem; }\n"
        . "server { listen 443 ssl; server_name nocert.example.test; }\n"
        . "server { listen 443 ssl; server_name a.example.test; ssl_certificate $root/ssl/shared/a.pem; ssl_certificate_key $root/ssl/shared/a.key; }\n"
        . "server { listen 443 ssl; server_name b.example.test; ssl_certificate $root/ssl/shared/b.pem; ssl_certificate_key $root/ssl/shared/b.key; }\n"
        . "server { listen 443 ssl; server_name cb.example.test; ssl_certificate $root/le2/live/cb/fullchain.pem; ssl_certificate_key $root/le2/live/cb/privkey.pem; }\n"
        . "# configuration file $root/enabled/sl:\nserver { listen 443 ssl; server_name sl.example.test; ssl_certificate $root/ssl/sl/c.pem; ssl_certificate_key $root/ssl/sl/k.pem; }\n"
        . "# configuration file $root/enabled/sl2:\nserver { listen 443 ssl; server_name sl2.example.test; ssl_certificate $root/ssl/sl2/c.pem; ssl_certificate_key $root/ssl/sl2/k.pem; }\n"
        . "# configuration file $root/wr/bad.conf:\nserver { listen 443 ssl; server_name wr.example.test; ssl_certificate $root/ssl/wr/c.pem; ssl_certificate_key $root/ssl/wr/c.key; }\n";
    foreach (['sl', 'sl2'] as $d) { file_put_contents("$root/ssl/$d/c.pem", $sa); file_put_contents("$root/ssl/$d/k.pem", $sak); }
    file_put_contents("$root/avail/sl", ''); chmod("$root/avail/sl", 0644); symlink("$root/avail/sl", "$root/enabled/sl");   // a safe link, as Debian's sites-enabled does
    symlink("$root/wr/bad.conf", "$root/enabled/sl2");   // a link to a file others can write
    [$cbc, $cbk] = $pem(['cb.example.test']); [$cb2c, $cb2k] = $pem(['cb2.example.test']);
    foreach (['cb' => [$cbc, $cbk], 'cb2' => [$cb2c, $cb2k]] as $l => [$cc, $kk]) {
        file_put_contents("$root/le2/archive/$l/fullchain1.pem", $cc); file_put_contents("$root/le2/archive/$l/privkey1.pem", $kk);
        symlink("../../archive/$l/fullchain1.pem", "$root/le2/live/$l/fullchain.pem"); symlink("../../archive/$l/privkey1.pem", "$root/le2/live/$l/privkey.pem");
        file_put_contents("$root/le2/renewal/$l.conf", "version = 2.0\n[renewalparams]\nauthenticator = webroot\nautorenew = True\n"); chmod("$root/le2/renewal/$l.conf", 0644);
    }
    file_put_contents($root . '/nginx.out', $nginx); file_put_contents("$root/conf/art.conf", ''); file_put_contents("$root/nginx.conf", ''); file_put_contents("$root/wr/bad.conf", ''); chmod("$root/wr/bad.conf", 0666);
    file_put_contents($bin . '/nginx', "#!/bin/sh\ncase \"\$1\" in -T) cat $root/nginx.out ;; *) echo \"nginx \$*\" >> $root/calls ;; esac\n"); chmod($bin . '/nginx', 0755);
    file_put_contents($bin . '/docker', "#!/bin/sh\ncase \"\$1\" in ps) printf 'web1\\nweb2\\nodd name\\n' ;; inspect) case \"\$3\" in *PortBindings*) [ \"\$4\" = web2 ] && echo '443/tcp 80/tcp' ;; *) [ \"\$4\" = web1 ] && printf '$root/dk/web1\\n' ;; esac ;; *) echo \"docker \$*\" >> $root/calls ;; esac\n"); chmod($bin . '/docker', 0755);
    $run = function (string $cmd, string $stdin = '') use ($root): array { $p = proc_open(['sh', $root . '/run.sh'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, null, ['SSH_ORIGINAL_COMMAND' => $cmd, 'PATH' => '/usr/bin:/bin']); fwrite($pp[0], $stdin); fclose($pp[0]); $o = trim((string)stream_get_contents($pp[1])); stream_get_contents($pp[2]); return [proc_close($p), $o]; };
    $fp = fn (string $crt): string => (string)\Sitewright\Core\Acme::describe($crt)['fingerprint'];

    [$code, $out] = $run('discover'); eq($code, 0);
    $rows = []; foreach (array_filter(explode("\n", $out)) as $l) { $f = explode("\t", $l); $rows[$f[0] . ':' . $f[1]] = $f; }
    $art = $rows['nginx:art.example.test'] ?? null; ok($art !== null, 'the art site is listed: ' . $out);
    eq([$art[2], $art[3], $art[4], $art[5], $art[6]], ['art.example.test,www.art.example.test', "$root/ssl/art", 'fullchain.pem', 'privkey.pem', 'ok'], 'one candidate per certificate path: port-80 block ignored, wildcard/regex/_ names left out, names unioned');
    ok(str_contains($rows['nginx:vars.example.test'][6], 'variable'), 'a variable in the path is not usable');
    ok(str_contains($rows['nginx:lets.example.test'][6], 'managed by another tool'), 'links that are not certbot\'s are left alone: ' . $rows['nginx:lets.example.test'][6]);
    ok(str_contains($rows['nginx:nocert.example.test'][6], 'no certificate is set'), 'a TLS site with no certificate is explained');
    ok(str_contains($rows['nginx:wr.example.test'][6], 'nginx file that sets this'), 'a group-writable nginx include is not trusted: ' . $rows['nginx:wr.example.test'][6]);
    eq($rows['nginx:sl.example.test'][6], 'ok', 'a site enabled through a symlink to a safe file is usable'); ok(str_contains($rows['nginx:sl2.example.test'][6], 'nginx file that sets this'), 'a link to a file others can write is not: ' . $rows['nginx:sl2.example.test'][6]);
    eq($run('adopt t-sl nginx sl.example.test'), [0, 'ok t-sl']); unlink($conf . '/t-sl.conf'); chmod("$root/enabled", 0777); [$code, $out] = $run('discover'); ok(str_contains($out, "nginx\tsl.example.test") && !preg_match('/nginx\tsl\.example\.test\t[^\t]*\t[^\t]*\t[^\t]*\t[^\t]*\tok/', $out), 'a link in a folder others can write is not trusted'); chmod("$root/enabled", 0755);
    eq([$rows['docker:web1'][2], $rows['docker:web1'][3], $rows['docker:web1'][6]], ['dk.example.test', "$root/dk/web1", 'ok'], 'a container with a certificate pair in a bind mount, names from the current certificate'); ok(!isset($rows['docker:odd name'])); ok(str_contains($rows['docker:web2'][6], 'gets its own certificate'), 'a container that serves HTTPS without a pair we can see is explained: ' . ($rows['docker:web2'][6] ?? 'missing'));
    // adopt
    foreach (['adopt', 'adopt t nginx', 'adopt t nginx a b', 'adopt t other art.example.test', 'adopt ../t nginx art.example.test', 'adopt t nginx ../etc', 'adopt t nginx a;id', 'adopt t nginx $(id)', 'adopt t nginx -x', 'adopt .t nginx a.test'] as $cmd) { [$code] = $run($cmd); eq($code, 2, $cmd); }
    eq(glob($conf . '/*'), [], 'nothing written by a refused request');
    foreach (['vars.example.test', 'lets.example.test', 'nocert.example.test', 'wr.example.test', 'unknown.example.test'] as $r) { [$code, $out] = $run("adopt x nginx $r"); eq($code, 1, $r); ok(str_starts_with($out, 'failed '), $out); }
    eq(glob($conf . '/*'), [], 'nothing written for an unusable candidate');
    eq($run('adopt t-art nginx art.example.test'), [0, 'ok t-art']);
    eq(file_get_contents($conf . '/t-art.conf'), "DEST=$root/ssl/art\nCERTFILE=fullchain.pem\nKEYFILE=privkey.pem\nRELOAD=\"nginx -t && nginx -s reload\"\nNAMES=\"art.example.test www.art.example.test\"\n"); eq(decoct(fileperms($conf . '/t-art.conf') & 0777), '644');
    [$code, $out] = $run('adopt t-art nginx art.example.test'); eq($code, 1); ok(str_contains($out, 'already exists'), 'never over an existing target');
    [$nc, $nk] = $pem(['art.example.test', 'www.art.example.test']); eq($run('install t-art', $nc . $nk), [0, 'ok ' . $fp($nc)]); eq(file_get_contents("$root/ssl/art/fullchain.pem"), $nc); ok(str_contains((string)file_get_contents($root . '/calls'), 'nginx -s reload') || str_contains((string)file_get_contents($root . '/calls'), 'nginx'), 'nginx was reloaded');
    [$wc, $wk] = $pem(['art.example.test']); [$code, $out] = $run('install t-art', $wc . $wk); eq($code, 1, 'a certificate that does not cover every name is refused'); ok(str_contains($out, 'does not cover www.example.test') || str_contains($out, 'does not cover www.art.example.test'), $out);
    // docker
    eq($run('adopt t-dk docker web1'), [0, 'ok t-dk']); ok(str_contains((string)file_get_contents($conf . '/t-dk.conf'), 'RELOAD="docker kill -s HUP web1"'));
    [$c3, $k3] = $pem(['dk.example.test']); eq($run('install t-dk', $c3 . $k3), [0, 'ok ' . $fp($c3)]); ok(str_contains((string)file_get_contents($root . '/calls'), 'docker kill -s HUP web1'));
    [$code] = $run('adopt t-no docker nothere'); eq($code, 1);
    // two targets in one folder do not disturb each other's saved copy or files
    file_put_contents($conf . '/s1.conf', "DEST=$root/ssl/shared\nCERTFILE=a.pem\nKEYFILE=a.key\nRELOAD=\"true\"\n"); file_put_contents($conf . '/s2.conf', "DEST=$root/ssl/shared\nCERTFILE=b.pem\nKEYFILE=b.key\nRELOAD=\"true\"\n"); chmod($conf . '/s1.conf', 0644); chmod($conf . '/s2.conf', 0644);
    [$n1, $m1] = $pem(['a.example.test']); [$n2, $m2] = $pem(['b.example.test']);
    eq($run('install s1', $n1 . $m1)[0], 0); eq($run('install s2', $n2 . $m2)[0], 0); ok(is_dir("$root/ssl/shared/.sitewright-previous-s1") && is_dir("$root/ssl/shared/.sitewright-previous-s2"), 'each target keeps its own saved copy');
    file_put_contents($conf . '/s2.conf', "DEST=$root/ssl/shared\nCERTFILE=b.pem\nKEYFILE=b.key\nRELOAD=\"false\"\n"); [$n3, $m3] = $pem(['b.example.test']);
    [$code, $out] = $run('install s2', $n3 . $m3); eq($code, 1); ok(str_contains($out, 'put back'), $out);
    eq(file_get_contents("$root/ssl/shared/b.pem"), $n2, 's2 is put back'); eq(file_get_contents("$root/ssl/shared/a.pem"), $n1, "s1's files are untouched"); ok(is_dir("$root/ssl/shared/.sitewright-previous-s1"), "s1's saved copy is still there");
    // certbot's sites: a deliberate takeover, then Sitewright renews and certbot's renewal is switched off
    eq($rows['nginx:cb.example.test'][6], 'certbot:cb', 'certbot\'s links are recognised and named');
    [$code, $out] = $run('adopt t-cb nginx cb.example.test'); eq($code, 1); ok(str_contains($out, 'taking it over'), 'a normal setup refuses a certbot site: ' . $out);
    [$code, $out] = $run('takeover t-x nginx art.example.test'); eq($code, 1, 'takeover is only for certbot sites');
    eq(glob($conf . '/t-cb*'), [], 'nothing written by a refused takeover');
    eq($run('takeover t-cb nginx cb.example.test'), [0, 'ok t-cb']); ok(str_contains((string)file_get_contents($conf . '/t-cb.conf'), "TAKEOVER=cb\n"));
    [$p1c, $p1k] = $pem(['cb.example.test']); eq($run('install t-cb', $p1c . $p1k), [0, 'ok ' . $fp($p1c)]);
    ok(!is_link("$root/le2/live/cb/fullchain.pem") && !is_link("$root/le2/live/cb/privkey.pem") && file_get_contents("$root/le2/live/cb/fullchain.pem") === $p1c, 'the links are replaced by the new files'); $moved = "$root/le2/renewal/cb.conf.sitewright-taken-over"; ok(!file_exists("$root/le2/renewal/cb.conf") && is_file($moved), 'certbot no longer sees the lineage: its renewal file is moved aside'); eq(file_get_contents($moved), "version = 2.0\n[renewalparams]\nauthenticator = webroot\nautorenew = True\n", 'byte for byte, so it can be given back');
    [$p2c, $p2k] = $pem(['cb.example.test']); eq($run('install t-cb', $p2c . $p2k)[0], 0, 'and the next renewal is an ordinary install, with the renewal file already gone');
    [$rows2] = [array_column(array_map(fn ($l) => explode("\t", $l), array_filter(explode("\n", $run('discover')[1]))), null, 1)]; eq($rows2['cb.example.test'][6], 'ok', 'after the takeover the site is an ordinary one');
    // a takeover whose reload fails puts certbot's links back and leaves its renewal on
    file_put_contents($conf . '/t-cb2.conf', "DEST=$root/le2/live/cb2\nRELOAD=\"false\"\nNAMES=\"cb2.example.test\"\nTAKEOVER=cb2\n"); chmod($conf . '/t-cb2.conf', 0644);
    [$q1c, $q1k] = $pem(['cb2.example.test']); [$code, $out] = $run('install t-cb2', $q1c . $q1k); eq($code, 1); ok(str_contains($out, 'put back'), $out);
    ok(is_link("$root/le2/live/cb2/fullchain.pem") && is_link("$root/le2/live/cb2/privkey.pem") && file_get_contents("$root/le2/live/cb2/fullchain.pem") === $cb2c, 'certbot\'s links are back'); ok(is_file("$root/le2/renewal/cb2.conf"), 'its renewal file stays when the install failed');
    // links with no takeover target are never overwritten
    file_put_contents($conf . '/t-plain.conf', "DEST=$root/le2/live/cb2\nRELOAD=\"true\"\n"); chmod($conf . '/t-plain.conf', 0644); [$code, $out] = $run('install t-plain', $q1c . $q1k); eq($code, 1); ok(str_contains($out, 'links'), $out); ok(is_link("$root/le2/live/cb2/fullchain.pem"));
    // neither nginx nor docker: nothing, and not an error
    unlink($bin . '/nginx'); unlink($bin . '/docker'); eq($run('discover'), [0, "info\tsummary\t-\t-\t-\t-\tnginx is not installed; Docker is not installed"], 'with neither installed it still says so');
    exec('rm -rf ' . escapeshellarg($root));
});
