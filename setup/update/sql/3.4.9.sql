SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------
-- Version of the 3.4.9 patch release
-- ---------------------------------------------------------------------

UPDATE `config` SET `value`='3.4.9' WHERE `name`='thelia_version';
UPDATE `config` SET `value`='9' WHERE `name`='thelia_release_version';
UPDATE `config` SET `value`='' WHERE `name`='thelia_extra_version';

SET FOREIGN_KEY_CHECKS = 1;
