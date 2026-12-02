-- 056: what Sitewright last read from a host is kept: each site's document root, and each account's domains with their document roots.
ALTER TABLE `{{prefix}}sites` ADD COLUMN `hosting_docroot` VARCHAR(500) CHARACTER SET ascii NULL DEFAULT NULL, ADD COLUMN `hosting_docroot_at` DATETIME NULL DEFAULT NULL;
ALTER TABLE `{{prefix}}hosting_accounts` ADD COLUMN `domains_json` MEDIUMTEXT NULL, ADD COLUMN `domains_at` DATETIME NULL DEFAULT NULL;
