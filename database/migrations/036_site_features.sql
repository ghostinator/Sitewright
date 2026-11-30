-- 036: the owner's consent map (which plugin features are ticked in WordPress), as reported by the plugin at the last sync. NULL = not known yet, which counts as nothing ticked.
ALTER TABLE `{{prefix}}sites` ADD COLUMN `features` TEXT NULL DEFAULT NULL;
