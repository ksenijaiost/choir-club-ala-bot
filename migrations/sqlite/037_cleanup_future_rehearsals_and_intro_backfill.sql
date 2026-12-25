DELETE FROM rehearsals WHERE starts_at >= '2026-12-25 00:00:00';

UPDATE users
SET intro_all_viewed_at = CURRENT_TIMESTAMP
WHERE intro_all_viewed_at IS NULL
  AND id IN (
    SELECT viewer_user_id FROM user_intro_viewer_state WHERE all_complete_notice_shown = 1
  );
