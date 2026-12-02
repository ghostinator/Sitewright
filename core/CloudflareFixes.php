<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * What Sitewright can change at Cloudflare for a site, one fix at a time: shown first (the exact setting or rule and what it replaces), applied only on a press by an administrator,
 * logged with the previous value, and undoable. Rules are only ever APPENDED to the end of a ruleset and carry the description prefix "Sitewright: "; Sitewright never edits or removes a rule it did not create,
 * creates a skip rule only for the addresses the owner lists in Settings (never anyone else's), and a challenge is the strongest action it takes. The token for changes is separate from the read-only traffic and DNS tokens.
 */
final class CloudflareFixes
{
    private const PREFIX = 'Sitewright: ';
    private const EDIT_LABELS = ['dmarc_edit' => 'Edit the DMARC record', 'spf_edit' => 'Edit the SPF record'];
    /** The HSTS setting as the owner chose it (Settings): length in months, subdomains or not; never preload. */
    private static function hsts(): array
    {
        return ['strict_transport_security' => ['enabled' => true, 'max_age' => max(1, min(24, (int)Config::get('cloudflare.hsts_months') ?: 6)) * 2592000, 'include_subdomains' => Config::get('cloudflare.hsts_subdomains') === true, 'preload' => false, 'nosniff' => true]];
    }

    /** Fix catalog: id => [label, why, kind setting|rules, platforms (empty = all), risk]. The change itself is worked out per site in change(). */
    private const FIXES = [
        'skip_ips' => ['Let my own addresses skip Cloudflare security', 'Your own addresses (listed in Settings, Integrations) are never challenged, rate limited or caught by the firewall on this zone, including the login challenge. The rule goes first so the rules after it do not apply to them.', 'rules', [], 'Anyone on those addresses skips the protections, so list only addresses that are yours and not shared with strangers (an office, a home line, your servers). A wide range or a shared address weakens the zone.'],
        'shield' => ['Challenge visitors at the login and admin pages', 'Bots hammer the login and admin addresses of almost every site. A Managed Challenge lets real visitors through after a moment and stops most bots, and it is never a block.', 'rules', [], 'Someone who fails the challenge cannot sign in until they pass it; scripts that call the admin address (not the usual API paths) will be challenged too.'],
        'cache' => ['Cache public pages at Cloudflare', 'Pages are kept at Cloudflare for as long as the site allows, so visitors get them without waiting for the site. Logged-in visitors, carts, checkout and the admin are never cached.', 'rules', ['wordpress'], 'A change you publish can take until the cache expires to show; purge the cache in Cloudflare to show it at once.'],
        'hsts' => ['Turn on HSTS (6 months)', 'Tells browsers to use https only for this site, which closes a downgrade attack and clears the audit\'s HSTS finding. Also sends X-Content-Type-Options: nosniff.', 'setting', [], 'Browsers remember it for 6 months, so every page and subdomain-free address of the site must work on https first. Press only when the whole site does.'],
        'dmarc_enable' => ['Turn on DMARC reports at Cloudflare', 'Cloudflare collects the DMARC reports for the domain and makes sure its reporting address is in the DMARC record, so you can see who sends mail as the domain.', 'dmarc', [], 'Cloudflare adds or fixes the _dmarc record. A new record starts in monitor mode (p=none): it changes nothing about how mail is delivered.'],
        'dmarc_custom' => ['Add your extra address to the DMARC record', 'Adds the address(es) from Settings, Integrations to the report list of the domain\'s DMARC record (keeping Cloudflare\'s and every other tag), or creates a monitor-mode record when the domain has none.', 'dmarc', [], 'Only the report address list changes. An address on another domain needs that domain to publish an authorization record before receivers send reports.'],
        'dmarc_auth' => ['Authorize the report address on its own domain', 'Adds the small TXT record (<this domain>._report._dmarc.<their domain> = v=DMARC1) at the domain that receives the reports, so receivers are allowed to send them there.', 'dmarc', [], 'Only adds one TXT record in the receiving domain\'s zone; it lets that domain receive DMARC reports about this one.'],
        'spf_null' => ['Say this domain sends no mail', 'Adds an SPF record of v=spf1 -all, which tells receivers that nothing is allowed to send mail as this domain.', 'dmarc', [], 'If this domain does send mail somewhere Sitewright cannot see, that mail starts failing the SPF check. It only applies when the domain has no MX and no SPF record.'],
        'always_https' => ['Always redirect http to https', 'Anyone who types or follows an http address is sent to https.', 'setting', [], 'Nothing breaks if the site works on https.'],
        'min_tls' => ['Refuse old TLS (1.0 and 1.1)', 'TLS 1.0 and 1.1 are broken; browsers stopped using them years ago. Sets the minimum to 1.2.', 'setting', [], 'A visitor on a very old device or program that only speaks TLS 1.0 or 1.1 can no longer connect.'],
        'early_hints' => ['Turn on Early Hints', 'Lets the browser start loading styles and scripts while the site is still working out the page.', 'setting', [], 'Safe; it can be switched off again.'],
        'brotli' => ['Turn on Brotli compression', 'Smaller downloads than gzip for browsers that support it.', 'setting', [], 'Safe; it can be switched off again.'],
        'http3' => ['Turn on HTTP/3', 'A faster connection setup for browsers that support it, mainly on phones.', 'setting', [], 'Safe; it can be switched off again.'],
        'cf_managed_robots' => ['Stop Cloudflare adding its own robots.txt rules', 'Cloudflare\'s "managed robots.txt" puts its own rules and content signals above the site\'s file. Turning it off leaves only the file you manage in Sitewright.', 'setting', [], 'Cloudflare\'s own AI-crawler rules and content signals are no longer added; if you relied on them, the AI crawler choice on the Robots.txt page says the same in your file.'],
        'cf_ai_bots' => ['Make Cloudflare\'s AI bot blocking match the site\'s robots.txt choice', 'The Robots.txt page says whether AI crawlers may read this site. This sets Cloudflare\'s own "block AI bots" to the same answer, so the edge and the file agree (robots.txt is a request; Cloudflare can enforce it).', 'setting', [], 'Letting AI crawlers in lets them read the site; turning them away blocks them at Cloudflare, also for people who use AI tools that fetch pages for them.'],
    ];
    /** setting id and wanted value per setting fix, and when it is already fine */
    /** @return array{0:string,1:mixed} the setting id and the value the fix sets */
    private static function wanted(string $fix, int $siteId = 0): array
    {
        return match ($fix) {
            'hsts' => ['security_header', self::hsts()], 'always_https' => ['always_use_https', 'on'], 'min_tls' => ['min_tls_version', Config::get('cloudflare.min_tls') === '1.3' ? '1.3' : '1.2'],
            'cf_managed_robots' => ['bot:is_robots_txt_managed', false], 'cf_ai_bots' => ['bot:ai_bots_protection', RobotsManager::options($siteId)['ai'] === 'block' ? 'block' : 'disabled'],
            'early_hints' => ['early_hints', 'on'], 'brotli' => ['brotli', 'on'], 'http3' => ['http3', 'on'],
        };
    }

    /** @return array<string,mixed> */
    public static function panel(int $siteId): array
    {
        $site = self::site($siteId);
        [$eff, $rej, $mode] = self::addressesFor($siteId); $own = (string)(Database::getInstance()->fetchOne('SELECT cf_ips FROM `' . Database::getInstance()->t('sites') . '` WHERE id = :i', ['i' => $siteId])['cf_ips'] ?? '');
        $out = ['configured' => CloudflareEdit::configured(), 'zone' => null, 'platform' => null, 'fixes' => [], 'changes' => self::changes($siteId), 'error' => null,
            'ips' => ['mode' => $mode, 'own' => $own, 'global' => trim((string)Config::get('cloudflare.skip_ips')), 'effective' => $eff, 'rejected' => $rej]];
        if (!$out['configured']) { $out['error'] = 'Add the Cloudflare token for changes first (Settings, Integrations).'; return $out; }
        $cf = CloudflareEdit::fromConfig(); if ($cf === null) { $out['error'] = 'The Cloudflare token for changes is not the right shape (Settings, Integrations).'; return $out; }
        try {
            $zone = $cf->zoneFor(self::host($site)); $out['platform'] = self::platform($siteId);
            if ($zone === null) { $out['error'] = 'This token cannot see a Cloudflare zone for ' . self::host($site) . '. Is the site on Cloudflare, and does the token cover its zone?'; return $out; }
            $out['zone'] = $zone;
            foreach (self::FIXES as $id => $f) {
                if ($f[3] !== [] && !in_array($out['platform'], $f[3], true)) { continue; }
                if ($id === 'shield' && self::shieldFor((string)$out['platform'], $site) === null) { continue; }
                if ($id === 'cache' && $f[3] !== [] && !in_array($out['platform'], $f[3], true)) { continue; }
                $out['fixes'][] = ['id' => $id, 'label' => $f[0], 'why' => $f[1], 'risk' => $f[4], 'kind' => $f[2], 'needs_confirm' => $id === 'hsts', 'apply_all' => $id === 'skip_ips'] + self::state($cf, $zone['id'], $id, $siteId, $site, (string)$out['platform']);
            }
        } catch (CloudflareException $e) { $out['error'] = $e->getMessage(); }
        return $out;
    }

    /** @return array<string,mixed> */
    public static function apply(int $siteId, string $fix, bool $confirm, array $user): array
    {
        if (!isset(self::FIXES[$fix])) { Response::error('Unknown Cloudflare fix.', 400); }
        $site = self::site($siteId); $cf = CloudflareEdit::fromConfig();
        if ($cf === null) { Response::error('Add the Cloudflare token for changes first (Settings, Integrations).', 409); }
        $platform = self::platform($siteId);
        try {
            $zone = $cf->zoneFor(self::host($site)) ?? Response::error('This token cannot see a Cloudflare zone for ' . self::host($site) . '.', 409);
            $st = self::state($cf, $zone['id'], $fix, $siteId, $site, $platform);
            if ($st['status'] !== 'todo') { Response::error($st['note'] !== '' ? $st['note'] : 'Nothing to do.', 409); }
            if ($fix === 'hsts') {
                if (strtolower((string)parse_url((string)$site['base_url'], PHP_URL_SCHEME)) !== 'https') { Response::error('This site is not served over https, so HSTS would break it.', 409); }
                if (!$confirm) { Response::error('HSTS is hard to undo: browsers keep enforcing it for 6 months. Confirm that every page of the site works on https, then try again.', 409); }
            }
            $db = Database::getInstance(); $before = null; $after = null;
            if (self::FIXES[$fix][2] === 'dmarc') {
                [$before, $after, $target, $logZone] = self::dmarcApply($cf, $zone, $fix, $st['change']) + [3 => null]; $ids = null; if (is_array($logZone)) { $zone = $logZone; }
            } elseif (self::FIXES[$fix][2] === 'setting') {
                [$sid, $want] = self::wanted($fix, $siteId); $before = $cf->setting($zone['id'], $sid); $cf->setSetting($zone['id'], $sid, $want); $after = $want; $target = $sid; $ids = null;
            } else {
                $ids = []; $target = $fix;
                if (!empty($st['change']['replace'])) {   // the list of addresses changed: the earlier Sitewright rule goes first
                    $old = $db->fetchOne('SELECT id, after_json FROM `' . $db->t('cloudflare_changes') . '` WHERE site_id = :s AND fix = :f AND undone_at IS NULL ORDER BY id DESC LIMIT 1', ['s' => $siteId, 'f' => $fix]);
                    foreach ((array)(json_decode((string)($old['after_json'] ?? ''), true)['rules'] ?? []) as $r) { $cf->deleteRule($zone['id'], (string)($r['ruleset_id'] ?? ''), (string)($r['rule_id'] ?? '')); }
                    if ($old) { $db->update('cloudflare_changes', ['undone_at' => gmdate('Y-m-d H:i:s')], ['id' => (int)$old['id']]); }
                }
                foreach ($st['change']['rules'] as $rule) { $ids[] = $cf->addRule($zone['id'], (string)$st['change']['phase'], $rule, !empty($st['change']['first'])); }
                $after = $st['change']['rules'];
            }
        } catch (CloudflareException $e) { Response::error($e->getMessage(), 502); }
        $db->insert('cloudflare_changes', ['site_id' => $siteId, 'zone_id' => $zone['id'], 'zone_name' => $zone['name'], 'fix' => $fix, 'kind' => self::FIXES[$fix][2] === 'dmarc' ? 'dmarc' : (self::FIXES[$fix][2] === 'setting' ? 'setting' : 'rules'), 'target' => $target,
            'before_json' => json_encode($before), 'after_json' => json_encode(['value' => $after, 'rules' => $ids]), 'user_id' => isset($user['id']) ? (int)$user['id'] : null, 'username' => mb_substr((string)($user['username'] ?? ''), 0, 100)]);
        Audit::log('cloudflare_change', isset($user['id']) ? (int)$user['id'] : null, (string)($user['username'] ?? ''), $zone['name'] . ': ' . self::FIXES[$fix][0] . ' (' . $target . ')' . ($before !== null ? ', was ' . mb_substr((string)json_encode($before), 0, 120) : ''));
        return ['message' => self::FIXES[$fix][0] . ': done on ' . $zone['name'] . '. You can undo it from the list below.', 'fix' => $fix];
    }

    /**
     * Applies one fix to every site that has a zone (only the owner's-addresses rule may be applied this way: it asks no per-site confirmation). One site's refusal never stops the others; a second site in a zone the first
     * already covered shows "Already covered". @return list<array{site:string,ok:bool,message:string}>
     */
    public static function applyAll(string $fix, array $user): array
    {
        if ($fix !== 'skip_ips') { Response::error('Only the rule for your own addresses can be applied to every site at once.', 400); }
        $db = Database::getInstance(); $out = [];
        foreach ($db->fetchAll('SELECT id, name FROM `' . $db->t('sites') . '` ORDER BY id') as $s) {
            try { $r = self::apply((int)$s['id'], $fix, false, $user); $out[] = ['site' => (string)$s['name'], 'ok' => true, 'message' => $r['message']]; }
            catch (ResponseException $e) { $m = json_decode($e->body, true); $out[] = ['site' => (string)$s['name'], 'ok' => false, 'message' => (string)($m['message'] ?? 'Not applied')]; }
        }
        return $out;
    }

    /** @return array<string,mixed> */
    public static function undo(int $siteId, int $changeId, array $user): array
    {
        $db = Database::getInstance();
        $c = $db->fetchOne('SELECT * FROM `' . $db->t('cloudflare_changes') . '` WHERE id = :i AND site_id = :s', ['i' => $changeId, 's' => $siteId]) ?? Response::notFound('Change not found');
        if ($c['undone_at'] !== null) { Response::error('That change was already undone.', 409); }
        $cf = CloudflareEdit::fromConfig() ?? Response::error('Add the Cloudflare token for changes first (Settings, Integrations).', 409);
        try {
            $after = json_decode((string)$c['after_json'], true) ?: [];
            if (in_array($c['kind'], ['redirect', 'rule'], true)) {
                CloudflareRules::undo($cf, (string)$c['zone_id'], (string)$c['fix'], json_decode((string)$c['before_json'], true), $after);
            } elseif ($c['kind'] === 'dns') {
                CloudflareDns::undo($cf, (string)$c['zone_id'], (string)$c['fix'], json_decode((string)$c['before_json'], true), $after);
            } elseif ($c['kind'] === 'dmarc') {
                self::dmarcUndo($cf, (string)$c['zone_id'], (string)$c['zone_name'], (string)$c['fix'], json_decode((string)$c['before_json'], true), $after['value'] ?? null);
            } elseif ($c['kind'] === 'setting') {
                $now = $cf->setting((string)$c['zone_id'], (string)$c['target']);
                if (json_encode($now) !== json_encode($after['value'] ?? null)) { Response::error('The setting was changed at Cloudflare since Sitewright set it, so it is left as it is now.', 409); }
                $cf->setSetting((string)$c['zone_id'], (string)$c['target'], json_decode((string)$c['before_json'], true));
            } else {
                foreach ((array)($after['rules'] ?? []) as $r) { $cf->deleteRule((string)$c['zone_id'], (string)($r['ruleset_id'] ?? ''), (string)($r['rule_id'] ?? '')); }
            }
        } catch (CloudflareException $e) { Response::error($e->getMessage(), 502); }
        $db->update('cloudflare_changes', ['undone_at' => gmdate('Y-m-d H:i:s')], ['id' => $changeId]);
        Audit::log('cloudflare_undo', isset($user['id']) ? (int)$user['id'] : null, (string)($user['username'] ?? ''), $c['zone_name'] . ': ' . $c['fix'] . ' undone');
        return ['message' => 'Undone on ' . $c['zone_name'] . '.'];
    }

    // ------------------------------------------------------------------ the DMARC and SPF editor

    /** The domain's DMARC or SPF record as it is now, and whether Sitewright can change it. @return array{cf:?CloudflareEdit,zone:?array,name:string,id:?string,content:?string,cf_address:?string,editable:bool,note:string,record:string} */
    private static function emailCurrent(int $siteId, string $kind): array
    {
        $site = self::site($siteId); $host = self::host($site); $cf = CloudflareEdit::fromConfig(); $zone = null;
        if ($cf !== null) { try { $zone = $cf->zoneFor($host); } catch (CloudflareException) { $zone = null; } }
        if ($zone !== null && $cf !== null) {
            try {
                $name = $zone['name']; $addr = null;
                if ($kind === 'dmarc') {
                    $r = $cf->dmarcRecord($zone['id'], $name); $d = $cf->read('/zones/' . $zone['id'] . '/email/auth/dmarc-reports'); $addr = EmailRecords::cloudflareAddress(is_array($d) ? (string)($d['rua_prefix'] ?? '') : null);
                    return ['cf' => $cf, 'zone' => $zone, 'name' => $name, 'id' => $r['id'] ?? null, 'content' => $r === null ? null : trim($r['content'], '"'), 'cf_address' => $addr, 'editable' => true, 'note' => '', 'record' => '_dmarc.' . $name];
                }
                $spf = array_values(array_filter((array)$cf->read('/zones/' . $zone['id'] . '/dns_records?type=TXT&name=' . rawurlencode($name)), static fn ($r) => is_array($r) && stripos(trim((string)($r['content'] ?? ''), '"'), 'v=spf1') === 0));
                if (count($spf) > 1) { Response::error('This domain has more than one SPF record, which receivers treat as an error. Delete the extra ones in Cloudflare first, then edit the one that is left.', 409); }
                return ['cf' => $cf, 'zone' => $zone, 'name' => $name, 'id' => $spf[0]['id'] ?? null, 'content' => isset($spf[0]) ? trim((string)$spf[0]['content'], '"') : null, 'cf_address' => null, 'editable' => true, 'note' => '', 'record' => $name];
            } catch (CloudflareException $e) { Response::error($e->getMessage(), 502); }
        }
        $pub = CloudflareSnapshot::get($siteId)['areas']['public_email']['data'] ?? null;
        if (!is_array($pub)) { Response::error('Refresh this site on the Cloudflare page first, so Sitewright knows its records.', 409); }
        $cur = $kind === 'dmarc' ? ($pub['dmarc'][0] ?? null) : ($pub['spf'][0] ?? null);
        return ['cf' => null, 'zone' => null, 'name' => (string)$pub['domain'], 'id' => null, 'content' => $cur === null ? null : trim((string)$cur, '"'), 'cf_address' => null, 'editable' => false,
            'note' => 'This domain\'s DNS is not at Cloudflare, so Sitewright can show the record to copy but not change it. Put it where the DNS is hosted (the registrar or host).', 'record' => ($kind === 'dmarc' ? '_dmarc.' : '') . $pub['domain']];
    }

    /** The two records as the form needs them. @return array<string,mixed> */
    public static function emailState(int $siteId): array
    {
        $out = [];
        foreach (['dmarc', 'spf'] as $kind) {
            $c = self::emailCurrent($siteId, $kind);
            if ($kind === 'dmarc') { $f = EmailRecords::parseDmarc($c['content']); $cfa = $c['cf_address']; $f['cloudflare'] = $cfa !== null && in_array(strtolower($cfa), array_map('strtolower', $f['rua']), true); if ($cfa !== null) { $f['rua'] = array_values(array_filter($f['rua'], static fn ($a) => strtolower($a) !== strtolower($cfa))); } unset($f['other']); }
            else { $f = EmailRecords::parseSpf($c['content']); $f['lookups'] = $c['content'] === null ? 0 : EmailRecords::buildSpf($f, $c['content'])['lookups']; unset($f['other']); }
            $out[$kind] = ['record' => $c['record'], 'content' => $c['content'], 'fields' => $f, 'editable' => $c['editable'], 'note' => $c['note'], 'cloudflare_address' => $c['cf_address']];
        }
        return $out;
    }

    /** Shows (preview) or writes the domain's DMARC or SPF record built from the form's fields: logged with the old record and undoable. @return array<string,mixed> */
    public static function editEmail(int $siteId, string $kind, array $fields, bool $preview, array $user): array
    {
        if (!in_array($kind, ['dmarc', 'spf'], true)) { Response::error('Unknown record.', 400); }
        $c = self::emailCurrent($siteId, $kind);
        $b = $kind === 'dmarc' ? EmailRecords::buildDmarc($fields, $c['content'], $c['cf_address']) : EmailRecords::buildSpf($fields, $c['content']);
        $same = $c['content'] !== null && trim($c['content'], '"') === $b['content'];
        $out = ['kind' => $kind, 'record' => $c['record'], 'from' => $c['content'], 'content' => $b['content'], 'warnings' => $b['warnings'], 'create' => $c['content'] === null, 'editable' => $c['editable'], 'note' => $c['note'], 'same' => $same];
        if ($preview) { return $out; }
        if (!$c['editable'] || $c['cf'] === null || $c['zone'] === null) { Response::error($c['note'], 409); }
        if ($same) { Response::error('Nothing to change: the record already says that.', 409); }
        $cf = $c['cf']; $zone = $c['zone'];
        try {
            if ($c['id'] === null) { $id = $cf->dnsCreateTxt($zone['id'], $c['record'], $b['content'], 'Sitewright: ' . strtoupper($kind) . ' record'); $before = null; }
            else { $cf->dnsSetContent($zone['id'], $c['id'], $b['content']); $id = $c['id']; $before = ['id' => $id, 'content' => $c['content']]; }
        } catch (CloudflareException $e) { Response::error($e->getMessage(), 502); }
        $fix = $kind . '_edit';
        Database::getInstance()->insert('cloudflare_changes', ['site_id' => $siteId, 'zone_id' => $zone['id'], 'zone_name' => $zone['name'], 'fix' => $fix, 'kind' => 'dmarc', 'target' => mb_substr($c['record'], 0, 80),
            'before_json' => json_encode($before), 'after_json' => json_encode(['value' => ['id' => $id, 'content' => $b['content']], 'rules' => null]), 'user_id' => isset($user['id']) ? (int)$user['id'] : null, 'username' => mb_substr((string)($user['username'] ?? ''), 0, 100)]);
        Audit::log('cloudflare_change', isset($user['id']) ? (int)$user['id'] : null, (string)($user['username'] ?? ''), $zone['name'] . ': ' . self::EDIT_LABELS[$fix] . ' (' . $c['record'] . ')' . ($before !== null ? ', was ' . mb_substr((string)$c['content'], 0, 120) : ''));
        return ['message' => self::EDIT_LABELS[$fix] . ': saved on ' . $zone['name'] . '. You can undo it from the list on the Sites page.'] + $out;
    }

    // ------------------------------------------------------------------ DMARC

    /** @return list<string> the extra report addresses the owner set (Settings, Integrations) */
    public static function dmarcExtra(): array
    {
        return array_values(array_unique(array_filter(array_map('strtolower', array_map('strval', (array)Config::get('cloudflare.dmarc_rua'))), static fn ($a) => preg_match('/^[a-z0-9._%+-]{1,64}@[a-z0-9.-]{1,190}\.[a-z]{2,}$/D', $a) === 1)));
    }

    /** The report addresses (rua) a DMARC record lists, lower case, as "mailto:..." entries. @return list<string> */
    public static function dmarcRua(string $content): array
    {
        foreach (explode(';', trim($content, '" ')) as $part) { if (preg_match('/^\s*rua\s*=\s*(.+?)\s*$/i', $part, $m)) { return array_values(array_filter(array_map(static fn ($x) => strtolower(trim($x)), explode(',', $m[1])))); } }
        return [];
    }

    /** A DMARC record's text with the extra addresses added to its report list; every other tag is kept, a missing record starts in monitor mode (p=none). */
    public static function dmarcContent(?string $existing, array $extra): string
    {
        $tags = []; foreach (explode(';', trim((string)$existing, '" ')) as $part) { $part = trim($part); if ($part === '' || !str_contains($part, '=')) { continue; } [$k, $v] = array_map('trim', explode('=', $part, 2)); $tags[strtolower($k)] = [$k, $v]; }
        $out = ['v' => ['v', 'DMARC1']] + $tags; if (!isset($out['p'])) { $out['p'] = ['p', 'none']; }
        $rua = isset($out['rua']) ? array_values(array_filter(array_map('trim', explode(',', $out['rua'][1])))) : [];
        foreach ($extra as $a) { $m = 'mailto:' . $a; if (!in_array(strtolower($m), array_map('strtolower', $rua), true)) { $rua[] = $m; } }
        if ($rua) { $out['rua'] = ['rua', implode(',', $rua)]; }
        return implode('; ', array_map(static fn ($t) => $t[0] . '=' . $t[1], $out));
    }

    /** @return array{status:string,note:string,change:array<string,mixed>} */
    private static function dmarcState(CloudflareEdit $cf, string $zone, string $fix, bool $mine): array
    {
        try {
            $name = (string)(((array)$cf->read('/zones/' . $zone))['name'] ?? ''); if ($name === '') { return ['status' => 'setup', 'note' => 'The zone\'s name could not be read.', 'change' => []]; }
            if ($fix === 'dmarc_enable') {
                $d = (array)$cf->read('/zones/' . $zone . '/email/auth/dmarc-reports'); $fine = ($d['enabled'] ?? false) === true && empty($d['status']);
                return ['status' => $fine ? 'done' : 'todo', 'note' => $fine ? ($mine ? 'Done by Sitewright.' : 'Already on at Cloudflare.') : '', 'change' => ['enable' => true, 'status' => $d['status'] ?? null]];
            }
            if ($fix === 'spf_null') {
                $mx = (array)$cf->read('/zones/' . $zone . '/dns_records?type=MX&name=' . rawurlencode($name)); $spf = (array)$cf->read('/zones/' . $zone . '/dns_records?type=TXT&name=' . rawurlencode($name)); $has = false; foreach ($spf as $r) { if (is_array($r) && stripos(trim((string)($r['content'] ?? ''), '"'), 'v=spf1') === 0) { $has = true; } }
                if ($mx) { return ['status' => 'setup', 'note' => 'This domain has an MX record, so it receives mail and may send it; write its SPF by hand.', 'change' => []]; }
                return $has ? ['status' => 'done', 'note' => 'An SPF record already exists.', 'change' => []] : ['status' => 'todo', 'note' => '', 'change' => ['record' => $name, 'to' => 'v=spf1 -all', 'create' => true]];
            }
            if ($fix === 'dmarc_auth') {
                $rec = $cf->dmarcRecord($zone, $name); $missing = null;
                foreach ($rec ? self::dmarcRua($rec['content']) : [] as $x) {
                    $dom = strtolower(substr((string)strrchr(preg_replace('/^mailto:/', '', $x), '@'), 1)); if ($dom === '' || $dom === strtolower($name) || str_ends_with($dom, '.' . strtolower($name)) || str_contains($dom, 'cloudflare')) { continue; }
                    $oz = $cf->zoneFor($dom); if ($oz === null) { return ['status' => 'setup', 'note' => 'The token cannot see a Cloudflare zone for ' . $dom . ', so the record has to be added where that domain\'s DNS is.', 'change' => []]; }
                    $auth = strtolower($name) . '._report._dmarc.' . $dom; $have = false;
                    foreach ((array)$cf->read('/zones/' . $oz['id'] . '/dns_records?type=TXT&name=' . rawurlencode($auth)) as $r) { if (is_array($r) && stripos(trim((string)($r['content'] ?? ''), '"'), 'v=dmarc1') === 0) { $have = true; } }
                    if (!$have && $missing === null) { $missing = ['zone_id' => $oz['id'], 'zone_name' => $oz['name'], 'name' => $auth, 'to' => 'v=DMARC1']; }
                }
                return $missing === null ? ['status' => 'done', 'note' => 'Every report address is authorized.', 'change' => []] : ['status' => 'todo', 'note' => '', 'change' => $missing + ['record' => $missing['name'], 'create' => true]];
            }
            $extra = self::dmarcExtra();
            if (!$extra) { return ['status' => 'setup', 'note' => 'Add the extra report address in Settings, Integrations (Cloudflare: extra DMARC report address) first.', 'change' => []]; }
            $rec = $cf->dmarcRecord($zone, $name); $new = self::dmarcContent($rec['content'] ?? null, $extra);
            $fine = $rec !== null && !array_diff($extra, array_map(static fn ($x) => preg_replace('/^mailto:/', '', $x), self::dmarcRua($rec['content'])));
            return ['status' => $fine ? 'done' : 'todo', 'note' => $fine ? 'Your address is already in the record.' : '', 'change' => ['record' => '_dmarc.' . $name, 'from' => $rec['content'] ?? null, 'to' => $new, 'create' => $rec === null]];
        } catch (CloudflareException $e) {
            return ['status' => 'setup', 'note' => 'Cloudflare did not let the token read this (' . mb_substr($e->getMessage(), 0, 120) . ').', 'change' => []];
        }
    }

    /** @return array{0:mixed,1:mixed,2:string,3?:array{id:string,name:string}} before, after, target and, when the change was made in another zone, that zone */
    private static function dmarcApply(CloudflareEdit $cf, array $zone, string $fix, array $change): array
    {
        if ($fix === 'dmarc_auth') { $id = $cf->dnsCreateTxt($change['zone_id'], $change['name'], 'v=DMARC1', 'Sitewright: allow DMARC reports'); return [null, ['id' => $id, 'content' => 'v=DMARC1'], $change['name'], ['id' => $change['zone_id'], 'name' => $change['zone_name']]]; }
        if ($fix === 'spf_null') { $id = $cf->dnsCreateTxt($zone['id'], $zone['name'], 'v=spf1 -all', 'Sitewright: this domain sends no mail'); return [null, ['id' => $id, 'content' => 'v=spf1 -all'], $zone['name']]; }
        if ($fix === 'dmarc_enable') { $cf->dmarcEnable($zone['id'], true); return [['enabled' => false, 'status' => $change['status'] ?? null], ['enabled' => true], 'dmarc-reports']; }
        $name = '_dmarc.' . $zone['name'];
        if (!empty($change['create'])) { $id = $cf->dnsCreateTxt($zone['id'], $name, (string)$change['to'], 'Sitewright: DMARC record'); return [null, ['id' => $id, 'content' => $change['to']], $name]; }
        $rec = $cf->dmarcRecord($zone['id'], $zone['name']); if ($rec === null || $rec['content'] !== $change['from']) { throw new CloudflareException('The DMARC record changed since it was shown. Refresh and look again.'); }
        $cf->dnsSetContent($zone['id'], $rec['id'], (string)$change['to']); return [['id' => $rec['id'], 'content' => $rec['content']], ['id' => $rec['id'], 'content' => $change['to']], $name];
    }

    private static function dmarcUndo(CloudflareEdit $cf, string $zone, string $zoneName, string $fix, mixed $before, mixed $after): void
    {
        if (in_array($fix, ['dmarc_auth', 'spf_null', 'dmarc_edit', 'spf_edit'], true)) {   // a record Sitewright created or edited: put back (or removed) only while it still says what Sitewright wrote
            $id = is_array($after) ? (string)($after['id'] ?? '') : ''; $r = $id !== '' ? $cf->read('/zones/' . $zone . '/dns_records/' . rawurlencode($id)) : null;
            if (!is_array($r)) { return; }
            if (trim((string)($r['content'] ?? ''), '"') !== (string)($after['content'] ?? '')) { Response::error('The record was changed since Sitewright added it, so it is left as it is.', 409); }
            if (is_array($before) && isset($before['content'])) { $cf->dnsSetContent($zone, $id, (string)$before['content']); } else { $cf->dnsDelete($zone, $id); }
            return;
        }
        if ($fix === 'dmarc_enable') { $now = (array)$cf->read('/zones/' . $zone . '/email/auth/dmarc-reports'); if (($now['enabled'] ?? null) !== true) { Response::error('DMARC Management was changed at Cloudflare since Sitewright turned it on, so it is left as it is.', 409); } $cf->dmarcEnable($zone, false); return; }
        $rec = $cf->dmarcRecord($zone, $zoneName); $afterContent = is_array($after) ? (string)($after['content'] ?? '') : '';
        if ($rec === null || trim($rec['content'], '"') !== trim($afterContent, '"')) { Response::error('The DMARC record was changed since Sitewright edited it, so it is left as it is.', 409); }
        if (is_array($before) && isset($before['content'])) { $cf->dnsSetContent($zone, $rec['id'], (string)$before['content']); } else { $cf->dnsDelete($zone, $rec['id']); }
    }

    // ------------------------------------------------------------------ one fix's state

    /** @return array{status:string,note:string,change:array<string,mixed>} status: todo | done | covered */
    private static function state(CloudflareEdit $cf, string $zone, string $fix, int $siteId, array $site, string $platform): array
    {
        $db = Database::getInstance();
        $mine = $db->fetchOne('SELECT id FROM `' . $db->t('cloudflare_changes') . '` WHERE site_id = :s AND fix = :f AND undone_at IS NULL ORDER BY id DESC LIMIT 1', ['s' => $siteId, 'f' => $fix]);
        if (self::FIXES[$fix][2] === 'dmarc') { return self::dmarcState($cf, $zone, $fix, $mine !== null); }
        if (self::FIXES[$fix][2] === 'setting') {
            [$sid, $want] = self::wanted($fix, $siteId); try { $cur = $cf->setting($zone, $sid); } catch (CloudflareException $e) { if (!str_starts_with($sid, 'bot:')) { throw $e; } $cur = null; }   // bot settings need their own permission: say so instead of failing the panel
            if ($cur === null && str_starts_with($sid, 'bot:')) { return ['status' => 'setup', 'note' => 'Cloudflare did not report this setting for the zone (the token may lack Bot Management permission, or the plan has no such setting).', 'change' => ['setting' => $sid, 'from' => null, 'to' => $want]]; }
            $change = ['setting' => $sid, 'from' => $cur, 'to' => $want];
            $fine = match ($fix) { 'hsts' => ($cur['strict_transport_security']['enabled'] ?? false) === true, 'min_tls' => in_array((string)$cur, $want === '1.3' ? ['1.3'] : ['1.2', '1.3'], true), default => $cur === $want };
            return $fine ? ['status' => 'done', 'note' => $mine ? 'Done by Sitewright.' : 'Already set at Cloudflare.', 'change' => $change] : ['status' => 'todo', 'note' => '', 'change' => $change];
        }
        if ($fix === 'skip_ips') {
            [$ips, $bad, $mode] = self::addressesFor($siteId);
            $rule = ['action' => 'skip', 'description' => self::PREFIX . 'skip security for my addresses', 'enabled' => true, 'expression' => '(ip.src in {' . implode(' ', $ips) . '})',
                'action_parameters' => ['ruleset' => 'current', 'phases' => ['http_ratelimit', 'http_request_firewall_managed', 'http_request_sbfm'], 'products' => ['bic', 'hot', 'rateLimit', 'securityLevel', 'uaBlock', 'waf', 'zoneLockdown']]];
            $change = ['phase' => 'http_request_firewall_custom', 'first' => true, 'rules' => [$rule], 'addresses' => $ips];
            if (!$ips) { return ['status' => 'setup', 'note' => $mode === 'none' ? 'This site is set to have no addresses skip security (the addresses section above).' : 'No addresses yet: add this site\'s own list in the addresses section above, or the global list in Settings, Integrations ("Cloudflare: addresses that skip security").' . ($bad ? ' Not accepted: ' . implode(', ', array_slice($bad, 0, 5)) . '.' : ''), 'change' => $change]; }
            $ep = $cf->entrypoint($zone, 'http_request_firewall_custom');
            if ($mine) {
                $was = json_decode((string)($db->fetchOne('SELECT after_json FROM `' . $db->t('cloudflare_changes') . '` WHERE id = :i', ['i' => $mine['id']])['after_json'] ?? ''), true)['value'][0]['expression'] ?? null;
                if ($was === $rule['expression']) { return ['status' => 'done', 'note' => 'Done by Sitewright.' . ($bad ? ' Not accepted: ' . implode(', ', array_slice($bad, 0, 5)) . '.' : ''), 'change' => $change]; }
                return ['status' => 'todo', 'note' => 'The list of addresses changed since this rule was added. Applying replaces the earlier Sitewright rule.', 'change' => $change + ['replace' => true]];
            }
            foreach (($ep['rules'] ?? []) as $r) {
                if (($r['enabled'] ?? true) !== true || ($r['action'] ?? '') !== 'skip') { continue; }
                $x = (string)($r['expression'] ?? ''); $all = true; foreach ($ips as $ip) { if (!str_contains($x, $ip)) { $all = false; } }
                if ($all) { return ['status' => 'covered', 'note' => 'These addresses already skip security through the rule "' . mb_substr((string)($r['description'] ?? 'unnamed'), 0, 80) . '".', 'change' => $change]; }
            }
            return ['status' => 'todo', 'note' => $bad ? 'Not accepted and left out: ' . implode(', ', array_slice($bad, 0, 5)) . '.' : '', 'change' => $change];
        }
        if ($fix === 'shield') {
            $sh = self::shieldFor($platform, $site); $ep = $cf->entrypoint($zone, 'http_request_firewall_custom');
            $change = ['phase' => 'http_request_firewall_custom', 'rules' => [['action' => 'managed_challenge', 'description' => self::PREFIX . 'login and admin shield', 'expression' => $sh['expression'], 'enabled' => true]]];
            if ($mine) { return ['status' => 'done', 'note' => 'Done by Sitewright.', 'change' => $change]; }
            foreach (($ep['rules'] ?? []) as $r) {
                if (($r['enabled'] ?? true) !== true || !in_array((string)($r['action'] ?? ''), ['managed_challenge', 'challenge', 'js_challenge', 'block'], true)) { continue; }
                $x = (string)($r['expression'] ?? ''); $all = true; foreach ($sh['needles'] as $n) { if (!str_contains($x, $n)) { $all = false; } }
                if ($all) { return ['status' => 'covered', 'note' => 'Already protected by the rule "' . mb_substr((string)($r['description'] ?? 'unnamed'), 0, 80) . '".', 'change' => $change]; }
            }
            return ['status' => 'todo', 'note' => '', 'change' => $change];
        }
        // cache (WordPress): two rules, the second overrides the first for what must never be cached
        $host = self::host($site); $q = static fn (string $s): string => '"' . str_replace(['\\', '"'], '', $s) . '"';
        $bypass = '(http.cookie contains "wordpress_logged_in_" or http.cookie contains "wp-postpass_" or http.cookie contains "comment_author_" or http.cookie contains "woocommerce_items_in_cart" or http.cookie contains "woocommerce_cart_hash" or http.cookie contains "wp_woocommerce_session_" or http.request.uri.query contains "add-to-cart" or http.request.uri.query contains "wc-ajax" or starts_with(http.request.uri.path, "/wp-admin") or starts_with(http.request.uri.path, "/wp-login") or starts_with(http.request.uri.path, "/wp-json") or starts_with(http.request.uri.path, "/wp-cron") or starts_with(http.request.uri.path, "/xmlrpc") or starts_with(http.request.uri.path, "/wc-api") or starts_with(http.request.uri.path, "/cart") or starts_with(http.request.uri.path, "/checkout") or starts_with(http.request.uri.path, "/my-account"))';
        $change = ['phase' => 'http_request_cache_settings', 'rules' => [
            ['action' => 'set_cache_settings', 'description' => self::PREFIX . 'cache public pages', 'enabled' => true, 'expression' => '(http.host in {' . $q($host) . ' ' . $q('www.' . $host) . '} and http.request.method in {"GET" "HEAD"})', 'action_parameters' => ['cache' => true, 'edge_ttl' => ['mode' => 'respect_origin'], 'browser_ttl' => ['mode' => 'respect_origin']]],
            ['action' => 'set_cache_settings', 'description' => self::PREFIX . 'never cache logged-in, cart and admin', 'enabled' => true, 'expression' => '(http.host in {' . $q($host) . ' ' . $q('www.' . $host) . '} and ' . $bypass . ')', 'action_parameters' => ['cache' => false]]]];
        if ($mine) { return ['status' => 'done', 'note' => 'Done by Sitewright.', 'change' => $change]; }
        $ep = $cf->entrypoint($zone, 'http_request_cache_settings');
        foreach (($ep['rules'] ?? []) as $r) { if (($r['enabled'] ?? true) === true && ($r['action'] ?? '') === 'set_cache_settings' && ($r['action_parameters']['cache'] ?? null) === true) { return ['status' => 'covered', 'note' => 'This zone already has a cache rule ("' . mb_substr((string)($r['description'] ?? 'unnamed'), 0, 80) . '"). Sitewright does not add a second one.', 'change' => $change]; } }
        return ['status' => 'todo', 'note' => '', 'change' => $change];
    }

    public const IP_MODES = ['global', 'site', 'both', 'none'];

    /** The addresses that skip security for a site: the global list (Settings), only its own list, both, or none. @return array{0:list<string>,1:list<string>,2:string} accepted, refused, the mode */
    public static function addressesFor(int $siteId): array
    {
        $db = Database::getInstance(); $r = $db->fetchOne('SELECT cf_ip_mode, cf_ips FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $siteId]) ?? [];
        $mode = in_array((string)($r['cf_ip_mode'] ?? 'global'), self::IP_MODES, true) ? (string)$r['cf_ip_mode'] : 'global';
        $text = match ($mode) { 'global' => (string)Config::get('cloudflare.skip_ips'), 'site' => (string)($r['cf_ips'] ?? ''), 'both' => (string)Config::get('cloudflare.skip_ips') . "\n" . (string)($r['cf_ips'] ?? ''), default => '' };
        [$ips, $bad] = self::parseIps($text);
        return [$ips, $bad, $mode];
    }

    /** Saves how a site picks its addresses and its own list. @return array{mode:string,saved:int,rejected:list<string>} */
    public static function saveIps(int $siteId, string $mode, string $own): array
    {
        if (!in_array($mode, self::IP_MODES, true)) { Response::error('Choose the global list, this site\'s own list, both, or none.', 400); }
        self::site($siteId); [$ips, $bad] = self::parseIps($own); $db = Database::getInstance();
        $db->query('UPDATE `' . $db->t('sites') . '` SET cf_ip_mode = :m, cf_ips = :i WHERE id = :s', ['m' => $mode, 'i' => $ips ? implode("\n", $ips) : null, 's' => $siteId]);
        return ['mode' => $mode, 'saved' => count($ips), 'rejected' => $bad];
    }

    /**
     * The addresses the owner listed (commas, spaces or new lines): IPv4 or IPv6, with an optional /prefix. Wide ranges are refused (no IPv4 wider than /16, no IPv6 wider than /32) because a skip rule for a
     * wide range lets strangers past every protection. @return array{0:list<string>,1:list<string>} accepted, refused
     */
    public static function parseIps(string $raw): array
    {
        $ok = []; $bad = [];
        foreach (preg_split('/[\s,;]+/', trim($raw), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $t) {
            $ip = $t; $len = null;
            if (str_contains($t, '/')) { [$ip, $l] = explode('/', $t, 2); if (!ctype_digit($l)) { $bad[] = mb_substr($t, 0, 60); continue; } $len = (int)$l; }
            $v4 = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false; $v6 = !$v4 && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
            if (!$v4 && !$v6) { $bad[] = mb_substr($t, 0, 60); continue; }
            if ($len !== null && ($v4 ? ($len < 16 || $len > 32) : ($len < 32 || $len > 128))) { $bad[] = mb_substr($t, 0, 60); continue; }
            $n = $v6 ? strtolower($ip) . ($len === null ? '' : '/' . $len) : $ip . ($len === null ? '' : '/' . $len);
            if (!in_array($n, $ok, true)) { $ok[] = $n; }
        }
        return [array_slice($ok, 0, 20), $bad];
    }

    /** The challenge rule for a platform: the expression and the paths another rule must already cover to count as protection. @return ?array{expression:string,needles:list<string>} */
    private static function shieldFor(string $platform, array $site): ?array
    {
        $sh = match ($platform) {
            'wordpress' => ['expression' => '(http.request.uri.path contains "/wp-login.php") or (http.request.uri.path contains "/xmlrpc.php") or (http.request.uri.path contains "/wp-admin/" and not (http.request.uri.path contains "/wp-admin/admin-ajax.php"))', 'needles' => ['/wp-login.php', '/wp-admin/']],
            'piwigo' => ['expression' => '(http.request.uri.path contains "/admin.php") or (http.request.uri.path contains "/identification.php")', 'needles' => ['/admin.php', '/identification.php']],
            default => null,
        };
        if ($sh !== null) { foreach (array_slice(array_values(array_filter((array)Config::get('cloudflare.shield_extra_paths'), static fn ($p): bool => is_string($p) && preg_match('#^/[A-Za-z0-9._~\-/]{1,120}$#D', $p) === 1)), 0, 20) as $x) { $sh['expression'] .= ' or (http.request.uri.path contains "' . $x . '")'; } }
        return $sh;
    }

    // ------------------------------------------------------------------ helpers

    private static function site(int $id): array
    {
        $db = Database::getInstance();
        return $db->fetchOne('SELECT id, name, base_url FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $id]) ?? Response::notFound('Site not found');
    }

    private static function host(array $site): string { return strtolower((string)parse_url((string)$site['base_url'], PHP_URL_HOST)); }

    private static function platform(int $siteId): string
    {
        $p = strtolower((string)(Remedies::contextFor($siteId, 'admin')['platform'] ?? ''));
        return $p !== '' ? $p : (PiwigoPlugin::paired($siteId) ? 'piwigo' : '');
    }

    /** @return list<array<string,mixed>> the newest changes of a site */
    private static function changes(int $siteId): array
    {
        $db = Database::getInstance();
        return array_map(static fn (array $r): array => ['id' => (int)$r['id'], 'fix' => $r['fix'], 'label' => self::FIXES[$r['fix']][0] ?? (self::EDIT_LABELS[$r['fix']] ?? (CloudflareDns::label((string)$r['fix']) ?? CloudflareSettings::label((string)$r['fix']) ?? CloudflareRules::label((string)$r['fix']) ?? $r['fix'])), 'zone' => $r['zone_name'], 'by' => $r['username'], 'at' => $r['created_at'], 'undone_at' => $r['undone_at']],
            $db->fetchAll('SELECT id, fix, zone_name, username, created_at, undone_at FROM `' . $db->t('cloudflare_changes') . '` WHERE site_id = :s ORDER BY id DESC LIMIT 20', ['s' => $siteId]));
    }
}
