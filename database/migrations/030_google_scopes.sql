-- 030: which Google permissions each sign-in granted, and which Google account it is (the stable "sub" id), so adding the Analytics permission
-- updates the same account in place instead of creating a duplicate. Existing sign-ins have neither yet; the first re-consent fills them in.
ALTER TABLE `{{prefix}}gsc_connections` ADD COLUMN `google_sub` VARCHAR(40) NULL DEFAULT NULL AFTER `label`, ADD COLUMN `scopes` VARCHAR(400) NOT NULL DEFAULT '' AFTER `google_sub`;
