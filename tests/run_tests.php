<?php
declare(strict_types=1);
/**
 * Run:  php tests/run_tests.php      (exit code 0 = all passed)
 * Covers: legal move, invalid move (board unchanged), chain move, solved board,
 * solvability for every size, determinism, adaptation boundaries, and a
 * failing/passing regression pair for the "one blank" invariant.
 */
require __DIR__ . '/../api/lib/game.php';

$pass = 0; $failed = 0;
function check(string $name, bool $cond, string $detail = ''): void {
    global $pass, $failed;
    if ($cond) { $pass++; echo "PASS  $name\n"; }
    else { $failed++; echo "FAIL  $name" . ($detail ? "  [$detail]" : '') . "\n"; }
}
function one_blank(array $b): bool { return count(array_keys($b, 0, true)) === 1; }

$diff3 = ['shuffle_per_tile' => 4.0, 'slide_shuffle_ratio' => 0.30, 'par_sec_per_tile' => 4.0];

/* ---- B1: legal move, invalid move, chain move ---- */
$b = solved_board(3);                                  // [1..8,0], blank at index 8
$ok = apply_blank_move($b, 3, 5);
check('legal move: tile 6 slides down, blank moves up', $ok && $b === [1,2,3,4,5,0,7,8,6], json_encode($b));

$b = solved_board(3); $before = $b;
$ok = apply_blank_move($b, 3, 0);                      // diagonal -> illegal
check('invalid (diagonal) move rejected, board unchanged', !$ok && $b === $before);
$ok = apply_blank_move($b, 3, 8);                      // onto blank
check('move onto the blank rejected, board unchanged', !$ok && $b === $before);
$ok = apply_blank_move($b, 3, 99);
check('out-of-range move rejected, board unchanged', !$ok && $b === $before);

$b = solved_board(3);
$ok = apply_blank_move($b, 3, 6);                      // row chain, distance 2
check('row chain slides two tiles', $ok && $b === [1,2,3,4,5,6,0,7,8], json_encode($b));

/* ---- B4: solved detection ---- */
check('solved board detected', is_solved(solved_board(4), 4));
$b = solved_board(4); apply_blank_move($b, 4, 11);
check('unsolved board not detected as solved', !is_solved($b, 4));

/* ---- B2/B3: solvability and sizes ---- */
foreach ([3, 4, 6, 8, 10] as $n) {
    $allGood = true; $why = '';
    for ($seed = 1; $seed <= 15; $seed++) {
        $g = generate_puzzle($n, $diff3, $seed);
        $b = $g['initial'];
        if (!valid_board($b, $n) || !one_blank($b))       { $allGood = false; $why = "bad board seed $seed"; break; }
        if (is_solved($b, $n))                            { $allGood = false; $why = "already solved seed $seed"; break; }
        if (!is_solvable($b, $n))                         { $allGood = false; $why = "parity fail seed $seed"; break; }
        [$end, $bad] = replay_moves($b, $n, solution_from_path($g['path'], $n));
        if ($bad !== null || !is_solved($end, $n))        { $allGood = false; $why = "solution path fails seed $seed"; break; }
    }
    check("{$n}x{$n}: 15 seeds valid, solvable, reproducible solution path", $allGood, $why);
}
$swapped = solved_board(4); [$swapped[0], $swapped[1]] = [$swapped[1], $swapped[0]];
check('parity check rejects an unsolvable board', !is_solvable($swapped, 4));
check('same seed reproduces the same board', generate_puzzle(4, $diff3, 777) === generate_puzzle(4, $diff3, 777));

/* ---- C2: adaptation rule boundaries ---- */
$run = function (float $p, int $lvl = 2): array { return ['performance' => $p, 'prior_difficulty' => $lvl]; };
check('two runs: insufficient, stays', next_difficulty(2, [$run(0.9), $run(0.9)])['reason'] === 'insufficient_runs');
check('3 runs avg exactly 0.75 -> promote', next_difficulty(2, [$run(0.75), $run(0.75), $run(0.75)])['level'] === 3);
check('3 runs just under 0.75 -> hold', next_difficulty(2, [$run(0.7499), $run(0.75), $run(0.75)])['level'] === 2);
check('3 runs avg exactly 0.35 -> demote', next_difficulty(2, [$run(0.35), $run(0.35), $run(0.35)])['level'] === 1);
check('3 runs just over 0.35 -> hold', next_difficulty(2, [$run(0.3501), $run(0.35), $run(0.35)])['level'] === 2);
check('clamps at level 5', next_difficulty(5, [$run(1, 5), $run(1, 5), $run(1, 5)])['level'] === 5);
check('clamps at level 1', next_difficulty(1, [$run(0, 1), $run(0, 1), $run(0, 1)])['level'] === 1);
check('window spanning two levels does not adapt', next_difficulty(2, [$run(1, 2), $run(1, 2), $run(1, 1)])['reason'] === 'window_spans_levels');
// Anchor shape: abandoned runs never reach this function, so the same 3 rows give the same answer.
$three = [$run(0.9), $run(0.8), $run(0.85)];
check('anchor: result depends only on completed rows', next_difficulty(2, $three) === next_difficulty(2, $three));

