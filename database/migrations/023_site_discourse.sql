-- 023: a Discourse forum connected to a site through its admin API key (read-only use). The key is stored encrypted; what is read from the forum goes into site_remote (kind 'discourse').

CREATE TABLE IF NOT EXISTS `{{prefix}}site_discourse` (
  `site_id` BIGINT UNSIGNED NOT NULL,
  `api_user` VARCHAR(60) NOT NULL,
  `key_enc` TEXT NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`site_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
