CREATE TABLE IF NOT EXISTS user_daily_meme (
    user_id INTEGER NOT NULL,
    meme_date TEXT NOT NULL,
    meme_id INTEGER NOT NULL,
    PRIMARY KEY (user_id, meme_date),
    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    FOREIGN KEY (meme_id) REFERENCES memes (id) ON DELETE CASCADE
);