GRANT CREATE, ALTER, REFERENCES, SELECT, INSERT, UPDATE, DELETE, EVENT ON `site%`.* TO 'pool_admin'@'%';

DROP PROCEDURE IF EXISTS pool_control.enable_site_login;
DELIMITER //
CREATE PROCEDURE pool_control.enable_site_login(IN site_id VARBINARY(255), IN site_password VARBINARY(255))
SQL SECURITY DEFINER
BEGIN
    DECLARE writable_tables VARCHAR(255) DEFAULT 'users,threads,replies,user_stats,count_cache,payment_orders,local_checkout_receipts,live_payment_receipts,invite_codes,operation_logs,moderation_logs';
    DECLARE next_table VARCHAR(64);
    IF site_id IS NULL OR LENGTH(site_id) <> 24 OR HEX(site_id) NOT REGEXP '^(3[0-9]|6[1-6])+$'
        OR site_password IS NULL OR LENGTH(site_password) <> 64 OR HEX(site_password) NOT REGEXP '^(3[0-9]|6[1-6])+$' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid generated site identity';
    END IF;
    SET @site_db = CONCAT('`site', site_id, '`');
    SET @site_account = CONCAT(QUOTE(CONCAT('web', site_id)), '@''%''');
    SET @site_grant = CONCAT('CREATE USER IF NOT EXISTS ', @site_account, ' IDENTIFIED BY ', QUOTE(site_password));
    PREPARE g FROM @site_grant;
    EXECUTE g;
    DEALLOCATE PREPARE g;
    SET @site_grant = CONCAT('ALTER USER ', @site_account, ' IDENTIFIED BY ', QUOTE(site_password));
    PREPARE g FROM @site_grant;
    EXECUTE g;
    DEALLOCATE PREPARE g;
    SET @site_grant = CONCAT('GRANT SELECT ON ', @site_db, '.* TO ', @site_account);
    PREPARE g FROM @site_grant;
    EXECUTE g;
    DEALLOCATE PREPARE g;
    WHILE writable_tables <> '' DO
        SET next_table = SUBSTRING_INDEX(writable_tables, ',', 1);
        SET writable_tables = SUBSTRING(writable_tables, CHAR_LENGTH(next_table) + 2);
        SET @site_grant = CONCAT('GRANT INSERT, UPDATE ON ', @site_db, '.`', next_table, '` TO ', @site_account);
        PREPARE g FROM @site_grant;
        EXECUTE g;
        DEALLOCATE PREPARE g;
    END WHILE;
    SET @site_grant = CONCAT('GRANT UPDATE (value) ON ', @site_db, '.forum_sequences TO ', @site_account);
    PREPARE g FROM @site_grant;
    EXECUTE g;
    DEALLOCATE PREPARE g;
    SET @site_grant = CONCAT('GRANT INSERT ON ', @site_db, '.support_tickets TO ', @site_account);
    PREPARE g FROM @site_grant;
    EXECUTE g;
    DEALLOCATE PREPARE g;
    SET @site_grant = CONCAT('GRANT UPDATE (thread_count) ON ', @site_db, '.categories TO ', @site_account);
    PREPARE g FROM @site_grant;
    EXECUTE g;
    DEALLOCATE PREPARE g;
END//
DELIMITER ;
