-- Stole -> parent product mapping (7 rows)
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `stole_product_mapping` (
  `entity_id`       INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `stole_sku`       VARCHAR(64)  NOT NULL,
  `parent_sku`      VARCHAR(64)  NOT NULL,
  `color`           VARCHAR(64)  NOT NULL,
  `parent_category` VARCHAR(64)  NOT NULL,
  `parent_type`     VARCHAR(128) NULL,
  `parent_subtype`  VARCHAR(128) NULL,
  `position`        INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at`      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`entity_id`),
  UNIQUE KEY `UNQ_STOLE_PARENT` (`stole_sku`, `parent_sku`),
  KEY `IDX_PARENT_SKU` (`parent_sku`),
  KEY `IDX_COLOR` (`color`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Stole to parent product mapping by color';

START TRANSACTION;

INSERT INTO `stole_product_mapping` (`stole_sku`, `parent_sku`, `color`, `parent_category`, `parent_type`, `parent_subtype`, `position`) VALUES
('MTE3038', 'SAR1001', 'Green', 'Saree', 'Banarasi Saree', NULL, 1),
('MTE3038', 'SKS2001', 'Green', 'Salwar Kameez', 'Anarkali Suit', NULL, 1),
('MTE3038', 'LEH3001', 'Green', 'Lehenga', 'Bridal Lehenga', NULL, 1),
('MTE3038', 'IND4001', 'Green', 'Indowestern', 'Gowns', NULL, 1),
('MTE3038', 'MEN5001', 'Green', 'Menswear', 'Kurta Pajama', 'Cotton', 1),
('MTE3038', 'KID6001', 'Green', 'Kidswear', 'Girls', 'Lehenga', 1),
('MTE3040', 'SAR1002', 'Red', 'Saree', 'Banarasi Saree', NULL, 1)
ON DUPLICATE KEY UPDATE `color` = VALUES(`color`), `parent_category` = VALUES(`parent_category`),
  `parent_type` = VALUES(`parent_type`), `parent_subtype` = VALUES(`parent_subtype`), `position` = VALUES(`position`);

COMMIT;
