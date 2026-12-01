<?php
/**
 * Plugin Name: Sitewright Agent
 * Description: Lets a Sitewright server (which calls this site; this site never calls out) read the 404 log, push redirect rules that this plugin enforces locally, and read only the extra details the site owner approves under Settings > Sitewright.
 * Version: 1.6.0
 * Requires PHP: 7.4
 * License: MIT
 *
 * Install as a normal plugin (wp-content/plugins/sitewright-agent/sitewright-agent.php) or drop into wp-content/mu-plugins/ (a must-use copy cannot be updated from WordPress). Secret: define('SITEWRIGHT_SECRET', '...') in wp-config.php (preferred)
 * or paste it under Settings > Sitewright. Redirect rules are cached in the database and enforced without contacting Sitewright, so the
 * site keeps working if Sitewright is offline. Stored per 404: path (no query string), referer origin+path, hit counter, last-seen time.
 * No IP addresses and no user agents are stored.
 * Visit counting is OFF until the owner ticks "Visit counts": then a tiny script on each public page tells this site (not a third party) that a page was viewed. Stored per day and page: a number.
 * No IP address, cookie, user agent or visitor id is stored; browsers that send Do Not Track or Global Privacy Control are not counted; signed-in users and known bots are not counted.
 * Updates: OFF until the owner ticks "Check GitHub for plugin updates" under Settings > Sitewright. Then WordPress looks (at most every 12 hours) at this plugin's public GitHub releases and shows
 * the usual "update available" notice. Only the request itself leaves this site (no site name, address, user or visitor data). A normal plugin only; the update itself is WordPress's own.
 * Image text can only be CHANGED (alt text and title of images in the media library, nothing else) when the owner ticks "Change image text".
 * Site fixes: OFF until the owner ticks "Site fixes". Even then nothing changes until Sitewright sends a signed request to switch a fix on (a sync or a read never changes anything).
 * The fixes: standard security headers on public pages, upgrade-insecure-requests, social-sharing tags (only when no SEO plugin is active), a Sitemap line in robots.txt (only when it has none),
 * and making the site visible to search engines (it can only turn visibility ON, never hide a site). Filter 'sitewright_seo_plugin_active' (bool) lets a site or test override SEO plugin detection.
 * Extra details (site info, page list, search titles, existing redirects, store address, media counts, version counts) are OFF until the owner ticks
 * each one under Settings > Sitewright. Never offered: users, e-mail addresses, customers, orders, page text, comments, plugin names.
 */
if (!defined('ABSPATH')) { exit; }

final class Sitewright_Agent
{
    const VERSION = '1.6.0';
    const MAX_SKEW = 300;          // seconds a signature stays valid
    const MAX_RULES = 5000;
    const MAX_404_ROWS = 5000;
    const MAX_ITEMS = 200;         // rows per page of a list route
    const MAX_REDIRECTS = 1000;
    const REPO = 'ghostinator/Sitewright';
    const VISIT_DAYS = 120;        // days of counts kept
    const MAX_VISIT_PATHS = 3000;  // distinct pages kept per day
    const MAX_HITS_PER_MINUTE = 600;

    /** Every optional data type: label and the plain-words list of exactly what is sent. All are off until the owner turns them on. */
    const CONSENT = [
        'site' => ['Site details', 'Site title, tagline, language and time zone.'],
        'content' => ['Page list', 'For each public page and post: its address, title and when it last changed. No text, authors or comments.'],
        'seo' => ['Search titles and descriptions', 'The search title, description and "noindex" flag that Yoast or Rank Math holds for each page.'],
        'redirects' => ['Existing redirects', 'The redirects already set up in the Redirection or Rank Math plugin (from, to, type).'],
        'store' => ['Shop address', 'The shop address saved in WooCommerce settings. No customers, orders or products.'],
        'media' => ['Media library counts', 'How many images there are and how many have no alt text. Counts only; no files or file names.'],
        'versions' => ['Version and update counts', 'WordPress and PHP versions, how many updates are waiting, and the folder names of the plugins that have an update waiting (so a stuck one can be ignored). No theme names, no plugin settings.'],
        'visits' => ['Visit counts', 'Counts page views on this site: for each day and page, how many times it was opened. A small script on your public pages reports each view to this site only. No IP addresses, cookies, user agents or visitor ids are stored; visitors who send Do Not Track or Global Privacy Control, signed-in users and known bots are not counted. Sitewright reads the daily totals and the most viewed pages.'],
        'media_list' => ['Image list (images without alt text)', 'For images that have no alt text: the address, the title, and the title and address of the page or product each image belongs to, so Sitewright can suggest alt text. Nothing about images that already have alt text, and no files are copied.'],
        'media_write' => ['Change image text', 'Lets Sitewright SET the alt text and title of images that are already in your media library, only when someone presses Apply in Sitewright (up to 50 at a time). It cannot upload, delete or change anything else, and every change can be undone from Sitewright.'],
        'site_fixes' => ['Site fixes', 'Lets Sitewright SWITCH ON small fixes on your site, only when someone presses Apply in Sitewright; nothing changes until then. The fixes are: (1) send security headers on public pages (X-Content-Type-Options: nosniff, X-Frame-Options: SAMEORIGIN, Referrer-Policy: strict-origin-when-cross-origin, and on https pages Strict-Transport-Security for one year, which browsers keep enforcing for that year even after you untick this or remove the fix, so if your security certificate later lapses, returning visitors cannot reach the site until it is renewed); (2) on https pages only, ask browsers to load a page\'s http links over https (Content-Security-Policy: upgrade-insecure-requests); (3) add social sharing tags (og:title, og:description, og:image, og:url, twitter:card) to the page head, only when no SEO plugin this plugin can detect is active (if another plugin or your theme already prints these tags, they may appear twice); (4) add a Sitemap line to robots.txt when it has none; (5) set "Discourage search engines" to off, so search engines may index the site (it can never hide your site). It changes no content, no files and no other settings. Together with "Change image text", this is the only choice that lets Sitewright change your site.'],
        'robots' => ['Control robots.txt', 'Lets Sitewright SET the text this site answers at /robots.txt, only when someone presses Apply in Sitewright. The text is kept in this site\'s settings and shown instead of WordPress\'s own file; no file is written. Removing it from Sitewright (or unticking this) brings WordPress\'s own robots.txt back. If a real robots.txt file sits in the site\'s folder, the web server shows that file instead and this cannot change it (Sitewright tells you).'],
    ];

    public static function boot(): void
    {
        add_action('init', [self::class, 'enforce_redirects'], 1);
        add_action('template_redirect', [self::class, 'log_404'], 99);
        add_action('rest_api_init', [self::class, 'register_routes']);
        add_action('wp_footer', [self::class, 'beacon'], 99);
        add_action('send_headers', [self::class, 'send_fix_headers']);
        add_action('wp_head', [self::class, 'social_tags'], 1);
        add_filter('robots_txt', [self::class, 'robots_sitemap_line'], 10, 2);
        add_filter('robots_txt', [self::class, 'robots_override'], 99999, 2);   // last: the text Sitewright set replaces whatever the filters before built
        add_filter('pre_set_site_transient_update_plugins', [self::class, 'inject_update']);
        add_filter('rest_post_dispatch', [self::class, 'no_cache'], 10, 3);
        add_action('admin_menu', [self::class, 'admin_menu']);
        add_action('sitewright_cleanup', [self::class, 'cleanup']);
        if (!wp_next_scheduled('sitewright_cleanup')) { wp_schedule_event(time() + 3600, 'daily', 'sitewright_cleanup'); }
        self::maybe_install();
    }

