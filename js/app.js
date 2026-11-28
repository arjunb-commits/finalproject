// STATE OWNER: the `state` object below. It changes only through newPuzzle(), move(), finish() and the
// power-up handlers. RENDERING BOUNDARY: build()/render() turn state into DOM and never change state.
// INPUT HANDLER: the board click/keydown listeners call move(). INVARIANT: an illegal move leaves
// the board, move log and move count unchanged (engine.applyMove returns null before anything is touched).
// RESET: restores state.initial (the board the run started with) and clears moves/timer; it never calls the server's completion
// endpoint. The server keeps its own count of hints/previews for the run, so a reset cannot hand out fresh assists.
import { isSolved, applyMove, movable, shuffleLocal } from './engine.js';
import { api, onNet, retryable } from './api.js';
import { initViews } from './views.js';
import { scene } from './art.js';
import { audio } from './audio.js';

const $ = s => document.querySelector(s);
const state = { user: null, initial: [], story: null, prefs: {}, pending: {}, n: 4, mode: 'snowy_village', board: [], moves: [], run: null, startedAt: 0, timer: null,
  done: false, hintCell: null, tiles: {}, free: { magic_hint: { total: 0, used: 0 }, preview: { total: 0, used: 0 } }, bal: { magic_hint: 0, preview: 0 } };
const say = m => { $('#status').textContent = m; $('#alert').textContent = ''; };
const warn = m => { $('#alert').textContent = m; };   // problems: announced immediately (role=alert)
const reduced = () => matchMedia('(prefers-reduced-motion: reduce)').matches;
const fmt = ms => `${Math.floor(ms / 60000)}:${String(Math.floor(ms / 1000) % 60).padStart(2, '0')}`;
const THEMES = { aurora_gold: 'Aurora gold', candy_cane: 'Candy cane', frosty_blue: 'Frosty blue' };

/* ---------- rendering ---------- */
function build() {
  const b = $('#board'), n = state.n, img = `url("${scene(state.mode)}")`;
  b.replaceChildren(); b.classList.remove('win', 'win-still'); b.style.setProperty('--n', n); b.style.setProperty('--img', img); state.tiles = {};
  for (let v = 1; v < n * n; v++) {
    const t = document.createElement('button'), s = document.createElement('span');
    t.type = 'button'; t.className = 'tile'; t.dataset.v = v; t.tabIndex = -1;
    t.style.backgroundImage = img; t.style.backgroundSize = `${n * 100}% ${n * 100}%`;
    t.style.backgroundPosition = `${(((v - 1) % n) / (n - 1)) * 100}% ${(Math.floor((v - 1) / n) / (n - 1)) * 100}%`;
    s.className = 'num'; s.textContent = v; t.append(s); b.append(t); state.tiles[v] = t;
  }
  const p = document.createElement('div'); p.className = 'peek'; b.append(p);
}
function render() {
  const { n, board } = state, can = new Set(state.done ? [] : movable(board, n));
  board.forEach((v, i) => {
    if (!v) return;
    const t = state.tiles[v], r = Math.floor(i / n), c = i % n;
    t.style.transform = `translate(${c * 100}%, ${r * 100}%)`;
    t.classList.toggle('can', can.has(i)); t.classList.toggle('hint', state.hintCell === i);
    t.setAttribute('aria-label', `Tile ${v}, row ${r + 1}, column ${c + 1}${can.has(i) ? ', can move' : ''}`);
  });
  $('#moves').textContent = state.moves.length;
}
function updateAssist() {
  const live = state.run && !state.done, f = state.free;
  const lab = (t, name) => live ? `${name} (${Math.max(0, f[t].total - f[t].used)} free, ${state.bal[t]} saved)` : name;
  $('#hint').textContent = lab('magic_hint', 'Magic hint'); $('#peek').textContent = lab('preview', 'Preview');
  $('#hint').disabled = $('#peek').disabled = !live;
  $('#reset').disabled = state.done || !state.initial.length;
}
const setFestive = k => { if (k) $('#board').dataset.festive = k; };

