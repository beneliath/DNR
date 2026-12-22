-- -1 preserves the precision of existing hourly counts. Minute zero is a real bucket.
ALTER TABLE short_link_stats
    ADD COLUMN visit_minute TINYINT NOT NULL DEFAULT -1 CHECK (visit_minute BETWEEN -1 AND 59),
    DROP PRIMARY KEY,
    ADD PRIMARY KEY (link_id, visit_hour, browser, os, country, referrer, region, city, visit_minute);

ALTER TABLE short_link_stats_archive
    ADD COLUMN visit_minute TINYINT NOT NULL DEFAULT -1 CHECK (visit_minute BETWEEN -1 AND 59),
    DROP PRIMARY KEY,
    ADD PRIMARY KEY (link_id, visit_hour, visit_minute);

ALTER SQL SECURITY INVOKER VIEW short_link_report_stats AS
    SELECT link_id, visit_hour, browser, os, country, referrer, visits, region, city, visit_minute
    FROM short_link_stats
    UNION ALL
    SELECT link_id, visit_hour, 'Historical', 'Historical', 'ZZ', '', visits, '', '', visit_minute
    FROM short_link_stats_archive;
