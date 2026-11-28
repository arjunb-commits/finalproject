<?php
declare(strict_types=1);
/**
 * End-to-end API test (HTTP -> PHP -> MySQL). Uses SYNTHETIC data only.
 *   php tests/e2e.php <base_url>   e.g. https://codd.cs.gsu.edu/~youruser/santa-puzzle
 *   Reads DB settings from api/config.local.php (or DB_* env vars) to read solution_path directly.
 *   Locally you can instead run: php -S 127.0.0.1:8080 -t .  and omit <base_url>.
 * Covers: architecture anchor (3 completed runs -> predicted promotion; abandoned 4th run adds no
 * adaptation input), rejected requests, G1 theme, G2 gifts, G3 power-ups, G4 story, DB-outage drill.
 */
$base = rtrim($argv[1] ?? 'http://127.0.0.1:8080', '/') . '/api/';
require __DIR__ . '/../api/lib/bootstrap.php';          // reuses cfg(): env vars or api/config.local.php
$pdo = new PDO('mysql:host=' . cfg('DB_HOST', 'localhost') . ';dbname=' . cfg('DB_NAME', '') . ';charset=utf8mb4',
    cfg('DB_USER', ''), cfg('DB_PASS', ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$jar = tempnam(sys_get_temp_dir(), 'jar');
$pass = 0; $failed = 0;

function call(string $method, string $path, $body = null, ?string $jar = null, string $ct = 'application/json'): array {
    global $base;
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => ['Content-Type: ' . $ct], CURLOPT_TIMEOUT => 20]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, is_string($body) ? $body : json_encode($body));
    if ($jar) { curl_setopt($ch, CURLOPT_COOKIEJAR, $jar); curl_setopt($ch, CURLOPT_COOKIEFILE, $jar); }
    $raw = curl_exec($ch);
    $st = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$st, json_decode((string)$raw, true) ?? ['raw' => $raw]];
}
function check(string $name, bool $cond, string $detail = ''): void {
    global $pass, $failed;
    if ($cond) { $pass++; echo "PASS  $name\n"; } else { $failed++; echo "FAIL  $name  [$detail]\n"; }
}
function errcode(array $r): string { return $r['error']['code'] ?? '?'; }
function one(string $sql, array $args = []) { global $pdo; $q = $pdo->prepare($sql); $q->execute($args); return $q->fetchColumn(); }

/** Starts a run and returns [run data, solution path read straight from MySQL (test-only)]. */
function start_run(string $jar, int $size = 3, ?int $story = null): array {
    $body = ['visual_mode' => 'snowy_village'];
    if ($story === null) $body['board_size'] = $size; else $body['story_segment'] = $story;
    [$s, $r] = call('POST', 'run_start.php', $body, $jar);
    if ($s !== 201) throw new RuntimeException('run_start failed: ' . json_encode($r));
    return [$r['data'], json_decode(one('SELECT p.solution_path FROM game_sessions s JOIN puzzles p ON p.id = s.puzzle_id WHERE s.run_token = ?', [$r['data']['run_token']]), true)];
}
function complete(string $jar, string $token, array $log): array {
    return call('POST', 'run_complete.php', ['run_token' => $token, 'move_log' => $log, 'elapsed_ms' => 30 * count($log) + 10], $jar);
}
function hint(string $jar, string $token, array $log = []): array {
    return call('POST', 'use_powerup.php', ['run_token' => $token, 'type' => 'magic_hint', 'move_log' => $log], $jar);
}
function skill_rows(int $uid): int { return (int)one('SELECT COUNT(*) FROM skill_history WHERE user_id = ?', [$uid]); }
function profile_diff(int $uid): int { return (int)one('SELECT current_difficulty FROM user_profiles WHERE user_id = ?', [$uid]); }
function balance(int $uid, string $type): int { return (int)one('SELECT balance FROM powerup_balances WHERE user_id = ? AND powerup_type = ?', [$uid, $type]); }
function story_unlocked(int $uid): int { return (int)one('SELECT COUNT(*) FROM user_story_progress WHERE user_id = ?', [$uid]); }

$user = 'e2e_' . substr(bin2hex(random_bytes(4)), 0, 8);

