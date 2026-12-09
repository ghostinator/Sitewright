<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * Hosting accounts: a cPanel account (host, user, API token kept encrypted) and the sites tied to it. Several sites can share one account.
 * The token is never returned, logged or put in an error message. Release 1 only reads from the host.
 */
final class HostingAccounts
{
    private const HOST = '/^[a-z0-9]([a-z0-9.-]{0,180}[a-z0-9])?\.[a-z]{2,}$/D';
    private const TOKEN = '/^[A-Za-z0-9]{16,128}$/D';
    private const USER = '/^[A-Za-z0-9._-]{1,60}$/D';

    private static function fail(string $m, int $code = 400): never { Response::error($m, $code); }

    /** @return list<array<string,mixed>> accounts with the sites tied to each; no secret */
    public static function list(): array
    {
        $db = Database::getInstance(); $out = [];
        foreach ($db->fetchAll('SELECT id, name, kind, host, port, username, endpoint, ssh_pub, cert_pub, cert_check_at, cert_check_ok, cert_check_note, (ssh_hostkey IS NOT NULL AND CHAR_LENGTH(ssh_hostkey) > 0) AS ssh_pinned, ssh_facts, ssh_facts_at, tools_json, domains_json, domains_at, last_test_at, last_test_ok, last_test_note, created_at FROM `' . $db->t('hosting_accounts') . '` ORDER BY name, id') as $a) {
            $a['id'] = (int)$a['id']; $a['port'] = (int)$a['port']; $a['ssh_facts'] = $a['ssh_facts'] === null ? null : json_decode((string)$a['ssh_facts'], true); $a['ssh_line'] = $a['kind'] === 'ssh' && (!(int)$a['ssh_pinned'] || $a['ssh_facts'] === null) ? (string)$a['ssh_pub'] : null; unset($a['ssh_pub']); $a['cert_line'] = $a['kind'] === 'ssh' && (string)$a['cert_pub'] !== '' ? (string)$a['cert_pub'] : null; unset($a['cert_pub']); $a['ssh_pinned'] = (bool)(int)$a['ssh_pinned']; $a['cert_check_ok'] = $a['cert_check_ok'] === null ? null : (bool)(int)$a['cert_check_ok']; $a['has_token'] = true; $a['token_hint'] = self::hint((int)$a['id']); $a['tools'] = json_decode((string)($a['tools_json'] ?? ''), true) ?: []; unset($a['tools_json']); $a['domains'] = json_decode((string)($a['domains_json'] ?? ''), true) ?: (object)[]; unset($a['domains_json']);
            $a['sites'] = array_map(static fn (array $s): array => ['id' => (int)$s['id'], 'name' => (string)$s['name'], 'url' => (string)parse_url((string)$s['base_url'], PHP_URL_HOST), 'docroot' => $s['hosting_docroot'], 'docroot_at' => $s['hosting_docroot_at'], 'ssh_container' => $s['ssh_container'], 'ssh_service' => $s['ssh_service']], $db->fetchAll('SELECT id, name, ssh_container, ssh_service, base_url, hosting_docroot, hosting_docroot_at FROM `' . $db->t('sites') . '` WHERE hosting_account_id = :a ORDER BY name', ['a' => $a['id']]));
            $a['scan_services'] = $a['kind'] === 'ssh' ? SshHost::scannedServices($a['id']) : [];
            $out[] = $a;
        }
        return $out;
    }

