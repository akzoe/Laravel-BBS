SET NAMES utf8mb4;
SET @photography_site = DATABASE() = 'forum_photography';
SET @fixture_order_prefix = IF(@photography_site, 'PHOTO-DEMO-', 'LOCAL-DEMO-');
SET @fixture_code_prefix = REPLACE(@fixture_order_prefix, '-', '');

START TRANSACTION;
INSERT INTO site_settings (setting_key, setting_value) VALUES
('site_name', IF(@photography_site, '本地摄影论坛', '本地测试论坛')),
('invite_code_price', '2.00'),
('sales_enabled', '1')
ON DUPLICATE KEY UPDATE setting_key = VALUES(setting_key);
INSERT INTO categories (slug, name, description) VALUES
(IF(@photography_site, 'photo-demo', 'local-demo'), IF(@photography_site, '摄影交流区', '模拟交流区'), '本地测试栏目')
ON DUPLICATE KEY UPDATE slug = VALUES(slug);
INSERT INTO payment_orders (order_id, payment_type, device_type, amount, status, paid_at) VALUES
(CONCAT(@fixture_order_prefix, '001'), 'fixture', 'pc', 2.00, 'paid', NOW()),
(CONCAT(@fixture_order_prefix, '002'), 'fixture', 'pc', 2.00, 'paid', NOW()),
(CONCAT(@fixture_order_prefix, '003'), 'fixture', 'pc', 2.00, 'paid', NOW())
ON DUPLICATE KEY UPDATE order_id = VALUES(order_id);
INSERT INTO invite_codes (code, order_id, amount) VALUES
(CONCAT(@fixture_code_prefix, '001'), CONCAT(@fixture_order_prefix, '001'), 2.00),
(CONCAT(@fixture_code_prefix, '002'), CONCAT(@fixture_order_prefix, '002'), 2.00),
(CONCAT(@fixture_code_prefix, '003'), CONCAT(@fixture_order_prefix, '003'), 2.00)
ON DUPLICATE KEY UPDATE id = id;
COMMIT;
