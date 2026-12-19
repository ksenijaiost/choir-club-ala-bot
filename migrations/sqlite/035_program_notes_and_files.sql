ALTER TABLE programs
    ADD COLUMN notes TEXT NULL;

CREATE TABLE IF NOT EXISTS program_files (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    program_id INTEGER NOT NULL,
    media_type TEXT NOT NULL,
    file_id TEXT NOT NULL,
    file_name TEXT NULL,
    caption TEXT NULL,
    position INTEGER NOT NULL DEFAULT 0,
    uploaded_by INTEGER NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (program_id) REFERENCES programs (id) ON DELETE CASCADE,
    FOREIGN KEY (uploaded_by) REFERENCES users (id) ON DELETE SET NULL
);

CREATE INDEX IF NOT EXISTS idx_program_files_program ON program_files (program_id, position, id);