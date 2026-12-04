<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * The robots.txt manager, for every site: what the owner wants (which areas to keep crawlers out of, which AI crawlers to turn away, the sitemaps to name) becomes a robots.txt; the site's live file
 * is read and compared; the text can be copied or downloaded, and applied straight to a site that lets Sitewright (a Discourse forum through its admin API).
 */
final class RobotsManager
{
    /** Crawlers that collect text to train or feed AI products. */
    public const AI_AGENTS = ['GPTBot', 'ChatGPT-User', 'OAI-SearchBot', 'ClaudeBot', 'anthropic-ai', 'Claude-Web', 'Google-Extended', 'CCBot', 'PerplexityBot', 'Bytespider', 'Amazonbot', 'Applebot-Extended', 'Meta-ExternalAgent', 'cohere-ai', 'Diffbot', 'ImagesiftBot'];
    public const WP_MIN_VERSION = '1.6.0';
    private const START = '# >>> Sitewright (managed block)';
    private const END = '# <<< Sitewright';

    public static function defaults(): array
    {
        return ['mode' => 'full', 'platform_rules' => true, 'block_paths' => [], 'allow_paths' => [], 'ai' => 'allow', 'ai_agents' => self::AI_AGENTS, 'block_agents' => [], 'crawl_delay' => 0, 'sitemaps' => [], 'auto_sitemaps' => true, 'extra' => ''];
    }

    private static function paths(mixed $v, int $max = 100): array
    {
        $out = [];
        foreach (is_array($v) ? $v : (is_string($v) ? (preg_split('/[\r\n]+/', $v) ?: []) : []) as $p) {
            $p = trim((string)preg_replace('/[\x00-\x1F\x7F]+/', '', (string)$p));
            if ($p !== '' && preg_match('#^[/*$][^\s]{0,200}$#D', $p) === 1 && !in_array($p, $out, true) && count($out) < $max) { $out[] = $p; }
        }
        return $out;
    }

    private static function agents(mixed $v, int $max = 60): array
    {
        $out = [];
        foreach (is_array($v) ? $v : (is_string($v) ? (preg_split('/[\s,]+/', $v) ?: []) : []) as $a) { $a = trim((string)$a); if ($a !== '' && $a !== '*' && preg_match('/^[A-Za-z0-9._-]{1,60}$/D', $a) === 1 && !in_array($a, $out, true) && count($out) < $max) { $out[] = $a; } }
        return $out;
    }

