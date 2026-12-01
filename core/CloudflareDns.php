<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * Add, change and delete DNS records of a site's Cloudflare zone (A, AAAA, CNAME, TXT, MX; other types are shown but left alone).
 * Every change is checked first and previewed, applied only on an administrator's press, refused when the record changed at Cloudflare since it was shown, logged with the old record and undoable.
 * Deleting needs the record's name typed back.
 */
final class CloudflareDns
{
    public const TYPES = ['A', 'AAAA', 'CNAME', 'TXT', 'MX'];
    private const LABELS = ['dns_create' => 'Add a DNS record', 'dns_update' => 'Change a DNS record', 'dns_delete' => 'Delete a DNS record'];
    private const HOST = '/^(?=.{1,253}$)([A-Za-z0-9_]([A-Za-z0-9_-]{0,61}[A-Za-z0-9_])?\.)*[A-Za-z0-9_]([A-Za-z0-9_-]{0,61}[A-Za-z0-9_])?$/D';

    private static function fail(string $m, int $s = 400): never { Response::error($m, $s); }

    public static function label(string $fix): ?string { return self::LABELS[$fix] ?? null; }

    /** The record's name as a full name inside the zone ("@" or empty is the zone itself). */
    public static function fullName(string $in, string $zone): string
    {
        $n = strtolower(rtrim(trim($in), '.')); $zone = strtolower($zone);
        if ($n === '' || $n === '@' || $n === $zone) { return $zone; }
        if (str_ends_with($n, '.' . $zone)) { return $n; }
        if (str_contains($n, ' ')) { self::fail('A name cannot contain spaces.'); }
        return $n . '.' . $zone;
    }

