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

    /** @param array<string,mixed> $params @param array<string,mixed> $user @return array{done:int,skipped:int,message:string} @throws ResponseException */
    public static function run(int $auditId, string $action, array $params, array $user): array
    {
        if ((Accounts::ROLES[(string)($user['role'] ?? 'viewer')] ?? 0) < Accounts::ROLES['editor']) { Response::error('Your role cannot make changes.', 403); }
        $db = Database::getInstance();
        $audit = $db->fetchOne('SELECT id, project_id, summary FROM `' . $db->t('audits') . '` WHERE id = :i', ['i' => $auditId]) ?? Response::notFound('Audit not found');
        $site = (int)$audit['project_id'] > 0 ? $db->fetchOne('SELECT * FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => (int)$audit['project_id']]) : null;
        if ($site === null) { Response::notFound('Site not found'); }
        if ($action !== 'redirect' && !in_array($action, self::PLUGIN, true)) { Response::error('Unknown fix', 400); }
        self::checkCodes($action, $params);

        if ($action === 'redirect') { $r = self::redirects($audit, $site, $params); }
        else {
            if (!(int)$site['sync_enabled'] || (string)$site['secret_enc'] === '') { Response::error('This site does not use the Sitewright plugin, so this fix cannot be applied from here.', 409); }
            $platform = strtolower((string)(Remedies::contextFor((int)$site['id'], 'editor')['platform'] ?? ''));
            if ($platform !== '' && $platform !== 'wordpress') { Response::error('This fix is only available for WordPress sites.', 409); }
            $r = self::plugin($site, $action, $params);
        }
        Audit::log('audit_fix', isset($user['id']) ? (int)$user['id'] : null, (string)($user['username'] ?? ''), $site['name'] . ', ' . $action . ', done ' . $r['done'] . '/skipped ' . $r['skipped']);
        return $r;
    }

    /** The issue code(s) the caller says it is fixing must be ones this action fixes (the catalog says which). */
    private static function checkCodes(string $action, array $params): void
    {
        $named = array_filter(array_merge(isset($params['code']) ? [$params['code']] : [], is_array($params['codes'] ?? null) ? $params['codes'] : []), 'is_string');
        foreach ($named as $c) {
            if (((Remedies::CATALOG[$c]['fix']['action'] ?? null)) !== $action) { Response::error('That fix does not apply to this kind of finding.', 400); }
        }
    }

    private static function redirects(array $audit, array $site, array $params): array
    {
        $urls = array_values(array_unique(array_filter(is_array($params['urls'] ?? null) ? $params['urls'] : [], 'is_string')));
        if (!$urls || count($urls) > 200) { Response::error('Choose between 1 and 200 findings.', 400); }
        $db = Database::getInstance();
        $summary = json_decode((string)$audit['summary'], true) ?: [];
        $suggest = [];
        foreach ((array)($summary['fix_once'] ?? []) as $f) { if (($f['code'] ?? '') === 'broken_link' && isset($f['target'], $f['suggestion']['target'])) { $suggest[$f['target']] = (string)$f['suggestion']['target']; } }
        $rules = []; $skipped = 0; $loops = 0;   // source path => target
        $norm = static fn (string $p): string => rtrim(strtolower($p), '/');
        $active = [];
        foreach ($db->fetchAll('SELECT source_url FROM `' . $db->t('redirections') . "` WHERE project_id = :p AND status = 'active'", ['p' => (int)$site['id']]) as $r) { $active[$norm((string)$r['source_url'])] = true; }
        foreach ($urls as $u) {
            $rows = $db->fetchAll('SELECT code, url, detail FROM `' . $db->t('audit_issues') . "` WHERE audit_id = ? AND url = ? AND code IN ('redirect_chain', 'broken_link', 'redirected_link')", [(int)$audit['id'], $u]);
            if (!$rows) { $skipped++; continue; }
            foreach ($rows as $row) {
                $d = (string)$row['detail'];
                if ($row['code'] === 'redirect_chain') { $src = $row['url']; $parts = explode(' → ', $d); $dst = end($parts); }
                elseif ($row['code'] === 'redirected_link') { if (!preg_match('/^Links to (\S+), which redirects to (\S+)$/', $d, $m)) { $skipped++; continue; } [$src, $dst] = [$m[1], $m[2]]; }
                else { if (!preg_match('/^Links to (\S+) \(/', $d, $m) || !isset($suggest[$m[1]])) { $skipped++; continue; } [$src, $dst] = [$m[1], $suggest[$m[1]]]; }
                $path = self::sourcePath((string)$src, (string)$site['base_url']);
                $dst = (string)$dst;
                if ($path === null || !self::sameSiteTarget($dst, (string)$site['base_url'])) { $skipped++; continue; }
                $tp = $norm(RedirectSuggester::pathOf($dst));
                if ($tp === $norm($path) || isset($active[$tp])) { $skipped++; $loops++; continue; }   // a page to itself, or A to B while B already goes to A
                $rules[$path] ??= $dst;
            }
        }
        $done = 0; $v = new RedirectionsController();
        foreach ($rules as $path => $dst) {
            try { $rule = $v->validated(['source_url' => (string)$path, 'target_url' => $dst, 'redirect_type' => '301'], true); }
            catch (ResponseException) { $skipped++; continue; }
            $rule['project_id'] = (int)$site['id'];
            if ($db->fetchOne('SELECT 1 x FROM `' . $db->t('redirections') . '` WHERE project_id = :p AND source_hash = SHA2(:s, 256)', ['p' => $rule['project_id'], 's' => (string)$path])) { $skipped++; continue; }
            try { $db->insert('redirections', $rule); $done++; }
            catch (DatabaseException $e) { if (Database::isDuplicate($e)) { $skipped++; } else { throw $e; } }
        }
        if ($done > 0) { SiteSync::markDirty(); }
        return ['done' => $done, 'skipped' => $skipped, 'message' => $done . ' redirect' . ($done === 1 ? '' : 's') . ' created' . ($skipped ? ', ' . $skipped . ' skipped (already have a rule, or cannot be redirected' . ($loops ? '; ' . $loops . ' would redirect a page to itself or in a circle' : '') . ')' : '') . '. They reach the site at its next sync.'];
    }

    /** The path of a same-site address without a query, else null (never the home page). */
    private static function sourcePath(string $url, string $base): ?string
    {
        $p = parse_url($url);
        if (!$p || isset($p['query']) || isset($p['fragment'])) { return null; }
        if (isset($p['host']) && !self::sameHost((string)$p['host'], $base)) { return null; }
        $path = (string)($p['path'] ?? '/');
        return $path === '/' || $path === '' ? null : $path;
    }

    private static function sameSiteTarget(string $dst, string $base): bool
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
        $hsts = $action === 'plugin_headers' && ($params['hsts'] ?? false) === true;
        if ($hsts && ($params['confirm_hsts'] ?? false) !== true) { Response::error('HSTS is hard to undo: browsers keep enforcing it for a year. Confirm that every page of the site works on https, then try again.', 409); }
        if (($hsts || $action === 'plugin_upgrade_insecure') && !$https) { Response::error('This site is not served over https, so this fix would break it.', 409); }
        $body = match ($action) {
            'plugin_headers' => ['headers' => ['nosniff' => true, 'frame' => true, 'referrer' => true] + ($hsts ? ['hsts' => true] : [])],
            'plugin_upgrade_insecure' => ['upgrade_insecure' => true],
            'plugin_social' => ['social' => true],
            'plugin_robots_sitemap' => ['robots_sitemap' => true],
            'plugin_search_visibility' => ['search_visible' => true],
        };
        try {
            $secret = Crypto::decrypt((string)$site['secret_enc'], 'site:' . (int)$site['id']);
            SiteSync::call($site, $secret, 'POST', self::ROUTE, $body);
            $state = SiteSync::call($site, $secret, 'GET', self::ROUTE);
        } catch (JobFailedException $e) {
            $notTicked = $e->httpStatus === 403;
            Response::error($notTicked ? self::NOT_TICKED : 'The site did not accept the change: ' . $e->getMessage(), $notTicked ? 409 : 502);
        } catch (JobRetryException | ConfigException $e) {
            Response::error('Could not reach the site: ' . $e->getMessage(), 502);
        }
        if ($action === 'plugin_headers') {
            $want = count($body['headers']);
            $done = count(array_filter(array_intersect_key((array)($state['headers'] ?? []), $body['headers']), static fn ($v) => $v === true));
        } else {
            $want = 1; $done = ($state[array_key_first($body)] ?? false) === true ? 1 : 0;
        }
        if ($done < $want) { return ['done' => $done, 'skipped' => $want - $done, 'message' => 'The site did not keep the change. Check that the Sitewright plugin is up to date and that "Site fixes" is still ticked, then try again.']; }
        $seo = (string)($state['seo_plugin'] ?? 'none');
        if ($action === 'plugin_robots_sitemap' && ($state['robots_physical_file'] ?? false) === true) {
            return ['done' => 0, 'skipped' => 1, 'message' => 'Switched on, but the site has a real robots.txt file, which WordPress never sees, so nothing changes. Add the line "Sitemap: https://yoursite.com/sitemap.xml" to that file instead.'];
        }
        $msg = match ($action) {
            'plugin_headers' => 'Security headers are now sent by the site' . ($hsts ? ', including HSTS' : '') . '.',
            'plugin_upgrade_insecure' => 'The site now asks browsers to load its http links over https.',
            'plugin_social' => $seo === 'none' ? 'Fallback sharing tags are now added to the site\'s pages.' : 'Switched on, but an SEO plugin (' . $seo . ') is active, so it keeps providing the sharing tags and these are not added.',
            'plugin_robots_sitemap' => 'The Sitemap line is added to robots.txt when it has none.',
            'plugin_search_visibility' => 'Search engines are now allowed to index the site.',
        };
        return ['done' => $done, 'skipped' => 0, 'message' => $msg . ' Run the audit again to see it clear.'];
    }
}
