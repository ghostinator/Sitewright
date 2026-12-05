-- 066: pairing with the Sitewright plugin for Discourse (github.com/ghostinator/sitewright-discourse): its shared secret (encrypted), what the plugin last reported, and where the 404 pull stopped.
CREATE TABLE IF NOT EXISTS `{{prefix}}site_discourse_plugin` (
  `site_id` BIGINT UNSIGNED NOT NULL,
  `secret_enc` TEXT NOT NULL,
  `plugin_version` VARCHAR(20) NULL,
  `discourse_version` VARCHAR(40) NULL,
  `features` TEXT NULL,
  `cursor_seq` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `noindex_hash` CHAR(64) NULL,
  `last_status` VARCHAR(10) CHARACTER SET ascii NULL,
  `last_error` VARCHAR(250) NULL,
  `fetched_at` DATETIME NULL,
  PRIMARY KEY (`site_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