    // ------------------------------------------------------------------ storage

    private static function table(): string { global $wpdb; return $wpdb->prefix . 'sitewright_404'; }
    private static function seq_table(): string { global $wpdb; return $wpdb->prefix . 'sitewright_seq'; }

    private static function maybe_install(): void
    {
        if (get_option('sitewright_db_version') === self::VERSION) { return; }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $c = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE " . self::table() . " (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            uri_hash CHAR(40) NOT NULL,
            uri VARCHAR(1000) NOT NULL,
            referer VARCHAR(1000) NULL,
            hits INT UNSIGNED NOT NULL DEFAULT 1,
            last_seen DATETIME NOT NULL,
            seq BIGINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY uri_hash (uri_hash),
            KEY seq (seq)
        ) $c;");
        dbDelta("CREATE TABLE " . self::seq_table() . " (id TINYINT UNSIGNED NOT NULL, n BIGINT UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY  (id)) $c;");
        dbDelta("CREATE TABLE " . self::visits_table() . " (
            day DATE NOT NULL,
            path_hash CHAR(40) NOT NULL,
            path VARCHAR(300) NOT NULL,
            views INT UNSIGNED NOT NULL DEFAULT 1,
            PRIMARY KEY  (day, path_hash)
        ) $c;");
        $wpdb->query("INSERT IGNORE INTO " . self::seq_table() . " (id, n) VALUES (1, 0)");
        update_option('sitewright_db_version', self::VERSION, false);
    }

    private static function visits_table(): string { global $wpdb; return $wpdb->prefix . 'sitewright_visits'; }

    private static function next_seq(): int
    {
        global $wpdb;
        $wpdb->query("UPDATE " . self::seq_table() . " SET n = LAST_INSERT_ID(n + 1) WHERE id = 1");
        return (int)$wpdb->get_var("SELECT LAST_INSERT_ID()");
    }

    /** A pasted secret: surrounding spaces and quotes are ignored; anything that is not exactly 64 hex characters is refused (null), never silently shortened. */
    public static function normalise_secret(string $raw): ?string
    {
        $s = strtolower(trim($raw, " \t\n\r\0\x0B\"'"));
        return preg_match('/^[a-f0-9]{64}$/D', $s) === 1 ? $s : null;
    }

    private static function secret(): string
    {
        if (defined('SITEWRIGHT_SECRET') && is_string(SITEWRIGHT_SECRET) && SITEWRIGHT_SECRET !== '') { return SITEWRIGHT_SECRET; }
        return (string)get_option('sitewright_secret', '');
    }

    // ------------------------------------------------------------------ 404 capture

