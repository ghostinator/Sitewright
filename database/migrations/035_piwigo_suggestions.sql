-- 035: suggested titles, descriptions and tags for gallery photos (Azure OpenAI writes them; a person applies them). Nothing here changes the gallery by itself.
CREATE TABLE IF NOT EXISTS `{{prefix}}piwigo_suggestions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `site_id` BIGINT UNSIGNED NOT NULL,
  `photo_id` BIGINT UNSIGNED NOT NULL,
  `state` VARCHAR(10) CHARACTER SET ascii NOT NULL DEFAULT 'pending',
  `title` VARCHAR(120) NULL,
  `description` VARCHAR(600) NULL,
  `tags` TEXT NULL,
  `previous` TEXT NULL,
  `model` VARCHAR(60) NULL,
  `error` VARCHAR(250) NULL,
  `created_at` DATETIME NOT NULL,
  `applied_at` DATETIME NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `photo` (`site_id`, `photo_id`),
  KEY `by_state` (`site_id`, `state`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