/* ================= rejected input (D2, D3) ================= */
[$s, $r] = call('POST', 'register.php', '{bad json', null);
check('malformed JSON -> 400 malformed_json', $s === 400 && errcode($r) === 'malformed_json', "$s " . json_encode($r));
[$s, $r] = call('POST', 'register.php', 'a=b', null, 'application/x-www-form-urlencoded');
check('form-encoded POST -> 415', $s === 415, (string)$s);
[$s, $r] = call('GET', 'register.php');
check('wrong method -> 405', $s === 405, (string)$s);
[$s, $r] = call('POST', 'register.php', ['username' => $user, 'password' => 'short']);
check('short password -> 422 validation_failed', $s === 422 && errcode($r) === 'validation_failed', "$s " . json_encode($r));
[$s, $r] = call('POST', 'run_start.php', ['board_size' => 3, 'visual_mode' => 'gingerbread']);
check('run_start without login -> 401', $s === 401, (string)$s);

/* ================= register / me ================= */
[$s, $r] = call('POST', 'register.php', ['username' => $user, 'password' => 'correct horse', 'display_name' => 'E2E Elf'], $jar);
check('register -> 201', $s === 201 && ($r['ok'] ?? false), "$s " . json_encode($r));
$uid = (int)($r['data']['user_id'] ?? 0);
[$s, $r] = call('POST', 'register.php', ['username' => $user, 'password' => 'correct horse']);
check('duplicate username -> 409 already_exists', $s === 409 && errcode($r) === 'already_exists', "$s");
[$s, $r] = call('GET', 'me.php', null, $jar);
check('me returns difficulty 1', $s === 200 && ($r['data']['current_difficulty'] ?? 0) === 1, json_encode($r));
[$s, $r] = call('POST', 'login.php', ['username' => $user, 'password' => 'wrong password'], null);
check('wrong password -> 401 invalid_credentials', $s === 401 && errcode($r) === 'invalid_credentials', "$s");
[$s, $r] = call('POST', 'run_start.php', ['board_size' => 5, 'visual_mode' => 'gingerbread'], $jar);
check('invalid board_size 5 -> 422', $s === 422, (string)$s);
[$s, $r] = call('POST', 'run_start.php', ['board_size' => '3', 'visual_mode' => 'gingerbread'], $jar);
check('board_size as string is not coerced -> 422', $s === 422, (string)$s);

/* ================= ARCHITECTURE ANCHOR + G1/G2/G3 earn ================= */
$res = [];
for ($i = 1; $i <= 3; $i++) {
    [$run, $sol] = start_run($jar);
    [$s, $r] = complete($jar, $run['run_token'], $sol);
    check("completed run $i accepted (201)", $s === 201, "$s " . json_encode($r));
    $res[$i] = $r['data'] ?? [];
    if ($i < 3) check("run $i: difficulty unchanged (insufficient evidence)", ($res[$i]['new_difficulty'] ?? 0) === 1 && ($res[$i]['adaptation']['reason'] ?? '') === 'insufficient_runs', json_encode($res[$i]));
}
$last = $res[3]; $doneToken = $run['run_token']; $doneSol = $sol;
check('PREDICTION: avg perf >= 0.75 on 3 runs -> promoted to difficulty 2', ($last['new_difficulty'] ?? 0) === 2 && ($last['adaptation']['reason'] ?? '') === 'promote', json_encode($last));
check('skill_history has exactly 3 rows', skill_rows($uid) === 3);
check('profile difficulty read back from MySQL = 2', profile_diff($uid) === 2);

