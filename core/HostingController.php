<?php
declare(strict_types=1);

namespace Sitewright\Core;

/** Hosting accounts (administrators only): list, add or edit, test, delete, tie a site, and what a site's host says. The token is never in an answer. */
final class HostingController
{
    private function user(): array { return Auth::user() ?? []; }

    public function index(array $params): never { Response::success('Hosting', ['accounts' => HostingAccounts::list()]); }

    public function save(array $params): never
    {
        $in = Request::json(); $id = isset($in['id']) && $in['id'] !== '' ? Validator::id($in['id']) : null;
        $r = HostingAccounts::save($in, $id, $this->user()); Response::success($id === null ? 'Account added' : 'Account saved', $r);
    }

    public function test(array $params): never { Response::success('Tested', HostingStatus::test(Validator::id($params['id'] ?? null))); }

    public function delete(array $params): never { HostingAccounts::delete(Validator::id($params['id'] ?? null), $this->user()); Response::success('Account deleted', []); }

    public function link(array $params): never
    {
        $in = Request::json(); $acc = isset($in['account_id']) && $in['account_id'] !== null && $in['account_id'] !== '' ? Validator::id($in['account_id']) : null;
        HostingAccounts::link(Validator::id($params['id'] ?? null), $acc, $this->user()); Response::success($acc === null ? 'Untied' : 'Tied', []);
    }

    public function find(array $params): never
    {
        $in = Request::json(); $apply = ($in['apply'] ?? false) === true;
        $r = HostingStatus::find(Validator::id($params['id'] ?? null), $apply, $this->user()); Response::success($apply ? ($r['tied'] . ' site' . ($r['tied'] === 1 ? '' : 's') . ' tied') : 'Sites found', $r);
    }

    public function status(array $params): never { Response::success('Hosting', HostingStatus::forSite(Validator::id($params['id'] ?? null))); }
}
