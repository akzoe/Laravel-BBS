SET @reply_updated_at_missing := (
    SELECT COUNT(*) = 0 FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'replies' AND column_name = 'updated_at'
);

SET @reply_updated_at_ddl := IF(
    @reply_updated_at_missing,
    'ALTER TABLE replies ADD COLUMN updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
    'SELECT 1'
);

PREPARE reply_updated_at_stmt FROM @reply_updated_at_ddl;
EXECUTE reply_updated_at_stmt;
DEALLOCATE PREPARE reply_updated_at_stmt;
