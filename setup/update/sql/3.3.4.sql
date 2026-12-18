SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------
-- Empty password renewal tokens
-- ---------------------------------------------------------------------
-- An empty `admin`.`password_renew_token` is no token: it becomes NULL, as
-- on a fresh install. Replaying the statement changes nothing.
-- ---------------------------------------------------------------------

UPDATE `admin` SET `password_renew_token` = NULL WHERE `password_renew_token` = '';

SET FOREIGN_KEY_CHECKS = 1;