    public static function log_404(): void
    {
        if (!is_404() || is_admin() || !in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) { return; }
        $uri = self::normalize_request_path();
        if ($uri === '' || strlen($uri) > 1000) { return; }
        $ref = '';
        if (!empty($_SERVER['HTTP_REFERER'])) {
            $p = wp_parse_url((string)$_SERVER['HTTP_REFERER']);
            if (!empty($p['scheme']) && !empty($p['host']) && in_array($p['scheme'], ['http', 'https'], true)) {
                $ref = substr($p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '') . ($p['path'] ?? ''), 0, 1000);
            }
        }
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "INSERT INTO " . self::table() . " (uri_hash, uri, referer, hits, last_seen, seq) VALUES (%s, %s, %s, 1, UTC_TIMESTAMP(), %d)
             ON DUPLICATE KEY UPDATE hits = hits + 1, last_seen = UTC_TIMESTAMP(), seq = VALUES(seq), referer = IF(VALUES(referer) = '', referer, VALUES(referer))",
            sha1($uri), $uri, $ref, self::next_seq()
        ));
        if (wp_rand(1, 200) === 1) { self::cleanup(); }
    }

    public static function cleanup(): void
    {
        global $wpdb;
        $t = self::table();
        $wpdb->query("DELETE FROM $t WHERE last_seen < (UTC_TIMESTAMP() - INTERVAL 60 DAY)");
        $over = (int)$wpdb->get_var("SELECT COUNT(*) FROM $t") - self::MAX_404_ROWS;
        if ($over > 0) { $wpdb->query("DELETE FROM $t ORDER BY last_seen ASC LIMIT " . (int)($over + 500)); }
        $v = self::visits_table();
        $wpdb->query("DELETE FROM $v WHERE day < (UTC_DATE() - INTERVAL " . self::VISIT_DAYS . " DAY)");
        foreach (['UTC_DATE()', 'UTC_DATE() - INTERVAL 1 DAY'] as $day) {   // a flood of made-up addresses cannot grow a day without limit: the least viewed are dropped
            $extra = (int)$wpdb->get_var("SELECT COUNT(*) FROM $v WHERE day = $day") - self::MAX_VISIT_PATHS;
            if ($extra > 0) { $wpdb->query("DELETE FROM $v WHERE day = $day ORDER BY views ASC LIMIT " . (int)$extra); }
        }
    }

    /** Answers under /sitewright/v1/ must never be kept by a page cache or CDN: a stale status hides an update, a stale 404 list hides what is new. */
    public static function no_cache($result, $server, $request)
    {
        if ($request instanceof WP_REST_Request && strpos($request->get_route(), '/sitewright/v1/') === 0 && $result instanceof WP_REST_Response) { $result->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0'); $result->header('Pragma', 'no-cache'); }
        return $result;
    }

    // ------------------------------------------------------------------ updates from GitHub (only after the owner ticks it; a normal plugin only)

    /**
     * The newest release whose tag is plugin-vX.Y.Z and that carries a sitewright-agent.zip asset on github.com. @param array<int,mixed> $releases GitHub's releases list
     * @return array{version:string,package:string}|null
     */
    public static function pick_release(array $releases): ?array
    {
        $best = null;
        foreach ($releases as $r) {
            if (!is_array($r) || !empty($r['draft']) || !empty($r['prerelease']) || !preg_match('/^plugin-v(\d{1,3}\.\d{1,3}\.\d{1,3})$/D', (string)($r['tag_name'] ?? ''), $m)) { continue; }
            foreach ((array)($r['assets'] ?? []) as $a) {
                $u = is_array($a) ? (string)($a['browser_download_url'] ?? '') : '';
                if (($a['name'] ?? '') === 'sitewright-agent.zip' && strpos($u, 'https://github.com/' . self::REPO . '/releases/download/') === 0 && ($best === null || version_compare($m[1], $best['version'], '>'))) { $best = ['version' => $m[1], 'package' => $u]; }
            }
        }
        return $best;
    }

    private static function latest_release(): ?array
    {
        $c = get_site_transient('sitewright_latest');
        if (is_array($c)) { return $c['v'] ?? null; }
        $r = wp_remote_get('https://api.github.com/repos/' . self::REPO . '/releases?per_page=20', ['timeout' => 10, 'headers' => ['Accept' => 'application/vnd.github+json', 'User-Agent' => 'Sitewright-Agent/' . self::VERSION]]);
        $ok = !is_wp_error($r) && (int)wp_remote_retrieve_response_code($r) === 200; $v = null;
        if ($ok) { $j = json_decode((string)wp_remote_retrieve_body($r), true); $v = is_array($j) ? self::pick_release($j) : null; }
        set_site_transient('sitewright_latest', ['v' => $v], $ok ? 12 * HOUR_IN_SECONDS : HOUR_IN_SECONDS);   // a failed look is not repeated for an hour
        return $v;
    }

    /** Adds this plugin to WordPress's update list when GitHub has a newer release. Does nothing unless the owner ticked it, and never for a must-use copy. */
    public static function inject_update($transient)
    {
        $file = plugin_basename(__FILE__);
        if (!is_object($transient) || get_option('sitewright_updates') !== '1' || strpos($file, '/') === false) { return $transient; }
        $v = self::latest_release();
        if ($v !== null && version_compare($v['version'], self::VERSION, '>')) {
            $transient->response[$file] = (object)['id' => 'github.com/' . self::REPO, 'slug' => dirname($file), 'plugin' => $file, 'new_version' => $v['version'], 'url' => 'https://github.com/' . self::REPO, 'package' => $v['package'], 'requires_php' => '7.4'];
        }
        return $transient;
    }

    // ------------------------------------------------------------------ visit counting (only after the owner ticks "Visit counts")

    /** Counting runs only while the owner's choice is on. A separate autoloaded flag keeps the check free on every page; the routes still read the real choice from the database. */
    private static function counting(): bool
    {
        return get_option('sitewright_visits_on') === '1';
    }

    /** Prints the small script that reports a view to this same site. Not for signed-in users, the admin, feeds, previews, searches or 404s (those have their own log). */
    public static function beacon(): void
    {
        if (!self::counting() || is_admin() || is_user_logged_in() || is_404() || is_search() || is_feed() || is_preview() || is_customize_preview() || is_robots()) { return; }
        $url = esc_url_raw(rest_url('sitewright/v1/hit'));
        echo '<script id="sitewright-visits">(function(){try{if(navigator.doNotTrack==="1"||window.doNotTrack==="1"||navigator.globalPrivacyControl)return;var u=' . wp_json_encode($url) . ',b=JSON.stringify({p:location.pathname});'
            . 'if(navigator.sendBeacon){navigator.sendBeacon(u,new Blob([b],{type:"application/json"}))}else{fetch(u,{method:"POST",headers:{"Content-Type":"application/json"},body:b,keepalive:true})}}catch(e){}})();</script>' . "\n";
    }

    /** True for crawlers, link previewers, monitors and command-line tools. The user agent is looked at and never stored. */
    public static function is_bot(string $ua): bool
    {
        return $ua === '' || preg_match('/bot|crawl|spider|slurp|preview|fetch|monitor|uptime|check|scan|curl|wget|python|java|go-http|httpclient|headless|lighthouse|pingdom|facebookexternalhit|embedly|node|axios|libwww|okhttp|phantom|selenium|puppeteer|playwright/i', $ua) === 1;
    }

    /** The page path a browser reports, as this site's own path: no query, no fragment, the install folder removed; null when it is not one to count. */
    public static function visit_path(string $raw): ?string
    {
        $p = (string)strtok($raw, '?#');
        if ($p === '' || $p[0] !== '/' || strlen($p) > 300 || substr($p, 0, 2) === '//' || preg_match('/[\x00-\x1F\x7F\s]/', $p) || !mb_check_encoding($p, 'UTF-8')) { return null; }
        $home = rtrim((string)wp_parse_url(home_url(), PHP_URL_PATH), '/');
        if ($home !== '' && strpos($p, $home . '/') === 0) { $p = substr($p, strlen($home)); } elseif ($home !== '' && $p === $home) { $p = '/'; }
        if (preg_match('#^/(wp-admin|wp-json|wp-login\.php|wp-content|wp-includes|xmlrpc\.php)#i', $p)) { return null; }
        return $p;
    }

    public static function route_hit(WP_REST_Request $req)
    {
        $none = new WP_REST_Response(null, 204);
        if (!self::counting() || !self::consent()['visits'] || self::is_bot((string)($_SERVER['HTTP_USER_AGENT'] ?? ''))) { return $none; }
        $p = $req->get_json_params(); $path = is_array($p) && is_string($p['p'] ?? null) ? self::visit_path($p['p']) : null;
        if ($path === null) { return $none; }
        // A cap per minute per sender stops a script inflating the numbers. The address is only hashed into a short-lived counter (60 seconds); it is never stored with a view.
        $ip = (string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? ''); $key = 'sw_hit_' . substr(hash_hmac('sha256', $ip, wp_salt()), 0, 20);
        $n = (int)get_transient($key); if ($n >= self::MAX_HITS_PER_MINUTE) { return $none; }
        set_transient($key, $n + 1, 60);
        global $wpdb;
        $wpdb->query($wpdb->prepare("INSERT INTO " . self::visits_table() . " (day, path_hash, path, views) VALUES (UTC_DATE(), %s, %s, 1) ON DUPLICATE KEY UPDATE views = views + 1", sha1($path), $path));
        if (wp_rand(1, 500) === 1) { self::cleanup(); }
        return $none;
    }

    /** Daily totals and each day's most viewed pages, from a given day on (default: the last 35 days), at most VISIT_DAYS days. */
    public static function route_visits(WP_REST_Request $req)
    {
        if ($e = self::gate('visits')) { return $e; }
        global $wpdb; $v = self::visits_table();
        $from = (string)$req->get_param('from'); if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $from) !== 1) { $from = gmdate('Y-m-d', time() - 35 * 86400); }
        $from = max($from, gmdate('Y-m-d', time() - self::VISIT_DAYS * 86400));
        $days = [];
        foreach ($wpdb->get_results($wpdb->prepare("SELECT day, SUM(views) n FROM $v WHERE day >= %s GROUP BY day ORDER BY day", $from), ARRAY_A) ?: [] as $r) { $days[$r['day']] = ['day' => $r['day'], 'views' => (int)$r['n'], 'pages' => []]; }
        foreach ($days as $d => &$row) {
            foreach ($wpdb->get_results($wpdb->prepare("SELECT path, views FROM $v WHERE day = %s ORDER BY views DESC LIMIT 25", $d), ARRAY_A) ?: [] as $r) { $row['pages'][] = [$r['path'], (int)$r['views']]; }
        }
        unset($row);
        return ['days' => array_values($days), 'today' => gmdate('Y-m-d')];
    }

    /** Request path relative to the site root, query string removed, percent-decoding applied once. */
    private static function normalize_request_path(): string
    {
        $path = (string)wp_parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $home = rtrim((string)wp_parse_url(home_url(), PHP_URL_PATH), '/');
        if ($home !== '' && strpos($path, $home) === 0) { $path = substr($path, strlen($home)); }
        $path = rawurldecode($path);
        $path = preg_replace('/[\x00-\x1F\x7F]+/', '', $path);
        return $path === '' ? '/' : $path;
    }

    // ------------------------------------------------------------------ redirect enforcement

    public static function enforce_redirects(): void
    {
        if (is_admin() || (defined('DOING_AJAX') && DOING_AJAX) || (defined('DOING_CRON') && DOING_CRON) || (defined('REST_REQUEST') && REST_REQUEST)) { return; }
        if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true) || isset($_GET['rest_route'])) { return; }
        $rules = get_option('sitewright_rules', []);
        if (!$rules || !is_array($rules)) { return; }
        $path = self::normalize_request_path();
        if (strpos($path, '/wp-') === 0) { return; }
        $key = $path;
        if (!isset($rules[$key])) { $key = substr($path, -1) === '/' && $path !== '/' ? rtrim($path, '/') : $path . '/'; }
        if (!isset($rules[$key])) { return; }
        [$target, $type] = $rules[$key];
        if ($type === 410 || $type === 451) {
            status_header($type);
            nocache_headers();
            header('Content-Type: text/plain; charset=utf-8');
            echo $type === 410 ? 'Gone' : 'Unavailable For Legal Reasons';
            exit;
        }
        if ($target === '' || self::same_path($target, $path)) { return; }          // never redirect to itself
        if ($target[0] === '/') {
            $q = (string)wp_parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_QUERY);
            $target = home_url($target) . ($q !== '' && strpos($target, '?') === false ? '?' . $q : '');
        }
        wp_redirect($target, $type, 'Sitewright');
        exit;
    }

    private static function same_path(string $target, string $path): bool
    {
        $t = $target[0] === '/' ? $target : (string)wp_parse_url($target, PHP_URL_PATH);
        return rtrim($t, '/') === rtrim($path, '/') && ($target[0] === '/' || wp_parse_url($target, PHP_URL_HOST) === wp_parse_url(home_url(), PHP_URL_HOST));
    }

    // ------------------------------------------------------------------ REST (called by Sitewright)

    public static function register_routes(): void
    {
        $perm = [self::class, 'authorize'];
        register_rest_route('sitewright/v1', '/status', ['methods' => 'GET', 'callback' => [self::class, 'route_status'], 'permission_callback' => $perm]);
        register_rest_route('sitewright/v1', '/404s', ['methods' => 'GET', 'callback' => [self::class, 'route_404s'], 'permission_callback' => $perm]);
        register_rest_route('sitewright/v1', '/hit', ['methods' => 'POST', 'callback' => [self::class, 'route_hit'], 'permission_callback' => '__return_true']);   // public by design: a browser reports a view; it can only add to a counter
        register_rest_route('sitewright/v1', '/redirects', ['methods' => 'POST', 'callback' => [self::class, 'route_redirects'], 'permission_callback' => $perm]);
        foreach (array_keys(self::CONSENT) as $type) {
            if ($type === 'media_list') { register_rest_route('sitewright/v1', '/media-list', ['methods' => 'GET', 'callback' => [self::class, 'route_media_list'], 'permission_callback' => $perm]); continue; }
            if ($type === 'robots') { register_rest_route('sitewright/v1', '/robots', ['methods' => ['GET', 'POST'], 'callback' => [self::class, 'route_robots'], 'permission_callback' => $perm]); continue; }
            if ($type === 'site_fixes') { register_rest_route('sitewright/v1', '/site-fixes', ['methods' => ['GET', 'POST'], 'callback' => [self::class, 'route_site_fixes'], 'permission_callback' => $perm]); continue; }
            if ($type === 'media_write') {   // the only choice that lets Sitewright change something: a POST, nothing else
                register_rest_route('sitewright/v1', '/media-text', ['methods' => 'POST', 'callback' => [self::class, 'route_media_text'], 'permission_callback' => $perm]);
                continue;
            }
            // 'redirects' is the data type; its route is /existing-redirects because POST /redirects already pushes rules the other way
            $path = $type === 'redirects' ? 'existing-redirects' : $type;
            $cb = $type === 'redirects' ? 'route_redirects_list' : 'route_' . $type;
            register_rest_route('sitewright/v1', '/' . $path, ['methods' => 'GET', 'callback' => [self::class, $cb], 'permission_callback' => $perm]);
        }
    }

    /** HMAC-SHA256(secret, METHOD \n route \n t \n nonce \n sha256(body)); time window; each signature usable once. */
    public static function authorize(WP_REST_Request $req)
    {
        $secret = self::secret();
        if ($secret === '') { return new WP_Error('sitewright_unconfigured', 'Secret not set', ['status' => 403]); }
        $h = (string)$req->get_header('x-sitewright-signature');
        if (!preg_match('/^t=(\d{9,12}),n=([a-f0-9]{16,32}),s=([a-f0-9]{64})$/D', $h, $m)) { return new WP_Error('sitewright_denied', 'Bad signature', ['status' => 401]); }
        $t = (int)$m[1];
        if (abs(time() - $t) > self::MAX_SKEW) { return new WP_Error('sitewright_denied', 'Stale signature', ['status' => 401]); }
        $expect = hash_hmac('sha256', strtoupper($req->get_method()) . "\n" . $req->get_route() . "\n" . $t . "\n" . $m[2] . "\n" . hash('sha256', (string)$req->get_body()), $secret);
        if (!hash_equals($expect, $m[3])) { return new WP_Error('sitewright_denied', 'Bad signature', ['status' => 401]); }
        $nonce = 'sitewright_sig_' . substr($m[3], 0, 40);
        if (get_transient($nonce) !== false) { return new WP_Error('sitewright_denied', 'Replay', ['status' => 401]); }
        set_transient($nonce, 1, self::MAX_SKEW * 2);
        return true;
    }

    public static function route_status(WP_REST_Request $req): array
    {
        $rules = get_option('sitewright_rules', []);
        return ['plugin_version' => self::VERSION,   // WordPress and PHP versions are not here: they are the owner's "versions" choice
            'rules_version' => (string)get_option('sitewright_rules_version', ''), 'rules_count' => is_array($rules) ? count($rules) : 0, 'time' => time(),
            'features' => self::consent()];
    }

    public static function route_404s(WP_REST_Request $req): array
    {
        global $wpdb;
        $since = max(0, (int)$req->get_param('since_seq'));
        $limit = max(1, min(500, (int)($req->get_param('limit') ?: 500)));
        $rows = $wpdb->get_results($wpdb->prepare("SELECT seq, uri, referer, hits, last_seen FROM " . self::table() . " WHERE seq > %d ORDER BY seq ASC LIMIT %d", $since, $limit), ARRAY_A) ?: [];
        $items = array_map(static function (array $r): array {
            return ['seq' => (int)$r['seq'], 'uri' => $r['uri'], 'referer' => $r['referer'], 'hits' => (int)$r['hits'], 'last_seen' => $r['last_seen'] . ' UTC'];
        }, $rows);
        return ['items' => $items, 'max_seq' => $items ? $items[count($items) - 1]['seq'] : $since];
    }

    public static function route_redirects(WP_REST_Request $req)
    {
        $p = $req->get_json_params();
        $in = is_array($p['rules'] ?? null) ? $p['rules'] : null;
        $version = is_string($p['version'] ?? null) ? substr($p['version'], 0, 64) : '';
        if ($in === null || count($in) > self::MAX_RULES) { return new WP_Error('sitewright_bad_rules', 'rules must be a list of at most ' . self::MAX_RULES, ['status' => 400]); }
        $rules = [];
        foreach ($in as $r) {
            $src = is_array($r) && is_string($r['source'] ?? null) ? $r['source'] : '';
            $dst = is_array($r) && is_string($r['target'] ?? null) ? $r['target'] : '';
            $type = is_array($r) ? (int)($r['type'] ?? 0) : 0;
            if ($src === '' || $src[0] !== '/' || strlen($src) > 1000 || preg_match('/[\x00-\x1F\x7F]/', $src . $dst)) { continue; }
            if (!in_array($type, [301, 302, 307, 308, 410, 451], true)) { continue; }
            if ($type < 400) {
                $okTarget = ($dst !== '' && $dst[0] === '/' && substr($dst, 0, 2) !== '//') || (bool)preg_match('#^https?://[^\s/]+#i', $dst);
                if (!$okTarget || strlen($dst) > 1000) { continue; }
            } else { $dst = ''; }
            $rules[$src] = [$dst, $type];
        }
        update_option('sitewright_rules', $rules, true);
        update_option('sitewright_rules_version', $version, false);
        return ['accepted' => count($rules), 'version' => $version];
    }

    // ------------------------------------------------------------------ owner consent and the optional routes

    /** @return array<string,bool> every data type; true only when the owner ticked it (anything else, including a missing option, is off). */
    public static function consent(): array
    {
        // Read from the database, not through get_option(): a persistent object cache (Redis, Memcached; W3 Total Cache keeps separate keys per host) can hold an
        // old copy, and a revoked choice must stop working at once, whatever caches exist or whoever changed the setting (WP-CLI, a restored backup, a database tool).
        global $wpdb;
        $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", 'sitewright_consent'));
        $saved = $raw === null ? [] : maybe_unserialize($raw);
        $saved = is_array($saved) ? $saved : [];
        $out = [];
        foreach (array_keys(self::CONSENT) as $type) { $out[$type] = ($saved[$type] ?? false) === true; }
        return $out;
    }

    private static function gate(string $type): ?WP_Error
    {
        return self::consent()[$type] ? null : new WP_Error('sitewright_not_approved', 'The site owner has not approved sharing this', ['status' => 403]);
    }

    /** Path (and query, for plain permalinks) relative to the site root. */
    private static function rel_path(string $url): string
    {
        $p = wp_parse_url($url);
        $path = (string)($p['path'] ?? '/');
        $home = rtrim((string)wp_parse_url(home_url(), PHP_URL_PATH), '/');
        if ($home !== '' && strpos($path, $home) === 0) { $path = substr($path, strlen($home)); }
        return ($path === '' ? '/' : $path) . (!empty($p['query']) ? '?' . $p['query'] : '');
    }

    private static function text($v, int $max): string
    {
        return mb_substr(trim(preg_replace('/\s+/u', ' ', wp_strip_all_tags((string)$v)) ?? ''), 0, $max);
    }

    public static function route_site(WP_REST_Request $req)
    {
        if ($e = self::gate('site')) { return $e; }
        return ['title' => self::text(get_bloginfo('name'), 200), 'tagline' => self::text(get_bloginfo('description'), 300), 'language' => get_bloginfo('language'),
            'timezone' => wp_timezone_string(), 'url' => home_url('/')];
    }

    /** @return array{0:array<int,array>,1:?int} one page of public pages and posts (ID order, cursor = last ID of the previous page); no attachments and no password-protected pages */
    private static function page_of_posts(WP_REST_Request $req): array
    {
        global $wpdb;
        $cursor = max(0, (int)$req->get_param('cursor'));
        $limit = max(1, min(self::MAX_ITEMS, (int)($req->get_param('limit') ?: self::MAX_ITEMS)));
        $types = array_values(array_diff(get_post_types(['public' => true]), ['attachment']));
        if (!$types) { return [[], null]; }
        $in = implode(',', array_fill(0, count($types), '%s'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT ID, post_type, post_title, post_modified_gmt FROM {$wpdb->posts} WHERE ID > %d AND post_status = 'publish' AND post_password = '' AND post_type IN ($in) ORDER BY ID ASC LIMIT %d",
            array_merge([$cursor], $types, [$limit + 1])
        ), ARRAY_A) ?: [];
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        return [$rows, $more && $rows ? (int)end($rows)['ID'] : null];
    }

    public static function route_content(WP_REST_Request $req)
    {
        if ($e = self::gate('content')) { return $e; }
        [$rows, $next] = self::page_of_posts($req);
        $items = [];
        foreach ($rows as $r) {
            $link = get_permalink((int)$r['ID']);
            if (!$link) { continue; }
            $items[] = ['id' => (int)$r['ID'], 'type' => (string)$r['post_type'], 'path' => self::rel_path($link), 'title' => self::text($r['post_title'], 300), 'modified' => (string)$r['post_modified_gmt'] . ' UTC'];
        }
        return ['items' => $items, 'next' => $next];
    }

    public static function route_seo(WP_REST_Request $req)
    {
        if ($e = self::gate('seo')) { return $e; }
        $plugin = defined('WPSEO_VERSION') ? 'yoast' : (defined('RANK_MATH_VERSION') ? 'rank_math' : 'none');
        if ($plugin === 'none') { return ['plugin' => 'none', 'items' => [], 'next' => null]; }
        [$rows, $next] = self::page_of_posts($req);
        // a value that still holds a template variable (%%title%%, %title%) is not what search engines show; it is left out and counted
        $plain = static function ($v) { $v = self::text($v, 500); return $v === '' || preg_match('/%%?[a-z_]+%%?/i', $v) ? null : $v; };
        $items = []; $templated = 0;
        foreach ($rows as $r) {
            $id = (int)$r['ID'];
            if ($plugin === 'yoast') {
                $title = get_post_meta($id, '_yoast_wpseo_title', true); $desc = get_post_meta($id, '_yoast_wpseo_metadesc', true);
                $noindex = get_post_meta($id, '_yoast_wpseo_meta-robots-noindex', true) === '1';
            } else {
                $title = get_post_meta($id, 'rank_math_title', true); $desc = get_post_meta($id, 'rank_math_description', true);
                $robots = get_post_meta($id, 'rank_math_robots', true); $noindex = is_array($robots) && in_array('noindex', $robots, true);
            }
            $t = $plain($title); $d = $plain($desc);
            if (($t === null && self::text($title, 5) !== '') || ($d === null && self::text($desc, 5) !== '')) { $templated++; }
            if ($t === null && $d === null && !$noindex) { continue; }
            $link = get_permalink($id);
            if ($link) { $items[] = ['id' => $id, 'path' => self::rel_path($link), 'seo_title' => $t, 'seo_description' => $d, 'noindex' => $noindex]; }
        }
        return ['plugin' => $plugin, 'items' => $items, 'next' => $next, 'templated' => $templated];
    }

    public static function route_redirects_existing(): array
    {
        global $wpdb;
        $out = [];
        $has = static fn (string $t): bool => $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($t))) === $t;
        $t = $wpdb->prefix . 'redirection_items';
        if ($has($t)) {
            foreach ($wpdb->get_results($wpdb->prepare("SELECT url, action_data, action_code FROM $t WHERE status = 'enabled' AND regex = 0 AND action_type = 'url' AND match_type = 'url' ORDER BY id LIMIT %d", self::MAX_REDIRECTS), ARRAY_A) ?: [] as $r) {
                $out[] = ['source' => (string)$r['url'], 'target' => (string)$r['action_data'], 'type' => (int)$r['action_code'], 'from' => 'redirection'];
            }
        }
        $t = $wpdb->prefix . 'rank_math_redirections';
        if ($has($t) && count($out) < self::MAX_REDIRECTS) {
            foreach ($wpdb->get_results($wpdb->prepare("SELECT sources, url_to, header_code FROM $t WHERE status = 'active' ORDER BY id LIMIT %d", self::MAX_REDIRECTS), ARRAY_A) ?: [] as $r) {
                $src = maybe_unserialize($r['sources']);
                foreach (is_array($src) ? $src : [] as $one) {
                    if (is_array($one) && ($one['comparison'] ?? '') === 'exact' && is_string($one['pattern'] ?? null)) {
                        $out[] = ['source' => '/' . ltrim($one['pattern'], '/'), 'target' => (string)$r['url_to'], 'type' => (int)$r['header_code'], 'from' => 'rank_math'];
                    }
                }
            }
        }
        return array_slice($out, 0, self::MAX_REDIRECTS);
    }

    /** GET /existing-redirects (the POST /redirects route pushes rules the other way). */
    public static function route_redirects_list(WP_REST_Request $req)
    {
        if ($e = self::gate('redirects')) { return $e; }
        return ['items' => self::route_redirects_existing()];
    }

    public static function route_store(WP_REST_Request $req)
    {
        if ($e = self::gate('store')) { return $e; }
        if (!class_exists('WooCommerce') && get_option('woocommerce_store_address', null) === null) { return ['available' => false]; }
        $country = explode(':', (string)get_option('woocommerce_default_country', ''), 2);
        return ['available' => true, 'street' => self::text(get_option('woocommerce_store_address', ''), 200), 'street2' => self::text(get_option('woocommerce_store_address_2', ''), 200),
            'city' => self::text(get_option('woocommerce_store_city', ''), 100), 'postcode' => self::text(get_option('woocommerce_store_postcode', ''), 20),
            'country' => self::text($country[0], 2), 'region' => self::text($country[1] ?? '', 40)];
    }

    public static function route_media(WP_REST_Request $req)
    {
        if ($e = self::gate('media')) { return $e; }
        global $wpdb;
        $images = (int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type LIKE 'image/%'");
        $noAlt = (int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_wp_attachment_image_alt'
            WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE 'image/%' AND (m.meta_value IS NULL OR m.meta_value = '')");
        return ['images' => $images, 'images_without_alt' => $noAlt];
    }

    /**
     * GET /media-list?cursor=<id>&limit=<n>: image attachments with an EMPTY alt text, in id order, with the page or product each belongs to (when that is public).
     * Images that already have alt text are not listed. Paged by id; at most 100 per page.
     */
    public static function route_media_list(WP_REST_Request $req)
    {
        if ($e = self::gate('media_list')) { return $e; }
        global $wpdb;
        $cursor = max(0, (int)$req->get_param('cursor'));
        $limit = max(1, min(100, (int)($req->get_param('limit') ?: 100)));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT p.ID, p.post_title, p.post_parent FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_wp_attachment_image_alt'
             WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE 'image/%' AND p.ID > %d AND (m.meta_value IS NULL OR m.meta_value = '') ORDER BY p.ID ASC LIMIT %d",
            $cursor, $limit + 1
        ), ARRAY_A) ?: [];
        $more = count($rows) > $limit; $rows = array_slice($rows, 0, $limit);
        $items = [];
        foreach ($rows as $r) {
            $url = wp_get_attachment_url((int)$r['ID']);
            if (!$url) { continue; }
            $parent = (int)$r['post_parent'];
            $public = $parent > 0 && get_post_status($parent) === 'publish' && get_post_field('post_password', $parent) === '';
            $items[] = ['id' => (int)$r['ID'], 'url' => mb_substr($url, 0, 500), 'title' => self::text($r['post_title'], 200),
                'parent_title' => $public ? self::text(get_the_title($parent), 200) : '', 'parent_url' => $public ? mb_substr((string)get_permalink($parent), 0, 500) : ''];
        }
        return ['items' => $items, 'next' => $more && $rows ? (int)end($rows)['ID'] : null];
    }

    /** The media library entry (an image) that this address belongs to, or 0. Resized copies ("-300x200") map to their original. */
    private static function image_id(string $url): int
    {
        if ($url === '' || strlen($url) > 1000 || !preg_match('#^https?://#i', $url)) { return 0; }
        $id = (int)attachment_url_to_postid($url);
        return $id > 0 && get_post_type($id) === 'attachment' && wp_attachment_is_image($id) ? $id : 0;
    }

    /**
     * POST /media-text {items:[{url, alt?, title?}]} (at most 50). Sets the alt text and/or the title of images already in the media library and returns
     * what each one was before, so the change can be undone. An empty alt text is allowed (decorative image); an empty title is ignored.
     */
    public static function route_media_text(WP_REST_Request $req)
    {
        if ($e = self::gate('media_write')) { return $e; }
        $p = $req->get_json_params();
        $items = is_array($p['items'] ?? null) ? $p['items'] : null;
        if ($items === null || $items === [] || count($items) > 50) { return new WP_Error('sitewright_bad_items', 'items must be a list of 1 to 50', ['status' => 400]); }
        $out = [];
        foreach ($items as $it) {
            $url = is_array($it) && is_string($it['url'] ?? null) ? $it['url'] : '';
            $id = self::image_id($url);
            if ($id === 0) { $out[] = ['url' => mb_substr($url, 0, 300), 'ok' => false, 'error' => 'not an image in the media library']; continue; }
            $alt = is_string($it['alt'] ?? null) ? self::text($it['alt'], 500) : null;
            $title = is_string($it['title'] ?? null) ? self::text($it['title'], 200) : null;
            if ($title === '') { $title = null; }
            if ($alt === null && $title === null) { $out[] = ['url' => mb_substr($url, 0, 300), 'ok' => false, 'error' => 'nothing to change']; continue; }
            $prev = ['alt' => (string)get_post_meta($id, '_wp_attachment_image_alt', true), 'title' => (string)get_the_title($id)];
            if ($alt !== null) { update_post_meta($id, '_wp_attachment_image_alt', $alt); }
            if ($title !== null) { wp_update_post(['ID' => $id, 'post_title' => $title]); }
            $out[] = ['url' => mb_substr($url, 0, 300), 'ok' => true, 'id' => $id, 'previous' => $prev];
        }
        return ['results' => $out];
    }

    // ------------------------------------------------------------------ site fixes (owner ticks "Site fixes", then Sitewright switches each fix on with a signed POST)

    const FIX_HEADERS = ['nosniff', 'frame', 'referrer', 'hsts'];
    const FIX_FLAGS = ['upgrade_insecure', 'social', 'robots_sitemap'];

    /** A fix is active only when its option is on AND the owner still has "Site fixes" ticked (read from the database, so unticking stops everything on the next request). */
    private static function fix_on(string $k): bool
    {
        static $ticked = null;   // read once per request: each fix asks, and every read is a database query
        if (get_option('sitewright_fix_' . $k) !== '1') { return false; }
        $ticked ??= self::consent()['site_fixes'];
        return $ticked;
    }

    /**
     * 'rank_math'|'yoast'|'aioseo'|'seopress'|'none'. The one place that detects SEO plugins.
     * Filter 'sitewright_seo_plugin_active' (bool, default true when one was found): return false to treat the site as having none (tests, or a plugin that prints no meta).
     */
    private static function seo_plugin(): string
    {
        $found = 'none';
        if (defined('RANK_MATH_VERSION') || class_exists('RankMath')) { $found = 'rank_math'; }
        elseif (defined('WPSEO_VERSION')) { $found = 'yoast'; }
        elseif (defined('AIOSEO_VERSION') || function_exists('aioseo')) { $found = 'aioseo'; }
        elseif (defined('SEOPRESS_VERSION')) { $found = 'seopress'; }
        return apply_filters('sitewright_seo_plugin_active', $found !== 'none') ? $found : 'none';
    }

    private static function public_request(): bool
    {
        return !is_admin() && !defined('REST_REQUEST') && !defined('DOING_CRON') && !defined('DOING_AJAX') && !defined('XMLRPC_REQUEST');
    }

    /** @return array<string,string> the headers the switched-on fixes want to send now */
    public static function wanted_headers(): array
    {
        $h = [];
        if (self::fix_on('nosniff')) { $h['X-Content-Type-Options'] = 'nosniff'; }
        if (self::fix_on('frame')) { $h['X-Frame-Options'] = 'SAMEORIGIN'; }
        if (self::fix_on('referrer')) { $h['Referrer-Policy'] = 'strict-origin-when-cross-origin'; }
        if (is_ssl() && self::fix_on('hsts')) { $h['Strict-Transport-Security'] = 'max-age=31536000'; }
        if (is_ssl() && self::fix_on('upgrade_insecure')) { $h['Content-Security-Policy'] = 'upgrade-insecure-requests'; }
        return $h;
    }

    public static function send_fix_headers(): void
    {
        if (!self::public_request() || headers_sent()) { return; }
        // cheap exit for the common case (nothing switched on) before the consent lookup
        $any = false; foreach (array_merge(self::FIX_HEADERS, ['upgrade_insecure']) as $k) { if (get_option('sitewright_fix_' . $k) === '1') { $any = true; break; } }
        if (!$any) { return; }
        $sent = array_map(static fn ($l) => strtolower(trim(strtok((string)$l, ':'))), headers_list());
        foreach (self::wanted_headers() as $name => $value) {
            if (!in_array(strtolower($name), $sent, true)) { header($name . ': ' . $value); }   // never overwrite a header another plugin or the server already sent
        }
    }

    public static function social_tags(): void
    {
        if (get_option('sitewright_fix_social') !== '1' || !self::public_request() || is_feed() || is_404() || is_search() || (!is_singular() && !is_front_page() && !is_home())) { return; }
        if (!self::fix_on('social') || self::seo_plugin() !== 'none') { return; }
        $singular = is_singular();
        $post = $singular ? get_post() : null;
        // a password-protected post never gives away its image or text, not even after a visitor entered the password (a page cache could keep that copy)
        $locked = $post instanceof WP_Post && $post->post_password !== '';
        $title = $singular ? get_the_title() : get_bloginfo('name');
        $desc = $singular ? ($post instanceof WP_Post && !$locked ? self::summary($post) : '') : get_bloginfo('description');
        $img = $singular && !$locked ? (string)get_the_post_thumbnail_url($post, 'large') : '';
        if ($img === '') { $img = (string)get_site_icon_url(512); }
        $url = $singular ? get_permalink() : home_url('/');
        $title = self::text($title, 200); $desc = self::text($desc, 300);
        if ($title === '') { return; }
        echo "\n" . '<meta property="og:title" content="' . esc_attr($title) . '">' . "\n";
        if ($desc !== '') { echo '<meta property="og:description" content="' . esc_attr($desc) . '">' . "\n"; }
        if ($img !== '') { echo '<meta property="og:image" content="' . esc_url($img) . '">' . "\n"; }
        if ($url) { echo '<meta property="og:url" content="' . esc_url($url) . '">' . "\n"; }
        echo '<meta name="twitter:card" content="' . ($img !== '' ? 'summary_large_image' : 'summary') . '">' . "\n";
    }

    /** The manual excerpt, else the start of the content as plain text. No the_content filters: they run page builders and counters, and this is the <head>. */
    private static function summary(WP_Post $post): string
    {
        $raw = $post->post_excerpt !== '' ? $post->post_excerpt : $post->post_content;
        return wp_trim_words(wp_strip_all_tags(strip_shortcodes($raw)), 40, '…');
    }

    /** Adds "Sitemap: <core sitemap>" when robots.txt has no Sitemap line. A physical robots.txt file never reaches WordPress (see robots_physical_file). */
    public static function robots_sitemap_line($output, $public)
    {
        if (!$public || get_option('sitewright_fix_robots_sitemap') !== '1' || !self::fix_on('robots_sitemap')) { return $output; }
        if (preg_match('/^\s*Sitemap:/mi', (string)$output) || !function_exists('wp_sitemaps_get_server')) { return $output; }
        $server = wp_sitemaps_get_server();   // when core sitemaps are off nothing is added: an SEO plugin's sitemap address cannot be known for certain
        if (!$server || !$server->sitemaps_enabled()) { return $output; }
        return rtrim((string)$output, "\n") . "\nSitemap: " . esc_url_raw($server->index->get_index_url()) . "\n";
    }

    const ROBOTS_MAX = 100000;

    /** Serves the text Sitewright set, only while the owner still has "Control robots.txt" ticked (read from the database, so unticking stops it on the next request). */
    public static function robots_override($output, $public)
    {
        $t = get_option('sitewright_robots_text', '');
        return is_string($t) && $t !== '' && self::consent()['robots'] ? $t : $output;
    }

    /** GET /robots: what is in force. POST /robots {text:"..."} sets it; {text:null} removes it (WordPress's own file returns). */
    public static function route_robots(WP_REST_Request $req)
    {
        if ($e = self::gate('robots')) { return $e; }
        if ($req->get_method() === 'POST') {
            $p = json_decode((string)$req->get_body(), true);
            if (!is_array($p) || !array_key_exists('text', $p) || !(is_string($p['text']) || $p['text'] === null)) { return new WP_Error('sitewright_bad_robots', 'text must be a string, or null to remove it', ['status' => 400]); }
            if ($p['text'] === null) { delete_option('sitewright_robots_text'); }
            else {
                $t = str_replace("\r\n", "\n", preg_replace('/[^\P{C}\n\t]+/u', '', $p['text']) ?? '');
                $t = rtrim($t, "\n") . "\n";
                if (trim($t) === '' || strlen($t) > self::ROBOTS_MAX) { return new WP_Error('sitewright_bad_robots', 'The text is empty or longer than ' . self::ROBOTS_MAX . ' characters', ['status' => 400]); }
                update_option('sitewright_robots_text', $t, false);
            }
        }
        $t = get_option('sitewright_robots_text', '');
        return ['managed' => is_string($t) && $t !== '', 'text' => is_string($t) && $t !== '' ? $t : null, 'physical_file' => file_exists(ABSPATH . 'robots.txt'), 'search_visible' => (string)get_option('blog_public') === '1'];
    }

    /** What is in force now: HSTS and upgrade-insecure count only when WordPress sees the request as https (they are never sent otherwise). */
    private static function fixes_state(): array
    {
        $on = static fn (string $k): bool => get_option('sitewright_fix_' . $k) === '1';
        $ssl = is_ssl();
        $headers = []; foreach (self::FIX_HEADERS as $k) { $headers[$k] = $on($k) && ($k !== 'hsts' || $ssl); }
        $server = function_exists('wp_sitemaps_get_server') ? wp_sitemaps_get_server() : null;
        return ['headers' => $headers, 'upgrade_insecure' => $on('upgrade_insecure') && $ssl, 'social' => $on('social'), 'robots_sitemap' => $on('robots_sitemap'),
            'search_visible' => (string)get_option('blog_public') === '1', 'seo_plugin' => self::seo_plugin(), 'robots_physical_file' => file_exists(ABSPATH . 'robots.txt'),
            'https' => $ssl, 'core_sitemaps' => $server !== null && (bool)$server->sitemaps_enabled()];
    }

    /** GET /site-fixes: the current state. POST /site-fixes {headers:{nosniff,frame,referrer,hsts}, upgrade_insecure, social, robots_sitemap, search_visible:true}: switches fixes (booleans only; unknown keys ignored). */
    public static function route_site_fixes(WP_REST_Request $req)
    {
        if ($e = self::gate('site_fixes')) { return $e; }
        if ($req->get_method() !== 'POST') { return self::fixes_state(); }
        $p = json_decode((string)$req->get_body(), true);
        if (!is_array($p) || ($p !== [] && array_keys($p) === range(0, count($p) - 1))) { return new WP_Error('sitewright_bad_fixes', 'The body must be a JSON object', ['status' => 400]); }
        $set = [];
        $h = $p['headers'] ?? [];
        if (!is_array($h)) { return new WP_Error('sitewright_bad_fixes', 'headers must be an object', ['status' => 400]); }
        foreach (self::FIX_HEADERS as $k) { if (array_key_exists($k, $h)) { if (!is_bool($h[$k])) { return new WP_Error('sitewright_bad_fixes', "headers.$k must be true or false", ['status' => 400]); } $set[$k] = $h[$k]; } }
        foreach (self::FIX_FLAGS as $k) { if (array_key_exists($k, $p)) { if (!is_bool($p[$k])) { return new WP_Error('sitewright_bad_fixes', "$k must be true or false", ['status' => 400]); } $set[$k] = $p[$k]; } }
        $visible = false;
        if (array_key_exists('search_visible', $p)) {
            if ($p['search_visible'] !== true) { return new WP_Error('sitewright_bad_fixes', 'search_visible can only be set to true: this plugin never hides a site', ['status' => 400]); }
            $visible = true;
        }
        foreach ($set as $k => $v) { update_option('sitewright_fix_' . $k, $v ? '1' : '0', true); }
        if ($visible) { update_option('blog_public', '1'); }
        return self::fixes_state();
    }

    public static function route_versions(WP_REST_Request $req)
    {
        if ($e = self::gate('versions')) { return $e; }
        $core = get_site_transient('update_core'); $pl = get_site_transient('update_plugins'); $th = get_site_transient('update_themes');
        $coreUpdate = false;
        foreach (is_object($core) && is_array($core->updates ?? null) ? $core->updates : [] as $u) { if (is_object($u) && ($u->response ?? '') === 'upgrade') { $coreUpdate = true; } }
        $checked = 0;
        foreach ([$core, $pl, $th] as $o) { if (is_object($o) && !empty($o->last_checked)) { $checked = max($checked, (int)$o->last_checked); } }
        return ['wordpress' => get_bloginfo('version'), 'php' => PHP_VERSION, 'core_update' => $coreUpdate,
            'plugin_updates' => is_object($pl) && is_array($pl->response ?? null) ? count($pl->response) : 0,
            'plugin_update_slugs' => is_object($pl) && is_array($pl->response ?? null) ? array_slice(array_values(array_filter(array_map(static fn ($f) => preg_match('/^[A-Za-z0-9._-]{1,100}$/', $d = strtok((string)$f, '/')) ? strtolower($d) : null, array_keys($pl->response)))), 0, 200) : [],
            'theme_updates' => is_object($th) && is_array($th->response ?? null) ? count($th->response) : 0,
            'active_plugins' => count((array)get_option('active_plugins', [])), 'checked_at' => $checked];
    }

    // ------------------------------------------------------------------ settings page

    public static function admin_menu(): void
    {
        add_options_page('Sitewright', 'Sitewright', 'manage_options', 'sitewright', [self::class, 'settings_page']);
    }

    public static function settings_page(): void
    {
        if (!current_user_can('manage_options')) { return; }
        $fromConst = defined('SITEWRIGHT_SECRET') && SITEWRIGHT_SECRET !== '';
        if (isset($_POST['sitewright_secret']) && check_admin_referer('sitewright_save') && !$fromConst) {
            $s = self::normalise_secret((string)wp_unslash($_POST['sitewright_secret']));
            if ($s === null) {
                echo '<div class="notice notice-error"><p>Not saved. The secret must be exactly 64 characters, 0-9 and a-f, as shown once by Sitewright (Sites, New secret). Check that your browser did not fill in a saved password.</p></div>';
            } else {
                update_option('sitewright_secret', $s, false);
                echo '<div class="updated"><p>Saved.</p></div>';
            }
        }
        if (isset($_POST['sitewright_consent_form']) && check_admin_referer('sitewright_consent_save')) {
            $ticked = isset($_POST['sitewright_consent']) && is_array($_POST['sitewright_consent']) ? array_map('strval', wp_unslash($_POST['sitewright_consent'])) : [];
            $new = [];
            foreach (array_keys(self::CONSENT) as $type) { $new[$type] = in_array($type, $ticked, true); }
            update_option('sitewright_consent', $new, false);
            update_option('sitewright_visits_on', !empty($new['visits']) ? '1' : '0', true);
            echo '<div class="updated"><p>Saved. Sitewright can read only what is ticked.</p></div>';
        }
        if (isset($_POST['sitewright_updates_form']) && check_admin_referer('sitewright_updates_save')) {
            update_option('sitewright_updates', !empty($_POST['sitewright_updates']) ? '1' : '0', false); delete_site_transient('sitewright_latest');
            echo '<div class="updated"><p>Saved.</p></div>';
        }
        $rules = get_option('sitewright_rules', []);
        echo '<div class="wrap"><h1>Sitewright</h1>';
        echo '<p>Secret: <strong>' . (self::secret() !== '' ? 'set' : 'NOT set') . '</strong>' . ($fromConst ? ' (from wp-config.php)' : '') . '. Rules enforced: <strong>' . (is_array($rules) ? count($rules) : 0) . '</strong>. Version ' . esc_html(self::VERSION) . '.</p>';
        if (!$fromConst) {
            echo '<form method="post">'; wp_nonce_field('sitewright_save');
            echo '<p><label>Secret (64 hex characters from Sitewright)<br><input type="password" name="sitewright_secret" class="regular-text" autocomplete="new-password" spellcheck="false"></label></p>';
            submit_button('Save'); echo '</form>';
        }
        $on = self::consent();
        echo '<h2>What Sitewright may read</h2><p>Sitewright always reads the list of missing pages (404s) and sends you the redirects to apply. Everything below is <strong>off</strong> until you tick it. Nothing else is ever offered: no users, e-mail addresses, customers, orders, page text, comments or plugin names.</p>';
        echo '<form method="post">'; wp_nonce_field('sitewright_consent_save'); echo '<input type="hidden" name="sitewright_consent_form" value="1">';
        foreach (self::CONSENT as $type => [$label, $what]) {
            echo '<p><label><input type="checkbox" name="sitewright_consent[]" value="' . esc_attr($type) . '"' . checked($on[$type], true, false) . '> <strong>' . esc_html($label) . '</strong></label><br><span class="description">' . esc_html($what) . '</span></p>';
        }
        submit_button('Save choices'); echo '</form>';
        $mu = strpos(plugin_basename(__FILE__), '/') === false;
        echo '<h2>Plugin updates</h2><form method="post">'; wp_nonce_field('sitewright_updates_save'); echo '<input type="hidden" name="sitewright_updates_form" value="1">';
        echo '<p><label><input type="checkbox" name="sitewright_updates" value="1"' . checked(get_option('sitewright_updates') === '1', true, false) . ($mu ? ' disabled' : '') . '> <strong>Check GitHub for plugin updates</strong></label><br><span class="description">'
            . ($mu ? 'This copy is in mu-plugins, which WordPress cannot update. Move it to wp-content/plugins/sitewright-agent/ and activate it, then tick this.' : 'WordPress looks at this plugin\'s public releases on github.com (at most every 12 hours) and shows the usual update notice. Nothing about your site is sent. Off until you tick it.') . '</span></p>';
        if (!$mu) { submit_button('Save'); } echo '</form>';
        echo '</div>';
    }
}

Sitewright_Agent::boot();
