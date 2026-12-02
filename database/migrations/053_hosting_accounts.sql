-- 053: hosting accounts (a cPanel account with its API token, encrypted) and the link from a site to the account it is hosted on. Several sites can share one account.
CREATE TABLE IF NOT EXISTS `{{prefix}}hosting_accounts` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(100) NOT NULL,
  `kind` VARCHAR(10) CHARACTER SET ascii NOT NULL DEFAULT 'cpanel',
  `host` VARCHAR(190) CHARACTER SET ascii NOT NULL,
  `port` SMALLINT UNSIGNED NOT NULL DEFAULT 2083,
  `username` VARCHAR(100) CHARACTER SET ascii NOT NULL,
  `secret_enc` TEXT NOT NULL,
  `last_test_at` DATETIME NULL DEFAULT NULL,
  `last_test_ok` TINYINT NULL DEFAULT NULL,
  `last_test_note` VARCHAR(255) NOT NULL DEFAULT '',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `host_user` (`host`, `username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
ALTER TABLE `{{prefix}}sites` ADD COLUMN `hosting_account_id` BIGINT UNSIGNED NULL DEFAULT NULL;
