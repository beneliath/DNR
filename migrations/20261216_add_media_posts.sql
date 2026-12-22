-- One immutable speaker per post. Publishing times are in the application timezone,
-- just like the schedule. A post can be prepared before its URL or time is known.
CREATE TABLE media_posts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    speaker_id INT NOT NULL,
    platform VARCHAR(80) NOT NULL,
    title VARCHAR(255) NOT NULL,
    post_url VARCHAR(2048) NULL,
    published_at DATETIME NULL,
    is_archived BOOLEAN NOT NULL DEFAULT FALSE,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    UNIQUE KEY uq_media_post_speaker (id, speaker_id),
    INDEX idx_media_speaker (speaker_id, is_archived),
    INDEX idx_media_published (is_archived, published_at, id),
    CONSTRAINT fk_media_speaker FOREIGN KEY (speaker_id) REFERENCES speakers(id) ON DELETE RESTRICT
);

-- Keep one resolver namespace and the existing QR images, historical visits and URLs.
ALTER TABLE short_links
    MODIFY COLUMN engagement_id INT NULL,
    MODIFY COLUMN presentation_id INT NULL,
    ADD COLUMN media_post_id INT NULL,
    ADD UNIQUE KEY uq_media_link (media_post_id, link_type, custom_link_key),
    ADD CONSTRAINT fk_short_link_media_speaker FOREIGN KEY (media_post_id, speaker_id)
        REFERENCES media_posts(id, speaker_id) ON DELETE CASCADE,
    ADD CONSTRAINT chk_short_link_source CHECK (
        (media_post_id IS NULL AND engagement_id IS NOT NULL AND presentation_id IS NOT NULL)
        OR (media_post_id IS NOT NULL AND engagement_id IS NULL AND presentation_id IS NULL
            AND link_type NOT IN ('notes', 'slidedeck'))
    );
