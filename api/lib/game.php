<?php
declare(strict_types=1);
/**
 * Pure game logic: no database, no HTTP. Unit-tested by tests/run_tests.php.
 *
 * Board: flat array of n*n ints, 0 = the single blank, solved = [1..n*n-1, 0].
 * Legal operation ("blank move to $target"): $target is a cell in the SAME row or
 * column as the blank. Every tile between them slides one cell toward the blank.
 * Distance 1 = ordinary slide; distance >= 2 = row/column slide (chain).
 * A chain is just several ordinary slides done at once, so it preserves solvability.
 * Move logs and shuffle/solution paths are lists of target cell indices.
 */

const ADAPT_WINDOW  = 3;     // completed runs examined
const ADAPT_UP_BP   = 7500;  // average performance >= 0.7500 -> harder   (basis points)
const ADAPT_DOWN_BP = 3500;  // average performance <= 0.3500 -> easier
const DIFF_MIN = 1;
const DIFF_MAX = 5;
const MAX_MOVES = 20000;

function solved_board(int $n): array {
    $t = range(1, $n * $n - 1);
    $t[] = 0;
    return $t;
}
function is_solved(array $b, int $n): bool { return $b === solved_board($n); }

function valid_board(array $b, int $n): bool {
    if (count($b) !== $n * $n) return false;
    $s = $b; sort($s);
    return $s === range(0, $n * $n - 1);
}

/** Applies one legal operation in place. Returns false and leaves $b untouched if illegal. */
function apply_blank_move(array &$b, int $n, int $target): bool {
    $blank = array_search(0, $b, true);
    if ($blank === false || $target === $blank || $target < 0 || $target >= $n * $n) return false;
    $br = intdiv($blank, $n);  $bc = $blank % $n;
    $tr = intdiv($target, $n); $tc = $target % $n;
    if ($br === $tr) {
        $step = ($tc > $bc) ? 1 : -1;
    } elseif ($bc === $tc) {
        $step = ($tr > $br) ? $n : -$n;
    } else {
        return false;
    }
    for ($i = $blank; $i !== $target; $i += $step) $b[$i] = $b[$i + $step];
    $b[$target] = 0;
    return true;
}

/** Parity check (documented solvability test). Goal layout has the blank bottom-right. */
function is_solvable(array $b, int $n): bool {
    $flat = array_values(array_filter($b, function ($v) { return $v !== 0; }));
    $c = count($flat); $inv = 0;
    for ($i = 0; $i < $c; $i++) for ($j = $i + 1; $j < $c; $j++) if ($flat[$i] > $flat[$j]) $inv++;
    if ($n % 2 === 1) return $inv % 2 === 0;
    $rowFromBottom = $n - intdiv((int)array_search(0, $b, true), $n);
    return ($inv + $rowFromBottom) % 2 === 1;
}

/**
 * Deterministic shuffle: random legal operations from the solved board (so the result is
 * solvable by construction). $diff is a difficulty_levels row.
 * Returns ['initial' => board, 'path' => ops applied from solved].
 */
function generate_puzzle(int $n, array $diff, int $seed): array {
    mt_srand($seed);
    $cells = $n * $n;
    $b = solved_board($n);
    $depth = (int)ceil((float)$diff['shuffle_per_tile'] * ($cells - 1));
    $slideRatio = (float)$diff['slide_shuffle_ratio'];
    $path = []; $prev = null; $guard = 0;
    while ((count($path) < $depth || is_solved($b, $n)) && $guard++ < $depth * 20 + 100) {
        $blank = (int)array_search(0, $b, true);
        $br = intdiv($blank, $n); $bc = $blank % $n;
        $cands = [];
        if (mt_rand(0, 9999) / 10000.0 < $slideRatio) {
            for ($k = 0; $k < $n; $k++) {
                if (abs($k - $bc) >= 2) $cands[] = $br * $n + $k;
                if (abs($k - $br) >= 2) $cands[] = $k * $n + $bc;
            }
        } else {
            if ($br > 0)      $cands[] = $blank - $n;
            if ($br < $n - 1) $cands[] = $blank + $n;
            if ($bc > 0)      $cands[] = $blank - 1;
            if ($bc < $n - 1) $cands[] = $blank + 1;
        }
        if ($prev !== null) {
            $cands = array_values(array_filter($cands, function ($c) use ($prev) { return $c !== $prev; }));
        }
        if (!$cands) continue;
        $t = $cands[mt_rand(0, count($cands) - 1)];
        apply_blank_move($b, $n, $t);
        $path[] = $t;
        $prev = $blank;               // moving the blank back there would undo this op
    }
    return ['initial' => $b, 'path' => $path];
}

/** Reverse of a shuffle path: the ops that restore the solved board. */
function solution_from_path(array $path, int $n): array {
    $sol = [];
    for ($i = count($path) - 1; $i >= 0; $i--) $sol[] = ($i === 0) ? $n * $n - 1 : $path[$i - 1];
    return $sol;
}

/** Replays a move log. Returns [finalBoard, indexOfFirstIllegalMove|null]. */
function replay_moves(array $board, int $n, array $log): array {
    foreach ($log as $i => $t) {
        if (!is_int($t) || !apply_blank_move($board, $n, $t)) return [$board, $i];
    }
    return [$board, null];
}

