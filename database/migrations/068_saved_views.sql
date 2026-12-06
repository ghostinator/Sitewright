-- 068: named filter and sort choices a person saves for a table or list (one set per user), so they can return to them from any browser
CREATE TABLE IF NOT EXISTS `{{prefix}}saved_views` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `tkey` VARCHAR(190) CHARACTER SET ascii NOT NULL,
  `name` VARCHAR(60) NOT NULL,
  `state` VARCHAR(2000) NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `view_unique` (`user_id`, `tkey`, `name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
