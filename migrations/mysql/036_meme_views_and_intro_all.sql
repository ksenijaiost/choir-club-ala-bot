CREATE TABLE IF NOT EXISTS user_daily_meme_views (
    user_id BIGINT UNSIGNED NOT NULL,
    view_date VARCHAR(10) NOT NULL,
    PRIMARY KEY (user_id, view_date),
    CONSTRAINT fk_user_daily_meme_views_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE users ADD COLUMN intro_all_viewed_at DATETIME NULL DEFAULT NULL;
