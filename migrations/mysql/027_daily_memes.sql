CREATE TABLE IF NOT EXISTS user_daily_meme (
    user_id BIGINT UNSIGNED NOT NULL,
    meme_date DATE NOT NULL,
    meme_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (user_id, meme_date),
    CONSTRAINT fk_user_daily_meme_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_user_daily_meme_meme FOREIGN KEY (meme_id) REFERENCES memes (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;