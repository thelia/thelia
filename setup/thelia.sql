
# This is a fix for InnoDB in MySQL >= 4.1.x
# It "suspends judgement" for fkey relationships until are tables are set.
SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------
-- category
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `category`;

CREATE TABLE `category`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `parent` INTEGER DEFAULT 0 NOT NULL,
    `visible` TINYINT NOT NULL,
    `position` INTEGER NOT NULL,
    `default_template_id` INTEGER,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    `version` INTEGER DEFAULT 0,
    `version_created_at` DATETIME,
    `version_created_by` VARCHAR(100),
    PRIMARY KEY (`id`),
    INDEX `idx_parent` (`parent`),
    INDEX `idx_parent_position` (`parent`, `position`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- product
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `product`;

CREATE TABLE `product`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `tax_rule_id` INTEGER,
    `ref` VARCHAR(255) NOT NULL,
    `visible` TINYINT DEFAULT 0 NOT NULL,
    `position` INTEGER DEFAULT 0 NOT NULL,
    `template_id` INTEGER,
    `brand_id` INTEGER,
    `virtual` TINYINT DEFAULT 0 NOT NULL,
    `guest_checkout_forbidden` TINYINT DEFAULT 0 NOT NULL COMMENT 'the product may only be bought from an account, so a cart holding it is refused the guest checkout',
    `shipping_surcharge` DECIMAL(16,6) DEFAULT 0 NOT NULL COMMENT 'fixed amount added to the carrier postage, untaxed, in the default currency',
    `shipping_surcharge_mode` TINYINT DEFAULT 0 NOT NULL COMMENT '0: the surcharge is charged once per cart line, 1: once per unit',
    `free_shipping` TINYINT DEFAULT 0 NOT NULL COMMENT 'the product is left out of the postage the carrier quotes',
    `is_bundle` TINYINT DEFAULT 0 NOT NULL COMMENT 'the product is a bundle: a sellable product made of the sale elements of other products',
    `bundle_price_mode` VARCHAR(16) DEFAULT 'fixed' NOT NULL COMMENT 'fixed: the price is the one of the bundle sale element, computed: the sum of the components less the discount',
    `bundle_discount` DECIMAL(16,6) DEFAULT 0 NOT NULL COMMENT 'discount of a computed bundle, in percent or in the currency amount (see bundle_discount_type)',
    `bundle_discount_type` VARCHAR(16) DEFAULT 'percent' NOT NULL COMMENT 'percent or amount',
    `price_display_mode` VARCHAR(16) COMMENT 'how the prices of the product show: visible, logged_in (identified customers only) or on_request (no price, a request button), NULL follows the shop setting price_display_mode',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    `version` INTEGER DEFAULT 0,
    `version_created_at` DATETIME,
    `version_created_by` VARCHAR(100),
    PRIMARY KEY (`id`),
    UNIQUE INDEX `ref_UNIQUE` (`ref`),
    INDEX `idx_product_tax_rule_id` (`tax_rule_id`),
    INDEX `fk_product_template_id` (`template_id`),
    INDEX `fk_product_brand1_idx` (`brand_id`),
    INDEX `idx_product_price_display_mode` (`price_display_mode`),
    CONSTRAINT `fk_product_tax_rule_id`
        FOREIGN KEY (`tax_rule_id`)
        REFERENCES `tax_rule` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT,
    CONSTRAINT `fk_product_template`
        FOREIGN KEY (`template_id`)
        REFERENCES `template` (`id`)
        ON DELETE SET NULL,
    CONSTRAINT `fk_product_brand`
        FOREIGN KEY (`brand_id`)
        REFERENCES `brand` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- product_category
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `product_category`;

CREATE TABLE `product_category`
(
    `product_id` INTEGER NOT NULL,
    `category_id` INTEGER NOT NULL,
    `default_category` TINYINT(1),
    `position` INTEGER NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`product_id`,`category_id`),
    INDEX `idx_product_has_category_category1` (`category_id`),
    INDEX `idx_product_has_category_product1` (`product_id`),
    INDEX `idx_product_has_category_default` (`default_category`),
    CONSTRAINT `fk_product_has_category_product1`
        FOREIGN KEY (`product_id`)
        REFERENCES `product` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_product_has_category_category1`
        FOREIGN KEY (`category_id`)
        REFERENCES `category` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- country
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `country`;

CREATE TABLE `country`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `visible` TINYINT DEFAULT 0 NOT NULL,
    `isocode` VARCHAR(4) NOT NULL,
    `isoalpha2` VARCHAR(2),
    `isoalpha3` VARCHAR(4),
    `has_states` TINYINT DEFAULT 0,
    `need_zip_code` TINYINT DEFAULT 0,
    `zip_code_format` VARCHAR(20),
    `by_default` TINYINT DEFAULT 0,
    `shop_country` TINYINT(1) DEFAULT 0 NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_country_by_default` (`by_default`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- tax
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `tax`;

CREATE TABLE `tax`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `type` VARCHAR(255) NOT NULL,
    `serialized_requirements` TEXT NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- tax_rule
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `tax_rule`;

CREATE TABLE `tax_rule`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `is_default` TINYINT(1) DEFAULT 0 NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- tax_rule_country
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `tax_rule_country`;

CREATE TABLE `tax_rule_country`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `tax_rule_id` INTEGER NOT NULL,
    `country_id` INTEGER NOT NULL,
    `state_id` INTEGER,
    `tax_id` INTEGER NOT NULL,
    `position` INTEGER NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_tax_rule_country_tax_id` (`tax_id`),
    INDEX `idx_tax_rule_country_tax_rule_id` (`tax_rule_id`),
    INDEX `idx_tax_rule_country_country_id` (`country_id`),
    INDEX `idx_tax_rule_country_tax_rule_id_country_id_position` (`tax_rule_id`, `country_id`, `position`),
    INDEX `idx_tax_rule_country_state_id` (`state_id`),
    CONSTRAINT `fk_tax_rule_country_tax_id`
        FOREIGN KEY (`tax_id`)
        REFERENCES `tax` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_tax_rule_country_tax_rule_id`
        FOREIGN KEY (`tax_rule_id`)
        REFERENCES `tax_rule` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_tax_rule_country_country_id`
        FOREIGN KEY (`country_id`)
        REFERENCES `country` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_tax_rule_country_state_id`
        FOREIGN KEY (`state_id`)
        REFERENCES `state` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- feature
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `feature`;

CREATE TABLE `feature`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `visible` INTEGER DEFAULT 0,
    `position` INTEGER,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- feature_av
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `feature_av`;

CREATE TABLE `feature_av`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `feature_id` INTEGER NOT NULL,
    `position` INTEGER NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_feature_av_feature_id` (`feature_id`),
    CONSTRAINT `fk_feature_av_feature_id`
        FOREIGN KEY (`feature_id`)
        REFERENCES `feature` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- feature_product
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `feature_product`;

CREATE TABLE `feature_product`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `product_id` INTEGER NOT NULL,
    `feature_id` INTEGER NOT NULL,
    `feature_av_id` INTEGER,
    `free_text_value` TEXT COMMENT 'deprecated',
    `is_free_text` TINYINT(1) NOT NULL DEFAULT '0',
    `position` INTEGER,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_feature_prod_product_id` (`product_id`),
    INDEX `idx_feature_prod_feature_id` (`feature_id`),
    INDEX `idx_feature_prod_feature_av_id` (`feature_av_id`),
    INDEX `idx_feature_product_product_id_feature_id_position` (`product_id`, `feature_id`, `position`),
    CONSTRAINT `fk_feature_prod_product_id`
        FOREIGN KEY (`product_id`)
        REFERENCES `product` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_feature_prod_feature_id`
        FOREIGN KEY (`feature_id`)
        REFERENCES `feature` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_feature_prod_feature_av_id`
        FOREIGN KEY (`feature_av_id`)
        REFERENCES `feature_av` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

DROP TRIGGER IF EXISTS `remove_free_text_feature_av`;

DELIMITER $$
CREATE TRIGGER `remove_free_text_feature_av` AFTER DELETE ON `feature_product`
 FOR EACH ROW IF OLD.`is_free_text` = 1 THEN
  DELETE FROM `feature_av` WHERE `id` = OLD.`feature_av_id`;
END IF
$$
DELIMITER ;

-- ---------------------------------------------------------------------
-- feature_template
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `feature_template`;

CREATE TABLE `feature_template`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `feature_id` INTEGER NOT NULL,
    `template_id` INTEGER NOT NULL,
    `position` INTEGER,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_feature_template_id` (`feature_id`),
    INDEX `fk_feature_template_idx` (`template_id`),
    INDEX `idx_feature_template_template_id_position` (`template_id`, `position`),
    CONSTRAINT `fk_feature_template_id`
        FOREIGN KEY (`feature_id`)
        REFERENCES `feature` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_feature_template`
        FOREIGN KEY (`template_id`)
        REFERENCES `template` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- attribute
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `attribute`;

CREATE TABLE `attribute`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `position` INTEGER,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- attribute_av
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `attribute_av`;

CREATE TABLE `attribute_av`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `attribute_id` INTEGER NOT NULL,
    `position` INTEGER NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_attribute_av_attribute_id` (`attribute_id`),
    CONSTRAINT `fk_attribute_av_attribute_id`
        FOREIGN KEY (`attribute_id`)
        REFERENCES `attribute` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- attribute_combination
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `attribute_combination`;

CREATE TABLE `attribute_combination`
(
    `attribute_id` INTEGER NOT NULL,
    `attribute_av_id` INTEGER NOT NULL,
    `product_sale_elements_id` INTEGER NOT NULL,
    `position` INTEGER,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`attribute_id`,`attribute_av_id`,`product_sale_elements_id`),
    INDEX `idx_attribute_combination_attribute_id` (`attribute_id`),
    INDEX `idx_attribute_combination_attribute_av_id` (`attribute_av_id`),
    INDEX `idx_attribute_combination_product_sale_elements_id` (`product_sale_elements_id`),
    CONSTRAINT `fk_attribute_combination_attribute_id`
        FOREIGN KEY (`attribute_id`)
        REFERENCES `attribute` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_attribute_combination_attribute_av_id`
        FOREIGN KEY (`attribute_av_id`)
        REFERENCES `attribute_av` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_attribute_combination_product_sale_elements_id`
        FOREIGN KEY (`product_sale_elements_id`)
        REFERENCES `product_sale_elements` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- product_sale_elements
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `product_sale_elements`;

CREATE TABLE `product_sale_elements`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `product_id` INTEGER NOT NULL,
    `ref` VARCHAR(255) NOT NULL,
    `quantity` DOUBLE NOT NULL,
    `position` INT NOT NULL DEFAULT 0,
    `visible` BOOLEAN NOT NULL DEFAULT TRUE,
    `promo` TINYINT DEFAULT 0,
    `newness` TINYINT DEFAULT 0,
    `weight` FLOAT DEFAULT 0,
    `is_default` TINYINT(1) DEFAULT 0,
    `ean_code` VARCHAR(255),
    `mpn` VARCHAR(255) COMMENT 'the manufacturer part number, as the merchant feeds ask for it beside the GTIN',
    `manufacturer_brand_id` INTEGER COMMENT 'the brand of the manufacturer when it is not the brand of the product',
    `out_of_stock_policy` TINYINT DEFAULT 0 NOT NULL COMMENT 'what happens at zero stock: 0 refuse the sale, 1 sell without limit, 2 sell up to preorder_limit units below zero',
    `preorder_limit` DOUBLE COMMENT 'units that can be sold below zero stock when out_of_stock_policy is 2',
    `restock_date` DATE COMMENT 'date the stock is expected again, shown on preorders',
    `low_stock_threshold` DOUBLE COMMENT 'stock level at or under which the shop owner is alerted; null: the shop-wide threshold',
    `entered_restock_date` DATE COMMENT 'restock date the merchant entered; restock_date shows it again once no sent supplier order expects the combination',
    `min_quantity` DECIMAL(16,6) DEFAULT 1 NOT NULL COMMENT 'the smallest quantity a cart line of this combination may hold',
    `quantity_step` DECIMAL(16,6) DEFAULT 1 NOT NULL COMMENT 'the quantity of a cart line is a multiple of this step',
    `quantity_decimals` TINYINT DEFAULT 0 NOT NULL COMMENT 'how many decimals a quantity may carry: 0 sells by the piece, more sells by measure',
    `unit_quantity` DECIMAL(16,6) COMMENT 'what one unit sold contains, in unit_code (0.75 for a 75 cl bottle), NULL when no reference price is shown',
    `reference_unit_quantity` DECIMAL(16,6) COMMENT 'the quantity the reference price is given for, in unit_code (1 for a price per litre)',
    `purchase_price` DECIMAL(16,6) COMMENT 'the unit cost of the combination, in the currency of the shop accounts; NULL: not entered (0 is a real cost). Never shown on the front',
    `unit_code` VARCHAR(16) COMMENT 'the normalized code of the unit of measure (kg, l, m...), NULL when the combination has none',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_product_sale_element_product_id` (`product_id`),
    INDEX `ref` (`ref`),
    INDEX `idx_product_elements_product_id_promo_is_default` (`product_id`, `promo`, `is_default`),
    INDEX `idx_product_sale_elements_ean_code` (`ean_code`),
    INDEX `idx_product_sale_elements_mpn` (`mpn`),
    INDEX `idx_product_sale_elements_manufacturer_brand_id` (`manufacturer_brand_id`),
    CONSTRAINT `fk_product_sale_element_product_id`
        FOREIGN KEY (`product_id`)
        REFERENCES `product` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_product_sale_elements_manufacturer_brand_id`
        FOREIGN KEY (`manufacturer_brand_id`)
        REFERENCES `brand` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- attribute_template
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `attribute_template`;

CREATE TABLE `attribute_template`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `attribute_id` INTEGER NOT NULL,
    `template_id` INTEGER NOT NULL,
    `position` INTEGER,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_attribute_template_id` (`attribute_id`),
    INDEX `fk_attribute_template_idx` (`template_id`),
    CONSTRAINT `fk_attribute_template_id`
        FOREIGN KEY (`attribute_id`)
        REFERENCES `attribute` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_attribute_template`
        FOREIGN KEY (`template_id`)
        REFERENCES `template` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- config
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `config`;

CREATE TABLE `config`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(255) NOT NULL,
    `value` TEXT NULL,
    `secured` TINYINT DEFAULT 1 NOT NULL,
    `hidden` TINYINT DEFAULT 1 NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `name_UNIQUE` (`name`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- customer
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `customer`;

CREATE TABLE `customer`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `title_id` INTEGER,
    `lang_id` INTEGER,
    `ref` VARCHAR(50),
    `firstname` VARCHAR(255) NOT NULL,
    `lastname` VARCHAR(255) NOT NULL,
    `email` VARCHAR(255),
    `password` VARCHAR(255),
    `algo` VARCHAR(128),
    `reseller` TINYINT,
    `sponsor` VARCHAR(50),
    `discount` DECIMAL(16,6) DEFAULT 0.000000,
    `remember_me_token` VARCHAR(255),
    `remember_me_serial` VARCHAR(255),
    `enable` TINYINT DEFAULT 0,
    `confirmation_token` VARCHAR(255),
    `confirmation_token_expires_at` DATETIME NULL,
    `anonymized_at` DATETIME COMMENT 'when the identifying data of the account was erased, NULL as long as the account carries an identity',
    `is_guest` TINYINT DEFAULT 0 NOT NULL COMMENT 'the customer ordered without creating an account and carries no password, until the account is completed',
    `customer_group_id` INTEGER NOT NULL COMMENT 'the customer group the account belongs to, the default group until an administrator moves it',
    `credit_blocked` TINYINT DEFAULT 0 NOT NULL COMMENT '1 when the shop refuses the customer the payment on account, whatever their available credit',
    `credit_override_until` DATETIME COMMENT 'a one-off overrun of the credit limit is granted until this moment, NULL when none; past it the grant ends by itself',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    `version` INTEGER DEFAULT 0,
    `version_created_at` DATETIME,
    `version_created_by` VARCHAR(100),
    PRIMARY KEY (`id`),
    UNIQUE INDEX `ref_UNIQUE` (`ref`),
    INDEX `idx_customer_customer_title_id` (`title_id`),
    INDEX `idx_customer_lang_id` (`lang_id`),
    INDEX `idx_email` (`email`),
    INDEX `idx_customer_anonymized_at` (`anonymized_at`),
    INDEX `idx_customer_customer_group_id` (`customer_group_id`),
    CONSTRAINT `fk_customer_customer_title_id`
        FOREIGN KEY (`title_id`)
        REFERENCES `customer_title` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT,
    CONSTRAINT `fk_customer_lang_id`
        FOREIGN KEY (`lang_id`)
        REFERENCES `lang` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_customer_customer_group_id`
        FOREIGN KEY (`customer_group_id`)
        REFERENCES `customer_group` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- address
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `address`;

CREATE TABLE `address`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `label` VARCHAR(255),
    `customer_id` INTEGER NOT NULL,
    `title_id` INTEGER NOT NULL,
    `company` VARCHAR(255),
    `siret` VARCHAR(20),
    `vat_number` VARCHAR(20),
    `vat_verified_at` DATETIME COMMENT 'when a verification service last confirmed the VAT number, NULL as long as none has, which is what keeps an unverified address taxed',
    `vat_verified_name` VARCHAR(255) COMMENT 'the business name the verification service returned for the VAT number, when it discloses one',
    `firstname` VARCHAR(255) NOT NULL,
    `lastname` VARCHAR(255) NOT NULL,
    `address1` VARCHAR(255) NOT NULL,
    `address2` VARCHAR(255) NOT NULL,
    `address3` VARCHAR(255) NOT NULL,
    `zipcode` VARCHAR(10) NOT NULL,
    `city` VARCHAR(255) NOT NULL,
    `country_id` INTEGER NOT NULL,
    `state_id` INTEGER,
    `phone` VARCHAR(20),
    `cellphone` VARCHAR(20),
    `is_default` TINYINT DEFAULT 0,
    `company_id` INTEGER COMMENT 'the company the address is shared with, NULL for an address of the customer alone; customer_id stays the account that created it',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_address_customer_id` (`customer_id`),
    INDEX `idx_address_customer_title_id` (`title_id`),
    INDEX `idx_address_country_id` (`country_id`),
    INDEX `idx_address_company_id` (`company_id`),
    INDEX `fk_address_state_id_idx` (`state_id`),
    CONSTRAINT `fk_address_customer_id`
        FOREIGN KEY (`customer_id`)
        REFERENCES `customer` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_address_customer_title_id`
        FOREIGN KEY (`title_id`)
        REFERENCES `customer_title` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT,
    CONSTRAINT `fk_address_country_id`
        FOREIGN KEY (`country_id`)
        REFERENCES `country` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT,
    CONSTRAINT `fk_address_state_id`
        FOREIGN KEY (`state_id`)
        REFERENCES `state` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT,
    CONSTRAINT `fk_address_company_id`
        FOREIGN KEY (`company_id`)
        REFERENCES `company` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- customer_title
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `customer_title`;

CREATE TABLE `customer_title`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `by_default` INTEGER DEFAULT 0 NOT NULL,
    `position` VARCHAR(45) NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- customer_group
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `customer_group`;

CREATE TABLE `customer_group`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `code` VARCHAR(64) NOT NULL COMMENT 'stable machine name a deployment references a customer group by; read by the front through the customer group API, not meant as a label',
    `position` INTEGER DEFAULT 0 NOT NULL,
    `is_default` TINYINT DEFAULT 0 NOT NULL COMMENT 'the group a new account and a visitor belong to; exactly one',
    `discount` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL COMMENT 'the discount rate of the group, as a percentage, applied before the discount of the customer',
    `display_taxed_price` TINYINT DEFAULT 1 NOT NULL COMMENT 'whether the prices are shown with taxes (1) or without taxes (0) to the members of the group',
    `restricts_categories` TINYINT DEFAULT 0 NOT NULL COMMENT '1 when the group may browse only the categories it lists (customer_group_category), an empty list included; 0 opens the whole catalog; set by the writer of the list alone, never by the deletion of a listed category',
    `restricts_payment_modules` TINYINT DEFAULT 0 NOT NULL COMMENT '1 when the group may pay only with the modules it lists (customer_group_payment_module), an empty list included; 0 opens every module; set by the writer of the list alone, never by the deletion of a listed module',
    `registration_token` VARCHAR(64) COMMENT 'secret token of the registration link of the group: a visitor who registers through it joins the group; NULL when the link is closed; never read by the front, never written by a client',
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `customer_group_code_unique` (`code`),
    UNIQUE INDEX `customer_group_registration_token_unique` (`registration_token`),
    INDEX `idx_customer_group_is_default` (`is_default`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- customer_group_product_price
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `customer_group_product_price`;

CREATE TABLE `customer_group_product_price`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `customer_group_id` INTEGER NOT NULL,
    `product_sale_elements_id` INTEGER NOT NULL,
    `currency_id` INTEGER NOT NULL,
    `price` DECIMAL(16,6) COMMENT 'the price without taxes the group pays, NULL when the group has no price of its own',
    `promo_price` DECIMAL(16,6) COMMENT 'the promotional price without taxes the group pays, NULL when the group has no promotional price of its own',
    `from_default_currency` TINYINT DEFAULT 0 NOT NULL,
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `customer_group_product_price_unique` (`customer_group_id`, `product_sale_elements_id`, `currency_id`),
    INDEX `idx_customer_group_product_price_product_sale_elements_id` (`product_sale_elements_id`),
    INDEX `idx_customer_group_product_price_currency_id` (`currency_id`),
    CONSTRAINT `fk_customer_group_product_price_customer_group_id`
        FOREIGN KEY (`customer_group_id`)
        REFERENCES `customer_group` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_customer_group_product_price_product_sale_elements_id`
        FOREIGN KEY (`product_sale_elements_id`)
        REFERENCES `product_sale_elements` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_customer_group_product_price_currency_id`
        FOREIGN KEY (`currency_id`)
        REFERENCES `currency` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- customer_group_payment_module
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `customer_group_payment_module`;

CREATE TABLE `customer_group_payment_module`
(
    `customer_group_id` INTEGER NOT NULL COMMENT 'a payment module the customer group may pay with, read only when customer_group.restricts_payment_modules is 1: then the modules listed are the only ones, and none when the list is empty',
    `module_id` INTEGER NOT NULL,
    PRIMARY KEY (`customer_group_id`,`module_id`),
    INDEX `idx_customer_group_payment_module_module_id` (`module_id`),
    CONSTRAINT `fk_customer_group_payment_module_customer_group_id`
        FOREIGN KEY (`customer_group_id`)
        REFERENCES `customer_group` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_customer_group_payment_module_module_id`
        FOREIGN KEY (`module_id`)
        REFERENCES `module` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- customer_group_category
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `customer_group_category`;

CREATE TABLE `customer_group_category`
(
    `customer_group_id` INTEGER NOT NULL COMMENT 'a category the customer group may browse, read only when customer_group.restricts_categories is 1: then the categories listed are the only ones open, and none when the list is empty',
    `category_id` INTEGER NOT NULL,
    PRIMARY KEY (`customer_group_id`,`category_id`),
    INDEX `idx_customer_group_category_category_id` (`category_id`),
    CONSTRAINT `fk_customer_group_category_customer_group_id`
        FOREIGN KEY (`customer_group_id`)
        REFERENCES `customer_group` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_customer_group_category_category_id`
        FOREIGN KEY (`category_id`)
        REFERENCES `category` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- company
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `company`;

CREATE TABLE `company`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(255) NOT NULL,
    `siret` VARCHAR(20) COMMENT 'copied onto the billing address of the company each time the company is saved',
    `vat_number` VARCHAR(20) COMMENT 'copied onto the billing address of the company each time the company is saved',
    `parent_id` INTEGER COMMENT 'the company this one belongs to; a plain column with no foreign key, read by nothing yet',
    `active` TINYINT DEFAULT 1 NOT NULL COMMENT 'a suspended company (0) keeps its buyers and its history but places no order',
    `notification_email` VARCHAR(255) COMMENT 'receives a copy of every e-mail about an order of the company',
    `internal_note` TEXT COMMENT 'a note for the shop administrators, never shown to the company',
    `billing_address_id` INTEGER COMMENT 'the address invoices of the company are made out to, NULL when none is chosen',
    `approval_threshold` DECIMAL(16,6) COMMENT 'an order of a buyer of the company above this amount, taxes and delivery included, in the default currency, waits for an approver; NULL for no threshold',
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
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- company_role
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `company_role`;

CREATE TABLE `company_role`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `code` VARCHAR(100) NOT NULL COMMENT 'stable machine name of the role, which the code of the company looks it up by',
    `company_id` INTEGER COMMENT 'the company the role belongs to, NULL for a role every company may give',
    `permissions` TEXT NOT NULL COMMENT 'JSON list of the permissions the role grants, each a string',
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
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- company_customer
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `company_customer`;

CREATE TABLE `company_customer`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `company_id` INTEGER NOT NULL,
    `customer_id` INTEGER NOT NULL COMMENT 'the buyer; an account belongs to one company at most',
    `company_role_id` INTEGER NOT NULL,
    `order_limit` DECIMAL(16,6) COMMENT 'the most the buyer may spend on one order, taxes and delivery included, in the default currency; NULL for no limit',
    `period_limit` DECIMAL(16,6) COMMENT 'the most the buyer may spend over one period, taxes and delivery included, in the default currency; NULL for no limit',
    `period` VARCHAR(10) COMMENT 'the period period_limit counts over: week, month or year',
    `approval_always` TINYINT DEFAULT 0 NOT NULL COMMENT '1 when every order of the buyer waits for an approver of the company',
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
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- company_invitation_use
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `company_invitation_use`;

CREATE TABLE `company_invitation_use`
(
    `fingerprint` CHAR(64) NOT NULL COMMENT 'SHA-256 of the invitation token, in hexadecimal; the key makes an invitation usable once, whatever became of the buyer it took in',
    `company_id` INTEGER NOT NULL,
    `customer_id` INTEGER COMMENT 'the account the invitation took in; NULL once that account is deleted',
    `addressee` CHAR(64) NOT NULL COMMENT 'SHA-256 of the address the invitation was sent to, lowercased, in hexadecimal: the earlier join of an address is found whatever address its account holds now',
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
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- company_departure
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `company_departure`;

CREATE TABLE `company_departure`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `company_id` INTEGER NOT NULL,
    `addressee` CHAR(64) NOT NULL COMMENT 'SHA-256 of the address the account held when it left, lowercased, in hexadecimal: an invitation sent to that address before is spent',
    `left_at` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    INDEX `idx_company_departure_company_id_addressee` (`company_id`, `addressee`),
    CONSTRAINT `fk_company_departure_company_id`
        FOREIGN KEY (`company_id`)
        REFERENCES `company` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- quote
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `quote`;

CREATE TABLE `quote`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `ref` VARCHAR(45) NOT NULL COMMENT 'the reference shown to the buyer and the shop, allocated when the quote is created',
    `customer_id` INTEGER NOT NULL COMMENT 'the account the quote was requested by, or created for',
    `company_id` INTEGER COMMENT 'the company the quote was requested for, NULL for a customer alone; kept when the company is deleted',
    `state` VARCHAR(16) NOT NULL COMMENT 'draft, requested, quoted, countered, accepted, rejected, expired or ordered',
    `current_revision` INTEGER DEFAULT 1 NOT NULL COMMENT 'the number of the revision the quote stands at',
    `currency_id` INTEGER NOT NULL,
    `locale` VARCHAR(5) COMMENT 'the language of the buyer, frozen when the quote is sent',
    `buyer_comment` TEXT COMMENT 'what the buyer wrote when they asked for the quote',
    `needed_by` DATE COMMENT 'the day the buyer needs the goods by',
    `valid_until` DATE COMMENT 'the last day the quote can be accepted',
    `sent_at` DATETIME COMMENT 'when the quote was last sent to the buyer',
    `reminded_at` DATETIME COMMENT 'when the shop last reminded the buyer of the quote',
    `coupon_dropped` TINYINT DEFAULT 0 NOT NULL COMMENT 'the coupon of the cart the quote was requested from was dropped: 1 once the buyer was told',
    `invoice_address_id` INTEGER,
    `delivery_address_id` INTEGER,
    `delivery_module_id` INTEGER COMMENT 'the carrier the shop picked with the postage it negotiated',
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
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- quote_revision
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `quote_revision`;

CREATE TABLE `quote_revision`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `quote_id` INTEGER NOT NULL,
    `number` INTEGER NOT NULL COMMENT '1 is the request of the buyer, each sending of the shop adds one',
    `author` VARCHAR(16) NOT NULL COMMENT 'customer or admin: who wrote the revision',
    `admin_id` INTEGER COMMENT 'the administrator who wrote the revision, NULL when the buyer did or once the administrator is deleted',
    `state` VARCHAR(16) NOT NULL COMMENT 'draft while it can be changed, sent once it is final',
    `merchant_note` TEXT COMMENT 'what the shop wrote to the buyer with the revision',
    `discount` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL COMMENT 'the discount on the whole revision, taxes included',
    `postage` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL COMMENT 'the postage of the revision, taxes excluded',
    `total_untaxed` DECIMAL(16,6) COMMENT 'the total without taxes, frozen when the revision is sent',
    `total_taxed` DECIMAL(16,6) COMMENT 'the total with taxes, frozen when the revision is sent',
    `items_untaxed` DECIMAL(16,6) COMMENT 'the total of the lines without taxes, frozen when the revision is sent',
    `items_tax` DECIMAL(16,6) COMMENT 'the taxes on the lines, frozen when the revision is sent',
    `postage_tax` DECIMAL(16,6) COMMENT 'the taxes on the postage, frozen when the revision is sent',
    `reverse_charge` TINYINT COMMENT '1 when the buyer owes the VAT himself (reverse charge), frozen when the revision is sent',
    `valid_until` DATE COMMENT 'the last day the revision can be accepted: chosen by the shop on a draft, kept as it was when the revision is sent',
    `delivery_module_id` INTEGER COMMENT 'the carrier the revision proposes with its postage',
    `sent_at` DATETIME COMMENT 'when the revision was sent',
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
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- quote_revision_address
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `quote_revision_address`;

CREATE TABLE `quote_revision_address`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `quote_revision_id` INTEGER NOT NULL,
    `kind` VARCHAR(16) NOT NULL COMMENT 'invoice or delivery',
    `firstname` VARCHAR(255),
    `lastname` VARCHAR(255),
    `company` VARCHAR(255),
    `address1` VARCHAR(255),
    `address2` VARCHAR(255),
    `address3` VARCHAR(255),
    `zipcode` VARCHAR(10),
    `city` VARCHAR(255),
    `country_id` INTEGER COMMENT 'kept when the country is deleted: the title below stays',
    `country_title` VARCHAR(255) COMMENT 'the name of the country in the language of the quote when the revision was sent',
    `vat_number` VARCHAR(20) COMMENT 'the VAT number of the address when the revision was sent',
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
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- quote_item
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `quote_item`;

CREATE TABLE `quote_item`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `quote_revision_id` INTEGER NOT NULL,
    `position` INTEGER NOT NULL,
    `product_id` INTEGER COMMENT 'kept when the product is deleted: the line stays readable through its labels',
    `product_sale_elements_id` INTEGER,
    `product_ref` VARCHAR(255) NOT NULL,
    `product_sale_elements_ref` VARCHAR(255) NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `quantity` DOUBLE NOT NULL,
    `catalog_price` DECIMAL(16,6) NOT NULL COMMENT 'the catalogue price of one unit without taxes when the line was written',
    `price` DECIMAL(16,6) NOT NULL COMMENT 'the price of one unit without taxes the line proposes',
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
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- quote_item_request
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `quote_item_request`;

CREATE TABLE `quote_item_request`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `quote_item_id` INTEGER NOT NULL,
    `quantity` DOUBLE COMMENT 'the quantity the buyer asks for, NULL when they leave it as it is',
    `price` DECIMAL(16,6) COMMENT 'the price of one unit without taxes the buyer asks for, NULL when they leave it as it is',
    `created_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `uk_quote_item_request_quote_item_id` (`quote_item_id`),
    CONSTRAINT `fk_quote_item_request_quote_item_id`
        FOREIGN KEY (`quote_item_id`)
        REFERENCES `quote_item` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- order_approval_request
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `order_approval_request`;

CREATE TABLE `order_approval_request`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `company_id` INTEGER NOT NULL COMMENT 'the company the order is asked for',
    `customer_id` INTEGER COMMENT 'the buyer who asked; NULL once that account is deleted',
    `status` VARCHAR(16) DEFAULT 'pending' NOT NULL COMMENT 'pending, accepted, rejected, expired or cancelled; only a pending request changes',
    `trigger_reasons` TEXT NOT NULL COMMENT 'JSON list of the rules that asked for the approval, each with its code, its message and its details',
    `buyer_comment` TEXT COMMENT 'what the buyer wrote to the approvers',
    `currency_id` INTEGER NOT NULL COMMENT 'the currency the cart was priced in, which the order is placed in',
    `total_amount` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL COMMENT 'what the order costs, taxes, delivery and gift wrapping included and discount removed, in the currency of the request, as frozen',
    `total_amount_default_currency` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL COMMENT 'the same total in the default currency, at the rate of the moment it was frozen',
    `postage` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL,
    `postage_tax` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL,
    `postage_tax_rule_title` VARCHAR(255),
    `discount` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL,
    `vat_exempted` TINYINT DEFAULT 0 NOT NULL COMMENT '1 when the buyer was exempted of VAT when the cart was frozen: the request is approved for that regime alone',
    `delivery_address` TEXT COMMENT 'JSON copy of the delivery address of the cart; emptied when the buyer is anonymized',
    `invoice_address` TEXT COMMENT 'JSON copy of the invoice address of the cart; emptied when the buyer is anonymized',
    `delivery_module_id` INTEGER,
    `payment_module_id` INTEGER,
    `customer_payment_method_id` INTEGER COMMENT 'the stored payment method the cart named, a plain column',
    `gift_wrapping_id` INTEGER COMMENT 'the gift wrapping the cart named, a plain column',
    `gift_message` TEXT,
    `gift_wrapping` TEXT COMMENT 'JSON copy of the gift wrapping line as frozen: code, title, description, price without taxes, tax rule, taxes',
    `delivery_date` DATE,
    `delivery_slot_id` INTEGER COMMENT 'the delivery slot the cart named, a plain column',
    `quote_id` INTEGER COMMENT 'the quote the cart carried, which the order is the order of; NULL for an ordinary cart',
    `quote_revision` INTEGER COMMENT 'the number of the accepted revision of the quote',
    `sale_unit_id` INTEGER COMMENT 'the sale unit the cart was priced and stocked for, NULL for a national cart',
    `expires_at` DATETIME NOT NULL COMMENT 'a pending request is expired from this moment on, whether or not the expiry command ran',
    `reminded_at` DATETIME COMMENT 'when the approvers were reminded, NULL while they were not',
    `decided_at` DATETIME,
    `decided_by_customer_id` INTEGER COMMENT 'the approver of the company who decided, NULL when an administrator did or once that account is deleted',
    `decided_by_admin_id` INTEGER COMMENT 'the administrator who decided in place of an approver',
    `decision_reason` TEXT COMMENT 'the reason of a refusal or of a closing, shown to the buyer',
    `order_id` INTEGER COMMENT 'the order placed from the accepted request; one at most',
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
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;
-- ---------------------------------------------------------------------
-- order_approval_request_item
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `order_approval_request_item`;

CREATE TABLE `order_approval_request_item`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `order_approval_request_id` INTEGER NOT NULL,
    `product_id` INTEGER COMMENT 'NULL once the product is deleted',
    `product_sale_elements_id` INTEGER COMMENT 'NULL once the sale element is deleted: the line can no longer be ordered',
    `product_ref` VARCHAR(255),
    `product_sale_elements_ref` VARCHAR(255),
    `title` VARCHAR(255) NOT NULL COMMENT 'the title of the product in the language of the buyer when the cart was frozen',
    `quantity` DOUBLE DEFAULT 1 NOT NULL,
    `price` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL COMMENT 'the unit price without taxes, as the cart line held it',
    `promo_price` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL COMMENT 'the unit promotional price without taxes, as the cart line held it',
    `promo` TINYINT DEFAULT 0 NOT NULL,
    `taxed_price` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL COMMENT 'the unit price the buyer is charged, taxes included, as frozen',
    `taxes` TEXT COMMENT 'JSON list of the taxes of one unit as frozen: title, description, amount, promo_amount',
    `bundle_composition` TEXT,
    `price_list_id` INTEGER COMMENT 'the price list the cart line was priced by, a plain column',
    `subscription_plan_id` INTEGER COMMENT 'the subscription plan of the cart line, a plain column',
    `quote_item_id` INTEGER COMMENT 'the line of the quote the cart line carried the price of; NULL for an ordinary line',
    `is_offered` TINYINT DEFAULT 0 NOT NULL COMMENT '1 when a promotion offers the line, which the frozen discount pays for',
    `offered_by_coupon_id` INTEGER COMMENT 'the coupon that offers the line, a plain column as on the cart line',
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
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;
-- ---------------------------------------------------------------------
-- order_approval_request_event
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `order_approval_request_event`;

CREATE TABLE `order_approval_request_event`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `order_approval_request_id` INTEGER NOT NULL,
    `action` VARCHAR(32) NOT NULL COMMENT 'what happened: created, commented, accepted, rejected, expired, cancelled, extended, reminded, resumed or ordered',
    `actor_type` VARCHAR(16) NOT NULL COMMENT 'who did it: customer, admin or system',
    `customer_id` INTEGER COMMENT 'the account that acted, NULL for an administrator, the system or once that account is deleted',
    `admin_id` INTEGER COMMENT 'the administrator who acted',
    `actor_name` VARCHAR(255) COMMENT 'the name of who acted, as it was then; emptied when that customer is anonymized',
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
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- order_approval_request_coupon
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `order_approval_request_coupon`;

CREATE TABLE `order_approval_request_coupon`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `order_approval_request_id` INTEGER NOT NULL,
    `coupon_id` INTEGER COMMENT 'the coupon whose discount was frozen; NULL once the coupon is deleted',
    `code` VARCHAR(45) COMMENT 'the code of the coupon when the cart was frozen, empty for a promotion that applies on its own',
    `amount` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL COMMENT 'what the coupon took off the cart when it was frozen, in the currency of the request',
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
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- price_list
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `price_list`;

CREATE TABLE `price_list`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `code` VARCHAR(64) NOT NULL COMMENT 'stable machine name a deployment references a price list by, not meant as a label',
    `currency_id` INTEGER NOT NULL,
    `priority` INTEGER DEFAULT 100 NOT NULL COMMENT 'the order in which the price lists are looked up for a customer, lowest first, a tie goes to the list assigned to the customer, then to the oldest list',
    `exclusive` TINYINT DEFAULT 0 NOT NULL COMMENT '1 when a sale element the list does not price cannot be bought by the customers it is assigned to, unless a list of higher rank prices it',
    `starts_at` DATETIME COMMENT 'the list applies from this date on, NULL when it has no start',
    `ends_at` DATETIME COMMENT 'the list applies until this date, NULL when it has no end',
    `active` TINYINT DEFAULT 1 NOT NULL COMMENT 'a list turned off applies to nobody, and is kept with its lines and assignments',
    `for_everyone` TINYINT DEFAULT 0 NOT NULL COMMENT '1 when the list applies to every buyer, signed in or not, whatever their customer group, on top of its assignments',
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `price_list_code_unique` (`code`),
    INDEX `idx_price_list_currency_id` (`currency_id`),
    INDEX `idx_price_list_priority` (`priority`),
    CONSTRAINT `fk_price_list_currency_id`
        FOREIGN KEY (`currency_id`)
        REFERENCES `currency` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- price_list_item
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `price_list_item`;

CREATE TABLE `price_list_item`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `price_list_id` INTEGER NOT NULL,
    `product_sale_elements_id` INTEGER NOT NULL,
    `min_quantity` INTEGER DEFAULT 1 NOT NULL COMMENT 'the line applies from this quantity on, the line with the greatest minimum quantity not above the quantity wins',
    `price` DECIMAL(16,6) COMMENT 'the price without taxes, in the currency of the list; NULL when the line is a discount (exactly one of price and discount_percent is set)',
    `discount_percent` DECIMAL(16,6) COMMENT 'the discount, as a percentage of the catalog price; NULL when the line is a price (exactly one of price and discount_percent is set)',
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `price_list_item_unique` (`price_list_id`, `product_sale_elements_id`, `min_quantity`),
    INDEX `idx_price_list_item_product_sale_elements_id` (`product_sale_elements_id`),
    CONSTRAINT `fk_price_list_item_price_list_id`
        FOREIGN KEY (`price_list_id`)
        REFERENCES `price_list` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_price_list_item_product_sale_elements_id`
        FOREIGN KEY (`product_sale_elements_id`)
        REFERENCES `product_sale_elements` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- price_list_assignment
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `price_list_assignment`;

CREATE TABLE `price_list_assignment`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `price_list_id` INTEGER NOT NULL,
    `customer_group_id` INTEGER COMMENT 'the customer group the list is assigned to; exactly one of customer_group_id and customer_id is set',
    `customer_id` INTEGER COMMENT 'the customer the list is assigned to; exactly one of customer_group_id and customer_id is set',
    PRIMARY KEY (`id`),
    UNIQUE INDEX `price_list_assignment_group_unique` (`price_list_id`, `customer_group_id`),
    UNIQUE INDEX `price_list_assignment_customer_unique` (`price_list_id`, `customer_id`),
    INDEX `idx_price_list_assignment_customer_group_id` (`customer_group_id`),
    INDEX `idx_price_list_assignment_customer_id` (`customer_id`),
    CONSTRAINT `fk_price_list_assignment_price_list_id`
        FOREIGN KEY (`price_list_id`)
        REFERENCES `price_list` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_price_list_assignment_customer_group_id`
        FOREIGN KEY (`customer_group_id`)
        REFERENCES `customer_group` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_price_list_assignment_customer_id`
        FOREIGN KEY (`customer_id`)
        REFERENCES `customer` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- trade_terms
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `trade_terms`;

CREATE TABLE `trade_terms`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `code` VARCHAR(64) NOT NULL COMMENT 'stable machine name a deployment references a set of trade terms by, not meant as a label',
    `payment_delay_days` INTEGER DEFAULT 0 NOT NULL COMMENT 'days between the start of the delay and the due date of an invoice',
    `payment_delay_start` VARCHAR(16) DEFAULT 'invoice_date' NOT NULL COMMENT 'where the delay starts: invoice_date (the due date is the invoice date plus the delay) or end_of_month (the end of the month that date falls in)',
    `early_payment_discount` DECIMAL(16,6) COMMENT 'the discount, as a percentage, for an early payment; informative, shown and never applied by the shop',
    `free_shipping_from` DECIMAL(16,6) COMMENT 'the order amount from which delivery is free for the customers of these terms, in the currency of the shop; NULL when the terms give no free delivery',
    `credit_limit` DECIMAL(16,6) COMMENT 'the outstanding the customers of these terms may reach by paying on account, in the currency of the shop; NULL for no right to pay on account',
    `priority` INTEGER DEFAULT 100 NOT NULL COMMENT 'the order in which the sets are looked up for a customer, lowest first, a tie goes to the set assigned to the customer, then to their company, then to their group, then to the oldest set',
    `active` TINYINT DEFAULT 1 NOT NULL COMMENT 'a set turned off applies to nobody, and is kept with its assignments',
    `restricts_payment_modules` TINYINT DEFAULT 0 NOT NULL COMMENT '1 once the last payment module these terms allowed was deleted: every payment module they do not allow stays closed; back to 0 when one is allowed again',
    `restricts_delivery_modules` TINYINT DEFAULT 0 NOT NULL COMMENT '1 once the last delivery module these terms allowed was deleted: every delivery module they do not allow stays closed; back to 0 when one is allowed again',
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `trade_terms_code_unique` (`code`),
    INDEX `idx_trade_terms_priority` (`priority`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- trade_terms_assignment
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `trade_terms_assignment`;

CREATE TABLE `trade_terms_assignment`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `trade_terms_id` INTEGER NOT NULL,
    `customer_group_id` INTEGER COMMENT 'the customer group the terms are assigned to; exactly one of customer_group_id, customer_id and company_id is set',
    `customer_id` INTEGER COMMENT 'the customer the terms are assigned to; exactly one of customer_group_id, customer_id and company_id is set',
    `company_id` INTEGER COMMENT 'the company the terms are assigned to; exactly one of customer_group_id, customer_id and company_id is set',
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
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- trade_terms_module
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `trade_terms_module`;

CREATE TABLE `trade_terms_module`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `trade_terms_id` INTEGER NOT NULL,
    `module_id` INTEGER NOT NULL,
    `access` VARCHAR(5) NOT NULL COMMENT 'deny: the payment or delivery module is closed to the customers of these terms, always; allow: once a set allows a module of a kind (payment or delivery), only the modules of that kind it allows stay open',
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
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- order_settlement
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `order_settlement`;

CREATE TABLE `order_settlement`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `order_id` INTEGER NOT NULL,
    `amount` DECIMAL(16,6) NOT NULL COMMENT 'what the customer paid, in the currency of the order',
    `currency_id` INTEGER NOT NULL,
    `paid_at` DATE NOT NULL COMMENT 'the day the money was received',
    `method` VARCHAR(100) NOT NULL COMMENT 'how it was paid: a transfer, a cheque, ...',
    `reference` VARCHAR(255) COMMENT 'the reference of the payment, such as the number of the transfer or of the cheque',
    `note` TEXT COMMENT 'a note of the administrator, plain text',
    `admin_id` INTEGER NOT NULL COMMENT 'the administrator who recorded the settlement; a plain column, the settlement outlives the account',
    `admin_login` VARCHAR(100) NOT NULL COMMENT 'the login of that administrator when the settlement was recorded',
    `cancelled_at` DATETIME COMMENT 'when the settlement was cancelled, NULL for a settlement that counts; a settlement is never deleted',
    `cancelled_by_admin_id` INTEGER COMMENT 'the administrator who cancelled the settlement; a plain column',
    `cancel_reason` VARCHAR(255) COMMENT 'why the settlement was cancelled',
    `replaces_settlement_id` INTEGER COMMENT 'the settlement this one replaces: it was cancelled and this one was entered in its place, NULL for a settlement that replaces none; a plain trace, never rewritten',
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
        ON DELETE RESTRICT
,
    CONSTRAINT `fk_order_settlement_replaces_settlement_id`
        FOREIGN KEY (`replaces_settlement_id`)
        REFERENCES `order_settlement` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- catalog_restriction
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `catalog_restriction`;

CREATE TABLE `catalog_restriction`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `customer_group_id` INTEGER COMMENT 'the customer group the rule applies to; exactly one of customer_group_id and customer_id is set',
    `customer_id` INTEGER COMMENT 'the customer the rule applies to; exactly one of customer_group_id and customer_id is set',
    `category_id` INTEGER COMMENT 'the category the rule targets, subcategories included; exactly one of category_id, brand_id and product_id is set',
    `brand_id` INTEGER COMMENT 'the brand the rule targets; exactly one of category_id, brand_id and product_id is set',
    `product_id` INTEGER COMMENT 'the product the rule targets; exactly one of category_id, brand_id and product_id is set',
    `mode` VARCHAR(8) NOT NULL COMMENT 'allow: once a customer has one allow rule, whatever no allow rule opens is closed, deny: the target is closed, and wins over allow',
    PRIMARY KEY (`id`),
    INDEX `idx_catalog_restriction_customer_group_id` (`customer_group_id`),
    INDEX `idx_catalog_restriction_customer_id` (`customer_id`),
    INDEX `idx_catalog_restriction_category_id` (`category_id`),
    INDEX `idx_catalog_restriction_brand_id` (`brand_id`),
    INDEX `idx_catalog_restriction_product_id` (`product_id`),
    CONSTRAINT `fk_catalog_restriction_customer_group_id`
        FOREIGN KEY (`customer_group_id`)
        REFERENCES `customer_group` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_catalog_restriction_customer_id`
        FOREIGN KEY (`customer_id`)
        REFERENCES `customer` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_catalog_restriction_category_id`
        FOREIGN KEY (`category_id`)
        REFERENCES `category` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_catalog_restriction_brand_id`
        FOREIGN KEY (`brand_id`)
        REFERENCES `brand` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_catalog_restriction_product_id`
        FOREIGN KEY (`product_id`)
        REFERENCES `product` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- lang
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `lang`;

CREATE TABLE `lang`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `title` VARCHAR(100),
    `code` VARCHAR(10),
    `locale` VARCHAR(45),
    `url` VARCHAR(255),
    `date_format` VARCHAR(45),
    `time_format` VARCHAR(45),
    `datetime_format` VARCHAR(45),
    `decimal_separator` VARCHAR(45),
    `thousands_separator` VARCHAR(45),
    `active` TINYINT(1) DEFAULT 0,
    `visible` TINYINT DEFAULT 0,
    `decimals` VARCHAR(45),
    `by_default` TINYINT,
    `position` INTEGER,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_lang_by_default` (`by_default`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- folder
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `folder`;

CREATE TABLE `folder`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `parent` INTEGER DEFAULT 0 NOT NULL,
    `visible` TINYINT,
    `position` INTEGER,
    `publish_at` DATETIME COMMENT 'when the folder went or goes online; NULL on a draft',
    `unpublish_at` DATETIME COMMENT 'when the folder went or goes offline; NULL while nothing takes it offline',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    `version` INTEGER DEFAULT 0,
    `version_created_at` DATETIME,
    `version_created_by` VARCHAR(100),
    PRIMARY KEY (`id`),
    INDEX `idx_folder_publish_at` (`publish_at`),
    INDEX `idx_folder_unpublish_at` (`unpublish_at`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- content
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `content`;

CREATE TABLE `content`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `visible` TINYINT,
    `position` INTEGER,
    `publish_at` DATETIME COMMENT 'when the content went or goes online; NULL on a draft',
    `unpublish_at` DATETIME COMMENT 'when the content went or goes offline; NULL while nothing takes it offline',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    `version` INTEGER DEFAULT 0,
    `version_created_at` DATETIME,
    `version_created_by` VARCHAR(100),
    PRIMARY KEY (`id`),
    INDEX `idx_content_publish_at` (`publish_at`),
    INDEX `idx_content_unpublish_at` (`unpublish_at`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- product_image
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `product_image`;

CREATE TABLE `product_image`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `product_id` INTEGER NOT NULL,
    `visible` TINYINT DEFAULT 1 NOT NULL,
    `decorative` TINYINT DEFAULT 0 NOT NULL COMMENT 'a decorative image carries no information and is published with an empty alt attribute; the flag tells it apart from an image not described yet',
    `position` INTEGER,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_product_image_product_id` (`product_id`),
    INDEX `idx_product_image_product_id_position` (`product_id`, `position`),
    CONSTRAINT `fk_product_image_product_id`
        FOREIGN KEY (`product_id`)
        REFERENCES `product` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- product_document
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `product_document`;

CREATE TABLE `product_document`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `product_id` INTEGER NOT NULL,
    `file` VARCHAR(255) NOT NULL,
    `visible` TINYINT DEFAULT 1 NOT NULL,
    `position` INTEGER,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_product_document_product_id` (`product_id`),
    CONSTRAINT `fk_product_document_product_id`
        FOREIGN KEY (`product_id`)
        REFERENCES `product` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- product_video
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `product_video`;

CREATE TABLE `product_video`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `product_id` INTEGER NOT NULL,
    `provider` VARCHAR(32) NOT NULL COMMENT 'where the video is played from: youtube, vimeo, dailymotion, or file for a video the shop hosts itself',
    `external_id` VARCHAR(255) COMMENT 'the identifier of the video on its platform, the only part of the address the shop keeps; empty for a hosted file',
    `file` VARCHAR(255) COMMENT 'the name of the hosted file in the videos library; empty for a platform video',
    `thumbnail_image_id` INTEGER COMMENT 'the product image shown until the player is loaded; the first image of the product when empty',
    `visible` TINYINT DEFAULT 1 NOT NULL,
    `position` INTEGER,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_product_video_product_id` (`product_id`),
    INDEX `idx_product_video_product_id_position` (`product_id`, `position`),
    INDEX `idx_product_video_thumbnail_image_id` (`thumbnail_image_id`),
    CONSTRAINT `fk_product_video_product_id`
        FOREIGN KEY (`product_id`)
        REFERENCES `product` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_product_video_thumbnail_image_id`
        FOREIGN KEY (`thumbnail_image_id`)
        REFERENCES `product_image` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- order
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `order`;

CREATE TABLE `order`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `ref` VARCHAR(45),
    `customer_id` INTEGER NOT NULL,
    `invoice_order_address_id` INTEGER NOT NULL,
    `delivery_order_address_id` INTEGER NOT NULL,
    `invoice_date` DATETIME,
    `currency_id` INTEGER NOT NULL,
    `currency_rate` FLOAT NOT NULL,
    `transaction_ref` VARCHAR(100) COMMENT 'transaction reference - usually use to identify a transaction with banking modules',
    `delivery_ref` VARCHAR(100) COMMENT 'delivery reference - usually use to identify a delivery progress on a distant delivery tracker website',
    `invoice_ref` VARCHAR(100) COMMENT 'the invoice reference',
    `discount` DECIMAL(16,6) DEFAULT 0.000000,
    `customer_discount_rate` DECIMAL(16,6) DEFAULT 0.000000 COMMENT 'the customer discount rate, as a percentage, already included in the order products prices',
    `postage` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL,
    `postage_tax` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL,
    `postage_tax_rule_title` VARCHAR(255),
    `tax_country` VARCHAR(2) COMMENT 'the ISO alpha-2 code of the country whose rules taxed the shipped goods and the postage, NULL for an order placed before it was kept',
    `payment_module_id` INTEGER COMMENT 'the module that took the payment, NULL once that module is gone',
    `payment_module_title` VARCHAR(255) COMMENT 'the name the payment module had when it was deleted, NULL while the module is still installed',
    `delivery_module_id` INTEGER COMMENT 'the module that shipped the order, NULL once that module is gone',
    `delivery_module_title` VARCHAR(255) COMMENT 'the name the delivery module had when it was deleted, NULL while the module is still installed',
    `status_id` INTEGER NOT NULL,
    `lang_id` INTEGER NOT NULL,
    `cart_id` INTEGER NOT NULL,
    `cart_fingerprint` VARCHAR(64),
    `gift_message` TEXT,
    `delivery_date` DATE COMMENT 'the day the buyer asked for, in the shop time zone, NULL when the carrier offered no date',
    `delivery_slot_id` INTEGER COMMENT 'the slot the buyer picked, NULL once that slot is deleted from the carrier settings',
    `delivery_slot_start` TIME COMMENT 'the local hour the picked slot started at, copied off the slot',
    `delivery_slot_end` TIME COMMENT 'the local hour the picked slot ended at, copied off the slot',
    `sale_unit_id` INTEGER COMMENT 'the sale unit this order was placed on, NULL for a national (single-shop) order',
    `customer_group_id` INTEGER COMMENT 'the customer group the buyer belonged to when the order was placed, NULL for an order that predates the groups or once the group is deleted',
    `customer_group_discount_rate` DECIMAL(16,6) DEFAULT 0.000000 COMMENT 'the customer group discount rate, as a percentage, already included in the order products prices',
    `customer_group_display_taxed_price` TINYINT DEFAULT 1 NOT NULL COMMENT 'the customer group display mode when the order was placed: 1 taxed prices, 0 untaxed prices',
    `company_id` INTEGER COMMENT 'the company the order was placed for, frozen when it was placed: NULL for an order of a customer alone, kept when the buyer leaves the company',
    `placed_by_customer_id` INTEGER COMMENT 'the account that placed the order, NULL once that account is deleted; customer_id stays the owner of the order',
    `due_date` DATE COMMENT 'the day the invoice falls due, calculated from the invoice date and the trade terms of the customer when the order is invoiced; NULL until then, or when the customer has no terms',
    `outstanding` TINYINT DEFAULT 0 NOT NULL COMMENT '1 when the order counts in the outstanding of its customer (a payment on account), until it is settled, cancelled or refunded',
    `quote_id` INTEGER COMMENT 'the quote the order was placed from, NULL for an ordinary order; a quote gives one order at most',
    `placed_by_admin_id` INTEGER COMMENT 'the administrator who placed the order while impersonating the customer, NULL for an order the customer placed; a plain trace with no foreign key, kept when that administrator is deleted',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    `version` INTEGER DEFAULT 0,
    `version_created_at` DATETIME,
    `version_created_by` VARCHAR(100),
    PRIMARY KEY (`id`),
    UNIQUE INDEX `ref_UNIQUE` (`ref`),
    UNIQUE INDEX `invoice_ref_UNIQUE` (`invoice_ref`),
    UNIQUE INDEX `uk_order_quote_id` (`quote_id`),
    INDEX `idx_order_currency_id` (`currency_id`),
    INDEX `idx_order_customer_id` (`customer_id`),
    INDEX `idx_order_invoice_date` (`invoice_date`),
    INDEX `idx_order_invoice_order_address_id` (`invoice_order_address_id`),
    INDEX `idx_order_delivery_order_address_id` (`delivery_order_address_id`),
    INDEX `idx_order_status_id` (`status_id`),
    INDEX `fk_order_payment_module_id_idx` (`payment_module_id`),
    INDEX `fk_order_delivery_module_id_idx` (`delivery_module_id`),
    INDEX `fk_order_lang_id_idx` (`lang_id`),
    INDEX `idx_order_cart_fk` (`cart_id`),
    INDEX `idx_order_delivery_slot_id` (`delivery_slot_id`),
    INDEX `idx_order_company_id` (`company_id`),
    INDEX `idx_order_placed_by_customer_id` (`placed_by_customer_id`),
    INDEX `idx_order_placed_by_admin_id` (`placed_by_admin_id`),
    INDEX `fi_order_sale_unit_id` (`sale_unit_id`),
    INDEX `fi_order_customer_group_id` (`customer_group_id`),
    INDEX `idx_order_customer_id_outstanding` (`customer_id`, `outstanding`),
    INDEX `idx_order_due_date` (`due_date`),
    INDEX `idx_order_created_at` (`created_at`),
    CONSTRAINT `fk_order_currency_id`
        FOREIGN KEY (`currency_id`)
        REFERENCES `currency` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT,
    CONSTRAINT `fk_order_sale_unit_id`
        FOREIGN KEY (`sale_unit_id`)
        REFERENCES `sale_unit` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT,
    CONSTRAINT `fk_order_customer_group_id`
        FOREIGN KEY (`customer_group_id`)
        REFERENCES `customer_group` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_order_customer_id`
        FOREIGN KEY (`customer_id`)
        REFERENCES `customer` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT,
    CONSTRAINT `fk_order_invoice_order_address_id`
        FOREIGN KEY (`invoice_order_address_id`)
        REFERENCES `order_address` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT,
    CONSTRAINT `fk_order_delivery_order_address_id`
        FOREIGN KEY (`delivery_order_address_id`)
        REFERENCES `order_address` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT,
    CONSTRAINT `fk_order_status_id`
        FOREIGN KEY (`status_id`)
        REFERENCES `order_status` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT,
    CONSTRAINT `fk_order_payment_module_id`
        FOREIGN KEY (`payment_module_id`)
        REFERENCES `module` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT,
    CONSTRAINT `fk_order_delivery_module_id`
        FOREIGN KEY (`delivery_module_id`)
        REFERENCES `module` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT,
    CONSTRAINT `fk_order_lang_id`
        FOREIGN KEY (`lang_id`)
        REFERENCES `lang` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT,
    CONSTRAINT `fk_order_delivery_slot_id`
        FOREIGN KEY (`delivery_slot_id`)
        REFERENCES `delivery_slot` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_order_company_id`
        FOREIGN KEY (`company_id`)
        REFERENCES `company` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT,
    CONSTRAINT `fk_order_placed_by_customer_id`
        FOREIGN KEY (`placed_by_customer_id`)
        REFERENCES `customer` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_order_quote_id`
        FOREIGN KEY (`quote_id`)
        REFERENCES `quote` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- currency
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `currency`;

CREATE TABLE `currency`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `code` VARCHAR(45),
    `isocode_numeric` VARCHAR(3) COMMENT 'the ISO 4217 numeric currency code',
    `symbol` VARCHAR(45),
    `format` CHAR(10),
    `rate` FLOAT,
    `visible` TINYINT DEFAULT 0,
    `position` INTEGER,
    `by_default` TINYINT DEFAULT 0,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_currency_by_default` (`by_default`),
    INDEX `idx_currency_code` (`code`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- order_address
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `order_address`;

CREATE TABLE `order_address`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `customer_title_id` INTEGER,
    `company` VARCHAR(255),
    `siret` VARCHAR(20),
    `vat_number` VARCHAR(20),
    `vat_verified_at` DATETIME COMMENT 'when a verification service last confirmed the VAT number, NULL as long as none has, which is what keeps an unverified address taxed',
    `vat_verified_name` VARCHAR(255) COMMENT 'the business name the verification service returned for the VAT number, when it discloses one',
    `vat_exempted` TINYINT DEFAULT 0 NOT NULL COMMENT 'the order left without VAT because the buyer is liable for it, frozen here so that revoking the number afterwards never changes what was invoiced',
    `vat_exempted_amount` DECIMAL(16,6) COMMENT 'the VAT the order would have carried had it not been exempted, frozen at creation because an exempt order writes no tax line to read it back from',
    `firstname` VARCHAR(255) NOT NULL,
    `lastname` VARCHAR(255) NOT NULL,
    `address1` VARCHAR(255) NOT NULL,
    `address2` VARCHAR(255),
    `address3` VARCHAR(255),
    `zipcode` VARCHAR(10) NOT NULL,
    `city` VARCHAR(255) NOT NULL,
    `phone` VARCHAR(20),
    `cellphone` VARCHAR(20),
    `country_id` INTEGER NOT NULL,
    `state_id` INTEGER,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `fk_order_address_customer_title_id_idx` (`customer_title_id`),
    INDEX `fk_order_address_country_id_idx` (`country_id`),
    INDEX `fk_order_address_state_id_idx` (`state_id`),
    CONSTRAINT `fk_order_address_customer_title_id`
        FOREIGN KEY (`customer_title_id`)
        REFERENCES `customer_title` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT,
    CONSTRAINT `fk_order_address_country_id`
        FOREIGN KEY (`country_id`)
        REFERENCES `country` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT,
    CONSTRAINT `fk_order_address_state_id`
        FOREIGN KEY (`state_id`)
        REFERENCES `state` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- order_product
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `order_product`;

CREATE TABLE `order_product`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `order_id` INTEGER NOT NULL,
    `product_ref` VARCHAR(255) NOT NULL,
    `product_sale_elements_ref` VARCHAR(255) NOT NULL,
    `product_sale_elements_id` INTEGER,
    `title` VARCHAR(255),
    `chapo` TEXT,
    `description` LONGTEXT,
    `postscriptum` TEXT,
    `quantity` DOUBLE NOT NULL,
    `price` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL,
    `promo_price` DECIMAL(16,6) DEFAULT 0.000000,
    `was_new` TINYINT NOT NULL,
    `was_in_promo` TINYINT NOT NULL,
    `weight` VARCHAR(45),
    `ean_code` VARCHAR(255),
    `mpn` VARCHAR(255) COMMENT 'the manufacturer part number of the combination, copied when the order is placed so the documents keep the value sold',
    `unit_cost` DECIMAL(16,6) COMMENT 'unit cost excluding taxes of the line in the default currency, frozen when the order is placed; NULL: unknown, never zero; set on product and bundle lines only',
    `unit_code` VARCHAR(16) COMMENT 'the unit of measure of the combination, copied when the order is placed so the documents keep the unit sold',
    `quantity_decimals` TINYINT DEFAULT 0 NOT NULL COMMENT 'the decimals the quantity of the combination carried when the order was placed',
    `quantity_restocked` DOUBLE DEFAULT 0 NOT NULL COMMENT 'how much of the line the returns received on the order put back in stock',
    `quantity_released` DOUBLE DEFAULT 0 NOT NULL COMMENT 'how much of the line a change of order status put back in stock and has not taken again',
    `quantity_written_off` DOUBLE DEFAULT 0 NOT NULL COMMENT 'how much of the line came back unfit for sale: it never goes back in stock',
    `tax_rule_title` VARCHAR(255),
    `tax_rule_description` LONGTEXT,
    `parent` INTEGER COMMENT 'on the line of a bundle component, the id of the bundle line (line_type bundle) that brought it; null on every other line. A component line carries the stock and the weight of one component, never a price',
    `virtual` TINYINT DEFAULT 0 NOT NULL,
    `virtual_document` VARCHAR(255),
    `is_preorder` TINYINT DEFAULT 0 NOT NULL COMMENT 'the line was sold above the physical stock, on preorder',
    `restock_date` DATE COMMENT 'restock date of the sale element when the line was ordered, frozen on preorder lines',
    `is_offered` TINYINT DEFAULT 0 NOT NULL COMMENT 'the line was offered by a promotion, copied from the cart so the order and its documents still say so once the cart is gone',
    `line_type` VARCHAR(32) DEFAULT 'product' NOT NULL COMMENT 'what the line stands for: a good taken off the catalogue (product), a service the shop invoices beside them such as a gift wrapping (service), the priced line of a bundle (bundle), or one component of a bundle, with no price (bundle_component). Everything that walks the lines of an order reads this to know whether it is looking at something to pick, to ship or to count as stock.',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_order_product_order_id` (`order_id`),
    INDEX `idx_order_product_product_sale_elements_id` (`product_sale_elements_id`),
    INDEX `idx_order_product_sale_elements_ref` (`product_sale_elements_ref`),
    CONSTRAINT `fk_order_product_order_id`
        FOREIGN KEY (`order_id`)
        REFERENCES `order` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- order_status
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `order_status`;

CREATE TABLE `order_status`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `code` VARCHAR(45) NOT NULL,
    `equivalent_code` VARCHAR(45),
    `color` CHAR(7),
    `position` INTEGER,
    `protected_status` TINYINT(1) DEFAULT 0,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `code_UNIQUE` (`code`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- order_status_transition
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `order_status_transition`;

CREATE TABLE `order_status_transition`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `from_status_id` INTEGER NOT NULL,
    `to_status_id` INTEGER NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `order_status_transition_from_to_UNIQUE` (`from_status_id`, `to_status_id`),
    INDEX `idx_order_status_transition_to_status_id` (`to_status_id`),
    CONSTRAINT `fk_order_status_transition_from_status_id`
        FOREIGN KEY (`from_status_id`)
        REFERENCES `order_status` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT,
    CONSTRAINT `fk_order_status_transition_to_status_id`
        FOREIGN KEY (`to_status_id`)
        REFERENCES `order_status` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- order_status_action
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `order_status_action`;

CREATE TABLE `order_status_action`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `trigger_type` VARCHAR(20) NOT NULL,
    `from_status_id` INTEGER,
    `to_status_id` INTEGER NOT NULL,
    `action_type` VARCHAR(100) NOT NULL,
    `payload` TEXT,
    `position` INTEGER DEFAULT 0 NOT NULL,
    `active` TINYINT(1) DEFAULT 1 NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_order_status_action_to_status_id` (`to_status_id`),
    INDEX `idx_order_status_action_from_status_id` (`from_status_id`),
    CONSTRAINT `fk_order_status_action_from_status_id`
        FOREIGN KEY (`from_status_id`)
        REFERENCES `order_status` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT,
    CONSTRAINT `fk_order_status_action_to_status_id`
        FOREIGN KEY (`to_status_id`)
        REFERENCES `order_status` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- order_status_action_failure
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `order_status_action_failure`;

CREATE TABLE `order_status_action_failure`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `action_id` INTEGER NOT NULL,
    `order_id` INTEGER NOT NULL,
    `message` TEXT NOT NULL,
    `created_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_order_status_action_failure_order_id` (`order_id`),
    INDEX `fk_order_status_action_failure_action_id` (`action_id`),
    CONSTRAINT `fk_order_status_action_failure_action_id`
        FOREIGN KEY (`action_id`)
        REFERENCES `order_status_action` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_order_status_action_failure_order_id`
        FOREIGN KEY (`order_id`)
        REFERENCES `order` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- order_sequence
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `order_sequence`;

CREATE TABLE `order_sequence`
(
    `name` VARCHAR(64) NOT NULL,
    `current_value` BIGINT DEFAULT 0 NOT NULL,
    PRIMARY KEY (`name`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- order_product_attribute_combination
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `order_product_attribute_combination`;

CREATE TABLE `order_product_attribute_combination`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `order_product_id` INTEGER NOT NULL,
    `attribute_title` VARCHAR(255) NOT NULL,
    `attribute_chapo` TEXT,
    `attribute_description` LONGTEXT,
    `attribute_postscriptum` TEXT,
    `attribute_av_title` VARCHAR(255) NOT NULL,
    `attribute_av_chapo` TEXT,
    `attribute_av_description` LONGTEXT,
    `attribute_av_postscriptum` TEXT,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_order_product_attribute_combination_order_product_id` (`order_product_id`),
    CONSTRAINT `fk_order_product_attribute_combination_order_product_id`
        FOREIGN KEY (`order_product_id`)
        REFERENCES `order_product` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- module
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `module`;

CREATE TABLE `module`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `code` VARCHAR(55) NOT NULL,
    `version` VARCHAR(25) DEFAULT '' NOT NULL,
    `type` TINYINT NOT NULL,
    `category` VARCHAR(50) DEFAULT 'classic' NOT NULL,
    `activate` TINYINT,
    `position` INTEGER,
    `full_namespace` VARCHAR(255),
    `mandatory` TINYINT DEFAULT 0,
    `hidden` TINYINT DEFAULT 0,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `code_UNIQUE` (`code`),
    INDEX `idx_module_activate` (`activate`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- product_association_type
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `product_association_type`;

CREATE TABLE `product_association_type`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `code` VARCHAR(64) NOT NULL COMMENT 'the name the relations, the front-office blocks and the code refer this type by',
    `visible` TINYINT DEFAULT 1 NOT NULL COMMENT 'a type turned off is no longer offered nor displayed, and is kept so the relations already saved keep their meaning',
    `reciprocal` TINYINT DEFAULT 0 NOT NULL COMMENT 'relating a product to another also writes the relation the other way round',
    `position` INTEGER DEFAULT 0 NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `product_association_type_code_UNIQUE` (`code`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- accessory
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `accessory`;

CREATE TABLE `accessory`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `product_id` INTEGER NOT NULL,
    `accessory` INTEGER NOT NULL,
    `type_id` INTEGER NOT NULL COMMENT 'what the relation means: an accessory, a cross-sell, an up-sell, or a type the merchant declared',
    `position` INTEGER NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_address_product_id` (`product_id`),
    INDEX `idx_address_accessory` (`accessory`),
    INDEX `idx_accessory_product_id_type_id_position` (`product_id`, `type_id`, `position`),
    CONSTRAINT `fk_accessory_product_id`
        FOREIGN KEY (`product_id`)
        REFERENCES `product` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_accessory_accessory`
        FOREIGN KEY (`accessory`)
        REFERENCES `product` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_accessory_type_id`
        FOREIGN KEY (`type_id`)
        REFERENCES `product_association_type` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- area
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `area`;

CREATE TABLE `area`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(100) NOT NULL,
    `postage` FLOAT,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- area_zip_code_rule
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `area_zip_code_rule`;

CREATE TABLE `area_zip_code_rule`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `area_id` INTEGER NOT NULL,
    `country_id` INTEGER,
    `pattern` VARCHAR(50) NOT NULL,
    `excluded` TINYINT(1) DEFAULT 0 NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_area_zip_code_rule_area_id` (`area_id`),
    INDEX `fi_area_zip_code_rule_country_id` (`country_id`),
    CONSTRAINT `fk_area_zip_code_rule_area_id`
        FOREIGN KEY (`area_id`)
        REFERENCES `area` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_area_zip_code_rule_country_id`
        FOREIGN KEY (`country_id`)
        REFERENCES `country` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- area_delivery_module
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `area_delivery_module`;

CREATE TABLE `area_delivery_module`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `area_id` INTEGER NOT NULL,
    `delivery_module_id` INTEGER NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `area_id_delivery_module_id_UNIQUE` (`area_id`, `delivery_module_id`),
    INDEX `idx_area_delivery_module_area_id` (`area_id`),
    INDEX `idx_area_delivery_module_delivery_module_id_idx` (`delivery_module_id`),
    CONSTRAINT `fk_area_delivery_module_area_id`
        FOREIGN KEY (`area_id`)
        REFERENCES `area` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `idx_area_delivery_module_delivery_module_id`
        FOREIGN KEY (`delivery_module_id`)
        REFERENCES `module` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- delivery_date_rule
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `delivery_date_rule`;

CREATE TABLE `delivery_date_rule`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `module_id` INTEGER NOT NULL,
    `choice_mode` VARCHAR(16) DEFAULT 'none' NOT NULL COMMENT 'what the buyer picks: none, date or slot',
    `minimum_delay_days` INTEGER DEFAULT 0 NOT NULL COMMENT 'how many days after today the first day offered is',
    `horizon_days` INTEGER DEFAULT 30 NOT NULL COMMENT 'how many days after today the last day offered is',
    `closed_weekdays` VARCHAR(20) COMMENT 'the days of the week the carrier does not deliver, ISO numbers from 1 (Monday) to 7 (Sunday) separated by commas; NULL follows the shop days',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `delivery_date_rule_module_id_UNIQUE` (`module_id`),
    CONSTRAINT `fk_delivery_date_rule_module_id`
        FOREIGN KEY (`module_id`)
        REFERENCES `module` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- delivery_slot
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `delivery_slot`;

CREATE TABLE `delivery_slot`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `module_id` INTEGER NOT NULL,
    `start_time` TIME NOT NULL COMMENT 'the local hour the slot starts at',
    `end_time` TIME NOT NULL COMMENT 'the local hour the slot ends at',
    `capacity` INTEGER COMMENT 'how many orders the slot takes on a given day, NULL for no limit',
    `position` INTEGER DEFAULT 0 NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_delivery_slot_module_id` (`module_id`),
    CONSTRAINT `fk_delivery_slot_module_id`
        FOREIGN KEY (`module_id`)
        REFERENCES `module` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- delivery_closure
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `delivery_closure`;

CREATE TABLE `delivery_closure`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `module_id` INTEGER COMMENT 'the carrier the closure applies to, NULL for the whole shop',
    `start_date` DATE NOT NULL,
    `end_date` DATE NOT NULL,
    `label` VARCHAR(255) COMMENT 'a note for the merchant, never shown to the buyer',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_delivery_closure_module_id_end_date` (`module_id`, `end_date`),
    CONSTRAINT `fk_delivery_closure_module_id`
        FOREIGN KEY (`module_id`)
        REFERENCES `module` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- delivery_slot_booking
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `delivery_slot_booking`;

CREATE TABLE `delivery_slot_booking`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `delivery_slot_id` INTEGER NOT NULL,
    `delivery_date` DATE NOT NULL,
    `booked` INTEGER DEFAULT 0 NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `delivery_slot_booking_slot_date_UNIQUE` (`delivery_slot_id`, `delivery_date`),
    CONSTRAINT `fk_delivery_slot_booking_delivery_slot_id`
        FOREIGN KEY (`delivery_slot_id`)
        REFERENCES `delivery_slot` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- profile
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `profile`;

CREATE TABLE `profile`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `code` VARCHAR(30) NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `code_UNIQUE` (`code`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- resource
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `resource`;

CREATE TABLE `resource`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `code` VARCHAR(255) NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `code_UNIQUE` (`code`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- admin
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `admin`;

CREATE TABLE `admin`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `profile_id` INTEGER,
    `firstname` VARCHAR(100) NOT NULL,
    `lastname` VARCHAR(100) NOT NULL,
    `login` VARCHAR(100) NOT NULL,
    `password` VARCHAR(128) NOT NULL,
    `locale` VARCHAR(45) NOT NULL,
    `algo` VARCHAR(128),
    `salt` VARCHAR(128),
    `remember_me_token` VARCHAR(255),
    `remember_me_serial` VARCHAR(255),
    `email` VARCHAR(255) NOT NULL,
    `password_renew_token` VARCHAR(255),
    `is_sales_rep` TINYINT DEFAULT 0 NOT NULL COMMENT '1 when the administrator is a sales representative: then the customers, orders, quotes and statistics they see are only those of their portfolio; 0 sees every customer',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `login_UNIQUE` (`login`),
    UNIQUE INDEX `email_UNIQUE` (`email`),
    INDEX `idx_admin_profile_id` (`profile_id`),
    CONSTRAINT `fk_admin_profile_id`
        FOREIGN KEY (`profile_id`)
        REFERENCES `profile` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- admin_two_factor
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `admin_two_factor`;

CREATE TABLE `admin_two_factor`
(
    `admin_id` INTEGER NOT NULL,
    `secret` VARCHAR(255) NOT NULL COMMENT 'the shared TOTP secret, base32 encoded, encrypted with THELIA_ENCRYPTION_KEY',
    `enabled_at` DATETIME COMMENT 'when the administrator proved the secret with a first code',
    `last_used_step` INTEGER COMMENT 'the last 30-second TOTP step accepted, so that a code cannot be used twice',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`admin_id`),
    CONSTRAINT `fk_admin_two_factor_admin_id`
        FOREIGN KEY (`admin_id`)
        REFERENCES `admin` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- admin_two_factor_backup_code
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `admin_two_factor_backup_code`;

CREATE TABLE `admin_two_factor_backup_code`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `admin_id` INTEGER NOT NULL,
    `code_hash` VARCHAR(255) NOT NULL COMMENT 'the password hash of a backup code, never the code itself',
    `used_at` DATETIME COMMENT 'set when the code was used, a used code is refused',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_admin_two_factor_backup_code_admin_id` (`admin_id`),
    CONSTRAINT `fk_admin_two_factor_backup_code_admin_id`
        FOREIGN KEY (`admin_id`)
        REFERENCES `admin` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- webhook_subscription
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `webhook_subscription`;

CREATE TABLE `webhook_subscription`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `title` VARCHAR(255) NOT NULL COMMENT 'what the administrator calls this subscription',
    `url` VARCHAR(2048) NOT NULL COMMENT 'the address that receives the signed requests',
    `secret` VARCHAR(255) NOT NULL COMMENT 'the shared secret that signs every request, shown once at creation, encrypted with THELIA_ENCRYPTION_KEY',
    `events` TEXT NOT NULL COMMENT 'JSON list of the published event names this subscription asks for',
    `payload_mode` VARCHAR(16) DEFAULT 'full' NOT NULL COMMENT 'full: the object as the admin API shows it; identifiers: its identifiers only',
    `status` VARCHAR(16) DEFAULT 'active' NOT NULL COMMENT 'active, inactive, or error once the retries of a delivery ran out',
    `failure_reason` VARCHAR(255) COMMENT 'why the subscription fell into error, never a secret',
    `failed_at` DATETIME,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_webhook_subscription_status` (`status`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- webhook_delivery
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `webhook_delivery`;

CREATE TABLE `webhook_delivery`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `subscription_id` INTEGER NOT NULL,
    `event` VARCHAR(64) NOT NULL COMMENT 'the published event name',
    `delivery_uuid` VARCHAR(36) NOT NULL COMMENT 'the unique identifier sent in the headers, so a receiver can drop a duplicate',
    `status` VARCHAR(16) DEFAULT 'pending' NOT NULL COMMENT 'pending, succeeded, failed, or cancelled when the subscription stopped receiving before the request was sent',
    `attempts` INTEGER DEFAULT 0 NOT NULL,
    `response_code` INTEGER COMMENT 'the HTTP code the receiver answered, empty when it never answered',
    `duration_ms` INTEGER COMMENT 'how long the last attempt took, in milliseconds',
    `response_body` TEXT COMMENT 'the beginning of the answer, truncated',
    `payload` LONGTEXT NOT NULL COMMENT 'the body that was signed, kept so that a delivery can be replayed and purged with the log',
    `delivered_at` DATETIME,
    `replayed_at` DATETIME COMMENT 'when an administrator last replayed this delivery, so a failure of the replay does not put the subscription in error',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `webhook_delivery_uuid_UNIQUE` (`delivery_uuid`),
    INDEX `idx_webhook_delivery_subscription_created` (`subscription_id`, `created_at`),
    INDEX `idx_webhook_delivery_created_at` (`created_at`),
    INDEX `idx_webhook_delivery_event_created` (`event`, `created_at`),
    INDEX `idx_webhook_delivery_status_created` (`status`, `created_at`),
    INDEX `idx_webhook_delivery_subscription_status_delivered` (`subscription_id`, `status`, `delivered_at`),
    CONSTRAINT `fk_webhook_delivery_subscription_id`
        FOREIGN KEY (`subscription_id`)
        REFERENCES `webhook_subscription` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- ai_connection
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `ai_connection`;

CREATE TABLE `ai_connection`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `code` VARCHAR(64) NOT NULL COMMENT 'the stable name modules and the log refer to',
    `title` VARCHAR(255) NOT NULL COMMENT 'what the administrator calls this connection',
    `provider` VARCHAR(32) NOT NULL COMMENT 'mistral, anthropic, openai, openai_compatible, scaleway, ovhcloud, albert, ollama or thelia_ai',
    `jurisdiction` VARCHAR(8) NOT NULL COMMENT 'eu or non_eu: derived from the provider and the base URL, declared by the administrator for openai_compatible and ollama',
    `base_url` VARCHAR(2048) COMMENT 'the endpoint, empty for the default one of the provider',
    `api_key_encrypted` TEXT COMMENT 'the API key encrypted with a key derived from the application secret, never returned by the API',
    `api_key_env` VARCHAR(128) COMMENT 'the environment variable whose value overrides the stored key',
    `allow_private_network` TINYINT(1) DEFAULT 0 NOT NULL COMMENT '1 lets the endpoint resolve to a private network, for a self-hosted server',
    `active` TINYINT(1) DEFAULT 1 NOT NULL,
    `checked_at` DATETIME COMMENT 'when the connection test last ran',
    `check_error` VARCHAR(255) COMMENT 'what the last connection test answered when it failed, never the key',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `ai_connection_code_UNIQUE` (`code`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- ai_model
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `ai_model`;

CREATE TABLE `ai_model`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `provider` VARCHAR(32) NOT NULL COMMENT 'the provider that serves the model, as in ai_connection.provider',
    `name` VARCHAR(128) NOT NULL COMMENT 'the identifier the provider gives the model',
    `title` VARCHAR(255),
    `connection_id` INTEGER COMMENT 'the connection this model belongs to (a self-hosted or compatible endpoint), empty for the catalogue of the provider',
    `input_price` DECIMAL(16,6) DEFAULT 0 NOT NULL COMMENT 'price of a million input tokens, in currency',
    `output_price` DECIMAL(16,6) DEFAULT 0 NOT NULL COMMENT 'price of a million output tokens, in currency',
    `cache_read_price` DECIMAL(16,6) COMMENT 'price of a million input tokens read from the cache, empty when the provider has no cache',
    `cache_write_price` DECIMAL(16,6) COMMENT 'price of a million input tokens written to the cache',
    `currency` VARCHAR(3) DEFAULT 'USD' NOT NULL,
    `context_window` INTEGER COMMENT 'tokens the model reads at most',
    `max_output_tokens` INTEGER COMMENT 'tokens the model writes at most',
    `supports_structured_output` TINYINT(1) DEFAULT 0 NOT NULL,
    `supports_tools` TINYINT(1) DEFAULT 0 NOT NULL,
    `supports_vision` TINYINT(1) DEFAULT 0 NOT NULL,
    `supports_streaming` TINYINT(1) DEFAULT 1 NOT NULL,
    `source` VARCHAR(16) DEFAULT 'catalog' NOT NULL COMMENT 'catalog: from the embedded price list; manual: added or edited by the administrator',
    `active` TINYINT(1) DEFAULT 1 NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `ai_model_provider_name_connection_UNIQUE` (`provider`, `name`, `connection_id`),
    INDEX `idx_ai_model_connection_id` (`connection_id`),
    CONSTRAINT `fk_ai_model_connection_id`
        FOREIGN KEY (`connection_id`)
        REFERENCES `ai_connection` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- ai_tier_assignment
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `ai_tier_assignment`;

CREATE TABLE `ai_tier_assignment`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `tier` VARCHAR(16) NOT NULL COMMENT 'fast, standard or advanced',
    `connection_id` INTEGER NOT NULL,
    `model_id` INTEGER NOT NULL,
    `effort` VARCHAR(16) COMMENT 'how hard the model reasons: low, medium, high, xhigh or max; empty: nothing is sent, the provider keeps its default',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `ai_tier_assignment_tier_UNIQUE` (`tier`),
    INDEX `idx_ai_tier_assignment_connection_id` (`connection_id`),
    INDEX `idx_ai_tier_assignment_model_id` (`model_id`),
    CONSTRAINT `fk_ai_tier_assignment_connection_id`
        FOREIGN KEY (`connection_id`)
        REFERENCES `ai_connection` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT,
    CONSTRAINT `fk_ai_tier_assignment_model_id`
        FOREIGN KEY (`model_id`)
        REFERENCES `ai_model` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- ai_usage_setting
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `ai_usage_setting`;

CREATE TABLE `ai_usage_setting`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `usage_id` VARCHAR(128) NOT NULL COMMENT 'the identifier a module declares, like theliacms.page_generation',
    `enabled` TINYINT(1) DEFAULT 1 NOT NULL,
    `tier` VARCHAR(16) COMMENT 'the range of model for this usage: fast, standard or advanced; empty: the range the module declared',
    `monthly_budget` DECIMAL(16,6) COMMENT 'what the usage may spend in a calendar month, in currency; empty: no budget of its own, a public usage stays inactive',
    `currency` VARCHAR(3) DEFAULT 'USD' NOT NULL,
    `requests_per_minute` INTEGER COMMENT 'requests an actor may send in a minute, empty: the default of the audience',
    `requests_per_day` INTEGER COMMENT 'requests an actor may send in a day, empty: the default of the audience',
    `max_output_tokens` INTEGER COMMENT 'the output limit of every request, empty: the limit of the model',
    `max_input_characters` INTEGER COMMENT 'the size limit of what a person types, in characters, empty: the default of the usage',
    `pinned_connection_id` INTEGER COMMENT 'a connection that replaces the one of the tier for this usage',
    `pinned_model_id` INTEGER COMMENT 'a model that replaces the one of the tier for this usage',
    `effort` VARCHAR(16) COMMENT 'how hard the model reasons for this usage: low, medium, high, xhigh or max; empty: the effort of the tier',
    `guardrails` TEXT COMMENT 'JSON object of the optional guardrails: name to block or annotate, empty: those the usage declares',
    `transparency_notice` TINYINT(1) DEFAULT 1 NOT NULL COMMENT '0 hides the notice of an interactive usage (AI Act 50(1)): allowed, the usage then shows as not compliant',
    `provenance_mark` TINYINT(1) DEFAULT 0 NOT NULL COMMENT '1 puts the provenance mark on what a generative usage writes (AI Act 50(2)); off by default, the usage then shows as not compliant',
    `store_prompt` TINYINT(1) DEFAULT 0 NOT NULL COMMENT '1 keeps the prompt of each call in the log',
    `prompt_retention_days` INTEGER COMMENT 'days a stored prompt is kept before the maintenance purge removes it',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `ai_usage_setting_usage_id_UNIQUE` (`usage_id`),
    INDEX `idx_ai_usage_setting_pinned_connection_id` (`pinned_connection_id`),
    INDEX `idx_ai_usage_setting_pinned_model_id` (`pinned_model_id`),
    CONSTRAINT `fk_ai_usage_setting_pinned_connection_id`
        FOREIGN KEY (`pinned_connection_id`)
        REFERENCES `ai_connection` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_ai_usage_setting_pinned_model_id`
        FOREIGN KEY (`pinned_model_id`)
        REFERENCES `ai_model` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- ai_usage_log
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `ai_usage_log`;

CREATE TABLE `ai_usage_log`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `usage_id` VARCHAR(128) NOT NULL,
    `module` VARCHAR(55) NOT NULL COMMENT 'the namespace of the usage identifier, the module code in lower case',
    `kind` VARCHAR(16) NOT NULL COMMENT 'completion, stream, or external for a cost a module paid outside the gateway',
    `connection_code` VARCHAR(64) COMMENT 'the code of the connection, kept as text so that the log outlives the connection',
    `provider` VARCHAR(32) COMMENT 'the provider, or the paid service of an external cost',
    `jurisdiction` VARCHAR(8) COMMENT 'eu or non_eu: where the provider processed the data',
    `model` VARCHAR(128) COMMENT 'the model, or the operation of an external cost',
    `input_tokens` INTEGER DEFAULT 0 NOT NULL,
    `output_tokens` INTEGER DEFAULT 0 NOT NULL,
    `cache_read_tokens` INTEGER DEFAULT 0 NOT NULL,
    `cache_write_tokens` INTEGER DEFAULT 0 NOT NULL,
    `cost` DECIMAL(16,8) DEFAULT 0 NOT NULL,
    `currency` VARCHAR(3) DEFAULT 'USD' NOT NULL,
    `actor_type` VARCHAR(16) NOT NULL COMMENT 'admin, customer, visitor or system',
    `actor_hash` VARCHAR(64) NOT NULL COMMENT 'HMAC-SHA256 of the actor with the application secret: counts an actor, never names one',
    `status` VARCHAR(16) NOT NULL COMMENT 'succeeded, failed, blocked, rejected or aborted',
    `error` VARCHAR(255) COMMENT 'why the call was refused or failed, never the prompt',
    `finish_reason` VARCHAR(16) COMMENT 'completed, max_tokens, tool_calls, content_filter or other',
    `latency_ms` INTEGER,
    `guardrail_verdicts` TEXT COMMENT 'JSON list of the guardrail verdicts',
    `correlation_id` VARCHAR(64) COMMENT 'groups the turns of one task, like the steps of a tool loop',
    `provider_request_id` VARCHAR(128) COMMENT 'the identifier the provider gave to the call, what its support asks for',
    `prompt` LONGTEXT COMMENT 'the request as sent, only when the usage stores prompts',
    `prompt_expires_at` DATETIME COMMENT 'when the maintenance purge empties the prompt',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_ai_usage_log_usage_created` (`usage_id`, `created_at`, `cost`),
    INDEX `idx_ai_usage_log_created` (`created_at`, `cost`),
    INDEX `idx_ai_usage_log_status_created` (`status`, `created_at`),
    INDEX `idx_ai_usage_log_correlation_id` (`correlation_id`),
    INDEX `idx_ai_usage_log_prompt_expires_at` (`prompt_expires_at`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- ai_budget_reservation
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `ai_budget_reservation`;

CREATE TABLE `ai_budget_reservation`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `usage_id` VARCHAR(128) NOT NULL,
    `amount` DECIMAL(16,8) NOT NULL COMMENT 'the highest cost the call can reach, held until the call is logged',
    `currency` VARCHAR(3) DEFAULT 'USD' NOT NULL,
    `expires_at` DATETIME NOT NULL COMMENT 'after this date the reservation no longer counts, so that a crashed call does not hold the budget',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_ai_budget_reservation_usage_expires` (`usage_id`, `expires_at`),
    INDEX `idx_ai_budget_reservation_expires_at` (`expires_at`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- ai_tool_token
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `ai_tool_token`;

CREATE TABLE `ai_tool_token`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `admin_id` INTEGER NOT NULL COMMENT 'the administrator the token acts for: his rights, read at each request, bound the token',
    `label` VARCHAR(64) NOT NULL COMMENT 'what the administrator calls this token',
    `token_hash` CHAR(64) NOT NULL COMMENT 'SHA-256 of the token, which is a 256-bit secret shown once: the token itself is never stored',
    `token_prefix` VARCHAR(16) NOT NULL COMMENT 'the first characters of the token, to recognise it in the lists and in the log',
    `all_rights` TINYINT(1) DEFAULT 0 NOT NULL COMMENT '1 gives the token every right of its administrator; 0 limits it to the scopes',
    `scopes` TEXT COMMENT 'JSON list of {resource|module, access}, required and not empty unless all_rights is 1',
    `expires_at` DATETIME NOT NULL,
    `last_used_at` DATETIME,
    `revoked_at` DATETIME COMMENT 'a revoked token is refused at the next request',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `ai_tool_token_token_hash_UNIQUE` (`token_hash`),
    INDEX `idx_ai_tool_token_admin_id` (`admin_id`),
    CONSTRAINT `fk_ai_tool_token_admin_id`
        FOREIGN KEY (`admin_id`)
        REFERENCES `admin` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- ai_tool_approval
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `ai_tool_approval`;

CREATE TABLE `ai_tool_approval`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `tool_name` VARCHAR(64) NOT NULL,
    `module` VARCHAR(55) NOT NULL COMMENT 'the module that declares the tool, in lower case',
    `acl_resource` VARCHAR(255) COMMENT 'the right the tool declared when it proposed: the approver must hold it today and the tool must still declare it',
    `acl_module` VARCHAR(55),
    `acl_access` VARCHAR(8) NOT NULL,
    `target` VARCHAR(128) NOT NULL COMMENT 'what the change touches, like product_sale_elements:42',
    `summary` VARCHAR(512) NOT NULL COMMENT 'written by the tool from a request of the model: untrusted text, always shown escaped',
    `original_arguments` TEXT NOT NULL COMMENT 'JSON: what the model asked',
    `arguments` TEXT NOT NULL COMMENT 'JSON: what applies, those of the approver when he amended them',
    `before_state` TEXT NOT NULL COMMENT 'JSON',
    `after_state` TEXT NOT NULL COMMENT 'JSON',
    `amended` TINYINT(1) DEFAULT 0 NOT NULL,
    `status` VARCHAR(16) DEFAULT 'pending' NOT NULL COMMENT 'pending, applying, applied, rejected, failed or expired',
    `channel` VARCHAR(16) NOT NULL COMMENT 'gateway or mcp',
    `usage_id` VARCHAR(128),
    `correlation_id` VARCHAR(64),
    `proposed_by_type` VARCHAR(16) NOT NULL COMMENT 'admin, customer, visitor or system',
    `proposed_by_hash` VARCHAR(64) NOT NULL COMMENT 'HMAC-SHA256 of the actor with the application secret',
    `proposed_by_admin_id` INTEGER COMMENT 'only for an administrator; empty once he is deleted, proposed_by_admin_login keeps the trace',
    `proposed_by_admin_login` VARCHAR(255),
    `token_id` INTEGER,
    `token_prefix` VARCHAR(16),
    `expires_at` DATETIME NOT NULL,
    `decided_by_admin_id` INTEGER,
    `decided_by_admin_login` VARCHAR(255),
    `decided_at` DATETIME,
    `decision_note` VARCHAR(255),
    `error` VARCHAR(255) COMMENT 'why applying failed, never an argument',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_ai_tool_approval_status_expires` (`status`, `expires_at`),
    INDEX `idx_ai_tool_approval_tool_status` (`tool_name`, `status`),
    INDEX `idx_ai_tool_approval_proposed_by_admin_id` (`proposed_by_admin_id`),
    INDEX `idx_ai_tool_approval_token_id` (`token_id`),
    INDEX `idx_ai_tool_approval_decided_by_admin_id` (`decided_by_admin_id`),
    INDEX `idx_ai_tool_approval_correlation_id` (`correlation_id`),
    CONSTRAINT `fk_ai_tool_approval_proposed_by_admin_id`
        FOREIGN KEY (`proposed_by_admin_id`)
        REFERENCES `admin` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_ai_tool_approval_token_id`
        FOREIGN KEY (`token_id`)
        REFERENCES `ai_tool_token` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_ai_tool_approval_decided_by_admin_id`
        FOREIGN KEY (`decided_by_admin_id`)
        REFERENCES `admin` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- ai_tool_call_log
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `ai_tool_call_log`;

CREATE TABLE `ai_tool_call_log`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `tool_name` VARCHAR(64) NOT NULL,
    `module` VARCHAR(55) NOT NULL COMMENT 'the module that declares the tool in lower case, empty for an unknown name',
    `effect` VARCHAR(8) NOT NULL COMMENT 'read, write or unknown',
    `channel` VARCHAR(16) NOT NULL COMMENT 'gateway or mcp',
    `status` VARCHAR(24) NOT NULL COMMENT 'succeeded, pending_approval, invalid_arguments, unknown_tool, denied, limited, result_too_large or failed',
    `error` VARCHAR(255) COMMENT 'why the call failed or was refused, never an argument',
    `usage_id` VARCHAR(128),
    `correlation_id` VARCHAR(64) COMMENT 'joins the calls of one task to the turns of ai_usage_log',
    `actor_type` VARCHAR(16) NOT NULL COMMENT 'admin, customer, visitor or system',
    `actor_hash` VARCHAR(64) NOT NULL COMMENT 'HMAC-SHA256 of the actor with the application secret',
    `admin_id` INTEGER COMMENT 'in clear for an administrator only; customers and visitors are known by their hash',
    `admin_login` VARCHAR(255),
    `token_id` INTEGER,
    `token_prefix` VARCHAR(16),
    `approval_id` INTEGER,
    `arguments` TEXT COMMENT 'JSON of at most 4096 bytes, marked when cut; emptied by the maintenance purge after 30 days',
    `arguments_expires_at` DATETIME COMMENT 'when the maintenance purge empties the arguments',
    `result_bytes` INTEGER,
    `latency_ms` INTEGER,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_ai_tool_call_log_tool_created` (`tool_name`, `created_at`),
    INDEX `idx_ai_tool_call_log_status_created` (`status`, `created_at`),
    INDEX `idx_ai_tool_call_log_admin_created` (`admin_id`, `created_at`),
    INDEX `idx_ai_tool_call_log_token_id` (`token_id`),
    INDEX `idx_ai_tool_call_log_approval_id` (`approval_id`),
    INDEX `idx_ai_tool_call_log_correlation_id` (`correlation_id`),
    INDEX `idx_ai_tool_call_log_arguments_expires_at` (`arguments_expires_at`),
    INDEX `idx_ai_tool_call_log_created` (`created_at`),
    CONSTRAINT `fk_ai_tool_call_log_admin_id`
        FOREIGN KEY (`admin_id`)
        REFERENCES `admin` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_ai_tool_call_log_token_id`
        FOREIGN KEY (`token_id`)
        REFERENCES `ai_tool_token` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_ai_tool_call_log_approval_id`
        FOREIGN KEY (`approval_id`)
        REFERENCES `ai_tool_approval` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- profile_resource
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `profile_resource`;

CREATE TABLE `profile_resource`
(
    `profile_id` INTEGER NOT NULL,
    `resource_id` INTEGER NOT NULL,
    `access` INTEGER DEFAULT 0 NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`profile_id`,`resource_id`),
    INDEX `idx_profile_resource_profile_id` (`profile_id`),
    INDEX `idx_profile_resource_resource_id` (`resource_id`),
    CONSTRAINT `fk_profile_resource_profile_id`
        FOREIGN KEY (`profile_id`)
        REFERENCES `profile` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_profile_resource_resource_id`
        FOREIGN KEY (`resource_id`)
        REFERENCES `resource` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- profile_module
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `profile_module`;

CREATE TABLE `profile_module`
(
    `profile_id` INTEGER NOT NULL,
    `module_id` INTEGER NOT NULL,
    `access` TINYINT DEFAULT 0,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`profile_id`,`module_id`),
    INDEX `idx_profile_module_profile_id` (`profile_id`),
    INDEX `idx_profile_module_module_id` (`module_id`),
    CONSTRAINT `fk_profile_module_profile_id`
        FOREIGN KEY (`profile_id`)
        REFERENCES `profile` (`id`)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT `fk_profile_module_module_id`
        FOREIGN KEY (`module_id`)
        REFERENCES `module` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- message
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `message`;

CREATE TABLE `message`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(255) NOT NULL,
    `secured` TINYINT,
    `text_layout_file_name` VARCHAR(255),
    `text_template_file_name` VARCHAR(255),
    `html_layout_file_name` VARCHAR(255),
    `html_template_file_name` VARCHAR(255),
    `created_at` DATETIME,
    `updated_at` DATETIME,
    `version` INTEGER DEFAULT 0,
    `version_created_at` DATETIME,
    `version_created_by` VARCHAR(100),
    PRIMARY KEY (`id`),
    UNIQUE INDEX `name_UNIQUE` (`name`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- coupon
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `coupon`;

CREATE TABLE `coupon`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `code` VARCHAR(45) COMMENT 'the code the customer types, empty on a promotion that applies on its own',
    `trigger_mode` VARCHAR(20) DEFAULT 'code' NOT NULL COMMENT 'what makes the promotion apply: code, the customer types it, or automatic, the cart matching the conditions is enough',
    `type` VARCHAR(255) NOT NULL,
    `serialized_effects` LONGTEXT NOT NULL,
    `is_enabled` TINYINT(1) NOT NULL,
    `start_date` DATETIME,
    `expiration_date` DATETIME,
    `max_usage` INTEGER NOT NULL,
    `is_cumulative` TINYINT(1) NOT NULL,
    `is_removing_postage` TINYINT(1) NOT NULL,
    `is_available_on_special_offers` TINYINT(1) NOT NULL,
    `is_used` TINYINT(1) NOT NULL,
    `serialized_conditions` TEXT NOT NULL,
    `per_customer_usage_count` TINYINT(1) NOT NULL,
    `priority` INTEGER DEFAULT 0 NOT NULL COMMENT 'the order in which promotions are considered, lowest first, a tie going to the oldest promotion',
    `stop_processing` TINYINT(1) DEFAULT 0 NOT NULL COMMENT 'once this promotion applies, the promotions after it are set aside',
    `sale_unit_id` INTEGER COMMENT 'the sale unit this promotion belongs to, NULL for a national promotion, which every sale unit falls back to',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    `version` INTEGER DEFAULT 0,
    `version_created_at` DATETIME,
    `version_created_by` VARCHAR(100),
    PRIMARY KEY (`id`),
    UNIQUE INDEX `uk_coupon_code_sale_unit_id` (`code`, `sale_unit_id`),
    INDEX `idx_coupon_sale_unit_id` (`sale_unit_id`),
    INDEX `idx_is_enabled` (`is_enabled`),
    INDEX `idx_is_used` (`is_used`),
    INDEX `idx_type` (`type`),
    INDEX `idx_expiration_date` (`expiration_date`),
    INDEX `idx_is_cumulative` (`is_cumulative`),
    INDEX `idx_is_removing_postage` (`is_removing_postage`),
    INDEX `idx_max_usage` (`max_usage`),
    INDEX `idx_is_available_on_special_offers` (`is_available_on_special_offers`),
    INDEX `idx_start_date` (`start_date`),
    INDEX `idx_trigger_mode` (`trigger_mode`),
    INDEX `idx_coupon_priority` (`priority`),
    CONSTRAINT `fk_coupon_sale_unit_id`
        FOREIGN KEY (`sale_unit_id`)
        REFERENCES `sale_unit` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- admin_log
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `admin_log`;

CREATE TABLE `admin_log`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `admin_login` VARCHAR(255),
    `admin_firstname` VARCHAR(255),
    `admin_lastname` VARCHAR(255),
    `resource` VARCHAR(255),
    `resource_id` INTEGER,
    `action` VARCHAR(255),
    `message` TEXT,
    `request` LONGTEXT,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_admin_log_resource_resource_id` (`resource`, `resource_id`),
    INDEX `idx_admin_log_created_at` (`created_at`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- sales_rep_portfolio
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `sales_rep_portfolio`;

CREATE TABLE `sales_rep_portfolio`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `admin_id` INTEGER NOT NULL,
    `customer_id` INTEGER COMMENT 'the customer assigned to the representative; exactly one of customer_id, customer_group_id and company_id is set',
    `customer_group_id` INTEGER COMMENT 'the customer group whose customers are assigned to the representative; exactly one of customer_id, customer_group_id and company_id is set',
    `company_id` INTEGER COMMENT 'the company whose buyers are assigned to the representative; exactly one of customer_id, customer_group_id and company_id is set',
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
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- impersonation_log
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `impersonation_log`;

CREATE TABLE `impersonation_log`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `admin_id` INTEGER NOT NULL COMMENT 'the administrator who impersonated the customer',
    `admin_login` VARCHAR(100) NOT NULL COMMENT 'the login of the administrator when the impersonation started, kept readable once the administrator is deleted',
    `customer_id` INTEGER NOT NULL COMMENT 'the customer impersonated',
    `token_fingerprint` CHAR(64) NOT NULL COMMENT 'SHA-256 of the entry token, in hexadecimal; the key makes a token usable once',
    `started_at` DATETIME NOT NULL,
    `ended_at` DATETIME COMMENT 'NULL while the impersonation runs',
    `end_reason` VARCHAR(32) COMMENT 'why the impersonation ended: resumed (the administrator took their identity back), out_of_portfolio, revoked (the right was taken away), admin_logout or expired; NULL while it runs',
    `ip_address` VARCHAR(45) COMMENT 'the address the impersonation was started from',
    `orders_count` INTEGER DEFAULT 0 NOT NULL COMMENT 'the orders placed during the impersonation',
    PRIMARY KEY (`id`),
    UNIQUE INDEX `impersonation_log_token_fingerprint_unique` (`token_fingerprint`),
    INDEX `idx_impersonation_log_admin_id_started_at` (`admin_id`, `started_at`),
    INDEX `idx_impersonation_log_customer_id_started_at` (`customer_id`, `started_at`),
    INDEX `idx_impersonation_log_started_at` (`started_at`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- content_folder
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `content_folder`;

CREATE TABLE `content_folder`
(
    `content_id` INTEGER NOT NULL,
    `folder_id` INTEGER NOT NULL,
    `default_folder` TINYINT(1),
    `position` INTEGER NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`content_id`,`folder_id`),
    INDEX `idx_content_folder_content_id` (`content_id`),
    INDEX `idx_content_folder_folder_id` (`folder_id`),
    INDEX `idx_content_folder_default` (`default_folder`),
    CONSTRAINT `fk_content_folder_content_id`
        FOREIGN KEY (`content_id`)
        REFERENCES `content` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_content_folder_folder_id`
        FOREIGN KEY (`folder_id`)
        REFERENCES `folder` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- gift_wrapping
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `gift_wrapping`;

CREATE TABLE `gift_wrapping`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `code` VARCHAR(64) NOT NULL COMMENT 'the name the cart, the order lines and the code refer this wrapping by',
    `price` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL COMMENT 'the price of the service, tax excluded, the way a product price is stored',
    `tax_rule_id` INTEGER NOT NULL,
    `active` TINYINT DEFAULT 1 NOT NULL COMMENT 'a wrapping turned off is no longer offered at checkout, and is kept so the orders already placed keep reading',
    `position` INTEGER DEFAULT 0 NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `gift_wrapping_code_UNIQUE` (`code`),
    INDEX `idx_gift_wrapping_tax_rule_id` (`tax_rule_id`),
    CONSTRAINT `fk_gift_wrapping_tax_rule_id`
        FOREIGN KEY (`tax_rule_id`)
        REFERENCES `tax_rule` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- gift_wrapping_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `gift_wrapping_i18n`;

CREATE TABLE `gift_wrapping_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    `description` TEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `gift_wrapping_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `gift_wrapping` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- cart
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `cart`;

CREATE TABLE `cart`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `token` VARCHAR(255),
    `customer_id` INTEGER,
    `address_delivery_id` INTEGER,
    `address_invoice_id` INTEGER,
    `delivery_module_id` INTEGER,
    `payment_module_id` INTEGER,
    `customer_payment_method_id` INTEGER,
    `postage` DECIMAL(10, 2),
    `postage_tax` DECIMAL(10, 2),
    `postage_tax_rule_title` VARCHAR(255),
    `currency_id` INTEGER,
    `discount` DECIMAL(16,6) DEFAULT 0.000000,
    `gift_wrapping_id` INTEGER COMMENT 'the gift wrapping the buyer picked, at most one, null while they picked none',
    `gift_message` TEXT COMMENT 'the note the buyer wrote for whoever receives the parcel, distinct from any comment addressed to the merchant',
    `delivery_date` DATE COMMENT 'the delivery day the buyer picked for the selected carrier, NULL while they picked none',
    `delivery_slot_id` INTEGER COMMENT 'the slot of that day the buyer picked, when the carrier offers slots',
    `sale_unit_id` INTEGER COMMENT 'the sale unit the cart was last priced and stocked for, NULL for a national cart',
    `quote_id` INTEGER COMMENT 'the quote the cart carries the accepted revision of, NULL for an ordinary cart',
    `quote_revision` INTEGER COMMENT 'the number of the accepted revision of the quote',
    `set_aside_cart_id` INTEGER COMMENT 'the ordinary cart of the buyer, set aside while the cart of a quote takes its place',
    `order_approval_request_id` INTEGER COMMENT 'the accepted approval request the cart was rebuilt from: its lines keep the frozen prices of the request; NULL for any other cart',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `token_UNIQUE` (`token`),
    INDEX `idx_cart_customer_id` (`customer_id`),
    INDEX `idx_cart_gift_wrapping_id` (`gift_wrapping_id`),
    INDEX `idx_cart_delivery_slot_id` (`delivery_slot_id`),
    INDEX `idx_cart_address_delivery_id` (`address_delivery_id`),
    INDEX `idx_cart_address_invoice_id` (`address_invoice_id`),
    INDEX `idx_cart_currency_id` (`currency_id`),
    INDEX `idx_cart_sale_unit_id` (`sale_unit_id`),
    INDEX `idx_cart_customer_payment_method_id` (`customer_payment_method_id`),
    INDEX `idx_cart_quote_id` (`quote_id`),
    INDEX `idx_cart_set_aside_cart_id` (`set_aside_cart_id`),
    INDEX `idx_cart_order_approval_request_id` (`order_approval_request_id`),
    CONSTRAINT `fk_cart_customer_id`
        FOREIGN KEY (`customer_id`)
        REFERENCES `customer` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_cart_address_delivery_id`
        FOREIGN KEY (`address_delivery_id`)
        REFERENCES `cart_address` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT,
    CONSTRAINT `fk_cart_address_invoice_id`
        FOREIGN KEY (`address_invoice_id`)
        REFERENCES `cart_address` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT,
    CONSTRAINT `fk_cart_currency_id`
        FOREIGN KEY (`currency_id`)
        REFERENCES `currency` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_cart_delivery_module_id`
        FOREIGN KEY (`delivery_module_id`)
        REFERENCES `module` (`id`)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    CONSTRAINT `fk_cart_payment_module_id`
        FOREIGN KEY (`payment_module_id`)
        REFERENCES `module` (`id`)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    CONSTRAINT `fk_cart_gift_wrapping_id`
        FOREIGN KEY (`gift_wrapping_id`)
        REFERENCES `gift_wrapping` (`id`)
        ON DELETE SET NULL
        ON UPDATE RESTRICT,
    CONSTRAINT `fk_cart_delivery_slot_id`
        FOREIGN KEY (`delivery_slot_id`)
        REFERENCES `delivery_slot` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_cart_sale_unit_id`
        FOREIGN KEY (`sale_unit_id`)
        REFERENCES `sale_unit` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_cart_customer_payment_method_id`
        FOREIGN KEY (`customer_payment_method_id`)
        REFERENCES `customer_payment_method` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_cart_quote_id`
        FOREIGN KEY (`quote_id`)
        REFERENCES `quote` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_cart_set_aside_cart_id`
        FOREIGN KEY (`set_aside_cart_id`)
        REFERENCES `cart` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_cart_order_approval_request_id`
        FOREIGN KEY (`order_approval_request_id`)
        REFERENCES `order_approval_request` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- cart_address
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `cart_address`;

CREATE TABLE `cart_address`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `customer_title_id` INTEGER,
    `address_id` INTEGER,
    `company` VARCHAR(255),
    `siret` VARCHAR(20),
    `vat_number` VARCHAR(20),
    `vat_verified_at` DATETIME COMMENT 'when a verification service last confirmed the VAT number, NULL as long as none has, which is what keeps an unverified address taxed',
    `vat_verified_name` VARCHAR(255) COMMENT 'the business name the verification service returned for the VAT number, when it discloses one',
    `firstname` VARCHAR(255) NOT NULL,
    `lastname` VARCHAR(255) NOT NULL,
    `address1` VARCHAR(255) NOT NULL,
    `address2` VARCHAR(255),
    `address3` VARCHAR(255),
    `zipcode` VARCHAR(10) NOT NULL,
    `city` VARCHAR(255) NOT NULL,
    `phone` VARCHAR(20),
    `cellphone` VARCHAR(20),
    `country_id` INTEGER NOT NULL,
    `state_id` INTEGER,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `fk_cart_address_customer_title_id_idx` (`customer_title_id`),
    INDEX `fk_addres_id_idx` (`customer_title_id`),
    INDEX `fk_cart_address_country_id_idx` (`country_id`),
    INDEX `fk_cart_address_state_id_idx` (`state_id`),
    CONSTRAINT `fk_cart_address_customer_title_id`
    FOREIGN KEY (`customer_title_id`)
    REFERENCES `customer_title` (`id`)
    ON UPDATE RESTRICT
    ON DELETE RESTRICT,
    CONSTRAINT `fk_cart_address_country_id`
    FOREIGN KEY (`country_id`)
    REFERENCES `country` (`id`)
    ON UPDATE RESTRICT
    ON DELETE RESTRICT,
    CONSTRAINT `fk_cart_address_state_id`
    FOREIGN KEY (`state_id`)
    REFERENCES `state` (`id`)
    ON UPDATE RESTRICT
    ON DELETE RESTRICT,
    CONSTRAINT `fk_address_id`
    FOREIGN KEY (`address_id`)
    REFERENCES `address` (`id`)
    ON UPDATE RESTRICT
    ON DELETE SET NULL
    ) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- cart_item
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `cart_item`;

CREATE TABLE `cart_item`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `cart_id` INTEGER NOT NULL,
    `product_id` INTEGER NOT NULL,
    `quantity` DOUBLE DEFAULT 1,
    `product_sale_elements_id` INTEGER NOT NULL,
    `price` DECIMAL(16,6) DEFAULT 0.000000,
    `promo_price` DECIMAL(16,6) DEFAULT 0.000000,
    `price_end_of_life` DATETIME,
    `promo` INTEGER,
    `is_offered` TINYINT DEFAULT 0 NOT NULL COMMENT 'the line was put in the cart by a promotion, not by the customer, and the customer may neither change nor remove it',
    `offered_by_coupon_id` INTEGER COMMENT 'the coupon that offers the line, read to take the line back when the promotion no longer applies',
    `bundle_composition` TEXT COMMENT 'the components a customer chose for a bundle line, as canonical JSON; null outside a bundle',
    `reserved_until` DATETIME COMMENT 'the stock of the line is held for the cart until this moment; null or past: not held',
    `reserved_quantity` DOUBLE COMMENT 'the quantity the listeners of the reservations were told the line holds, read to tell its release; null: nothing told',
    `reserved_since` DATETIME COMMENT 'the moment the line was first held since its last release; a hold is never pushed back past a bound from it',
    `price_list_id` INTEGER COMMENT 'the price list whose line priced this line; no foreign key, so that the trace outlives the list and the cart is priced again once the list is gone',
    `subscription_plan_id` INTEGER COMMENT 'the subscription plan the line is bought on; NULL: a one-off purchase',
    `quote_item_id` INTEGER COMMENT 'the line of a quote the line carries the frozen price of; NULL for an ordinary line',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_cart_item_cart_id` (`cart_id`),
    INDEX `idx_cart_item_product_id` (`product_id`),
    INDEX `idx_cart_item_product_sale_elements_id` (`product_sale_elements_id`),
    INDEX `idx_cart_item_pse_reserved_until` (`product_sale_elements_id`, `reserved_until`),
    INDEX `idx_cart_item_reserved_until` (`reserved_until`),
    INDEX `idx_cart_item_offered_by_coupon_id` (`offered_by_coupon_id`),
    INDEX `idx_cart_item_price_list_id` (`price_list_id`),
    INDEX `fk_cart_item_subscription_plan_id_idx` (`subscription_plan_id`),
    INDEX `idx_cart_item_quote_item_id` (`quote_item_id`),
    CONSTRAINT `fk_cart_item_cart_id`
        FOREIGN KEY (`cart_id`)
        REFERENCES `cart` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_cart_item_product_id`
        FOREIGN KEY (`product_id`)
        REFERENCES `product` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_cart_item_product_sale_elements_id`
        FOREIGN KEY (`product_sale_elements_id`)
        REFERENCES `product_sale_elements` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_cart_item_subscription_plan_id`
        FOREIGN KEY (`subscription_plan_id`)
        REFERENCES `subscription_plan` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_cart_item_quote_item_id`
        FOREIGN KEY (`quote_item_id`)
        REFERENCES `quote_item` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- product_price
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `product_price`;

CREATE TABLE `product_price`
(
    `product_sale_elements_id` INTEGER NOT NULL,
    `currency_id` INTEGER NOT NULL,
    `price` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL,
    `promo_price` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL,
    `from_default_currency` TINYINT(1) DEFAULT 1 NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`product_sale_elements_id`,`currency_id`),
    INDEX `idx_product_price_product_sale_elements_id` (`product_sale_elements_id`),
    INDEX `idx_product_price_currency_id` (`currency_id`),
    CONSTRAINT `fk_product_price_product_sale_elements_id`
        FOREIGN KEY (`product_sale_elements_id`)
        REFERENCES `product_sale_elements` (`id`)
        ON DELETE CASCADE,
    CONSTRAINT `fk_product_price_currency_id`
        FOREIGN KEY (`currency_id`)
        REFERENCES `currency` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- category_image
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `category_image`;

CREATE TABLE `category_image`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `category_id` INTEGER NOT NULL,
    `visible` TINYINT DEFAULT 1 NOT NULL,
    `decorative` TINYINT DEFAULT 0 NOT NULL COMMENT 'a decorative image carries no information and is published with an empty alt attribute; the flag tells it apart from an image not described yet',
    `position` INTEGER,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_category_image_category_id` (`category_id`),
    INDEX `idx_category_image_category_id_position` (`category_id`, `position`),
    CONSTRAINT `fk_category_image_category_id`
        FOREIGN KEY (`category_id`)
        REFERENCES `category` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- folder_image
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `folder_image`;

CREATE TABLE `folder_image`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `folder_id` INTEGER NOT NULL,
    `visible` TINYINT DEFAULT 1 NOT NULL,
    `decorative` TINYINT DEFAULT 0 NOT NULL COMMENT 'a decorative image carries no information and is published with an empty alt attribute; the flag tells it apart from an image not described yet',
    `position` INTEGER,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_folder_image_folder_id` (`folder_id`),
    INDEX `idx_folder_image_folder_id_position` (`folder_id`, `position`),
    CONSTRAINT `fk_folder_image_folder_id`
        FOREIGN KEY (`folder_id`)
        REFERENCES `folder` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- content_image
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `content_image`;

CREATE TABLE `content_image`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `content_id` INTEGER NOT NULL,
    `visible` TINYINT DEFAULT 1 NOT NULL,
    `decorative` TINYINT DEFAULT 0 NOT NULL COMMENT 'a decorative image carries no information and is published with an empty alt attribute; the flag tells it apart from an image not described yet',
    `position` INTEGER,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_content_image_content_id` (`content_id`),
    INDEX `idx_content_image_content_id_position` (`content_id`, `position`),
    CONSTRAINT `fk_content_image_content_id`
        FOREIGN KEY (`content_id`)
        REFERENCES `content` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- category_document
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `category_document`;

CREATE TABLE `category_document`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `category_id` INTEGER NOT NULL,
    `file` VARCHAR(255) NOT NULL,
    `visible` TINYINT DEFAULT 1 NOT NULL,
    `position` INTEGER,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_category_document_category_id` (`category_id`),
    CONSTRAINT `fk_catgory_document_category_id`
        FOREIGN KEY (`category_id`)
        REFERENCES `category` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- content_document
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `content_document`;

CREATE TABLE `content_document`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `content_id` INTEGER NOT NULL,
    `file` VARCHAR(255) NOT NULL,
    `visible` TINYINT DEFAULT 1 NOT NULL,
    `position` INTEGER,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_content_document_content_id` (`content_id`),
    CONSTRAINT `fk_content_document_content_id`
        FOREIGN KEY (`content_id`)
        REFERENCES `content` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- folder_document
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `folder_document`;

CREATE TABLE `folder_document`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `folder_id` INTEGER NOT NULL,
    `file` VARCHAR(255) NOT NULL,
    `visible` TINYINT DEFAULT 1 NOT NULL,
    `position` INTEGER,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_folder_document_folder_id` (`folder_id`),
    CONSTRAINT `fk_folder_document_folder_id`
        FOREIGN KEY (`folder_id`)
        REFERENCES `folder` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- product_associated_content
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `product_associated_content`;

CREATE TABLE `product_associated_content`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `product_id` INTEGER NOT NULL,
    `content_id` INTEGER NOT NULL,
    `position` INTEGER NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_product_associated_content_product_id` (`product_id`),
    INDEX `idx_product_associated_content_content_id` (`content_id`),
    CONSTRAINT `fk_product_associated_content_product_id`
        FOREIGN KEY (`product_id`)
        REFERENCES `product` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_product_associated_content_content_id`
        FOREIGN KEY (`content_id`)
        REFERENCES `content` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- product_excluded_delivery_module
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `product_excluded_delivery_module`;

CREATE TABLE `product_excluded_delivery_module`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `product_id` INTEGER NOT NULL,
    `module_id` INTEGER NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `product_excluded_delivery_module_UNIQUE` (`product_id`, `module_id`),
    INDEX `idx_product_excluded_delivery_module_module_id` (`module_id`),
    CONSTRAINT `fk_product_excluded_delivery_module_product_id`
        FOREIGN KEY (`product_id`)
        REFERENCES `product` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_product_excluded_delivery_module_module_id`
        FOREIGN KEY (`module_id`)
        REFERENCES `module` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- destination_restriction
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `destination_restriction`;

CREATE TABLE `destination_restriction`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `code` VARCHAR(64) NOT NULL COMMENT 'the name the import and the API refer this group by',
    `mode` TINYINT DEFAULT 0 NOT NULL COMMENT '0: the listed destinations are refused, 1: only the listed destinations are served',
    `active` TINYINT DEFAULT 1 NOT NULL COMMENT 'a group turned off refuses nothing, and is kept with its products',
    `position` INTEGER DEFAULT 0 NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `destination_restriction_code_UNIQUE` (`code`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- destination_restriction_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `destination_restriction_i18n`;

CREATE TABLE `destination_restriction_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    `reason` TEXT COMMENT 'why the products of the group do not ship there, shown to the buyer',
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `destination_restriction_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `destination_restriction` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- destination_restriction_country
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `destination_restriction_country`;

CREATE TABLE `destination_restriction_country`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `destination_restriction_id` INTEGER NOT NULL,
    `country_id` INTEGER NOT NULL,
    `state_id` INTEGER COMMENT 'null: the whole country, its regions included',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_destination_restriction_country_restriction_id` (`destination_restriction_id`),
    INDEX `idx_destination_restriction_country_country_id` (`country_id`),
    INDEX `idx_destination_restriction_country_state_id` (`state_id`),
    CONSTRAINT `fk_destination_restriction_country_restriction_id`
        FOREIGN KEY (`destination_restriction_id`)
        REFERENCES `destination_restriction` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_destination_restriction_country_country_id`
        FOREIGN KEY (`country_id`)
        REFERENCES `country` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_destination_restriction_country_state_id`
        FOREIGN KEY (`state_id`)
        REFERENCES `state` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- product_destination_restriction
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `product_destination_restriction`;

CREATE TABLE `product_destination_restriction`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `product_id` INTEGER NOT NULL,
    `destination_restriction_id` INTEGER NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `product_destination_restriction_UNIQUE` (`product_id`, `destination_restriction_id`),
    INDEX `idx_product_destination_restriction_restriction_id` (`destination_restriction_id`),
    CONSTRAINT `fk_product_destination_restriction_product_id`
        FOREIGN KEY (`product_id`)
        REFERENCES `product` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_product_destination_restriction_restriction_id`
        FOREIGN KEY (`destination_restriction_id`)
        REFERENCES `destination_restriction` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- product_bundle_item
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `product_bundle_item`;

CREATE TABLE `product_bundle_item`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `bundle_product_id` INTEGER NOT NULL,
    `product_sale_elements_id` INTEGER COMMENT 'null once the sale element is deleted: the line stays, the bundle is no longer sellable if the line was required',
    `quantity` DECIMAL(16,6) DEFAULT 1.000000 NOT NULL COMMENT 'quantity of the component in one bundle; the fixed quantity when min and max are null',
    `min_quantity` DECIMAL(16,6) COMMENT 'lowest quantity a customer may choose for an optional component',
    `max_quantity` DECIMAL(16,6) COMMENT 'highest quantity a customer may choose for an optional component',
    `required` TINYINT DEFAULT 1 NOT NULL COMMENT 'a required component is always part of the bundle',
    `position` INTEGER DEFAULT 0 NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `uniq_product_bundle_item_bundle_product_sale_elements` (`bundle_product_id`, `product_sale_elements_id`),
    INDEX `idx_product_bundle_item_bundle_product_position` (`bundle_product_id`, `position`),
    INDEX `idx_product_bundle_item_product_sale_elements_id` (`product_sale_elements_id`),
    CONSTRAINT `fk_product_bundle_item_bundle_product_id`
        FOREIGN KEY (`bundle_product_id`)
        REFERENCES `product` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_product_bundle_item_product_sale_elements_id`
        FOREIGN KEY (`product_sale_elements_id`)
        REFERENCES `product_sale_elements` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- category_associated_content
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `category_associated_content`;

CREATE TABLE `category_associated_content`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `category_id` INTEGER NOT NULL,
    `content_id` INTEGER NOT NULL,
    `position` INTEGER NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_category_associated_content_category_id` (`category_id`),
    INDEX `idx_category_associated_content_content_id` (`content_id`),
    CONSTRAINT `fk_category_associated_content_category_id`
        FOREIGN KEY (`category_id`)
        REFERENCES `category` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_category_associated_content_content_id`
        FOREIGN KEY (`content_id`)
        REFERENCES `content` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- rewriting_url
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `rewriting_url`;

CREATE TABLE `rewriting_url`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `url` VARBINARY(255) NOT NULL,
    `view` VARCHAR(255),
    `view_id` VARCHAR(255),
    `view_locale` VARCHAR(255),
    `redirected` INTEGER,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `url_UNIQUE` (`url`),
    INDEX `idx_rewriting_url_redirected` (`redirected`),
    INDEX `idx_rewriting_url` (`view_locale`, `view`, `view_id`, `redirected`),
    CONSTRAINT `fk_rewriting_url_redirected`
        FOREIGN KEY (`redirected`)
        REFERENCES `rewriting_url` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- rewriting_argument
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `rewriting_argument`;

CREATE TABLE `rewriting_argument`
(
    `rewriting_url_id` INTEGER NOT NULL,
    `parameter` VARCHAR(255) NOT NULL,
    `value` VARCHAR(255) NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`rewriting_url_id`,`parameter`,`value`),
    INDEX `idx_rewriting_argument_rewirting_url_id` (`rewriting_url_id`),
    CONSTRAINT `fk_rewriting_argument_rewirting_url_id`
        FOREIGN KEY (`rewriting_url_id`)
        REFERENCES `rewriting_url` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- template
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `template`;

CREATE TABLE `template`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- module_image
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `module_image`;

CREATE TABLE `module_image`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `module_id` INTEGER NOT NULL,
    `visible` TINYINT DEFAULT 1 NOT NULL,
    `position` INTEGER,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_module_image_module_id` (`module_id`),
    INDEX `idx_module_image_module_id_position` (`module_id`, `position`),
    CONSTRAINT `fk_module_image_module_id`
        FOREIGN KEY (`module_id`)
        REFERENCES `module` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- order_product_tax
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `order_product_tax`;

CREATE TABLE `order_product_tax`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `order_product_id` INTEGER NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `description` LONGTEXT,
    `amount` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL,
    `promo_amount` DECIMAL(16,6) DEFAULT 0.000000,
    `tax_rate` DECIMAL(10,4) COMMENT 'the percentage the tax applied, NULL for a tax of a fixed amount and for an order placed before it was kept',
    `tax_country` VARCHAR(2) COMMENT 'the ISO alpha-2 code of the country whose rules taxed it, NULL for an order placed before it was kept',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_ order_product_tax_order_product_id` (`order_product_id`),
    CONSTRAINT `fk_ order_product_tax_order_product_id0`
        FOREIGN KEY (`order_product_id`)
        REFERENCES `order_product` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- order_postage_tax
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `order_postage_tax`;

CREATE TABLE `order_postage_tax`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `order_id` INTEGER NOT NULL,
    `title` VARCHAR(255) NOT NULL COMMENT 'the tax rule this share of the postage follows, frozen the way postage_tax_rule_title is',
    `description` LONGTEXT,
    `untaxed_amount` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL COMMENT 'the share of the untaxed postage this rule applies to',
    `amount` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL COMMENT 'the tax due on that share',
    `tax_rate` DECIMAL(10,4) COMMENT 'the percentage the tax applied, NULL for a tax of a fixed amount and for an order placed before it was kept',
    `tax_country` VARCHAR(2) COMMENT 'the ISO alpha-2 code of the country whose rules taxed it, NULL for an order placed before it was kept',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_order_postage_tax_order_id` (`order_id`),
    CONSTRAINT `fk_order_postage_tax_order_id`
        FOREIGN KEY (`order_id`)
        REFERENCES `order` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- consent
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `consent`;

CREATE TABLE `consent`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `code` VARCHAR(64) NOT NULL COMMENT 'the name the checkout, the order rows and the code refer this consent by',
    `content_id` INTEGER COMMENT 'the content holding the text the buyer consents to, when the shop published one',
    `mandatory` TINYINT DEFAULT 0 NOT NULL COMMENT 'the order is refused as long as this consent is not accepted',
    `active` TINYINT DEFAULT 1 NOT NULL COMMENT 'a consent turned off is no longer asked for, and is kept so the acceptances already collected keep their meaning',
    `position` INTEGER DEFAULT 0 NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `consent_code_UNIQUE` (`code`),
    INDEX `idx_consent_content_id` (`content_id`),
    CONSTRAINT `fk_consent_content_id`
        FOREIGN KEY (`content_id`)
        REFERENCES `content` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- order_consent
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `order_consent`;

CREATE TABLE `order_consent`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `order_id` INTEGER NOT NULL,
    `consent_code` VARCHAR(64) NOT NULL COMMENT 'the consent this answer is about, kept as a plain code: the consent may be deleted, the proof stays',
    `title` VARCHAR(255) NOT NULL COMMENT 'the wording the buyer was shown, frozen the way order_product.title is',
    `description` LONGTEXT COMMENT 'the long text shown under the box, frozen alongside the wording',
    `accepted` TINYINT DEFAULT 0 NOT NULL COMMENT 'whether the box was ticked',
    `answered_at` DATETIME COMMENT 'when the buyer answered the box, which precedes the order it ends up on',
    `ip_address` VARCHAR(45) COMMENT 'the address the answer came from, null when the order was not placed over HTTP',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_order_consent_order_id` (`order_id`),
    CONSTRAINT `fk_order_consent_order_id`
        FOREIGN KEY (`order_id`)
        REFERENCES `order` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- checkout_step
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `checkout_step`;

CREATE TABLE `checkout_step`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `code` VARCHAR(64) NOT NULL COMMENT 'the name the theme, the progression guard and the code refer this step by',
    `position` INTEGER DEFAULT 0 NOT NULL COMMENT 'where the step stands in the tunnel: the cart opens it, the payment comes next to last and the confirmation closes it',
    `active` TINYINT DEFAULT 1 NOT NULL COMMENT 'a step turned off no longer has a screen of its own, and the check it carried is still made when the order is placed',
    `mandatory` TINYINT DEFAULT 0 NOT NULL COMMENT 'a step the shop cannot sell without, which the back office refuses to turn off',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `checkout_step_code_UNIQUE` (`code`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- order_history
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `order_history`;

CREATE TABLE `order_history`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `order_id` INTEGER NOT NULL,
    `event_type` VARCHAR(50) NOT NULL COMMENT 'what happened, as a plain code: the core writes the types it knows, a module writes its own',
    `actor_type` VARCHAR(20) NOT NULL COMMENT 'which kind of author acted: admin, customer, module or system',
    `actor_label` VARCHAR(255) COMMENT 'the author label snapshot (admin login, customer reference, module code), kept when the author is deleted',
    `admin_id` INTEGER COMMENT 'the admin who acted, NULL once that admin is gone',
    `payload` TEXT COMMENT 'the event details as JSON, holding codes and references only',
    `comment` TEXT COMMENT 'the free text carried by the entry, the whole content of a manual note',
    `visible_to_customer` TINYINT DEFAULT 0 NOT NULL COMMENT 'whether the entry is shown to the customer alongside the order',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_order_history_order_id` (`order_id`),
    INDEX `idx_order_history_created_at` (`created_at`),
    INDEX `fi_order_history_admin_id` (`admin_id`),
    CONSTRAINT `fk_order_history_order_id`
        FOREIGN KEY (`order_id`)
        REFERENCES `order` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_order_history_admin_id`
        FOREIGN KEY (`admin_id`)
        REFERENCES `admin` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- order_payment_transaction
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `order_payment_transaction`;

CREATE TABLE `order_payment_transaction`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `order_id` INTEGER NOT NULL,
    `type` VARCHAR(20) NOT NULL COMMENT 'the movement: authorization, capture, refund or void',
    `state` VARCHAR(20) NOT NULL COMMENT 'the outcome: pending, succeeded or failed',
    `amount` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL COMMENT 'the amount moved, in the currency of the line',
    `currency_id` INTEGER NOT NULL,
    `psp_reference` VARCHAR(100) COLLATE 'utf8mb4_bin' COMMENT 'the reference the payment provider gave this movement, as it gave it',
    `parent_id` INTEGER COMMENT 'the authorization a capture or a void applies to',
    `payment_module_id` INTEGER COMMENT 'the payment module behind the movement, NULL once that module is gone',
    `actor_type` VARCHAR(20) NOT NULL COMMENT 'which kind of author acted: admin, module or system',
    `actor_label` VARCHAR(255) COMMENT 'the author label snapshot (admin login, module code), kept when the author is deleted',
    `admin_id` INTEGER COMMENT 'the administrator who triggered the movement, NULL once that admin is gone',
    `error_code` VARCHAR(50) COMMENT 'the error code the provider answered, when the movement failed',
    `error_message` TEXT COMMENT 'the error message the provider answered, kept for the back office, never for the customer',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `order_payment_transaction_reference_UNIQUE` (`order_id`, `type`, `psp_reference`),
    INDEX `fi_order_payment_transaction_currency_id` (`currency_id`),
    INDEX `fi_order_payment_transaction_parent_id` (`parent_id`),
    INDEX `fi_order_payment_transaction_payment_module_id` (`payment_module_id`),
    INDEX `fi_order_payment_transaction_admin_id` (`admin_id`),
    CONSTRAINT `fk_order_payment_transaction_order_id`
        FOREIGN KEY (`order_id`)
        REFERENCES `order` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_order_payment_transaction_currency_id`
        FOREIGN KEY (`currency_id`)
        REFERENCES `currency` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT,
    CONSTRAINT `fk_order_payment_transaction_parent_id`
        FOREIGN KEY (`parent_id`)
        REFERENCES `order_payment_transaction` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_order_payment_transaction_payment_module_id`
        FOREIGN KEY (`payment_module_id`)
        REFERENCES `module` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_order_payment_transaction_admin_id`
        FOREIGN KEY (`admin_id`)
        REFERENCES `admin` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- newsletter
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `newsletter`;

CREATE TABLE `newsletter`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `email` VARCHAR(255) NOT NULL,
    `firstname` VARCHAR(255),
    `lastname` VARCHAR(255),
    `locale` VARCHAR(5),
    `unsubscribed` TINYINT(1) DEFAULT 0 NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `email_UNIQUE` (`email`),
    INDEX `idx_unsubscribed` (`unsubscribed`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- order_coupon
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `order_coupon`;

CREATE TABLE `order_coupon`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `order_id` INTEGER NOT NULL,
    `coupon_id` INTEGER COMMENT 'the coupon the order was placed with, kept to find it again when the code is empty or was changed since',
    `code` VARCHAR(45) COMMENT 'the code the customer typed, empty on a promotion that applied on its own',
    `type` VARCHAR(255) NOT NULL,
    `serialized_effects` LONGTEXT COMMENT 'the effects the coupon carried when the order was placed, copied from the coupon so a later change never rewrites the order',
    `amount` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `short_description` TEXT NOT NULL,
    `description` LONGTEXT NOT NULL,
    `start_date` DATETIME,
    `expiration_date` DATETIME NOT NULL,
    `is_cumulative` TINYINT(1) NOT NULL,
    `is_removing_postage` TINYINT(1) NOT NULL,
    `is_available_on_special_offers` TINYINT(1) NOT NULL,
    `serialized_conditions` TEXT NOT NULL,
    `per_customer_usage_count` TINYINT(1) NOT NULL,
    `usage_canceled` TINYINT(1) DEFAULT 0,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_order_coupon_order_id` (`order_id`),
    INDEX `idx_order_coupon_coupon_id` (`coupon_id`),
    CONSTRAINT `fk_order_coupon_order_id`
        FOREIGN KEY (`order_id`)
        REFERENCES `order` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- coupon_country
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `coupon_country`;

CREATE TABLE `coupon_country`
(
    `coupon_id` INTEGER NOT NULL,
    `country_id` INTEGER NOT NULL,
    PRIMARY KEY (`coupon_id`,`country_id`),
    INDEX `fk_country_id_idx` (`country_id`),
    CONSTRAINT `fk_coupon_country_country_id`
        FOREIGN KEY (`country_id`)
        REFERENCES `country` (`id`)
        ON DELETE CASCADE,
    CONSTRAINT `fk_coupon_country_coupon_id`
        FOREIGN KEY (`coupon_id`)
        REFERENCES `coupon` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- coupon_module
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `coupon_module`;

CREATE TABLE `coupon_module`
(
    `coupon_id` INTEGER NOT NULL,
    `module_id` INTEGER NOT NULL,
    PRIMARY KEY (`coupon_id`,`module_id`),
    INDEX `fk_module_id_idx` (`module_id`),
    CONSTRAINT `fk_coupon_module_coupon_id`
        FOREIGN KEY (`coupon_id`)
        REFERENCES `coupon` (`id`)
        ON DELETE CASCADE,
    CONSTRAINT `fk_coupon_module_module_id`
        FOREIGN KEY (`module_id`)
        REFERENCES `module` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- order_coupon_country
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `order_coupon_country`;

CREATE TABLE `order_coupon_country`
(
    `coupon_id` INTEGER NOT NULL,
    `country_id` INTEGER NOT NULL,
    PRIMARY KEY (`coupon_id`,`country_id`),
    INDEX `fk_country_id_idx` (`country_id`),
    CONSTRAINT `fk_order_coupon_country_country_id`
        FOREIGN KEY (`country_id`)
        REFERENCES `country` (`id`)
        ON DELETE CASCADE,
    CONSTRAINT `fk_order_coupon_country_coupon_id`
        FOREIGN KEY (`coupon_id`)
        REFERENCES `order_coupon` (`id`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- order_coupon_module
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `order_coupon_module`;

CREATE TABLE `order_coupon_module`
(
    `coupon_id` INTEGER NOT NULL,
    `module_id` INTEGER NOT NULL,
    PRIMARY KEY (`coupon_id`,`module_id`),
    INDEX `fk_module_id_idx` (`module_id`),
    CONSTRAINT `fk_coupon_module_coupon_id0`
        FOREIGN KEY (`coupon_id`)
        REFERENCES `order_coupon` (`id`)
        ON DELETE CASCADE,
    CONSTRAINT `fk_coupon_module_module_id0`
        FOREIGN KEY (`module_id`)
        REFERENCES `module` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- coupon_customer_count
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `coupon_customer_count`;

CREATE TABLE `coupon_customer_count`
(
    `coupon_id` INTEGER NOT NULL,
    `customer_id` INTEGER NOT NULL,
    `count` INTEGER DEFAULT 0 NOT NULL,
    PRIMARY KEY (`coupon_id`,`customer_id`),
    INDEX `fk_coupon_customer_customer_id_idx` (`customer_id`),
    INDEX `fk_coupon_customer_coupon_id_idx` (`coupon_id`),
    CONSTRAINT `fk_coupon_customer_customer_id`
        FOREIGN KEY (`customer_id`)
        REFERENCES `customer` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_coupon_customer_coupon_id`
        FOREIGN KEY (`coupon_id`)
        REFERENCES `coupon` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- coupon_exclusion
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `coupon_exclusion`;

CREATE TABLE `coupon_exclusion`
(
    `coupon_id` INTEGER NOT NULL,
    `excluded_coupon_id` INTEGER NOT NULL,
    PRIMARY KEY (`coupon_id`,`excluded_coupon_id`),
    INDEX `fk_coupon_exclusion_excluded_coupon_id_idx` (`excluded_coupon_id`),
    CONSTRAINT `fk_coupon_exclusion_coupon_id`
        FOREIGN KEY (`coupon_id`)
        REFERENCES `coupon` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_coupon_exclusion_excluded_coupon_id`
        FOREIGN KEY (`excluded_coupon_id`)
        REFERENCES `coupon` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- brand
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `brand`;

CREATE TABLE `brand`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `visible` TINYINT,
    `position` INTEGER,
    `logo_image_id` INTEGER,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `fk_brand_brand_image_idx` (`logo_image_id`),
    CONSTRAINT `fk_logo_image_id_brand_image`
        FOREIGN KEY (`logo_image_id`)
        REFERENCES `brand_image` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- brand_document
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `brand_document`;

CREATE TABLE `brand_document`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `brand_id` INTEGER NOT NULL,
    `file` VARCHAR(255) NOT NULL,
    `visible` TINYINT DEFAULT 1 NOT NULL,
    `position` INTEGER,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_brand_document_brand_id` (`brand_id`),
    CONSTRAINT `fk_brand_document_brand_id`
        FOREIGN KEY (`brand_id`)
        REFERENCES `brand` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- brand_image
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `brand_image`;

CREATE TABLE `brand_image`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `brand_id` INTEGER NOT NULL,
    `visible` TINYINT DEFAULT 1 NOT NULL,
    `decorative` TINYINT DEFAULT 0 NOT NULL COMMENT 'a decorative image carries no information and is published with an empty alt attribute; the flag tells it apart from an image not described yet',
    `position` INTEGER,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_brand_image_brand_id` (`brand_id`),
    CONSTRAINT `fk_brand_image_brand_id`
        FOREIGN KEY (`brand_id`)
        REFERENCES `brand` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- form_firewall
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `form_firewall`;

CREATE TABLE `form_firewall`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `form_name` VARCHAR(255) NOT NULL,
    `ip_address` VARCHAR(45) NOT NULL,
    `attempts` TINYINT DEFAULT 1,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_form_firewall_form_name` (`form_name`),
    INDEX `idx_form_firewall_ip_address` (`ip_address`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- sale
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `sale`;

CREATE TABLE `sale`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `active` TINYINT(1) DEFAULT 0 NOT NULL,
    `display_initial_price` TINYINT(1) DEFAULT 1 NOT NULL,
    `start_date` DATETIME,
    `end_date` DATETIME,
    `price_offset_type` TINYINT,
    `audience_mode` TINYINT DEFAULT 0 NOT NULL COMMENT 'who the operation is open to: 0 everyone, 1 the customers named on it, 2 the customer groups named on it',
    `hide_products` TINYINT(1) DEFAULT 0 NOT NULL COMMENT 'the products of a reserved operation are hidden from the visitors it is not open to, instead of being shown at their usual price',
    `countdown_mode` TINYINT DEFAULT 0 NOT NULL COMMENT 'when the countdown is shown: 0 never, 1 from countdown_lead_hours before the end, 2 from the opening',
    `countdown_lead_hours` INTEGER COMMENT 'how many hours before the end date the countdown starts showing, read only when countdown_mode is 1',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_sales_active_start_end_date` (`active`, `start_date`, `end_date`),
    INDEX `idx_sales_active` (`active`),
    INDEX `idx_sales_active_audience_mode` (`active`, `audience_mode`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- sale_offset_currency
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `sale_offset_currency`;

CREATE TABLE `sale_offset_currency`
(
    `sale_id` INTEGER NOT NULL,
    `currency_id` INTEGER NOT NULL,
    `price_offset_value` FLOAT DEFAULT 0,
    PRIMARY KEY (`sale_id`,`currency_id`),
    INDEX `fk_sale_offset_currency_currency1_idx` (`currency_id`),
    CONSTRAINT `fk_sale_offset_currency_sales_id`
        FOREIGN KEY (`sale_id`)
        REFERENCES `sale` (`id`)
        ON DELETE CASCADE,
    CONSTRAINT `fk_sale_offset_currency_currency_id`
        FOREIGN KEY (`currency_id`)
        REFERENCES `currency` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- sale_product
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `sale_product`;

CREATE TABLE `sale_product`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `sale_id` INTEGER NOT NULL,
    `product_id` INTEGER NOT NULL,
    `attribute_av_id` INTEGER,
    PRIMARY KEY (`id`),
    INDEX `fk_sale_product_product_idx` (`product_id`),
    INDEX `fk_sale_product_attribute_av_idx` (`attribute_av_id`),
    INDEX `idx_sale_product_sales_id_product_id` (`sale_id`, `product_id`),
    CONSTRAINT `fk_sale_product_sales_id`
        FOREIGN KEY (`sale_id`)
        REFERENCES `sale` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_sale_product_product_id`
        FOREIGN KEY (`product_id`)
        REFERENCES `product` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_sale_product_attribute_av_id`
        FOREIGN KEY (`attribute_av_id`)
        REFERENCES `attribute_av` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- sale_customer
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `sale_customer`;

CREATE TABLE `sale_customer`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `sale_id` INTEGER NOT NULL,
    `customer_id` INTEGER NOT NULL COMMENT 'a customer the operation is reserved for, read when audience_mode is 1',
    PRIMARY KEY (`id`),
    UNIQUE INDEX `idx_sale_customer_sales_id_customer_id` (`sale_id`, `customer_id`),
    INDEX `fk_sale_customer_customer_idx` (`customer_id`),
    CONSTRAINT `fk_sale_customer_sales_id`
        FOREIGN KEY (`sale_id`)
        REFERENCES `sale` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_sale_customer_customer_id`
        FOREIGN KEY (`customer_id`)
        REFERENCES `customer` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- sale_customer_group
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `sale_customer_group`;

CREATE TABLE `sale_customer_group`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `sale_id` INTEGER NOT NULL,
    `customer_group_id` INTEGER NOT NULL COMMENT 'a customer group the operation is reserved for, read when audience_mode is 2',
    PRIMARY KEY (`id`),
    UNIQUE INDEX `idx_sale_customer_group_sales_id_group_id` (`sale_id`, `customer_group_id`),
    INDEX `fk_sale_customer_group_group_idx` (`customer_group_id`),
    CONSTRAINT `fk_sale_customer_group_sales_id`
        FOREIGN KEY (`sale_id`)
        REFERENCES `sale` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_sale_customer_group_group_id`
        FOREIGN KEY (`customer_group_id`)
        REFERENCES `customer_group` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- catalog_price_rule
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `catalog_price_rule`;

CREATE TABLE `catalog_price_rule`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `active` TINYINT(1) DEFAULT 0 NOT NULL,
    `priority` INTEGER DEFAULT 100 NOT NULL COMMENT 'rules covering the same sale element apply by ascending priority, then by ascending id',
    `stop_processing` TINYINT(1) DEFAULT 0 NOT NULL COMMENT 'once this rule has applied, the rules of a higher priority value are not examined',
    `start_date` DATETIME,
    `end_date` DATETIME COMMENT 'a rule without an end date runs until it is turned off',
    `effect_type` TINYINT DEFAULT 1 NOT NULL COMMENT '1 percentage off, 2 amount off per currency, 3 fixed price per currency',
    `percentage_value` DECIMAL(8,4) COMMENT 'the percentage taken off, read only when effect_type is 1',
    `audience_mode` TINYINT DEFAULT 0 NOT NULL COMMENT 'who the rule prices for: 0 everyone, 1 the customers named on it, 2 the customer groups named on it',
    `display_initial_price` TINYINT(1) DEFAULT 1 NOT NULL COMMENT 'show the catalog price struck through next to the rule price',
    `include_subcategories` TINYINT(1) DEFAULT 1 NOT NULL COMMENT 'a category criterion also covers the products of its descendant categories',
    `dirty` TINYINT(1) DEFAULT 0 NOT NULL COMMENT 'the stored prices of this rule are behind its definition or the catalog, and the recompute command owes it a pass',
    `computed_at` DATETIME COMMENT 'when the stored prices of this rule were last computed',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_catalog_price_rule_active_audience_mode` (`active`, `audience_mode`),
    INDEX `idx_catalog_price_rule_active_start_end_date` (`active`, `start_date`, `end_date`),
    INDEX `idx_catalog_price_rule_priority` (`priority`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- catalog_price_rule_effect_currency
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `catalog_price_rule_effect_currency`;

CREATE TABLE `catalog_price_rule_effect_currency`
(
    `catalog_price_rule_id` INTEGER NOT NULL,
    `currency_id` INTEGER NOT NULL,
    `value` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL COMMENT 'the amount taken off or the fixed price, tax included at the shop location, in this currency',
    PRIMARY KEY (`catalog_price_rule_id`,`currency_id`),
    INDEX `fk_catalog_price_rule_effect_currency_currency_idx` (`currency_id`),
    CONSTRAINT `fk_catalog_price_rule_effect_currency_rule_id`
        FOREIGN KEY (`catalog_price_rule_id`)
        REFERENCES `catalog_price_rule` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_catalog_price_rule_effect_currency_currency_id`
        FOREIGN KEY (`currency_id`)
        REFERENCES `currency` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- catalog_price_rule_criterion
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `catalog_price_rule_criterion`;

CREATE TABLE `catalog_price_rule_criterion`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `catalog_price_rule_id` INTEGER NOT NULL,
    `type` VARCHAR(32) NOT NULL COMMENT 'what the criterion names: category, brand, template, feature_av, attribute_av or product; a module may register its own',
    `target_id` INTEGER NOT NULL COMMENT 'the id of the named object; no foreign key on purpose, a deleted target matches nothing rather than widening the rule',
    PRIMARY KEY (`id`),
    UNIQUE INDEX `idx_catalog_price_rule_criterion_rule_id_type_target_id` (`catalog_price_rule_id`, `type`, `target_id`),
    INDEX `idx_catalog_price_rule_criterion_type_target_id` (`type`, `target_id`),
    CONSTRAINT `fk_catalog_price_rule_criterion_rule_id`
        FOREIGN KEY (`catalog_price_rule_id`)
        REFERENCES `catalog_price_rule` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- catalog_price_rule_customer
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `catalog_price_rule_customer`;

CREATE TABLE `catalog_price_rule_customer`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `catalog_price_rule_id` INTEGER NOT NULL,
    `customer_id` INTEGER NOT NULL COMMENT 'a customer the rule prices for, read when audience_mode is 1',
    PRIMARY KEY (`id`),
    UNIQUE INDEX `idx_catalog_price_rule_customer_rule_id_customer_id` (`catalog_price_rule_id`, `customer_id`),
    INDEX `fk_catalog_price_rule_customer_customer_idx` (`customer_id`),
    CONSTRAINT `fk_catalog_price_rule_customer_rule_id`
        FOREIGN KEY (`catalog_price_rule_id`)
        REFERENCES `catalog_price_rule` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_catalog_price_rule_customer_customer_id`
        FOREIGN KEY (`customer_id`)
        REFERENCES `customer` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- catalog_price_rule_customer_group
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `catalog_price_rule_customer_group`;

CREATE TABLE `catalog_price_rule_customer_group`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `catalog_price_rule_id` INTEGER NOT NULL,
    `customer_group_id` INTEGER NOT NULL COMMENT 'a customer group the rule prices for, read when audience_mode is 2',
    PRIMARY KEY (`id`),
    UNIQUE INDEX `idx_catalog_price_rule_customer_group_rule_id_group_id` (`catalog_price_rule_id`, `customer_group_id`),
    INDEX `fk_catalog_price_rule_customer_group_group_idx` (`customer_group_id`),
    CONSTRAINT `fk_catalog_price_rule_customer_group_rule_id`
        FOREIGN KEY (`catalog_price_rule_id`)
        REFERENCES `catalog_price_rule` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_catalog_price_rule_customer_group_group_id`
        FOREIGN KEY (`customer_group_id`)
        REFERENCES `customer_group` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- catalog_price_rule_product_sale_elements
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `catalog_price_rule_product_sale_elements`;

CREATE TABLE `catalog_price_rule_product_sale_elements`
(
    `catalog_price_rule_id` INTEGER NOT NULL,
    `product_sale_elements_id` INTEGER NOT NULL COMMENT 'a sale element the rule covers, as last materialized from its criteria',
    PRIMARY KEY (`catalog_price_rule_id`,`product_sale_elements_id`),
    INDEX `idx_catalog_price_rule_pse_pse_id` (`product_sale_elements_id`),
    CONSTRAINT `fk_catalog_price_rule_pse_rule_id`
        FOREIGN KEY (`catalog_price_rule_id`)
        REFERENCES `catalog_price_rule` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_catalog_price_rule_pse_pse_id`
        FOREIGN KEY (`product_sale_elements_id`)
        REFERENCES `product_sale_elements` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- catalog_price_rule_price
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `catalog_price_rule_price`;

CREATE TABLE `catalog_price_rule_price`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `product_sale_elements_id` INTEGER NOT NULL,
    `currency_id` INTEGER NOT NULL,
    `valid_from` DATETIME COMMENT 'the stored price applies from this moment; null when it applies since the rules were computed, whatever the clock says',
    `valid_until` DATETIME COMMENT 'the stored price applies until this moment, excluded; null when no covering rule has an end date',
    `price` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL COMMENT 'the price the public rules give the sale element, untaxed, before any customer discount',
    `catalog_price_rule_id` INTEGER NOT NULL COMMENT 'the last rule that applied in this segment',
    `display_initial_price` TINYINT(1) DEFAULT 1 NOT NULL,
    `computed_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_catalog_price_rule_price_pse_currency_valid_from` (`product_sale_elements_id`, `currency_id`, `valid_from`),
    INDEX `idx_catalog_price_rule_price_valid_until` (`valid_until`),
    INDEX `fk_catalog_price_rule_price_currency_idx` (`currency_id`),
    INDEX `fk_catalog_price_rule_price_rule_idx` (`catalog_price_rule_id`),
    CONSTRAINT `fk_catalog_price_rule_price_pse_id`
        FOREIGN KEY (`product_sale_elements_id`)
        REFERENCES `product_sale_elements` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_catalog_price_rule_price_currency_id`
        FOREIGN KEY (`currency_id`)
        REFERENCES `currency` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_catalog_price_rule_price_rule_id`
        FOREIGN KEY (`catalog_price_rule_id`)
        REFERENCES `catalog_price_rule` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- catalog_price_rule_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `catalog_price_rule_i18n`;

CREATE TABLE `catalog_price_rule_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    `description` LONGTEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `catalog_price_rule_i18n_fk_12c8e0`
        FOREIGN KEY (`id`)
        REFERENCES `catalog_price_rule` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- export_category
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `export_category`;

CREATE TABLE `export_category`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `ref` VARCHAR(255) NOT NULL,
    `position` INTEGER NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `ref_UNIQUE` (`ref`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- export
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `export`;

CREATE TABLE `export`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `ref` VARCHAR(255) NOT NULL,
    `position` INTEGER NOT NULL,
    `export_category_id` INTEGER NOT NULL,
    `handle_class` LONGTEXT NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `ref_UNIQUE` (`ref`),
    INDEX `fk_export_1_idx` (`export_category_id`),
    CONSTRAINT `fk_export_export_category_id`
        FOREIGN KEY (`export_category_id`)
        REFERENCES `export_category` (`id`)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- import_category
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `import_category`;

CREATE TABLE `import_category`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `ref` VARCHAR(255) NOT NULL,
    `position` INTEGER NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `ref_UNIQUE` (`ref`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- import
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `import`;

CREATE TABLE `import`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `ref` VARCHAR(255) NOT NULL,
    `position` INTEGER NOT NULL,
    `import_category_id` INTEGER NOT NULL,
    `handle_class` LONGTEXT NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `ref_UNIQUE` (`ref`),
    INDEX `fk_export_1_idx` (`import_category_id`),
    CONSTRAINT `fk_import_import_category_id`
        FOREIGN KEY (`import_category_id`)
        REFERENCES `import_category` (`id`)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- product_sale_elements_product_image
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `product_sale_elements_product_image`;

CREATE TABLE `product_sale_elements_product_image`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `product_sale_elements_id` INTEGER NOT NULL,
    `product_image_id` INTEGER NOT NULL,
    PRIMARY KEY (`id`),
    INDEX `fk_pse_product_image_product_image_id_idx` (`product_image_id`),
    INDEX `fk_pse_product_image_product_sale_element_idx` (`product_sale_elements_id`),
    CONSTRAINT `fk_pse_product_image_product_sale_elements_id`
        FOREIGN KEY (`product_sale_elements_id`)
        REFERENCES `product_sale_elements` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_pse_product_image_product_image_id`
        FOREIGN KEY (`product_image_id`)
        REFERENCES `product_image` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- product_sale_elements_product_document
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `product_sale_elements_product_document`;

CREATE TABLE `product_sale_elements_product_document`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `product_sale_elements_id` INTEGER NOT NULL,
    `product_document_id` INTEGER NOT NULL,
    PRIMARY KEY (`id`),
    INDEX `fk_pse_product_document_product_document__idx` (`product_document_id`),
    INDEX `fk_pse_product_document_product_sale_elem_idx` (`product_sale_elements_id`),
    CONSTRAINT `fk_pse_product_document_product_sale_elements_id`
        FOREIGN KEY (`product_sale_elements_id`)
        REFERENCES `product_sale_elements` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_pse_product_document_product_document_id`
        FOREIGN KEY (`product_document_id`)
        REFERENCES `product_document` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- product_sale_elements_product_video
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `product_sale_elements_product_video`;

CREATE TABLE `product_sale_elements_product_video`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `product_sale_elements_id` INTEGER NOT NULL,
    `product_video_id` INTEGER NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `product_sale_elements_product_video_UNIQUE` (`product_sale_elements_id`, `product_video_id`),
    INDEX `fk_pse_product_video_product_video_id_idx` (`product_video_id`),
    CONSTRAINT `fk_pse_product_video_product_sale_elements_id`
        FOREIGN KEY (`product_sale_elements_id`)
        REFERENCES `product_sale_elements` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_pse_product_video_product_video_id`
        FOREIGN KEY (`product_video_id`)
        REFERENCES `product_video` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- product_sale_elements_virtual_document
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `product_sale_elements_virtual_document`;

CREATE TABLE `product_sale_elements_virtual_document`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `product_sale_elements_id` INTEGER NOT NULL,
    `product_document_id` INTEGER NOT NULL,
    `position` INTEGER DEFAULT 1 NOT NULL,
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `pse_virtual_document_unique_idx` (`product_sale_elements_id`, `product_document_id`),
    INDEX `fk_pse_virtual_document_product_document_idx` (`product_document_id`),
    CONSTRAINT `fk_pse_virtual_document_product_sale_elements_id`
        FOREIGN KEY (`product_sale_elements_id`)
        REFERENCES `product_sale_elements` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_pse_virtual_document_product_document_id`
        FOREIGN KEY (`product_document_id`)
        REFERENCES `product_document` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- hook
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `hook`;

CREATE TABLE `hook`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `code` VARCHAR(255) NOT NULL,
    `type` TINYINT,
    `by_module` TINYINT(1),
    `native` TINYINT(1),
    `activate` TINYINT(1),
    `block` TINYINT(1),
    `position` INTEGER,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `code_UNIQUE` (`code`, `type`),
    INDEX `idx_module_activate` (`activate`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- module_hook
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `module_hook`;

CREATE TABLE `module_hook`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `module_id` INTEGER NOT NULL,
    `hook_id` INTEGER NOT NULL,
    `classname` VARCHAR(255),
    `method` VARCHAR(255),
    `active` TINYINT(1) NOT NULL,
    `hook_active` TINYINT(1) NOT NULL,
    `module_active` TINYINT(1) NOT NULL,
    `position` INTEGER NOT NULL,
    `templates` TEXT,
    PRIMARY KEY (`id`),
    INDEX `idx_module_hook_active` (`active`),
    INDEX `fk_module_hook_module_id_idx` (`module_id`),
    INDEX `fk_module_hook_hook_id_idx` (`hook_id`),
    CONSTRAINT `fk_module_hook_module_id`
        FOREIGN KEY (`module_id`)
        REFERENCES `module` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_module_hook_hook_id`
        FOREIGN KEY (`hook_id`)
        REFERENCES `hook` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- meta_data
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `meta_data`;

CREATE TABLE `meta_data`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `meta_key` VARCHAR(100) NOT NULL,
    `element_key` VARCHAR(100) NOT NULL,
    `element_id` INTEGER NOT NULL,
    `is_serialized` TINYINT(1) NOT NULL,
    `value` LONGTEXT NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `meta_data_key_element_idx` (`meta_key`, `element_key`, `element_id`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- module_config
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `module_config`;

CREATE TABLE `module_config`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `module_id` INTEGER NOT NULL,
    `name` VARCHAR(255) NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_module_id_name` (`module_id`, `name`),
    CONSTRAINT `fk_module_config_module_id`
        FOREIGN KEY (`module_id`)
        REFERENCES `module` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- api
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `api`;

CREATE TABLE `api`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `label` VARCHAR(255),
    `api_key` VARCHAR(100),
    `profile_id` INTEGER,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_api_profile_id` (`profile_id`),
    CONSTRAINT `fk_api_profile_id`
        FOREIGN KEY (`profile_id`)
        REFERENCES `profile` (`id`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- country_area
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `country_area`;

CREATE TABLE `country_area`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `country_id` INTEGER NOT NULL,
    `state_id` INTEGER,
    `area_id` INTEGER NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `country_area_area_id_idx` (`area_id`),
    INDEX `fk_country_area_country_id_idx` (`country_id`),
    INDEX `fk_country_area_state_id_idx` (`state_id`),
    CONSTRAINT `fk_country_area_area_id`
        FOREIGN KEY (`area_id`)
        REFERENCES `area` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_country_area_country_id`
        FOREIGN KEY (`country_id`)
        REFERENCES `country` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- ignored_module_hook
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `ignored_module_hook`;

CREATE TABLE `ignored_module_hook`
(
    `module_id` INTEGER NOT NULL,
    `hook_id` INTEGER NOT NULL,
    `method` VARCHAR(255),
    `classname` VARCHAR(255),
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`module_id`,`hook_id`),
    INDEX `fk_deleted_module_hook_module_id_idx` (`module_id`),
    INDEX `fk_deleted_module_hook_hook_id_idx` (`hook_id`),
    CONSTRAINT `fk_deleted_module_hook_module_id`
        FOREIGN KEY (`module_id`)
        REFERENCES `module` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_deleted_module_hook_hook_id`
        FOREIGN KEY (`hook_id`)
        REFERENCES `hook` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- state
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `state`;

CREATE TABLE `state`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `visible` TINYINT DEFAULT 0 NOT NULL,
    `isocode` VARCHAR(4),
    `country_id` INTEGER NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `fk_state_country_id_idx` (`country_id`),
    CONSTRAINT `fk_state_country_id`
        FOREIGN KEY (`country_id`)
        REFERENCES `country` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- category_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `category_i18n`;

CREATE TABLE `category_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    `description` LONGTEXT,
    `chapo` TEXT,
    `postscriptum` TEXT,
    `meta_title` VARCHAR(255),
    `meta_description` TEXT,
    `meta_keywords` TEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `category_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `category` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- product_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `product_i18n`;

CREATE TABLE `product_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    `description` LONGTEXT,
    `chapo` TEXT,
    `postscriptum` TEXT,
    `meta_title` VARCHAR(255),
    `meta_description` TEXT,
    `meta_keywords` TEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `product_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `product` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- country_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `country_i18n`;

CREATE TABLE `country_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    `description` LONGTEXT,
    `chapo` TEXT,
    `postscriptum` TEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `country_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `country` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- tax_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `tax_i18n`;

CREATE TABLE `tax_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    `description` LONGTEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `tax_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `tax` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- tax_rule_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `tax_rule_i18n`;

CREATE TABLE `tax_rule_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    `description` LONGTEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `tax_rule_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `tax_rule` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- feature_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `feature_i18n`;

CREATE TABLE `feature_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    `description` LONGTEXT,
    `chapo` TEXT,
    `postscriptum` TEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `feature_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `feature` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- feature_av_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `feature_av_i18n`;

CREATE TABLE `feature_av_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    `description` LONGTEXT,
    `chapo` TEXT,
    `postscriptum` TEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `feature_av_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `feature_av` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- attribute_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `attribute_i18n`;

CREATE TABLE `attribute_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    `description` LONGTEXT,
    `chapo` TEXT,
    `postscriptum` TEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `attribute_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `attribute` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- attribute_av_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `attribute_av_i18n`;

CREATE TABLE `attribute_av_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    `description` LONGTEXT,
    `chapo` TEXT,
    `postscriptum` TEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `attribute_av_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `attribute_av` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- config_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `config_i18n`;

CREATE TABLE `config_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    `description` LONGTEXT,
    `chapo` TEXT,
    `postscriptum` TEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `config_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `config` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- customer_title_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `customer_title_i18n`;

CREATE TABLE `customer_title_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `short` VARCHAR(10),
    `long` VARCHAR(45),
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `customer_title_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `customer_title` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- customer_group_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `customer_group_i18n`;

CREATE TABLE `customer_group_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    `description` LONGTEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `customer_group_i18n_fk_6a2a90`
        FOREIGN KEY (`id`)
        REFERENCES `customer_group` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- company_role_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `company_role_i18n`;

CREATE TABLE `company_role_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `company_role_i18n_fk_29ffc7`
        FOREIGN KEY (`id`)
        REFERENCES `company_role` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- price_list_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `price_list_i18n`;

CREATE TABLE `price_list_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `price_list_i18n_fk_4100af`
        FOREIGN KEY (`id`)
        REFERENCES `price_list` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- folder_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `folder_i18n`;

CREATE TABLE `folder_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    `description` LONGTEXT,
    `chapo` TEXT,
    `postscriptum` TEXT,
    `meta_title` VARCHAR(255),
    `meta_description` TEXT,
    `meta_keywords` TEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `folder_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `folder` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- content_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `content_i18n`;

CREATE TABLE `content_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    `description` LONGTEXT,
    `chapo` TEXT,
    `postscriptum` TEXT,
    `meta_title` VARCHAR(255),
    `meta_description` TEXT,
    `meta_keywords` TEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `content_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `content` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- product_image_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `product_image_i18n`;

CREATE TABLE `product_image_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `file` VARCHAR(255),
    `title` VARCHAR(255),
    `alt` VARCHAR(255),
    `description` LONGTEXT,
    `chapo` TEXT,
    `postscriptum` TEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `product_image_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `product_image` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- product_document_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `product_document_i18n`;

CREATE TABLE `product_document_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    `description` LONGTEXT,
    `chapo` TEXT,
    `postscriptum` TEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `product_document_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `product_document` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- product_video_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `product_video_i18n`;

CREATE TABLE `product_video_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    `alt` VARCHAR(255) COMMENT 'the accessible name of the player, read out in place of the video',
    `description` LONGTEXT,
    `chapo` TEXT,
    `postscriptum` TEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `product_video_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `product_video` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- currency_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `currency_i18n`;

CREATE TABLE `currency_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `name` VARCHAR(45),
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `currency_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `currency` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- order_status_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `order_status_i18n`;

CREATE TABLE `order_status_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    `description` LONGTEXT,
    `chapo` TEXT,
    `postscriptum` TEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `order_status_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `order_status` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- module_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `module_i18n`;

CREATE TABLE `module_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    `description` LONGTEXT,
    `chapo` TEXT,
    `postscriptum` TEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `module_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `module` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- product_association_type_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `product_association_type_i18n`;

CREATE TABLE `product_association_type_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    `description` TEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `product_association_type_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `product_association_type` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- delivery_slot_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `delivery_slot_i18n`;

CREATE TABLE `delivery_slot_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `delivery_slot_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `delivery_slot` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- profile_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `profile_i18n`;

CREATE TABLE `profile_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    `description` LONGTEXT,
    `chapo` TEXT,
    `postscriptum` TEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `profile_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `profile` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- resource_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `resource_i18n`;

CREATE TABLE `resource_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    `description` LONGTEXT,
    `chapo` TEXT,
    `postscriptum` TEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `resource_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `resource` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- message_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `message_i18n`;

CREATE TABLE `message_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` TEXT,
    `subject` TEXT,
    `text_message` LONGTEXT,
    `html_message` LONGTEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `message_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `message` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- coupon_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `coupon_i18n`;

CREATE TABLE `coupon_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `short_description` TEXT NOT NULL,
    `description` LONGTEXT NOT NULL,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `coupon_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `coupon` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- category_image_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `category_image_i18n`;

CREATE TABLE `category_image_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `file` VARCHAR(255),
    `title` VARCHAR(255),
    `alt` VARCHAR(255),
    `description` LONGTEXT,
    `chapo` TEXT,
    `postscriptum` TEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `category_image_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `category_image` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- folder_image_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `folder_image_i18n`;

CREATE TABLE `folder_image_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `file` VARCHAR(255),
    `title` VARCHAR(255),
    `alt` VARCHAR(255),
    `description` LONGTEXT,
    `chapo` TEXT,
    `postscriptum` TEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `folder_image_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `folder_image` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- content_image_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `content_image_i18n`;

CREATE TABLE `content_image_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `file` VARCHAR(255),
    `title` VARCHAR(255),
    `alt` VARCHAR(255),
    `description` LONGTEXT,
    `chapo` TEXT,
    `postscriptum` TEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `content_image_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `content_image` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- category_document_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `category_document_i18n`;

CREATE TABLE `category_document_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    `description` LONGTEXT,
    `chapo` TEXT,
    `postscriptum` TEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `category_document_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `category_document` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- content_document_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `content_document_i18n`;

CREATE TABLE `content_document_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    `description` LONGTEXT,
    `chapo` TEXT,
    `postscriptum` TEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `content_document_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `content_document` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- folder_document_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `folder_document_i18n`;

CREATE TABLE `folder_document_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    `description` LONGTEXT,
    `chapo` TEXT,
    `postscriptum` TEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `folder_document_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `folder_document` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- template_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `template_i18n`;

CREATE TABLE `template_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `name` VARCHAR(255),
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `template_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `template` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- module_image_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `module_image_i18n`;

CREATE TABLE `module_image_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `file` VARCHAR(255),
    `title` VARCHAR(255),
    `description` LONGTEXT,
    `chapo` TEXT,
    `postscriptum` TEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `module_image_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `module_image` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- consent_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `consent_i18n`;

CREATE TABLE `consent_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    `description` TEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `consent_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `consent` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- checkout_step_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `checkout_step_i18n`;

CREATE TABLE `checkout_step_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `checkout_step_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `checkout_step` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- brand_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `brand_i18n`;

CREATE TABLE `brand_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    `description` LONGTEXT,
    `chapo` TEXT,
    `postscriptum` TEXT,
    `meta_title` VARCHAR(255),
    `meta_description` TEXT,
    `meta_keywords` TEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `brand_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `brand` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- brand_document_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `brand_document_i18n`;

CREATE TABLE `brand_document_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    `description` LONGTEXT,
    `chapo` TEXT,
    `postscriptum` TEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `brand_document_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `brand_document` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- brand_image_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `brand_image_i18n`;

CREATE TABLE `brand_image_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `file` VARCHAR(255),
    `title` VARCHAR(255),
    `alt` VARCHAR(255),
    `description` LONGTEXT,
    `chapo` TEXT,
    `postscriptum` TEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `brand_image_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `brand_image` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- sale_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `sale_i18n`;

CREATE TABLE `sale_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    `description` LONGTEXT,
    `chapo` TEXT,
    `postscriptum` TEXT,
    `sale_label` VARCHAR(255),
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `sale_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `sale` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- export_category_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `export_category_i18n`;

CREATE TABLE `export_category_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `export_category_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `export_category` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- export_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `export_i18n`;

CREATE TABLE `export_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `description` LONGTEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `export_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `export` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- import_category_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `import_category_i18n`;

CREATE TABLE `import_category_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `import_category_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `import_category` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- import_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `import_i18n`;

CREATE TABLE `import_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `description` LONGTEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `import_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `import` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- hook_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `hook_i18n`;

CREATE TABLE `hook_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    `description` LONGTEXT,
    `chapo` TEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `hook_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `hook` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- module_config_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `module_config_i18n`;

CREATE TABLE `module_config_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `value` TEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `module_config_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `module_config` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- state_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `state_i18n`;

CREATE TABLE `state_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `state_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `state` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- category_version
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `category_version`;

CREATE TABLE `category_version`
(
    `id` INTEGER NOT NULL,
    `parent` INTEGER DEFAULT 0 NOT NULL,
    `visible` TINYINT NOT NULL,
    `position` INTEGER NOT NULL,
    `default_template_id` INTEGER,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    `version` INTEGER DEFAULT 0 NOT NULL,
    `version_created_at` DATETIME,
    `version_created_by` VARCHAR(100),
    PRIMARY KEY (`id`,`version`),
    CONSTRAINT `category_version_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `category` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- product_version
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `product_version`;

CREATE TABLE `product_version`
(
    `id` INTEGER NOT NULL,
    `tax_rule_id` INTEGER,
    `ref` VARCHAR(255) NOT NULL,
    `visible` TINYINT DEFAULT 0 NOT NULL,
    `position` INTEGER DEFAULT 0 NOT NULL,
    `template_id` INTEGER,
    `brand_id` INTEGER,
    `virtual` TINYINT DEFAULT 0 NOT NULL,
    `guest_checkout_forbidden` TINYINT DEFAULT 0 NOT NULL COMMENT 'the product may only be bought from an account, so a cart holding it is refused the guest checkout',
    `shipping_surcharge` DECIMAL(16,6) DEFAULT 0 NOT NULL COMMENT 'fixed amount added to the carrier postage, untaxed, in the default currency',
    `shipping_surcharge_mode` TINYINT DEFAULT 0 NOT NULL COMMENT '0: the surcharge is charged once per cart line, 1: once per unit',
    `free_shipping` TINYINT DEFAULT 0 NOT NULL COMMENT 'the product is left out of the postage the carrier quotes',
    `is_bundle` TINYINT DEFAULT 0 NOT NULL COMMENT 'the product is a bundle: a sellable product made of the sale elements of other products',
    `bundle_price_mode` VARCHAR(16) DEFAULT 'fixed' NOT NULL COMMENT 'fixed: the price is the one of the bundle sale element, computed: the sum of the components less the discount',
    `bundle_discount` DECIMAL(16,6) DEFAULT 0 NOT NULL COMMENT 'discount of a computed bundle, in percent or in the currency amount (see bundle_discount_type)',
    `bundle_discount_type` VARCHAR(16) DEFAULT 'percent' NOT NULL COMMENT 'percent or amount',
    `price_display_mode` VARCHAR(16) COMMENT 'how the prices of the product show: visible, logged_in (identified customers only) or on_request (no price, a request button), NULL follows the shop setting price_display_mode',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    `version` INTEGER DEFAULT 0 NOT NULL,
    `version_created_at` DATETIME,
    `version_created_by` VARCHAR(100),
    PRIMARY KEY (`id`,`version`),
    CONSTRAINT `product_version_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `product` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- customer_version
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `customer_version`;

CREATE TABLE `customer_version`
(
    `id` INTEGER NOT NULL,
    `title_id` INTEGER NOT NULL,
    `lang_id` INTEGER,
    `ref` VARCHAR(50),
    `firstname` VARCHAR(255) NOT NULL,
    `lastname` VARCHAR(255) NOT NULL,
    `email` VARCHAR(255),
    `password` VARCHAR(255),
    `algo` VARCHAR(128),
    `reseller` TINYINT,
    `sponsor` VARCHAR(50),
    `discount` DECIMAL(16,6) DEFAULT 0.000000,
    `remember_me_token` VARCHAR(255),
    `remember_me_serial` VARCHAR(255),
    `enable` TINYINT DEFAULT 0,
    `confirmation_token` VARCHAR(255),
    `confirmation_token_expires_at` DATETIME NULL,
    `anonymized_at` DATETIME COMMENT 'when the identifying data of the account was erased, NULL as long as the account carries an identity',
    `is_guest` TINYINT DEFAULT 0 NOT NULL COMMENT 'the customer ordered without creating an account and carries no password, until the account is completed',
    `customer_group_id` INTEGER NOT NULL COMMENT 'the customer group the account belongs to, the default group until an administrator moves it',
    `credit_blocked` TINYINT DEFAULT 0 NOT NULL COMMENT '1 when the shop refuses the customer the payment on account, whatever their available credit',
    `credit_override_until` DATETIME COMMENT 'a one-off overrun of the credit limit is granted until this moment, NULL when none; past it the grant ends by itself',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    `version` INTEGER DEFAULT 0 NOT NULL,
    `version_created_at` DATETIME,
    `version_created_by` VARCHAR(100),
    `order_ids` TEXT,
    `order_versions` TEXT,
    `order_return_ids` TEXT,
    `order_return_versions` TEXT,
    PRIMARY KEY (`id`,`version`),
    CONSTRAINT `customer_version_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `customer` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- folder_version
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `folder_version`;

CREATE TABLE `folder_version`
(
    `id` INTEGER NOT NULL,
    `parent` INTEGER DEFAULT 0 NOT NULL,
    `visible` TINYINT,
    `position` INTEGER,
    `publish_at` DATETIME COMMENT 'when the folder went or goes online; NULL on a draft',
    `unpublish_at` DATETIME COMMENT 'when the folder went or goes offline; NULL while nothing takes it offline',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    `version` INTEGER DEFAULT 0 NOT NULL,
    `version_created_at` DATETIME,
    `version_created_by` VARCHAR(100),
    PRIMARY KEY (`id`,`version`),
    CONSTRAINT `folder_version_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `folder` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- content_version
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `content_version`;

CREATE TABLE `content_version`
(
    `id` INTEGER NOT NULL,
    `visible` TINYINT,
    `position` INTEGER,
    `publish_at` DATETIME COMMENT 'when the content went or goes online; NULL on a draft',
    `unpublish_at` DATETIME COMMENT 'when the content went or goes offline; NULL while nothing takes it offline',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    `version` INTEGER DEFAULT 0 NOT NULL,
    `version_created_at` DATETIME,
    `version_created_by` VARCHAR(100),
    PRIMARY KEY (`id`,`version`),
    CONSTRAINT `content_version_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `content` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- order_version
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `order_version`;

CREATE TABLE `order_version`
(
    `id` INTEGER NOT NULL,
    `ref` VARCHAR(45),
    `customer_id` INTEGER NOT NULL,
    `invoice_order_address_id` INTEGER NOT NULL,
    `delivery_order_address_id` INTEGER NOT NULL,
    `invoice_date` DATETIME,
    `currency_id` INTEGER NOT NULL,
    `currency_rate` FLOAT NOT NULL,
    `transaction_ref` VARCHAR(100) COMMENT 'transaction reference - usually use to identify a transaction with banking modules',
    `delivery_ref` VARCHAR(100) COMMENT 'delivery reference - usually use to identify a delivery progress on a distant delivery tracker website',
    `invoice_ref` VARCHAR(100) COMMENT 'the invoice reference',
    `discount` DECIMAL(16,6) DEFAULT 0.000000,
    `customer_discount_rate` DECIMAL(16,6) DEFAULT 0.000000 COMMENT 'the customer discount rate, as a percentage, already included in the order products prices',
    `postage` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL,
    `postage_tax` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL,
    `postage_tax_rule_title` VARCHAR(255),
    `tax_country` VARCHAR(2) COMMENT 'the ISO alpha-2 code of the country whose rules taxed the shipped goods and the postage, NULL for an order placed before it was kept',
    `payment_module_id` INTEGER COMMENT 'the module that took the payment, NULL once that module is gone',
    `payment_module_title` VARCHAR(255) COMMENT 'the name the payment module had when it was deleted, NULL while the module is still installed',
    `delivery_module_id` INTEGER COMMENT 'the module that shipped the order, NULL once that module is gone',
    `delivery_module_title` VARCHAR(255) COMMENT 'the name the delivery module had when it was deleted, NULL while the module is still installed',
    `status_id` INTEGER NOT NULL,
    `lang_id` INTEGER NOT NULL,
    `cart_id` INTEGER NOT NULL,
    `cart_fingerprint` VARCHAR(64),
    `gift_message` TEXT,
    `delivery_date` DATE COMMENT 'the day the buyer asked for, in the shop time zone, NULL when the carrier offered no date',
    `delivery_slot_id` INTEGER COMMENT 'the slot the buyer picked, NULL once that slot is deleted from the carrier settings',
    `delivery_slot_start` TIME COMMENT 'the local hour the picked slot started at, copied off the slot',
    `delivery_slot_end` TIME COMMENT 'the local hour the picked slot ended at, copied off the slot',
    `sale_unit_id` INTEGER COMMENT 'the sale unit this order was placed on, NULL for a national (single-shop) order',
    `customer_group_id` INTEGER COMMENT 'the customer group the buyer belonged to when the order was placed, NULL for an order that predates the groups or once the group is deleted',
    `customer_group_discount_rate` DECIMAL(16,6) DEFAULT 0.000000 COMMENT 'the customer group discount rate, as a percentage, already included in the order products prices',
    `customer_group_display_taxed_price` TINYINT DEFAULT 1 NOT NULL COMMENT 'the customer group display mode when the order was placed: 1 taxed prices, 0 untaxed prices',
    `company_id` INTEGER COMMENT 'the company the order was placed for, frozen when it was placed: NULL for an order of a customer alone, kept when the buyer leaves the company',
    `placed_by_customer_id` INTEGER COMMENT 'the account that placed the order, NULL once that account is deleted; customer_id stays the owner of the order',
    `due_date` DATE COMMENT 'the day the invoice falls due, calculated from the invoice date and the trade terms of the customer when the order is invoiced; NULL until then, or when the customer has no terms',
    `outstanding` TINYINT DEFAULT 0 NOT NULL COMMENT '1 when the order counts in the outstanding of its customer (a payment on account), until it is settled, cancelled or refunded',
    `quote_id` INTEGER COMMENT 'the quote the order was placed from, NULL for an ordinary order; a quote gives one order at most',
    `placed_by_admin_id` INTEGER COMMENT 'the administrator who placed the order while impersonating the customer, NULL for an order the customer placed; a plain trace with no foreign key, kept when that administrator is deleted',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    `version` INTEGER DEFAULT 0 NOT NULL,
    `version_created_at` DATETIME,
    `version_created_by` VARCHAR(100),
    `customer_id_version` INTEGER DEFAULT 0,
    `placed_by_customer_id_version` INTEGER DEFAULT 0,
    `order_return_ids` TEXT,
    `order_return_versions` TEXT,
    PRIMARY KEY (`id`,`version`),
    CONSTRAINT `order_version_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `order` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- message_version
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `message_version`;

CREATE TABLE `message_version`
(
    `id` INTEGER NOT NULL,
    `name` VARCHAR(255) NOT NULL,
    `secured` TINYINT,
    `text_layout_file_name` VARCHAR(255),
    `text_template_file_name` VARCHAR(255),
    `html_layout_file_name` VARCHAR(255),
    `html_template_file_name` VARCHAR(255),
    `created_at` DATETIME,
    `updated_at` DATETIME,
    `version` INTEGER DEFAULT 0 NOT NULL,
    `version_created_at` DATETIME,
    `version_created_by` VARCHAR(100),
    PRIMARY KEY (`id`,`version`),
    CONSTRAINT `message_version_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `message` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- coupon_version
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `coupon_version`;

CREATE TABLE `coupon_version`
(
    `id` INTEGER NOT NULL,
    `code` VARCHAR(45) COMMENT 'the code the customer types, empty on a promotion that applies on its own',
    `trigger_mode` VARCHAR(20) DEFAULT 'code' NOT NULL COMMENT 'what makes the promotion apply: code, the customer types it, or automatic, the cart matching the conditions is enough',
    `type` VARCHAR(255) NOT NULL,
    `serialized_effects` LONGTEXT NOT NULL,
    `is_enabled` TINYINT(1) NOT NULL,
    `start_date` DATETIME,
    `expiration_date` DATETIME,
    `max_usage` INTEGER NOT NULL,
    `is_cumulative` TINYINT(1) NOT NULL,
    `is_removing_postage` TINYINT(1) NOT NULL,
    `is_available_on_special_offers` TINYINT(1) NOT NULL,
    `is_used` TINYINT(1) NOT NULL,
    `serialized_conditions` TEXT NOT NULL,
    `per_customer_usage_count` TINYINT(1) NOT NULL,
    `priority` INTEGER DEFAULT 0 NOT NULL COMMENT 'the order in which promotions are considered, lowest first, a tie going to the oldest promotion',
    `stop_processing` TINYINT(1) DEFAULT 0 NOT NULL COMMENT 'once this promotion applies, the promotions after it are set aside',
    `sale_unit_id` INTEGER COMMENT 'the sale unit this promotion belongs to, NULL for a national promotion, which every sale unit falls back to',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    `version` INTEGER DEFAULT 0 NOT NULL,
    `version_created_at` DATETIME,
    `version_created_by` VARCHAR(100),
    PRIMARY KEY (`id`,`version`),
    CONSTRAINT `coupon_version_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `coupon` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;


-- ---------------------------------------------------------------------
-- choice_filter_other
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `choice_filter_other`;

CREATE TABLE `choice_filter_other`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `type` VARCHAR(55),
    `visible` TINYINT(1),
    PRIMARY KEY (`id`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- choice_filter
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `choice_filter`;

CREATE TABLE `choice_filter`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `feature_id` INTEGER,
    `attribute_id` INTEGER,
    `other_id` INTEGER,
    `category_id` INTEGER,
    `template_id` INTEGER,
    `position` INTEGER DEFAULT 0 NOT NULL,
    `visible` TINYINT(1),
    `type` VARCHAR(255),
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `choice_filter_FI_1` (`attribute_id`),
    INDEX `choice_filter_FI_2` (`feature_id`),
    INDEX `choice_filter_FI_3` (`other_id`),
    INDEX `choice_filter_FI_4` (`category_id`),
    INDEX `choice_filter_FI_5` (`template_id`),
    CONSTRAINT `choice_filter_FK_1`
        FOREIGN KEY (`attribute_id`)
            REFERENCES `attribute` (`id`)
            ON UPDATE RESTRICT
            ON DELETE CASCADE,
    CONSTRAINT `choice_filter_FK_2`
        FOREIGN KEY (`feature_id`)
            REFERENCES `feature` (`id`)
            ON UPDATE RESTRICT
            ON DELETE CASCADE,
    CONSTRAINT `choice_filter_FK_3`
        FOREIGN KEY (`other_id`)
            REFERENCES `choice_filter_other` (`id`)
            ON UPDATE RESTRICT
            ON DELETE CASCADE,
    CONSTRAINT `choice_filter_FK_4`
        FOREIGN KEY (`category_id`)
            REFERENCES `category` (`id`)
            ON UPDATE RESTRICT
            ON DELETE CASCADE,
    CONSTRAINT `choice_filter_FK_5`
        FOREIGN KEY (`template_id`)
            REFERENCES `template` (`id`)
            ON UPDATE RESTRICT
            ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- choice_filter_other_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `choice_filter_other_i18n`;

CREATE TABLE `choice_filter_other_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    `description` LONGTEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `choice_filter_other_i18n_FK_1`
        FOREIGN KEY (`id`)
            REFERENCES `choice_filter_other` (`id`)
            ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;
-- ---------------------------------------------------------------------
-- order_return_status
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `order_return_status`;

CREATE TABLE `order_return_status`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `code` VARCHAR(45) NOT NULL,
    `equivalent_code` VARCHAR(45),
    `color` CHAR(7),
    `position` INTEGER,
    `protected_status` TINYINT(1) DEFAULT 0,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `order_return_status_code_UNIQUE` (`code`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- order_return_reason
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `order_return_reason`;

CREATE TABLE `order_return_reason`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `code` VARCHAR(45),
    `position` INTEGER,
    `visible` TINYINT(1) DEFAULT 1,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `order_return_reason_code_UNIQUE` (`code`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- order_return
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `order_return`;

CREATE TABLE `order_return`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `ref` VARCHAR(45),
    `order_id` INTEGER NOT NULL,
    `customer_id` INTEGER NOT NULL,
    `status_id` INTEGER NOT NULL,
    `reason_id` INTEGER COMMENT 'the merchant-managed reason, NULL once that reason is deleted',
    `reason_title` VARCHAR(255) COMMENT 'the reason label snapshot, kept when the reason is deleted',
    `expected_resolution` VARCHAR(45) COMMENT 'what the customer expects: refund, credit or exchange',
    `customer_comment` TEXT,
    `expected_exchange` TEXT COMMENT 'what the customer wishes to receive in exchange, in their own words',
    `refusal_reason` TEXT COMMENT 'the motive given by the merchant when the request is refused',
    `refund_amount` DECIMAL(16,6) DEFAULT 0.000000 COMMENT 'the amount to refund, computed on the paid prices of the returned lines',
    `include_postage` TINYINT(1) DEFAULT 0 COMMENT 'whether the postage is included in the refundable amount',
    `created_by_admin` TINYINT(1) DEFAULT 0 COMMENT 'true when the merchant opened the return without a customer request',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    `version` INTEGER DEFAULT 0,
    `version_created_at` DATETIME,
    `version_created_by` VARCHAR(100),
    PRIMARY KEY (`id`),
    UNIQUE INDEX `order_return_ref_UNIQUE` (`ref`),
    INDEX `idx_order_return_order_id` (`order_id`),
    INDEX `idx_order_return_customer_id` (`customer_id`),
    INDEX `idx_order_return_status_id` (`status_id`),
    INDEX `idx_order_return_reason_id` (`reason_id`),
    CONSTRAINT `fk_order_return_order_id`
        FOREIGN KEY (`order_id`)
        REFERENCES `order` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT,
    CONSTRAINT `fk_order_return_customer_id`
        FOREIGN KEY (`customer_id`)
        REFERENCES `customer` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT,
    CONSTRAINT `fk_order_return_status_id`
        FOREIGN KEY (`status_id`)
        REFERENCES `order_return_status` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT,
    CONSTRAINT `fk_order_return_reason_id`
        FOREIGN KEY (`reason_id`)
        REFERENCES `order_return_reason` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- order_return_line
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `order_return_line`;

CREATE TABLE `order_return_line`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `order_return_id` INTEGER NOT NULL,
    `order_product_id` INTEGER NOT NULL,
    `product_sale_elements_id` INTEGER COMMENT 'the sale element to restock, snapshot from the order product',
    `quantity` DOUBLE NOT NULL COMMENT 'the quantity the customer asks to return',
    `quantity_received` DOUBLE DEFAULT 0 COMMENT 'the quantity actually received by the merchant',
    `received_condition` VARCHAR(45) COMMENT 'the condition the returned goods were received in',
    `resellable` TINYINT(1) DEFAULT 0 COMMENT 'whether the received goods can be sold again',
    `refund_amount` DECIMAL(16,6) DEFAULT 0.000000 COMMENT 'the paid taxed price for the returned quantity of this line',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_order_return_line_order_return_id` (`order_return_id`),
    INDEX `idx_order_return_line_order_product_id` (`order_product_id`),
    CONSTRAINT `fk_order_return_line_order_return_id`
        FOREIGN KEY (`order_return_id`)
        REFERENCES `order_return` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_order_return_line_order_product_id`
        FOREIGN KEY (`order_product_id`)
        REFERENCES `order_product` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- order_shipment
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `order_shipment`;

CREATE TABLE `order_shipment`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `order_id` INTEGER NOT NULL,
    `ref` VARCHAR(55) NOT NULL COMMENT 'the shipment number: the order reference followed by the rank of the shipment in the order',
    `status` VARCHAR(20) DEFAULT 'draft' NOT NULL COMMENT 'draft while being composed, shipped once handed to the carrier, cancelled when given up before it left',
    `delivery_module_id` INTEGER COMMENT 'the carrier module the parcel left with, NULL once that module is gone',
    `delivery_module_title` VARCHAR(255) COMMENT 'the carrier name snapshot, kept when the module is gone',
    `delivery_ref` VARCHAR(100) COMMENT 'the tracking number the carrier gave for this parcel',
    `shipped_at` DATETIME COMMENT 'when the parcel was handed to the carrier, NULL while it is a draft',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `order_shipment_ref_UNIQUE` (`ref`),
    INDEX `idx_order_shipment_order_id` (`order_id`),
    INDEX `idx_order_shipment_delivery_module_id` (`delivery_module_id`),
    CONSTRAINT `fk_order_shipment_order_id`
        FOREIGN KEY (`order_id`)
        REFERENCES `order` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_order_shipment_delivery_module_id`
        FOREIGN KEY (`delivery_module_id`)
        REFERENCES `module` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- order_shipment_item
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `order_shipment_item`;

CREATE TABLE `order_shipment_item`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `order_shipment_id` INTEGER NOT NULL,
    `order_product_id` INTEGER NOT NULL,
    `quantity` DOUBLE NOT NULL COMMENT 'how much of the order line this shipment carries',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `order_shipment_item_line_UNIQUE` (`order_shipment_id`, `order_product_id`),
    INDEX `idx_order_shipment_item_order_shipment_id` (`order_shipment_id`),
    INDEX `idx_order_shipment_item_order_product_id` (`order_product_id`),
    CONSTRAINT `fk_order_shipment_item_order_shipment_id`
        FOREIGN KEY (`order_shipment_id`)
        REFERENCES `order_shipment` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_order_shipment_item_order_product_id`
        FOREIGN KEY (`order_product_id`)
        REFERENCES `order_product` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- order_return_status_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `order_return_status_i18n`;

CREATE TABLE `order_return_status_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    `description` LONGTEXT,
    `chapo` TEXT,
    `postscriptum` TEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `order_return_status_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `order_return_status` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- order_return_reason_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `order_return_reason_i18n`;

CREATE TABLE `order_return_reason_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    `description` LONGTEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `order_return_reason_i18n_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `order_return_reason` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- order_return_version
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `order_return_version`;

CREATE TABLE `order_return_version`
(
    `id` INTEGER NOT NULL,
    `ref` VARCHAR(45),
    `order_id` INTEGER NOT NULL,
    `customer_id` INTEGER NOT NULL,
    `status_id` INTEGER NOT NULL,
    `reason_id` INTEGER COMMENT 'the merchant-managed reason, NULL once that reason is deleted',
    `reason_title` VARCHAR(255) COMMENT 'the reason label snapshot, kept when the reason is deleted',
    `expected_resolution` VARCHAR(45) COMMENT 'what the customer expects: refund, credit or exchange',
    `customer_comment` TEXT,
    `expected_exchange` TEXT COMMENT 'what the customer wishes to receive in exchange, in their own words',
    `refusal_reason` TEXT COMMENT 'the motive given by the merchant when the request is refused',
    `refund_amount` DECIMAL(16,6) DEFAULT 0.000000 COMMENT 'the amount to refund, computed on the paid prices of the returned lines',
    `include_postage` TINYINT(1) DEFAULT 0 COMMENT 'whether the postage is included in the refundable amount',
    `created_by_admin` TINYINT(1) DEFAULT 0 COMMENT 'true when the merchant opened the return without a customer request',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    `version` INTEGER DEFAULT 0 NOT NULL,
    `version_created_at` DATETIME,
    `version_created_by` VARCHAR(100),
    `order_id_version` INTEGER DEFAULT 0,
    `customer_id_version` INTEGER DEFAULT 0,
    PRIMARY KEY (`id`,`version`),
    CONSTRAINT `order_return_version_FK_1`
        FOREIGN KEY (`id`)
        REFERENCES `order_return` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- tag
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `tag`;

CREATE TABLE `tag`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `label` VARCHAR(100) NOT NULL,
    `color_code` VARCHAR(7),
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `tag_label_unique` (`label`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- tag_element
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `tag_element`;

CREATE TABLE `tag_element`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `tag_id` INTEGER NOT NULL,
    `element_key` VARCHAR(100) NOT NULL,
    `element_id` INTEGER NOT NULL,
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `tag_element_unique` (`tag_id`, `element_key`, `element_id`),
    INDEX `tag_element_element_idx` (`element_key`, `element_id`),
    CONSTRAINT `fk_tag_element_tag_id`
        FOREIGN KEY (`tag_id`)
            REFERENCES `tag` (`id`)
            ON UPDATE RESTRICT
            ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- customer_list
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `customer_list`;

CREATE TABLE `customer_list`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `customer_id` INTEGER NOT NULL COMMENT 'the customer who created the list and owns it',
    `type` VARCHAR(32) DEFAULT 'purchase' NOT NULL COMMENT 'the sort of list, one of the CustomerListType values',
    `title` VARCHAR(255) NOT NULL,
    `shared` TINYINT(1) DEFAULT 0 NOT NULL COMMENT 'the list is shared with the company of its owner',
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    INDEX `idx_customer_list_customer_id_type` (`customer_id`, `type`),
    INDEX `idx_customer_list_shared` (`shared`),
    CONSTRAINT `fk_customer_list_customer_id`
        FOREIGN KEY (`customer_id`)
            REFERENCES `customer` (`id`)
            ON UPDATE RESTRICT
            ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- customer_list_item
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `customer_list_item`;

CREATE TABLE `customer_list_item`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `customer_list_id` INTEGER NOT NULL,
    `ref` VARCHAR(255) NOT NULL COMMENT 'the reference as the customer entered it, kept when the sale element is gone',
    `product_sale_elements_id` INTEGER COMMENT 'the sale element the reference was resolved to, null once it left the catalog',
    `quantity` DOUBLE NOT NULL,
    `position` INTEGER DEFAULT 0 NOT NULL,
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    INDEX `idx_customer_list_item_customer_list_id_position` (`customer_list_id`, `position`),
    INDEX `fk_customer_list_item_product_sale_elements_idx` (`product_sale_elements_id`),
    CONSTRAINT `fk_customer_list_item_customer_list_id`
        FOREIGN KEY (`customer_list_id`)
            REFERENCES `customer_list` (`id`)
            ON UPDATE RESTRICT
            ON DELETE CASCADE,
    CONSTRAINT `fk_customer_list_item_product_sale_elements_id`
        FOREIGN KEY (`product_sale_elements_id`)
            REFERENCES `product_sale_elements` (`id`)
            ON UPDATE RESTRICT
            ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- sale_unit
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `sale_unit`;

CREATE TABLE `sale_unit`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `code` VARCHAR(64) NOT NULL COMMENT 'stable machine name a deployment references a sale unit by; never shown to a customer',
    `url` VARCHAR(255) COMMENT 'the domain that resolves to this sale unit, scheme-less (shop-a.example.com); null for a unit resolved by session or API header only',
    `active` TINYINT(1) DEFAULT 0 NOT NULL COMMENT 'an inactive unit is never resolved; the multi-sale-unit mode is on as soon as one unit is active',
    `position` INTEGER DEFAULT 0 NOT NULL,
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `sale_unit_code_unique` (`code`),
    UNIQUE INDEX `sale_unit_url_unique` (`url`),
    INDEX `idx_sale_unit_active` (`active`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- sale_unit_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `sale_unit_i18n`;

CREATE TABLE `sale_unit_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    `description` LONGTEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `sale_unit_i18n_fk_e2d6ae`
        FOREIGN KEY (`id`)
        REFERENCES `sale_unit` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- sale_unit_product_price
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `sale_unit_product_price`;

CREATE TABLE `sale_unit_product_price`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `sale_unit_id` INTEGER NOT NULL,
    `product_sale_elements_id` INTEGER NOT NULL,
    `currency_id` INTEGER NOT NULL,
    `price` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL,
    `promo_price` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL,
    `from_default_currency` TINYINT(1) DEFAULT 1 NOT NULL,
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `sale_unit_product_price_unique` (`sale_unit_id`, `product_sale_elements_id`, `currency_id`),
    INDEX `idx_sale_unit_product_price_product_sale_elements_id` (`product_sale_elements_id`),
    INDEX `idx_sale_unit_product_price_currency_id` (`currency_id`),
    CONSTRAINT `fk_sale_unit_product_price_sale_unit_id`
        FOREIGN KEY (`sale_unit_id`)
        REFERENCES `sale_unit` (`id`)
        ON DELETE CASCADE,
    CONSTRAINT `fk_sale_unit_product_price_product_sale_elements_id`
        FOREIGN KEY (`product_sale_elements_id`)
        REFERENCES `product_sale_elements` (`id`)
        ON DELETE CASCADE,
    CONSTRAINT `fk_sale_unit_product_price_currency_id`
        FOREIGN KEY (`currency_id`)
        REFERENCES `currency` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- sale_unit_product_sale_elements
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `sale_unit_product_sale_elements`;

CREATE TABLE `sale_unit_product_sale_elements`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `sale_unit_id` INTEGER NOT NULL,
    `product_sale_elements_id` INTEGER NOT NULL,
    `quantity` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL,
    `low_stock_threshold` DOUBLE COMMENT 'stock level at or under which the shop owner is alerted for this sale unit; null: the threshold of the sale element',
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `sale_unit_pse_unique` (`sale_unit_id`, `product_sale_elements_id`),
    INDEX `idx_sale_unit_pse_product_sale_elements_id` (`product_sale_elements_id`),
    CONSTRAINT `fk_sale_unit_pse_sale_unit_id`
        FOREIGN KEY (`sale_unit_id`)
        REFERENCES `sale_unit` (`id`)
        ON DELETE CASCADE,
    CONSTRAINT `fk_sale_unit_pse_product_sale_elements_id`
        FOREIGN KEY (`product_sale_elements_id`)
        REFERENCES `product_sale_elements` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- supplier
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `supplier`;

CREATE TABLE `supplier`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(255) NOT NULL,
    `active` TINYINT DEFAULT 1 NOT NULL COMMENT 'an inactive supplier (0) keeps its links and its orders but is offered nowhere',
    `order_email` VARCHAR(255) COMMENT 'the address purchase orders are sent to',
    `address1` VARCHAR(255),
    `address2` VARCHAR(255),
    `zipcode` VARCHAR(20),
    `city` VARCHAR(255),
    `country_id` INTEGER,
    `phone` VARCHAR(20),
    `currency_id` INTEGER NOT NULL COMMENT 'the currency the prices of the supplier are in, the default currency of the shop when created',
    `lead_time_days` INTEGER COMMENT 'calendar days from sending an order to its delivery, closures not counted; NULL: unknown',
    `minimum_order_amount` DECIMAL(16,6) COMMENT 'minimum amount of an order excluding taxes, in the currency of the supplier; NULL: none',
    `free_shipping_amount` DECIMAL(16,6) COMMENT 'amount excluding taxes from which delivery is free, in the currency of the supplier; NULL: none',
    `payment_terms` VARCHAR(255),
    `note` TEXT COMMENT 'a note for the shop administrators, never sent to the supplier',
    `sending_mode` VARCHAR(16) DEFAULT 'manual' NOT NULL COMMENT 'orders created at a sale: manual (left as drafts) or automatic (sent once a day at sending_time)',
    `sending_time` TIME DEFAULT '17:00:00' NOT NULL COMMENT 'the local hour the draft opened by the sales is sent at, in the automatic mode',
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
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- supplier_contact
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `supplier_contact`;

CREATE TABLE `supplier_contact`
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
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- supplier_closure
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `supplier_closure`;

CREATE TABLE `supplier_closure`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `supplier_id` INTEGER NOT NULL,
    `starts_on` DATE NOT NULL COMMENT 'first day of the closure',
    `ends_on` DATE NOT NULL COMMENT 'last day of the closure, included',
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
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- product_sale_elements_supplier
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `product_sale_elements_supplier`;

CREATE TABLE `product_sale_elements_supplier`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `product_sale_elements_id` INTEGER NOT NULL,
    `supplier_id` INTEGER NOT NULL,
    `supplier_ref` VARCHAR(255) COMMENT 'the reference of the combination at the supplier',
    `price` DECIMAL(16,6) COMMENT 'unit price excluding taxes, in the currency of the supplier; NULL: not entered',
    `pack_quantity` DOUBLE COMMENT 'the supplier sells by this many units (6, 12); NULL: by the unit',
    `minimum_quantity` DOUBLE COMMENT 'the smallest quantity the supplier takes; NULL: none',
    `lead_time_days` INTEGER COMMENT 'own lead time in days, before the one of the supplier; NULL: the supplier one',
    `is_main` TINYINT DEFAULT 0 NOT NULL COMMENT '1 for the main supplier of the combination, one at most, kept by the service',
    `do_not_reorder` TINYINT DEFAULT 0 NOT NULL COMMENT '1: never ordered from this supplier any more',
    `position` INTEGER DEFAULT 0 NOT NULL COMMENT 'order of the links, the next one replaces an unavailable main supplier',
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
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- supplier_order
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `supplier_order`;

CREATE TABLE `supplier_order`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `ref` VARCHAR(45) NOT NULL,
    `supplier_id` INTEGER NOT NULL,
    `currency_id` INTEGER NOT NULL,
    `state` VARCHAR(20) DEFAULT 'draft' NOT NULL COMMENT 'draft, sent, partially_received, received, closed or cancelled',
    `order_id` INTEGER COMMENT 'deprecated since 3.6: the customer order whose sale opened the supplier order, NULL otherwise; what every customer order asked is on supplier_order_line_order',
    `sale_triggered` TINYINT DEFAULT 0 NOT NULL COMMENT '1: opened by the sales, completed by the next ones while a draft; the customer orders are on its lines',
    `sent_at` DATETIME,
    `expected_on` DATE COMMENT 'the expected delivery of the order: the latest line date when sent, editable',
    `acknowledged_on` DATE COMMENT 'date of the acknowledgement of the supplier',
    `acknowledgement_ref` VARCHAR(255) COMMENT 'reference the supplier gave the order',
    `message` TEXT COMMENT 'the message sent with the order',
    `updates_restock_date` TINYINT DEFAULT 1 NOT NULL COMMENT '1: its expected dates update the restock date of preorder combinations',
    `resend_needed` TINYINT DEFAULT 0 NOT NULL COMMENT '1: changed after it was sent, offer to send it again',
    `alert` VARCHAR(32) COMMENT 'what the merchant must look at: send_failed, supplier_inactive, source_order_cancelled, source_order_reduced; NULL: nothing',
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `uk_supplier_order_ref` (`ref`),
    INDEX `idx_supplier_order_order_id_supplier_id` (`order_id`, `supplier_id`),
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
        ON DELETE RESTRICT,
    CONSTRAINT `fk_supplier_order_order_id`
        FOREIGN KEY (`order_id`)
        REFERENCES `order` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- supplier_order_line
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `supplier_order_line`;

CREATE TABLE `supplier_order_line`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `supplier_order_id` INTEGER NOT NULL,
    `product_sale_elements_id` INTEGER COMMENT 'NULL once the combination is deleted: the line keeps its ref and title',
    `product_sale_elements_ref` VARCHAR(255) NOT NULL COMMENT 'ref of the combination, frozen when the line is added',
    `supplier_ref` VARCHAR(255),
    `title` VARCHAR(255) NOT NULL COMMENT 'title frozen when the line is added',
    `unit_price` DECIMAL(16,6) COMMENT 'unit price excluding taxes in the currency of the order, frozen; NULL: unknown',
    `quantity` DOUBLE NOT NULL,
    `merchant_quantity` DOUBLE DEFAULT 0 NOT NULL COMMENT 'what the merchant added by hand to a line of a draft the sales opened, on top of what they ask',
    `confirmed_quantity` DOUBLE COMMENT 'quantity the supplier confirmed; NULL: not confirmed',
    `received_quantity` DOUBLE DEFAULT 0 NOT NULL,
    `expected_on` DATE COMMENT 'expected delivery computed when the order is sent',
    `confirmed_on` DATE COMMENT 'delivery date the supplier confirmed',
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
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- supplier_order_line_order
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `supplier_order_line_order`;

CREATE TABLE `supplier_order_line_order`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `supplier_order_line_id` INTEGER NOT NULL,
    `order_id` INTEGER NOT NULL COMMENT 'the customer order whose sale asked for the line',
    `quantity` DOUBLE NOT NULL COMMENT 'what the sale asked of the line, before the minimum and the pack of the supplier',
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
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- supplier_order_reception
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `supplier_order_reception`;

CREATE TABLE `supplier_order_reception`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `supplier_order_id` INTEGER NOT NULL,
    `admin_id` INTEGER COMMENT 'the admin who received; NULL from the command line or once the admin is gone',
    `received_at` DATETIME NOT NULL,
    `cancelled_at` DATETIME COMMENT 'when the reception was cancelled by an inverse write',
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
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- supplier_order_reception_line
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `supplier_order_reception_line`;

CREATE TABLE `supplier_order_reception_line`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `supplier_order_reception_id` INTEGER NOT NULL,
    `supplier_order_line_id` INTEGER NOT NULL,
    `quantity` DOUBLE NOT NULL,
    `purchase_price_before` DECIMAL(16,6) COMMENT 'the purchase price of the combination before this reception wrote it; NULL: it had none',
    `purchase_price_written` DECIMAL(16,6) COMMENT 'the purchase price this reception wrote on the combination; NULL: it wrote none, its cancellation leaves the price alone',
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
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- admin_sale_unit
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `admin_sale_unit`;

CREATE TABLE `admin_sale_unit`
(
    `admin_id` INTEGER NOT NULL,
    `sale_unit_id` INTEGER NOT NULL,
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`admin_id`,`sale_unit_id`),
    INDEX `idx_admin_sale_unit_sale_unit_id` (`sale_unit_id`),
    CONSTRAINT `fk_admin_sale_unit_admin_id`
        FOREIGN KEY (`admin_id`)
        REFERENCES `admin` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_admin_sale_unit_sale_unit_id`
        FOREIGN KEY (`sale_unit_id`)
        REFERENCES `sale_unit` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- sale_unit_config
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `sale_unit_config`;

CREATE TABLE `sale_unit_config`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `sale_unit_id` INTEGER NOT NULL,
    `name` VARCHAR(255) NOT NULL COMMENT 'one of the store settings a sale unit may set for itself (ConfigQuery::SALE_UNIT_SCOPED_NAMES)',
    `value` TEXT NOT NULL,
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `sale_unit_config_unique` (`sale_unit_id`, `name`),
    CONSTRAINT `fk_sale_unit_config_sale_unit_id`
        FOREIGN KEY (`sale_unit_id`)
        REFERENCES `sale_unit` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- sale_unit_module_config
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `sale_unit_module_config`;

CREATE TABLE `sale_unit_module_config`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `sale_unit_id` INTEGER NOT NULL,
    `module_id` INTEGER NOT NULL,
    `name` VARCHAR(255) NOT NULL,
    `value` TEXT,
    `secret` TINYINT(1) DEFAULT 0 NOT NULL COMMENT 'a secret value (a key, a password) is written and never read back by the API',
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `sale_unit_module_config_unique` (`sale_unit_id`, `module_id`, `name`),
    INDEX `idx_sale_unit_module_config_module_id` (`module_id`),
    CONSTRAINT `fk_sale_unit_module_config_sale_unit_id`
        FOREIGN KEY (`sale_unit_id`)
        REFERENCES `sale_unit` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_sale_unit_module_config_module_id`
        FOREIGN KEY (`module_id`)
        REFERENCES `module` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- export_job
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `export_job`;

CREATE TABLE `export_job`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `export_id` INTEGER NOT NULL,
    `admin_id` INTEGER COMMENT 'the admin who asked for the export, NULL once that admin is gone',
    `status` VARCHAR(20) DEFAULT 'queued' NOT NULL COMMENT 'queued, running, done or failed',
    `serializer` VARCHAR(100) NOT NULL COMMENT 'the id of the serializer the file is written with',
    `archiver` VARCHAR(100) COMMENT 'the id of the archiver the file is packed with, NULL for none',
    `lang_id` INTEGER,
    `include_images` TINYINT DEFAULT 0 NOT NULL,
    `include_documents` TINYINT DEFAULT 0 NOT NULL,
    `range_start` DATETIME,
    `range_end` DATETIME,
    `filters` TEXT COMMENT 'the filters of the screen the export was launched from, as JSON, NULL for an export launched without any',
    `processed_rows` INTEGER DEFAULT 0 NOT NULL COMMENT 'the rows written so far',
    `file_path` VARCHAR(255) COMMENT 'where the finished file is, on the server',
    `file_name` VARCHAR(255) COMMENT 'the name the file is downloaded under',
    `error` TEXT COMMENT 'why the export failed, as shown to the administrator',
    `report` TEXT COMMENT 'what the export reported: its lines and warnings, as JSON, NULL for an export that reports nothing',
    `started_at` DATETIME,
    `finished_at` DATETIME,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_export_job_export_id` (`export_id`),
    INDEX `idx_export_job_created_at` (`created_at`),
    INDEX `fi_export_job_admin_id` (`admin_id`),
    INDEX `fi_export_job_lang_id` (`lang_id`),
    CONSTRAINT `fk_export_job_export_id`
        FOREIGN KEY (`export_id`)
        REFERENCES `export` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_export_job_admin_id`
        FOREIGN KEY (`admin_id`)
        REFERENCES `admin` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_export_job_lang_id`
        FOREIGN KEY (`lang_id`)
        REFERENCES `lang` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- import_job
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `import_job`;

CREATE TABLE `import_job`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `import_id` INTEGER NOT NULL,
    `admin_id` INTEGER COMMENT 'the admin who asked for the import, NULL once that admin is gone',
    `status` VARCHAR(20) DEFAULT 'queued' NOT NULL COMMENT 'queued, running, done or failed',
    `lang_id` INTEGER,
    `file_path` VARCHAR(255) NOT NULL COMMENT 'where the uploaded file waits for the import, on the server',
    `file_name` VARCHAR(255) NOT NULL COMMENT 'the name the file was uploaded under',
    `imported_rows` INTEGER DEFAULT 0 NOT NULL COMMENT 'the rows the import changed',
    `row_errors` TEXT COMMENT 'the rows the import refused and why, as a JSON list',
    `error` TEXT COMMENT 'why the import failed, as shown to the administrator',
    `started_at` DATETIME,
    `finished_at` DATETIME,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_import_job_import_id` (`import_id`),
    INDEX `idx_import_job_created_at` (`created_at`),
    INDEX `fi_import_job_admin_id` (`admin_id`),
    INDEX `fi_import_job_lang_id` (`lang_id`),
    CONSTRAINT `fk_import_job_import_id`
        FOREIGN KEY (`import_id`)
        REFERENCES `import` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_import_job_admin_id`
        FOREIGN KEY (`admin_id`)
        REFERENCES `admin` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_import_job_lang_id`
        FOREIGN KEY (`lang_id`)
        REFERENCES `lang` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- messenger_messages
--
-- The queue of the background jobs when the shop keeps them in its own
-- database (MESSENGER_TRANSPORT_DSN=doctrine://default), and the jobs that
-- failed for good whatever the transport. Read and written by the Doctrine
-- transport of Symfony Messenger, never by Propel: the table is not in
-- schema.xml and has no model.
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `messenger_messages`;

CREATE TABLE `messenger_messages`
(
    `id` BIGINT NOT NULL AUTO_INCREMENT,
    `body` LONGTEXT NOT NULL,
    `headers` LONGTEXT NOT NULL,
    `queue_name` VARCHAR(190) NOT NULL,
    `created_at` DATETIME NOT NULL,
    `available_at` DATETIME NOT NULL,
    `delivered_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_messenger_messages_queue_name_available_at` (`queue_name`, `available_at`, `delivered_at`, `id`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- customer_payment_method
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `customer_payment_method`;

CREATE TABLE `customer_payment_method`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `customer_id` INTEGER NOT NULL,
    `payment_module_id` INTEGER NOT NULL,
    `token` TEXT NOT NULL COMMENT 'opaque provider reference, never a card number',
    `label` VARCHAR(255) NOT NULL COMMENT 'what the customer sees, written by the payment module, never a full card number',
    `expires_at` DATE COMMENT 'the last day the provider accepts the method, NULL when it does not expire',
    `is_default` TINYINT(1) DEFAULT 0 NOT NULL COMMENT 'the method offered first; at most one per customer',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_customer_payment_method_customer_id` (`customer_id`),
    INDEX `fk_customer_payment_method_payment_module_id_idx` (`payment_module_id`),
    CONSTRAINT `fk_customer_payment_method_customer_id`
        FOREIGN KEY (`customer_id`)
        REFERENCES `customer` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_customer_payment_method_payment_module_id`
        FOREIGN KEY (`payment_module_id`)
        REFERENCES `module` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- order_payment_part
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `order_payment_part`;

CREATE TABLE `order_payment_part`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `order_id` INTEGER NOT NULL,
    `payment_module_id` INTEGER,
    `payment_module_title` VARCHAR(255) COMMENT 'the name the payment module had when it was deleted, NULL while the module is still installed',
    `amount` DECIMAL(16,6) NOT NULL,
    `state` VARCHAR(16) DEFAULT 'pending' NOT NULL COMMENT 'one of OrderPaymentPartState',
    `is_primary` TINYINT(1) DEFAULT 0 NOT NULL COMMENT 'the part that carries the order''s payment module; one per order',
    `position` INTEGER DEFAULT 0 NOT NULL COMMENT 'settlement order, ascending',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_order_payment_part_order_id_position` (`order_id`, `position`),
    INDEX `fk_order_payment_part_payment_module_id_idx` (`payment_module_id`),
    CONSTRAINT `fk_order_payment_part_order_id`
        FOREIGN KEY (`order_id`)
        REFERENCES `order` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_order_payment_part_payment_module_id`
        FOREIGN KEY (`payment_module_id`)
        REFERENCES `module` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- report_mailing
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `report_mailing`;

CREATE TABLE `report_mailing`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `title` VARCHAR(255) NOT NULL COMMENT 'what the merchant calls the report; the subject and the title of the e-mail',
    `export_ref` VARCHAR(255) NOT NULL COMMENT 'ref of the export the report is made of',
    `period` VARCHAR(32) NOT NULL COMMENT 'one of ReportPeriod: the period the export covers, relative to the day it is sent',
    `frequency` VARCHAR(16) NOT NULL COMMENT 'one of ReportFrequency: daily, weekly or monthly',
    `day_of_week` TINYINT COMMENT 'weekly: the day of the week, 1 (Monday) to 7 (Sunday)',
    `day_of_month` TINYINT COMMENT 'monthly: the day of the month, 1 to 28',
    `send_hour` TINYINT DEFAULT 7 NOT NULL COMMENT 'the hour of the day, in the timezone of PHP, from which the report is sent',
    `locale` VARCHAR(10) NOT NULL COMMENT 'the language of the e-mail and of the export',
    `recipients` TEXT NOT NULL COMMENT 'e-mail addresses, comma separated',
    `enabled` TINYINT DEFAULT 1 NOT NULL,
    `last_period_end` DATE COMMENT 'the end of the last period sent to every recipient',
    `pending_recipients` TEXT COMMENT 'the recipients the last send failed for, comma separated, to be tried again on their own; NULL when none',
    `pending_attempts` TINYINT DEFAULT 0 NOT NULL COMMENT 'how many times the period has been tried again for the recipients still waiting; back to 0 with each new period',
    `last_sent_at` DATETIME,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- search_synonym
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `search_synonym`;

CREATE TABLE `search_synonym`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `lang_id` INTEGER NOT NULL,
    `term` VARCHAR(255) NOT NULL,
    `synonyms` TEXT NOT NULL,
    `bidirectional` TINYINT DEFAULT 0 NOT NULL,
    `active` TINYINT DEFAULT 1 NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `search_synonym_lang_term_UNIQUE` (`lang_id`, `term`),
    CONSTRAINT `fk_search_synonym_lang_id`
        FOREIGN KEY (`lang_id`)
        REFERENCES `lang` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- search_term_redirect
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `search_term_redirect`;

CREATE TABLE `search_term_redirect`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `lang_id` INTEGER NOT NULL,
    `term` VARCHAR(255) NOT NULL,
    `target_type` VARCHAR(16) NOT NULL,
    `target_id` INTEGER,
    `url` VARCHAR(2048),
    `active` TINYINT DEFAULT 1 NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `search_term_redirect_lang_term_UNIQUE` (`lang_id`, `term`),
    INDEX `idx_search_term_redirect_target` (`target_type`, `target_id`),
    CONSTRAINT `fk_search_term_redirect_lang_id`
        FOREIGN KEY (`lang_id`)
        REFERENCES `lang` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- search_log
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `search_log`;

CREATE TABLE `search_log`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `term` VARCHAR(255) NOT NULL,
    `lang_id` INTEGER NOT NULL,
    `result_count` INTEGER NOT NULL,
    `search_key` VARCHAR(32) NOT NULL,
    `converted` TINYINT DEFAULT 0 NOT NULL,
    `created_at` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `search_log_search_key_UNIQUE` (`search_key`),
    INDEX `idx_search_log_created_at` (`created_at`),
    INDEX `idx_search_log_lang_term` (`lang_id`, `term`, `created_at`, `result_count`, `converted`),
    INDEX `fi_search_log_lang_id` (`lang_id`),
    CONSTRAINT `fk_search_log_lang_id`
        FOREIGN KEY (`lang_id`)
        REFERENCES `lang` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- subscription_plan
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `subscription_plan`;

CREATE TABLE `subscription_plan`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `product_id` INTEGER NOT NULL,
    `period_unit` VARCHAR(8) DEFAULT 'month' NOT NULL COMMENT 'one of PeriodUnit: week, month, quarter or year',
    `period_count` INTEGER DEFAULT 1 NOT NULL COMMENT 'how many period units an installment pays for',
    `trial_days` INTEGER DEFAULT 0 NOT NULL COMMENT 'days served before the first charge; 0: no trial',
    `installment_count` INTEGER COMMENT 'how many installments the subscription is billed in total; NULL: until it is cancelled',
    `commitment_count` INTEGER COMMENT 'how many installments the customer commits to before a cancellation takes effect; NULL: no commitment',
    `pausable` TINYINT DEFAULT 0 NOT NULL COMMENT 'whether the customer may pause a subscription to this plan',
    `visible` TINYINT DEFAULT 1 NOT NULL,
    `position` INTEGER DEFAULT 0 NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_subscription_plan_product_id_position` (`product_id`, `position`),
    CONSTRAINT `fk_subscription_plan_product_id`
        FOREIGN KEY (`product_id`)
        REFERENCES `product` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- subscription_plan_price
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `subscription_plan_price`;

CREATE TABLE `subscription_plan_price`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `subscription_plan_id` INTEGER NOT NULL,
    `currency_id` INTEGER NOT NULL,
    `price` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL COMMENT 'the price without taxes of one installment of one unit',
    `from_default_currency` TINYINT DEFAULT 0 NOT NULL COMMENT 'the price is converted from the price in the default currency rather than typed',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `subscription_plan_price_plan_currency_unique` (`subscription_plan_id`, `currency_id`),
    INDEX `idx_subscription_plan_price_currency_id` (`currency_id`),
    CONSTRAINT `fk_subscription_plan_price_subscription_plan_id`
        FOREIGN KEY (`subscription_plan_id`)
        REFERENCES `subscription_plan` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_subscription_plan_price_currency_id`
        FOREIGN KEY (`currency_id`)
        REFERENCES `currency` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- subscription
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `subscription`;

CREATE TABLE `subscription`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `ref` VARCHAR(45) NOT NULL,
    `customer_id` INTEGER NOT NULL,
    `subscription_plan_id` INTEGER COMMENT 'the plan the subscription was taken on; its values are copied below, NULL once the plan is deleted',
    `product_sale_elements_id` INTEGER COMMENT 'the sale element delivered at each installment; NULL once it is deleted, and the subscription can no longer be billed',
    `quantity` INTEGER DEFAULT 1 NOT NULL,
    `currency_id` INTEGER NOT NULL,
    `lang_id` INTEGER NOT NULL,
    `period_unit` VARCHAR(8) NOT NULL COMMENT 'copied from the plan: week, month, quarter or year',
    `period_count` INTEGER DEFAULT 1 NOT NULL COMMENT 'copied from the plan',
    `installment_count` INTEGER COMMENT 'copied from the plan; NULL: until it is cancelled',
    `commitment_count` INTEGER COMMENT 'copied from the plan; NULL: no commitment',
    `pausable` TINYINT DEFAULT 0 NOT NULL COMMENT 'copied from the plan',
    `unit_price` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL COMMENT 'the price without taxes of one unit, frozen from the plan in the currency of the subscription',
    `initial_order_id` INTEGER COMMENT 'the order the subscription was taken with',
    `delivery_module_id` INTEGER NOT NULL,
    `payment_module_id` INTEGER NOT NULL,
    `customer_payment_method_id` INTEGER COMMENT 'the stored method the installments are charged to; NULL once it is forgotten, and a charge is then declined',
    `status` VARCHAR(16) DEFAULT 'active' NOT NULL COMMENT 'one of SubscriptionStatus, written by SubscriptionStateMachine alone',
    `billing_anchor_day` TINYINT DEFAULT 1 NOT NULL COMMENT 'the day of the month the periods end on, kept when a month is shorter',
    `current_period_start` DATETIME,
    `current_period_end` DATETIME,
    `next_billing_at` DATETIME COMMENT 'when the next installment is due; NULL once nothing is due any more',
    `next_retry_at` DATETIME COMMENT 'when a failed installment is tried again; NULL when none waits',
    `failure_count` INTEGER DEFAULT 0 NOT NULL COMMENT 'how many charges of the current installment were declined in a row',
    `installments_billed` INTEGER DEFAULT 0 NOT NULL COMMENT 'how many installments were paid, the initial order included when there is no trial',
    `cancel_at` DATETIME COMMENT 'when a cancelled subscription ends',
    `paused_at` DATETIME,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `subscription_ref_unique` (`ref`),
    INDEX `idx_subscription_status_next_billing_at` (`status`, `next_billing_at`),
    INDEX `idx_subscription_status_next_retry_at` (`status`, `next_retry_at`),
    INDEX `idx_subscription_customer_id_status` (`customer_id`, `status`),
    INDEX `fk_subscription_subscription_plan_id_idx` (`subscription_plan_id`),
    INDEX `fk_subscription_product_sale_elements_id_idx` (`product_sale_elements_id`),
    INDEX `fk_subscription_initial_order_id_idx` (`initial_order_id`),
    INDEX `fk_subscription_customer_payment_method_id_idx` (`customer_payment_method_id`),
    CONSTRAINT `fk_subscription_customer_id`
        FOREIGN KEY (`customer_id`)
        REFERENCES `customer` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_subscription_subscription_plan_id`
        FOREIGN KEY (`subscription_plan_id`)
        REFERENCES `subscription_plan` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_subscription_product_sale_elements_id`
        FOREIGN KEY (`product_sale_elements_id`)
        REFERENCES `product_sale_elements` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_subscription_initial_order_id`
        FOREIGN KEY (`initial_order_id`)
        REFERENCES `order` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL,
    CONSTRAINT `fk_subscription_customer_payment_method_id`
        FOREIGN KEY (`customer_payment_method_id`)
        REFERENCES `customer_payment_method` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- subscription_order
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `subscription_order`;

CREATE TABLE `subscription_order`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `subscription_id` INTEGER NOT NULL,
    `installment_number` INTEGER NOT NULL COMMENT '1 for the first installment',
    `order_id` INTEGER COMMENT 'the order of the installment, charged again on a retry; NULL until it is placed',
    `state` VARCHAR(16) DEFAULT 'pending' NOT NULL COMMENT 'one of SubscriptionOrderState: pending, paid or failed',
    `attempt_count` INTEGER DEFAULT 0 NOT NULL COMMENT 'how many charges of the installment were tried',
    `last_error` VARCHAR(255) COMMENT 'what the payment module answered to the last failed charge, never a token',
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `subscription_order_installment_unique` (`subscription_id`, `installment_number`),
    INDEX `fk_subscription_order_order_id_idx` (`order_id`),
    CONSTRAINT `fk_subscription_order_subscription_id`
        FOREIGN KEY (`subscription_id`)
        REFERENCES `subscription` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE,
    CONSTRAINT `fk_subscription_order_order_id`
        FOREIGN KEY (`order_id`)
        REFERENCES `order` (`id`)
        ON UPDATE RESTRICT
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- subscription_history
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `subscription_history`;

CREATE TABLE `subscription_history`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `subscription_id` INTEGER NOT NULL,
    `from_status` VARCHAR(16) COMMENT 'NULL for the creation',
    `to_status` VARCHAR(16) NOT NULL,
    `actor_type` VARCHAR(16) NOT NULL COMMENT 'customer, admin or system',
    `actor_id` INTEGER,
    `note` VARCHAR(255),
    `created_at` DATETIME,
    PRIMARY KEY (`id`),
    INDEX `idx_subscription_history_subscription_id` (`subscription_id`),
    CONSTRAINT `fk_subscription_history_subscription_id`
        FOREIGN KEY (`subscription_id`)
        REFERENCES `subscription` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- subscription_plan_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `subscription_plan_i18n`;

CREATE TABLE `subscription_plan_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    `description` LONGTEXT,
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `subscription_plan_i18n_fk_357957`
        FOREIGN KEY (`id`)
        REFERENCES `subscription_plan` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- trade_terms_i18n
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `trade_terms_i18n`;

CREATE TABLE `trade_terms_i18n`
(
    `id` INTEGER NOT NULL,
    `locale` VARCHAR(5) DEFAULT 'en_US' NOT NULL,
    `title` VARCHAR(255),
    PRIMARY KEY (`id`,`locale`),
    CONSTRAINT `trade_terms_i18n_fk_dddcf3`
        FOREIGN KEY (`id`)
        REFERENCES `trade_terms` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

# This restores the fkey checks, after having unset them earlier
SET FOREIGN_KEY_CHECKS = 1;
