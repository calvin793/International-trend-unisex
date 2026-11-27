USE international_trend_unisex;

ALTER TABLE sales
  ADD COLUMN archived_at DATETIME NULL AFTER customer_phone,
  ADD KEY idx_sales_archived_employee_date (archived_at, employee_id, sold_at);
