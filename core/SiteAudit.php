<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * A site audit: one polite crawl that analyses every page and lists concrete problems, compared with the previous audit of the same site.
 * Only extracted facts are stored (no page bodies). Like watch checks, an audit never fails its JOB: an unreachable site ends the audit as
 * "failed" with a reason, so it cannot turn the app's health check red.
 */
final class SiteAudit
{
    /** code => [severity, title, advice] */
    public const CATALOG = [
        'broken_link'           => ['high',   'Broken internal link', 'Fix or remove the link, or redirect the missing page to a relevant one.'],
        'no_https'              => ['high',   'Page is not served over HTTPS', 'Serve the page over HTTPS and redirect the http address to it.'],
        'missing_title'         => ['high',   'No page title', 'Add a unique, descriptive <title> to the page.'],
        'broken_external_link'  => ['medium', 'Broken outside link', 'Update or remove the link to a page that no longer exists (404 or 410).'],
        'missing_description'   => ['medium', 'No meta description', 'Add a meta description that summarises the page.'],
        'missing_h1'            => ['medium', 'No H1 heading', 'Give the page one H1 heading that says what it is about.'],
        'noindex'               => ['medium', 'Page is excluded from search results', 'Intended? Then ignore this. If not, remove the noindex robots tag or header.'],
        'thin_content'          => ['medium', 'Very little content', 'Add useful content, or merge the page into a stronger one.'],
        'slow_page'             => ['medium', 'Slow to load', 'The server took a long time to deliver the HTML: check hosting, caching and heavy plugins.'],
        'missing_viewport'      => ['medium', 'No mobile viewport tag', 'Add <meta name="viewport" content="width=device-width, initial-scale=1> so phones render the page properly.'],
        'duplicate_title'       => ['medium', 'Same title as another page', 'Give each page its own title so search engines can tell them apart.'],
        'duplicate_description' => ['medium', 'Same description as another page', 'Write a different meta description for each page.'],
        'orphan_page'           => ['medium', 'No page links to it', 'Link to the page from a related page or your menu, or unpublish it (and remove it from the sitemap) if it is not meant to be found.'],
        'title_length'          => ['low',    'Title length is off', 'Aim for the title length set in Sitewright Settings, SEO scoring, so it is not cut off in results.'],
        'description_length'    => ['low',    'Description length is off', 'Aim for the description length set in Sitewright Settings, SEO scoring.'],
        'multiple_h1'           => ['low',    'More than one H1', 'Use a single H1 and H2/H3 for the sections below it.'],
        'images_missing_alt'    => ['low',    'Images without alt text', 'Describe each meaningful image in its alt attribute.'],
        'missing_canonical'     => ['low',    'No canonical address', 'Add a canonical link so duplicate addresses do not compete.'],
        'redirected_link'       => ['low',    'Link goes through a redirect', 'Link straight to the final address.'],
        'nap_phone_differs'     => ['medium', 'Phone number differs from yours', 'Use the same number everywhere, or remove the old one. If it is a second line on purpose, ignore this.'],
        'nap_address_differs'   => ['medium', 'Address differs from yours', 'Use the same street and postal code everywhere, including the structured data some plugins add.'],
        'heading_skip'          => ['low',    'Heading levels skip a step', 'Do not jump from, say, H2 to H4: use the next level down so the outline makes sense.'],
        'social_tags_missing'   => ['low',    'Social sharing tags missing', 'Add Open Graph (og:title, og:description, og:image) and a twitter:card tag so shared links look right.'],
        'mixed_content'         => ['high',   'Insecure files on a secure page', 'Load images, scripts and styles over https:// so browsers do not block or warn.'],
        'canonical_multiple'    => ['medium', 'More than one canonical tag', 'Keep a single canonical link: conflicting ones are ignored by search engines.'],
        'canonical_offsite'     => ['low',    'Canonical points to another site', 'Intended? Then ignore this. If not, point the canonical at this page\'s own address.'],
        'image_no_dimensions'   => ['low',    'Images without width and height', 'Give each image width and height attributes so the page does not jump while loading.'],
        'image_not_lazy'        => ['low',    'Images not lazy-loaded', 'Add loading="lazy" to images further down the page so they load only when needed.'],
        'page_heavy'            => ['medium', 'Page HTML is very large', 'Cut the amount of markup (page builders, inline scripts and styles) so the page downloads and renders faster.'],
        'schema_invalid'        => ['medium', 'Structured data is not valid JSON', 'Fix the JSON-LD block so search engines can read it.'],
        'schema_missing_fields' => ['low',    'Structured data lacks required fields', 'Fill in the listed fields so the markup can qualify for rich results.'],
        'hreflang_bad_code'     => ['medium', 'Invalid hreflang language code', 'Use codes like en, en-GB, zh-Hans or x-default.'],
        'hreflang_no_self'      => ['medium', 'Hreflang set does not include this page', 'Every page in a language set must list itself as well as its alternates.'],
        'hreflang_no_x_default' => ['low',    'No x-default hreflang', 'Add an x-default entry for visitors whose language you do not cover.'],
        'nap_phone_varies'      => ['low',    'Several phone numbers across the site', 'Pick the main number in the setup guide; Sitewright then shows which pages use another one.'],
        'redirect_chain'        => ['medium', 'Redirect goes through several steps', 'Point the first address straight at the final page so visitors and search engines make one hop, not several.'],
        'redirect_loop'         => ['high',   'Redirect never ends', 'The address redirects in a circle or through too many steps. Fix the redirect rule so it ends at a real page.'],
        'canonical_broken'      => ['high',   'Canonical points to a missing page', 'Point the canonical at a live page (usually this page\'s own address), or restore the page it names.'],
        'canonical_redirects'   => ['medium', 'Canonical points to a redirecting address', 'Point the canonical at the final address, not at one that redirects.'],
        'canonical_noindex'     => ['medium', 'Canonical points to a page excluded from search', 'A canonical must lead to an indexable page: change the canonical, or allow the target page to be indexed.'],
        'hreflang_no_return'    => ['high',   'Translation does not link back', 'Every page listed in an hreflang set must list this page in return, or search engines ignore the set.'],
        'sitemap_missing'       => ['medium', 'No XML sitemap found', 'Publish an XML sitemap (usually /sitemap.xml) and list it in robots.txt so search engines find all your pages.'],
        'sitemap_error'         => ['high',   'Sitemap lists a broken address', 'Remove the address from the sitemap or make the page work again.'],
        'sitemap_redirects'     => ['medium', 'Sitemap lists a redirecting address', 'List the final address in the sitemap, not one that redirects.'],
        'sitemap_noindex'       => ['medium', 'Sitemap lists a page excluded from search', 'Either remove the page from the sitemap or allow it to be indexed. A sitemap should list only pages you want found.'],
        'sitemap_blocked'       => ['high',   'Sitemap lists a page robots.txt blocks', 'Remove the page from the sitemap or change robots.txt so the page can be crawled.'],
        'indexable_not_in_sitemap' => ['low', 'Indexable page missing from the sitemap', 'Add the page to the sitemap, or check why your sitemap tool leaves it out.'],
        'robots_blocks_all'     => ['high',   'robots.txt blocks the whole site', 'Remove the rule "Disallow: /" so search engines may crawl the site.'],
        'robots_missing_sitemap' => ['low',   'robots.txt does not name the sitemap', 'Add a line "Sitemap: https://yoursite.com/sitemap.xml" to robots.txt.'],
        'hdr_hsts'              => ['medium', 'HSTS security header missing', 'Send a Strict-Transport-Security header so browsers always use https for your site.'],
        'hdr_nosniff'           => ['low',    'X-Content-Type-Options header missing', 'Send "X-Content-Type-Options: nosniff" so browsers do not guess file types.'],
        'hdr_frame'             => ['low',    'Clickjacking protection header missing', 'Send an X-Frame-Options header (or a Content-Security-Policy with frame-ancestors) so other sites cannot embed yours in a frame.'],
        'hdr_referrer'          => ['low',    'Referrer-Policy header missing', 'Send a Referrer-Policy header (for example strict-origin-when-cross-origin) to control what visitors\' browsers tell other sites.'],
        'cert_expiring'         => ['high',   'HTTPS certificate expires soon', 'Renew the certificate before it ends, or visitors see a security warning.'],
        'cert_invalid'          => ['high',   'HTTPS certificate is not trusted', 'Install a valid certificate that covers this domain name, with its full chain.'],
        'host_php_fatal'        => ['high',   'PHP is crashing on the host', 'The host\'s PHP error log has fatal or parse errors: part of the site may be failing. See Hosting, From your host, Read PHP errors.'],
        'host_probe_open'       => ['high',   'A file scanners look for is answering', 'A path that attackers probe (such as a settings file, backup or login page) answered with a success code. Check it is not exposing anything and remove or block it. See the 404s table on Hosting, From your host, Read access logs.'],
        'host_backup_old'       => ['medium', 'No recent backup on the host', 'No full backup is listed by the host and no recent backup file was found in the home folder. Set up regular backups and keep one off the server.'],
        'host_disk_full'        => ['medium', 'Hosting disk almost full', 'When the disk is full, uploads, mail and updates fail. Delete what you do not need or ask the host for more space. See Hosting, From your host, Measure folders.'],
        'cf_ssl_weak'           => ['high',   'Cloudflare does not encrypt to the host', 'Cloudflare is in Off or Flexible mode, so the last stretch to the server is plain text. Install a certificate on the host and switch Cloudflare to Full (strict).'],
        'cf_ssl_not_strict'     => ['low',    'Cloudflare does not check the host certificate', 'Full (strict) makes Cloudflare reject a bad host certificate instead of ignoring it. Switch it on the Certificates page once the host certificate renews by itself.'],
        'image_too_large'       => ['medium', 'Image file is very large', 'Compress the image or save it at the size it is shown, ideally as WebP, so pages load faster.'],
        'og_image_broken'       => ['medium', 'Social sharing image does not load', 'The og:image address returns an error, so shared links show no picture. Point it at an image that exists.'],
        'cwv_lcp'               => ['medium', 'Main content loads slowly (LCP)', 'The largest element takes too long to appear: shrink the top image, speed up the server and remove render-blocking files.'],
        'cwv_cls'               => ['medium', 'Page layout jumps while loading (CLS)', 'Give images, ads and embeds fixed sizes so content does not shift as it loads.'],
        'cwv_inp'               => ['medium', 'Page reacts slowly to clicks (INP)', 'Reduce heavy JavaScript (chat widgets, trackers, sliders) so taps and clicks respond quickly.'],
    ];
    private const SEVERITY_ORDER = ['high' => 0, 'medium' => 1, 'low' => 2];
    /** Codes the audit had before checks version 2. Every other code was introduced with version 2, so an audit made before it never looked for them. */
    public const V1_CODES = ['broken_link', 'no_https', 'missing_title', 'broken_external_link', 'missing_description', 'missing_h1', 'noindex', 'thin_content', 'slow_page', 'missing_viewport', 'duplicate_title',
        'duplicate_description', 'orphan_page', 'title_length', 'description_length', 'multiple_h1', 'images_missing_alt', 'missing_canonical', 'redirected_link', 'nap_phone_differs', 'nap_address_differs', 'nap_phone_varies'];
    public const CHECKS_VERSION = 2;
    /**
     * phase => the codes only that phase can find. The summary lists the phases that ran (summary.checks); when a phase did not run in this audit or in the one
     * compared with, its codes count as neither new nor fixed (a failed sitemap read, a rate-limited PageSpeed, a skipped certificate check).
     */
    public const PHASE_CODES = [
        'robots' => ['robots_blocks_all', 'robots_missing_sitemap', 'sitemap_blocked'],
        'sitemap' => ['sitemap_missing', 'sitemap_error', 'sitemap_redirects', 'sitemap_noindex', 'sitemap_blocked', 'indexable_not_in_sitemap'],
        'canonical_probe' => ['canonical_broken', 'canonical_redirects', 'canonical_noindex'],
        'images' => ['image_too_large', 'og_image_broken'],
        'psi' => ['cwv_lcp', 'cwv_cls', 'cwv_inp'],
        'cert' => ['cert_expiring', 'cert_invalid'],
        'host' => ['host_php_fatal', 'host_probe_open', 'host_backup_old', 'host_disk_full', 'cf_ssl_weak', 'cf_ssl_not_strict'],
        'headers' => ['hdr_hsts', 'hdr_nosniff', 'hdr_frame', 'hdr_referrer'],
    ];
    private const MAX_ISSUES = 5000;

