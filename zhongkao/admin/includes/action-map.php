<?php
if (!defined('ADMIN_INIT')) {
    die('Access denied');
}

$admin_get_actions = [
    'download_log' => 'log_actions.php'
];

$admin_action_map = [
    // 用户操作
    'ban_user' => 'user_actions.php',
    'unban_user' => 'user_actions.php',
    'delete_user' => 'user_actions.php',
    'update_user' => 'user_actions.php',
    'batch_ban_users' => 'user_actions.php',
    
    // 帖子操作
    'approve_thread' => 'thread_actions.php',
    'reject_thread' => 'thread_actions.php',
    'delete_thread' => 'thread_actions.php',
    'update_thread' => 'thread_actions.php',
    'restore_thread' => 'thread_actions.php',
    'get_thread_data' => 'thread_actions.php',
    'toggle_lock' => 'thread_actions.php',
    'batch_delete_threads' => 'thread_actions.php',
    'batch_approve_threads' => 'thread_actions.php',
    'empty_trash_threads' => 'thread_actions.php',
    
    // 回复操作
    'approve_reply' => 'reply_actions.php',
    'reject_reply' => 'reply_actions.php',
    'delete_reply' => 'reply_actions.php',
    'batch_approve_replies' => 'reply_actions.php',
    'batch_delete_replies' => 'reply_actions.php',
    'empty_trash_replies' => 'reply_actions.php',
    
    // 栏目操作
    'create_category' => 'category_actions.php',
    'update_category' => 'category_actions.php',
    'delete_category' => 'category_actions.php',
    'toggle_category_status' => 'category_actions.php',
    
    // 邀请码操作
    'generate_invite_codes' => 'invite_actions.php',
    'delete_invite_code' => 'invite_actions.php',
    'batch_delete_invite_codes' => 'invite_actions.php',
    'export_invite_codes' => 'invite_actions.php',
    'get_invite_stats' => 'invite_actions.php',
    
    // 日志操作
    'compress_log' => 'log_actions.php',
    'download_log' => 'log_actions.php',
    'delete_log' => 'log_actions.php',
    'clean_old_logs' => 'log_actions.php',
    
    // 系统操作
    'update_site_settings' => 'system_actions.php',
    'clear_cache' => 'system_actions.php',
    'clear_expired_orders' => 'system_actions.php',
    'export_data' => 'batch_actions.php'
];
