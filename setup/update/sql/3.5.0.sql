SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------
-- Dormancy threshold of the customer reports
-- ---------------------------------------------------------------------
-- `customer_dormant_after_days` is the number of days without an order after which the
-- customer reports count a customer as dormant. INSERT IGNORE leaves a value a shop
-- already wrote. Replaying the script changes nothing.
-- ---------------------------------------------------------------------

INSERT IGNORE INTO `config` (`name`, `value`, `secured`, `hidden`, `created_at`, `updated_at`) VALUES
    ('customer_dormant_after_days', '180', 0, 0, NOW(), NOW());

INSERT IGNORE INTO `config_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`)
SELECT `config`.`id`, 'en_US', 'Days without an order after which a customer is dormant in the customer reports (180 when invalid)', NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'customer_dormant_after_days'
UNION ALL
SELECT `config`.`id`, 'fr_FR', 'Jours sans commande après lesquels un client est dormant dans les rapports clients (180 si invalide)', NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'customer_dormant_after_days'
UNION ALL
SELECT `config`.`id`, 'cs_CZ', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'customer_dormant_after_days'
UNION ALL
SELECT `config`.`id`, 'de_DE', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'customer_dormant_after_days'
UNION ALL
SELECT `config`.`id`, 'es_ES', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'customer_dormant_after_days'
UNION ALL
SELECT `config`.`id`, 'it_IT', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'customer_dormant_after_days'
UNION ALL
SELECT `config`.`id`, 'nl_NL', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'customer_dormant_after_days'
UNION ALL
SELECT `config`.`id`, 'ru_RU', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'customer_dormant_after_days';

-- ---------------------------------------------------------------------
-- Trigger removing the free text value of a deleted product feature
-- ---------------------------------------------------------------------
-- The backup of earlier versions did not hold triggers: a shop that restored one
-- lost it. update.php creates it only where it is missing, and reports a database
-- user that may not create it.
-- ---------------------------------------------------------------------

DROP TRIGGER IF EXISTS `remove_free_text_feature_av`;

DELIMITER $$
CREATE TRIGGER `remove_free_text_feature_av` AFTER DELETE ON `feature_product`
 FOR EACH ROW IF OLD.`is_free_text` = 1 THEN
  DELETE FROM `feature_av` WHERE `id` = OLD.`feature_av_id`;
END IF
$$
DELIMITER ;

-- ---------------------------------------------------------------------
-- Company accounts
--
-- A company groups customer accounts (`company_customer`), each with a role
-- (`company_role`, a JSON list of permissions) and optional spending limits.
-- An order keeps the company it was placed for and the account that placed it
-- (`order.company_id`, `order.placed_by_customer_id`), and an address can be
-- shared with a company (`address.company_id`). An invitation to join a company
-- is used once: `company_invitation_use` keeps the digest of each token that
-- was, and `company_departure` the digest of the address of each buyer the
-- company detached, which spends the invitations sent to it before. A shop without a company is untouched: every new column is nullable and no row is rewritten.
--
-- Replayable: each table is created through PREPARE/EXECUTE only when it is
-- missing (a bare CREATE TABLE IF NOT EXISTS commits the transaction
-- ModuleManagement opened, even when the table exists), each column, index and
-- foreign key is added only when missing, and the three roles every company
-- may give are seeded only while no role of the same code is shared by all
-- companies. `company` references `address`, which references `company`:
-- foreign key checks are off for the whole script.
-- ---------------------------------------------------------------------

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'company');
SET @statement := IF(@create_table, 'CREATE TABLE `company`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(255) NOT NULL,
    `siret` VARCHAR(20) COMMENT \'copied onto the billing address of the company each time the company is saved\',
    `vat_number` VARCHAR(20) COMMENT \'copied onto the billing address of the company each time the company is saved\',
    `parent_id` INTEGER COMMENT \'the company this one belongs to; a plain column with no foreign key, read by nothing yet\',
    `active` TINYINT DEFAULT 1 NOT NULL COMMENT \'a suspended company (0) keeps its buyers and its history but places no order\',
    `notification_email` VARCHAR(255) COMMENT \'receives a copy of every e-mail about an order of the company\',
    `internal_note` TEXT COMMENT \'a note for the shop administrators, never shown to the company\',
    `billing_address_id` INTEGER COMMENT \'the address invoices of the company are made out to, NULL when none is chosen\',
    `approval_threshold` DECIMAL(16,6) COMMENT \'an order of a buyer of the company above this amount, taxes and delivery included, in the default currency, waits for an approver; NULL for no threshold\',
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    INDEX `idx_company_parent_id` (`parent_id`),
    INDEX `idx_company_billing_address_id` (`billing_address_id`),
    CONSTRAINT `fk_company_billing_address_id`
        FOREIGN KEY (`billing_address_id`)
        REFERENCES `address` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET=\'utf8mb4\' COLLATE=\'utf8mb4_general_ci\' ROW_FORMAT=DYNAMIC;', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'company_role');
SET @statement := IF(@create_table, 'CREATE TABLE `company_role`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `code` VARCHAR(100) NOT NULL COMMENT \'stable machine name of the role, which the code of the company looks it up by\',
    `company_id` INTEGER COMMENT \'the company the role belongs to, NULL for a role every company may give\',
    `permissions` TEXT NOT NULL COMMENT \'JSON list of the permissions the role grants, each a string\',
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    INDEX `idx_company_role_code_company_id` (`code`, `company_id`),
    INDEX `idx_company_role_company_id` (`company_id`),
    CONSTRAINT `fk_company_role_company_id`
        FOREIGN KEY (`company_id`)
        REFERENCES `company` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET=\'utf8mb4\' COLLATE=\'utf8mb4_general_ci\' ROW_FORMAT=DYNAMIC;', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'company_role_i18n');
SET @statement := IF(@create_table, 'CREATE TABLE `company_role_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT \'en_US\' NOT NULL,
    `title` VARCHAR(255),
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `company_role_i18n_fk_29ffc7`
        FOREIGN KEY (`id`)
        REFERENCES `company_role` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET=\'utf8mb4\' COLLATE=\'utf8mb4_general_ci\' ROW_FORMAT=DYNAMIC;', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'company_customer');
