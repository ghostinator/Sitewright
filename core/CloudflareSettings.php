<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * Changes to a zone's SSL and security settings at Cloudflare: only the settings listed here, only to the values listed, previewed first, refused when the setting changed since it was shown,
 * logged with the old value, and undoable (CloudflareFixes::undo, kind "setting") while the setting still says what Sitewright set. HSTS is not here (on hold); neither is the WAF switch.
 */
final class CloudflareSettings
{
    private const ONOFF = [['on', 'On'], ['off', 'Off']];
    private const TTLS = [[0, 'Follow the site'], [1800, '30 minutes'], [3600, '1 hour'], [14400, '4 hours'], [86400, '1 day'], [172800, '2 days'], [691200, '8 days'], [2678400, '31 days'], [31536000, '1 year']];

    /** id => [label, what it does, options [[value,label]...], int values?, warnings by value] */
    private static function table(): array
    {
        return [
            'ssl' => ['Encryption mode (SSL/TLS)', 'How Cloudflare connects to the site\'s own server.', [['flexible', 'Flexible (visitors encrypted, origin not)'], ['full', 'Full'], ['strict', 'Full (strict)']], false,
                ['flexible' => 'Flexible sends plain http to the site\'s server, so a site that redirects to https there can loop forever. It also leaves the last hop unencrypted.', 'strict' => 'The site\'s server must have a valid certificate (not self-signed or expired) or visitors see error 526.', 'full' => 'Full accepts any certificate on the site\'s server, including self-signed; strict checks it.']],
            'min_tls_version' => ['Minimum TLS version', 'The oldest encryption version Cloudflare accepts from visitors.', [['1.0', '1.0'], ['1.1', '1.1'], ['1.2', '1.2'], ['1.3', '1.3']], false,
                ['1.0' => 'TLS 1.0 and 1.1 are broken and no current browser needs them.', '1.1' => 'TLS 1.0 and 1.1 are broken and no current browser needs them.', '1.3' => 'Visitors and programs that only speak TLS 1.2 (older Android, some payment and API clients) can no longer connect.']],
            'tls_1_3' => ['TLS 1.3', 'The newest, fastest encryption version.', [['on', 'On'], ['off', 'Off'], ['zrt', 'On, with 0-RTT']], false, ['off' => 'Visitors fall back to the older TLS 1.2.', 'zrt' => '0-RTT can replay a request; fine for pages, risky for anything that changes data.']],
            'always_use_https' => ['Always use https', 'Redirects http addresses to https.', self::ONOFF, false, ['on' => 'The site must work on https first, or visitors get errors.']],
            'automatic_https_rewrites' => ['Automatic https rewrites', 'Rewrites http links inside pages to https to clear mixed-content warnings.', self::ONOFF, false, []],
            'security_level' => ['Security level', 'How suspicious a visitor must look before Cloudflare challenges them.', [['essentially_off', 'Essentially off'], ['low', 'Low'], ['medium', 'Medium'], ['high', 'High'], ['under_attack', 'I\'m under attack']], false,
                ['essentially_off' => 'Almost nothing is challenged, so bots and attackers pass freely.', 'under_attack' => 'Every visitor sees a five-second check first. Use it only during an attack; it hurts real visitors and search engine crawling.', 'high' => 'More real visitors on shared or VPN addresses will be challenged.']],
            'challenge_ttl' => ['Challenge passage', 'How long a visitor who passed a challenge is trusted.', [[900, '15 minutes'], [1800, '30 minutes'], [3600, '1 hour'], [86400, '1 day']], true, []],
            'browser_cache_ttl' => ['Browser cache time', 'How long browsers keep files before asking again, when the site does not say.', self::TTLS, true, ['31536000' => 'A file you change on the site can stay old in visitors\' browsers for up to a year.', '2678400' => 'A file you change on the site can stay old in visitors\' browsers for up to a month.']],
            'cache_level' => ['Cache level', 'How much of the site Cloudflare keeps.', [['aggressive', 'Standard (aggressive)'], ['basic', 'Basic'], ['simplified', 'Ignore query strings']], false, ['simplified' => 'Addresses that differ only by ?something=value share one cached copy, which breaks pages that depend on it.']],
            'brotli' => ['Brotli compression', 'Smaller downloads.', self::ONOFF, false, []],
            'http3' => ['HTTP/3', 'Faster connection setup, mainly on phones.', self::ONOFF, false, []],
            'early_hints' => ['Early Hints', 'Lets browsers start loading styles and scripts early.', self::ONOFF, false, []],
            'rocket_loader' => ['Rocket Loader', 'Defers scripts to speed up the first view.', self::ONOFF, false, ['on' => 'It changes how scripts load and can break forms, menus and analytics. Check the site afterwards.']],
            'email_obfuscation' => ['E-mail address hiding', 'Hides e-mail addresses in pages from scrapers.', self::ONOFF, false, []],
            'hotlink_protection' => ['Hotlink protection', 'Stops other sites embedding this site\'s images.', self::ONOFF, false, ['on' => 'Images embedded elsewhere (social previews, feeds, newsletters) can stop showing.']],
            'development_mode' => ['Development mode', 'Skips the Cloudflare cache for three hours so changes show at once.', self::ONOFF, false, ['on' => 'Every visit goes to the site\'s own server for three hours, then it switches itself off.']],
        ];
    }

