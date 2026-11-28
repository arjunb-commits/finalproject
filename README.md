# Santa's Workshop Fifteen Puzzle

Project 3 · Version: **Santa's Workshop** · Track: **Undergraduate** · Team: 1 student

Stack: JavaScript / HTML5 / CSS3 front end, PHP 7.4+ API, MySQL on the Codd server.

## Layout

```
api/        PHP endpoints (register, login, logout, me, preferences, run_start, run_complete, run_abandon,
            use_powerup, story, progress, leaderboard)
index.html, css/, js/   front end: puzzle, story, leaderboard and statistics screens (app.js, views.js, api.js, engine.js, art.js, audio.js)
api/lib/    bootstrap.php (JSON contract, validation, DB, sessions), game.php (pure game logic)
sql/        schema.sql
tests/      run_tests.php (game logic, no DB), e2e.php (HTTP -> PHP -> MySQL)
```

## Tests

```
php tests/run_tests.php                       # game logic, no database needed
DB_HOST=... DB_NAME=... DB_USER=... DB_PASS=... \
  php -S 127.0.0.1:8080 -t .                  # in one terminal
php tests/e2e.php                             # in another; same DB_* variables
```

The e2e test uses synthetic users. The outage drill (F1) is app-scoped: creating `api/.simulate_db_down` makes the API answer `503 database_unavailable`; deleting it restores service. No shared Codd service is touched.

## API contract

Success: `{"ok":true,"data":{...}}`. Failure: `{"ok":false,"error":{"code","message","details"?}}`.
POST bodies must be JSON with `Content-Type: application/json`. Statuses used: 200, 201, 400 (malformed JSON), 401, 404, 405, 409, 413, 415, 422, 429, 500, 503 (database unavailable), 504 (database timeout).

## Undergraduate feature rules (server-owned)

- **Theme (G1):** ratio = elapsed time / par time for the run. `theme_rules` rows give the ranges; a lower bound is inclusive and an upper bound exclusive (exactly 0.75 -> `candy_cane`). The input ratio is stored with the selection.
- **Gifts (G2):** a gift qualifies by board size, optional speed ceiling (inclusive) and an unassisted-only flag. The inventory primary key makes a second award impossible.
- **Power-ups (G3):** each run gets the difficulty's *free* allowance of hints and previews, which resets with every new run. After that, one *earned* power-up is spent from the persistent balance. If neither is left the server answers 409 `powerup_exhausted`. An unassisted completion earns 1 magic hint; completing a 4x4 or larger board earns 1 preview. The client never reports its own usage.
- **Story (G4):** segment 1 is unlocked at signup. Completing a story run on a segment's required board size unlocks the next segment. A locked segment's text and puzzle are refused with 403.

## Design notes (architecture anchor)

- The **server owns difficulty and boards**. `run_start.php` reads the player's difficulty, generates a solvable board, and stores it with its solution path.
- A move is "move the blank to a cell in its row or column"; tiles in between slide toward it. Distance 1 is an ordinary slide, distance 2 or more is a row/column slide. A chain equals several ordinary slides, so solvability is preserved.
- **Completion boundary:** `api/run_complete.php` is the only code that writes `skill_history` or changes `user_profiles.current_difficulty`, in one transaction. The server replays the submitted move log; a "solved" flag from the client is never trusted.
- **Adaptation rule** (`next_difficulty()` in `api/lib/game.php`): after 3 completed runs all played at the current level, average performance >= 0.75 raises difficulty by one, <= 0.35 lowers it by one, otherwise it holds (clamped 1 to 5). Abandoned runs never write `skill_history`, so they cannot affect it.

## Feature evidence table

Format: rubric ID / feature -> trigger -> state owner and readback -> failure case -> test -> source.

