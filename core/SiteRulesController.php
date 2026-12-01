<?php
declare(strict_types=1);

namespace Sitewright\Core;

/** A site's page rules (administrators only): what its audits leave out, and what search engines are asked not to index. */
final class SiteRulesController
{
    private function site(array $params): int
    {
        $id = Validator::id($params['id'] ?? null);
        $db = Database::getInstance();
        if (!$db->fetchOne('SELECT 1 x FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $id])) { Response::notFound('Site not found'); }
        return $id;
    }

    public function show(array $params): never
    {
        $id = $this->site($params); $r = SiteRules::get($id); $pl = PiwigoPlugin::status($id);
        Response::success('Page rules', $r + ['global' => array_values(array_filter((array)Config::get('crawl.exclude_patterns'), 'is_string')),
            'plugin' => ['paired' => $pl['paired'], 'noindex' => ($pl['features']['noindex'] ?? false) === true, 'version' => $pl['version']]]);
    }

    public function save(array $params): never
    {
        $id = $this->site($params); $in = Request::json();
        $r = SiteRules::save($id, (string)($in['audit'] ?? ''), (string)($in['noindex'] ?? ''));
        Audit::log('site_page_rules', null, '', 'site #' . $id . ', ' . $r['audit'] . ' left out of audits, ' . $r['noindex'] . ' not indexed');
        Response::success('Saved. ' . ($r['rejected'] ? 'Not accepted: ' . implode(', ', array_slice($r['rejected'], 0, 5)) . '. ' : '') . 'New audits use it.', $r);
    }
}
