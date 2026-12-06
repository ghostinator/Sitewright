-- 067: a site that only redirects to another one (an alias): left out of health, certificate, audit, Cloudflare and plugin checks; its domain expiry is still watched
ALTER TABLE `{{prefix}}sites` ADD COLUMN `is_alias` TINYINT(1) NOT NULL DEFAULT 0;
