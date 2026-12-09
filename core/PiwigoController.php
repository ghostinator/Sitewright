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
        $id = $this->site($params);
        Response::success('Piwigo', Piwigo::status($id) + ['plugin' => PiwigoPlugin::status($id)]);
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

    /** How often the gallery's photo list refreshes on its own (0 = only when asked). */
    public function scanTimer(array $params): never
    {
        $id = $this->site($params); $in = Request::json();
        try { Piwigo::setScanHours($id, (int)($in['hours'] ?? -1)); } catch (JobFailedException $e) { Response::error($e->getMessage(), $e->httpStatus >= 400 && $e->httpStatus < 600 ? $e->httpStatus : 502); }
        Audit::log('piwigo_scan_timer', null, '', 'site #' . $id . ', every ' . (int)$in['hours'] . ' hours');
        Response::success('Saved.', ['hours' => Piwigo::scanHours($id)]);
    }

    public function photos(array $params): never
    {
        $id = $this->site($params);
        $issue = (string)Request::query('issue', 'any');
        $album = Request::queryInt('album', 0, 0, PHP_INT_MAX);
        Response::success('Photos', ['albums' => PiwigoSuggest::albums($id), 'album' => $album, 'scan_hours' => Piwigo::scanHours($id), 'scan_choices' => Piwigo::SCAN_CHOICES, 'summary' => Piwigo::photoSummary($id), 'matched' => Piwigo::photosMatched($id, $issue, $album, (string)Request::query('q', '')), 'items' => Piwigo::photos($id, $issue, Request::queryInt('limit', 50, 1, 200), Request::queryInt('offset', 0, 0, 1000000), $album, (string)Request::query('q', ''), (string)Request::query('sort', ''), (string)Request::query('dir', 'asc'))]);
    }

    public function suggest(array $params): never
    {
        $id = $this->site($params);
        if (!Piwigo::status($id)['connected']) { Response::error('This site has no Piwigo key yet', 409); }
        if (!Azure::configured()) { Response::error('Azure is not set up. Settings, Integrations: endpoint, deployment name and key.', 409); }
        $in = Request::json(); $ids = is_array($in['photo_ids'] ?? null) ? $in['photo_ids'] : [];
        Response::success('Writing suggestions', ['job_id' => PiwigoSuggest::queueUnlessOpen($id, self::uid(), $ids, max(0, (int)($in['album_id'] ?? 0)))], 202);
    }

    public function suggestions(array $params): never
    {
        $id = $this->site($params);
        Response::success('Suggestions', PiwigoSuggest::view($id, (string)Request::query('state', 'pending'), Request::queryInt('limit', 25, 1, 100), Request::queryInt('offset', 0, 0, 1000000), Request::queryInt('album', 0, 0, PHP_INT_MAX), (string)Request::query('q', ''), (string)Request::query('sort', ''), (string)Request::query('dir', 'asc')));
    }

    /** Writes the chosen suggestions to the gallery (the only call here that changes it). */
    public function apply(array $params): never
    {
        $id = $this->site($params); $in = Request::json();
        $ids = is_array($in['ids'] ?? null) ? $in['ids'] : [];
        try { $r = PiwigoSuggest::apply($id, $ids); } catch (JobFailedException $e) { Response::error($e->getMessage(), $e->httpStatus >= 400 && $e->httpStatus < 600 ? $e->httpStatus : 502); }
        Audit::log('piwigo_suggestions_applied', null, '', 'site #' . $id . ', ' . count(array_filter($r, static fn (array $x): bool => $x['ok'])) . ' photos');
        Response::success('Applied', ['results' => $r]);
    }

    /** Approve waiting suggestions (the chosen ones, or all) to be written on a schedule, a few per run. */
    public function approve(array $params): never
    {
        $id = $this->site($params); $in = Request::json();
        $n = PiwigoSuggest::approve($id, ($in['all'] ?? false) === true ? [] : (is_array($in['ids'] ?? null) ? $in['ids'] : [0]));
        Audit::log('piwigo_suggestions_approved', null, '', 'site #' . $id . ', ' . $n . ' photos');
        Response::success($n . ' approved. They are written to the gallery in batches.', ['approved' => $n]);
    }

    public function unapprove(array $params): never
    {
        $id = $this->site($params); $n = PiwigoSuggest::unapprove($id);
        Audit::log('piwigo_suggestions_unapproved', null, '', 'site #' . $id . ', ' . $n . ' photos');
        Response::success($n . ' back to waiting.', ['unapproved' => $n]);
    }

    /** How the model is asked to write for this gallery, and where the photos were taken. */
    public function suggestStyle(array $params): never
    {
        $id = $this->site($params); $in = Request::json();
        $album = max(0, (int)($in['album_id'] ?? 0));
        try { PiwigoSuggest::saveStyle($id, $album, (string)($in['style'] ?? ''), (string)($in['location'] ?? '')); } catch (JobFailedException $e) { Response::error($e->getMessage(), $e->httpStatus >= 400 && $e->httpStatus < 600 ? $e->httpStatus : 502); }
        Audit::log('piwigo_suggest_style', null, '', 'site #' . $id . ', ' . ($album > 0 ? 'album ' . $album : 'gallery default'));
        Response::success('Saved. New suggestions use it; ones already written are not changed.', ['album' => $album]);
    }

    public function saveTemplate(array $params): never
    {
        $id = $this->site($params); $in = Request::json();
        try { PiwigoSuggest::saveTemplate((string)($in['name'] ?? ''), (string)($in['text'] ?? '')); } catch (JobFailedException $e) { Response::error($e->getMessage(), $e->httpStatus >= 400 && $e->httpStatus < 600 ? $e->httpStatus : 502); }
        Audit::log('piwigo_template_saved', null, '', 'site #' . $id . ', ' . mb_substr((string)($in['name'] ?? ''), 0, 80));
        Response::success('Template saved.');
    }

    public function deleteTemplate(array $params): never
    {
        $id = $this->site($params); PiwigoSuggest::deleteTemplate((int)($params['tid'] ?? 0));
        Audit::log('piwigo_template_deleted', null, '', 'site #' . $id . ', template ' . (int)($params['tid'] ?? 0));
        Response::success('Template deleted.');
    }

    /** The model's reading of where an album's photos were taken, from its name; only offered to the person to check, never saved by itself. */
    public function suggestLocation(array $params): never
    {
        $id = $this->site($params); $in = Request::json();
        try { Response::success('Location', PiwigoSuggest::lookupLocation($id, max(0, (int)($in['album_id'] ?? 0)))); } catch (JobFailedException $e) { Response::error($e->getMessage(), $e->httpStatus >= 400 && $e->httpStatus < 600 ? $e->httpStatus : 502); }
    }

    /** Remove suggestions that were not applied (of one state, for an album or all), so they can be written again. */
    public function clearSuggestions(array $params): never
    {
        $id = $this->site($params); $in = Request::json();
        try { $n = PiwigoSuggest::clear($id, (string)($in['state'] ?? ''), max(0, (int)($in['album_id'] ?? 0))); } catch (JobFailedException $e) { Response::error($e->getMessage(), $e->httpStatus >= 400 && $e->httpStatus < 600 ? $e->httpStatus : 502); }
        Audit::log('piwigo_suggestions_cleared', null, '', 'site #' . $id . ', ' . $n . ' ' . (string)($in['state'] ?? ''));
        Response::success($n . ' cleared.', ['cleared' => $n]);
    }

    /** Undo applied suggestions (up to 25 a call). */
    public function undoAllSuggestions(array $params): never
    {
        $id = $this->site($params); $in = Request::json();
        $r = PiwigoSuggest::undoAll($id, max(0, (int)($in['album_id'] ?? 0)));
        Audit::log('piwigo_suggestions_undone_all', null, '', 'site #' . $id . ', ' . $r['undone'] . ' photos');
        Response::success($r['undone'] . ' put back' . ($r['failed'] ? ', ' . $r['failed'] . ' could not be' : '') . ($r['left'] ? '; ' . $r['left'] . ' more: press again.' : '.'), $r);
    }

    public function dismiss(array $params): never
    {
        $id = $this->site($params); $in = Request::json();
        Response::success('Skipped', ['dismissed' => PiwigoSuggest::dismiss($id, is_array($in['ids'] ?? null) ? $in['ids'] : [])]);
    }

    public function editSuggestion(array $params): never
    {
        $id = $this->site($params); $in = Request::json();
        if (!PiwigoSuggest::edit($id, (int)($in['id'] ?? 0), (string)($in['title'] ?? ''), (string)($in['description'] ?? ''), (string)($in['tags'] ?? ''))) { Validator::fail('title', 'write a title, a description or a tag'); }
        Response::success('Saved');
    }

    public function undo(array $params): never
    {
        $id = $this->site($params); $in = Request::json();
        try { PiwigoSuggest::undo($id, (int)($in['id'] ?? 0)); } catch (JobRetryException $e) { Response::error('The gallery could not be reached just now: ' . $e->getMessage(), 502); } catch (JobFailedException $e) { Response::error($e->getMessage(), $e->httpStatus >= 400 && $e->httpStatus < 600 ? $e->httpStatus : 502); }
        Audit::log('piwigo_suggestion_undone', null, '', 'site #' . $id);
        Response::success('Put back');
    }

    public function disconnect(array $params): never
    {
        $id = $this->site($params);
        Piwigo::disconnect($id);
        Audit::log('piwigo_disconnected', null, '', 'site #' . $id);
        Response::success('Disconnected. The stored key and what was read are deleted.');
    }

    /** Pair with the Sitewright plugin installed in the gallery (the secret is accepted once and never returned). */
    public function pluginPair(array $params): never
    {
        $id = $this->site($params); $in = Request::json();
        PiwigoPlugin::pair($id, (string)($in['secret'] ?? ''));
        Audit::log('piwigo_plugin_paired', null, '', 'site #' . $id);
        Response::success('Saved. Asking the plugin now.', ['job_id' => PiwigoPlugin::queueUnlessOpen($id, self::uid())], 202);
    }

    public function pluginCheck(array $params): never
    {
        $id = $this->site($params);
        if (!PiwigoPlugin::status($id)['paired']) { Response::error('This site is not paired with the Sitewright plugin yet', 409); }
        Response::success('Asking the plugin', ['job_id' => PiwigoPlugin::queueUnlessOpen($id, self::uid())], 202);
    }

    public function pluginUnpair(array $params): never
    {
        $id = $this->site($params);
        PiwigoPlugin::unpair($id);
        Audit::log('piwigo_plugin_unpaired', null, '', 'site #' . $id);
        Response::success('Unpaired. The stored secret is deleted.');
    }
}
