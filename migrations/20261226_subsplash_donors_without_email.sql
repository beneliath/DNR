-- Subsplash identifies these donors by profile ID. The existing per-audience
-- unique key still protects every real email while allowing distinct NULLs.
ALTER TABLE marketing_contacts
    MODIFY email VARCHAR(254) NULL,
    MODIFY email_status ENUM('non-subscribed','subscribed','unsubscribed','pending','cleaned','no_email_address') NOT NULL DEFAULT 'non-subscribed',
    ADD CONSTRAINT chk_marketing_contact_email_status CHECK ((email IS NULL) = (email_status='no_email_address'));
