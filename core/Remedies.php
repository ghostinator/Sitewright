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
    /** The plugin version that has the /site-fixes route and the "Site fixes" box. */
    public const FIXES_MIN_VERSION = '1.5.0';
    public const UPDATE_PLUGIN = 'Update the Sitewright plugin on this site to version 1.5.0 or newer to use this fix.';

    public const CATALOG = [
        'broken_link' => ['steps' => [
            'generic' => ['Open the page named in the Page column and find the link to the address in the Detail column.', 'Change the link to a page that exists, or delete the link.', 'Or keep the link and redirect the missing address to the closest live page (use the fix button if shown).'],
            'wordpress' => ['In WordPress open Pages (or Posts) and edit the page named in the Page column.', 'Click the link text, press the pencil icon, and paste the correct address (or press the unlink icon to remove it). Click Update.', 'If many pages link to it (a menu item), go to Appearance, Menus (block themes: Appearance, Editor, Navigation) and fix it there once.'],
        ], 'fix' => self::REDIRECT],
        'no_https' => ['steps' => [
            'generic' => ['Install an SSL certificate for the domain (your host usually offers one free, often called "Let\'s Encrypt" or "Free SSL").', 'Make every http:// address redirect to its https:// version (your host\'s control panel usually has a "Force HTTPS" switch).', 'Update links and images that still start with http:// to https://.'],
            'wordpress' => ['In WordPress go to Settings, General and change both WordPress Address (URL) and Site Address (URL) to start with https://. Click Save Changes.', 'Ask your host to turn on a free SSL certificate and "Force HTTPS" if the site does not load on https:// yet.', 'Fix any remaining http:// links in Appearance, Menus (block themes: Appearance, Editor, Navigation) and in your pages.'],
        ], 'fix' => null],
        'missing_title' => ['steps' => [
            'generic' => ['Open the page\'s HTML and add <title>Your page title</title> inside <head>.', 'Make it unique and descriptive, about 50 to 60 characters, with the main topic first.'],
            'wordpress' => ['Edit the page in WordPress. Make sure the Title field at the top of the editor is filled in, then click Update.', 'If the page source still has no <title>, the usual cause is a classic theme that does not declare title support: its functions.php needs add_theme_support(\'title-tag\') (ask the theme author, or add it in a child theme). Block themes include it already: there, check that no plugin removes the title.'],
            'rank_math' => ['Edit the page, open the Rank Math panel (the "RM" icon top right), click Edit Snippet, and fill in the Title field. Click Update.'],
            'yoast' => ['Edit the page, open the Yoast SEO box below the content (or the Yoast icon in the top bar), stay on its SEO tab, and fill in the SEO title field. Click Update.'],
        ], 'fix' => null],
        'broken_external_link' => ['steps' => [
            'generic' => ['Open the page named in the Page column and find the link in the Detail column.', 'Open that address in a browser. If the page is gone, delete the link or replace it with a working page on the same topic.'],
            'wordpress' => ['Edit the page in WordPress, click the link text, then either press the unlink icon or the pencil icon to paste a working address. Click Update.'],
        ], 'fix' => null],
        'missing_description' => ['steps' => [
            'generic' => ['Add <meta name="description" content="A one or two sentence summary of this page"> inside <head>.', 'Keep it about 120 to 155 characters and make it different on every page.'],
            'wordpress' => ['WordPress itself has no description field. Install Rank Math or Yoast SEO (Plugins, Add New), or ask your theme author to add one.'],
            'rank_math' => ['Edit the page, then Rank Math panel, Edit Snippet, Description. Type a one or two sentence summary and click Update.'],
            'yoast' => ['Edit the page, open the Yoast SEO box below the content (or the Yoast icon in the top bar), and on its SEO tab fill in the Meta description field with a one or two sentence summary. Click Update.'],
        ], 'fix' => null],
        'missing_h1' => ['steps' => [
            'generic' => ['Add one <h1>Main heading of the page</h1> near the top of the page content.', 'It should say what the page is about, in plain words.'],
            'wordpress' => ['Edit the page. In the editor, make the first heading a Heading block set to level H1 (click the heading, then the paragraph icon in the toolbar and choose H1). Many themes use the page title as the H1 automatically: if yours does not, ask the theme author. Click Update.'],
        ], 'fix' => null],
        'noindex' => ['steps' => [
            'generic' => ['If the page should be found in search, remove <meta name="robots" content="noindex"> from <head> (or the "X-Robots-Tag: noindex" header from the server).', 'If it is meant to be hidden (thank-you pages, internal pages), ignore this finding.'],
            'wordpress' => ['In WordPress go to Settings, Reading and make sure "Discourage search engines from indexing this site" is NOT ticked, then click Save Changes (the fix button, if shown, does this). When it is ticked, every page carries noindex.', 'Then check the page itself (see the SEO plugin steps) for a per-page noindex setting.'],
            'rank_math' => ['First check Settings, Reading: "Discourage search engines from indexing this site" must NOT be ticked (it puts noindex on every page; the fix button, if shown, unticks it).', 'Then edit the page, Rank Math panel, Advanced tab, Robots Meta: tick "Index" and untick "No Index". Click Update.'],
            'yoast' => ['First check Settings, Reading: "Discourage search engines from indexing this site" must NOT be ticked (it puts noindex on every page; the fix button, if shown, unticks it).', 'Then edit the page, Yoast SEO box, Advanced section, "Allow search engines to show this page in search results?" set to Yes. Click Update.'],
        ], 'fix' => ['action' => 'plugin_search_visibility', 'label' => 'Allow search engines on this site', 'needs' => 'site_fixes'], 'only_platform' => 'wordpress'],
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
            'wordpress' => ['Go to Appearance, Menus, tick the page under Pages, click Add to Menu, then Save Menu (block themes: Appearance, Editor, Navigation, then add a Page Link and Save). Or edit a related page and add a link to it.', 'To hide it instead, edit the page and set Status to Draft, then click Update.'],
        ], 'fix' => null],
        'title_length' => ['steps' => [
            'generic' => ['Rewrite the <title> so it is between {title_min} and {title_max} characters (the range set in Sitewright Settings, SEO scoring), main topic first.'],
            'rank_math' => ['Edit the page, Rank Math panel, Edit Snippet, Title. The counter shows the length. Click Update.'],
            'yoast' => ['Edit the page, Yoast SEO box, SEO title. The coloured bar below it shows the length. Click Update.'],
        ], 'fix' => null],
        'description_length' => ['steps' => [
            'generic' => ['Rewrite the meta description so it is between {meta_min} and {meta_max} characters (the range set in Sitewright Settings, SEO scoring).'],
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
            'wordpress' => ['Edit the page, click the link, press the pencil icon and paste the final address. Menu links: Appearance, Menus (block themes: Appearance, Editor, Navigation), select the item and change its URL. Click Update, Save Menu or Save.'],
        ], 'fix' => null],   // a redirect rule would only replace one redirect with another: the link itself has to change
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
        'heading_skip' => ['steps' => [
            'generic' => ['Open the page and look at its headings in order (H1, then H2, then H3 and so on). The Detail column names the first jump, such as "H2 then H4".', 'Change the lower heading to the next level (H4 becomes H3), or add the missing level in between.', 'Use headings for the outline of the page, not to make text bigger: use styling for that.'],
            'wordpress' => ['Edit the page. Click the heading named in the Detail column so the heading block is selected, then in the block toolbar use the "Change level" control (the H with a number) and pick the level one step below the heading above it. Do not use the paragraph icon: it turns the heading into plain text. Click Update.', 'If the heading is not a block (classic editor) or comes from the theme, a widget or a template part, edit it where it lives: in the classic editor use the Paragraph drop-down; for templates go to Appearance, Editor (block themes) or Appearance, Widgets.'],
        ], 'fix' => null],
        'social_tags_missing' => ['steps' => [
            'generic' => ['Add these tags inside <head>: <meta property="og:title" content="Page title">, <meta property="og:description" content="Short summary">, <meta property="og:image" content="https://yoursite.com/image.jpg"> and <meta name="twitter:card" content="summary_large_image">.', 'Use an image at least 1200 by 630 pixels. The Detail column lists which of the four are missing.'],
            'piwigo' => ['Piwigo cannot upload a plugin itself: unzip the Sitewright plugin from the Sitewright releases page and copy its folder sitewright into the plugins folder of the gallery on your server (it needs PHP 8.0 or newer). Then in Piwigo, Administration, Plugins, Installed, press Install and Activate on Sitewright.', 'In Piwigo, Administration, Plugins, Sitewright, tick seo_tags and press Save. Photo and album pages then get Open Graph and Twitter tags and structured data, only where a page does not have them already.', 'Copy the secret on that page into Sitewright (this site\'s gallery panel, Sitewright plugin), then run the audit again. The gallery\'s home page is not given these tags (a page listing many photos is not one photo or album), so this finding may stay for the home page alone.'],
            'wordpress' => ['WordPress adds no sharing tags itself. Install Rank Math or Yoast SEO (Plugins, Add New), switch on its social settings, then fill in the page\'s social image.', 'Or use the fix button if shown: it adds fallback tags for the whole site.'],
            'rank_math' => ['Go to Rank Math, Titles & Meta, Global Meta and set a default Open Graph Thumbnail (the share image used when a page has none).', 'For one page: edit it, open the Rank Math box, Social tab, and set the Facebook and Twitter title, description and image. Click Update.'],
            'yoast' => ['Go to Yoast SEO, Settings, Site features and make sure the Open Graph and X card features are on. Then set a default social image in Yoast SEO, Settings (the Social screen, or use the search box in Yoast settings for "image" if you cannot find it).', 'For one page: edit it, Yoast SEO box, Social tab, set the image, title and description. Click Update.'],
        ], 'fix' => ['action' => 'plugin_social', 'label' => 'Add fallback social tags', 'needs' => 'site_fixes'], 'only_seo_plugin' => 'none'],
        'mixed_content' => ['steps' => [
            'generic' => ['Open the page, find each address in the Detail column that starts with http:// and change it to https://. If the other site does not support https, host the file yourself.', 'Look in the page content, the theme, and any custom code or plugin that adds scripts and styles.'],
            'wordpress' => ['Edit the page, click the image or embed and replace its http:// address with https:// (or re-insert it from the Media Library). Click Update.', 'Go to Settings, General and make sure both addresses start with https://. A plugin such as Better Search Replace can change old http:// addresses to https:// in the database (take a backup first).', 'Use the fix button if shown: it tells browsers to upgrade insecure requests for the whole site.'],
        ], 'fix' => ['action' => 'plugin_upgrade_insecure', 'label' => 'Upgrade insecure requests', 'needs' => 'site_fixes', 'https_only' => true]],
        'canonical_multiple' => ['steps' => [
            'generic' => ['View the page source and search for rel="canonical". Keep one line with the full address of the page and delete the others.', 'Usually a theme and an SEO plugin both add one: turn off the one that is not needed.'],
            'wordpress' => ['Deactivate plugins one at a time in Plugins, Installed Plugins, re-checking the page after each, to find which adds the second canonical. Keep only one SEO plugin active.'],
            'rank_math' => ['Rank Math adds the canonical itself. Make sure no other SEO plugin, and no custom code in Appearance, Theme File Editor, header.php, also prints one. Per page: Rank Math panel, Advanced tab, Canonical URL.'],
            'yoast' => ['Yoast SEO adds the canonical itself. Make sure no other SEO plugin, and no custom code in Appearance, Theme File Editor, header.php, also prints one. Per page: Yoast SEO box, Advanced, Canonical URL.'],
        ], 'fix' => null],
        'canonical_offsite' => ['steps' => [
            'generic' => ['If this page really is a copy of a page on another site, ignore this finding.', 'Otherwise change <link rel="canonical"> to the full address of this page itself.'],
            'wordpress' => ['Edit the page and look in the SEO plugin\'s Canonical URL field (see the SEO plugin steps). Clear it to use the page\'s own address, then click Update.'],
            'rank_math' => ['Edit the page, Rank Math panel, Advanced tab, Canonical URL: clear it (or paste this page\'s own address). Click Update.'],
            'yoast' => ['Edit the page, Yoast SEO box, Advanced section, Canonical URL: clear it (or paste this page\'s own address). Click Update.'],
        ], 'fix' => null],
        'image_no_dimensions' => ['steps' => [
            'generic' => ['Add width="800" height="600" (the real pixel size of the image) to each <img> tag, and let CSS scale it down with max-width: 100%.'],
            'wordpress' => ['WordPress adds sizes to images inserted from the Media Library. Remove and re-insert an image that lacks them (edit the page, click the image, Replace, Media Library). Click Update.', 'For images in your theme or a page builder, ask the author to output the width and height attributes.'],
        ], 'fix' => null],
        'image_not_lazy' => ['steps' => [
            'generic' => ['Add loading="lazy" to every <img> tag except the first one or two at the top of the page.'],
            'wordpress' => ['WordPress 5.5 and newer adds loading="lazy" by itself. If images lack it, a plugin or theme is removing it: check the lazy-loading settings of your caching or image plugin (WP Rocket: Settings, Media, LazyLoad; LiteSpeed Cache: Page Optimization, Media Settings, Lazy Load Images) and switch it on.'],
        ], 'fix' => null],
        'page_heavy' => ['steps' => [
            'generic' => ['Save the page source and look for what takes the room: inline scripts and styles, huge menus, repeated blocks, embedded base64 images.', 'Move scripts and styles into files, remove unused sections, and split very long pages.'],
            'wordpress' => ['Deactivate page-builder add-ons and plugins you do not use, and check the page for pasted content from Word (it carries a lot of hidden markup). Use Paste as plain text (Ctrl+Shift+V).', 'Split very long pages into several pages. Turn on "Minify HTML" in your caching plugin.'],
        ], 'fix' => null],
        'schema_invalid' => ['steps' => [
            'generic' => ['Copy the content of the <script type="application/ld+json"> block into a JSON checker (the Schema.org validator at validator.schema.org works) and fix what it flags, usually a missing comma, a stray quote or a trailing comma.'],
            'wordpress' => ['If you pasted the block by hand (in a custom HTML block or theme code), edit the page and correct it, then click Update. If a plugin produces it, update that plugin or deactivate it and tell its author.'],
            'rank_math' => ['Edit the page, Rank Math panel, Schema tab: open the schema type listed, check each field, and click Update. Remove any hand-pasted JSON-LD from Custom Schema.'],
            'yoast' => ['Edit the page, Yoast SEO box, Schema tab: check the page type and article type. Yoast produces valid markup by itself, so remove any hand-pasted JSON-LD from the page or theme.'],
        ], 'fix' => null],
        'schema_missing_fields' => ['steps' => [
            'generic' => ['Add each field named in the Detail column to the structured data of that type (for an Article: headline, image, datePublished, author). Then re-test the page in Google\'s Rich Results Test.'],
            'wordpress' => ['Edit the page and set the missing items first (a featured image, an author, a title), then update the SEO plugin\'s schema (see the plugin steps).'],
            'rank_math' => ['Edit the page, Rank Math panel, Schema tab, click the schema type and fill in the fields named in the Detail column. For a business, also go to Rank Math, Titles & Meta, Local SEO. Click Update.'],
            'yoast' => ['Edit the page, Yoast SEO box, Schema tab, and set the page type. For the organisation, go to Yoast SEO, Settings, Site representation. Set a featured image and author on posts. Click Update.'],
        ], 'fix' => null],
        'hreflang_bad_code' => ['steps' => [
            'generic' => ['Change each wrong hreflang value to a language code like en or fr, optionally with a region (en-GB, fr-CA) or script (zh-Hans), or to x-default.', 'Use a hyphen, not an underscore, and a two-letter region (not a country name).'],
            'wordpress' => ['Hreflang comes from your multilingual plugin. In the plugin\'s language settings, check that each language\'s code is a valid code such as en-US or fr (the plugin\'s documentation lists where it is set), and fix the one named in the Detail column. Then clear your caches.'],
        ], 'fix' => null],
        'hreflang_no_self' => ['steps' => [
            'generic' => ['Add a <link rel="alternate" hreflang="xx" href="..."> line for this page itself (its own language and address) alongside the lines for its translations.', 'Every page in the set must list the whole set, including itself.'],
            'wordpress' => ['In your multilingual plugin, make sure this page is linked with its translations and that the plugin\'s hreflang output is on (check the plugin\'s documentation for the setting). Then clear your caches.'],
        ], 'fix' => null],
        'hreflang_no_x_default' => ['steps' => [
            'generic' => ['Add <link rel="alternate" hreflang="x-default" href="https://yoursite.com/"> pointing to the page that should show for visitors whose language you do not cover (often your main language version).'],
            'wordpress' => ['Many multilingual plugins add x-default by themselves for the default language. If yours does not, check the plugin\'s documentation for an x-default or hreflang setting, or add the line through your SEO plugin if it supports it. Then clear your caches.'],
        ], 'fix' => null],
        'redirect_chain' => ['steps' => [
            'generic' => ['The Detail column shows the steps in order (first address, then each stop, last the final page). Change the redirect on the FIRST address so it goes straight to the LAST one.', 'Also update links that still point at the first address (see the redirected links finding).'],
            'wordpress' => ['If you use a redirect plugin (Redirection, or the redirects screen of your SEO plugin), edit the redirect for the first address and set its target to the final address shown in the Detail column. Click Save.', 'If the steps come from http to https or from www to non-www, ask your host to make the server send visitors to the final form in one step.'],
        ], 'fix' => self::REDIRECT],
        'redirect_loop' => ['steps' => [
            'generic' => ['Open the address in a private browser window: it never settles on a page. Find the redirect rules that send it around in a circle (your host\'s redirect settings, the .htaccess file, or a redirect plugin) and delete or correct the one that sends visitors back.'],
            'wordpress' => ['Deactivate redirect plugins one at a time (Plugins, Installed Plugins) and re-open the address after each to find the cause. A common cause is an http-to-https or www setting that fights another redirect: in Settings, General make sure both addresses use the same form (https, with or without www) your site really uses.'],
        ], 'fix' => null],
        'canonical_broken' => ['steps' => [
            'generic' => ['The Detail column names the canonical address and the error it gives. Change the page\'s <link rel="canonical"> to a page that works, usually the page\'s own address.'],
            'wordpress' => ['Edit the page and look for a Canonical URL field in the SEO plugin (see the plugin steps). Clear it to use the page\'s own address, or paste a working address. Click Update.'],
            'rank_math' => ['Edit the page, Rank Math panel, Advanced tab, Canonical URL: clear it or paste a working address. Click Update.'],
            'yoast' => ['Edit the page, Yoast SEO box, Advanced section, Canonical URL: clear it or paste a working address. Click Update.'],
        ], 'fix' => null],
        'canonical_redirects' => ['steps' => [
            'generic' => ['Change the page\'s <link rel="canonical"> to the final address named in the Detail column, so it does not go through a redirect.'],
            'wordpress' => ['Edit the page and set the SEO plugin\'s Canonical URL field to the final address (or clear it to use the page\'s own address). Click Update.'],
            'rank_math' => ['Edit the page, Rank Math panel, Advanced tab, Canonical URL: paste the final address, then click Update.'],
            'yoast' => ['Edit the page, Yoast SEO box, Advanced section, Canonical URL: paste the final address, then click Update.'],
        ], 'fix' => null],
        'canonical_noindex' => ['steps' => [
            'generic' => ['The canonical page named in the Detail column asks search engines not to list it, which contradicts the canonical. Either point this page\'s canonical at itself, or remove the noindex from the canonical page.'],
            'wordpress' => ['Edit this page and clear the SEO plugin\'s Canonical URL field, or edit the target page and allow indexing (see the "noindex" finding for the steps). Click Update.'],
            'rank_math' => ['Edit the target page, Rank Math panel, Advanced tab, Robots Meta: tick "Index". Or clear Canonical URL on this page. Click Update.'],
            'yoast' => ['Edit the target page, Yoast SEO box, Advanced section, allow search engines to show it. Or clear Canonical URL on this page. Click Update.'],
        ], 'fix' => null],
        'hreflang_no_return' => ['steps' => [
            'generic' => ['The Detail column names a translation that does not list this page back. Open that page and add a <link rel="alternate" hreflang="xx" href="..."> line for this page.', 'Every page of a language set must list all the others, and itself.'],
            'wordpress' => ['In your multilingual plugin, make sure both pages are linked to each other as translations of the same page, and that its hreflang output is on (see the plugin\'s documentation). Then clear your caches.'],
        ], 'fix' => null],
        'sitemap_missing' => ['steps' => [
            'generic' => ['Create an XML sitemap listing your pages (your site builder or SEO tool usually has a switch for it), publish it at /sitemap.xml, and add a line "Sitemap: https://yoursite.com/sitemap.xml" to robots.txt.'],
            'piwigo' => ['Piwigo cannot upload a plugin itself: unzip the Sitewright plugin from the Sitewright releases page and copy its folder sitewright into the plugins folder of the gallery on your server (it needs PHP 8.0 or newer). Then in Piwigo, Administration, Plugins, Installed, press Install and Activate on Sitewright.', 'In Piwigo, Administration, Plugins, Sitewright, tick sitemap and press Save. The image sitemap is then at the address shown on that page.', 'Add the line Sitemap: followed by that address to the gallery\'s robots.txt (a plain file in the folder that holds Piwigo\'s index.php; Piwigo makes none). Search engines only trust a sitemap kept under /plugins/sitewright/ for pages under that folder unless robots.txt lists it or you submit it in Google Search Console, so this line (or the Search Console submission) is what makes it count. Then run the audit again.'],
            'wordpress' => ['WordPress creates /wp-sitemap.xml by itself. If it is missing, a plugin or the setting "Discourage search engines from indexing this site" (Settings, Reading) turned it off: untick that setting and click Save Changes, then check /wp-sitemap.xml in your browser.', 'If it is still missing, deactivate plugins one at a time to find the one that removes it, or install an SEO plugin that makes a sitemap.'],
            'rank_math' => ['Go to Rank Math, Sitemap Settings and turn the sitemap on. Click Save Changes, then open /sitemap_index.xml in your browser to check.'],
            'yoast' => ['Go to Yoast SEO, Settings, Site features and turn on XML sitemaps. Click Save changes, then open /sitemap_index.xml in your browser to check.'],
        ], 'fix' => null],
        'sitemap_error' => ['steps' => [
            'generic' => ['Open the address named in the Page column. If the page is gone, remove it from the sitemap (or restore it). If your sitemap is made automatically, unpublish or delete the page so it drops out.'],
            'wordpress' => ['Edit or trash the page in Pages (or Posts); the sitemap updates by itself. If a plugin builds the sitemap, clear its cache afterwards.'],
        ], 'fix' => null],
        'sitemap_redirects' => ['steps' => [
            'generic' => ['Replace the address in the sitemap with the final address named in the Detail column. A sitemap should list only addresses that load directly.'],
            'wordpress' => ['Sitemaps made by WordPress or an SEO plugin list each page\'s own address. If the page address changed, open Settings, Permalinks and click Save Changes, then clear the sitemap cache of your SEO plugin if it has one.'],
        ], 'fix' => null],
        'sitemap_noindex' => ['steps' => [
            'generic' => ['Decide: if the page should appear in search, remove its noindex (see the "noindex" finding). If it should stay hidden, remove it from the sitemap.'],
            'wordpress' => ['Edit the page and check its SEO plugin settings for a noindex option, then click Update. To keep it hidden, set the plugin to leave it out of the sitemap, or make the page a draft.'],
            'rank_math' => ['Edit the page, Rank Math panel, Advanced tab, Robots Meta: either tick "Index", or leave "No Index" and Rank Math leaves the page out of the sitemap by itself. Click Update.'],
            'yoast' => ['Edit the page, Yoast SEO box, Advanced section: either allow the page in search results, or leave it hidden and Yoast leaves it out of the sitemap by itself. Click Update.'],
        ], 'fix' => null],
        'sitemap_blocked' => ['steps' => [
            'generic' => ['Open robots.txt (yoursite.com/robots.txt) and find the Disallow line that covers the page named in the Page column. Remove or narrow that line, or remove the page from the sitemap if it should stay private.'],
            'wordpress' => ['If you do not edit robots.txt by hand, an SEO plugin or the setting Settings, Reading, "Discourage search engines" may be responsible. Check both; your SEO plugin has a robots.txt editor in its tools or settings.'],
        ], 'fix' => null],
        'indexable_not_in_sitemap' => ['steps' => [
            'generic' => ['Add the page to the sitemap, or check why your sitemap tool leaves it out (often a setting that excludes a type of page or a single page).'],
            'wordpress' => ['Check that the page is published (not a draft). If a plugin builds your sitemap, look in its sitemap settings for a content type or page that is excluded, then clear its cache.'],
            'rank_math' => ['Go to Rank Math, Sitemap Settings and check that this content type is included, and that the page has no "Exclude from sitemap" setting on in its Advanced tab.'],
            'yoast' => ['Go to Yoast SEO, Settings, and check that this content type is shown in search results (which also puts it in the sitemap), then check the page\'s own Advanced settings.'],
        ], 'fix' => null],
        'robots_blocks_all' => ['steps' => [
            'generic' => ['Open yoursite.com/robots.txt in a browser. If it has "User-agent: *" followed by "Disallow: /", delete that Disallow line (or change it to "Disallow:" with nothing after it). This usually happens when a development or staging setting was left on.', 'The file is either a real file in the site\'s main folder (change it with your host\'s file manager or FTP) or made by your site builder or SEO tool (change it in its robots.txt setting).'],
            'wordpress' => ['Open yoursite.com/robots.txt in a browser to see the rule. WordPress itself no longer writes "Disallow: /", so it comes from one of these places.', 'A real robots.txt file in the site\'s main folder (next to wp-config.php): open your host\'s file manager or FTP, and edit or delete that file.', 'A robots.txt edited in your SEO plugin: Rank Math, General Settings, Edit robots.txt; Yoast SEO, Tools, File editor; other SEO plugins have a similar robots.txt setting. Remove the "Disallow: /" line there and save.', 'Your host\'s staging or "maintenance" feature, or a staging, coming-soon or maintenance plugin: switch it off for the live site. If you are not sure which one it is, ask your host.'],
        ], 'fix' => null],
        'robots_missing_sitemap' => ['steps' => [
            'generic' => ['Add a line "Sitemap: https://yoursite.com/sitemap.xml" (your real sitemap address) to the end of robots.txt.'],
            'piwigo' => ['Tick sitemap in Piwigo, Administration, Plugins, Sitewright, and press Save, so the sitemap exists.', 'Piwigo makes no robots.txt itself. In the folder that holds Piwigo\'s index.php, create or edit the plain file robots.txt and add one line: Sitemap: followed by the sitemap address shown on that plugin page.', 'Run the audit again.'],
            'wordpress' => ['WordPress adds this line by itself unless a plugin or a real robots.txt file replaces it. Check your SEO plugin\'s robots.txt editor, or use the fix button if shown.'],
        ], 'fix' => ['action' => 'plugin_robots_sitemap', 'label' => 'Add the sitemap to robots.txt', 'needs' => 'site_fixes']],
        'hdr_hsts' => ['steps' => [
            'generic' => ['Make sure the whole site works on https:// first, because HSTS is hard to undo: browsers remember it for months.', 'In your host\'s control panel, or the server settings, add the header: Strict-Transport-Security: max-age=31536000', 'If your site is behind Cloudflare, open the Cloudflare dashboard, SSL/TLS, Edge Certificates, and turn on HTTP Strict Transport Security (HSTS).'],
            'wordpress' => ['Make sure every page loads on https:// first, because HSTS is hard to undo: browsers remember it for months.', 'Use the fix button if shown (it adds the header from the Sitewright plugin), or ask your host to add: Strict-Transport-Security: max-age=31536000', 'A security plugin you already use may have an HSTS option; look in its settings for "HSTS" or "Strict Transport Security".'],
        ], 'fix' => ['action' => 'plugin_headers', 'label' => 'Add the Strict-Transport-Security (HSTS) header', 'needs' => 'site_fixes', 'confirm' => true, 'https_only' => true]],
        'hdr_nosniff' => ['steps' => [
            'generic' => ['Add the response header X-Content-Type-Options: nosniff in your host\'s control panel or server settings.', 'On Apache add to .htaccess: Header set X-Content-Type-Options "nosniff". On nginx add: add_header X-Content-Type-Options "nosniff" always;', 'Behind Cloudflare, add it with a Transform Rule (Rules, Transform Rules, Modify Response Header).'],
            'wordpress' => ['Use the fix button if shown, or ask your host to add the header X-Content-Type-Options: nosniff.', 'Or add this line to the .htaccess file in the site\'s main folder (Apache hosting): Header set X-Content-Type-Options "nosniff"'],
        ], 'fix' => ['action' => 'plugin_headers', 'label' => 'Add the X-Content-Type-Options header', 'needs' => 'site_fixes']],
        'hdr_frame' => ['steps' => [
            'generic' => ['Add the response header X-Frame-Options: SAMEORIGIN in your host\'s control panel or server settings (use DENY if nothing should ever embed your pages).', 'On Apache add to .htaccess: Header always set X-Frame-Options "SAMEORIGIN". On nginx add: add_header X-Frame-Options "SAMEORIGIN" always;', 'Alternatively send Content-Security-Policy: frame-ancestors \'self\'.'],
            'wordpress' => ['Use the fix button if shown, or ask your host to add the header X-Frame-Options: SAMEORIGIN.', 'Or add to the .htaccess file in the site\'s main folder (Apache hosting): Header always set X-Frame-Options "SAMEORIGIN"'],
        ], 'fix' => ['action' => 'plugin_headers', 'label' => 'Add the X-Frame-Options header', 'needs' => 'site_fixes']],
        'hdr_referrer' => ['steps' => [
            'generic' => ['Add the response header Referrer-Policy: strict-origin-when-cross-origin in your host\'s control panel or server settings.', 'On Apache add to .htaccess: Header set Referrer-Policy "strict-origin-when-cross-origin". On nginx add: add_header Referrer-Policy "strict-origin-when-cross-origin" always;'],
            'wordpress' => ['Use the fix button if shown, or ask your host to add the header Referrer-Policy: strict-origin-when-cross-origin.', 'Or add to the .htaccess file in the site\'s main folder (Apache hosting): Header set Referrer-Policy "strict-origin-when-cross-origin"'],
        ], 'fix' => ['action' => 'plugin_headers', 'label' => 'Add the Referrer-Policy header', 'needs' => 'site_fixes']],
        'cert_expiring' => ['steps' => [
            'generic' => ['Log in to your hosting control panel and look for "SSL/TLS", "Let\'s Encrypt" or "Free SSL". Choose Renew (or Reissue) for this domain.', 'If your host renews automatically but the date is still close, ask their support to run the renewal now.', 'If the site is behind Cloudflare, check SSL/TLS, Edge Certificates in the Cloudflare dashboard, and check the certificate on your own server too.', 'If you bought the certificate, renew it with the company you bought it from and install the new files.'],
        ], 'fix' => null],
        'cert_invalid' => ['steps' => [
            'generic' => ['Open the site in a browser and click the padlock or warning next to the address to see the reason (expired, wrong name, or incomplete).', 'In your hosting control panel (SSL/TLS or Let\'s Encrypt) issue a new free certificate that includes both yoursite.com and www.yoursite.com.', 'If it says the chain is incomplete, install the "full chain" or "bundle" file your certificate provider gives you, not only the single certificate.', 'If the site is behind Cloudflare, set SSL/TLS mode to Full (strict) only after the origin server has a valid certificate.'],
        ], 'fix' => null],
        'host_php_fatal' => ['steps' => [
            'generic' => ['Open Hosting, From your host, and press Read PHP errors to see which file and line crash.', 'Fatal errors after an update are usually a plugin or theme: rename that plugin\'s folder in the file manager to switch it off, or restore the last backup.', 'Ask the host to raise the PHP memory limit if the message says memory was exhausted.'],
        ], 'fix' => null],
        'host_probe_open' => ['steps' => [
            'generic' => ['Open the address named in the Detail column in a browser. If it shows a real file (settings, backup, database dump or login), delete it or block it in .htaccess or Cloudflare.', 'Move backups and settings out of the website\'s public folder.', 'If it is a normal login page, protect it with a strong password and two-step sign-in.'],
        ], 'fix' => null],
        'host_backup_old' => ['steps' => [
            'generic' => ['Turn on the host\'s automatic backups (cPanel: Backup or JetBackup), or a backup plugin that saves to another place.', 'Keep at least one copy somewhere other than this server, and test a restore once.'],
        ], 'fix' => null],
        'host_disk_full' => ['steps' => [
            'generic' => ['In Hosting, From your host, press Measure folders to see what takes the space.', 'Delete old backups, unused plugins and themes, cache folders and big log files such as error_log.', 'Or ask the host for a larger plan.'],
        ], 'fix' => null],
        'cf_ssl_weak' => ['steps' => [
            'generic' => ['First make sure the host has a valid certificate (Certificates page, Certificate on the host).', 'Then in Cloudflare, SSL/TLS, set the encryption mode to Full (strict).'],
        ], 'fix' => null],
        'cf_ssl_not_strict' => ['steps' => [
            'generic' => ['Check on the Certificates page that the host certificate renews by itself.', 'Then press Switch Cloudflare to Full (strict) in the same block (you can undo it).'],
        ], 'fix' => null],
        'image_too_large' => ['steps' => [
            'generic' => ['Open the image in any editor (for example the free squoosh.app website) and save it at the size it is shown on the page, not larger.', 'Save photos as WebP or high-quality JPEG; the file is often 70 percent smaller.', 'Upload the smaller file in place of the old one.'],
            'wordpress' => ['Go to Media, Library, click the image, press Edit Image, and use Scale Image to shrink it (for example to 1600 pixels wide). Click Scale, then Save.', 'Or use an image plugin that compresses uploads and converts them to WebP, such as ShortPixel, Imagify or EWWW Image Optimizer. Set it to optimise existing images too.', 'Also check the picture is not inserted at "Full size" when a smaller size would do.'],
        ], 'fix' => null],
        'og_image_broken' => ['steps' => [
            'generic' => ['Open the og:image address from the Detail column in a browser. If it shows an error, upload the picture again or choose another.', 'Set the page\'s social sharing image (the og:image tag) to an address that opens, ideally 1200 by 630 pixels.'],
            'wordpress' => ['Edit the page and check the Featured Image: set one that exists in Media, Library.', 'If an SEO plugin sets a separate social image, open its social settings for the page and choose the picture again.'],
            'rank_math' => ['Edit the page, open the Rank Math panel, Social tab, Facebook, and choose the Thumbnail again. Click Update.'],
            'yoast' => ['Edit the page, Yoast SEO box, Social tab, and choose the image again. Click Update.'],
        ], 'fix' => null],
        'cwv_lcp' => ['steps' => [
            'generic' => ['Compress and resize the large image at the top of the page, and do not lazy-load it.', 'Turn on page caching and a CDN so the server answers fast.', 'Remove or delay scripts and styles that block the first paint (sliders, chat widgets, many fonts).', 'Run the page through pagespeed.web.dev to see which element is the largest and what holds it back.'],
            'wordpress' => ['Check the top image of the page is a compressed file, not the original upload (see the image size steps).', 'Use a caching plugin (for example WP Rocket, LiteSpeed Cache or W3 Total Cache) and turn on its page cache and file optimisation options.', 'Deactivate plugins you do not need and use pagespeed.web.dev to find the slow element.'],
        ], 'fix' => null],
        'cwv_cls' => ['steps' => [
            'generic' => ['Give every image, video and embed fixed width and height attributes so space is kept for it.', 'Reserve space for ads, cookie banners and late-loading widgets.', 'Avoid inserting content above what the visitor is already reading.'],
            'wordpress' => ['WordPress adds image sizes by itself for images in the editor; check your theme or page builder is not removing them.', 'Reserve space for banners and pop-ups in their plugin settings (a fixed height), and check fonts: choose "swap" or load fonts locally.'],
        ], 'fix' => null],
        'cwv_inp' => ['steps' => [
            'generic' => ['Remove or delay JavaScript that is not needed (chat widgets, tracking scripts, sliders).', 'Break up heavy scripts, or load them only after the first click or scroll.', 'Test the page on a phone and note which button or menu feels slow, then look at what script it runs.'],
            'wordpress' => ['Deactivate plugins that add scripts to every page but are not needed, one at a time, and test again.', 'In your caching plugin, turn on "delay JavaScript execution" and test the site carefully afterwards.'],
        ], 'fix' => null],
    ];

    /**
     * @param array{platform?:?string,seo_plugin?:?string,connected?:bool,features?:array<string,bool>,role?:string,plugin_version?:?string,https?:bool} $ctx
     * @return array{steps:list<string>,fix:?array{action:string,label:string,available:bool,why_not:?string}}
     */
    public static function for(string $code, array $ctx): array
    {
        $e = (self::$extra + self::CATALOG)[$code] ?? null;
        if ($e === null) { return ['steps' => [], 'fix' => null]; }
        $plugin = $ctx['seo_plugin'] ?? null;
        $platform = strtolower((string)($ctx['platform'] ?? ''));
        // the steps key is one of five known names, never a raw string from the site
        $key = in_array($plugin, ['rank_math', 'yoast'], true) && isset($e['steps'][$plugin]) ? $plugin : ($platform === 'piwigo' && isset($e['steps']['piwigo']) ? 'piwigo' : ($platform === 'wordpress' && isset($e['steps']['wordpress']) ? 'wordpress' : 'generic'));
        $steps = array_map([self::class, 'fill'], $e['steps'][$key]);
        $fix = $key === 'piwigo' ? null : ($e['fix'] ?? null);   // the one-press fixes talk to the WordPress plugin
        if ($fix !== null && isset($e['only_seo_plugin']) && $plugin !== $e['only_seo_plugin']) { $fix = null; }
        if ($fix !== null && isset($e['only_platform']) && $platform !== '' && $platform !== $e['only_platform']) { $fix = null; }   // unknown platform: a connected plugin means WordPress
        if ($fix === null) { return ['steps' => $steps, 'fix' => null]; }
        $role = (string)($ctx['role'] ?? 'viewer');
        $why = null;
        if (empty($ctx['connected'])) { $why = 'Connect the WordPress plugin first'; }
        elseif (($fix['needs'] ?? '') === 'site_fixes' && version_compare((string)($ctx['plugin_version'] ?? '') ?: '0', self::FIXES_MIN_VERSION, '<')) { $why = self::UPDATE_PLUGIN; }
        elseif (!empty($fix['https_only']) && ($ctx['https'] ?? true) === false) { $why = 'This site is not served over https, so this fix would break it'; }
        elseif (($fix['needs'] ?? '') === 'site_fixes' && empty($ctx['features']['site_fixes'])) { $why = "The site owner has not ticked 'Site fixes' in WordPress, Settings, Sitewright"; }
        elseif ((Accounts::ROLES[$role] ?? 0) < Accounts::ROLES['editor']) { $why = 'Your role cannot make changes'; }
        return ['steps' => $steps, 'fix' => ['action' => $fix['action'], 'label' => $fix['label'], 'available' => $why === null, 'why_not' => $why] + (empty($fix['confirm']) ? [] : ['confirm' => true])];
    }

    /** Placeholders in step texts that come from the settings ({title_min} and so on), filled in when the steps are shown. */
    private static function fill(string $step): string
    {
        return str_contains($step, '{') ? strtr($step, ['{title_min}' => (string)Config::get('seo.title_min'), '{title_max}' => (string)Config::get('seo.title_max'), '{meta_min}' => (string)Config::get('seo.meta_min'), '{meta_max}' => (string)Config::get('seo.meta_max')]) : $step;
    }

    /** The context for one site (0 or unknown: nothing known, no plugin). @return array{platform:?string,seo_plugin:?string,connected:bool,features:array<string,bool>,role:string,https:bool,plugin_version:?string} */
    public static function contextFor(int $siteId, string $role): array
    {
        $ctx = ['platform' => null, 'seo_plugin' => null, 'connected' => false, 'features' => [], 'role' => $role, 'https' => false, 'plugin_version' => null];   // features: the consent map from the site's last sync; unknown (never synced) counts as nothing ticked
        if ($siteId <= 0) { return $ctx; }
        $db = Database::getInstance();
        $s = $db->fetchOne('SELECT * FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $siteId]);   // *, not a column list: before migration 036 there is no features column, which then means nothing ticked
        $ctx['connected'] = $s !== null && (int)$s['sync_enabled'] === 1 && (string)$s['secret_enc'] !== '';
        if ($s === null) { return $ctx; }
        $ctx['https'] = strtolower((string)parse_url((string)$s['base_url'], PHP_URL_SCHEME)) === 'https';
        $ctx['plugin_version'] = ($s['plugin_version'] ?? null) === null ? null : (string)$s['plugin_version'];
        $f = ($s['features'] ?? null) === null ? null : json_decode((string)$s['features'], true);
        if (is_array($f)) { foreach ($f as $k => $v) { if ($v === true) { $ctx['features'][(string)$k] = true; } } }
        $p = $db->fetchOne('SELECT value, found FROM `' . $db->t('site_profile') . "` WHERE site_id = :s AND field = 'platform'", ['s' => $siteId]);
        $ctx['platform'] = $p === null ? null : ((string)($p['value'] ?? '') !== '' ? (string)$p['value'] : ((string)($p['found'] ?? '') ?: null));
        $r = $db->fetchOne('SELECT data FROM `' . $db->t('site_remote') . "` WHERE site_id = :s AND kind = 'seo' AND state = 'ok'", ['s' => $siteId]);
        $d = $r === null ? null : json_decode((string)$r['data'], true);
        $ctx['seo_plugin'] = is_array($d) && is_string($d['plugin'] ?? null) ? $d['plugin'] : null;
        return $ctx;
    }
}
