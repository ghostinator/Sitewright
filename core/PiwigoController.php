<?php
declare(strict_types=1);

namespace Sitewright\Core;

/** Connect a site to its Piwigo gallery (administrators only). The key is accepted once and never returned. */
final class PiwigoController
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
        Response::success('Piwigo', Piwigo::status($this->site($params)));
    }

    public function connect(array $params): never
    {
        $id = $this->site($params);
        $in = Request::json();
        $key = isset($in['key_id']) || isset($in['secret']) ? trim((string)($in['key_id'] ?? '')) . ':' . trim((string)($in['secret'] ?? '')) : (string)($in['api_key'] ?? '');   // Piwigo shows the ID and the secret apart; the header wants them joined with a colon
        Piwigo::connect($id, $key);
        Audit::log('piwigo_connected', null, '', 'site #' . $id);
        Response::success('Saved. Reading the gallery now.', ['job_id' => Piwigo::queueUnlessOpen($id, self::uid())], 202);
    }

    public function check(array $params): never
    {
        $id = $this->site($params);
        if (!Piwigo::status($id)['connected']) { Response::error('This site has no Piwigo key yet', 409); }
        Response::success('Reading the gallery', ['job_id' => Piwigo::queueUnlessOpen($id, self::uid())], 202);
    }

    public function scan(array $params): never
    {
        $id = $this->site($params);
        if (!Piwigo::status($id)['connected']) { Response::error('This site has no Piwigo key yet', 409); }
        Response::success('Reading the photos', ['job_id' => Piwigo::queueScanUnlessOpen($id, self::uid())], 202);
    }

    public function photos(array $params): never
    {
        $id = $this->site($params);
        $issue = (string)Request::query('issue', 'any');
        Response::success('Photos', ['summary' => Piwigo::photoSummary($id), 'items' => Piwigo::photos($id, $issue, Request::queryInt('limit', 50, 1, 200), Request::queryInt('offset', 0, 0, 1000000))]);
    }

    public function disconnect(array $params): never
    {
        $id = $this->site($params);
        Piwigo::disconnect($id);
        Audit::log('piwigo_disconnected', null, '', 'site #' . $id);
        Response::success('Disconnected. The stored key and what was read are deleted.');
    }
}
