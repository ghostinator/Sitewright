<?php
declare(strict_types=1);

require dirname(__DIR__) . '/core/autoload.php';

use Sitewright\Core\{App, Auth, Config};

App::boot();
$h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

if (!Config::hostAllowed((string)($_SERVER['HTTP_HOST'] ?? ''))) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Invalid host. Set SW_ALLOWED_HOSTS / SW_BASE_URL.');
}
foreach (App::pageHeaders() as $k => $v) { header("$k: $v"); }

$views = [
    'dashboard' => 'Dashboard', 'seo-analysis' => 'SEO Analysis', 'competitor' => 'Competitor Analysis', 'watchlist' => 'Watchlist', 'site-audit' => 'Site Audit', 'opportunities' => 'Search Opportunities', 'analytics' => 'Analytics', 'traffic' => 'Traffic',
    'content-ai' => 'Content AI', 'local-seo' => 'Local SEO', 'image-seo' => 'Image SEO', 'robots' => 'Robots.txt', 'sitemaps' => 'Sitemaps', 'cloudflare' => 'Cloudflare',
    '404-monitor' => '404 Log', 'redirections' => 'Redirect Rules', 'account' => 'My Account', 'sites' => 'Sites', 'certificates' => 'Certificates', 'hosting' => 'Hosting', 'alerts' => 'Alerts', 'users' => 'Users', 'audit' => 'Audit Log', 'settings' => 'Settings',
];
$adminViews = ['sites', 'certificates', 'hosting', 'alerts', 'users', 'audit', 'settings', 'robots', 'cloudflare'];
$seoAdminViews = ['robots'];   // administrators only, but listed with the SEO tools
$slug = trim(App::relativePath(), '/');
$view = $slug === '' ? 'dashboard' : $slug;
$resetPage = $slug === 'reset';   // public: the page the password-reset e-mail links to
if (!$resetPage && !isset($views[$view])) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Not found');
}

try {
    $user = Auth::user();
    $csrf = Auth::csrfToken();
} catch (Throwable $e) {
    error_log('index.php: ' . $e->getMessage());
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Service temporarily unavailable');
}

if ($user && in_array($view, $adminViews, true) && $user['role'] !== 'admin') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Forbidden');
}
if ($user && $resetPage) { header('Location: ' . App::basePath() . '/'); exit; }
if ($user && Auth::needsMfaEnrolment() && $view !== 'account') { header('Location: ' . App::basePath() . '/account'); exit; }
$base = App::basePath();
// The six menu entries. Each page keeps its own address; a group only decides where the page sits in the menu and which tabs show beside it.
$menuGroups = [
    'overview' => ['Overview', ['dashboard']],
    'sites'    => ['Sites', ['sites', 'robots', 'sitemaps', '404-monitor', 'redirections', 'local-seo', 'image-seo']],
    'servers'  => ['Servers', ['hosting', 'cloudflare', 'certificates']],
    'search'   => ['Search & content', ['seo-analysis', 'competitor', 'site-audit', 'opportunities', 'analytics', 'traffic', 'watchlist', 'content-ai']],
    'alerts'   => ['Alerts', ['alerts']],
    'admin'    => ['Settings & admin', ['settings', 'users', 'audit', 'account']],
];
$canSee = static fn (string $v): bool => $user !== null && !(in_array($v, $adminViews, true) && $user['role'] !== 'admin') && !(Auth::needsMfaEnrolment() && $v !== 'account');
$menu = [];   // key => [label, [visible slugs]]
foreach ($menuGroups as $key => [$label, $slugs]) {
    $vis = array_values(array_filter($slugs, $canSee));
    if ($vis) { $menu[$key] = [$label, $vis]; }
}
$groupOf = [];
foreach ($menu as $key => [, $vis]) { foreach ($vis as $v) { $groupOf[$v] = $key; } }
$themes = ['volt' => 'Volt', 'paper' => 'Paper', 'slate' => 'Slate', 'mint' => 'Mint', 'ink' => 'Ink', 'rose' => 'Rose'];
$theme = (string)($_COOKIE['sw_theme'] ?? '');
if (!isset($themes[$theme])) { $theme = 'volt'; }   // only the six known names are ever printed
$config = ['basePath' => $base, 'csrfToken' => $csrf, 'view' => $resetPage ? 'reset' : $view, 'groups' => $groupOf, 'user' => $user ? ['username' => $user['username'], 'role' => $user['role']] : null, 'mfaRequired' => $user ? Auth::needsMfaEnrolment() : false];
$configJson = json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
?><!DOCTYPE html>
<html lang="en" data-theme="<?= $h($theme) ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Sitewright - <?= $h($user ? $views[$view] : ($resetPage ? 'Reset password' : 'Sign in')) ?></title>
    <link rel="icon" href="data:,">
    <link rel="stylesheet" href="<?= $h($base) ?>/assets/css/style.css?v=<?= (int)@filemtime(__DIR__ . '/assets/css/style.css') ?>">
    <script type="application/json" id="app-config"><?= $configJson ?></script>
</head>
<body>
<?php if (!$user && $resetPage): ?>
    <main class="login-wrap">
        <form id="reset-form" class="card login-card" autocomplete="off">
            <p class="brand">Sitewright</p>
            <h2>Choose a new password</h2>
            <div id="reset-error" class="alert alert-error hidden" role="alert"></div>
            <div id="reset-done" class="alert hidden" role="status"></div>
            <div class="form-group"><label for="reset-password">New password (at least 12 characters)</label><input id="reset-password" name="password" type="password" autocomplete="new-password" required minlength="12" maxlength="1024"></div>
            <button type="submit" class="btn btn-primary">Set password</button>
            <p><a href="<?= $h(App::basePath()) ?>/">Back to sign in</a></p>
        </form>
    </main>
