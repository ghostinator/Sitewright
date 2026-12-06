<?php
declare(strict_types=1);

namespace Sitewright\Core;

/** Run one action on several (or all) sites at once (administrators only). */
final class SiteBulkController
{
    public function run(array $params): never
    {
        $in = Request::json();
        $action = Validator::str($in, 'action', 20, true);
        $all = filter_var($in['all'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $ids = null;
        if (!$all) {
            $raw = $in['site_ids'] ?? null;
            if (!is_array($raw) || !$raw) { Validator::fail('site_ids', 'choose at least one site, or all sites'); }
            $ids = array_values(array_filter(array_map('intval', $raw), static fn (int $i): bool => $i > 0));
            if (!$ids) { Validator::fail('site_ids', 'choose at least one site, or all sites'); }
        }
        try { $uid = PHP_SAPI === 'cli' ? null : ((int)(Auth::user()['id'] ?? 0) ?: null); } catch (\Throwable) { $uid = null; }
        $acct = isset($in['account_id']) && $in['account_id'] !== '' && $in['account_id'] !== null ? (int)$in['account_id'] : null;
        $r = SiteBulk::run((string)$action, $ids, $uid, $acct);
        Audit::log('sites_bulk', null, '', $r['label'] . ': ' . $r['queued'] . ' queued, ' . count($r['skipped']) . ' skipped' . ($all ? ' (all sites)' : ''));
        $n = $r['queued']; $s = count($r['skipped']);
        Response::success(($n === 0 ? 'Nothing was queued' : $n . ' queued') . ($s ? ', ' . $s . ' skipped' : '') . '.', $r, 202);
    }
}
