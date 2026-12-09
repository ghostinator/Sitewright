-- 072: whether the certificate key was last seen working on the server (so the card can say so)
ALTER TABLE `{{prefix}}hosting_accounts` ADD COLUMN `cert_check_at` DATETIME NULL DEFAULT NULL, ADD COLUMN `cert_check_ok` TINYINT(1) NULL DEFAULT NULL, ADD COLUMN `cert_check_note` VARCHAR(300) NULL DEFAULT NULL;
