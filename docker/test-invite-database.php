<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc !== 2 || $argv[1] !== '--isolated'
    || !preg_match('/^forum-fleet-[a-f0-9]{16}$/D', (string)getenv('FORUM_FLEET_PROJECT'))) {
    exit(2);
}

define('MVP_INIT', true);
require __DIR__ . '/platform/includes/platform-core.php';
require __DIR__ . '/site-pool/admin.php';
require dirname(__DIR__) . '/zhongkao/includes/local_checkout.php';
require dirname(__DIR__) . '/zhongkao/includes/user_registration.php';

function getDatabase(): PDO
{
    static $db;
    return $db ??= platform_db(pool_admin_entry('site_invite_test'));
}

function verify_step(bool $result, string $step): void
{
    if (!$result) {
        throw new RuntimeException($step);
    }
}

function isValidUsername(string $name): bool { return $name !== ''; }
function isValidPassword(string $value): bool { return $value !== ''; }
require '/var/www/html/zhongkao/includes/security_crypto.php';
function writeLog(string $message, string $level, array $context): void
{
    if ($level === 'error') {
        throw new RuntimeException($message);
    }
}

platform_db(pool_admin_entry('pool_control'))->exec('CREATE DATABASE site_invite_test CHARACTER SET utf8mb4');
$db = getDatabase();
verify_step($db->query('SHOW TABLES')->fetchColumn() === false, 'Requires an empty isolated database');
$all = migration_scripts();
verify_step(apply_schema_migrations($db) === array_keys($all) && !apply_schema_migrations($db), 'Fresh migration or replay');
$db->exec("INSERT INTO site_settings (setting_key, setting_value) VALUES ('invite_code_price','2.30'), ('sales_enabled','1')");
$digest = hash('sha256', random_bytes(16));
verify_step(local_checkout_create_order($db, $digest, '2.00') === null, 'Price changed since confirmation');
$order = local_checkout_create_order($db, $digest, '2.30');
verify_step($order !== null, 'Create order');
$db->exec("UPDATE site_settings SET setting_value = '0' WHERE setting_key = 'sales_enabled'");
verify_step(local_checkout_create_order($db, $digest, '2.30') === null, 'Stop sales');
local_checkout_record_result($db, $order, 'unknown', null);
$db->exec('UPDATE payment_orders SET created_at = UTC_TIMESTAMP() - INTERVAL 6 MINUTE');
verify_step(local_checkout_expire($db) === 0, 'Unknown payment must survive expiry');
$paidAt = $db->query('SELECT created_at + INTERVAL 4 MINUTE FROM payment_orders')->fetchColumn();
for ($i = 0; $i < 2; $i++) {
    verify_step(local_checkout_record_result($db, $order, 'paid', $paidAt) === 'paid', 'Late payment');
}
$codes = local_checkout_available_codes($db, $digest);
verify_step(count($codes) === 1 && $db->query('SELECT amount FROM invite_codes')->fetchColumn() === '2.30', 'Deliver once at original price');
$input = ['username' => 'pilot', 'password' => 'ignored', 'confirm_password' => 'ignored', 'invite_code' => $codes[0]];
foreach (["used_by='prior'", 'used_at=UTC_TIMESTAMP()', 'recipient_user_id=7'] as $change) {
    $db->exec("UPDATE invite_codes SET $change");
    verify_step(!local_checkout_available_codes($db, $digest) && !registerUser($input)['success'], 'Prior use must block delivery and registration');
    verify_step(!$db->inTransaction() && local_checkout_buyer_orders($db, $digest)[$order]['invite_status'] === 'inconsistent', 'Prior use readback');
    $db->exec('UPDATE invite_codes SET used_by=NULL, recipient_user_id=NULL, used_at=NULL');
}
verify_step(registerUser($input)['success'], 'First use');
verify_step((int)$db->query('SELECT COUNT(*) FROM invite_codes i JOIN users u ON u.user_id = i.recipient_user_id')->fetchColumn() === 1,
    'Registration stores the site member number');
$stored = $db->query('SELECT password FROM users')->fetchColumn();
verify_step(password_verify($input['password'], $stored) && !password_needs_rehash($stored, PASSWORD_ARGON2ID), 'Registration hash');
$input['username'] = 'other';
verify_step(!registerUser($input)['success'] && (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 1, 'Single registration');
verify_step(!local_checkout_available_codes($db, $digest), 'Used code should disappear');
echo 'PASS MySQL ', $db->getAttribute(PDO::ATTR_SERVER_VERSION), ' ', count($all), " migrations, price, stop sales, late payment, replay, inconsistent codes, registration\n";
