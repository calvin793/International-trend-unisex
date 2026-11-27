-- Returns/refunds and end-of-day cash reconciliation.
-- Apply after migration 014_saved_customer_names.sql.

CREATE TABLE IF NOT EXISTS sale_returns (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  return_number VARCHAR(40) NOT NULL UNIQUE,
  sale_id BIGINT UNSIGNED NOT NULL,
  branch_id BIGINT UNSIGNED NOT NULL,
  processed_by BIGINT UNSIGNED NOT NULL,
  refund_method ENUM('cash','mobile_money','bank','card','store_credit','none') NOT NULL DEFAULT 'none',
  refund_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  reason VARCHAR(255) NOT NULL,
  notes VARCHAR(500) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_returns_sale FOREIGN KEY (sale_id) REFERENCES sales(id),
  CONSTRAINT fk_returns_branch FOREIGN KEY (branch_id) REFERENCES branches(id),
  CONSTRAINT fk_returns_user FOREIGN KEY (processed_by) REFERENCES users(id),
  CONSTRAINT chk_return_amount CHECK (refund_amount >= 0),
  INDEX idx_returns_sale_date (sale_id, created_at),
  INDEX idx_returns_branch_date (branch_id, created_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS sale_return_items (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  return_id BIGINT UNSIGNED NOT NULL,
  sale_item_id BIGINT UNSIGNED NOT NULL,
  variant_id BIGINT UNSIGNED NOT NULL,
  quantity INT UNSIGNED NOT NULL,
  unit_refund DECIMAL(14,2) NOT NULL,
  line_refund DECIMAL(14,2) NOT NULL,
  CONSTRAINT fk_return_items_return FOREIGN KEY (return_id) REFERENCES sale_returns(id) ON DELETE CASCADE,
  CONSTRAINT fk_return_items_sale_item FOREIGN KEY (sale_item_id) REFERENCES sale_items(id),
  CONSTRAINT fk_return_items_variant FOREIGN KEY (variant_id) REFERENCES product_variants(id),
  CONSTRAINT chk_return_item_quantity CHECK (quantity > 0),
  CONSTRAINT chk_return_item_amount CHECK (unit_refund >= 0 AND line_refund >= 0),
  UNIQUE KEY uq_return_sale_item (return_id, sale_item_id),
  INDEX idx_return_items_sale_item (sale_item_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS cash_closings (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  branch_id BIGINT UNSIGNED NOT NULL,
  closed_by BIGINT UNSIGNED NOT NULL,
  closing_date DATE NOT NULL,
  expected_cash DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  counted_cash DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  variance DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  notes VARCHAR(500) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_cash_closing_branch FOREIGN KEY (branch_id) REFERENCES branches(id),
  CONSTRAINT fk_cash_closing_user FOREIGN KEY (closed_by) REFERENCES users(id),
  UNIQUE KEY uq_cash_closing_branch_date (branch_id, closing_date),
  INDEX idx_cash_closing_date (closing_date)
) ENGINE=InnoDB;
