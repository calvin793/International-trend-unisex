USE international_trend_unisex;

ALTER TABLE sales
  ADD COLUMN customer_phone VARCHAR(24) NULL AFTER notes,
  ADD KEY idx_sales_customer_phone (customer_phone);

ALTER TABLE stock_movements
  ADD COLUMN archived_at DATETIME NULL AFTER created_at,
  ADD KEY idx_stock_movements_archived_date (archived_at, created_at);

CREATE TABLE saved_customer_contacts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  phone VARCHAR(24) NOT NULL,
  saved_by BIGINT UNSIGNED NULL,
  saved_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_saved_customer_contacts_phone (phone),
  CONSTRAINT fk_saved_customer_contacts_user FOREIGN KEY (saved_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