SET @statement := IF(@create_table, 'CREATE TABLE `company_customer`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `company_id` INTEGER NOT NULL,
    `customer_id` INTEGER NOT NULL COMMENT \'the buyer; an account belongs to one company at most\',
    `company_role_id` INTEGER NOT NULL,
    `order_limit` DECIMAL(16,6) COMMENT \'the most the buyer may spend on one order, taxes and delivery included, in the default currency; NULL for no limit\',
    `period_limit` DECIMAL(16,6) COMMENT \'the most the buyer may spend over one period, taxes and delivery included, in the default currency; NULL for no limit\',
    `period` VARCHAR(10) COMMENT \'the period period_limit counts over: week, month or year\',
    `approval_always` TINYINT DEFAULT 0 NOT NULL COMMENT \'1 when every order of the buyer waits for an approver of the company\',
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `company_customer_customer_id_unique` (`customer_id`),
    INDEX `idx_company_customer_company_id` (`company_id`),
    INDEX `idx_company_customer_company_role_id` (`company_role_id`),
    CONSTRAINT `fk_company_customer_company_id`
        FOREIGN KEY (`company_id`)
        REFERENCES `company` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_company_customer_customer_id`
        FOREIGN KEY (`customer_id`)
        REFERENCES `customer` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_company_customer_company_role_id`
        FOREIGN KEY (`company_role_id`)
        REFERENCES `company_role` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT
) ENGINE=InnoDB CHARACTER SET=\'utf8mb4\' COLLATE=\'utf8mb4_general_ci\' ROW_FORMAT=DYNAMIC;', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'company_invitation_use');
SET @statement := IF(@create_table, 'CREATE TABLE `company_invitation_use`
(
    `fingerprint` CHAR(64) NOT NULL COMMENT \'SHA-256 of the invitation token, in hexadecimal; the key makes an invitation usable once, whatever became of the buyer it took in\',
    `company_id` INTEGER NOT NULL,
    `customer_id` INTEGER COMMENT \'the account the invitation took in; NULL once that account is deleted\',
    `addressee` CHAR(64) NOT NULL COMMENT \'SHA-256 of the address the invitation was sent to, lowercased, in hexadecimal: the earlier join of an address is found whatever address its account holds now\',
    `used_at` DATETIME NOT NULL,
    PRIMARY KEY (`fingerprint`),
    INDEX `idx_company_invitation_use_company_id` (`company_id`),
    INDEX `idx_company_invitation_use_customer_id` (`customer_id`),
    INDEX `idx_company_invitation_use_company_id_addressee` (`company_id`, `addressee`),
    CONSTRAINT `fk_company_invitation_use_company_id`
        FOREIGN KEY (`company_id`)
        REFERENCES `company` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_company_invitation_use_customer_id`
        FOREIGN KEY (`customer_id`)
        REFERENCES `customer` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET=\'utf8mb4\' COLLATE=\'utf8mb4_general_ci\' ROW_FORMAT=DYNAMIC;', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'company_departure');
SET @statement := IF(@create_table, 'CREATE TABLE `company_departure`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `company_id` INTEGER NOT NULL,
    `addressee` CHAR(64) NOT NULL COMMENT \'SHA-256 of the address the account held when it left, lowercased, in hexadecimal: an invitation sent to that address before is spent\',
    `left_at` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    INDEX `idx_company_departure_company_id_addressee` (`company_id`, `addressee`),
    CONSTRAINT `fk_company_departure_company_id`
        FOREIGN KEY (`company_id`)
        REFERENCES `company` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET=\'utf8mb4\' COLLATE=\'utf8mb4_general_ci\' ROW_FORMAT=DYNAMIC;', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'address' AND `COLUMN_NAME` = 'company_id');
SET @statement := IF(@add_column, 'ALTER TABLE `address` ADD COLUMN `company_id` INTEGER COMMENT ''the company the address is shared with, NULL for an address of the customer alone; customer_id stays the account that created it'' AFTER `is_default`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_index := (SELECT COUNT(*) = 0 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'address' AND `INDEX_NAME` = 'idx_address_company_id');
SET @statement := IF(@add_index, 'ALTER TABLE `address` ADD INDEX `idx_address_company_id` (`company_id`)', 'DO 0');
PREPARE add_index_statement FROM @statement;
EXECUTE add_index_statement;
DEALLOCATE PREPARE add_index_statement;

SET @add_foreign_key := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLE_CONSTRAINTS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'address' AND `CONSTRAINT_NAME` = 'fk_address_company_id');
SET @statement := IF(@add_foreign_key, 'ALTER TABLE `address` ADD CONSTRAINT `fk_address_company_id` FOREIGN KEY (`company_id`) REFERENCES `company` (`id`) ON UPDATE RESTRICT ON DELETE SET NULL', 'DO 0');
PREPARE add_foreign_key_statement FROM @statement;
EXECUTE add_foreign_key_statement;
DEALLOCATE PREPARE add_foreign_key_statement;

-- On a shop that never had the customer group columns, the first of the two goes
-- after `sale_unit_id`, the last column of the published 3.3 `order`.
SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order' AND `COLUMN_NAME` = 'company_id');
SET @after_column := IF((SELECT COUNT(*) FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order' AND `COLUMN_NAME` = 'customer_group_display_taxed_price') > 0, 'customer_group_display_taxed_price', 'sale_unit_id');
SET @statement := IF(@add_column, CONCAT('ALTER TABLE `order` ADD COLUMN `company_id` INTEGER COMMENT ''the company the order was placed for, frozen when it was placed: NULL for an order of a customer alone, kept when the buyer leaves the company'' AFTER `', @after_column, '`'), 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order' AND `COLUMN_NAME` = 'placed_by_customer_id');
SET @statement := IF(@add_column, 'ALTER TABLE `order` ADD COLUMN `placed_by_customer_id` INTEGER COMMENT ''the account that placed the order, NULL once that account is deleted; customer_id stays the owner of the order'' AFTER `company_id`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_version' AND `COLUMN_NAME` = 'company_id');
SET @after_column := IF((SELECT COUNT(*) FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_version' AND `COLUMN_NAME` = 'customer_group_display_taxed_price') > 0, 'customer_group_display_taxed_price', 'sale_unit_id');
SET @statement := IF(@add_column, CONCAT('ALTER TABLE `order_version` ADD COLUMN `company_id` INTEGER COMMENT ''the company the order was placed for, frozen when it was placed: NULL for an order of a customer alone, kept when the buyer leaves the company'' AFTER `', @after_column, '`'), 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_version' AND `COLUMN_NAME` = 'placed_by_customer_id');
SET @statement := IF(@add_column, 'ALTER TABLE `order_version` ADD COLUMN `placed_by_customer_id` INTEGER COMMENT ''the account that placed the order, NULL once that account is deleted; customer_id stays the owner of the order'' AFTER `company_id`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_version' AND `COLUMN_NAME` = 'placed_by_customer_id_version');
SET @statement := IF(@add_column, 'ALTER TABLE `order_version` ADD COLUMN `placed_by_customer_id_version` INTEGER DEFAULT 0 AFTER `customer_id_version`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_index := (SELECT COUNT(*) = 0 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order' AND `INDEX_NAME` = 'idx_order_company_id');
SET @statement := IF(@add_index, 'ALTER TABLE `order` ADD INDEX `idx_order_company_id` (`company_id`)', 'DO 0');
PREPARE add_index_statement FROM @statement;
EXECUTE add_index_statement;
DEALLOCATE PREPARE add_index_statement;

SET @add_index := (SELECT COUNT(*) = 0 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order' AND `INDEX_NAME` = 'idx_order_placed_by_customer_id');
SET @statement := IF(@add_index, 'ALTER TABLE `order` ADD INDEX `idx_order_placed_by_customer_id` (`placed_by_customer_id`)', 'DO 0');
PREPARE add_index_statement FROM @statement;
EXECUTE add_index_statement;
DEALLOCATE PREPARE add_index_statement;

SET @add_foreign_key := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLE_CONSTRAINTS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order' AND `CONSTRAINT_NAME` = 'fk_order_company_id');
SET @statement := IF(@add_foreign_key, 'ALTER TABLE `order` ADD CONSTRAINT `fk_order_company_id` FOREIGN KEY (`company_id`) REFERENCES `company` (`id`) ON UPDATE RESTRICT ON DELETE RESTRICT', 'DO 0');
PREPARE add_foreign_key_statement FROM @statement;
EXECUTE add_foreign_key_statement;
DEALLOCATE PREPARE add_foreign_key_statement;

SET @add_foreign_key := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLE_CONSTRAINTS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order' AND `CONSTRAINT_NAME` = 'fk_order_placed_by_customer_id');
SET @statement := IF(@add_foreign_key, 'ALTER TABLE `order` ADD CONSTRAINT `fk_order_placed_by_customer_id` FOREIGN KEY (`placed_by_customer_id`) REFERENCES `customer` (`id`) ON UPDATE RESTRICT ON DELETE SET NULL', 'DO 0');
PREPARE add_foreign_key_statement FROM @statement;
EXECUTE add_foreign_key_statement;
DEALLOCATE PREPARE add_foreign_key_statement;

-- The roles every company may give: one row per code with no company, added
-- only when no such row exists, so a role an administrator already created or
-- edited keeps its permissions. Their titles are read back by code.
INSERT INTO `company_role` (`code`, `company_id`, `permissions`, `created_at`, `updated_at`)
SELECT 'company_admin', NULL, '["order.place","order.view_own","order.view_company","address.manage_shared","buyer.manage","company.edit","quote.request"]', NOW(), NOW() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `company_role` WHERE `code` = 'company_admin' AND `company_id` IS NULL);

INSERT INTO `company_role` (`code`, `company_id`, `permissions`, `created_at`, `updated_at`)
SELECT 'buyer', NULL, '["order.place","order.view_own","quote.request"]', NOW(), NOW() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `company_role` WHERE `code` = 'buyer' AND `company_id` IS NULL);

INSERT INTO `company_role` (`code`, `company_id`, `permissions`, `created_at`, `updated_at`)
SELECT 'approver', NULL, '["order.view_own","order.view_company","order.approve"]', NOW(), NOW() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `company_role` WHERE `code` = 'approver' AND `company_id` IS NULL);

SET @company_role_company_admin_id := (SELECT `id` FROM `company_role` WHERE `code` = 'company_admin' AND `company_id` IS NULL ORDER BY `id` LIMIT 1);

INSERT IGNORE INTO `company_role_i18n` (`id`, `locale`, `title`) VALUES
    (@company_role_company_admin_id, 'cs_CZ', NULL),
    (@company_role_company_admin_id, 'de_DE', 'Unternehmensadministrator'),
    (@company_role_company_admin_id, 'en_US', 'Company administrator'),
    (@company_role_company_admin_id, 'es_ES', 'Administrador de la empresa'),
    (@company_role_company_admin_id, 'fr_FR', 'Administrateur de la société'),
    (@company_role_company_admin_id, 'it_IT', 'Amministratore dell''azienda'),
    (@company_role_company_admin_id, 'nl_NL', 'Bedrijfsbeheerder'),
    (@company_role_company_admin_id, 'ru_RU', 'Администратор компании');

SET @company_role_buyer_id := (SELECT `id` FROM `company_role` WHERE `code` = 'buyer' AND `company_id` IS NULL ORDER BY `id` LIMIT 1);

INSERT IGNORE INTO `company_role_i18n` (`id`, `locale`, `title`) VALUES
    (@company_role_buyer_id, 'cs_CZ', NULL),
    (@company_role_buyer_id, 'de_DE', 'Einkäufer'),
    (@company_role_buyer_id, 'en_US', 'Buyer'),
    (@company_role_buyer_id, 'es_ES', 'Comprador'),
    (@company_role_buyer_id, 'fr_FR', 'Acheteur'),
    (@company_role_buyer_id, 'it_IT', 'Acquirente'),
    (@company_role_buyer_id, 'nl_NL', 'Inkoper'),
    (@company_role_buyer_id, 'ru_RU', 'Покупатель');

SET @company_role_approver_id := (SELECT `id` FROM `company_role` WHERE `code` = 'approver' AND `company_id` IS NULL ORDER BY `id` LIMIT 1);

INSERT IGNORE INTO `company_role_i18n` (`id`, `locale`, `title`) VALUES
    (@company_role_approver_id, 'cs_CZ', NULL),
    (@company_role_approver_id, 'de_DE', 'Genehmiger'),
    (@company_role_approver_id, 'en_US', 'Approver'),
    (@company_role_approver_id, 'es_ES', 'Aprobador'),
    (@company_role_approver_id, 'fr_FR', 'Valideur'),
    (@company_role_approver_id, 'it_IT', 'Approvatore'),
    (@company_role_approver_id, 'nl_NL', 'Goedkeurder'),
    (@company_role_approver_id, 'ru_RU', 'Утверждающий');

-- The back office needs the resource to exist before a profile can be granted it.
INSERT IGNORE INTO `resource` (`code`, `created_at`, `updated_at`) VALUES
    ('admin.company', NOW(), NOW());

SET @company_resource_id := (SELECT `id` FROM `resource` WHERE `code` = 'admin.company');

INSERT IGNORE INTO `resource_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`) VALUES
    (@company_resource_id, 'cs_CZ', NULL, NULL, NULL, NULL),
    (@company_resource_id, 'de_DE', 'Unternehmen', NULL, NULL, NULL),
    (@company_resource_id, 'en_US', 'Companies', NULL, NULL, NULL),
    (@company_resource_id, 'es_ES', 'Empresas', NULL, NULL, NULL),
    (@company_resource_id, 'fr_FR', 'Sociétés', NULL, NULL, NULL),
    (@company_resource_id, 'it_IT', 'Aziende', NULL, NULL, NULL),
    (@company_resource_id, 'nl_NL', 'Bedrijven', NULL, NULL, NULL),
    (@company_resource_id, 'ru_RU', 'Компании', NULL, NULL, NULL);

-- ---------------------------------------------------------------------
-- E-mail sent to the address a company invites to join it
-- ---------------------------------------------------------------------

INSERT IGNORE INTO `message` (`name`, `secured`, `text_template_file_name`, `html_template_file_name`, `created_at`, `updated_at`) VALUES
    ('company_invitation', NULL, 'company_invitation.txt', 'company_invitation.html', NOW(), NOW());

SET @company_invitation_message_id := (SELECT `id` FROM `message` WHERE `name` = 'company_invitation');

INSERT IGNORE INTO `message_i18n` (`id`, `locale`, `title`, `subject`) VALUES
    (@company_invitation_message_id, 'cs_CZ', NULL, 'Připojte se k {{ company_name }} na {{ config("store_name") }}'),
    (@company_invitation_message_id, 'de_DE', 'Einladung, einem Unternehmen beizutreten, an die eingeladene Person gesendet', 'Treten Sie {{ company_name }} bei {{ config("store_name") }} bei'),
    (@company_invitation_message_id, 'en_US', 'Invitation to join a company, sent to the person invited', 'Join {{ company_name }} on {{ config("store_name") }}'),
    (@company_invitation_message_id, 'es_ES', 'Invitación a unirse a una empresa, enviada a la persona invitada', 'Únase a {{ company_name }} en {{ config("store_name") }}'),
    (@company_invitation_message_id, 'fr_FR', 'Invitation à rejoindre une société, envoyée à la personne invitée', 'Rejoignez {{ company_name }} sur {{ config("store_name") }}'),
    (@company_invitation_message_id, 'it_IT', NULL, 'Unisciti a {{ company_name }} su {{ config("store_name") }}'),
    (@company_invitation_message_id, 'nl_NL', 'Uitnodiging om zich bij een bedrijf aan te sluiten, verstuurd aan de uitgenodigde persoon', 'Word lid van {{ company_name }} bij {{ config("store_name") }}'),
    (@company_invitation_message_id, 'ru_RU', 'Приглашение присоединиться к компании, отправленное приглашённому', 'Присоединяйтесь к {{ company_name }} в {{ config("store_name") }}');

-- ---------------------------------------------------------------------
-- Purchase lists: decimal quantities
--
-- `customer_list_item.quantity` holds what a buyer saves for a sale element,
-- 1.25 kg of a product sold by measure as well as 3 pieces. It moves from an
-- INTEGER to a DOUBLE, as `cart_item.quantity` did in 3.4.0. A whole number
-- converts as it is: no saved list changes. The statement runs only while the
-- column is still an integer, so the script can be replayed.
--
SET @list_quantity_to_double := (SELECT COUNT(*) = 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'customer_list_item' AND `COLUMN_NAME` = 'quantity' AND `DATA_TYPE` = 'int');
SET @statement := IF(@list_quantity_to_double, 'ALTER TABLE `customer_list_item` MODIFY `quantity` DOUBLE NOT NULL', 'DO 0');
PREPARE list_quantity_to_double_statement FROM @statement;
EXECUTE list_quantity_to_double_statement;
DEALLOCATE PREPARE list_quantity_to_double_statement;

-- ---------------------------------------------------------------------
-- PDF hooks of the picking slip template
--
-- The picking slip template calls these hooks, but no seed declared them: a module
-- subscribing to one was dropped when the container was built ("Hook preparation.css
-- is unknown."). A hook is only added when no PDF hook has its code, and its titles
-- only for the languages it has none in. The script can be replayed.
-- ---------------------------------------------------------------------

INSERT INTO `hook` (`code`, `type`, `by_module`, `block`, `native`, `activate`, `position`, `created_at`, `updated_at`)
SELECT `missing`.`code`, 3, 0, 0, 1, 1, 1, NOW(), NOW()
FROM (
    SELECT 'preparation.css' AS `code`
    UNION ALL SELECT 'preparation.after-information'
    UNION ALL SELECT 'preparation.product-location'
) AS `missing`
WHERE NOT EXISTS (SELECT 1 FROM `hook` WHERE `hook`.`code` = `missing`.`code` AND `hook`.`type` = 3);

-- English and French titles, as the fresh install seeds them: the other languages have no wording yet.
INSERT INTO `hook_i18n` (`id`, `locale`, `title`, `chapo`, `description`)
SELECT `hook`.`id`, `lang`.`locale`,
    CASE `lang`.`locale` WHEN 'en_US' THEN `missing`.`title_en` WHEN 'fr_FR' THEN `missing`.`title_fr` ELSE NULL END,
    NULL, NULL
FROM (
    SELECT 'preparation.css' AS `code`, 'Picking slip - CSS' AS `title_en`, 'Bon de préparation - CSS' AS `title_fr`
    UNION ALL SELECT 'preparation.after-information', 'Picking slip - after the order information', 'Bon de préparation - après les informations de la commande'
    UNION ALL SELECT 'preparation.product-location', 'Picking slip - storage location of a line', 'Bon de préparation - emplacement de stockage d\'une ligne'
) AS `missing`
JOIN `hook` ON `hook`.`code` = `missing`.`code` AND `hook`.`type` = 3
JOIN (SELECT DISTINCT `locale` FROM `lang`) AS `lang`
WHERE NOT EXISTS (SELECT 1 FROM `hook_i18n` WHERE `hook_i18n`.`id` = `hook`.`id` AND `hook_i18n`.`locale` = `lang`.`locale`);

-- ---------------------------------------------------------------------
-- PDF hooks of the quote, supplier order, return and credit note templates
--
-- As for the picking slip above: the templates call these hooks and no seed declared
-- them, so the listener of a module was dropped. A hook is only added when no PDF hook
-- has its code, and its titles only for the languages it has none in. The script can
-- be replayed.
-- ---------------------------------------------------------------------

INSERT INTO `hook` (`code`, `type`, `by_module`, `block`, `native`, `activate`, `position`, `created_at`, `updated_at`)
SELECT `missing`.`code`, 3, 0, `missing`.`block`, 1, 1, 1, NOW(), NOW()
FROM (
    SELECT 'quote.css' AS `code`, 0 AS `block`
    UNION ALL SELECT 'quote.header', 0
    UNION ALL SELECT 'quote.after-information', 0
    UNION ALL SELECT 'quote.after-products', 0
    UNION ALL SELECT 'quote.after-summary', 0
    UNION ALL SELECT 'supplier_order.css', 0
    UNION ALL SELECT 'supplier_order.header', 0
    UNION ALL SELECT 'supplier_order.after-information', 0
    UNION ALL SELECT 'supplier_order.after-products', 0
    UNION ALL SELECT 'supplier_order.after-summary', 0
    UNION ALL SELECT 'order-return.css', 0
    UNION ALL SELECT 'order-return.header', 0
    UNION ALL SELECT 'order-return.after-information', 0
    UNION ALL SELECT 'order-return.after-summary', 0
    UNION ALL SELECT 'credit-note.css', 0
    UNION ALL SELECT 'credit-note.header', 0
    UNION ALL SELECT 'credit-note.footer-top', 0
    UNION ALL SELECT 'credit-note.imprint', 0
    UNION ALL SELECT 'credit-note.information', 1
    UNION ALL SELECT 'credit-note.after-information', 0
    UNION ALL SELECT 'credit-note.after-addresses', 0
    UNION ALL SELECT 'credit-note.detail', 0
    UNION ALL SELECT 'credit-note.after-detail', 0
    UNION ALL SELECT 'credit-note.after-products', 0
    UNION ALL SELECT 'credit-note.notice', 0
    UNION ALL SELECT 'credit-note.after-summary', 0
) AS `missing`
WHERE NOT EXISTS (SELECT 1 FROM `hook` WHERE `hook`.`code` = `missing`.`code` AND `hook`.`type` = 3);

-- English and French titles, as the fresh install seeds them: the other languages have no wording yet.
INSERT INTO `hook_i18n` (`id`, `locale`, `title`, `chapo`, `description`)
SELECT `hook`.`id`, `lang`.`locale`,
    CASE `lang`.`locale` WHEN 'en_US' THEN `missing`.`title_en` WHEN 'fr_FR' THEN `missing`.`title_fr` ELSE NULL END,
    NULL, NULL
FROM (
    SELECT 'quote.css' AS `code`, 'Quote - CSS' AS `title_en`, 'Devis - CSS' AS `title_fr`
    UNION ALL SELECT 'quote.header', 'Quote - in the header', 'Devis - dans l\'en-tête'
    UNION ALL SELECT 'quote.after-information', 'Quote - after the information area', 'Devis - après la zone d\'informations'
    UNION ALL SELECT 'quote.after-products', 'Quote - after product listing', 'Devis - après la liste des produits'
    UNION ALL SELECT 'quote.after-summary', 'Quote - after the quote summary', 'Devis - après le résumé du devis'
    UNION ALL SELECT 'supplier_order.css', 'Supplier order - CSS', 'Commande fournisseur - CSS'
    UNION ALL SELECT 'supplier_order.header', 'Supplier order - in the header', 'Commande fournisseur - dans l\'en-tête'
    UNION ALL SELECT 'supplier_order.after-information', 'Supplier order - after the information area', 'Commande fournisseur - après la zone d\'informations'
    UNION ALL SELECT 'supplier_order.after-products', 'Supplier order - after product listing', 'Commande fournisseur - après la liste des produits'
    UNION ALL SELECT 'supplier_order.after-summary', 'Supplier order - after the order summary', 'Commande fournisseur - après le résumé de la commande'
    UNION ALL SELECT 'order-return.css', 'Return slip - CSS', 'Bon de retour - CSS'
    UNION ALL SELECT 'order-return.header', 'Return slip - in the header', 'Bon de retour - dans l\'en-tête'
    UNION ALL SELECT 'order-return.after-information', 'Return slip - after the information area', 'Bon de retour - après la zone d\'informations'
    UNION ALL SELECT 'order-return.after-summary', 'Return slip - after the return summary', 'Bon de retour - après le résumé du retour'
    UNION ALL SELECT 'credit-note.css', 'Credit note - CSS', 'Avoir - CSS'
    UNION ALL SELECT 'credit-note.header', 'Credit note - in the header', 'Avoir - dans l\'en-tête'
    UNION ALL SELECT 'credit-note.footer-top', 'Credit note - at the top of the footer', 'Avoir - en haut du pied de page'
    UNION ALL SELECT 'credit-note.imprint', 'Credit note - imprint', 'Avoir - mentions légales'
    UNION ALL SELECT 'credit-note.information', 'Credit note - at the bottom of information area', 'Avoir - en bas de la zone d\'informations'
    UNION ALL SELECT 'credit-note.after-information', 'Credit note - after the information area', 'Avoir - après la zone d\'informations'
    UNION ALL SELECT 'credit-note.after-addresses', 'Credit note - after the address area', 'Avoir - après la zone d\'adresses'
    UNION ALL SELECT 'credit-note.detail', 'Credit note - additional line information', 'Avoir - informations additionnelles pour une ligne'
    UNION ALL SELECT 'credit-note.after-detail', 'Credit note - after a line', 'Avoir - après une ligne'
    UNION ALL SELECT 'credit-note.after-products', 'Credit note - after product listing', 'Avoir - après la liste des produits'
    UNION ALL SELECT 'credit-note.notice', 'Credit note - notice area', 'Avoir - zone de mention'
    UNION ALL SELECT 'credit-note.after-summary', 'Credit note - after the credit note summary', 'Avoir - après le résumé de l\'avoir'
) AS `missing`
JOIN `hook` ON `hook`.`code` = `missing`.`code` AND `hook`.`type` = 3
JOIN (SELECT DISTINCT `locale` FROM `lang`) AS `lang`
WHERE NOT EXISTS (SELECT 1 FROM `hook_i18n` WHERE `hook_i18n`.`id` = `hook`.`id` AND `hook_i18n`.`locale` = `lang`.`locale`);

-- ---------------------------------------------------------------------
-- Name of the picking slip view in the PDF template
--
-- `pdf_preparation_file` names the picking slip view of the PDF template, as
-- `pdf_invoice_file` and `pdf_delivery_file` name the two other documents, and
-- starts the name of the file downloaded. INSERT IGNORE leaves a value a shop
-- already wrote. Replaying the script changes nothing.
-- ---------------------------------------------------------------------

INSERT IGNORE INTO `config` (`name`, `value`, `secured`, `hidden`, `created_at`, `updated_at`) VALUES
    ('pdf_preparation_file', 'preparation', 0, 0, NOW(), NOW());

INSERT IGNORE INTO `config_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`)
SELECT `config`.`id`, 'en_US', 'Name of the picking slip view in the current PDF template (without extension)', NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'pdf_preparation_file'
UNION ALL
SELECT `config`.`id`, 'fr_FR', 'Nom de la vue du bon de préparation dans le modèle PDF en cours (sans extension)', NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'pdf_preparation_file'
UNION ALL
SELECT `config`.`id`, 'cs_CZ', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'pdf_preparation_file'
UNION ALL
SELECT `config`.`id`, 'de_DE', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'pdf_preparation_file'
UNION ALL
SELECT `config`.`id`, 'es_ES', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'pdf_preparation_file'
UNION ALL
SELECT `config`.`id`, 'it_IT', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'pdf_preparation_file'
UNION ALL
SELECT `config`.`id`, 'nl_NL', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'pdf_preparation_file'
UNION ALL
SELECT `config`.`id`, 'ru_RU', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'pdf_preparation_file';

-- ---------------------------------------------------------------------
-- Search dictionary
-- ---------------------------------------------------------------------

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'search_synonym');
SET @statement := IF(@create_table, 'CREATE TABLE `search_synonym` (`id` INTEGER NOT NULL AUTO_INCREMENT, `lang_id` INTEGER NOT NULL, `term` VARCHAR(255) NOT NULL, `synonyms` TEXT NOT NULL, `bidirectional` TINYINT DEFAULT 0 NOT NULL, `active` TINYINT DEFAULT 1 NOT NULL, `created_at` DATETIME, `updated_at` DATETIME, PRIMARY KEY (`id`), UNIQUE INDEX `search_synonym_lang_term_UNIQUE` (`lang_id`, `term`), CONSTRAINT `fk_search_synonym_lang_id` FOREIGN KEY (`lang_id`) REFERENCES `lang` (`id`) ON UPDATE RESTRICT ON DELETE CASCADE) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci ROW_FORMAT=DYNAMIC', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'search_term_redirect');
SET @statement := IF(@create_table, 'CREATE TABLE `search_term_redirect` (`id` INTEGER NOT NULL AUTO_INCREMENT, `lang_id` INTEGER NOT NULL, `term` VARCHAR(255) NOT NULL, `target_type` VARCHAR(16) NOT NULL, `target_id` INTEGER, `url` VARCHAR(2048), `active` TINYINT DEFAULT 1 NOT NULL, `created_at` DATETIME, `updated_at` DATETIME, PRIMARY KEY (`id`), UNIQUE INDEX `search_term_redirect_lang_term_UNIQUE` (`lang_id`, `term`), INDEX `idx_search_term_redirect_target` (`target_type`, `target_id`), CONSTRAINT `fk_search_term_redirect_lang_id` FOREIGN KEY (`lang_id`) REFERENCES `lang` (`id`) ON UPDATE RESTRICT ON DELETE CASCADE) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci ROW_FORMAT=DYNAMIC', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

-- ---------------------------------------------------------------------
-- Payment refund right
-- ---------------------------------------------------------------------
-- Giving money back is a right of its own, distinct from editing orders and from
-- taking money. It is granted to no profile. Replaying the script changes nothing.
--
-- setup/update/php/3.5.0.php then writes the capture of each order paid before the
-- payment journal of 3.4.0, so that what it collected can be refunded.
-- ---------------------------------------------------------------------

INSERT IGNORE INTO `resource` (`code`, `created_at`, `updated_at`) VALUES
    ('admin.order.payment-refund', NOW(), NOW());

SET @payment_refund_resource_id := (SELECT `id` FROM `resource` WHERE `code` = 'admin.order.payment-refund');

INSERT IGNORE INTO `resource_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`) VALUES
    (@payment_refund_resource_id, 'cs_CZ', 'Vrácení platby objednávky', NULL, NULL, NULL),
    (@payment_refund_resource_id, 'de_DE', 'Erstattung der Bestellzahlung', NULL, NULL, NULL),
    (@payment_refund_resource_id, 'en_US', 'Order payment refund', NULL, NULL, NULL),
    (@payment_refund_resource_id, 'es_ES', 'Reembolso del pago del pedido', NULL, NULL, NULL),
    (@payment_refund_resource_id, 'fr_FR', 'Remboursement du paiement d\'une commande', NULL, NULL, NULL),
    (@payment_refund_resource_id, 'it_IT', 'Rimborso del pagamento dell\'ordine', NULL, NULL, NULL),
    (@payment_refund_resource_id, 'nl_NL', 'Terugbetaling van de orderbetaling', NULL, NULL, NULL),
    (@payment_refund_resource_id, 'ru_RU', 'Возврат оплаты заказа', NULL, NULL, NULL);

-- ---------------------------------------------------------------------
-- Sale units: low stock threshold
--
-- `sale_unit_product_sale_elements.low_stock_threshold` is the stock level of
-- a sale unit at or under which the shop owner is alerted. Empty, the sale unit
-- takes the threshold of its sale element, then the shop-wide one: no existing
-- shop changes behaviour and no row is rewritten. The column is added only when
-- missing, so the script can be replayed.
-- ---------------------------------------------------------------------

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'sale_unit_product_sale_elements' AND `COLUMN_NAME` = 'low_stock_threshold');
SET @statement := IF(@add_column, 'ALTER TABLE `sale_unit_product_sale_elements` ADD `low_stock_threshold` DOUBLE COMMENT \'stock level at or under which the shop owner is alerted for this sale unit; null: the threshold of the sale element\' AFTER `quantity`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

-- ---------------------------------------------------------------------
-- Trade terms and credit account
--
-- A set of trade terms (`trade_terms`, titled in `trade_terms_i18n`) names the
-- commercial conditions of a customer: payment delay, early payment discount,
-- free delivery threshold, credit limit. It is assigned to a customer group, a
-- customer or a company (`trade_terms_assignment`) and allows or denies payment
-- and delivery modules (`trade_terms_module`). `order_settlement` holds what a
-- customer paid on an order, never deleted, only cancelled. `order.outstanding`
-- flags the orders that count in the outstanding of their customer,
-- `order.due_date` is the day an invoice falls due, and `customer.credit_blocked`
-- and `customer.credit_override_until` are the decisions of the shop on the
-- credit of a customer. A shop that uses none of it is untouched: every new
-- column is nullable or defaults to 0, and no row is rewritten.
--
-- The setting `credit_outstanding_includes_unshipped` says whether an order not
-- invoiced nor shipped yet counts in the outstanding (INSERT IGNORE leaves a
-- value a shop already wrote). The right `admin.customer.credit` is granted to
-- no profile.
--
-- Replayable, as the company block: each table is created through
-- PREPARE/EXECUTE only when it is missing, each column, index and foreign key
-- is added only when missing.
-- ---------------------------------------------------------------------

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'trade_terms');
SET @statement := IF(@create_table, 'CREATE TABLE `trade_terms`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `code` VARCHAR(64) NOT NULL COMMENT \'stable machine name a deployment references a set of trade terms by, not meant as a label\',
    `payment_delay_days` INTEGER DEFAULT 0 NOT NULL COMMENT \'days between the start of the delay and the due date of an invoice\',
    `payment_delay_start` VARCHAR(16) DEFAULT \'invoice_date\' NOT NULL COMMENT \'where the delay starts: invoice_date (the due date is the invoice date plus the delay) or end_of_month (the end of the month that date falls in)\',
    `early_payment_discount` DECIMAL(16,6) COMMENT \'the discount, as a percentage, for an early payment; informative, shown and never applied by the shop\',
    `free_shipping_from` DECIMAL(16,6) COMMENT \'the order amount from which delivery is free for the customers of these terms, in the currency of the shop; NULL when the terms give no free delivery\',
    `credit_limit` DECIMAL(16,6) COMMENT \'the outstanding the customers of these terms may reach by paying on account, in the currency of the shop; NULL for no right to pay on account\',
    `priority` INTEGER DEFAULT 100 NOT NULL COMMENT \'the order in which the sets are looked up for a customer, lowest first, a tie goes to the set assigned to the customer, then to their company, then to their group, then to the oldest set\',
    `active` TINYINT DEFAULT 1 NOT NULL COMMENT \'a set turned off applies to nobody, and is kept with its assignments\',
    `restricts_payment_modules` TINYINT DEFAULT 0 NOT NULL COMMENT \'1 once the last payment module these terms allowed was deleted: every payment module they do not allow stays closed; back to 0 when one is allowed again\',
    `restricts_delivery_modules` TINYINT DEFAULT 0 NOT NULL COMMENT \'1 once the last delivery module these terms allowed was deleted: every delivery module they do not allow stays closed; back to 0 when one is allowed again\',
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `trade_terms_code_unique` (`code`),
    INDEX `idx_trade_terms_priority` (`priority`)
) ENGINE=InnoDB CHARACTER SET=\'utf8mb4\' COLLATE=\'utf8mb4_general_ci\' ROW_FORMAT=DYNAMIC;', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'trade_terms_i18n');
SET @statement := IF(@create_table, 'CREATE TABLE `trade_terms_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT \'en_US\' NOT NULL,
    `title` VARCHAR(255),
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `trade_terms_i18n_fk_dddcf3`
        FOREIGN KEY (`id`)
        REFERENCES `trade_terms` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET=\'utf8mb4\' COLLATE=\'utf8mb4_general_ci\' ROW_FORMAT=DYNAMIC;', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'trade_terms_assignment');
SET @statement := IF(@create_table, 'CREATE TABLE `trade_terms_assignment`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `trade_terms_id` INTEGER NOT NULL,
    `customer_group_id` INTEGER COMMENT \'the customer group the terms are assigned to; exactly one of customer_group_id, customer_id and company_id is set\',
    `customer_id` INTEGER COMMENT \'the customer the terms are assigned to; exactly one of customer_group_id, customer_id and company_id is set\',
    `company_id` INTEGER COMMENT \'the company the terms are assigned to; exactly one of customer_group_id, customer_id and company_id is set\',
    PRIMARY KEY (`id`),
    UNIQUE INDEX `trade_terms_assignment_group_unique` (`trade_terms_id`, `customer_group_id`),
    UNIQUE INDEX `trade_terms_assignment_customer_unique` (`trade_terms_id`, `customer_id`),
    UNIQUE INDEX `trade_terms_assignment_company_unique` (`trade_terms_id`, `company_id`),
    INDEX `idx_trade_terms_assignment_customer_group_id` (`customer_group_id`),
    INDEX `idx_trade_terms_assignment_customer_id` (`customer_id`),
    INDEX `idx_trade_terms_assignment_company_id` (`company_id`),
    CONSTRAINT `fk_trade_terms_assignment_trade_terms_id`
        FOREIGN KEY (`trade_terms_id`)
        REFERENCES `trade_terms` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_trade_terms_assignment_customer_group_id`
        FOREIGN KEY (`customer_group_id`)
        REFERENCES `customer_group` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_trade_terms_assignment_customer_id`
        FOREIGN KEY (`customer_id`)
        REFERENCES `customer` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_trade_terms_assignment_company_id`
        FOREIGN KEY (`company_id`)
        REFERENCES `company` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET=\'utf8mb4\' COLLATE=\'utf8mb4_general_ci\' ROW_FORMAT=DYNAMIC;', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'trade_terms_module');
SET @statement := IF(@create_table, 'CREATE TABLE `trade_terms_module`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `trade_terms_id` INTEGER NOT NULL,
    `module_id` INTEGER NOT NULL,
    `access` VARCHAR(5) NOT NULL COMMENT \'deny: the payment or delivery module is closed to the customers of these terms, always; allow: once a set allows a module of a kind (payment or delivery), only the modules of that kind it allows stay open\',
    PRIMARY KEY (`id`),
    UNIQUE INDEX `trade_terms_module_unique` (`trade_terms_id`, `module_id`),
    INDEX `idx_trade_terms_module_module_id` (`module_id`),
    CONSTRAINT `fk_trade_terms_module_trade_terms_id`
        FOREIGN KEY (`trade_terms_id`)
        REFERENCES `trade_terms` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_trade_terms_module_module_id`
        FOREIGN KEY (`module_id`)
        REFERENCES `module` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET=\'utf8mb4\' COLLATE=\'utf8mb4_general_ci\' ROW_FORMAT=DYNAMIC;', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_settlement');
SET @statement := IF(@create_table, 'CREATE TABLE `order_settlement`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `order_id` INTEGER NOT NULL,
    `amount` DECIMAL(16,6) NOT NULL COMMENT \'what the customer paid, in the currency of the order\',
    `currency_id` INTEGER NOT NULL,
    `paid_at` DATE NOT NULL COMMENT \'the day the money was received\',
    `method` VARCHAR(100) NOT NULL COMMENT \'how it was paid: a transfer, a cheque, ...\',
    `reference` VARCHAR(255) COMMENT \'the reference of the payment, such as the number of the transfer or of the cheque\',
    `note` TEXT COMMENT \'a note of the administrator, plain text\',
    `admin_id` INTEGER NOT NULL COMMENT \'the administrator who recorded the settlement; a plain column, the settlement outlives the account\',
    `admin_login` VARCHAR(100) NOT NULL COMMENT \'the login of that administrator when the settlement was recorded\',
    `cancelled_at` DATETIME COMMENT \'when the settlement was cancelled, NULL for a settlement that counts; a settlement is never deleted\',
    `cancelled_by_admin_id` INTEGER COMMENT \'the administrator who cancelled the settlement; a plain column\',
    `cancel_reason` VARCHAR(255) COMMENT \'why the settlement was cancelled\',
    `replaces_settlement_id` INTEGER COMMENT \'the settlement this one replaces: it was cancelled and this one was entered in its place, NULL for a settlement that replaces none; a plain trace, never rewritten\',
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    INDEX `idx_order_settlement_order_id` (`order_id`),
    INDEX `idx_order_settlement_currency_id` (`currency_id`),
    UNIQUE INDEX `uniq_order_settlement_replaces_settlement_id` (`replaces_settlement_id`),
    CONSTRAINT `fk_order_settlement_order_id`
        FOREIGN KEY (`order_id`)
        REFERENCES `order` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_order_settlement_currency_id`
        FOREIGN KEY (`currency_id`)
        REFERENCES `currency` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT,
    CONSTRAINT `fk_order_settlement_replaces_settlement_id`
        FOREIGN KEY (`replaces_settlement_id`)
        REFERENCES `order_settlement` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET=\'utf8mb4\' COLLATE=\'utf8mb4_general_ci\' ROW_FORMAT=DYNAMIC;', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_settlement' AND `COLUMN_NAME` = 'replaces_settlement_id');
SET @statement := IF(@add_column, 'ALTER TABLE `order_settlement` ADD COLUMN `replaces_settlement_id` INTEGER COMMENT ''the settlement this one replaces: it was cancelled and this one was entered in its place, NULL for a settlement that replaces none; a plain trace, never rewritten'' AFTER `cancel_reason`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_index := (SELECT COUNT(*) = 0 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_settlement' AND `INDEX_NAME` = 'uniq_order_settlement_replaces_settlement_id');
SET @statement := IF(@add_index, 'ALTER TABLE `order_settlement` ADD UNIQUE INDEX `uniq_order_settlement_replaces_settlement_id` (`replaces_settlement_id`)', 'DO 0');
PREPARE add_index_statement FROM @statement;
EXECUTE add_index_statement;
DEALLOCATE PREPARE add_index_statement;

SET @add_foreign_key := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLE_CONSTRAINTS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_settlement' AND `CONSTRAINT_NAME` = 'fk_order_settlement_replaces_settlement_id');
SET @statement := IF(@add_foreign_key, 'ALTER TABLE `order_settlement` ADD CONSTRAINT `fk_order_settlement_replaces_settlement_id` FOREIGN KEY (`replaces_settlement_id`) REFERENCES `order_settlement` (`id`) ON UPDATE RESTRICT ON DELETE SET NULL', 'DO 0');
PREPARE add_foreign_key_statement FROM @statement;
EXECUTE add_foreign_key_statement;
DEALLOCATE PREPARE add_foreign_key_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'customer' AND `COLUMN_NAME` = 'credit_blocked');
SET @statement := IF(@add_column, 'ALTER TABLE `customer` ADD COLUMN `credit_blocked` TINYINT DEFAULT 0 NOT NULL COMMENT ''1 when the shop refuses the customer the payment on account, whatever their available credit'' AFTER `customer_group_id`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'customer' AND `COLUMN_NAME` = 'credit_override_until');
SET @statement := IF(@add_column, 'ALTER TABLE `customer` ADD COLUMN `credit_override_until` DATETIME COMMENT ''a one-off overrun of the credit limit is granted until this moment, NULL when none; past it the grant ends by itself'' AFTER `credit_blocked`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'customer_version' AND `COLUMN_NAME` = 'credit_blocked');
SET @statement := IF(@add_column, 'ALTER TABLE `customer_version` ADD COLUMN `credit_blocked` TINYINT DEFAULT 0 NOT NULL COMMENT ''1 when the shop refuses the customer the payment on account, whatever their available credit'' AFTER `customer_group_id`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'customer_version' AND `COLUMN_NAME` = 'credit_override_until');
SET @statement := IF(@add_column, 'ALTER TABLE `customer_version` ADD COLUMN `credit_override_until` DATETIME COMMENT ''a one-off overrun of the credit limit is granted until this moment, NULL when none; past it the grant ends by itself'' AFTER `credit_blocked`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order' AND `COLUMN_NAME` = 'due_date');
SET @statement := IF(@add_column, 'ALTER TABLE `order` ADD COLUMN `due_date` DATE COMMENT ''the day the invoice falls due, calculated from the invoice date and the trade terms of the customer when the order is invoiced; NULL until then, or when the customer has no terms'' AFTER `placed_by_customer_id`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order' AND `COLUMN_NAME` = 'outstanding');
SET @statement := IF(@add_column, 'ALTER TABLE `order` ADD COLUMN `outstanding` TINYINT DEFAULT 0 NOT NULL COMMENT ''1 when the order counts in the outstanding of its customer (a payment on account), until it is settled, cancelled or refunded'' AFTER `due_date`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_version' AND `COLUMN_NAME` = 'due_date');
SET @statement := IF(@add_column, 'ALTER TABLE `order_version` ADD COLUMN `due_date` DATE COMMENT ''the day the invoice falls due, calculated from the invoice date and the trade terms of the customer when the order is invoiced; NULL until then, or when the customer has no terms'' AFTER `placed_by_customer_id`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_version' AND `COLUMN_NAME` = 'outstanding');
SET @statement := IF(@add_column, 'ALTER TABLE `order_version` ADD COLUMN `outstanding` TINYINT DEFAULT 0 NOT NULL COMMENT ''1 when the order counts in the outstanding of its customer (a payment on account), until it is settled, cancelled or refunded'' AFTER `due_date`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_index := (SELECT COUNT(*) = 0 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order' AND `INDEX_NAME` = 'idx_order_customer_id_outstanding');
SET @statement := IF(@add_index, 'ALTER TABLE `order` ADD INDEX `idx_order_customer_id_outstanding` (`customer_id`, `outstanding`)', 'DO 0');
PREPARE add_index_statement FROM @statement;
EXECUTE add_index_statement;
DEALLOCATE PREPARE add_index_statement;

SET @add_index := (SELECT COUNT(*) = 0 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order' AND `INDEX_NAME` = 'idx_order_due_date');
SET @statement := IF(@add_index, 'ALTER TABLE `order` ADD INDEX `idx_order_due_date` (`due_date`)', 'DO 0');
PREPARE add_index_statement FROM @statement;
EXECUTE add_index_statement;
DEALLOCATE PREPARE add_index_statement;

INSERT IGNORE INTO `config` (`name`, `value`, `secured`, `hidden`, `created_at`, `updated_at`) VALUES
    ('credit_outstanding_includes_unshipped', '1', 0, 0, NOW(), NOW());

INSERT IGNORE INTO `config_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`)
SELECT `config`.`id`, 'en_US', 'Whether an order not invoiced nor shipped yet counts in the outstanding of a customer (1 = yes, 0 = no)', NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'credit_outstanding_includes_unshipped'
UNION ALL
SELECT `config`.`id`, 'fr_FR', 'Une commande ni facturée ni expédiée compte-t-elle dans l\'encours d\'un client (1 = oui, 0 = non)', NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'credit_outstanding_includes_unshipped'
UNION ALL
SELECT `config`.`id`, 'cs_CZ', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'credit_outstanding_includes_unshipped'
UNION ALL
SELECT `config`.`id`, 'de_DE', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'credit_outstanding_includes_unshipped'
UNION ALL
SELECT `config`.`id`, 'es_ES', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'credit_outstanding_includes_unshipped'
UNION ALL
SELECT `config`.`id`, 'it_IT', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'credit_outstanding_includes_unshipped'
UNION ALL
SELECT `config`.`id`, 'nl_NL', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'credit_outstanding_includes_unshipped'
UNION ALL
SELECT `config`.`id`, 'ru_RU', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'credit_outstanding_includes_unshipped';

-- The back office needs the resource to exist before a profile can be granted it.
INSERT IGNORE INTO `resource` (`code`, `created_at`, `updated_at`) VALUES
    ('admin.customer.credit', NOW(), NOW());

SET @customer_credit_resource_id := (SELECT `id` FROM `resource` WHERE `code` = 'admin.customer.credit');

INSERT IGNORE INTO `resource_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`) VALUES
    (@customer_credit_resource_id, 'cs_CZ', NULL, NULL, NULL, NULL),
    (@customer_credit_resource_id, 'de_DE', NULL, NULL, NULL, NULL),
    (@customer_credit_resource_id, 'en_US', 'Customer credit', NULL, NULL, NULL),
    (@customer_credit_resource_id, 'es_ES', NULL, NULL, NULL, NULL),
    (@customer_credit_resource_id, 'fr_FR', 'Crédit client', NULL, NULL, NULL),
    (@customer_credit_resource_id, 'it_IT', NULL, NULL, NULL, NULL),
    (@customer_credit_resource_id, 'nl_NL', NULL, NULL, NULL, NULL),
    (@customer_credit_resource_id, 'ru_RU', NULL, NULL, NULL, NULL);

-- ---------------------------------------------------------------------
-- The filters an export is launched with (the due payments export takes the
-- ones of its screen), kept on the job so that a worker runs it as it was asked.
-- ---------------------------------------------------------------------

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'export_job' AND `COLUMN_NAME` = 'filters');
SET @statement := IF(@add_column, 'ALTER TABLE `export_job` ADD `filters` TEXT COMMENT \'the filters of the screen the export was launched from, as JSON, NULL for an export launched without any\' AFTER `range_end`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

-- ---------------------------------------------------------------------
-- Search log
-- ---------------------------------------------------------------------

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'search_log');
SET @statement := IF(@create_table, 'CREATE TABLE `search_log` (`id` INTEGER NOT NULL AUTO_INCREMENT, `term` VARCHAR(255) NOT NULL, `lang_id` INTEGER NOT NULL, `result_count` INTEGER NOT NULL, `search_key` VARCHAR(32) NOT NULL, `converted` TINYINT DEFAULT 0 NOT NULL, `created_at` DATETIME NOT NULL, PRIMARY KEY (`id`), UNIQUE INDEX `search_log_search_key_UNIQUE` (`search_key`), INDEX `idx_search_log_created_at` (`created_at`), INDEX `idx_search_log_lang_term` (`lang_id`, `term`, `created_at`, `result_count`, `converted`), INDEX `fi_search_log_lang_id` (`lang_id`), CONSTRAINT `fk_search_log_lang_id` FOREIGN KEY (`lang_id`) REFERENCES `lang` (`id`) ON UPDATE RESTRICT ON DELETE CASCADE) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci ROW_FORMAT=DYNAMIC', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

INSERT IGNORE INTO `config` (`name`, `value`, `secured`, `hidden`, `created_at`, `updated_at`) VALUES
    ('search_log_enabled', '1', 0, 0, NOW(), NOW()),
    ('search_log_sample_rate', '100', 0, 0, NOW(), NOW()),
    ('search_log_retention_days', '90', 0, 0, NOW(), NOW());

DROP TEMPORARY TABLE IF EXISTS `config_title_seed`;

CREATE TEMPORARY TABLE `config_title_seed` (
    `name` VARCHAR(255) NOT NULL,
    `locale` CHAR(5) NOT NULL,
    `title` VARCHAR(255) NOT NULL
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci';

INSERT IGNORE INTO `config_title_seed` (`name`, `locale`, `title`) VALUES
    ('search_log_enabled', 'en_US', 'Keep a log of the searches of the shop (1 = yes, 0 = no)'),
    ('search_log_enabled', 'fr_FR', 'Tenir un journal des recherches de la boutique (1 = oui, 0 = non)'),
    ('search_log_sample_rate', 'en_US', 'Share of the searches written in the search log, in percent (100 = all)'),
    ('search_log_sample_rate', 'fr_FR', 'Part des recherches écrites dans le journal de recherche, en pourcentage (100 = toutes)'),
    ('search_log_retention_days', 'en_US', 'Days a search stays in the search log before the maintenance purge removes it'),
    ('search_log_retention_days', 'fr_FR', 'Nombre de jours pendant lesquels une recherche reste dans le journal avant que la purge de maintenance la supprime');

INSERT IGNORE INTO `config_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`)
SELECT `config`.`id`, `config_title_seed`.`locale`, `config_title_seed`.`title`, NULL, NULL, NULL
FROM `config`
INNER JOIN `config_title_seed` ON `config_title_seed`.`name` COLLATE utf8mb4_general_ci = `config`.`name`;

UPDATE `config_i18n`
INNER JOIN `config` ON `config`.`id` = `config_i18n`.`id`
INNER JOIN `config_title_seed` ON `config_title_seed`.`name` COLLATE utf8mb4_general_ci = `config`.`name` AND `config_title_seed`.`locale` COLLATE utf8mb4_general_ci = `config_i18n`.`locale`
SET `config_i18n`.`title` = `config_title_seed`.`title`
WHERE `config_i18n`.`title` IS NULL OR `config_i18n`.`title` = '';

INSERT IGNORE INTO `config_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`)
SELECT `config`.`id`, 'cs_CZ', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` IN ('search_log_enabled', 'search_log_sample_rate', 'search_log_retention_days')
UNION ALL
SELECT `config`.`id`, 'de_DE', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` IN ('search_log_enabled', 'search_log_sample_rate', 'search_log_retention_days')
UNION ALL
SELECT `config`.`id`, 'es_ES', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` IN ('search_log_enabled', 'search_log_sample_rate', 'search_log_retention_days')
UNION ALL
SELECT `config`.`id`, 'it_IT', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` IN ('search_log_enabled', 'search_log_sample_rate', 'search_log_retention_days')
UNION ALL
SELECT `config`.`id`, 'nl_NL', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` IN ('search_log_enabled', 'search_log_sample_rate', 'search_log_retention_days')
UNION ALL
SELECT `config`.`id`, 'ru_RU', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` IN ('search_log_enabled', 'search_log_sample_rate', 'search_log_retention_days');

DROP TEMPORARY TABLE IF EXISTS `config_title_seed`;

INSERT IGNORE INTO `resource` (`code`, `created_at`, `updated_at`) VALUES
    ('admin.search.log', NOW(), NOW());

SET @search_log_resource_id := (SELECT `id` FROM `resource` WHERE `code` = 'admin.search.log');

INSERT IGNORE INTO `resource_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`) VALUES
    (@search_log_resource_id, 'cs_CZ', NULL, NULL, NULL, NULL),
    (@search_log_resource_id, 'de_DE', NULL, NULL, NULL, NULL),
    (@search_log_resource_id, 'en_US', 'Search log', NULL, NULL, NULL),
    (@search_log_resource_id, 'es_ES', NULL, NULL, NULL, NULL),
    (@search_log_resource_id, 'fr_FR', 'Journal de recherche', NULL, NULL, NULL),
    (@search_log_resource_id, 'it_IT', NULL, NULL, NULL, NULL),
    (@search_log_resource_id, 'nl_NL', NULL, NULL, NULL, NULL),
    (@search_log_resource_id, 'ru_RU', NULL, NULL, NULL, NULL);

INSERT IGNORE INTO `profile_resource` (`profile_id`, `resource_id`, `access`, `created_at`, `updated_at`)
SELECT `profile_resource`.`profile_id`, @search_log_resource_id, 8, NOW(), NOW()
FROM `profile_resource`
INNER JOIN `resource` ON `resource`.`id` = `profile_resource`.`resource_id`
WHERE `resource`.`code` = 'admin.product' AND (`profile_resource`.`access` & 8) = 8;

-- ---------------------------------------------------------------------
-- Negotiated quotes
--
-- A buyer asks for a quote on a cart; the shop answers with revisions, line by
-- line, and the buyer accepts one, counters it or turns it down (`quote`,
-- `quote_revision`, `quote_item`, `quote_item_request`). An accepted quote is
-- paid through a cart that carries it (`cart.quote_id`, `cart_item.quote_item_id`,
-- `cart.set_aside_cart_id` for the ordinary cart set aside meanwhile) and gives at
-- most one order (`order.quote_id`, unique). A shop that never gets a quote is
-- untouched: every new column is nullable and no row is rewritten. The quote
-- mode starts disabled.
--
-- Replayable: each table is created through PREPARE/EXECUTE only when it is
-- missing, each column, index and foreign key is added only when missing, and
-- each setting, message and resource is inserted only when its name is unknown.
-- ---------------------------------------------------------------------

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'quote');
SET @statement := IF(@create_table, 'CREATE TABLE `quote`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `ref` VARCHAR(45) NOT NULL COMMENT \'the reference shown to the buyer and the shop, allocated when the quote is created\',
    `customer_id` INTEGER NOT NULL COMMENT \'the account the quote was requested by, or created for\',
    `company_id` INTEGER COMMENT \'the company the quote was requested for, NULL for a customer alone; kept when the company is deleted\',
    `state` VARCHAR(16) NOT NULL COMMENT \'draft, requested, quoted, countered, accepted, rejected, expired or ordered\',
    `current_revision` INTEGER DEFAULT 1 NOT NULL COMMENT \'the number of the revision the quote stands at\',
    `currency_id` INTEGER NOT NULL,
    `locale` VARCHAR(5) COMMENT \'the language of the buyer, frozen when the quote is sent\',
    `buyer_comment` TEXT COMMENT \'what the buyer wrote when they asked for the quote\',
    `needed_by` DATE COMMENT \'the day the buyer needs the goods by\',
    `valid_until` DATE COMMENT \'the last day the quote can be accepted\',
    `sent_at` DATETIME COMMENT \'when the quote was last sent to the buyer\',
    `reminded_at` DATETIME COMMENT \'when the shop last reminded the buyer of the quote\',
    `coupon_dropped` TINYINT DEFAULT 0 NOT NULL COMMENT \'the coupon of the cart the quote was requested from was dropped: 1 once the buyer was told\',
    `invoice_address_id` INTEGER,
    `delivery_address_id` INTEGER,
    `delivery_module_id` INTEGER COMMENT \'the carrier the shop picked with the postage it negotiated\',
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `uk_quote_ref` (`ref`),
    INDEX `idx_quote_state` (`state`),
    INDEX `idx_quote_customer_id` (`customer_id`),
    INDEX `idx_quote_company_id` (`company_id`),
    INDEX `idx_quote_valid_until` (`valid_until`),
    INDEX `idx_quote_currency_id` (`currency_id`),
    INDEX `idx_quote_invoice_address_id` (`invoice_address_id`),
    INDEX `idx_quote_delivery_address_id` (`delivery_address_id`),
    INDEX `idx_quote_delivery_module_id` (`delivery_module_id`),
    CONSTRAINT `fk_quote_customer_id`
        FOREIGN KEY (`customer_id`)
        REFERENCES `customer` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_quote_company_id`
        FOREIGN KEY (`company_id`)
        REFERENCES `company` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_quote_currency_id`
        FOREIGN KEY (`currency_id`)
        REFERENCES `currency` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT,
    CONSTRAINT `fk_quote_invoice_address_id`
        FOREIGN KEY (`invoice_address_id`)
        REFERENCES `address` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_quote_delivery_address_id`
        FOREIGN KEY (`delivery_address_id`)
        REFERENCES `address` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_quote_delivery_module_id`
        FOREIGN KEY (`delivery_module_id`)
        REFERENCES `module` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET=\'utf8mb4\' COLLATE=\'utf8mb4_general_ci\' ROW_FORMAT=DYNAMIC;', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'quote_revision');
SET @statement := IF(@create_table, 'CREATE TABLE `quote_revision`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `quote_id` INTEGER NOT NULL,
    `number` INTEGER NOT NULL COMMENT \'1 is the request of the buyer, each sending of the shop adds one\',
    `author` VARCHAR(16) NOT NULL COMMENT \'customer or admin: who wrote the revision\',
    `admin_id` INTEGER COMMENT \'the administrator who wrote the revision, NULL when the buyer did or once the administrator is deleted\',
    `state` VARCHAR(16) NOT NULL COMMENT \'draft while it can be changed, sent once it is final\',
    `merchant_note` TEXT COMMENT \'what the shop wrote to the buyer with the revision\',
    `discount` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL COMMENT \'the discount on the whole revision, taxes included\',
    `postage` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL COMMENT \'the postage of the revision, taxes excluded\',
    `total_untaxed` DECIMAL(16,6) COMMENT \'the total without taxes, frozen when the revision is sent\',
    `total_taxed` DECIMAL(16,6) COMMENT \'the total with taxes, frozen when the revision is sent\',
    `items_untaxed` DECIMAL(16,6) COMMENT \'the total of the lines without taxes, frozen when the revision is sent\',
    `items_tax` DECIMAL(16,6) COMMENT \'the taxes on the lines, frozen when the revision is sent\',
    `postage_tax` DECIMAL(16,6) COMMENT \'the taxes on the postage, frozen when the revision is sent\',
    `reverse_charge` TINYINT COMMENT \'1 when the buyer owes the VAT himself (reverse charge), frozen when the revision is sent\',
    `valid_until` DATE COMMENT \'the last day the revision can be accepted: chosen by the shop on a draft, kept as it was when the revision is sent\',
    `delivery_module_id` INTEGER COMMENT \'the carrier the revision proposes with its postage\',
    `sent_at` DATETIME COMMENT \'when the revision was sent\',
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `uk_quote_revision_quote_id_number` (`quote_id`, `number`),
    INDEX `idx_quote_revision_admin_id` (`admin_id`),
    INDEX `idx_quote_revision_delivery_module_id` (`delivery_module_id`),
    CONSTRAINT `fk_quote_revision_quote_id`
        FOREIGN KEY (`quote_id`)
        REFERENCES `quote` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_quote_revision_admin_id`
        FOREIGN KEY (`admin_id`)
        REFERENCES `admin` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_quote_revision_delivery_module_id`
        FOREIGN KEY (`delivery_module_id`)
        REFERENCES `module` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET=\'utf8mb4\' COLLATE=\'utf8mb4_general_ci\' ROW_FORMAT=DYNAMIC;', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

-- A revision table written by an earlier form of this script: the columns that freeze a revision
-- and the validity and carrier of a draft are added in the same order.
SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'quote_revision' AND `COLUMN_NAME` = 'items_untaxed');
SET @statement := IF(@add_column, 'ALTER TABLE `quote_revision` ADD COLUMN `items_untaxed` DECIMAL(16,6) COMMENT ''the total of the lines without taxes, frozen when the revision is sent'' AFTER `total_taxed`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'quote_revision' AND `COLUMN_NAME` = 'items_tax');
SET @statement := IF(@add_column, 'ALTER TABLE `quote_revision` ADD COLUMN `items_tax` DECIMAL(16,6) COMMENT ''the taxes on the lines, frozen when the revision is sent'' AFTER `items_untaxed`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'quote_revision' AND `COLUMN_NAME` = 'postage_tax');
SET @statement := IF(@add_column, 'ALTER TABLE `quote_revision` ADD COLUMN `postage_tax` DECIMAL(16,6) COMMENT ''the taxes on the postage, frozen when the revision is sent'' AFTER `items_tax`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'quote_revision' AND `COLUMN_NAME` = 'reverse_charge');
SET @statement := IF(@add_column, 'ALTER TABLE `quote_revision` ADD COLUMN `reverse_charge` TINYINT COMMENT ''1 when the buyer owes the VAT himself (reverse charge), frozen when the revision is sent'' AFTER `postage_tax`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'quote_revision' AND `COLUMN_NAME` = 'valid_until');
SET @statement := IF(@add_column, 'ALTER TABLE `quote_revision` ADD COLUMN `valid_until` DATE COMMENT ''the last day the revision can be accepted: chosen by the shop on a draft, kept as it was when the revision is sent'' AFTER `reverse_charge`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'quote_revision' AND `COLUMN_NAME` = 'delivery_module_id');
SET @statement := IF(@add_column, 'ALTER TABLE `quote_revision` ADD COLUMN `delivery_module_id` INTEGER COMMENT ''the carrier the revision proposes with its postage'' AFTER `valid_until`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_index := (SELECT COUNT(*) = 0 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'quote_revision' AND `INDEX_NAME` = 'idx_quote_revision_delivery_module_id');
SET @statement := IF(@add_index, 'ALTER TABLE `quote_revision` ADD INDEX `idx_quote_revision_delivery_module_id` (`delivery_module_id`)', 'DO 0');
PREPARE add_index_statement FROM @statement;
EXECUTE add_index_statement;
DEALLOCATE PREPARE add_index_statement;

SET @add_foreign_key := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLE_CONSTRAINTS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'quote_revision' AND `CONSTRAINT_NAME` = 'fk_quote_revision_delivery_module_id');
SET @statement := IF(@add_foreign_key, 'ALTER TABLE `quote_revision` ADD CONSTRAINT `fk_quote_revision_delivery_module_id` FOREIGN KEY (`delivery_module_id`) REFERENCES `module` (`id`) ON UPDATE RESTRICT ON DELETE SET NULL', 'DO 0');
PREPARE add_foreign_key_statement FROM @statement;
EXECUTE add_foreign_key_statement;
DEALLOCATE PREPARE add_foreign_key_statement;

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'quote_revision_address');
SET @statement := IF(@create_table, 'CREATE TABLE `quote_revision_address`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `quote_revision_id` INTEGER NOT NULL,
    `kind` VARCHAR(16) NOT NULL COMMENT \'invoice or delivery\',
    `firstname` VARCHAR(255),
    `lastname` VARCHAR(255),
    `company` VARCHAR(255),
    `address1` VARCHAR(255),
    `address2` VARCHAR(255),
    `address3` VARCHAR(255),
    `zipcode` VARCHAR(10),
    `city` VARCHAR(255),
    `country_id` INTEGER COMMENT \'kept when the country is deleted: the title below stays\',
    `country_title` VARCHAR(255) COMMENT \'the name of the country in the language of the quote when the revision was sent\',
    `vat_number` VARCHAR(20) COMMENT \'the VAT number of the address when the revision was sent\',
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `uk_quote_revision_address_quote_revision_id_kind` (`quote_revision_id`, `kind`),
    INDEX `idx_quote_revision_address_country_id` (`country_id`),
    CONSTRAINT `fk_quote_revision_address_quote_revision_id`
        FOREIGN KEY (`quote_revision_id`)
        REFERENCES `quote_revision` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_quote_revision_address_country_id`
        FOREIGN KEY (`country_id`)
        REFERENCES `country` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET=\'utf8mb4\' COLLATE=\'utf8mb4_general_ci\' ROW_FORMAT=DYNAMIC;', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'quote_item');
SET @statement := IF(@create_table, 'CREATE TABLE `quote_item`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `quote_revision_id` INTEGER NOT NULL,
    `position` INTEGER NOT NULL,
    `product_id` INTEGER COMMENT \'kept when the product is deleted: the line stays readable through its labels\',
    `product_sale_elements_id` INTEGER,
    `product_ref` VARCHAR(255) NOT NULL,
    `product_sale_elements_ref` VARCHAR(255) NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `quantity` DOUBLE NOT NULL,
    `catalog_price` DECIMAL(16,6) NOT NULL COMMENT \'the catalogue price of one unit without taxes when the line was written\',
    `price` DECIMAL(16,6) NOT NULL COMMENT \'the price of one unit without taxes the line proposes\',
    `tax_rule_id` INTEGER,
    `tax_rule_title` VARCHAR(255),
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    INDEX `idx_quote_item_quote_revision_id` (`quote_revision_id`),
    INDEX `idx_quote_item_product_id` (`product_id`),
    INDEX `idx_quote_item_product_sale_elements_id` (`product_sale_elements_id`),
    INDEX `idx_quote_item_tax_rule_id` (`tax_rule_id`),
    CONSTRAINT `fk_quote_item_quote_revision_id`
        FOREIGN KEY (`quote_revision_id`)
        REFERENCES `quote_revision` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_quote_item_product_id`
        FOREIGN KEY (`product_id`)
        REFERENCES `product` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_quote_item_product_sale_elements_id`
        FOREIGN KEY (`product_sale_elements_id`)
        REFERENCES `product_sale_elements` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_quote_item_tax_rule_id`
        FOREIGN KEY (`tax_rule_id`)
        REFERENCES `tax_rule` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET=\'utf8mb4\' COLLATE=\'utf8mb4_general_ci\' ROW_FORMAT=DYNAMIC;', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'quote_item_request');
SET @statement := IF(@create_table, 'CREATE TABLE `quote_item_request`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `quote_item_id` INTEGER NOT NULL,
    `quantity` DOUBLE COMMENT \'the quantity the buyer asks for, NULL when they leave it as it is\',
    `price` DECIMAL(16,6) COMMENT \'the price of one unit without taxes the buyer asks for, NULL when they leave it as it is\',
    `created_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `uk_quote_item_request_quote_item_id` (`quote_item_id`),
    CONSTRAINT `fk_quote_item_request_quote_item_id`
        FOREIGN KEY (`quote_item_id`)
        REFERENCES `quote_item` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET=\'utf8mb4\' COLLATE=\'utf8mb4_general_ci\' ROW_FORMAT=DYNAMIC;', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'cart' AND `COLUMN_NAME` = 'quote_id');
SET @statement := IF(@add_column, 'ALTER TABLE `cart` ADD COLUMN `quote_id` INTEGER COMMENT ''the quote the cart carries the accepted revision of, NULL for an ordinary cart'' AFTER `sale_unit_id`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'cart' AND `COLUMN_NAME` = 'quote_revision');
SET @statement := IF(@add_column, 'ALTER TABLE `cart` ADD COLUMN `quote_revision` INTEGER COMMENT ''the number of the accepted revision of the quote'' AFTER `quote_id`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'cart' AND `COLUMN_NAME` = 'set_aside_cart_id');
SET @statement := IF(@add_column, 'ALTER TABLE `cart` ADD COLUMN `set_aside_cart_id` INTEGER COMMENT ''the ordinary cart of the buyer, set aside while the cart of a quote takes its place'' AFTER `quote_revision`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_index := (SELECT COUNT(*) = 0 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'cart' AND `INDEX_NAME` = 'idx_cart_quote_id');
SET @statement := IF(@add_index, 'ALTER TABLE `cart` ADD INDEX `idx_cart_quote_id` (`quote_id`)', 'DO 0');
PREPARE add_index_statement FROM @statement;
EXECUTE add_index_statement;
DEALLOCATE PREPARE add_index_statement;

SET @add_index := (SELECT COUNT(*) = 0 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'cart' AND `INDEX_NAME` = 'idx_cart_set_aside_cart_id');
SET @statement := IF(@add_index, 'ALTER TABLE `cart` ADD INDEX `idx_cart_set_aside_cart_id` (`set_aside_cart_id`)', 'DO 0');
PREPARE add_index_statement FROM @statement;
EXECUTE add_index_statement;
DEALLOCATE PREPARE add_index_statement;

SET @add_foreign_key := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLE_CONSTRAINTS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'cart' AND `CONSTRAINT_NAME` = 'fk_cart_quote_id');
SET @statement := IF(@add_foreign_key, 'ALTER TABLE `cart` ADD CONSTRAINT `fk_cart_quote_id` FOREIGN KEY (`quote_id`) REFERENCES `quote` (`id`) ON UPDATE RESTRICT ON DELETE SET NULL', 'DO 0');
PREPARE add_foreign_key_statement FROM @statement;
EXECUTE add_foreign_key_statement;
DEALLOCATE PREPARE add_foreign_key_statement;

SET @add_foreign_key := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLE_CONSTRAINTS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'cart' AND `CONSTRAINT_NAME` = 'fk_cart_set_aside_cart_id');
SET @statement := IF(@add_foreign_key, 'ALTER TABLE `cart` ADD CONSTRAINT `fk_cart_set_aside_cart_id` FOREIGN KEY (`set_aside_cart_id`) REFERENCES `cart` (`id`) ON UPDATE RESTRICT ON DELETE SET NULL', 'DO 0');
PREPARE add_foreign_key_statement FROM @statement;
EXECUTE add_foreign_key_statement;
DEALLOCATE PREPARE add_foreign_key_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'cart_item' AND `COLUMN_NAME` = 'quote_item_id');
SET @statement := IF(@add_column, 'ALTER TABLE `cart_item` ADD COLUMN `quote_item_id` INTEGER COMMENT ''the line of a quote the line carries the frozen price of; NULL for an ordinary line'' AFTER `subscription_plan_id`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_index := (SELECT COUNT(*) = 0 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'cart_item' AND `INDEX_NAME` = 'idx_cart_item_quote_item_id');
SET @statement := IF(@add_index, 'ALTER TABLE `cart_item` ADD INDEX `idx_cart_item_quote_item_id` (`quote_item_id`)', 'DO 0');
PREPARE add_index_statement FROM @statement;
EXECUTE add_index_statement;
DEALLOCATE PREPARE add_index_statement;

SET @add_foreign_key := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLE_CONSTRAINTS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'cart_item' AND `CONSTRAINT_NAME` = 'fk_cart_item_quote_item_id');
SET @statement := IF(@add_foreign_key, 'ALTER TABLE `cart_item` ADD CONSTRAINT `fk_cart_item_quote_item_id` FOREIGN KEY (`quote_item_id`) REFERENCES `quote_item` (`id`) ON UPDATE RESTRICT ON DELETE SET NULL', 'DO 0');
PREPARE add_foreign_key_statement FROM @statement;
EXECUTE add_foreign_key_statement;
DEALLOCATE PREPARE add_foreign_key_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order' AND `COLUMN_NAME` = 'quote_id');
SET @statement := IF(@add_column, 'ALTER TABLE `order` ADD COLUMN `quote_id` INTEGER COMMENT ''the quote the order was placed from, NULL for an ordinary order; a quote gives one order at most'' AFTER `outstanding`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_version' AND `COLUMN_NAME` = 'quote_id');
SET @statement := IF(@add_column, 'ALTER TABLE `order_version` ADD COLUMN `quote_id` INTEGER COMMENT ''the quote the order was placed from, NULL for an ordinary order; a quote gives one order at most'' AFTER `outstanding`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_index := (SELECT COUNT(*) = 0 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order' AND `INDEX_NAME` = 'uk_order_quote_id');
SET @statement := IF(@add_index, 'ALTER TABLE `order` ADD UNIQUE INDEX `uk_order_quote_id` (`quote_id`)', 'DO 0');
PREPARE add_index_statement FROM @statement;
EXECUTE add_index_statement;
DEALLOCATE PREPARE add_index_statement;

SET @add_foreign_key := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLE_CONSTRAINTS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order' AND `CONSTRAINT_NAME` = 'fk_order_quote_id');
SET @statement := IF(@add_foreign_key, 'ALTER TABLE `order` ADD CONSTRAINT `fk_order_quote_id` FOREIGN KEY (`quote_id`) REFERENCES `quote` (`id`) ON UPDATE RESTRICT ON DELETE SET NULL', 'DO 0');
PREPARE add_foreign_key_statement FROM @statement;
EXECUTE add_foreign_key_statement;
DEALLOCATE PREPARE add_foreign_key_statement;

-- Settings. INSERT IGNORE leaves a value a shop already wrote.
INSERT IGNORE INTO `config` (`name`, `value`, `secured`, `hidden`, `created_at`, `updated_at`) VALUES
    ('quote_mode', 'disabled', 0, 0, NOW(), NOW()),
    ('quote_validity_days', '30', 0, 0, NOW(), NOW()),
    ('quote_ref_format', 'QUO%08d', 0, 0, NOW(), NOW());

SET @quote_mode_config_id := (SELECT `id` FROM `config` WHERE `name` = 'quote_mode');

INSERT IGNORE INTO `config_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`) VALUES
    (@quote_mode_config_id, 'cs_CZ', NULL, NULL, NULL, NULL),
    (@quote_mode_config_id, 'de_DE', 'Wie Käufer Angebote anfragen: disabled (keine Angebote), alongside (ein Angebot oder eine sofortige Bestellung) oder only (Bestellung nur über ein Angebot)', NULL, NULL, NULL),
    (@quote_mode_config_id, 'en_US', 'How buyers ask for quotes: disabled (no quote), alongside (a quote or an immediate order) or only (an order only through a quote)', NULL, NULL, NULL),
    (@quote_mode_config_id, 'es_ES', 'Cómo piden presupuesto los compradores: disabled (sin presupuesto), alongside (un presupuesto o un pedido inmediato) o only (pedido solo mediante un presupuesto)', NULL, NULL, NULL),
    (@quote_mode_config_id, 'fr_FR', 'Comment les acheteurs demandent un devis : disabled (aucun devis), alongside (un devis ou une commande immédiate) ou only (commande uniquement par un devis)', NULL, NULL, NULL),
    (@quote_mode_config_id, 'it_IT', 'Come gli acquirenti richiedono un preventivo: disabled (nessun preventivo), alongside (un preventivo o un ordine immediato) o only (ordine solo tramite un preventivo)', NULL, NULL, NULL),
    (@quote_mode_config_id, 'nl_NL', 'Hoe kopers een offerte aanvragen: disabled (geen offertes), alongside (een offerte of een directe bestelling) of only (bestellen alleen via een offerte)', NULL, NULL, NULL),
    (@quote_mode_config_id, 'ru_RU', 'Как покупатели запрашивают коммерческое предложение: disabled (без предложений), alongside (предложение или немедленный заказ) или only (заказ только через предложение)', NULL, NULL, NULL);

SET @quote_validity_days_config_id := (SELECT `id` FROM `config` WHERE `name` = 'quote_validity_days');

INSERT IGNORE INTO `config_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`) VALUES
    (@quote_validity_days_config_id, 'cs_CZ', NULL, NULL, NULL, NULL),
    (@quote_validity_days_config_id, 'de_DE', 'Tage, die ein Angebot nach dem Versand gültig bleibt (30, wenn ungültig)', NULL, NULL, NULL),
    (@quote_validity_days_config_id, 'en_US', 'Days a quote stays valid after it is sent (30 when invalid)', NULL, NULL, NULL),
    (@quote_validity_days_config_id, 'es_ES', 'Días de validez de un presupuesto tras su envío (30 si no es válido)', NULL, NULL, NULL),
    (@quote_validity_days_config_id, 'fr_FR', 'Jours de validité d''un devis après son envoi (30 si invalide)', NULL, NULL, NULL),
    (@quote_validity_days_config_id, 'it_IT', 'Giorni di validità di un preventivo dopo l''invio (30 se non valido)', NULL, NULL, NULL),
    (@quote_validity_days_config_id, 'nl_NL', 'Dagen dat een offerte geldig blijft na verzending (30 indien ongeldig)', NULL, NULL, NULL),
    (@quote_validity_days_config_id, 'ru_RU', 'Срок действия коммерческого предложения после отправки в днях (30, если значение недопустимо)', NULL, NULL, NULL);

