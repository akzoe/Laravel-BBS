-- 平台邀请码列表与导出按状态筛选、再按创建时间倒序分页时，沿「状态 + 创建时间 + 主键」
-- 索引直接定位总数和当前页，不再扫描整张邀请码表并执行 filesort。
-- 使用者和使用时间索引保持平台邀请码统计在新增排序索引后不回退。
-- 三组索引定义与 ALGORITHM=INPLACE, LOCK=NONE 均兼容 MySQL 5.7；中断后只补缺失索引。
-- 不设行数跳过阈值：筛选接口依赖该索引，无法在线建索引时应失败并核对容量或长事务，
-- 由 migration_execute 将元数据锁等待限制在 2 秒，避免退化为锁表 COPY。
SET @invite_codes_status_created_missing := (
    SELECT COUNT(*) = 0
    FROM information_schema.statistics
    WHERE table_schema = DATABASE()
      AND table_name = 'invite_codes'
      AND index_name = 'invite_codes_status_created_id'
);
SET @invite_codes_used_by_missing := (
    SELECT COUNT(*) = 0
    FROM information_schema.statistics
    WHERE table_schema = DATABASE()
      AND table_name = 'invite_codes'
      AND index_name = 'invite_codes_used_by_status'
);
SET @invite_codes_used_at_missing := (
    SELECT COUNT(*) = 0
    FROM information_schema.statistics
    WHERE table_schema = DATABASE()
      AND table_name = 'invite_codes'
      AND index_name = 'invite_codes_used_at_status'
);
SET @invite_codes_read_ddl := CONCAT(
    'ALTER TABLE invite_codes ',
    IF(@invite_codes_status_created_missing,
        'ADD INDEX invite_codes_status_created_id (status, created_at, id), ', ''),
    IF(@invite_codes_used_by_missing,
        'ADD INDEX invite_codes_used_by_status (used_by, status), ', ''),
    IF(@invite_codes_used_at_missing,
        'ADD INDEX invite_codes_used_at_status (used_at, status), ', ''),
    'ALGORITHM=INPLACE, LOCK=NONE'
);
SET @invite_codes_read_ddl := IF(
    @invite_codes_status_created_missing
        OR @invite_codes_used_by_missing
        OR @invite_codes_used_at_missing,
    @invite_codes_read_ddl,
    'SELECT 1'
);
PREPARE invite_codes_read_stmt FROM @invite_codes_read_ddl;
EXECUTE invite_codes_read_stmt;
DEALLOCATE PREPARE invite_codes_read_stmt;
