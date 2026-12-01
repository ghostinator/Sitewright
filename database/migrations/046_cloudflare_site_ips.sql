-- 046: which addresses skip Cloudflare security for a site: the global list (Settings), only this site's own list, both, or none
ALTER TABLE `{{prefix}}sites` ADD COLUMN `cf_ip_mode` VARCHAR(10) CHARACTER SET ascii NOT NULL DEFAULT 'global', ADD COLUMN `cf_ips` TEXT NULL DEFAULT NULL;