SET @quote_ref_format_config_id := (SELECT `id` FROM `config` WHERE `name` = 'quote_ref_format');

INSERT IGNORE INTO `config_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`) VALUES
    (@quote_ref_format_config_id, 'cs_CZ', NULL, NULL, NULL, NULL),
    (@quote_ref_format_config_id, 'de_DE', 'Format der Referenz eines Angebots, ein printf-Muster für die Folgenummer (QUO%08d, wenn ungültig)', NULL, NULL, NULL),
    (@quote_ref_format_config_id, 'en_US', 'Format of the reference of a quote, a printf pattern for its sequence number (QUO%08d when invalid)', NULL, NULL, NULL),
    (@quote_ref_format_config_id, 'es_ES', 'Formato de la referencia de un presupuesto, un patrón printf para su número de secuencia (QUO%08d si no es válido)', NULL, NULL, NULL),
    (@quote_ref_format_config_id, 'fr_FR', 'Format de la référence d''un devis, un motif printf pour son numéro de séquence (QUO%08d si invalide)', NULL, NULL, NULL),
    (@quote_ref_format_config_id, 'it_IT', 'Formato del riferimento di un preventivo, un modello printf per il suo numero di sequenza (QUO%08d se non valido)', NULL, NULL, NULL),
    (@quote_ref_format_config_id, 'nl_NL', 'Formaat van de referentie van een offerte, een printf-patroon voor het volgnummer (QUO%08d indien ongeldig)', NULL, NULL, NULL),
    (@quote_ref_format_config_id, 'ru_RU', 'Формат номера коммерческого предложения, шаблон printf для порядкового номера (QUO%08d, если значение недопустимо)', NULL, NULL, NULL);

-- The back office needs the resource to exist before a profile can be granted it.
INSERT IGNORE INTO `resource` (`code`, `created_at`, `updated_at`) VALUES
    ('admin.quote', NOW(), NOW());

SET @quote_resource_id := (SELECT `id` FROM `resource` WHERE `code` = 'admin.quote');

INSERT IGNORE INTO `resource_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`) VALUES
    (@quote_resource_id, 'cs_CZ', NULL, NULL, NULL, NULL),
    (@quote_resource_id, 'de_DE', 'Angebote', NULL, NULL, NULL),
    (@quote_resource_id, 'en_US', 'Quotes', NULL, NULL, NULL),
    (@quote_resource_id, 'es_ES', 'Presupuestos', NULL, NULL, NULL),
    (@quote_resource_id, 'fr_FR', 'Devis', NULL, NULL, NULL),
    (@quote_resource_id, 'it_IT', 'Preventivi', NULL, NULL, NULL),
    (@quote_resource_id, 'nl_NL', 'Offertes', NULL, NULL, NULL),
    (@quote_resource_id, 'ru_RU', 'Коммерческие предложения', NULL, NULL, NULL);

-- The e-mails of the quote exchange.
INSERT IGNORE INTO `message` (`name`, `secured`, `text_template_file_name`, `html_template_file_name`, `created_at`, `updated_at`) VALUES
    ('quote_requested', NULL, 'quote_requested.txt', 'quote_requested.html', NOW(), NOW()),
    ('quote_sent', NULL, 'quote_sent.txt', 'quote_sent.html', NOW(), NOW()),
    ('quote_countered', NULL, 'quote_countered.txt', 'quote_countered.html', NOW(), NOW()),
    ('quote_accepted', NULL, 'quote_accepted.txt', 'quote_accepted.html', NOW(), NOW()),
    ('quote_rejected', NULL, 'quote_rejected.txt', 'quote_rejected.html', NOW(), NOW());

SET @quote_requested_message_id := (SELECT `id` FROM `message` WHERE `name` = 'quote_requested');

INSERT IGNORE INTO `message_i18n` (`id`, `locale`, `title`, `subject`) VALUES
    (@quote_requested_message_id, 'cs_CZ', NULL, 'Nový požadavek na nabídku {{ quote_ref }} na {{ config("store_name") }}'),
    (@quote_requested_message_id, 'de_DE', 'Nachricht an die Shop-Verantwortlichen, wenn ein Käufer ein Angebot anfragt', 'Neue Angebotsanfrage {{ quote_ref }} bei {{ config("store_name") }}'),
    (@quote_requested_message_id, 'en_US', 'Message sent to the shop managers when a buyer asks for a quote', 'New quote request {{ quote_ref }} on {{ config("store_name") }}'),
    (@quote_requested_message_id, 'es_ES', 'Mensaje enviado a los gestores de la tienda cuando un comprador pide un presupuesto', 'Nueva solicitud de presupuesto {{ quote_ref }} en {{ config("store_name") }}'),
    (@quote_requested_message_id, 'fr_FR', 'Message envoyé aux gestionnaires de la boutique quand un acheteur demande un devis', 'Nouvelle demande de devis {{ quote_ref }} sur {{ config("store_name") }}'),
    (@quote_requested_message_id, 'it_IT', 'Messaggio inviato ai gestori del negozio quando un acquirente richiede un preventivo', 'Nuova richiesta di preventivo {{ quote_ref }} su {{ config("store_name") }}'),
    (@quote_requested_message_id, 'nl_NL', 'Bericht aan de winkelbeheerders wanneer een koper een offerte aanvraagt', 'Nieuwe offerteaanvraag {{ quote_ref }} bij {{ config("store_name") }}'),
    (@quote_requested_message_id, 'ru_RU', 'Сообщение, отправляемое менеджерам магазина, когда покупатель запрашивает коммерческое предложение', 'Новый запрос коммерческого предложения {{ quote_ref }} в {{ config("store_name") }}');

SET @quote_sent_message_id := (SELECT `id` FROM `message` WHERE `name` = 'quote_sent');

INSERT IGNORE INTO `message_i18n` (`id`, `locale`, `title`, `subject`) VALUES
    (@quote_sent_message_id, 'cs_CZ', NULL, 'Vaše nabídka {{ quote_ref }} na {{ config("store_name") }}'),
    (@quote_sent_message_id, 'de_DE', 'Nachricht an den Kunden, wenn der Shop ein Angebot sendet', 'Ihr Angebot {{ quote_ref }} bei {{ config("store_name") }}'),
    (@quote_sent_message_id, 'en_US', 'Message sent to the customer when the shop sends a quote', 'Your quote {{ quote_ref }} on {{ config("store_name") }}'),
    (@quote_sent_message_id, 'es_ES', 'Mensaje enviado al cliente cuando la tienda le envía un presupuesto', 'Su presupuesto {{ quote_ref }} en {{ config("store_name") }}'),
    (@quote_sent_message_id, 'fr_FR', 'Message envoyé au client quand la boutique lui envoie un devis', 'Votre devis {{ quote_ref }} sur {{ config("store_name") }}'),
    (@quote_sent_message_id, 'it_IT', 'Messaggio inviato al cliente quando il negozio gli invia un preventivo', 'Il tuo preventivo {{ quote_ref }} su {{ config("store_name") }}'),
    (@quote_sent_message_id, 'nl_NL', 'Bericht aan de klant wanneer de winkel een offerte verstuurt', 'Uw offerte {{ quote_ref }} bij {{ config("store_name") }}'),
    (@quote_sent_message_id, 'ru_RU', 'Сообщение, отправляемое клиенту, когда магазин присылает коммерческое предложение', 'Ваше коммерческое предложение {{ quote_ref }} в {{ config("store_name") }}');

