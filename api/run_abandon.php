<?php
declare(strict_types=1);
// POST /api/run_abandon.php {"run_token"} -> 200. Marks an in-progress run abandoned.
// Deliberately writes NOTHING to skill_history or user_profiles: abandoned runs add no adaptation input.
require __DIR__ . '/lib/bootstrap.php';
endpoint('run_abandon');
require_method('POST');
$uid = require_auth();
$in = read_json();
$token = v_token($in['run_token'] ?? null);

$out = tx(function (PDO $pdo) use ($uid, $token) {
    $u = $pdo->prepare("UPDATE game_sessions SET status = 'abandoned', ended_at = NOW()
                        WHERE user_id = ? AND run_token = ? AND status = 'in_progress'");
    $u->execute([$uid, $token]);
    if ($u->rowCount() === 0) {
        $c = $pdo->prepare('SELECT status FROM game_sessions WHERE user_id = ? AND run_token = ?');
        $c->execute([$uid, $token]);
        $st = $c->fetchColumn();
        if ($st === false) fail(404, 'run_not_found', 'No such run for this player.');
        fail(409, 'run_not_active', "This run is already $st.");
    }
    $pdo->prepare("INSERT INTO analytics_events (user_id, event_type) VALUES (?, 'run_abandon')")->execute([$uid]);
    return ['status' => 'abandoned'];
});
ok($out);
