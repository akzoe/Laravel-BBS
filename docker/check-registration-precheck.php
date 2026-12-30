<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

define('MVP_INIT', true);
define('PASSWORD_MIN_LENGTH', 8);

function registrationPrecheckExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class RegistrationPrecheckState
{
    public array $users = [];
    public array $invites = [];
    public int $sequence = 1000;
    public int $lastInsertId = 0;
    public int $hashCalls = 0;
    public string $lastHash = '';
    public bool $transaction = false;
}

final class RegistrationPrecheckStatement extends PDOStatement
{
    private array $rows = [];
    private int $affected = 0;
    private mixed $scalar = false;
    private array $params = [];

    public function __construct(private RegistrationPrecheckState $state, private string $sql)
    {
    }

    public function execute(?array $params = null): bool
    {
        $this->params = $params ?? [];
        $sql = preg_replace('/\s+/', ' ', trim($this->sql));
        registrationPrecheckExpect(is_string($sql), '无法规范化注册查询');
        $this->rows = [];
        $this->affected = 0;
        $this->scalar = false;

        if (str_contains($sql, 'AS username_exists') && str_contains($sql, 'AS invite_usable')) {
            [$username, $code] = $this->params;
            $invite = $this->state->invites[$code] ?? null;
            $usable = is_array($invite)
                && ($invite['status'] ?? null) === 'active'
                && ($invite['used_by'] ?? null) === null
                && ($invite['recipient_user_id'] ?? null) === null
                && ($invite['used_at'] ?? null) === null;
            $this->rows = [[isset($this->state->users[$username]) ? 1 : 0, $usable ? 1 : 0]];
        } elseif ($sql === 'SELECT id FROM users WHERE username = ?') {
            $username = $this->params[0];
            if (isset($this->state->users[$username])) {
                $this->rows = [['id' => $this->state->users[$username]['id']]];
            }
        } elseif (str_starts_with($sql, 'UPDATE invite_codes SET status = \'used\'')) {
            [$username, $recipient, $code] = $this->params;
            $invite = $this->state->invites[$code] ?? null;
            if (is_array($invite)
                && ($invite['status'] ?? null) === 'active'
                && ($invite['used_by'] ?? null) === null
                && ($invite['recipient_user_id'] ?? null) === null
                && ($invite['used_at'] ?? null) === null) {
                $this->state->invites[$code] = [
                    'status' => 'used',
                    'used_by' => $username,
                    'recipient_user_id' => $recipient,
                    'used_at' => 'claimed',
                ];
                $this->affected = 1;
            }
        } elseif ($sql === 'SELECT LAST_INSERT_ID()') {
            $this->scalar = $this->state->lastInsertId;
        } elseif (str_starts_with($sql, 'INSERT INTO users ')) {
            [$userId, $username, $hash] = $this->params;
            $id = count($this->state->users) + 2;
            $this->state->lastInsertId = $id;
            $this->state->users[$username] = [
                'id' => $id,
                'user_id' => (int)$userId,
                'username' => $username,
                'password' => $hash,
                'status' => 'active',
                'credit_score' => 100,
            ];
            $this->affected = 1;
        } else {
            throw new LogicException('Unexpected registration query: ' . $sql);
        }

        return true;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        if ($this->rows === []) {
            return false;
        }
        return $mode === PDO::FETCH_NUM ? array_values($this->rows[0]) : $this->rows[0];
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return $this->scalar;
    }

    public function rowCount(): int
    {
        return $this->affected;
    }
}

final class RegistrationPrecheckDatabase extends PDO
{
    public function __construct(private RegistrationPrecheckState $state)
    {
    }

    public function prepare(string $query, array $options = []): PDOStatement
    {
        return new RegistrationPrecheckStatement($this->state, $query);
    }

