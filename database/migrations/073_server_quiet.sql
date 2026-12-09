-- 073: names (containers, databases, PHP units) the owner silenced on a server; the dashboard and the host alerts leave them out
ALTER TABLE `{{prefix}}hosting_accounts` ADD COLUMN `quiet_json` TEXT NULL DEFAULT NULL;
