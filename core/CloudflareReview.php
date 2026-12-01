<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * Reviews a site's saved Cloudflare copy (CloudflareSnapshot) together with Sitewright's own data for conflicts, risks and settings that are not optimal. Plain rules, no model, so every finding can be explained:
 * each has a stable rule id, a severity, a plain reason, the evidence and, when Sitewright can fix it, the id of an existing Cloudflare fix. Nothing here calls Cloudflare.
 */
final class CloudflareReview
{
    private const SEV = ['high' => 0, 'medium' => 1, 'low' => 2, 'info' => 3];

    /** @return array{findings:list<array<string,mixed>>,silenced:list<array<string,mixed>>} */
    public static function review(int $siteId): array
    {
        $snap = CloudflareSnapshot::get($siteId); $A = $snap['areas'];
        $pub = is_array($A['public_email']['data'] ?? null) ? $A['public_email']['data'] : null; $publicOnly = false;
        if (!$A || (isset($A['zone']) && $A['zone']['data'] === null)) { if ($pub === null) { return ['findings' => [], 'silenced' => []]; } $publicOnly = true; }
        $db = Database::getInstance(); $f = [];
        $add = static function (string $rule, string $sev, string $area, string $title, string $why, string $evidence = '', ?string $fix = null) use (&$f): void { $f[] = ['rule' => $rule, 'severity' => $sev, 'area' => $area, 'title' => $title, 'why' => $why, 'evidence' => $evidence, 'fix' => $fix]; };
        $d = static fn (string $k) => $A[$k]['data'] ?? null;
        $st = (array)($d('settings') ?? []); $val = static fn (string $id) => $st[$id]['value'] ?? null;
        $zone = strtolower((string)($snap['zone']['name'] ?? '')); $dns = (array)($d('dns')['records'] ?? []);
        if ($publicOnly) {   // not on Cloudflare: only the email records, read from public DNS
            $zone = strtolower((string)$pub['domain']); $dns = [];
            foreach ((array)$pub['mx'] as $m) { $dns[] = ['type' => 'MX', 'name' => $zone, 'content' => $m]; } foreach ((array)$pub['spf'] as $t) { $dns[] = ['type' => 'TXT', 'name' => $zone, 'content' => $t]; } foreach ((array)$pub['dmarc'] as $t) { $dns[] = ['type' => 'TXT', 'name' => '_dmarc.' . $zone, 'content' => $t]; }
            if (!$dns) { $dns[] = ['type' => 'NONE', 'name' => $zone, 'content' => '']; }   // the domain answered nothing: still say what is missing
        }
        $sec = (array)($d('security') ?? []); $bot = is_array($sec['bot'] ?? null) ? $sec['bot'] : null;

        // --- SSL and security
        if ($val('ssl') === 'off') { $add('ssl_off', 'high', 'security', 'SSL is off', 'Visitors reach Cloudflare over http, and Cloudflare reaches the site over http: nothing between them is encrypted.', 'SSL mode: off'); }
        elseif ($val('ssl') === 'flexible') { $add('ssl_flexible', 'medium', 'security', 'SSL mode is Flexible', 'Visitors see https, but Cloudflare talks to the site over plain http. Traffic after Cloudflare is not encrypted, and a site that redirects to https itself can loop forever. Full (strict) is right when the site has a certificate.', 'SSL mode: flexible'); }
        if (($sec['ssl']['universal']['enabled'] ?? true) === false) { $add('universal_ssl_off', 'high', 'security', 'Universal SSL is off', 'Cloudflare is not issuing a certificate for the zone, so https visitors can get certificate errors.', 'Universal SSL: disabled'); }
        if (in_array($val('min_tls_version'), ['1.0', '1.1'], true)) { $add('min_tls_old', 'medium', 'security', 'Old TLS versions are still allowed', 'TLS 1.0 and 1.1 are broken and browsers stopped using them years ago.', 'Minimum TLS: ' . $val('min_tls_version'), 'min_tls'); }
        if ($val('always_use_https') === 'off') { $add('https_not_forced', 'low', 'security', 'http is not sent to https', 'Anyone who types or follows an http address stays on http.', 'Always Use HTTPS: off', 'always_https'); }
        if (in_array($val('security_level'), ['off', 'essentially_off'], true)) { $add('security_level_off', 'medium', 'security', 'The security level is switched off', 'Cloudflare is not challenging visitors with a bad reputation at all.', 'Security level: ' . $val('security_level')); }
        if ($val('development_mode') === 'on') { $add('dev_mode', 'medium', 'cache', 'Development mode is on', 'Cloudflare is not caching anything for this zone (it switches itself off after 3 hours), so the site is slower and takes more load.', 'Development mode: on'); }
        if ($val('rocket_loader') === 'on') { $add('rocket_loader', 'low', 'cache', 'Rocket Loader is on', 'It changes how scripts load and can break forms, menus and analytics on WordPress and other script-heavy pages. Leave it on only if you have checked the site.', 'Rocket Loader: on'); }
        foreach (['brotli' => 'Brotli compression', 'http3' => 'HTTP/3', 'early_hints' => 'Early Hints'] as $id => $label) { if ($val($id) === 'off') { $add('perf_' . $id, 'low', 'cache', $label . ' is off', 'Free speed for browsers that support it; it can be switched on safely.', $label . ': off', $id); } }
        $dnssec = $d('dns')['dnssec']['status'] ?? null; if ($dnssec !== null && $dnssec !== 'active') { $add('dnssec_off', 'low', 'dns', 'DNSSEC is not active', 'DNSSEC stops someone from answering DNS questions about the domain with forged answers. It also needs the registrar to add a record.', 'DNSSEC: ' . $dnssec); }

        // --- DNS: records that skip Cloudflare
        foreach ($dns as $r) {
            if (in_array($r['type'] ?? '', ['A', 'AAAA', 'CNAME'], true) && ($r['proxied'] ?? true) === false && $zone !== '' && in_array(strtolower((string)$r['name']), [$zone, 'www.' . $zone], true)) {
                $add('dns_unproxied_' . strtolower((string)$r['type']), 'low', 'dns', 'The ' . ($r['name'] === $zone ? 'main' : 'www') . ' address skips Cloudflare', 'This record is DNS only: Cloudflare\'s cache, firewall and certificate do not apply and the server\'s real address is public.', $r['type'] . ' ' . $r['name'] . ' (DNS only)'); break;
            }
        }

        // --- email
        $hasMx = false; $spf = 0; $dmarcTxt = null;
        foreach ($dns as $r) {
            $t = (string)($r['type'] ?? ''); $n = strtolower((string)($r['name'] ?? '')); $c = trim((string)($r['content'] ?? ''), '"');
            if ($t === 'MX' && $n === $zone) { $hasMx = true; }
            if ($t === 'TXT' && $n === $zone && stripos($c, 'v=spf1') === 0) { $spf++; }
            if ($t === 'TXT' && $n === '_dmarc.' . $zone && stripos($c, 'v=dmarc1') === 0) { $dmarcTxt = $c; }
        }
        foreach ($dns as $r) { if (($r['type'] ?? '') === 'TXT' && strtolower((string)($r['name'] ?? '')) === $zone && preg_match('/^"?v=spf1\b.*(\s\+all|\sall)\b/i', (string)$r['content']) === 1) { $add('spf_allows_all', 'high', 'email', 'The SPF record lets anyone send as this domain', 'It ends with +all, which says every server in the world is allowed. That makes the record worse than none.', trim((string)$r['content'], '"'), 'spf_edit'); break; } }
        $em = $d('email')['dmarc'] ?? null; $extra = CloudflareFixes::dmarcExtra(); $rua = $dmarcTxt !== null ? CloudflareFixes::dmarcRua($dmarcTxt) : [];
        // a report address that is already in the record (an owner's own, say) means reports arrive somewhere: no "reports cannot arrive" finding
        if ($dmarcTxt !== null && !$rua) { $add('dmarc_no_rua', 'medium', 'email', 'DMARC reports cannot arrive', 'The DMARC record names no report address, so nobody receives reports about who sends mail as this domain.', $dmarcTxt, 'dmarc_edit'); }
        if ($em !== null && in_array($em['status'] ?? null, ['multiple-dmarc-reports', 'cname-on-dmarc-record'], true)) { $add('dmarc_broken', 'high', 'email', 'The DMARC record is broken', 'More than one DMARC record, or a CNAME on it, makes receivers ignore DMARC.', 'Cloudflare status: ' . $em['status']); }
        if ($dmarcTxt === null && ($publicOnly || $d('dns') !== null)) { $add('dmarc_missing', 'medium', 'email', 'This domain has no DMARC record', 'Without one, anyone can send mail that claims to be from this domain and receivers have no policy to follow. A record in monitor mode (p=none) changes nothing about delivery and starts the reports.', 'No _dmarc TXT record', $extra ? 'dmarc_custom' : 'dmarc_enable'); }
        if ($dmarcTxt !== null && $extra && array_diff($extra, array_map(static fn ($x) => preg_replace('/^mailto:/', '', $x), $rua))) { $add('dmarc_extra_missing', 'info', 'email', 'Your extra report address is not in the DMARC record yet', 'You set an extra report address in Settings; it is added to the record only when you press the fix.', implode(', ', $extra), 'dmarc_custom'); }
        // a report address on another domain: that domain must publish an authorization record, or receivers never send reports. Checked in the other domain's saved DNS when Sitewright has it.
        foreach ($rua as $x) {
            $dom = strtolower(substr((string)strrchr(preg_replace('/^mailto:/', '', $x), '@'), 1));
            if ($dom === '' || $zone === '' || $dom === $zone || str_ends_with($dom, '.' . $zone) || str_contains($dom, 'cloudflare')) { continue; }
            $other = self::zoneRecords($dom); $auth = $zone . '._report._dmarc.' . $dom;
            if ($other === null) { $add('dmarc_external_auth', 'info', 'email', 'A report address on another domain needs an authorization record', 'Receivers only send reports to an address outside the domain when ' . $dom . ' publishes a TXT record named ' . $auth . ' with the value v=DMARC1. ' . $dom . ' is not a zone Sitewright has read, so it cannot check.', $x); continue; }
            $ok = false; foreach ($other as $r) { $n = strtolower((string)($r['name'] ?? '')); if (($r['type'] ?? '') === 'TXT' && ($n === $auth || $n === '*._report._dmarc.' . $dom) && stripos(trim((string)$r['content'], '"'), 'v=dmarc1') === 0) { $ok = true; } }
            if (!$ok) { $add('dmarc_auth_missing', 'medium', 'email', 'Reports to ' . $dom . ' are not authorized yet', 'The DMARC record sends reports to ' . $x . ', but ' . $dom . ' has no TXT record ' . $auth . ' saying v=DMARC1, so receivers will not send them.', $auth, 'dmarc_auth'); }
        }
        if (!$hasMx && $spf === 0 && $dns) { $add('spf_null_missing', 'low', 'email', 'No mail here, but nothing says so', 'A domain that sends no mail should say so with an SPF record of v=spf1 -all; otherwise anyone can forge mail from it without failing a check.', 'No MX record and no SPF record', 'spf_null'); }
        if ($dmarcTxt !== null && preg_match('/\bp=none\b/i', $dmarcTxt) === 1) { $add('dmarc_p_none', 'low', 'email', 'DMARC only monitors', 'p=none watches but does not stop forged mail. Once the reports show only your own senders, move to quarantine and then reject.', $dmarcTxt); }
        if ($hasMx && $spf === 0) { $add('spf_missing', 'medium', 'email', 'The domain receives mail but has no SPF record', 'SPF lists who may send for the domain; without it receivers trust forged mail more.', 'MX present, no v=spf1 TXT'); }
        if ($spf > 1) { $add('spf_multiple', 'high', 'email', 'More than one SPF record', 'Receivers treat several SPF records as an error and may fail all your mail.', $spf . ' TXT records start with v=spf1'); }

        // --- rules that touch the files crawlers need, and rules that disagree
        $ph = (array)($d('rules')['phases'] ?? []); $files = ['robots.txt', 'llms.txt', 'sitemap'];
        $mentions = static fn (string $e): bool => (bool)array_filter($files, static fn ($x) => stripos($e, $x) !== false) && preg_match('/\bnot\b/i', $e) !== 1;
        foreach ((array)($ph['firewall']['rules'] ?? []) as $r) {
            if (($r['enabled'] ?? true) && in_array($r['action'] ?? '', ['block', 'challenge', 'managed_challenge', 'js_challenge'], true) && $mentions((string)$r['expression'])) { $add('rule_blocks_crawl_files', 'high', 'rules', 'A firewall rule can stop crawlers reading robots.txt or the sitemap', 'Search engines that cannot read robots.txt may stop crawling, and a sitemap behind a challenge is never read.', ($r['description'] ?: 'a rule') . ' (' . $r['action'] . '): ' . mb_substr((string)$r['expression'], 0, 160)); break; }
        }
        foreach (['redirect', 'transform', 'origin', 'config', 'cache'] as $k) {
            foreach ((array)($ph[$k]['rules'] ?? []) as $r) { if (($r['enabled'] ?? true) && $mentions((string)$r['expression'])) { $add('rule_touches_crawl_files_' . $k, 'medium', 'rules', 'A ' . $k . ' rule touches robots.txt or the sitemap', 'The file crawlers receive may not be the one the site (or Sitewright) published.', ($r['description'] ?: 'a rule') . ': ' . mb_substr((string)$r['expression'], 0, 160)); break 2; }
        }}
        $cfPaths = []; foreach ((array)($ph['redirect']['rules'] ?? []) as $r) { if (($r['enabled'] ?? true) && preg_match_all('/(?:uri\.path|full_uri)\s+eq\s+"([^"]+)"/', (string)$r['expression'], $m)) { foreach ($m[1] as $u) { $cfPaths[strtolower(rtrim((string)(parse_url($u, PHP_URL_PATH) ?? $u), '/') ?: '/')] = true; } } }
        if ($cfPaths) {
            $dup = []; foreach ($db->fetchAll('SELECT source_url FROM `' . $db->t('redirections') . "` WHERE project_id = :p AND status = 'active'", ['p' => $siteId]) as $r) { $p = strtolower(rtrim((string)(parse_url((string)$r['source_url'], PHP_URL_PATH) ?? $r['source_url']), '/') ?: '/'); if (isset($cfPaths[$p])) { $dup[] = $p; } }
            if ($dup) { $add('redirect_both', 'medium', 'rules', 'The same address is redirected at Cloudflare and in Sitewright\'s rules', 'Cloudflare answers first, so the other rule never runs and the two can drift apart.', implode(', ', array_slice(array_unique($dup), 0, 5))); }
        }
        if ((array)($d('rules')['page_rules'] ?? []) && ($ph['redirect']['count'] ?? 0) + ($ph['cache']['count'] ?? 0) > 0) { $add('page_rules_legacy', 'low', 'rules', 'Page Rules and newer rules are mixed', 'Page Rules are Cloudflare\'s older system. Both run, which makes it hard to tell which one wins. Move them to redirect and cache rules over time.', count((array)$d('rules')['page_rules']) . ' page rule(s)'); }

        // --- AI crawlers against the site's robots.txt choice
        if ($bot !== null) {
            $want = RobotsManager::options($siteId)['ai'] ?? 'allow'; $cur = (string)($bot['ai_bots_protection'] ?? 'disabled');
            if ($want === 'allow' && $cur !== 'disabled') { $add('ai_blocked_but_allowed', 'medium', 'ai', 'Cloudflare blocks AI bots, robots.txt lets them in', 'The two disagree: AI crawlers never reach the site, whatever robots.txt says.', 'Block AI bots: ' . $cur, 'cf_ai_bots'); }
            if ($want === 'block' && $cur === 'disabled') { $add('ai_allowed_but_blocked', 'low', 'ai', 'robots.txt turns AI crawlers away, Cloudflare does not enforce it', 'robots.txt is only a request; some crawlers ignore it. Cloudflare can block them for real.', 'Block AI bots: disabled', 'cf_ai_bots'); }
            if (($bot['is_robots_txt_managed'] ?? false) === true) { $add('managed_robots_on', 'info', 'ai', 'Cloudflare adds its own robots.txt rules', 'Its rules and content signals sit above the site\'s file. Fine if intended; turn it off to have only your file.', 'Managed robots.txt: on', 'cf_managed_robots'); }
        }

        if ($publicOnly) { foreach ($f as &$x) { $x['fix'] = null; $x['why'] .= ' This domain\'s DNS is not at Cloudflare, so change it where it is hosted (the editor below shows the record to copy).'; } unset($x); }
        usort($f, static fn ($a, $b) => self::SEV[$a['severity']] <=> self::SEV[$b['severity']] ?: strcmp($a['rule'], $b['rule']));
        $sil = $db->fetchAll('SELECT rule, reason, username, created_at FROM `' . $db->t('cloudflare_review_silenced') . '` WHERE site_id = :s', ['s' => $siteId]); $hide = array_column($sil, null, 'rule');
        return ['findings' => array_values(array_filter($f, static fn ($x) => !isset($hide[$x['rule']]))), 'silenced' => array_values($sil)];
    }

