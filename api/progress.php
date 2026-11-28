<?php
declare(strict_types=1);
// GET /api/progress.php -> the player's own authoritative state, read back from MySQL:
// difficulty + allowances, recent skill history, last theme selection (with its inputs),
// gift inventory, power-up balances + ledger, and honest analytics (sample sizes + units).
require __DIR__ . '/lib/bootstrap.php';
endpoint('progress');
require_method('GET');
$uid = require_auth();
$pdo = db();
function rows(PDO $pdo, string $sql, array $args): array { $st = $pdo->prepare($sql); $st->execute($args); return $st->fetchAll(); }

$prof = rows($pdo, 'SELECT p.display_name, p.current_difficulty, p.completed_runs, d.label, d.preview_allowance, d.hint_allowance, d.hint_seconds
                    FROM user_profiles p JOIN difficulty_levels d ON d.level = p.current_difficulty WHERE p.user_id = ?', [$uid]);
if (!$prof) fail(401, 'unauthenticated', 'Log in first.');
$p = $prof[0];

$skill = rows($pdo, 'SELECT session_id, prior_difficulty, performance, new_difficulty, created_at FROM skill_history WHERE user_id = ? ORDER BY id DESC LIMIT 10', [$uid]);
$theme = rows($pdo, 'SELECT r.theme_key, r.min_ratio, r.max_ratio, t.input_ratio, t.session_id, t.selected_at
                     FROM user_theme_selection t JOIN theme_rules r ON r.id = t.rule_id WHERE t.user_id = ? ORDER BY t.id DESC LIMIT 1', [$uid]);
$inv = rows($pdo, 'SELECT g.code, g.name, i.session_id, i.awarded_at FROM user_inventory i JOIN gifts g ON g.id = i.gift_id WHERE i.user_id = ? ORDER BY i.awarded_at, g.id', [$uid]);
$bal = ['magic_hint' => 0, 'preview' => 0];
foreach (rows($pdo, 'SELECT powerup_type, balance FROM powerup_balances WHERE user_id = ?', [$uid]) as $b) $bal[$b['powerup_type']] = (int)$b['balance'];
$ledger = rows($pdo, 'SELECT powerup_type, delta, reason, session_id, created_at FROM powerup_ledger WHERE user_id = ? ORDER BY id DESC LIMIT 10', [$uid]);
$stats = rows($pdo, "SELECT board_size, difficulty, assisted, COUNT(*) AS runs, ROUND(AVG(elapsed_ms)) AS avg_elapsed_ms,
                            MIN(elapsed_ms) AS best_elapsed_ms, ROUND(AVG(moves), 1) AS avg_moves
                     FROM game_sessions WHERE user_id = ? AND status = 'completed'
                     GROUP BY board_size, difficulty, assisted ORDER BY board_size, difficulty, assisted", [$uid]);
$status = [];
foreach (rows($pdo, 'SELECT status, COUNT(*) AS n FROM game_sessions WHERE user_id = ? GROUP BY status', [$uid]) as $r) $status[$r['status']] = (int)$r['n'];

ok([
    'profile' => ['display_name' => $p['display_name'], 'current_difficulty' => (int)$p['current_difficulty'], 'label' => $p['label'],
                  'completed_runs' => (int)$p['completed_runs'],
                  'free_allowance_per_run' => ['preview' => (int)$p['preview_allowance'], 'magic_hint' => (int)$p['hint_allowance'], 'hint_seconds' => (int)$p['hint_seconds']]],
    'skill_history' => array_map(function ($r) { return ['session_id' => (int)$r['session_id'], 'prior_difficulty' => (int)$r['prior_difficulty'],
                        'performance' => (float)$r['performance'], 'new_difficulty' => (int)$r['new_difficulty'], 'at' => $r['created_at']]; }, $skill),
    'latest_theme' => $theme ? ['theme_key' => $theme[0]['theme_key'], 'input_ratio' => (float)$theme[0]['input_ratio'],
                                'rule' => ['min_ratio' => (float)$theme[0]['min_ratio'], 'max_ratio' => $theme[0]['max_ratio'] === null ? null : (float)$theme[0]['max_ratio']],
                                'session_id' => (int)$theme[0]['session_id']] : null,
    'inventory' => $inv,
    'powerups' => ['balance' => $bal, 'recent_ledger' => $ledger],
    'analytics' => ['units' => ['elapsed' => 'ms'], 'note' => 'Computed from completed runs only; groups are never mixed (board size, difficulty, assisted).',
                    'run_status_counts' => $status, 'groups' => $stats],
]);
