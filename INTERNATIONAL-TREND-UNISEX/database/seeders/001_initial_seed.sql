USE international_trend_unisex;

INSERT INTO branches (name, code, address, phone)
VALUES ('Sinza Vatican', 'SINZA-001', 'Sinza Vatican, Dar es Salaam, Tanzania', '+255671812883');

INSERT INTO categories (name, description) VALUES
('Shirts', 'Shirts and tops'),
('Trousers', 'Trousers, jeans and pants'),
('Shoes', 'Footwear'),
('Dresses', 'Dresses and outfits'),
('Jackets', 'Jackets and outerwear'),
('Accessories', 'Fashion accessories');

INSERT INTO colors (name, hex_code) VALUES
('Black', '#000000'), ('White', '#FFFFFF'), ('Blue', '#0000FF'),
('Grey', '#808080'), ('Red', '#FF0000'), ('Brown', '#8B4513');

INSERT INTO sizes (name, sort_order) VALUES
('XS', 1), ('S', 2), ('M', 3), ('L', 4), ('XL', 5), ('XXL', 6),
('28', 10), ('30', 11), ('32', 12), ('34', 13), ('36', 14), ('38', 15),
('40', 20), ('41', 21), ('42', 22), ('43', 23), ('44', 24), ('45', 25);

INSERT INTO app_settings (setting_key, setting_value) VALUES
('business_name', 'International Trend Unisex'),
('currency', 'TZS'),
('timezone', 'Africa/Dar_es_Salaam'),
('default_low_stock_threshold', '5');
