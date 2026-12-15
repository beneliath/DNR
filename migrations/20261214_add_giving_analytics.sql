-- Retain net amounts in amount, including for manual and legacy gifts.
ALTER TABLE marketing_subsplash_gifts
 ADD COLUMN gross_cents BIGINT UNSIGNED NULL,
 ADD COLUMN fee_cents BIGINT UNSIGNED NULL,
 ADD COLUMN frequency VARCHAR(12) NULL,
 ADD COLUMN designations JSON NULL;

ALTER TABLE marketing_donations
 ADD COLUMN gross_cents BIGINT UNSIGNED NULL,
 ADD COLUMN fee_cents BIGINT UNSIGNED NULL,
 ADD COLUMN frequency VARCHAR(12) NULL,
 ADD COLUMN designations JSON NULL,
 ADD INDEX ix_giving_date (donated_at,contact_id);

CREATE TABLE marketing_giving_funds (
 audience_id INT UNSIGNED NOT NULL,
 run_key CHAR(32) NOT NULL,
 remote_id CHAR(36) NOT NULL,
 label VARCHAR(255) NOT NULL,
 parent_id CHAR(36) NULL,
 published BOOLEAN NOT NULL DEFAULT FALSE,
 PRIMARY KEY (audience_id,run_key,remote_id),
 INDEX ix_published_fund (audience_id,published,remote_id),
 FOREIGN KEY (audience_id) REFERENCES marketing_audiences(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE marketing_giving_schedules (
 audience_id INT UNSIGNED NOT NULL,
 run_key CHAR(32) NOT NULL,
 remote_id CHAR(36) NOT NULL,
 profile_id CHAR(36) NULL,
 contact_id INT UNSIGNED NULL,
 status VARCHAR(12) NOT NULL,
 amount_cents BIGINT UNSIGNED NULL,
 previous_cents BIGINT UNSIGNED NULL,
 changed_at DATETIME NULL,
 cadence VARCHAR(150) NOT NULL,
 started_at DATETIME NULL,
 next_at DATETIME NULL,
 designations JSON NULL,
 published BOOLEAN NOT NULL DEFAULT FALSE,
 fresh BOOLEAN NOT NULL DEFAULT TRUE,
 PRIMARY KEY (audience_id,run_key,remote_id),
 INDEX ix_schedule_contact (contact_id,published,fresh,status),
 INDEX ix_published_schedule (audience_id,published,remote_id),
 FOREIGN KEY (audience_id) REFERENCES marketing_audiences(id) ON DELETE CASCADE,
 FOREIGN KEY (contact_id) REFERENCES marketing_contacts(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Operational measurements only. Never store request URLs, payloads or headers.
CREATE TABLE marketing_subsplash_requests (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 audience_id INT UNSIGNED NOT NULL,
 requested_at DATETIME NOT NULL,
 resource VARCHAR(24) NOT NULL,
 status_code SMALLINT UNSIGNED NOT NULL,
 duration_ms INT UNSIGNED NOT NULL,
 retry BOOLEAN NOT NULL DEFAULT FALSE,
 INDEX ix_api_time (audience_id,requested_at),
 FOREIGN KEY (audience_id) REFERENCES marketing_audiences(id) ON DELETE CASCADE
) ENGINE=InnoDB;