// G1 theme
check('G1: fast run selects aurora_gold from recorded rule + ratio', ($last['theme']['theme_key'] ?? '') === 'aurora_gold' && ($last['theme']['input_ratio'] ?? 9) < 0.75, json_encode($last['theme'] ?? null));
[$s, $pr] = call('GET', 'progress.php', null, $jar);
check('G1: theme and its input read back via progress.php', $s === 200 && ($pr['data']['latest_theme']['theme_key'] ?? '') === 'aurora_gold' && isset($pr['data']['latest_theme']['input_ratio']), json_encode($pr['data']['latest_theme'] ?? null));
// G2 gifts
$g1 = array_column($res[1]['gifts_awarded'] ?? [], 'code');
check('G2: first qualifying completion awards first_ornament', $g1 === ['first_ornament'], json_encode($g1));
check('G2: repeat completions award nothing new', ($res[2]['gifts_awarded'] ?? null) === [] && ($res[3]['gifts_awarded'] ?? null) === []);
check('G2: inventory holds exactly one first_ornament (no duplicate)', (int)one("SELECT COUNT(*) FROM user_inventory i JOIN gifts g ON g.id = i.gift_id WHERE i.user_id = ? AND g.code = 'first_ornament'", [$uid]) === 1);
check('G2: inventory read back via progress.php', in_array('first_ornament', array_column($pr['data']['inventory'] ?? [], 'code'), true));
// G3 earn
check('G3: 3 unassisted completions earned 3 magic hints (balance read from MySQL)', balance($uid, 'magic_hint') === 3, (string)balance($uid, 'magic_hint'));
check('G3: balance read back via progress.php', ($pr['data']['powerups']['balance']['magic_hint'] ?? -1) === 3);

[$s, $r] = complete($jar, $doneToken, $doneSol);
check('replayed completion -> 409 duplicate_completion', $s === 409 && errcode($r) === 'duplicate_completion', "$s");
check('duplicate created no second skill_history row', skill_rows($uid) === 3);
check('duplicate earned nothing (balance still 3, one ornament)', balance($uid, 'magic_hint') === 3 && (int)one('SELECT COUNT(*) FROM user_inventory WHERE user_id = ?', [$uid]) === 1);

[$run4, $sol4] = start_run($jar);
[$s, $r] = call('POST', 'run_abandon.php', ['run_token' => $run4['run_token']], $jar);
check('4th run abandoned -> 200', $s === 200, "$s " . json_encode($r));
check('ANCHOR: abandoned run added NO skill_history row', skill_rows($uid) === 3);
check('ANCHOR: abandoned run left difficulty at 2', profile_diff($uid) === 2);
[$s, $r] = complete($jar, $run4['run_token'], $sol4);
check('completing an abandoned run -> 409 run_abandoned', $s === 409 && errcode($r) === 'run_abandoned', "$s " . json_encode($r));
check('abandoned run earned nothing', balance($uid, 'magic_hint') === 3);

/* ================= server-side result eligibility ================= */
[$run5, $sol5] = start_run($jar);
$tok = $run5['run_token']; $init5 = $run5['initial_state'];
[$s, $r] = call('POST', 'run_complete.php', ['run_token' => $tok, 'move_log' => [0], 'elapsed_ms' => 100], $jar);
check('illegal/unsolving log rejected (422)', $s === 422 && in_array(errcode($r), ['illegal_move_in_log', 'not_solved'], true), "$s " . json_encode($r));
[$s, $r] = call('POST', 'run_complete.php', ['run_token' => $tok, 'move_log' => array_slice($sol5, 0, 1), 'elapsed_ms' => 100], $jar);
check('legal but unsolved log -> 422 not_solved', $s === 422 && errcode($r) === 'not_solved', "$s " . json_encode($r));
[$s, $r] = call('POST', 'run_complete.php', ['run_token' => $tok, 'move_log' => $sol5, 'elapsed_ms' => 5000000], $jar);
check('impossible elapsed_ms -> 422 elapsed_implausible', $s === 422 && errcode($r) === 'elapsed_implausible', "$s " . json_encode($r));
check('rejected completions wrote nothing', skill_rows($uid) === 3 && profile_diff($uid) === 2 && balance($uid, 'magic_hint') === 3);

