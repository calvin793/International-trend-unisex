USE international_trend_unisex;

ALTER TABLE saved_customer_contacts
  ADD COLUMN customer_name VARCHAR(160) NULL AFTER phone;

UPDATE saved_customer_contacts AS contact
SET customer_name = (
  SELECT s.customer_name
  FROM sales AS s
  WHERE s.customer_phone = contact.phone
    AND s.customer_name IS NOT NULL
    AND s.customer_name <> ''
  ORDER BY s.sold_at DESC, s.id DESC
  LIMIT 1
)
WHERE EXISTS (
  SELECT 1
  FROM sales AS s
  WHERE s.customer_phone = contact.phone
    AND s.customer_name IS NOT NULL
    AND s.customer_name <> ''
);
