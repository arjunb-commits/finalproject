-- =====================================================================
-- Santa's Workshop Fifteen Puzzle : MySQL schema (MySQL 8.0.16+ for CHECK)
-- Run via the MySQL CLI on Codd:   mysql -u <user> -p <db> < sql/schema.sql
-- No credentials live in this file. Re-runnable: drops in FK-safe order.
-- =====================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS system_metrics, analytics_events, puzzle_popularity,
  user_story_progress, story_segments, powerup_ledger, powerup_balances,
  user_inventory, gifts, user_theme_selection, theme_rules, skill_history,
  game_sessions, puzzles, difficulty_levels, login_attempts,
  user_preferences, user_profiles, users;
SET FOREIGN_KEY_CHECKS = 1;

-- ---------------------------------------------------------------------
-- 1. USER MANAGEMENT (users, authentication, profiles, preferences)
-- ---------------------------------------------------------------------
CREATE TABLE users (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  username      VARCHAR(32)  NOT NULL,
  email         VARCHAR(254) NULL,
  password_hash VARCHAR(255) NOT NULL,            -- password_hash() output only
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_login_at TIMESTAMP    NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_username (username),
  UNIQUE KEY uq_users_email (email),
  CONSTRAINT ck_users_username CHECK (CHAR_LENGTH(username) BETWEEN 3 AND 32)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE login_attempts (                     -- basic brute-force throttling
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  username     VARCHAR(32) NOT NULL,
  succeeded    TINYINT(1)  NOT NULL,
  attempted_at TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_login_user_time (username, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- current_difficulty is the ONLY adaptive-state column. It changes solely
-- inside the completion transaction (see skill_history), never on timers
-- or screen events.
CREATE TABLE user_profiles (
  user_id            INT UNSIGNED NOT NULL,
  display_name       VARCHAR(40)  NOT NULL,
  current_difficulty TINYINT UNSIGNED NOT NULL DEFAULT 1,
  completed_runs     INT UNSIGNED NOT NULL DEFAULT 0,
  updated_at         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id),
  CONSTRAINT fk_profile_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT ck_profile_diff CHECK (current_difficulty BETWEEN 1 AND 5)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE user_preferences (
  user_id        INT UNSIGNED NOT NULL,
  theme_mode     ENUM('day','night','auto') NOT NULL DEFAULT 'auto',
  visual_mode    ENUM('snowy_village','gingerbread','northern_lights') NOT NULL DEFAULT 'snowy_village',
  preferred_size TINYINT UNSIGNED NOT NULL DEFAULT 4,
  audio_enabled  TINYINT(1) NOT NULL DEFAULT 0,   -- never auto-plays; user action required
  PRIMARY KEY (user_id),
  CONSTRAINT fk_pref_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT ck_pref_size CHECK (preferred_size IN (3,4,6,8,10))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- 2. DIFFICULTY CONFIGURATION (assistance allowances depend on difficulty)
-- ---------------------------------------------------------------------
CREATE TABLE difficulty_levels (
  level               TINYINT UNSIGNED NOT NULL,
  label               VARCHAR(24) NOT NULL,
  shuffle_per_tile    DECIMAL(4,2) NOT NULL,      -- scramble depth = ceil(this * tiles)
  slide_shuffle_ratio DECIMAL(3,2) NOT NULL,      -- share of row/column slides in shuffle
  par_sec_per_tile    DECIMAL(5,2) NOT NULL,      -- par time = this * tiles
  preview_allowance   TINYINT UNSIGNED NOT NULL,  -- previews per run
  hint_allowance      TINYINT UNSIGNED NOT NULL,  -- magic hints per run
  hint_seconds        TINYINT UNSIGNED NOT NULL,  -- how long a hint stays lit
  PRIMARY KEY (level)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- 3. PUZZLE STORAGE (configurations, difficulty ratings, solution paths)
-- ---------------------------------------------------------------------
CREATE TABLE puzzles (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  board_size      TINYINT UNSIGNED NOT NULL,
  visual_mode     ENUM('snowy_village','gingerbread','northern_lights') NOT NULL,
  difficulty      TINYINT UNSIGNED NOT NULL,
  seed            BIGINT UNSIGNED NOT NULL,       -- reproduces the exact board
  initial_state   JSON NOT NULL,                  -- tile array, 0 = blank
  shuffle_path    JSON NOT NULL,                  -- legal ops applied from solved
  solution_path   JSON NULL,                      -- reverse of shuffle_path
  solution_length SMALLINT UNSIGNED NOT NULL,
  created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_puzzle_repro (board_size, visual_mode, difficulty, seed),
  KEY ix_puzzle_lookup (board_size, difficulty),
  CONSTRAINT fk_puzzle_diff FOREIGN KEY (difficulty) REFERENCES difficulty_levels(level),
  CONSTRAINT ck_puzzle_size CHECK (board_size IN (3,4,6,8,10))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- 4. GAME SESSIONS (every run, with status)
-- run_token is server-generated (random_bytes) per run; UNIQUE(user_id, run_token) makes
-- completion idempotent: a replayed "complete" cannot create a 2nd record.
-- ---------------------------------------------------------------------
CREATE TABLE game_sessions (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id      INT UNSIGNED NOT NULL,
  puzzle_id    BIGINT UNSIGNED NOT NULL,
  run_token    CHAR(32) NOT NULL,
  board_size   TINYINT UNSIGNED NOT NULL,
  visual_mode  ENUM('snowy_village','gingerbread','northern_lights') NOT NULL,
  difficulty   TINYINT UNSIGNED NOT NULL,
  status       ENUM('in_progress','completed','abandoned') NOT NULL DEFAULT 'in_progress',
  started_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  ended_at     TIMESTAMP NULL,
  moves        INT UNSIGNED NOT NULL DEFAULT 0,
  elapsed_ms   INT UNSIGNED NULL,
  hints_used   TINYINT UNSIGNED NOT NULL DEFAULT 0,
  previews_used TINYINT UNSIGNED NOT NULL DEFAULT 0,
  assisted     TINYINT(1) NOT NULL DEFAULT 0,     -- ranks separately from unassisted
  PRIMARY KEY (id),
  UNIQUE KEY uq_run (user_id, run_token),
  KEY ix_sess_user_status (user_id, status, ended_at),
  -- deterministic ranking: time, then moves, then earliest id
  KEY ix_sess_rank (status, board_size, difficulty, assisted, elapsed_ms, moves, id),
  CONSTRAINT fk_sess_user   FOREIGN KEY (user_id)   REFERENCES users(id)   ON DELETE CASCADE,
  CONSTRAINT fk_sess_puzzle FOREIGN KEY (puzzle_id) REFERENCES puzzles(id),
  CONSTRAINT fk_sess_diff   FOREIGN KEY (difficulty) REFERENCES difficulty_levels(level),
  CONSTRAINT ck_sess_done CHECK (status <> 'completed' OR (elapsed_ms IS NOT NULL AND ended_at IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Adaptation inputs. A row exists ONLY for a completed session, inserted in the
-- same transaction that marks it completed. session_id UNIQUE = one per run.
-- Abandoned runs never get a row, so they cannot influence the estimate.
CREATE TABLE skill_history (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id          INT UNSIGNED NOT NULL,
  session_id       BIGINT UNSIGNED NOT NULL,
  prior_difficulty TINYINT UNSIGNED NOT NULL,
  performance      DECIMAL(5,4) NOT NULL,         -- 0..1 from time + move efficiency
  new_difficulty   TINYINT UNSIGNED NOT NULL,
  created_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_skill_session (session_id),
  KEY ix_skill_user_time (user_id, id),
  CONSTRAINT fk_skill_user FOREIGN KEY (user_id)    REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_skill_sess FOREIGN KEY (session_id) REFERENCES game_sessions(id) ON DELETE CASCADE,
  CONSTRAINT ck_skill_perf CHECK (performance BETWEEN 0 AND 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- G1. FESTIVE THEME SYSTEM (rule-driven, from recorded configuration)
-- ---------------------------------------------------------------------
CREATE TABLE theme_rules (
  id           TINYINT UNSIGNED NOT NULL AUTO_INCREMENT,
  theme_key    VARCHAR(24) NOT NULL,
  min_ratio    DECIMAL(4,3) NOT NULL,             -- inclusive lower bound of elapsed/par
  max_ratio    DECIMAL(4,3) NULL,                 -- exclusive upper bound; NULL = open
  PRIMARY KEY (id),
  UNIQUE KEY uq_theme_key (theme_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE user_theme_selection (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id     INT UNSIGNED NOT NULL,
  session_id  BIGINT UNSIGNED NOT NULL,
  rule_id     TINYINT UNSIGNED NOT NULL,
  input_ratio DECIMAL(6,4) NOT NULL,             -- the recorded input to the rule
  selected_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_theme_session (session_id),
  KEY ix_theme_user (user_id, id),
  CONSTRAINT fk_ts_user FOREIGN KEY (user_id)    REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_ts_sess FOREIGN KEY (session_id) REFERENCES game_sessions(id) ON DELETE CASCADE,
  CONSTRAINT fk_ts_rule FOREIGN KEY (rule_id)    REFERENCES theme_rules(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- G2. GIFT & REWARD SYSTEM (inventory; UNIQUE blocks duplicate awards)
-- ---------------------------------------------------------------------
CREATE TABLE gifts (
  id           SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
  code         VARCHAR(32) NOT NULL,
  name         VARCHAR(60) NOT NULL,
  min_size     TINYINT UNSIGNED NOT NULL,         -- qualifying board size or larger
  max_ratio    DECIMAL(4,3) NULL,                 -- qualifying elapsed/par ceiling, NULL = any
  unassisted_only TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uq_gift_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE user_inventory (
  user_id    INT UNSIGNED NOT NULL,
  gift_id    SMALLINT UNSIGNED NOT NULL,
  session_id BIGINT UNSIGNED NOT NULL,            -- run that earned it
  awarded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, gift_id),                 -- one of each gift per player
  KEY ix_inv_session (session_id),
  CONSTRAINT fk_inv_user FOREIGN KEY (user_id)    REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_inv_gift FOREIGN KEY (gift_id)    REFERENCES gifts(id),
  CONSTRAINT fk_inv_sess FOREIGN KEY (session_id) REFERENCES game_sessions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- G3. HOLIDAY MAGIC POWER-UPS (authoritative balance + auditable ledger)
-- ---------------------------------------------------------------------
CREATE TABLE powerup_balances (
  user_id      INT UNSIGNED NOT NULL,
  powerup_type ENUM('magic_hint','preview') NOT NULL,
  balance      INT UNSIGNED NOT NULL DEFAULT 0,   -- unsigned: cannot go negative
  updated_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, powerup_type),
  CONSTRAINT fk_pb_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE powerup_ledger (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id      INT UNSIGNED NOT NULL,
  powerup_type ENUM('magic_hint','preview') NOT NULL,
  delta        INT NOT NULL,                      -- +earn / -spend
  reason       ENUM('earn_completion','spend_use','reset_grant') NOT NULL,
  session_id   BIGINT UNSIGNED NULL,              -- run the earn/use belongs to
  earn_session_id BIGINT UNSIGNED NULL,           -- set ONLY on earn rows (see unique key)
  created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  -- a run earns each power-up type at most once; spend rows leave earn_session_id NULL,
  -- so many uses in one run are allowed but a replayed completion cannot earn twice
  UNIQUE KEY uq_ledger_earn (earn_session_id, powerup_type),
  KEY ix_ledger_user (user_id, id),
  CONSTRAINT fk_pl_user FOREIGN KEY (user_id)    REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_pl_sess FOREIGN KEY (session_id) REFERENCES game_sessions(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- G4. CHRISTMAS STORY MODE (ordered segments, resumable progress)
-- ---------------------------------------------------------------------
CREATE TABLE story_segments (
  id            TINYINT UNSIGNED NOT NULL AUTO_INCREMENT,
  seq           TINYINT UNSIGNED NOT NULL,
  title         VARCHAR(80) NOT NULL,
  body          TEXT NOT NULL,
  required_size TINYINT UNSIGNED NOT NULL,        -- puzzle that unlocks the NEXT segment
  PRIMARY KEY (id),
  UNIQUE KEY uq_story_seq (seq)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE user_story_progress (
  user_id             INT UNSIGNED NOT NULL,
  segment_id          TINYINT UNSIGNED NOT NULL,
  unlocked_at         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  unlocked_by_session BIGINT UNSIGNED NULL,       -- NULL for segment 1 (granted at signup)
  PRIMARY KEY (user_id, segment_id),
  CONSTRAINT fk_sp_user FOREIGN KEY (user_id)    REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_sp_seg  FOREIGN KEY (segment_id) REFERENCES story_segments(id),
  CONSTRAINT fk_sp_sess FOREIGN KEY (unlocked_by_session) REFERENCES game_sessions(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Story runs: a session may be played for a story segment (NULL = ordinary run).
-- Added here because story_segments is created after game_sessions.
ALTER TABLE game_sessions
  ADD COLUMN story_segment_id TINYINT UNSIGNED NULL AFTER assisted,
  ADD KEY ix_sess_story (user_id, story_segment_id, status),
  ADD CONSTRAINT fk_sess_story FOREIGN KEY (story_segment_id) REFERENCES story_segments(id);

-- ---------------------------------------------------------------------
-- 5. ANALYTICS (behavior, puzzle popularity, system performance)
-- ---------------------------------------------------------------------
CREATE TABLE analytics_events (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id    INT UNSIGNED NULL,
  session_id BIGINT UNSIGNED NULL,
  event_type VARCHAR(32) NOT NULL,                -- e.g. run_start, hint_used, run_abandon
  payload    JSON NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_evt_type_time (event_type, created_at),
  KEY ix_evt_user (user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE puzzle_popularity (
  board_size       TINYINT UNSIGNED NOT NULL,
  visual_mode      ENUM('snowy_village','gingerbread','northern_lights') NOT NULL,
  difficulty       TINYINT UNSIGNED NOT NULL,
  plays            INT UNSIGNED NOT NULL DEFAULT 0,
  completions      INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (board_size, visual_mode, difficulty)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE system_metrics (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  endpoint    VARCHAR(48) NOT NULL,
  http_status SMALLINT UNSIGNED NOT NULL,
  duration_ms INT UNSIGNED NOT NULL,
  recorded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_metric_endpoint (endpoint, recorded_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- =====================================================================
-- SEED DATA (configuration only; no user data)
-- =====================================================================
INSERT INTO difficulty_levels
 (level,label,shuffle_per_tile,slide_shuffle_ratio,par_sec_per_tile,preview_allowance,hint_allowance,hint_seconds) VALUES
 (1,'Cozy Elf',     2.00,0.10,6.00,3,3,6),
 (2,'Helper Elf',   3.00,0.20,5.00,2,3,5),
 (3,'Toymaker',     4.00,0.30,4.00,2,2,4),
 (4,'Head Elf',     5.00,0.40,3.00,1,1,3),
 (5,'Santa''s Pick',6.00,0.50,2.50,1,0,0);

-- Ratio = elapsed / par. Lower is faster. Lower bound inclusive, upper exclusive.
INSERT INTO theme_rules (theme_key,min_ratio,max_ratio) VALUES
 ('aurora_gold', 0.000, 0.750),
 ('candy_cane',  0.750, 1.250),
 ('frosty_blue', 1.250, NULL);

INSERT INTO gifts (code,name,min_size,max_ratio,unassisted_only) VALUES
 ('first_ornament','First Ornament',3,NULL,0),
 ('silver_bell','Silver Bell',4,1.000,0),
 ('golden_star','Golden Star',6,1.000,1);

INSERT INTO story_segments (seq,title,body,required_size) VALUES
 (1,'The Missing Toys','On Christmas Eve, the elves discover the toy sleigh is missing its last gift tags...',3),
 (2,'The Frozen Workshop','A blizzard has locked the workshop gears. Piece the frozen map together to find the thaw...',4),
 (3,'Rudolph''s Signal','Rudolph''s nose flickers. Only a rebuilt star chart can guide him home...',6),
 (4,'Home by Dawn','The sleigh lifts off. One final puzzle opens the sky road home...',8);
