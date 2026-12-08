<?php
declare(strict_types=1);

/**
 * Background worker: runs queued jobs (crawls, image batches, e-mail, alerts) and hourly housekeeping.
 *   php bin/worker.php                run until stopped (systemd: Restart=always)
 *   php bin/worker.php --once         drain the queue, then exit (cron / tests)
 *   php bin/worker.php --max-jobs=N   exit after N jobs (lets systemd recycle the process)
 *   php bin/worker.php --no-schedule  only run jobs: an EXTRA worker (the first one does the scheduling and clean-up)
 * Run it as the same user and under the same egress firewall as the web server: crawls fetch third-party sites.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/core/autoload.php';

use Sitewright\Core\{Jobs, Logger};

$opt = getopt('', ['once', 'no-schedule', 'max-jobs::', 'sleep::']);
$noSchedule = isset($opt['no-schedule']);   // extra workers only run jobs; one worker does the once-a-minute scheduling and the hourly clean-up
$once = isset($opt['once']); $max = (int)($opt['max-jobs'] ?? 0); $sleep = max(1, (int)($opt['sleep'] ?? 2));
$stop = false;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    foreach ([SIGTERM, SIGINT] as $sig) { pcntl_signal($sig, static function () use (&$stop): void { $stop = true; }); }
}
Logger::info('worker_start', ['once' => $once]);
$done = 0; $lastMaint = 0; $lastSched = 0;
while (!$stop) {
    try {
        Jobs::heartbeat();
        if (!$once && !$noSchedule && time() - $lastSched >= 60) { $lastSched = time(); \Sitewright\Core\SiteSync::scheduleDue(); \Sitewright\Core\PiwigoSuggest::scheduleDue(); \Sitewright\Core\DiscourseReports::scheduleDue(); \Sitewright\Core\SiteProfile::scheduleDue(); \Sitewright\Core\SiteExpiry::scheduleDue(); \Sitewright\Core\CloudflareSnapshot::scheduleDue(); \Sitewright\Core\Gsc::scheduleDue(); \Sitewright\Core\Watchlist::scheduleDue(); \Sitewright\Core\SiteAudit::scheduleDue(); \Sitewright\Core\Alerts::flushDue(); \Sitewright\Core\SshHost::refreshDue();
    \Sitewright\Core\SshHost::scanDue(); \Sitewright\Core\DashboardHealth::alertDue(); \Sitewright\Core\WeeklySummary::sendDue(); \Sitewright\Core\Certificates::scheduleDue(); \Sitewright\Core\Certificates::checkTargets(); \Sitewright\Core\Certificates::pushDue(); \Sitewright\Core\HostingCerts::retryDue(); \Sitewright\Core\HostingRaw::purge(); \Sitewright\Core\Discourse::scheduleDue(); \Sitewright\Core\Piwigo::scheduleDue(); \Sitewright\Core\PiwigoPlugin::scheduleDue(); \Sitewright\Core\DiscoursePlugin::scheduleDue(); \Sitewright\Core\Traffic::scheduleDue(); \Sitewright\Core\Clarity::scheduleDue(); \Sitewright\Core\GoogleAnalytics::scheduleDue(); }
        if (!$once && !$noSchedule && time() - $lastMaint > 3600) { $lastMaint = time(); Logger::info('maintenance', Jobs::maintenance()); }
        if (Jobs::runNext()) {
            $done++;
            if ($max > 0 && $done >= $max) { break; }
            continue;
        }
    } catch (\Throwable $e) {
        $lost = \Sitewright\Core\Database::reconnectIfLost($e);   // a dead connection would otherwise fail every loop until the process is restarted
        Logger::error('worker_error', ['exception' => get_class($e), 'error' => $e->getMessage(), 'reconnecting' => $lost]);
        if ($once) { exit(1); }
    }
    if ($once) { break; }
    sleep($sleep);
}
Logger::info('worker_stop', ['jobs' => $done]);
