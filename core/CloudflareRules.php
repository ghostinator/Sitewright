<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * Redirects at Cloudflare that Sitewright owns: rules in the zone's redirect phase whose description starts with "Sitewright: ". Add, change, switch on or off and delete.
 * Rules written by anyone else are never touched. A change is previewed first, applied on an administrator's press, refused when the rule changed at Cloudflare since it was shown, logged with the old rule and undoable.
 */
final class CloudflareRules
{
    private const PHASE = 'http_request_dynamic_redirect';
    private const PREFIX = 'Sitewright: ';
    private const CODES = [301, 302, 307, 308];
    private const KEEP_OUT = ['/wp-admin', '/wp-login.php', '/wp-json', '/xmlrpc.php', '/robots.txt', '/sitemap', '/.well-known', '/wp-cron.php'];   // paths a redirect must never swallow
    private const LABELS = ['redirect_create' => 'Add a Cloudflare redirect', 'redirect_update' => 'Change a Cloudflare redirect', 'redirect_delete' => 'Delete a Cloudflare redirect', 'redirect_toggle' => 'Switch a Cloudflare redirect on or off'];

    private static function fail(string $m, int $s = 400): never { Response::error($m, $s); }

    public static function label(string $fix): ?string { return self::LABELS[$fix] ?? null; }

