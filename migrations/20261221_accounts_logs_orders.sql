-- --------------------------------------------------------
-- Accounts & Logs supplier orders: durable wallet/idempotency ledger
-- Supplier checkout remains disabled until the implemented PHP transaction workflow passes database-backed and production-host verification.
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS `accounts_logs_orders` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT UNSIGNED NOT NULL,
  `idempotency_key` VARCHAR(128) NOT NULL,
  `order_reference` VARCHAR(60) NOT NULL,
  `product_id` VARCHAR(120) NOT NULL,
  `product_name` VARCHAR(200) NOT NULL,
  `amount` DECIMAL(15, 2) NOT NULL,
  `supplier_cost` DECIMAL(15, 2) NULL,
  `currency` CHAR(3) NOT NULL DEFAULT 'NGN',
  `status` ENUM('created','reserved','submitted','processing','completed','failed','refund_pending','refunded','unknown') NOT NULL DEFAULT 'created',
  `provider_order_id` VARCHAR(120) NULL,
  `balance_before` DECIMAL(15, 2) NULL,
  `balance_after` DECIMAL(15, 2) NULL,
  `debit_transaction_reference` VARCHAR(60) NULL,
  `refund_transaction_reference` VARCHAR(60) NULL,
  `request_payload` LONGTEXT NULL,
  `provider_response` LONGTEXT NULL,
  `failure_reason` TEXT NULL,
  `submitted_at` DATETIME NULL,
  `completed_at` DATETIME NULL,
  `refunded_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_accounts_logs_user_idempotency` (`user_id`, `idempotency_key`),
  UNIQUE KEY `uq_accounts_logs_order_reference` (`order_reference`),
  UNIQUE KEY `uq_accounts_logs_provider_order` (`provider_order_id`),
  UNIQUE KEY `uq_accounts_logs_debit_tx` (`debit_transaction_reference`),
  UNIQUE KEY `uq_accounts_logs_refund_tx` (`refund_transaction_reference`),
  KEY `idx_accounts_logs_user_status` (`user_id`, `status`),
  KEY `idx_accounts_logs_created` (`created_at`),
  CONSTRAINT `fk_accounts_logs_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