    /** @return array{audit_id:int,job_id:int} @throws AuditBusyException when this site already has an audit queued or running */
    public static function start(int $projectId, string $baseUrl, ?int $userId): array
    {
        $db = Database::getInstance();
        $url = Url::normalize($baseUrl) ?? throw new \InvalidArgumentException('Invalid address');
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        foreach ($db->fetchAll('SELECT a.base_url FROM `' . $db->t('audits') . '` a JOIN `' . $db->t('jobs') . "` j ON j.id = a.job_id WHERE a.status IN ('queued','running') AND j.status IN ('queued','running')") as $open) {
            if (strtolower((string)parse_url((string)$open['base_url'], PHP_URL_HOST)) === $host) { throw new AuditBusyException('An audit of this site is already running.'); }
        }
        $id = (int)$db->insert('audits', ['project_id' => $projectId, 'base_url' => $url, 'created_by' => $userId]);
        try { $job = Jobs::enqueue('site_audit', ['audit_id' => $id], $userId, 0, 1); }
        catch (\Throwable $e) { $db->delete('audits', ['id' => $id]); throw $e; }   // a refused job must not leave an audit that waits for ever with nothing to run it
        $db->update('audits', ['job_id' => $job], ['id' => $id]);
        return ['audit_id' => $id, 'job_id' => $job];
    }