    /** @return array{cf:CloudflareEdit,zone:array{id:string,name:string},host:string} */
    private static function ctx(int $siteId): array
    {
        $db = Database::getInstance(); $s = $db->fetchOne('SELECT base_url FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $siteId]) ?? Response::notFound('Site not found');
        $cf = CloudflareEdit::fromConfig() ?? self::fail('Add the Cloudflare token for changes first (Settings, Integrations).', 409);
        $host = strtolower((string)parse_url((string)$s['base_url'], PHP_URL_HOST));
        try { $z = $cf->zoneFor($host); } catch (CloudflareException $e) { self::fail($e->getMessage(), 502); }
        return ['cf' => $cf, 'zone' => $z ?? self::fail('This domain is not a zone this token can see at Cloudflare.', 409), 'host' => $host];
    }

    /** One rule as the page shows it, or null when it is not a Sitewright redirect. @return ?array<string,mixed> */
    private static function view(array $r): ?array
    {
        if (!str_starts_with((string)($r['description'] ?? ''), self::PREFIX) || ($r['action'] ?? '') !== 'redirect') { return null; }
        $p = $r['action_parameters']['from_value'] ?? []; $e = (string)($r['expression'] ?? ''); $base = ['id' => (string)($r['id'] ?? ''), 'enabled' => (bool)($r['enabled'] ?? false)];
        if (preg_match('/^\(http\.request\.uri\.path eq "([^"\\\\]*)"\)$/D', $e, $m) === 1) { $match = 'eq'; }
        elseif (preg_match('/^\(starts_with\(http\.request\.uri\.path, "([^"\\\\]*)"\)\)$/D', $e, $m) === 1) { $match = 'starts_with'; }
        else { return $base + ['complex' => true, 'description' => (string)$r['description'], 'expression' => mb_substr($e, 0, 300)]; }
        $path = $m[1];
        return $base + ['complex' => false, 'match' => $match, 'path' => $path, 'target' => (string)($p['target_url']['value'] ?? ''), 'status' => (int)($p['status_code'] ?? 301), 'keep_query' => (bool)($p['preserve_query_string'] ?? false)];
    }

    /** The Sitewright redirects now at Cloudflare. @return array{rules:list<array<string,mixed>>,zone:string} */
    public static function state(int $siteId): array
    {
        ['cf' => $cf, 'zone' => $z] = self::ctx($siteId);
        try { $ep = $cf->entrypoint($z['id'], self::PHASE); } catch (CloudflareException $e) { self::fail($e->getMessage(), 502); }
        return ['zone' => $z['name'], 'rules' => array_values(array_filter(array_map(static fn ($r) => is_array($r) ? self::view($r) : null, $ep['rules'] ?? [])))];
    }

    /** @param array<string,mixed> $in @return array{match:string,path:string,target:string,status:int,keep_query:bool,enabled:bool,expression:string,description:string} */
    public static function build(array $in, string $host): array
    {
        $match = (string)($in['match'] ?? 'eq'); if (!in_array($match, ['eq', 'starts_with'], true)) { self::fail('Match the exact address or addresses that start with it.'); }
        $path = trim((string)($in['path'] ?? '')); if ($path === '' || $path[0] !== '/' || strlen($path) > 200 || preg_match('/["\\\\\s\x00-\x1f?#]/', $path) === 1) { self::fail('The old address must start with / and have no spaces, quotes, ? or #.'); }
        if ($match === 'starts_with' && $path === '/') { self::fail('A redirect for the whole site is not made here; use Cloudflare for that.'); }
        $low = strtolower($path); foreach (self::KEEP_OUT as $k) { if (str_starts_with($low, $k)) { self::fail('Redirecting ' . $k . ' could lock you out or hide the site from search engines, so it is refused.'); } }
        $t = trim((string)($in['target'] ?? '')); if ($t !== '' && $t[0] === '/') { $t = 'https://' . $host . $t; }
        $u = parse_url($t); if ($t === '' || strlen($t) > 2000 || preg_match('/[\s"\\\\\x00-\x1f]/', $t) === 1 || !is_array($u) || !in_array($u['scheme'] ?? '', ['http', 'https'], true) || empty($u['host'])) { self::fail('The new address must be a full http(s) address or a path starting with /.'); }
        $status = (int)($in['status'] ?? 301); if (!in_array($status, self::CODES, true)) { self::fail('The status must be 301, 302, 307 or 308.'); }
        if ($match === 'eq' && strtolower((string)$u['host']) === $host && ($u['path'] ?? '/') === $path && !isset($u['query'])) { self::fail('That sends the page to itself (a redirect loop).'); }
        $expr = self::expr($match, $path);
        return ['match' => $match, 'path' => $path, 'target' => $t, 'status' => $status, 'keep_query' => ($in['keep_query'] ?? true) !== false, 'enabled' => ($in['enabled'] ?? true) !== false, 'expression' => $expr, 'description' => self::PREFIX . 'redirect ' . $path . ($match === 'starts_with' ? '*' : '')];
    }

    private static function expr(string $match, string $path): string { return $match === 'eq' ? '(http.request.uri.path eq "' . $path . '")' : '(starts_with(http.request.uri.path, "' . $path . '"))'; }

    /** The fields build() makes, from a rule as view() shows it. */
    private static function fromView(array $v): array
    {
        return ['expression' => self::expr((string)$v['match'], (string)$v['path']), 'description' => self::PREFIX . 'redirect ' . $v['path'] . ($v['match'] === 'starts_with' ? '*' : ''), 'enabled' => (bool)$v['enabled'], 'status' => (int)$v['status'], 'target' => (string)$v['target'], 'keep_query' => (bool)$v['keep_query']];
    }

    private static function rule(array $b): array
    {
        return ['action' => 'redirect', 'expression' => $b['expression'], 'description' => mb_substr($b['description'], 0, 200), 'enabled' => $b['enabled'], 'action_parameters' => ['from_value' => ['status_code' => $b['status'], 'target_url' => ['value' => $b['target']], 'preserve_query_string' => $b['keep_query']]]];
    }

    /** Previews or makes one change. action: create | update | toggle | delete; "id" is the rule, "expect" the rule as shown. @param array<string,mixed> $in @return array<string,mixed> */
    public static function edit(int $siteId, string $action, array $in, bool $preview, array $user): array
    {
        if (!in_array($action, ['create', 'update', 'toggle', 'delete'], true)) { self::fail('Unknown action.'); }
        ['cf' => $cf, 'zone' => $z, 'host' => $host] = self::ctx($siteId); $id = (string)($in['id'] ?? ''); $before = null; $after = null; $rsId = '';
        try {
            $ep = $cf->entrypoint($z['id'], self::PHASE); $rsId = (string)($ep['id'] ?? '');
            if ($action !== 'create') {
                if (preg_match('/^[a-f0-9]{32}$/D', $id) !== 1) { self::fail('Choose a rule.'); }
                $raw = null; foreach (($ep['rules'] ?? []) as $r) { if (is_array($r) && ($r['id'] ?? '') === $id) { $raw = $r; } }
                if ($raw === null) { self::fail('That rule no longer exists. Refresh and look again.', 409); }
                $before = self::view($raw); if ($before === null) { self::fail('Sitewright only changes the redirects it made (their description starts with "Sitewright: ").', 409); }
                if (($before['complex'] ?? false) && $action !== 'delete' && $action !== 'toggle') { self::fail('This rule was edited at Cloudflare into a form Sitewright does not change; change it there.', 409); }
                if (is_array($in['expect'] ?? null) && ((bool)($in['expect']['enabled'] ?? null) !== $before['enabled'] || (string)($in['expect']['target'] ?? $before['target'] ?? '') !== (string)($before['target'] ?? '') || (string)($in['expect']['path'] ?? $before['path'] ?? '') !== (string)($before['path'] ?? ''))) { self::fail('This rule changed at Cloudflare since it was shown. Refresh and look again.', 409); }
            }
            if ($action === 'create' || $action === 'update') {
                $b = self::build($in, $host); $after = $b;
                foreach (($ep['rules'] ?? []) as $r) { if (is_array($r) && ($r['id'] ?? '') !== $id && ($r['expression'] ?? '') === $b['expression']) { self::fail('A redirect rule for that address already exists at Cloudflare' . (str_starts_with((string)($r['description'] ?? ''), self::PREFIX) ? '.' : ' (written by someone else; Sitewright leaves it alone).'), 409); } }
            } elseif ($action === 'toggle') { $after = ['enabled' => !$before['enabled']] + $before; }
        } catch (CloudflareException $e) { self::fail($e->getMessage(), 502); }
        $loud = $action === 'delete' ? $before : $after; $warn = [];
        if (($loud['match'] ?? '') === 'starts_with') { $warn[] = 'This sends every address that starts with ' . $loud['path'] . ' to the new place.'; }
        if ($action === 'create' && ($after['status'] ?? 0) === 301) { $warn[] = '301 is permanent: browsers and search engines remember it, so a mistake can linger. Use 302 while testing.'; }
        $out = ['action' => $action, 'before' => $before, 'after' => $after, 'warnings' => $warn, 'zone' => $z['name']];
        if ($preview) { return $out; }
        if ($action === 'delete' && trim((string)($in['confirm'] ?? '')) !== (string)($before['path'] ?? $before['id'])) { self::fail('To delete it, type the old address exactly: ' . ($before['path'] ?? $before['id']), 400); }
        try {
            if ($action === 'create') { $r = $cf->addRule($z['id'], self::PHASE, self::rule($after)); $id = $r['rule_id']; $rsId = $r['ruleset_id']; }
            elseif ($action === 'update') { $cf->patchRule($z['id'], $rsId, $id, self::rule($after)); }
            elseif ($action === 'toggle') { $cf->patchRule($z['id'], $rsId, $id, ['enabled' => $after['enabled']]); }
            else { $cf->deleteRule($z['id'], $rsId, $id); }
        } catch (CloudflareException $e) { self::fail($e->getMessage(), 502); }
        $fix = 'redirect_' . $action; $path = (string)(($after ?? $before)['path'] ?? $id);
        Database::getInstance()->insert('cloudflare_changes', ['site_id' => $siteId, 'zone_id' => $z['id'], 'zone_name' => $z['name'], 'fix' => $fix, 'kind' => 'redirect', 'target' => mb_substr($path, 0, 80),
            'before_json' => json_encode($before), 'after_json' => json_encode(['value' => $after, 'id' => $id, 'ruleset' => $rsId, 'rules' => null]), 'user_id' => isset($user['id']) ? (int)$user['id'] : null, 'username' => mb_substr((string)($user['username'] ?? ''), 0, 100)]);
        Audit::log('cloudflare_change', isset($user['id']) ? (int)$user['id'] : null, (string)($user['username'] ?? ''), $z['name'] . ': ' . self::LABELS[$fix] . ' (' . $path . ')' . ($before !== null && isset($before['target']) ? ', was to ' . mb_substr((string)$before['target'], 0, 120) : ''));
        return ['message' => self::LABELS[$fix] . ': done on ' . $z['name'] . '. You can undo it from the list on the Sites page.'] + $out;
    }

    /** Puts a redirect change back, only while the rule is still the way Sitewright left it. */
    public static function undo(CloudflareEdit $cf, string $zone, string $fix, mixed $before, mixed $after): void
    {
        $a = is_array($after) ? $after : []; $id = (string)($a['id'] ?? ''); $rs = (string)($a['ruleset'] ?? '');
        if ($fix === 'redirect_delete') { if (!is_array($before) || ($before['complex'] ?? true)) { self::fail('That rule cannot be brought back from the log.', 409); } $cf->addRule($zone, self::PHASE, self::rule(self::fromView($before))); return; }
        $ep = $cf->entrypoint($zone, self::PHASE); $now = null; foreach (($ep['rules'] ?? []) as $r) { if (is_array($r) && ($r['id'] ?? '') === $id) { $now = self::view($r); } }
        if ($now === null) { if ($fix === 'redirect_create') { return; } self::fail('The rule no longer exists at Cloudflare, so it is left as it is.', 409); }
        $v = $a['value'] ?? []; foreach (['enabled', 'path', 'target'] as $k) { if (($now[$k] ?? null) !== ($v[$k] ?? null)) { self::fail('The rule was changed at Cloudflare since Sitewright did that, so it is left as it is.', 409); } }
        if ($fix === 'redirect_create') { $cf->deleteRule($zone, $rs, $id); return; }
        if (!is_array($before)) { self::fail('That change has no earlier rule to go back to.', 409); }
        if ($fix === 'redirect_toggle') { $cf->patchRule($zone, $rs, $id, ['enabled' => (bool)$before['enabled']]); return; }
        $cf->patchRule($zone, $rs, $id, self::rule(self::fromView($before)));
    }
}
