<?php
declare(strict_types=1);

namespace Sitewright\Core;

/** Cloudflare changes for a site (administrators only): the panel, apply one fix, undo one change. */
final class CloudflareController
{
    private function site(array $params): int
    {
        $id = Validator::id($params['id'] ?? null);
        $db = Database::getInstance();
        if (!$db->fetchOne('SELECT 1 x FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $id])) { Response::notFound('Site not found'); }
        return $id;
    }

    public function show(array $params): never { Response::success('Cloudflare', CloudflareFixes::panel($this->site($params))); }

    /** The saved copy of everything read from Cloudflare for the site (the central Cloudflare page). */
    public function console(array $params): never { $id = $this->site($params); Response::success('Cloudflare', CloudflareSnapshot::get($id) + ['review' => CloudflareReview::review($id), 'settings_catalog' => CloudflareSettings::catalog()]); }

    /** One row per site: findings by severity and the email records, for the all-sites view. */
    public function overview(array $params): never { Response::success('Cloudflare', ['sites' => CloudflareReview::overview()]); }

    /** Every redirect across the whole Cloudflare account, read live, including domains that are not sites here. */
    public function redirectsEverywhere(array $params): never
    {
        $cf = CloudflareEdit::configured() ? CloudflareEdit::fromConfig() : null; if ($cf === null) { Response::error('Add the Cloudflare token for changes first (Settings, Integrations).', 400); }
        try { Response::success('Redirects', ['rows' => CloudflareRules::everywhere($cf)]); } catch (CloudflareException $e) { Response::error($e->getMessage(), 502); }
    }

    /** Queues a read of every site's zone (the worker does them a few at a time). */
    public function refreshAll(array $params): never { $n = CloudflareSnapshot::queueAll(Auth::user()['id'] ?? null); Response::success($n . ' site' . ($n === 1 ? '' : 's') . ' queued to be read; the page fills in over the next few minutes.', ['queued' => $n]); }

    /** The domain's DMARC and SPF records and their fields, for the editor. */
    public function emailShow(array $params): never { Response::success('Email records', CloudflareFixes::emailState($this->site($params))); }

    /** Previews or saves a DMARC or SPF record built from the form. */
    public function emailSave(array $params): never
    {
        $id = $this->site($params); $in = Request::json();
        $r = CloudflareFixes::editEmail($id, (string)($in['kind'] ?? ''), is_array($in['fields'] ?? null) ? $in['fields'] : [], ($in['preview'] ?? true) !== false, Auth::user() ?? []);
        if (($in['preview'] ?? true) === false) { CloudflareSnapshot::refresh($id); }
        Response::success($r['message'] ?? 'Preview', $r);
    }

    /** Previews or makes one DNS change (add, change, delete). */
    public function dns(array $params): never
    {
        $id = $this->site($params); $in = Request::json(); $preview = ($in['preview'] ?? true) !== false;
        $r = CloudflareDns::edit($id, (string)($in['action'] ?? ''), $in, $preview, Auth::user() ?? []);
        if (!$preview) { CloudflareSnapshot::refresh($id); }
        Response::success($r['message'] ?? 'Preview', $r);
    }

    /** Previews or makes one change to an SSL or security setting at Cloudflare. */
    public function setting(array $params): never
    {
        $id = $this->site($params); $in = Request::json(); $preview = ($in['preview'] ?? true) !== false;
        $r = CloudflareSettings::edit($id, $in, $preview, Auth::user() ?? []);
        if (!$preview) { CloudflareSnapshot::refresh($id); }
        Response::success($r['message'] ?? 'Preview', $r);
    }

    /** The rules of one kind (redirect, cache, respheader, reqheader) that Sitewright owns at Cloudflare for the site. */
    public function redirects(array $params): never { Response::success('Rules', CloudflareRules::state($this->site($params), (string)Request::query('kind', 'redirect'))); }

    /** Previews or makes one change to a Sitewright rule at Cloudflare. */
    public function redirectEdit(array $params): never
    {
        $id = $this->site($params); $in = Request::json(); $preview = ($in['preview'] ?? true) !== false;
        $r = CloudflareRules::edit($id, (string)($in['kind'] ?? 'redirect'), (string)($in['action'] ?? ''), $in, $preview, Auth::user() ?? []);
        if (!$preview) { CloudflareSnapshot::refresh($id); }
        Response::success($r['message'] ?? 'Preview', $r);
    }

    public function silence(array $params): never { $id = $this->site($params); $in = Request::json(); CloudflareReview::silence($id, (string)($in['rule'] ?? ''), (string)($in['reason'] ?? ''), Auth::user() ?? []); Response::success('Hidden', []); }

    public function unsilence(array $params): never { $id = $this->site($params); $in = Request::json(); CloudflareReview::unsilence($id, (string)($in['rule'] ?? '')); Response::success('Shown again', []); }

    /** Reads the site's zone from Cloudflare now (the "Refresh now" button). */
    public function refresh(array $params): never
    {
        $id = $this->site($params); $r = CloudflareSnapshot::refresh($id);
        if (!$r['ok']) { Response::error($r['message'], 409); }
        Response::success($r['message'], CloudflareSnapshot::get($id) + ['review' => CloudflareReview::review($id), 'settings_catalog' => CloudflareSettings::catalog()]);
    }

    public function apply(array $params): never
    {
        $id = $this->site($params); $in = Request::json();
        Response::success('Applied', CloudflareFixes::apply($id, (string)($in['fix'] ?? ''), ($in['confirm'] ?? false) === true, Auth::user() ?? []));
    }

    /** The rule for the owner's own addresses on every site's zone. */
    public function applyAll(array $params): never
    {
        $in = Request::json(); $r = CloudflareFixes::applyAll((string)($in['fix'] ?? ''), Auth::user() ?? []);
        $ok = count(array_filter($r, static fn (array $x): bool => $x['ok']));
        Response::success($ok . ' of ' . count($r) . ' sites changed.', ['results' => $r]);
    }

    /** How a site picks the addresses that skip security, and its own list. */
    public function ips(array $params): never
    {
        $id = $this->site($params); $in = Request::json();
        $r = CloudflareFixes::saveIps($id, (string)($in['mode'] ?? ''), (string)($in['ips'] ?? ''));
        Audit::log('cloudflare_site_addresses', null, '', 'site #' . $id . ', ' . $r['mode'] . ', ' . $r['saved'] . ' own addresses');
        Response::success('Saved.' . ($r['rejected'] ? ' Not accepted: ' . implode(', ', array_slice($r['rejected'], 0, 5)) . '.' : ''), $r);
    }

    public function undo(array $params): never
    {
        $id = $this->site($params); $in = Request::json();
        Response::success('Undone', CloudflareFixes::undo($id, (int)($in['change_id'] ?? 0), Auth::user() ?? []));
    }
}
