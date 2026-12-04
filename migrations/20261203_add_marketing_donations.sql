CREATE TABLE marketing_donations (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    contact_id INT UNSIGNED NOT NULL,
    donated_at DATETIME(6) NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    source VARCHAR(20) NOT NULL,
    actor_label VARCHAR(100) NOT NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    created_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    UNIQUE KEY uq_marketing_donation (contact_id, donated_at, amount),
    CONSTRAINT fk_marketing_donation_contact FOREIGN KEY (contact_id) REFERENCES marketing_contacts(id) ON DELETE CASCADE,
    CONSTRAINT chk_marketing_donation_amount CHECK (amount > 0)
);
