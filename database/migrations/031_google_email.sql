-- 031: the email address of each Google sign-in, so accounts can be told apart by more than a number.
ALTER TABLE `{{prefix}}gsc_connections` ADD COLUMN `email` VARCHAR(190) NOT NULL DEFAULT '' AFTER `google_sub`;
