ALTER TABLE grocery_items
    ADD COLUMN staple_repeat_every SMALLINT UNSIGNED NULL AFTER completed_at,
    ADD COLUMN staple_repeat_unit ENUM('days', 'weeks') NULL AFTER staple_repeat_every,
    ADD INDEX idx_items_staple_repeat (group_id, is_staple, is_completed, completed_at);
