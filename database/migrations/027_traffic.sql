-- 027: website traffic pulled from outside sources (first: Cloudflare's edge analytics, which no ad blocker can hide). We keep our own daily copy because Cloudflare only keeps about 31 days.
-- traffic_sources: a connected account (the API token is stored encrypted); traffic_links: which of a source's zones is a site; traffic_daily/paths/referrers: the numbers.

CREATE TABLE IF NOT EXISTS `{{prefix}}traffic_sources` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `kind` VARCHAR(20) CHARACTER SET ascii NOT NULL,
  `name` VARCHAR(100) NOT NULL,
  `secret_enc` TEXT NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `checked_at` DATETIME NULL DEFAULT NULL,
  `check_ok` TINYINT(1) NULL DEFAULT NULL,
  `check_msg` VARCHAR(250) NULL DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS `{{prefix}}traffic_links` (
  `site_id` BIGINT UNSIGNED NOT NULL,
  `source_id` BIGINT UNSIGNED NOT NULL,
  `zone_id` VARCHAR(64) CHARACTER SET ascii NOT NULL,
  `zone_name` VARCHAR(255) NOT NULL DEFAULT '',
  `host` VARCHAR(255) NOT NULL,
  `last_sync_at` DATETIME NULL DEFAULT NULL,
  `last_status` VARCHAR(10) NOT NULL DEFAULT 'new',
  `last_error` VARCHAR(250) NULL DEFAULT NULL,
  `note` VARCHAR(250) NULL DEFAULT NULL,
  PRIMARY KEY (`site_id`, `source_id`),
  KEY `due` (`last_sync_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS `{{prefix}}traffic_daily` (
  `site_id` BIGINT UNSIGNED NOT NULL,
  `source` VARCHAR(20) CHARACTER SET ascii NOT NULL,
  `day` DATE NOT NULL,
  `requests` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `visits` BIGINT UNSIGNED NULL DEFAULT NULL,
  `bytes` BIGINT UNSIGNED NULL DEFAULT NULL,
  PRIMARY KEY (`site_id`, `source`, `day`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS `{{prefix}}traffic_paths` (
  `site_id` BIGINT UNSIGNED NOT NULL,
  `source` VARCHAR(20) CHARACTER SET ascii NOT NULL,
  `day` DATE NOT NULL,
  `path_hash` CHAR(40) CHARACTER SET ascii NOT NULL,
  `path` VARCHAR(300) NOT NULL,
  `requests` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`site_id`, `source`, `day`, `path_hash`),
  KEY `by_day` (`day`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS `{{prefix}}traffic_referrers` (
  `site_id` BIGINT UNSIGNED NOT NULL,
  `source` VARCHAR(20) CHARACTER SET ascii NOT NULL,
  `day` DATE NOT NULL,
  `host` VARCHAR(190) NOT NULL,
  `requests` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`site_id`, `source`, `day`, `host`),
  KEY `by_day` (`day`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
