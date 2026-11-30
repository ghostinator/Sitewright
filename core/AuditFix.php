<?php
declare(strict_types=1);

namespace Sitewright\Core;

use Sitewright\Modules\Redirections\RedirectionsController;

/**
 * Carries out the one-click fixes attached to audit findings (see Remedies): redirect rules, or small switches in the WordPress plugin ("Site fixes").
 * Only ever called from the fix endpoint, i.e. after someone pressed a button; no sync or audit calls it. The targets of redirects come from the audit's
 * own stored findings, never from the request, which only names which findings to act on.
 */
final class AuditFix
{
    private const ROUTE = '/sitewright/v1/site-fixes';
    private const NOT_TICKED = "The site owner has not ticked 'Site fixes' in WordPress, Settings, Sitewright";
    private const PLUGIN = ['plugin_headers', 'plugin_upgrade_insecure', 'plugin_social', 'plugin_robots_sitemap', 'plugin_search_visibility'];
    /** hdr_* finding => the one header (plugin key) its button switches on */
    private const HEADER_OF = ['hdr_nosniff' => 'nosniff', 'hdr_frame' => 'frame', 'hdr_referrer' => 'referrer', 'hdr_hsts' => 'hsts'];
    /** Findings pressed at once (the rest: press again). */
    private const BATCH = 50;