/* ================= G3 power-ups: use, allowance, balance spend, exhaustion, reset ================= */
// run5 is at difficulty 2: free allowance = 3 hints, 2 previews; balance: 3 hints, 0 previews
for ($i = 1; $i <= 3; $i++) {
    [$s, $r] = hint($jar, $tok, []);
    $ok = $s === 200 && ($r['data']['source'] ?? '') === 'free';
    if ($i === 1) $ok = $ok && ($r['data']['effect']['target'] ?? -1) === $sol5[0] && ($r['data']['effect']['kind'] ?? '') === 'follow';
    check("G3: hint $i uses the free allowance" . ($i === 1 ? ' and points at the first solution move' : ''), $ok, "$s " . json_encode($r));
}
check('G3: free hints did not touch the balance', balance($uid, 'magic_hint') === 3);
[$s, $r] = hint($jar, $tok, []);
check('G3: 4th hint spends one earned hint (source=balance)', $s === 200 && ($r['data']['source'] ?? '') === 'balance' && ($r['data']['balance'] ?? -1) === 2, "$s " . json_encode($r));
check('G3: balance read back from MySQL = 2, ledger has the spend row', balance($uid, 'magic_hint') === 2 && (int)one("SELECT COUNT(*) FROM powerup_ledger WHERE user_id = ? AND reason = 'spend_use' AND delta = -1", [$uid]) === 1);

$wrong = null;
for ($t = 0; $t < count($init5); $t++) { $b = $init5; if ($t !== $sol5[0] && apply_blank_move($b, 3, $t)) { $wrong = $t; break; } }
[$s, $r] = hint($jar, $tok, [$wrong]);
check('G3: hint after a wrong move says "undo" and targets the old blank cell', $s === 200 && ($r['data']['effect']['kind'] ?? '') === 'undo' && ($r['data']['effect']['target'] ?? -1) === array_search(0, $init5, true), "$s " . json_encode($r));
check('G3: balance now 1', balance($uid, 'magic_hint') === 1);
[$s, $r] = hint($jar, $tok, [0, 0]);
check('G3: illegal move_log in a hint request -> 422 and nothing consumed', $s === 422 && balance($uid, 'magic_hint') === 1 && (int)one('SELECT hints_used FROM game_sessions WHERE run_token = ?', [$tok]) === 5, "$s " . json_encode($r));
[$s, $r] = call('POST', 'use_powerup.php', ['run_token' => $tok, 'type' => 'laser_beam'], $jar);
check('G3: unknown power-up type -> 422', $s === 422, (string)$s);

for ($i = 1; $i <= 2; $i++) {
    [$s, $r] = call('POST', 'use_powerup.php', ['run_token' => $tok, 'type' => 'preview'], $jar);
    check("G3: preview $i uses the free allowance", $s === 200 && ($r['data']['source'] ?? '') === 'free' && ($r['data']['effect']['show_seconds'] ?? 0) > 0, "$s " . json_encode($r));
}
[$s, $r] = call('POST', 'use_powerup.php', ['run_token' => $tok, 'type' => 'preview'], $jar);
check('G3: 3rd preview (no free left, balance 0) -> 409 powerup_exhausted', $s === 409 && errcode($r) === 'powerup_exhausted', "$s " . json_encode($r));
check('G3: exhaustion changed nothing (preview balance 0, previews_used 2)', balance($uid, 'preview') === 0 && (int)one('SELECT previews_used FROM game_sessions WHERE run_token = ?', [$tok]) === 2);

[$s, $r] = complete($jar, $tok, $sol5);
$c5 = $r['data'] ?? [];
check('assisted run completes (201), server counted hints=5 previews=2', $s === 201 && ($c5['hints_used'] ?? -1) === 5 && ($c5['previews_used'] ?? -1) === 2 && ($c5['assisted'] ?? false) === true, "$s " . json_encode($r));
check('assisted completion earns no hint and no 3x3 preview', ($c5['powerups_earned'] ?? null) === [] && balance($uid, 'magic_hint') === 1);
check('assisted flag stored in MySQL', (int)one('SELECT assisted FROM game_sessions WHERE run_token = ?', [$tok]) === 1);
[$s, $r] = hint($jar, $tok, []);
check('power-up on a completed run -> 409 run_not_active', $s === 409 && errcode($r) === 'run_not_active', "$s");

[$run6, $sol6] = start_run($jar);
[$s, $r] = hint($jar, $run6['run_token'], []);
check('G3 reset: new run -> free allowance is back (source=free)', $s === 200 && ($r['data']['source'] ?? '') === 'free' && ($r['data']['free_used'] ?? 0) === 1, "$s " . json_encode($r));
check('G3 reset: earned balance persisted across runs (still 1)', balance($uid, 'magic_hint') === 1);
call('POST', 'run_abandon.php', ['run_token' => $run6['run_token']], $jar);

