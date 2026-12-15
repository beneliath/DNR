-- Preserve the hourly aggregates. Older rows only know their country.
ALTER TABLE short_link_stats
    ADD COLUMN region VARCHAR(100) NOT NULL DEFAULT '',
    ADD COLUMN city VARCHAR(100) NOT NULL DEFAULT '',
    DROP PRIMARY KEY,
    ADD PRIMARY KEY (link_id, visit_hour, browser, os, country, referrer, region, city);

ALTER SQL SECURITY INVOKER VIEW short_link_report_stats AS
    SELECT link_id, visit_hour, browser, os, country, referrer, visits, region, city
    FROM short_link_stats
    UNION ALL
    SELECT link_id, visit_hour, 'Historical', 'Historical', 'ZZ', '', visits, '', ''
    FROM short_link_stats_archive;
