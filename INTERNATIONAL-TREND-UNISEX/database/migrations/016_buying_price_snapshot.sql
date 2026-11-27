-- Preserve the cost price at the time of sale so historical gross profit stays accurate.
ALTER TABLE sale_items
  ADD COLUMN buying_unit_price DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER listed_unit_price;

UPDATE sale_items si
JOIN product_variants v ON v.id = si.variant_id
SET si.buying_unit_price = v.buying_price
WHERE si.buying_unit_price = 0;
