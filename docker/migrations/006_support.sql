CREATE TABLE IF NOT EXISTS support_tickets (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ticket_no CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    receipt_hash BINARY(32) NOT NULL,
    topic VARCHAR(20) NOT NULL,
    contact VARCHAR(254) NOT NULL,
    description TEXT NOT NULL,
    claimed_order VARCHAR(64) NOT NULL DEFAULT '',
    status VARCHAR(24) NOT NULL DEFAULT 'open',
    revision INT UNSIGNED NOT NULL DEFAULT 0,
    order_id VARCHAR(64),
    provider VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin,
    trade_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin,
    amount DECIMAL(10,2),
    refund_ref VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin UNIQUE,
    result_ref VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY support_channel_result (provider, result_ref),
    KEY support_queue (status, id),
    FOREIGN KEY (order_id) REFERENCES payment_orders(order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS support_events (
    ticket_id INT UNSIGNED NOT NULL,
    revision INT UNSIGNED NOT NULL,
    action VARCHAR(32) NOT NULL,
    operator_ref VARCHAR(64) NOT NULL,
    evidence_ref VARCHAR(96) NOT NULL,
    public_message TEXT NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (ticket_id, revision),
    FOREIGN KEY (ticket_id) REFERENCES support_tickets(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
