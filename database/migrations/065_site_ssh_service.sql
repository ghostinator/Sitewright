-- 065: the services (systemd units, comma-separated) a site on an SSH server depends on, chosen by hand from the saved scans
ALTER TABLE `{{prefix}}sites` ADD COLUMN `ssh_service` VARCHAR(600) CHARACTER SET ascii NULL DEFAULT NULL;
