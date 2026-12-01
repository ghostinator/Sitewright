-- 051: the last read of each Cloudflare area for a site (zone, settings, dns, rules, security, email, ai), so pages and the reviewer never call Cloudflare themselves.
CREATE TABLE IF NOT EXISTS `{{prefix}}cloudflare_snapshot` (
  `site_id` BIGINT UNSIGNED NOT NULL,
  `area` VARCHAR(20) CHARACTER SET ascii NOT NULL,
  `zone_id` CHAR(32) CHARACTER SET ascii NULL,
  `zone_name` VARCHAR(190) NULL,
  `data` MEDIUMTEXT NULL,
  `error` VARCHAR(300) NULL,
  `fetched_at` DATETIME NOT NULL,
  PRIMARY KEY (`site_id`, `area`),
  KEY `fetched` (`fetched_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
