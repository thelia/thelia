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
FROM `config` WHERE `config`.`name` = 'customer_dormant_after_days';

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
SELECT 'company_admin', NULL, '["order.place","order.view_own","order.view_company","address.manage_shared","buyer.manage","company.edit"]', NOW(), NOW() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `company_role` WHERE `code` = 'company_admin' AND `company_id` IS NULL);

INSERT INTO `company_role` (`code`, `company_id`, `permissions`, `created_at`, `updated_at`)
SELECT 'buyer', NULL, '["order.place","order.view_own"]', NOW(), NOW() FROM DUAL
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
-- Quantity rules per customer: catalog limits, packaging, rules
--
-- A product and a combination (`product_sale_elements`) carry the smallest
-- quantity, the step, the largest quantity and the package of a cart line.
-- `product_sale_elements.min_quantity` and `quantity_step` become nullable:
-- empty, a combination takes the value of its product, then 1. The value 1 they
-- held as a default is emptied once, when the column is made nullable, so every
-- combination inherits from its product without changing behaviour (no product
-- has a value yet). `quantity_rule`, `quantity_rule_item` and
-- `quantity_rule_assignment` let a customer, a company or a customer group be
-- given other limits than the catalog's.
--
-- Replayable: each column is added or changed only when needed, each table is
-- created through PREPARE/EXECUTE only when missing, and the values emptied are
-- only those of the run that made the column nullable.
-- ---------------------------------------------------------------------

SET @pse_min_quantity_not_null := (SELECT COUNT(*) = 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'product_sale_elements' AND `COLUMN_NAME` = 'min_quantity' AND `IS_NULLABLE` = 'NO');

SET @statement := IF(@pse_min_quantity_not_null, 'ALTER TABLE `product_sale_elements` MODIFY `min_quantity` DECIMAL(16,6) NULL COMMENT \'the smallest quantity a cart line of this combination may hold; NULL takes the one of the product, then 1\'', 'DO 0');
PREPARE modify_column_statement FROM @statement;
EXECUTE modify_column_statement;
DEALLOCATE PREPARE modify_column_statement;

SET @statement := IF(@pse_min_quantity_not_null, 'UPDATE `product_sale_elements` SET `min_quantity` = NULL WHERE `min_quantity` = 1', 'DO 0');
PREPARE empty_value_statement FROM @statement;
EXECUTE empty_value_statement;
DEALLOCATE PREPARE empty_value_statement;

SET @pse_quantity_step_not_null := (SELECT COUNT(*) = 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'product_sale_elements' AND `COLUMN_NAME` = 'quantity_step' AND `IS_NULLABLE` = 'NO');

SET @statement := IF(@pse_quantity_step_not_null, 'ALTER TABLE `product_sale_elements` MODIFY `quantity_step` DECIMAL(16,6) NULL COMMENT \'the quantity of a cart line is a multiple of this step; NULL takes the one of the product, then 1\'', 'DO 0');
PREPARE modify_column_statement FROM @statement;
EXECUTE modify_column_statement;
DEALLOCATE PREPARE modify_column_statement;