    /** @param array<string,mixed> $params @param array<string,mixed> $user @return array{done:int,skipped:int,message:string,remaining?:int} @throws ResponseException */
    public static function run(int $auditId, string $action, array $params, array $user): array
    {
        if ((Accounts::ROLES[(string)($user['role'] ?? 'viewer')] ?? 0) < Accounts::ROLES['editor']) { Response::error('Your role cannot make changes.', 403); }
        $db = Database::getInstance();
        $audit = $db->fetchOne('SELECT id, project_id, summary FROM `' . $db->t('audits') . '` WHERE id = :i', ['i' => $auditId]) ?? Response::notFound('Audit not found');
        $site = (int)$audit['project_id'] > 0 ? $db->fetchOne('SELECT * FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => (int)$audit['project_id']]) : null;
        if ($site === null) { Response::notFound('Site not found'); }
        if ($action !== 'redirect' && !in_array($action, self::PLUGIN, true)) { Response::error('Unknown fix', 400); }
        self::checkCodes($action, $params);

        if ($action === 'redirect') {
            // only the newest finished audit describes the site as it is now (a page restored since an older audit must not be redirected away)
            $latest = $db->fetchOne('SELECT MAX(id) m FROM `' . $db->t('audits') . "` WHERE project_id = :p AND status = 'done'", ['p' => (int)$site['id']]);
            if ((int)($latest['m'] ?? 0) !== (int)$audit['id']) { Response::error('This audit is out of date. Run the audit again.', 409); }
            $r = self::redirects($audit, $site, $params);
        } else {
            if (!(int)$site['sync_enabled'] || (string)$site['secret_enc'] === '') { Response::error('This site does not use the Sitewright plugin, so this fix cannot be applied from here.', 409); }
            $platform = strtolower((string)(Remedies::contextFor((int)$site['id'], 'editor')['platform'] ?? ''));
            if ($platform !== '' && $platform !== 'wordpress') { Response::error('This fix is only available for WordPress sites.', 409); }
            if (version_compare((string)($site['plugin_version'] ?? '') ?: '0', Remedies::FIXES_MIN_VERSION, '<')) { Response::error(Remedies::UPDATE_PLUGIN, 409); }
            $r = self::plugin($site, $action, $params);
        }
        Audit::log('audit_fix', isset($user['id']) ? (int)$user['id'] : null, (string)($user['username'] ?? ''), $site['name'] . ', ' . $action . ', done ' . $r['done'] . '/skipped ' . $r['skipped']);
        return $r;
    }

    /** The issue code(s) the caller says it is fixing must be ones this action fixes (the catalog says which). A header fix must name its finding: it switches on only that header. */
    private static function checkCodes(string $action, array $params): void
    {
        $named = array_filter(array_merge(isset($params['code']) ? [$params['code']] : [], is_array($params['codes'] ?? null) ? $params['codes'] : []), 'is_string');
        foreach ($named as $c) {
            if (((Remedies::CATALOG[$c]['fix']['action'] ?? null)) !== $action) { Response::error('That fix does not apply to this kind of finding.', 400); }
        }
        if ($action === 'plugin_headers' && !isset(self::HEADER_OF[is_string($params['code'] ?? null) ? $params['code'] : ''])) { Response::error('Name the finding (params.code) whose header to add.', 400); }
    }

    private static function redirects(array $audit, array $site, array $params): array
    {
        $db = Database::getInstance();
        $given = isset($params['urls']);
        if ($given) {
            $urls = array_values(array_unique(array_filter(is_array($params['urls']) ? $params['urls'] : [], 'is_string')));
            if (!$urls || count($urls) > 200) { Response::error('Choose between 1 and 200 findings.', 400); }
            $rows = [];
            foreach ($urls as $u) {
                $found = $db->fetchAll('SELECT code, url, detail FROM `' . $db->t('audit_issues') . "` WHERE audit_id = ? AND url = ? AND code IN ('redirect_chain', 'broken_link')", [(int)$audit['id'], $u]);
                $rows = array_merge($rows, $found ?: [['code' => null, 'url' => $u, 'detail' => '']]);
            }
        } else {
            // the server picks the findings: those of this code without a rule yet, so pressing again moves on to the next ones
            $code = $params['code'] ?? null;
            if (!in_array($code, ['redirect_chain', 'broken_link'], true)) { Response::error('Name the kind of finding (params.code) to redirect.', 400); }
            $rows = $db->fetchAll('SELECT code, url, detail FROM `' . $db->t('audit_issues') . '` WHERE audit_id = ? AND code = ? ORDER BY id', [(int)$audit['id'], $code]);
        }
        $summary = json_decode((string)$audit['summary'], true) ?: [];
        $suggest = [];
        foreach ((array)($summary['fix_once'] ?? []) as $f) { if (($f['code'] ?? '') === 'broken_link' && isset($f['target'], $f['suggestion']['target'])) { $suggest[$f['target']] = (string)$f['suggestion']['target']; } }
        $norm = static fn (string $p): string => rtrim(strtolower($p), '/');
        $active = []; $has = [];
        foreach ($db->fetchAll('SELECT source_url, status FROM `' . $db->t('redirections') . '` WHERE project_id = :p', ['p' => (int)$site['id']]) as $r) {
            $has[$norm((string)$r['source_url'])] = true;
            if ($r['status'] === 'active') { $active[$norm((string)$r['source_url'])] = true; }
        }
        $pwg = PiwigoPlugin::paired((int)$site['id']);   // a Piwigo gallery with the plugin: rules may carry the page in the query (index.php?/category/old)
        $why = ['rule' => 0, 'unsafe' => 0, 'loop' => 0, 'live' => 0, 'unreached' => 0];
        $cand = [];   // source path => [source url, target, code]
        foreach ($rows as $row) {
            $d = (string)$row['detail'];
            if ($row['code'] === null) { $why['unsafe']++; continue; }
            if (mb_strlen($d) >= 500) { $why['unsafe']++; continue; }   // the stored detail may be cut off, so its last address cannot be trusted
            if ($row['code'] === 'redirect_chain') { $src = (string)$row['url']; $parts = explode(' → ', $d); $dst = (string)end($parts); }
            elseif (!preg_match('/^Links to (\S+) \(/', $d, $m) || !isset($suggest[$m[1]])) { $why['unsafe']++; continue; }
            else { [$src, $dst] = [$m[1], $suggest[$m[1]]]; }
            $path = self::sourcePath($src, (string)$site['base_url'], $pwg);
            $dq = parse_url($dst, PHP_URL_QUERY);
            if ($path === null || !self::sameSiteTarget($dst, (string)$site['base_url']) || ($dq !== null && !($pwg && preg_match('~^/~', (string)$dq) === 1)) || parse_url($dst, PHP_URL_FRAGMENT) !== null) { $why['unsafe']++; continue; }
            if (isset($has[$norm($path)]) || isset($cand[$path])) { if ($given) { $why['rule']++; } continue; }   // already fixed: not counted when the server picks
            $tp = $norm((string)parse_url($dst, PHP_URL_PATH) . ($pwg && parse_url($dst, PHP_URL_QUERY) !== null ? '?' . parse_url($dst, PHP_URL_QUERY) : ''));   // the plugin and the server exports match the path only, so a query does not make it another page
            if ($tp === $norm($path) || isset($active[$tp])) { $why['loop']++; continue; }   // a page to itself, or A to B while B already goes to A
            $cand[$path] = [$src, $dst, (string)$row['code']];
            $active[$norm($path)] = true;   // a second finding in this same press that points back at this page must not make a circle
        }
        // check in order until a full batch of rules or the time is used up; what was not checked is left for the next press
        // ponytail: findings that fail the check every time are checked again first on each press; mark them in the audit if that ever crowds out the rest
        $rules = []; $checked = 0;
        $client = SafeHttpClient::default(); $deadline = microtime(true) + 20;
        foreach ($cand as $path => [$src, $dst, $code]) {
            if (count($rules) >= self::BATCH || microtime(true) > $deadline - 1) { break; }
            $checked++;
            $live = self::stillTrue($client, $src, Url::resolve((string)$site['base_url'], $dst) ?? $dst, $code, $deadline);
            if ($live !== null) { $why[$live]++; continue; }
            $rules[(string)$path] = $dst;
        }
        $remaining = count($cand) - $checked;
        $done = 0; $v = new RedirectionsController();
        foreach ($rules as $path => $dst) {
            try { $rule = $v->validated(['source_url' => (string)$path, 'target_url' => $dst, 'redirect_type' => '301'], true, false, $pwg); }
            catch (ResponseException) { $why['unsafe']++; continue; }
            $rule['project_id'] = (int)$site['id'];
            if ($db->fetchOne('SELECT 1 x FROM `' . $db->t('redirections') . '` WHERE project_id = :p AND source_hash = SHA2(:s, 256)', ['p' => $rule['project_id'], 's' => (string)$path])) { $why['rule']++; continue; }
            try { $db->insert('redirections', $rule); $done++; }
            catch (DatabaseException $e) { if (Database::isDuplicate($e)) { $why['rule']++; } else { throw $e; } }
        }
        if ($done > 0) { SiteSync::markDirty(); }
        $skipped = array_sum($why);
        $parts = array_filter([
            $why['rule'] ? $why['rule'] . ' already have a rule' : '',
            $why['unsafe'] ? $why['unsafe'] . ' cannot be redirected safely' : '',
            $why['loop'] ? $why['loop'] . ' would redirect a page to itself or in a circle' : '',
            $why['live'] ? $why['live'] . ' no longer answer as the audit found (a temporary redirect, a page that works again, or a changed redirect), so they are left alone' : '',
            $why['unreached'] ? $why['unreached'] . ' could not be checked on the site just now' : '',
        ]);
        $msg = $done . ' redirect' . ($done === 1 ? '' : 's') . ' created' . ($skipped ? ', ' . $skipped . ' skipped (' . implode('; ', $parts) . ')' : '') . '.' . ($done ? ' They reach the site at its next sync.' : '');
        if ($remaining > 0) { $msg .= ' ' . $remaining . ' more: press again.'; }
        return ['done' => $done, 'skipped' => $skipped, 'message' => $msg, 'remaining' => $remaining];
    }

    /**
     * Ask the site now, without following redirects, whether the finding still holds: a broken page still answers 404/410; a chain is still made of permanent
     * (301/308) steps that end at the same final address. @return ?string null when it holds, else the reason ('live' or 'unreached')
     */
    private static function stillTrue(SafeHttpClient $c, string $src, string $target, string $code, float $deadline): ?string
    {
        $want = Url::normalize($target) ?? $target; $cur = $src;
        for ($hop = 0; $hop < 6; $hop++) {
            try { $r = $c->get($cur, ['follow' => false, 'timeout' => 5, 'deadline' => $deadline, 'max_bytes' => (int)Config::get('fetch.max_html_bytes')]); }
            catch (ResponseTooLargeException) { return 'live'; }   // a large page answered: it is not a redirect or a missing page
            catch (FetchException) { return 'unreached'; }
            if ($code === 'broken_link') { return in_array($r['status'], [404, 410], true) ? null : 'live'; }
            $loc = (string)($r['headers']['location'] ?? '');
            if (!in_array($r['status'], [301, 308], true) || $loc === '') { return 'live'; }   // 302/303/307 is temporary (a login, a "latest" page): never made permanent
            $next = Url::resolve($cur, $loc);
            if ($next === null) { return 'live'; }
            if ((Url::normalize($next) ?? $next) === $want) { return null; }
            $cur = $next;
        }
        return 'live';
    }

    /** The path of a same-site address without a query, else null (never the home page). */
    private static function sourcePath(string $url, string $base, bool $pwg = false): ?string
    {
        $p = parse_url($url);
        if (!$p || isset($p['fragment'])) { return null; }
        if (isset($p['query'])) {   // only Piwigo's own form, and only for a gallery with the plugin
            if (!$pwg || preg_match('~^/~', (string)$p['query']) !== 1) { return null; }
            if (isset($p['host']) && !self::sameHost((string)$p['host'], $base)) { return null; }
            $q = (string)($p['path'] ?? '/') . '?' . $p['query'];
            return preg_match(PiwigoPlugin::QUERY_RULE, $q) === 1 ? $q : null;
        }
        if (isset($p['host']) && !self::sameHost((string)$p['host'], $base)) { return null; }
        $path = (string)($p['path'] ?? '/');
        return $path === '/' || $path === '' ? null : $path;
    }

    /** A redirect target on the site itself: a root-relative path or an address on the same host; never protocol-relative or with a backslash. */
    public static function sameSiteTarget(string $dst, string $base): bool
    {
        if (str_starts_with($dst, '//') || str_starts_with($dst, '/\\') || str_contains($dst, '\\')) { return false; }
        if ($dst !== '' && $dst[0] === '/') { return true; }
        $h = parse_url($dst, PHP_URL_HOST);
        return is_string($h) && self::sameHost($h, $base);
    }

    private static function sameHost(string $host, string $base): bool
    {
        $n = static fn (string $h): string => preg_replace('/^www\./', '', strtolower($h)) ?? '';
        return $n($host) === $n((string)parse_url($base, PHP_URL_HOST));
    }

    private static function plugin(array $site, string $action, array $params): array
    {
        $https = strtolower((string)parse_url((string)$site['base_url'], PHP_URL_SCHEME)) === 'https';
        $header = $action === 'plugin_headers' ? self::HEADER_OF[$params['code']] : null;
        $hsts = $header === 'hsts';
        if ($hsts && ($params['confirm_hsts'] ?? false) !== true) { Response::error('HSTS is hard to undo: browsers keep enforcing it for a year. Confirm that every page of the site works on https, then try again.', 409); }
        if (($hsts || $action === 'plugin_upgrade_insecure') && !$https) { Response::error('This site is not served over https, so this fix would break it.', 409); }
        $body = match ($action) {
            'plugin_headers' => ['headers' => [$header => true]],   // only the header of the finding pressed: a site embedded on purpose elsewhere keeps working
            'plugin_upgrade_insecure' => ['upgrade_insecure' => true],
            'plugin_social' => ['social' => true],
            'plugin_robots_sitemap' => ['robots_sitemap' => true],
            'plugin_search_visibility' => ['search_visible' => true],
        };
        try { $secret = Crypto::decrypt((string)$site['secret_enc'], 'site:' . (int)$site['id']); }
        catch (ConfigException $e) { Response::error('Could not reach the site: ' . $e->getMessage(), 502); }
        if ($action === 'plugin_search_visibility') {
            $before = self::call($site, $secret, 'GET');
            if (($before['search_visible'] ?? false) === true) { return ['done' => 0, 'skipped' => 1, 'message' => '"Discourage search engines" is already off on this site, so the noindex comes from the page itself or from the SEO plugin. Follow the steps for that page instead.']; }
        }
        self::call($site, $secret, 'POST', $body);
        try { $state = SiteSync::call($site, $secret, 'GET', self::ROUTE); }
        catch (JobFailedException | JobRetryException | ConfigException) { return ['done' => 1, 'skipped' => 0, 'message' => 'Applied. Could not confirm it; run the audit again.']; }
        $done = $action === 'plugin_headers' ? (($state['headers'][$header] ?? false) === true ? 1 : 0) : (($state[array_key_first($body)] ?? false) === true ? 1 : 0);
        if ($done === 0 && ($hsts || $action === 'plugin_upgrade_insecure') && ($state['https'] ?? true) === false) {
            return ['done' => 0, 'skipped' => 1, 'message' => 'Switched on, but WordPress does not see this site as https (common behind a proxy or CDN that does not pass it on), so the header is not sent. Ask your host to make WordPress detect https, then run the audit again.'];
        }
        if ($done === 0) { return ['done' => 0, 'skipped' => 1, 'message' => 'The site did not keep the change. Check that the Sitewright plugin is up to date and that "Site fixes" is still ticked, then try again.']; }
        $seo = (string)($state['seo_plugin'] ?? 'none');
        if ($action === 'plugin_robots_sitemap' && ($state['robots_physical_file'] ?? false) === true) {
            return ['done' => 0, 'skipped' => 1, 'message' => 'Switched on, but the site has a real robots.txt file, which WordPress never sees, so nothing changes. Add the line "Sitemap: https://yoursite.com/sitemap.xml" to that file instead.'];
        }
        if ($action === 'plugin_robots_sitemap' && ($state['core_sitemaps'] ?? true) === false) {
            return ['done' => 0, 'skipped' => 1, 'message' => 'Switched on, but WordPress\'s own sitemap is off on this site (usually because an SEO plugin makes the sitemap), so no line is added. Add the Sitemap line in your SEO plugin\'s robots.txt setting instead.'];
        }
        $names = ['nosniff' => 'X-Content-Type-Options', 'frame' => 'X-Frame-Options', 'referrer' => 'Referrer-Policy', 'hsts' => 'Strict-Transport-Security (HSTS)'];
        $msg = match ($action) {
            'plugin_headers' => 'The site now sends the ' . $names[$header] . ' header.',
            'plugin_upgrade_insecure' => 'The site now asks browsers to load its http links over https.',
            'plugin_social' => $seo === 'none' ? 'Fallback sharing tags are now added to the site\'s pages.' : 'Switched on, but an SEO plugin (' . $seo . ') is active, so it keeps providing the sharing tags and these are not added.',
            'plugin_robots_sitemap' => 'The Sitemap line is added to robots.txt when it has none.',
            'plugin_search_visibility' => '"Discourage search engines" is now off, so search engines may index the site.',
        };
        return ['done' => 1, 'skipped' => 0, 'message' => $msg . ' Run the audit again to see it clear.'];
    }

    /** One signed call to the plugin's /site-fixes route; its refusals become sentences the user can act on. @throws ResponseException */
    private static function call(array $site, string $secret, string $method, ?array $body = null): array
    {
        try {
            return SiteSync::call($site, $secret, $method, self::ROUTE, $body);
        } catch (JobFailedException $e) {
            if ($e->httpStatus === 403) { Response::error(self::NOT_TICKED, 409); }
            if ($e->getMessage() === SiteSync::NOT_FOUND) { Response::error(Remedies::UPDATE_PLUGIN, 409); }   // a plugin older than 1.5.0 has no /site-fixes route
            Response::error('The site did not accept the change: ' . $e->getMessage(), 502);
        } catch (JobRetryException | ConfigException $e) {
            Response::error('Could not reach the site: ' . $e->getMessage(), 502);
        }
    }
}
