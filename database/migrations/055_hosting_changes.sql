-- 055: every file Sitewright wrote to a host through a hosting account, with what it replaced, so it can be undone and the Audit Log has the detail.
CREATE TABLE IF NOT EXISTS `{{prefix}}hosting_changes` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `site_id` BIGINT UNSIGNED NOT NULL,
  `account_id` BIGINT UNSIGNED NOT NULL,
  `path` VARCHAR(500) CHARACTER SET ascii NOT NULL,
  `before_text` MEDIUMTEXT NULL,
  `before_existed` TINYINT NOT NULL DEFAULT 0,
  `after_text` MEDIUMTEXT NOT NULL,
  `user_id` BIGINT UNSIGNED NULL,
  `username` VARCHAR(100) NOT NULL DEFAULT '',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `undone_at` DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `site` (`site_id`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
