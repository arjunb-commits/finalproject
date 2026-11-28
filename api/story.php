<?php
declare(strict_types=1);
// GET /api/story.php               -> list: every segment's title + unlocked/puzzle_done; current_segment (resume point)
// GET /api/story.php?segment=N     -> one segment WITH its text; 403 segment_locked if not unlocked yet
// Locked segments never reveal their text. Progress changes only via run_complete.php.
require __DIR__ . '/lib/bootstrap.php';
endpoint('story');
require_method('GET');
$uid = require_auth();
$pdo = db();
$q = $pdo->prepare('SELECT sg.id, sg.seq, sg.title, sg.body, sg.required_size,
                           (up.user_id IS NOT NULL) AS unlocked,
                           EXISTS (SELECT 1 FROM game_sessions s WHERE s.user_id = ? AND s.story_segment_id = sg.id AND s.status = \'completed\') AS puzzle_done
                    FROM story_segments sg
                    LEFT JOIN user_story_progress up ON up.segment_id = sg.id AND up.user_id = ?
                    ORDER BY sg.seq');
$q->execute([$uid, $uid]);
$rows = $q->fetchAll();

if (isset($_GET['segment'])) {
    $want = v_query_int('segment', 1, 99);
    foreach ($rows as $r) {
        if ((int)$r['seq'] !== $want) continue;
        if (!(int)$r['unlocked']) fail(403, 'segment_locked', 'That story segment is still locked.', ['segment' => $want]);
        ok(['seq' => $want, 'title' => $r['title'], 'body' => $r['body'], 'required_size' => (int)$r['required_size'], 'puzzle_done' => (bool)$r['puzzle_done']]);
    }
    fail(404, 'segment_not_found', 'No such story segment.');
}

$list = []; $current = null; $allDone = true;
foreach ($rows as $r) {
    $unlocked = (bool)(int)$r['unlocked']; $done = (bool)(int)$r['puzzle_done'];
    if (!$done) $allDone = false;
    if ($current === null && $unlocked && !$done) $current = ['seq' => (int)$r['seq'], 'required_size' => (int)$r['required_size']];
    $list[] = ['seq' => (int)$r['seq'], 'title' => $r['title'], 'unlocked' => $unlocked, 'puzzle_done' => $done, 'required_size' => (int)$r['required_size']];
}
ok(['segments' => $list, 'current_segment' => $current, 'story_finished' => $allDone]);