SET @statement := IF(@pse_quantity_step_not_null, 'UPDATE `product_sale_elements` SET `quantity_step` = NULL WHERE `quantity_step` = 1', 'DO 0');
PREPARE empty_value_statement FROM @statement;
EXECUTE empty_value_statement;
DEALLOCATE PREPARE empty_value_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'product_sale_elements' AND `COLUMN_NAME` = 'max_quantity');
SET @statement := IF(@add_column, 'ALTER TABLE `product_sale_elements` ADD `max_quantity` DECIMAL(16,6) COMMENT \'the largest quantity a cart line of this combination may hold; NULL takes the one of the product, then no limit\' AFTER `unit_code`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'product_sale_elements' AND `COLUMN_NAME` = 'packaging_quantity');
SET @statement := IF(@add_column, 'ALTER TABLE `product_sale_elements` ADD `packaging_quantity` DECIMAL(16,6) COMMENT \'how many units sold one package holds (12 for a carton of twelve), for display and entry; NULL takes the one of the product, then no package\' AFTER `max_quantity`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'product_sale_elements' AND `COLUMN_NAME` = 'packaging_code');
SET @statement := IF(@add_column, 'ALTER TABLE `product_sale_elements` ADD `packaging_code` VARCHAR(16) COMMENT \'the kind of package (box, carton, pallet...); NULL takes the one of the product\' AFTER `packaging_quantity`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'product' AND `COLUMN_NAME` = 'min_quantity');
SET @statement := IF(@add_column, 'ALTER TABLE `product` ADD `min_quantity` DECIMAL(16,6) COMMENT \'default smallest quantity of a cart line, for the combinations of this product that leave theirs empty\' AFTER `price_display_mode`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'product' AND `COLUMN_NAME` = 'quantity_step');
SET @statement := IF(@add_column, 'ALTER TABLE `product` ADD `quantity_step` DECIMAL(16,6) COMMENT \'default quantity step of a cart line, for the combinations of this product that leave theirs empty\' AFTER `min_quantity`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'product' AND `COLUMN_NAME` = 'max_quantity');
SET @statement := IF(@add_column, 'ALTER TABLE `product` ADD `max_quantity` DECIMAL(16,6) COMMENT \'default largest quantity of a cart line, for the combinations of this product that leave theirs empty\' AFTER `quantity_step`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'product' AND `COLUMN_NAME` = 'packaging_quantity');
SET @statement := IF(@add_column, 'ALTER TABLE `product` ADD `packaging_quantity` DECIMAL(16,6) COMMENT \'default number of units one package holds, for the combinations of this product that leave theirs empty\' AFTER `max_quantity`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'product' AND `COLUMN_NAME` = 'packaging_code');
SET @statement := IF(@add_column, 'ALTER TABLE `product` ADD `packaging_code` VARCHAR(16) COMMENT \'default kind of package, for the combinations of this product that leave theirs empty\' AFTER `packaging_quantity`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'product_version' AND `COLUMN_NAME` = 'min_quantity');
SET @statement := IF(@add_column, 'ALTER TABLE `product_version` ADD `min_quantity` DECIMAL(16,6) COMMENT \'default smallest quantity of a cart line, for the combinations of this product that leave theirs empty\' AFTER `price_display_mode`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'product_version' AND `COLUMN_NAME` = 'quantity_step');
SET @statement := IF(@add_column, 'ALTER TABLE `product_version` ADD `quantity_step` DECIMAL(16,6) COMMENT \'default quantity step of a cart line, for the combinations of this product that leave theirs empty\' AFTER `min_quantity`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'product_version' AND `COLUMN_NAME` = 'max_quantity');
SET @statement := IF(@add_column, 'ALTER TABLE `product_version` ADD `max_quantity` DECIMAL(16,6) COMMENT \'default largest quantity of a cart line, for the combinations of this product that leave theirs empty\' AFTER `quantity_step`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'product_version' AND `COLUMN_NAME` = 'packaging_quantity');
SET @statement := IF(@add_column, 'ALTER TABLE `product_version` ADD `packaging_quantity` DECIMAL(16,6) COMMENT \'default number of units one package holds, for the combinations of this product that leave theirs empty\' AFTER `max_quantity`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'product_version' AND `COLUMN_NAME` = 'packaging_code');
SET @statement := IF(@add_column, 'ALTER TABLE `product_version` ADD `packaging_code` VARCHAR(16) COMMENT \'default kind of package, for the combinations of this product that leave theirs empty\' AFTER `packaging_quantity`', 'DO 0');
PREPARE add_column_statement FROM @statement;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'quantity_rule');
SET @statement := IF(@create_table, 'CREATE TABLE `quantity_rule`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `code` VARCHAR(64) NOT NULL COMMENT \'stable machine name a deployment references a quantity rule by, not meant as a label\',
    `priority` INTEGER DEFAULT 100 NOT NULL COMMENT \'the order in which the quantity rules are looked up for a customer, lowest first, a tie goes to the rule assigned to the customer, then to the company, then to the group, then to the oldest rule\',
    `active` TINYINT DEFAULT 1 NOT NULL COMMENT \'a rule turned off applies to nobody, and is kept with its lines and assignments\',
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `quantity_rule_code_unique` (`code`),
    INDEX `idx_quantity_rule_priority` (`priority`)
) ENGINE=InnoDB CHARACTER SET=\'utf8mb4\' COLLATE=\'utf8mb4_general_ci\' ROW_FORMAT=DYNAMIC', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'quantity_rule_i18n');
SET @statement := IF(@create_table, 'CREATE TABLE `quantity_rule_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT \'en_US\' NOT NULL,
    `title` VARCHAR(255),
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `quantity_rule_i18n_fk_9a3c71`
        FOREIGN KEY (`id`)
        REFERENCES `quantity_rule` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET=\'utf8mb4\' COLLATE=\'utf8mb4_general_ci\' ROW_FORMAT=DYNAMIC', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'quantity_rule_item');
SET @statement := IF(@create_table, 'CREATE TABLE `quantity_rule_item`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `quantity_rule_id` INTEGER NOT NULL,
    `product_id` INTEGER COMMENT \'the product the line targets; exactly one of product_id and product_sale_elements_id is set, a line on a combination wins over a line on its product in the same rule\',
    `product_sale_elements_id` INTEGER COMMENT \'the combination the line targets; exactly one of product_id and product_sale_elements_id is set, a line on a combination wins over a line on its product in the same rule\',
    `min_quantity` DECIMAL(16,6) COMMENT \'NULL keeps the value of the catalog\',
    `quantity_step` DECIMAL(16,6) COMMENT \'NULL keeps the value of the catalog\',
    `max_quantity` DECIMAL(16,6) COMMENT \'NULL keeps the value of the catalog\',
    `packaging_quantity` DECIMAL(16,6) COMMENT \'NULL keeps the value of the catalog\',
    `packaging_code` VARCHAR(16) COMMENT \'NULL keeps the value of the catalog\',
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `quantity_rule_item_product_unique` (`quantity_rule_id`, `product_id`),
    UNIQUE INDEX `quantity_rule_item_pse_unique` (`quantity_rule_id`, `product_sale_elements_id`),
    INDEX `idx_quantity_rule_item_product_id` (`product_id`),
    INDEX `idx_quantity_rule_item_product_sale_elements_id` (`product_sale_elements_id`),
    CONSTRAINT `fk_quantity_rule_item_quantity_rule_id`
        FOREIGN KEY (`quantity_rule_id`)
        REFERENCES `quantity_rule` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_quantity_rule_item_product_id`
        FOREIGN KEY (`product_id`)
        REFERENCES `product` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_quantity_rule_item_product_sale_elements_id`
        FOREIGN KEY (`product_sale_elements_id`)
        REFERENCES `product_sale_elements` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET=\'utf8mb4\' COLLATE=\'utf8mb4_general_ci\' ROW_FORMAT=DYNAMIC', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

SET @create_table := (SELECT COUNT(*) = 0 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'quantity_rule_assignment');
SET @statement := IF(@create_table, 'CREATE TABLE `quantity_rule_assignment`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `quantity_rule_id` INTEGER NOT NULL,
    `customer_group_id` INTEGER COMMENT \'the customer group the rule is assigned to; exactly one of customer_group_id, customer_id and company_id is set\',
    `customer_id` INTEGER COMMENT \'the customer the rule is assigned to; exactly one of customer_group_id, customer_id and company_id is set\',
    `company_id` INTEGER COMMENT \'the company the rule is assigned to; exactly one of customer_group_id, customer_id and company_id is set\',
    PRIMARY KEY (`id`),
    UNIQUE INDEX `quantity_rule_assignment_group_unique` (`quantity_rule_id`, `customer_group_id`),
    UNIQUE INDEX `quantity_rule_assignment_customer_unique` (`quantity_rule_id`, `customer_id`),
    UNIQUE INDEX `quantity_rule_assignment_company_unique` (`quantity_rule_id`, `company_id`),
    INDEX `idx_quantity_rule_assignment_customer_group_id` (`customer_group_id`),
    INDEX `idx_quantity_rule_assignment_customer_id` (`customer_id`),
    INDEX `idx_quantity_rule_assignment_company_id` (`company_id`),
    CONSTRAINT `fk_quantity_rule_assignment_quantity_rule_id`
        FOREIGN KEY (`quantity_rule_id`)
        REFERENCES `quantity_rule` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_quantity_rule_assignment_customer_group_id`
        FOREIGN KEY (`customer_group_id`)
        REFERENCES `customer_group` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_quantity_rule_assignment_customer_id`
        FOREIGN KEY (`customer_id`)
        REFERENCES `customer` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_quantity_rule_assignment_company_id`
        FOREIGN KEY (`company_id`)
        REFERENCES `company` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET=\'utf8mb4\' COLLATE=\'utf8mb4_general_ci\' ROW_FORMAT=DYNAMIC', 'DO 0');
PREPARE create_table_statement FROM @statement;
EXECUTE create_table_statement;
DEALLOCATE PREPARE create_table_statement;

-- ---------------------------------------------------------------------
-- Shop behaviour on a quantity the rules do not sell
-- ---------------------------------------------------------------------
-- `quantity_rule_mode` is refuse (the default) or round_up. INSERT IGNORE leaves a value
-- a shop already wrote. Replaying the script changes nothing.
-- ---------------------------------------------------------------------

INSERT IGNORE INTO `config` (`name`, `value`, `secured`, `hidden`, `created_at`, `updated_at`) VALUES
    ('quantity_rule_mode', 'refuse', 0, 0, NOW(), NOW());

INSERT IGNORE INTO `config_i18n` (`id`, `locale`, `title`, `chapo`, `description`, `postscriptum`)
SELECT `config`.`id`, 'en_US', 'What the shop does with a quantity the rules of a product do not sell: refuse (tell the buyer) or round_up (raise it to the next quantity sold and tell the buyer)', NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'quantity_rule_mode'
UNION ALL
SELECT `config`.`id`, 'fr_FR', 'Ce que fait la boutique d''une quantité que les règles d''un produit ne vendent pas : refuse (le signaler à l''acheteur) ou round_up (la porter à la quantité vendue suivante et le signaler)', NULL, NULL, NULL
FROM `config` WHERE `config`.`name` = 'quantity_rule_mode';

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
INNER JOIN `config_title_seed` ON `config_title_seed`.`name` = `config`.`name`;

UPDATE `config_i18n`
INNER JOIN `config` ON `config`.`id` = `config_i18n`.`id`
INNER JOIN `config_title_seed` ON `config_title_seed`.`name` = `config`.`name` AND `config_title_seed`.`locale` = `config_i18n`.`locale`
SET `config_i18n`.`title` = `config_title_seed`.`title`
WHERE `config_i18n`.`title` IS NULL OR `config_i18n`.`title` = '';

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

SET FOREIGN_KEY_CHECKS = 1;
