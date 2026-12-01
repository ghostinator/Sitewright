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
            foreach ($db->fetchAll('SELECT url FROM `' . $db->t('sitemaps') . '` WHERE project_id = :p ORDER BY id LIMIT 5', ['p' => $siteId]) as $r) { $out[] = (string)$r['url']; }
            if ($base !== '' && in_array(strtolower($platform), ['discourse'], true)) { $out[] = $base . '/sitemap.xml'; }
            if ($base !== '' && strtolower($platform) === 'wordpress' && !$out) { $out[] = $base . '/wp-sitemap.xml'; }
        }
        return array_slice(array_values(array_unique(array_filter($out, static fn ($u): bool => is_string($u) && preg_match('#^https?://#i', $u) === 1))), 0, 10);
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
        $inSync = $live['text'] !== null && self::normalize($live['text']) === self::normalize($final);
        return ['platform' => $platform, 'options' => $o, 'ai_agents' => self::AI_AGENTS, 'platform_defaults' => self::platformRules($platform), 'sitemaps' => $sm, 'generated' => $gen, 'result' => $final, 'live' => $live['text'], 'live_status' => $live['status'], 'live_at' => $live['at'], 'in_sync' => $inSync,
            'can_apply' => $forum ? ['discourse'] : [], 'blocks_everything' => DiscourseSeo::blocksEverything($final)];
    }

    private static function hasSaved(int $siteId): bool
    {
        $db = Database::getInstance();
        return $db->fetchOne('SELECT 1 x FROM `' . $db->t('site_robots') . '` WHERE site_id = :s AND options IS NOT NULL', ['s' => $siteId]) !== null;
    }

    /** Sends the result to the site where Sitewright can (a Discourse forum). @return array{message:string} @throws JobFailedException */
    public static function apply(int $siteId, string $method, bool $confirm, array $user): array
    {
        if ($method !== 'discourse' || !Discourse::status($siteId)['connected']) { throw new JobFailedException('This site cannot be changed from here yet: copy or download the text and put it in the site\'s root as robots.txt.', 409); }
        $v = self::view($siteId); $o = $v['options'];
        $text = $o['mode'] === 'block' ? self::merge(DiscourseSeo::robots($siteId)['text'], $v['generated']) : $v['generated'];   // the forum's own text is the base, not the public file (a CDN may add to that one)
        $r = DiscourseSeo::saveRobots($siteId, $text, $confirm, $user); self::readLive($siteId);
        return $r;
    }
}
