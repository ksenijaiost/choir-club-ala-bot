DELETE FROM rehearsals WHERE starts_at >= '2026-12-25 00:00:00';

UPDATE users u
INNER JOIN user_intro_viewer_state s ON s.viewer_user_id = u.id
SET u.intro_all_viewed_at = CURRENT_TIMESTAMP
WHERE u.intro_all_viewed_at IS NULL
  AND s.all_complete_notice_shown = 1;
