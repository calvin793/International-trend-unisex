USE international_trend_unisex;

INSERT INTO app_settings (setting_key, setting_value) VALUES
  ('stock_added_email_enabled', '1')
ON DUPLICATE KEY UPDATE setting_key = VALUES(setting_key);