/* ================= G4 story mode ================= */
[$s, $r] = call('GET', 'story.php', null, $jar);
$seg = $r['data']['segments'] ?? [];
check('G4: new player has only segment 1 unlocked, resume point = segment 1', $s === 200 && ($seg[0]['unlocked'] ?? false) === true && ($seg[1]['unlocked'] ?? true) === false && ($r['data']['current_segment']['seq'] ?? 0) === 1, json_encode($r['data'] ?? $r));
check('G4: locked segments do not leak their text', !isset($seg[1]['body']));
[$s, $r] = call('GET', 'story.php?segment=3', null, $jar);
check('G4: premature read of segment 3 -> 403 segment_locked', $s === 403 && errcode($r) === 'segment_locked', "$s");
$sessBefore = (int)one('SELECT COUNT(*) FROM game_sessions WHERE user_id = ?', [$uid]);
[$s, $r] = call('POST', 'run_start.php', ['visual_mode' => 'snowy_village', 'story_segment' => 3], $jar);
check('G4: premature story run (segment 3) -> 403 segment_locked', $s === 403 && errcode($r) === 'segment_locked', "$s " . json_encode($r));
check('G4: premature access left progress and sessions unchanged', story_unlocked($uid) === 1 && (int)one('SELECT COUNT(*) FROM game_sessions WHERE user_id = ?', [$uid]) === $sessBefore);
[$s, $r] = call('POST', 'run_start.php', ['visual_mode' => 'snowy_village', 'story_segment' => 1, 'board_size' => 4], $jar);
check('G4: wrong board size for the segment -> 422 story_size_mismatch', $s === 422 && errcode($r) === 'story_size_mismatch', "$s " . json_encode($r));

[$srun, $ssol] = start_run($jar, 3, 1);
check('G4: story run starts on the segment\'s required size', ($srun['board_size'] ?? 0) === 3 && ($srun['story_segment']['seq'] ?? 0) === 1);
[$s, $r] = complete($jar, $srun['run_token'], $ssol);
$st = $r['data']['story'] ?? [];
check('G4: completing the story puzzle unlocks segment 2', $s === 201 && ($st['segment_completed'] ?? 0) === 1 && ($st['unlocked_next']['seq'] ?? 0) === 2 && ($st['unlocked_next']['newly_unlocked'] ?? false) === true, "$s " . json_encode($r));
check('G4: unlock persisted in MySQL (2 segments unlocked)', story_unlocked($uid) === 2);
[$s, $r] = call('GET', 'story.php', null, $jar);
check('G4 resume: a fresh read says continue at segment 2 on a 4x4 board', ($r['data']['current_segment']['seq'] ?? 0) === 2 && ($r['data']['current_segment']['required_size'] ?? 0) === 4 && ($r['data']['segments'][0]['puzzle_done'] ?? false) === true, json_encode($r['data']['current_segment'] ?? $r));
[$s, $r] = call('GET', 'story.php?segment=2', null, $jar);
check('G4: segment 2 text is now readable', $s === 200 && !empty($r['data']['body']), "$s");
[$s, $r] = call('GET', 'story.php?segment=3', null, $jar);
check('G4: segment 3 is still locked', $s === 403, (string)$s);
[$s, $r] = complete($jar, $srun['run_token'], $ssol);
check('G4: replayed story completion -> 409 and no extra unlock', $s === 409 && story_unlocked($uid) === 2, "$s");

/* ================= leaderboard ================= */
[$s, $r] = call('GET', 'leaderboard.php?board_size=3');
check('leaderboard missing filters -> 422', $s === 422, (string)$s);
[$s, $r] = call('GET', 'leaderboard.php?board_size=3&difficulty=1&assisted=0');
check('leaderboard returns the 3 diff-1 runs, ranked', $s === 200 && ($r['data']['sample_size'] ?? 0) >= 3 && ($r['data']['entries'][0]['rank'] ?? 0) === 1, json_encode($r));
[$s, $r] = call('GET', 'leaderboard.php?board_size=3&difficulty=2&assisted=1');
check('assisted runs rank in their own board (difficulty 2, assisted)', $s === 200 && ($r['data']['sample_size'] ?? 0) >= 1 && ($r['data']['filters']['assisted'] ?? false) === true, json_encode($r));