SET @quote_countered_message_id := (SELECT `id` FROM `message` WHERE `name` = 'quote_countered');

INSERT IGNORE INTO `message_i18n` (`id`, `locale`, `title`, `subject`) VALUES
    (@quote_countered_message_id, 'cs_CZ', NULL, 'Protinávrh k nabídce {{ quote_ref }} na {{ config("store_name") }}'),
    (@quote_countered_message_id, 'de_DE', 'Nachricht an die Shop-Verantwortlichen, wenn ein Käufer ein Angebot mit einem Gegenvorschlag beantwortet', 'Gegenvorschlag zum Angebot {{ quote_ref }} bei {{ config("store_name") }}'),
    (@quote_countered_message_id, 'en_US', 'Message sent to the shop managers when a buyer counters a quote', 'Counter-proposal on quote {{ quote_ref }} on {{ config("store_name") }}'),
    (@quote_countered_message_id, 'es_ES', 'Mensaje enviado a los gestores de la tienda cuando un comprador responde a un presupuesto con una contraoferta', 'Contraoferta sobre el presupuesto {{ quote_ref }} en {{ config("store_name") }}'),
    (@quote_countered_message_id, 'fr_FR', 'Message envoyé aux gestionnaires de la boutique quand un acheteur conteste un devis par une contre-proposition', 'Contre-proposition sur le devis {{ quote_ref }} sur {{ config("store_name") }}'),
    (@quote_countered_message_id, 'it_IT', 'Messaggio inviato ai gestori del negozio quando un acquirente risponde a un preventivo con una controproposta', 'Controproposta sul preventivo {{ quote_ref }} su {{ config("store_name") }}'),
    (@quote_countered_message_id, 'nl_NL', 'Bericht aan de winkelbeheerders wanneer een koper op een offerte antwoordt met een tegenvoorstel', 'Tegenvoorstel op offerte {{ quote_ref }} bij {{ config("store_name") }}'),
    (@quote_countered_message_id, 'ru_RU', 'Сообщение, отправляемое менеджерам магазина, когда покупатель отвечает на предложение встречным предложением', 'Встречное предложение по коммерческому предложению {{ quote_ref }} в {{ config("store_name") }}');

SET @quote_accepted_message_id := (SELECT `id` FROM `message` WHERE `name` = 'quote_accepted');

INSERT IGNORE INTO `message_i18n` (`id`, `locale`, `title`, `subject`) VALUES
    (@quote_accepted_message_id, 'cs_CZ', NULL, 'Nabídka {{ quote_ref }} přijata na {{ config("store_name") }}'),
    (@quote_accepted_message_id, 'de_DE', 'Nachricht an die Shop-Verantwortlichen, wenn ein Käufer ein Angebot annimmt', 'Angebot {{ quote_ref }} angenommen bei {{ config("store_name") }}'),
    (@quote_accepted_message_id, 'en_US', 'Message sent to the shop managers when a buyer accepts a quote', 'Quote {{ quote_ref }} accepted on {{ config("store_name") }}'),
    (@quote_accepted_message_id, 'es_ES', 'Mensaje enviado a los gestores de la tienda cuando un comprador acepta un presupuesto', 'Presupuesto {{ quote_ref }} aceptado en {{ config("store_name") }}'),
    (@quote_accepted_message_id, 'fr_FR', 'Message envoyé aux gestionnaires de la boutique quand un acheteur accepte un devis', 'Devis {{ quote_ref }} accepté sur {{ config("store_name") }}'),
    (@quote_accepted_message_id, 'it_IT', 'Messaggio inviato ai gestori del negozio quando un acquirente accetta un preventivo', 'Preventivo {{ quote_ref }} accettato su {{ config("store_name") }}'),
    (@quote_accepted_message_id, 'nl_NL', 'Bericht aan de winkelbeheerders wanneer een koper een offerte accepteert', 'Offerte {{ quote_ref }} geaccepteerd bij {{ config("store_name") }}'),
    (@quote_accepted_message_id, 'ru_RU', 'Сообщение, отправляемое менеджерам магазина, когда покупатель принимает коммерческое предложение', 'Коммерческое предложение {{ quote_ref }} принято в {{ config("store_name") }}');

SET @quote_rejected_message_id := (SELECT `id` FROM `message` WHERE `name` = 'quote_rejected');

INSERT IGNORE INTO `message_i18n` (`id`, `locale`, `title`, `subject`) VALUES
    (@quote_rejected_message_id, 'cs_CZ', NULL, 'Nabídka {{ quote_ref }} zamítnuta na {{ config("store_name") }}'),
    (@quote_rejected_message_id, 'de_DE', 'Nachricht an die Shop-Verantwortlichen, wenn ein Käufer ein Angebot ablehnt', 'Angebot {{ quote_ref }} abgelehnt bei {{ config("store_name") }}'),
    (@quote_rejected_message_id, 'en_US', 'Message sent to the shop managers when a buyer turns a quote down', 'Quote {{ quote_ref }} rejected on {{ config("store_name") }}'),
    (@quote_rejected_message_id, 'es_ES', 'Mensaje enviado a los gestores de la tienda cuando un comprador rechaza un presupuesto', 'Presupuesto {{ quote_ref }} rechazado en {{ config("store_name") }}'),
    (@quote_rejected_message_id, 'fr_FR', 'Message envoyé aux gestionnaires de la boutique quand un acheteur refuse un devis', 'Devis {{ quote_ref }} refusé sur {{ config("store_name") }}'),
    (@quote_rejected_message_id, 'it_IT', 'Messaggio inviato ai gestori del negozio quando un acquirente rifiuta un preventivo', 'Preventivo {{ quote_ref }} rifiutato su {{ config("store_name") }}'),
    (@quote_rejected_message_id, 'nl_NL', 'Bericht aan de winkelbeheerders wanneer een koper een offerte afwijst', 'Offerte {{ quote_ref }} afgewezen bij {{ config("store_name") }}'),
    (@quote_rejected_message_id, 'ru_RU', 'Сообщение, отправляемое менеджерам магазина, когда покупатель отклоняет коммерческое предложение', 'Коммерческое предложение {{ quote_ref }} отклонено в {{ config("store_name") }}');

-- ---------------------------------------------------------------------
-- Translations: saving the texts of Thelia is ruled by the translations resource
--
-- The translations screen of the back office saved the Thelia catalogues under
-- `admin.configuration.language` UPDATE, and the framework editor under
-- `admin.configuration.translations` UPDATE. Both now ask for the translations
-- resource. A profile that could save under the language resource (UPDATE = 2)
-- keeps that ability: the bit is added to its translations row, or the row is
-- created. The bits already there stay; replaying the section changes nothing.
-- ---------------------------------------------------------------------

UPDATE `profile_resource` AS `translations_access`
INNER JOIN `resource` AS `translations_resource`
    ON `translations_resource`.`id` = `translations_access`.`resource_id`
    AND `translations_resource`.`code` = 'admin.configuration.translations'
INNER JOIN `profile_resource` AS `language_access`
    ON `language_access`.`profile_id` = `translations_access`.`profile_id`
INNER JOIN `resource` AS `language_resource`
    ON `language_resource`.`id` = `language_access`.`resource_id`
    AND `language_resource`.`code` = 'admin.configuration.language'
SET `translations_access`.`access` = `translations_access`.`access` | 2, `translations_access`.`updated_at` = NOW()
WHERE (`language_access`.`access` & 2) = 2 AND (`translations_access`.`access` & 2) = 0;

INSERT IGNORE INTO `profile_resource` (`profile_id`, `resource_id`, `access`, `created_at`, `updated_at`)
SELECT `language_access`.`profile_id`, `translations_resource`.`id`, 2, NOW(), NOW()
FROM `profile_resource` AS `language_access`
INNER JOIN `resource` AS `language_resource`
    ON `language_resource`.`id` = `language_access`.`resource_id`
    AND `language_resource`.`code` = 'admin.configuration.language'
INNER JOIN `resource` AS `translations_resource`
    ON `translations_resource`.`code` = 'admin.configuration.translations'
WHERE (`language_access`.`access` & 2) = 2;

-- ---------------------------------------------------------------------
-- Order approval requests
--
-- A buyer of a company whose order goes over one of their limits, over the
-- approval threshold of the company (`company.approval_threshold`), or who
-- has every order approved (`company_customer.approval_always`), freezes the
-- cart in an `order_approval_request` with its lines
-- (`order_approval_request_item`) and waits for an approver; every decision
-- is kept in `order_approval_request_event`, and the coupons whose discount
-- was frozen in `order_approval_request_coupon`. A cart rebuilt from an accepted
-- request names it (`cart.order_approval_request_id`). Three settings and
-- three e-mails come with them. A shop without a company is untouched.
--
-- Replayable: each table is created only when it is missing, each column,
-- index and foreign key added only when missing, and the settings and the
-- e-mails are inserted with INSERT IGNORE, which keeps what a shop changed.
-- ---------------------------------------------------------------------

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'company' AND `COLUMN_NAME` = 'approval_threshold');
SET @statement := IF(@add_column, 'ALTER TABLE `company` ADD COLUMN `approval_threshold` DECIMAL(16,6) COMMENT ''an order of a buyer of the company above this amount, taxes and delivery included, in the default currency, waits for an approver; NULL for no threshold'' AFTER `billing_address_id`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'company_customer' AND `COLUMN_NAME` = 'approval_always');
SET @statement := IF(@add_column, 'ALTER TABLE `company_customer` ADD COLUMN `approval_always` TINYINT DEFAULT 0 NOT NULL COMMENT ''1 when every order of the buyer waits for an approver of the company'' AFTER `period`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_approval_request');
SET @statement := IF(@create_table, 'CREATE TABLE `order_approval_request`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `company_id` INTEGER NOT NULL COMMENT \'the company the order is asked for\',
    `customer_id` INTEGER COMMENT \'the buyer who asked; NULL once that account is deleted\',
    `status` VARCHAR(16) DEFAULT \'pending\' NOT NULL COMMENT \'pending, accepted, rejected, expired or cancelled; only a pending request changes\',
    `trigger_reasons` TEXT NOT NULL COMMENT \'JSON list of the rules that asked for the approval, each with its code, its message and its details\',
    `buyer_comment` TEXT COMMENT \'what the buyer wrote to the approvers\',
    `currency_id` INTEGER NOT NULL COMMENT \'the currency the cart was priced in, which the order is placed in\',
    `total_amount` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL COMMENT \'what the order costs, taxes, delivery and gift wrapping included and discount removed, in the currency of the request, as frozen\',
    `total_amount_default_currency` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL COMMENT \'the same total in the default currency, at the rate of the moment it was frozen\',
    `postage` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL,
    `postage_tax` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL,
    `postage_tax_rule_title` VARCHAR(255),
    `discount` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL,
    `vat_exempted` TINYINT DEFAULT 0 NOT NULL COMMENT \'1 when the buyer was exempted of VAT when the cart was frozen: the request is approved for that regime alone\',
    `delivery_address` TEXT COMMENT \'JSON copy of the delivery address of the cart; emptied when the buyer is anonymized\',
    `invoice_address` TEXT COMMENT \'JSON copy of the invoice address of the cart; emptied when the buyer is anonymized\',
    `delivery_module_id` INTEGER,
    `payment_module_id` INTEGER,
    `customer_payment_method_id` INTEGER COMMENT \'the stored payment method the cart named, a plain column\',
    `gift_wrapping_id` INTEGER COMMENT \'the gift wrapping the cart named, a plain column\',
    `gift_message` TEXT,
    `gift_wrapping` TEXT COMMENT \'JSON copy of the gift wrapping line as frozen: code, title, description, price without taxes, tax rule, taxes\',
    `delivery_date` DATE,
    `delivery_slot_id` INTEGER COMMENT \'the delivery slot the cart named, a plain column\',
    `quote_id` INTEGER COMMENT \'the quote the cart carried, which the order is the order of; NULL for an ordinary cart\',
    `quote_revision` INTEGER COMMENT \'the number of the accepted revision of the quote\',
    `sale_unit_id` INTEGER COMMENT \'the sale unit the cart was priced and stocked for, NULL for a national cart\',
    `expires_at` DATETIME NOT NULL COMMENT \'a pending request is expired from this moment on, whether or not the expiry command ran\',
    `reminded_at` DATETIME COMMENT \'when the approvers were reminded, NULL while they were not\',
    `decided_at` DATETIME,
    `decided_by_customer_id` INTEGER COMMENT \'the approver of the company who decided, NULL when an administrator did or once that account is deleted\',
    `decided_by_admin_id` INTEGER COMMENT \'the administrator who decided in place of an approver\',
    `decision_reason` TEXT COMMENT \'the reason of a refusal or of a closing, shown to the buyer\',
    `order_id` INTEGER COMMENT \'the order placed from the accepted request; one at most\',
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `order_approval_request_order_id_unique` (`order_id`),
    INDEX `idx_order_approval_request_company_id_status` (`company_id`, `status`),
    INDEX `idx_order_approval_request_status_expires_at` (`status`, `expires_at`),
    INDEX `idx_order_approval_request_customer_id` (`customer_id`),
    INDEX `idx_order_approval_request_currency_id` (`currency_id`),
    INDEX `idx_order_approval_request_delivery_module_id` (`delivery_module_id`),
    INDEX `idx_order_approval_request_payment_module_id` (`payment_module_id`),
    INDEX `idx_order_approval_request_decided_by_customer_id` (`decided_by_customer_id`),
    INDEX `idx_order_approval_request_decided_by_admin_id` (`decided_by_admin_id`),
    INDEX `idx_order_approval_request_quote_id` (`quote_id`),
    INDEX `idx_order_approval_request_sale_unit_id` (`sale_unit_id`),
    CONSTRAINT `fk_order_approval_request_company_id`
        FOREIGN KEY (`company_id`)
        REFERENCES `company` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_order_approval_request_customer_id`
        FOREIGN KEY (`customer_id`)
        REFERENCES `customer` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_order_approval_request_currency_id`
        FOREIGN KEY (`currency_id`)
        REFERENCES `currency` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT,
    CONSTRAINT `fk_order_approval_request_delivery_module_id`
        FOREIGN KEY (`delivery_module_id`)
        REFERENCES `module` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_order_approval_request_payment_module_id`
        FOREIGN KEY (`payment_module_id`)
        REFERENCES `module` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_order_approval_request_decided_by_customer_id`
        FOREIGN KEY (`decided_by_customer_id`)
        REFERENCES `customer` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_order_approval_request_decided_by_admin_id`
        FOREIGN KEY (`decided_by_admin_id`)
        REFERENCES `admin` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_order_approval_request_order_id`
        FOREIGN KEY (`order_id`)
        REFERENCES `order` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_order_approval_request_quote_id`
        FOREIGN KEY (`quote_id`)
        REFERENCES `quote` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_order_approval_request_sale_unit_id`
        FOREIGN KEY (`sale_unit_id`)
        REFERENCES `sale_unit` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET=\'utf8mb4\' COLLATE=\'utf8mb4_general_ci\' ROW_FORMAT=DYNAMIC;', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_approval_request' AND `COLUMN_NAME` = 'gift_wrapping');
SET @statement := IF(@add_column, 'ALTER TABLE `order_approval_request` ADD COLUMN `gift_wrapping` TEXT COMMENT ''JSON copy of the gift wrapping line as frozen: code, title, description, price without taxes, tax rule, taxes'' AFTER `gift_message`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_approval_request' AND `COLUMN_NAME` = 'quote_id');
SET @statement := IF(@add_column, 'ALTER TABLE `order_approval_request` ADD COLUMN `quote_id` INTEGER COMMENT ''the quote the cart carried, which the order is the order of; NULL for an ordinary cart'' AFTER `delivery_slot_id`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_approval_request' AND `COLUMN_NAME` = 'quote_revision');
SET @statement := IF(@add_column, 'ALTER TABLE `order_approval_request` ADD COLUMN `quote_revision` INTEGER COMMENT ''the number of the accepted revision of the quote'' AFTER `quote_id`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_index := (SELECT COUNT(*) = 0 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_approval_request' AND `INDEX_NAME` = 'idx_order_approval_request_quote_id');
SET @statement := IF(@add_index, 'ALTER TABLE `order_approval_request` ADD INDEX `idx_order_approval_request_quote_id` (`quote_id`)', 'DO 0');
PREPARE add_index_statement FROM @statement;
EXECUTE add_index_statement;
DEALLOCATE PREPARE add_index_statement;

SET @add_foreign_key := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLE_CONSTRAINTS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_approval_request' AND `CONSTRAINT_NAME` = 'fk_order_approval_request_quote_id');
SET @statement := IF(@add_foreign_key, 'ALTER TABLE `order_approval_request` ADD CONSTRAINT `fk_order_approval_request_quote_id` FOREIGN KEY (`quote_id`) REFERENCES `quote` (`id`) ON UPDATE RESTRICT ON DELETE SET NULL', 'DO 0');
PREPARE add_foreign_key_statement FROM @statement;
EXECUTE add_foreign_key_statement;
DEALLOCATE PREPARE add_foreign_key_statement;

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_approval_request_item');
SET @statement := IF(@create_table, 'CREATE TABLE `order_approval_request_item`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `order_approval_request_id` INTEGER NOT NULL,
    `product_id` INTEGER COMMENT \'NULL once the product is deleted\',
    `product_sale_elements_id` INTEGER COMMENT \'NULL once the sale element is deleted: the line can no longer be ordered\',
    `product_ref` VARCHAR(255),
    `product_sale_elements_ref` VARCHAR(255),
    `title` VARCHAR(255) NOT NULL COMMENT \'the title of the product in the language of the buyer when the cart was frozen\',
    `quantity` DOUBLE DEFAULT 1 NOT NULL,
    `price` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL COMMENT \'the unit price without taxes, as the cart line held it\',
    `promo_price` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL COMMENT \'the unit promotional price without taxes, as the cart line held it\',
    `promo` TINYINT DEFAULT 0 NOT NULL,
    `taxed_price` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL COMMENT \'the unit price the buyer is charged, taxes included, as frozen\',
    `taxes` TEXT COMMENT \'JSON list of the taxes of one unit as frozen: title, description, amount, promo_amount\',
    `bundle_composition` TEXT,
    `price_list_id` INTEGER COMMENT \'the price list the cart line was priced by, a plain column\',
    `subscription_plan_id` INTEGER COMMENT \'the subscription plan of the cart line, a plain column\',
    `quote_item_id` INTEGER COMMENT \'the line of the quote the cart line carried the price of; NULL for an ordinary line\',
    `is_offered` TINYINT DEFAULT 0 NOT NULL COMMENT \'1 when a promotion offers the line, which the frozen discount pays for\',
    `offered_by_coupon_id` INTEGER COMMENT \'the coupon that offers the line, a plain column as on the cart line\',
    `position` INTEGER DEFAULT 0 NOT NULL,
    PRIMARY KEY (`id`),
    INDEX `idx_order_approval_request_item_request_id` (`order_approval_request_id`),
    INDEX `idx_order_approval_request_item_product_id` (`product_id`),
    INDEX `idx_order_approval_request_item_pse_id` (`product_sale_elements_id`),
    INDEX `idx_order_approval_request_item_quote_item_id` (`quote_item_id`),
    CONSTRAINT `fk_order_approval_request_item_request_id`
        FOREIGN KEY (`order_approval_request_id`)
        REFERENCES `order_approval_request` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_order_approval_request_item_product_id`
        FOREIGN KEY (`product_id`)
        REFERENCES `product` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_order_approval_request_item_pse_id`
        FOREIGN KEY (`product_sale_elements_id`)
        REFERENCES `product_sale_elements` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_order_approval_request_item_quote_item_id`
        FOREIGN KEY (`quote_item_id`)
        REFERENCES `quote_item` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET=\'utf8mb4\' COLLATE=\'utf8mb4_general_ci\' ROW_FORMAT=DYNAMIC;', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_approval_request_item' AND `COLUMN_NAME` = 'quote_item_id');
SET @statement := IF(@add_column, 'ALTER TABLE `order_approval_request_item` ADD COLUMN `quote_item_id` INTEGER COMMENT ''the line of the quote the cart line carried the price of; NULL for an ordinary line'' AFTER `subscription_plan_id`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_index := (SELECT COUNT(*) = 0 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_approval_request_item' AND `INDEX_NAME` = 'idx_order_approval_request_item_quote_item_id');
SET @statement := IF(@add_index, 'ALTER TABLE `order_approval_request_item` ADD INDEX `idx_order_approval_request_item_quote_item_id` (`quote_item_id`)', 'DO 0');
PREPARE add_index_statement FROM @statement;
EXECUTE add_index_statement;
DEALLOCATE PREPARE add_index_statement;

SET @add_foreign_key := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLE_CONSTRAINTS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_approval_request_item' AND `CONSTRAINT_NAME` = 'fk_order_approval_request_item_quote_item_id');
SET @statement := IF(@add_foreign_key, 'ALTER TABLE `order_approval_request_item` ADD CONSTRAINT `fk_order_approval_request_item_quote_item_id` FOREIGN KEY (`quote_item_id`) REFERENCES `quote_item` (`id`) ON UPDATE RESTRICT ON DELETE SET NULL', 'DO 0');
PREPARE add_foreign_key_statement FROM @statement;
EXECUTE add_foreign_key_statement;
DEALLOCATE PREPARE add_foreign_key_statement;

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_approval_request_event');
SET @statement := IF(@create_table, 'CREATE TABLE `order_approval_request_event`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `order_approval_request_id` INTEGER NOT NULL,
    `action` VARCHAR(32) NOT NULL COMMENT \'what happened: created, commented, accepted, rejected, expired, cancelled, extended, reminded, resumed or ordered\',
    `actor_type` VARCHAR(16) NOT NULL COMMENT \'who did it: customer, admin or system\',
    `customer_id` INTEGER COMMENT \'the account that acted, NULL for an administrator, the system or once that account is deleted\',
    `admin_id` INTEGER COMMENT \'the administrator who acted\',
    `actor_name` VARCHAR(255) COMMENT \'the name of who acted, as it was then; emptied when that customer is anonymized\',
    `comment` TEXT,
    `created_at` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    INDEX `idx_order_approval_request_event_request_id` (`order_approval_request_id`),
    INDEX `idx_order_approval_request_event_customer_id` (`customer_id`),
    INDEX `idx_order_approval_request_event_admin_id` (`admin_id`),
    CONSTRAINT `fk_order_approval_request_event_request_id`
        FOREIGN KEY (`order_approval_request_id`)
        REFERENCES `order_approval_request` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_order_approval_request_event_customer_id`
        FOREIGN KEY (`customer_id`)
        REFERENCES `customer` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_order_approval_request_event_admin_id`
        FOREIGN KEY (`admin_id`)
        REFERENCES `admin` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET=\'utf8mb4\' COLLATE=\'utf8mb4_general_ci\' ROW_FORMAT=DYNAMIC;', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_approval_request_coupon');
SET @statement := IF(@create_table, 'CREATE TABLE `order_approval_request_coupon`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `order_approval_request_id` INTEGER NOT NULL,
    `coupon_id` INTEGER COMMENT \'the coupon whose discount was frozen; NULL once the coupon is deleted\',
    `code` VARCHAR(45) COMMENT \'the code of the coupon when the cart was frozen, empty for a promotion that applies on its own\',
    `amount` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL COMMENT \'what the coupon took off the cart when it was frozen, in the currency of the request\',
    PRIMARY KEY (`id`),
    INDEX `idx_order_approval_request_coupon_request_id` (`order_approval_request_id`),
    INDEX `idx_order_approval_request_coupon_coupon_id` (`coupon_id`),
    CONSTRAINT `fk_order_approval_request_coupon_request_id`
        FOREIGN KEY (`order_approval_request_id`)
        REFERENCES `order_approval_request` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_order_approval_request_coupon_coupon_id`
        FOREIGN KEY (`coupon_id`)
        REFERENCES `coupon` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET=\'utf8mb4\' COLLATE=\'utf8mb4_general_ci\' ROW_FORMAT=DYNAMIC;', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'cart' AND `COLUMN_NAME` = 'order_approval_request_id');
SET @statement := IF(@add_column, 'ALTER TABLE `cart` ADD COLUMN `order_approval_request_id` INTEGER COMMENT ''the accepted approval request the cart was rebuilt from: its lines keep the frozen prices of the request; NULL for any other cart'' AFTER `set_aside_cart_id`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_index := (SELECT COUNT(*) = 0 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'cart' AND `INDEX_NAME` = 'idx_cart_order_approval_request_id');
SET @statement := IF(@add_index, 'ALTER TABLE `cart` ADD INDEX `idx_cart_order_approval_request_id` (`order_approval_request_id`)', 'DO 0');
PREPARE add_index_statement FROM @statement;
EXECUTE add_index_statement;
DEALLOCATE PREPARE add_index_statement;

SET @add_foreign_key := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLE_CONSTRAINTS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'cart' AND `CONSTRAINT_NAME` = 'fk_cart_order_approval_request_id');
SET @statement := IF(@add_foreign_key, 'ALTER TABLE `cart` ADD CONSTRAINT `fk_cart_order_approval_request_id` FOREIGN KEY (`order_approval_request_id`) REFERENCES `order_approval_request` (`id`) ON UPDATE RESTRICT ON DELETE SET NULL', 'DO 0');
PREPARE add_foreign_key_statement FROM @statement;
EXECUTE add_foreign_key_statement;
DEALLOCATE PREPARE add_foreign_key_statement;

INSERT IGNORE INTO `config` (`name`, `value`, `secured`, `hidden`, `created_at`, `updated_at`) VALUES
    ('order_approval_expiry_days', '7', 0, 0, NOW(), NOW()),
    ('order_approval_reminder_hours', '24', 0, 0, NOW(), NOW()),
    ('order_approval_self_approval', '0', 0, 0, NOW(), NOW());

INSERT IGNORE INTO `config_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`)
SELECT `config`.`id`, 'cs_CZ', NULL, NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'order_approval_expiry_days'
UNION ALL
SELECT `config`.`id`, 'de_DE', NULL, NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'order_approval_expiry_days'
UNION ALL
SELECT `config`.`id`, 'en_US', 'Days a pending order approval request waits for a decision before it expires (7 when invalid)', NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'order_approval_expiry_days'
UNION ALL
SELECT `config`.`id`, 'es_ES', NULL, NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'order_approval_expiry_days'
UNION ALL
SELECT `config`.`id`, 'fr_FR', 'Jours pendant lesquels une demande de validation de commande attend une décision avant d\'expirer (7 si invalide)', NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'order_approval_expiry_days'
UNION ALL
SELECT `config`.`id`, 'it_IT', NULL, NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'order_approval_expiry_days'
UNION ALL
SELECT `config`.`id`, 'nl_NL', NULL, NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'order_approval_expiry_days'
UNION ALL
SELECT `config`.`id`, 'ru_RU', NULL, NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'order_approval_expiry_days';

INSERT IGNORE INTO `config_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`)
SELECT `config`.`id`, 'cs_CZ', NULL, NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'order_approval_reminder_hours'
UNION ALL
SELECT `config`.`id`, 'de_DE', NULL, NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'order_approval_reminder_hours'
UNION ALL
SELECT `config`.`id`, 'en_US', 'Hours before the expiry of a pending order approval request at which the approvers are reminded (0 for no reminder)', NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'order_approval_reminder_hours'
UNION ALL
SELECT `config`.`id`, 'es_ES', NULL, NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'order_approval_reminder_hours'
UNION ALL
SELECT `config`.`id`, 'fr_FR', 'Heures avant l\'expiration d\'une demande de validation de commande auxquelles les valideurs reçoivent un rappel (0 pour aucun rappel)', NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'order_approval_reminder_hours'
UNION ALL
SELECT `config`.`id`, 'it_IT', NULL, NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'order_approval_reminder_hours'
UNION ALL
SELECT `config`.`id`, 'nl_NL', NULL, NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'order_approval_reminder_hours'
UNION ALL
SELECT `config`.`id`, 'ru_RU', NULL, NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'order_approval_reminder_hours';

INSERT IGNORE INTO `config_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`)
SELECT `config`.`id`, 'cs_CZ', NULL, NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'order_approval_self_approval'
UNION ALL
SELECT `config`.`id`, 'de_DE', NULL, NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'order_approval_self_approval'
UNION ALL
SELECT `config`.`id`, 'en_US', 'Let a buyer who may approve orders approve their own requests (1) or not (0)', NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'order_approval_self_approval'
UNION ALL
SELECT `config`.`id`, 'es_ES', NULL, NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'order_approval_self_approval'
UNION ALL
SELECT `config`.`id`, 'fr_FR', 'Autoriser un acheteur qui peut valider les commandes à valider ses propres demandes (1) ou non (0)', NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'order_approval_self_approval'
UNION ALL
SELECT `config`.`id`, 'it_IT', NULL, NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'order_approval_self_approval'
UNION ALL
SELECT `config`.`id`, 'nl_NL', NULL, NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'order_approval_self_approval'
UNION ALL
SELECT `config`.`id`, 'ru_RU', NULL, NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'order_approval_self_approval';

INSERT IGNORE INTO `message` (`name`, `secured`, `text_template_file_name`, `html_template_file_name`, `created_at`, `updated_at`) VALUES
    ('order_approval_requested', NULL, 'order_approval_requested.txt', 'order_approval_requested.html', NOW(), NOW()),
    ('order_approval_decided', NULL, 'order_approval_decided.txt', 'order_approval_decided.html', NOW(), NOW()),
    ('order_approval_reminder', NULL, 'order_approval_reminder.txt', 'order_approval_reminder.html', NOW(), NOW());

SET @order_approval_requested_message_id := (SELECT `id` FROM `message` WHERE `name` = 'order_approval_requested');