/* ---------- run lifecycle ---------- */
function stopTimer() { clearInterval(state.timer); state.timer = null; }
function startTimer() {
  state.startedAt = performance.now();
  state.timer = setInterval(() => {
    const e = performance.now() - state.startedAt;
    $('#time').textContent = fmt(e); audio.setIntensity(e / 90000);
  }, 200);
}
async function newPuzzle(opts = {}) {
  stopTimer(); audio.setIntensity(0);
  const story = opts.story || null;
  if (story) $('#size').value = String(opts.size);
  Object.assign(state, { done: false, moves: [], hintCell: null, run: null, story: null, n: +$('#size').value, mode: $('#mode').value });
  $('#time').textContent = '0:00'; $('#chapter').hidden = true;
  let msg = 'Practice puzzle. Log in to save results and use hints.', problem = '';
  if (state.user) {
    const body = { board_size: state.n, visual_mode: state.mode };
    if (story) body.story_segment = story;
    const r = await api('run_start.php', body);
    if (r.ok) {
      const d = r.data.difficulty;
      state.run = { token: r.data.run_token }; state.board = r.data.initial_state; state.story = story;
      state.free = { magic_hint: { total: d.hint_allowance, used: 0 }, preview: { total: d.preview_allowance, used: 0 } };
      msg = `Level ${d.level}, ${d.label}. Slide the tiles into order.`;
      if (r.data.story_segment) { $('#chapter').textContent = `Story chapter ${r.data.story_segment.seq}: ${r.data.story_segment.title}`; $('#chapter').hidden = false; }
    } else {
      problem = retryable(r)
        ? 'The server cannot be reached, so this is a practice puzzle and will not be saved. Start a new puzzle once the connection is back.'
        : `Could not start a saved run (${r.error.message}). This is a practice puzzle and will not be saved.`;
    }
  }
  if (!state.run) state.board = shuffleLocal(state.n);
  state.initial = state.board.slice();
  build(); render(); updateAssist();
  if (problem) { say(''); warn(problem); } else say(msg);
}
function reset() {
  if (state.done || !state.initial.length) return;
  stopTimer(); audio.setIntensity(0);
  Object.assign(state, { board: state.initial.slice(), moves: [], hintCell: null });
  $('#board').classList.remove('peeking'); $('#time').textContent = '0:00';
  render(); updateAssist();
  say(state.run
    ? 'Puzzle reset to its starting position. Nothing was recorded. The timer restarts on your first move. Hints and previews you already used on this run stay counted.'
    : 'Puzzle reset to its starting position. The timer restarts on your first move.');
  $('#board').focus();
}
function move(t) {
  if (state.done || !state.board.length) return;
  const nb = applyMove(state.board, state.n, t);
  if (!nb) { say('That tile cannot move.'); audio.sfx('bad'); return; }
  if (!state.moves.length) startTimer();
  state.board = nb; state.moves.push(t); state.hintCell = null;
  render(); audio.sfx('move');
  if (isSolved(nb, state.n)) finish(); else say(`Moved. ${state.moves.length} moves.`);
}

/* ---------- dialogs: focus goes in, and comes back to where it was ---------- */
function openDialog(dlg, focusEl) {
  dlg._from = dlg.id === 'result' ? $('#board') : document.activeElement;   // after a result, return to the board, not to a tile that may be gone
  dlg.showModal();
  (focusEl || dlg.querySelector('button, input')).focus();
}
for (const dlg of document.querySelectorAll('dialog')) {
  dlg.addEventListener('close', () => { const f = dlg._from; dlg._from = null; (f && f.isConnected && !f.disabled ? f : $('#board')).focus(); });
}
function showResult(title, lines, retryFn = null) {
  $('#rtitle').textContent = title;
  $('#rlines').replaceChildren(...lines.filter(Boolean).map(t => Object.assign(document.createElement('li'), { textContent: t })));
  $('#rretry').hidden = !retryFn; $('#rretry').onclick = retryFn;
  openDialog($('#result'), retryFn ? $('#rretry') : $('#rclose'));
}

