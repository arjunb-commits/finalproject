<?php
declare(strict_types=1);
// POST /api/register.php  {"username","password","display_name"?,"email"?}  -> 201 {user_id, username}
require __DIR__ . '/lib/bootstrap.php';
endpoint('register');
require_method('POST');
$in = read_json();

$username = v_str($in['username'] ?? null, 'username', 3, 32);
if (!preg_match('/^[A-Za-z0-9_]+$/', $username)) {
    fail(422, 'validation_failed', 'username may contain only letters, digits and underscore.', ['field' => 'username']);
}
$password = v_str($in['password'] ?? null, 'password', 8, 72, true);      // bcrypt limit is 72 bytes
$display  = isset($in['display_name']) ? trim(v_str($in['display_name'], 'display_name', 1, 40)) : $username;
if ($display === '') fail(422, 'validation_failed', 'display_name cannot be blank.', ['field' => 'display_name']);
$email = null;
if (array_key_exists('email', $in) && $in['email'] !== null) {
    $email = v_str($in['email'], 'email', 3, 254);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail(422, 'validation_failed', 'email is not valid.', ['field' => 'email']);
}

try {
    $uid = tx(function (PDO $pdo) use ($username, $password, $display, $email) {
        $pdo->prepare('INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)')
            ->execute([$username, $email, password_hash($password, PASSWORD_DEFAULT)]);
        $id = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO user_profiles (user_id, display_name) VALUES (?, ?)')->execute([$id, $display]);
        $pdo->prepare('INSERT INTO user_preferences (user_id) VALUES (?)')->execute([$id]);
        $pdo->prepare("INSERT INTO powerup_balances (user_id, powerup_type, balance) VALUES (?, 'magic_hint', 0), (?, 'preview', 0)")
            ->execute([$id, $id]);
        $pdo->prepare('INSERT INTO user_story_progress (user_id, segment_id) SELECT ?, id FROM story_segments WHERE seq = 1')
            ->execute([$id]);
        return $id;
    });
} catch (PDOException $e) {
    if ((int)($e->errorInfo[1] ?? 0) === 1062) fail(409, 'already_exists', 'That username or email is already registered.');
    throw $e;
}
login_user($uid);
ok(['user_id' => $uid, 'username' => $username], 201);
