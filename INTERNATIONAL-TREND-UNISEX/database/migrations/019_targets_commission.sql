ALTER TABLE employee_targets
  ADD COLUMN commission_percent DECIMAL(5,2) NOT NULL DEFAULT 0.00 AFTER sales_count_target;
