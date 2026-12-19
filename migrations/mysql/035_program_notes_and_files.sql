ALTER TABLE programs
    ADD COLUMN notes TEXT NULL;

CREATE TABLE IF NOT EXISTS program_files (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    program_id BIGINT UNSIGNED NOT NULL,
    media_type VARCHAR(16) NOT NULL,
    file_id VARCHAR(255) NOT NULL,
    file_name VARCHAR(255) NULL,
    caption TEXT NULL,
    position INT NOT NULL DEFAULT 0,
    uploaded_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_program_files_program (program_id, position, id),
    CONSTRAINT fk_program_files_program FOREIGN KEY (program_id) REFERENCES programs (id) ON DELETE CASCADE,
    CONSTRAINT fk_program_files_uploaded_by FOREIGN KEY (uploaded_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;