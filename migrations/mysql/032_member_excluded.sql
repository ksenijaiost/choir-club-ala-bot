ALTER TABLE users
    ADD COLUMN excluded_at DATETIME NULL;

ALTER TABLE users DROP CONSTRAINT chk_users_status;

ALTER TABLE users ADD CONSTRAINT chk_users_status CHECK (
    status IN ('pending', 'active', 'blocked', 'rejected', 'excluded')
);

CREATE TABLE IF NOT EXISTS member_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    target_user_id BIGINT UNSIGNED NULL,
    actor_user_id BIGINT UNSIGNED NULL,
    action VARCHAR(16) NOT NULL,
    target_telegram_id BIGINT NULL,
    target_display_name VARCHAR(255) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_member_events_created (created_at),
    KEY idx_member_events_target (target_user_id, created_at),
    CONSTRAINT fk_member_events_target FOREIGN KEY (target_user_id) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_member_events_actor FOREIGN KEY (actor_user_id) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT chk_member_events_action CHECK (action IN ('exclude', 'restore', 'delete_full'))
);