INSERT IGNORE INTO `message_i18n` (`id`, `locale`, `title`, `subject`) VALUES
    (@order_approval_requested_message_id, 'cs_CZ', 'Žádost o schválení objednávky odeslaná schvalovatelům firmy', 'Žádost o schválení objednávky od {{ requester_name }} v {{ config("store_name") }}'),
    (@order_approval_requested_message_id, 'de_DE', 'An die Genehmiger eines Unternehmens gesendete Anfrage zur Bestellfreigabe', 'Bestellfreigabe angefordert von {{ requester_name }} bei {{ config("store_name") }}'),
    (@order_approval_requested_message_id, 'en_US', 'Order approval request sent to the approvers of a company', 'Order approval requested by {{ requester_name }} on {{ config("store_name") }}'),
    (@order_approval_requested_message_id, 'es_ES', 'Solicitud de aprobación de pedido enviada a los aprobadores de una empresa', 'Aprobación de pedido solicitada por {{ requester_name }} en {{ config("store_name") }}'),
    (@order_approval_requested_message_id, 'fr_FR', 'Demande de validation de commande envoyée aux valideurs d\'une société', 'Validation de commande demandée par {{ requester_name }} sur {{ config("store_name") }}'),
    (@order_approval_requested_message_id, 'it_IT', 'Richiesta di approvazione dell\'ordine inviata agli approvatori di un\'azienda', 'Approvazione dell\'ordine richiesta da {{ requester_name }} su {{ config("store_name") }}'),
    (@order_approval_requested_message_id, 'nl_NL', 'Verzoek om goedkeuring van een bestelling, verstuurd aan de goedkeurders van een bedrijf', 'Goedkeuring van bestelling aangevraagd door {{ requester_name }} bij {{ config("store_name") }}'),
    (@order_approval_requested_message_id, 'ru_RU', 'Запрос на утверждение заказа, отправленный утверждающим компании', 'Запрос на утверждение заказа от {{ requester_name }} в {{ config("store_name") }}');

SET @order_approval_decided_message_id := (SELECT `id` FROM `message` WHERE `name` = 'order_approval_decided');

INSERT IGNORE INTO `message_i18n` (`id`, `locale`, `title`, `subject`) VALUES
    (@order_approval_decided_message_id, 'cs_CZ', 'Rozhodnutí o žádosti o schválení objednávky odeslané kupujícímu', '{% if status == "accepted" %}Vaše objednávka v {{ config("store_name") }} je schválena{% elseif status == "rejected" %}Vaše objednávka v {{ config("store_name") }} byla zamítnuta{% else %}Vaše žádost o schválení objednávky v {{ config("store_name") }} je uzavřena{% endif %}'),
    (@order_approval_decided_message_id, 'de_DE', 'Entscheidung über eine Anfrage zur Bestellfreigabe, an den anfragenden Einkäufer gesendet', '{% if status == "accepted" %}Ihre Bestellung bei {{ config("store_name") }} ist freigegeben{% elseif status == "rejected" %}Ihre Bestellung bei {{ config("store_name") }} wurde abgelehnt{% else %}Ihre Anfrage zur Bestellfreigabe bei {{ config("store_name") }} ist abgeschlossen{% endif %}'),
    (@order_approval_decided_message_id, 'en_US', 'Decision on an order approval request, sent to the buyer who asked', '{% if status == "accepted" %}Your order on {{ config("store_name") }} is approved{% elseif status == "rejected" %}Your order on {{ config("store_name") }} is declined{% else %}Your order approval request on {{ config("store_name") }} is closed{% endif %}'),
    (@order_approval_decided_message_id, 'es_ES', 'Decisión sobre una solicitud de aprobación de pedido, enviada al comprador que la hizo', '{% if status == "accepted" %}Su pedido en {{ config("store_name") }} ha sido aprobado{% elseif status == "rejected" %}Su pedido en {{ config("store_name") }} ha sido rechazado{% else %}Su solicitud de aprobación de pedido en {{ config("store_name") }} está cerrada{% endif %}'),
    (@order_approval_decided_message_id, 'fr_FR', 'Décision sur une demande de validation de commande, envoyée à l\'acheteur qui l\'a faite', '{% if status == "accepted" %}Votre commande sur {{ config("store_name") }} est validée{% elseif status == "rejected" %}Votre commande sur {{ config("store_name") }} est refusée{% else %}Votre demande de validation de commande sur {{ config("store_name") }} est close{% endif %}'),
    (@order_approval_decided_message_id, 'it_IT', 'Decisione su una richiesta di approvazione dell\'ordine, inviata all\'acquirente che l\'ha fatta', '{% if status == "accepted" %}Il tuo ordine su {{ config("store_name") }} è approvato{% elseif status == "rejected" %}Il tuo ordine su {{ config("store_name") }} è rifiutato{% else %}La tua richiesta di approvazione su {{ config("store_name") }} è chiusa{% endif %}'),
    (@order_approval_decided_message_id, 'nl_NL', 'Beslissing over een verzoek om goedkeuring van een bestelling, verstuurd aan de aanvrager', '{% if status == "accepted" %}Uw bestelling bij {{ config("store_name") }} is goedgekeurd{% elseif status == "rejected" %}Uw bestelling bij {{ config("store_name") }} is afgewezen{% else %}Uw verzoek om goedkeuring bij {{ config("store_name") }} is gesloten{% endif %}'),
    (@order_approval_decided_message_id, 'ru_RU', 'Решение по запросу на утверждение заказа, отправленное покупателю', '{% if status == "accepted" %}Ваш заказ в {{ config("store_name") }} утверждён{% elseif status == "rejected" %}Ваш заказ в {{ config("store_name") }} отклонён{% else %}Ваш запрос на утверждение заказа в {{ config("store_name") }} закрыт{% endif %}');

SET @order_approval_reminder_message_id := (SELECT `id` FROM `message` WHERE `name` = 'order_approval_reminder');

INSERT IGNORE INTO `message_i18n` (`id`, `locale`, `title`, `subject`) VALUES
    (@order_approval_reminder_message_id, 'cs_CZ', 'Připomínka odeslaná schvalovatelům firmy před vypršením žádosti o schválení objednávky', 'Žádost o schválení objednávky v {{ config("store_name") }} brzy vyprší'),
    (@order_approval_reminder_message_id, 'de_DE', 'Erinnerung an die Genehmiger eines Unternehmens vor Ablauf einer Anfrage zur Bestellfreigabe', 'Eine Anfrage zur Bestellfreigabe bei {{ config("store_name") }} läuft bald ab'),
    (@order_approval_reminder_message_id, 'en_US', 'Reminder sent to the approvers of a company before an order approval request expires', 'An order approval request expires soon on {{ config("store_name") }}'),
    (@order_approval_reminder_message_id, 'es_ES', 'Recordatorio enviado a los aprobadores de una empresa antes de que caduque una solicitud de aprobación de pedido', 'Una solicitud de aprobación de pedido caduca pronto en {{ config("store_name") }}'),
    (@order_approval_reminder_message_id, 'fr_FR', 'Rappel envoyé aux valideurs d\'une société avant l\'expiration d\'une demande de validation de commande', 'Une demande de validation de commande expire bientôt sur {{ config("store_name") }}'),
    (@order_approval_reminder_message_id, 'it_IT', 'Promemoria inviato agli approvatori di un\'azienda prima della scadenza di una richiesta di approvazione dell\'ordine', 'Una richiesta di approvazione dell\'ordine su {{ config("store_name") }} scade a breve'),
    (@order_approval_reminder_message_id, 'nl_NL', 'Herinnering aan de goedkeurders van een bedrijf voordat een verzoek om goedkeuring van een bestelling verloopt', 'Een verzoek om goedkeuring van een bestelling bij {{ config("store_name") }} verloopt binnenkort'),
    (@order_approval_reminder_message_id, 'ru_RU', 'Напоминание утверждающим компании перед истечением срока запроса на утверждение заказа', 'Срок запроса на утверждение заказа в {{ config("store_name") }} скоро истекает');

-- ---------------------------------------------------------------------
-- Back-office hooks the theme calls
-- ---------------------------------------------------------------------
-- The back-office theme renders `main.top-menu-pricing` in the Prices and
-- promotions section of the menu, so that a module adds a link to it, and the
-- hooks of the screens of the background jobs, the customer groups, the sale units
-- and the suppliers. A module listens to a hook only if the hook has a row: without
-- it, what the module adds never shows. A hook goes in only when no back-office hook
-- has its code, its title only for the languages it has none in. The script can be
-- replayed.
-- ---------------------------------------------------------------------

INSERT INTO `hook` (`code`, `type`, `by_module`, `block`, `native`, `activate`, `position`, `created_at`, `updated_at`)
SELECT `missing`.`code`, 2, 0, `missing`.`block`, 1, 1, 1, NOW(), NOW()
FROM (
    SELECT 'main.top-menu-pricing' AS `code`, 1 AS `block`
    UNION ALL SELECT 'background-jobs.bottom', 0
    UNION ALL SELECT 'background-jobs.top', 0
    UNION ALL SELECT 'customer-group-edit.bottom', 0
    UNION ALL SELECT 'customer-group-edit.top', 0
    UNION ALL SELECT 'customer-group.bottom', 0
    UNION ALL SELECT 'customer-group.edit-js', 0
    UNION ALL SELECT 'customer-group.js', 0
    UNION ALL SELECT 'customer-group.table-header', 0
    UNION ALL SELECT 'customer-group.table-row', 0
    UNION ALL SELECT 'customer-group.top', 0
    UNION ALL SELECT 'customer-group.update-form', 0
    UNION ALL SELECT 'sale-unit-edit.bottom', 0
    UNION ALL SELECT 'sale-unit-edit.top', 0
    UNION ALL SELECT 'sale-unit.bottom', 0
    UNION ALL SELECT 'sale-unit.edit-js', 0
    UNION ALL SELECT 'sale-unit.js', 0
    UNION ALL SELECT 'sale-unit.table-header', 0
    UNION ALL SELECT 'sale-unit.table-row', 0
    UNION ALL SELECT 'sale-unit.top', 0
    UNION ALL SELECT 'sale-unit.update-form', 0
    UNION ALL SELECT 'supplier.delete-form', 0
) AS `missing`
WHERE NOT EXISTS (SELECT 1 FROM `hook` WHERE `hook`.`code` = `missing`.`code` AND `hook`.`type` = 2);

INSERT INTO `hook_i18n` (`id`, `locale`, `title`, `chapo`, `description`)
SELECT `hook`.`id`, `lang`.`locale`, IF(`lang`.`locale` = 'en_US', `missing`.`title`, NULL), NULL, NULL
FROM (
    SELECT 'main.top-menu-pricing' AS `code`, 'Main - top menu pricing' AS `title`
    UNION ALL SELECT 'background-jobs.bottom', 'Background jobs - bottom'
    UNION ALL SELECT 'background-jobs.top', 'Background jobs - top'
    UNION ALL SELECT 'customer-group-edit.bottom', 'Customer group edit - bottom'
    UNION ALL SELECT 'customer-group-edit.top', 'Customer group edit - top'
    UNION ALL SELECT 'customer-group.bottom', 'Customer group - bottom'
    UNION ALL SELECT 'customer-group.edit-js', 'Customer group - edit JavaScript'
    UNION ALL SELECT 'customer-group.js', 'Customer group - JavaScript'
    UNION ALL SELECT 'customer-group.table-header', 'Customer group - table header'
    UNION ALL SELECT 'customer-group.table-row', 'Customer group - table row'
    UNION ALL SELECT 'customer-group.top', 'Customer group - top'
    UNION ALL SELECT 'customer-group.update-form', 'Customer group - update form'
    UNION ALL SELECT 'sale-unit-edit.bottom', 'Sale unit edit - bottom'
    UNION ALL SELECT 'sale-unit-edit.top', 'Sale unit edit - top'
    UNION ALL SELECT 'sale-unit.bottom', 'Sale unit - bottom'
    UNION ALL SELECT 'sale-unit.edit-js', 'Sale unit - edit JavaScript'
    UNION ALL SELECT 'sale-unit.js', 'Sale unit - JavaScript'
    UNION ALL SELECT 'sale-unit.table-header', 'Sale unit - table header'
    UNION ALL SELECT 'sale-unit.table-row', 'Sale unit - table row'
    UNION ALL SELECT 'sale-unit.top', 'Sale unit - top'
    UNION ALL SELECT 'sale-unit.update-form', 'Sale unit - update form'
    UNION ALL SELECT 'supplier.delete-form', 'Supplier - delete form'
) AS `missing`
JOIN `hook` ON `hook`.`code` = `missing`.`code` AND `hook`.`type` = 2
JOIN (SELECT DISTINCT `locale` FROM `lang`) AS `lang`
WHERE NOT EXISTS (SELECT 1 FROM `hook_i18n` WHERE `hook_i18n`.`id` = `hook`.`id` AND `hook_i18n`.`locale` = `lang`.`locale`);

-- ---------------------------------------------------------------------
-- Suppliers
--
-- A supplier (`supplier`), its contacts (`supplier_contact`) and its closures
-- (`supplier_closure`), and the link of a product sale element to the suppliers
-- it is bought from (`product_sale_elements_supplier`): reference, price in the
-- currency of the supplier, pack, minimum, own lead time, main supplier. Three
-- rights come with them; the profiles that manage the products receive them.
-- Replaying the script changes nothing.
-- ---------------------------------------------------------------------

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'supplier');
SET @statement := IF(@create_table, 'CREATE TABLE `supplier`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(255) NOT NULL,
    `active` TINYINT DEFAULT 1 NOT NULL COMMENT \'an inactive supplier (0) keeps its links and its orders but is offered nowhere\',
    `order_email` VARCHAR(255) COMMENT \'the address purchase orders are sent to\',
    `address1` VARCHAR(255),
    `address2` VARCHAR(255),
    `zipcode` VARCHAR(20),
    `city` VARCHAR(255),
    `country_id` INTEGER,
    `phone` VARCHAR(20),
    `currency_id` INTEGER NOT NULL COMMENT \'the currency the prices of the supplier are in, the default currency of the shop when created\',
    `lead_time_days` INTEGER COMMENT \'calendar days from sending an order to its delivery, closures not counted; NULL: unknown\',
    `minimum_order_amount` DECIMAL(16,6) COMMENT \'minimum amount of an order excluding taxes, in the currency of the supplier; NULL: none\',
    `free_shipping_amount` DECIMAL(16,6) COMMENT \'amount excluding taxes from which delivery is free, in the currency of the supplier; NULL: none\',
    `payment_terms` VARCHAR(255),
    `note` TEXT COMMENT \'a note for the shop administrators, never sent to the supplier\',
    `sending_mode` VARCHAR(16) DEFAULT \'manual\' NOT NULL COMMENT \'orders created at a sale: manual (left as drafts) or automatic (sent once a day at sending_time)\',
    `sending_time` TIME DEFAULT \'17:00:00\' NOT NULL COMMENT \'the local hour the draft opened by the sales is sent at, in the automatic mode\',
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    INDEX `idx_supplier_country_id` (`country_id`),
    INDEX `idx_supplier_currency_id` (`currency_id`),
    CONSTRAINT `fk_supplier_country_id`
        FOREIGN KEY (`country_id`)
        REFERENCES `country` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_supplier_currency_id`
        FOREIGN KEY (`currency_id`)
        REFERENCES `currency` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT
) ENGINE=InnoDB CHARACTER SET=\'utf8mb4\' COLLATE=\'utf8mb4_general_ci\' ROW_FORMAT=DYNAMIC;', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'supplier_contact');
SET @statement := IF(@create_table, 'CREATE TABLE `supplier_contact`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `supplier_id` INTEGER NOT NULL,
    `name` VARCHAR(255) NOT NULL,
    `role` VARCHAR(255),
    `email` VARCHAR(255),
    `phone` VARCHAR(20),
    `position` INTEGER DEFAULT 0 NOT NULL,
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    INDEX `idx_supplier_contact_supplier_id` (`supplier_id`),
    CONSTRAINT `fk_supplier_contact_supplier_id`
        FOREIGN KEY (`supplier_id`)
        REFERENCES `supplier` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET=\'utf8mb4\' COLLATE=\'utf8mb4_general_ci\' ROW_FORMAT=DYNAMIC;', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'supplier_closure');
SET @statement := IF(@create_table, 'CREATE TABLE `supplier_closure`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `supplier_id` INTEGER NOT NULL,
    `starts_on` DATE NOT NULL COMMENT \'first day of the closure\',
    `ends_on` DATE NOT NULL COMMENT \'last day of the closure, included\',
    `label` VARCHAR(255),
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    INDEX `idx_supplier_closure_supplier_id_ends_on` (`supplier_id`, `ends_on`),
    CONSTRAINT `fk_supplier_closure_supplier_id`
        FOREIGN KEY (`supplier_id`)
        REFERENCES `supplier` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET=\'utf8mb4\' COLLATE=\'utf8mb4_general_ci\' ROW_FORMAT=DYNAMIC;', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'product_sale_elements_supplier');
SET @statement := IF(@create_table, 'CREATE TABLE `product_sale_elements_supplier`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `product_sale_elements_id` INTEGER NOT NULL,
    `supplier_id` INTEGER NOT NULL,
    `supplier_ref` VARCHAR(255) COMMENT \'the reference of the combination at the supplier\',
    `price` DECIMAL(16,6) COMMENT \'unit price excluding taxes, in the currency of the supplier; NULL: not entered\',
    `pack_quantity` DOUBLE COMMENT \'the supplier sells by this many units (6, 12); NULL: by the unit\',
    `minimum_quantity` DOUBLE COMMENT \'the smallest quantity the supplier takes; NULL: none\',
    `lead_time_days` INTEGER COMMENT \'own lead time in days, before the one of the supplier; NULL: the supplier one\',
    `is_main` TINYINT DEFAULT 0 NOT NULL COMMENT \'1 for the main supplier of the combination, one at most, kept by the service\',
    `do_not_reorder` TINYINT DEFAULT 0 NOT NULL COMMENT \'1: never ordered from this supplier any more\',
    `position` INTEGER DEFAULT 0 NOT NULL COMMENT \'order of the links, the next one replaces an unavailable main supplier\',
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `uk_pse_supplier_pse_id_supplier_id` (`product_sale_elements_id`, `supplier_id`),
    INDEX `idx_pse_supplier_supplier_id` (`supplier_id`),
    CONSTRAINT `fk_pse_supplier_product_sale_elements_id`
        FOREIGN KEY (`product_sale_elements_id`)
        REFERENCES `product_sale_elements` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_pse_supplier_supplier_id`
        FOREIGN KEY (`supplier_id`)
        REFERENCES `supplier` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET=\'utf8mb4\' COLLATE=\'utf8mb4_general_ci\' ROW_FORMAT=DYNAMIC;', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

-- Which of the three resources still has to be granted: only those are granted below, so a replay
-- never gives back a right an administrator took away since. The titles of a resource are written
-- after the grant, so a run cut in between grants it on the replay.
SET @supplier_resource_is_new := (SELECT COUNT(*) = 0 FROM `resource_i18n` INNER JOIN `resource` ON `resource`.`id` = `resource_i18n`.`id` WHERE `resource`.`code` = 'admin.supplier');
SET @supplier_order_resource_is_new := (SELECT COUNT(*) = 0 FROM `resource_i18n` INNER JOIN `resource` ON `resource`.`id` = `resource_i18n`.`id` WHERE `resource`.`code` = 'admin.supplier-order');
SET @purchase_price_resource_is_new := (SELECT COUNT(*) = 0 FROM `resource_i18n` INNER JOIN `resource` ON `resource`.`id` = `resource_i18n`.`id` WHERE `resource`.`code` = 'admin.purchase-price');

-- The back office needs the resources to exist before a profile can be granted them.
INSERT IGNORE INTO `resource` (`code`, `created_at`, `updated_at`) VALUES
    ('admin.supplier', NOW(), NOW()),
    ('admin.supplier-order', NOW(), NOW()),
    ('admin.purchase-price', NOW(), NOW());

-- The profiles that manage the products receive the rights just created, with the same access.
INSERT IGNORE INTO `profile_resource` (`profile_id`, `resource_id`, `access`, `created_at`, `updated_at`)
SELECT `profile_resource`.`profile_id`, `new_resource`.`id`, `profile_resource`.`access`, NOW(), NOW()
FROM `profile_resource`
INNER JOIN `resource` `product_resource` ON `product_resource`.`id` = `profile_resource`.`resource_id` AND `product_resource`.`code` = 'admin.product'
INNER JOIN `resource` `new_resource` ON (`new_resource`.`code` = 'admin.supplier' AND @supplier_resource_is_new)
    OR (`new_resource`.`code` = 'admin.supplier-order' AND @supplier_order_resource_is_new)
    OR (`new_resource`.`code` = 'admin.purchase-price' AND @purchase_price_resource_is_new);

SET @supplier_resource_id := (SELECT `id` FROM `resource` WHERE `code` = 'admin.supplier');

INSERT IGNORE INTO `resource_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`) VALUES
    (@supplier_resource_id, 'cs_CZ', NULL, NULL, NULL, NULL),
    (@supplier_resource_id, 'de_DE', 'Lieferanten', NULL, NULL, NULL),
    (@supplier_resource_id, 'en_US', 'Suppliers', NULL, NULL, NULL),
    (@supplier_resource_id, 'es_ES', 'Proveedores', NULL, NULL, NULL),
    (@supplier_resource_id, 'fr_FR', 'Fournisseurs', NULL, NULL, NULL),
    (@supplier_resource_id, 'it_IT', 'Fornitori', NULL, NULL, NULL),
    (@supplier_resource_id, 'nl_NL', 'Leveranciers', NULL, NULL, NULL),
    (@supplier_resource_id, 'ru_RU', 'Поставщики', NULL, NULL, NULL);

SET @supplier_order_resource_id := (SELECT `id` FROM `resource` WHERE `code` = 'admin.supplier-order');

INSERT IGNORE INTO `resource_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`) VALUES
    (@supplier_order_resource_id, 'cs_CZ', NULL, NULL, NULL, NULL),
    (@supplier_order_resource_id, 'de_DE', 'Lieferantenbestellungen', NULL, NULL, NULL),
    (@supplier_order_resource_id, 'en_US', 'Supplier orders', NULL, NULL, NULL),
    (@supplier_order_resource_id, 'es_ES', 'Pedidos a proveedores', NULL, NULL, NULL),
    (@supplier_order_resource_id, 'fr_FR', 'Commandes fournisseur', NULL, NULL, NULL),
    (@supplier_order_resource_id, 'it_IT', 'Ordini ai fornitori', NULL, NULL, NULL),
    (@supplier_order_resource_id, 'nl_NL', 'Leveranciersbestellingen', NULL, NULL, NULL),
    (@supplier_order_resource_id, 'ru_RU', 'Заказы поставщикам', NULL, NULL, NULL);

SET @purchase_price_resource_id := (SELECT `id` FROM `resource` WHERE `code` = 'admin.purchase-price');

INSERT IGNORE INTO `resource_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`) VALUES
    (@purchase_price_resource_id, 'cs_CZ', NULL, NULL, NULL, NULL),
    (@purchase_price_resource_id, 'de_DE', 'Einkaufspreise und Margen', NULL, NULL, NULL),
    (@purchase_price_resource_id, 'en_US', 'Purchase prices and margins', NULL, NULL, NULL),
    (@purchase_price_resource_id, 'es_ES', 'Precios de compra y márgenes', NULL, NULL, NULL),
    (@purchase_price_resource_id, 'fr_FR', 'Prix d''achat et marges', NULL, NULL, NULL),
    (@purchase_price_resource_id, 'it_IT', 'Prezzi d''acquisto e margini', NULL, NULL, NULL),
    (@purchase_price_resource_id, 'nl_NL', 'Inkoopprijzen en marges', NULL, NULL, NULL),
    (@purchase_price_resource_id, 'ru_RU', 'Закупочные цены и маржа', NULL, NULL, NULL);

