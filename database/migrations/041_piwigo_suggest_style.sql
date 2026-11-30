-- 041: how the model is asked to write for ONE gallery (what to focus on) and where the photos were taken, so museum objects, landscapes and events can each be worded their own way.
ALTER TABLE `{{prefix}}site_piwigo` ADD COLUMN `suggest_style` VARCHAR(1000) NULL DEFAULT NULL, ADD COLUMN `suggest_location` VARCHAR(200) NULL DEFAULT NULL;
