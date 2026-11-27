USE international_trend_unisex;

ALTER TABLE sale_items
  ADD COLUMN listed_unit_price DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER variant_id;

UPDATE sale_items
SET listed_unit_price = unit_price;
