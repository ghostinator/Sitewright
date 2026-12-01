-- 052: Cloudflare review findings the owner chose to hide for a site, with the reason.
CREATE TABLE IF NOT EXISTS `{{prefix}}cloudflare_review_silenced` (
  `site_id` BIGINT UNSIGNED NOT NULL,
  `rule` VARCHAR(40) CHARACTER SET ascii NOT NULL,
  `reason` VARCHAR(300) NOT NULL DEFAULT '',
  `username` VARCHAR(100) NOT NULL DEFAULT '',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`site_id`, `rule`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