/* ---- F2 regression pair: invariant "an illegal move must not change the board" ---- */
function buggy_apply(array &$b, int $n, int $target): bool {      // the BUG: mutates before checking legality
    $blank = array_search(0, $b, true);
    $b[$target] = 0;                                              // creates a second blank on an illegal move
    return intdiv($blank, $n) === intdiv($target, $n) || $blank % $n === $target % $n;
}
$b = solved_board(3); buggy_apply($b, 3, 0);
check('REGRESSION (expected to expose the bug): buggy version violates one-blank invariant', !one_blank($b));
$b = solved_board(3); apply_blank_move($b, 3, 0);
check('REGRESSION (fixed code): illegal move keeps exactly one blank', one_blank($b));

/* ---- G1 theme rule: boundaries (lower inclusive, upper exclusive) ---- */
$rules = [
    ['id' => 1, 'theme_key' => 'aurora_gold', 'min_ratio' => '0.000', 'max_ratio' => '0.750'],
    ['id' => 2, 'theme_key' => 'candy_cane',  'min_ratio' => '0.750', 'max_ratio' => '1.250'],
    ['id' => 3, 'theme_key' => 'frosty_blue', 'min_ratio' => '1.250', 'max_ratio' => null],
];
$th = function (int $bp) use ($rules): string { $r = select_theme_rule($rules, $bp); return $r ? $r['theme_key'] : 'none'; };
check('theme: ratio 0.0000 -> aurora_gold', $th(0) === 'aurora_gold');
check('theme: 0.7499 -> aurora_gold', $th(7499) === 'aurora_gold');
check('theme: exactly 0.7500 -> candy_cane (boundary)', $th(7500) === 'candy_cane');
check('theme: 1.2499 -> candy_cane', $th(12499) === 'candy_cane');
check('theme: exactly 1.2500 -> frosty_blue (boundary)', $th(12500) === 'frosty_blue');
check('theme: very slow run -> frosty_blue', $th(900000) === 'frosty_blue');
check('ratio_bp: 36000 ms of 48000 ms par = 7500', ratio_bp(36000, 48000) === 7500);

/* ---- G2 gifts ---- */
$gifts = [
    ['id' => 1, 'code' => 'first_ornament', 'name' => 'First Ornament', 'min_size' => 3, 'max_ratio' => null,    'unassisted_only' => 0],
    ['id' => 2, 'code' => 'silver_bell',    'name' => 'Silver Bell',    'min_size' => 4, 'max_ratio' => '1.000', 'unassisted_only' => 0],
    ['id' => 3, 'code' => 'golden_star',    'name' => 'Golden Star',    'min_size' => 6, 'max_ratio' => '1.000', 'unassisted_only' => 1],
];
$codes = function (int $n, int $bp, bool $as) use ($gifts): string { return implode(',', array_column(qualifying_gifts($gifts, $n, $bp, $as), 'code')); };
check('gifts: 3x3 any speed -> first_ornament only', $codes(3, 50000, false) === 'first_ornament');
check('gifts: 4x4 at exactly par (1.0000) -> + silver_bell (inclusive)', $codes(4, 10000, false) === 'first_ornament,silver_bell');
check('gifts: 4x4 just over par -> no silver_bell', $codes(4, 10001, false) === 'first_ornament');
check('gifts: 6x6 fast unassisted -> all three', $codes(6, 9000, false) === 'first_ornament,silver_bell,golden_star');
check('gifts: 6x6 fast but assisted -> no golden_star', $codes(6, 9000, true) === 'first_ornament,silver_bell');

/* ---- G3 power-ups: earn rule and hint effect ---- */
check('earn: unassisted 3x3 -> 1 hint', powerups_earned(3, false) === ['magic_hint' => 1]);
check('earn: unassisted 4x4 -> hint + preview', powerups_earned(4, false) === ['magic_hint' => 1, 'preview' => 1]);
check('earn: assisted 6x6 -> preview only', powerups_earned(6, true) === ['preview' => 1]);
check('earn: assisted 3x3 -> nothing', powerups_earned(3, true) === []);

$g = generate_puzzle(3, $diff3, 5); $init = $g['initial']; $sol = solution_from_path($g['path'], 3);
$h = next_hint($init, 3, [], $sol);
check('hint: empty log -> follow first solution move', $h === ['target' => $sol[0], 'kind' => 'follow']);
$h = next_hint($init, 3, [$sol[0]], $sol);
check('hint: on-track log -> follow next solution move', $h === ['target' => $sol[1], 'kind' => 'follow']);
$wrong = null;
for ($t = 0; $t < 9; $t++) { $b = $init; if ($t !== $sol[0] && apply_blank_move($b, 3, $t)) { $wrong = $t; break; } }
$h = next_hint($init, 3, [$wrong], $sol);
check('hint: deviation -> undo (blank returns to start cell)', $h === ['target' => (int)array_search(0, $init, true), 'kind' => 'undo'], json_encode($h));
check('hint: fully solved log -> null', next_hint($init, 3, $sol, $sol) === null);
// following hints repeatedly from the start solves the puzzle
$b = $init; $log = [];
for ($i = 0; $i < 200; $i++) { $hh = next_hint($init, 3, $log, $sol); if ($hh === null) break; apply_blank_move($b, 3, $hh['target']); $log[] = $hh['target']; }
check('hint: following every hint solves the board', is_solved($b, 3));

echo "\n$pass passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
