-- 043: a small picture address for each photo (read with the photo list), so the worklist and the editor can show the photo next to its text
ALTER TABLE `{{prefix}}piwigo_photos` ADD COLUMN `thumb_url` VARCHAR(500) NULL DEFAULT NULL;
