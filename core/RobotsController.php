<?php
declare(strict_types=1);

namespace Sitewright\Core;

/** The robots.txt manager (administrators only): the choices, the generated text next to the site's live file, and applying it where Sitewright can. */
final class RobotsController
{
    private function site(array $params): int
    {
        $id = Validator::id($params['id'] ?? null);
        $db = Database::getInstance();
        if (!$db->fetchOne('SELECT 1 x FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $id])) { Response::notFound('Site not found'); }
        return $id;
    }

    public function show(array $params): never { Response::success('robots.txt', RobotsManager::view($this->site($params))); }

    public function save(array $params): never
    {
        $id = $this->site($params); RobotsManager::saveOptions($id, Request::json());
        Audit::log('robots_options', null, '', 'site #' . $id);
        Response::success('Saved', RobotsManager::view($id));
    }

    public function read(array $params): never
    {
        $id = $this->site($params);
        try { RobotsManager::readLive($id); } catch (JobFailedException $e) { Response::error($e->getMessage(), $e->httpStatus >= 400 && $e->httpStatus < 600 ? $e->httpStatus : 502); }
        Response::success('Read', RobotsManager::view($id));
    }

    public function apply(array $params): never
    {
        $id = $this->site($params); $in = Request::json();
        try { $r = RobotsManager::apply($id, (string)($in['method'] ?? ''), ($in['confirm'] ?? false) === true, Auth::user() ?? []); }
        catch (JobFailedException $e) { Response::error($e->getMessage(), $e->httpStatus >= 400 && $e->httpStatus < 600 ? $e->httpStatus : 502); }
        Response::success($r['message'], RobotsManager::view($id));
    }

    public function revert(array $params): never
    {
        $id = $this->site($params);
        try { $r = RobotsManager::revert($id, Auth::user() ?? []); }
        catch (JobFailedException $e) { Response::error($e->getMessage(), $e->httpStatus >= 400 && $e->httpStatus < 600 ? $e->httpStatus : 502); }
        Response::success($r['message'], RobotsManager::view($id));
    }
}