| Rubric ID / feature | Trigger | State owner and readback | Failure case | Test | Source |
|---|---|---|---|---|---|
| B1 legal moves | player clicks a tile | `apply_blank_move()`; board array before/after | diagonal / blank / out-of-range move leaves board unchanged | `tests/run_tests.php` | `api/lib/game.php` |
| B2 solvable shuffle | `run_start.php` | `generate_puzzle()`, `is_solvable()`; seed reproduces board | n/a (solvable by construction) | `tests/run_tests.php` (all 5 sizes, 15 seeds) | `api/lib/game.php` |
| C1/C2 adaptation anchor | `run_complete.php` | `skill_history`, `user_profiles.current_difficulty` read from MySQL | abandoned 4th run adds no row | `tests/e2e.php` | `api/run_complete.php`, `api/lib/game.php` |
| D2 validation | any POST | `v_*` validators | malformed JSON, wrong types, illegal log, implausible time | `tests/e2e.php` | `api/lib/bootstrap.php` |
| D3 failure paths | DB outage drill | consistent JSON errors | 503 / 504 / 500 distinct, no secrets | `tests/e2e.php` | `api/lib/bootstrap.php` |
| E2 ranking | `leaderboard.php` | `game_sessions` ordered by time, moves, id | missing filters rejected; sizes/difficulty/assisted never mixed | `tests/e2e.php` | `api/leaderboard.php` |
| E3 integrity | completion | transaction; `UNIQUE(user_id, run_token)` | replayed completion -> 409, no second row | `tests/e2e.php` | `api/run_complete.php`, `sql/schema.sql` |
| G1 theme system | finish a run (`run_complete.php`) | `theme_rules` (recorded config) + `user_theme_selection` (stores the input ratio); read back via `progress.php` | boundary 0.7499 / 0.7500 / 1.2500 in unit tests | `tests/run_tests.php`, `tests/e2e.php` | `api/lib/game.php` `select_theme_rule()`, `api/run_complete.php` |
| G2 gift rewards | qualifying completion | `user_inventory` with `PRIMARY KEY(user_id, gift_id)`; read back via `progress.php` | repeat completion awards nothing, one row only | `tests/e2e.php` | `api/lib/game.php` `qualifying_gifts()`, `api/run_complete.php` |
| G3 power-ups | `use_powerup.php`; earn at completion | `game_sessions.hints_used/previews_used` (per run), `powerup_balances` + `powerup_ledger`; read back via `progress.php` | free allowance used up and balance 0 -> 409 `powerup_exhausted`, nothing changes; illegal log consumes nothing | `tests/e2e.php`, `tests/run_tests.php` | `api/use_powerup.php`, `api/lib/game.php` `next_hint()` |
| Reset button | player presses Reset puzzle | `state.initial` in `js/app.js`; board, move log and timer restored, no server completion call | hints/previews already used on a saved run stay counted by the server | manual demo | `js/app.js` `reset()` |
| Saved preferences | change theme, size, picture or music; log in again | `user_preferences` via `api/preferences.php`; read back on login | invalid values and unknown fields -> 422, nothing changed | `tests/e2e.php` | `api/preferences.php`, `js/app.js` |
| Offline fallback | server unreachable or database down | `net` state in `js/api.js`; banner, practice puzzle, retry of the save | result "not saved" with a retry button; replay -> 409, no second record | manual demo (block `api/` in dev tools) | `js/api.js`, `js/app.js` `saveRun()` |
| Victory effects / reduced motion | puzzle solved | `celebrate()` in `js/app.js` | reduced motion on -> still highlight, no moving particles | manual demo | `js/app.js`, `css/style.css` |
| G4 story mode | `run_start.php` with `story_segment`, then complete | `user_story_progress`; resume via `story.php` | locked segment -> 403, progress and sessions unchanged | `tests/e2e.php` | `api/run_start.php`, `api/run_complete.php`, `api/story.php` |

## Implemented features

**Implemented (backend):** schema, authentication, run start / complete / abandon, adaptation rule, leaderboard, outage drill, the four undergraduate features (theme rule, gift inventory, power-ups with server-owned allowance, story mode), progress/analytics read-back, unit and e2e tests.
**Front end:** puzzle screen (three picture modes, five board sizes, chain slides, keyboard play, timer, hints, previews, Reset, music, day/night), story, leaderboard and statistics screens, victory effects, offline fallback.