    /** The saved DNS records of the zone that holds $domain (the zone itself or a subdomain of it), or null when Sitewright has not read it. @return ?list<array<string,mixed>> */
    private static function zoneRecords(string $domain): ?array
    {
        $db = Database::getInstance();
        $r = $db->fetchOne('SELECT data FROM `' . $db->t('cloudflare_snapshot') . "` WHERE area = 'dns' AND data IS NOT NULL AND (zone_name = :d OR :e LIKE CONCAT('%.', zone_name)) ORDER BY LENGTH(zone_name) DESC LIMIT 1", ['d' => $domain, 'e' => $domain]);
        return $r ? (array)(json_decode((string)$r['data'], true)['records'] ?? []) : null;
    }

    /** One row per site with a saved copy: what was found and the email records, for the all-sites view. @return list<array<string,mixed>> */
    public static function overview(): array
    {
        $db = Database::getInstance(); $out = [];
        foreach ($db->fetchAll('SELECT s.id, s.name FROM `' . $db->t('sites') . '` s ORDER BY s.name') as $s) {
            $id = (int)$s['id']; $snap = CloudflareSnapshot::get($id); $z = $snap['areas']['zone'] ?? null;
            if ($z === null) { $out[] = ['site_id' => $id, 'name' => $s['name'], 'zone' => null, 'fetched_at' => null, 'note' => 'Not read yet']; continue; }
            $ext = $z['data'] === null && is_array($snap['areas']['public_email']['data'] ?? null) ? $snap['areas']['public_email']['data'] : null;
            if ($z['data'] === null && $ext === null) { $out[] = ['site_id' => $id, 'name' => $s['name'], 'zone' => null, 'fetched_at' => $z['fetched_at'], 'note' => (string)$z['error']]; continue; }
            if ($ext !== null) {
                $c = ['high' => 0, 'medium' => 0, 'low' => 0, 'info' => 0]; foreach (self::review($id)['findings'] as $x) { $c[$x['severity']]++; } $dm = $ext['dmarc'][0] ?? null;
                $out[] = ['site_id' => $id, 'name' => $s['name'], 'zone' => $ext['domain'], 'external' => true, 'fetched_at' => $z['fetched_at'], 'counts' => $c, 'mx' => (bool)$ext['mx'], 'spf' => (bool)$ext['spf'], 'dmarc' => $dm !== null, 'rua' => $dm !== null ? array_map(static fn ($x) => preg_replace('/^mailto:/', '', $x), CloudflareFixes::dmarcRua($dm)) : [], 'cf_dmarc' => null]; continue;
            }
            $c = ['high' => 0, 'medium' => 0, 'low' => 0, 'info' => 0]; foreach (self::review($id)['findings'] as $x) { $c[$x['severity']]++; }
            $zone = strtolower((string)($snap['zone']['name'] ?? '')); $mx = $spf = false; $dm = null; foreach ((array)($snap['areas']['dns']['data']['records'] ?? []) as $r) { $n = strtolower((string)($r['name'] ?? '')); $t = (string)($r['type'] ?? ''); $v = trim((string)($r['content'] ?? ''), '"'); if ($t === 'MX' && $n === $zone) { $mx = true; } if ($t === 'TXT' && $n === $zone && stripos($v, 'v=spf1') === 0) { $spf = true; } if ($t === 'TXT' && $n === '_dmarc.' . $zone && stripos($v, 'v=dmarc1') === 0) { $dm = $v; } }
            $out[] = ['site_id' => $id, 'name' => $s['name'], 'zone' => $zone, 'fetched_at' => $snap['fetched_at'], 'counts' => $c, 'mx' => $mx, 'spf' => $spf, 'dmarc' => $dm !== null, 'rua' => $dm !== null ? array_map(static fn ($x) => preg_replace('/^mailto:/', '', $x), CloudflareFixes::dmarcRua($dm)) : [], 'cf_dmarc' => ($snap['areas']['email']['data']['dmarc']['enabled'] ?? null)];
        }
        return $out;
    }

