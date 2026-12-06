<?php
declare(strict_types=1);

namespace Sitewright\Core;

/** Connected WordPress sites (admin only). The signing secret is shown ONCE, stored encrypted, and never returned again. */
final class SiteController
{
    public function list(array $params): never
    {
        $db = Database::getInstance();
        $rows = $db->fetchAll('SELECT s.id, s.name, s.base_url, s.created_at, s.last_sync_at, s.last_status, s.last_error, s.plugin_version, s.sync_enabled, s.is_alias, h.name AS host_account, h.kind AS host_kind FROM `' . $db->t('sites') . '` s LEFT JOIN `' . $db->t('hosting_accounts') . '` h ON h.id = s.hosting_account_id ORDER BY s.id');
        // what each site is built with (read from its home page) decides which connector buttons it gets; an existing connection always keeps its button
        $built = array_column($db->fetchAll('SELECT site_id, found FROM `' . $db->t('site_profile') . "` WHERE field = 'platform'"), 'found', 'site_id');
        $has = static fn (string $t): array => array_flip(array_map('intval', array_column($db->fetchAll('SELECT site_id FROM `' . $db->t($t) . '`'), 'site_id')));
        $disc = $has('site_discourse'); $pwg = $has('site_piwigo'); $clarSite = $has('site_clarity');
        $clar = array_flip(array_map('intval', array_column($db->fetchAll('SELECT site_id FROM `' . $db->t('site_profile') . "` WHERE field = 'clarity' AND found IS NOT NULL"), 'site_id')));   // the page loads Clarity's tag
        $pp = array_column($db->fetchAll('SELECT site_id, plugin_version, last_status FROM `' . $db->t('site_piwigo_plugin') . '`'), null, 'site_id');   // the Piwigo plugin counts as a plugin too
        $cfz = array_flip(array_map('intval', array_column($db->fetchAll('SELECT DISTINCT site_id FROM `' . $db->t('cloudflare_snapshot') . "` WHERE area = 'zone' AND zone_id IS NOT NULL"), 'site_id')));
        foreach ($rows as &$r) {
            $r['on_cloudflare'] = isset($cfz[(int)$r['id']]);
            $r['piwigo_plugin'] = isset($pp[$r['id']]) ? ['version' => $pp[$r['id']]['plugin_version'], 'status' => $pp[$r['id']]['last_status']] : null;
            $b = (string)($built[$r['id']] ?? '');
            $r['platform'] = $b !== '' ? $b : null;
            $r['discourse'] = stripos($b, 'Discourse') !== false || isset($disc[(int)$r['id']]);
            $r['piwigo'] = stripos($b, 'Piwigo') !== false || isset($pwg[(int)$r['id']]);
            $r['clarity'] = isset($clar[(int)$r['id']]) || isset($clarSite[(int)$r['id']]);
        }
        unset($r);
        $accounts = array_map(static fn (array $a): array => ['id' => (int)$a['id'], 'name' => $a['name'], 'type_label' => DnsProvider::TYPES[$a['type']] ?? $a['type']], $db->fetchAll('SELECT id, name, type FROM `' . $db->t('dns_providers') . '` ORDER BY name'));
        Response::success('Sites', ['sites' => $rows, 'encryption_ready' => Crypto::configured(), 'cloudflare_ready' => CloudflareEdit::configured(), 'dns_accounts' => $accounts]);
    }

    /** The domains a DNS account manages, and which already are sites. */
    public function accountDomains(array $params): never
    {
        $id = Validator::id($params['id'] ?? null);
        $db = Database::getInstance();
        if (!$db->fetchOne('SELECT 1 x FROM `' . $db->t('dns_providers') . '` WHERE id = :i', ['i' => $id])) { Response::notFound('DNS account not found'); }
        try { $domains = Certificates::provider($id)->domains(); }
        catch (DnsProviderException $e) { Response::error(Certificates::scrub($e->getMessage(), $id), 502); }
        if ($domains === null) { Response::error('This provider cannot list its domains', 409); }
        Response::success('Domains', ['domains' => SiteImport::listing($domains)]);
    }

