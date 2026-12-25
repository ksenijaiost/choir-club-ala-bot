CREATE TABLE IF NOT EXISTS user_daily_meme_views (
    user_id INTEGER NOT NULL,
    view_date VARCHAR(10) NOT NULL,
    PRIMARY KEY (user_id, view_date),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

ALTER TABLE users ADD COLUMN intro_all_viewed_at TEXT NULL;
