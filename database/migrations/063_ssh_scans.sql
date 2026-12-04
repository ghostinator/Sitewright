-- 063: each saved "Scan this server" result, one row per SSH server, check and scan (the newest 20 are kept), so the next scan can show what changed. Parsed results only: service names, web server names and folders, versions, listening ports. No file contents, no secrets.
CREATE TABLE IF NOT EXISTS `{{prefix}}ssh_scans` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `hosting_account_id` BIGINT UNSIGNED NOT NULL,
  `scan_kind` VARCHAR(20) CHARACTER SET ascii NOT NULL,
  `data_json` MEDIUMTEXT NOT NULL,
  `read_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `acct_kind_time` (`hosting_account_id`, `scan_kind`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
