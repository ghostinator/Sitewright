<?php
use Sitewright\Core\{Config, Crawler, Settings};

// Links that do something (share, add to cart, sign-in) and the /checkout/ link each have an on/off setting.
$set = fn (bool $actions, bool $checkout) => Config::set('crawl', ['skip_action_links' => $actions, 'skip_checkout_links' => $checkout]);
$action = ['https://s.example/?share=twitter', 'https://s.example/shop/?add-to-cart=3', 'https://s.example/wp-login.php?action=logout', 'https://s.example/wp-admin/', 'https://s.example/p/?replytocom=4'];
$checkout = ['https://s.example/checkout/', 'https://s.example/checkout', 'https://s.example/Checkout/order-received/12/', 'https://s.example/checkout/?x=1'];
$pages = ['https://s.example/', 'https://s.example/shop/checkout-tips/', 'https://s.example/blog/checkout/', 'https://s.example/checkouts/', 'https://s.example/cart/'];

test('both are skipped by default; each can be turned off alone; ordinary pages (even ones with "checkout" elsewhere in the address) are never skipped', function () use ($set, $action, $checkout, $pages) {
    ok(Config::get('crawl.skip_action_links') === true && Config::get('crawl.skip_checkout_links') === true, 'on by default');
    $set(true, true);
    foreach (array_merge($action, $checkout) as $u) { ok(Crawler::isActionLink($u), "should skip $u"); }
    foreach ($pages as $u) { ok(!Crawler::isActionLink($u), "must not skip $u"); }
    $set(true, false);
    foreach ($action as $u) { ok(Crawler::isActionLink($u), "still skip $u"); } foreach ($checkout as $u) { ok(!Crawler::isActionLink($u), "now follow $u"); }
    $set(false, true);
    foreach ($action as $u) { ok(!Crawler::isActionLink($u), "now follow $u"); } foreach ($checkout as $u) { ok(Crawler::isActionLink($u), "still skip $u"); }
    $set(false, false);
    foreach (array_merge($action, $checkout, $pages) as $u) { ok(!Crawler::isActionLink($u), "nothing skipped: $u"); }
    $set(true, true);
});

test('both are on the Settings page as on/off switches that an administrator can change', function () {
    $def = Settings::registry();
    foreach (['crawl.skip_action_links', 'crawl.skip_checkout_links'] as $k) { ok(isset($def[$k]) && $def[$k]['type'] === 'bool', $k); eq($def[$k]['group'], 'crawl'); }
    ok(isset($def['updates.ignore_plugins']) && $def['updates.ignore_plugins']['type'] === 'list');
});
