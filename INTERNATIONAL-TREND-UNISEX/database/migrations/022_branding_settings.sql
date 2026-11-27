INSERT INTO app_settings (setting_key, setting_value)
VALUES ('system_name', 'International Trend Unisex'), ('system_logo_path', '/assets/shop-symbol.png')
ON DUPLICATE KEY UPDATE setting_key = VALUES(setting_key);
