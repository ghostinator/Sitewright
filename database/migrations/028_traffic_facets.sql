-- 028: more of what Cloudflare can tell us about a site's traffic (countries, device types, response codes) and a memory of what Cloudflare refuses for a zone's plan (referrers), so it is not asked every hour.

CREATE TABLE IF NOT EXISTS `{{prefix}}traffic_breakdown` (
  `site_id` BIGINT UNSIGNED NOT NULL,
  `source` VARCHAR(20) CHARACTER SET ascii NOT NULL,
  `day` DATE NOT NULL,
  `kind` VARCHAR(10) CHARACTER SET ascii NOT NULL,
  `k` VARCHAR(40) NOT NULL,
  `requests` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`site_id`, `source`, `day`, `kind`, `k`),
  KEY `by_day` (`day`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
ALTER TABLE `{{prefix}}traffic_links` ADD COLUMN `unavailable` VARCHAR(160) NULL DEFAULT NULL AFTER `note`;
