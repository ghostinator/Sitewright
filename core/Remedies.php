<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * How to fix each audit finding: exact manual steps (most specific for the site's SEO plugin or platform, else generic) and, where one is safe,
 * a fix action the app can carry out. Every code in SiteAudit::CATALOG must have an entry (a test checks it).
 */
final class Remedies
{
    /** Test-only seam: entries merged over CATALOG. */
    public static array $extra = [];

    private const REDIRECT = ['action' => 'redirect', 'label' => 'Create a redirect', 'needs' => 'redirect'];

    public const CATALOG = [
        'broken_link' => ['steps' => [
            'generic' => ['Open the page named in the Page column and find the link to the address in the Detail column.', 'Change the link to a page that exists, or delete the link.', 'Or keep the link and redirect the missing address to the closest live page (use the fix button if shown).'],
            'wordpress' => ['In WordPress open Pages (or Posts) and edit the page named in the Page column.', 'Click the link text, press the pencil icon, and paste the correct address (or press the unlink icon to remove it). Click Update.', 'If many pages link to it (a menu item), go to Appearance, Menus and fix it there once.'],
        ], 'fix' => self::REDIRECT],
        'no_https' => ['steps' => [
            'generic' => ['Install an SSL certificate for the domain (your host usually offers one free, often called "Let\'s Encrypt" or "Free SSL").', 'Make every http:// address redirect to its https:// version (your host\'s control panel usually has a "Force HTTPS" switch).', 'Update links and images that still start with http:// to https://.'],
            'wordpress' => ['In WordPress go to Settings, General and change both WordPress Address (URL) and Site Address (URL) to start with https://. Click Save Changes.', 'Ask your host to turn on a free SSL certificate and "Force HTTPS" if the site does not load on https:// yet.', 'Fix any remaining http:// links in Appearance, Menus and in your pages.'],
        ], 'fix' => null],
        'missing_title' => ['steps' => [
            'generic' => ['Open the page\'s HTML and add <title>Your page title</title> inside <head>.', 'Make it unique and descriptive, about 50 to 60 characters, with the main topic first.'],
            'wordpress' => ['Edit the page in WordPress. Make sure the Title field at the top of the editor is filled in, then click Update.', 'If your theme still shows no title, check Appearance, Editor for a missing wp_head() or ask the theme author.'],
            'rank_math' => ['Edit the page, open the Rank Math panel (the "RM" icon top right), click Edit Snippet, and fill in the Title field. Click Update.'],
            'yoast' => ['Edit the page, scroll to the Yoast SEO box, click Edit snippet (or "Google preview"), and fill in the SEO title. Click Update.'],
        ], 'fix' => null],
        'broken_external_link' => ['steps' => [
            'generic' => ['Open the page named in the Page column and find the link in the Detail column.', 'Open that address in a browser. If the page is gone, delete the link or replace it with a working page on the same topic.'],
            'wordpress' => ['Edit the page in WordPress, click the link text, then either press the unlink icon or the pencil icon to paste a working address. Click Update.'],
        ], 'fix' => null],
        'missing_description' => ['steps' => [
            'generic' => ['Add <meta name="description" content="A one or two sentence summary of this page"> inside <head>.', 'Keep it about 120 to 155 characters and make it different on every page.'],
            'wordpress' => ['WordPress itself has no description field. Install Rank Math or Yoast SEO (Plugins, Add New), or ask your theme author to add one.'],
            'rank_math' => ['Edit the page, then Rank Math panel, Edit Snippet, Description. Type a one or two sentence summary and click Update.'],
            'yoast' => ['Edit the page, then in the Yoast SEO box find Meta description (under Edit snippet). Type a one or two sentence summary and click Update.'],
        ], 'fix' => null],
        'missing_h1' => ['steps' => [
            'generic' => ['Add one <h1>Main heading of the page</h1> near the top of the page content.', 'It should say what the page is about, in plain words.'],
            'wordpress' => ['Edit the page. In the editor, make the first heading a Heading block set to level H1 (click the heading, then the paragraph icon in the toolbar and choose H1). Many themes use the page title as the H1 automatically: if yours does not, ask the theme author. Click Update.'],
        ], 'fix' => null],
        'noindex' => ['steps' => [
            'generic' => ['If the page should be found in search, remove <meta name="robots" content="noindex"> from <head> (or the "X-Robots-Tag: noindex" header from the server).', 'If it is meant to be hidden (thank-you pages, internal pages), ignore this finding.'],
            'wordpress' => ['In WordPress go to Settings, Reading and make sure "Discourage search engines from indexing this site" is NOT ticked, then click Save Changes.', 'Then check the page itself (see the SEO plugin steps) for a per-page noindex setting.'],
            'rank_math' => ['Edit the page, Rank Math panel, Advanced tab, Robots Meta: tick "Index" and untick "No Index". Click Update.'],
            'yoast' => ['Edit the page, Yoast SEO box, Advanced section, "Allow search engines to show this page in search results?" set to Yes. Click Update.'],
        ], 'fix' => null],
        'thin_content' => ['steps' => [
            'generic' => ['Add real, useful content: answer the questions a visitor would have about this topic (aim for at least 300 words).', 'If the page has no purpose of its own, merge it into a stronger page and redirect the old address to it.'],
        ], 'fix' => null],
        'slow_page' => ['steps' => [
            'generic' => ['Ask your host about server speed and whether PHP and the database are up to date.', 'Turn on page caching and compress images.'],
            'wordpress' => ['Install a caching plugin (WP Rocket, LiteSpeed Cache or W3 Total Cache) and switch page caching on.', 'In Plugins, deactivate plugins you do not use; test by deactivating one at a time and re-checking.', 'Ask your host for PHP 8.1 or newer (often under Hosting, PHP version).'],
        ], 'fix' => null],
        'missing_viewport' => ['steps' => [
            'generic' => ['Add <meta name="viewport" content="width=device-width, initial-scale=1"> inside <head> of every page.'],
            'wordpress' => ['This is normally added by your theme. Go to Appearance, Themes and update the theme. If it is still missing, switch to a current theme (Appearance, Themes, Add New) or ask the theme author to add the tag to header.php.'],
        ], 'fix' => null],
        'duplicate_title' => ['steps' => [
            'generic' => ['Open each page listed and give it its own <title> that describes only that page.'],
            'wordpress' => ['Edit each listed page and change the Title (or the SEO title, see the SEO plugin steps) so no two are the same. Click Update.'],
            'rank_math' => ['Edit each page, Rank Math panel, Edit Snippet, Title. Make each different and click Update.'],
            'yoast' => ['Edit each page, Yoast SEO box, SEO title. Make each different and click Update.'],
        ], 'fix' => null],
        'duplicate_description' => ['steps' => [
            'generic' => ['Open each page listed and write a different <meta name="description" content="..."> for it.'],
            'rank_math' => ['Edit each page, Rank Math panel, Edit Snippet, Description. Write a different one for each and click Update.'],
            'yoast' => ['Edit each page, Yoast SEO box, Meta description. Write a different one for each and click Update.'],
        ], 'fix' => null],
        'orphan_page' => ['steps' => [
            'generic' => ['Add a link to this page from a related page or from your main menu.', 'If the page is not meant to be found, unpublish it and remove it from the sitemap.'],
            'wordpress' => ['Go to Appearance, Menus, tick the page under Pages, click Add to Menu, then Save Menu. Or edit a related page and add a link to it.', 'To hide it instead, edit the page and set Status to Draft, then click Update.'],
        ], 'fix' => null],
        'title_length' => ['steps' => [
            'generic' => ['Rewrite the <title> so it is between 30 and 60 characters (or the range set under Settings), main topic first.'],
            'rank_math' => ['Edit the page, Rank Math panel, Edit Snippet, Title. The counter shows the length. Click Update.'],
            'yoast' => ['Edit the page, Yoast SEO box, SEO title. The coloured bar below it shows the length. Click Update.'],
        ], 'fix' => null],
        'description_length' => ['steps' => [
            'generic' => ['Rewrite the meta description so it is between 70 and 160 characters (or the range set under Settings).'],
            'rank_math' => ['Edit the page, Rank Math panel, Edit Snippet, Description. The counter shows the length. Click Update.'],
            'yoast' => ['Edit the page, Yoast SEO box, Meta description. The coloured bar below it shows the length. Click Update.'],
        ], 'fix' => null],
        'multiple_h1' => ['steps' => [
            'generic' => ['Keep one <h1> for the main heading and change the others to <h2> or <h3>.'],
            'wordpress' => ['Edit the page. Click each extra Heading block that is set to H1, press the paragraph icon in the toolbar and choose H2. Click Update.'],
        ], 'fix' => null],
        'images_missing_alt' => ['steps' => [
            'generic' => ['Add alt="short description of the picture" to each <img> tag. Use alt="" for purely decorative images.'],
            'wordpress' => ['Go to Media, Library, click the image, and fill in the Alternative Text field. Click Update (or it saves automatically).', 'For an image already placed in a page, edit the page, click the image, and fill in "Alternative text" in the right-hand panel, then click Update.'],
        ], 'fix' => null],
        'missing_canonical' => ['steps' => [
            'generic' => ['Add <link rel="canonical" href="https://yoursite.com/this-page/"> inside <head>, with the full address of the page itself.'],
            'wordpress' => ['WordPress adds this by itself on current versions. If it is missing, a plugin or theme is removing it: switch plugins off one at a time to find it, or install Rank Math or Yoast SEO, which add it.'],
            'rank_math' => ['Edit the page, Rank Math panel, Advanced tab, Canonical URL. Leave it empty to use the page\'s own address, or paste the full address. Click Update.'],
            'yoast' => ['Edit the page, Yoast SEO box, Advanced section, Canonical URL. Leave it empty to use the page\'s own address, or paste the full address. Click Update.'],
        ], 'fix' => null],
        'redirected_link' => ['steps' => [
            'generic' => ['Open the page named in the Page column and change the link to the final address shown in the Detail column.'],
            'wordpress' => ['Edit the page, click the link, press the pencil icon and paste the final address. Menu links: Appearance, Menus, expand the item and change its URL. Click Update or Save Menu.'],
        ], 'fix' => self::REDIRECT],
        'nap_phone_differs' => ['steps' => [
            'generic' => ['Find the page named in the Page column and change the phone number to your main number (the one in the setup guide), or delete the old number.', 'If it is a second line on purpose, ignore this finding.'],
            'rank_math' => ['Also check Rank Math, Titles & Meta, Local SEO, Phone Number: it is published to search engines.'],
            'yoast' => ['Also check Yoast SEO, Settings, Site representation (or the Local SEO add-on, Phone number): it is published to search engines.'],
        ], 'fix' => null],
        'nap_address_differs' => ['steps' => [
            'generic' => ['Find the page named in the Page column and change the address to match your main address in the setup guide, character for character.'],
            'rank_math' => ['Also check Rank Math, Titles & Meta, Local SEO, Address: it is published to search engines.'],
            'yoast' => ['Also check Yoast SEO, Settings, Site representation (or the Local SEO add-on, Address): it is published to search engines.'],
        ], 'fix' => null],
        'nap_phone_varies' => ['steps' => [
            'generic' => ['Choose your main phone number in the site\'s setup guide in Sitewright. Pages using another number are then listed, so you can change them.'],
        ], 'fix' => null],
    ];

    /**
     * @param array{platform?:?string,seo_plugin?:?string,connected?:bool,features?:array<string,bool>,role?:string} $ctx
     * @return array{steps:list<string>,fix:?array{action:string,label:string,available:bool,why_not:?string}}
     */
    public static function for(string $code, array $ctx): array
    {
        $e = (self::$extra + self::CATALOG)[$code] ?? null;
        if ($e === null) { return ['steps' => [], 'fix' => null]; }
        $plugin = $ctx['seo_plugin'] ?? null;
        $platform = strtolower((string)($ctx['platform'] ?? ''));
        $steps = $e['steps'][(string)$plugin] ?? ($platform === 'wordpress' ? ($e['steps']['wordpress'] ?? null) : null) ?? $e['steps']['generic'];
        $fix = $e['fix'] ?? null;
        if ($fix !== null && isset($e['only_seo_plugin']) && $plugin !== $e['only_seo_plugin']) { $fix = null; }
        if ($fix === null) { return ['steps' => $steps, 'fix' => null]; }
        $role = (string)($ctx['role'] ?? 'viewer');
        $why = null;
        if (empty($ctx['connected'])) { $why = 'Connect the WordPress plugin first'; }
        elseif (($fix['needs'] ?? '') === 'site_fixes' && empty($ctx['features']['site_fixes'])) { $why = "The site owner has not ticked 'Site fixes' in WordPress, Settings, Sitewright"; }
        elseif ((Accounts::ROLES[$role] ?? 0) < Accounts::ROLES['editor']) { $why = 'Your role cannot make changes'; }
        return ['steps' => $steps, 'fix' => ['action' => $fix['action'], 'label' => $fix['label'], 'available' => $why === null, 'why_not' => $why]];
    }

    /** The context for one site (0 or unknown: nothing known, no plugin). @return array{platform:?string,seo_plugin:?string,connected:bool,features:array<string,bool>,role:string} */
    public static function contextFor(int $siteId, string $role): array
    {
        $ctx = ['platform' => null, 'seo_plugin' => null, 'connected' => false, 'features' => [], 'role' => $role];   // features: not stored locally (asked of the site live), so every consent counts as not ticked here
        if ($siteId <= 0) { return $ctx; }
        $db = Database::getInstance();
        $s = $db->fetchOne('SELECT sync_enabled, secret_enc FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $siteId]);
        $ctx['connected'] = $s !== null && (int)$s['sync_enabled'] === 1 && (string)$s['secret_enc'] !== '';
        $p = $db->fetchOne('SELECT value, found FROM `' . $db->t('site_profile') . "` WHERE site_id = :s AND field = 'platform'", ['s' => $siteId]);
        $ctx['platform'] = $p === null ? null : ((string)($p['value'] ?? '') !== '' ? (string)$p['value'] : ((string)($p['found'] ?? '') ?: null));
        $r = $db->fetchOne('SELECT data FROM `' . $db->t('site_remote') . "` WHERE site_id = :s AND kind = 'seo' AND state = 'ok'", ['s' => $siteId]);
        $d = $r === null ? null : json_decode((string)$r['data'], true);
        $ctx['seo_plugin'] = is_array($d) && is_string($d['plugin'] ?? null) ? $d['plugin'] : null;
        return $ctx;
    }
}
