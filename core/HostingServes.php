<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * Is a site really served from a hosting account? A domain can be listed on an account (parked, old copy, a mail-only domain) while its address points at another server.
 * Compares the address the site's name points at (the Cloudflare copy's A/AAAA records when the site is on Cloudflare, since those hold the real origin even when proxied; otherwise public DNS)
 * with the addresses the host's web sites use (cPanel UAPI SSL::installed_hosts, field ip). 'unknown' when either side cannot be read, never a guess.
 */
final class HostingServes
{
    /** @var (callable(string):list<string>)|null test seam: public A/AAAA lookup of a name */
    public static $resolver = null;

    /** @return list<string> the addresses the account's web sites answer on */
    public static function hostIps(CpanelClient $c): array
    {
        try { $hosts = $c->call('SSL', 'installed_hosts')['data'] ?? []; } catch (CpanelException) { return []; }
        $ips = []; foreach ((array)$hosts as $h) { if (is_string($h['ip'] ?? null) && filter_var($h['ip'], FILTER_VALIDATE_IP)) { $ips[$h['ip']] = true; } }
        return array_keys($ips);
    }

    /** @return list<string> */
    public static function originIps(int $siteId, string $host): array
    {
        $bare = preg_replace('/^www\./', '', $host) ?? $host; $names = [$host, $bare, 'www.' . $bare]; $ips = [];
        $snap = CloudflareSnapshot::get($siteId); $recs = (array)($snap['areas']['dns']['data']['records'] ?? []);
        foreach ($recs as $r) { if (in_array($r['type'] ?? '', ['A', 'AAAA'], true) && in_array(strtolower((string)($r['name'] ?? '')), $names, true) && filter_var($r['content'] ?? '', FILTER_VALIDATE_IP)) { $ips[(string)$r['content']] = true; } }
        if ($ips) { return array_keys($ips); }
        if ($recs) { return []; }   // on Cloudflare but the name is a CNAME or missing: not enough to say
        foreach ([$host] as $n) {
            $found = self::$resolver !== null ? (self::$resolver)($n) : array_map(static fn (array $r): string => (string)($r['ip'] ?? $r['ipv6'] ?? ''), (array)@dns_get_record($n, DNS_A + DNS_AAAA));
            foreach ($found as $ip) { if (filter_var($ip, FILTER_VALIDATE_IP)) { $ips[$ip] = true; } }
        }
        return array_keys($ips);
    }

    /** True when the site's name leads (through CNAMEs in the Cloudflare copy) to a Cloudflare Tunnel (*.cfargotunnel.com): the site is served by a machine running cloudflared, never by a shared host's web server. */
    public static function viaTunnel(int $siteId, string $host): bool
    {
        $bare = preg_replace('/^www\./', '', $host) ?? $host; $cn = [];
        foreach ((array)(CloudflareSnapshot::get($siteId)['areas']['dns']['data']['records'] ?? []) as $r) { if (($r['type'] ?? '') === 'CNAME') { $cn[strtolower((string)$r['name'])] = strtolower(rtrim((string)$r['content'], '.')); } }
        foreach ([$host, $bare, 'www.' . $bare] as $n) { for ($i = 0; $i < 5 && isset($cn[$n]); $i++) { $n = $cn[$n]; if (str_ends_with($n, '.cfargotunnel.com')) { return true; } } }
        return false;
    }

    /** @param list<string> $hostIps @return array{state:string,origin:list<string>,tunnel?:bool} state is yes, no or unknown */
    public static function check(int $siteId, string $host, array $hostIps): array
    {
        if (self::viaTunnel($siteId, $host)) { return ['state' => 'no', 'origin' => [], 'tunnel' => true]; }
        $origin = self::originIps($siteId, $host);
        if (!$origin || !$hostIps) { return ['state' => 'unknown', 'origin' => $origin]; }
        return ['state' => array_intersect($origin, $hostIps) ? 'yes' : 'no', 'origin' => $origin];
    }
}
