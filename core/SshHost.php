<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * A server of your own, read over SSH through Tailscale only (a hosting account of kind "ssh"). Sitewright has no shell there: the key's authorized_keys line forces the wrapper
 * deploy/ssh-host/sitewright-ro, which answers two words, facts and containers, and nothing else. Read only.
 * Only an address in Tailscale's ranges is accepted (an IP literal, never a name); the host key is pinned after the owner compares its fingerprint; the private key is kept encrypted,
 * written to a private temporary folder for the length of one call, and removed.
 */
final class SshHost
{
    public const WORDS = ['facts', 'containers'];
    public const CHECKS = ['services', 'web', 'sites', 'php', 'db', 'ports'];
    /** The one user the certificate key logs in as: it runs sudo for exactly one script (deploy/ssh-host/sitewright-cert), not the read-only user. */
    public const CERT_USER = 'sitewright-cert';
    public const CERT_TARGET = '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,60}$/D';
    private const USER = '/^[a-z_][a-z0-9_-]{0,31}$/D';
    /** Replaces the process runner in tests: fn(array $argv, ?string $stdin, int $timeout): array{code:int,out:string,err:string} @var ?callable */
    public static $exec = null;

    /** Tailscale's own addresses: 100.64.0.0/10 and fd7a:115c:a1e0::/48. */
    public static function tailnet(string $ip): bool
    {
        $b = @inet_pton($ip); if ($b === false) { return false; }
        if (strlen($b) === 4) { $n = ip2long($ip); return $n !== false && ($n & 0xFFC00000) === 0x64400000; }
        return substr($b, 0, 6) === hex2bin('fd7a115ca1e0');
    }

    /** @return array{code:int,out:string,err:string} */
    private static function run(array $argv, ?string $stdin = null, int $timeout = 20): array
    {
        if (self::$exec !== null) { return (self::$exec)($argv, $stdin, $timeout); }
        $p = proc_open($argv, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['PATH' => '/usr/bin:/bin', 'HOME' => sys_get_temp_dir()]);
        if (!is_resource($p)) { throw new JobFailedException('Could not start ssh on this server.', 500); }
        if ($stdin !== null) { fwrite($pipes[0], $stdin); } fclose($pipes[0]); stream_set_blocking($pipes[1], false); stream_set_blocking($pipes[2], false);
        $out = $err = ''; $end = time() + $timeout; $code = -1;
        while (time() < $end) {
            $out .= (string)fread($pipes[1], 65536); $err .= (string)fread($pipes[2], 8192); $st = proc_get_status($p);
            if (!$st['running']) { $code = (int)$st['exitcode']; $out .= (string)stream_get_contents($pipes[1]); $err .= (string)stream_get_contents($pipes[2]); break; }   // only the first look after exit has the real code (PHP before 8.3)
            if (strlen($out) > 262144) { proc_terminate($p, 9); $code = 125; break; } usleep(50000);
        }
        $st = proc_get_status($p); if ($st['running']) { proc_terminate($p, 9); $code = 124; }
        foreach ($pipes as $x) { if (is_resource($x)) { fclose($x); } } proc_close($p);
        return ['code' => $code, 'out' => substr($out, 0, 262144), 'err' => mb_substr($err, 0, 400)];
    }

    /** @template T @param callable(string):T $f runs with a private temporary folder that is removed after */
    private static function tmp(callable $f): mixed
    {
        $d = sys_get_temp_dir() . '/sw-ssh-' . bin2hex(random_bytes(8)); if (!mkdir($d, 0700)) { throw new JobFailedException('Could not make a private folder for the key.', 500); }
        try { return $f($d); } finally { foreach (glob($d . '/*') ?: [] as $x) { @unlink($x); } @rmdir($d); }
    }

