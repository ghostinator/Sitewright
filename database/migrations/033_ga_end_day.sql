-- 033: the last day each Google Analytics read covered (yesterday in the property's time zone). Google leaves out days with no visits, so "the last 7 days" must be counted by date, never by rows.
ALTER TABLE `{{prefix}}ga_links` ADD COLUMN `end_day` DATE NULL DEFAULT NULL AFTER `time_zone`;
