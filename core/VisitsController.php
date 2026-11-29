<?php
declare(strict_types=1);

namespace Sitewright\Core;

/** Page views counted on a site by its WordPress plugin. Everyone signed in sees the numbers; they are read from the site by the normal sync. */
final class VisitsController
{
    public function show(array $params): never
    {
        $site = Request::queryInt('site_id', 0, 1, PHP_INT_MAX);
        Response::success('Visit counts', Visits::view($site));
    }
}