    /** @return array{running:int,waiting:int,limit:int} audits being crawled now, audits waiting for a free slot, and how many may run at once */
    public static function queueState(): array
    {
        $db = Database::getInstance(); $j = $db->t('jobs');
        $r = $db->fetchOne("SELECT SUM(status = 'running') running, SUM(status = 'queued') waiting FROM `$j` WHERE type = 'site_audit' AND status IN ('queued','running')") ?? [];
        return ['running' => (int)($r['running'] ?? 0), 'waiting' => (int)($r['waiting'] ?? 0), 'limit' => max(1, (int)Config::get('audit.max_concurrent'))];
    }

    /** @return array<int,int> audit id => its place in line (1 is next) for every audit that is waiting, in the order they were started */
    public static function positions(): array
    {
        $db = Database::getInstance();
        $out = []; $n = 0;
        foreach ($db->fetchAll('SELECT a.id FROM `' . $db->t('audits') . '` a JOIN `' . $db->t('jobs') . "` j ON j.id = a.job_id WHERE a.status = 'queued' AND j.type = 'site_audit' AND j.status = 'queued' ORDER BY j.id") as $r) { $out[(int)$r['id']] = ++$n; }
        return $out;
    }

    /** Called by the worker every minute: at most one new automatic audit per call. @return int audits queued */
    public static function scheduleDue(): int
    {
        $days = (int)Config::get('audit.repeat_days');
        if ($days <= 0) { return 0; }
        $db = Database::getInstance();
        $a = $db->t('audits'); $j = $db->t('jobs');
        foreach ($db->fetchAll('SELECT id, base_url FROM `' . $db->t('sites') . '` WHERE is_alias = 0 ORDER BY id') as $s) {
            $last = $db->fetchOne("SELECT MAX(created_at) at FROM `$a` WHERE project_id = :p", ['p' => (int)$s['id']]);
            if ($last && $last['at'] !== null && strtotime((string)$last['at']) > time() - $days * 86400) { continue; }
            try { self::start((int)$s['id'], (string)$s['base_url'], null); return 1; } catch (AuditBusyException | \InvalidArgumentException) { continue; } catch (ResponseException) { return 0; }   // the waiting line is full: try again next minute
        }
        return 0;
    }

    /** Job handler: payload {audit_id}. */
    public static function handleJob(array $p): array
    {
        $db = Database::getInstance();
        $a = $db->fetchOne('SELECT * FROM `' . $db->t('audits') . '` WHERE id = :i', ['i' => (int)($p['audit_id'] ?? 0)]);
        if (!$a || $a['status'] !== 'queued') { return ['message' => 'Skipped', 'data' => ['skipped' => true]]; }
        $id = (int)$a['id'];
        $db->update('audits', ['status' => 'running', 'started_at' => gmdate('Y-m-d H:i:s')], ['id' => $id]);
        try {
            $r = self::crawl($a);
        } catch (\Throwable $e) {
            Logger::error('audit_crashed', ['audit' => $id, 'exception' => get_class($e), 'error' => $e->getMessage()]);
            $r = ['error' => 'The audit stopped because of an internal error.'];
        }
        if (isset($r['error'])) {
            $db->update('audits', ['status' => 'failed', 'error' => mb_substr($r['error'], 0, 255), 'finished_at' => gmdate('Y-m-d H:i:s')], ['id' => $id]);
            return ['message' => 'Audit failed', 'data' => ['audit_id' => $id, 'error' => $r['error']]];
        }
        return ['message' => 'Audit finished', 'data' => ['audit_id' => $id, 'pages' => $r['pages'], 'issues' => $r['issues']]];
    }

    /** @return array{pages:int,issues:int}|array{error:string} */
    private const STEPS = 7;

    /** Says what a running audit is doing (shown in the history). Never lets a failed write stop the audit. */
    private static function step(int $id, int $n, string $label): void
    {
        try { Database::getInstance()->update('audits', ['progress' => 'Step ' . $n . ' of ' . self::STEPS . ': ' . $label], ['id' => $id]); } catch (\Throwable) { }
    }

