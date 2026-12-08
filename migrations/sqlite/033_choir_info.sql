CREATE TABLE IF NOT EXISTS choir_info (
    id INTEGER NOT NULL DEFAULT 1 PRIMARY KEY CHECK (id = 1),
    history_text TEXT NULL,
    history_photo_file_id TEXT NULL,
    updated_by_user_id INTEGER NULL,
    updated_at TEXT NOT NULL DEFAULT (datetime('now')),
    FOREIGN KEY (updated_by_user_id) REFERENCES users (id) ON DELETE SET NULL
);

INSERT OR IGNORE INTO choir_info (id) VALUES (1);

CREATE TABLE IF NOT EXISTS choir_facts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    fact_text TEXT NOT NULL,
    created_by_user_id INTEGER NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now')),
    FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON DELETE SET NULL
);

CREATE INDEX IF NOT EXISTS idx_choir_facts_created ON choir_facts (created_at);

CREATE TABLE IF NOT EXISTS choir_fact_seen (
    viewer_user_id INTEGER NOT NULL,
    fact_id INTEGER NOT NULL,
    shown_at TEXT NOT NULL DEFAULT (datetime('now')),
    PRIMARY KEY (viewer_user_id, fact_id),
    FOREIGN KEY (viewer_user_id) REFERENCES users (id) ON DELETE CASCADE,
    FOREIGN KEY (fact_id) REFERENCES choir_facts (id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_choir_fact_seen_fact ON choir_fact_seen (fact_id);