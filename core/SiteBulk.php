<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * One action on many sites at once (administrators): everything is queued as ordinary background jobs, so the worker limits (and the audit limit) apply.
 * A site that cannot take the action right now is skipped with its reason; nothing is run twice for the same site while one is still waiting or running.
 */
final class SiteBulk
{
    public const ACTIONS = [
        'audit' => 'Site audit',
        'seo' => 'SEO analysis of the home page',
        'profile' => 'Read the site again (setup guide)',
        'expiry' => 'Check certificate and domain',
        'sync' => 'Sync (sites with the plugin)',
        'watch' => 'Watch the home page',
        'connectors' => 'Read the Discourse and Piwigo connections',
        'cloudflare' => 'Read Cloudflare again',
        'alias_on' => 'Mark as alias',
        'alias_off' => 'Not an alias',
        'tie_host' => 'Tie to a hosting account',
        'untie_host' => 'Untie from its hosting account',
    ];
    public const MAX_SITES = 500;

    /**
     * @param list<int>|null $siteIds null means every site
     * @return array{action:string,label:string,queued:int,skipped:list<array{site:string,reason:string}>,unknown:int,queue:?array{running:int,waiting:int,limit:int}} (queue: audits only, after queueing)
     */
    public static function run(string $action, ?array $siteIds, ?int $userId, ?int $param = null): array
    {
        if (!isset(self::ACTIONS[$action])) { Validator::fail('action', 'unknown action'); }
        if ($action === 'tie_host' && ($param === null || $param < 1)) { Validator::fail('account_id', 'choose the hosting account'); }
        if ($action === 'tie_host' && !Database::getInstance()->fetchOne('SELECT 1 x FROM `' . Database::getInstance()->t('hosting_accounts') . '` WHERE id = :i', ['i' => $param])) { Validator::fail('account_id', 'that hosting account does not exist'); }
        $db = Database::getInstance(); $st = $db->t('sites');
        $all = $db->fetchAll("SELECT id, name, base_url, sync_enabled FROM `$st` ORDER BY id");
        $byId = array_column($all, null, 'id');
        $wanted = $siteIds === null ? array_map('intval', array_column($all, 'id')) : array_values(array_unique(array_map('intval', $siteIds)));
        if (count($wanted) > self::MAX_SITES) { Validator::fail('site_ids', 'at most ' . self::MAX_SITES . ' sites at a time'); }
        $queued = 0; $skipped = []; $unknown = 0;
        foreach ($wanted as $id) {
            $site = $byId[$id] ?? null;
            if ($site === null) { $unknown++; continue; }
            try { $why = self::one($action, $site, $userId, $param); }
            catch (ResponseException $e) { $why = (string)(json_decode($e->body, true)['message'] ?? 'refused'); }   // a limit that refuses one site must not abandon the others (or hide that it did)
            if ($why === null) { $queued++; } else { $skipped[] = ['site' => (string)$site['name'], 'reason' => $why]; }
        }
        return ['action' => $action, 'label' => self::ACTIONS[$action], 'queued' => $queued, 'skipped' => $skipped, 'unknown' => $unknown, 'queue' => $action === 'audit' ? SiteAudit::queueState() : null];
    }