    private static function crawl(array $a): array
    {
        $db = Database::getInstance();
        $id = (int)$a['id']; $base = (string)$a['base_url']; $project = (int)$a['project_id'];
        $max = max(1, min((int)Config::get('audit.max_pages'), (int)Config::get('limits.max_pages')));
        $budget = max(60, (int)Config::get('audit.max_seconds')); $deadline = microtime(true) + $budget;
        set_time_limit($budget + 1200);   // the crawl, then the post-crawl phases with their own windows (retry 90, canonicals 60, images 90, PageSpeed up to 330, outside links 180) and a margin
        $thin = (int)Config::get('audit.thin_words'); $slow = (float)Config::get('seo.load_ok');

        $pages = []; $issues = []; $nap = []; $startRes = null; $imgFrom = []; $ogFrom = []; $psiNote = null; $checks = []; $partial = []; $fetches = []; $linksFrom = []; $external = []; $lastTouch = 0;
        $seeds = array_column($db->fetchAll('SELECT url FROM `' . $db->t('sitemaps') . '` WHERE project_id = :p ORDER BY id LIMIT 500', ['p' => $project]), 'url');
        // every published page the site's owner let the plugin list (Settings, Sitewright: "Page list"): they are crawled too, so a page that no link reaches is found, not missed
        if ($project > 0) {
            foreach ($db->fetchAll('SELECT path FROM `' . $db->t('site_pages') . '` WHERE site_id = :p ORDER BY path LIMIT 2000', ['p' => $project]) as $pg) { $seeds[] = rtrim($base, '/') . $pg['path']; }
        }
        // robots.txt and the sitemap are read once, before the crawl: the sitemap addresses are crawled too, and a failure here only omits their findings
        $robots = ['rules' => Robots::EMPTY, 'status' => 0]; $sitemap = ['urls' => [], 'files' => [], 'error' => null, 'skip' => true];
        $origin = Url::origin(Url::normalize($base) ?? $base); $sitemapMax = (int)Config::get('audit.sitemap_urls_max');
        self::step($id, 1, 'Reading robots.txt and the sitemap');
        if ($origin !== null) {
            $pre = min($deadline, microtime(true) + 90);
            try {
                $client = SafeHttpClient::default();
                $robots = Robots::fetch($client, $origin, $pre);
                if ($sitemapMax > 0) { $sitemap = SitemapReader::read($client, $origin, array_merge($robots['rules']['sitemaps'], PiwigoPlugin::sitemapsFor($project)), $pre, $sitemapMax); }   // a Piwigo gallery's plugin publishes a sitemap robots.txt does not list
            } catch (\Throwable $e) { Logger::error('audit_prefetch_failed', ['audit' => $id, 'error' => $e->getMessage()]); $sitemap = ['urls' => [], 'files' => [], 'error' => null, 'skip' => true]; }
        }
        if (in_array($robots['status'], [200, 404, 410], true)) { $checks[] = 'robots'; }   // a 5xx or no answer says nothing about the rules
        if (empty($sitemap['skip']) && empty($sitemap['partial'])) { $checks[] = 'sitemap'; } elseif (empty($sitemap['skip']) && $sitemap['urls']) { $partial[] = 'sitemap'; }   // cut short: what it did find is real, so it still counts for the comparison and the alert
        foreach ($sitemap['urls'] as $su) { $seeds[] = $su; }
        self::step($id, 2, 'Crawling pages');
        $out = Crawler::run($base, $max, $deadline, [
            'seeds' => $seeds,
            'exclude' => SiteRules::excludedFor($project),   // pages left out on purpose (Settings, this site's page rules, its do-not-index pages)
            'on_tick' => static function () use (&$lastTouch, &$fetches, $id, $max): void { if (time() - $lastTouch >= 5) { $lastTouch = time(); Jobs::touch(); self::step($id, 2, 'Crawling pages (' . count($fetches) . ' so far, up to ' . $max . ')'); } },
            'on_fetch' => static function (string $url, ?array $res, ?string $err) use (&$fetches): void {
                $fetches[$url] = ['status' => $res['status'] ?? 0, 'final' => $res['final_url'] ?? null, 'redirected' => !empty($res['redirects']), 'hops' => $res['redirects'] ?? [], 'loop' => $err === 'Too many redirects'];
            },
            'on_links' => static function (string $url, array $internal, array $ext) use (&$linksFrom, &$external): void {
                $linksFrom[$url] = $internal;
                foreach ($ext as $e) { if (count($external) < 2000 || isset($external[$e])) { $external[$e] ??= $url; } }
            },
            'on_page' => static function (string $url, array $res, \DOMDocument $dom) use (&$pages, &$issues, &$nap, &$startRes, &$imgFrom, &$ogFrom, $thin, $slow): void {
                $r = SeoAnalyzer::analyseHtml($res);
                $startRes ??= ['url' => $url, 'headers' => (array)($res['headers'] ?? []), 'final' => (string)($res['final_url'] ?? $url)];   // the first page read is the start page
                foreach ($r['images']['images'] as $im) { $src = (string)($im['src'] ?? ''); if ($src !== '' && !str_starts_with($src, 'data:') && count($imgFrom) < 2000) { $abs = Url::resolve($url, $src); if ($abs !== null) { $imgFrom[$abs] ??= $url; } } }
                if (($r['meta']['og_image'] ?? '') !== '') { $abs = Url::resolve($url, (string)$r['meta']['og_image']); if ($abs !== null) { $ogFrom[$abs] ??= $url; } }
                $score = SeoAnalyzer::calculateScore($r);
                $title = $r['basic']['title']; $desc = $r['meta']['description'];
                $pages[$url] = ['title' => $title, 'title_len' => $r['basic']['title_length'], 'desc' => $desc, 'desc_len' => $r['meta']['description_length'], 'h1' => $r['headings']['h1_count'],
                    'words' => $r['basic']['word_count'], 'noindex' => $r['basic']['noindex'], 'score' => $score, 'load_ms' => (int)round($r['performance']['load_time'] * 1000),
                    'canon' => ($r['links_canonical'][0] ?? '') === '' ? '' : (Url::normalize((string)Url::resolve($url, $r['links_canonical'][0])) ?? ''), 'hl' => array_column($r['hreflang'], 'href')];
                $add = static function (string $code, string $detail = '') use (&$issues, $url): void { $issues[] = [$code, $url, $detail]; };
                if (!$r['security']['uses_https']) { $add('no_https'); }
                if ($title === '') { $add('missing_title'); } elseif (!$r['basic']['title_optimal']) { $add('title_length', $r['basic']['title_length'] . ' characters'); }
                if ($desc === '') { $add('missing_description'); } elseif (!$r['meta']['description_optimal']) { $add('description_length', $r['meta']['description_length'] . ' characters'); }
                if ($r['headings']['h1_count'] === 0) { $add('missing_h1'); } elseif ($r['headings']['h1_count'] > 1) { $add('multiple_h1', $r['headings']['h1_count'] . ' H1 headings'); }
                if ($r['basic']['noindex']) { $add('noindex'); }
                if ($r['basic']['word_count'] < $thin) { $add('thin_content', $r['basic']['word_count'] . ' words'); }
                if ($r['images']['images_without_alt'] > 0) { $add('images_missing_alt', $r['images']['images_without_alt'] . ' of ' . $r['images']['total_images'] . ' images'); }
                if ($r['performance']['load_time'] > $slow) { $add('slow_page', $r['performance']['load_time'] . ' s'); }
                if (!$r['viewport']['has_viewport']) { $add('missing_viewport'); }
                if ($r['basic']['canonical'] === '') { $add('missing_canonical'); }
                try { foreach (AuditChecks::page($r, $res, $dom) as [$c, $d]) { $add($c, $d); } }
                catch (\Throwable $e) { Logger::error('audit_check_failed', ['url' => $url, 'error' => $e->getMessage()]); }   // a bug in a check must never abort an audit
                $n = Nap::extract($dom); if ($n['phones'] || $n['addresses']) { $nap[$url] = $n; }
            },
        ]);
        $siteBlocked = false;
        if ($pages === []) {
            // robots.txt that disallows everything leaves the crawler nothing to read: that is the finding, not a failed audit
            $siteBlocked = array_filter(AuditChecks::crossPage([], [], ['urls' => [], 'files' => [], 'error' => null, 'skip' => true], $robots, $base), static fn (array $i): bool => $i[0] === 'robots_blocks_all') !== [];
            if (!$siteBlocked) { return ['error' => $out['error'] ?? 'No page of the site could be read.']; }
        }

        // ---- cross-page checks
        foreach (['title' => 'duplicate_title', 'desc' => 'duplicate_description'] as $field => $code) {
            $groups = [];
            foreach ($pages as $url => $f) { if ($f[$field] !== '') { $groups[mb_strtolower($f[$field])][] = $url; } }
            foreach ($groups as $urls) { if (count($urls) > 1) { foreach ($urls as $u) { $issues[] = [$code, $u, 'Shared with ' . (count($urls) - 1) . ' other page(s)']; } } }
        }
        foreach (Nap::issues($nap, $project > 0 ? SiteProfile::values($project) : []) as $i) { $issues[] = $i; }
        self::step($id, 3, 'Re-checking pages that did not answer, and canonical addresses');
        // a page that did not load while the crawl was busy is looked at once more before it is called broken (a slow answer is not a broken link)
        $retry = array_keys(array_filter($fetches, static fn (array $f): bool => $f['status'] === 0 || $f['status'] === 429 || $f['status'] >= 500));
        if ($retry !== []) {
            $client = SafeHttpClient::default(); $delay = (int)Config::get('limits.crawl_delay_ms') * 1000; $retryDeadline = microtime(true) + min(90, $budget);
            foreach (array_slice($retry, 0, 40) as $u) {
                if (microtime(true) > $retryDeadline) { break; }
                usleep(max($delay, 500000)); Jobs::touch();
                try { $res = $client->get($u, ['max_bytes' => (int)Config::get('fetch.max_html_bytes'), 'timeout' => 25, 'deadline' => $retryDeadline]); } catch (FetchException) { continue; }
                $fetches[$u] = ['status' => $res['status'], 'final' => $res['final_url'], 'redirected' => !empty($res['redirects']), 'hops' => $res['redirects'], 'loop' => false];
            }
        }
        $finalOf = [];
        foreach ($fetches as $req => $f) { if ($f['final'] !== null) { $finalOf[$req] = Url::normalize($f['final']) ?? $f['final']; } }
        $inbound = []; $groups = ['broken_link' => [], 'redirected_link' => []];
        foreach ($linksFrom as $src => $targets) {
            foreach ($targets as $t) {
                $f = $fetches[$t] ?? null;
                if ($f !== null && ($f['status'] >= 400 || $f['status'] === 0)) { $issues[] = ['broken_link', $src, 'Links to ' . $t . ' (' . ($f['status'] ? 'HTTP ' . $f['status'] : 'not reachable') . ')']; $groups['broken_link'][$t][$src] = $f['status']; }
                elseif ($f !== null && $f['redirected'] && isset($finalOf[$t]) && $finalOf[$t] !== $t) { $issues[] = ['redirected_link', $src, 'Links to ' . $t . ', which redirects to ' . $finalOf[$t]]; $groups['redirected_link'][$t][$src] = 1; }
                $dest = $finalOf[$t] ?? $t;
                if ($dest !== $src) { $inbound[$dest][$src] = true; }
            }
        }
        $startFinal = isset($fetches[Url::normalize($base) ?? '']['final']) ? (Url::normalize((string)$fetches[Url::normalize($base)]['final']) ?? '') : '';
        if ($seeds !== [] && empty($out['stopped_early'])) {   // a crawl cut short never reached the pages that would link to the rest, so "nothing links to it" would be a guess
            foreach ($pages as $url => $f) { if (empty($inbound[$url]) && $url !== $startFinal && $url !== Url::normalize($base)) { $issues[] = ['orphan_page', $url, 'Published (in your sitemap or the site\'s page list), but no page links to it']; } }
        }
        // canonical targets the crawl never reached (nothing links to them) are asked once so a canonical pointing at a missing page is still found
        $client = SafeHttpClient::default(); $canDeadline = microtime(true) + min(60, $budget); $asked = 0; $canCut = false;
        foreach ($pages as $pu => $f) {
            $c = $f['canon'];
            if ($c === '' || isset($fetches[$c]) || isset($pages[$c]) || Url::origin($c) !== Url::origin($pu)) { continue; }
            if ($asked >= 25 || microtime(true) > $canDeadline) { $canCut = true; continue; }
            $asked++; usleep((int)Config::get('limits.crawl_delay_ms') * 1000); Jobs::touch();
            try { $res = $client->get($c, ['max_bytes' => 32768, 'timeout' => 10, 'deadline' => $canDeadline]); }
            catch (FetchException) { continue; }
            $fetches[$c] = ['status' => $res['status'], 'final' => $res['final_url'], 'redirected' => !empty($res['redirects']), 'hops' => $res['redirects'], 'loop' => false];
        }
        if (!$canCut) { $checks[] = 'canonical_probe'; } else { $partial[] = 'canonical_probe'; }
        try { foreach (AuditChecks::crossPage($pages, $fetches, $sitemap, $robots, $base) as $i) { if (!$siteBlocked || $i[0] === 'robots_blocks_all') { $issues[] = $i; } } }
        catch (\Throwable $e) { Logger::error('audit_crosspage_failed', ['audit' => $id, 'error' => $e->getMessage()]); }
        // ---- site-level checks: security headers (as the crawler saw them), certificate, image sizes, Core Web Vitals. Each one only omits its own findings when it fails.
        if (!$siteBlocked && $startRes !== null) {
            self::step($id, 4, 'Security headers, certificate and images');
            $startUrl = $startRes['url'];
            try { foreach (AuditChecks::headers($startRes['headers'], $startRes['final']) as [$c, $d]) { $issues[] = [$c, $startUrl, $d]; } $checks[] = 'headers'; }
            catch (\Throwable $e) { Logger::error('audit_headers_failed', ['audit' => $id, 'error' => $e->getMessage()]); }
            try {
                if ($project > 0 && str_starts_with(strtolower($startRes['final']), 'https://')) {
                    $cert = static fn (): ?array => array_values(array_filter(SiteExpiry::view($project), static fn (array $r): bool => $r['kind'] === 'cert'))[0] ?? null;
                    $row = $cert();
                    if ($row === null || $row['state'] === 'unknown') { SiteExpiry::check($project); $row = $cert(); }
                    if ($row !== null && $row['state'] !== 'unknown') { foreach (AuditChecks::certificate($row) as [$c, $d, $sv]) { $issues[] = [$c, $startUrl, $d, $sv]; } $checks[] = 'cert'; }
                }
            } catch (\Throwable $e) { Logger::error('audit_cert_failed', ['audit' => $id, 'error' => $e->getMessage()]); }
            try {
                $client = SafeHttpClient::default(); $imgDeadline = microtime(true) + min(90, $budget);
                $imgMax = (int)Config::get('audit.image_checks_max');
                if ($imgMax > 0) { foreach (AuditChecks::imageSizes($client, array_keys($imgFrom), (int)Config::get('audit.image_max_kb'), $imgMax, $imgDeadline) as [$c, $img, $d]) { $issues[] = [$c, $imgFrom[$img] ?? $startUrl, $d]; } }
                $og = array_keys($ogFrom); $startOg = array_values(array_filter($og, static fn (string $u): bool => $ogFrom[$u] === $startUrl));
                foreach (AuditChecks::ogImages($client, array_values(array_unique(array_merge($startOg, $og))), 10, $imgDeadline) as [$c, $img, $d]) { $issues[] = [$c, $ogFrom[$img] ?? $startUrl, $d]; }
                if ($imgMax > 0 && microtime(true) <= $imgDeadline) { $checks[] = 'images'; }
            } catch (\Throwable $e) { Logger::error('audit_images_failed', ['audit' => $id, 'error' => $e->getMessage()]); }
            try { if ($project > 0 && ($hf = HostingFacts::saved($project))) { foreach (AuditChecks::hostFindings($hf) as [$c, $d, $sv]) { $issues[] = [$c, $startUrl, $d, $sv]; } $checks[] = 'host'; } }
            catch (\Throwable $e) { Logger::error('audit_host_failed', ['audit' => $id, 'error' => $e->getMessage()]); }
            try {
                $psiMax = (int)Config::get('audit.psi_pages');
                if ($psiMax > 0 && PageSpeed::enabled()) {
                    self::step($id, 5, 'PageSpeed (about 10 seconds a page)');
                    $weak = $pages; unset($weak[$startUrl]); uasort($weak, static fn (array $x, array $y): int => $x['score'] <=> $y['score']);
                    $psiDeadline = microtime(true) + min(240, $budget); $psiAll = true;
                    foreach (array_merge([$startUrl], array_slice(array_keys($weak), 0, $psiMax - 1)) as $pu) {
                        if (microtime(true) > $psiDeadline) { $psiAll = false; break; }
                        Jobs::touch();
                        $r = PageSpeed::run($pu, $project);
                        if ($r['status'] !== 'ok') { $psiNote ??= (string)$r['error']; if ($r['status'] === 'rate_limited') { break; } continue; }
                        foreach (AuditChecks::vitals($r) as [$c, $d, $sv]) { $issues[] = [$c, $pu, $d, $sv]; }
                    }
                    if ($psiAll && $psiNote === null) { $checks[] = 'psi'; }
                }
            } catch (\Throwable $e) { Logger::error('audit_psi_failed', ['audit' => $id, 'error' => $e->getMessage()]); }
        }
        $cap = (int)Config::get('audit.external_links_max');
        if ($cap > 0 && $external !== []) {
            self::step($id, 6, 'Checking links to other sites');
            $client = SafeHttpClient::default(); $delay = (int)Config::get('limits.crawl_delay_ms') * 1000; $extDeadline = microtime(true) + min(180, $budget);
            foreach (array_slice(array_keys($external), 0, $cap) as $ext) {
                if (microtime(true) > $extDeadline) { break; }
                usleep($delay); Jobs::touch();
                try { $res = $client->request('HEAD', $ext, ['timeout' => 8, 'deadline' => $extDeadline]); } catch (FetchException) { continue; }
                if (in_array($res['status'], [404, 410], true)) { $issues[] = ['broken_external_link', $external[$ext], 'Links to ' . $ext . ' (HTTP ' . $res['status'] . ')']; }
            }
        }

        self::step($id, 7, 'Saving the results');
        // ---- store
        [$issues, $truncated] = self::capIssues($issues, self::MAX_ISSUES);
        foreach ($issues as &$i) { $i[1] = mb_substr($i[1], 0, 500); $i[2] = mb_substr($i[2], 0, 500); } unset($i);   // as the columns store them, so the next audit's comparison sees the same strings
        $byCode = []; $bySev = ['high' => 0, 'medium' => 0, 'low' => 0]; $keys = [];
        foreach ($issues as $i) { [$code, $url, $detail] = $i; $sev = $i[3] ?? self::CATALOG[$code][0]; $byCode[$code] = ($byCode[$code] ?? 0) + 1; $bySev[$sev]++; $keys[self::issueKey($code, $url, $detail)] = $sev; }
        $db->transaction(function (Database $db) use ($id, $pages, $inbound, $issues): void {
            foreach (array_chunk(array_keys($pages), 200) as $chunk) {
                $ph = []; $bind = [];
                foreach ($chunk as $n => $url) {
                    $f = $pages[$url];
                    $ph[] = "(:a$n, :u$n, :t$n, :tl$n, :dl$n, :h$n, :w$n, :ni$n, :s$n, :l$n, :in$n)";
                    $bind += ["a$n" => $id, "u$n" => mb_substr($url, 0, 500), "t$n" => mb_substr($f['title'], 0, 255), "tl$n" => $f['title_len'], "dl$n" => $f['desc_len'], "h$n" => $f['h1'], "w$n" => $f['words'], "ni$n" => (int)$f['noindex'], "s$n" => $f['score'], "l$n" => $f['load_ms'], "in$n" => count($inbound[$url] ?? [])];
                }
                $db->query('INSERT INTO `' . $db->t('audit_pages') . '` (audit_id, url, title, title_len, desc_len, h1_count, word_count, noindex, score, load_ms, inbound) VALUES ' . implode(',', $ph), $bind);
            }
            foreach (array_chunk($issues, 200) as $chunk) {
                $ph = []; $bind = [];
                foreach ($chunk as $n => $i) { [$code, $url, $detail] = $i; $ph[] = "(:a$n, :c$n, :v$n, :u$n, :d$n)"; $bind += ["a$n" => $id, "c$n" => $code, "v$n" => $i[3] ?? self::CATALOG[$code][0], "u$n" => mb_substr($url, 0, 500), "d$n" => mb_substr($detail, 0, 500)]; }
                $db->query('INSERT INTO `' . $db->t('audit_issues') . '` (audit_id, code, severity, url, detail) VALUES ' . implode(',', $ph), $bind);
            }
        });
        $fixOnce = self::fixOnce($groups, $pages, $finalOf);
        $summary = ['pages' => count($pages), 'actions_skipped' => (int)($out['actions_skipped'] ?? 0), 'fix_once' => $fixOnce, 'fetched' => $out['fetched'], 'stopped_early' => $out['stopped_early'], 'issues_truncated' => $truncated, 'by_severity' => $bySev, 'by_code' => $byCode,
            'avg_score' => $pages ? (int)round(array_sum(array_column($pages, 'score')) / count($pages)) : 0, 'psi_note' => $psiNote, 'robots_blocked' => $siteBlocked, 'checks' => $checks, 'checks_partial' => $partial, 'checks_version' => self::CHECKS_VERSION, 'note' => $siteBlocked ? 'robots.txt blocked the whole site, so no page could be read.' : null, 'previous_audit_id' => null, 'new' => null, 'fixed' => null, 'new_high' => 0];

        // ---- compare with the previous audit of the same site and alert about NEW high-priority problems
        // a 0-page audit (robots.txt blocked everything) read no page, so it is never the one compared with
        $prev = $db->fetchOne('SELECT id, summary FROM `' . $db->t('audits') . "` WHERE project_id = :p AND status = 'done' AND pages > 0 AND id < :i AND base_url = :b ORDER BY id DESC LIMIT 1", ['p' => $project, 'i' => $id, 'b' => $base]);
        if ($prev) {
            $ps = json_decode((string)$prev['summary'], true) ?: [];
            $baseline = (int)($ps['checks_version'] ?? 0) < self::CHECKS_VERSION;   // made before these checks existed: what they find now is not new
            $skip = [];
            foreach (self::PHASE_CODES as $phase => $codes) {
                $ran = static fn (array $c, array $p): bool => in_array($phase, $c, true) || in_array($phase, $p, true);
                if (!$ran($checks, $partial) || (!$baseline && !$ran((array)($ps['checks'] ?? []), (array)($ps['checks_partial'] ?? [])))) { foreach ($codes as $c) { $skip[$c] = true; } }
            }
            $codeOf = static fn (string $k): string => strstr($k, '|', true) ?: $k;
            $old = [];
            foreach ($db->fetchAll('SELECT code, url, detail FROM `' . $db->t('audit_issues') . '` WHERE audit_id = :a', ['a' => (int)$prev['id']]) as $r) { if (!isset($skip[$r['code']])) { $old[self::issueKey($r['code'], $r['url'], $r['detail'])] = true; } }
            $cur = array_filter($keys, static fn (string $k): bool => !isset($skip[$codeOf($k)]), ARRAY_FILTER_USE_KEY);
            $new = array_diff_key($cur, $old);
            if ($baseline) { $new = array_filter($new, static fn (string $k): bool => in_array($codeOf($k), self::V1_CODES, true), ARRAY_FILTER_USE_KEY); }
            $summary['previous_audit_id'] = (int)$prev['id']; $summary['new'] = count($new); $summary['fixed'] = count(array_diff_key($old, $cur));
            // certificate expiry already alerts through SiteExpiry; Core Web Vitals vary with every measurement and with the pages measured
            $summary['new_high'] = count(array_filter($new, static fn (string $sev, string $k): bool => $sev === 'high' && !str_starts_with($k, 'cert_') && !str_starts_with($k, 'cwv_'), ARRAY_FILTER_USE_BOTH));
        }
        $db->update('audits', ['status' => 'done', 'pages' => count($pages), 'stopped_early' => (int)$out['stopped_early'], 'summary' => json_encode($summary), 'finished_at' => gmdate('Y-m-d H:i:s')], ['id' => $id]);
        if ($summary['new_high'] > 0) {
            Alerts::notify('audit_new_issues', 'Audit of ' . $base . ' found ' . $summary['new_high'] . ' new high-priority issue(s)' . ($siteBlocked ? '' : ' (' . $summary['fixed'] . ' fixed since the last audit)') . '. Open Site Audit in Sitewright to see them.', 'warning', 'a' . $project . ':' . $base, $project);
        }
        return ['pages' => count($pages), 'issues' => count($issues)];
    }

