<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * Changes at Cloudflare with the separate "Cloudflare token for changes" (Settings, Integrations). The read-only traffic and DNS tokens are never used for this.
 * Every method either returns what Cloudflare said or throws a CloudflareException whose message is safe to show.
 */
final class CloudflareEdit
{
    private const BASE = 'https://api.cloudflare.com/client/v4';
    /** @var array<string,array{id:string,name:string}> */
    private array $zoneCache = [];

    public function __construct(private readonly string $token)
    {
        if (preg_match('/^[A-Za-z0-9_-]{20,100}$/D', $token) !== 1) { throw new CloudflareException('The Cloudflare token for changes is missing or not the right shape (Settings, Integrations).'); }
    }

    public static function fromConfig(): ?self
    {
        $t = trim((string)Config::get('cloudflare.write_token'));
        if ($t === '') { return null; }
        try { return new self($t); } catch (CloudflareException) { return null; }
    }

    public static function configured(): bool { return trim((string)Config::get('cloudflare.write_token')) !== ''; }

    /** @return array<string,mixed> the decoded answer; status 404 on a missing ruleset entrypoint comes back as ['__status' => 404] when $allow404 */
    private function call(string $method, string $path, ?array $body = null, bool $allow404 = false): array
    {
        try {
            $res = SafeHttpClient::default()->request($method, self::BASE . $path, ['headers' => ['Authorization: Bearer ' . $this->token, 'Content-Type: application/json', 'Accept: application/json'],
                'body' => $body === null ? null : (string)json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'follow' => false, 'max_bytes' => 4194304, 'timeout' => 25]);
        } catch (FetchException $e) {
            throw new CloudflareException('Could not reach Cloudflare: ' . mb_substr($e->getMessage(), 0, 160));
        }
        $s = (int)$res['status']; $j = json_decode((string)$res['body'], true);
        if ($allow404 && $s === 404) { return ['__status' => 404]; }
        if ($s === 429) { throw new CloudflareException('Cloudflare is limiting this token for now; try again in a few minutes.'); }
        if ($s === 401 || $s === 403) { throw new CloudflareException('Cloudflare did not allow that. Check that the token for changes is current and has the permission for it, on this zone (Settings, Integrations).'); }
        if (!is_array($j) || empty($j['success'])) {
            $why = is_array($j) && is_array($j['errors'][0] ?? null) ? mb_substr((string)($j['errors'][0]['message'] ?? ''), 0, 200) : 'HTTP ' . $s;
            throw new CloudflareException('Cloudflare refused it: ' . $why);
        }
        return $j;
    }

    /** The zone a host belongs to: the longest suffix of the host that is a zone this token can see. @return ?array{id:string,name:string} */
    public function zoneFor(string $host): ?array
    {
        $host = preg_replace('/^www\./', '', strtolower($host)) ?? '';
        $labels = explode('.', $host);
        for ($i = 0; $i < count($labels) - 1; $i++) {
            $name = implode('.', array_slice($labels, $i));
            if (isset($this->zoneCache[$name])) { return $this->zoneCache[$name]; }
            $r = $this->call('GET', '/zones?per_page=1&name=' . rawurlencode($name));
            $z = $r['result'][0] ?? null;
            if (is_array($z) && is_string($z['id'] ?? null) && preg_match('/^[a-f0-9]{32}$/D', $z['id']) === 1) { return $this->zoneCache[$name] = ['id' => $z['id'], 'name' => (string)($z['name'] ?? $name)]; }
        }
        return null;
    }

    /** A read-only GET for the snapshot: the decoded `result`, or null when Cloudflare has nothing there (404). Other refusals throw. */
    public function read(string $path): mixed
    {
        $r = $this->call('GET', $path, null, true);
        return ($r['__status'] ?? 0) === 404 ? null : ($r['result'] ?? null);
    }

    /** Switches Cloudflare's DMARC Management for the zone on or off; Cloudflare also makes sure its reporting address is in the DMARC record when it is turned on. */
    public function dmarcEnable(string $zone, bool $on): void
    {
        $this->call('PATCH', '/zones/' . $zone . '/email/auth/dmarc-reports', ['enabled' => $on]);
    }

    /** @return ?array{id:string,content:string} the zone's _dmarc TXT record, if there is one */
    public function dmarcRecord(string $zone, string $zoneName): ?array
    {
        foreach ((array)$this->read('/zones/' . $zone . '/dns_records?type=TXT&name=' . rawurlencode('_dmarc.' . $zoneName)) as $r) {
            if (is_array($r) && is_string($r['id'] ?? null) && is_string($r['content'] ?? null) && stripos(trim($r['content'], '"'), 'v=dmarc1') === 0) { return ['id' => $r['id'], 'content' => $r['content']]; }
        }
        return null;
    }

    public function dnsSetContent(string $zone, string $id, string $content): void
    {
        $this->call('PATCH', '/zones/' . $zone . '/dns_records/' . rawurlencode($id), ['content' => $content]);
    }

    public function dnsCreateTxt(string $zone, string $name, string $content, string $comment): string
    {
        return (string)($this->call('POST', '/zones/' . $zone . '/dns_records', ['type' => 'TXT', 'name' => $name, 'content' => $content, 'ttl' => 3600, 'comment' => $comment])['result']['id'] ?? '');
    }

    /** @param array<string,mixed> $rec type, name, content, ttl, proxied, priority, comment (empty values are left out) @return array<string,mixed> the record Cloudflare made */
    public function dnsCreate(string $zone, array $rec): array
    {
        return (array)($this->call('POST', '/zones/' . $zone . '/dns_records', self::dnsBody($rec))['result'] ?? []);
    }

