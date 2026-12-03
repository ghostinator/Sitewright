<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * Rules at Cloudflare that Sitewright owns: redirects, cache rules and header changes (response and request). Each is a rule whose description starts with "Sitewright: " in the zone's ruleset for that kind.
 * Add, change, switch on or off and delete. Rules written by anyone else are never touched. A change is previewed first, applied on an administrator's press, refused when the rule changed at Cloudflare since it was shown,
 * logged with the old rule and undoable. Origin, transform-URL and custom-error rules are only shown (they can take a site offline).
 */
final class CloudflareRules
{
    private const PREFIX = 'Sitewright: ';
    /** kind => [phase, action, label, wording of the rule in its description] */
    private const KINDS = [
        'redirect' => ['http_request_dynamic_redirect', 'redirect', 'Cloudflare redirect', 'redirect'],
        'cache' => ['http_request_cache_settings', 'set_cache_settings', 'Cloudflare cache rule', 'cache'],
        'respheader' => ['http_response_headers_transform', 'rewrite', 'Cloudflare response header', 'response header'],
        'reqheader' => ['http_request_late_transform', 'rewrite', 'Cloudflare request header', 'request header'],
    ];
    private const CODES = [301, 302, 307, 308];
    private const KEEP_OUT = ['/wp-admin', '/wp-login.php', '/wp-json', '/xmlrpc.php', '/robots.txt', '/sitemap', '/.well-known', '/wp-cron.php'];   // paths a redirect must never swallow
    private const NEVER_CACHE = ['/wp-admin', '/wp-login.php', '/wp-json', '/xmlrpc.php', '/wp-cron.php', '/cart', '/checkout', '/my-account', '/account', '/login', '/admin', '/basket', '/wc-api'];   // paths that must never be cached for everyone
    private const BAD_HEADERS = ['host', 'cookie', 'set-cookie', 'authorization', 'content-length', 'content-encoding', 'content-type', 'transfer-encoding', 'connection', 'upgrade', 'location', 'x-forwarded-for', 'x-forwarded-host', 'x-forwarded-proto', 'strict-transport-security'];

    private static function fail(string $m, int $s = 400): never { Response::error($m, $s); }

    /** @return list<string> */
    public static function kinds(): array { return array_keys(self::KINDS); }

    public static function label(string $fix): ?string
    {
        [$k, $a] = array_pad(explode('_', $fix, 2), 2, ''); if (!isset(self::KINDS[$k])) { return null; }
        return ['create' => 'Add a ', 'update' => 'Change a ', 'delete' => 'Delete a ', 'toggle' => 'Switch on or off a '][$a] ?? null ? (['create' => 'Add a ', 'update' => 'Change a ', 'delete' => 'Delete a ', 'toggle' => 'Switch on or off a '][$a] . self::KINDS[$k][2]) : null;
    }

    private static function spec(string $kind): array { return self::KINDS[$kind] ?? self::fail('Unknown kind of rule.'); }

