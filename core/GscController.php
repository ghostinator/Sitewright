<?php
declare(strict_types=1);

namespace Sitewright\Core;

/** Search Console connection management (admin role). */
final class GscController
{
    public function status(array $params): never
    {
        $db = Database::getInstance();
        $rows = $db->fetchAll('SELECT id, property_url, site_id, created_at, last_sync_at, last_status, last_error, rows_synced FROM `' . $db->t('gsc_connections') . '` ORDER BY id');
        Response::success('Search Console', ['configured' => Gsc::configured(), 'redirect_uri' => (string)Config::get('google.redirect_uri'), 'connections' => $rows]);
    }

    /** Every Google account with the properties it can see, and which site is paired with which property. */
    public function accounts(array $params): never
    {
        Response::success('Search Console accounts', ['configured' => Gsc::configured(), 'redirect_uri' => (string)Config::get('google.redirect_uri'), 'accounts' => Gsc::accounts(), 'links' => Gsc::links()]);
    }

    /** Pair a site with a property of an account (an empty property clears it) and start an import. */
    public function link(array $params): never
    {
        $in = Request::json();
        $site = Validator::siteId($in, 'site_id');
        if ($site <= 0) { Validator::fail('site_id', 'choose a site'); }
        $account = (int)($in['account_id'] ?? 0); $prop = trim((string)($in['property_url'] ?? ''));
        if ($prop !== '' && ($account <= 0 || mb_strlen($prop) > 255)) { Validator::fail('property_url', 'choose an account and a property'); }
        try { $id = Gsc::link($site, $account, $prop); } catch (GscException $e) { Response::error($e->getMessage(), 400); }
        $job = null; try { $uid = (int)(Auth::user()['id'] ?? 0) ?: null; } catch (\Throwable) { $uid = null; }
        if ($id > 0) { $job = Jobs::enqueue('gsc_sync', ['connection_id' => $id], $uid, 0, 1); }
        Response::success($id > 0 ? 'Linked. Importing now.' : 'Link removed', ['connection_id' => $id, 'job_id' => $job]);
    }

    public function rename(array $params): never
    {
        try { Gsc::rename(Validator::id($params['id'] ?? null), (string)(Request::json()['label'] ?? '')); } catch (GscException $e) { Response::error($e->getMessage(), 400); }
        Response::success('Renamed');
    }

    /** Fold a sign-in that is really the same Google account as an earlier one into it. */
    public function merge(array $params): never
    {
        $into = (int)(Request::json()['into'] ?? 0);
        try { Gsc::merge(Validator::id($params['id'] ?? null), $into); } catch (GscException $e) { Response::error($e->getMessage(), 400); }
        Response::success('Merged');
    }

    /** Add a Google service account from its key file (the text of the JSON). The key is checked with Google, kept encrypted, and never shown again. */
    public function addService(array $params): never
    {
        try { $id = Gsc::addServiceAccount((string)(Request::json()['key'] ?? ''), (int)(Auth::user()['id'] ?? 0) ?: null); } catch (GscException $e) { Response::error($e->getMessage(), 400); }
        Response::success('Service account saved', ['id' => $id]);
    }

    public function connect(array $params): never
    {
        $up = (int)(Request::json()['account_id'] ?? 0);   // set when an existing account is adding a permission
        try { $url = Gsc::authUrl($_SESSION, $up); } catch (GscException $e) { Response::error($e->getMessage(), 409); }
        Response::success('Redirect to Google', ['url' => $url]);
    }

    /** Google sends the browser here (top-level GET). Everything is checked against the session-bound state. */
    public function callback(array $params): never
    {
        $to = App::basePath() . '/analytics';
        try {
            Gsc::handleCallback($_SESSION, Request::allQuery(), (int)Auth::user()['id']);
            $to .= '?gsc=connected';
        } catch (GscException $e) {
            Logger::warn('gsc_callback_failed', ['reason' => $e->getMessage()]);
            $to .= '?gsc=error';
        }
        throw new ResponseException(302, '', ['Location' => $to, 'Cache-Control' => 'no-store']);
    }

    public function properties(array $params): never
    {
        try { Response::success('Properties', Gsc::properties(Validator::id($params['id'] ?? null))); } catch (GscException $e) { Response::error($e->getMessage(), 502); }
    }

    public function setProperty(array $params): never
    {
        $url = Validator::str(Request::json(), 'site_url', 255, true);
        try { Gsc::setProperty(Validator::id($params['id'] ?? null), $url); } catch (GscException $e) { Response::error($e->getMessage(), 400); }
        Response::success('Property saved');
    }

    public function setSite(array $params): never
    {
        $id = Validator::id($params['id'] ?? null);
        $site = Validator::siteId(Request::json(), 'site_id');
        try { Gsc::setSite($id, $site); } catch (GscException $e) { Response::notFound($e->getMessage()); }
        Response::success('Site saved');
    }

    public function sync(array $params): never
    {
        $id = Validator::id($params['id'] ?? null);
        Response::success('Sync queued', ['job_id' => Jobs::enqueue('gsc_sync', ['connection_id' => $id], (int)Auth::user()['id'])], 202);
    }

    public function disconnect(array $params): never
    {
        try { Gsc::disconnect(Validator::id($params['id'] ?? null)); } catch (GscException $e) { Response::notFound($e->getMessage()); }
        Response::success('Disconnected');
    }
}
