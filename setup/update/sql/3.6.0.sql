SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------
-- Supplier orders opened by the sales, one draft per supplier
--
-- The sales fill one draft per supplier (`supplier_order.sale_triggered`), sent
-- once a day at the hour of the supplier (`supplier.sending_time`) in the
-- automatic mode. Each line keeps the customer orders that asked for it and
-- what each asked (`supplier_order_line_order`), and what the merchant added by
-- hand (`supplier_order_line.merchant_quantity`). In 3.5 a supplier order kept a
-- single customer order (`supplier_order.order_id`): each line of such an order
-- is linked to it for its whole quantity, and the order marked as opened by a
-- sale. The column stays, deprecated: it names the customer order whose sale
-- opened the supplier order. The mark keeps a replay off the orders already
-- done, whose lines the next sales may have completed.
-- Replaying the script changes nothing.
-- ---------------------------------------------------------------------

ALTER TABLE `supplier` MODIFY `sending_mode` VARCHAR(16) DEFAULT 'manual' NOT NULL COMMENT 'orders created at a sale: manual (left as drafts) or automatic (sent once a day at sending_time)';

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'supplier' AND `COLUMN_NAME` = 'sending_time');
SET @statement := IF(@add_column, 'ALTER TABLE `supplier` ADD COLUMN `sending_time` TIME DEFAULT \'17:00:00\' NOT NULL COMMENT \'the local hour the draft opened by the sales is sent at, in the automatic mode\' AFTER `sending_mode`', 'DO 0');
PREPARE sale_draft_statement FROM @statement;
EXECUTE sale_draft_statement;
DEALLOCATE PREPARE sale_draft_statement;

ALTER TABLE `supplier_order` MODIFY `order_id` INTEGER COMMENT 'deprecated since 3.6: the customer order whose sale opened the supplier order, NULL otherwise; what every customer order asked is on supplier_order_line_order';

SET @add_column := (SELECT COUNT(*) = 0 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'supplier_order' AND `COLUMN_NAME` = 'sale_triggered');
SET @statement := IF(@add_column, 'ALTER TABLE `supplier_order` ADD COLUMN `sale_triggered` TINYINT DEFAULT 0 NOT NULL COMMENT \'1: opened by the sales, completed by the next ones while a draft; the customer orders are on its lines\' AFTER `order_id`', 'DO 0');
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

INSERT IGNORE INTO `supplier_order_line_order` (`supplier_order_line_id`, `order_id`, `quantity`)
SELECT `line`.`id`, `supplier_order`.`order_id`, `line`.`quantity`
FROM `supplier_order_line` `line`
INNER JOIN `supplier_order` ON `supplier_order`.`id` = `line`.`supplier_order_id`
INNER JOIN `order` ON `order`.`id` = `supplier_order`.`order_id`
WHERE `supplier_order`.`sale_triggered` = 0;

UPDATE `supplier_order` SET `sale_triggered` = 1 WHERE `order_id` IS NOT NULL AND `sale_triggered` = 0;

SET FOREIGN_KEY_CHECKS = 1;
