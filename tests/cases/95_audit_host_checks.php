<?php
use Sitewright\Core\{AuditChecks, SiteAudit, Remedies};

// Site audit findings drawn from what Sitewright last read from the host and Cloudflare (no call to either).
$now = strtotime('2026-12-10 00:00:00 UTC'); $at = '2026-12-09 00:00:00'; $old = '2026-08-01 00:00:00';
$f = fn (string $k, array $d, string $t = '2026-12-09 00:00:00') => [$k => ['data' => $d, 'read_at' => $t]];
$codes = fn (array $facts) => array_column(AuditChecks::hostFindings($facts, $now), 0);

test('a healthy host raises nothing, and nothing read means nothing to say', function () use ($f, $codes) {
    eq($codes([]), []);
    eq($codes($f('usage', ['disk' => ['percent' => 40]]) + $f('errors', ['found' => true, 'levels' => ['Warning' => 9]]) + $f('account', ['backups' => ['full' => 0, 'folders' => [['newest_days' => 3]]]]) + $f('logs', ['probe_answered' => []])), []);
});
test('fatal PHP errors, an answered probe, an old backup, a full disk and a weak Cloudflare mode each raise their finding', function () use ($f, $codes) {
    eq($codes($f('errors', ['found' => true, 'levels' => ['Fatal error' => 2, 'Parse error' => 1], 'last' => '2026-12-08 10:00:00'])), ['host_php_fatal']);
    eq($codes($f('logs', ['probe_answered' => [['path' => '/.env', 'count' => 1]]])), ['host_probe_open']);
    eq($codes($f('account', ['backups' => ['full' => 0, 'folders' => [['newest_days' => 69]]]])), ['host_backup_old']); eq($codes($f('account', ['backups' => ['full' => 0, 'folders' => []]])), ['host_backup_old']); eq($codes($f('account', ['backups' => ['full' => 2, 'folders' => []]])), []);
    eq($codes($f('usage', ['disk' => ['percent' => 90]])), ['host_disk_full']);
    eq($codes($f('ssl', ['cloudflare' => ['mode' => 'flexible', 'proxied' => true]])), ['cf_ssl_weak']);
    eq($codes($f('ssl', ['cloudflare' => ['mode' => 'full', 'proxied' => true], 'has_cert' => true, 'self_signed' => false, 'days_left' => 60])), ['cf_ssl_not_strict']);
    eq($codes($f('ssl', ['cloudflare' => ['mode' => 'full', 'proxied' => true], 'has_cert' => true, 'self_signed' => false, 'days_left' => 5])), []);
});
test('facts older than 90 days are ignored, and every host code has a title, advice, a phase and steps', function () use ($f, $codes) {
    eq($codes($f('usage', ['disk' => ['percent' => 99]], '2026-08-01 00:00:00')), []);
    foreach (['host_php_fatal', 'host_probe_open', 'host_backup_old', 'host_disk_full', 'cf_ssl_weak', 'cf_ssl_not_strict'] as $c) { ok(isset(SiteAudit::CATALOG[$c]), "$c type"); ok(in_array($c, SiteAudit::PHASE_CODES['host'], true), "$c phase"); ok(!empty(Remedies::CATALOG[$c]['steps']['generic']), "$c steps"); }
});
