// Story, leaderboard and statistics screens, plus the navigation between screens.
// RENDERING ONLY: these screens read from the server and draw it. They never decide results; the server owns all of it.
import { api, retryable } from './api.js';

const $ = s => document.querySelector(s);
const SIZES = [3, 4, 6, 8, 10];
const TITLES = { play: 'Puzzle', story: 'Story', board: 'Leaderboard', stats: 'My statistics' };

function el(tag, props = {}, ...kids) {
  const e = document.createElement(tag);
  for (const [k, v] of Object.entries(props)) {
    if (k === 'role') e.setAttribute('role', v);
    else if (k === 'ariaLabel') e.setAttribute('aria-label', v);
    else e[k] = v;
  }
  e.append(...kids.filter(k => k !== null && k !== undefined && k !== false));
  return e;
}
const fmtMs = ms => { const t = Math.round(ms / 100) / 10, m = Math.floor(t / 60); return `${m}:${(t - m * 60).toFixed(1).padStart(4, '0')}`; };
const fmtDate = s => (s || '').slice(0, 10);
const sz = n => `${n}×${n}`;

/** Accessible data table: caption, column headers, scrolls sideways inside its own region on narrow screens. */
function table(caption, heads, rows) {
  const t = el('table', {}, el('caption', { textContent: caption }),
    el('thead', {}, el('tr', {}, ...heads.map(h => el('th', { scope: 'col', textContent: h })))),
    el('tbody', {}, ...rows.map(r => el('tr', {}, ...r.map((c, i) => i === 0 ? el('th', { scope: 'row', textContent: c }) : el('td', { textContent: c }))))));
  return el('div', { className: 'scroll', tabIndex: 0, role: 'region', ariaLabel: caption }, t);
}
const note = (text, cls = 'muted') => el('p', { className: cls, textContent: text });
function failure(box, r, again) {
  box.replaceChildren(el('p', { className: 'err', role: 'alert', textContent: retryable(r)
    ? 'The server cannot be reached right now, so this screen cannot load. Nothing is lost; try again in a moment.'
    : r.error.message }), el('button', { type: 'button', textContent: 'Try again', onclick: again }));
}

