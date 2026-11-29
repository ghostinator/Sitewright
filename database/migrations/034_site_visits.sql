-- Page views counted on the site itself by the WordPress plugin (1.4+, after the owner ticks "Visit counts"): a number per day, and the most viewed pages of each day.
CREATE TABLE IF NOT EXISTS `{{prefix}}site_visits` (
  `site_id` BIGINT UNSIGNED NOT NULL,
  `day` DATE NOT NULL,
  `views` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`site_id`, `day`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS `{{prefix}}site_visit_pages` (
  `site_id` BIGINT UNSIGNED NOT NULL,
  `day` DATE NOT NULL,
  `path_hash` CHAR(40) CHARACTER SET ascii NOT NULL,
  `path` VARCHAR(300) NOT NULL,
  `views` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`site_id`, `day`, `path_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