    /** Checks the fields and returns the record as Cloudflare wants it. @param array<string,mixed> $in @return array{type:string,name:string,content:string,ttl:int,proxied:?bool,priority:?int,comment:string} */
    public static function build(array $in, string $zone): array
    {
        $type = strtoupper(trim((string)($in['type'] ?? ''))); if (!in_array($type, self::TYPES, true)) { self::fail('The type must be one of ' . implode(', ', self::TYPES) . '.'); }
        $name = self::fullName((string)($in['name'] ?? ''), $zone);
        if ($name !== $zone && !str_ends_with($name, '.' . $zone)) { self::fail('The name must be inside ' . $zone . '.'); }
        if (preg_match(self::HOST, $name) !== 1 && !($type === 'TXT' && strlen($name) <= 253)) { self::fail('"' . mb_substr($name, 0, 80) . '" is not a valid name.'); }
        $c = trim((string)($in['content'] ?? '')); $prio = null;
        if ($type === 'A') { if (filter_var($c, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) { self::fail('An A record needs an IPv4 address.'); } }
        elseif ($type === 'AAAA') { if (filter_var($c, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) { self::fail('An AAAA record needs an IPv6 address.'); } }
        elseif ($type === 'CNAME' || $type === 'MX') {
            $c = rtrim(strtolower($c), '.'); if (preg_match(self::HOST, $c) !== 1) { self::fail('A ' . $type . ' record needs a host name, such as mail.example.com.'); }
            if ($type === 'CNAME' && $c === $name) { self::fail('A CNAME cannot point at itself.'); }
            if ($type === 'CNAME' && $name === $zone) { self::fail('The bare domain cannot be a CNAME; use an A record, or have Cloudflare flatten it.'); }
            if ($type === 'MX') { $p = $in['priority'] ?? null; if (!is_numeric($p) || (int)$p < 0 || (int)$p > 65535) { self::fail('A mail (MX) record needs a priority between 0 and 65535.'); } $prio = (int)$p; }
        } else { if ($c === '' || mb_strlen($c) > 2048) { self::fail('A TXT record needs text of 1 to 2048 characters.'); } if (preg_match('/[\x00-\x08\x0B-\x1F]/', $c) === 1) { self::fail('The text has control characters.'); } }
        $proxiable = in_array($type, ['A', 'AAAA', 'CNAME'], true); $proxied = $proxiable ? (($in['proxied'] ?? false) === true) : null;
        $ttl = $proxied === true ? 1 : (int)($in['ttl'] ?? 1); if ($ttl !== 1 && ($ttl < 60 || $ttl > 86400)) { self::fail('The time to live is "auto" or between 60 and 86400 seconds.'); }
        $comment = mb_substr(trim((string)($in['comment'] ?? '')), 0, 100);
        return ['type' => $type, 'name' => $name, 'content' => $c, 'ttl' => $ttl, 'proxied' => $proxied, 'priority' => $prio, 'comment' => $comment];
    }

    /** The parts of a record that matter for "did it change since it was shown". @return array<string,mixed> */
    private static function essence(array $r): array
    {
        return ['type' => strtoupper((string)($r['type'] ?? '')), 'name' => strtolower((string)($r['name'] ?? '')), 'content' => trim((string)($r['content'] ?? ''), '"') , 'ttl' => (int)($r['ttl'] ?? 1), 'proxied' => ($r['proxied'] ?? null) === null ? null : (bool)$r['proxied'], 'priority' => isset($r['priority']) ? (int)$r['priority'] : null, 'comment' => (string)($r['comment'] ?? '')];
    }

    /** @return array{cf:CloudflareEdit,zone:array{id:string,name:string}} */
    private static function zone(int $siteId): array
    {
        $db = Database::getInstance(); $s = $db->fetchOne('SELECT base_url FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $siteId]) ?? Response::notFound('Site not found');
        $cf = CloudflareEdit::fromConfig() ?? self::fail('Add the Cloudflare token for changes first (Settings, Integrations).', 409);
        try { $z = $cf->zoneFor((string)parse_url((string)$s['base_url'], PHP_URL_HOST)); } catch (CloudflareException $e) { self::fail($e->getMessage(), 502); }
        return ['cf' => $cf, 'zone' => $z ?? self::fail('This domain is not a zone this token can see at Cloudflare.', 409)];
    }

    /**
     * Previews or makes one change. action: create | update | delete. For update and delete, "id" is the record and "expect" is the record as the page showed it.
     * @param array<string,mixed> $in @return array<string,mixed>
     */
    public static function edit(int $siteId, string $action, array $in, bool $preview, array $user): array
    {
        if (!in_array($action, ['create', 'update', 'delete'], true)) { self::fail('Unknown action.'); }
        ['cf' => $cf, 'zone' => $zone] = self::zone($siteId); $zid = $zone['id']; $before = null; $after = null; $id = (string)($in['id'] ?? '');
        try {
            if ($action !== 'create') {
                if (preg_match('/^[a-f0-9]{32}$/D', $id) !== 1) { self::fail('Choose a record.'); }
                $cur = $cf->read('/zones/' . $zid . '/dns_records/' . $id); if (!is_array($cur)) { self::fail('That record no longer exists. Refresh and look again.', 409); }
                if (!in_array(strtoupper((string)($cur['type'] ?? '')), self::TYPES, true)) { self::fail('Sitewright does not change ' . ($cur['type'] ?? '') . ' records; use Cloudflare for those.', 409); }
                $before = self::essence($cur);
                if (is_array($in['expect'] ?? null) && self::essence($in['expect']) !== $before) { self::fail('This record changed at Cloudflare since it was shown. Refresh and look again.', 409); }
            }
            if ($action !== 'delete') {
                $after = self::build($in + ($before !== null ? ['type' => $before['type']] : []), $zone['name']);
                if ($action === 'update' && $before !== null && $after['type'] !== $before['type']) { self::fail('The type of a record cannot be changed; add a new one and delete this one.'); }
                $dup = self::duplicate($cf, $zid, $after, $id); if ($dup !== null) { self::fail($dup, 409); }
            }
        } catch (CloudflareException $e) { self::fail($e->getMessage(), 502); }
        $warn = self::warnings($action, $before, $after, $zone['name']);
        $out = ['action' => $action, 'before' => $before, 'after' => $after, 'warnings' => $warn, 'zone' => $zone['name'], 'same' => $action === 'update' && $before === ($after === null ? null : self::essence($after))];
        if ($preview) { return $out; }
        if ($out['same']) { self::fail('Nothing to change: the record already says that.', 409); }
        if ($action === 'delete' && strtolower(trim((string)($in['confirm'] ?? ''))) !== (string)$before['name']) { self::fail('To delete it, type the record name exactly: ' . $before['name'], 400); }
        try {
            if ($action === 'create') { $id = (string)($cf->dnsCreate($zid, $after + ['comment' => $after['comment'] !== '' ? $after['comment'] : 'Sitewright'])['id'] ?? ''); }
            elseif ($action === 'update') { $cf->dnsUpdate($zid, $id, $after); }
            else { $cf->dnsDelete($zid, $id); }
        } catch (CloudflareException $e) { self::fail($e->getMessage(), 502); }
        $fix = 'dns_' . $action; $name = (string)(($after ?? $before)['name'] ?? '');
        Database::getInstance()->insert('cloudflare_changes', ['site_id' => $siteId, 'zone_id' => $zid, 'zone_name' => $zone['name'], 'fix' => $fix, 'kind' => 'dns', 'target' => mb_substr($name, 0, 80),
            'before_json' => json_encode($before), 'after_json' => json_encode(['value' => $after === null ? null : self::essence($after), 'id' => $id, 'rules' => null]), 'user_id' => isset($user['id']) ? (int)$user['id'] : null, 'username' => mb_substr((string)($user['username'] ?? ''), 0, 100)]);
        Audit::log('cloudflare_change', isset($user['id']) ? (int)$user['id'] : null, (string)($user['username'] ?? ''), $zone['name'] . ': ' . self::LABELS[$fix] . ' (' . ($after['type'] ?? $before['type']) . ' ' . $name . ')' . ($before !== null ? ', was ' . mb_substr((string)$before['content'], 0, 120) : ''));
        return ['message' => self::LABELS[$fix] . ': done on ' . $zone['name'] . '. You can undo it from the list on the Sites page.'] + $out;
    }

    /** A sentence when the new record clashes with one that is there, else null. */
    private static function duplicate(CloudflareEdit $cf, string $zid, array $rec, string $selfId): ?string
    {
        $same = array_filter((array)$cf->read('/zones/' . $zid . '/dns_records?per_page=100&name=' . rawurlencode($rec['name'])), static fn ($r) => is_array($r) && ($r['id'] ?? '') !== $selfId);
        foreach ($same as $r) {
            $t = strtoupper((string)($r['type'] ?? ''));
            if ($rec['type'] === 'CNAME' || $t === 'CNAME') { return 'There is already a ' . $t . ' record named ' . $rec['name'] . '; a CNAME cannot share its name with any other record.'; }
            if ($t === $rec['type'] && trim((string)($r['content'] ?? ''), '"') === $rec['content'] && ($rec['type'] !== 'MX' || (int)($r['priority'] ?? -1) === $rec['priority'])) { return 'That exact record already exists.'; }
            if ($rec['type'] === 'TXT' && $t === 'TXT' && stripos($rec['content'], 'v=spf1') === 0 && stripos(trim((string)($r['content'] ?? ''), '"'), 'v=spf1') === 0) { return 'There is already an SPF record; a domain may have only one. Use "Edit DMARC and SPF" to change it.'; }
        }
        return null;
    }

    /** Things worth a second look, not reasons to refuse. @return list<string> */
    private static function warnings(string $action, ?array $before, ?array $after, string $zone): array
    {
        $w = []; $r = $after ?? $before ?? []; $name = (string)($r['name'] ?? ''); $type = (string)($r['type'] ?? '');
        if ($action === 'delete') {
            if ($name === $zone && in_array($type, ['A', 'AAAA', 'MX'], true)) { $w[] = 'This record is for the bare domain; deleting it can take the site or its mail offline.'; }
            if ($type === 'TXT' && (stripos((string)($before['content'] ?? ''), 'v=spf1') === 0 || str_starts_with($name, '_dmarc.'))) { $w[] = 'This is part of the domain\'s e-mail protection (SPF or DMARC).'; }
            if (($before['proxied'] ?? false) === true) { $w[] = 'This record is proxied by Cloudflare; the site stops answering on this name once it is gone.'; }
        }
        if ($action !== 'delete' && $after !== null) {
            if ($type === 'TXT' && str_starts_with($name, '_dmarc.')) { $w[] = 'This is the DMARC record; "Edit DMARC and SPF" checks its fields.'; }
            if (in_array($type, ['A', 'AAAA'], true) && $after['proxied'] === false && ($name === $zone || str_starts_with($name, 'www.'))) { $w[] = 'Not proxied: visitors reach your server directly, so its address is public and Cloudflare\'s protection does not apply.'; }
            if ($type === 'A' && preg_match('/^(10\.|127\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.|0\.|169\.254\.)/', $after['content']) === 1) { $w[] = 'This is a private address; nobody outside your network can reach it.'; }
            if ($action === 'update' && $before !== null && $before['proxied'] !== $after['proxied']) { $w[] = $after['proxied'] ? 'Turning the proxy on changes who answers for this name (Cloudflare instead of your server).' : 'Turning the proxy off exposes the server address.'; }
        }
        return $w;
    }

    /** Puts a DNS change back, only while the record still says what Sitewright left. */
    public static function undo(CloudflareEdit $cf, string $zone, string $fix, mixed $before, mixed $after): void
    {
        $a = is_array($after) ? $after : []; $id = (string)($a['id'] ?? '');
        if ($fix === 'dns_delete') {
            if (!is_array($before)) { self::fail('That change has no record to bring back.', 409); }
            $cf->dnsCreate($zone, ['type' => $before['type'], 'name' => $before['name'], 'content' => $before['content'], 'ttl' => $before['ttl'], 'proxied' => $before['proxied'], 'priority' => $before['priority'], 'comment' => $before['comment'] !== '' ? $before['comment'] : 'Sitewright: restored']);
            return;
        }
        $r = $id !== '' ? $cf->read('/zones/' . $zone . '/dns_records/' . $id) : null;
        if (!is_array($r)) { if ($fix === 'dns_create') { return; } self::fail('The record no longer exists at Cloudflare, so it is left as it is.', 409); }
        if (self::essence($r) !== ($a['value'] ?? null)) { self::fail('The record was changed at Cloudflare since Sitewright did that, so it is left as it is.', 409); }
        if ($fix === 'dns_create') { $cf->dnsDelete($zone, $id); return; }
        if (!is_array($before)) { self::fail('That change has no earlier record to go back to.', 409); }
        $cf->dnsUpdate($zone, $id, ['type' => $before['type'], 'name' => $before['name'], 'content' => $before['content'], 'ttl' => $before['ttl'], 'proxied' => $before['proxied'], 'priority' => $before['priority'], 'comment' => $before['comment']]);
    }
}
