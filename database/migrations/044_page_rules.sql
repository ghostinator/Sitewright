-- 044: per-site page rules. audit_exclude: pages an audit leaves out (not crawled, not reported). noindex_rules: pages the Sitewright plugin tells search engines not to index (they are left out of audits too).
ALTER TABLE `{{prefix}}sites` ADD COLUMN `audit_exclude` TEXT NULL DEFAULT NULL, ADD COLUMN `noindex_rules` TEXT NULL DEFAULT NULL;
ALTER TABLE `{{prefix}}site_piwigo_plugin` ADD COLUMN `noindex_hash` CHAR(64) NULL DEFAULT NULL;
