<?php
declare(strict_types=1);

namespace Sitewright\Core;

/** Connect a site to its Discourse forum (administrators only). The key is accepted once and never returned. */
final class DiscourseController
{
    private function site(array $params): int
    {
        $id = Validator::id($params['id'] ?? null);
        $db = Database::getInstance();
        if (!$db->fetchOne('SELECT 1 x FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $id])) { Response::notFound('Site not found'); }
        return $id;
    }

    private static function uid(): ?int
    {
        try { return (int)(Auth::user()['id'] ?? 0) ?: null; } catch (\Throwable) { return null; }
    }

    public function show(array $params): never
    {
        Response::success('Discourse', Discourse::status($this->site($params)));
    }

    public function connect(array $params): never
    {
        $id = $this->site($params);
        $in = Request::json();
        Discourse::connect($id, (string)($in['api_user'] ?? ''), (string)($in['api_key'] ?? ''));
        Audit::log('discourse_connected', null, '', 'site #' . $id);
        Response::success('Saved. Reading the forum now.', ['job_id' => Discourse::queueUnlessOpen($id, self::uid())], 202);
    }

    public function check(array $params): never
    {
        $id = $this->site($params);
        if (!Discourse::status($id)['connected']) { Response::error('This site has no Discourse key yet', 409); }
        Response::success('Reading the forum', ['job_id' => Discourse::queueUnlessOpen($id, self::uid())], 202);
    }

    public function disconnect(array $params): never
    {
        $id = $this->site($params);
        Discourse::disconnect($id);
        Audit::log('discourse_disconnected', null, '', 'site #' . $id);
        Response::success('Disconnected. The stored key and what was read are deleted.');
    }
}
