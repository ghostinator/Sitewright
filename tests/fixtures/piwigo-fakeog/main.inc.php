<?php
/*
Plugin Name: Fake Open Graph
Version: 1.0.0
Description: Test fixture: another plugin that already prints Open Graph and an ImageObject, to prove the Sitewright plugin does not print them twice.
*/
defined('PHPWG_ROOT_PATH') or die('Hacking attempt!');
add_event_handler('loc_end_page_header', function () {
    global $template;
    $template->append('head_elements', '<meta property="og:title" content="THEIRS"><script type="application/ld+json">{"@context":"https://schema.org","@type":"ImageObject","name":"THEIRS"}</script>');
});