    /**
     * Keep at most $max issues, dropping low findings first (then medium); the order within a severity is kept (usort is stable).
     * @param list<array> $issues @return array{0:list<array>,1:bool} the issues kept, and whether any were dropped
     */
    public static function capIssues(array $issues, int $max): array
    {
        if (count($issues) <= $max) { return [$issues, false]; }
        $rank = static fn (array $i): int => self::SEVERITY_ORDER[$i[3] ?? self::CATALOG[$i[0]][0]] ?? 2;
        usort($issues, static fn (array $a, array $b): int => $rank($a) <=> $rank($b));
        return [array_slice($issues, 0, $max), true];
    }

    /** Key used to compare two audits. Figures that change every run (days left, measured ms/CLS) are left out for those codes only. */
    private static function issueKey(string $code, string $url, string $detail): string
    {
        if (in_array($code, ['cert_expiring', 'host_php_fatal', 'host_probe_open', 'host_backup_old', 'host_disk_full', 'cf_ssl_weak', 'cwv_lcp', 'cwv_cls', 'cwv_inp'], true)) { $detail = (string)preg_replace('/\d+(\.\d+)?/', '#', $detail); }
        return $code . '|' . $url . '|' . $detail;
    }

    /**
     * The same link found on many pages is one thing to fix (a menu item, a footer link), not hundreds. For each target linked from at least three
     * pages: how many pages, where it ends up, and for a missing page the closest live page to redirect it to.
     * @param array<string,array<string,array<string,int>>> $groups code => target => [source page => status]
     * @param array<string,array{title:string}> $pages @param array<string,string> $finalOf
     * @return list<array<string,mixed>>
     */
    private static function fixOnce(array $groups, array $pages, array $finalOf): array
    {
        $idx = null; $out = [];
        foreach ($groups as $code => $targets) {
            uasort($targets, static fn (array $a, array $b): int => count($b) <=> count($a));
            foreach (array_slice($targets, 0, 8, true) as $target => $sources) {
                if (count($sources) < 3) { break; }
                $row = ['code' => $code, 'target' => $target, 'pages' => count($sources), 'sample' => array_slice(array_keys($sources), 0, 3)];
                if ($code === 'redirected_link') { $row['destination'] = $finalOf[$target] ?? null; }
                else {
                    $status = (int)reset($sources); $row['status'] = $status;
                    if ($status === 404 || $status === 410) {
                        $idx ??= RedirectSuggester::index(array_map(static fn (string $u, array $p): array => ['path' => RedirectSuggester::pathOf($u), 'title' => $p['title']], array_keys($pages), $pages));
                        $s = RedirectSuggester::suggestIn($idx, RedirectSuggester::pathOf($target), 1);
                        if ($s) { $row['suggestion'] = $s[0]; }
                    }
                }
                $out[] = $row;
            }
        }
        usort($out, static fn (array $a, array $b): int => $b['pages'] <=> $a['pages']);
        return array_slice($out, 0, 12);
    }

