INSERT INTO app_settings (setting_key, setting_value)
VALUES ('shop_name', 'International Trend Unisex'), ('shop_logo_path', '/assets/shop-logo.png')
ON DUPLICATE KEY UPDATE setting_key = VALUES(setting_key);
