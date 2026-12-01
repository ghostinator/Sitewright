<?php
defined('PHPWG_ROOT_PATH') or die('Hacking attempt!');

/** Install, update and remove: the plugin's own tables and settings, nothing else. Deactivating changes nothing stored (the hooks simply stop running). */
class sitewright_maintain extends PluginMaintain
{
    public function install($plugin_version, &$errors = array())
    {
        if (PHP_VERSION_ID < 80000) { $errors[] = 'The Sitewright plugin needs PHP 8.0 or newer; this gallery runs PHP ' . PHP_VERSION . '. Ask your host to move the gallery to PHP 8.'; return; }
        $p = $GLOBALS['prefixeTable'];
        pwg_query('CREATE TABLE IF NOT EXISTS `' . $p . 'sitewright_nonce` (`k` CHAR(40) NOT NULL, `expires` INT UNSIGNED NOT NULL, PRIMARY KEY (`k`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        pwg_query('CREATE TABLE IF NOT EXISTS `' . $p . 'sitewright_redirect` (`key_hash` CHAR(40) NOT NULL, `source` VARCHAR(1000) NOT NULL, `target` VARCHAR(1000) NOT NULL, `type` SMALLINT UNSIGNED NOT NULL, PRIMARY KEY (`key_hash`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        pwg_query('CREATE TABLE IF NOT EXISTS `' . $p . 'sitewright_noindex` (`id` INT UNSIGNED NOT NULL AUTO_INCREMENT, `pattern` VARCHAR(300) NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        pwg_query('CREATE TABLE IF NOT EXISTS `' . $p . 'sitewright_undo` (`id` INT UNSIGNED NOT NULL AUTO_INCREMENT, `batch` CHAR(32) NOT NULL, `image_id` INT UNSIGNED NOT NULL, `changes` TEXT NOT NULL, `created` DATETIME NOT NULL, PRIMARY KEY (`id`), KEY `batch` (`batch`, `image_id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        pwg_query('CREATE TABLE IF NOT EXISTS `' . $p . 'sitewright_404` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT, `uri_hash` CHAR(40) NOT NULL, `uri` VARCHAR(1000) NOT NULL, `referer` VARCHAR(1000) NOT NULL DEFAULT \'\',
            `hits` INT UNSIGNED NOT NULL DEFAULT 1, `first_seen` DATETIME NOT NULL, `last_seen` DATETIME NOT NULL, `seq` BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY (`id`), UNIQUE KEY `uri_hash` (`uri_hash`), KEY `seq` (`seq`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        global $conf;
        if (!isset($conf['sitewright_consents'])) { conf_update_param('sitewright_consents', json_encode(array('read' => false, 'sitemap' => false, 'seo_tags' => false, 'redirects' => false, 'media_write' => false, 'noindex' => false, 'robots' => false))); }   // everything off until the administrator ticks it
    }

    public function update($old_version, $new_version, &$errors = array())
    {
        $this->install($new_version, $errors);
    }

    public function activate($plugin_version, &$errors = array()) {}

    public function deactivate() {}

    public function uninstall()
    {
        $p = $GLOBALS['prefixeTable'];
        pwg_query('DROP TABLE IF EXISTS `' . $p . 'sitewright_nonce`');
        pwg_query('DROP TABLE IF EXISTS `' . $p . 'sitewright_404`');
        pwg_query('DROP TABLE IF EXISTS `' . $p . 'sitewright_redirect`');
        pwg_query('DROP TABLE IF EXISTS `' . $p . 'sitewright_undo`');
        pwg_query('DROP TABLE IF EXISTS `' . $p . 'sitewright_noindex`');
        conf_delete_param(array('sitewright_secret', 'sitewright_consents'));
    }
}