-- ---------------------------------------------------------------------
-- Supplier orders
--
-- A supplier order (`supplier_order`), its lines (`supplier_order_line`), its
-- receptions (`supplier_order_reception`) and what each reception brought in
-- (`supplier_order_reception_line`). The restock date a merchant entered on a
-- product sale element is kept apart (`entered_restock_date`): `restock_date`
-- follows the sent supplier orders and comes back to it once none is expected.
-- A setting numbers the orders and an e-mail carries them to the supplier.
-- Replaying the script changes nothing.
-- ---------------------------------------------------------------------
SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'supplier_order');
SET @statement := IF(@create_table, 'CREATE TABLE `supplier_order`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `ref` VARCHAR(45) NOT NULL,
    `supplier_id` INTEGER NOT NULL,
    `currency_id` INTEGER NOT NULL,
    `state` VARCHAR(20) DEFAULT \'draft\' NOT NULL COMMENT \'draft, sent, partially_received, received, closed or cancelled\',
    `sale_triggered` TINYINT DEFAULT 0 NOT NULL COMMENT \'1: opened by the sales, completed by the next ones while a draft; the customer orders are on its lines\',
    `sent_at` DATETIME,
    `expected_on` DATE COMMENT \'the expected delivery of the order: the latest line date when sent, editable\',
    `acknowledged_on` DATE COMMENT \'date of the acknowledgement of the supplier\',
    `acknowledgement_ref` VARCHAR(255) COMMENT \'reference the supplier gave the order\',
    `message` TEXT COMMENT \'the message sent with the order\',
    `updates_restock_date` TINYINT DEFAULT 1 NOT NULL COMMENT \'1: its expected dates update the restock date of preorder combinations\',
    `resend_needed` TINYINT DEFAULT 0 NOT NULL COMMENT \'1: changed after it was sent, offer to send it again\',
    `alert` VARCHAR(32) COMMENT \'what the merchant must look at: send_failed, supplier_inactive, source_order_cancelled, source_order_reduced; NULL: nothing\',
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `uk_supplier_order_ref` (`ref`),
    INDEX `idx_supplier_order_supplier_id_state` (`supplier_id`, `state`),
    INDEX `idx_supplier_order_state` (`state`),
    INDEX `idx_supplier_order_currency_id` (`currency_id`),
    CONSTRAINT `fk_supplier_order_supplier_id`
        FOREIGN KEY (`supplier_id`)
        REFERENCES `supplier` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT,
    CONSTRAINT `fk_supplier_order_currency_id`
        FOREIGN KEY (`currency_id`)
        REFERENCES `currency` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT
) ENGINE=InnoDB CHARACTER SET=\'utf8mb4\' COLLATE=\'utf8mb4_general_ci\' ROW_FORMAT=DYNAMIC;', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'supplier_order_line');
SET @statement := IF(@create_table, 'CREATE TABLE `supplier_order_line`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `supplier_order_id` INTEGER NOT NULL,
    `product_sale_elements_id` INTEGER COMMENT \'NULL once the combination is deleted: the line keeps its ref and title\',
    `product_sale_elements_ref` VARCHAR(255) NOT NULL COMMENT \'ref of the combination, frozen when the line is added\',
    `supplier_ref` VARCHAR(255),
    `title` VARCHAR(255) NOT NULL COMMENT \'title frozen when the line is added\',
    `unit_price` DECIMAL(16,6) COMMENT \'unit price excluding taxes in the currency of the order, frozen; NULL: unknown\',
    `quantity` DOUBLE NOT NULL,
    `merchant_quantity` DOUBLE DEFAULT 0 NOT NULL COMMENT \'what the merchant added by hand to a line of a draft the sales opened, on top of what they ask\',
    `confirmed_quantity` DOUBLE COMMENT \'quantity the supplier confirmed; NULL: not confirmed\',
    `received_quantity` DOUBLE DEFAULT 0 NOT NULL,
    `expected_on` DATE COMMENT \'expected delivery computed when the order is sent\',
    `confirmed_on` DATE COMMENT \'delivery date the supplier confirmed\',
    `position` INTEGER DEFAULT 0 NOT NULL,
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    INDEX `idx_supplier_order_line_supplier_order_id` (`supplier_order_id`),
    INDEX `idx_supplier_order_line_product_sale_elements_id` (`product_sale_elements_id`),
    CONSTRAINT `fk_supplier_order_line_supplier_order_id`
        FOREIGN KEY (`supplier_order_id`)
        REFERENCES `supplier_order` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_supplier_order_line_product_sale_elements_id`
        FOREIGN KEY (`product_sale_elements_id`)
        REFERENCES `product_sale_elements` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET=\'utf8mb4\' COLLATE=\'utf8mb4_general_ci\' ROW_FORMAT=DYNAMIC;', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'supplier_order_reception');
SET @statement := IF(@create_table, 'CREATE TABLE `supplier_order_reception`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `supplier_order_id` INTEGER NOT NULL,
    `admin_id` INTEGER COMMENT \'the admin who received; NULL from the command line or once the admin is gone\',
    `received_at` DATETIME NOT NULL,
    `cancelled_at` DATETIME COMMENT \'when the reception was cancelled by an inverse write\',
    `cancelled_by_admin_id` INTEGER,
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    INDEX `idx_supplier_order_reception_supplier_order_id` (`supplier_order_id`),
    INDEX `idx_supplier_order_reception_admin_id` (`admin_id`),
    INDEX `idx_supplier_order_reception_cancelled_by_admin_id` (`cancelled_by_admin_id`),
    CONSTRAINT `fk_supplier_order_reception_supplier_order_id`
        FOREIGN KEY (`supplier_order_id`)
        REFERENCES `supplier_order` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_supplier_order_reception_admin_id`
        FOREIGN KEY (`admin_id`)
        REFERENCES `admin` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_supplier_order_reception_cancelled_by_admin_id`
        FOREIGN KEY (`cancelled_by_admin_id`)
        REFERENCES `admin` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET=\'utf8mb4\' COLLATE=\'utf8mb4_general_ci\' ROW_FORMAT=DYNAMIC;', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'supplier_order_reception_line');
SET @statement := IF(@create_table, 'CREATE TABLE `supplier_order_reception_line`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `supplier_order_reception_id` INTEGER NOT NULL,
    `supplier_order_line_id` INTEGER NOT NULL,
    `quantity` DOUBLE NOT NULL,
    `purchase_price_before` DECIMAL(16,6) COMMENT \'the purchase price of the combination before this reception wrote it; NULL: it had none\',
    `purchase_price_written` DECIMAL(16,6) COMMENT \'the purchase price this reception wrote on the combination; NULL: it wrote none, its cancellation leaves the price alone\',
    PRIMARY KEY (`id`),
    INDEX `idx_so_reception_line_reception_id` (`supplier_order_reception_id`),
    INDEX `idx_so_reception_line_line_id` (`supplier_order_line_id`),
    CONSTRAINT `fk_so_reception_line_reception_id`
        FOREIGN KEY (`supplier_order_reception_id`)
        REFERENCES `supplier_order_reception` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_so_reception_line_line_id`
        FOREIGN KEY (`supplier_order_line_id`)
        REFERENCES `supplier_order_line` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET=\'utf8mb4\' COLLATE=\'utf8mb4_general_ci\' ROW_FORMAT=DYNAMIC;', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

-- A base that ran an earlier draft of this script has the table without the columns that let a
-- cancelled reception put back the purchase price it wrote.
SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'supplier_order_reception_line' AND `COLUMN_NAME` = 'purchase_price_before');
SET @statement := IF(@add_column, 'ALTER TABLE `supplier_order_reception_line` ADD COLUMN `purchase_price_before` DECIMAL(16,6) COMMENT \'the purchase price of the combination before this reception wrote it; NULL: it had none\' AFTER `quantity`, ADD COLUMN `purchase_price_written` DECIMAL(16,6) COMMENT \'the purchase price this reception wrote on the combination; NULL: it wrote none, its cancellation leaves the price alone\' AFTER `purchase_price_before`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'product_sale_elements' AND `COLUMN_NAME` = 'entered_restock_date');
SET @statement := IF(@add_column, 'ALTER TABLE `product_sale_elements` ADD COLUMN `entered_restock_date` DATE COMMENT ''entered restock date, copy pending'' AFTER `low_stock_threshold`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

-- Every restock date written so far was entered by the merchant: it is kept once, when the column
-- comes. The column says the copy is pending until it is done, so a run cut in between copies on
-- the replay.
SET @copy_restock_date := (SELECT COUNT(*) = 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'product_sale_elements' AND `COLUMN_NAME` = 'entered_restock_date' AND `COLUMN_COMMENT` = 'entered restock date, copy pending');
SET @statement := IF(@copy_restock_date, 'UPDATE `product_sale_elements` SET `entered_restock_date` = `restock_date` WHERE `entered_restock_date` IS NULL', 'DO 0');
PREPARE copy_restock_statement FROM @statement;
EXECUTE copy_restock_statement;
DEALLOCATE PREPARE copy_restock_statement;

SET @statement := IF(@copy_restock_date, 'ALTER TABLE `product_sale_elements` MODIFY COLUMN `entered_restock_date` DATE COMMENT ''restock date the merchant entered; restock_date shows it again once no sent supplier order expects the combination''', 'DO 0');
PREPARE modify_column_statement FROM @statement;
EXECUTE modify_column_statement;
DEALLOCATE PREPARE modify_column_statement;

-- Settings. INSERT IGNORE leaves a value a shop already wrote.
INSERT IGNORE INTO `config` (`name`, `value`, `secured`, `hidden`, `created_at`, `updated_at`) VALUES
    ('supplier_order_ref_format', 'PO%08d', 0, 0, NOW(), NOW());

SET @supplier_order_ref_format_config_id := (SELECT `id` FROM `config` WHERE `name` = 'supplier_order_ref_format');

INSERT IGNORE INTO `config_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`) VALUES
    (@supplier_order_ref_format_config_id, 'cs_CZ', 'Formát čísla objednávky u dodavatele, vzor printf pro jeho pořadové číslo (PO%08d, pokud je neplatný)', NULL, NULL, NULL),
    (@supplier_order_ref_format_config_id, 'de_DE', 'Format der Referenz einer Lieferantenbestellung, ein printf-Muster für die Folgenummer (PO%08d, wenn ungültig)', NULL, NULL, NULL),
    (@supplier_order_ref_format_config_id, 'en_US', 'Format of the reference of a supplier order, a printf pattern for its sequence number (PO%08d when invalid)', NULL, NULL, NULL),
    (@supplier_order_ref_format_config_id, 'es_ES', 'Formato de la referencia de un pedido a proveedor, un patrón printf para su número de secuencia (PO%08d si no es válido)', NULL, NULL, NULL),
    (@supplier_order_ref_format_config_id, 'fr_FR', 'Format de la référence d''une commande fournisseur, un motif printf pour son numéro de séquence (PO%08d si invalide)', NULL, NULL, NULL),
    (@supplier_order_ref_format_config_id, 'it_IT', 'Formato del riferimento di un ordine al fornitore, un modello printf per il suo numero di sequenza (PO%08d se non valido)', NULL, NULL, NULL),
    (@supplier_order_ref_format_config_id, 'nl_NL', 'Formaat van de referentie van een leveranciersbestelling, een printf-patroon voor het volgnummer (PO%08d indien ongeldig)', NULL, NULL, NULL),
    (@supplier_order_ref_format_config_id, 'ru_RU', 'Формат номера заказа поставщику, шаблон printf для порядкового номера (PO%08d, если значение недопустимо)', NULL, NULL, NULL);

INSERT IGNORE INTO `message` (`name`, `secured`, `text_template_file_name`, `html_template_file_name`, `created_at`, `updated_at`) VALUES
    ('supplier_order', NULL, 'supplier_order.txt', 'supplier_order.html', NOW(), NOW());

SET @supplier_order_message_id := (SELECT `id` FROM `message` WHERE `name` = 'supplier_order');

INSERT IGNORE INTO `message_i18n` (`id`, `locale`, `title`, `subject`) VALUES
    (@supplier_order_message_id, 'cs_CZ', 'Objednávka odeslaná dodavateli', 'Objednávka {{ supplier_order_ref }} od {{ config("store_name") }}'),
    (@supplier_order_message_id, 'de_DE', 'An einen Lieferanten gesendete Bestellung', 'Bestellung {{ supplier_order_ref }} von {{ config("store_name") }}'),
    (@supplier_order_message_id, 'en_US', 'Purchase order sent to a supplier', 'Purchase order {{ supplier_order_ref }} from {{ config("store_name") }}'),
    (@supplier_order_message_id, 'es_ES', 'Pedido enviado a un proveedor', 'Pedido {{ supplier_order_ref }} de {{ config("store_name") }}'),
    (@supplier_order_message_id, 'fr_FR', 'Bon de commande envoyé à un fournisseur', 'Bon de commande {{ supplier_order_ref }} de {{ config("store_name") }}'),
    (@supplier_order_message_id, 'it_IT', 'Ordine d''acquisto inviato a un fornitore', 'Ordine d''acquisto {{ supplier_order_ref }} da {{ config("store_name") }}'),
    (@supplier_order_message_id, 'nl_NL', 'Inkooporder verstuurd naar een leverancier', 'Inkooporder {{ supplier_order_ref }} van {{ config("store_name") }}'),
    (@supplier_order_message_id, 'ru_RU', 'Заказ, отправленный поставщику', 'Заказ {{ supplier_order_ref }} от {{ config("store_name") }}');

-- ---------------------------------------------------------------------
-- Supplier orders opened by the sales, one draft per supplier
--
-- The sales fill one draft per supplier (`supplier_order.sale_triggered`), sent
-- once a day at the hour of the supplier (`supplier.sending_time`) in the
-- automatic mode. Each line keeps the customer orders that asked for it and
-- what each asked (`supplier_order_line_order`), and what the merchant added by
-- hand (`supplier_order_line.merchant_quantity`). A shop that ran a build where
-- a supplier order kept a single customer order (`supplier_order.order_id`)
-- gets each line of such an order linked to it for its whole quantity, the
-- order marked as opened by a sale, then the column dropped.
-- Replaying the script changes nothing.
-- ---------------------------------------------------------------------
ALTER TABLE `supplier` MODIFY `sending_mode` VARCHAR(16) DEFAULT 'manual' NOT NULL COMMENT 'orders created at a sale: manual (left as drafts) or automatic (sent once a day at sending_time)';

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'supplier' AND `COLUMN_NAME` = 'sending_time');
SET @statement := IF(@add_column, 'ALTER TABLE `supplier` ADD COLUMN `sending_time` TIME DEFAULT \'17:00:00\' NOT NULL COMMENT \'the local hour the draft opened by the sales is sent at, in the automatic mode\' AFTER `sending_mode`', 'DO 0');
PREPARE sale_draft_statement FROM @statement;
EXECUTE sale_draft_statement;
DEALLOCATE PREPARE sale_draft_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'supplier_order' AND `COLUMN_NAME` = 'sale_triggered');
SET @statement := IF(@add_column, 'ALTER TABLE `supplier_order` ADD COLUMN `sale_triggered` TINYINT DEFAULT 0 NOT NULL COMMENT \'1: opened by the sales, completed by the next ones while a draft; the customer orders are on its lines\' AFTER `state`', 'DO 0');
PREPARE sale_draft_statement FROM @statement;
EXECUTE sale_draft_statement;
DEALLOCATE PREPARE sale_draft_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'supplier_order_line' AND `COLUMN_NAME` = 'merchant_quantity');
SET @statement := IF(@add_column, 'ALTER TABLE `supplier_order_line` ADD COLUMN `merchant_quantity` DOUBLE DEFAULT 0 NOT NULL COMMENT \'what the merchant added by hand to a line of a draft the sales opened, on top of what they ask\' AFTER `quantity`', 'DO 0');
PREPARE sale_draft_statement FROM @statement;
EXECUTE sale_draft_statement;
DEALLOCATE PREPARE sale_draft_statement;

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'supplier_order_line_order');
SET @statement := IF(@create_table, 'CREATE TABLE `supplier_order_line_order`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `supplier_order_line_id` INTEGER NOT NULL,
    `order_id` INTEGER NOT NULL COMMENT \'the customer order whose sale asked for the line\',
    `quantity` DOUBLE NOT NULL COMMENT \'what the sale asked of the line, before the minimum and the pack of the supplier\',
    PRIMARY KEY (`id`),
    UNIQUE INDEX `uk_supplier_order_line_order` (`supplier_order_line_id`, `order_id`),
    INDEX `idx_supplier_order_line_order_order_id` (`order_id`),
    CONSTRAINT `fk_supplier_order_line_order_supplier_order_line_id`
        FOREIGN KEY (`supplier_order_line_id`)
        REFERENCES `supplier_order_line` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_supplier_order_line_order_order_id`
        FOREIGN KEY (`order_id`)
        REFERENCES `order` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET=\'utf8mb4\' COLLATE=\'utf8mb4_general_ci\' ROW_FORMAT=DYNAMIC;', 'DO 0');
PREPARE sale_draft_statement FROM @statement;
EXECUTE sale_draft_statement;
DEALLOCATE PREPARE sale_draft_statement;

SET @has_order_id := (SELECT COUNT(*) > 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'supplier_order' AND `COLUMN_NAME` = 'order_id');
SET @statement := IF(@has_order_id, 'INSERT IGNORE INTO `supplier_order_line_order` (`supplier_order_line_id`, `order_id`, `quantity`)
    SELECT `line`.`id`, `supplier_order`.`order_id`, `line`.`quantity`
    FROM `supplier_order_line` `line`
    INNER JOIN `supplier_order` ON `supplier_order`.`id` = `line`.`supplier_order_id`
    INNER JOIN `order` ON `order`.`id` = `supplier_order`.`order_id`', 'DO 0');
PREPARE sale_draft_statement FROM @statement;
EXECUTE sale_draft_statement;
DEALLOCATE PREPARE sale_draft_statement;

SET @statement := IF(@has_order_id, 'UPDATE `supplier_order` SET `sale_triggered` = 1 WHERE `order_id` IS NOT NULL', 'DO 0');
PREPARE sale_draft_statement FROM @statement;
EXECUTE sale_draft_statement;
DEALLOCATE PREPARE sale_draft_statement;

SET @drop_foreign_key := (SELECT COUNT(*) > 0 FROM `information_schema`.`TABLE_CONSTRAINTS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'supplier_order' AND `CONSTRAINT_NAME` = 'fk_supplier_order_order_id');
SET @statement := IF(@drop_foreign_key, 'ALTER TABLE `supplier_order` DROP FOREIGN KEY `fk_supplier_order_order_id`', 'DO 0');
PREPARE sale_draft_statement FROM @statement;
EXECUTE sale_draft_statement;
DEALLOCATE PREPARE sale_draft_statement;

SET @drop_index := (SELECT COUNT(*) > 0 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'supplier_order' AND `INDEX_NAME` = 'idx_supplier_order_order_id_supplier_id');
SET @statement := IF(@drop_index, 'ALTER TABLE `supplier_order` DROP INDEX `idx_supplier_order_order_id_supplier_id`', 'DO 0');
PREPARE sale_draft_statement FROM @statement;
EXECUTE sale_draft_statement;
DEALLOCATE PREPARE sale_draft_statement;

SET @drop_index := (SELECT COUNT(*) > 0 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'supplier_order' AND `INDEX_NAME` = 'uk_supplier_order_order_id_supplier_id');
SET @statement := IF(@drop_index, 'ALTER TABLE `supplier_order` DROP INDEX `uk_supplier_order_order_id_supplier_id`', 'DO 0');
PREPARE sale_draft_statement FROM @statement;
EXECUTE sale_draft_statement;
DEALLOCATE PREPARE sale_draft_statement;

SET @statement := IF(@has_order_id, 'ALTER TABLE `supplier_order` DROP COLUMN `order_id`', 'DO 0');
PREPARE sale_draft_statement FROM @statement;
EXECUTE sale_draft_statement;
DEALLOCATE PREPARE sale_draft_statement;

-- ---------------------------------------------------------------------
-- Margins: the cost of each order line, frozen when the order is placed.
-- The orders placed before keep an unknown cost (NULL): nothing is
-- recomputed. Replaying the script changes nothing.
-- ---------------------------------------------------------------------

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_product' AND `COLUMN_NAME` = 'unit_cost');
SET @statement := IF(@add_column, 'ALTER TABLE `order_product` ADD COLUMN `unit_cost` DECIMAL(16,6) COMMENT ''unit cost excluding taxes of the line in the default currency, frozen when the order is placed; NULL: unknown, never zero; set on product and bundle lines only'' AFTER `mpn`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

-- Replenishment: what to order again and how much. The sales aggregates read the order lines
-- of a combination over a period of orders: both columns are indexed.
SET @add_index := (SELECT COUNT(*) = 0 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order' AND `INDEX_NAME` = 'idx_order_created_at');
SET @statement := IF(@add_index, 'ALTER TABLE `order` ADD INDEX `idx_order_created_at` (`created_at`)', 'DO 0');
PREPARE add_index_statement FROM @statement;
EXECUTE add_index_statement;
DEALLOCATE PREPARE add_index_statement;

SET @add_index := (SELECT COUNT(*) = 0 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_product' AND `INDEX_NAME` = 'idx_order_product_product_sale_elements_id');
SET @statement := IF(@add_index, 'ALTER TABLE `order_product` ADD INDEX `idx_order_product_product_sale_elements_id` (`product_sale_elements_id`)', 'DO 0');
PREPARE add_index_statement FROM @statement;
EXECUTE add_index_statement;
DEALLOCATE PREPARE add_index_statement;

INSERT IGNORE INTO `config` (`name`, `value`, `secured`, `hidden`, `created_at`, `updated_at`) VALUES
    ('replenishment_forecast_days', '90', 0, 0, NOW(), NOW()),
    ('replenishment_coverage_days', '30', 0, 0, NOW(), NOW());

SET @replenishment_forecast_days_config_id := (SELECT `id` FROM `config` WHERE `name` = 'replenishment_forecast_days');

INSERT IGNORE INTO `config_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`) VALUES
    (@replenishment_forecast_days_config_id, 'cs_CZ', 'Počet dní minulých prodejů, z nichž prognóza doplnění počítá průměr (90, pokud je neplatný)', NULL, NULL, NULL),
    (@replenishment_forecast_days_config_id, 'de_DE', 'Tage vergangener Verkäufe, deren Durchschnitt die Nachbestellprognose bildet (90, wenn ungültig)', NULL, NULL, NULL),
    (@replenishment_forecast_days_config_id, 'en_US', 'Days of past sales the replenishment forecast averages (90 when invalid)', NULL, NULL, NULL),
    (@replenishment_forecast_days_config_id, 'es_ES', 'Días de ventas pasadas que promedia la previsión de reaprovisionamiento (90 si no es válido)', NULL, NULL, NULL),
    (@replenishment_forecast_days_config_id, 'fr_FR', 'Jours de ventes passées dont la prévision de réapprovisionnement fait la moyenne (90 si invalide)', NULL, NULL, NULL),
    (@replenishment_forecast_days_config_id, 'it_IT', 'Giorni di vendite passate di cui la previsione di riassortimento fa la media (90 se non valido)', NULL, NULL, NULL),
    (@replenishment_forecast_days_config_id, 'nl_NL', 'Dagen aan eerdere verkopen waarvan de aanvullingsprognose het gemiddelde neemt (90 indien ongeldig)', NULL, NULL, NULL),
    (@replenishment_forecast_days_config_id, 'ru_RU', 'Число дней прошлых продаж, по которым прогноз пополнения считает среднее (90, если значение недопустимо)', NULL, NULL, NULL);

SET @replenishment_coverage_days_config_id := (SELECT `id` FROM `config` WHERE `name` = 'replenishment_coverage_days');

INSERT IGNORE INTO `config_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`) VALUES
    (@replenishment_coverage_days_config_id, 'cs_CZ', 'Počet dní prodejů, které objednávka doplnění pokryje po dodání (30, pokud je neplatný)', NULL, NULL, NULL),
    (@replenishment_coverage_days_config_id, 'de_DE', 'Tage an Verkäufen, die eine Nachbestellung nach ihrer Lieferung abdeckt (30, wenn ungültig)', NULL, NULL, NULL),
    (@replenishment_coverage_days_config_id, 'en_US', 'Days of sales a replenishment order covers after its delivery (30 when invalid)', NULL, NULL, NULL),
    (@replenishment_coverage_days_config_id, 'es_ES', 'Días de ventas que cubre un pedido de reaprovisionamiento tras su entrega (30 si no es válido)', NULL, NULL, NULL),
    (@replenishment_coverage_days_config_id, 'fr_FR', 'Jours de ventes qu''une commande de réapprovisionnement couvre après sa livraison (30 si invalide)', NULL, NULL, NULL),
    (@replenishment_coverage_days_config_id, 'it_IT', 'Giorni di vendite che un ordine di riassortimento copre dopo la consegna (30 se non valido)', NULL, NULL, NULL),
    (@replenishment_coverage_days_config_id, 'nl_NL', 'Dagen aan verkopen die een aanvullingsbestelling na levering dekt (30 indien ongeldig)', NULL, NULL, NULL),
    (@replenishment_coverage_days_config_id, 'ru_RU', 'Число дней продаж, которые заказ на пополнение покрывает после поставки (30, если значение недопустимо)', NULL, NULL, NULL);

INSERT IGNORE INTO `config` (`name`, `value`, `secured`, `hidden`, `created_at`, `updated_at`) VALUES
    ('sales_forecast_mode', 'simple', 0, 0, NOW(), NOW());

SET @sales_forecast_mode_config_id := (SELECT `id` FROM `config` WHERE `name` = 'sales_forecast_mode');

INSERT IGNORE INTO `config_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`) VALUES
    (@sales_forecast_mode_config_id, 'cs_CZ', 'Způsob prognózy prodejů pro doplnění: simple (průměr posledních dní) nebo seasonal (stejné období loni, upravené o vývoj), simple, pokud je neplatný', NULL, NULL, NULL),
    (@sales_forecast_mode_config_id, 'de_DE', 'Methode der Verkaufsprognose für die Nachbestellung: simple (Durchschnitt der letzten Tage) oder seasonal (gleicher Zeitraum im Vorjahr, um den Trend korrigiert), simple, wenn ungültig', NULL, NULL, NULL),
    (@sales_forecast_mode_config_id, 'en_US', 'How the replenishment forecasts the sales: simple (the average of the last days) or seasonal (the same period a year earlier, scaled by the trend), simple when invalid', NULL, NULL, NULL),
    (@sales_forecast_mode_config_id, 'es_ES', 'Método de previsión de ventas del reaprovisionamiento: simple (media de los últimos días) o seasonal (mismo periodo del año anterior, corregido por la tendencia), simple si no es válido', NULL, NULL, NULL),
    (@sales_forecast_mode_config_id, 'fr_FR', 'Méthode de prévision des ventes du réapprovisionnement : simple (moyenne des derniers jours) ou seasonal (même période l''an dernier, corrigée de l''évolution), simple si invalide', NULL, NULL, NULL),
    (@sales_forecast_mode_config_id, 'it_IT', 'Metodo di previsione delle vendite del riassortimento: simple (media degli ultimi giorni) o seasonal (stesso periodo dell''anno precedente, corretto dalla tendenza), simple se non valido', NULL, NULL, NULL),
    (@sales_forecast_mode_config_id, 'nl_NL', 'Methode van de verkoopprognose voor aanvulling: simple (gemiddelde van de laatste dagen) of seasonal (dezelfde periode vorig jaar, gecorrigeerd met de trend), simple indien ongeldig', NULL, NULL, NULL),
    (@sales_forecast_mode_config_id, 'ru_RU', 'Метод прогноза продаж для пополнения: simple (среднее за последние дни) или seasonal (тот же период прошлого года с поправкой на динамику), simple, если значение недопустимо', NULL, NULL, NULL);

INSERT IGNORE INTO `config` (`name`, `value`, `secured`, `hidden`, `created_at`, `updated_at`) VALUES
    ('overstock_coverage_days', '180', 0, 0, NOW(), NOW());

SET @overstock_coverage_days_config_id := (SELECT `id` FROM `config` WHERE `name` = 'overstock_coverage_days');

INSERT IGNORE INTO `config_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`) VALUES
    (@overstock_coverage_days_config_id, 'cs_CZ', 'Počet dní předpokládaných prodejů, které smí zásoba pokrýt, než ji zpráva o nadměrných zásobách uvede (180, pokud je neplatný)', NULL, NULL, NULL),
    (@overstock_coverage_days_config_id, 'de_DE', 'Anzahl der prognostizierten Verkaufstage, die ein Bestand abdecken darf, bevor ihn der Überbestandsbericht auflistet (180, wenn ungültig)', NULL, NULL, NULL),
    (@overstock_coverage_days_config_id, 'en_US', 'Days of forecast sales a stock may cover before the overstock report lists it (180 when invalid)', NULL, NULL, NULL),
    (@overstock_coverage_days_config_id, 'es_ES', 'Días de ventas previstas que un stock puede cubrir antes de que el informe de sobrestock lo incluya (180 si no es válido)', NULL, NULL, NULL),
    (@overstock_coverage_days_config_id, 'fr_FR', 'Nombre de jours de ventes prévues qu''un stock peut couvrir avant d''être listé par le rapport de surstock (180 si invalide)', NULL, NULL, NULL),
    (@overstock_coverage_days_config_id, 'it_IT', 'Giorni di vendite previste che una scorta può coprire prima di essere elencata dal rapporto sulle eccedenze (180 se non valido)', NULL, NULL, NULL),
    (@overstock_coverage_days_config_id, 'nl_NL', 'Aantal dagen verwachte verkoop dat een voorraad mag dekken voordat het overvoorraadrapport hem vermeldt (180 indien ongeldig)', NULL, NULL, NULL),
    (@overstock_coverage_days_config_id, 'ru_RU', 'Число дней прогнозных продаж, которое может покрывать запас, прежде чем его укажет отчёт об избытке запасов (180, если значение недопустимо)', NULL, NULL, NULL);

-- The lead time counted for an article when neither its supplier link nor its supplier has one:
-- 7 days, on a fresh install as on an updated shop. 0 gives back the delivery the same day.
INSERT IGNORE INTO `config` (`name`, `value`, `secured`, `hidden`, `created_at`, `updated_at`) VALUES
    ('replenishment_default_lead_time_days', '7', 0, 0, NOW(), NOW());

SET @replenishment_default_lead_time_days_config_id := (SELECT `id` FROM `config` WHERE `name` = 'replenishment_default_lead_time_days');

INSERT IGNORE INTO `config_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`) VALUES
    (@replenishment_default_lead_time_days_config_id, 'cs_CZ', 'Dodací lhůta ve dnech počítaná pro položku, když ji nemá ani její vazba na dodavatele, ani dodavatel, 0 pro dodání ve stejný den (7, pokud je neplatná)', NULL, NULL, NULL),
    (@replenishment_default_lead_time_days_config_id, 'de_DE', 'Lieferzeit in Tagen für einen Artikel, wenn weder seine Lieferantenzuordnung noch sein Lieferant eine hat, 0 für eine Lieferung am selben Tag (7, wenn ungültig)', NULL, NULL, NULL),
    (@replenishment_default_lead_time_days_config_id, 'en_US', 'Lead time in days counted for an article when neither its supplier link nor its supplier has one, 0 for a delivery the same day (7 when invalid)', NULL, NULL, NULL),
    (@replenishment_default_lead_time_days_config_id, 'es_ES', 'Plazo de entrega en días que se cuenta para un artículo cuando ni su vínculo con el proveedor ni su proveedor tienen uno, 0 para una entrega el mismo día (7 si no es válido)', NULL, NULL, NULL),
    (@replenishment_default_lead_time_days_config_id, 'fr_FR', 'Délai en jours compté pour un article quand ni son rattachement fournisseur ni son fournisseur n''en ont, 0 pour une livraison le jour même (7 si invalide)', NULL, NULL, NULL),
    (@replenishment_default_lead_time_days_config_id, 'it_IT', 'Tempo di consegna in giorni contato per un articolo quando né il suo collegamento al fornitore né il suo fornitore ne hanno uno, 0 per una consegna in giornata (7 se non valido)', NULL, NULL, NULL),
    (@replenishment_default_lead_time_days_config_id, 'nl_NL', 'Levertijd in dagen voor een artikel wanneer noch de leverancierskoppeling noch de leverancier er een heeft, 0 voor levering op dezelfde dag (7 indien ongeldig)', NULL, NULL, NULL),
    (@replenishment_default_lead_time_days_config_id, 'ru_RU', 'Срок поставки в днях для товара, если он не указан ни в привязке к поставщику, ни у поставщика; 0 означает поставку в тот же день (7, если значение недопустимо)', NULL, NULL, NULL);

-- ---------------------------------------------------------------------
-- Purchase price of a sale element
--
-- `product_sale_elements.purchase_price` is the unit cost of the combination, the
-- figure a stock valuation needs. Empty means not entered, which is not the same
-- as a cost of zero: no existing shop changes behaviour and no row is rewritten.
-- The column is added only when missing, so the script can be replayed.
-- ---------------------------------------------------------------------

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'product_sale_elements' AND `COLUMN_NAME` = 'purchase_price');
SET @statement := IF(@add_column, 'ALTER TABLE `product_sale_elements` ADD `purchase_price` DECIMAL(16,6) COMMENT \'the unit cost of the combination, in the currency of the shop accounts; NULL: not entered (0 is a real cost). Never shown on the front\' AFTER `reference_unit_quantity`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

-- ---------------------------------------------------------------------
-- Reference of the combination on an order line
--
-- The stock rotation and dormant stock reports match the sales of a period to
-- the combinations by `order_product.product_sale_elements_ref`. Without an index
-- that join compares every line to every combination: over 100,000 combinations
-- and as many lines the rotation took 108 s. The index is added only when
-- missing, so the script can be replayed.
-- ---------------------------------------------------------------------

SET @add_index := (SELECT COUNT(*) = 0 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_product' AND `INDEX_NAME` = 'idx_order_product_sale_elements_ref');
SET @statement := IF(@add_index, 'ALTER TABLE `order_product` ADD INDEX `idx_order_product_sale_elements_ref` (`product_sale_elements_ref`)', 'DO 0');
PREPARE add_index_statement FROM @statement;
EXECUTE add_index_statement;
DEALLOCATE PREPARE add_index_statement;

-- ---------------------------------------------------------------------
-- Dashboard low stock limit
--
-- `dashboard_low_stock_limit` caps the number of products the dashboard lists
-- as running low on stock. INSERT IGNORE leaves a value a shop already wrote.
-- Replaying the script changes nothing.
-- ---------------------------------------------------------------------

INSERT IGNORE INTO `config` (`name`, `value`, `secured`, `hidden`, `created_at`, `updated_at`) VALUES
    ('dashboard_low_stock_limit', '5', 0, 0, NOW(), NOW());

INSERT IGNORE INTO `config_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`)
SELECT `config`.`id`, 'cs_CZ', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'dashboard_low_stock_limit'
UNION ALL
SELECT `config`.`id`, 'de_DE', 'Anzahl der Produkte, die das Dashboard als knapp im Bestand auflistet, von 0 bis 100 (5 bei ungültigem Wert)', NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'dashboard_low_stock_limit'
UNION ALL
SELECT `config`.`id`, 'en_US', 'Number of products the dashboard lists as running low on stock, from 0 to 100 (5 when invalid)', NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'dashboard_low_stock_limit'
UNION ALL
SELECT `config`.`id`, 'es_ES', 'Número de productos que el panel lista con stock bajo, de 0 a 100 (5 si no es válido)', NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'dashboard_low_stock_limit'
UNION ALL
SELECT `config`.`id`, 'fr_FR', 'Nombre de produits que le tableau de bord liste comme en stock bas, de 0 à 100 (5 si invalide)', NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'dashboard_low_stock_limit'
UNION ALL
SELECT `config`.`id`, 'it_IT', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'dashboard_low_stock_limit'
UNION ALL
SELECT `config`.`id`, 'nl_NL', 'Aantal producten dat het dashboard toont als bijna uitverkocht, van 0 tot 100 (5 bij een ongeldige waarde)', NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'dashboard_low_stock_limit'
UNION ALL
SELECT `config`.`id`, 'ru_RU', 'Количество товаров с низким запасом, которое показывает панель управления, от 0 до 100 (5 при неверном значении)', NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'dashboard_low_stock_limit';

-- ---------------------------------------------------------------------
-- `price_list.for_everyone` makes a price list apply to every buyer: a visitor,
-- a guest and a customer of any group, on top of the groups and customers it is
-- assigned to. Existing lists keep 0 and apply as before. The column is added
-- only when missing, so the script can be replayed.
-- ---------------------------------------------------------------------

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'price_list' AND `COLUMN_NAME` = 'for_everyone');
SET @statement := IF(@add_column, 'ALTER TABLE `price_list` ADD `for_everyone` TINYINT DEFAULT 0 NOT NULL COMMENT \'1 when the list applies to every buyer, signed in or not, whatever their customer group, on top of its assignments\' AFTER `active`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

-- ---------------------------------------------------------------------
-- `price_list_tier_policy` says how a quantity tier of a price list meets the
-- promotion and the discounts: `lowest` (the lowest price wins), `tier` (the
-- tier is final) or `compose` (the tier applies on top of them). A shop that
-- updates keeps `tier`, the behaviour it had; a new install starts on `lowest`.
-- ---------------------------------------------------------------------

INSERT IGNORE INTO `config` (`name`, `value`, `secured`, `hidden`, `created_at`, `updated_at`) VALUES ('price_list_tier_policy', 'tier', 0, 0, NOW(), NOW());

INSERT IGNORE INTO `config_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`)
SELECT `config`.`id`, 'en_US', 'How a quantity tier of a price list meets the promotion and the discounts: lowest (the lowest price wins), tier (the tier is final) or compose (the tier applies on top of them)', NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'price_list_tier_policy'
UNION ALL
SELECT `config`.`id`, 'fr_FR', 'Comment un palier de quantité d''une liste de prix se combine avec la promotion et les remises : lowest (le prix le plus bas gagne), tier (le palier prime) ou compose (le palier s''y ajoute)', NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'price_list_tier_policy'
UNION ALL
SELECT `config`.`id`, 'cs_CZ', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'price_list_tier_policy'
UNION ALL
SELECT `config`.`id`, 'de_DE', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'price_list_tier_policy'
UNION ALL
SELECT `config`.`id`, 'es_ES', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'price_list_tier_policy'
UNION ALL
SELECT `config`.`id`, 'it_IT', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'price_list_tier_policy'
UNION ALL
SELECT `config`.`id`, 'nl_NL', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'price_list_tier_policy'
UNION ALL
SELECT `config`.`id`, 'ru_RU', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'price_list_tier_policy';

