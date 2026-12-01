-- 049: the robots.txt manager: what the owner chose for a site (JSON), and the site's live robots.txt as last read
CREATE TABLE IF NOT EXISTS `{{prefix}}site_robots` (
  `site_id` BIGINT UNSIGNED NOT NULL,
  `options` TEXT NULL,
  `live_text` MEDIUMTEXT NULL,
  `live_status` SMALLINT NULL,
  `live_at` DATETIME NULL,
  PRIMARY KEY (`site_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
