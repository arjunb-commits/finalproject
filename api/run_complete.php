<?php
declare(strict_types=1);
// POST /api/run_complete.php  {"run_token":"<32 hex>","move_log":[cell,...],"elapsed_ms":int}
// COMPLETION BOUNDARY: this is the only code path that writes skill_history or changes
// user_profiles.current_difficulty. Timers, screen events and abandoned runs never reach it.
// The server replays move_log against the stored board; it does not trust a "solved" flag.
// Hints/previews used are the SERVER's own counts (use_powerup.php), never client-reported.
// All reward effects (theme, gifts, power-ups, story unlock) happen in the SAME transaction.
require __DIR__ . '/lib/bootstrap.php';
endpoint('run_complete');
require_method('POST');
$uid = require_auth();
$in  = read_json();

$token   = v_token($in['run_token'] ?? null);
$log     = v_move_log($in['move_log'] ?? null, 1);
$elapsed = v_int($in['elapsed_ms'] ?? null, 'elapsed_ms', 1, 86400000);

$out = tx(function (PDO $pdo) use ($uid, $token, $log, $elapsed) {
    $p = $pdo->prepare('SELECT current_difficulty FROM user_profiles WHERE user_id = ? FOR UPDATE');
    $p->execute([$uid]);
    $current = $p->fetchColumn();
    if ($current === false) fail(404, 'profile_not_found', 'Profile missing.');
    $current = (int)$current;

    $q = $pdo->prepare('SELECT s.id, s.status, s.board_size, s.difficulty, s.visual_mode, s.hints_used, s.previews_used, s.story_segment_id,
                               TIMESTAMPDIFF(SECOND, s.started_at, NOW()) AS server_s,
                               pz.initial_state, pz.solution_length
                        FROM game_sessions s JOIN puzzles pz ON pz.id = s.puzzle_id
                        WHERE s.user_id = ? AND s.run_token = ? FOR UPDATE');
    $q->execute([$uid, $token]);
    $s = $q->fetch();
    if (!$s) fail(404, 'run_not_found', 'No such run for this player.');
    if ($s['status'] === 'completed') fail(409, 'duplicate_completion', 'This run was already completed; no second record was created.', ['session_id' => (int)$s['id']]);
    if ($s['status'] === 'abandoned') fail(409, 'run_abandoned', 'This run was abandoned and cannot be completed.');

    $n = (int)$s['board_size'];
    $d = $pdo->prepare('SELECT * FROM difficulty_levels WHERE level = ?');
    $d->execute([(int)$s['difficulty']]);
    $diff = $d->fetch();

    $moves = count($log);
    if ($elapsed > ((int)$s['server_s'] + 2) * 1000 || $elapsed < 30 * $moves) {
        fail(422, 'elapsed_implausible', 'elapsed_ms is inconsistent with the server clock or the move count.');
    }

    [$end, $bad] = replay_moves(json_decode($s['initial_state'], true), $n, $log);
    if ($bad !== null) fail(422, 'illegal_move_in_log', 'move_log contains an illegal move.', ['index' => $bad]);
    if (!is_solved($end, $n)) fail(422, 'not_solved', 'move_log does not solve the board; no completion recorded.');

    $hints = (int)$s['hints_used']; $previews = (int)$s['previews_used'];
    $assists = $hints + $previews;
    $score = performance_score($diff, $n, $elapsed, $moves, (int)$s['solution_length'], $assists);
    $sid = (int)$s['id'];

    $pdo->prepare("UPDATE game_sessions SET status = 'completed', ended_at = NOW(), moves = ?, elapsed_ms = ?, assisted = ? WHERE id = ?")
        ->execute([$moves, $elapsed, $assists > 0 ? 1 : 0, $sid]);

    // ---- adaptation: window = this run + previous completed runs (skill_history holds only completed runs)
    $prev = $pdo->prepare('SELECT performance, prior_difficulty FROM skill_history WHERE user_id = ? ORDER BY id DESC LIMIT ' . (ADAPT_WINDOW - 1));
    $prev->execute([$uid]);
    $window = array_merge([['performance' => $score['performance'], 'prior_difficulty' => $current]], $prev->fetchAll());
    $next = next_difficulty($current, $window);

    $pdo->prepare('INSERT INTO skill_history (user_id, session_id, prior_difficulty, performance, new_difficulty) VALUES (?, ?, ?, ?, ?)')
        ->execute([$uid, $sid, $current, $score['performance'], $next['level']]);
    $pdo->prepare('UPDATE user_profiles SET current_difficulty = ?, completed_runs = completed_runs + 1 WHERE user_id = ?')
        ->execute([$next['level'], $uid]);
    $pdo->prepare('UPDATE puzzle_popularity SET completions = completions + 1 WHERE board_size = ? AND visual_mode = ? AND difficulty = ?')
        ->execute([$n, $s['visual_mode'], (int)$s['difficulty']]);
    $pdo->prepare("INSERT INTO analytics_events (user_id, session_id, event_type, payload) VALUES (?, ?, 'run_complete', ?)")
        ->execute([$uid, $sid, json_encode(['moves' => $moves, 'elapsed_ms' => $elapsed, 'performance' => $score['performance']])]);

    $rBp = ratio_bp($elapsed, $score['par_ms']);

    // ---- G1 festive theme: rule + recorded configuration select the theme; the input is stored
    $rules = $pdo->query('SELECT id, theme_key, min_ratio, max_ratio FROM theme_rules ORDER BY min_ratio')->fetchAll();
    $rule = select_theme_rule($rules, $rBp);
    $theme = null;
    if ($rule) {
        $pdo->prepare('INSERT INTO user_theme_selection (user_id, session_id, rule_id, input_ratio) VALUES (?, ?, ?, ?)')
            ->execute([$uid, $sid, (int)$rule['id'], min($rBp, 999999) / 10000]);
        $theme = ['theme_key' => $rule['theme_key'], 'input_ratio' => $rBp / 10000];
    }

    // ---- G2 gifts: INSERT IGNORE + PRIMARY KEY(user_id, gift_id) => never a duplicate
    $gifts = $pdo->query('SELECT id, code, name, min_size, max_ratio, unassisted_only FROM gifts ORDER BY id')->fetchAll();
    $awarded = [];
    foreach (qualifying_gifts($gifts, $n, $rBp, $assists > 0) as $g) {
        $ins = $pdo->prepare('INSERT IGNORE INTO user_inventory (user_id, gift_id, session_id) VALUES (?, ?, ?)');
        $ins->execute([$uid, (int)$g['id'], $sid]);
        if ($ins->rowCount() === 1) $awarded[] = ['code' => $g['code'], 'name' => $g['name']];
    }

    // ---- G3 power-ups earned (ledger row is unique per run+type, so a replay cannot earn twice)
    $earned = powerups_earned($n, $assists > 0);
    foreach ($earned as $type => $amount) {
        $pdo->prepare("INSERT INTO powerup_ledger (user_id, powerup_type, delta, reason, session_id, earn_session_id) VALUES (?, ?, ?, 'earn_completion', ?, ?)")
            ->execute([$uid, $type, $amount, $sid, $sid]);
        $pdo->prepare('INSERT INTO powerup_balances (user_id, powerup_type, balance) VALUES (?, ?, ?)
                       ON DUPLICATE KEY UPDATE balance = balance + VALUES(balance)')
            ->execute([$uid, $type, $amount]);
    }

    // ---- G4 story: completing a story run unlocks the next segment
    $story = null;
    if ($s['story_segment_id'] !== null) {
        $cur = $pdo->prepare('SELECT seq, title FROM story_segments WHERE id = ?');
        $cur->execute([(int)$s['story_segment_id']]);
        $c = $cur->fetch();
        $nx = $pdo->prepare('SELECT id, seq, title FROM story_segments WHERE seq = ?');
        $nx->execute([(int)$c['seq'] + 1]);
        $nextSeg = $nx->fetch();
        $unlocked = null;
        if ($nextSeg) {
            $ins = $pdo->prepare('INSERT IGNORE INTO user_story_progress (user_id, segment_id, unlocked_by_session) VALUES (?, ?, ?)');
            $ins->execute([$uid, (int)$nextSeg['id'], $sid]);
            $unlocked = ['seq' => (int)$nextSeg['seq'], 'title' => $nextSeg['title'], 'newly_unlocked' => $ins->rowCount() === 1];
        }
        $story = ['segment_completed' => (int)$c['seq'], 'unlocked_next' => $unlocked, 'story_finished' => !$nextSeg];
    }

    return [
        'session_id' => $sid, 'moves' => $moves, 'elapsed_ms' => $elapsed,
        'performance' => $score['performance'], 'ratio' => $score['ratio'], 'par_ms' => $score['par_ms'],
        'assisted' => $assists > 0, 'hints_used' => $hints, 'previews_used' => $previews,
        'prior_difficulty' => $current, 'new_difficulty' => $next['level'],
        'adaptation' => ['reason' => $next['reason'], 'runs_in_window' => $next['runs'], 'window_size' => ADAPT_WINDOW, 'average' => $next['average']],
        'theme' => $theme, 'gifts_awarded' => $awarded, 'powerups_earned' => $earned, 'story' => $story,
    ];
});
ok($out, 201);
