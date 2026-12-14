-- Novavix Academy — Phase 21 resume target per media block
--
-- A lesson can hold several videos. last_position only tells the player how far
-- the student got, not which clip that position belongs to, so every clip used
-- to resume at the same second. This column records the media key of the block
-- the student stopped in, and the player restores the server position there only.
-- Older rows keep an empty key and fall back to the first media block, which is
-- the behaviour they had before.
--
-- Applying this migration to a production database requires separate approval.

ALTER TABLE nv_lesson_progress
    ADD COLUMN media_key VARCHAR(64) NOT NULL DEFAULT '' AFTER position_seconds;
