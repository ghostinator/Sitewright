<?php
declare(strict_types=1);

namespace Sitewright\Core;

/** The "All sites" table of a page: readable by every signed-in role (it only counts what each role can already see per site). */
final class SiteSummaryController
{
    public function show(array $params): never
    {
        $page = (string)Request::query('page', '');
        $r = SiteSummary::forPage($page);
        if ($r === null) { Response::notFound('There is no all-sites summary for that page'); }
        Response::success('Summary', $r);
    }
}