<?php elseif (!$user): ?>
    <main class="login-wrap">
        <form id="login-form" class="card login-card" autocomplete="on">
            <p class="brand">Sitewright</p>
            <h2>Sign in</h2>
            <div id="login-error" class="alert alert-error hidden" role="alert"></div>
            <div class="form-group"><label for="login-username">Username</label><input id="login-username" name="username" type="text" autocomplete="username" required maxlength="60"></div>
            <div class="form-group"><label for="login-password">Password</label><input id="login-password" name="password" type="password" autocomplete="current-password" required></div>
            <div id="login-mfa" class="form-group hidden"><label for="login-code">Verification code</label><input id="login-code" name="code" type="text" inputmode="text" autocomplete="one-time-code" maxlength="32" placeholder="6-digit code or recovery code"><small>Open your authenticator app, or enter an unused recovery code.</small></div>
<?php if ((int)Config::get('session.remember_days') > 0): ?>
            <div class="form-group"><label class="check-row"><input type="checkbox" name="remember" id="login-remember"> Keep me signed in on this device for <?= (int)Config::get('session.remember_days') ?> days</label></div>
<?php endif; ?>
            <button type="submit" class="btn btn-primary">Sign in</button>
            <p><button type="button" class="btn btn-link" id="forgot-toggle">Forgot your password?</button></p>
        </form>
        <form id="forgot-form" class="card login-card hidden" autocomplete="on">
            <p class="brand">Sitewright</p>
            <h2>Reset your password</h2>
            <div id="forgot-msg" class="alert hidden" role="status"></div>
            <div class="form-group"><label for="forgot-email">E-mail address</label><input id="forgot-email" name="email" type="email" autocomplete="email" required maxlength="100"></div>
            <button type="submit" class="btn btn-primary">Send reset link</button>
            <p><button type="button" class="btn btn-link" id="forgot-back">Back to sign in</button></p>
        </form>
    </main>
<?php else: ?>
    <div class="app-container">
        <aside class="sidebar">
            <div class="logo"><h2>Sitewright</h2><p>SEO toolkit</p></div>
            <nav class="nav-menu" aria-label="Main">
<?php foreach ($menu as $key => [$label, $vis]): ?>
                <a href="<?= $h($base . ($vis[0] === 'dashboard' ? '/' : '/' . $vis[0])) ?>" class="nav-item" data-view="<?= $h($vis[0]) ?>" data-group="<?= $h($key) ?>"><?= $h($label) ?></a>
<?php endforeach; ?>
            </nav>
        </aside>

        <main class="main-content">
            <header class="top-bar">
                <h1 id="page-title"><?= $h($views[$view]) ?></h1>
                <div class="user-actions"><label class="visually-hidden" for="theme-switch">Theme</label><select id="theme-switch" class="site-switch theme-switch"><?php foreach ($themes as $tk => $tl): ?><option value="<?= $h($tk) ?>"<?= $tk === $theme ? ' selected' : '' ?>><?= $h($tl) ?></option><?php endforeach; ?></select> <label class="visually-hidden" for="site-switch">Site</label><select id="site-switch" class="site-switch"><option value="0">All sites</option></select> <span class="user-name"><?= $h($user['username']) ?></span> <button type="button" class="btn btn-secondary btn-sm" data-action="logout">Sign out</button></div>
            </header>

<?php foreach ($menu as $key => [$label, $vis]): if (count($vis) < 2) { continue; } ?>
            <nav class="subnav hidden" id="subnav-<?= $h($key) ?>" aria-label="<?= $h($label) ?>">
<?php foreach ($vis as $v): ?>
                <a href="<?= $h($base . '/' . $v) ?>" class="subnav-item" data-view="<?= $h($v) ?>"><?= $h($views[$v]) ?></a>
<?php endforeach; ?>
            </nav>
