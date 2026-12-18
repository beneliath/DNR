-- Keep only the category. Manual, imported and older gifts may have no method.
ALTER TABLE marketing_subsplash_gifts
    ADD COLUMN payment_method VARCHAR(12) NULL;

ALTER TABLE marketing_donations
    ADD COLUMN payment_method VARCHAR(12) NULL;
