ALTER TABLE threads
    ADD COLUMN external_id VARCHAR(128) NULL AFTER tags,
    ADD UNIQUE KEY threads_external_id_unique (external_id);
