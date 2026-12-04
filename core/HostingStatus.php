<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * What a hosting account says about a site (read only): whether its domain is on the account and where its document root is.
 * Source: cPanel UAPI DomainInfo::domains_data (documented fields: per domain "domain" and "documentroot"; every nested entry that has both is used, so
 * the main, addon and sub domain groups all count). Certificate expiry is not read from the host in this release: SSL::installed_hosts exists, but its
 * result fields were not confirmed, so none are assumed; Sitewright's own certificate check on the site already covers expiry.
 */
final class HostingStatus
{
    /** @return array<string,string> domain => document root, from the decoded UAPI data */
    public static function docroots(mixed $data): array
    {
        $out = [];
        $walk = static function (mixed $n) use (&$walk, &$out): void {
            if (!is_array($n)) { return; }
            if (is_string($n['domain'] ?? null) && is_string($n['documentroot'] ?? null)) { $out[strtolower($n['domain'])] = $n['documentroot']; }
            foreach ($n as $v) { if (is_array($v)) { $walk($v); } }
        };
        $walk($data);
        return $out;
    }

    /** @return array{ok:bool,note:string,domains:int} */
    private static function testSsh(int $id): array
    {
        $db = Database::getInstance();
        try { $f = SshHost::read($id); $n = count((array)($f['containers'] ?? [])); $r = ['ok' => true, 'note' => 'Read the server: up ' . (int)$f['uptime_days'] . ' days, ' . $n . ' container' . ($n === 1 ? '' : 's') . '.', 'domains' => 0]; }
        catch (JobFailedException $e) { $r = ['ok' => false, 'note' => mb_substr($e->getMessage(), 0, 250), 'domains' => 0]; }
        $db->update('hosting_accounts', ['last_test_at' => gmdate('Y-m-d H:i:s'), 'last_test_ok' => $r['ok'] ? 1 : 0, 'last_test_note' => $r['note']], ['id' => $id]);
        return $r;
    }

    /** @return array{ok:bool,note:string,domains:int} and stores the result on the account */
    public static function test(int $id): array
    {
        $db = Database::getInstance(); $a = $db->fetchOne('SELECT id, host, port, username, kind, endpoint FROM `' . $db->t('hosting_accounts') . '` WHERE id = :i', ['i' => $id]) ?? Response::notFound('Hosting account not found');
        if ($a['kind'] === 'mcp') { return self::testMcp($a); }
        if ($a['kind'] === 'ssh') { return self::testSsh($id); }
        try { $roots = self::docroots(CpanelClient::forAccount($a)->call('DomainInfo', 'domains_data')['data'] ?? []); $n = count($roots); HostingAccounts::saveDomains((int)$a['id'], $roots); $r = ['ok' => true, 'note' => 'Connected. ' . $n . ' domain' . ($n === 1 ? '' : 's') . ' on this account.', 'domains' => $n]; }
        catch (CpanelException $e) { $r = ['ok' => false, 'note' => mb_substr($e->getMessage(), 0, 250), 'domains' => 0]; }
        $db->update('hosting_accounts', ['last_test_at' => gmdate('Y-m-d H:i:s'), 'last_test_ok' => $r['ok'] ? 1 : 0, 'last_test_note' => $r['note']], ['id' => $id]);
        return $r;
    }

    /** @return array{ok:bool,note:string,domains:int} the host's MCP service: connect, list its tools, keep the list for the page */
    private static function testMcp(array $a): array
    {
        $db = Database::getInstance();
        try { $tools = McpClient::forAccount($a)->tools(); $names = implode(', ', array_slice(array_column($tools, 'name'), 0, 6)); $r = ['ok' => true, 'note' => 'Connected. ' . count($tools) . ' tool' . (count($tools) === 1 ? '' : 's') . ' offered' . ($names !== '' ? ': ' . $names . (count($tools) > 6 ? ', …' : '') : '') . '.', 'domains' => 0]; }
        catch (CpanelException $e) { $tools = null; $r = ['ok' => false, 'note' => mb_substr($e->getMessage(), 0, 250), 'domains' => 0]; }
        $row = ['last_test_at' => gmdate('Y-m-d H:i:s'), 'last_test_ok' => $r['ok'] ? 1 : 0, 'last_test_note' => mb_substr($r['note'], 0, 255)]; if ($tools !== null) { $row['tools_json'] = json_encode($tools); }
        $db->update('hosting_accounts', $row, ['id' => (int)$a['id']]);
        return $r;
    }