    /** @return string|null why this site was skipped, or null when the action was queued */
    private static function one(string $action, array $site, ?int $userId, ?int $param = null): ?string
    {
        $db = Database::getInstance(); $id = (int)$site['id'];
        switch ($action) {
            case 'cloudflare':
                if (!CloudflareEdit::configured()) { return 'the Cloudflare token is not set (Settings, Integrations)'; }
                if (CloudflareSnapshot::openJob($id) !== null) { return 'it is already being read'; }
                Jobs::enqueue('cloudflare_snapshot', ['site_id' => $id], $userId, 0, 1); return null;
            case 'alias_on': case 'alias_off':
                $on = $action === 'alias_on'; $db->update('sites', ['is_alias' => $on ? 1 : 0], ['id' => $id]);
                if ($on) { $db->delete('site_expiry', ['site_id' => $id, 'kind' => 'cert']); }
                Audit::log($on ? 'site_alias_on' : 'site_alias_off', null, '', (string)$site['name']); return null;
            case 'tie_host': case 'untie_host':
                try { $user = Auth::user() ?? []; } catch (\Throwable) { $user = []; }   // no session when run from the command line
                HostingAccounts::link($id, $action === 'tie_host' ? $param : null, $user); return null;
            case 'audit':
                try { SiteAudit::start($id, (string)$site['base_url'], $userId); return null; }
                catch (AuditBusyException) { return 'an audit of this site is already waiting or running'; }
                catch (\InvalidArgumentException) { return 'the site address is not valid'; }
            case 'seo':
                if (self::open('site_seo', ['site_id' => $id])) { return 'an analysis is already waiting or running'; }
                Jobs::enqueue('site_seo', ['site_id' => $id], $userId, 0, 1); return null;
            case 'profile':
                return SiteProfile::queueUnlessOpen($id) ? null : 'it is already being read';
            case 'expiry':
                return SiteExpiry::queueUnlessOpen($id) ? null : 'it is already being checked';
            case 'sync':
                if (!(int)$site['sync_enabled']) { return 'this site does not use the plugin'; }
                if (self::open('site_sync', ['site_id' => $id, 'force' => true])) { return 'a sync is already waiting or running'; }
                Jobs::enqueue('site_sync', ['site_id' => $id, 'force' => true], $userId, 0, 1); return null;
            case 'watch':
                $t = $db->t('watch_items');
                if ($db->fetchOne("SELECT 1 x FROM `$t` WHERE project_id = :p AND url_hash = SHA2(:u, 256)", ['p' => $id, 'u' => (string)$site['base_url']])) { return 'its home page is already on the watchlist'; }
                if ((int)$db->fetchOne("SELECT COUNT(*) n FROM `$t`")['n'] >= (int)Config::get('watch.max_items')) { return 'the watchlist is full (raise "Most watched pages" in Settings)'; }
                $db->insert('watch_items', ['project_id' => $id, 'url' => (string)$site['base_url'], 'label' => mb_substr((string)$site['name'], 0, 88) . ' home page', 'interval_hours' => 24, 'created_by' => $userId]);
                return null;
            default: // connectors
                $any = false;
                if ($db->fetchOne('SELECT 1 x FROM `' . $db->t('site_discourse') . '` WHERE site_id = :s', ['s' => $id])) { $any = true; Discourse::queueUnlessOpen($id, $userId); }
                if ($db->fetchOne('SELECT 1 x FROM `' . $db->t('site_piwigo') . '` WHERE site_id = :s', ['s' => $id])) { $any = true; Piwigo::queueUnlessOpen($id, $userId); }
                return $any ? null : 'no Discourse or Piwigo key is stored for this site';
        }
    }

    /** True when a job of this type with exactly this payload is waiting or running. */
    private static function open(string $type, array $payload): bool
    {
        $db = Database::getInstance();
        return $db->fetchOne('SELECT 1 x FROM `' . $db->t('jobs') . "` WHERE type = :t AND status IN ('queued','running') AND payload = :p", ['t' => $type, 'p' => (string)json_encode($payload)]) !== null;
    }

    /** Job: payload {site_id}. SEO analysis of the site's home page, stored like one started by hand. */
    public static function handleSeoJob(array $p): array
    {
        $db = Database::getInstance();
        $site = $db->fetchOne('SELECT id, base_url FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => (int)($p['site_id'] ?? 0)]);
        if (!$site) { throw new JobFailedException('Site no longer exists', 404); }
        try { $r = SeoAnalyzer::run((string)$site['base_url'], (int)$site['id'], 'site'); }
        catch (AnalysisException $e) { throw new JobFailedException($e->getMessage(), $e->httpStatus); }
        return ['message' => 'Analysed', 'data' => ['site_id' => (int)$site['id'], 'score' => $r['score'] ?? null]];
    }
}
