<?php
declare(strict_types=1);
// POST /api/login.php  {"username","password"}  -> 200 {user_id, username}
require __DIR__ . '/lib/bootstrap.php';
endpoint('login');
require_method('POST');
$in = read_json();
$username = v_str($in['username'] ?? null, 'username', 3, 32);
$password = v_str($in['password'] ?? null, 'password', 1, 72, true);

$pdo = db();
$f = $pdo->prepare("SELECT COUNT(*) FROM login_attempts WHERE username = ? AND succeeded = 0 AND attempted_at > (NOW() - INTERVAL 15 MINUTE)");
$f->execute([$username]);
if ((int)$f->fetchColumn() >= 5) fail(429, 'too_many_attempts', 'Too many failed attempts. Try again in 15 minutes.');

$u = $pdo->prepare('SELECT id, password_hash FROM users WHERE username = ?');
$u->execute([$username]);
$row = $u->fetch();
// Always run password_verify so unknown users and wrong passwords take similar time.
$hash = $row ? $row['password_hash'] : '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';
$good = password_verify($password, $hash) && $row;

$pdo->prepare('INSERT INTO login_attempts (username, succeeded) VALUES (?, ?)')->execute([$username, $good ? 1 : 0]);
if (!$good) fail(401, 'invalid_credentials', 'Incorrect username or password.');

$pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')->execute([$row['id']]);
if (password_needs_rehash($row['password_hash'], PASSWORD_DEFAULT)) {
    $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash($password, PASSWORD_DEFAULT), $row['id']]);
}
login_user((int)$row['id']);
ok(['user_id' => (int)$row['id'], 'username' => $username]);