/* ---------- victory ---------- */
function celebrate() {
  const b = $('#board');
  if (reduced()) { b.classList.add('win-still'); return; }       // reduced motion: a still highlight, no movement
  b.classList.add('win');
  const fx = $('#fx'), colors = ['#e3b24f', '#e0644c', '#8cc3e0', '#ffffff', '#3dffa8'];
  fx.replaceChildren(...Array.from({ length: 40 }, (_, i) => {
    const f = document.createElement('i');
    f.style.cssText = `left:${Math.random() * 100}%;--c:${colors[i % colors.length]};--d:${2.4 + Math.random() * 1.8}s;--w:${Math.random() * 0.8}s;--x:${(Math.random() - 0.5) * 160}px`;
    return f;
  }));
  setTimeout(() => fx.replaceChildren(), 5000);
}

async function finish() {
  const elapsed = Math.max(1, Math.round(performance.now() - state.startedAt));
  stopTimer(); state.done = true; $('#time').textContent = fmt(elapsed);
  render(); updateAssist(); audio.win(); celebrate();
  say(`Solved in ${state.moves.length} moves and ${fmt(elapsed)}.`);
  const base = `${state.moves.length} moves in ${fmt(elapsed)}.`;
  if (!state.run) return showResult('Practice puzzle solved', [base, 'Practice puzzles are not saved.']);
  await saveRun(base, elapsed);
}
// The move log stays in memory until the player starts another puzzle, so a failed save can be retried.
async function saveRun(base, elapsed) {
  const r = await api('run_complete.php', { run_token: state.run.token, move_log: state.moves, elapsed_ms: elapsed });
  if (!r.ok) {
    if (r.error.code === 'duplicate_completion') return showResult('Already saved', [base, 'This result was already saved earlier. No second record was made.']);
    const again = retryable(r);
    return showResult('Solved, but not saved', [base, `${r.error.message} This result was not recorded.`,
      again ? 'Your moves are still here, so you can try saving again. If you start a new puzzle first, this result is lost.' : 'Log in again and start a new puzzle to save results.'],
      again ? () => saveRun(base, elapsed) : null);
  }
  const d = r.data, lines = [base, `Performance score ${Math.round(d.performance * 100)} out of 100.`];
  if (d.new_difficulty > d.prior_difficulty) lines.push(`Moving up to level ${d.new_difficulty}.`);
  else if (d.new_difficulty < d.prior_difficulty) lines.push(`Easing to level ${d.new_difficulty}.`);
  else if (d.adaptation.reason === 'insufficient_runs') lines.push(`Difficulty adapts after ${d.adaptation.window_size} completed runs.`);
  else lines.push(`Staying at level ${d.new_difficulty}.`);
  if (d.theme) { setFestive(d.theme.theme_key); lines.push(`Festive theme: ${THEMES[d.theme.theme_key] || d.theme.theme_key}.`); }
  d.gifts_awarded.forEach(g => lines.push(`New gift: ${g.name}.`));
  Object.entries(d.powerups_earned).forEach(([k, v]) => lines.push(`Earned ${v} ${k === 'magic_hint' ? 'magic hint' : 'preview'}.`));
  if (d.story) {
    lines.push(`Story chapter ${d.story.segment_completed} complete.`);
    if (d.story.unlocked_next && d.story.unlocked_next.newly_unlocked) lines.push(`Chapter ${d.story.unlocked_next.seq} unlocked: ${d.story.unlocked_next.title}.`);
    if (d.story.story_finished) lines.push('You finished the whole story!');
  }
  showResult('Puzzle complete', lines);
  loadProgress();
}

