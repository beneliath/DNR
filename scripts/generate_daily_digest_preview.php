<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "The digest preview generator is available only from the CLI.\n");
    exit(1);
}

$root = dirname(__DIR__);
putenv('DNR_CONFIG_FILE=' . $root . '/deployments/moed/application.yaml');
putenv('DNR_PUBLIC_BASE_URL=https://moed.example.test');
putenv('DNR_REQUIRE_HTTPS=1');
putenv('DNR_TIMEZONE=America/Chicago');
putenv('DNR_EMAIL_LOGO_URL');

require_once $root . '/src/email_helpers.php';
require_once $root . '/src/notification_helpers.php';
require_once $root . '/src/audience_daily_summary.php';

$overdueTask = [
    'id' => 743,
    'title' => 'Send final flight itinerary',
    'status' => 'in_progress',
    'priority' => 'high',
    'due_date' => '2026-09-02',
    'subject_type' => 'engagement',
    'engagement_id' => 284,
    'engagement_label' => 'Midwest Leadership Summit',
];
$todayTask = [
    'id' => 751,
    'title' => 'Reconfirm A/V setup',
    'status' => 'open',
    'priority' => 'urgent',
    'due_date' => '2026-09-03',
    'subject_type' => 'engagement',
    'engagement_id' => 291,
    'engagement_label' => 'Shalom in the City',
];
$upcomingTask = [
    'id' => 756,
    'title' => 'Print prophecy handouts',
    'status' => 'open',
    'priority' => 'normal',
    'due_date' => '2026-09-05',
    'subject_type' => 'engagement',
    'engagement_id' => 297,
    'engagement_label' => 'Prophecy Conference 2026',
];
$waitingTask = [
    'id' => 762,
    'title' => 'Venue contract countersignature',
    'status' => 'waiting',
    'priority' => 'high',
    'due_date' => null,
    'waiting_on' => 'venue director',
    'subject_type' => 'organization',
    'organization_id' => 88,
    'organization_label' => 'Grace Fellowship',
];
$closeouts = [[
    'id' => 268,
    'event_title' => 'Hope for Israel Weekend',
    'organization_name' => 'Calvary Chapel',
    'event_start_date' => '2026-08-27',
    'event_end_date' => '2026-08-29',
    'days_overdue' => 5,
], [
    'id' => 271,
    'event_title' => 'Prophecy & the Church',
    'organization_name' => 'Northside Bible Church',
    'event_start_date' => '2026-09-01',
    'event_end_date' => '2026-09-01',
    'days_overdue' => 2,
]];

$digest = [
    'counts' => [
        'active' => 4,
        'dashboard_overdue' => 1,
        'dashboard_today' => 1,
        'overdue' => 1,
        'today' => 1,
        'upcoming' => 1,
        'waiting' => 1,
        'closeouts' => 2,
        'total' => 6,
    ],
    'overdue' => [$overdueTask],
    'today' => [$todayTask],
    'upcoming' => [$upcomingTask],
    'waiting' => [$waitingTask],
    'undated' => [],
    'future' => [],
    'closeouts' => $closeouts,
    'dashboard' => [
        'upcoming_count' => 3,
        'upcoming_engagements' => [[
            'id' => 284,
            'event_title' => 'Midwest Leadership Summit',
            'organization_name' => 'Lakeside Community Church',
            'event_start_date' => '2026-09-08',
            'event_end_date' => '2026-09-10',
            'confirmation_status' => 'under_review',
            'readiness_issues' => ['Venue address missing', 'No event contacts assigned'],
        ], [
            'id' => 291,
            'event_title' => 'Shalom in the City',
            'organization_name' => 'Beth El Congregation',
            'event_start_date' => '2026-09-15',
            'event_end_date' => '2026-09-15',
            'confirmation_status' => 'confirmed',
            'readiness_issues' => [],
        ], [
            'id' => 297,
            'event_title' => 'Prophecy Conference 2026',
            'organization_name' => 'First Baptist Dallas',
            'event_start_date' => '2026-09-24',
            'event_end_date' => '2026-09-26',
            'confirmation_status' => 'work_in_progress',
            'readiness_issues' => ['No presentations'],
        ]],
        'task_summary' => ['active' => 4, 'overdue' => 1, 'today' => 1],
        'my_tasks' => [$overdueTask, $todayTask, $upcomingTask, $waitingTask],
        'readiness_items' => [[
            'id' => 284,
            'event_title' => 'Midwest Leadership Summit',
            'organization_name' => 'Lakeside Community Church',
            'readiness_issues' => ['Venue address missing', 'No event contacts assigned'],
        ], [
            'id' => 302,
            'event_title' => 'Israel Update Luncheon',
            'organization_name' => 'River City Bible Church',
            'readiness_issues' => ['No presentations'],
        ]],
        'financial_closeout_count' => 2,
        'financial_closeouts' => $closeouts,
        'inbound_review_count' => 3,
    ],
];

