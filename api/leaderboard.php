<?php
declare(strict_types=1);
// GET /api/leaderboard.php?board_size=4&difficulty=2&assisted=0[&limit=10]
// Boards sizes, difficulties and assisted/unassisted are never mixed: all three filters are required.
// Order: elapsed_ms ASC, moves ASC, session id ASC (earliest completion wins exact ties).
require __DIR__ . '/lib/bootstrap.php';
require_once __DIR__ . '/lib/game.php';
endpoint('leaderboard');
require_method('GET');
$size = v_query_int('board_size', 3, 10);
if (!in_array($size, BOARD_SIZES, true)) fail(422, 'validation_failed', 'board_size must be one of: ' . implode(', ', BOARD_SIZES) . '.', ['field' => 'board_size']);
$diff = v_query_int('difficulty', DIFF_MIN, DIFF_MAX);
$assisted = v_query_int('assisted', 0, 1);
$limit = v_query_int('limit', 1, 50, 10);

$pdo = db();
$where = "s.status = 'completed' AND s.board_size = ? AND s.difficulty = ? AND s.assisted = ?";
$c = $pdo->prepare("SELECT COUNT(*) FROM game_sessions s WHERE $where");
$c->execute([$size, $diff, $assisted]);
$total = (int)$c->fetchColumn();

$q = $pdo->prepare("SELECT s.id, p.display_name, s.elapsed_ms, s.moves, s.ended_at
                    FROM game_sessions s JOIN user_profiles p ON p.user_id = s.user_id
                    WHERE $where ORDER BY s.elapsed_ms ASC, s.moves ASC, s.id ASC LIMIT ?");
$q->bindValue(1, $size, PDO::PARAM_INT);
$q->bindValue(2, $diff, PDO::PARAM_INT);
$q->bindValue(3, $assisted, PDO::PARAM_INT);
$q->bindValue(4, $limit, PDO::PARAM_INT);
$q->execute();
$rank = 0; $rows = [];
foreach ($q->fetchAll() as $r) {
    $rows[] = ['rank' => ++$rank, 'player' => $r['display_name'], 'elapsed_ms' => (int)$r['elapsed_ms'],
               'moves' => (int)$r['moves'], 'completed_at' => $r['ended_at']];
}
ok(['filters' => ['board_size' => $size, 'difficulty' => $diff, 'assisted' => (bool)$assisted],
    'units' => ['elapsed' => 'ms'], 'sample_size' => $total, 'entries' => $rows]);