/* ---------- power-ups (server owns the allowance) ---------- */
async function usePowerup(type) {
  if (!state.run || state.done) return;
  const r = await api('use_powerup.php', { run_token: state.run.token, type, move_log: state.moves });
  if (!r.ok) return warn(retryable(r) ? 'The server cannot be reached, so no hint or preview was used. Try again in a moment.' : r.error.message);
  const d = r.data;
  state.free[type] = { total: d.free_total, used: d.free_used }; state.bal[type] = d.balance; updateAssist();
  if (type === 'magic_hint') {
    state.hintCell = d.effect.target; render();
    say(d.effect.kind === 'undo' ? 'Hint: undo your last move by sliding the highlighted tile back.' : 'Hint: slide the highlighted tile.');
    setTimeout(() => { state.hintCell = null; render(); }, d.effect.show_seconds * 1000);
  } else {
    const b = $('#board'); b.classList.add('peeking'); say('Previewing the finished picture.');
    setTimeout(() => b.classList.remove('peeking'), d.effect.show_seconds * 1000);
  }
}
async function loadProgress() {
  if (!state.user) return;
  const r = await api('progress.php');
  if (!r.ok) return;
  state.bal = r.data.powerups.balance;
  if (r.data.latest_theme) setFestive(r.data.latest_theme.theme_key);
  updateAssist();
}

/* ---------- account and saved preferences (MySQL via preferences.php; guests keep only the day/night choice in the browser) ---------- */
async function loadMe() {
  const r = await api('me.php');
  if (r.ok) state.user = r.data;
  else if (r.status === 401) state.user = null;
  // any other failure (server unreachable): keep what we knew rather than pretending the player logged out
  $('#who').textContent = state.user ? `Signed in as ${state.user.display_name || state.user.username}` : 'Playing as a guest';
  $('#auth').textContent = state.user ? 'Log out' : 'Log in';
  await loadProgress(); await loadPrefs();
}
async function loadPrefs() {
  if (!state.user) return;
  const r = await api('preferences.php');
  if (!r.ok) return;
  const p = state.prefs = r.data;
  setTheme(p.theme_mode === 'auto' ? (matchMedia('(prefers-color-scheme: light)').matches ? 'light' : 'dark') : p.theme_mode === 'day' ? 'light' : 'dark', false);
  $('#size').value = String(p.preferred_size); $('#mode').value = p.visual_mode;
  if (p.audio_enabled && !audio.isOn()) say('Music is on in your saved preferences. Press Start music to hear it.');
}
function savePrefs(patch) {
  if (!state.user) return;
  Object.assign(state.pending, patch);
  clearTimeout(savePrefs.t); savePrefs.t = setTimeout(flushPrefs, 400);
}
async function flushPrefs() {
  const body = state.pending; state.pending = {};
  if (!state.user || !Object.keys(body).length) return;
  const r = await api('preferences.php', body);
  if (!r.ok) { state.pending = { ...body, ...state.pending }; warn(retryable(r) ? 'Your settings were not saved because the server cannot be reached. They will be saved when it is back.' : r.error.message); }
}
async function auth(kind) {
  const body = { username: $('#u').value.trim(), password: $('#p').value };
  if (kind === 'register' && $('#dn').value.trim()) body.display_name = $('#dn').value.trim();
  const r = await api(kind === 'login' ? 'login.php' : 'register.php', body);
  if (!r.ok) {
    $('#aerr').textContent = r.status === 0 ? 'The browser could not reach api/ at all. Check that you opened the site from the same web address where the api folder is uploaded (not from a file on your computer).'
      : r.status === 503 ? 'The web server answered, but the database is unavailable. Check api/config.local.php (host, database name, user, password) and that schema.sql was loaded.'
      : r.status === 504 ? 'The database timed out. Try again in a moment.'
      : r.error.message;
    return;
  }
  $('#p').value = ''; $('#authdlg').close(); await loadMe(); await newPuzzle(); views.refresh();
}
function setTheme(t, persist = true) {
  document.documentElement.dataset.theme = t;
  $('#theme').setAttribute('aria-pressed', t === 'light'); $('#theme').textContent = t === 'light' ? 'Switch to night' : 'Switch to day';
  try { localStorage.setItem('theme', t); } catch (e) { /* storage may be unavailable */ }
  if (persist) savePrefs({ theme_mode: t === 'light' ? 'day' : 'night' });
}
function openLogin() { $('#aerr').textContent = ''; openDialog($('#authdlg'), $('#u')); }

