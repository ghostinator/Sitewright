-- 059: the last raw copy of a host log (PHP error log now, access logs later) per site and kind, compressed, with the time it was taken. Admin-only, size-capped, deleted after the retention setting (hosting.raw_days). Email addresses are removed before it is stored.
CREATE TABLE IF NOT EXISTS `{{prefix}}site_hosting_raw` (
  `site_id` BIGINT UNSIGNED NOT NULL,
  `kind` VARCHAR(20) CHARACTER SET ascii NOT NULL,
  `body_gz` MEDIUMBLOB NOT NULL,
  `bytes` INT UNSIGNED NOT NULL,
  `taken_at` DATETIME NOT NULL,
  PRIMARY KEY (`site_id`, `kind`),
  KEY `idx_taken` (`taken_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
