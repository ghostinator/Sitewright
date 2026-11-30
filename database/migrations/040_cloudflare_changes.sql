-- 040: every change Sitewright made at Cloudflare for a site, with what it replaced, so it can be undone and the Audit Log has the detail.
CREATE TABLE IF NOT EXISTS `{{prefix}}cloudflare_changes` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `site_id` BIGINT UNSIGNED NOT NULL,
  `zone_id` CHAR(32) CHARACTER SET ascii NOT NULL,
  `zone_name` VARCHAR(190) NOT NULL,
  `fix` VARCHAR(40) CHARACTER SET ascii NOT NULL,
  `kind` VARCHAR(10) CHARACTER SET ascii NOT NULL,
  `target` VARCHAR(80) CHARACTER SET ascii NOT NULL,
  `before_json` TEXT NULL,
  `after_json` TEXT NULL,
  `ruleset_id` CHAR(32) CHARACTER SET ascii NULL,
  `rule_id` CHAR(32) CHARACTER SET ascii NULL,
  `user_id` BIGINT UNSIGNED NULL,
  `username` VARCHAR(100) NOT NULL DEFAULT '',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `undone_at` DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `site` (`site_id`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
