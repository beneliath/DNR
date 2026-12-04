-- A review acknowledges an unknown outcome; it never changes dispatch state.
-- Keep actor attribution as a snapshot, like the delivery's actor fields, so
-- deleting an account user cannot erase the review or block baseline refreshes.
ALTER TABLE marketing_campaign_recipients
 ADD uncertainty_reviewed_at DATETIME NULL,
 ADD uncertainty_reviewed_by INT NULL,
 ADD uncertainty_reviewed_by_label VARCHAR(100) NOT NULL DEFAULT '';
