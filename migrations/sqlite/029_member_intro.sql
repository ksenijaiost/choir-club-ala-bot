ALTER TABLE users ADD COLUMN real_first_name TEXT NULL;
ALTER TABLE users ADD COLUMN real_last_name TEXT NULL;
ALTER TABLE users ADD COLUMN birth_day INTEGER NULL;
ALTER TABLE users ADD COLUMN birth_month INTEGER NULL;
ALTER TABLE users ADD COLUMN birth_year INTEGER NULL;
ALTER TABLE users ADD COLUMN about_text TEXT NULL;

CREATE TABLE IF NOT EXISTS user_profile_photos (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    telegram_file_id TEXT NOT NULL,
    position INTEGER NOT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    UNIQUE (user_id, position),
    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CHECK (position BETWEEN 1 AND 3)
);

CREATE TABLE IF NOT EXISTS user_intro_seen (
    viewer_user_id INTEGER NOT NULL,
    shown_user_id INTEGER NOT NULL,
    shown_at TEXT NOT NULL DEFAULT (datetime('now')),
    PRIMARY KEY (viewer_user_id, shown_user_id),
    FOREIGN KEY (viewer_user_id) REFERENCES users (id) ON DELETE CASCADE,
    FOREIGN KEY (shown_user_id) REFERENCES users (id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS user_intro_viewer_state (
    viewer_user_id INTEGER PRIMARY KEY,
    last_shown_user_id INTEGER NULL,
    all_complete_notice_shown INTEGER NOT NULL DEFAULT 0,
    updated_at TEXT NOT NULL DEFAULT (datetime('now')),
    FOREIGN KEY (viewer_user_id) REFERENCES users (id) ON DELETE CASCADE
);