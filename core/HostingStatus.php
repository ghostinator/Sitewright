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
    private static function docroots(mixed $data): array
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

    /** @return array{ok:bool,note:string,domains:int} and stores the result on the account */
    public static function test(int $id): array
    {
        $db = Database::getInstance(); $a = $db->fetchOne('SELECT id, host, port, username FROM `' . $db->t('hosting_accounts') . '` WHERE id = :i', ['i' => $id]) ?? Response::notFound('Hosting account not found');
        try { $n = count(self::docroots(CpanelClient::forAccount($a)->call('DomainInfo', 'domains_data')['data'] ?? [])); $r = ['ok' => true, 'note' => 'Connected. ' . $n . ' domain' . ($n === 1 ? '' : 's') . ' on this account.', 'domains' => $n]; }
        catch (CpanelException $e) { $r = ['ok' => false, 'note' => mb_substr($e->getMessage(), 0, 250), 'domains' => 0]; }
        $db->update('hosting_accounts', ['last_test_at' => gmdate('Y-m-d H:i:s'), 'last_test_ok' => $r['ok'] ? 1 : 0, 'last_test_note' => $r['note']], ['id' => $id]);
        return $r;
    }

    /** @return array{account:?string,domain_found:bool,docroot:?string,note:string} */
    public static function forSite(int $siteId): array
    {
        $db = Database::getInstance(); $site = $db->fetchOne('SELECT base_url FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $siteId]) ?? Response::notFound('Site not found');
        $a = HostingAccounts::forSite($siteId);
        if ($a === null) { return ['account' => null, 'domain_found' => false, 'docroot' => null, 'note' => 'Not tied to a host.']; }
        $host = strtolower((string)parse_url((string)$site['base_url'], PHP_URL_HOST)); $bare = preg_replace('/^www\./', '', $host) ?? $host;
        try { $roots = self::docroots(CpanelClient::forAccount($a)->call('DomainInfo', 'domains_data')['data'] ?? []); }
        catch (CpanelException $e) { return ['account' => (string)$a['name'], 'domain_found' => false, 'docroot' => null, 'note' => $e->getMessage()]; }
        $root = $roots[$host] ?? $roots[$bare] ?? $roots['www.' . $bare] ?? null;
        return ['account' => (string)$a['name'], 'domain_found' => $root !== null, 'docroot' => $root, 'note' => $root === null ? 'This domain is not on that cPanel account.' : ''];
    }
}
