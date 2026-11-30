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

    public function apply(array $params): never
    {
        $id = $this->site($params); $in = Request::json();
        Response::success('Applied', CloudflareFixes::apply($id, (string)($in['fix'] ?? ''), ($in['confirm'] ?? false) === true, Auth::user() ?? []));
    }

    public function undo(array $params): never
    {
        $id = $this->site($params); $in = Request::json();
        Response::success('Undone', CloudflareFixes::undo($id, (int)($in['change_id'] ?? 0), Auth::user() ?? []));
    }
}
