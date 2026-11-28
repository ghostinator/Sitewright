-- 024: a Piwigo gallery connected to a site through an API key (read-only use). The key is stored encrypted; what is read goes into site_remote (kind 'piwigo').

CREATE TABLE IF NOT EXISTS `{{prefix}}site_piwigo` (
  `site_id` BIGINT UNSIGNED NOT NULL,
  `key_enc` TEXT NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`site_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
