ALTER TABLE programs
    ADD COLUMN first_notified_at TEXT NULL;

UPDATE programs
SET first_notified_at = created_at
WHERE notified_at IS NOT NULL
  AND first_notified_at IS NULL;