    /**
     * The sites whose domain is on the account, found by asking the host for its domains. Preview lists them; apply ties the ones not already tied to another account.
     * @return array{domains:int,matches:list<array{id:int,name:string,domain:string,docroot:string,state:string,serves:string}>,tied:int,unlisted:list<array<string,mixed>>,capped:bool}  (state elsewhere: listed on the account, but the site's address points at another server, so it is not tied)
     */
    public static function find(int $accountId, bool $apply, array $user): array
    {
        $db = Database::getInstance(); $a = $db->fetchOne('SELECT id, name, host, port, username, kind, endpoint FROM `' . $db->t('hosting_accounts') . '` WHERE id = :i', ['i' => $accountId]) ?? Response::notFound('Hosting account not found');
        if (in_array($a['kind'], ['mcp', 'ssh'], true)) { Response::error('This kind of account does not list domains.', 409); }
        try { $roots = self::docroots(CpanelClient::forAccount($a)->call('DomainInfo', 'domains_data')['data'] ?? []); }
        catch (CpanelException $e) { Response::error($e->getMessage(), 502); }
        HostingAccounts::saveDomains($accountId, $roots); $out = []; $tied = 0; $hostIps = HostingServes::hostIps(CpanelClient::forAccount($a));
        foreach ($db->fetchAll('SELECT id, name, base_url, hosting_account_id FROM `' . $db->t('sites') . '` ORDER BY name') as $s) {
            $h = strtolower((string)parse_url((string)$s['base_url'], PHP_URL_HOST)); $bare = preg_replace('/^www\./', '', $h) ?? $h; $dom = isset($roots[$h]) ? $h : (isset($roots[$bare]) ? $bare : (isset($roots['www.' . $bare]) ? 'www.' . $bare : null));
            if ($dom === null) { continue; }
            $cur = $s['hosting_account_id'] === null ? null : (int)$s['hosting_account_id'];
            $state = $cur === $accountId ? 'already' : ($cur === null ? 'new' : 'other'); $serves = HostingServes::check((int)$s['id'], $h, $hostIps)['state'];
            if ($state === 'new' && $serves === 'no') { $state = 'elsewhere'; }   // the domain is listed on the account but the site's address points at another server
            if ($apply && $state === 'new') { HostingAccounts::link((int)$s['id'], $accountId, $user); $tied++; $state = 'tied'; }
            if ($state === 'already' || $state === 'tied') { HostingAccounts::saveDocroot((int)$s['id'], $roots[$dom]); }
            $out[] = ['id' => (int)$s['id'], 'name' => (string)$s['name'], 'domain' => $dom, 'docroot' => $roots[$dom], 'state' => $state, 'serves' => $serves];
        }
        $sc = $apply ? ['list' => [], 'capped' => false] : HostingDiscover::scan(CpanelClient::forAccount($a), $roots);   // the folder listings are for the preview only
        return ['domains' => count($roots), 'matches' => $out, 'tied' => $tied, 'unlisted' => $sc['list'], 'capped' => $sc['capped']];
    }

    /** @return array{account:?string,domain_found:bool,docroot:?string,note:string} */
    public static function forSite(int $siteId): array
    {
        $db = Database::getInstance(); $site = $db->fetchOne('SELECT base_url FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $siteId]) ?? Response::notFound('Site not found');
        $a = HostingAccounts::forSite($siteId);
        if ($a === null) { return ['account' => null, 'domain_found' => false, 'docroot' => null, 'note' => 'Not tied to a host.']; }
        if (in_array($a['kind'] ?? '', ['mcp', 'ssh'], true)) { return ['account' => (string)$a['name'], 'domain_found' => false, 'docroot' => null, 'note' => 'This kind of account does not report document roots yet.']; }
        $host = strtolower((string)parse_url((string)$site['base_url'], PHP_URL_HOST)); $bare = preg_replace('/^www\./', '', $host) ?? $host;
        try { $roots = self::docroots(CpanelClient::forAccount($a)->call('DomainInfo', 'domains_data')['data'] ?? []); }
        catch (CpanelException $e) { return ['account' => (string)$a['name'], 'domain_found' => false, 'docroot' => null, 'note' => $e->getMessage()]; }
        $root = $roots[$host] ?? $roots[$bare] ?? $roots['www.' . $bare] ?? null; HostingAccounts::saveDomains((int)$a['id'], $roots); HostingAccounts::saveDocroot($siteId, $root);
        return ['account' => (string)$a['name'], 'domain_found' => $root !== null, 'docroot' => $root, 'note' => $root === null ? 'This domain is not on that cPanel account.' : ''];
    }
}
