<?php
defined('PHPWG_ROOT_PATH') or die('Hacking attempt!');
check_status(ACCESS_ADMINISTRATOR);
global $template, $conf;

$msg = '';
if (!empty($_POST)) {
    check_pwg_token();
    if (isset($_POST['generate'])) { conf_update_param('sitewright_secret', bin2hex(random_bytes(32)), true); $msg = 'A new secret was made. Copy it into Sitewright (the old one no longer works).'; }
    if (isset($_POST['save'])) { conf_update_param('sitewright_consents', json_encode(\SitewrightPiwigo\Consents::fromPost($_POST)), true); $msg = 'Saved.'; }
}
$c = sitewright_consents(); $h = 'htmlspecialchars';
$secret = isset($conf['sitewright_secret']) ? (string)$conf['sitewright_secret'] : '';
$say = array(
    'read' => 'Let Sitewright read the pages visitors did not find (404s) and how many photos and albums there are, public and private.',
    'sitemap' => 'Publish an image sitemap of the public photos and albums at the address below.',
    'seo_tags' => 'Add Open Graph (link previews) and structured data to public photo and album pages, only where the page does not already have them.',
    'noindex' => 'Tell search engines not to index the pages Sitewright lists (a "noindex" header on pages such as language variants). The pages stay visible to visitors.',
    'robots' => 'Let Sitewright write this gallery\'s robots.txt file (only if the gallery is at the top of the website and its folder is writable), only when someone presses Apply in Sitewright. A robots.txt that is already there is copied aside first and comes back when Sitewright removes its own.',
    'media_write' => 'Let Sitewright write titles, descriptions and tags for photos you approved there, only where they are still missing. Every batch can be undone from Sitewright.',
    'redirects' => 'Redirect the old addresses Sitewright sends (301/308, or 410 gone) to pages on this gallery. Never to another site.',
);
$html = '<div style="max-width:46em;margin:1em 2em"><h2>Sitewright</h2>' . ($msg !== '' ? '<p><b>' . $h($msg) . '</b></p>' : '')
    . '<form method="post"><input type="hidden" name="pwg_token" value="' . $h(get_pwg_token()) . '">'
    . '<h3>Pairing</h3><p>Sitewright needs this secret to ask the plugin questions. It is kept in this gallery\'s settings; only administrators can see this page.</p>'
    . '<p><code style="user-select:all">' . ($secret !== '' ? $h($secret) : '(none yet)') . '</code></p><p><button name="generate" value="1">' . ($secret !== '' ? 'Make a new secret' : 'Generate secret') . '</button></p></form>'
    . '<form method="post"><input type="hidden" name="pwg_token" value="' . $h(get_pwg_token()) . '"><h3>What Sitewright may do (all off until you tick it)</h3>';
foreach (\SitewrightPiwigo\Consents::NAMES as $n) { $html .= '<p><label><input type="checkbox" name="consent[' . $n . ']" value="1"' . ($c[$n] ? ' checked' : '') . '> <b>' . $h($n) . '</b>: ' . $h($say[$n]) . '</label></p>'; }
$html .= '<p><button name="save" value="1">Save</button></p></form><p>Sitemap address: <code>' . $h(sitewright_sitemap_url()) . '</code>' . ($c['sitemap'] ? '' : ' (off: it answers "not found" until you tick sitemap)') . '</p></div>';
$template->set_filename('plugin_admin_content', dirname(__FILE__) . '/admin.tpl');
$template->assign('SITEWRIGHT_HTML', $html);
$template->assign_var_from_handle('ADMIN_CONTENT', 'plugin_admin_content');
