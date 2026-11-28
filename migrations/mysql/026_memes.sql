CREATE TABLE IF NOT EXISTS memes (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    situation VARCHAR(32) NOT NULL,
    file_id VARCHAR(255) NOT NULL,
    file_unique_id VARCHAR(255) NOT NULL,
    media_type VARCHAR(16) NOT NULL,
    created_by_user_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_memes_situation (situation),
    CONSTRAINT fk_memes_creator FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT chk_memes_media_type CHECK (media_type IN ('photo', 'animation'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;