    public static function silence(int $siteId, string $rule, string $reason, array $user): void
    {
        if (preg_match('/^[a-z0-9_]{2,40}$/D', $rule) !== 1) { Response::error('Not a known finding.', 400); }
        $db = Database::getInstance(); $db->query('REPLACE INTO `' . $db->t('cloudflare_review_silenced') . '` (site_id, rule, reason, username) VALUES (:s, :r, :x, :u)', ['s' => $siteId, 'r' => $rule, 'x' => mb_substr(trim($reason), 0, 300), 'u' => mb_substr((string)($user['username'] ?? ''), 0, 100)]);
        Audit::log('cloudflare_review_hide', isset($user['id']) ? (int)$user['id'] : null, (string)($user['username'] ?? ''), 'site #' . $siteId . ', ' . $rule);
    }

    public static function unsilence(int $siteId, string $rule): void
    {
        $db = Database::getInstance(); $db->query('DELETE FROM `' . $db->t('cloudflare_review_silenced') . '` WHERE site_id = :s AND rule = :r', ['s' => $siteId, 'r' => $rule]);
    }

    /** After a refresh: high findings go to the alert channels, only if the owner enabled the "cloudflare_review" event in Settings, Alerts (off by default); once per finding per cooldown. */
    public static function alert(int $siteId): void
    {
        $db = Database::getInstance(); $site = $db->fetchOne('SELECT name FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $siteId]);
        foreach (self::review($siteId)['findings'] as $x) { if ($x['severity'] === 'high') { Alerts::notify('cloudflare_review', ($site['name'] ?? 'A site') . ' (Cloudflare): ' . $x['title'] . '. ' . $x['why'], 'warning', 'cfrev' . $x['rule'], $siteId); } }
    }

    /** One line per site for the weekly summary, or ''. */
    public static function summaryLine(int $siteId): string
    {
        $c = ['high' => 0, 'medium' => 0]; foreach (self::review($siteId)['findings'] as $x) { if (isset($c[$x['severity']])) { $c[$x['severity']]++; } }
        return $c['high'] + $c['medium'] === 0 ? '' : 'Cloudflare review: ' . ($c['high'] ? $c['high'] . ' high' : '') . ($c['high'] && $c['medium'] ? ', ' : '') . ($c['medium'] ? $c['medium'] . ' medium' : '') . ' finding(s) (see the Cloudflare page)';
    }
}
