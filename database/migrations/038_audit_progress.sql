-- 038: what a running site audit is doing right now ("Step 2 of 7: Crawling pages (140 of up to 500)"), shown in the audit history while it runs
ALTER TABLE `{{prefix}}audits` ADD COLUMN `progress` VARCHAR(160) NULL DEFAULT NULL;
