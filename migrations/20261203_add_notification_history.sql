CREATE TABLE marketing_notification_history_state (
 audience_id INT UNSIGNED NOT NULL,
 user_id INT NOT NULL,
 cleared_before DATETIME(6) NULL,
 retention_days INT UNSIGNED NOT NULL DEFAULT 365,
 PRIMARY KEY(audience_id,user_id),
 FOREIGN KEY(audience_id) REFERENCES marketing_audiences(id),
 FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE marketing_notification_history (
 audience_id INT UNSIGNED NOT NULL,
 user_id INT NOT NULL,
 notification_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 occurred_at DATETIME(6) NOT NULL,
 label VARCHAR(255) NOT NULL,
 description VARCHAR(512) NOT NULL,
 target_url VARCHAR(255) NOT NULL,
 PRIMARY KEY(audience_id,user_id,notification_key),
 INDEX notification_history_date(audience_id,user_id,occurred_at,notification_key),
 FOREIGN KEY(audience_id) REFERENCES marketing_audiences(id),
 FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
);
