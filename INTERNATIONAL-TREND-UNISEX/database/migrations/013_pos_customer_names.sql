USE international_trend_unisex;

ALTER TABLE sales
  ADD COLUMN customer_name VARCHAR(160) NULL AFTER customer_phone,
  ADD KEY idx_sales_customer_name (customer_name);
