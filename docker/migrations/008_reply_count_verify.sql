-- 007 已在升级时做过一次全量校正。原子递增上线后 addReply() 只信任 threads.reply_count，
-- 因此 008 只做只读闸门校验，不再在迁移期间写入 threads：普通 SELECT 走一致性读，
-- 不申请行锁，不与在线 addReply、审核或删除互相等待，也不会把并发提交写回旧计数。
-- 若断言失败（SQLSTATE 21000 / 1242），说明仍有帖子的 reply_count 与
-- status = 'normal' 的回复数不一致：请先停写，按 007 的 UPDATE 核对语句修正后再重试迁移。
SELECT (
    SELECT marker.gate
    FROM (SELECT 1 AS gate UNION ALL SELECT 2) marker
    WHERE EXISTS (
        SELECT 1
        FROM threads t
        LEFT JOIN (
            SELECT thread_id, COUNT(*) AS total
            FROM replies
            WHERE status = 'normal'
            GROUP BY thread_id
        ) r ON r.thread_id = t.id
        WHERE t.reply_count <> COALESCE(r.total, 0)
    )
) INTO @reply_count_reconcile_verified;
