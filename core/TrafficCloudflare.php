<?php
declare(strict_types=1);

namespace Sitewright\Core;

final class TrafficException extends \RuntimeException {}

/**
 * Cloudflare's edge analytics for one API token (read-only: Zone.Zone and Zone.Analytics, Read). Requests are counted by Cloudflare itself, so ad blockers cannot hide them.
 * The numbers are sampled estimates, include bots, and Cloudflare keeps them about 31 days: Traffic keeps its own daily copy. Everything it returns is cleaned before use,
 * and the token never appears in a message.
 */
final class TrafficCloudflare
{
    private const API = 'https://api.cloudflare.com/client/v4';
    /** True once Cloudflare refused to leave the addresses in Settings out: the numbers then include them, and the page says so. */
    public bool $ipFilterRefused = false;

    /** The single addresses in Settings, Leave these addresses out (a range cannot be sent to Cloudflare: those are only used for the host logs). @return list<string> */
    public static function ownIps(): array
    {
        $out = [];
        foreach ((array)Config::get('traffic.exclude_ips') as $v) {
            $v = trim((string)$v); if (preg_match('#^(.+)/(32|128)$#D', $v, $m) === 1) { $v = $m[1]; }
            if (filter_var($v, FILTER_VALIDATE_IP) !== false) { $out[strtolower($v)] = true; }
        }
        return array_slice(array_keys($out), 0, 20);
    }

    public function __construct(private readonly string $token)
    {
        if (preg_match('/^[A-Za-z0-9_-]{20,100}$/', $token) !== 1) { throw new TrafficException('That does not look like a Cloudflare API token (20 to 100 letters, digits, - and _).'); }
    }

    /** @return array<string,mixed> @throws TrafficException */
    private function call(string $method, string $url, ?array $json = null): array
    {
        try {
            $res = SafeHttpClient::default()->request($method, $url, ['headers' => array_merge(['Authorization: Bearer ' . $this->token, 'Accept: application/json'], $json !== null ? ['Content-Type: application/json'] : []),
                'body' => $json === null ? '' : (string)json_encode($json, JSON_UNESCAPED_SLASHES), 'follow' => false, 'max_bytes' => 8388608, 'timeout' => 30, 'accept' => 'application/json']);
        } catch (FetchException $e) { throw new TrafficException('Could not reach Cloudflare: ' . $this->scrub($e->getMessage())); }
        $s = (int)$res['status']; $j = json_decode((string)$res['body'], true);
        if ($s === 401 || $s === 403) { throw new TrafficException('Cloudflare did not accept the token. Check that it is current and has Zone: Zone: Read and Zone: Analytics: Read for the zones you want.'); }
        if ($s === 429) { throw new TrafficException('Cloudflare is limiting requests; Sitewright will try again later.'); }
        if ($s >= 500) { throw new TrafficException('Cloudflare answered HTTP ' . $s . '; Sitewright will try again later.'); }
        if (!is_array($j)) { throw new TrafficException('Cloudflare returned something that is not JSON (HTTP ' . $s . ').'); }
        if ($s >= 400 || (isset($j['success']) && $j['success'] === false)) { throw new TrafficException('Cloudflare said: ' . $this->scrub((string)(($j['errors'][0]['message'] ?? null) ?: 'an error (HTTP ' . $s . ')'))); }
        return $j;
    }

    private function scrub(string $m): string { return mb_substr(str_replace($this->token, '[hidden]', (string)SiteProfile::clean($m, 250)), 0, 220); }

    /** @return list<array{id:string,name:string}> every zone the token can see @throws TrafficException */
    public function zones(): array
    {
        $out = [];
        for ($page = 1; $page <= 10; $page++) {
            $j = $this->call('GET', self::API . '/zones?per_page=50&page=' . $page);
            foreach ((array)($j['result'] ?? []) as $z) {
                if (is_array($z) && is_string($z['id'] ?? null) && preg_match('/^[0-9a-f]{32}$/', $z['id']) === 1 && is_string($z['name'] ?? null)) { $out[] = ['id' => $z['id'], 'name' => strtolower(mb_substr($z['name'], 0, 255))]; }
            }
            $tp = (int)($j['result_info']['total_pages'] ?? 1);
            if ($page >= $tp) { break; }
        }
        return $out;
    }

    /** The zone a host belongs to: the longest zone name the host equals or ends with (art.example.com belongs to example.com). @param list<array{id:string,name:string}> $zones */
    public static function zoneFor(string $host, array $zones): ?array
    {
        $host = strtolower(trim($host, '.')); $best = null;
        foreach ($zones as $z) { if (($host === $z['name'] || str_ends_with($host, '.' . $z['name'])) && ($best === null || strlen($z['name']) > strlen($best['name']))) { $best = $z; } }
        return $best;
    }