    /** @return array<string,array{label:string,why:string,options:list<array{0:string|int,1:string}>}> for the page */
    public static function catalog(): array
    {
        $o = []; foreach (self::table() as $id => $t) { $o[$id] = ['label' => $t[0], 'why' => $t[1], 'options' => $t[2]]; }
        return $o;
    }

    public static function label(string $fix): ?string
    {
        return str_starts_with($fix, 'setting_') && isset(self::table()[substr($fix, 8)]) ? 'Changed: ' . self::table()[substr($fix, 8)][0] : null;
    }

    private static function fail(string $m, int $code = 400): never { Response::error($m, $code); }

    /** @param array<string,mixed> $in setting, value, expect (the value that was shown) @return array<string,mixed> */
    public static function edit(int $siteId, array $in, bool $preview, array $user): array
    {
        $id = (string)($in['setting'] ?? ''); $t = self::table()[$id] ?? self::fail('That setting cannot be changed from here.');
        $values = array_map(static fn ($o) => (string)$o[0], $t[2]); $raw = (string)($in['value'] ?? '');
        if (!in_array($raw, $values, true)) { self::fail('Choose one of the listed values for ' . $t[0] . '.'); }
        $want = $t[3] ? (int)$raw : $raw;
        $db = Database::getInstance(); $site = $db->fetchOne('SELECT * FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $siteId]) ?? Response::notFound('Site not found');
        $cf = CloudflareEdit::fromConfig() ?? self::fail('Add the Cloudflare token for changes first (Settings, Integrations).', 409);
        $host = strtolower((string)parse_url((string)$site['base_url'], PHP_URL_HOST));
        try {
            $zone = $cf->zoneFor($host) ?? self::fail('This token cannot see a Cloudflare zone for ' . $host . '.', 409);
            $cur = $cf->setting($zone['id'], $id);
            if (array_key_exists('expect', $in) && json_encode($in['expect']) !== json_encode($cur)) { self::fail('This setting changed at Cloudflare since it was shown. Reload and look again.', 409); }
            if (json_encode($cur) === json_encode($want)) { self::fail('Nothing to change: it is already set to that.', 409); }
            if ($id === 'always_use_https' && $want === 'on' && strtolower((string)parse_url((string)$site['base_url'], PHP_URL_SCHEME)) !== 'https') { self::fail('This site is not served over https, so redirecting to https would break it.', 409); }
            $w = []; if (isset($t[4][$raw])) { $w[] = $t[4][$raw]; }
            if ($id === 'ssl' && ($cur === 'strict' || $cur === 'full') && $raw === 'flexible') { $w[] = 'This lowers the encryption between Cloudflare and the site\'s server.'; }
            $out = ['setting' => $id, 'label' => $t[0], 'before' => $cur, 'after' => $want, 'warnings' => $w];
            if ($preview) { return $out; }
            $cf->setSetting($zone['id'], $id, $want);
        } catch (CloudflareException $e) { self::fail($e->getMessage(), 502); }
        $db->insert('cloudflare_changes', ['site_id' => $siteId, 'zone_id' => $zone['id'], 'zone_name' => $zone['name'], 'fix' => 'setting_' . $id, 'kind' => 'setting', 'target' => $id,
            'before_json' => json_encode($cur), 'after_json' => json_encode(['value' => $want, 'rules' => null]), 'user_id' => isset($user['id']) ? (int)$user['id'] : null, 'username' => mb_substr((string)($user['username'] ?? ''), 0, 100)]);
        Audit::log('cloudflare_change', isset($user['id']) ? (int)$user['id'] : null, (string)($user['username'] ?? ''), $zone['name'] . ': ' . $t[0] . ' (' . $id . '), was ' . mb_substr((string)json_encode($cur), 0, 60) . ', now ' . mb_substr((string)json_encode($want), 0, 60));
        return $out + ['message' => $t[0] . ': done on ' . $zone['name'] . '. You can undo it from the Sites page.'];
    }
}
