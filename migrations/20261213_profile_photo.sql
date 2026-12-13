-- Select the SharedCart database in phpMyAdmin before running this block.
-- Run once, BEFORE deploying the new profile and groups API routes.
ALTER TABLE users ADD COLUMN profile_image_path VARCHAR(64) NULL DEFAULT NULL;
-- No user data is changed; existing accounts show the default profile icon.
