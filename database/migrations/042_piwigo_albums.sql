-- 042: the gallery's albums (name, where they sit, size) and which albums each photo is in, read when the photos are scanned, so the wording for photo suggestions can be set per album
-- (a museum album wants objects named, a landscape album wants the place and light) and the worklist can be narrowed to one album. style/location are the owner's, kept across scans.
CREATE TABLE IF NOT EXISTS `{{prefix}}piwigo_albums` (
  `site_id` BIGINT UNSIGNED NOT NULL,
  `album_id` BIGINT UNSIGNED NOT NULL,
  `name` VARCHAR(250) NOT NULL DEFAULT '',
  `uppercats` VARCHAR(200) CHARACTER SET ascii NOT NULL DEFAULT '',
  `nb_images` INT UNSIGNED NOT NULL DEFAULT 0,
  `style` VARCHAR(1000) NULL DEFAULT NULL,
  `location` VARCHAR(200) NULL DEFAULT NULL,
  `scanned_at` DATETIME NOT NULL,
  PRIMARY KEY (`site_id`, `album_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS `{{prefix}}piwigo_photo_album` (
  `site_id` BIGINT UNSIGNED NOT NULL,
  `photo_id` BIGINT UNSIGNED NOT NULL,
  `album_id` BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (`site_id`, `photo_id`, `album_id`),
  KEY `by_album` (`site_id`, `album_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
