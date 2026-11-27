USE international_trend_unisex;

INSERT INTO app_settings (setting_key, setting_value) VALUES
  ('mail_sender_name', 'International Trend Unisex'),
  ('smtp_password_encrypted', '')
ON DUPLICATE KEY UPDATE setting_key = VALUES(setting_key);
