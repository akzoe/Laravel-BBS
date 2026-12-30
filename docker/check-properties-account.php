<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;

function accountCheck(bool $pass, string $case): void
{
    if (!$pass) throw new RuntimeException("account: $case");
}

function env(string $key, mixed $default = ''): mixed
{
    return match ($key) {
        'SITE_URL' => 'https://forum.invalid/pilot',
        'AES_KEY' => str_repeat('a', 32),
        'PASSWORD_MIN_LENGTH' => 4,
        default => $default,
    };
}

function getDatabase(): PDO { return $GLOBALS['db']; }
function writeLog(...$args): void {}

$site = dirname(__DIR__) . '/zhongkao';
$scratch = dirname(__DIR__) . '/tmp/account-' . bin2hex(random_bytes(6));
mkdir("$scratch/includes", 0700, true);
touch("$scratch/includes/env_loader.php");
copy("$site/config.php", "$scratch/config.php");
try {
    require "$scratch/config.php";
    error_reporting(E_ALL);
    ini_set('error_log', 'php://stderr');
    session_start(['save_path' => $scratch, 'use_cookies' => false]);
    require "$site/includes/security_crypto.php";
    require "$site/includes/auth_session.php";
    require "$site/includes/user_registration.php";

    $token = generateCSRFToken();
    $_SESSION['csrf_token_time'] = $issued = time() - 60;
    accountCheck(generateCSRFToken() === $token && $_SESSION['csrf_token_time'] === $issued
        && verifyCSRFToken($token), 'active forms share their original token and expiry');
    foreach (['expired', 'missing'] as $state) {
        if ($state === 'expired') $_SESSION['csrf_token_time'] = time() - 3601;
        else unset($_SESSION['csrf_token_time']);
        $field = getCSRFTokenField();
        $fresh = $_SESSION['csrf_token'];
        accountCheck($fresh !== $token && str_contains($field, 'value="' . $fresh . '"')
            && !verifyCSRFToken($token) && verifyCSRFToken($fresh), "new form after $state timestamp");
        $token = $fresh;
    }
    $_SESSION['csrf_token_time'] = time() - 3601;
    accountCheck(!verifyCSRFToken($token) && verifyCSRFToken(generateCSRFToken()), 'expired submission and retry');

    $db = new class('sqlite::memory:') extends PDO {
        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            return parent::prepare(strtr($query, ['BINARY password' => 'password COLLATE BINARY', 'NOW()' => 'CURRENT_TIMESTAMP']), $options);
        }
    };
    $db->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT UNIQUE, status TEXT, password TEXT,
        avatar_url TEXT, last_login_at TEXT, login_attempts INTEGER, locked_until TEXT)");
    foreach (range(1, 22) as $length) {
        foreach (['Z', '7', '_', '-', '测'] as $char) {
            $name = str_repeat('x', $length - 1) . $char;
            $valid = $length >= 3 && $length <= 20 && in_array($char, ['Z', '7', '_'], true);
            accountCheck(isValidUsername($name) === $valid, "name $length $char");
            $result = registerUser(['username' => " $name ", 'password' => '短密码', 'invite_code' => 'trial']);
            $range = $valid ? '/密码.*6/' : '/用户名.*3\D+20/';
            accountCheck(!$result['success'] && preg_match($range, $result['error']) === 1, "guidance $length $char");
        }
    }
    foreach (['a', '字', '🌿'] as $unit) {
        foreach (range(0, 9) as $length) {
            accountCheck(isValidPassword(str_repeat($unit, $length)) === ($length >= 6), "length $unit $length");
        }
    }

    $insert = $db->prepare("INSERT INTO users (id, username, status, password) VALUES (1,'trial',?,?)");
    foreach (['abcdef', '中英 Mixed🌿', str_repeat('w', 80)] as $index => $plain) {
        $iv = str_repeat(chr($index), 16);
        $legacy = base64_encode($iv . openssl_encrypt($plain, 'aes-256-cbc', AES_KEY, 0, $iv));
        accountCheck(forumPasswordVerify($plain, $legacy), "legacy round trip $index");
        $statuses = $index === 2 ? ['pending', 'banned', 'active'] : ['pending', 'banned'];
        foreach ($statuses as $status) {
            $_SESSION = [];
            $db->exec('DELETE FROM users');
            $insert->execute([$status, $legacy]);
            $active = $status === 'active';
            $result = loginUser('trial', $plain);
            $stored = $db->query('SELECT password FROM users')->fetchColumn();
            accountCheck($result['success'] === $active && isset($_SESSION['user_id']) === $active, "status $status/$index");
            if ($active) {
                accountCheck(password_get_info($stored)['algoName'] === 'argon2id', "upgrade $index");
                accountCheck(loginUser('trial', $plain)['success'] && $db->query('SELECT password FROM users')->fetchColumn() === $stored, "repeat $index");
            } else {
                accountCheck($stored === $legacy, "inactive migration $status");
            }
        }
    }

    $_SERVER['REQUEST_METHOD'] = 'POST';
    $pdo = $db;
    $action = 'update_profile';
    $avatarChoices = ['默认' => null, '蓝' => 'blue'];
    foreach (['active', 'pending', 'banned'] as $status) {
        foreach ([null, 'blue', 'old'] as $old) {
            foreach (['默认', '蓝', 'unknown', []] as $index => $choice) {
                $db->prepare('UPDATE users SET status=?, avatar_url=?')->execute([$status, $old]);
                $current_user = ['id' => 1, 'avatar_url' => $old];
                $_POST = ['avatar' => $choice];
                $message = $error = '';
                require "$site/user/actions.php";
                $saved = $status === 'active' && $index < 2;
                $expected = $saved ? $avatarChoices[$choice] : $old;
                accountCheck(($message !== '') === $saved && ($error === '') === $saved && !$db->inTransaction()
                    && $db->query('SELECT avatar_url FROM users')->fetchColumn() === $expected
                    && $current_user['avatar_url'] === $expected, "avatar $status/$old/$index");
            }
        }
    }
} finally {
    if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
    unlink("$scratch/config.php");
    unlink("$scratch/includes/env_loader.php");
    rmdir("$scratch/includes");
    if (defined('SITE_LOG_DIR') && is_dir(SITE_LOG_DIR)) rmdir(SITE_LOG_DIR);
    if (is_dir("$scratch/logs")) rmdir("$scratch/logs");
    rmdir($scratch);
}
echo "PASS account validation, legacy migration, avatar readback\n";
