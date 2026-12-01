-- 048: what Sitewright changed on a Discourse forum (so it can be undone), the forum's reports kept locally, and how often they refresh on their own (hours; 0 = only when asked)
CREATE TABLE IF NOT EXISTS `{{prefix}}discourse_changes` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `site_id` BIGINT UNSIGNED NOT NULL,
  `kind` VARCHAR(12) CHARACTER SET ascii NOT NULL,
  `target` VARCHAR(190) NOT NULL,
  `before_json` MEDIUMTEXT NULL,
  `after_json` MEDIUMTEXT NULL,
  `user_id` BIGINT UNSIGNED NULL,
  `username` VARCHAR(100) NOT NULL DEFAULT '',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `undone_at` DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `site` (`site_id`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS `{{prefix}}discourse_reports` (
  `site_id` BIGINT UNSIGNED NOT NULL,
  `type` VARCHAR(40) CHARACTER SET ascii NOT NULL,
  `data` MEDIUMTEXT NULL,
  `error` VARCHAR(250) NULL,
  `fetched_at` DATETIME NOT NULL,
  PRIMARY KEY (`site_id`, `type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
ALTER TABLE `{{prefix}}site_discourse` ADD COLUMN `refresh_hours` SMALLINT UNSIGNED NOT NULL DEFAULT 24;
