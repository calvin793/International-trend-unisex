USE international_trend_unisex;

ALTER TABLE users
  ADD COLUMN profile_picture_path VARCHAR(255) NULL AFTER phone;

INSERT INTO app_settings (setting_key, setting_value) VALUES
  ('manager_notification_email', 'hashunique8@gmail.com'),
  ('sale_receipt_email_enabled', '1'),
  ('stock_added_notice_enabled', '1'),
  ('low_stock_email_enabled', '1'),
  ('low_stock_threshold', '4')
ON DUPLICATE KEY UPDATE setting_key = VALUES(setting_key);
