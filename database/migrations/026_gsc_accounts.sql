-- 026: Google accounts and the site links that use them. A sign-in (an "account") is a connection row with account_id NULL; a link (one site and one of that account's
-- Search Console properties) is a connection row whose account_id names the account it was made from and which holds its own encrypted copy of the sign-in.

ALTER TABLE `{{prefix}}gsc_connections` ADD COLUMN `account_id` BIGINT UNSIGNED NULL DEFAULT NULL AFTER `user_id`, ADD COLUMN `label` VARCHAR(80) NOT NULL DEFAULT '' AFTER `account_id`;
