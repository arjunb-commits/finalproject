<?php
declare(strict_types=1);
// GET /api/me.php -> 200 {user_id, username, display_name, current_difficulty, completed_runs}; 401 if logged out
require __DIR__ . '/lib/bootstrap.php';
endpoint('me');
require_method('GET');
$uid = require_auth();
$q = db()->prepare('SELECT u.id, u.username, p.display_name, p.current_difficulty, p.completed_runs
                    FROM users u JOIN user_profiles p ON p.user_id = u.id WHERE u.id = ?');
$q->execute([$uid]);
$r = $q->fetch();
if (!$r) fail(401, 'unauthenticated', 'Log in first.');
ok(['user_id' => (int)$r['id'], 'username' => $r['username'], 'display_name' => $r['display_name'],
    'current_difficulty' => (int)$r['current_difficulty'], 'completed_runs' => (int)$r['completed_runs']]);
