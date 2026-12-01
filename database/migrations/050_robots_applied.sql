-- 050: robots.txt manager: where Sitewright last put a robots.txt through a plugin (so it can be taken away again)
ALTER TABLE `{{prefix}}site_robots` ADD COLUMN `applied_method` VARCHAR(20) NULL, ADD COLUMN `applied_at` DATETIME NULL;