/* ================= analytics (honest labels) ================= */
[$s, $pr] = call('GET', 'progress.php', null, $jar);
$grp = $pr['data']['analytics']['groups'] ?? [];
check('analytics: groups carry sample size and are split by size/difficulty/assisted', $s === 200 && count($grp) >= 2 && isset($grp[0]['runs'], $grp[0]['assisted'], $grp[0]['difficulty']) && ($pr['data']['analytics']['units']['elapsed'] ?? '') === 'ms', json_encode($grp));
check('analytics: abandoned runs are counted separately, never in the groups', ($pr['data']['analytics']['run_status_counts']['abandoned'] ?? 0) >= 2);

/* ================= saved preferences (read back from MySQL) ================= */
[$s, $r] = call('GET', 'preferences.php');
check('preferences without login -> 401', $s === 401, (string)$s);
[$s, $r] = call('GET', 'preferences.php', null, $jar);
check('preferences default row -> auto / snowy_village / 4 / audio off', $s === 200 && ($r['data']['theme_mode'] ?? '') === 'auto' && ($r['data']['preferred_size'] ?? 0) === 4 && ($r['data']['audio_enabled'] ?? true) === false, json_encode($r));
[$s, $r] = call('POST', 'preferences.php', ['theme_mode' => 'day', 'visual_mode' => 'northern_lights', 'preferred_size' => 6, 'audio_enabled' => true], $jar);
check('preferences save -> 200 and echoes stored values', $s === 200 && ($r['data']['theme_mode'] ?? '') === 'day' && ($r['data']['preferred_size'] ?? 0) === 6 && ($r['data']['audio_enabled'] ?? false) === true, json_encode($r));
check('preferences really stored in user_preferences', one('SELECT CONCAT(theme_mode, visual_mode, preferred_size, audio_enabled) FROM user_preferences WHERE user_id = ?', [$uid]) === 'daynorthern_lights61');
[$s, $r] = call('POST', 'preferences.php', ['preferred_size' => 5], $jar);
check('preferences: invalid size -> 422 and nothing changed', $s === 422 && (int)one('SELECT preferred_size FROM user_preferences WHERE user_id = ?', [$uid]) === 6, "$s");
[$s, $r] = call('POST', 'preferences.php', ['theme_mode' => 'purple'], $jar);
check('preferences: invalid theme_mode -> 422', $s === 422 && errcode($r) === 'validation_failed', "$s");
[$s, $r] = call('POST', 'preferences.php', ['audio_enabled' => 1], $jar);
check('preferences: audio_enabled must be a real boolean -> 422', $s === 422, "$s");
[$s, $r] = call('POST', 'preferences.php', ['volume' => 3], $jar);
check('preferences: unknown field -> 422 (not silently dropped)', $s === 422, "$s");
[$s, $r] = call('POST', 'preferences.php', [], $jar);
check('preferences: empty update -> 422', $s === 422, "$s");
[$s, $r] = call('POST', 'preferences.php', ['theme_mode' => 'night'], $jar);
check('preferences: partial update keeps the other fields', $s === 200 && ($r['data']['theme_mode'] ?? '') === 'night' && ($r['data']['visual_mode'] ?? '') === 'northern_lights', json_encode($r));
[$s, $r] = call('DELETE', 'preferences.php', null, $jar);
check('preferences: wrong method -> 405', $s === 405, "$s");

/* ================= F1: app-scoped outage drill ================= */
$flag = __DIR__ . '/../api/.simulate_db_down';
file_put_contents($flag, '1');
[$s, $r] = call('GET', 'me.php', null, $jar);
check('simulated outage -> 503 database_unavailable', $s === 503 && errcode($r) === 'database_unavailable', "$s " . json_encode($r));
[$s, $r] = call('POST', 'run_start.php', ['board_size' => 3, 'visual_mode' => 'gingerbread'], $jar);
check('outage: run_start reports failure, nothing saved', $s === 503, (string)$s);
unlink($flag);
[$s, $r] = call('GET', 'me.php', null, $jar);
check('recovery after outage -> 200', $s === 200, "$s " . json_encode($r));

echo "\n$pass passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
