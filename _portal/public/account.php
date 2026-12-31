<?php
declare(strict_types=1);

const COACH = 'jenny@simplybayan.com';
const HOME = 'https://bayan.trokic.tech';
const PLANS = [
    1 => ['Heart & Mind Session', 95],
    3 => ['The Clarity Journey', 255],
    6 => ['Rooted in Yourself', 480],
];

function database(): PDO
{
    umask(0077);
    $dir = dirname(__DIR__) . '/private';
    if (!is_dir($dir) && !mkdir($dir, 0700) && !is_dir($dir)) {
        throw new RuntimeException('Private storage unavailable');
    }
    $db = new PDO('sqlite:' . $dir . '/sessions.sqlite', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $db->exec('PRAGMA busy_timeout = 5000; PRAGMA foreign_keys = ON; PRAGMA journal_mode = WAL');
    $db->exec("CREATE TABLE IF NOT EXISTS users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        role TEXT NOT NULL CHECK (role IN ('client','coach')),
        email TEXT NOT NULL COLLATE NOCASE UNIQUE,
        name TEXT NOT NULL,
        last_name TEXT NOT NULL DEFAULT '',
        age INTEGER,
        password TEXT NOT NULL,
        recovery TEXT NOT NULL,
        version INTEGER NOT NULL DEFAULT 1,
        created_at INTEGER NOT NULL
    );
    CREATE TABLE IF NOT EXISTS attempts (
        bucket TEXT PRIMARY KEY, failures INTEGER NOT NULL, expires INTEGER NOT NULL
    )");
    ledgerInit($db);
    /* Existing preview records have no surname. Leave the original names intact. */
    $columns = [
        'users' => ['last_name' => "TEXT NOT NULL DEFAULT ''"],
        'discovery_calls' => ['last_name' => "TEXT NOT NULL DEFAULT ''", 'age' => 'INTEGER'],
    ];
    foreach ($columns as $table => $fields) {
        $present = $db->query("SELECT name FROM pragma_table_info('$table')")->fetchAll(PDO::FETCH_COLUMN);
        if (array_diff(array_keys($fields), $present)) {
            ledgerWrite($db, function () use ($db, $table, $fields) {
                foreach ($fields as $field => $type) {
                    if (!$db->query("SELECT 1 FROM pragma_table_info('$table') WHERE name='$field'")->fetchColumn()) {
                        $db->exec("ALTER TABLE $table ADD COLUMN $field $type");
                    }
                }
            });
        }
    }
    return $db;
}

function startSession(PDO $db): ?array
{
    $local = PHP_SAPI === 'cli-server';
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', '1800');
    session_name($local ? 'bayan' : '__Host-bayan');
    session_set_cookie_params(['path' => '/', 'secure' => !$local, 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
    $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    if (!isset($_SESSION['uid'])) {
        return null;
    }
    $query = $db->prepare('SELECT id,name,last_name,email,age,role FROM users WHERE id=? AND version=?');
    $query->execute([$_SESSION['uid'], $_SESSION['version']]);
    $user = $query->fetch();
    if (!$user || time() - $_SESSION['seen'] > 1800 || time() - $_SESSION['since'] > 28800) {
        newSession();
        return null;
    }
    $_SESSION['seen'] = time();
    return $user;
}

function newSession(?array $user = null): void
{
    session_regenerate_id(true);
    $_SESSION = ['csrf' => bin2hex(random_bytes(32))];
    if ($user) {
        $_SESSION += ['uid' => $user['id'], 'version' => $user['version'], 'seen' => time(), 'since' => time()];
    }
}

function field(string $key): string
{
    return is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
}

function passwordHash(string $password): string
{
    if (strlen($password) < 12 || strlen($password) > 72 || str_contains($password, "\0")) {
        throw new DomainException('Use a password of 12 to 72 bytes.');
    }
    return password_hash($password, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT);
}

function clientDetails(string $first, string $last, string $years): array
{
    $first = trim($first);
    $last = trim($last);
    foreach (['first' => $first, 'last' => $last] as $label => $value) {
        if ($value === '' || strlen($value) > 120 || preg_match('/[\x00-\x1f]/', $value)) {
            throw new DomainException("Please enter your $label name.");
        }
    }
    $age = filter_var($years, FILTER_VALIDATE_INT);
    if ($age < 18 || $age > 120) {
        throw new DomainException('Please enter your age in years. The preview is for adults.');
    }
    return [$first, $last, $age];
}

function authenticateAccount(PDO $db, string $action, ?array $guest = null): array
{
    $coach = $action === 'activate';
    $email = $coach ? COACH : ($guest['email'] ?? strtolower(trim(field('email'))));
    if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new DomainException('Please enter a valid email address.');
    }
    /* Limit repeated attempts by address and by source, including account creation. */
    $db->exec('DELETE FROM attempts WHERE expires <= ' . time());
    $attempt = $db->prepare('INSERT INTO attempts VALUES (?,1,?)
        ON CONFLICT(bucket) DO UPDATE SET failures=failures+1 RETURNING failures');
    $key = hash('sha256', $email);
    foreach ([hash('sha256', 'ip:' . $_SERVER['REMOTE_ADDR']) => 45, $key => 10] as $bucket => $limit) {
        $attempt->execute([$bucket, time() + 900]);
        $count = $attempt->fetchColumn();
        $attempt->closeCursor();
        if ($count > $limit) {
            throw new DomainException('Please wait 15 minutes before trying again.');
        }
    }

    $find = $db->prepare('SELECT id,version,role,password,recovery FROM users WHERE email=?');
    $find->execute([$email]);
    $user = $find->fetch();
    $find->closeCursor();
    $password = field('password');
    $code = trim(field('code'));
    $recovery = bin2hex(random_bytes(16));
    if ($action === 'login') {
        if (!$user || strlen($password) > 72 || str_contains($password, "\0") || !password_verify($password, $user['password'])) {
            throw new DomainException('Check your email and password and try again.');
        }
    } elseif ($action === 'recover') {
        if (!$user || !hash_equals($user['recovery'], hash('sha256', $code))) {
            throw new DomainException('Check your email and recovery code.');
        }
        $reset = $db->prepare('UPDATE users SET password=?, recovery=?, version=version+1 WHERE id=? AND version=?');
        $reset->execute([passwordHash($password), hash('sha256', $recovery), $user['id'], $user['version']]);
        if (!$reset->rowCount()) {
            throw new DomainException('This code has been used.');
        }
        $user['version']++;
    } else {
        if ($coach) {
            $hash = is_file(__DIR__ . '/bootstrap.php') ? require __DIR__ . '/bootstrap.php' : '';
            if ($user || !$hash || !hash_equals($hash, hash('sha256', $code))) {
                throw new DomainException('This setup code is invalid or has already been used.');
            }
        }
        [$name, $last, $age] = $coach ? ['Jenny', '', null] : clientDetails(
            $guest['name'] ?? field('name'), $guest['last_name'] ?? field('last_name'), (string)($guest['age'] ?? field('age')));
        $insert = $db->prepare('INSERT INTO users (role,email,name,last_name,age,password,recovery,created_at)
            VALUES (?,?,?,?,?,?,?,?) ON CONFLICT(email) DO NOTHING');
        if ((!$coach && $email === COACH) || $user ||
            !$insert->execute([$coach ? 'coach' : 'client', $email, $name, $last, $age, passwordHash($password), hash('sha256', $recovery), time()]) ||
            !$insert->rowCount()) {
            throw new DomainException('This address cannot be registered. Try signing in.');
        }
        $user = ['id' => (int)$db->lastInsertId(), 'version' => 1, 'role' => $coach ? 'coach' : 'client'];
    }
    $db->prepare('DELETE FROM attempts WHERE bucket=?')->execute([$key]);
    return [$user, $action === 'login' ? '' : $recovery];
}

/* Only the confirmation for this specific call can link it to an account. */
function linkDiscovery(PDO $db, string $invite, string $action): array
{
    ledgerWrite($db, function () use ($db, $invite, $action, &$result, &$failure) {
        $guest = discoveryInvite($db, $invite);
        try {
            $result = authenticateAccount($db, $action, $guest);
        } catch (DomainException $error) {
            /* Keep the attempt counters and leave the invitation usable for a retry. */
            $failure = $error;
            return;
        }
        if ($result[0]['role'] !== 'client') {
            throw new DomainException('Please use a client account.');
        }
        ledgerQuery($db, 'UPDATE discovery_links SET client_id=?, digest=NULL WHERE call_id=?',
            [$result[0]['id'], $guest['id']]);
    });
    if ($failure) throw $failure;
    return $result;
}

function account(PDO $db, string $action): void
{
    [$user, $recovery] = authenticateAccount($db, $action);
    newSession($user);
    if ($action !== 'login') {
        $_SESSION['recovery'] = $recovery;
    }
    if ($user['role'] === 'client' && in_array($action, ['register', 'login'], true) && isset(PLANS[(int)field('plan')])) {
        startCheckout($db, $user['id'], (int)field('plan'));
    }
}
