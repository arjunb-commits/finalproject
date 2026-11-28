<?php
declare(strict_types=1);
// POST /api/run_start.php {"board_size":3|4|6|8|10,"visual_mode":"snowy_village"|...,"story_segment"?:int}
//  -> 201 {run_token, board_size, visual_mode, difficulty{...}, initial_state, par_ms, story_segment?}
// The SERVER picks difficulty (from the player's profile) and generates the board.
// Any run still in progress is marked abandoned in the same transaction.
// Story mode: story_segment=N plays segment N's puzzle (board size is fixed by the segment).
// A locked segment is refused with 403 and the whole transaction rolls back (nothing changes).
require __DIR__ . '/lib/bootstrap.php';
endpoint('run_start');
require_method('POST');
$uid  = require_auth();
$in   = read_json();
$mode = v_enum($in['visual_mode'] ?? null, 'visual_mode', VISUAL_MODES);
$storySeq = (array_key_exists('story_segment', $in) && $in['story_segment'] !== null) ? v_int($in['story_segment'], 'story_segment', 1, 99) : null;
$reqSize = null;
if ($storySeq === null || array_key_exists('board_size', $in)) {
    $reqSize = v_int_in($in['board_size'] ?? null, 'board_size', BOARD_SIZES);
}

$out = tx(function (PDO $pdo) use ($uid, $mode, $storySeq, $reqSize) {
    // Lock order everywhere: profile first, then sessions.
    $p = $pdo->prepare('SELECT current_difficulty FROM user_profiles WHERE user_id = ? FOR UPDATE');
    $p->execute([$uid]);
    $level = $p->fetchColumn();
    if ($level === false) fail(404, 'profile_not_found', 'Profile missing.');
    $level = (int)$level;

    $segment = null; $size = $reqSize;
    if ($storySeq !== null) {
        $sg = $pdo->prepare('SELECT id, seq, title, required_size FROM story_segments WHERE seq = ?');
        $sg->execute([$storySeq]);
        $segment = $sg->fetch();
        if (!$segment) fail(404, 'segment_not_found', 'No such story segment.');
        $un = $pdo->prepare('SELECT 1 FROM user_story_progress WHERE user_id = ? AND segment_id = ?');
        $un->execute([$uid, (int)$segment['id']]);
        if (!$un->fetchColumn()) fail(403, 'segment_locked', 'That story segment is still locked. Finish the previous segment first.', ['segment' => $storySeq]);
        if ($size === null) $size = (int)$segment['required_size'];
        if ($size !== (int)$segment['required_size']) {
            fail(422, 'story_size_mismatch', 'This segment must be played on a ' . $segment['required_size'] . 'x' . $segment['required_size'] . ' board.', ['required_size' => (int)$segment['required_size']]);
        }
    }

    $d = $pdo->prepare('SELECT * FROM difficulty_levels WHERE level = ?');
    $d->execute([$level]);
    $diff = $d->fetch();

    $ab = $pdo->prepare("UPDATE game_sessions SET status = 'abandoned', ended_at = NOW() WHERE user_id = ? AND status = 'in_progress'");
    $ab->execute([$uid]);
    if ($ab->rowCount() > 0) {
        $pdo->prepare("INSERT INTO analytics_events (user_id, event_type, payload) VALUES (?, 'run_abandon_auto', ?)")
            ->execute([$uid, json_encode(['count' => $ab->rowCount()])]);
    }

    $seed = random_int(1, 2147483647);
    $g = generate_puzzle($size, $diff, $seed);
    $sol = solution_from_path($g['path'], $size);
    $pdo->prepare('INSERT INTO puzzles (board_size, visual_mode, difficulty, seed, initial_state, shuffle_path, solution_path, solution_length)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$size, $mode, $level, $seed, json_encode($g['initial']), json_encode($g['path']), json_encode($sol), count($sol)]);
    $puzzleId = (int)$pdo->lastInsertId();

    $token = bin2hex(random_bytes(16));
    $pdo->prepare('INSERT INTO game_sessions (user_id, puzzle_id, run_token, board_size, visual_mode, difficulty, story_segment_id) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$uid, $puzzleId, $token, $size, $mode, $level, $segment ? (int)$segment['id'] : null]);

    $pdo->prepare('INSERT INTO puzzle_popularity (board_size, visual_mode, difficulty, plays) VALUES (?, ?, ?, 1)
                   ON DUPLICATE KEY UPDATE plays = plays + 1')->execute([$size, $mode, $level]);
    $pdo->prepare("INSERT INTO analytics_events (user_id, event_type, payload) VALUES (?, 'run_start', ?)")
        ->execute([$uid, json_encode(['size' => $size, 'mode' => $mode, 'difficulty' => $level, 'story' => $storySeq])]);

    $res = [
        'run_token' => $token, 'board_size' => $size, 'visual_mode' => $mode,
        'difficulty' => [
            'level' => $level, 'label' => $diff['label'],
            'preview_allowance' => (int)$diff['preview_allowance'],
            'hint_allowance' => (int)$diff['hint_allowance'],
            'hint_seconds' => (int)$diff['hint_seconds'],
        ],
        'initial_state' => $g['initial'],
        'par_ms' => performance_score($diff, $size, 1, 1, 1, 0)['par_ms'],
    ];
    if ($segment) $res['story_segment'] = ['seq' => (int)$segment['seq'], 'title' => $segment['title']];
    return $res;
});
ok($out, 201);