<?php endforeach; ?>
            <p id="print-title" class="print-only" aria-hidden="true"></p>
            <div class="content-area" id="content-area">
                <div class="view" id="view-dashboard">
                    <div id="site-runs" class="card hidden"></div>
                    <div class="card"><h3 id="attention-title">Quick Actions</h3><div id="attention-list" class="hidden"></div><div class="quick-actions">
                        <button type="button" class="btn btn-primary" data-goto="seo-analysis">Run SEO Analysis</button>
                        <button type="button" class="btn btn-secondary" data-goto="competitor">Analyze Competitor</button>
                        <button type="button" class="btn btn-secondary" data-goto="content-ai">Generate Content</button>
                        <button type="button" class="btn btn-secondary" data-goto="404-monitor">View 404 Log</button>
                    </div></div>
                    <div class="card all-sites-only" id="overview-card"><h3>Your sites</h3><div id="overview-list"></div></div>
                    <details class="fold card"><summary>Numbers <small class="text-muted" id="dashboard-note"></small></summary>
                        <div class="stats-grid" id="site-stats">
                            <div class="stat-card" data-card="seo"><div class="stat-info"><h3>SEO Score (your site)</h3><p class="stat-value" id="stat-seo">--</p></div></div>
                            <div class="stat-card" data-card="keywords"><div class="stat-info"><h3>Tracked Keywords</h3><p class="stat-value" id="stat-keywords">--</p></div></div>
                            <div class="stat-card" data-card="impressions"><div class="stat-info"><h3>Impressions (30d)</h3><p class="stat-value" id="stat-impressions">--</p></div></div>
                            <div class="stat-card" data-card="clicks"><div class="stat-info"><h3>Clicks (30d)</h3><p class="stat-value" id="stat-clicks">--</p></div></div>
                        </div>
                        <div class="stats-grid all-sites-only" id="network-stats"></div>
                    </details>
                    <details class="fold card all-sites-only"><summary>Forums and galleries <small class="text-muted" id="fg-note"></small></summary>
                        <div class="dashboard-grid">
                            <div><h3>Forums</h3><div id="forum-list" class="scroll-box"></div></div>
                            <div><h3>Galleries</h3><div id="gallery-list" class="scroll-box"></div></div>
                        </div>
                    </details>
                    <details class="fold card"><summary>Recent activity</summary><div id="recent-activity"><p class="text-muted">No recent activity</p></div></details>
                </div>

                <div class="view" id="view-seo-analysis"><div class="card">
                    <h3>Website SEO Analysis</h3>
                    <p class="text-muted">Fetches the page once from this server and runs heuristic on-page checks. Not a substitute for Lighthouse or Search Console.</p>
                    <?php if ($user && $user['role'] === 'admin'): ?><p class="text-muted settings-link-note"><small>Titles are judged against <?= (int)Config::get('seo.title_min') ?>–<?= (int)Config::get('seo.title_max') ?> characters and descriptions against <?= (int)Config::get('seo.meta_min') ?>–<?= (int)Config::get('seo.meta_max') ?>. <a href="<?= $h($base) ?>/settings#seo">Change in Settings</a></small></p><?php endif; ?>
                    <p class="no-print"><a class="btn btn-secondary btn-sm export-link" data-export="/analyses" data-scoped="1" href="<?= $h($base) ?>/api/export/analyses">Download past analyses (CSV)</a></p>
                    <form id="seo-analysis-form" class="form"><div class="form-group"><label for="seo-url">Website URL</label><input type="url" id="seo-url" placeholder="https://example.com" required maxlength="2048"></div><button type="submit" class="btn btn-primary">Analyze Website</button></form>
                    <div id="seo-results" class="results-area"></div>
                </div></div>

                <div class="view" id="view-competitor"><div class="card">
                    <h3>Competitor Analysis</h3>
                    <?php if ($user && $user['role'] === 'admin'): ?><p class="text-muted settings-link-note"><small>Titles are judged against <?= (int)Config::get('seo.title_min') ?>–<?= (int)Config::get('seo.title_max') ?> characters and descriptions against <?= (int)Config::get('seo.meta_min') ?>–<?= (int)Config::get('seo.meta_max') ?>. <a href="<?= $h($base) ?>/settings#seo">Change in Settings</a></small></p><?php endif; ?>
                    <form id="competitor-form" class="form"><div class="form-group"><label for="competitor-url">Competitor URL</label><input type="url" id="competitor-url" placeholder="https://competitor.com" required maxlength="2048"></div><button type="submit" class="btn btn-primary">Analyze Competitor</button></form>
                    <div id="competitor-results" class="results-area"></div>
                </div></div>

                <div class="view" id="view-watchlist"><div class="card">
                    <h3>Watchlist</h3>
                    <details class="fold"><summary>How the watchlist works</summary><p class="text-muted">Pages that are re-checked on a schedule. You are alerted when a page's score drops, it gains <code>noindex</code> or loses its title, goes down, and when it recovers. The site chosen in the header decides which pages are listed and which site a new page belongs to.</p></details>
                    <?php if ($user && $user['role'] !== 'viewer'): ?>
                    <form id="watch-form" class="form form-inline" autocomplete="off">
                        <div class="form-group"><label for="watch-url">Page address</label><input type="url" id="watch-url" placeholder="https://example.com/important-page" required maxlength="500"></div>
                        <div class="form-group"><label for="watch-label">Name (optional)</label><input id="watch-label" maxlength="100"></div>
                        <div class="form-group"><label for="watch-interval">Check</label><select id="watch-interval"><option value="6">every 6 hours</option><option value="12">every 12 hours</option><option value="24" selected>daily</option><option value="72">every 3 days</option><option value="168">weekly</option></select></div>
                        <div class="form-group"><label><input type="checkbox" id="watch-psi"> Also measure Core Web Vitals weekly (needs Settings, Integrations)</label></div>
                        <button type="submit" class="btn btn-primary">Add to watchlist</button>
                    </form>
                    <?php endif; ?>
                    <div id="watch-list" class="list-area"></div>
                    <div id="watch-history" class="list-area"></div>
                </div></div>

                <div class="view cols" id="view-site-audit"><div class="card">
                    <h3>Site audit</h3>
                    <details class="fold"><summary>How audits work</summary><p class="text-muted">Crawls a whole site politely, checks every page and lists what to fix: broken links, missing titles and descriptions, duplicates, thin pages, slow pages, pages nothing links to. Each audit is compared with the previous one, and new high-priority problems raise an alert. Every problem type has a How to fix list of exact steps, and a button that makes the change for you where that is safe (redirects, or fixes through the WordPress plugin).</p><p class="text-muted">With a site chosen in the header its address is used. A site is audited by one run at a time. A limited number of audits run at once (Settings, Monitoring); the rest wait in line and the list below shows each one's place.</p></details>
                    <?php if ($user && $user['role'] !== 'viewer'): ?>
                    <form id="audit-form" class="form form-inline" autocomplete="off">
                        <div class="form-group"><label for="audit-url">Site address</label><input type="url" id="audit-url" placeholder="https://example.com" required maxlength="500"></div>
                        <button type="submit" class="btn btn-primary">Run audit</button>
                        <?php if ($user['role'] === 'admin'): ?><button type="button" class="btn btn-secondary" data-action="audit-all">Audit all sites</button><?php endif; ?>
                    </form>
                    <?php endif; ?>
                </div>
                <div class="card hidden" id="page-rules-card"><div id="page-rules" class="list-area"></div></div>
                <div class="card card-wide" id="audit-history-card">
                    <h3>Audit history</h3>
                    <p class="text-muted">Every audit, newest first, with its place in line while it waits. Choose <strong>View</strong> to open one; its details appear in the next section.</p>
                    <div id="audit-runs" class="list-area"></div>
                </div>
                <div class="card card-wide" id="audit-details-card">
                    <h3>Audit details</h3>
                    <div id="audit-report" class="list-area"></div>
                </div>
                <div class="card card-wide hidden" id="audit-pages-card">
                    <h3>Lowest-scoring pages</h3>
                    <div id="audit-pages" class="list-area"></div>
                </div></div>

                <div class="view" id="view-opportunities"><div class="card">
                    <h3>Search opportunities</h3>
                    <details class="fold"><summary>How these are found</summary><p class="text-muted">Found in your Search Console data (last 28 days): results people see but rarely click, queries just below page one, pages competing for the same query, and keywords losing clicks. The site chosen in the header decides which data is used.</p></details>
                    <label class="inline-label" for="opp-type">Show</label>
                    <select id="opp-type"><option value="">All types</option><option value="ctr_gap">Low click-through</option><option value="striking_distance">Within reach of page one</option><option value="cannibalisation">Pages competing</option><option value="falling">Losing clicks</option></select>
                    <div id="opp-list" class="list-area"></div>
                </div>
                <div id="forum-searches" class="list-area"></div></div>

                <div class="view" id="view-traffic"><div class="card">
                    <h3>Website traffic</h3>
                    <details class="fold"><summary>About Cloudflare's numbers</summary><p class="text-muted">How many people reach each site, as counted by Cloudflare at its edge, so ad blockers cannot hide them. These are estimates, they include bots, and numbers from different sources are shown side by side and never added together. Sitewright keeps its own daily copy, because Cloudflare keeps only about a month.</p></details>
                    <div id="traffic-view" class="list-area"></div>
                </div>
                <div class="card" id="ga-card">
                    <h3>Google Analytics</h3>
                    <details class="fold"><summary>About Google's numbers</summary><p class="text-muted">The same sites as Google Analytics counts them. Google's tag runs in the browser, so ad blockers hide some visitors from it: expect lower numbers than Cloudflare's, and treat the two as two views, not one total.</p></details>
                    <div id="ga-view" class="list-area"></div>
                </div>
                <div class="card" id="visits-card">
                    <h3>Counted on the site itself</h3>
                    <details class="fold"><summary>How these are counted</summary><p class="text-muted">Page views counted by the WordPress plugin (with no tag from anyone else and no cookie; only the owner of each site turns it on, in the plugin's settings), and for administrators the requests the site's own web server logged, read from the host. The host log counts everything, bots included, and works for sites without a plugin.</p></details>
                    <div id="visits-view" class="list-area"></div>
                    <div id="host-traffic" class="list-area"></div>
                </div>
                </div>

                <div class="view" id="view-analytics"><div class="card">
                    <h3>Keyword Analytics</h3>
                    <div>
                        <p class="text-muted">Keyword data comes from Google Search Console (read-only; connect it under <em>Settings, Connections, Google</em>) and from anything you add or import through the API.</p>
                        <p class="no-print"><a class="btn btn-secondary btn-sm export-link" data-export="/keywords" data-scoped="1" href="<?= $h($base) ?>/api/export/keywords">Download keywords (CSV, last 28 days)</a></p>
                        <div id="analytics-dashboard"></div>
                    </div>
                </div></div>

                <div class="view" id="view-content-ai"><div class="card">
                    <h3>Content Generator</h3>
                    <div id="ai-status" class="alert hidden"></div>
                    <form id="content-ai-form" class="form">
                        <div class="form-group"><label for="ai-keyword">Target Keyword</label><input type="text" id="ai-keyword" placeholder="e.g., digital marketing" required maxlength="200"></div>
                        <div class="form-group"><label for="ai-content-type">Content Type</label><select id="ai-content-type"><option value="paragraph">Paragraph</option><option value="title">Title</option><option value="meta_description">Meta Description</option><option value="heading">Heading</option><option value="conclusion">Conclusion</option></select></div>
                        <div class="form-group"><label for="ai-tone">Tone</label><select id="ai-tone"><option value="professional">Professional</option><option value="casual">Casual</option><option value="friendly">Friendly</option><option value="formal">Formal</option></select></div>
                        <button type="submit" class="btn btn-primary">Generate</button>
                    </form>
                    <div id="ai-results" class="results-area"></div>
                </div></div>

                <div class="view" id="view-local-seo"><div class="card">
                    <h3>Local SEO Locations</h3>
                    <p class="text-muted">Add or edit locations with opening hours, and copy the LocalBusiness JSON-LD for your site's <code>&lt;head&gt;</code>.</p>
                    <button type="button" class="btn btn-primary" data-action="toggle-form" data-target="location-form">Add New Location</button>
                    <form id="location-form" class="form hidden">
                        <input type="hidden" id="loc-id" name="loc_id">
                        <h4 id="loc-form-title">New location</h4>
                        <p><button type="button" class="btn btn-sm btn-secondary" data-action="loc-prefill">Fill empty fields from this site's details</button> <small class="text-muted">Uses the business details you chose in the site's setup guide.</small></p>
                        <div class="form-row">
                            <div class="form-group"><label for="loc-name">Name *</label><input id="loc-name" name="name" required maxlength="255"></div>
                            <div class="form-group"><label for="loc-phone">Phone</label><input id="loc-phone" name="phone" maxlength="50"></div>
                        </div>
                        <div class="form-group"><label for="loc-address">Street address</label><input id="loc-address" name="address" maxlength="500"></div>
                        <div class="form-row">
                            <div class="form-group"><label for="loc-city">City</label><input id="loc-city" name="city" maxlength="100"></div>
                            <div class="form-group"><label for="loc-state">State / region</label><input id="loc-state" name="state" maxlength="100"></div>
                            <div class="form-group"><label for="loc-postal">Postal code</label><input id="loc-postal" name="postal_code" maxlength="20"></div>
                            <div class="form-group"><label for="loc-country">Country</label><input id="loc-country" name="country" maxlength="100"></div>
                        </div>
                        <div class="form-row">
                            <div class="form-group"><label for="loc-email">Email</label><input id="loc-email" name="email" type="email" maxlength="254"></div>
                            <div class="form-group"><label for="loc-website">Website</label><input id="loc-website" name="website" type="url" maxlength="500"></div>
                        </div>
                        <div class="form-row">
                            <div class="form-group"><label for="loc-lat">Latitude</label><input id="loc-lat" name="latitude" inputmode="decimal"></div>
                            <div class="form-group"><label for="loc-lng">Longitude</label><input id="loc-lng" name="longitude" inputmode="decimal"></div>
                        </div>
                        <fieldset class="hours-grid"><legend>Opening hours (leave a day empty, or tick closed, if it has none)</legend>
<?php foreach (['monday' => 'Mon', 'tuesday' => 'Tue', 'wednesday' => 'Wed', 'thursday' => 'Thu', 'friday' => 'Fri', 'saturday' => 'Sat', 'sunday' => 'Sun'] as $d => $abbr): ?>
                            <div class="hours-row"><span class="hours-day"><?= $abbr ?></span>
                                <input type="time" name="open_<?= $d ?>" aria-label="<?= $abbr ?> opens"> – <input type="time" name="close_<?= $d ?>" aria-label="<?= $abbr ?> closes">
                                <label><input type="checkbox" name="closed_<?= $d ?>"> closed</label></div>
<?php endforeach; ?>
                        </fieldset>
                        <button type="submit" class="btn btn-primary" id="loc-save">Save Location</button>
                        <button type="button" class="btn btn-secondary hidden" id="loc-cancel" data-action="loc-cancel">Cancel edit</button>
                    </form>
                    <pre id="loc-schema" class="hidden break-all"></pre>
                    <div id="locations-list" class="list-area"></div>
                </div></div>

                <div class="view" id="view-image-seo"><div class="card">
                    <h3>Image SEO</h3>
                    <p class="text-muted">Reads <code>&lt;img&gt;</code> tags from the page's HTML (not JavaScript-rendered images), downloads up to 50 images and reports alt text, size and dimensions.</p>
                    <form id="image-bulk-form" class="form"><div class="form-group"><label for="image-url">Page URL</label><input type="url" id="image-url" placeholder="https://example.com" required maxlength="2048"></div><button type="submit" class="btn btn-primary">Analyze Images</button></form>
                    <div id="image-results" class="results-area"></div>
                    <div id="media-fill" class="results-area"></div>
                </div>
                <div id="piwigo-workspace" class="hidden">
                    <p class="text-muted">This site is a Piwigo gallery. Piwigo has no alt text, so the work here is a real title, a description and tags for each photo.</p>
                    <div class="card"><div id="piwigo-wording" class="list-area"></div></div>
                    <div class="pwg-grid">
                        <div class="card"><div id="piwigo-photos" class="list-area"></div></div>
                        <div class="card"><div id="piwigo-suggest" class="list-area"></div></div>
                    </div>
                </div></div>

                <div class="view" id="view-cloudflare"><div class="card">
                    <h3>Cloudflare</h3>
                    <p class="text-muted">Everything Sitewright can read from the chosen site's Cloudflare zone, in one place: DNS, rules and cache, SSL and security, email, and the AI crawler controls. It shows a saved copy that refreshes by itself (Settings, Integrations); press <em>Refresh now</em> to read it again. Choose a site in the header, or leave it on All sites for a one-page overview.</p>
                </div>
                <div id="cloudflare-console" class="list-area"></div></div>
                <div class="view" id="view-robots"><div class="card">
                    <h3>Robots.txt</h3>
                    <p class="text-muted">Tells search engines and AI crawlers which parts of the site to leave alone, and where the sitemaps are. Choose a site in the header: set what you want, see the file Sitewright would write next to the site's live one, then copy or download it, or apply it straight to a Discourse forum. <strong>Disallow</strong> stops crawling, not indexing: to keep a page out of search results use <strong>Pages to leave out</strong> on the Site Audit page.</p>
                </div>
                <div id="robots-manager" class="list-area"></div></div>

                <div class="view" id="view-sitemaps"><div class="card">
                    <h3>Sitemap Generator</h3>
                    <p class="text-muted">Crawls same-site HTML pages (max 500, respects robots.txt) and builds a plain XML sitemap.</p>
                    <form id="sitemap-crawl-form" class="form"><div class="form-group"><label for="sitemap-url">Website URL to crawl</label><input type="url" id="sitemap-url" placeholder="https://example.com" required maxlength="2048"></div><button type="submit" class="btn btn-primary">Crawl &amp; Generate</button></form>
                    <div id="sitemap-results" class="results-area"></div>
                    <div id="sitemap-list" class="list-area"></div>
                </div></div>

                <div class="view cols" id="view-404-monitor"><div class="card">
                    <h3>404 Log</h3>
                    <p class="text-muted">Missing pages come from the site plugin (WordPress, Piwigo), from the host's access log (administrators: choose a site tied to a hosting account and press Refresh), or from entries you add here.</p><p class="text-muted" id="404-host-note"></p>
                    <?php if ($user && $user['role'] === 'admin'): ?><p class="text-muted settings-link-note"><small><?= count((array)Config::get('monitor.ignore_patterns')) ?> ignore pattern(s) active. <a href="<?= $h($base) ?>/settings#site">Change in Settings</a></small></p><?php endif; ?>
                    <button type="button" class="btn btn-secondary" data-action="refresh-404">Refresh</button>
                    <a class="btn btn-secondary" id="export-404" href="<?= $h($base) ?>/api/404-monitor/export">Export CSV</a>
                    <button type="button" class="btn btn-danger" data-action="clear-404">Clear All</button>
                    <form id="log404-form" class="form form-inline"><div class="form-group"><label for="log404-uri">Add entry (path)</label><input id="log404-uri" placeholder="/missing-page" required maxlength="1000"></div><button type="submit" class="btn btn-primary">Add</button></form>
                    <div id="404-logs" class="list-area"></div>
                    <button type="button" class="btn btn-secondary hidden" id="404-more" data-action="404-more">Show more</button>
                </div>
                <div class="card">
                    <h3>Suggested redirects</h3>
                    <p class="text-muted">Each 404 address is matched against the live pages found by the newest site audit and the sitemap list. One click creates a permanent (301) rule.</p>
                    <div id="redirect-suggestions" class="list-area"></div>
                </div></div>

                <div class="view cols" id="view-redirections"><div class="card">
                    <h3>Redirect rules</h3>
                    <p class="text-muted">Enforced on a site that has the Sitewright plugin installed (see <strong>Sites</strong>). For other servers, export them.</p>
                    <button type="button" class="btn btn-primary" data-action="toggle-form" data-target="redirection-form">Add rule</button>
                    <a class="btn btn-secondary btn-sm export-rules" data-format="apache" href="<?= $h($base) ?>/api/redirections/export?format=apache">Export Apache</a>
                    <a class="btn btn-secondary btn-sm export-rules" data-format="nginx" href="<?= $h($base) ?>/api/redirections/export?format=nginx">Export nginx</a>
                    <a class="btn btn-secondary btn-sm export-rules" data-format="csv" href="<?= $h($base) ?>/api/redirections/export?format=csv">Export CSV</a>
                    <form id="redirection-form" class="form hidden">
                        <div class="form-row">
                            <div class="form-group"><label for="redir-source">Source path</label><input id="redir-source" placeholder="/old-page" required maxlength="1000"></div>
                            <div class="form-group"><label for="redir-target">Target (path or URL)</label><input id="redir-target" placeholder="/new-page or https://…" maxlength="1000"></div>
                            <div class="form-group"><label for="redir-type">Type</label><select id="redir-type"><option>301</option><option>302</option><option>307</option><option>308</option><option>410</option><option>451</option></select></div>
                        </div>
                        <button type="submit" class="btn btn-primary">Save Rule</button>
                    </form>
                </div>
                <div class="card"><h4>Rules in Sitewright</h4>
                    <div id="redirections-list" class="list-area"></div>
                    <div id="forum-redirects" class="list-area"></div>
                </div>
                <div id="redirect-cf" class="card-wide"></div>
                <div id="redirect-all" class="card-wide"></div></div>

                <div class="view cols" id="view-account">
<?php if (Auth::needsMfaEnrolment()): ?>
                    <div class="alert alert-error" role="alert"><strong>Two-step verification is required for administrators.</strong> Set it up below; the rest of the app opens as soon as it is on.</div>
<?php endif; ?>
                    <div class="card">
                        <h3>Remembered devices</h3>
                        <p class="text-muted">Browsers where you ticked <em>Keep me signed in</em>. Each stays signed in even after its normal session ends, until the date shown (the clock restarts every time you come back). Forget one you no longer use, or all of them. Changing your password or two-step verification forgets every device.</p>
                        <div id="devices-list" class="list-area"></div>
                    </div>
                    <div class="card">
                        <h3>Change password</h3>
                        <form id="password-form" class="form" autocomplete="off">
                            <div class="form-row">
                                <div class="form-group"><label for="pw-current">Current password</label><input id="pw-current" type="password" autocomplete="current-password" required></div>
                                <div class="form-group"><label for="pw-new">New password (12+ characters)</label><input id="pw-new" type="password" autocomplete="new-password" required minlength="12" maxlength="1024"></div>
                            </div>
                            <button type="submit" class="btn btn-primary">Change password</button>
                            <p class="text-muted">Your other sessions are signed out.</p>
                        </form>
                    </div>
                    <div class="card">
                        <h3>Two-step verification (authenticator app)</h3>
                        <p id="mfa-state" class="text-muted">Checking…</p>
                        <form id="mfa-setup-form" class="form hidden" autocomplete="off">
                            <div class="form-group"><label for="mfa-setup-pw">Your password</label><input id="mfa-setup-pw" type="password" autocomplete="current-password" required></div>
                            <button type="submit" class="btn btn-primary">Set up two-step verification</button>
                        </form>
                        <div id="mfa-secret" class="hidden">
                            <p>Add this key to your authenticator app (choose “enter a setup key”, time-based), then type the 6-digit code it shows.</p>
                            <p><code id="mfa-secret-text" class="break-all"></code></p>
                            <p class="text-muted">Or open this link on the device with the app: <span id="mfa-uri" class="break-all"></span></p>
                            <form id="mfa-enable-form" class="form form-inline" autocomplete="off"><div class="form-group"><label for="mfa-code">6-digit code</label><input id="mfa-code" inputmode="numeric" autocomplete="one-time-code" maxlength="8" required></div><button type="submit" class="btn btn-primary">Turn on</button></form>
                        </div>
                        <div id="mfa-codes" class="hidden"></div>
                        <form id="mfa-disable-form" class="form form-inline hidden" autocomplete="off">
                            <div class="form-group"><label for="mfa-disable-pw">Password</label><input id="mfa-disable-pw" type="password" autocomplete="current-password" required></div>
                            <button type="submit" class="btn btn-danger">Turn off two-step verification</button>
                        </form>
                    </div>
                </div>

                <div class="view" id="view-sites"><div class="card">
                    <h3>Connected sites</h3>
                    <details class="how-to"><summary>How adding a site works</summary>
                    <p class="text-muted">Sitewright calls your WordPress site; the site never calls Sitewright, so this server can stay private. The <strong>Sitewright Agent</strong> plugin records 404s (path and referrer only: no IPs, no user agents) and enforces the redirect rules you manage here, even if Sitewright is offline.</p>
                    <ol class="text-muted"><li>Choose what runs the site in the form below: it shows the plugin to download for WordPress or Piwigo (<a href="<?= $h($base) ?>/api/sites/plugin">the WordPress file is also here</a>) and install it (Plugins &rarr; Add New &rarr; Upload, or into <code>wp-content/mu-plugins/</code>).</li><li>Add the site below and copy the secret it shows (once) into <code>wp-config.php</code> as <code>define('SITEWRIGHT_SECRET', '…');</code> or Settings &rarr; Sitewright.</li><li>Press <em>Sync now</em>. Status turns to <em>ok</em>.</li></ol>
                    </details>
                    <button type="button" class="btn btn-primary" data-action="toggle-form" data-target="site-create-form">Add site</button>
                    <form id="site-create-form" class="form hidden" autocomplete="off"><div class="form-row">
                        <div class="form-group"><label for="site-name">Name</label><input id="site-name" required maxlength="100"></div>
                        <div class="form-group"><label for="site-url">Site address</label><input id="site-url" type="url" placeholder="https://www.example.com" required maxlength="255"></div></div>
                        <div class="form-group"><label for="site-kind">What runs the site</label><select id="site-kind" data-change="site-kind"><option value="wordpress">WordPress (with the Sitewright plugin)</option><option value="piwigo">Piwigo gallery (with the Sitewright plugin)</option><option value="discourse">Discourse forum</option><option value="other">Something else (analysed and monitored only)</option></select><div id="site-kind-help" class="text-muted"></div></div>
                        <button type="submit" class="btn btn-primary">Add site</button></form>
                    <div id="site-secret" class="hidden"></div>
                    <div id="sites-list" class="list-area"></div>
                </div>
                <div id="site-panels">
                    <div id="site-profile" class="list-area site-panel hidden"></div>
                    <div id="discourse-panel" class="list-area site-panel hidden"></div>
                    <div id="piwigo-panel" class="list-area site-panel hidden"></div>
                    <div id="cloudflare-panel" class="list-area site-panel hidden"></div>
                    <div id="clarity-panel" class="list-area site-panel hidden"></div>
                    </div>
                <details class="fold card"><summary>Import sites</summary><div id="site-import" class="list-area"></div></details></div>

                <div class="view" id="view-certificates"><div class="card">
                    <h3>Certificates</h3>
                    <details class="fold"><summary>How certificates work</summary><p class="text-muted">Sitewright gets and renews free certificates from Let's Encrypt for names in your own DNS, proving ownership with a short-lived DNS record (so nothing has to be reachable from the internet). It keeps the private keys encrypted and never logs in to your servers: each server runs a small script that fetches its certificate with its own token, installs it, reloads the web server and reports back. Sites that sit behind Cloudflare or a tunnel need no certificate of their own.</p><p class="text-muted"><small>DNS accounts are under Settings, Connections.</small></p></details>
                    <div id="cert-host"></div>
                    <div id="cert-secret" class="hidden"></div>
                    <div id="cert-area" class="list-area"></div>
                    <h4>Expiry dates and exports</h4>
                    <details class="fold card" id="expiry-fold"><summary>Certificate and domain expiry dates (all sites)</summary><div id="expiry-list" class="list-area"></div></details>
                    <p class="no-print"><a class="btn btn-secondary btn-sm" href="<?= $h($base) ?>/api/export/expiry">Export certificate and domain expiry dates (CSV)</a></p>
                </div></div>

                <div class="view" id="view-hosting"><div class="card">
                    <h3>Hosting</h3>
                    <p class="text-muted">The server behind your sites. <em>Site tools</em> work on the site chosen in the Site menu at the top right: publish files, disk and bandwidth. <em>Settings</em> is where you add a cPanel or Spaceship account once and tie every site that lives on it.</p>
                </div>
                <?php if ($user && $user['role'] === 'admin'): ?><p class="no-print"><a class="btn btn-secondary btn-sm" href="<?= $h($base) ?>/api/export/hosting">Export hosting overview (CSV)</a></p><?php endif; ?>
                <div id="hosting-area" class="list-area"></div></div>

                <div class="view" id="view-alerts"><div class="card">
                    <h3>Alerts</h3>
                    <details class="fold"><summary>How alerts work</summary><p class="text-muted">Everything Sitewright wanted to tell you, and what it did about each one. Use this page to see why you got (or did not get) a message, pause alerts while you work on a site, or switch to a calmer setup.</p></details>
                    <div id="alerts-open" class="list-area"></div>
                    <div id="alerts-summary" class="list-area"></div>
                    <h4>History</h4>
                    <label class="inline-label" for="alert-outcome">Show</label>
                    <select id="alert-outcome"><option value="">Everything</option><option value="sent">Sent</option><option value="suppressed">Held back</option><option value="batched">Batched</option><option value="digest">Daily digest</option><option value="muted">Paused</option></select>
                    <div id="alerts-log" class="list-area"></div>
                </div></div>

                <div class="view" id="view-settings"><div class="card">
                    <h3>Settings</h3>
                    <div class="settings-toolbar">
                        <div class="form-group"><label for="settings-search">Search settings</label><input id="settings-search" type="search" autocomplete="off" placeholder="Name, key or environment variable"></div>
                        <label class="settings-only"><input type="checkbox" id="settings-only"> Only changed from default</label>
                    </div>
                    <div id="settings-error" class="alert alert-error hidden" role="alert" tabindex="-1"></div>
                    <div id="settings-root"></div>
                    <div id="settings-bar" class="settings-bar hidden" role="region" aria-label="Unsaved changes"></div>
                    <dialog id="settings-dialog" aria-labelledby="settings-dialog-title"></dialog>
                </div>
                <div class="card" id="connections"><h3>Connections</h3>
                    <p class="text-muted">The accounts and tokens Sitewright reads with. Each opens when you need it.</p>
                    <details class="fold" id="conn-google"><summary>Google: Search Console and Analytics</summary>
                        <p class="text-muted">The Google sign-ins and the service account Sitewright reads with, and which Search Console and Analytics property each site uses.</p>
                        <div id="gsc-box" class="list-area"></div><h4>Google Analytics properties</h4><div id="ga-links" class="list-area"></div></details>
                    <details class="fold" id="conn-hosting"><summary>Hosting accounts</summary><div id="hosting-accounts" class="list-area"></div></details>
                    <details class="fold" id="conn-traffic"><summary>Traffic: Cloudflare accounts</summary><div id="traffic-sources" class="list-area"></div></details>
                    <details class="fold" id="conn-dns"><summary>DNS accounts (for certificates)</summary><div id="dns-accounts" class="list-area"></div></details>
                </div></div>

                <div class="view" id="view-users"><div class="card">
                    <h3>Users</h3>
                    <p class="text-muted"><strong>Viewer</strong>: read-only. <strong>Editor</strong>: run analyses and change data. <strong>Admin</strong>: also manage users and see the audit log.</p>
                    <button type="button" class="btn btn-primary" data-action="toggle-form" data-target="user-create-form">Add user</button>
                    <form id="user-create-form" class="form hidden" autocomplete="off">
                        <div class="form-row">
                            <div class="form-group"><label for="nu-username">Username</label><input id="nu-username" required minlength="3" maxlength="60"></div>
                            <div class="form-group"><label for="nu-email">E-mail</label><input id="nu-email" type="email" required maxlength="100"></div>
                            <div class="form-group"><label for="nu-role">Role</label><select id="nu-role"><option value="viewer">viewer</option><option value="editor">editor</option><option value="admin">admin</option></select></div>
                            <div class="form-group"><label for="nu-password">Password (leave empty to invite by e-mail)</label><input id="nu-password" type="password" autocomplete="new-password" maxlength="1024"></div>
                        </div>
                        <button type="submit" class="btn btn-primary">Create user</button>
                    </form>
                    <div id="users-list" class="list-area"></div>
                </div></div>

                <div class="view" id="view-audit"><div class="card">
                    <h3>Audit log</h3>
                    <p class="text-muted">Sign-ins, failures, MFA, deletions, imports and account changes. Passwords and keys are never recorded.</p>
                    <div class="form-inline"><div class="form-group"><label for="audit-action">Action filter</label><input id="audit-action" placeholder="e.g. login_failed" maxlength="40"></div>
                    <button type="button" class="btn btn-secondary" data-action="audit-refresh">Refresh</button> <a class="btn btn-secondary" id="export-audit" href="<?= $h($base) ?>/api/export/audit-log">Export CSV</a></div>
                    <div id="audit-list" class="list-area"></div>
                    <button type="button" class="btn btn-secondary hidden" id="audit-more" data-action="audit-more">Load older entries</button>
                </div></div>
            </div>
        </main>
    </div>
    <div id="toast" class="toast" role="status" aria-live="polite"></div>
<?php endif; ?>
    <script src="<?= $h($base) ?>/assets/js/tables.js?v=<?= (int)@filemtime(__DIR__ . '/assets/js/tables.js') ?>"></script>
    <script src="<?= $h($base) ?>/assets/js/app.js?v=<?= (int)@filemtime(__DIR__ . '/assets/js/app.js') ?>"></script>
</body>
</html>
