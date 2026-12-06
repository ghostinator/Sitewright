<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * The last read of a site's Cloudflare zone, one row per area (zone, settings, dns, rules, security, email, ai). Pages and the reviewer use this saved copy and never call Cloudflare themselves.
 * Read only: only GET requests are made here, with the token for changes. One area failing (a missing permission, a plan without it) is stored as that area's error and never stops the others.
 */
final class CloudflareSnapshot
{
    /** @var ?callable(string,int):array a stand-in for the system resolver (tests) */
    public static $resolver = null;
    public const AREAS = ['zone', 'settings', 'dns', 'rules', 'security', 'email', 'ai'];
    private const DNS_MAX = 500;
    private const RULE_PHASES = ['redirect' => 'http_request_dynamic_redirect', 'cache' => 'http_request_cache_settings', 'firewall' => 'http_request_firewall_custom', 'transform' => 'http_request_transform', 'response_headers' => 'http_response_headers_transform',
        'config' => 'http_config_settings', 'origin' => 'http_request_origin', 'custom_errors' => 'http_custom_errors', 'rate_limit' => 'http_ratelimit', 'waf_managed' => 'http_request_firewall_managed', 'compression' => 'http_response_compression'];

    /** @return array{ok:bool,message:string,areas:int,errors:int} reads every area for the site and stores it */
    public static function refresh(int $siteId): array
    {
        $db = Database::getInstance();
        $site = $db->fetchOne('SELECT id, base_url FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $siteId]);
        if (!$site) { return ['ok' => false, 'message' => 'Site not found', 'areas' => 0, 'errors' => 0]; }
        $cf = CloudflareEdit::fromConfig();
        if ($cf === null) { return ['ok' => false, 'message' => 'Add the Cloudflare token for changes first (Settings, Integrations).', 'areas' => 0, 'errors' => 0]; }
        $host = (string)parse_url((string)$site['base_url'], PHP_URL_HOST); $now = gmdate('Y-m-d H:i:s');
        try { $zone = $cf->zoneFor($host); } catch (CloudflareException $e) { self::store($siteId, 'zone', null, null, null, $e->getMessage(), $now); self::clearOthers($siteId); return ['ok' => false, 'message' => $e->getMessage(), 'areas' => 1, 'errors' => 1]; }
        if ($zone === null) { $m = 'This token cannot see a Cloudflare zone for ' . $host . '. Is the site on Cloudflare, and does the token cover its zone? Its email records are read from public DNS instead.'; self::store($siteId, 'zone', null, null, null, $m, $now); self::clearOthers($siteId); self::store($siteId, 'public_email', null, null, self::publicEmail($host), null, $now); return ['ok' => false, 'message' => $m, 'areas' => 1, 'errors' => 1]; }
        $errors = 0; $z = $zone['id'];
        foreach (self::AREAS as $area) {
            try { $data = call_user_func([self::class, 'read' . ucfirst($area)], $cf, $z, $zone); $err = null; } catch (CloudflareException $e) { $data = null; $err = $e->getMessage(); $errors++; }
            self::store($siteId, $area, $z, $zone['name'], $data, $err, $now);
        }
        try { $w = self::readWorkers($cf, $z); } catch (CloudflareException) { $w = null; }   // a side detail: only sites that run a Worker keep this row
        if ($w !== null) { self::store($siteId, 'workers', $z, $zone['name'], $w, null, $now); } else { $db->query('DELETE FROM `' . $db->t('cloudflare_snapshot') . '` WHERE site_id = :s AND area = :a', ['s' => $siteId, 'a' => 'workers']); }
        CloudflareReview::alert($siteId);
        return ['ok' => true, 'message' => 'Read ' . count(self::AREAS) . ' areas of ' . $zone['name'] . ($errors ? ' (' . $errors . ' could not be read)' : '') . '.', 'areas' => count(self::AREAS), 'errors' => $errors];
    }

    /** @return array<string,mixed> what is stored for a site: ['areas' => area => ['data','error','fetched_at'], 'zone' => ['id','name']|null, 'fetched_at' => ?string, 'configured' => bool] */
    public static function get(int $siteId): array
    {
        $db = Database::getInstance(); $out = ['configured' => CloudflareEdit::configured(), 'zone' => null, 'fetched_at' => null, 'areas' => []];
        foreach ($db->fetchAll('SELECT area, zone_id, zone_name, data, error, fetched_at FROM `' . $db->t('cloudflare_snapshot') . '` WHERE site_id = :s', ['s' => $siteId]) as $r) {
            $out['areas'][(string)$r['area']] = ['data' => $r['data'] === null ? null : json_decode((string)$r['data'], true), 'error' => $r['error'], 'fetched_at' => $r['fetched_at']];
            if ($r['zone_id'] !== null) { $out['zone'] = ['id' => $r['zone_id'], 'name' => $r['zone_name']]; }
            if ($out['fetched_at'] === null || (string)$r['fetched_at'] > $out['fetched_at']) { $out['fetched_at'] = (string)$r['fetched_at']; }
        }
        return $out;
    }

    /** The MX, SPF and DMARC records of a domain that is not on Cloudflare, from public DNS (the shortest parent domain that has any). @return array{domain:string,mx:list<string>,spf:list<string>,dmarc:list<string>,source:string} */
    public static function publicEmail(string $host): array
    {
        $labels = explode('.', preg_replace('/^www\./', '', strtolower($host)) ?? ''); $best = null; $n = count($labels);
        for ($i = 0; $i <= $n - 2; $i++) { $d = implode('.', array_slice($labels, $i)); $r = self::lookup($d); if ($r['mx'] || $r['spf'] || $r['dmarc']) { $best = $r; } }
        return $best ?? self::lookup(implode('.', array_slice($labels, max(0, $n - 2))));
    }

    private static function lookup(string $d): array
    {
        $q = static function (string $name, int $type): array { $r = self::$resolver !== null ? (self::$resolver)($name, $type) : @dns_get_record($name, $type); return is_array($r) ? $r : []; };
        $txt = static fn (string $name): array => array_values(array_filter(array_map(static fn ($r) => is_string($r['txt'] ?? null) ? $r['txt'] : null, $q($name, DNS_TXT))));
        return ['domain' => $d, 'mx' => array_values(array_filter(array_map(static fn ($r) => is_string($r['target'] ?? null) ? $r['target'] : null, $q($d, DNS_MX)))),
            'spf' => array_values(array_filter($txt($d), static fn ($t) => stripos($t, 'v=spf1') === 0)), 'dmarc' => array_values(array_filter($txt('_dmarc.' . $d), static fn ($t) => stripos($t, 'v=dmarc1') === 0)), 'source' => 'public DNS'];
    }

    private static function store(int $siteId, string $area, ?string $zoneId, ?string $zoneName, mixed $data, ?string $error, string $now): void
    {
        $db = Database::getInstance();
        $db->query('REPLACE INTO `' . $db->t('cloudflare_snapshot') . '` (site_id, area, zone_id, zone_name, data, error, fetched_at) VALUES (:s, :a, :z, :n, :d, :e, :t)',
            ['s' => $siteId, 'a' => $area, 'z' => $zoneId, 'n' => $zoneName, 'd' => $data === null ? null : json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 'e' => $error === null ? null : mb_substr($error, 0, 300), 't' => $now]);
    }

    /** A site that is not on Cloudflare keeps only its "zone" row, so old areas do not linger. */
    private static function clearOthers(int $siteId): void
    {
        $db = Database::getInstance(); $db->query('DELETE FROM `' . $db->t('cloudflare_snapshot') . "` WHERE site_id = :s AND area <> 'zone'", ['s' => $siteId]);
    }

    // ------------------------------------------------------------------ one area each; every read is a GET

    private static function readZone(CloudflareEdit $cf, string $z, array $zone): array
    {
        $r = (array)$cf->read('/zones/' . $z);
        return ['name' => $zone['name'], 'status' => $r['status'] ?? null, 'paused' => $r['paused'] ?? null, 'plan' => $r['plan']['name'] ?? null, 'type' => $r['type'] ?? null, 'name_servers' => $r['name_servers'] ?? [], 'modified_on' => $r['modified_on'] ?? null];
    }

    private static function readSettings(CloudflareEdit $cf, string $z): array
    {
        $out = [];
        foreach ((array)$cf->read('/zones/' . $z . '/settings') as $s) { if (is_array($s) && is_string($s['id'] ?? null)) { $out[$s['id']] = ['value' => $s['value'] ?? null, 'editable' => $s['editable'] ?? null, 'modified_on' => $s['modified_on'] ?? null]; } }
        return $out;
    }

    private static function readDns(CloudflareEdit $cf, string $z): array
    {
        $records = []; $total = 0;
        for ($page = 1; $page <= 5; $page++) {
            $chunk = $cf->read('/zones/' . $z . '/dns_records?per_page=100&page=' . $page); if (!is_array($chunk) || !$chunk) { break; }
            foreach ($chunk as $r) { $total++; if (count($records) < self::DNS_MAX) { $records[] = ['id' => $r['id'] ?? null, 'type' => $r['type'] ?? null, 'name' => $r['name'] ?? null, 'content' => is_string($r['content'] ?? null) ? mb_substr($r['content'], 0, 500) : null, 'proxied' => $r['proxied'] ?? null, 'ttl' => $r['ttl'] ?? null, 'priority' => $r['priority'] ?? null, 'comment' => $r['comment'] ?? null]; } }
            if (count($chunk) < 100) { break; }
        }
        $dnssec = self::soft(fn () => $cf->read('/zones/' . $z . '/dnssec')); $set = self::soft(fn () => $cf->read('/zones/' . $z . '/dns_settings'));
        return ['records' => $records, 'total' => $total, 'truncated' => $total > count($records), 'dnssec' => is_array($dnssec) ? ['status' => $dnssec['status'] ?? null, 'algorithm' => $dnssec['algorithm'] ?? null] : null, 'flatten_all_cnames' => is_array($set) ? ($set['flatten_all_cnames'] ?? null) : null];
    }

    private static function readRules(CloudflareEdit $cf, string $z): array
    {
        $out = ['phases' => [], 'page_rules' => []];
        foreach (self::RULE_PHASES as $key => $phase) {
            $ep = $cf->read('/zones/' . $z . '/rulesets/phases/' . $phase . '/entrypoint');
            $rules = [];
            foreach (is_array($ep['rules'] ?? null) ? $ep['rules'] : [] as $r) { $rules[] = ['id' => $r['id'] ?? null, 'description' => mb_substr((string)($r['description'] ?? ''), 0, 200), 'enabled' => ($r['enabled'] ?? true) !== false, 'action' => $r['action'] ?? null, 'expression' => mb_substr((string)($r['expression'] ?? ''), 0, 600), 'parameters' => self::small($r['action_parameters'] ?? null)]; }
            $out['phases'][$key] = ['phase' => $phase, 'count' => count($rules), 'rules' => array_slice($rules, 0, 100)];
        }
        foreach ((array)self::soft(fn () => $cf->read('/zones/' . $z . '/pagerules')) as $p) { if (is_array($p)) { $out['page_rules'][] = ['id' => $p['id'] ?? null, 'status' => $p['status'] ?? null, 'priority' => $p['priority'] ?? null, 'targets' => array_map(static fn ($t) => (string)($t['constraint']['value'] ?? ''), (array)($p['targets'] ?? [])), 'actions' => array_map(static fn ($a) => ['id' => $a['id'] ?? null, 'value' => self::small($a['value'] ?? null)], (array)($p['actions'] ?? []))]; } }
        return $out;
    }

    private static function readSecurity(CloudflareEdit $cf, string $z): array
    {
        $out = ['bot' => null, 'ssl' => null, 'certificates' => [], 'headers' => null, 'healthchecks' => null, 'page_shield' => null, 'errors' => []];
        $try = static function (string $key, callable $f) use (&$out): void { try { $out[$key] = $f(); } catch (CloudflareException $e) { $out['errors'][$key] = $e->getMessage(); } };
        $try('bot', static fn () => $cf->read('/zones/' . $z . '/bot_management'));
        $try('ssl', static fn () => ['universal' => $cf->read('/zones/' . $z . '/ssl/universal/settings'), 'verification' => $cf->read('/zones/' . $z . '/ssl/verification')]);
        $try('certificates', static fn () => array_map(static fn ($c) => ['type' => $c['type'] ?? null, 'hosts' => $c['hosts'] ?? [], 'status' => $c['status'] ?? null, 'validity_days' => $c['validity_days'] ?? null, 'authority' => $c['certificate_authority'] ?? null], (array)$cf->read('/zones/' . $z . '/ssl/certificate_packs')));
        $try('headers', static fn () => $cf->read('/zones/' . $z . '/managed_headers'));
        $try('healthchecks', static fn () => array_map(static fn ($h) => ['name' => $h['name'] ?? null, 'status' => $h['status'] ?? null, 'address' => $h['address'] ?? null], (array)$cf->read('/zones/' . $z . '/healthchecks')));
        $try('page_shield', static fn () => $cf->read('/zones/' . $z . '/page_shield'));
        return $out;
    }

    private static function readEmail(CloudflareEdit $cf, string $z): array
    {
        $d = $cf->read('/zones/' . $z . '/email/auth/dmarc-reports'); $routing = self::soft(fn () => $cf->read('/zones/' . $z . '/email/routing'));
        return ['dmarc' => is_array($d) ? ['enabled' => $d['enabled'] ?? null, 'status' => $d['status'] ?? null, 'rua_prefix' => $d['rua_prefix'] ?? null, 'records' => is_array($d['records'] ?? null) ? array_slice($d['records'], 0, 20) : []] : null,
            'routing' => is_array($routing) ? ['enabled' => $routing['enabled'] ?? null, 'status' => $routing['status'] ?? null] : null];
    }

    private static function readAi(CloudflareEdit $cf, string $z): array
    {
        $r = $cf->read('/zones/' . $z . '/ai-audit/robots');
        return ['robots' => is_array($r) ? ['user_agents' => $r['userAgents'] ?? [], 'sitemaps' => $r['sitemaps'] ?? [], 'content_signals' => $r['contentSignals'] ?? null] : null];
    }

    /**
     * What runs at Cloudflare for this zone: Workers that answer for it (routes, custom domains), a Pages project its DNS points at (a CNAME to NAME.pages.dev), and every other Worker of the account bound to the same D1 databases
     * (an API for a Pages site has no route), and any Worker named after the site. Names, kinds and last-change dates only, never values; each D1 database's name, tables and size. Null when nothing is found or the token cannot read it.
     * @return ?array{scripts:list<array<string,mixed>>,databases:list<array<string,mixed>>}
     */
    private static function readWorkers(CloudflareEdit $cf, string $z): ?array
    {
        $zr = (array)$cf->read('/zones/' . $z); $acct = (string)($zr['account']['id'] ?? ''); if (preg_match('/^[a-f0-9]{32}$/D', $acct) !== 1) { return null; }
        $label = strtolower((string)explode('.', (string)($zr['name'] ?? ''))[0]);
        $A = '/accounts/' . $acct; $name = static fn ($n): bool => preg_match('/^[A-Za-z0-9_-]{1,63}$/D', (string)$n) === 1;
        $routes = (array)$cf->read('/zones/' . $z . '/workers/routes'); $names = []; $where = [];
        foreach ($routes as $r) { if (is_string($r['script'] ?? null) && $name($r['script'])) { $names[$r['script']] = true; $where[$r['script']][] = mb_substr((string)($r['pattern'] ?? ''), 0, 200); } }
        foreach ((array)self::soft(fn () => $cf->read($A . '/workers/domains')) as $d) {
            if (($d['zone_id'] ?? '') === $z && is_string($d['service'] ?? null) && $name($d['service'])) { $names[$d['service']] = true; $where[$d['service']][] = mb_substr((string)($d['hostname'] ?? ''), 0, 200); }
        }
        $dbs = []; $rows = [];   // $dbs: D1 id => true
        $bindings = function (array $list) use (&$dbs): array {
            $b = []; foreach ($list as $x) { $t = (string)($x['type'] ?? ''); if ($t === '') { continue; } $b[] = ['type' => $t, 'name' => mb_substr((string)($x['name'] ?? ''), 0, 60)]; }
            return array_slice($b, 0, 20);
        };
        $d1Of = static fn (array $list): array => array_values(array_filter(array_map(static fn ($x) => ($x['type'] ?? '') === 'd1' && preg_match('/^[a-f0-9-]{36}$/D', (string)($x['id'] ?? '')) === 1 ? (string)$x['id'] : null, $list)));
        foreach ((array)self::soft(fn () => $cf->read('/zones/' . $z . '/dns_records?type=CNAME&per_page=100')) as $r) {   // a Pages project the zone's names point at
            if (preg_match('/^([a-z0-9-]{1,58})\.pages\.dev$/Di', (string)($r['content'] ?? ''), $m) !== 1 || isset($rows['pages:' . strtolower($m[1])])) { continue; }
            $p = (array)self::soft(fn () => $cf->read($A . '/pages/projects/' . strtolower($m[1]))); $cfg = (array)(($p['deployment_configs'] ?? [])['production'] ?? []); $list = [];
            foreach ((array)($cfg['d1_databases'] ?? []) as $k => $v) { $list[] = ['type' => 'd1', 'name' => (string)$k, 'id' => (string)($v['id'] ?? '')]; }
            foreach (array_keys((array)($cfg['env_vars'] ?? [])) as $k) { $list[] = ['type' => (string)(((array)$cfg['env_vars'][$k])['type'] ?? 'variable'), 'name' => (string)$k]; }
            foreach ($d1Of($list) as $id) { $dbs[$id] = true; }
            $rows['pages:' . strtolower($m[1])] = ['name' => strtolower($m[1]) . ' (Pages)', 'serves' => [mb_substr((string)($r['name'] ?? ''), 0, 200)], 'modified_on' => ((array)($p['latest_deployment'] ?? []))['created_on'] ?? null, 'bindings' => $bindings($list)];
        }
        $mod = []; $all = (array)self::soft(fn () => $cf->read($A . '/workers/scripts')); foreach ($all as $sc) { if (isset($sc['id'])) { $mod[(string)$sc['id']] = $sc['modified_on'] ?? null; } }
        if (strlen($label) >= 5) { foreach ($all as $sc) { if (is_string($sc['id'] ?? null) && $name($sc['id']) && stripos($sc['id'], $label) !== false) { $names[$sc['id']] = true; } } }   // a Worker named after the site
        // nothing points at a Worker or database: no per-Worker reads
        $cfgOf = []; foreach ($names || $dbs ? array_slice($all, 0, 30) : [] as $sc) { if ($name($sc['id'] ?? '')) { $cfgOf[(string)$sc['id']] = (array)(((array)self::soft(fn () => $cf->read($A . '/workers/scripts/' . $sc['id'] . '/settings')))['bindings'] ?? []); } }
        foreach ($names as $n => $_) { foreach ($d1Of($cfgOf[$n] ?? []) as $id) { $dbs[$id] = true; } }
        foreach ($cfgOf as $n => $list) { if (isset($names[$n]) || array_intersect($d1Of($list), array_keys($dbs))) { $names[$n] = true; } }   // same database: part of this site
        foreach (array_slice(array_keys($names), 0, 10) as $n) { foreach ($d1Of($cfgOf[$n] ?? []) as $id) { $dbs[$id] = true; } $rows['w:' . $n] = ['name' => (string)$n, 'serves' => array_values(array_unique($where[$n] ?? [])), 'modified_on' => $mod[$n] ?? null, 'bindings' => $bindings($cfgOf[$n] ?? [])]; }
        if (!$rows) { return null; }
        $out = [];
        foreach (array_slice(array_keys($dbs), 0, 10) as $id) { $r = (array)self::soft(fn () => $cf->read($A . '/d1/database/' . $id)); $out[] = ['name' => mb_substr((string)($r['name'] ?? $id), 0, 80), 'tables' => $r['num_tables'] ?? null, 'bytes' => $r['file_size'] ?? null, 'created_on' => $r['created_at'] ?? null]; }
        return ['scripts' => array_values($rows), 'databases' => $out];
    }

    /** A read whose failure is not the area's failure (a side detail). */
    private static function soft(callable $f): mixed
    {
        try { return $f(); } catch (CloudflareException) { return null; }
    }

    /** A small, bounded copy of a rule's parameters (long values cut). */
    private static function small(mixed $v, int $depth = 0): mixed
    {
        if (is_string($v)) { return mb_substr($v, 0, 300); }
        if (!is_array($v) || $depth > 3) { return is_scalar($v) ? $v : null; }
        $o = []; foreach (array_slice($v, 0, 30, true) as $k => $x) { $o[$k] = self::small($x, $depth + 1); }
        return $o;
    }

    // ------------------------------------------------------------------ job and timer

    public static function handleJob(array $p): array
    {
        $r = self::refresh((int)($p['site_id'] ?? 0));
        return ['site_id' => (int)($p['site_id'] ?? 0)] + $r;
    }

    /** Called by the worker every minute: queue a read for each site whose saved copy is older than the owner's interval. */
    public static function scheduleDue(): int
    {
        $hours = (int)Config::get('cloudflare.refresh_hours'); if ($hours <= 0 || !CloudflareEdit::configured()) { return 0; }
        $db = Database::getInstance(); $n = 0;
        $due = $db->fetchAll('SELECT s.id FROM `' . $db->t('sites') . '` s LEFT JOIN (SELECT site_id, MAX(fetched_at) f FROM `' . $db->t('cloudflare_snapshot') . "` GROUP BY site_id) c ON c.site_id = s.id WHERE s.is_alias = 0 AND (c.f IS NULL OR c.f < UTC_TIMESTAMP() - INTERVAL $hours HOUR) ORDER BY c.f IS NULL DESC, c.f LIMIT 3");
        foreach ($due as $row) { if (self::openJob((int)$row['id']) === null) { Jobs::enqueue('cloudflare_snapshot', ['site_id' => (int)$row['id']], null, 0, 1); $n++; } }
        return $n;
    }

    /** Queues a read for every site (the "Refresh all sites" button). @return int how many were queued */
    public static function queueAll(?int $userId): int
    {
        $db = Database::getInstance(); $n = 0;
        foreach ($db->fetchAll('SELECT id FROM `' . $db->t('sites') . '` ORDER BY id') as $row) { if (self::openJob((int)$row['id']) === null) { Jobs::enqueue('cloudflare_snapshot', ['site_id' => (int)$row['id']], $userId, 0, 1); $n++; } }
        return $n;
    }

    private static function openJob(int $siteId): ?int
    {
        $db = Database::getInstance();
        $open = $db->fetchOne('SELECT id FROM `' . $db->t('jobs') . "` WHERE type = 'cloudflare_snapshot' AND status IN ('queued','running') AND payload = :p", ['p' => (string)json_encode(['site_id' => $siteId])]);
        return $open ? (int)$open['id'] : null;
    }
}