-- ---------------------------------------------------------------------
-- Session tokens stored as their fingerprint
--
-- The remember-me tokens of customers and administrators and the password
-- renewal token of administrators were stored as sent to the browser or by
-- e-mail, so a read of the database was enough to open a session. 3.5.0 keeps
-- their SHA-256 fingerprint instead (`TokenFingerprint`), and so does this
-- update for the tokens already issued: the cookies of the customers and the
-- renewal links already sent keep working, and none can be rebuilt from the
-- database. The history of the customer accounts (`customer_version`) holds
-- copies of the token, rewritten the same way. The remember-me tokens of the
-- previous versions were a uniqid(), short enough to be found again from their
-- fingerprint: those of the administrators are dropped instead, and each
-- administrator signs in once more. A value that already is a fingerprint (64
-- hexadecimal characters, which no token of the previous versions was) is left
-- alone, so the script can be replayed.
-- ---------------------------------------------------------------------

UPDATE `customer` SET `remember_me_token` = SHA2(`remember_me_token`, 256)
WHERE `remember_me_token` IS NOT NULL AND `remember_me_token` <> '' AND `remember_me_token` NOT REGEXP '^[0-9a-f]{64}$';

UPDATE `customer_version` SET `remember_me_token` = SHA2(`remember_me_token`, 256)
WHERE `remember_me_token` IS NOT NULL AND `remember_me_token` <> '' AND `remember_me_token` NOT REGEXP '^[0-9a-f]{64}$';

UPDATE `admin` SET `remember_me_token` = NULL
WHERE `remember_me_token` IS NOT NULL AND `remember_me_token` <> '' AND `remember_me_token` NOT REGEXP '^[0-9a-f]{64}$';

UPDATE `admin` SET `password_renew_token` = SHA2(`password_renew_token`, 256)
WHERE `password_renew_token` IS NOT NULL AND `password_renew_token` <> '' AND `password_renew_token` NOT REGEXP '^[0-9a-f]{64}$';

-- ---------------------------------------------------------------------
-- Encrypted secrets
--
-- The TOTP secret of the administrators and the signing secret of the webhook
-- subscriptions are stored encrypted with THELIA_ENCRYPTION_KEY: the encrypted
-- value is longer than the columns allowed. Widening a column keeps its values,
-- and the statements can be replayed. The values written in clear by a previous
-- version are encrypted by the command thelia:secrets:encrypt, or the next time
-- they are saved.
-- ---------------------------------------------------------------------

ALTER TABLE `admin_two_factor` MODIFY `secret` VARCHAR(255) NOT NULL COMMENT 'the shared TOTP secret, base32 encoded, encrypted with THELIA_ENCRYPTION_KEY';

ALTER TABLE `webhook_subscription` MODIFY `secret` VARCHAR(255) NOT NULL COMMENT 'the shared secret that signs every request, shown once at creation, encrypted with THELIA_ENCRYPTION_KEY';

-- ---------------------------------------------------------------------
-- 24-hour time formats of the seeded languages
--
-- en_US and es_ES were seeded with the 12-hour `h:i:s` (and `m-d-Y h:i:s`)
-- without an AM/PM marker: a time after noon could not be read back (18:00:00
-- is refused by `h`, 15:26 is shown as 03:26) and a coupon date was replaced
-- by a default. it_IT was seeded with a two-digit year (`d/m/y H:i:s`) next to
-- a four-digit `date_format`. Only a value still equal to the old seed is
-- rewritten, so a format a merchant chose is kept, and the script can be
-- replayed.
-- ---------------------------------------------------------------------

UPDATE `lang` SET `time_format` = 'H:i:s'
WHERE `locale` IN ('en_US', 'es_ES') AND `time_format` = 'h:i:s';

UPDATE `lang` SET `datetime_format` = 'm-d-Y H:i:s'
WHERE `locale` IN ('en_US', 'es_ES') AND `datetime_format` = 'm-d-Y h:i:s';

UPDATE `lang` SET `datetime_format` = 'd/m/Y H:i:s'
WHERE `locale` = 'it_IT' AND `datetime_format` = 'd/m/y H:i:s';

-- VAT regime: per_country_rules keeps what Thelia has always done, so an upgrade changes no price

INSERT IGNORE INTO `config` (`name`, `value`, `secured`, `hidden`, `created_at`, `updated_at`) VALUES
    ('vat_regime', 'per_country_rules', 0, 0, NOW(), NOW());

SET @vat_regime_config_id := (SELECT `id` FROM `config` WHERE `name` = 'vat_regime');

INSERT IGNORE INTO `config_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`) VALUES
    (@vat_regime_config_id, 'cs_CZ', 'DPH, kterou platí spotřebitel z jiného členského státu: per_country_rules (daňová pravidla země doručení), national (DPH země obchodu) nebo one_stop_shop (DPH země spotřebitele), per_country_rules, pokud je neplatná', NULL, NULL, NULL),
    (@vat_regime_config_id, 'de_DE', 'MwSt., die ein Verbraucher eines anderen Mitgliedstaats zahlt: per_country_rules (Steuerregeln des Lieferlandes), national (MwSt. des Shop-Landes) oder one_stop_shop (MwSt. des Verbraucherlandes), per_country_rules wenn ungültig', NULL, NULL, NULL),
    (@vat_regime_config_id, 'en_US', 'VAT a consumer of another member state pays: per_country_rules (the tax rules of the delivery country), national (the VAT of the shop country) or one_stop_shop (the VAT of the consumer country), per_country_rules when invalid', NULL, NULL, NULL),
    (@vat_regime_config_id, 'es_ES', 'IVA que paga un consumidor de otro Estado miembro: per_country_rules (reglas de impuestos del país de entrega), national (IVA del país de la tienda) o one_stop_shop (IVA del país del consumidor), per_country_rules si no es válido', NULL, NULL, NULL),
    (@vat_regime_config_id, 'fr_FR', 'TVA que paie un consommateur d''un autre État membre : per_country_rules (règles de taxe du pays de livraison), national (TVA du pays de la boutique) ou one_stop_shop (TVA du pays du consommateur), per_country_rules si invalide', NULL, NULL, NULL),
    (@vat_regime_config_id, 'it_IT', 'IVA pagata da un consumatore di un altro Stato membro: per_country_rules (regole fiscali del paese di consegna), national (IVA del paese del negozio) o one_stop_shop (IVA del paese del consumatore), per_country_rules se non valido', NULL, NULL, NULL),
    (@vat_regime_config_id, 'nl_NL', 'Btw die een consument uit een andere lidstaat betaalt: per_country_rules (belastingregels van het leveringsland), national (btw van het land van de winkel) of one_stop_shop (btw van het land van de consument), per_country_rules indien ongeldig', NULL, NULL, NULL),
    (@vat_regime_config_id, 'ru_RU', 'НДС, который платит потребитель из другого государства-члена: per_country_rules (налоговые правила страны доставки), national (НДС страны магазина) или one_stop_shop (НДС страны потребителя), per_country_rules, если значение недопустимо', NULL, NULL, NULL);

INSERT IGNORE INTO `config` (`name`, `value`, `secured`, `hidden`, `created_at`, `updated_at`) VALUES
    ('oss_threshold', '10000', 0, 0, NOW(), NOW());

SET @oss_threshold_config_id := (SELECT `id` FROM `config` WHERE `name` = 'oss_threshold');

INSERT IGNORE INTO `config_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`) VALUES
    (@oss_threshold_config_id, 'cs_CZ', 'Roční částka bez DPH prodejů spotřebitelům z jiných členských států, nad kterou se uplatní jednotné kontaktní místo (10000, pokud je neplatná)', NULL, NULL, NULL),
    (@oss_threshold_config_id, 'de_DE', 'Jährlicher Nettobetrag der Verkäufe an Verbraucher anderer Mitgliedstaaten, ab dem der One-Stop-Shop gilt (10000, wenn ungültig)', NULL, NULL, NULL),
    (@oss_threshold_config_id, 'en_US', 'Yearly amount excluding VAT of the sales to consumers of other member states above which the one-stop shop is due (10000 when invalid)', NULL, NULL, NULL),
    (@oss_threshold_config_id, 'es_ES', 'Importe anual sin IVA de las ventas a consumidores de otros Estados miembros a partir del cual se aplica la ventanilla única (10000 si no es válido)', NULL, NULL, NULL),
    (@oss_threshold_config_id, 'fr_FR', 'Montant annuel hors TVA des ventes aux consommateurs d''autres États membres au-delà duquel le guichet unique s''impose (10000 si invalide)', NULL, NULL, NULL),
    (@oss_threshold_config_id, 'it_IT', 'Importo annuo al netto dell''IVA delle vendite a consumatori di altri Stati membri oltre il quale si applica lo sportello unico (10000 se non valido)', NULL, NULL, NULL),
    (@oss_threshold_config_id, 'nl_NL', 'Jaarbedrag exclusief btw van de verkopen aan consumenten in andere lidstaten waarboven het éénloketsysteem geldt (10000 indien ongeldig)', NULL, NULL, NULL),
    (@oss_threshold_config_id, 'ru_RU', 'Годовая сумма без НДС продаж потребителям других государств-членов, выше которой применяется единое окно (10000, если значение недопустимо)', NULL, NULL, NULL);