/* ---------- offline fallback: say clearly that nothing is saved, retry quietly, recover when the server returns ---------- */
let netTimer = null, netHide = null;
const netBox = () => $('#net');
onNet(off => {
  clearTimeout(netHide);
  if (off) {
    netBox().className = 'banner'; netBox().hidden = false;
    $('#net-msg').textContent = 'The server cannot be reached. You can keep playing practice puzzles, but nothing is saved until it is back. Retrying automatically.';
    if (!netTimer) netTimer = setInterval(() => api('me.php'), 5000);
  } else {
    clearInterval(netTimer); netTimer = null;
    netBox().className = 'banner good'; netBox().hidden = false;
    $('#net-msg').textContent = state.user && !state.run && !state.done
      ? 'The server is back. The puzzle on screen is practice only; start a new puzzle to save results.'
      : 'The server is back.';
    netHide = setTimeout(() => { netBox().hidden = true; }, 8000);
    loadMe().then(() => { flushPrefs(); views.refresh(); });
  }
});
$('#net-retry').onclick = () => api('me.php');

/* ---------- input ---------- */
$('#board').addEventListener('click', e => { const t = e.target.closest('.tile'); if (t) move(state.board.indexOf(+t.dataset.v)); });
$('#board').addEventListener('keydown', e => {
  const z = state.board.indexOf(0), n = state.n, r = Math.floor(z / n), c = z % n;
  const t = { ArrowLeft: c < n - 1 ? z + 1 : -1, ArrowRight: c > 0 ? z - 1 : -1, ArrowUp: r < n - 1 ? z + n : -1, ArrowDown: r > 0 ? z - n : -1 }[e.key];
  if (t === undefined) return;
  e.preventDefault(); if (t >= 0) move(t); else say('No tile can slide that way.');
});
$('#new').onclick = () => newPuzzle(); $('#reset').onclick = reset;
$('#size').onchange = () => { savePrefs({ preferred_size: +$('#size').value }); newPuzzle(); };
$('#mode').onchange = () => { savePrefs({ visual_mode: $('#mode').value }); newPuzzle(); };
$('#hint').onclick = () => usePowerup('magic_hint'); $('#peek').onclick = () => usePowerup('preview');
$('#sound').onclick = () => { const on = audio.toggle(); $('#sound').setAttribute('aria-pressed', on); $('#sound').textContent = on ? 'Stop music' : 'Start music'; savePrefs({ audio_enabled: on }); };
$('#theme').onclick = () => setTheme(document.documentElement.dataset.theme === 'light' ? 'dark' : 'light');
$('#auth').onclick = async () => {
  if (state.user) { await api('logout.php', {}); state.user = null; state.prefs = {}; state.pending = {}; await loadMe(); await newPuzzle(); views.refresh(); }
  else openLogin();
};
$('#authform').onsubmit = e => { e.preventDefault(); auth('login'); };
$('#reg').onclick = () => { if ($('#authform').reportValidity()) auth('register'); };
$('#acancel').onclick = () => $('#authdlg').close();
$('#rclose').onclick = () => $('#result').close();

const views = initViews({
  user: () => state.user, openLogin,
  playStory: async (seq, size) => { views.show('play'); await newPuzzle({ story: seq, size }); },
});

(async function init() {
  let saved = null; try { saved = localStorage.getItem('theme'); } catch (e) { /* ignore */ }
  setTheme(saved || (matchMedia('(prefers-color-scheme: light)').matches ? 'light' : 'dark'), false);
  await loadMe(); await newPuzzle();
})();
