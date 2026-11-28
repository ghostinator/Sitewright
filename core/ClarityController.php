<?php
declare(strict_types=1);

namespace Sitewright\Core;

/** Connect a site to its Microsoft Clarity project (administrators only for changes; everyone signed in reads). The token is accepted once and never returned. */
final class ClarityController
{
    private function site(array $params): int
    {
        $id = Validator::id($params['id'] ?? null); $db = Database::getInstance();
        if (!$db->fetchOne('SELECT 1 x FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $id])) { Response::notFound('Site not found'); }
        return $id;
    }

    private static function uid(): ?int { try { return (int)(Auth::user()['id'] ?? 0) ?: null; } catch (\Throwable) { return null; } }

    public function show(array $params): never { Response::success('Clarity', Clarity::view($this->site($params))); }

    public function connect(array $params): never
    {
        $id = $this->site($params);
        Clarity::connect($id, (string)(Request::json()['token'] ?? ''));
        Audit::log('clarity_connected', null, '', 'site #' . $id);
        Response::success('Saved. Reading Clarity now (three requests).', ['job_id' => Clarity::queueUnlessOpen($id, self::uid(), true)], 202);
    }

    /** A manual read spends 3 of the project's 10 daily requests, and only for what is not kept yet today. */
    public function pull(array $params): never
    {
        $id = $this->site($params);
        if (!Clarity::view($id)['connected']) { Response::error('This site has no Clarity token yet', 409); }
        Response::success('Reading Clarity', ['job_id' => Clarity::queueUnlessOpen($id, self::uid(), false)], 202);
    }

    public function disconnect(array $params): never
    {
        $id = $this->site($params); Clarity::disconnect($id);
        Audit::log('clarity_disconnected', null, '', 'site #' . $id);
        Response::success('Disconnected. The stored token and what was read are deleted.');
    }
}
