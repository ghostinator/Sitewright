-- 045: place names looked up from photo GPS positions (rounded to about 100 m), kept so the same spot is never asked about twice
CREATE TABLE IF NOT EXISTS `{{prefix}}geocode_cache` (
  `k` VARCHAR(30) CHARACTER SET ascii NOT NULL,
  `place` VARCHAR(250) NOT NULL DEFAULT '',
  `fetched_at` DATETIME NOT NULL,
  PRIMARY KEY (`k`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
