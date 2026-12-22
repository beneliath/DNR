-- Subsplash's recurring relationship identifies a plan across successful gifts,
-- even when the donor has several plans or changes the amount.
ALTER TABLE marketing_subsplash_gifts
    ADD COLUMN recurring_id CHAR(36) NULL;

ALTER TABLE marketing_donations
    ADD COLUMN recurring_id CHAR(36) NULL,
    ADD INDEX ix_giving_recurring (recurring_id, donated_at, id);
