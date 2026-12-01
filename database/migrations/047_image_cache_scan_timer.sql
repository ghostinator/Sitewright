-- 047: pictures of your own sites kept here (small ones, so lists open fast and the sites are not asked again), and how often a gallery's photo list refreshes on its own (0 = only when asked)
CREATE TABLE IF NOT EXISTS `{{prefix}}image_cache` (
  `k` CHAR(64) CHARACTER SET ascii NOT NULL,
  `content_type` VARCHAR(40) CHARACTER SET ascii NOT NULL,
  `body` MEDIUMBLOB NOT NULL,
  `fetched_at` DATETIME NOT NULL,
  PRIMARY KEY (`k`),
  KEY `age` (`fetched_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
ALTER TABLE `{{prefix}}site_piwigo` ADD COLUMN `scan_hours` SMALLINT UNSIGNED NOT NULL DEFAULT 0;
