SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------
-- Indexes of the administration log
-- ---------------------------------------------------------------------
-- `admin_log` had no index but its primary key: the history of an order in
-- the back office (resource and resource_id) and every count or purge by
-- date read the whole table, seconds on a shop with a few hundred thousand
-- entries. Each index is added only when missing, so the script can be
-- replayed. InnoDB builds them without blocking writes, but on a large table
-- the build still takes a while: purge the old entries first
-- (`maintenance:purge`, `purification_admin_logs_days`).
-- ---------------------------------------------------------------------

SET @add_index := (SELECT COUNT(*) = 0 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'admin_log' AND `INDEX_NAME` = 'idx_admin_log_resource_resource_id');
SET @statement := IF(@add_index, 'ALTER TABLE `admin_log` ADD INDEX `idx_admin_log_resource_resource_id` (`resource`, `resource_id`)', 'DO 0');
PREPARE add_index_statement FROM @statement;
EXECUTE add_index_statement;
DEALLOCATE PREPARE add_index_statement;

SET @add_index := (SELECT COUNT(*) = 0 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'admin_log' AND `INDEX_NAME` = 'idx_admin_log_created_at');
SET @statement := IF(@add_index, 'ALTER TABLE `admin_log` ADD INDEX `idx_admin_log_created_at` (`created_at`)', 'DO 0');
PREPARE add_index_statement FROM @statement;
EXECUTE add_index_statement;
DEALLOCATE PREPARE add_index_statement;

-- ---------------------------------------------------------------------
-- Empty password renewal tokens
-- ---------------------------------------------------------------------
-- An empty `admin`.`password_renew_token` is no token: it becomes NULL, as
-- on a fresh install. Replaying the statement changes nothing.
-- ---------------------------------------------------------------------

UPDATE `admin` SET `password_renew_token` = NULL WHERE `password_renew_token` = '';

-- ---------------------------------------------------------------------
-- Version of the 3.4.3 patch release
-- ---------------------------------------------------------------------

UPDATE `config` SET `value`='3.4.3' WHERE `name`='thelia_version';
UPDATE `config` SET `value`='3' WHERE `name`='thelia_release_version';
UPDATE `config` SET `value`='' WHERE `name`='thelia_extra_version';

SET FOREIGN_KEY_CHECKS = 1;
