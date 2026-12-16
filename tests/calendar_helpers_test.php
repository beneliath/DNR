<?php

require_once __DIR__ . '/../src/calendar_helpers.php';

function expectCalendar($condition, $message) {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$common = [
    'id' => 42,
    'event_title' => 'Annual Leadership Summit',
    'organization_name' => 'Example, Inc.',
    'event_type' => 'conference',
    'confirmation_status' => 'under_review',
    'lifecycle_status' => 'active',
    'event_address_line_1' => '123 Main St',
    'event_address_line_2' => '',
    'event_city' => 'Chicago',
    'event_state' => 'IL',
    'event_zipcode' => '60601',
    'event_country' => 'USA',
    'calendar_updated_at' => 1786708800,
    'engagement_notes' => 'This private note must not appear.',
];

$defaults = normalizeCalendarSubscriptionContent(calendarSubscriptionDefaultContent());
expectCalendar($defaults === ['include_events' => 1, 'include_presentations' => 1, 'work_scope' => 'none', 'include_birthdays' => 1], 'Defaults must preserve existing subscription content without adding work.');
expectCalendar(normalizeCalendarSubscriptionContent(['my_work', 'all_work'])['work_scope'] === 'all', 'All work must supersede my work on the server.');
foreach ([[], 'events', ['unknown'], [['events']], [true]] as $invalidContent) {
    try {
        normalizeCalendarSubscriptionContent($invalidContent);
        expectCalendar(false, 'Invalid or empty selections must be rejected.');
    } catch (InvalidArgumentException $expected) {
    }
}
$task = ['id' => 77, 'title' => "Prepare, review; résumé\nATTENDEE:fake", 'due_date' => '2026-12-31',
    'status' => 'waiting', 'priority' => 'high', 'calendar_updated_at' => 1786708800,
    'details' => 'Private details', 'waiting_on' => 'Private waiting note'];
$taskCalendar = buildCalendar([], null, [], null, [], [$task]);
expectCalendar(str_contains($taskCalendar, "UID:task-77@dnr-calendar\r\n")
    && str_contains($taskCalendar, "DTSTART;VALUE=DATE:20261231\r\nDTEND;VALUE=DATE:20270101\r\n")
    && str_contains($taskCalendar, "TRANSP:TRANSPARENT\r\n"), 'Active work should use stable all-day reminders with exclusive end dates.');
expectCalendar(!str_contains($taskCalendar, 'Private') && !str_contains($taskCalendar, "\r\nATTENDEE:"), 'Work feeds must omit private fields and escape calendar property injection.');
$unfoldedTaskCalendar = str_replace("\r\n ", '', $taskCalendar);
expectCalendar(str_contains($unfoldedTaskCalendar, 'DESCRIPTION:Engagement: None\\nOwner: Unassigned\\nStatus: Waiting\\nPriority: High'), 'General and unassigned work should have explicit metadata fallbacks.');
expectCalendar(str_contains($taskCalendar, 'SEQUENCE:' . (calendarSequence($task['calendar_updated_at']) + 1)), 'Existing work entries should advance their sequence for the added metadata.');
$linkedTask = array_replace($task, [
    'engagement_id' => 42,
    'engagement_label' => "Leadership, résumé; summit\nLOCATION:injected",
    'assignee_username' => "Owner, équipe; one\nATTENDEE:injected",
]);
$linkedTaskCalendar = str_replace("\r\n ", '', buildCalendar([], null, [], null, [], [$linkedTask]));
expectCalendar(str_contains($linkedTaskCalendar, 'DESCRIPTION:Engagement: Leadership\\, résumé\\; summit\\nLOCATION:injected\\nOwner: Owner\\, équipe\\; one\\nATTENDEE:injected\\nStatus: Waiting\\nPriority: High'), 'Work descriptions must include and escape engagement and owner values.');
expectCalendar(!str_contains($linkedTaskCalendar, "\r\nLOCATION:") && !str_contains($linkedTaskCalendar, "\r\nATTENDEE:"), 'Metadata must not inject calendar properties.');
expectCalendar(str_contains(implode("\n", calendarTaskEventLines(array_replace($linkedTask, ['engagement_label' => ' ']))), 'Engagement: Engagement #42'), 'Unnamed engagements must still be identifiable by ID.');
foreach (['completed', 'canceled'] as $inactiveStatus) {
    expectCalendar(calendarTaskEventLines(array_replace($task, ['status' => $inactiveStatus])) === [], 'Inactive work must not be published.');
}
expectCalendar(calendarTaskEventLines(array_replace($task, ['due_date' => null])) === [], 'Undated work must not invent a calendar date.');

$all_day = $common + [
    'event_start_date' => '2026-08-14',
    'event_end_date' => '2026-08-15',
];
$all_day_calendar = buildCalendar([$all_day]);
$unfolded_all_day_calendar = str_replace("\r\n ", '', $all_day_calendar);
expectCalendar(
    str_contains($all_day_calendar, "SUMMARY:Under Review-Annual Leadership Summit-conference\r\n"),
    'The calendar summary should use the readable status, event title, and event type.'
);
expectCalendar(
    str_contains($unfolded_all_day_calendar, 'Event title: Annual Leadership Summit'),
    'The event title should be included in the calendar description.'
);
expectCalendar(
    str_contains($all_day_calendar, "DTSTART;VALUE=DATE:20260814\r\nDTEND;VALUE=DATE:20260816\r\n"),
    'All-day events should use an exclusive end date.'
);
expectCalendar(
    !str_contains($all_day_calendar, "\r\nDTSTART:") && !str_contains($all_day_calendar, "\r\nDTEND:"),
    'Calendar entries must never contain timed start or end values.'
);
expectCalendar(
    str_contains($all_day_calendar, "SEQUENCE:208872000\r\n"),
    'Events should carry a monotonic revision sequence derived from their update time.'
);
expectCalendar(
    !str_contains($all_day_calendar, 'This private note must not appear.'),
    'Private engagement notes must not be included in the public feed.'
);
expectCalendar(
    str_contains($all_day_calendar, "LOCATION:123 Main St\\, Chicago\\, IL 60601\\, USA\r\n"),
    'Calendar locations should be assembled and escaped.'
);

$canceled_calendar = buildCalendar([array_merge($all_day, [
    'lifecycle_status' => 'canceled',
    'cancellation_reason' => 'Venue closed unexpectedly',
    'rescheduled_event_title' => 'Leadership Summit — New Date',
    'rescheduled_event_start_date' => '2026-09-18',
])]);
$unfolded_canceled_calendar = str_replace("\r\n ", '', $canceled_calendar);
expectCalendar(
    str_contains($canceled_calendar, "STATUS:CANCELLED\r\n")
        && str_contains($canceled_calendar, "TRANSP:TRANSPARENT\r\n")
        && str_contains($unfolded_canceled_calendar, 'SUMMARY:Canceled-Annual Leadership Summit-conference')
        && str_contains($unfolded_canceled_calendar, 'Cancellation reason: Venue closed unexpectedly')
        && str_contains($unfolded_canceled_calendar, 'Rescheduled as: Leadership Summit — New Date · 2026-09-18'),
    'Canceled engagements should publish a transparent cancellation with reason and replacement context.'
);

$legacy_calendar = buildCalendar([array_merge($all_day, ['event_title' => ''])]);
expectCalendar(
    str_contains($legacy_calendar, "SUMMARY:Under Review-Example\\, Inc.-conference\r\n"),
    'Engagements without a title should use the readable status, organization, and event type.'
);

$presentation = array_merge($common, [
    'id' => 7,
    'engagement_id' => 42,
    'topic_title' => 'Opening Keynote',
    'speaker_name' => 'Jordan Speaker',
    'presentation_date' => '2026-08-21',
    'presentation_time' => '09:30 AM',
    'duration_minutes' => 90,
]);
$calendar_with_presentation = buildCalendar(
    [$all_day],
    'DNR Events',
    [$presentation],
    'America/Chicago'
);
$unfolded_presentation_calendar = str_replace("\r\n ", '', $calendar_with_presentation);
expectCalendar(
    str_contains($calendar_with_presentation, "UID:presentation-7@dnr-calendar\r\n")
        && str_contains($calendar_with_presentation, "RELATED-TO:engagement-42@dnr-calendar\r\n"),
    'Presentation events should have stable IDs and relate back to their engagement.'
);
expectCalendar(
    str_contains($calendar_with_presentation, "DTSTART:20260821T143000Z\r\n")
        && str_contains($calendar_with_presentation, "DTEND:20260821T160000Z\r\n"),
    'Presentation events should use their configured duration at their local date and time.'
);
expectCalendar(
    str_contains($calendar_with_presentation, "UID:presentation-7@dnr-calendar\r\n")
        && str_contains($calendar_with_presentation, "SEQUENCE:208872001\r\n"),
    'Presentation events should advance their sequence for the calendar-title format revision.'
);
expectCalendar(
    str_contains($unfolded_presentation_calendar, 'SUMMARY:Presentation-Opening Keynote-Jordan Speaker'),
    'Presentation event names should use Presentation-[Title]-[Speaker Name].'
);
expectCalendar(
    str_contains($unfolded_presentation_calendar, 'Speaker: Jordan Speaker'),
    'Presentation events should include the speaker in their description.'
);
expectCalendar(
    calendarPresentationEventLines(array_merge($presentation, ['presentation_time' => ''])) === [],
    'Presentations without both a date and time should not create timed calendar blocks.'
);
expectCalendar(
    calendarPresentationEventLines(array_merge($presentation, ['presentation_date' => null])) === []
        && calendarPresentationEventLines(array_merge($presentation, ['presentation_time' => null])) === [],
    'Presentations with an unknown date or time should wait for a schedule before appearing on the calendar.'
);
$partial_presentation_lines = calendarPresentationEventLines(array_merge($presentation, [
    'topic_title' => '',
    'duration_minutes' => null,
]), 'America/Chicago');
expectCalendar(
    in_array('DTSTART:20260821T143000Z', $partial_presentation_lines, true)
        && in_array('SUMMARY:Presentation-Presentation-Jordan Speaker', $partial_presentation_lines, true)
        && !str_contains(implode("\r\n", $partial_presentation_lines), 'DTEND:'),
    'A scheduled presentation with unfinished details should use a title fallback without inventing an end time.'
);
expectCalendar(
    str_contains(
        implode("\r\n", calendarPresentationEventLines(array_merge($presentation, ['speaker_name' => '']))),
        'SUMMARY:Presentation-Opening Keynote-Unknown Speaker'
    ),
    'Presentation event names should retain the requested format when the speaker is blank.'
);

$birthday = [
    'id' => 99,
    'contact_first_name' => 'Avery',
    'contact_last_name' => 'Morgan',
    'contact_birthday' => '08/17',
    'calendar_updated_at' => 1786708800,
];
$calendar_with_birthday = buildCalendar([], 'DNR Events', [], null, [$birthday]);
expectCalendar(
    str_contains($calendar_with_birthday, "UID:contact-birthday-99@dnr-calendar\r\n")
        && str_contains($calendar_with_birthday, "SUMMARY:Birthday: Avery Morgan\r\n")
        && str_contains($calendar_with_birthday, "DTSTART;VALUE=DATE:20000817\r\n")
        && str_contains($calendar_with_birthday, "RRULE:FREQ=YEARLY\r\n")
        && str_contains($calendar_with_birthday, "TRANSP:TRANSPARENT\r\n"),
    'contact birthdays should publish as stable, transparent, annually recurring all-day events.'
);
expectCalendar(
    calendarBirthdayEventLines(array_merge($birthday, ['contact_birthday' => 'not-a-date'])) === [],
    'invalid stored birthdays should not produce calendar events.'
);

foreach (explode("\r\n", $calendar_with_presentation) as $line) {
    expectCalendar(strlen($line) <= 75, 'Generated iCalendar lines must be folded to 75 octets or fewer.');
}

$month_context = calendarMonthContext('2026-08', '2026-08-25');
expectCalendar(
    $month_context['label'] === 'August 2026'
        && $month_context['previous_month'] === '2026-07'
        && $month_context['next_month'] === '2026-09'
        && $month_context['grid_start'] === '2026-07-26'
        && $month_context['grid_end'] === '2026-09-05'
        && count($month_context['days']) === 42,
    'The graphical calendar should build complete Sunday-through-Saturday month grids.'
);
expectCalendar(
    calendarMonthContext('not-a-month', '2026-08-25')['month'] === '2026-08',
    'Invalid month navigation values should fall back to the current business month.'
);
expectCalendar(
    array_keys(calendarViewerModes()) === ['events', 'media', 'my_tasks', 'all_tasks', 'birthdays', 'everything']
        && normalizeCalendarViewerMode('media') === 'media'
        && normalizeCalendarViewerMode('my_tasks') === 'my_tasks'
        && normalizeCalendarViewerMode('birthdays') === 'birthdays'
        && normalizeCalendarViewerMode('invalid') === 'everything',
    'Calendar content selectors should use a fixed allowlist and default to everything.'
);
$counts = ['event' => 2, 'media' => 1, 'task' => 0, 'birthday' => 3];
expectCalendar(
    calendarViewerSummary('media', $counts) === '1 media post'
        && calendarViewerSummary('everything', $counts) === '2 events, 1 media post, 0 tasks, and 3 birthdays'
        && calendarViewerSummary('events', $counts) === '2 events'
        && calendarViewerPageUrl('2026-09', 'media') === 'view_calendar.php?month=2026-09&show=media#event-calendar',
    'Media uses its own filter and does not inflate event totals.'
);
$day_context = calendarDayContext('2026-08-25', '2026-08-25');
expectCalendar(
    $day_context['label'] === 'Tuesday, August 25, 2026'
        && $day_context['previous_day'] === '2026-08-24'
        && $day_context['next_day'] === '2026-08-26'
        && $day_context['is_today'] === true
        && calendarDayContext('invalid', '2026-08-25')['date'] === '2026-08-25',
    'The daily agenda should move one date at a time and safely fall back to today.'
);
expectCalendar(
    calendarViewerPageUrl('2026-09', 'everything')
        === 'view_calendar.php?month=2026-09#event-calendar'
        && calendarViewerPageUrl(null, 'my_tasks')
        === 'view_calendar.php?show=my_tasks#event-calendar'
        && calendarViewerPageUrl(null, 'everything', '2026-08-26')
        === 'view_calendar.php?day=2026-08-26#event-calendar'
        && calendarViewerPageUrl(null, 'events', 'invalid')
        === 'view_calendar.php?show=events#event-calendar'
        && calendarViewerPageUrl('invalid', 'events')
        === 'view_calendar.php?show=events#event-calendar',
    'Calendar navigation should preserve selected content without accepting invalid month or day values.'
);

expectCalendar(
    calendarViewerPageUrl(null, 'everything', '2026-08-26', true)
        === 'view_calendar.php?day=2026-08-26#calendar-agenda-title'
        && calendarViewerPageUrl(null, 'my_tasks', '2026-08-26', true)
        === 'view_calendar.php?show=my_tasks&day=2026-08-26#calendar-agenda-title'
        && calendarViewerPageUrl(null, 'events', 'invalid', true)
        === 'view_calendar.php?show=events#event-calendar',
    'Daily navigation should target the visible date, preserve filters, and reject invalid dates.'
);

$viewer_events = [
    [
        'id' => 1,
        'event_title' => 'Cross-month event',
        'organization_name' => 'Example Org',
        'event_start_date' => '2026-07-31',
        'event_end_date' => '2026-08-02',
        'confirmation_status' => 'confirmed',
        'lifecycle_status' => 'active',
    ],
    [
        'id' => 2,
        'event_title' => '',
        'organization_name' => 'Single Day Org',
        'event_start_date' => '2026-08-15',
        'event_end_date' => null,
        'confirmation_status' => 'under_review',
        'lifecycle_status' => 'active',
    ],
    [
        'id' => 3,
        'event_title' => 'Invalid event',
        'event_start_date' => 'invalid',
        'event_end_date' => '2026-08-20',
    ],
];
$viewer_events_by_date = calendarEventsByDate(
    $viewer_events,
    $month_context['grid_start'],
    $month_context['grid_end']
);
expectCalendar(
    count($viewer_events_by_date['2026-07-31']) === 1
        && count($viewer_events_by_date['2026-08-01']) === 1
        && count($viewer_events_by_date['2026-08-02']) === 1
        && count($viewer_events_by_date['2026-08-15']) === 1
        && !isset($viewer_events_by_date['invalid']),
    'Multi-day events should appear on every visible date while invalid dates are ignored.'
);
expectCalendar(
    calendarViewerEventLabel($viewer_events[1]) === 'Single Day Org'
        && calendarViewerEventTone($viewer_events[0]) === 'confirmed'
        && calendarViewerEventTone($viewer_events[1]) === 'tentative'
        && calendarViewerEventTone(['lifecycle_status' => 'canceled']) === 'canceled',
    'Calendar event labels and visual status tones should remain stable.'
);

$birthday_occurrences = calendarBirthdayOccurrences([
    $birthday + ['organization_name' => 'Example Org'],
    [
        'id' => 100,
        'contact_first_name' => 'Leap',
        'contact_last_name' => 'Person',
        'contact_birthday' => '02/29',
        'organization_name' => '',
    ],
], '2026-01-01', '2027-12-31');
$birthday_dates = array_column($birthday_occurrences, 'event_start_date', 'id');
$avery_occurrences = array_values(array_filter(
    $birthday_occurrences,
    static fn(array $occurrence): bool => (int) $occurrence['id'] === 99
));
expectCalendar(
    count($birthday_occurrences) === 4
        && array_column($avery_occurrences, 'event_start_date') === ['2026-08-17', '2027-08-17']
        && ($birthday_dates[100] ?? '') === '2027-02-28'
        && calendarViewerEventLabel($avery_occurrences[0]) === "Avery Morgan's birthday"
        && calendarViewerEventTone($avery_occurrences[0]) === 'birthday'
        && calendarViewerEventUrl($avery_occurrences[0]) === 'view_contact.php?id=99'
        && calendarViewerEventMeta($avery_occurrences[0]) === ['Example Org', 'Birthday'],
    'the graphical calendar should expand birthdays annually, link to contacts, and observe leap-day birthdays on February 28 in other years.'
);

$leap_birthday_calendar = buildCalendar([], 'DNR Events', [], null, [[
    'id' => 100,
    'contact_first_name' => 'Leap',
    'contact_last_name' => 'Person',
    'contact_birthday' => '02/29',
    'calendar_updated_at' => 1786708800,
]]);
expectCalendar(
    str_contains($leap_birthday_calendar, "RRULE:FREQ=YEARLY;BYMONTH=2;BYMONTHDAY=-1\r\n"),
    'leap-day birthday subscriptions should recur on the final day of February every year.'
);

$viewer_tasks = [
    [
        'id' => 11,
        'title' => 'Send itinerary',
        'due_date' => '2026-08-15',
        'assigned_to' => 7,
    ],
    [
        'id' => 12,
        'title' => '',
        'due_date' => '2026-08-16',
        'assigned_to' => 9,
    ],
    [
        'id' => 13,
        'title' => 'Outside the grid',
        'due_date' => '2026-09-20',
        'assigned_to' => null,
    ],
    [
        'id' => 14,
        'title' => 'Invalid date',
        'due_date' => 'invalid',
        'assigned_to' => 7,
    ],
];
$viewer_tasks_by_date = calendarTasksByDate(
    $viewer_tasks,
    $month_context['grid_start'],
    $month_context['grid_end']
);
expectCalendar(
    count($viewer_tasks_by_date['2026-08-15']) === 1
        && count($viewer_tasks_by_date['2026-08-16']) === 1
        && !isset($viewer_tasks_by_date['2026-09-20'])
        && !isset($viewer_tasks_by_date['invalid']),
    'Calendar tasks should appear on their valid due dates inside the visible grid.'
);
expectCalendar(
    calendarViewerTaskLabel($viewer_tasks[0]) === 'Send itinerary'
        && calendarViewerTaskLabel($viewer_tasks[1]) === 'Untitled task'
        && calendarViewerTaskTone($viewer_tasks[0], 7) === 'mine'
        && calendarViewerTaskTone($viewer_tasks[1], 7) === 'other',
    'Calendar task labels and ownership color tones should remain stable.'
);

putenv('DNR_PUBLIC_BASE_URL=https://calendar.example.org/dnr');
$calendar_token = str_repeat('a', 32);
$url = calendarSubscriptionUrl([
    'HTTP_X_FORWARDED_PROTO' => 'https',
    'HTTP_HOST' => 'dnr.example.org',
    'SCRIPT_NAME' => '/view_calendar.php',
], $calendar_token);
expectCalendar(
    $url === 'https://calendar.example.org/dnr/calendar.php?token=' . $calendar_token,
    'The subscription URL should use the configured public base and revocable token.'
);
expectCalendar(
    is_string(calendarTokenHash($calendar_token))
        && strlen(calendarTokenHash($calendar_token)) === 32
        && calendarTokenHash('short') === null
        && !hash_equals(calendarTokenHash($calendar_token), calendarTokenHash(str_repeat('b', 32))),
    'Calendar bearer tokens should use fixed-size digests and reject undersized values.'
);
putenv('DNR_PUBLIC_BASE_URL');

putenv('DNR_REQUIRE_HTTPS=1');
try {
    calendarSubscriptionUrl([
        'HTTP_X_FORWARDED_PROTO' => 'https',
        'HTTP_HOST' => 'attacker.example',
    ], $calendar_token);
    $missingOriginRejected = false;
} catch (RuntimeException $exception) {
    $missingOriginRejected = true;
}
expectCalendar(
    $missingOriginRejected,
    'production bearer links should require a configured canonical public origin.'
);
putenv('DNR_REQUIRE_HTTPS');

expectCalendar(
    str_starts_with(calendarSubscriptionUrl([
        'HTTP_X_FORWARDED_PROTO' => 'https',
        'HTTP_HOST' => 'localhost:8080',
        'SCRIPT_NAME' => '/view_calendar.php',
    ], $calendar_token), 'http://localhost:8080/'),
    'an untrusted forwarded protocol should not change development link schemes.'
);

echo "Calendar helper tests passed.\n";

// Four-, five-, and six-week months all supply a full six-week viewing window.
foreach (['2026-02', '2026-09', '2026-08', '2028-02', '2026-12'] as $month) {
    $window = calendarMonthContext($month, '2026-09-24');
    if (count($window['days']) !== 42
        || (new DateTimeImmutable($window['grid_start']))->format('w') !== '0'
        || (new DateTimeImmutable($window['grid_end']))->format('w') !== '6'
        || $window['grid_end'] !== (new DateTimeImmutable($window['grid_start']))->modify('+41 days')->format('Y-m-d')) {
        throw new RuntimeException('Calendar must always supply six complete weeks: ' . $month);
    }
}
