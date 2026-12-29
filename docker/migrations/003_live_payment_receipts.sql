CREATE TABLE IF NOT EXISTS live_payment_receipts (
    purchase_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    order_id VARCHAR(64) NOT NULL UNIQUE,
    receipt_digest BINARY(32) NOT NULL,
    provider VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin,
    trade_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin,
    paid_at DATETIME,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY live_payment_browser (receipt_digest),
    FOREIGN KEY (order_id) REFERENCES payment_orders(order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE live_payment_receipts
    ADD UNIQUE KEY live_payment_trade (provider, trade_id);