    /** Makes the account and its key. Returns the line to paste into the server's authorized_keys. @return array<string,mixed> */
    public static function create(string $name, string $ip, int $port, string $user, array $actor): array
    {
        $ip = trim($ip); $user = trim($user); $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) { throw new JobFailedException('Give the server a name (up to 100 characters).', 400); }
        if (!self::tailnet($ip)) { throw new JobFailedException('Use the server\'s Tailscale address (100.64.0.0 to 100.127.255.255, or an fd7a:115c:a1e0:: address). Nothing is reached over the public internet.', 400); }
        if ($port < 1 || $port > 65535 || preg_match(self::USER, $user) !== 1) { throw new JobFailedException('The port or the user name is not valid.', 400); }
        $db = Database::getInstance();
        if ($db->fetchOne('SELECT id FROM `' . $db->t('hosting_accounts') . '` WHERE host = :h AND username = :u', ['h' => $ip, 'u' => $user])) { throw new JobFailedException('That server and user are already added.', 409); }
        [$priv, $pub] = self::newKey();
        $line = self::line($pub);   // refuses unless this server's own Tailscale address is known: a key line without from= would work from anywhere
        $id = (int)$db->insert('hosting_accounts', ['name' => $name, 'kind' => 'ssh', 'host' => $ip, 'port' => $port, 'username' => $user, 'secret_enc' => '', 'ssh_pub' => $line]);
        $db->update('hosting_accounts', ['secret_enc' => Crypto::encrypt($priv, 'hosting:' . $id)], ['id' => $id]);
        Audit::log('hosting_add', isset($actor['id']) ? (int)$actor['id'] : null, (string)($actor['username'] ?? ''), $name . ' (ssh ' . $user . '@' . $ip . ')');
        return ['id' => $id, 'authorized_keys' => $line];
    }

    /** The line for authorized_keys: no shell, no forwarding, only the wrapper, only from this Sitewright server (its Tailscale address, when this server knows it). */
    public static function line(string $pub, string $command = '/usr/local/bin/sitewright-ro'): string
    {
        $r = self::run(['tailscale', 'ip', '-4'], null, 5); $from = $r['code'] === 0 ? trim(strtok($r['out'], "\n") ?: '') : '';
        if (!self::tailnet($from) || preg_match('/^ssh-ed25519 [A-Za-z0-9+\/=]+ sitewright$/D', $pub) !== 1) { throw new JobFailedException('This Sitewright server could not say its own Tailscale address (is tailscale installed and running here?), and a key line without it would work from anywhere. Nothing was added.', 500); }
        return 'restrict,from="' . $from . '",command="' . $command . '" ' . $pub;
    }

    /** @return array<string,mixed> */
    private static function account(int $id): array
    {
        $db = Database::getInstance(); $a = $db->fetchOne('SELECT id, name, host, port, username, ssh_pub, ssh_hostkey FROM `' . $db->t('hosting_accounts') . "` WHERE id = :i AND kind = 'ssh'", ['i' => $id]);
        return $a ?? throw new JobFailedException('That is not an SSH server account.', 404);
    }

    /** What the server's host key is (not stored): the owner compares the fingerprint with `ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub` on the server. @return array{fingerprint:string,pinned:bool} */
    public static function scan(int $id): array
    {
        $a = self::account($id); [$line, $fp] = self::hostKey($a);
        return ['fingerprint' => $fp, 'pinned' => (string)$a['ssh_hostkey'] === $line];
    }

    /** @return array{0:string,1:string} the known_hosts line and its fingerprint */
    private static function hostKey(array $a): array
    {
        if (!self::tailnet((string)$a['host'])) { throw new JobFailedException('This address is not a Tailscale address.', 400); }
        $r = self::run(['ssh-keyscan', '-T', '8', '-t', 'ed25519', '-p', (string)(int)$a['port'], (string)$a['host']]); $line = '';
        foreach (explode("\n", $r['out']) as $l) { if (preg_match('/^(\S+) ssh-ed25519 [A-Za-z0-9+\/=]+$/D', trim($l)) === 1) { $line = trim($l); break; } }
        if ($line === '') {
            $why = stripos($r['err'], 'refused') !== false ? 'The connection was refused: either sshd is not listening on that port, or Sitewright\'s own firewall does not allow this address yet (see docs/STAGING_VM.md).' : 'The server gave no host key. Is it on Tailscale and is sshd listening on that port?';
            throw new JobFailedException($why, 502);
        }
        $fp = self::tmp(function (string $d) use ($line): string { file_put_contents($d . '/kh', $line . "\n"); $x = self::run(['ssh-keygen', '-l', '-f', $d . '/kh']); return preg_match('/SHA256:[A-Za-z0-9+\/]+/', $x['out'], $m) === 1 ? $m[0] : ''; });
        if ($fp === '') { throw new JobFailedException('The host key could not be read.', 502); }
        return [$line, $fp];
    }

    /** Pins the host key, but only if it still has the fingerprint the owner confirmed. */
    public static function pin(int $id, string $fingerprint, array $actor): void
    {
        $a = self::account($id);
        if (preg_match('/SHA256:[A-Za-z0-9+\/]{43}/', $fingerprint, $m) !== 1) { throw new JobFailedException('Paste the line the server printed (it contains SHA256: and 43 more characters).', 400); }
        [$line, $fp] = self::hostKey($a);
        if (!hash_equals($fp, $m[0])) { throw new JobFailedException('Not pinned: the key Sitewright reached is ' . $fp . ' but the one you gave is ' . $m[0] . '. Check you are reading the right server.', 409); }
        $db = Database::getInstance(); $db->update('hosting_accounts', ['ssh_hostkey' => $line], ['id' => $id]);
        Audit::log('hosting_edit', isset($actor['id']) ? (int)$actor['id'] : null, (string)($actor['username'] ?? ''), 'pinned the host key of ' . $a['name']);
    }

    /** A new key for the same server (the host key pin stays): for when the old one was pasted wrongly or is no longer wanted. The owner runs the new command, which also removes the old line. @return array{authorized_keys:string} */
    public static function renew(int $id, array $actor): array
    {
        $a = self::account($id);
        [$priv, $pub] = self::newKey(); $line = self::line($pub); $db = Database::getInstance();
        $db->update('hosting_accounts', ['ssh_pub' => $line, 'secret_enc' => Crypto::encrypt($priv, 'hosting:' . $id), 'ssh_facts' => null, 'ssh_facts_at' => null], ['id' => $id]);
        Audit::log('hosting_edit', isset($actor['id']) ? (int)$actor['id'] : null, (string)($actor['username'] ?? ''), 'made a new SSH key for ' . $a['name']);
        return ['authorized_keys' => $line];
    }

    /** The second key, for installing certificates only: its line forces sudo on sitewright-cert, which only installs into folders the owner listed. Replaces an older one. @return array{authorized_keys:string} */
    public static function certKey(int $id, array $actor): array
    {
        $a = self::account($id); [$priv, $pub] = self::newKey(); $line = self::line($pub, '/usr/bin/sudo -n /usr/local/sbin/sitewright-cert');
        Database::getInstance()->update('hosting_accounts', ['cert_pub' => $line, 'cert_key_enc' => Crypto::encrypt($priv, 'hosting-cert:' . $id), 'cert_check_at' => null, 'cert_check_ok' => null, 'cert_check_note' => null], ['id' => $id]);
        Audit::log('hosting_edit', isset($actor['id']) ? (int)$actor['id'] : null, (string)($actor['username'] ?? ''), 'made the certificate key for ' . $a['name']);
        return ['authorized_keys' => $line];
    }

    /** Tries the certificate key on the server (asks it what it uses; nothing is written) and keeps the answer on the card. @return array{ok:bool,note:string} */
    public static function certCheck(int $id): array
    {
        self::account($id);
        try { $r = self::discoverCert($id); $n = count(array_filter($r, static fn (array $x): bool => $x['kind'] === 'nginx' && $x['dest'] !== '-')); $d = count(array_filter($r, static fn (array $x): bool => $x['kind'] === 'docker' && $x['dest'] !== '-')); $ok = true; $note = 'Working. The server lists ' . $n . ' nginx site' . ($n === 1 ? '' : 's') . ' and ' . $d . ' Docker container' . ($d === 1 ? '' : 's') . ' that keep a certificate.'; }
        catch (JobFailedException $e) { $ok = false; $note = mb_substr($e->getMessage(), 0, 290); }
        Database::getInstance()->update('hosting_accounts', ['cert_check_at' => gmdate('Y-m-d H:i:s'), 'cert_check_ok' => $ok ? 1 : 0, 'cert_check_note' => $note], ['id' => $id]);
        return ['ok' => $ok, 'note' => $note];
    }

    /** Installs a certificate and its key on the server as the named target (a file the owner wrote there). The key goes on stdin only. @return string the sha256 of the installed certificate @throws JobFailedException */
    public static function pushCert(int $id, string $target, string $chain, string $key): string
    {
        if (preg_match(self::CERT_TARGET, $target) !== 1) { throw new JobFailedException('The target name may use letters, numbers, dots, dashes and underscores (up to 61).', 400); }
        $out = trim(self::remote($id, 'install ' . $target, 'cert', rtrim($chain) . "\n" . rtrim($key) . "\n", 90));
        if (preg_match('/^ok ([a-f0-9]{64})$/D', $out, $m) === 1) { return $m[1]; }
        throw new JobFailedException(mb_substr(str_starts_with($out, 'failed ') ? substr($out, 7) : 'The server gave no usable answer.', 0, 200), 502);
    }

    /**
     * What the server already uses for certificates (nginx sites, Docker containers), read by the certificate script as root; nothing is written. Every line is cleaned here too: it is the server's word, not ours.
     * @return list<array{kind:string,ref:string,names:list<string>,dest:string,usable:bool,takeover:?string,why:string}>
     * @throws JobFailedException
     */
    public static function discoverCert(int $id): array
    {
        try { $out = self::remote($id, 'discover', 'cert', null, 60); }
        catch (JobFailedException $e) { throw new JobFailedException('The server could not list its certificates (' . $e->getMessage() . '). If this server was set up before this feature, run the install command on its Hosting card again to get the newer script.', $e->httpStatus); }
        $rows = [];
        foreach (array_slice(explode("\n", $out), 0, 200) as $line) {
            $f = explode("\t", rtrim($line, "\r"));
            if (count($f) < 7 || !in_array($f[0], ['nginx', 'docker', 'info'], true) || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/D', $f[1]) !== 1) { continue; }
            $names = array_values(array_filter(array_map('strtolower', explode(',', $f[2])), static fn (string $n): bool => preg_match('/^[a-z0-9][a-z0-9.-]{0,251}[a-z0-9]$/D', $n) === 1));
            $why = mb_substr(trim((string)preg_replace('/[^\x20-\x7E]+/', ' ', $f[6])), 0, $f[0] === 'info' ? 400 : 200);
            $take = preg_match('/^certbot:([A-Za-z0-9][A-Za-z0-9_.-]{0,99})$/D', $why, $m) === 1 ? $m[1] : null;   // certbot looks after it today: only a person's choice takes it over
            $rows[] = ['kind' => $f[0], 'ref' => $f[1], 'names' => $names, 'dest' => mb_substr((string)preg_replace('/[^\x20-\x7E]+/', '', $f[3]), 0, 200), 'usable' => ($why === 'ok' || $take !== null) && $names !== [], 'takeover' => $take, 'why' => $take !== null ? 'certbot renews this today (' . $take . ')' : ($why === 'ok' ? '' : $why)];
        }
        return $rows;
    }

    /** Has the server write the target file for one of the things it listed (it works the values out from its own configuration). @throws JobFailedException */
    public static function adoptCert(int $id, string $target, string $kind, string $ref, bool $takeover = false): void
    {
        if (preg_match(self::CERT_TARGET, $target) !== 1 || !in_array($kind, ['nginx', 'docker'], true) || preg_match(self::CONTAINER, $ref) !== 1) { throw new JobFailedException('That is not something a server can set up.', 400); }
        $out = trim(self::remote($id, ($takeover ? 'takeover ' : 'adopt ') . $target . ' ' . $kind . ' ' . $ref, 'cert', null, 60));
        if ($out === 'ok ' . $target) { return; }
        throw new JobFailedException(mb_substr(str_starts_with($out, 'failed ') ? substr($out, 7) : 'The server gave no usable answer.', 0, 200), 502);
    }

    /** @return array{0:string,1:string} private and public half */
    private static function newKey(): array
    {
        [$priv, $pub] = self::tmp(function (string $d): array {
            $r = self::run(['ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-C', 'sitewright', '-f', $d . '/k']); if ($r['code'] !== 0) { throw new JobFailedException('ssh-keygen failed on this server.', 500); }
            return [(string)file_get_contents($d . '/k'), trim((string)file_get_contents($d . '/k.pub'))];
        });
        if (preg_match('/^ssh-ed25519 [A-Za-z0-9+\/=]+ sitewright$/D', $pub) !== 1 || !str_contains($priv, 'PRIVATE KEY')) { throw new JobFailedException('The key could not be made.', 500); }
        return [$priv, $pub];
    }

    /** One word to the wrapper. @throws JobFailedException */
    public static function word(int $id, string $word): string
    {
        if (!in_array($word, self::WORDS, true)) { throw new JobFailedException('Not an allowed word.', 400); }
        return self::remote($id, $word);
    }

    /** Sends one command string (an allowed word, or "logs <container name>") through the pinned, key-only connection. */
    private static function remote(int $id, string $word, string $kind = 'ro', ?string $stdin = null, int $timeout = 25): string
    {
        $a = self::account($id); if ((string)$a['ssh_hostkey'] === '') { throw new JobFailedException('Confirm the server\'s host key first.', 409); }
        if (!self::tailnet((string)$a['host'])) { throw new JobFailedException('This address is not a Tailscale address.', 400); }
        if ($kind === 'cert') {
            $enc = (string)(Database::getInstance()->fetchOne('SELECT cert_key_enc FROM `' . Database::getInstance()->t('hosting_accounts') . '` WHERE id = :i', ['i' => $id])['cert_key_enc'] ?? '');
            if ($enc === '') { throw new JobFailedException('Make this server\'s certificate key first (Hosting, the server\'s card).', 409); }
            $key = Crypto::decrypt($enc, 'hosting-cert:' . $id); $a['username'] = self::CERT_USER;
        } else { $key = HostingAccounts::token($id); }
        $r = self::tmp(function (string $d) use ($a, $key, $word, $stdin, $timeout): array {
            file_put_contents($d . '/k', rtrim($key) . "\n"); chmod($d . '/k', 0600); file_put_contents($d . '/kh', $a['ssh_hostkey'] . "\n");
            return self::run(['ssh', '-F', '/dev/null', '-i', $d . '/k', '-o', 'IdentitiesOnly=yes', '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=yes', '-o', 'UserKnownHostsFile=' . $d . '/kh', '-o', 'GlobalKnownHostsFile=/dev/null',
                '-o', 'ControlMaster=no', '-o', 'ProxyCommand=none', '-o', 'ConnectTimeout=10', '-o', 'LogLevel=ERROR', '-p', (string)(int)$a['port'], '--', $a['username'] . '@' . $a['host'], $word], $stdin, $timeout);
        });
        if ($r['code'] !== 0 && (stripos($r['err'], 'host key verification failed') !== false || stripos($r['err'], 'identification has changed') !== false)) { throw new JobFailedException('The server\'s host key is no longer the one that was pinned. Nothing was sent. If you reinstalled that server, press Check host key and pin the new one; if you did not, treat it as a problem.', 409); }
        if ($kind === 'cert' && $r['code'] === 1 && str_starts_with(trim($r['out']), 'failed ')) { return $r['out']; }   // the script's own refusal, with its reason
        if ($r['code'] !== 0) { throw new JobFailedException('The server did not answer "' . (str_starts_with($word, 'logs ') ? 'logs' : $word) . '"' . ($r['code'] === 124 ? ' in time' : '') . ': ' . ($r['err'] !== '' ? $r['err'] : 'exit ' . $r['code']), 502); }
        return $r['out'];
    }

    public const SERVICE = '/^[A-Za-z0-9][A-Za-z0-9_.@:-]{0,99}$/D';
    public const CONTAINER = '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,99}$/D';

    /** The containers a site runs in (a stack), from the saved comma-separated list. @return list<string> */
    public static function containersOf(?string $saved): array { return array_values(array_filter(explode(',', (string)$saved), static fn (string $n): bool => preg_match(self::CONTAINER, $n) === 1)); }

    /** Chooses the containers on the site's server that make up the site (empty clears it). Every name must be in the server's last container list. @param list<string> $names */
    public static function setContainers(int $siteId, array $names, array $actor): void
    {
        $db = Database::getInstance(); $s = self::siteAccount($siteId); $names = array_values(array_unique(array_map('strval', $names)));
        $have = array_column((array)((array)json_decode((string)$s['ssh_facts'], true))['containers'] ?? [], 'name');
        if (count($names) > 20) { throw new JobFailedException('Choose up to 20 containers for one site.', 400); }
        foreach ($names as $n) { if (preg_match(self::CONTAINER, $n) !== 1 || !in_array($n, $have, true)) { throw new JobFailedException('"' . mb_substr($n, 0, 40) . '" is not in the server\'s container list. Press Read the server now first.', 400); } }
        $db->update('sites', ['ssh_container' => $names ? implode(',', $names) : null], ['id' => $siteId]);
        Audit::log('hosting_edit', isset($actor['id']) ? (int)$actor['id'] : null, (string)($actor['username'] ?? ''), $s['site_name'] . ' runs in ' . ($names ? implode(', ', $names) : '(no containers)'));
    }

    /** The services a site depends on, from the saved comma-separated list. @return list<string> */
    public static function servicesOf(?string $saved): array { return array_values(array_filter(explode(',', (string)$saved), static fn (string $n): bool => preg_match(self::SERVICE, $n) === 1)); }

    /** Every service name any saved scan of the server has listed (so a service that has since stopped can still be chosen). @return list<string> */
    public static function scannedServices(int $accountId): array
    {
        $db = Database::getInstance(); $all = [];
        foreach ($db->fetchAll('SELECT data_json FROM `' . $db->t('ssh_scans') . "` WHERE hosting_account_id = :a AND scan_kind = 'services' ORDER BY id DESC LIMIT " . self::KEEP_SCANS, ['a' => $accountId]) as $r) { foreach ((array)json_decode((string)$r['data_json'], true) as $n) { $all[(string)$n] = true; } }
        $k = array_map('strval', array_keys($all)); sort($k); return $k;
    }

    /** Chooses the services on the site's server it depends on (empty clears it). Every name must have been listed by a saved scan. @param list<string> $names */
    public static function setServices(int $siteId, array $names, array $actor): void
    {
        $db = Database::getInstance(); $s = self::siteAccount($siteId); $names = array_values(array_unique(array_map('strval', $names))); $have = self::scannedServices((int)$s['account_id']);
        if (count($names) > 20) { throw new JobFailedException('Choose up to 20 services for one site.', 400); }
        foreach ($names as $n) { if (preg_match(self::SERVICE, $n) !== 1 || !in_array($n, $have, true)) { throw new JobFailedException('"' . mb_substr($n, 0, 40) . '" has not been listed by a scan of this server. Scan it with Running services ticked first.', 400); } }
        $db->update('sites', ['ssh_service' => $names ? implode(',', $names) : null], ['id' => $siteId]);
        Audit::log('hosting_edit', isset($actor['id']) ? (int)$actor['id'] : null, (string)($actor['username'] ?? ''), $s['site_name'] . ' depends on services ' . ($names ? implode(', ', $names) : '(none)'));
    }

    /** @return array<string,mixed> */
    private static function siteAccount(int $siteId): array
    {
        $db = Database::getInstance();
        $s = $db->fetchOne('SELECT s.id, s.name AS site_name, s.ssh_container, a.id AS account_id, a.ssh_facts FROM `' . $db->t('sites') . '` s JOIN `' . $db->t('hosting_accounts') . '` a ON a.id = s.hosting_account_id WHERE s.id = :i AND a.kind = \'ssh\'', ['i' => $siteId]);
        return $s ?? throw new JobFailedException('This site is not on one of your own servers.', 404);
    }

    /** The newest lines of any container on the server, read live and not stored. The name must be in the server's own container list. @return array{container:string,text:string,lines:int} */
    public static function logs(int $accountId, string $c): array
    {
        $a = self::account($accountId); $db = Database::getInstance();
        $f = (array)json_decode((string)($db->fetchOne('SELECT ssh_facts FROM `' . $db->t('hosting_accounts') . '` WHERE id = :i', ['i' => $accountId])['ssh_facts'] ?? ''), true);
        if (preg_match(self::CONTAINER, $c) !== 1 || !in_array($c, array_column((array)($f['containers'] ?? []), 'name'), true)) { throw new JobFailedException('That container is not in the server\'s list. Press Read the server now first.', 400); }
        try { $t = self::remote((int)$a['id'], 'logs ' . $c); }
        catch (JobFailedException $e) {
            if (str_contains($e->getMessage(), 'not allowed')) { throw new JobFailedException('This server\'s sitewright-ro is too old to send logs. Update it (see the commands on the card).', 409); }
            throw $e;
        }
        if (trim($t) === '') { throw new JobFailedException('No log has been written for that container yet. Update sitewright-containers on the server and wait two minutes (see the commands on the card).', 409); }
        if (Config::get('ssh.logs_hide_emails')) { $t = preg_replace('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', '[email]', $t) ?? $t; }
        return ['container' => $c, 'text' => $t, 'lines' => substr_count($t, "\n")];
    }

    /** Reads every pinned server whose last attempt is older than 30 minutes, so the dashboard's picture never goes stale. Called by the worker once a minute. */
    public static function refreshDue(): int
    {
        $db = Database::getInstance(); $n = 0;
        $rows = $db->fetchAll('SELECT id FROM `' . $db->t('hosting_accounts') . "` WHERE kind = 'ssh' AND CHAR_LENGTH(ssh_hostkey) > 0 AND (last_test_at IS NULL OR last_test_at < :c) LIMIT 3", ['c' => gmdate('Y-m-d H:i:s', time() - 1800)]);
        foreach ($rows as $r) {
            $ok = 0; $note = 'The automatic read failed';
            try { $f = self::read((int)$r['id']); $ok = 1; $note = 'Read the server (automatic): ' . count((array)($f['containers'] ?? [])) . ' containers'; }
            catch (JobFailedException $e) { $note = mb_substr($e->getMessage(), 0, 250); }
            catch (\Throwable $e) { Logger::error('ssh_refresh', ['account' => (int)$r['id'], 'error' => $e->getMessage()]); }   // whatever happens, the time below is written, so one bad account neither repeats every minute nor stops the worker's other tasks
            $db->update('hosting_accounts', ['last_test_at' => gmdate('Y-m-d H:i:s'), 'last_test_ok' => $ok, 'last_test_note' => $note], ['id' => (int)$r['id']]); $n++;
        }
        return $n;
    }

    /**
     * What changed on a server that is worth a line on the dashboard, from its saved scans (newest first, per check).
     * Services: gone from the newest scan after being in at least two earlier ones (a one-off unit never counts). Ports: new and open to the network (loopback and Tailscale-only ports are noise).
     * Web names and site folders: added or removed since the previous scan. PHP and databases: a service that is not active. Version changes are never alerts.
     * @param array<string,list<array{d:mixed,at:string}>> $by @return list<string>
     */
    public static function scanAlerts(array $by, int $now, array $skip = [], array $quiet = []): array
    {
        $at = array_filter(array_map(static fn ($l) => $l[0]['at'] ?? null, $by)); if (!$at || $now - (int)strtotime(max($at) . ' UTC') > 2 * 86400) { return []; }
        $out = []; $cap = static fn (array $l): string => implode(', ', array_slice($l, 0, 4)) . (count($l) > 4 ? ' and ' . (count($l) - 4) . ' more' : '');
        if (count($by['services'] ?? []) >= 3) {
            $seen = []; foreach (array_slice($by['services'], 1) as $r) { foreach (self::scanKeys('services', (array)$r['d']) as $k) { $seen[$k] = ($seen[$k] ?? 0) + 1; } }
            $now0 = self::scanKeys('services', (array)$by['services'][0]['d']); $gone = array_values(array_filter(array_keys($seen), static fn ($k) => $seen[$k] >= 2 && !in_array($k, $now0, true) && !in_array($k, $skip, true)));
            if ($gone) { $out[] = 'Service no longer running: ' . $cap(array_map('strval', $gone)); }
        }
        if (count($by['ports'] ?? []) >= 2) {
            $new = array_values(array_filter(self::diffScan('ports', (array)$by['ports'][1]['d'], (array)$by['ports'][0]['d'])['added'], static fn ($a) => preg_match('/^(0\.0\.0\.0|\[::\]|\*):\d+$/', (string)$a) === 1));
            if ($new) { $out[] = 'New port open to the network (since ' . substr($by['ports'][1]['at'], 0, 10) . '): ' . $cap($new); }
        }
        foreach (['web' => 'Web server names or targets changed', 'sites' => 'Site folders changed'] as $k => $label) {
            if (count($by[$k] ?? []) < 2) { continue; }
            $d = self::diffScan($k, (array)$by[$k][1]['d'], (array)$by[$k][0]['d']); $l = array_merge(array_map(static fn ($x) => '+ ' . $x, $d['added']), array_map(static fn ($x) => '− ' . $x, $d['removed']));
            if ($l) { $out[] = $label . ' (since ' . substr($by[$k][1]['at'], 0, 10) . '): ' . $cap($l); }
        }
        $off = array_map(static fn (array $u): string => $u['name'] . ' is ' . $u['state'], self::inactiveUnits($by, $quiet));
        if ($off) { $out[] = 'Not active: ' . $cap($off); }
        return $out;
    }

    /** Databases and PHP units that are not active in the newest scan, minus the ones the owner silenced. @param array<string,list<array{d:mixed,at:string}>> $by @param list<string> $quiet @return list<array{key:string,name:string,state:string}> */
    public static function inactiveUnits(array $by, array $quiet = []): array
    {
        $out = [];
        foreach ((array)($by['db'][0]['d'] ?? []) as $x) { if (!in_array($x['state'] ?? '', ['active', 'installed'], true)) { $out[] = ['key' => 'unit:' . ($x['name'] ?? '?'), 'name' => (string)($x['name'] ?? '?'), 'state' => (string)($x['state'] ?? '?')]; } }
        foreach ((array)($by['php'][0]['d']['units'] ?? []) as $x) { if (!in_array($x['state'] ?? '', ['active', 'running'], true)) { $out[] = ['key' => 'unit:' . ($x['name'] ?? '?'), 'name' => (string)($x['name'] ?? '?'), 'state' => (string)($x['state'] ?? '?')]; } }
        return array_values(array_filter($out, static fn (array $u): bool => !in_array($u['key'], $quiet, true)));
    }

    /** The names silenced on a server ("unit:postgresql", "container:forum3"). @return list<string> */
    public static function quiet(int $id): array
    {
        $db = Database::getInstance(); $r = $db->fetchOne('SELECT quiet_json FROM `' . $db->t('hosting_accounts') . '` WHERE id = :i', ['i' => $id]);
        return array_values(array_filter((array)json_decode((string)($r['quiet_json'] ?? ''), true), static fn ($k): bool => is_string($k) && preg_match('/^(unit|container):[A-Za-z0-9][A-Za-z0-9_.@:-]{0,99}$/D', $k) === 1));
    }

    /** Silences (or brings back) names on a server: the dashboard stops listing them and the host alerts stop sending them. A name that comes back later is a different problem and is not silenced. @param list<string> $names @throws JobFailedException */
    public static function silence(int $id, array $names, bool $on): void
    {
        $db = Database::getInstance(); if (!$db->fetchOne('SELECT 1 x FROM `' . $db->t('hosting_accounts') . "` WHERE id = :i AND kind = 'ssh'", ['i' => $id])) { throw new JobFailedException('That is not an SSH server.', 404); }
        $names = array_values(array_unique(array_filter(array_map('strval', $names), static fn (string $k): bool => preg_match('/^(unit|container):[A-Za-z0-9][A-Za-z0-9_.@:-]{0,99}$/D', $k) === 1)));
        if ($names === []) { throw new JobFailedException('Nothing to silence.', 400); }
        $now = self::quiet($id); $next = $on ? array_values(array_unique(array_merge($now, $names))) : array_values(array_diff($now, $names));
        $db->update('hosting_accounts', ['quiet_json' => $next === [] ? null : json_encode(array_slice($next, 0, 200))], ['id' => $id]);
    }

    /** Once a day (22 hours after the last try), scans each pinned SSH server with every check and saves it. A failure is only logged; the try time is written first so it is never repeated every minute. */
    public static function scanDue(): int
    {
        if (!Config::get('ssh.daily_scan')) { return 0; }
        $db = Database::getInstance(); $n = 0;
        $rows = $db->fetchAll('SELECT id FROM `' . $db->t('hosting_accounts') . "` WHERE kind = 'ssh' AND CHAR_LENGTH(ssh_hostkey) > 0 AND (scan_at IS NULL OR scan_at < :c) LIMIT 2", ['c' => gmdate('Y-m-d H:i:s', time() - 22 * 3600)]);
        foreach ($rows as $r) {
            $db->update('hosting_accounts', ['scan_at' => gmdate('Y-m-d H:i:s')], ['id' => (int)$r['id']]); $n++;
            try { self::discover((int)$r['id'], self::CHECKS); }
            catch (\Throwable $e) { Logger::error('ssh_scan', ['account' => (int)$r['id'], 'error' => $e->getMessage()]); }
        }
        return $n;
    }

    /** Reads facts and containers, keeps the shaped result. @return array<string,mixed> */
    public static function read(int $id): array
    {
        $f = self::parseFacts(self::word($id, 'facts')); $f['containers'] = self::parseContainers(self::word($id, 'containers'));
        $db = Database::getInstance(); $db->update('hosting_accounts', ['ssh_facts' => json_encode($f, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'ssh_facts_at' => gmdate('Y-m-d H:i:s')], ['id' => $id]);
        return $f;
    }

    /** @return array<string,mixed> */
    public static function parseFacts(string $t): array
    {
        $sec = []; $cur = ''; foreach (explode("\n", $t) as $l) { if (str_starts_with($l, '== ')) { $cur = trim(substr($l, 3)); $sec[$cur] = []; } elseif ($cur !== '' && trim($l) !== '') { $sec[$cur][] = rtrim($l); } }
        $up = (float)(explode(' ', $sec['uptime'][0] ?? '0')[0]); $ld = array_map('floatval', array_slice(explode(' ', $sec['load'][0] ?? ''), 0, 3));
        $mem = null; foreach ($sec['memory'] ?? [] as $l) { if (preg_match('/^Mem:\s+(\d+)\s+(\d+)/', $l, $m) === 1 && (int)$m[1] > 0) { $mem = ['total_mb' => (int)$m[1], 'used_percent' => (int)round((int)$m[2] / (int)$m[1] * 100)]; } }
        $disks = []; foreach (array_slice($sec['disk'] ?? [], 1) as $l) { if (preg_match('/^\S+\s+\d+\s+\d+\s+\d+\s+(\d+)%\s+(\S+)$/', $l, $m) === 1 && count($disks) < 12) { $disks[] = ['mount' => mb_substr($m[2], 0, 80), 'percent' => (int)$m[1]]; } }
        return ['wrapper' => (int)(preg_match('/^sitewright-ro (\d+)/', ltrim($t), $w) === 1 ? $w[1] : 1), 'uptime_days' => (int)floor($up / 86400), 'load' => $ld, 'os' => mb_substr(($sec['os'][0] ?? '') . (isset($sec['os'][1]) ? ' (kernel ' . $sec['os'][1] . ')' : ''), 0, 120), 'memory' => $mem, 'disks' => $disks, 'reboot' => ($sec['reboot'][0] ?? '') === 'yes'];
    }

    /** Runs the ticked discovery checks on the server (read live, stored nowhere) and matches web names against the sites Sitewright knows. @param list<string> $checks */
    public static function discover(int $accountId, array $checks): array
    {
        self::account($accountId); $checks = array_values(array_unique(array_filter($checks, static fn ($c) => in_array($c, self::CHECKS, true))));
        if (!$checks) { throw new JobFailedException('Tick at least one thing to look for.', 400); }
        $out = [];
        foreach ($checks as $c) {
            try { $out[$c] = self::parseDiscover($c, self::remote($accountId, 'discover ' . $c)); }
            catch (JobFailedException $e) {
                if (str_contains($e->getMessage(), 'not allowed')) { throw new JobFailedException('This server\'s sitewright-ro is too old to scan (version 3 is needed). Update it (see the commands on the card).', 409); }
                throw $e;
            }
        }
        $changes = self::saveScan($accountId, $out);   // only reached when every ticked check was read: a failed read never becomes a "removed everything" diff
        if (isset($out['web'])) { $out['web'] = self::matchSites($out['web']); }
        return ['checks' => $out, 'changes' => $changes];
    }

    public const KEEP_SCANS = 90;

    /** Stores each check's parsed result and returns, per check, what changed since its previous saved scan. @param array<string,mixed> $out @return array<string,array<string,mixed>> */
    private static function saveScan(int $accountId, array $out): array
    {
        $db = Database::getInstance(); $t = $db->t('ssh_scans'); $now = gmdate('Y-m-d H:i:s'); $ch = [];
        foreach ($out as $kind => $data) {
            $prev = $db->fetchOne("SELECT data_json, read_at FROM `$t` WHERE hosting_account_id = :a AND scan_kind = :k ORDER BY id DESC LIMIT 1", ['a' => $accountId, 'k' => $kind]);
            $ch[$kind] = $prev === null ? ['first' => true] : ['since' => (string)$prev['read_at']] + self::diffScan((string)$kind, (array)json_decode((string)$prev['data_json'], true), (array)$data);
            $db->insert('ssh_scans', ['hosting_account_id' => $accountId, 'scan_kind' => $kind, 'data_json' => json_encode($data, JSON_UNESCAPED_SLASHES), 'read_at' => $now]);
            $old = array_column($db->fetchAll("SELECT id FROM `$t` WHERE hosting_account_id = :a AND scan_kind = :k ORDER BY id DESC LIMIT 400", ['a' => $accountId, 'k' => $kind]), 'id');
            foreach (array_slice($old, self::KEEP_SCANS) as $id) { $db->delete('ssh_scans', ['id' => (int)$id]); }
        }
        return $ch;
    }

    /** What a check's result is made of, one string per thing, so two scans can be compared. @return list<string> */
    public static function scanKeys(string $check, array $d): array
    {
        $k = [];
        switch ($check) {
            case 'services': case 'ports': $k = array_map('strval', $d); break;
            case 'web': foreach ($d as $b) { foreach ((array)($b['names'] ?? []) as $n) { $k[] = $n . ' → ' . (($b['proxy'] ?? '') !== '' ? 'proxy ' . $b['proxy'] : ($b['root'] ?? '')); } } break;
            case 'sites': foreach ($d as $x) { $k[] = ($x['dir'] ?? '') . ' (' . ($x['kind'] ?? '') . ')'; } break;
            case 'php': foreach ((array)($d['pools'] ?? []) as $p) { $k[] = 'pool ' . ($p['version'] ?? '') . '/' . ($p['pool'] ?? ''); } foreach ((array)($d['units'] ?? []) as $u) { $k[] = ($u['name'] ?? '') . ' ' . ($u['state'] ?? ''); } break;
            case 'db': foreach ($d as $x) { $k[] = trim(($x['name'] ?? '') . ' ' . ($x['state'] ?? '') . ' ' . ($x['version'] ?? '')); } break;
        }
        return array_values(array_unique($k));
    }

    /** @return array{added:list<string>,removed:list<string>} */
    public static function diffScan(string $check, array $before, array $after): array
    {
        $a = self::scanKeys($check, $before); $b = self::scanKeys($check, $after);
        return ['added' => array_slice(array_values(array_diff($b, $a)), 0, 100), 'removed' => array_slice(array_values(array_diff($a, $b)), 0, 100)];
    }

    /** @return mixed structured result of one check (see sitewright-ro "discover") */
    public static function parseDiscover(string $check, string $t): mixed
    {
        $lines = array_values(array_filter(array_map('rtrim', explode("\n", $t)), static fn ($l) => $l !== ''));
        if ($check === 'services') { return array_slice(array_map(static fn ($l) => mb_substr((string)preg_replace('/\.service$/', '', $l), 0, 80), $lines), 0, 100); }
        if ($check === 'ports') { return array_slice(array_map(static fn ($l) => mb_substr($l, 0, 60), $lines), 0, 100); }
        if ($check === 'sites') { $o = []; foreach ($lines as $l) { if (preg_match('/^(wordpress|piwigo|php|static|other|unreadable) (\/\S{1,200})$/', $l, $m) === 1) { $o[] = ['kind' => $m[1], 'dir' => $m[2]]; } } return $o; }
        if ($check === 'php') { $o = ['pools' => [], 'units' => []]; foreach ($lines as $l) { if (preg_match('#^/etc/php/([0-9.]+)/fpm/pool\.d/(\S+)\.conf$#', $l, $m) === 1) { $o['pools'][] = ['version' => $m[1], 'pool' => $m[2]]; } elseif (preg_match('/^unit (\S+) (\S+) (\S+)/', $l, $m) === 1) { $o['units'][] = ['name' => preg_replace('/\.service$/', '', $m[1]), 'state' => $m[2]]; } } return $o; }
        if ($check === 'db') { $o = []; foreach ($lines as $l) { if (preg_match('/^service (\S+) (\S+)$/', $l, $m) === 1) { $o[] = ['name' => $m[1], 'state' => $m[2], 'version' => '']; } elseif (preg_match('/^package (\S+) (\S+)$/', $l, $m) === 1) { $o[] = ['name' => $m[1], 'state' => 'installed', 'version' => mb_substr($m[2], 0, 40)]; } } return $o; }
        if ($check === 'web') {   // one block per config file: names, ports, folder, proxy target
            $o = []; $cur = null;
            foreach ($lines as $l) {
                if (str_starts_with($l, '== ')) { if ($cur !== null) { $o[] = $cur; } $cur = ['file' => mb_substr(substr($l, 3), 0, 120), 'names' => [], 'listen' => [], 'root' => '', 'proxy' => '']; continue; }
                if ($cur === null || preg_match('/^\s*(\w+)\s+(.+?)\s*;?\s*$/', $l, $m) !== 1) { continue; }
                $k = strtolower($m[1]); $v = rtrim($m[2], "; \t");
                if ($k === 'server_name' || $k === 'servername' || $k === 'serveralias') { foreach (preg_split('/\s+/', $v) ?: [] as $n) { $n = strtolower($n); if (preg_match('/^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$/', $n) === 1 && str_contains($n, '.') && !in_array($n, $cur['names'], true) && count($cur['names']) < 20) { $cur['names'][] = $n; } } }
                elseif ($k === 'listen' && count($cur['listen']) < 6) { $cur['listen'][] = mb_substr($v, 0, 40); }
                elseif (($k === 'root' || $k === 'documentroot') && $cur['root'] === '') { $cur['root'] = mb_substr($v, 0, 160); }
                elseif (($k === 'proxy_pass' || $k === 'proxypass') && $cur['proxy'] === '') { $cur['proxy'] = mb_substr(preg_replace('/\s+/', ' ', $v) ?? '', 0, 120); }
            }
            if ($cur !== null) { $o[] = $cur; }
            return array_slice($o, 0, 60);
        }
        return [];
    }

    /** Adds, to each web block, which Sitewright site each name belongs to (null: not in Sitewright). @param list<array<string,mixed>> $blocks @return list<array<string,mixed>> */
    private static function matchSites(array $blocks): array
    {
        $db = Database::getInstance(); $by = [];
        foreach ($db->fetchAll('SELECT id, name, base_url FROM `' . $db->t('sites') . '`') as $s) { $h = strtolower((string)parse_url((string)$s['base_url'], PHP_URL_HOST)); if ($h !== '') { $by[$h] = ['id' => (int)$s['id'], 'name' => (string)$s['name']]; } }
        foreach ($blocks as &$b) { $b['matches'] = []; foreach ($b['names'] as $n) { $b['matches'][] = ['name' => $n, 'site' => $by[$n] ?? $by[preg_replace('/^www\./', '', $n)] ?? null]; } }
        return $blocks;
    }

    /** @return list<array<string,string>> */
    public static function parseContainers(string $t): array
    {
        $out = []; foreach (explode("\n", $t) as $l) { $j = json_decode(trim($l), true); if (!is_array($j) || !isset($j['Names'])) { continue; } if (count($out) >= 60) { break; }
            $out[] = ['name' => mb_substr((string)$j['Names'], 0, 80), 'image' => mb_substr((string)($j['Image'] ?? ''), 0, 120), 'state' => mb_substr((string)($j['State'] ?? ''), 0, 20), 'status' => mb_substr((string)($j['Status'] ?? ''), 0, 60)]; }
        return $out;
    }
}
