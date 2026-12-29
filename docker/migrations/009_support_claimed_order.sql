-- 过期订单清理会用 claimed_order 排除已有客服工单的订单。单独按 order_id 与
-- claimed_order 建立存在性检查的索引，避免每条候选订单都扫描全部工单。
-- 中断后先检查索引是否存在，仅补建缺失索引；MySQL 5.7 支持在线建二级索引。
SET @support_claimed_order_missing := (
    SELECT COUNT(*) = 0
    FROM information_schema.statistics
    WHERE table_schema = DATABASE()
      AND table_name = 'support_tickets'
      AND index_name = 'support_claimed_order'
);
SET @support_claimed_order_ddl := IF(
    @support_claimed_order_missing,
    'ALTER TABLE support_tickets ADD INDEX support_claimed_order (claimed_order), ALGORITHM=INPLACE, LOCK=NONE',
    'SELECT 1'
);
PREPARE support_claimed_order_stmt FROM @support_claimed_order_ddl;
EXECUTE support_claimed_order_stmt;
DEALLOCATE PREPARE support_claimed_order_stmt;
