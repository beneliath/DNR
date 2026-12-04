CREATE TABLE marketing_subsplash_settings (
 audience_id INT UNSIGNED PRIMARY KEY,
 org_key VARCHAR(8) NOT NULL DEFAULT '',
 client_id VARCHAR(36) NOT NULL DEFAULT '',
 credential_ciphertext TEXT NULL,
 enabled BOOLEAN NOT NULL DEFAULT FALSE,
 interval_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 60,
 version INT UNSIGNED NOT NULL DEFAULT 1,
 FOREIGN KEY (audience_id) REFERENCES marketing_audiences(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Operational progress is separate from configuration so demo restores can clear it.
CREATE TABLE marketing_subsplash_state (
 audience_id INT UNSIGNED PRIMARY KEY,
 managed BOOLEAN NOT NULL DEFAULT FALSE,
 phase VARCHAR(16) NOT NULL DEFAULT 'idle',
 run_key CHAR(32) NULL,
 page_number INT UNSIGNED NOT NULL DEFAULT 1,
 expected_total INT UNSIGNED NULL,
 first_total INT UNSIGNED NOT NULL DEFAULT 0,
 started_at DATETIME NULL,
 next_run_at DATETIME NULL,
 last_success_at DATETIME NULL,
 last_test_at DATETIME NULL,
 last_error VARCHAR(240) NOT NULL DEFAULT '',
 failures INT UNSIGNED NOT NULL DEFAULT 0,
 backup_json JSON NULL,
 stats_json JSON NULL,
 FOREIGN KEY (audience_id) REFERENCES marketing_audiences(id) ON DELETE CASCADE,
 INDEX ix_subsplash_due (next_run_at)
) ENGINE=InnoDB;

CREATE TABLE marketing_subsplash_profiles (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 audience_id INT UNSIGNED NOT NULL,
 remote_id CHAR(36) NOT NULL,
 contact_id INT UNSIGNED NULL,
 linked_at DATETIME NULL,
 run_key CHAR(32) NOT NULL,
 profile_ciphertext TEXT NULL,
 reason VARCHAR(160) NOT NULL DEFAULT '',
 UNIQUE KEY uq_subsplash_profile (audience_id,remote_id),
 FOREIGN KEY (audience_id) REFERENCES marketing_audiences(id) ON DELETE CASCADE,
 FOREIGN KEY (contact_id) REFERENCES marketing_contacts(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE marketing_subsplash_gifts (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 audience_id INT UNSIGNED NOT NULL,
 run_key CHAR(32) NOT NULL,
 remote_id CHAR(36) NOT NULL,
 profile_id CHAR(36) NULL,
 donated_at DATETIME(6) NULL,
 amount DECIMAL(12,2) NULL,
 source_status VARCHAR(24) NOT NULL,
 reason VARCHAR(160) NOT NULL DEFAULT '',
 UNIQUE KEY uq_subsplash_gift (audience_id,run_key,remote_id),
 INDEX ix_subsplash_gift_profile (audience_id,run_key,profile_id),
 FOREIGN KEY (audience_id) REFERENCES marketing_audiences(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Subsplash IDs distinguish legitimate gifts with identical amounts/timestamps.
-- Manual/import writes still deduplicate under the connection row lock.
ALTER TABLE marketing_donations DROP INDEX uq_marketing_donation,
 ADD INDEX ix_marketing_donation (contact_id,donated_at,amount),
 ADD COLUMN subsplash_id CHAR(36) NULL,
 ADD UNIQUE KEY uq_marketing_subsplash_donation (contact_id,subsplash_id);
