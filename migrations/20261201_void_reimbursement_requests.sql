ALTER TABLE reimbursement_requests
    MODIFY status ENUM('draft','submitted','voided') NOT NULL DEFAULT 'draft',
    ADD COLUMN voided_at DATETIME NULL,
    ADD COLUMN voided_by INT NULL,
    ADD COLUMN voided_by_label VARCHAR(160) NULL,
    ADD COLUMN void_reason VARCHAR(1000) NULL,
    ADD COLUMN void_expense_count INT UNSIGNED NULL,
    ADD COLUMN void_receipt_count INT UNSIGNED NULL,
    ADD COLUMN void_total_cents BIGINT UNSIGNED NULL;

-- Compact historical records outlive the 365-day original-email recovery window.
-- They are encrypted by the application, just like the original snapshots.
ALTER TABLE reimbursement_submissions
    ADD COLUMN record_ciphertext MEDIUMTEXT NULL,
    ADD COLUMN void_notice_ciphertext MEDIUMTEXT NULL;

ALTER TABLE reimbursement_email_deliveries
    ADD COLUMN message_kind ENUM('submission','void') NOT NULL DEFAULT 'submission',
    MODIFY attachment_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    DROP INDEX uq_reimbursement_delivery,
    ADD UNIQUE KEY uq_reimbursement_delivery (request_hash, recipient_hash, message_kind);
