-- used_by is a historical label, not proof of identity. Leave legacy rows
-- unassigned; a username may have changed hands or be a purchase marker.
ALTER TABLE invite_codes
    ADD COLUMN recipient_user_id INT UNSIGNED NULL,
    ADD INDEX invite_recipient_status (recipient_user_id, status),
    ALGORITHM=INPLACE, LOCK=NONE;