    /** Check the chosen domains for a website and add those that have one (a background job). */
    public function import(array $params): never
    {
        $in = Request::json();
        $domains = SiteImport::clean(is_array($in['domains'] ?? null) ? $in['domains'] : []);
        if (!$domains) { Validator::fail('domains', 'choose at least one domain'); }
        Audit::log('site_import_started', null, '', count($domains) . ' domain(s)');
        Response::success('Checking the domains', ['job_id' => Jobs::enqueue('site_import', ['domains' => $domains], (int)Auth::user()['id'], 0, 1)], 202);
    }

    /** Id, name and address, for the site switcher (every signed-in role needs it; the full list with sync state and errors is admin-only). */
    public function options(array $params): never
    {
        $db = Database::getInstance();
        $rows = $db->fetchAll('SELECT id, name, base_url FROM `' . $db->t('sites') . '` ORDER BY name');
        $values = SiteProfile::valuesFor(array_map('intval', array_column($rows, 'id')));   // only what the owner used or typed in the setup guide
        foreach ($rows as &$r) { $r['profile'] = $values[(int)$r['id']] ?? []; }
        Response::success('Sites', $rows);
    }

    public function create(array $params): never
    {
        $in = Request::json();
        $kind = isset($in['kind']) ? (string)$in['kind'] : null; if ($kind !== null && !in_array($kind, ['wordpress', 'piwigo', 'discourse', 'other'], true)) { Validator::fail('kind', 'must be wordpress, piwigo, discourse or other'); }
        $wordpress = $kind !== null ? $kind === 'wordpress' : filter_var($in['wordpress'] ?? true, FILTER_VALIDATE_BOOLEAN);   // false: a site without the WordPress plugin (analysis and monitoring only; Piwigo and Discourse connect from their own panels)
        if ($wordpress && !Crypto::configured()) { Response::error('Set app_key first (php bin/gen-key.php); it encrypts the site secrets', 409); }
        $name = Validator::str($in, 'name', 100, true);
        $url = rtrim(Validator::url($in, 'base_url'), '/');
        $parts = parse_url($url);
        if (!empty($parts['query']) || !empty($parts['fragment'])) { Validator::fail('base_url', 'must not contain a query string or fragment'); }
        $db = Database::getInstance();
        if ($db->fetchOne('SELECT id FROM `' . $db->t('sites') . '` WHERE base_url = :u', ['u' => $url])) { Response::error('That site is already connected', 409); }
        if (!$wordpress) {
            $id = (int)$db->insert('sites', ['name' => $name, 'base_url' => $url, 'secret_enc' => '', 'sync_enabled' => 0]);
            Audit::log('site_added', null, '', "$name ($url) without plugin");
            $this->queueProfile($id);
            Response::success('Site added. It is analysed and monitored from here; no plugin is involved.', ['id' => $id], 201);
        }
        $secret = bin2hex(random_bytes(32));
        $id = (int)$db->insert('sites', ['name' => $name, 'base_url' => $url, 'secret_enc' => 'pending']);
        $db->update('sites', ['secret_enc' => Crypto::encrypt($secret, 'site:' . $id)], ['id' => $id]);
        Audit::log('site_added', null, '', "$name ($url)");
        $this->queueProfile($id);
        Response::success('Site added. Copy the secret into the plugin now; it is not shown again.', ['id' => $id, 'secret' => $secret], 201);
    }

    public function rotate(array $params): never
    {
        $id = Validator::id($params['id'] ?? null);
        $site = $this->find($id);
        $this->requirePlugin($site);
        $secret = bin2hex(random_bytes(32));
        Database::getInstance()->update('sites', ['secret_enc' => Crypto::encrypt($secret, 'site:' . $id), 'last_status' => 'never'], ['id' => $id]);
        Audit::log('site_secret_rotated', null, '', $site['name']);
        Response::success('New secret created. Put it into the plugin; syncing resumes once it matches.', ['secret' => $secret]);
    }

