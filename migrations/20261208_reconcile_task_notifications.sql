-- Reconciliation never queues another send. Actor snapshots survive user deletion;
-- the operational row (including this metadata) is cleared by Test Account refreshes.
ALTER TABLE notification_outbox
    ADD reconciled_at DATETIME NULL,
    ADD reconciled_by INT NULL,
    ADD reconciled_by_label VARCHAR(100) NOT NULL DEFAULT '',
    ADD reconciliation_outcome ENUM('accepted','unknown') NULL,
    ADD reconciliation_note VARCHAR(500) NOT NULL DEFAULT '';