    /** @param array<string,mixed> $in name, host, username, token (empty on edit keeps the old one), port @return array<string,mixed> */
    public static function save(array $in, ?int $id, array $user): array
    {
        $db = Database::getInstance(); $t = $db->t('hosting_accounts');
        $name = trim((string)($in['name'] ?? '')); $host = strtolower(trim((string)($in['host'] ?? '')));
        if (preg_match('#^https?://([^/:?\#]+)(?::(\d+))?(?:[/?\#].*)?$#i', $host, $m) === 1) { $host = $m[1]; if (($m[2] ?? '') !== '' && !isset($in['port'])) { $in['port'] = (int)$m[2]; } }
        $username = trim((string)($in['username'] ?? '')); $token = trim((string)($in['token'] ?? '')); $port = (int)($in['port'] ?? 2083);
        if ($name === '' || mb_strlen($name) > 100) { self::fail('Give the account a name (up to 100 characters).'); }
        $kind = (string)($in['kind'] ?? 'cpanel'); $endpoint = null;
        if ($id !== null) { $k = $db->fetchOne("SELECT kind FROM `$t` WHERE id = :i", ['i' => $id]); if ($k) { $kind = (string)$k['kind']; } }
        if (!in_array($kind, ['cpanel', 'mcp', 'spaceship'], true)) { self::fail('Unknown kind of hosting account.'); }
        if ($kind === 'spaceship') {
            $host = 'www.spaceship.com'; $port = 443; $tokenOk = static fn (string $x): bool => preg_match('/^[\x21-\x7E]{16,4000}$/D', $x) === 1; $isIp = false;   // an access token is a long signed string
            $username = $token !== '' ? substr(sha1($token), 0, 16) : (string)($db->fetchOne("SELECT username FROM `$t` WHERE id = :i", ['i' => $id ?? 0])['username'] ?? '');
        } elseif ($kind === 'mcp') {
            $endpoint = trim((string)($in['endpoint'] ?? '')); $u = parse_url($endpoint);
            $h = strtolower((string)($u['host'] ?? '')); $pp = (int)($u['port'] ?? 443);
            if (!is_array($u) || ($u['scheme'] ?? '') !== 'https' || isset($u['user']) || isset($u['fragment']) || strlen($endpoint) > 250 || preg_match('/\s/', $endpoint) === 1) { self::fail('The address must be an https:// address copied from the host\'s AI agent setup instructions.'); }
            if (filter_var($h, FILTER_VALIDATE_IP) !== false ? filter_var($h, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false : preg_match(self::HOST, $h) !== 1) { self::fail('The address must use a public host name.'); }
            if (!in_array($pp, [443, 8443], true)) { self::fail('The port must be 443 or 8443.'); }
            $host = $h; $port = $pp; $username = substr(sha1($endpoint), 0, 16); $in['token'] = trim((string)($in['token'] ?? ''));
            $token = (string)$in['token'];
            $tokenOk = static fn (string $x): bool => preg_match('/^[\x21-\x7E]{16,4000}$/D', $x) === 1;
            $isIp = false;
        } else { $tokenOk = static fn (string $x): bool => preg_match(self::TOKEN, $x) === 1; }
        $isIp = $kind === 'mcp' ? true : filter_var($host, FILTER_VALIDATE_IP) !== false;
        if ($kind === 'cpanel' && ($isIp ? filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false : preg_match(self::HOST, $host) !== 1)) { self::fail('The host must be a public host name such as server.example, with no https:// and no path.'); }
        if ($kind === 'cpanel' && preg_match(self::USER, $username) !== 1) { self::fail('The cPanel user name is not valid.'); }
        if ($kind === 'cpanel' && !in_array($port, [2083, 443], true)) { self::fail('The port must be 2083 (cPanel) or 443.'); }
        $old = $id !== null ? ($db->fetchOne("SELECT id FROM `$t` WHERE id = :i", ['i' => $id]) ?? Response::notFound('Hosting account not found')) : null;
        if ($old === null && !$tokenOk($token)) { self::fail($kind !== 'cpanel' ? 'Paste the access token (no spaces).' : 'Paste the cPanel API token (letters and digits only, no spaces).'); }
        if ($old !== null && $token !== '' && !$tokenOk($token)) { self::fail($kind !== 'cpanel' ? 'The access token must have no spaces.' : 'The cPanel API token must be letters and digits only, no spaces.'); }
        $dupe = $db->fetchOne("SELECT id FROM `$t` WHERE host = :h AND username = :u AND id <> :i", ['h' => $host, 'u' => $username, 'i' => $id ?? 0]);
        if ($dupe) { self::fail('That host and user are already added.', 409); }
        $row = ['name' => $name, 'host' => $host, 'port' => $port, 'username' => $username, 'kind' => $kind, 'endpoint' => $endpoint];
        if ($old === null) {
            $row['secret_enc'] = ''; $new = (int)$db->insert('hosting_accounts', $row);
            $db->update('hosting_accounts', ['secret_enc' => Crypto::encrypt($token, 'hosting:' . $new)], ['id' => $new]); $id = $new;
        } else {
            if ($token !== '') { $row['secret_enc'] = Crypto::encrypt($token, 'hosting:' . $id); }
            $db->update('hosting_accounts', $row + ['last_test_at' => null, 'last_test_ok' => null, 'last_test_note' => ''], ['id' => $id]);
        }
        self::audit($user, $old === null ? 'hosting_add' : 'hosting_edit', $name . ' (' . $username . '@' . $host . ')');
        return ['id' => $id];
    }

    public static function delete(int $id, array $user): void
    {
        $db = Database::getInstance(); $a = $db->fetchOne('SELECT name FROM `' . $db->t('hosting_accounts') . '` WHERE id = :i', ['i' => $id]) ?? Response::notFound('Hosting account not found');
        if ($db->fetchOne('SELECT id FROM `' . $db->t('sites') . '` WHERE hosting_account_id = :i LIMIT 1', ['i' => $id])) { self::fail('Sites are still tied to this account. Untie them first.', 409); }
        if ($db->fetchOne('SELECT id FROM `' . $db->t('cert_targets') . '` WHERE account_id = :i LIMIT 1', ['i' => $id])) { self::fail('A certificate is still pushed to this server. Remove it from the Certificates page first.', 409); }
        $db->delete('ssh_scans', ['hosting_account_id' => $id]); $db->delete('hosting_accounts', ['id' => $id]); self::audit($user, 'hosting_delete', (string)$a['name']);
    }

    /** Ties a site to an account, or unties it (null). */
    public static function link(int $siteId, ?int $accountId, array $user): void
    {
        $db = Database::getInstance(); $s = $db->fetchOne('SELECT name FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $siteId]) ?? Response::notFound('Site not found');
        $a = null; if ($accountId !== null) { $a = $db->fetchOne('SELECT name FROM `' . $db->t('hosting_accounts') . '` WHERE id = :i', ['i' => $accountId]) ?? Response::notFound('Hosting account not found'); }
        $db->update('sites', ['hosting_account_id' => $accountId, 'hosting_docroot' => null, 'hosting_docroot_at' => null, 'ssh_container' => null, 'ssh_service' => null], ['id' => $siteId]);   // what was read from the old account no longer applies
        self::audit($user, 'hosting_link', $s['name'] . ($a ? ' -> ' . $a['name'] : ' untied'));
    }

    /** @return ?array<string,mixed> the account a site is tied to, without the secret */
    public static function forSite(int $siteId): ?array
    {
        $db = Database::getInstance();
        $r = $db->fetchOne('SELECT a.id, a.name, a.kind, a.host, a.port, a.username, a.endpoint FROM `' . $db->t('hosting_accounts') . '` a JOIN `' . $db->t('sites') . '` s ON s.hosting_account_id = a.id WHERE s.id = :i', ['i' => $siteId]);
        return $r ? ['id' => (int)$r['id'], 'port' => (int)$r['port']] + $r : null;
    }

    /** What an administrator may see to check the right token was stored: its length and last four characters. */
    private static function hint(int $id): string
    {
        try { $t = self::token($id); } catch (\Throwable) { return 'unreadable (the app key changed?)'; }
        return strlen($t) . ' characters, ends …' . substr($t, -4);
    }

    /** Keeps what was just read from a host: the account's domains with their document roots (domain => root). */
    public static function saveDomains(int $accountId, array $roots): void
    {
        ksort($roots); Database::getInstance()->update('hosting_accounts', ['domains_json' => json_encode($roots, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'domains_at' => gmdate('Y-m-d H:i:s')], ['id' => $accountId]);
    }

    /** Keeps the document root just read for a site (null when its domain is not on the account). */
    public static function saveDocroot(int $siteId, ?string $docroot): void
    {
        Database::getInstance()->update('sites', ['hosting_docroot' => $docroot === null ? null : mb_substr($docroot, 0, 500), 'hosting_docroot_at' => gmdate('Y-m-d H:i:s')], ['id' => $siteId]);
    }

    /** The decrypted token. Only for building a request; never return it. */
    public static function token(int $id): string
    {
        $db = Database::getInstance(); $r = $db->fetchOne('SELECT secret_enc FROM `' . $db->t('hosting_accounts') . '` WHERE id = :i', ['i' => $id]) ?? Response::notFound('Hosting account not found');
        return Crypto::decrypt((string)$r['secret_enc'], 'hosting:' . $id);
    }

    private static function audit(array $user, string $action, string $detail): void { Audit::log($action, isset($user['id']) ? (int)$user['id'] : null, (string)($user['username'] ?? ''), mb_substr($detail, 0, 250)); }
}