    /** A site that was added without the plugin starts using it: a secret is made (shown once) and syncing begins when the plugin on the site has it. */
    public function enablePlugin(array $params): never
    {
        $id = Validator::id($params['id'] ?? null);
        $site = $this->find($id);
        if ((int)$site['sync_enabled']) { Response::error('This site already uses the plugin. Use New secret if the plugin needs a fresh one.', 409); }
        if (!Crypto::configured()) { Response::error('Set app_key first (php bin/gen-key.php); it encrypts the site secrets', 409); }
        $secret = bin2hex(random_bytes(32));
        Database::getInstance()->update('sites', ['secret_enc' => Crypto::encrypt($secret, 'site:' . $id), 'sync_enabled' => 1, 'last_status' => 'never', 'last_error' => null], ['id' => $id]);
        Audit::log('site_plugin_enabled', null, '', $site['name']);
        Response::success('The plugin is now expected on this site. Install it, put this secret into it, then tick what to share. The secret is not shown again.', ['secret' => $secret]);
    }

    /** Certificate and domain dates of every site, soonest first. */
    public function expiry(array $params): never { Response::success('Expiry dates', ['rows' => SiteExpiry::rows()]); }

    /** Mark a site as an alias (it only redirects to another site) or put it back. Aliases skip every check except the domain's expiry date. */
    public function alias(array $params): never
    {
        $id = Validator::id($params['id'] ?? null); $site = $this->find($id);
        $on = !empty(Request::json()['alias']);
        $db = Database::getInstance(); $db->update('sites', ['is_alias' => $on ? 1 : 0], ['id' => $id]);
        if ($on) { $db->delete('site_expiry', ['site_id' => $id, 'kind' => 'cert']); }
        Audit::log($on ? 'site_alias_on' : 'site_alias_off', null, '', $site['name']);
        Response::success($on ? 'Marked as an alias: only its domain expiry is watched now' : 'No longer an alias: all checks apply again');
    }

    public function sync(array $params): never
    {
        $id = Validator::id($params['id'] ?? null);
        $this->requirePlugin($this->find($id));
        Response::success('Sync queued', ['job_id' => Jobs::enqueue('site_sync', ['site_id' => $id, 'force' => true], (int)Auth::user()['id'], 0, 1)], 202);
    }

    public function delete(array $params): never
    {
        $id = Validator::id($params['id'] ?? null);
        $site = $this->find($id);
        Database::getInstance()->delete('sites', ['id' => $id]);
        foreach (['site_profile', 'site_remote', 'site_pages', 'site_seo', 'site_expiry', 'media_missing', 'site_discourse', 'site_piwigo', 'site_piwigo_plugin', 'site_discourse_plugin', 'cloudflare_changes', 'cloudflare_snapshot', 'cloudflare_review_silenced', 'discourse_changes', 'discourse_reports', 'site_robots', 'piwigo_photos', 'site_clarity', 'clarity_pulls', 'ga_links', 'ga_daily', 'ga_rows', 'traffic_links', 'traffic_daily', 'traffic_paths', 'traffic_referrers', 'traffic_breakdown'] as $t) { Database::getInstance()->delete($t, ['site_id' => $id]); }
        Audit::log('site_removed', null, '', $site['name']);
        Response::success('Site removed (its rules and 404 entries are kept)');
    }

    /** The plugin file itself, so the operator never has to hunt for it. */
    /** Where to get each Sitewright plugin: the version in this copy's plugin files, its GitHub release zip, and the releases page (the zip is only as real as the release, so the page is always offered too). */
    public function plugins(array $params): never { Response::success('Plugins', PluginLinks::all()); }

    public function plugin(array $params): never
    {
        $f = dirname(__DIR__) . '/agent/wordpress/sitewright-agent.php';
        if (!is_file($f)) { Response::notFound('Plugin file missing'); }
        throw new ResponseException(200, (string)file_get_contents($f), [
            'Content-Type' => 'application/x-httpd-php; charset=utf-8', 'Content-Disposition' => 'attachment; filename="sitewright-agent.php"', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** A new site is read straight away so the setup guide has something to show; failing to queue it must never stop the site being added. */
    private function queueProfile(int $id): void
    {
        try { SiteProfile::queue($id); } catch (\Throwable) { /* the worker schedule picks it up */ }
    }

    private function find(int $id): array
    {
        $db = Database::getInstance();
        return $db->fetchOne('SELECT id, name, base_url, sync_enabled FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $id]) ?? Response::notFound('Site not found');
    }

    private function requirePlugin(array $site): void
    {
        if (!(int)$site['sync_enabled']) { Response::error('This site is not connected through the plugin, so there is nothing to sync.', 409); }
    }
}
