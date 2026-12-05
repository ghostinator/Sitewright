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
        $id = $this->site($params); Response::success('Discourse', Discourse::status($id) + ['plugin' => DiscoursePlugin::status($id)]);
    }

    public function pluginPair(array $params): never
    {
        $id = $this->site($params); $secret = DiscoursePlugin::pair($id);
        Audit::log('discourse_plugin_paired', null, '', 'site #' . $id);
        Response::success('Made. Paste the secret into the forum now: it is not shown again.', ['secret' => $secret], 201);
    }

    public function pluginCheck(array $params): never
    {
        $id = $this->site($params);
        if (!DiscoursePlugin::status($id)['paired']) { Response::error('Press Connect first', 409); }
        Response::success('Asking the plugin', ['job_id' => DiscoursePlugin::queueUnlessOpen($id, self::uid())], 202);
    }

    public function pluginUnpair(array $params): never
    {
        $id = $this->site($params);
        DiscoursePlugin::unpair($id);
        Audit::log('discourse_plugin_unpaired', null, '', 'site #' . $id);
        Response::success('Disconnected. The stored secret is deleted.');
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

    // ------------------------------------------------------------------ SEO tools (the admin API, changes logged and undoable)

    /** Runs a call that talks to the forum and answers with its sentence when the forum refuses. */
    private function forum(callable $f, string $title = 'Done'): never
    {
        try { Response::success($title, $f()); }
        catch (JobFailedException $e) { Response::error($e->getMessage(), $e->httpStatus >= 400 && $e->httpStatus < 600 ? $e->httpStatus : 502); }
        catch (JobRetryException $e) { Response::error('The forum could not be reached just now: ' . $e->getMessage(), 502); }
    }

    private static function who(): array { try { return Auth::user() ?? []; } catch (\Throwable) { return []; } }

    public function seoSettings(array $params): never { $id = $this->site($params); $this->forum(static fn () => ['settings' => DiscourseSeo::settings($id)], 'Settings'); }

    public function seoSet(array $params): never
    {
        $id = $this->site($params); $in = Request::json();
        $this->forum(static fn () => DiscourseSeo::setSetting($id, (string)($in['name'] ?? ''), (string)($in['value'] ?? ''), self::who()), 'Saved');
    }

    public function robots(array $params): never { $id = $this->site($params); $this->forum(static fn () => DiscourseSeo::robots($id), 'robots.txt'); }

    public function robotsSave(array $params): never
    {
        $id = $this->site($params); $in = Request::json();
        $this->forum(static fn () => DiscourseSeo::saveRobots($id, (string)($in['text'] ?? ''), ($in['confirm'] ?? false) === true, self::who()), 'Saved');
    }

    public function robotsReset(array $params): never { $id = $this->site($params); $this->forum(static fn () => DiscourseSeo::resetRobots($id, self::who()), 'Reset'); }

    public function permalinks(array $params): never { $id = $this->site($params); $this->forum(static fn () => ['permalinks' => DiscourseSeo::permalinks($id), 'types' => DiscourseSeo::PERMALINK_TYPES], 'Permalinks'); }

    public function permalinkAdd(array $params): never
    {
        $id = $this->site($params); $in = Request::json();
        $this->forum(static fn () => DiscourseSeo::addPermalink($id, (string)($in['url'] ?? ''), (string)($in['type'] ?? ''), (string)($in['value'] ?? ''), self::who()), 'Added');
    }

    public function permalinkRemove(array $params): never
    {
        $id = $this->site($params); $pid = Validator::id($params['pid'] ?? null);
        $this->forum(static fn () => DiscourseSeo::removePermalink($id, $pid, self::who()), 'Removed');
    }

    public function changes(array $params): never { Response::success('Changes', ['changes' => DiscourseSeo::changes($this->site($params))]); }

    public function undoChange(array $params): never
    {
        $id = $this->site($params); $cid = Validator::id($params['cid'] ?? null);
        $this->forum(static fn () => DiscourseSeo::undo($id, $cid, self::who()), 'Undone');
    }

    public function reports(array $params): never { Response::success('Reports', DiscourseReports::view($this->site($params))); }

    public function reportsRefresh(array $params): never
    {
        $id = $this->site($params);
        if (!Discourse::status($id)['connected']) { Response::error('Connect the forum first (an admin API key).', 409); }
        Response::success('Reading the forum\'s reports', ['job_id' => DiscourseReports::queueUnlessOpen($id, self::uid())], 202);
    }

    public function reportsTimer(array $params): never
    {
        $id = $this->site($params); $in = Request::json();
        $this->forum(static function () use ($id, $in): array { DiscourseReports::setHours($id, (int)($in['hours'] ?? -1)); return ['hours' => DiscourseReports::hours($id)]; }, 'Saved');
    }
}
