CREATE TABLE IF NOT EXISTS forum_sequences (
    name VARCHAR(32) PRIMARY KEY,
    value INT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO forum_sequences (name, value)
SELECT 'user_id', GREATEST(1000, COALESCE(MAX(user_id), 0)) FROM users
ON DUPLICATE KEY UPDATE value = GREATEST(value, VALUES(value));

UPDATE threads t
LEFT JOIN (
    SELECT thread_id, COUNT(*) AS total FROM replies WHERE status = 'normal' GROUP BY thread_id
) r ON r.thread_id = t.id
SET t.reply_count = COALESCE(r.total, 0), t.updated_at = t.updated_at
WHERE t.reply_count <> COALESCE(r.total, 0);