-- VAT regime: the rate and the country that taxed each line, frozen on the order

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_product_tax' AND `COLUMN_NAME` = 'tax_rate');
SET @statement := IF(@add_column, 'ALTER TABLE `order_product_tax` ADD COLUMN `tax_rate` DECIMAL(10,4) COMMENT ''the percentage the tax applied, NULL for a tax of a fixed amount and for an order placed before it was kept'' AFTER `promo_amount`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_product_tax' AND `COLUMN_NAME` = 'tax_country');
SET @statement := IF(@add_column, 'ALTER TABLE `order_product_tax` ADD COLUMN `tax_country` VARCHAR(2) COMMENT ''the ISO alpha-2 code of the country whose rules taxed it, NULL for an order placed before it was kept'' AFTER `tax_rate`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_postage_tax' AND `COLUMN_NAME` = 'tax_rate');
SET @statement := IF(@add_column, 'ALTER TABLE `order_postage_tax` ADD COLUMN `tax_rate` DECIMAL(10,4) COMMENT ''the percentage the tax applied, NULL for a tax of a fixed amount and for an order placed before it was kept'' AFTER `amount`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_postage_tax' AND `COLUMN_NAME` = 'tax_country');
SET @statement := IF(@add_column, 'ALTER TABLE `order_postage_tax` ADD COLUMN `tax_country` VARCHAR(2) COMMENT ''the ISO alpha-2 code of the country whose rules taxed it, NULL for an order placed before it was kept'' AFTER `tax_rate`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order' AND `COLUMN_NAME` = 'tax_country');
SET @statement := IF(@add_column, 'ALTER TABLE `order` ADD COLUMN `tax_country` VARCHAR(2) COMMENT ''the ISO alpha-2 code of the country whose rules taxed the shipped goods and the postage, NULL for an order placed before it was kept'' AFTER `postage_tax_rule_title`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_version' AND `COLUMN_NAME` = 'tax_country');
SET @statement := IF(@add_column, 'ALTER TABLE `order_version` ADD COLUMN `tax_country` VARCHAR(2) COMMENT ''the ISO alpha-2 code of the country whose rules taxed the shipped goods and the postage, NULL for an order placed before it was kept'' AFTER `postage_tax_rule_title`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

-- ---------------------------------------------------------------------
-- Promotions of a sale unit
-- ---------------------------------------------------------------------
-- A promotion belongs to a sale unit, or to none: a national promotion, which every
-- sale unit falls back to. The same code can then name one promotion per sale unit,
-- each with its own dates, conditions and effects, so the code is unique within a
-- sale unit and no longer across the shop. The promotions already there stay national.
-- The database counts each NULL as distinct: two national promotions of the same code
-- pass the index, and the coupon action is what refuses the second one.
SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'coupon' AND `COLUMN_NAME` = 'sale_unit_id');
SET @statement := IF(@add_column, 'ALTER TABLE `coupon` ADD COLUMN `sale_unit_id` INTEGER NULL DEFAULT NULL COMMENT ''the sale unit this promotion belongs to, NULL for a national promotion, which every sale unit falls back to'' AFTER `stop_processing`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'coupon_version' AND `COLUMN_NAME` = 'sale_unit_id');
SET @statement := IF(@add_column, 'ALTER TABLE `coupon_version` ADD COLUMN `sale_unit_id` INTEGER NULL DEFAULT NULL COMMENT ''the sale unit this promotion belongs to, NULL for a national promotion, which every sale unit falls back to'' AFTER `stop_processing`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_index := (SELECT COUNT(*) = 0 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'coupon' AND `INDEX_NAME` = 'idx_coupon_sale_unit_id');
SET @statement := IF(@add_index, 'ALTER TABLE `coupon` ADD INDEX `idx_coupon_sale_unit_id` (`sale_unit_id`)', 'DO 0');
PREPARE add_index_statement FROM @statement;
EXECUTE add_index_statement;
DEALLOCATE PREPARE add_index_statement;

SET @drop_unique := (SELECT COUNT(*) > 0 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'coupon' AND `INDEX_NAME` = 'code_UNIQUE');
SET @add_index := (SELECT COUNT(*) = 0 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'coupon' AND `INDEX_NAME` = 'uk_coupon_code_sale_unit_id');
SET @statement := IF(@add_index, 'ALTER TABLE `coupon` ADD UNIQUE INDEX `uk_coupon_code_sale_unit_id` (`code`, `sale_unit_id`)', 'DO 0');
PREPARE add_index_statement FROM @statement;
EXECUTE add_index_statement;
DEALLOCATE PREPARE add_index_statement;
SET @statement := IF(@drop_unique, 'ALTER TABLE `coupon` DROP INDEX `code_UNIQUE`', 'DO 0');
PREPARE add_index_statement FROM @statement;
EXECUTE add_index_statement;
DEALLOCATE PREPARE add_index_statement;

SET @add_fk := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLE_CONSTRAINTS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'coupon' AND `CONSTRAINT_NAME` = 'fk_coupon_sale_unit_id');
SET @statement := IF(@add_fk, 'ALTER TABLE `coupon` ADD CONSTRAINT `fk_coupon_sale_unit_id` FOREIGN KEY (`sale_unit_id`) REFERENCES `sale_unit` (`id`) ON UPDATE RESTRICT ON DELETE RESTRICT', 'DO 0');
PREPARE add_fk_statement FROM @statement;
EXECUTE add_fk_statement;
DEALLOCATE PREPARE add_fk_statement;

-- ---------------------------------------------------------------------
-- Sales representatives and impersonation
--
-- An administrator marked a sales representative (`admin.is_sales_rep`) sees
-- only the customers of their portfolio (`sales_rep_portfolio`: a customer,
-- every customer of a group or every buyer of a company). An administrator
-- granted the right may act on behalf of a customer of their portfolio: each
-- impersonation is logged when it starts and when it ends (`impersonation_log`)
-- and an order placed meanwhile keeps the administrator who placed it
-- (`order.placed_by_admin_id`, a plain trace with no foreign key). A shop is
-- untouched: every administrator stays unmarked and sees every customer, no
-- profile is granted the two new rights, every order keeps a NULL trace.
--
-- Replayable: each table is created only when it is missing, each column and
-- index added only when missing, and the settings, the message and the rights
-- are inserted only when missing, which keeps what a shop changed.
-- ---------------------------------------------------------------------

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'admin' AND `COLUMN_NAME` = 'is_sales_rep');
SET @statement := IF(@add_column, 'ALTER TABLE `admin` ADD COLUMN `is_sales_rep` TINYINT DEFAULT 0 NOT NULL COMMENT ''1 when the administrator is a sales representative: then the customers, orders, quotes and statistics they see are only those of their portfolio; 0 sees every customer'' AFTER `password_renew_token`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order' AND `COLUMN_NAME` = 'placed_by_admin_id');
SET @statement := IF(@add_column, 'ALTER TABLE `order` ADD COLUMN `placed_by_admin_id` INTEGER COMMENT ''the administrator who placed the order while impersonating the customer, NULL for an order the customer placed; a plain trace with no foreign key, kept when that administrator is deleted'' AFTER `quote_id`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_version' AND `COLUMN_NAME` = 'placed_by_admin_id');
SET @statement := IF(@add_column, 'ALTER TABLE `order_version` ADD COLUMN `placed_by_admin_id` INTEGER COMMENT ''the administrator who placed the order while impersonating the customer, NULL for an order the customer placed; a plain trace with no foreign key, kept when that administrator is deleted'' AFTER `quote_id`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_index := (SELECT COUNT(*) = 0 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order' AND `INDEX_NAME` = 'idx_order_placed_by_admin_id');
SET @statement := IF(@add_index, 'ALTER TABLE `order` ADD INDEX `idx_order_placed_by_admin_id` (`placed_by_admin_id`)', 'DO 0');
PREPARE add_index_statement FROM @statement;
EXECUTE add_index_statement;
DEALLOCATE PREPARE add_index_statement;

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'sales_rep_portfolio');
SET @statement := IF(@create_table, 'CREATE TABLE `sales_rep_portfolio`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `admin_id` INTEGER NOT NULL,
    `customer_id` INTEGER COMMENT \'the customer assigned to the representative; exactly one of customer_id, customer_group_id and company_id is set\',
    `customer_group_id` INTEGER COMMENT \'the customer group whose customers are assigned to the representative; exactly one of customer_id, customer_group_id and company_id is set\',
    `company_id` INTEGER COMMENT \'the company whose buyers are assigned to the representative; exactly one of customer_id, customer_group_id and company_id is set\',
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `sales_rep_portfolio_customer_unique` (`admin_id`, `customer_id`),
    UNIQUE INDEX `sales_rep_portfolio_customer_group_unique` (`admin_id`, `customer_group_id`),
    UNIQUE INDEX `sales_rep_portfolio_company_unique` (`admin_id`, `company_id`),
    INDEX `idx_sales_rep_portfolio_customer_id` (`customer_id`),
    INDEX `idx_sales_rep_portfolio_customer_group_id` (`customer_group_id`),
    INDEX `idx_sales_rep_portfolio_company_id` (`company_id`),
    CONSTRAINT `fk_sales_rep_portfolio_admin_id`
        FOREIGN KEY (`admin_id`)
        REFERENCES `admin` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_sales_rep_portfolio_customer_id`
        FOREIGN KEY (`customer_id`)
        REFERENCES `customer` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_sales_rep_portfolio_customer_group_id`
        FOREIGN KEY (`customer_group_id`)
        REFERENCES `customer_group` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_sales_rep_portfolio_company_id`
        FOREIGN KEY (`company_id`)
        REFERENCES `company` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET=\'utf8mb4\' COLLATE=\'utf8mb4_general_ci\' ROW_FORMAT=DYNAMIC;', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'impersonation_log');
SET @statement := IF(@create_table, 'CREATE TABLE `impersonation_log`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `admin_id` INTEGER NOT NULL COMMENT \'the administrator who impersonated the customer\',
    `admin_login` VARCHAR(100) NOT NULL COMMENT \'the login of the administrator when the impersonation started, kept readable once the administrator is deleted\',
    `customer_id` INTEGER NOT NULL COMMENT \'the customer impersonated\',
    `token_fingerprint` CHAR(64) NOT NULL COMMENT \'SHA-256 of the entry token, in hexadecimal; the key makes a token usable once\',
    `started_at` DATETIME NOT NULL,
    `ended_at` DATETIME COMMENT \'NULL while the impersonation runs\',
    `end_reason` VARCHAR(32) COMMENT \'why the impersonation ended: resumed (the administrator took their identity back), out_of_portfolio, revoked (the right was taken away), admin_logout or expired; NULL while it runs\',
    `ip_address` VARCHAR(45) COMMENT \'the address the impersonation was started from\',
    `orders_count` INTEGER DEFAULT 0 NOT NULL COMMENT \'the orders placed during the impersonation\',
    PRIMARY KEY (`id`),
    UNIQUE INDEX `impersonation_log_token_fingerprint_unique` (`token_fingerprint`),
    INDEX `idx_impersonation_log_admin_id_started_at` (`admin_id`, `started_at`),
    INDEX `idx_impersonation_log_customer_id_started_at` (`customer_id`, `started_at`),
    INDEX `idx_impersonation_log_started_at` (`started_at`)
) ENGINE=InnoDB CHARACTER SET=\'utf8mb4\' COLLATE=\'utf8mb4_general_ci\' ROW_FORMAT=DYNAMIC;', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

INSERT IGNORE INTO `config` (`name`, `value`, `secured`, `hidden`, `created_at`, `updated_at`) VALUES
    ('impersonation_payment_mode', 'forbidden', 0, 0, NOW(), NOW()),
    ('impersonation_notify_customer', '1', 0, 0, NOW(), NOW());

INSERT IGNORE INTO `config_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`)
SELECT `config`.`id`, 'cs_CZ', NULL, NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'impersonation_payment_mode'
UNION ALL
SELECT `config`.`id`, 'de_DE', NULL, NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'impersonation_payment_mode'
UNION ALL
SELECT `config`.`id`, 'en_US', 'What an administrator acting on behalf of a customer may pay with: allowed (any payment module), forbidden (no payment, also when invalid) or deferred (only the payment modules that settle later)', NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'impersonation_payment_mode'
UNION ALL
SELECT `config`.`id`, 'es_ES', NULL, NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'impersonation_payment_mode'
UNION ALL
SELECT `config`.`id`, 'fr_FR', 'Ce avec quoi un administrateur qui agit au nom d\'un client peut payer : allowed (tout moyen de paiement), forbidden (aucun paiement, aussi si invalide) ou deferred (seulement les moyens de paiement différés)', NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'impersonation_payment_mode'
UNION ALL
SELECT `config`.`id`, 'it_IT', NULL, NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'impersonation_payment_mode'
UNION ALL
SELECT `config`.`id`, 'nl_NL', NULL, NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'impersonation_payment_mode'
UNION ALL
SELECT `config`.`id`, 'ru_RU', NULL, NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'impersonation_payment_mode';

INSERT IGNORE INTO `config_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`)
SELECT `config`.`id`, 'cs_CZ', NULL, NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'impersonation_notify_customer'
UNION ALL
SELECT `config`.`id`, 'de_DE', NULL, NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'impersonation_notify_customer'
UNION ALL
SELECT `config`.`id`, 'en_US', 'Send the customer an e-mail when an administrator acting on their behalf places an order (1) or not (0)', NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'impersonation_notify_customer'
UNION ALL
SELECT `config`.`id`, 'es_ES', NULL, NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'impersonation_notify_customer'
UNION ALL
SELECT `config`.`id`, 'fr_FR', 'Envoyer un e-mail au client quand un administrateur qui agit en son nom passe une commande (1) ou non (0)', NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'impersonation_notify_customer'
UNION ALL
SELECT `config`.`id`, 'it_IT', NULL, NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'impersonation_notify_customer'
UNION ALL
SELECT `config`.`id`, 'nl_NL', NULL, NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'impersonation_notify_customer'
UNION ALL
SELECT `config`.`id`, 'ru_RU', NULL, NULL, NULL, NULL FROM `config` WHERE `config`.`name` = 'impersonation_notify_customer';

-- The back office needs the rights to exist before a profile can be granted them.
INSERT IGNORE INTO `resource` (`code`, `created_at`, `updated_at`) VALUES
    ('admin.customer.impersonation', NOW(), NOW()),
    ('admin.customer.impersonation.log', NOW(), NOW());

SET @impersonation_resource_id := (SELECT `id` FROM `resource` WHERE `code` = 'admin.customer.impersonation');

INSERT IGNORE INTO `resource_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`) VALUES
    (@impersonation_resource_id, 'cs_CZ', 'Jednání jménem zákazníka', NULL, NULL, NULL),
    (@impersonation_resource_id, 'de_DE', 'Im Namen eines Kunden handeln', NULL, NULL, NULL),
    (@impersonation_resource_id, 'en_US', 'Acting on behalf of a customer', NULL, NULL, NULL),
    (@impersonation_resource_id, 'es_ES', 'Actuar en nombre de un cliente', NULL, NULL, NULL),
    (@impersonation_resource_id, 'fr_FR', 'Agir au nom d\'un client', NULL, NULL, NULL),
    (@impersonation_resource_id, 'it_IT', 'Agire per conto di un cliente', NULL, NULL, NULL),
    (@impersonation_resource_id, 'nl_NL', 'Handelen namens een klant', NULL, NULL, NULL),
    (@impersonation_resource_id, 'ru_RU', 'Действия от имени клиента', NULL, NULL, NULL);

SET @impersonation_log_resource_id := (SELECT `id` FROM `resource` WHERE `code` = 'admin.customer.impersonation.log');

INSERT IGNORE INTO `resource_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`) VALUES
    (@impersonation_log_resource_id, 'cs_CZ', 'Záznam akcí jménem zákazníků', NULL, NULL, NULL),
    (@impersonation_log_resource_id, 'de_DE', 'Protokoll der Aktionen im Namen von Kunden', NULL, NULL, NULL),
    (@impersonation_log_resource_id, 'en_US', 'Log of the actions on behalf of customers', NULL, NULL, NULL),
    (@impersonation_log_resource_id, 'es_ES', 'Registro de las acciones en nombre de clientes', NULL, NULL, NULL),
    (@impersonation_log_resource_id, 'fr_FR', 'Journal des actions au nom des clients', NULL, NULL, NULL),
    (@impersonation_log_resource_id, 'it_IT', 'Registro delle azioni per conto dei clienti', NULL, NULL, NULL),
    (@impersonation_log_resource_id, 'nl_NL', 'Logboek van de acties namens klanten', NULL, NULL, NULL),
    (@impersonation_log_resource_id, 'ru_RU', 'Журнал действий от имени клиентов', NULL, NULL, NULL);

INSERT IGNORE INTO `message` (`name`, `secured`, `text_template_file_name`, `html_template_file_name`, `created_at`, `updated_at`) VALUES
    ('order_placed_by_sales_rep', NULL, 'order_placed_by_sales_rep.txt', 'order_placed_by_sales_rep.html', NOW(), NOW());

SET @order_placed_by_sales_rep_message_id := (SELECT `id` FROM `message` WHERE `name` = 'order_placed_by_sales_rep');

INSERT IGNORE INTO `message_i18n` (`id`, `locale`, `title`, `subject`) VALUES
    (@order_placed_by_sales_rep_message_id, 'cs_CZ', 'Zpráva odeslaná zákazníkovi, když administrátor zadá objednávku jeho jménem', 'Objednávka {{ order_ref }} zadaná vaším jménem v {{ config("store_name") }}'),
    (@order_placed_by_sales_rep_message_id, 'de_DE', 'Nachricht an den Kunden, wenn ein Administrator in seinem Namen eine Bestellung aufgibt', 'Bestellung {{ order_ref }} in Ihrem Namen bei {{ config("store_name") }} aufgegeben'),
    (@order_placed_by_sales_rep_message_id, 'en_US', 'Message sent to the customer when an administrator places an order on their behalf', 'Order {{ order_ref }} placed on your behalf on {{ config("store_name") }}'),
    (@order_placed_by_sales_rep_message_id, 'es_ES', 'Mensaje enviado al cliente cuando un administrador realiza un pedido en su nombre', 'Pedido {{ order_ref }} realizado en su nombre en {{ config("store_name") }}'),
    (@order_placed_by_sales_rep_message_id, 'fr_FR', 'Message envoyé au client quand un administrateur passe une commande en son nom', 'Commande {{ order_ref }} passée en votre nom sur {{ config("store_name") }}'),
    (@order_placed_by_sales_rep_message_id, 'it_IT', 'Messaggio inviato al cliente quando un amministratore effettua un ordine per suo conto', 'Ordine {{ order_ref }} effettuato per tuo conto su {{ config("store_name") }}'),
    (@order_placed_by_sales_rep_message_id, 'nl_NL', 'Bericht aan de klant wanneer een beheerder namens hem een bestelling plaatst', 'Bestelling {{ order_ref }} namens u geplaatst bij {{ config("store_name") }}'),
    (@order_placed_by_sales_rep_message_id, 'ru_RU', 'Сообщение клиенту, когда администратор оформляет заказ от его имени', 'Заказ {{ order_ref }} оформлен от вашего имени в {{ config("store_name") }}');

-- ---------------------------------------------------------------------
-- Unanswered return requests
--
-- A return request the merchant never answers expires by itself after this
-- many days, counted from its last change, and frees its quantity
-- (order-return:expire-unanswered). 0 leaves every request open, which is
-- what a shop did until now: it keeps doing so until the merchant sets a
-- delay. A new shop starts with 30 days.
-- ---------------------------------------------------------------------

INSERT IGNORE INTO `config` (`name`, `value`, `secured`, `hidden`, `created_at`, `updated_at`) VALUES
    ('order_return_unanswered_request_days', '0', 0, 0, NOW(), NOW());

SET @unanswered_request_days_config_id := (SELECT `id` FROM `config` WHERE `name` = 'order_return_unanswered_request_days');

INSERT IGNORE INTO `config_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`) VALUES
    (@unanswered_request_days_config_id, 'cs_CZ', NULL, NULL, NULL, NULL),
    (@unanswered_request_days_config_id, 'de_DE', 'Tage, die eine Rücksendeanfrage auf die Antwort des Händlers wartet, bevor sie von selbst abläuft, gezählt ab ihrer letzten Änderung (0 = nie)', NULL, NULL, NULL),
    (@unanswered_request_days_config_id, 'en_US', 'Days a return request waits for an answer of the merchant before it expires by itself, counted from its last change (0 = never)', NULL, NULL, NULL),
    (@unanswered_request_days_config_id, 'es_ES', 'Días que una solicitud de devolución espera la respuesta del comerciante antes de caducar por sí sola, contados desde su último cambio (0 = nunca)', NULL, NULL, NULL),
    (@unanswered_request_days_config_id, 'fr_FR', 'Jours pendant lesquels une demande de retour attend la réponse du marchand avant d''expirer d''elle-même, comptés depuis sa dernière modification (0 = jamais)', NULL, NULL, NULL),
    (@unanswered_request_days_config_id, 'it_IT', 'Giorni in cui una richiesta di reso attende la risposta del commerciante prima di scadere da sola, contati dalla sua ultima modifica (0 = mai)', NULL, NULL, NULL),
    (@unanswered_request_days_config_id, 'nl_NL', 'Dagen dat een retourverzoek op het antwoord van de handelaar wacht voordat het vanzelf verloopt, geteld vanaf de laatste wijziging (0 = nooit)', NULL, NULL, NULL),
    (@unanswered_request_days_config_id, 'ru_RU', 'Сколько дней запрос на возврат ждёт ответа продавца, прежде чем истечь сам, считая с последнего изменения (0 = никогда)', NULL, NULL, NULL);

-- ---------------------------------------------------------------------
-- Rights on the newsletter and states screens
--
-- Both screens ask for a resource no profile could be granted. Nothing is granted here: an
-- administrator hands out the rights. Replaying the script changes nothing.
-- ---------------------------------------------------------------------

INSERT IGNORE INTO `resource` (`code`, `created_at`, `updated_at`) VALUES
    ('admin.newsletter', NOW(), NOW());

SET @newsletter_resource_id := (SELECT `id` FROM `resource` WHERE `code` = 'admin.newsletter');

INSERT IGNORE INTO `resource_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`) VALUES
    (@newsletter_resource_id, 'cs_CZ', NULL, NULL, NULL, NULL),
    (@newsletter_resource_id, 'de_DE', 'Newsletter-Anmeldungen', NULL, NULL, NULL),
    (@newsletter_resource_id, 'en_US', 'Newsletter sign-ups', NULL, NULL, NULL),
    (@newsletter_resource_id, 'es_ES', 'Suscripciones al boletín', NULL, NULL, NULL),
    (@newsletter_resource_id, 'fr_FR', 'Inscriptions à la newsletter', NULL, NULL, NULL),
    (@newsletter_resource_id, 'it_IT', 'Iscrizioni alla newsletter', NULL, NULL, NULL),
    (@newsletter_resource_id, 'nl_NL', 'Nieuwsbriefinschrijvingen', NULL, NULL, NULL),
    (@newsletter_resource_id, 'ru_RU', 'Подписки на рассылку', NULL, NULL, NULL);

INSERT IGNORE INTO `resource` (`code`, `created_at`, `updated_at`) VALUES
    ('admin.configuration.state', NOW(), NOW());

SET @state_resource_id := (SELECT `id` FROM `resource` WHERE `code` = 'admin.configuration.state');

INSERT IGNORE INTO `resource_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`) VALUES
    (@state_resource_id, 'cs_CZ', NULL, NULL, NULL, NULL),
    (@state_resource_id, 'de_DE', 'Konfiguration der Bundesländer / Provinzen', NULL, NULL, NULL),
    (@state_resource_id, 'en_US', 'Configuration states', NULL, NULL, NULL),
    (@state_resource_id, 'es_ES', 'Configuración de estados y provincias', NULL, NULL, NULL),
    (@state_resource_id, 'fr_FR', 'Configuration des états / provinces', NULL, NULL, NULL),
    (@state_resource_id, 'it_IT', 'Configurazione di stati e province', NULL, NULL, NULL),
    (@state_resource_id, 'nl_NL', 'Configuratie van staten / provincies', NULL, NULL, NULL),
    (@state_resource_id, 'ru_RU', 'Настройка штатов и провинций', NULL, NULL, NULL);

-- ---------------------------------------------------------------------
-- Italian customer titles
--
-- Shipped empty: the title list of the checkout had one blank choice. Only an empty title is
-- filled, and one a shop wrote is left alone.
-- ---------------------------------------------------------------------

UPDATE `customer_title_i18n` SET `short` = 'Sig.', `long` = 'Signore' WHERE `id` = 1 AND `locale` = 'it_IT' AND `long` IS NULL AND `short` IS NULL;
UPDATE `customer_title_i18n` SET `short` = 'Sig.ra', `long` = 'Signora' WHERE `id` = 2 AND `locale` = 'it_IT' AND `long` IS NULL AND `short` IS NULL;
UPDATE `customer_title_i18n` SET `short` = 'Sig.na', `long` = 'Signorina' WHERE `id` = 3 AND `locale` = 'it_IT' AND `long` IS NULL AND `short` IS NULL;

-- ---------------------------------------------------------------------
-- Short form of the title "Miss"
--
-- Shipped as its translation key. A shop installed in a language without this title holds the
-- key in that language too. A wording a shop wrote is left alone.
-- ---------------------------------------------------------------------

UPDATE `customer_title_i18n` SET `short` = 'Miss' WHERE `short` = 'Miss_short';

-- ---------------------------------------------------------------------
-- What of an order line is back in stock already
--
-- `quantity_restocked` is what the returns received on a line put back, `quantity_released`
-- what a change of order status put back and has not taken again: the same units never go
-- back twice. `quantity_written_off` is what came back unfit for sale, which a change of status
-- does not put back either. The three are filled once, when `quantity_restocked` is created, so
-- replaying a finished script changes nothing: the first and the third from the returns
-- already received, as the shop restocks them (all, the resellable ones, none; a unit is known
-- to be unfit in the second case only), the second from the refunded and cancelled orders, those
-- without a return included, since the merchant may still open one. No stock is changed.
-- ---------------------------------------------------------------------

SET @add_quantity_restocked := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_product' AND `COLUMN_NAME` = 'quantity_restocked');
SET @statement := IF(@add_quantity_restocked, 'ALTER TABLE `order_product` ADD `quantity_restocked` DOUBLE DEFAULT 0 NOT NULL COMMENT ''returned units, count pending'' AFTER `quantity_decimals`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

-- The column says the count is pending until it is done, so a run cut in between counts on the replay.
SET @returns_backfill := (SELECT COUNT(*) = 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_product' AND `COLUMN_NAME` = 'quantity_restocked' AND `COLUMN_COMMENT` = 'returned units, count pending');

SET @add_quantity_released := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_product' AND `COLUMN_NAME` = 'quantity_released');
SET @statement := IF(@add_quantity_released, 'ALTER TABLE `order_product` ADD `quantity_released` DOUBLE DEFAULT 0 NOT NULL COMMENT ''how much of the line a change of order status put back in stock and has not taken again'' AFTER `quantity_restocked`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_quantity_written_off := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_product' AND `COLUMN_NAME` = 'quantity_written_off');
SET @statement := IF(@add_quantity_written_off, 'ALTER TABLE `order_product` ADD `quantity_written_off` DOUBLE DEFAULT 0 NOT NULL COMMENT ''how much of the line came back unfit for sale: it never goes back in stock'' AFTER `quantity_released`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @statement := IF(@returns_backfill, 'UPDATE `order_product` AS line INNER JOIN (SELECT return_line.`order_product_id`, SUM(return_line.`quantity_received`) AS `quantity` FROM `order_return_line` AS return_line INNER JOIN `order_return` AS returned ON returned.`id` = return_line.`order_return_id` INNER JOIN `order_return_status` AS return_status ON return_status.`id` = returned.`status_id` WHERE (return_line.`resellable` = 1 OR EXISTS (SELECT 1 FROM `config` WHERE `name` = ''order_return_restock_mode'' AND `value` = ''auto'')) AND return_line.`quantity_received` > 0 AND CASE WHEN return_status.`protected_status` = 1 OR COALESCE(return_status.`equivalent_code`, '''') = '''' THEN return_status.`code` ELSE return_status.`equivalent_code` END IN (''received'', ''settled'') AND NOT EXISTS (SELECT 1 FROM `config` WHERE `name` = ''order_return_restock_mode'' AND `value` = ''never'') GROUP BY return_line.`order_product_id`) AS back ON back.`order_product_id` = line.`id` SET line.`quantity_restocked` = LEAST(back.`quantity`, line.`quantity`) WHERE line.`line_type` <> ''bundle''', 'DO 0');
PREPARE returns_backfill_statement FROM @statement;
EXECUTE returns_backfill_statement;
DEALLOCATE PREPARE returns_backfill_statement;

SET @statement := IF(@returns_backfill, 'UPDATE `order_product` AS component INNER JOIN `order_product` AS pack ON pack.`id` = component.`parent` INNER JOIN (SELECT return_line.`order_product_id`, SUM(return_line.`quantity_received`) AS `quantity` FROM `order_return_line` AS return_line INNER JOIN `order_return` AS returned ON returned.`id` = return_line.`order_return_id` INNER JOIN `order_return_status` AS return_status ON return_status.`id` = returned.`status_id` WHERE (return_line.`resellable` = 1 OR EXISTS (SELECT 1 FROM `config` WHERE `name` = ''order_return_restock_mode'' AND `value` = ''auto'')) AND return_line.`quantity_received` > 0 AND CASE WHEN return_status.`protected_status` = 1 OR COALESCE(return_status.`equivalent_code`, '''') = '''' THEN return_status.`code` ELSE return_status.`equivalent_code` END IN (''received'', ''settled'') AND NOT EXISTS (SELECT 1 FROM `config` WHERE `name` = ''order_return_restock_mode'' AND `value` = ''never'') GROUP BY return_line.`order_product_id`) AS back ON back.`order_product_id` = pack.`id` SET component.`quantity_restocked` = LEAST(ROUND(component.`quantity` * back.`quantity` / pack.`quantity`, 6), component.`quantity`) WHERE component.`line_type` = ''bundle_component'' AND pack.`line_type` = ''bundle'' AND pack.`quantity` > 0', 'DO 0');
PREPARE returns_backfill_statement FROM @statement;
EXECUTE returns_backfill_statement;
DEALLOCATE PREPARE returns_backfill_statement;

SET @statement := IF(@returns_backfill, 'UPDATE `order_product` AS line INNER JOIN (SELECT return_line.`order_product_id`, SUM(return_line.`quantity_received`) AS `quantity` FROM `order_return_line` AS return_line INNER JOIN `order_return` AS returned ON returned.`id` = return_line.`order_return_id` INNER JOIN `order_return_status` AS return_status ON return_status.`id` = returned.`status_id` WHERE return_line.`resellable` = 0 AND return_line.`quantity_received` > 0 AND CASE WHEN return_status.`protected_status` = 1 OR COALESCE(return_status.`equivalent_code`, '''') = '''' THEN return_status.`code` ELSE return_status.`equivalent_code` END IN (''received'', ''settled'') AND NOT EXISTS (SELECT 1 FROM `config` WHERE `name` = ''order_return_restock_mode'' AND `value` IN (''auto'', ''never'')) GROUP BY return_line.`order_product_id`) AS back ON back.`order_product_id` = line.`id` SET line.`quantity_written_off` = LEAST(back.`quantity`, GREATEST(line.`quantity` - line.`quantity_restocked`, 0)) WHERE line.`line_type` <> ''bundle''', 'DO 0');
PREPARE returns_backfill_statement FROM @statement;
EXECUTE returns_backfill_statement;
DEALLOCATE PREPARE returns_backfill_statement;

SET @statement := IF(@returns_backfill, 'UPDATE `order_product` AS component INNER JOIN `order_product` AS pack ON pack.`id` = component.`parent` INNER JOIN (SELECT return_line.`order_product_id`, SUM(return_line.`quantity_received`) AS `quantity` FROM `order_return_line` AS return_line INNER JOIN `order_return` AS returned ON returned.`id` = return_line.`order_return_id` INNER JOIN `order_return_status` AS return_status ON return_status.`id` = returned.`status_id` WHERE return_line.`resellable` = 0 AND return_line.`quantity_received` > 0 AND CASE WHEN return_status.`protected_status` = 1 OR COALESCE(return_status.`equivalent_code`, '''') = '''' THEN return_status.`code` ELSE return_status.`equivalent_code` END IN (''received'', ''settled'') AND NOT EXISTS (SELECT 1 FROM `config` WHERE `name` = ''order_return_restock_mode'' AND `value` IN (''auto'', ''never'')) GROUP BY return_line.`order_product_id`) AS back ON back.`order_product_id` = pack.`id` SET component.`quantity_written_off` = LEAST(ROUND(component.`quantity` * back.`quantity` / pack.`quantity`, 6), GREATEST(component.`quantity` - component.`quantity_restocked`, 0)) WHERE component.`line_type` = ''bundle_component'' AND pack.`line_type` = ''bundle'' AND pack.`quantity` > 0', 'DO 0');
PREPARE returns_backfill_statement FROM @statement;
EXECUTE returns_backfill_statement;
DEALLOCATE PREPARE returns_backfill_statement;

SET @statement := IF(@returns_backfill, 'UPDATE `order_product` AS line INNER JOIN `order` AS placed ON placed.`id` = line.`order_id` INNER JOIN `order_status` AS status ON status.`id` = placed.`status_id` SET line.`quantity_released` = GREATEST(line.`quantity` - line.`quantity_restocked` - line.`quantity_written_off`, 0) WHERE line.`line_type` <> ''bundle'' AND CASE WHEN status.`protected_status` = 1 OR COALESCE(status.`equivalent_code`, '''') = '''' THEN status.`code` ELSE status.`equivalent_code` END IN (''canceled'', ''refunded'')', 'DO 0');
PREPARE returns_backfill_statement FROM @statement;
EXECUTE returns_backfill_statement;
DEALLOCATE PREPARE returns_backfill_statement;

SET @statement := IF(@returns_backfill, 'ALTER TABLE `order_product` MODIFY COLUMN `quantity_restocked` DOUBLE DEFAULT 0 NOT NULL COMMENT ''how much of the line the returns received on the order put back in stock''', 'DO 0');
PREPARE modify_column_statement FROM @statement;
EXECUTE modify_column_statement;
DEALLOCATE PREPARE modify_column_statement;

SET FOREIGN_KEY_CHECKS = 1;

-- ---------------------------------------------------------------------
-- Unpaid order follow-up
--
-- The steps an unpaid order goes through (reminders, then a cancellation if
-- the merchant wants one), applied by order:unpaid-followup, and the payment
-- modules left out of it. Both empty: no shop starts reminding or cancelling
-- by being updated. The reminder e-mail carries a body here for the themes
-- that have no template for it yet. Replaying the script changes nothing.
-- ---------------------------------------------------------------------

INSERT IGNORE INTO `config` (`name`, `value`, `secured`, `hidden`, `created_at`, `updated_at`) VALUES
    ('unpaid_order_followup_schedule', '', 0, 0, NOW(), NOW()),
    ('unpaid_order_followup_excluded_payment_modules', '', 0, 0, NOW(), NOW());

SET @unpaid_followup_schedule_config_id := (SELECT `id` FROM `config` WHERE `name` = 'unpaid_order_followup_schedule');
SET @unpaid_followup_excluded_config_id := (SELECT `id` FROM `config` WHERE `name` = 'unpaid_order_followup_excluded_payment_modules');

INSERT IGNORE INTO `config_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`) VALUES
    (@unpaid_followup_schedule_config_id, 'cs_CZ', NULL, NULL, NULL, NULL),
    (@unpaid_followup_schedule_config_id, 'de_DE', 'Nachverfolgung unbezahlter Bestellungen: ihre Schritte als JSON, in Stunden ab Anlage der Bestellung (leer = weder Erinnerung noch Stornierung)', NULL, NULL, NULL),
    (@unpaid_followup_schedule_config_id, 'en_US', 'Unpaid order follow-up: its steps as JSON, in hours from the creation of the order (empty = no reminder and no cancellation)', NULL, NULL, NULL),
    (@unpaid_followup_schedule_config_id, 'es_ES', 'Seguimiento de los pedidos impagados: sus pasos en JSON, en horas desde la creación del pedido (vacío = ni recordatorio ni cancelación)', NULL, NULL, NULL),
    (@unpaid_followup_schedule_config_id, 'fr_FR', 'Relance des commandes impayées : ses étapes en JSON, en heures depuis la création de la commande (vide = ni relance ni annulation)', NULL, NULL, NULL),
    (@unpaid_followup_schedule_config_id, 'it_IT', 'Sollecito degli ordini non pagati: i suoi passaggi in JSON, in ore dalla creazione dell''ordine (vuoto = né sollecito né annullamento)', NULL, NULL, NULL),
    (@unpaid_followup_schedule_config_id, 'nl_NL', 'Opvolging van onbetaalde bestellingen: de stappen als JSON, in uren vanaf het aanmaken van de bestelling (leeg = geen herinnering en geen annulering)', NULL, NULL, NULL),
    (@unpaid_followup_schedule_config_id, 'ru_RU', 'Напоминания о неоплаченных заказах: шаги в формате JSON, в часах с момента создания заказа (пусто = ни напоминаний, ни отмены)', NULL, NULL, NULL),
    (@unpaid_followup_excluded_config_id, 'cs_CZ', NULL, NULL, NULL, NULL),
    (@unpaid_followup_excluded_config_id, 'de_DE', 'Zahlungsmodule, deren unbezahlte Bestellungen nie nachverfolgt werden, als kommagetrennte Codes (Überweisung, Scheck)', NULL, NULL, NULL),
    (@unpaid_followup_excluded_config_id, 'en_US', 'Payment modules whose unpaid orders are never followed up, as codes separated by commas (bank transfer, cheque)', NULL, NULL, NULL),
    (@unpaid_followup_excluded_config_id, 'es_ES', 'Módulos de pago cuyos pedidos impagados nunca se reclaman, como códigos separados por comas (transferencia, cheque)', NULL, NULL, NULL),
    (@unpaid_followup_excluded_config_id, 'fr_FR', 'Modules de paiement dont les commandes impayées ne sont jamais relancées, codes séparés par des virgules (virement, chèque)', NULL, NULL, NULL),
    (@unpaid_followup_excluded_config_id, 'it_IT', 'Moduli di pagamento i cui ordini non pagati non vengono mai sollecitati, come codici separati da virgole (bonifico, assegno)', NULL, NULL, NULL),
    (@unpaid_followup_excluded_config_id, 'nl_NL', 'Betaalmodules waarvan onbetaalde bestellingen nooit worden opgevolgd, als codes gescheiden door komma''s (overschrijving, cheque)', NULL, NULL, NULL),
    (@unpaid_followup_excluded_config_id, 'ru_RU', 'Платёжные модули, по неоплаченным заказам которых напоминания не отправляются, коды через запятую (банковский перевод, чек)', NULL, NULL, NULL);

INSERT IGNORE INTO `message` (`name`, `secured`, `text_template_file_name`, `html_template_file_name`, `created_at`, `updated_at`) VALUES
    ('order_unpaid_reminder', NULL, 'order_unpaid_reminder.txt', 'order_unpaid_reminder.html', NOW(), NOW());

-- Read back by name rather than from LAST_INSERT_ID(): on a replay the insert
-- above is ignored and hands back no id at all.
SET @unpaid_reminder_message_id := (SELECT `id` FROM `message` WHERE `name` = 'order_unpaid_reminder');

INSERT IGNORE INTO `message_i18n` (`id`, `locale`, `title`, `subject`, `text_message`, `html_message`) VALUES
    (@unpaid_reminder_message_id, 'cs_CZ', NULL, 'Vaše objednávka {{ order_ref }} v {{ config("store_name") }} čeká na platbu', 'Hello,<br><br>Your order {{ order_ref }} on {{ config("store_name") }} has not been paid yet.<br><br>{% if payment_url %}Complete its payment: {{ payment_url|raw }}{% else %}You can complete its payment from your customer account.{% endif %}<br><br>If you have paid it in the meantime, please ignore this message.', '<p>Hello,</p><p>Your order <strong>{{ order_ref }}</strong> on {{ config("store_name") }} has not been paid yet.</p>{% if payment_url %}<p><a href="{{ payment_url }}">Complete its payment</a></p>{% else %}<p>You can complete its payment from your customer account.</p>{% endif %}<p>If you have paid it in the meantime, please ignore this message.</p>'),
    (@unpaid_reminder_message_id, 'de_DE', 'Erinnerung an den Kunden einer unbezahlten Bestellung', 'Ihre Bestellung {{ order_ref }} bei {{ config("store_name") }} wartet auf die Zahlung', 'Hello,<br><br>Your order {{ order_ref }} on {{ config("store_name") }} has not been paid yet.<br><br>{% if payment_url %}Complete its payment: {{ payment_url|raw }}{% else %}You can complete its payment from your customer account.{% endif %}<br><br>If you have paid it in the meantime, please ignore this message.', '<p>Hello,</p><p>Your order <strong>{{ order_ref }}</strong> on {{ config("store_name") }} has not been paid yet.</p>{% if payment_url %}<p><a href="{{ payment_url }}">Complete its payment</a></p>{% else %}<p>You can complete its payment from your customer account.</p>{% endif %}<p>If you have paid it in the meantime, please ignore this message.</p>'),
    (@unpaid_reminder_message_id, 'en_US', 'Reminder sent to the customer of an unpaid order', 'Your order {{ order_ref }} on {{ config("store_name") }} is waiting for its payment', 'Hello,<br><br>Your order {{ order_ref }} on {{ config("store_name") }} has not been paid yet.<br><br>{% if payment_url %}Complete its payment: {{ payment_url|raw }}{% else %}You can complete its payment from your customer account.{% endif %}<br><br>If you have paid it in the meantime, please ignore this message.', '<p>Hello,</p><p>Your order <strong>{{ order_ref }}</strong> on {{ config("store_name") }} has not been paid yet.</p>{% if payment_url %}<p><a href="{{ payment_url }}">Complete its payment</a></p>{% else %}<p>You can complete its payment from your customer account.</p>{% endif %}<p>If you have paid it in the meantime, please ignore this message.</p>'),
    (@unpaid_reminder_message_id, 'es_ES', 'Recordatorio enviado al cliente de un pedido impagado', 'Su pedido {{ order_ref }} en {{ config("store_name") }} está pendiente de pago', 'Hello,<br><br>Your order {{ order_ref }} on {{ config("store_name") }} has not been paid yet.<br><br>{% if payment_url %}Complete its payment: {{ payment_url|raw }}{% else %}You can complete its payment from your customer account.{% endif %}<br><br>If you have paid it in the meantime, please ignore this message.', '<p>Hello,</p><p>Your order <strong>{{ order_ref }}</strong> on {{ config("store_name") }} has not been paid yet.</p>{% if payment_url %}<p><a href="{{ payment_url }}">Complete its payment</a></p>{% else %}<p>You can complete its payment from your customer account.</p>{% endif %}<p>If you have paid it in the meantime, please ignore this message.</p>'),
    (@unpaid_reminder_message_id, 'fr_FR', 'Relance envoyée au client d''une commande impayée', 'Votre commande {{ order_ref }} sur {{ config("store_name") }} attend son paiement', 'Bonjour,<br><br>Votre commande {{ order_ref }} sur {{ config("store_name") }} n''est pas encore payée.<br><br>{% if payment_url %}Finaliser son paiement : {{ payment_url|raw }}{% else %}Vous pouvez finaliser son paiement depuis votre compte client.{% endif %}<br><br>Si vous l''avez payée entre-temps, ne tenez pas compte de ce message.', '<p>Bonjour,</p><p>Votre commande <strong>{{ order_ref }}</strong> sur {{ config("store_name") }} n''est pas encore payée.</p>{% if payment_url %}<p><a href="{{ payment_url }}">Finaliser son paiement</a></p>{% else %}<p>Vous pouvez finaliser son paiement depuis votre compte client.</p>{% endif %}<p>Si vous l''avez payée entre-temps, ne tenez pas compte de ce message.</p>'),
    (@unpaid_reminder_message_id, 'it_IT', 'Sollecito inviato al cliente di un ordine non pagato', 'Il suo ordine {{ order_ref }} su {{ config("store_name") }} è in attesa di pagamento', 'Hello,<br><br>Your order {{ order_ref }} on {{ config("store_name") }} has not been paid yet.<br><br>{% if payment_url %}Complete its payment: {{ payment_url|raw }}{% else %}You can complete its payment from your customer account.{% endif %}<br><br>If you have paid it in the meantime, please ignore this message.', '<p>Hello,</p><p>Your order <strong>{{ order_ref }}</strong> on {{ config("store_name") }} has not been paid yet.</p>{% if payment_url %}<p><a href="{{ payment_url }}">Complete its payment</a></p>{% else %}<p>You can complete its payment from your customer account.</p>{% endif %}<p>If you have paid it in the meantime, please ignore this message.</p>'),
    (@unpaid_reminder_message_id, 'nl_NL', 'Herinnering aan de klant van een onbetaalde bestelling', 'Uw bestelling {{ order_ref }} bij {{ config("store_name") }} wacht op betaling', 'Hello,<br><br>Your order {{ order_ref }} on {{ config("store_name") }} has not been paid yet.<br><br>{% if payment_url %}Complete its payment: {{ payment_url|raw }}{% else %}You can complete its payment from your customer account.{% endif %}<br><br>If you have paid it in the meantime, please ignore this message.', '<p>Hello,</p><p>Your order <strong>{{ order_ref }}</strong> on {{ config("store_name") }} has not been paid yet.</p>{% if payment_url %}<p><a href="{{ payment_url }}">Complete its payment</a></p>{% else %}<p>You can complete its payment from your customer account.</p>{% endif %}<p>If you have paid it in the meantime, please ignore this message.</p>'),
    (@unpaid_reminder_message_id, 'ru_RU', 'Напоминание покупателю о неоплаченном заказе', 'Ваш заказ {{ order_ref }} в {{ config("store_name") }} ожидает оплаты', 'Hello,<br><br>Your order {{ order_ref }} on {{ config("store_name") }} has not been paid yet.<br><br>{% if payment_url %}Complete its payment: {{ payment_url|raw }}{% else %}You can complete its payment from your customer account.{% endif %}<br><br>If you have paid it in the meantime, please ignore this message.', '<p>Hello,</p><p>Your order <strong>{{ order_ref }}</strong> on {{ config("store_name") }} has not been paid yet.</p>{% if payment_url %}<p><a href="{{ payment_url }}">Complete its payment</a></p>{% else %}<p>You can complete its payment from your customer account.</p>{% endif %}<p>If you have paid it in the meantime, please ignore this message.</p>');

-- ---------------------------------------------------------------------
-- Minimum length of a customer password
-- ---------------------------------------------------------------------
-- `password.length` is the minimum number of characters of a password chosen by or for a
-- customer. INSERT IGNORE leaves a value a shop already wrote. Replaying the script
-- changes nothing.
-- ---------------------------------------------------------------------

INSERT IGNORE INTO `config` (`name`, `value`, `secured`, `hidden`, `created_at`, `updated_at`) VALUES
    ('password.length', '12', 0, 0, NOW(), NOW());

INSERT IGNORE INTO `config_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`)
SELECT `config`.`id`, 'en_US', 'Minimum number of characters of a customer password', NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'password.length'
UNION ALL
SELECT `config`.`id`, 'fr_FR', 'Nombre minimal de caractères d''un mot de passe client', NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'password.length'
UNION ALL
SELECT `config`.`id`, 'cs_CZ', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'password.length'
UNION ALL
SELECT `config`.`id`, 'de_DE', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'password.length'
UNION ALL
SELECT `config`.`id`, 'es_ES', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'password.length'
UNION ALL
SELECT `config`.`id`, 'it_IT', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'password.length'
UNION ALL
SELECT `config`.`id`, 'nl_NL', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'password.length'
UNION ALL
SELECT `config`.`id`, 'ru_RU', NULL, NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'password.length';

-- ---------------------------------------------------------------------
-- Discounts untaxed in proportion of what each rate weighs
-- ---------------------------------------------------------------------
-- The tax taken off with the discount of an order followed the plain average of the rates of
-- its lines: an order of 100 at 20% and 10 at 5.5%, wholly offered, kept 5.79 of tax. It now
-- follows what the lines come to with and without taxes. The orders already placed keep the
-- tax of their invoice: the highest order id is stored in last_unweighted_discount_tax_order_id.
-- INSERT IGNORE keeps the first value when the script is run again, so the pivot never moves
-- past the orders placed since. A new shop has no such variable, and nothing to protect.
-- ---------------------------------------------------------------------

INSERT IGNORE INTO `config` (`name`, `value`, `secured`, `hidden`, `created_at`, `updated_at`)
SELECT 'last_unweighted_discount_tax_order_id', COALESCE(MAX(`id`), 0), 1, 1, NOW(), NOW() FROM `order`;

-- ---------------------------------------------------------------------
-- Promo prices of 0 left by a price written without one
-- ---------------------------------------------------------------------
-- A price sent to the API, imported or generated without a promo price stored 0, and the
-- article was sold at 0 once put on sale. The promo price of what is not on sale is now the
-- price, as for a new one. What is on sale is left alone: an operation at 100% off stores 0.
-- Replaying the script changes nothing.
-- ---------------------------------------------------------------------

UPDATE `product_price` AS `priced`
INNER JOIN `product_sale_elements` AS `sale_elements` ON `sale_elements`.`id` = `priced`.`product_sale_elements_id`
SET `priced`.`promo_price` = `priced`.`price`
WHERE COALESCE(`sale_elements`.`promo`, 0) = 0 AND COALESCE(`priced`.`promo_price`, 0) = 0 AND `priced`.`price` > 0;

UPDATE `sale_unit_product_price` AS `priced`
INNER JOIN `product_sale_elements` AS `sale_elements` ON `sale_elements`.`id` = `priced`.`product_sale_elements_id`
SET `priced`.`promo_price` = `priced`.`price`
WHERE COALESCE(`sale_elements`.`promo`, 0) = 0 AND `priced`.`promo_price` = 0 AND `priced`.`price` > 0;