    /** Keep the newest audit.keep per site; mark audits whose job vanished as failed. @return int audits deleted */
    public static function purge(): int
    {
        $db = Database::getInstance();
        $a = $db->t('audits'); $j = $db->t('jobs');
        $db->query("UPDATE `$a` a LEFT JOIN `$j` j ON j.id = a.job_id SET a.status = 'failed', a.error = 'The worker stopped before the audit finished', a.finished_at = NOW() WHERE a.status IN ('queued','running') AND a.created_at < NOW() - INTERVAL 1 HOUR AND (j.id IS NULL OR j.status IN ('failed','done'))");
        $keep = max(1, (int)Config::get('audit.keep'));
        $drop = [];
        foreach ($db->fetchAll("SELECT project_id, id FROM `$a` ORDER BY project_id, id DESC") as $r) {
            $seen[$r['project_id']] = ($seen[$r['project_id']] ?? 0) + 1;
            if ($seen[$r['project_id']] > $keep) { $drop[] = (int)$r['id']; }
        }
        if ($drop) {
            $in = implode(',', $drop);
            $db->query('DELETE FROM `' . $db->t('audit_issues') . "` WHERE audit_id IN ($in)"); $db->query('DELETE FROM `' . $db->t('audit_pages') . "` WHERE audit_id IN ($in)"); $db->query("DELETE FROM `$a` WHERE id IN ($in)");
        }
        return count($drop);
    }
}
