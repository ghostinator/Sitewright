<?php
declare(strict_types=1);

namespace Sitewright\Core;

/** Traffic: everyone signed in reads the numbers; administrators connect accounts and link sites. */
final class TrafficController
{
    public function show(array $params): never
    {
        $site = Request::queryInt('site_id', 0, 0, PHP_INT_MAX);
        if ($site > 0) {
            $db = Database::getInstance();
            if (!$db->fetchOne('SELECT 1 x FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $site])) { Response::notFound('Site not found'); }
            Response::success('Traffic', Traffic::siteView($site, Request::queryInt('days', 28, 7, 365)));
        }
        Response::success('Traffic', ['sites' => Traffic::overview(), 'has_sources' => Traffic::sources() !== []]);
    }

    /** Accounts, their zones (read live; one that cannot be read says why), and which site is linked to which zone. */
    public function sources(array $params): never
    {
        $out = [];
        foreach (Traffic::sources() as $s) {
            $s['zones'] = []; $s['zones_error'] = null;
            try { $s['zones'] = Traffic::zones($s['id']); } catch (TrafficException $e) { $s['zones_error'] = $e->getMessage(); }
            $out[] = $s;
        }
        Response::success('Traffic accounts', ['sources' => $out, 'links' => Traffic::links()]);
    }

    public function add(array $params): never
    {
        $in = Request::json();
        try { $id = Traffic::addCloudflare((string)($in['name'] ?? ''), (string)($in['token'] ?? '')); } catch (TrafficException $e) { Response::error($e->getMessage(), 400); }
        $n = 0; foreach (Traffic::links() as $l) { if ((int)$l['source_id'] === $id) { $n++; Traffic::queueUnlessOpen((int)$l['site_id'], $id, self::uid()); } }
        Response::success('Connected. ' . $n . ' site' . ($n === 1 ? '' : 's') . ' matched a zone and are being read now.', ['id' => $id, 'linked' => $n], 201);
    }

    public function test(array $params): never { Response::success('Tested', Traffic::test(Validator::id($params['id'] ?? null))); }

    public function remove(array $params): never { Traffic::removeSource(Validator::id($params['id'] ?? null)); Response::success('Removed. The numbers already kept stay.'); }

    public function link(array $params): never
    {
        $in = Request::json(); $site = Validator::siteId($in, 'site_id'); $src = (int)($in['source_id'] ?? 0); $zone = trim((string)($in['zone_id'] ?? ''));
        if ($site <= 0 || $src <= 0) { Validator::fail('site_id', 'choose a site and an account'); }
        if ($zone !== '' && preg_match('/^[0-9a-f]{32}$/', $zone) !== 1) { Validator::fail('zone_id', 'is not a Cloudflare zone id'); }
        try { Traffic::link($site, $src, $zone); } catch (TrafficException $e) { Response::error($e->getMessage(), 400); }
        $job = $zone !== '' ? Traffic::queueUnlessOpen($site, $src, self::uid()) : 0;
        Response::success($zone !== '' ? 'Linked. Reading its traffic now.' : 'Link removed', ['job_id' => $job ?: null]);
    }

    /** Read now: one site, or every linked site. */
    public function sync(array $params): never
    {
        $in = Request::json(); $only = (int)($in['site_id'] ?? 0); $n = 0;
        foreach (Traffic::links() as $l) { if ($only > 0 && (int)$l['site_id'] !== $only) { continue; } if (Traffic::queueUnlessOpen((int)$l['site_id'], (int)$l['source_id'], self::uid()) > 0) { $n++; } }
        Response::success($n . ' read' . ($n === 1 ? '' : 's') . ' queued', ['queued' => $n], 202);
    }

    private static function uid(): ?int { try { return (int)(Auth::user()['id'] ?? 0) ?: null; } catch (\Throwable) { return null; } }
}
