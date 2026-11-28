<?php
declare(strict_types=1);
// GET  /api/preferences.php -> 200 {theme_mode, visual_mode, preferred_size, audio_enabled}
// POST /api/preferences.php {theme_mode?, visual_mode?, preferred_size?, audio_enabled?} -> 200 same shape (read back from MySQL)
// theme_mode: "day" | "night" | "auto". audio_enabled is only a saved preference: the browser never starts sound by itself.
// Partial updates are allowed but at least one known field is required; unknown fields are rejected, nothing is silently dropped.
require __DIR__ . '/lib/bootstrap.php';
endpoint('preferences');
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if ($method !== 'GET' && $method !== 'POST') {
    header('Allow: GET, POST');
    fail(405, 'method_not_allowed', 'Use GET or POST for this endpoint.');
}
$uid = require_auth();

function read_prefs(PDO $pdo, int $uid): array {
    $q = $pdo->prepare('SELECT theme_mode, visual_mode, preferred_size, audio_enabled FROM user_preferences WHERE user_id = ?');
    $q->execute([$uid]);
    $r = $q->fetch();
    if (!$r) return ['theme_mode' => 'auto', 'visual_mode' => 'snowy_village', 'preferred_size' => 4, 'audio_enabled' => false];
    return ['theme_mode' => $r['theme_mode'], 'visual_mode' => $r['visual_mode'],
            'preferred_size' => (int)$r['preferred_size'], 'audio_enabled' => (bool)(int)$r['audio_enabled']];
}

if ($method === 'GET') ok(read_prefs(db(), $uid));

$in = read_json();
$known = ['theme_mode', 'visual_mode', 'preferred_size', 'audio_enabled'];
foreach (array_keys($in) as $k) {
    if (!in_array($k, $known, true)) fail(422, 'validation_failed', "Unknown field: $k.", ['field' => (string)$k]);
}
$set = [];
if (array_key_exists('theme_mode', $in))     $set['theme_mode']     = v_enum($in['theme_mode'], 'theme_mode', ['day', 'night', 'auto']);
if (array_key_exists('visual_mode', $in))    $set['visual_mode']    = v_enum($in['visual_mode'], 'visual_mode', VISUAL_MODES);
if (array_key_exists('preferred_size', $in)) $set['preferred_size'] = v_int_in($in['preferred_size'], 'preferred_size', BOARD_SIZES);
if (array_key_exists('audio_enabled', $in)) {
    $a = $in['audio_enabled'];
    if (!is_bool($a)) fail(422, 'validation_failed', 'audio_enabled must be true or false.', ['field' => 'audio_enabled']);
    $set['audio_enabled'] = $a ? 1 : 0;
}
if (!$set) fail(422, 'validation_failed', 'Send at least one of: ' . implode(', ', $known) . '.');

$out = tx(function (PDO $pdo) use ($uid, $set) {
    $pdo->prepare('INSERT IGNORE INTO user_preferences (user_id) VALUES (?)')->execute([$uid]);
    $cols = implode(', ', array_map(function ($c) { return "$c = ?"; }, array_keys($set)));   // column names come from the fixed list above
    $pdo->prepare("UPDATE user_preferences SET $cols WHERE user_id = ?")->execute(array_merge(array_values($set), [$uid]));
    return read_prefs($pdo, $uid);
});
ok($out);
