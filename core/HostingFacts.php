<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * Read-only facts from a site's host (cPanel or Spaceship), kept as small summaries with the time they were read: one reader per kind.
 * Nothing here writes to the host. Never keeps raw log lines, visitor addresses or secrets.
 */
final class HostingFacts
{
    public const KINDS = ['ssl', 'usage', 'folders', 'errors', 'logs', 'account'];

    /** Reads one kind from the host now and keeps it. @return array{kind:string,data:array<string,mixed>,read_at:string} @throws JobFailedException */
    public static function read(int $siteId, string $kind): array
    {
        if (!in_array($kind, self::KINDS, true)) { throw new JobFailedException('Unknown kind of host information.', 404); }
        $t = HostingFiles::target($siteId); $db = Database::getInstance();
        $host = strtolower((string)parse_url((string)($db->fetchOne('SELECT base_url FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $siteId])['base_url'] ?? ''), PHP_URL_HOST));
        $data = match ($kind) { 'ssl' => self::ssl($t['client'], $host, null, $siteId), 'usage' => HostingUsage::usage($t['client'], (int)$t['account']['id']), 'folders' => HostingUsage::folders($t['client'], (string)$t['docroot'], $siteId), 'errors' => HostingErrors::read($t['client'], (string)$t['docroot'], $siteId), 'logs' => HostingLogs::read($t['client'], (string)$t['docroot'], $host, $siteId), 'account' => HostingAccountInfo::read($t['client'], (string)$t['docroot']) };
        $at = gmdate('Y-m-d H:i:s');
        $db->query('INSERT INTO `' . $db->t('site_hosting_facts') . '` (site_id, kind, data_json, read_at) VALUES (:s, :k, :d, :a) ON DUPLICATE KEY UPDATE data_json = VALUES(data_json), read_at = VALUES(read_at)', ['s' => $siteId, 'k' => $kind, 'd' => json_encode($data, JSON_UNESCAPED_SLASHES), 'a' => $at]);
        return ['kind' => $kind, 'data' => $data, 'read_at' => $at];
    }

    /** What was last read, per kind (no call to the host). @return array<string,array{data:array<string,mixed>,read_at:string}> */
    public static function saved(int $siteId): array
    {
        $db = Database::getInstance(); $out = [];
        foreach ($db->fetchAll('SELECT kind, data_json, read_at FROM `' . $db->t('site_hosting_facts') . '` WHERE site_id = :s', ['s' => $siteId]) as $r) { $out[(string)$r['kind']] = ['data' => (array)json_decode((string)$r['data_json'], true), 'read_at' => (string)$r['read_at']]; }
        return $out;
    }

    /**
     * Certificate for the site's own host name. cPanel UAPI SSL::installed_hosts lists each web host with its domains, its ip and the certificate it serves
     * (certificate.not_after as a Unix time, is_self_signed, issuer.organizationName, auto_ssl_provider_display_name, is_autossl).
     * Also says whether the site is really served from this host (HostingServes) and, for a site on Cloudflare, what visitors actually get (verdict).
     * @return array<string,mixed>
     */
    public static function ssl(CpanelClient $c, string $host, ?int $now = null, ?int $siteId = null): array
    {
        $now ??= time(); $bare = preg_replace('/^www\./', '', $host) ?? $host;
        try { $hosts = (array)($c->call('SSL', 'installed_hosts')['data'] ?? []); } catch (CpanelException $e) { throw new JobFailedException($e->getMessage(), 502); }
        $ips = []; foreach ($hosts as $h) { if (is_string($h['ip'] ?? null) && filter_var($h['ip'], FILTER_VALIDATE_IP)) { $ips[$h['ip']] = true; } }
        $serves = $siteId === null ? ['state' => 'unknown', 'origin' => []] : HostingServes::check($siteId, $host, array_keys($ips));
        $out = ['found' => false, 'serves' => $serves['state'], 'tunnel' => !empty($serves['tunnel'])];
        foreach ($hosts as $h) {
            $names = array_map('strtolower', array_merge((array)($h['domains'] ?? []), [(string)($h['servername'] ?? '')]));
            if (!array_intersect($names, [$host, $bare, 'www.' . $bare])) { continue; }
            $cert = $h['certificate'] ?? null; $out['found'] = true;
            if (!is_array($cert) || !isset($cert['not_after'])) { $out += ['has_cert' => false, 'note' => 'The host has this site but serves no certificate for it.']; break; }
            $end = (int)$cert['not_after'];
            $out += ['has_cert' => true, 'not_after' => gmdate('Y-m-d', $end), 'days_left' => (int)floor(($end - $now) / 86400), 'self_signed' => (string)($cert['is_self_signed'] ?? '0') === '1',
                'issuer' => mb_substr((string)($cert['issuer.organizationName'] ?? $cert['issuer.commonName'] ?? ''), 0, 80), 'auto' => !empty($cert['is_autossl']),
                'provider' => mb_substr((string)($cert['auto_ssl_provider_display_name'] ?? ''), 0, 40), 'names' => array_slice(array_map(static fn ($d): string => mb_substr((string)$d, 0, 100), (array)($cert['domains'] ?? [])), 0, 10)];
            break;
        }
        if (!$out['found']) { $out['note'] = 'The host lists no installed certificate for this site\'s address (cPanel lists at most 10).'; }
        $out['cloudflare'] = $siteId === null ? null : self::cloudflare($siteId, $host);
        $out['verdict'] = self::verdict($out);
        return $out;
    }

    /** What the saved Cloudflare copy says about this site's certificate path, or null when the site is not on Cloudflare. @return ?array<string,mixed> */
    public static function cloudflare(int $siteId, string $host): ?array
    {
        $snap = CloudflareSnapshot::get($siteId); $A = $snap['areas'] ?? []; if (!$A || ($A['settings']['data'] ?? null) === null) { return null; }
        $bare = preg_replace('/^www\./', '', $host) ?? $host; $proxied = null;
        foreach ((array)($A['dns']['data']['records'] ?? []) as $r) { if (in_array(strtolower((string)($r['name'] ?? '')), [$host, $bare, 'www.' . $bare], true) && in_array($r['type'] ?? '', ['A', 'AAAA', 'CNAME'], true)) { $proxied = !empty($r['proxied']); if (strtolower((string)$r['name']) === $host) { break; } } }
        $sec = (array)($A['security']['data'] ?? []); $packs = array_values(array_filter((array)($sec['certificates'] ?? []), static fn ($c) => is_array($c)));
        $active = array_values(array_filter($packs, static fn ($c) => ($c['status'] ?? '') === 'active'));
        return ['mode' => $A['settings']['data']['ssl']['value'] ?? null, 'proxied' => $proxied, 'universal' => $sec['ssl']['universal']['enabled'] ?? null, 'edge_active' => count($active), 'edge_total' => count($packs), 'read_at' => (string)($A['settings']['fetched_at'] ?? '')];
    }

    /** @param array<string,mixed> $o @return array{level:string,text:string} level is ok, warn, bad or info */
    public static function verdict(array $o): array
    {
        if (($o['serves'] ?? '') === 'no') { return ['level' => 'info', 'text' => (!empty($o['tunnel']) ? 'This site is reached through a Cloudflare Tunnel, so a machine of your own serves it, not this hosting account. ' : 'This site\'s address points at a different server than this hosting account. ') . 'This is not the certificate visitors get. The site is probably not hosted here: untie it from this account.']; }
        $cf = $o['cloudflare'] ?? null; $good = !empty($o['has_cert']) && empty($o['self_signed']) && ($o['days_left'] ?? -1) >= 0; $soon = $good && ($o['days_left'] ?? 99) < 21;
        if (is_array($cf) && $cf['proxied'] === true) {
            $mode = (string)($cf['mode'] ?? ''); $edge = (int)$cf['edge_active'] > 0 ? 'Visitors get Cloudflare\'s own certificate' : 'Visitors should get Cloudflare\'s certificate (none reads as active yet)';
            if ($mode === 'strict' && !$good) { return ['level' => 'bad', 'text' => $edge . ', but Cloudflare is in Full (strict) mode and checks the host\'s certificate. It is ' . (empty($o['has_cert']) ? 'missing' : (!empty($o['self_signed']) ? 'self-signed' : 'expired')) . ', so visitors get an error (526) until it is renewed.']; }
            if ($mode === 'flexible') { return ['level' => 'warn', 'text' => $edge . '. Cloudflare is in Flexible mode, so it never uses the host\'s certificate and the last step to the host is unencrypted. Full (strict) with a valid host certificate is better.']; }
            if ($mode === 'off') { return ['level' => 'bad', 'text' => 'Cloudflare SSL is off for this site: visitors reach it over plain http.']; }
            if (!$good) { return ['level' => 'warn', 'text' => $edge . ' and the site works, but the host\'s own certificate is ' . (empty($o['has_cert']) ? 'missing' : (!empty($o['self_signed']) ? 'self-signed' : 'expired')) . ' and Cloudflare is in ' . ($mode === 'full' ? 'Full' : ($mode ?: 'an unknown')) . ' mode, which does not check it. Renew it, then switch to Full (strict).']; }
            return ['level' => $soon ? 'warn' : 'ok', 'text' => $edge . ', and the host\'s certificate is ' . ($soon ? 'close to ending.' : 'valid.')];
        }
        if (!$o['found'] || empty($o['has_cert'])) { return ['level' => 'warn', 'text' => 'The host serves no certificate for this site' . (is_array($cf) ? ' and the site is not proxied by Cloudflare, so visitors see no valid certificate.' : '.')]; }
        return !$good ? ['level' => 'bad', 'text' => 'Visitors get this certificate directly and it is ' . (!empty($o['self_signed']) ? 'self-signed' : 'expired') . '.'] : ['level' => $soon ? 'warn' : 'ok', 'text' => 'Visitors get this certificate' . ($soon ? ', and it is close to ending.' : '.')];
    }
}