    /** What the owner chose, cleaned; anything missing takes the default. */
    public static function clean(array $in): array
    {
        $d = self::defaults(); $sm = [];
        foreach (is_array($in['sitemaps'] ?? null) ? $in['sitemaps'] : (is_string($in['sitemaps'] ?? null) ? (preg_split('/[\r\n]+/', $in['sitemaps']) ?: []) : []) as $u) { $u = trim((string)$u); if (preg_match('#^https?://[^\s<>"]{3,300}$#i', $u) === 1 && !in_array($u, $sm, true) && count($sm) < 10) { $sm[] = $u; } }
        return ['mode' => ($in['mode'] ?? 'full') === 'block' ? 'block' : 'full', 'platform_rules' => ($in['platform_rules'] ?? true) !== false, 'block_paths' => self::paths($in['block_paths'] ?? []), 'allow_paths' => self::paths($in['allow_paths'] ?? []),
            'ai' => ($in['ai'] ?? 'allow') === 'block' ? 'block' : 'allow', 'ai_agents' => array_key_exists('ai_agents', $in) ? self::agents($in['ai_agents']) : $d['ai_agents'], 'block_agents' => self::agents($in['block_agents'] ?? []),
            'crawl_delay' => max(0, min(30, (int)($in['crawl_delay'] ?? 0))), 'sitemaps' => $sm, 'auto_sitemaps' => ($in['auto_sitemaps'] ?? true) !== false,
            'extra' => mb_substr(trim((string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/', '', str_replace("\r\n", "\n", (string)($in['extra'] ?? '')))), 0, 5000)];
    }

    /** The areas a platform keeps crawlers out of by default (its admin and system paths). @return array{block:list<string>,allow:list<string>} */
    public static function platformRules(string $platform): array
    {
        return match (strtolower($platform)) {
            'wordpress' => ['block' => ['/wp-admin/', '/wp-login.php', '/xmlrpc.php', '/?s=', '/search/'], 'allow' => ['/wp-admin/admin-ajax.php']],
            'piwigo' => ['block' => ['/admin.php', '/install.php', '/identification.php', '/password.php', '/register.php', '/profile.php', '/include/', '/_data/', '/language/', '/plugins/', '/themes/', '/local/'], 'allow' => ['/_data/i/', '/themes/*/*.css', '/themes/*/*.js', '/plugins/*.css', '/plugins/*.js']],
            'woocommerce' => ['block' => ['/cart/', '/checkout/', '/my-account/', '/*?add-to-cart=*'], 'allow' => []],
            default => ['block' => [], 'allow' => []],
        };
    }

    /** @return list<string> the sitemap addresses to name: the owner's, plus what Sitewright knows about the site */
    public static function sitemapsFor(int $siteId, string $platform, array $opt): array
    {
        $db = Database::getInstance(); $site = $db->fetchOne('SELECT base_url FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $siteId]); $base = rtrim((string)($site['base_url'] ?? ''), '/'); $out = $opt['sitemaps'];
        if ($opt['auto_sitemaps']) {
            foreach (PiwigoPlugin::sitemapsFor($siteId) as $u) { $out[] = $u; }
            $pf = $db->fetchOne('SELECT found, value, state FROM `' . $db->t('site_profile') . '` WHERE site_id = :s AND field = :f', ['s' => $siteId, 'f' => 'sitemap_url']); $pu = in_array($pf['state'] ?? '', ['used', 'manual'], true) && ($pf['value'] ?? '') !== '' ? (string)$pf['value'] : (string)($pf['found'] ?? ''); if (preg_match('#^https?://\\S+$#i', $pu)) { $out[] = $pu; }   // the sitemap the site profile found (the old `sitemaps` table lists pages, not sitemap files)
            if ($base !== '' && in_array(strtolower($platform), ['discourse'], true)) { $out[] = $base . '/sitemap.xml'; }
            if ($base !== '' && strtolower($platform) === 'wordpress' && !$out) { $out[] = $base . '/wp-sitemap.xml'; }
        }
        return array_slice(array_values(array_unique(array_filter($out, static fn ($u): bool => is_string($u) && preg_match('#^https?://#i', $u) === 1))), 0, 10);
    }

    /** What to change about the Sitemap lines and why. @param list<string> $named the addresses the file will name @return list<array{action:string,url:string,why:string}> */
    public static function advice(int $siteId, string $platform, array $named, ?string $live): array
    {
        $db = Database::getInstance(); $site = $db->fetchOne('SELECT base_url FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $siteId]); $base = rtrim((string)($site['base_url'] ?? ''), '/'); $host = strtolower((string)parse_url($base, PHP_URL_HOST));
        $isFile = static fn (string $u): bool => preg_match('#\.(xml|php|gz|txt)(\?.*)?$#i', (string)parse_url($u, PHP_URL_PATH) . (parse_url($u, PHP_URL_QUERY) !== null ? '?' . parse_url($u, PHP_URL_QUERY) : '')) === 1 || stripos((string)parse_url($u, PHP_URL_PATH), 'sitemap') !== false;
        $liveLines = []; foreach (preg_split('/\R/', (string)$live) ?: [] as $l) { if (preg_match('/^\s*sitemap:\s*(\S+)/i', $l, $m)) { $liveLines[] = $m[1]; } }
        $out = []; $seen = [];
        foreach (array_unique(array_merge($named, $liveLines)) as $u) {
            if (!$isFile($u)) { $out[] = ['action' => 'remove', 'url' => $u, 'why' => 'This looks like a web page, not a sitemap file. Search engines expect an XML sitemap here and report an error when they get a page.']; $seen[$u] = 1; continue; }
            $h = strtolower((string)parse_url($u, PHP_URL_HOST)); if ($host !== '' && $h !== '' && $h !== $host && $h !== 'www.' . $host && 'www.' . $h !== $host) { $out[] = ['action' => 'check', 'url' => $u, 'why' => 'It is on ' . $h . ', not on this site\'s address (' . $host . '). Search engines accept that only when you control both; if it is a different site or an old address, remove it.']; }
        }
        $cands = []; foreach (PiwigoPlugin::sitemapsFor($siteId) as $u) { $cands[$u] = 'The Sitewright plugin on the gallery publishes this sitemap with only the public photos and albums.'; }
        if ($base !== '') { if (strtolower($platform) === 'wordpress') { $cands[$base . '/wp-sitemap.xml'] = 'WordPress builds this sitemap by itself (your SEO plugin may replace it with its own address).'; } if (strtolower($platform) === 'discourse') { $cands[$base . '/sitemap.xml'] = 'Discourse publishes this sitemap by itself.'; } }
        foreach ($cands as $u => $why) { if (!in_array($u, $named, true) && !in_array($u, $liveLines, true)) { $out[] = ['action' => 'add', 'url' => $u, 'why' => $why . ' Naming it in robots.txt is how crawlers find it.']; } }
        if (!$named && !$cands) { $out[] = ['action' => 'check', 'url' => '', 'why' => 'No sitemap is known for this site. Create one in your SEO plugin or site builder, then paste its address into "More sitemap addresses".']; }
        return $out;
    }

    /** True when the file as served carries Cloudflare's managed block or content signals (Cloudflare adds them above the site's own file). */
    public static function cloudflareInText(?string $t): bool
    {
        return $t !== null && preg_match('/^#\s*(BEGIN|END) Cloudflare Managed|^Content-Signal:|^#\s*As a condition of accessing this website/mi', $t) === 1;
    }

    /** What Cloudflare does to this domain's robots.txt, read only. @return array{in_file:bool,managed:?bool,ai_bots:?string,notes:list<array{text:string,fix:?string,label:string}>,error:?string} */
    public static function cloudflare(int $siteId, ?string $live, array $opt): array
    {
        $o = ['in_file' => self::cloudflareInText($live), 'managed' => null, 'ai_bots' => null, 'notes' => [], 'error' => null];
        if (CloudflareEdit::configured() && ($cf = CloudflareEdit::fromConfig()) !== null) {
            try {
                $db = Database::getInstance(); $site = $db->fetchOne('SELECT base_url FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $siteId]); $zone = $cf->zoneFor((string)parse_url((string)($site['base_url'] ?? ''), PHP_URL_HOST));
                if ($zone !== null) { $b = $cf->botSettings($zone['id']); $o['managed'] = $b['managed']; $o['ai_bots'] = $b['ai_bots']; }
            } catch (CloudflareException $e) { $o['error'] = str_contains($e->getMessage(), 'did not allow') ? 'this token cannot read Bot Management on the zone. In Cloudflare (My Profile, API Tokens) edit the token for changes and add Zone, Bot Management, Edit for this zone (Edit also lets Sitewright make the changes offered here). The file itself is still checked without it.' : $e->getMessage(); }
        }
        $on = $o['managed'] === true || ($o['managed'] === null && $o['in_file']); $ai = ($opt['ai'] ?? 'allow') === 'block' ? 'block' : 'disabled'; $has = $o['managed'] !== null || $o['ai_bots'] !== null;
        if ($on) { $o['notes'][] = ['text' => 'Cloudflare adds its own robots.txt rules (its "managed robots.txt" and content signals) above this file for this domain. Yours still apply, but the AI crawlers Cloudflare turns away stay turned away whatever you write here, and its content signals state its AI choices.' . ($o['managed'] === true ? '' : ' Add the Cloudflare token for changes (Settings, Integrations) and Sitewright can switch it off for you.'), 'fix' => $o['managed'] === true ? 'cf_managed_robots' : null, 'label' => 'Turn off Cloudflare\'s managed robots.txt']; }
        if ($o['ai_bots'] !== null && $o['ai_bots'] !== $ai && !($ai === 'disabled' && $o['ai_bots'] === 'disabled')) {
            $o['notes'][] = ['text' => $ai === 'disabled' ? 'Cloudflare is set to block AI bots at its edge (' . $o['ai_bots'] . '), so they never reach the site, even though your choice here is to let AI crawlers read it.' : 'Your choice here is to turn AI crawlers away, but Cloudflare is not blocking them at its edge. robots.txt is only a request; Cloudflare can enforce it.', 'fix' => 'cf_ai_bots', 'label' => $ai === 'disabled' ? 'Let AI bots in at Cloudflare' : 'Block AI bots at Cloudflare'];
        }
        return $o;
    }

    /** The robots.txt (or, in "block" mode, the managed block) for these choices. @param list<string> $sitemaps */
    public static function build(array $opt, string $platform, array $sitemaps): string
    {
        $rules = self::platformRules($platform); $block = $opt['block_paths']; $allow = $opt['allow_paths'];
        if ($opt['platform_rules']) { $block = array_values(array_unique(array_merge($rules['block'], $block))); $allow = array_values(array_unique(array_merge($rules['allow'], $allow))); }
        $L = ['User-agent: *'];
        foreach ($allow as $p) { $L[] = 'Allow: ' . $p; }
        foreach ($block as $p) { $L[] = 'Disallow: ' . $p; }
        if (count($L) === 1) { $L[] = 'Disallow:'; }   // an explicit "everything is allowed"
        if ($opt['crawl_delay'] > 0) { $L[] = 'Crawl-delay: ' . $opt['crawl_delay']; }
        $ai = $opt['ai'] === 'block' ? array_values(array_diff($opt['ai_agents'], $opt['block_agents'])) : [];
        foreach (array_merge($ai, $opt['block_agents']) as $a) { $L[] = ''; $L[] = 'User-agent: ' . $a; $L[] = 'Disallow: /'; }
        if ($opt['extra'] !== '') { $L[] = ''; foreach (explode("\n", $opt['extra']) as $x) { $L[] = rtrim($x); } }
        if ($sitemaps) { $L[] = ''; foreach ($sitemaps as $u) { $L[] = 'Sitemap: ' . $u; } }
        $text = implode("\n", $L) . "\n";
        return $opt['mode'] === 'block' ? self::START . "\n" . $text . self::END . "\n" : "# robots.txt, managed with Sitewright\n" . $text;
    }

    /** "block" mode: the live file with Sitewright's block replaced (or added at the end); the rest of the file is kept. */
    public static function merge(string $live, string $block): string
    {
        $live = str_replace("\r\n", "\n", $live); $re = '/\n?' . preg_quote(self::START, '/') . '.*?' . preg_quote(self::END, '/') . "\n?/s";
        $rest = rtrim((string)preg_replace($re, "\n", $live)) . "\n";
        return $rest . "\n" . $block;
    }

    public static function normalize(string $t): string
    {
        return implode("\n", array_filter(array_map(static fn ($l): string => trim((string)preg_replace('/\s+/', ' ', preg_replace('/#.*$/', '', $l) ?? '')), explode("\n", str_replace("\r\n", "\n", $t))), static fn ($l): bool => $l !== ''));
    }

    // ------------------------------------------------------------------ the site's own file

    /** @return array{text:?string,status:int,at:?string} what is stored */
    public static function stored(int $siteId): array
    {
        $db = Database::getInstance(); $r = $db->fetchOne('SELECT live_text, live_status, live_at FROM `' . $db->t('site_robots') . '` WHERE site_id = :s', ['s' => $siteId]) ?? [];
        return ['text' => $r['live_text'] ?? null, 'status' => (int)($r['live_status'] ?? 0), 'at' => $r['live_at'] ?? null];
    }

    public static function options(int $siteId): array
    {
        $db = Database::getInstance(); $r = $db->fetchOne('SELECT options FROM `' . $db->t('site_robots') . '` WHERE site_id = :s', ['s' => $siteId]);
        $o = $r && $r['options'] !== null ? json_decode((string)$r['options'], true) : null;
        return self::clean(is_array($o) ? $o : []);
    }

    public static function saveOptions(int $siteId, array $in): array
    {
        $o = self::clean($in); $db = Database::getInstance();
        $db->query('INSERT INTO `' . $db->t('site_robots') . '` (site_id, options) VALUES (:s, :o) ON DUPLICATE KEY UPDATE options = VALUES(options)', ['s' => $siteId, 'o' => json_encode($o, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
        return $o;
    }

    /** Reads the site's live robots.txt now and keeps it. @return array{text:?string,status:int,at:string} */
    public static function readLive(int $siteId): array
    {
        $db = Database::getInstance(); $site = $db->fetchOne('SELECT base_url FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $siteId]) ?? throw new JobFailedException('Site not found', 404);
        $text = null; $status = 0;
        try { $r = SafeHttpClient::default()->get(rtrim((string)$site['base_url'], '/') . '/robots.txt', ['max_bytes' => 524288, 'timeout' => 20]); $status = (int)$r['status']; if ($status === 200) { $text = mb_substr(str_replace("\r\n", "\n", (string)$r['body']), 0, 100000); } }
        catch (FetchException) { $status = 0; }
        $now = gmdate('Y-m-d H:i:s');
        $db->query('INSERT INTO `' . $db->t('site_robots') . '` (site_id, live_text, live_status, live_at) VALUES (:s, :t, :c, :a) ON DUPLICATE KEY UPDATE live_text = VALUES(live_text), live_status = VALUES(live_status), live_at = VALUES(live_at)', ['s' => $siteId, 't' => $text, 'c' => $status, 'a' => $now]);
        return ['text' => $text, 'status' => $status, 'at' => $now];
    }

    /** What the page shows. @return array<string,mixed> */
    public static function view(int $siteId): array
    {
        $platform = strtolower((string)(Remedies::contextFor($siteId, 'admin')['platform'] ?? '')); $platform = $platform !== '' ? $platform : (PiwigoPlugin::paired($siteId) ? 'piwigo' : '');
        $forum = Discourse::status($siteId)['connected']; if ($forum) { $platform = 'discourse'; }
        $o = self::options($siteId); if ($forum && !self::hasSaved($siteId)) { $o['mode'] = 'block'; $o['platform_rules'] = false; }   // a forum keeps Discourse's own file and gets a block added
        $sm = self::sitemapsFor($siteId, $platform, $o); $gen = self::build($o, $platform, $sm); $live = self::stored($siteId);
        $final = $o['mode'] === 'block' ? self::merge((string)$live['text'], $gen) : $gen;
        $cfl = self::cloudflare($siteId, $live['text'], $o); $nf = self::normalize($final); $nl = $live['text'] === null ? '' : self::normalize($live['text']);
        $inSync = $live['text'] !== null && ($nl === $nf || ($cfl['in_file'] && str_ends_with($nl, $nf)));   // Cloudflare puts its block above the site's own file
        [$can, $hint] = self::targets($siteId, $platform, $forum); $db = Database::getInstance(); $ap = $db->fetchOne('SELECT applied_method, applied_at FROM `' . $db->t('site_robots') . '` WHERE site_id = :s', ['s' => $siteId]);
        return ['platform' => $platform, 'options' => $o, 'ai_agents' => self::AI_AGENTS, 'platform_defaults' => self::platformRules($platform), 'sitemaps' => $sm, 'cloudflare' => $cfl, 'sitemap_advice' => self::advice($siteId, $platform, $sm, $live['text']), 'generated' => $gen, 'result' => $final, 'live' => $live['text'], 'live_status' => $live['status'], 'live_at' => $live['at'], 'in_sync' => $inSync,
            'can_apply' => $can, 'apply_hint' => $hint, 'applied' => ($ap['applied_method'] ?? null) !== null ? ['method' => $ap['applied_method'], 'at' => $ap['applied_at']] : null, 'blocks_everything' => DiscourseSeo::blocksEverything($final)];
    }

    private static function hasSaved(int $siteId): bool
    {
        $db = Database::getInstance();
        return $db->fetchOne('SELECT 1 x FROM `' . $db->t('site_robots') . '` WHERE site_id = :s AND options IS NOT NULL', ['s' => $siteId]) !== null;
    }

    /** Where Sitewright can put the file for this site, and when a plugin is there but not ready, the sentence that says what to do. @return array{0:list<string>,1:string} */
    private static function targets(int $siteId, string $platform, bool $forum): array
    {
        [$can, $hint] = self::pluginTargets($siteId, $platform, $forum);
        $acct = HostingAccounts::forSite($siteId); if ($acct !== null && !in_array($acct['kind'] ?? '', ['mcp', 'ssh'], true) && !$forum) { $can[] = 'hosting'; }   // a host Sitewright can write to (cPanel, Spaceship)
        return [$can, $can ? '' : $hint];
    }

    /** @return array{0:list<string>,1:string} */
    private static function pluginTargets(int $siteId, string $platform, bool $forum): array
    {
        if ($forum) { return [['discourse'], '']; }
        if ($platform === 'piwigo' && PiwigoPlugin::paired($siteId)) {
            $st = PiwigoPlugin::status($siteId);
            if (version_compare((string)($st['version'] ?: '0'), PiwigoPlugin::ROBOTS_MIN_VERSION, '<')) { return [[], 'Update the Sitewright plugin in Piwigo to version ' . PiwigoPlugin::ROBOTS_MIN_VERSION . ' or newer to let Sitewright write robots.txt.']; }
            return ($st['features']['robots'] ?? false) === true ? [['piwigo'], ''] : [[], 'In Piwigo, open the Sitewright plugin settings and tick "robots", then wait for the next sync (or press Sync).'];
        }
        if ($platform === 'wordpress') {
            $c = Remedies::contextFor($siteId, 'admin'); if (!$c['connected']) { return [[], '']; }
            if (version_compare((string)($c['plugin_version'] ?: '0'), self::WP_MIN_VERSION, '<')) { return [[], 'Update the Sitewright plugin on this site to version ' . self::WP_MIN_VERSION . ' or newer to let Sitewright write robots.txt.']; }
            return ($c['features']['robots'] ?? false) === true ? [['wordpress'], ''] : [[], 'In WordPress, open Settings, Sitewright and tick "Control robots.txt", then wait for the next sync (or press Sync).'];
        }
        return [[], ''];
    }

    /** One signed call to the site's plugin /robots route; its refusals become sentences the user can act on. @return array<string,mixed> @throws JobFailedException */
    private static function pluginCall(int $siteId, string $method, string $verb, ?array $body): array
    {
        try {
            if ($method === 'piwigo') { return PiwigoPlugin::call($siteId, $verb, '/robots', $body, 'robots'); }
            $db = Database::getInstance(); $site = $db->fetchOne('SELECT id, base_url, secret_enc FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $siteId]);
            if (!$site || (string)$site['secret_enc'] === '') { throw new JobFailedException('This site is not connected through the Sitewright plugin.', 409); }
            try { $secret = Crypto::decrypt((string)$site['secret_enc'], 'site:' . $siteId); } catch (ConfigException) { throw new JobFailedException('The stored plugin secret cannot be read: connect the plugin again.', 409); }
            return SiteSync::call($site, $secret, $verb, '/sitewright/v1/robots', $body);
        } catch (JobFailedException $e) {
            if ($e->httpStatus === 403) { throw new JobFailedException('The site owner has not ticked "' . ($method === 'piwigo' ? 'robots' : 'Control robots.txt') . '" in the Sitewright plugin settings.', 409); }
            if ($e->getMessage() === SiteSync::NOT_FOUND) { throw new JobFailedException('Update the Sitewright plugin on this site to version ' . ($method === 'piwigo' ? PiwigoPlugin::ROBOTS_MIN_VERSION : self::WP_MIN_VERSION) . ' or newer.', 409); }
            throw $e;
        } catch (JobRetryException $e) { throw new JobFailedException('Could not reach the site: ' . $e->getMessage(), 502); }
    }

    /** After robots.txt changed on the site: ask Cloudflare to forget its cached copy (best effort; never fails the apply). @return string a sentence for the user, or '' */
    private static function purge(int $siteId): string
    {
        if (!CloudflareEdit::configured() || ($cf = CloudflareEdit::fromConfig()) === null) { return ''; }
        try {
            $db = Database::getInstance(); $site = $db->fetchOne('SELECT base_url FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $siteId]); $base = rtrim((string)($site['base_url'] ?? ''), '/'); $zone = $cf->zoneFor((string)parse_url($base, PHP_URL_HOST));
            if ($zone === null || $base === '') { return ''; }
            $cf->purge($zone['id'], [$base . '/robots.txt']); return ' Cloudflare\'s cached copy of robots.txt was cleared.';
        } catch (CloudflareException $e) { return ' Cloudflare\'s cached copy could not be cleared (' . mb_substr($e->getMessage(), 0, 120) . ').'; }
    }

    private static function remember(int $siteId, ?string $method): void
    {
        $db = Database::getInstance();
        $db->query('INSERT INTO `' . $db->t('site_robots') . '` (site_id, applied_method, applied_at) VALUES (:s, :m, :a) ON DUPLICATE KEY UPDATE applied_method = VALUES(applied_method), applied_at = VALUES(applied_at)', ['s' => $siteId, 'm' => $method, 'a' => $method === null ? null : gmdate('Y-m-d H:i:s')]);
    }

    /** Sends the result to the site: a Discourse forum through its admin API, a WordPress or Piwigo site through its Sitewright plugin. @return array{message:string} @throws JobFailedException */
    public static function apply(int $siteId, string $method, bool $confirm, array $user): array
    {
        if ($method === 'hosting') {
            $v = self::view($siteId);
            if (!in_array('hosting', $v['can_apply'], true)) { throw new JobFailedException('This site is not tied to a hosting account Sitewright can write to (Hosting page).', 409); }
            if ($v['blocks_everything'] && !$confirm) { throw new JobFailedException('This text keeps every search engine out of the whole site.', 409); }
            $t = HostingFiles::target($siteId); $cur = HostingFiles::read($t['client'], $t['docroot'], 'robots.txt');
            $text = $v['options']['mode'] === 'block' ? self::merge((string)$cur['content'], $v['generated']) : $v['generated'];   // the file on the host is the base, not the public copy (a CDN may add to that one)
            HostingFiles::writeLogged($siteId, $t, 'robots.txt', $cur, $text, $user); self::remember($siteId, 'hosting'); $pg = self::purge($siteId); self::readLive($siteId);
            Audit::log('robots_apply', isset($user['id']) ? (int)$user['id'] : null, (string)($user['username'] ?? ''), 'site #' . $siteId . ', hosting');
            return ['message' => 'robots.txt is now on the host (' . $t['docroot'] . '). "Remove Sitewright\'s robots.txt" puts the earlier file back.' . $pg];
        }
        if (in_array($method, ['wordpress', 'piwigo'], true)) {
            $v = self::view($siteId);
            if (!in_array($method, $v['can_apply'], true)) { throw new JobFailedException($v['apply_hint'] !== '' ? $v['apply_hint'] : 'This site cannot be changed from here: copy or download the text and put it in the site\'s root as robots.txt.', 409); }
            if ($v['blocks_everything'] && !$confirm) { throw new JobFailedException('This text keeps every search engine out of the whole site.', 409); }
            $now = self::pluginCall($siteId, $method, 'GET', null);
            if ($method === 'wordpress' && ($now['physical_file'] ?? false) === true) { throw new JobFailedException('A real robots.txt file sits in this site\'s folder, and the web server shows that file instead of WordPress\'s. Delete or rename it (it is not touched from here), then apply again.', 409); }
            self::pluginCall($siteId, $method, 'POST', ['text' => $v['result']]); self::remember($siteId, $method); $pg = self::purge($siteId); self::readLive($siteId);
            Audit::log('robots_apply', isset($user['id']) ? (int)$user['id'] : null, (string)($user['username'] ?? ''), 'site #' . $siteId . ', ' . $method);
            return ['message' => 'robots.txt is now set on the site. You can take it away again with "Remove Sitewright\'s robots.txt".' . $pg];
        }
        if ($method !== 'discourse' || !Discourse::status($siteId)['connected']) { throw new JobFailedException('This site cannot be changed from here: copy or download the text and put it in the site\'s root as robots.txt.', 409); }
        $v = self::view($siteId); $o = $v['options'];
        $text = $o['mode'] === 'block' ? self::merge(DiscourseSeo::robots($siteId)['text'], $v['generated']) : $v['generated'];   // the forum's own text is the base, not the public file (a CDN may add to that one)
        $r = DiscourseSeo::saveRobots($siteId, $text, $confirm, $user); $pg = self::purge($siteId); self::readLive($siteId);
        if ($pg !== '' && isset($r['message']) && is_string($r['message'])) { $r['message'] .= $pg; }
        return $r;
    }

    /** Takes back what apply() put on a WordPress or Piwigo site: the site's own robots.txt returns (a file that was there before is put back). @return array{message:string} @throws JobFailedException */
    public static function revert(int $siteId, array $user): array
    {
        $db = Database::getInstance(); $row = $db->fetchOne('SELECT applied_method FROM `' . $db->t('site_robots') . '` WHERE site_id = :s', ['s' => $siteId]);
        $m = (string)($row['applied_method'] ?? '');
        if ($m === 'hosting') { $msg = HostingFiles::revert($siteId, 'robots.txt', $user); self::remember($siteId, null); $pg = self::purge($siteId); self::readLive($siteId); Audit::log('robots_revert', isset($user['id']) ? (int)$user['id'] : null, (string)($user['username'] ?? ''), 'site #' . $siteId . ', hosting'); return ['message' => $msg . $pg]; }
        if (!in_array($m, ['wordpress', 'piwigo'], true)) { throw new JobFailedException('Sitewright has not put a robots.txt on this site.', 409); }
        self::pluginCall($siteId, $m, 'POST', ['text' => null]); self::remember($siteId, null); $pg = self::purge($siteId); self::readLive($siteId);
        Audit::log('robots_revert', isset($user['id']) ? (int)$user['id'] : null, (string)($user['username'] ?? ''), 'site #' . $siteId . ', ' . $m);
        return ['message' => 'Sitewright\'s robots.txt is removed; the site\'s own file is back.' . $pg];
    }
}