    /**
     * What this zone's plan allows for httpRequestsAdaptiveGroups (Cloudflare's own "settings" node): the longest window one query may cover, how far back it may look and how many rows
     * it may return. If Cloudflare does not say, the safe answer is used: one day at a time, 1,000 rows. @return array{max_days:int,not_older_days:?int,page:int} @throws TrafficException when the zone has no such analytics
     */
    public function limits(string $zone): array
    {
        $safe = ['max_days' => 1, 'not_older_days' => null, 'page' => 1000];
        try {
            $j = $this->call('POST', self::API . '/graphql', ['query' => 'query($zoneTag: string) { viewer { zones(filter: {zoneTag: $zoneTag}) { settings { httpRequestsAdaptiveGroups { enabled maxDuration notOlderThan maxPageSize } } } } }', 'variables' => ['zoneTag' => $zone]]);
        } catch (TrafficException) { return $safe; }
        $s = $j['data']['viewer']['zones'][0]['settings']['httpRequestsAdaptiveGroups'] ?? null;
        if (!is_array($s)) { return $safe; }
        if (($s['enabled'] ?? true) === false) { throw new TrafficException('Cloudflare does not offer these analytics for this zone (its plan does not include them).'); }
        return ['max_days' => max(1, min(90, intdiv(max(86400, (int)($s['maxDuration'] ?? 86400)), 86400))), 'not_older_days' => isset($s['notOlderThan']) && (int)$s['notOlderThan'] > 0 ? intdiv((int)$s['notOlderThan'], 86400) : null, 'page' => max(100, min(10000, (int)($s['maxPageSize'] ?? 1000)))];
    }

    /**
     * A query over a longer span than Cloudflare allows at once, as the several queries that fit, merged. The start is moved up when Cloudflare cannot look back that far.
     * @param array{max_days:int,not_older_days:?int,page:int} $limits @return list<array<string,mixed>> @throws TrafficException
     */
    public function range(string $zone, array $hosts, string $from, string $toExclusive, array $dimensions, array $limits, array $extraFilter = [], string $order = 'date_ASC'): array
    {
        if ($limits['not_older_days'] !== null) { $oldest = gmdate('Y-m-d', time() - max(1, $limits['not_older_days'] - 1) * 86400); if ($from < $oldest) { $from = $oldest; } }
        $out = []; $cur = $from;
        for ($i = 0; $cur < $toExclusive && $i < 120; $i++) {
            $end = gmdate('Y-m-d', min(strtotime($cur . ' UTC') + $limits['max_days'] * 86400, strtotime($toExclusive . ' UTC')));
            array_push($out, ...$this->groups($zone, $hosts, $cur, $end, $dimensions, $extraFilter, $limits['page'], $order));
            $cur = $end;
        }
        return $out;
    }

    /**
     * One GraphQL query on httpRequestsAdaptiveGroups. $dimensions e.g. ['date'], ['date', 'clientRequestPath']; $extra are further filters. Rows: [dimension values..., count, visits, bytes].
     * @param list<string> $hosts the exact host names counted (a site and its www) @return list<array<string,mixed>> @throws TrafficException
     */
    public function groups(string $zone, array $hosts, string $from, string $toExclusive, array $dimensions, array $extraFilter = [], int $limit = 5000, string $order = 'date_ASC'): array
    {
        foreach ($dimensions as $d) { if (preg_match('/^[A-Za-z]{2,40}$/', $d) !== 1) { throw new TrafficException('bad dimension'); } }
        $q = 'query($zoneTag: string, $filter: filter) { viewer { zones(filter: {zoneTag: $zoneTag}) { httpRequestsAdaptiveGroups(limit: ' . (int)$limit . ', filter: $filter, orderBy: [' . $order . ']) { count sum { visits edgeResponseBytes } dimensions { ' . implode(' ', $dimensions) . ' } } } } }';
        $filter = ['datetime_geq' => $from . 'T00:00:00Z', 'datetime_lt' => $toExclusive . 'T00:00:00Z', 'clientRequestHTTPHost_in' => array_values($hosts), 'requestSource' => 'eyeball'] + $extraFilter;
        $ips = $this->ipFilterRefused ? [] : self::ownIps();
        $j = $this->call('POST', self::API . '/graphql', ['query' => $q, 'variables' => ['zoneTag' => $zone, 'filter' => $filter + ($ips ? ['clientIP_notin' => $ips] : [])]]);
        if ($ips && !empty($j['errors'])) {   // an older plan or schema may not allow it: count everything rather than nothing
            $this->ipFilterRefused = true;
            $j = $this->call('POST', self::API . '/graphql', ['query' => $q, 'variables' => ['zoneTag' => $zone, 'filter' => $filter]]);
        }
        if (!empty($j['errors'])) { throw new TrafficException('Cloudflare said: ' . $this->scrub((string)($j['errors'][0]['message'] ?? 'an error'))); }
        $rows = $j['data']['viewer']['zones'][0]['httpRequestsAdaptiveGroups'] ?? null;
        if (!is_array($rows)) { throw new TrafficException('Cloudflare returned no analytics for this zone (is Zone: Analytics: Read on the token?).'); }
        return $rows;
    }
}
