ALTER TABLE users
    ADD COLUMN real_first_name VARCHAR(50) NULL,
    ADD COLUMN real_last_name VARCHAR(50) NULL,
    ADD COLUMN birth_day TINYINT UNSIGNED NULL,
    ADD COLUMN birth_month TINYINT UNSIGNED NULL,
    ADD COLUMN birth_year SMALLINT UNSIGNED NULL,
    ADD COLUMN about_text TEXT NULL;

CREATE TABLE IF NOT EXISTS user_profile_photos (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    telegram_file_id VARCHAR(255) NOT NULL,
    position TINYINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_user_profile_photo_position (user_id, position),
    CONSTRAINT fk_user_profile_photos_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT chk_user_profile_photo_position CHECK (position BETWEEN 1 AND 3)
);

CREATE TABLE IF NOT EXISTS user_intro_seen (
    viewer_user_id BIGINT UNSIGNED NOT NULL,
    shown_user_id BIGINT UNSIGNED NOT NULL,
    shown_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (viewer_user_id, shown_user_id),
    CONSTRAINT fk_user_intro_seen_viewer FOREIGN KEY (viewer_user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_user_intro_seen_shown FOREIGN KEY (shown_user_id) REFERENCES users (id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS user_intro_viewer_state (
    viewer_user_id BIGINT UNSIGNED NOT NULL,
    last_shown_user_id BIGINT UNSIGNED NULL,
    all_complete_notice_shown TINYINT(1) NOT NULL DEFAULT 0,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (viewer_user_id),
    CONSTRAINT fk_user_intro_viewer_state FOREIGN KEY (viewer_user_id) REFERENCES users (id) ON DELETE CASCADE
);