SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------
-- Empty password renewal tokens
-- ---------------------------------------------------------------------
-- An empty `admin`.`password_renew_token` is no token: it becomes NULL, as
-- on a fresh install. Replaying the statement changes nothing.
-- ---------------------------------------------------------------------

UPDATE `admin` SET `password_renew_token` = NULL WHERE `password_renew_token` = '';

-- ---------------------------------------------------------------------
-- Version of the 3.3.4 patch release
-- ---------------------------------------------------------------------

UPDATE `config` SET `value`='3.3.4' WHERE `name`='thelia_version';
UPDATE `config` SET `value`='4' WHERE `name`='thelia_release_version';
UPDATE `config` SET `value`='' WHERE `name`='thelia_extra_version';

SET FOREIGN_KEY_CHECKS = 1;