    /** @return array{cf:CloudflareEdit,zone:array{id:string,name:string},host:string} */
    private static function ctx(int $siteId): array
    {
        $db = Database::getInstance(); $s = $db->fetchOne('SELECT base_url FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $siteId]) ?? Response::notFound('Site not found');
        $cf = CloudflareEdit::fromConfig() ?? self::fail('Add the Cloudflare token for changes first (Settings, Integrations).', 409);
        $host = strtolower((string)parse_url((string)$s['base_url'], PHP_URL_HOST));
        try { $z = $cf->zoneFor($host); } catch (CloudflareException $e) { self::fail($e->getMessage(), 502); }
        return ['cf' => $cf, 'zone' => $z ?? self::fail('This domain is not a zone this token can see at Cloudflare.', 409), 'host' => $host];
    }

    private static function expr(string $match, string $path): string
    {
        return $match === 'all' ? '(true)' : ($match === 'eq' ? '(http.request.uri.path eq "' . $path . '")' : '(starts_with(http.request.uri.path, "' . $path . '"))');
    }

    /** One rule as the page shows it, or null when it is not a Sitewright rule of this kind. @return ?array<string,mixed> */
    private static function view(string $kind, array $r): ?array
    {
        [, $action] = self::spec($kind);
        if (!str_starts_with((string)($r['description'] ?? ''), self::PREFIX) || ($r['action'] ?? '') !== $action) { return null; }
        $e = (string)($r['expression'] ?? ''); $base = ['id' => (string)($r['id'] ?? ''), 'enabled' => (bool)($r['enabled'] ?? false)];
        $path = '';
        if ($e === '(true)') { $match = 'all'; }
        elseif (preg_match('/^\(http\.request\.uri\.path eq "([^"\\\\]*)"\)$/D', $e, $m) === 1) { $match = 'eq'; $path = $m[1]; }
        elseif (preg_match('/^\(starts_with\(http\.request\.uri\.path, "([^"\\\\]*)"\)\)$/D', $e, $m) === 1) { $match = 'starts_with'; $path = $m[1]; }
        else { return $base + ['complex' => true, 'description' => (string)$r['description'], 'expression' => mb_substr($e, 0, 300)]; }
        $p = is_array($r['action_parameters'] ?? null) ? $r['action_parameters'] : []; $d = null;
        if ($kind === 'redirect') { $f = $p['from_value'] ?? []; $d = ['target' => (string)($f['target_url']['value'] ?? ''), 'status' => (int)($f['status_code'] ?? 301), 'keep_query' => (bool)($f['preserve_query_string'] ?? false)]; }
        elseif ($kind === 'cache') {
            $d = ['mode' => ($p['cache'] ?? true) === false ? 'bypass' : 'cache', 'edge_ttl' => isset($p['edge_ttl']['default']) ? (int)$p['edge_ttl']['default'] : null, 'browser_ttl' => isset($p['browser_ttl']['default']) ? (int)$p['browser_ttl']['default'] : null];
            if (isset($p['edge_ttl']) && ($p['edge_ttl']['mode'] ?? '') !== 'override_origin' || isset($p['browser_ttl']) && ($p['browser_ttl']['mode'] ?? '') !== 'override_origin' || array_diff(array_keys($p), ['cache', 'edge_ttl', 'browser_ttl'])) { $d = null; }
        } else {
            $h = $p['headers'] ?? []; if (is_array($h) && count($h) === 1) { $name = (string)array_key_first($h); $x = $h[$name]; $op = (string)($x['operation'] ?? ''); if (in_array($op, ['set', 'remove'], true) && !isset($x['expression'])) { $d = ['op' => $op, 'name' => $name, 'value' => $op === 'set' ? (string)($x['value'] ?? '') : '']; } }
        }
        return $d === null ? $base + ['complex' => true, 'description' => (string)$r['description'], 'expression' => mb_substr($e, 0, 300)] : $base + ['complex' => false, 'match' => $match, 'path' => $path] + $d;
    }

    /** The rules of this kind that Sitewright made, as they are at Cloudflare now. @return array{rules:list<array<string,mixed>>,zone:string,kind:string} */
    public static function state(int $siteId, string $kind = 'redirect'): array
    {
        $phase = self::spec($kind)[0]; ['cf' => $cf, 'zone' => $z] = self::ctx($siteId);
        try { $ep = $cf->entrypoint($z['id'], $phase); } catch (CloudflareException $e) { self::fail($e->getMessage(), 502); }
        return ['zone' => $z['name'], 'kind' => $kind, 'rules' => array_values(array_filter(array_map(static fn ($r) => is_array($r) ? self::view($kind, $r) : null, $ep['rules'] ?? [])))];
    }

    /** Checks the form's fields and returns the rule's view (without id). @param array<string,mixed> $in @return array<string,mixed> */
    public static function build(string $kind, array $in, string $host): array
    {
        self::spec($kind); $match = (string)($in['match'] ?? 'eq'); if (!in_array($match, $kind === 'redirect' ? ['eq', 'starts_with'] : ['eq', 'starts_with', 'all'], true)) { self::fail('Match the exact address, addresses that start with it' . ($kind === 'redirect' ? '.' : ', or everything.')); }
        $path = '';
        if ($match !== 'all') {
            $path = trim((string)($in['path'] ?? '')); if ($path === '' || $path[0] !== '/' || strlen($path) > 200 || preg_match('/["\\\\\s\x00-\x1f?#]/', $path) === 1) { self::fail('The address must start with / and have no spaces, quotes, ? or #.'); }
            if ($match === 'starts_with' && $path === '/') { self::fail('Use "everything" for the whole site.'); }
        }
        $v = ['enabled' => ($in['enabled'] ?? true) !== false, 'match' => $match, 'path' => $path, 'complex' => false]; $low = strtolower($path);
        if ($kind === 'redirect') {
            if ($match === 'all') { self::fail('A redirect for the whole site is not made here; use Cloudflare for that.'); }
            foreach (self::KEEP_OUT as $k) { if (str_starts_with($low, $k)) { self::fail('Redirecting ' . $k . ' could lock you out or hide the site from search engines, so it is refused.'); } }
            $t = trim((string)($in['target'] ?? '')); if ($t !== '' && $t[0] === '/') { $t = 'https://' . $host . $t; }
            $u = parse_url($t); if ($t === '' || strlen($t) > 2000 || preg_match('/[\s"\\\\\x00-\x1f]/', $t) === 1 || !is_array($u) || !in_array($u['scheme'] ?? '', ['http', 'https'], true) || empty($u['host'])) { self::fail('The new address must be a full http(s) address or a path starting with /.'); }
            $status = (int)($in['status'] ?? 301); if (!in_array($status, self::CODES, true)) { self::fail('The status must be 301, 302, 307 or 308.'); }
            if ($match === 'eq' && strtolower((string)$u['host']) === $host && ($u['path'] ?? '/') === $path && !isset($u['query'])) { self::fail('That sends the page to itself (a redirect loop).'); }
            return $v + ['target' => $t, 'status' => $status, 'keep_query' => ($in['keep_query'] ?? true) !== false];
        }
        if ($kind === 'cache') {
            $mode = (string)($in['mode'] ?? 'bypass'); if (!in_array($mode, ['bypass', 'cache'], true)) { self::fail('Choose to bypass the cache or to cache.'); }
            $ttl = static function ($x, string $what): ?int { if ($x === null || $x === '' || (int)$x === 0) { return null; } if (!is_numeric($x) || (int)$x < 60 || (int)$x > 31536000) { self::fail('The ' . $what . ' time must be between 60 seconds and one year.'); } return (int)$x; };
            $edge = $mode === 'cache' ? $ttl($in['edge_ttl'] ?? null, 'Cloudflare cache') : null; $browser = $mode === 'cache' ? $ttl($in['browser_ttl'] ?? null, 'browser cache') : null;
            if ($mode === 'cache') {
                if ($match === 'all') { self::fail('Caching everything is not made here (it would cache logins, carts and admin pages); choose an address.'); }
                foreach (self::NEVER_CACHE as $k) { if (str_starts_with($low, $k)) { self::fail('Caching ' . $k . ' would show one visitor\'s page to others, so it is refused. Bypass is fine there.'); } }
            }
            return $v + ['mode' => $mode, 'edge_ttl' => $edge, 'browser_ttl' => $browser];
        }
        $op = (string)($in['op'] ?? 'set'); if (!in_array($op, ['set', 'remove'], true)) { self::fail('Set or remove the header.'); }
        $name = trim((string)($in['name'] ?? '')); if (preg_match('/^[A-Za-z0-9-]{1,60}$/D', $name) !== 1) { self::fail('A header name has letters, digits and dashes only.'); }
        $ln = strtolower($name); if (in_array($ln, self::BAD_HEADERS, true) || str_starts_with($ln, 'cf-')) { self::fail($ln === 'strict-transport-security' ? 'HSTS is on hold: it is set from Cloudflare\'s own setting when you decide, not by a rule.' : 'Sitewright does not change the ' . $name . ' header; it can break logins, caching or the connection.'); }
        $val = (string)($in['value'] ?? ''); if ($op === 'set' && ($val === '' || mb_strlen($val) > 500 || preg_match('/[\x00-\x1f\x7f]/', $val) === 1)) { self::fail('A header value is 1 to 500 characters on one line.'); }
        return $v + ['op' => $op, 'name' => $name, 'value' => $op === 'set' ? $val : ''];
    }

    private static function description(string $kind, array $v): string
    {
        $what = $kind === 'redirect' || $kind === 'cache' ? self::KINDS[$kind][3] . ' ' . ($v['match'] === 'all' ? 'everything' : $v['path'] . ($v['match'] === 'starts_with' ? '*' : '')) : self::KINDS[$kind][3] . ' ' . $v['name'] . ($v['match'] === 'all' ? '' : ' on ' . $v['path'] . ($v['match'] === 'starts_with' ? '*' : ''));
        return mb_substr(self::PREFIX . $what, 0, 200);
    }

    /** The rule as Cloudflare wants it, from a view. */
    private static function rule(string $kind, array $v): array
    {
        $r = ['action' => self::KINDS[$kind][1], 'expression' => self::expr($v['match'], $v['path']), 'description' => self::description($kind, $v), 'enabled' => (bool)$v['enabled']];
        if ($kind === 'redirect') { $r['action_parameters'] = ['from_value' => ['status_code' => (int)$v['status'], 'target_url' => ['value' => $v['target']], 'preserve_query_string' => (bool)$v['keep_query']]]; }
        elseif ($kind === 'cache') {
            $p = ['cache' => $v['mode'] === 'cache']; if ($v['edge_ttl'] !== null) { $p['edge_ttl'] = ['mode' => 'override_origin', 'default' => (int)$v['edge_ttl']]; } if ($v['browser_ttl'] !== null) { $p['browser_ttl'] = ['mode' => 'override_origin', 'default' => (int)$v['browser_ttl']]; }
            $r['action_parameters'] = $p;
        } else { $r['action_parameters'] = ['headers' => [$v['name'] => $v['op'] === 'set' ? ['operation' => 'set', 'value' => $v['value']] : ['operation' => 'remove']]]; }
        return $r;
    }

    private static function same(array $a, array $b): bool { unset($a['id'], $b['id']); ksort($a); ksort($b); return $a == $b; }

    /** Previews or makes one change. action: create | update | toggle | delete; "id" is the rule, "expect" the rule as shown. @param array<string,mixed> $in @return array<string,mixed> */
    public static function edit(int $siteId, string $kind, string $action, array $in, bool $preview, array $user): array
    {
        [$phase, , $label] = self::spec($kind);
        if (!in_array($action, ['create', 'update', 'toggle', 'delete'], true)) { self::fail('Unknown action.'); }
        ['cf' => $cf, 'zone' => $z, 'host' => $host] = self::ctx($siteId); $id = (string)($in['id'] ?? ''); $before = null; $after = null; $rsId = '';
        try {
            $ep = $cf->entrypoint($z['id'], $phase); $rsId = (string)($ep['id'] ?? '');
            if ($action !== 'create') {
                if (preg_match('/^[a-f0-9]{32}$/D', $id) !== 1) { self::fail('Choose a rule.'); }
                $raw = null; foreach (($ep['rules'] ?? []) as $r) { if (is_array($r) && ($r['id'] ?? '') === $id) { $raw = $r; } }
                if ($raw === null) { self::fail('That rule no longer exists. Refresh and look again.', 409); }
                $before = self::view($kind, $raw); if ($before === null) { self::fail('Sitewright only changes the rules it made (their description starts with "Sitewright: ").', 409); }
                if (($before['complex'] ?? false) && !in_array($action, ['delete', 'toggle'], true)) { self::fail('This rule was edited at Cloudflare into a form Sitewright does not change; change it there.', 409); }
                if (is_array($in['expect'] ?? null) && !self::same(array_intersect_key($before, $in['expect']), array_diff_key($in['expect'], ['id' => 1]) + ['id' => 0])) { self::fail('This rule changed at Cloudflare since it was shown. Refresh and look again.', 409); }
            }
            if ($action === 'create' || $action === 'update') {
                $after = self::build($kind, $in, $host); $expr = self::expr($after['match'], $after['path']);
                foreach (($ep['rules'] ?? []) as $r) {
                    if (!is_array($r) || ($r['id'] ?? '') === $id || ($r['expression'] ?? '') !== $expr) { continue; }
                    $mine = self::view($kind, $r);
                    if ($kind === 'respheader' || $kind === 'reqheader') { if ($mine === null || ($mine['name'] ?? '') === '' || strtolower((string)$mine['name']) !== strtolower($after['name'])) { continue; } }
                    self::fail('A ' . strtolower($label) . ' for that already exists at Cloudflare' . (str_starts_with((string)($r['description'] ?? ''), self::PREFIX) ? '.' : ' (written by someone else; Sitewright leaves it alone).'), 409);
                }
            } elseif ($action === 'toggle') { $after = ['enabled' => !$before['enabled']] + $before; }
        } catch (CloudflareException $e) { self::fail($e->getMessage(), 502); }
        $loud = $action === 'delete' ? $before : $after; $warn = [];
        if (($loud['match'] ?? '') === 'starts_with' && $kind === 'redirect') { $warn[] = 'This sends every address that starts with ' . $loud['path'] . ' to the new place.'; }
        if (($loud['match'] ?? '') === 'all' && $kind !== 'redirect') { $warn[] = 'This applies to every request to the site.'; }
        if ($action === 'create' && $kind === 'redirect' && ($after['status'] ?? 0) === 301) { $warn[] = '301 is permanent: browsers and search engines remember it, so a mistake can linger. Use 302 while testing.'; }
        if ($kind === 'cache' && ($after['mode'] ?? '') === 'cache' && $action !== 'delete') { $warn[] = 'Everyone gets the cached copy until it expires; purge the cache at Cloudflare after you change the page. Only use this for pages that are the same for every visitor.'; }
        if ($kind === 'cache' && ($after['mode'] ?? '') === 'bypass' && ($after['match'] ?? '') === 'all' && $action !== 'delete') { $warn[] = 'Nothing will be cached at Cloudflare: the site will be slower and the server busier.'; }
        $out = ['action' => $action, 'kind' => $kind, 'before' => $before, 'after' => $after, 'warnings' => $warn, 'zone' => $z['name']];
        if ($preview) { return $out; }
        $key = (string)($before['path'] ?? '') !== '' ? (string)$before['path'] : (string)($before['name'] ?? $before['id'] ?? '');
        if ($action === 'delete' && trim((string)($in['confirm'] ?? '')) !== $key) { self::fail('To delete it, type this exactly: ' . $key, 400); }
        try {
            $rule = $after !== null && $action !== 'toggle' ? self::rule($kind, $after) : null;
            if ($action === 'create') { $r = $cf->addRule($z['id'], $phase, $rule); $id = $r['rule_id']; $rsId = $r['ruleset_id']; }
            elseif ($action === 'update') { $cf->patchRule($z['id'], $rsId, $id, $rule); }
            elseif ($action === 'toggle') { $cf->patchRule($z['id'], $rsId, $id, ['enabled' => $after['enabled']]); }
            else { $cf->deleteRule($z['id'], $rsId, $id); }
        } catch (CloudflareException $e) { self::fail($e->getMessage(), 502); }
        $fix = $kind . '_' . $action; $what = (string)(($after ?? $before)['path'] ?? '') !== '' ? (string)(($after ?? $before)['path']) : (string)(($after ?? $before)['name'] ?? $id);
        Database::getInstance()->insert('cloudflare_changes', ['site_id' => $siteId, 'zone_id' => $z['id'], 'zone_name' => $z['name'], 'fix' => $fix, 'kind' => $kind === 'redirect' ? 'redirect' : 'rule', 'target' => mb_substr($what, 0, 80),
            'before_json' => json_encode($before), 'after_json' => json_encode(['value' => $after, 'id' => $id, 'ruleset' => $rsId, 'rules' => null]), 'user_id' => isset($user['id']) ? (int)$user['id'] : null, 'username' => mb_substr((string)($user['username'] ?? ''), 0, 100)]);
        Audit::log('cloudflare_change', isset($user['id']) ? (int)$user['id'] : null, (string)($user['username'] ?? ''), $z['name'] . ': ' . self::label($fix) . ' (' . $what . ')' . ($before !== null && !($before['complex'] ?? false) ? ', was ' . mb_substr(json_encode(array_diff_key($before, ['id' => 1, 'complex' => 1])), 0, 160) : ''));
        return ['message' => self::label($fix) . ': done on ' . $z['name'] . '. You can undo it from the list on the Sites page.'] + $out;
    }

    /** Puts a rule change back, only while the rule is still the way Sitewright left it. */
    public static function undo(CloudflareEdit $cf, string $zone, string $fix, mixed $before, mixed $after): void
    {
        [$kind, $action] = array_pad(explode('_', $fix, 2), 2, ''); $phase = self::spec($kind)[0];
        $a = is_array($after) ? $after : []; $id = (string)($a['id'] ?? ''); $rs = (string)($a['ruleset'] ?? '');
        if ($action === 'delete') { if (!is_array($before) || ($before['complex'] ?? true)) { self::fail('That rule cannot be brought back from the log.', 409); } $cf->addRule($zone, $phase, self::rule($kind, $before)); return; }
        $ep = $cf->entrypoint($zone, $phase); $now = null; foreach (($ep['rules'] ?? []) as $r) { if (is_array($r) && ($r['id'] ?? '') === $id) { $now = self::view($kind, $r); } }
        if ($now === null) { if ($action === 'create') { return; } self::fail('The rule no longer exists at Cloudflare, so it is left as it is.', 409); }
        if (!is_array($a['value'] ?? null) || !self::same($now, ['id' => $id] + $a['value'])) { self::fail('The rule was changed at Cloudflare since Sitewright did that, so it is left as it is.', 409); }
        if ($action === 'create') { $cf->deleteRule($zone, $rs, $id); return; }
        if (!is_array($before)) { self::fail('That change has no earlier rule to go back to.', 409); }
        if ($action === 'toggle') { $cf->patchRule($zone, $rs, $id, ['enabled' => (bool)$before['enabled']]); return; }
        $cf->patchRule($zone, $rs, $id, self::rule($kind, $before));
    }

    /**
     * Every redirect at Cloudflare across the whole account, read live (GET only): one row per redirect rule, redirect-type page rule or zone, so domains that are not
     * sites in Sitewright show up too. `site` is the Sitewright site name when the zone is one of its sites.
     * @return list<array{zone:string,site:?string,kind:string,what:string,when:string,to:string,enabled:bool}>
     */
    public static function everywhere(CloudflareEdit $cf): array
    {
        $db = Database::getInstance(); $mine = [];
        foreach ($db->fetchAll('SELECT s.name, c.zone_name FROM `' . $db->t('cloudflare_snapshot') . '` c JOIN `' . $db->t('sites') . '` s ON s.id = c.site_id WHERE c.zone_name IS NOT NULL') as $r) { $mine[(string)$r['zone_name']] = (string)$r['name']; }
        $zones = [];
        for ($pg = 1; $pg <= 10; $pg++) { $chunk = (array)$cf->read('/zones?per_page=50&page=' . $pg); foreach ($chunk as $z) { if (is_array($z) && preg_match('/^[a-f0-9]{32}$/D', (string)($z['id'] ?? '')) === 1) { $zones[] = [(string)$z['id'], (string)($z['name'] ?? '')]; } } if (count($chunk) < 50) { break; } }
        $out = [];
        foreach ($zones as [$id, $name]) {
            $site = $mine[$name] ?? null; $n0 = count($out);
            try {
                $ep = $cf->read('/zones/' . $id . '/rulesets/phases/http_request_dynamic_redirect/entrypoint');
                foreach (is_array($ep['rules'] ?? null) ? $ep['rules'] : [] as $r) {
                    $to = $r['action_parameters']['from_value']['target_url']['value'] ?? $r['action_parameters']['from_value']['target_url']['expression'] ?? '';
                    $out[] = ['zone' => $name, 'site' => $site, 'kind' => 'rule', 'what' => mb_substr((string)($r['description'] ?? ''), 0, 200), 'when' => mb_substr((string)($r['expression'] ?? ''), 0, 300), 'to' => mb_substr((string)$to, 0, 300), 'enabled' => ($r['enabled'] ?? true) !== false];
                }
                foreach ((array)$cf->read('/zones/' . $id . '/pagerules') as $p) {
                    foreach ((array)($p['actions'] ?? []) as $a) { if (in_array($a['id'] ?? '', ['forwarding_url', 'forward_url'], true)) { $out[] = ['zone' => $name, 'site' => $site, 'kind' => 'page rule', 'what' => 'Page rule', 'when' => (string)($p['targets'][0]['constraint']['value'] ?? ''), 'to' => (string)($a['value']['url'] ?? ''), 'enabled' => ($p['status'] ?? '') === 'active']; } }
                }
            } catch (CloudflareException $e) { $out[] = ['zone' => $name, 'site' => $site, 'kind' => 'error', 'what' => 'Not read: ' . mb_substr($e->getMessage(), 0, 200), 'when' => '', 'to' => '', 'enabled' => false]; continue; }
            if (count($out) === $n0) { $out[] = ['zone' => $name, 'site' => $site, 'kind' => 'none', 'what' => '', 'when' => '', 'to' => '', 'enabled' => true]; }
        }
        return $out;
    }
}