    public function exec(string $statement): int|false
    {
        $sql = preg_replace('/\s+/', ' ', trim($statement));
        if ($sql !== "UPDATE forum_sequences SET value = LAST_INSERT_ID(GREATEST(value, (SELECT COALESCE(MAX(user_id), 0) FROM users)) + 1) WHERE name = 'user_id'") {
            throw new LogicException('Unexpected registration exec: ' . $sql);
        }
        $max = 0;
        foreach ($this->state->users as $user) {
            $max = max($max, (int)$user['user_id']);
        }
        $this->state->sequence = max($this->state->sequence, $max) + 1;
        $this->state->lastInsertId = $this->state->sequence;
        return 1;
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement|false
    {
        $statement = $this->prepare($query);
        $statement->execute();
        return $statement;
    }

    public function beginTransaction(): bool
    {
        registrationPrecheckExpect(!$this->state->transaction, '嵌套注册事务');
        return $this->state->transaction = true;
    }

    public function commit(): bool
    {
        $this->state->transaction = false;
        return true;
    }

    public function rollBack(): bool
    {
        $this->state->transaction = false;
        return true;
    }

    public function inTransaction(): bool
    {
        return $this->state->transaction;
    }

    public function lastInsertId(?string $name = null): string|false
    {
        return (string)$this->state->lastInsertId;
    }
}

function isValidUsername($username): bool
{
    return is_string($username) && preg_match('/\A[a-zA-Z0-9_]{3,20}\z/D', $username) === 1;
}

function isValidPassword($password): bool
{
    return is_string($password) && mb_strlen($password, 'UTF-8') >= PASSWORD_MIN_LENGTH;
}

function forumPasswordHash(string $password): string
{
    $state = $GLOBALS['registrationState'];
    $state->hashCalls++;
    $state->lastHash = '$synthetic-argon2-' . $state->hashCalls;
    return $state->lastHash;
}

function getDatabase(): PDO
{
    return $GLOBALS['registrationDatabase'];
}

function writeLog($message, $level = 'info', $context = []): void
{
    if ($level === 'error') {
        throw new RuntimeException((string)$message);
    }
}

$state = $GLOBALS['registrationState'] = new RegistrationPrecheckState();
$state->users['existing_user'] = ['id' => 1, 'user_id' => 1000];
$state->invites = [
    'USED_CODE' => ['status' => 'used', 'used_by' => 'prior', 'used_at' => '2026-01-01 00:00:00'],
    'RECIPIENT_CODE' => ['status' => 'active', 'recipient_user_id' => 7],
    'PARTIAL_CODE' => ['status' => 'active', 'used_by' => 'prior', 'used_at' => null],
    'SPARE_CODE' => ['status' => 'active', 'used_by' => null, 'used_at' => null],
    'GOOD_CODE' => ['status' => 'active', 'used_by' => null, 'used_at' => null],
];
$GLOBALS['registrationDatabase'] = new RegistrationPrecheckDatabase($state);

require __DIR__ . '/../zhongkao/includes/user_registration.php';

$form = [
    'username' => 'new_member',
    'password' => 'CorrectHorseBatteryStaple9!',
    'confirm_password' => 'CorrectHorseBatteryStaple9!',
    'invite_code' => 'USED_CODE',
];
$invalidResult = registerUser($form);
registrationPrecheckExpect(!$invalidResult['success']
    && str_contains($invalidResult['error'], '邀请码无效或已被使用')
    && $state->hashCalls === 0, '已使用邀请码必须在计算 Argon2 前拒绝');

$form['invite_code'] = 'UNKNOWN_CODE';
$unknownResult = registerUser($form);
registrationPrecheckExpect(!$unknownResult['success']
    && str_contains($unknownResult['error'], '邀请码无效或已被使用')
    && $state->hashCalls === 0, '不存在的邀请码必须在计算 Argon2 前拒绝');

$form['invite_code'] = 'RECIPIENT_CODE';
registrationPrecheckExpect(!registerUser($form)['success'] && $state->hashCalls === 0, '已有领用账号的码不可注册');
$form['invite_code'] = 'PARTIAL_CODE';
$partialResult = registerUser($form);
registrationPrecheckExpect(!$partialResult['success']
    && str_contains($partialResult['error'], '邀请码无效或已被使用')
    && $state->hashCalls === 0, '状态不一致的邀请码必须在计算 Argon2 前拒绝');

$form['username'] = 'existing_user';
$form['invite_code'] = 'USED_CODE';
$duplicateInvalid = registerUser($form);
registrationPrecheckExpect(!$duplicateInvalid['success']
    && $duplicateInvalid['error'] === '用户名已存在'
    && $state->hashCalls === 0, '重复用户名必须先于无效邀请码报错');

$form['invite_code'] = 'SPARE_CODE';
$duplicateValid = registerUser($form);
registrationPrecheckExpect(!$duplicateValid['success']
    && $duplicateValid['error'] === '用户名已存在'
    && $state->hashCalls === 0
    && $state->invites['SPARE_CODE']['used_by'] === null
    && $state->invites['SPARE_CODE']['status'] === 'active', '重复用户名不得消耗有效邀请码');

$form = [
    'username' => 'new_member',
    'password' => 'CorrectHorseBatteryStaple9!',
    'confirm_password' => 'CorrectHorseBatteryStaple9!',
    'invite_code' => 'GOOD_CODE',
];
$validResult = registerUser($form);
$created = $state->users['new_member'] ?? null;
registrationPrecheckExpect($validResult['success'] === true
    && $state->hashCalls === 1
    && is_array($created)
    && $created['user_id'] === 1001
    && $created['password'] === $state->lastHash
    && $state->invites['GOOD_CODE']['status'] === 'used'
    && $state->invites['GOOD_CODE']['used_by'] === 'new_member'
    && $state->invites['GOOD_CODE']['recipient_user_id'] === $created['user_id']
    && !$state->transaction, '有效邀请码仍须完成注册');

$form['username'] = 'another_member';
$replayResult = registerUser($form);
registrationPrecheckExpect(!$replayResult['success']
    && str_contains($replayResult['error'], '邀请码无效或已被使用')
    && $state->hashCalls === 1
    && !isset($state->users['another_member']), '同一邀请码不得重复注册');

echo "PASS registration precheck skips Argon2 for unavailable invites and preserves valid signup\n";