$message = dailyTaskDigestMessage([
    'email' => 'mary@example.test',
    'first_name' => 'Mary',
    'last_name' => 'Jones',
    'username' => 'mjones',
    'role' => 'editor',
], $digest, '2026-09-03');

$until = strtotime('2026-09-03 23:11:00 America/Chicago');
$summary = audienceDailySummaryEmail('Shalom in Messiah connections', $until - 86400, $until, [
    'signup' => [[
        'contact_id' => 101, 'name' => 'Jordan Hayes', 'address' => 'Madison, WI',
        'lifetime_giving_cents' => 124550,
        'tags' => ['News', 'Prayer letter'], 'location' => 'Madison, Wisconsin, United States of America',
        'time' => 'Sep 3, 2026 · 4:18:09 PM CDT', 'dbip_location' => true,
    ], [
        'contact_id' => 102, 'name' => 'Jamie Bennett', 'address' => 'Aurora, IL',
        'lifetime_giving_cents' => 0,
        'tags' => ['Events'], 'location' => 'Aurora, Illinois, United States of America',
        'time' => 'Sep 3, 2026 · 9:27:42 AM CDT', 'dbip_location' => true,
    ]],
    'pending' => [[
        'contact_id' => 103, 'name' => 'Alex Carson', 'address' => '',
        'lifetime_giving_cents' => 7500,
        'tags' => ['News'], 'location' => 'Toronto, Ontario, Canada',
        'time' => 'Sep 3, 2026 · 11:02:54 AM CDT', 'dbip_location' => true,
    ]],
    'unsubscribe' => [[
        'contact_id' => 104, 'name' => 'Morgan Ellis', 'address' => '',
        'lifetime_giving_cents' => 36000,
        'tags' => ['News'], 'location' => 'Denver, Colorado, United States of America',
        'time' => 'Sep 3, 2026 · 2:06:31 PM CDT', 'dbip_location' => true,
    ]],
], [
    'total' => 12864, 'subscribed' => 10345, 'unsubscribed' => 718,
    'non_subscribed' => 1801, 'cleaned' => 124, 'archived' => 365,
]);

$previews = [
    'daily-digest-preview.html' => $message['html_body'],
    'daily-audience-summary-preview.html' => $summary['html'],
];
foreach ($previews as $file => $html) {
    // Only artwork is local. Navigation keeps the reserved sample host.
    $preview = str_replace(applicationPublicUrl('assets/'), '../src/assets/', $html) . "\n";
    $scene = $file === 'daily-digest-preview.html' ? 'daily-email-landscape-light.png' : 'daily-email-landscape.png';
    if (!str_contains($preview, '../src/' . applicationBrandEmailLogo())
        || !str_contains($preview, '../src/assets/' . $scene)) {
        throw new RuntimeException("Unable to map artwork into {$file}.");
    }
    $path = $root . '/docs/' . $file;
    if (in_array('--check', $argv, true)) {
        if (!is_file($path) || file_get_contents($path) !== $preview) {
            fwrite(STDERR, "{$file} is stale. Regenerate it with this script.\n");
            exit(1);
        }
        echo "{$file} is current.\n";
    } elseif (file_put_contents($path, $preview) === false) {
        throw new RuntimeException("Unable to write {$path}.");
    } else {
        echo "Wrote {$path}.\n";
    }
}
