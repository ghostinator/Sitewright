-- 039: what redirect rules were last pushed to the Sitewright plugin in a Piwigo gallery (a hash of the rule set; a different hash means push again)
ALTER TABLE `{{prefix}}site_piwigo_plugin` ADD COLUMN `rules_hash` CHAR(64) NULL DEFAULT NULL;
