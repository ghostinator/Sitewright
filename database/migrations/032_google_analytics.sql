-- 032: Google Analytics 4 data, read through the Analytics Data API for the property a site is linked to (the account that reads it is a Google sign-in from Search Console's list).
-- Kept apart from Cloudflare's numbers on purpose: different counting, different blind spots.
CREATE TABLE IF NOT EXISTS `{{prefix}}ga_links` (
  `site_id` BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  `account_id` BIGINT UNSIGNED NOT NULL,
  `property_id` VARCHAR(40) NOT NULL,
  `property_name` VARCHAR(190) NOT NULL DEFAULT '',
  `time_zone` VARCHAR(60) NOT NULL DEFAULT '',
  `totals` TEXT NULL,
  `last_sync_at` DATETIME NULL,
  `last_status` VARCHAR(12) NOT NULL DEFAULT 'new',
  `last_error` VARCHAR(255) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{prefix}}ga_daily` (
  `site_id` BIGINT UNSIGNED NOT NULL,
  `day` DATE NOT NULL,
  `sessions` INT UNSIGNED NOT NULL DEFAULT 0,
  `users` INT UNSIGNED NOT NULL DEFAULT 0,
  `views` INT UNSIGNED NOT NULL DEFAULT 0,
  `engaged` INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`site_id`, `day`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{prefix}}ga_rows` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `site_id` BIGINT UNSIGNED NOT NULL,
  `kind` VARCHAR(10) NOT NULL,
  `label` VARCHAR(500) NOT NULL,
  `sessions` INT UNSIGNED NOT NULL DEFAULT 0,
  `users` INT UNSIGNED NOT NULL DEFAULT 0,
  `views` INT UNSIGNED NOT NULL DEFAULT 0,
  KEY `ga_rows_site` (`site_id`, `kind`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
