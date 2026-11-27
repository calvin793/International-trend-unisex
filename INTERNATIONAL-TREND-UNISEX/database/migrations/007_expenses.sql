USE international_trend_unisex;

CREATE TABLE IF NOT EXISTS expenses (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  branch_id BIGINT UNSIGNED NULL,
  category ENUM(
    'salary',
    'rent',
    'utilities',
    'transport',
    'maintenance',
    'communications',
    'supplies',
    'other'
  ) NOT NULL,
  description VARCHAR(255) NOT NULL,
  amount DECIMAL(14,2) NOT NULL,
  expense_date DATE NOT NULL,
  created_by BIGINT UNSIGNED NULL,
  is_voided TINYINT(1) NOT NULL DEFAULT 0,
  voided_by BIGINT UNSIGNED NULL,
  voided_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  CONSTRAINT fk_expenses_branch FOREIGN KEY (branch_id) REFERENCES branches (id) ON DELETE SET NULL,
  CONSTRAINT fk_expenses_creator FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL,
  CONSTRAINT fk_expenses_voider FOREIGN KEY (voided_by) REFERENCES users (id) ON DELETE SET NULL,
  CONSTRAINT chk_expenses_amount CHECK (amount > 0),
  KEY idx_expenses_date_status (expense_date, is_voided),
  KEY idx_expenses_branch_date (branch_id, expense_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