export function initViews(ctx) {
  const views = { play: $('#v-play'), story: $('#v-story'), board: $('#v-board'), stats: $('#v-stats') };
  let current = 'play';

  function show(name, focus = true) {
    current = name;
    for (const [k, v] of Object.entries(views)) v.hidden = k !== name;
    document.querySelectorAll('#nav button').forEach(b => { if (b.dataset.view === name) b.setAttribute('aria-current', 'page'); else b.removeAttribute('aria-current'); });
    document.title = `${TITLES[name]} · Santa's Workshop Puzzle`;
    if (name === 'story') loadStory(); else if (name === 'board') loadBoard(); else if (name === 'stats') loadStats();
    if (focus) views[name].querySelector('h2').focus();
  }
  document.querySelectorAll('#nav button').forEach(b => { b.onclick = () => show(b.dataset.view); });

  const loginPrompt = (box, why) => box.replaceChildren(note(why), el('button', { type: 'button', className: 'primary', textContent: 'Log in', onclick: ctx.openLogin }));

  /* ---------- story ---------- */
  async function loadStory() {
    const box = $('#story-body');
    if (!ctx.user()) return loginPrompt(box, 'Log in to read the story. Each chapter unlocks when you solve the puzzle before it.');
    box.replaceChildren(note('Loading the story…'));
    const r = await api('story.php');
    if (!r.ok) return r.status === 401 ? loginPrompt(box, 'Your session ended. Log in again to continue the story.') : failure(box, r, loadStory);
    const d = r.data, list = el('ol', { className: 'chapters' });
    d.segments.forEach(s => {
      const cur = d.current_segment && d.current_segment.seq === s.seq;
      const state = !s.unlocked ? 'Locked' : s.puzzle_done ? 'Completed' : cur ? 'Continue here' : 'Unlocked';
      const acts = el('div', { className: 'row' });
      if (s.unlocked) {
        acts.append(el('button', { type: 'button', textContent: 'Read', ariaLabel: `Read chapter ${s.seq}: ${s.title}`, onclick: () => readChapter(s.seq) }),
          el('button', { type: 'button', className: cur ? 'primary' : '', textContent: `${s.puzzle_done ? 'Play again' : 'Play puzzle'} (${sz(s.required_size)})`,
            ariaLabel: `Play the ${sz(s.required_size)} puzzle for chapter ${s.seq}`, onclick: () => ctx.playStory(s.seq, s.required_size) }));
      } else {
        acts.append(el('button', { type: 'button', disabled: true, textContent: `Locked: solve chapter ${s.seq - 1}'s puzzle first` }));
      }
      list.append(el('li', { className: 'chapter' + (s.unlocked ? '' : ' locked') },
        el('h3', {}, `Chapter ${s.seq}: ${s.title}`), el('p', { className: 'tag', textContent: state }), acts));
    });
    box.replaceChildren(d.story_finished ? note('You finished the whole story. Well done, helper elf!', 'win') : note('Solve each chapter’s puzzle to unlock the next one.'), list);
  }
  async function readChapter(seq) {
    const out = $('#story-text');
    const r = await api(`story.php?segment=${seq}`);
    if (!r.ok) { out.replaceChildren(el('p', { className: 'err', textContent: r.error.message })); return; }
    out.replaceChildren(el('h3', { tabIndex: -1, textContent: `Chapter ${r.data.seq}: ${r.data.title}` }), el('p', { textContent: r.data.body }));
    out.firstChild.focus();
  }

  /* ---------- leaderboard ---------- */
  let boardInit = false;
  function initBoardForm() {
    if (boardInit) return; boardInit = true;
    $('#lb-size').replaceChildren(...SIZES.map(n => el('option', { value: n, textContent: sz(n), selected: n === 4 })));
    $('#lb-diff').replaceChildren(...[1, 2, 3, 4, 5].map(n => el('option', { value: n, textContent: `Level ${n}` })));
    $('#lb-assist').replaceChildren(el('option', { value: 0, textContent: 'Unassisted' }), el('option', { value: 1, textContent: 'With hints or previews' }));
    $('#lb-form').onchange = loadBoard;
    $('#lb-form').onsubmit = e => { e.preventDefault(); loadBoard(); };
  }
  async function loadBoard() {
    initBoardForm();
    const box = $('#lb-body'), u = ctx.user();
    if (u && !$('#lb-diff').dataset.touched) { $('#lb-diff').value = u.current_difficulty; $('#lb-diff').dataset.touched = '1'; }
    box.replaceChildren(note('Loading…'));
    const q = `board_size=${$('#lb-size').value}&difficulty=${$('#lb-diff').value}&assisted=${$('#lb-assist').value}&limit=10`;
    const r = await api(`leaderboard.php?${q}`);
    if (!r.ok) return failure(box, r, loadBoard);
    const f = r.data.filters, label = `${sz(f.board_size)}, level ${f.difficulty}, ${f.assisted ? 'with hints or previews' : 'unassisted'}`;
    if (!r.data.entries.length) return box.replaceChildren(note(`No completed runs for ${label} yet. Be the first!`));
    box.replaceChildren(
      table(`Fastest runs: ${label}`, ['Rank', 'Player', 'Time (m:ss)', 'Moves', 'Date'],
        r.data.entries.map(e => [String(e.rank), e.player, fmtMs(e.elapsed_ms), String(e.moves), fmtDate(e.completed_at)])),
      note(`Showing the top ${r.data.entries.length} of ${r.data.sample_size} completed runs. Ties are broken by fewer moves, then by who finished first. Boards, levels and assisted runs are never mixed.`));
  }

  /* ---------- statistics ---------- */
  async function loadStats() {
    const box = $('#stats-body');
    if (!ctx.user()) return loginPrompt(box, 'Log in to see your statistics. Practice puzzles are never recorded.');
    box.replaceChildren(note('Loading…'));
    const r = await api('progress.php');
    if (!r.ok) return r.status === 401 ? loginPrompt(box, 'Your session ended. Log in again to see your statistics.') : failure(box, r, loadStats);
    const d = r.data, p = d.profile, a = d.analytics, parts = [];
    parts.push(el('dl', { className: 'facts' },
      ...[['Level', `${p.current_difficulty} (${p.label})`], ['Completed runs', String(p.completed_runs)],
        ['Free hints per run', String(p.free_allowance_per_run.magic_hint)], ['Free previews per run', String(p.free_allowance_per_run.preview)],
        ['Saved magic hints', String(d.powerups.balance.magic_hint)], ['Saved previews', String(d.powerups.balance.preview)]]
        .map(([k, v]) => el('div', {}, el('dt', { textContent: k }), el('dd', { textContent: v })))));
    const st = a.run_status_counts;
    parts.push(note(`Runs started: ${(st.completed || 0) + (st.abandoned || 0) + (st.in_progress || 0)}. Completed ${st.completed || 0}, abandoned ${st.abandoned || 0}. Only completed runs are used below.`));
    parts.push(a.groups.length
      ? table('Your completed runs by board size, level and assistance', ['Board', 'Level', 'Assisted', 'Runs', 'Average time', 'Best time', 'Average moves'],
          a.groups.map(g => [sz(+g.board_size), String(g.difficulty), +g.assisted ? 'Yes' : 'No', String(g.runs), fmtMs(+g.avg_elapsed_ms), fmtMs(+g.best_elapsed_ms), String(g.avg_moves)]))
      : note('No completed runs yet. Solve a saved puzzle and your numbers will appear here.'));
    parts.push(el('h3', { textContent: 'Recent difficulty changes' }));
    parts.push(d.skill_history.length
      ? table('Latest completed runs and how they moved your level', ['Run', 'Performance', 'Level before', 'Level after', 'Date'],
          d.skill_history.map(s => [`#${s.session_id}`, `${Math.round(s.performance * 100)} / 100`, String(s.prior_difficulty), String(s.new_difficulty), fmtDate(s.at)]))
      : note('Nothing yet. Your level adapts after a few completed runs.'));
    parts.push(el('h3', { textContent: 'Gifts and festive theme' }));
    parts.push(d.inventory.length
      ? el('ul', {}, ...d.inventory.map(g => el('li', { textContent: `${g.name} (won ${fmtDate(g.awarded_at)})` })))
      : note('No gifts yet. Finish quickly on bigger boards, without hints, to win them.'));
    if (d.latest_theme) parts.push(note(`Latest festive theme: ${d.latest_theme.theme_key.replace('_', ' ')}, from a time ratio of ${d.latest_theme.input_ratio}.`));
    box.replaceChildren(...parts);
  }

  return { show, refresh: () => { if (current !== 'play') show(current, false); }, current: () => current };
}
