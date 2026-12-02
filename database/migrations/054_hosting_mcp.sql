-- 054: a hosting account can also be a host's MCP service (Spaceship shared hosting): the address to call, and the tools the host reported at the last test.
ALTER TABLE `{{prefix}}hosting_accounts` ADD COLUMN `endpoint` VARCHAR(255) CHARACTER SET ascii NULL DEFAULT NULL, ADD COLUMN `tools_json` MEDIUMTEXT NULL;
