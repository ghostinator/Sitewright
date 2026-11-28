-- 029: Microsoft Clarity (a per-site API token, stored encrypted) and what each daily pull returned. Clarity only serves the last 24 to 72 hours and 10 requests per project per day,
-- so Sitewright makes one fixed pull a day and keeps each answer (cleaned) under the day it was made.

CREATE TABLE IF NOT EXISTS `{{prefix}}site_clarity` (
  `site_id` BIGINT UNSIGNED NOT NULL,
  `token_enc` TEXT NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_pull_at` DATETIME NULL DEFAULT NULL,
  `last_status` VARCHAR(10) NOT NULL DEFAULT 'new',
  `last_error` VARCHAR(250) NULL DEFAULT NULL,
  PRIMARY KEY (`site_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS `{{prefix}}clarity_pulls` (
  `site_id` BIGINT UNSIGNED NOT NULL,
  `day` DATE NOT NULL,
  `dim` VARCHAR(20) CHARACTER SET ascii NOT NULL,
  `pulled_at` DATETIME NOT NULL,
  `data` MEDIUMTEXT NOT NULL,
  PRIMARY KEY (`site_id`, `day`, `dim`),
  KEY `by_day` (`day`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
