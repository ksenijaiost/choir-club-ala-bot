CREATE TABLE IF NOT EXISTS choir_info (
    id TINYINT UNSIGNED NOT NULL DEFAULT 1,
    history_text MEDIUMTEXT NULL,
    history_photo_file_id VARCHAR(255) NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    CONSTRAINT chk_choir_info_single CHECK (id = 1),
    CONSTRAINT fk_choir_info_updated_by FOREIGN KEY (updated_by_user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO choir_info (id) VALUES (1);

CREATE TABLE IF NOT EXISTS choir_facts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    fact_text TEXT NOT NULL,
    created_by_user_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_choir_facts_created (created_at),
    CONSTRAINT fk_choir_facts_created_by FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS choir_fact_seen (
    viewer_user_id BIGINT UNSIGNED NOT NULL,
    fact_id BIGINT UNSIGNED NOT NULL,
    shown_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (viewer_user_id, fact_id),
    KEY idx_choir_fact_seen_fact (fact_id),
    CONSTRAINT fk_choir_fact_seen_viewer FOREIGN KEY (viewer_user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_choir_fact_seen_fact FOREIGN KEY (fact_id) REFERENCES choir_facts (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;