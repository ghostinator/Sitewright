-- 064: when the daily scan of an SSH server was last tried (success or not), so a server that cannot be scanned is not retried every minute
ALTER TABLE `{{prefix}}hosting_accounts` ADD COLUMN `scan_at` DATETIME NULL DEFAULT NULL;