    public function dnsUpdate(string $zone, string $id, array $rec): void
    {
        $this->call('PATCH', '/zones/' . $zone . '/dns_records/' . rawurlencode($id), self::dnsBody($rec) + ['comment' => (string)($rec['comment'] ?? '')]);
    }

    private static function dnsBody(array $rec): array
    {
        return array_filter(array_intersect_key($rec, array_flip(['type', 'name', 'content', 'ttl', 'proxied', 'priority', 'comment'])), static fn ($v) => $v !== null && $v !== '');
    }

    public function dnsDelete(string $zone, string $id): void
    {
        $this->call('DELETE', '/zones/' . $zone . '/dns_records/' . rawurlencode($id), null, true);
    }

    /** Asks Cloudflare to forget its cached copy of these addresses (they must be on the zone). */
    public function purge(string $zone, array $urls): void
    {
        $this->call('POST', '/zones/' . $zone . '/purge_cache', ['files' => array_values($urls)]);
    }

    /** What Cloudflare's bot settings say (read only): is its managed robots.txt on, and are AI bots blocked. @return array{managed:?bool,ai_bots:?string} */
    public function botSettings(string $zone): array
    {
        $r = $this->call('GET', '/zones/' . $zone . '/bot_management')['result'] ?? [];
        return ['managed' => isset($r['is_robots_txt_managed']) ? (bool)$r['is_robots_txt_managed'] : null, 'ai_bots' => isset($r['ai_bots_protection']) && is_string($r['ai_bots_protection']) ? $r['ai_bots_protection'] : null];
    }

    public function setting(string $zone, string $id): mixed
    {
        if (str_starts_with($id, 'bot:')) { return $this->call('GET', '/zones/' . $zone . '/bot_management')['result'][substr($id, 4)] ?? null; }   // "bot:field" is a field of the zone's bot settings
        return $this->call('GET', '/zones/' . $zone . '/settings/' . rawurlencode($id))['result']['value'] ?? null;
    }

    public function setSetting(string $zone, string $id, mixed $value): void
    {
        if (str_starts_with($id, 'bot:')) { $this->call('PUT', '/zones/' . $zone . '/bot_management', [substr($id, 4) => $value]); return; }
        $this->call('PATCH', '/zones/' . $zone . '/settings/' . rawurlencode($id), ['value' => $value]);
    }

    /** @return ?array{id:string,rules:list<array<string,mixed>>} null when the zone has no ruleset for the phase yet */
    public function entrypoint(string $zone, string $phase): ?array
    {
        $r = $this->call('GET', '/zones/' . $zone . '/rulesets/phases/' . rawurlencode($phase) . '/entrypoint', null, true);
        if (($r['__status'] ?? 0) === 404) { return null; }
        $x = $r['result'] ?? [];
        return ['id' => (string)($x['id'] ?? ''), 'rules' => is_array($x['rules'] ?? null) ? $x['rules'] : []];
    }

    /** Appends one rule at the END of the phase's ruleset (after any skip rule that is already there), or at the very start when $first (only the skip rule for the owner's own addresses). @return array{ruleset_id:string,rule_id:string} */
    public function addRule(string $zone, string $phase, array $rule, bool $first = false): array
    {
        $ep = $this->entrypoint($zone, $phase);
        $res = $ep === null
            ? $this->call('PUT', '/zones/' . $zone . '/rulesets/phases/' . rawurlencode($phase) . '/entrypoint', ['rules' => [$rule]])
            : $this->call('POST', '/zones/' . $zone . '/rulesets/' . $ep['id'] . '/rules', $first ? $rule + ['position' => ['index' => 1]] : $rule);   // a skip rule goes FIRST so the rules after it are skipped for those addresses
        $set = $res['result'] ?? []; $rules = is_array($set['rules'] ?? null) ? $set['rules'] : [];
        $mine = null; foreach ($rules as $r) { if (($r['description'] ?? '') === ($rule['description'] ?? null)) { $mine = $r; } }   // the last one with our description
        if ($mine === null || !is_string($mine['id'] ?? null)) { throw new CloudflareException('Cloudflare accepted the rule but did not say which one it is; check the zone\'s rules.'); }
        return ['ruleset_id' => (string)$set['id'], 'rule_id' => (string)$mine['id']];
    }

    /** Changes some fields of one rule (the whole rule for an edit, just "enabled" for a switch). */
    public function patchRule(string $zone, string $rulesetId, string $ruleId, array $fields): void
    {
        if (preg_match('/^[a-f0-9]{32}$/D', $rulesetId) !== 1 || preg_match('/^[a-f0-9]{32}$/D', $ruleId) !== 1) { throw new CloudflareException('Not a rule Cloudflare knows.'); }
        $this->call('PATCH', '/zones/' . $zone . '/rulesets/' . $rulesetId . '/rules/' . $ruleId, $fields);
    }

    public function deleteRule(string $zone, string $rulesetId, string $ruleId): void
    {
        if (preg_match('/^[a-f0-9]{32}$/D', $rulesetId) !== 1 || preg_match('/^[a-f0-9]{32}$/D', $ruleId) !== 1) { throw new CloudflareException('Not a rule Cloudflare knows.'); }
        $this->call('DELETE', '/zones/' . $zone . '/rulesets/' . $rulesetId . '/rules/' . $ruleId, null, true);   // already gone is fine
    }
}
