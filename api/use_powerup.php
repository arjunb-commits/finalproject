<?php
declare(strict_types=1);
// POST /api/use_powerup.php {"run_token","type":"magic_hint"|"preview","move_log":[...]?}
//  -> 200 {type, source:"free"|"balance", effect{...}, free_total, free_used, balance}
// Allowance is SERVER-owned:
//   * each run gets the difficulty's free allowance (hint_allowance / preview_allowance); it resets with every new run
//   * once the free allowance is used up, one earned power-up is spent from powerup_balances (persists across runs)
//   * no free allowance left and balance 0 -> 409 powerup_exhausted, nothing changes
// Hint effect: next reference-solution move, or the move that undoes the player's last deviation.
require __DIR__ . '/lib/bootstrap.php';
endpoint('use_powerup');
require_method('POST');
$uid  = require_auth();
$in   = read_json();
$token = v_token($in['run_token'] ?? null);
$type  = v_enum($in['type'] ?? null, 'type', POWERUP_TYPES);
$log   = ($type === 'magic_hint') ? v_move_log($in['move_log'] ?? [], 0) : [];

$out = tx(function (PDO $pdo) use ($uid, $token, $type, $log) {
    $q = $pdo->prepare('SELECT s.id, s.status, s.board_size, s.difficulty, s.hints_used, s.previews_used,
                               pz.initial_state, pz.solution_path
                        FROM game_sessions s JOIN puzzles pz ON pz.id = s.puzzle_id
                        WHERE s.user_id = ? AND s.run_token = ? FOR UPDATE');
    $q->execute([$uid, $token]);
    $s = $q->fetch();
    if (!$s) fail(404, 'run_not_found', 'No such run for this player.');
    if ($s['status'] !== 'in_progress') fail(409, 'run_not_active', 'This run is already ' . $s['status'] . '.');

    $d = $pdo->prepare('SELECT * FROM difficulty_levels WHERE level = ?');
    $d->execute([(int)$s['difficulty']]);
    $diff = $d->fetch();
    $n = (int)$s['board_size'];

    // 1. work out the effect first, so a rejected request consumes nothing
    if ($type === 'magic_hint') {
        $initial = json_decode($s['initial_state'], true);
        [, $bad] = replay_moves($initial, $n, $log);
        if ($bad !== null) fail(422, 'illegal_move_in_log', 'move_log contains an illegal move.', ['index' => $bad]);
        $hint = next_hint($initial, $n, $log, json_decode($s['solution_path'], true));
        if ($hint === null) fail(409, 'nothing_to_hint', 'The board is already solved.');
        $effect = ['target' => $hint['target'], 'kind' => $hint['kind'], 'show_seconds' => (int)$diff['hint_seconds'] ?: 3];
        $allowance = (int)$diff['hint_allowance']; $used = (int)$s['hints_used']; $col = 'hints_used';
    } else {
        $effect = ['show_seconds' => PREVIEW_SECONDS];
        $allowance = (int)$diff['preview_allowance']; $used = (int)$s['previews_used']; $col = 'previews_used';
    }

    // 2. free allowance first, then spend an earned power-up
    $source = 'free';
    if ($used >= $allowance) {
        $sp = $pdo->prepare('UPDATE powerup_balances SET balance = balance - 1 WHERE user_id = ? AND powerup_type = ? AND balance >= 1');
        $sp->execute([$uid, $type]);
        if ($sp->rowCount() !== 1) {
            fail(409, 'powerup_exhausted', 'No free ' . $type . ' left in this run and none in your inventory.',
                 ['free_total' => $allowance, 'free_used' => $used, 'balance' => 0]);
        }
        $pdo->prepare("INSERT INTO powerup_ledger (user_id, powerup_type, delta, reason, session_id) VALUES (?, ?, -1, 'spend_use', ?)")
            ->execute([$uid, $type, (int)$s['id']]);
        $source = 'balance';
    }

    $pdo->prepare("UPDATE game_sessions SET $col = $col + 1, assisted = 1 WHERE id = ?")->execute([(int)$s['id']]);
    $pdo->prepare("INSERT INTO analytics_events (user_id, session_id, event_type, payload) VALUES (?, ?, 'powerup_used', ?)")
        ->execute([$uid, (int)$s['id'], json_encode(['type' => $type, 'source' => $source])]);

    $b = $pdo->prepare('SELECT balance FROM powerup_balances WHERE user_id = ? AND powerup_type = ?');
    $b->execute([$uid, $type]);
    $bal = $b->fetchColumn();
    return ['type' => $type, 'source' => $source, 'effect' => $effect,
            'free_total' => $allowance, 'free_used' => min($used + 1, $allowance),
            'balance' => $bal === false ? 0 : (int)$bal];
});
ok($out);
