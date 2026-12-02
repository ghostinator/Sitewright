-- 057: small summaries of what Sitewright last read from a site's host (certificate, usage, logs...), one row per site and kind, kept with the time of the read. No raw logs, addresses or secrets.
CREATE TABLE IF NOT EXISTS `{{prefix}}site_hosting_facts` (
  `site_id` BIGINT UNSIGNED NOT NULL,
  `kind` VARCHAR(20) CHARACTER SET ascii NOT NULL,
  `data_json` MEDIUMTEXT NOT NULL,
  `read_at` DATETIME NOT NULL,
  PRIMARY KEY (`site_id`, `kind`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
