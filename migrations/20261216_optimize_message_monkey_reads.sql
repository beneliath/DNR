-- Link filter choices only need click events within the current audience.
ALTER TABLE marketing_message_events
    ADD INDEX idx_marketing_message_event_type (audience_id, event_type);

-- Restrict opt-outs and notification history by type and time before reading JSON.
ALTER TABLE marketing_contact_events
    ADD INDEX idx_marketing_contact_event_time (event_type, created_at, contact_id);

-- Cover accepted receipts for each delivery without reading encrypted message contexts.
-- InnoDB includes the recipient primary key in secondary indexes.
ALTER TABLE marketing_campaign_recipients
    ADD INDEX idx_marketing_recipient_accepted (audience_id, state, delivery_id, accepted_at, contact_id);
