-- 069: certificates pushed to an owner's own SSH server. The server account gets a second key (its own, locked to the certificate script); a cert_targets row with an account is a push, not a pull.
ALTER TABLE `{{prefix}}hosting_accounts` ADD COLUMN `cert_pub` TEXT NULL DEFAULT NULL, ADD COLUMN `cert_key_enc` TEXT NULL DEFAULT NULL;
ALTER TABLE `{{prefix}}cert_targets` ADD COLUMN `account_id` BIGINT UNSIGNED NULL DEFAULT NULL, ADD COLUMN `push_name` VARCHAR(60) NULL DEFAULT NULL, ADD COLUMN `push_attempt_at` DATETIME NULL DEFAULT NULL;
