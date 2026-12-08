ALTER TABLE users ADD COLUMN excluded_at TEXT NULL;

PRAGMA foreign_keys = OFF;

CREATE TABLE users_new (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    telegram_id INTEGER NOT NULL,
    display_name TEXT NOT NULL DEFAULT '',
    voice_part TEXT NULL,
    role TEXT NOT NULL DEFAULT 'member',
    status TEXT NOT NULL DEFAULT 'pending',
    consecutive_unexcused INTEGER NOT NULL DEFAULT 0,
    telegram_username TEXT NULL,
    material_notifications_enabled INTEGER NOT NULL DEFAULT 1,
    attendance_streak INTEGER NOT NULL DEFAULT 0,
    attendance_streak_best INTEGER NOT NULL DEFAULT 0,
    real_first_name TEXT NULL,
    real_last_name TEXT NULL,
    birth_day INTEGER NULL,
    birth_month INTEGER NULL,
    birth_year INTEGER NULL,
    about_text TEXT NULL,
    bot_blocked_at TEXT NULL,
    excluded_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now')),
    UNIQUE (telegram_id),
    CHECK (role IN ('member', 'admin', 'conductor', 'owner')),
    CHECK (status IN ('pending', 'active', 'blocked', 'rejected', 'excluded')),
    CHECK (
        voice_part IS NULL OR voice_part IN (
            'soprano_1', 'soprano_2', 'alto_1', 'alto_2', 'tenor', 'baritone', 'bass'
        )
    )
);

INSERT INTO users_new (
    id, telegram_id, display_name, voice_part, role, status, consecutive_unexcused,
    telegram_username, material_notifications_enabled, attendance_streak, attendance_streak_best,
    real_first_name, real_last_name, birth_day, birth_month, birth_year, about_text,
    bot_blocked_at, excluded_at, created_at, updated_at
)
SELECT
    id, telegram_id, display_name, voice_part, role, status, consecutive_unexcused,
    telegram_username, material_notifications_enabled, attendance_streak, attendance_streak_best,
    real_first_name, real_last_name, birth_day, birth_month, birth_year, about_text,
    bot_blocked_at, excluded_at, created_at, updated_at
FROM users;

DROP TABLE users;

ALTER TABLE users_new RENAME TO users;

CREATE TABLE IF NOT EXISTS member_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    target_user_id INTEGER NULL,
    actor_user_id INTEGER NULL,
    action TEXT NOT NULL,
    target_telegram_id INTEGER NULL,
    target_display_name TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    FOREIGN KEY (target_user_id) REFERENCES users (id) ON DELETE SET NULL,
    FOREIGN KEY (actor_user_id) REFERENCES users (id) ON DELETE SET NULL,
    CHECK (action IN ('exclude', 'restore', 'delete_full'))
);

CREATE INDEX IF NOT EXISTS idx_member_events_created ON member_events (created_at);
CREATE INDEX IF NOT EXISTS idx_member_events_target ON member_events (target_user_id, created_at);

PRAGMA foreign_keys = ON;