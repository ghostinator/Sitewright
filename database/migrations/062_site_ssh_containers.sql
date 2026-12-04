-- 062: a site can run in several containers (a stack): the names are kept comma-separated
ALTER TABLE `{{prefix}}sites` MODIFY COLUMN `ssh_container` VARCHAR(600) CHARACTER SET ascii NULL DEFAULT NULL;
