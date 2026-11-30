<?php
define('PHPWG_ROOT_PATH', './'); $conf = array();
function add_event_handler() {} function register_shutdown_function_stub() {}
require '/app/agent/piwigo/sitewright/main.inc.php';
echo defined('SITEWRIGHT_PIWIGO_VERSION') ? "loaded\n" : "skipped\n";
