<?php
declare(strict_types=1);

namespace Sitewright\Core;

/** Google Analytics: which property each site reads, and the numbers kept. Linking and reading now are admin only; everyone signed in sees the numbers. */
final class GaController
{
    /** All sites (no site_id), or one site's numbers. */
    public function show(array $params): never
    {
        $site = Request::queryInt('site_id', 0, 0, PHP_INT_MAX);
        Response::success('Google Analytics', $site > 0 ? GoogleAnalytics::view($site) : ['sites' => GoogleAnalytics::overview()]);
    }

    public function accounts(array $params): never
    {
        $db = Database::getInstance();
        $links = $db->fetchAll('SELECT site_id, account_id, property_id, property_name, last_status, last_sync_at, last_error FROM `' . $db->t('ga_links') . '` ORDER BY site_id');
        Response::success('Google Analytics accounts', GoogleAnalytics::accounts() + ['links' => $links]);
    }

    public function link(array $params): never
    {
        $in = Request::json();
        $site = Validator::siteId($in, 'site_id');
        if ($site <= 0) { Validator::fail('site_id', 'choose a site'); }
        $account = (int)($in['account_id'] ?? 0); $prop = trim((string)($in['property_id'] ?? ''));
        if ($prop !== '' && ($account <= 0 || preg_match('#^properties/\d{1,20}$#D', $prop) !== 1)) { Validator::fail('property_id', 'choose an account and a property'); }
        try { $linked = GoogleAnalytics::link($site, $account, $prop); } catch (GscException $e) { Response::error($e->getMessage(), 400); }
        $job = null; try { $uid = (int)(Auth::user()['id'] ?? 0) ?: null; } catch (\Throwable) { $uid = null; }
        if ($linked) { $job = Jobs::enqueue('ga_sync', ['site_id' => $site], $uid, 0, 1); }
        Response::success($linked ? 'Linked. Reading now.' : 'Link removed', ['job_id' => $job]);
    }

    public function sync(array $params): never
    {
        $id = Validator::id($params['id'] ?? null);
        $db = Database::getInstance();
        if (!$db->fetchOne('SELECT 1 x FROM `' . $db->t('ga_links') . '` WHERE site_id = :s', ['s' => $id])) { Response::error('This site is not linked to a Google Analytics property.', 409); }
        Response::success('Read queued', ['job_id' => Jobs::enqueue('ga_sync', ['site_id' => $id], (int)Auth::user()['id'], 0, 1)], 202);
    }
}
