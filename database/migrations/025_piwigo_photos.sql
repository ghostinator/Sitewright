-- 025: photos of a connected Piwigo gallery that need attention (title is just the file name, no description, no tags), read-only: nothing is written to the gallery.

CREATE TABLE IF NOT EXISTS `{{prefix}}piwigo_photos` (
  `site_id` BIGINT UNSIGNED NOT NULL,
  `photo_id` BIGINT UNSIGNED NOT NULL,
  `name` VARCHAR(200) NULL,
  `file` VARCHAR(200) NULL,
  `has_comment` TINYINT(1) NOT NULL DEFAULT 0,
  `tag_count` INT NULL,
  `issues` VARCHAR(40) CHARACTER SET ascii NOT NULL DEFAULT '',
  `page_url` VARCHAR(500) NULL,
  `scanned_at` DATETIME NOT NULL,
  PRIMARY KEY (`site_id`, `photo_id`),
  KEY `worklist` (`site_id`, `issues`, `photo_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