/** Performance 0..1 from time vs par and moves vs reference solution length, minus assistance. */
function performance_score(array $diff, int $n, int $elapsedMs, int $moves, int $solLen, int $assists): array {
    $parMs = (int)round((float)$diff['par_sec_per_tile'] * ($n * $n - 1) * 1000);
    $timeScore = min(1.0, $parMs / max(1, $elapsedMs));
    $moveScore = min(1.0, $solLen / max(1, $moves));
    $perf = max(0.0, min(1.0, 0.6 * $timeScore + 0.4 * $moveScore - 0.05 * $assists));
    return [
        'performance' => round($perf, 4),
        'ratio'       => round($elapsedMs / max(1, $parMs), 4),   // elapsed / par, used by theme + gifts
        'par_ms'      => $parMs,
    ];
}

/**
 * THE adaptation rule. Pure function of COMPLETED runs only.
 * $window: newest first, each ['performance' => float, 'prior_difficulty' => int].
 * Moves only when ADAPT_WINDOW completed runs were all played at the current level.
 */
function next_difficulty(int $current, array $window): array {
    $runs = count($window);
    if ($runs < ADAPT_WINDOW) return ['level' => $current, 'reason' => 'insufficient_runs', 'average' => null, 'runs' => $runs];
    $window = array_slice($window, 0, ADAPT_WINDOW);
    $sum = 0;
    foreach ($window as $w) {
        if ((int)$w['prior_difficulty'] !== $current) {
            return ['level' => $current, 'reason' => 'window_spans_levels', 'average' => null, 'runs' => $runs];
        }
        $sum += (int)round((float)$w['performance'] * 10000);   // integer basis points: exact boundaries
    }
    $avg = $sum / ADAPT_WINDOW / 10000;
    if ($sum >= ADAPT_UP_BP * ADAPT_WINDOW)   return ['level' => min(DIFF_MAX, $current + 1), 'reason' => 'promote', 'average' => $avg, 'runs' => $runs];
    if ($sum <= ADAPT_DOWN_BP * ADAPT_WINDOW) return ['level' => max(DIFF_MIN, $current - 1), 'reason' => 'demote',  'average' => $avg, 'runs' => $runs];
    return ['level' => $current, 'reason' => 'hold', 'average' => $avg, 'runs' => $runs];
}

/* =====================================================================
 * Undergraduate "G" features: pure rules (unit-tested, no database).
 * Ratios are compared as integer basis points (ratio * 10000) so that
 * threshold boundaries are exact: 0.75 -> 7500.
 * ===================================================================== */

const PREVIEW_SECONDS = 4;
const POWERUP_TYPES = ['magic_hint', 'preview'];

/** elapsed / par as basis points. */
function ratio_bp(int $elapsedMs, int $parMs): int {
    return (int)round($elapsedMs * 10000 / max(1, $parMs));
}

/**
 * G1 theme rule: first rule with min <= ratio < max (lower inclusive, upper exclusive,
 * NULL max = open-ended). $rules are theme_rules rows (the recorded configuration).
 */
function select_theme_rule(array $rules, int $ratioBp): ?array {
    foreach ($rules as $r) {
        $lo = (int)round((float)$r['min_ratio'] * 10000);
        $hi = $r['max_ratio'] === null ? null : (int)round((float)$r['max_ratio'] * 10000);
        if ($ratioBp >= $lo && ($hi === null || $ratioBp < $hi)) return $r;
    }
    return null;
}

/** G2 gifts a completed run qualifies for. max_ratio is inclusive; NULL = any speed. */
function qualifying_gifts(array $gifts, int $size, int $ratioBp, bool $assisted): array {
    $out = [];
    foreach ($gifts as $g) {
        if ($size < (int)$g['min_size']) continue;
        if ($g['max_ratio'] !== null && $ratioBp > (int)round((float)$g['max_ratio'] * 10000)) continue;
        if ((int)$g['unassisted_only'] === 1 && $assisted) continue;
        $out[] = $g;
    }
    return $out;
}

/** G3 power-ups earned by one completed run: an unassisted run earns a hint; size 4+ earns a preview. */
function powerups_earned(int $size, bool $assisted): array {
    $e = [];
    if (!$assisted) $e['magic_hint'] = 1;
    if ($size >= 4) $e['preview'] = 1;
    return $e;
}

/**
 * G3 magic hint. If the player's moves so far are a prefix of the reference solution,
 * the hint is the next solution move ('follow'). Otherwise it is the move that undoes
 * their last move ('undo'). Returns null when the log already equals the full solution.
 * 'target' is the cell the blank should move to (i.e. the tile at that cell should be clicked).
 */
function next_hint(array $initial, int $n, array $log, array $solution): ?array {
    $k = 0; $m = min(count($log), count($solution));
    while ($k < $m && $log[$k] === $solution[$k]) $k++;
    if ($k === count($log)) {
        if ($k >= count($solution)) return null;
        return ['target' => $solution[$k], 'kind' => 'follow'];
    }
    [$before] = replay_moves($initial, $n, array_slice($log, 0, count($log) - 1));
    return ['target' => (int)array_search(0, $before, true), 'kind' => 'undo'];
}
