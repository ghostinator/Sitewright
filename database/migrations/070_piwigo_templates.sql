-- 070: longer wording instructions (up to 8000 characters) and the owner's own saved templates for them
ALTER TABLE `{{prefix}}site_piwigo` MODIFY COLUMN `suggest_style` TEXT NULL;
ALTER TABLE `{{prefix}}piwigo_albums` MODIFY COLUMN `style` TEXT NULL;
CREATE TABLE IF NOT EXISTS `{{prefix}}piwigo_templates` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(80) NOT NULL,
  `body` TEXT NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `tpl_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
