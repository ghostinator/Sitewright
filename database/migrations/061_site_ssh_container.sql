-- 061: which container on the site's SSH server serves the site (chosen by the owner from the server's container list)
ALTER TABLE `{{prefix}}sites` ADD COLUMN `ssh_container` VARCHAR(100) CHARACTER SET ascii NULL DEFAULT NULL;
